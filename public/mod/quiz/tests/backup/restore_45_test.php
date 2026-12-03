<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_quiz\backup;

use advanced_testcase;
use backup;
use restore_controller;

/**
 * Test restoring a Moodle 4.5 backup containing random questions that draw from categories
 * requiring various kinds of relocation/merging during restore into Moodle 5.
 *
 * This covers three distinct ways a question_set_references row's questionscontextid and
 * embedded filter condition category id can end up stale or invalid if not corrected:
 * - A category merged into the target context's consolidated "top" category (see
 *   restore_move_module_questions_categories()'s $oldtopid handling).
 * - A course-level category reused/relocated independently of the quiz's own module-context
 *   bank, which restore_move_module_questions_categories() never revisits at all, since it only
 *   scans CONTEXT_MODULE-level banks (see restore_fix_question_set_references_context()).
 * - A category whose id mapping had not yet been resolved at the point the filter condition was
 *   written, producing a literal placeholder category id of 0 (see
 *   qbank_managecategories\category_condition::restore_filtercondition() and
 *   core_question\question_reference_manager::fix_stale_category_context()).
 *
 * A second fixture and test cover the remaining variant of the placeholder case: a random
 * question drawing from the old COURSE-context "top" category ("Random (Any category in this
 * course)" in the Moodle 4.5 UI). Its id mapping is only resolved in the restore's final task,
 * when the old course-level bank is merged into the auto-created shared question bank, so the
 * filter condition must carry the original category id that far (see
 * qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY) - a bare placeholder
 * collapses onto the quiz's own empty top category instead.
 *
 * @package   mod_quiz
 * @copyright 2026 onwards
 * @author    Max Kan <max_kan@hotmail.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \restore_move_module_questions_categories
 * @covers    \restore_fix_question_set_references_context
 * @covers    \qbank_managecategories\category_condition
 * @covers    \core_question\question_reference_manager
 */
final class restore_45_test extends advanced_testcase {
    public function test_restore_random_questions_category_relocation_45(): void {
        global $DB, $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();

        // The example Moodle 4.5 backup file used in this test is an activity-level backup of a
        // quiz called "Quiz 1", from a course with shortname "qme-01", containing 5 random
        // question slots, each drawing from a differently-located category:
        // | - "Default for Quiz 1" (x1) - the quiz's own private category (module context).
        // |     Restores cleanly with no relocation needed; included as a control case.
        // | - "Top for Quiz 1"     (x1) - the quiz's own top category itself, selected directly
        // |     with "include subcategories" (shown in the UI as "Any category of this quiz").
        // |     This category gets merged into the site's own newly-created top category for
        // |     the relocated module context during restore.
        // | - "Default for qme-01" (x1) - a course-level category, shared beyond this one quiz.
        // |     Its final resting context is only resolved after this quiz's own per-activity
        // |     restore step has already run.
        // | - "Level 1 category"   (x2) - a subcategory of "Default for qme-01", two separate
        // |     random question slots both drawing from it, covering the same course-level
        // |     relocation timing issue one level down the category tree.
        $backupfile = 'moodle_45_quiz_with_random_question_category_relocation';

        // Extract backup file.
        $backupid = $backupfile;
        $backuppath = make_backup_temp_directory($backupid);
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname(
            __DIR__ . "/../fixtures/$backupfile.mbz",
            $backuppath
        );

        // Restore the quiz activity in the backup from Moodle 4.5 to a new course.
        $coursecat = self::getDataGenerator()->create_category();
        $course = self::getDataGenerator()->create_course(['category' => $coursecat->id]);
        $rc = new restore_controller(
            $backupid,
            $course->id,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $precheckresults = $rc->get_precheck_results();
        // Any results at this point may be warnings only (e.g. "category X will be created at a
        // question bank module context by restore" - exactly the relocation this test exists to
        // verify is handled correctly), which are not blocking, matching what a user does by
        // clicking "Continue" past the warnings page in the UI. Only a genuine 'errors' entry
        // should fail the test.
        $this->assertEmpty($precheckresults['errors'] ?? [], 'restore precheck reported errors');
        $rc->execute_plan();
        $rc->destroy();

        // Get information about the restored quiz activity.
        $modinfo = get_fast_modinfo($course->id);
        $quizzes = array_values($modinfo->get_instances_of('quiz'));
        $this->assertCount(1, $quizzes);
        $quizcontextid = $quizzes[0]->context->id;

        // Get question_set_references records for the restored quiz activity.
        $references = $DB->get_records('question_set_references', [
            'usingcontextid' => $quizcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
        ]);
        $this->assertCount(5, $references);

        // For every reference, resolve which category it actually points at (by id), and assert
        // that id/context are both valid and mutually consistent - this is the core assertion
        // covering all three bug scenarios at once, since each of them manifests as EITHER an
        // unresolvable/placeholder category id, OR a questionscontextid/filtercondition['cat']
        // that disagrees with the category's own, current, authoritative contextid.
        $categoriesbyreferenceid = [];
        foreach ($references as $reference) {
            $filtercondition = json_decode($reference->filtercondition, true);
            $this->assertIsArray(
                $filtercondition,
                "filtercondition for reference id {$reference->id} did not decode to an array"
            );
            $this->assertArrayHasKey('filter', $filtercondition);
            $catid = $filtercondition['filter']['category']['values'][0] ?? null;

            // None of the five references should still be pointing at the placeholder id 0 -
            // this is the literal symptom of the "Missing question category" bug.
            $this->assertNotSame(
                0,
                (int) $catid,
                "reference id {$reference->id} still has placeholder category id 0"
            );

            $category = $DB->get_record('question_categories', ['id' => $catid]);
            $this->assertNotFalse(
                $category,
                "reference id {$reference->id} points at a non-existent category id " . var_export($catid, true)
            );
            $categoriesbyreferenceid[$reference->id] = $category;

            $this->assertEquals(
                $category->contextid,
                $reference->questionscontextid,
                "reference id {$reference->id} (category '{$category->name}') has a stale questionscontextid"
            );
            $this->assertEquals(
                "{$category->id},{$category->contextid}",
                $filtercondition['cat'],
                "reference id {$reference->id} (category '{$category->name}') has a stale filtercondition['cat']"
            );
        }

        // Confirm all five expected categories were actually exercised - i.e. that we are really
        // testing all four distinct relocation scenarios this fixture is for (one of which,
        // "Level 1 category", is exercised twice), not just asserting self-consistency on
        // whatever happened to restore.
        //
        // Note: the quiz's own top category is always literally named 'top' in the database -
        // "Top for Quiz 1" is a display label synthesised dynamically in the category picker UI
        // (see question_category_selector.php), not a stored value.
        $namesseen = array_map(fn($category) => $category->name, $categoriesbyreferenceid);
        sort($namesseen);
        $this->assertEquals(
            ['Default for Quiz 1', 'Default for qme-01', 'Level 1 category', 'Level 1 category', 'top'],
            array_values($namesseen)
        );

        // The "top" category reference is the one selected in the UI as "any category of this
        // quiz, including subcategories" - confirm that flag survived the restore correctly too,
        // since it is part of what identifies this as the "old top category merge" scenario
        // rather than an ordinary category selection.
        foreach ($references as $reference) {
            if ($categoriesbyreferenceid[$reference->id]->name === 'top') {
                $filtercondition = json_decode($reference->filtercondition, true);
                $this->assertTrue(
                    (bool) ($filtercondition['filter']['category']['filteroptions']['includesubcategories'] ?? false),
                    'the top-category reference should have includesubcategories set'
                );
            }
        }
    }

    /**
     * Restore a Moodle 4.5 COURSE backup whose quiz contains a random question drawing from the
     * old course-context "top" category with "include subcategories" - the "Random (Any category
     * in this course) based on filter condition" slot of the original repro.
     *
     * Fixture: moodle_45_quiz_with_random_question_course_top_category.mbz - a course backup of
     * the 4.5 course "quiztest" containing one quiz "Quiz 1" with 4 random question slots:
     * | - "Default for qme-01" (x1) - course-context category (control: ordinary course-level
     * |     relocation, whose id mapping is already resolved when the filter condition is
     * |     written during the quiz's activity step).
     * | - "Default for Quiz 1" (x1) - the quiz's own module-context category (control).
     * | - "Level 1 category" (x1) - course-context subcategory (control).
     * | - the course-context "top" category (x1), with subcategories - THE REGRESSION CASE:
     *   a parentless "top" category's id mapping is only resolved in the restore's final task,
     *   when the old course-level bank is merged into the auto-created "System shared question
     *   bank" qbank module. The filter condition must carry the original category id that far
     *   (the UNMAPPED_CATEGORYID_KEY marker), so this slot ends up drawing from the relocated
     *   bank's top category - not from the quiz's own empty top category, which is what the
     *   bare placeholder id 0 collapses onto.
     */
    public function test_restore_random_question_from_course_top_category_45(): void {
        global $DB, $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();

        $backupfile = 'moodle_45_quiz_with_random_question_course_top_category';

        // Extract backup file.
        $backupid = $backupfile;
        $backuppath = make_backup_temp_directory($backupid);
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname(
            __DIR__ . "/../fixtures/$backupfile.mbz",
            $backuppath
        );

        // Restore the 4.5 course backup into a brand new course.
        $categoryid = $DB->get_field_sql("SELECT MIN(id) FROM {course_categories}");
        $newcourseid = \restore_dbops::create_new_course(
            'quiztest (restored)',
            'quiztest_restored',
            $categoryid
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->execute_precheck();
        $precheckresults = $rc->get_precheck_results();
        // Warnings are acceptable here (they match what a user clicks "Continue" past in the
        // UI); only a genuine 'errors' entry should fail the test.
        $this->assertEmpty($precheckresults['errors'] ?? [], 'restore precheck reported errors');
        $rc->execute_plan();
        $rc->destroy();

        $modinfo = get_fast_modinfo($newcourseid);
        $quizzes = array_values($modinfo->get_instances_of('quiz'));
        $this->assertCount(1, $quizzes);
        $quizcontextid = $quizzes[0]->context->id;

        // The old course-context bank must have been relocated into exactly one auto-created
        // shared qbank module on the restored course.
        $qbanks = array_values($modinfo->get_instances_of('qbank'));
        $this->assertCount(1, $qbanks);
        $bankcontextid = $qbanks[0]->context->id;

        // The restored categories. Both contexts have a 'top' category (always literally named
        // 'top' in the database); the relocated course-level categories live in the shared bank
        // context, while the quiz's own module-context bank stayed with the quiz.
        $banktop = $DB->get_record(
            'question_categories',
            ['contextid' => $bankcontextid, 'name' => 'top', 'parent' => 0]
        );
        $bankdefault = $DB->get_record(
            'question_categories',
            ['contextid' => $bankcontextid, 'name' => 'Default for qme-01']
        );
        $banklevel1 = $DB->get_record(
            'question_categories',
            ['contextid' => $bankcontextid, 'name' => 'Level 1 category']
        );
        $quiztop = $DB->get_record(
            'question_categories',
            ['contextid' => $quizcontextid, 'name' => 'top', 'parent' => 0]
        );
        $quizdefault = $DB->get_record(
            'question_categories',
            ['contextid' => $quizcontextid, 'name' => 'Default for Quiz 1']
        );
        foreach (
            [
                'shared bank top' => $banktop,
                'shared bank default' => $bankdefault,
                'shared bank level 1' => $banklevel1,
                'quiz top' => $quiztop,
                'quiz default' => $quizdefault,
            ] as $label => $expectedcategory
        ) {
            $this->assertNotFalse($expectedcategory, "the restored '{$label}' category is missing");
        }
        $this->assertNotEquals((int) $banktop->id, (int) $quiztop->id);

        // The 4 random slots.
        $references = $DB->get_records('question_set_references', [
            'usingcontextid' => $quizcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
        ]);
        $this->assertCount(4, $references);

        // Expected destination category per slot, mapped to the includesubcategories flag each
        // must have kept: only the old course-top slot has it set.
        $expectedslots = [
            (int) $bankdefault->id => false,
            (int) $banklevel1->id => false,
            (int) $quizdefault->id => false,
            (int) $banktop->id => true,
        ];
        $seen = [];
        foreach ($references as $reference) {
            $filtercondition = json_decode($reference->filtercondition, true);
            $this->assertIsArray(
                $filtercondition,
                "filtercondition for reference id {$reference->id} did not decode to an array"
            );
            $this->assertArrayNotHasKey(
                \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY,
                $filtercondition,
                "reference id {$reference->id} still carries the restore-only unmapped marker"
            );
            $catid = (int) ($filtercondition['filter']['category']['values'][0] ?? 0);
            $this->assertNotSame(
                0,
                $catid,
                "reference id {$reference->id} still has placeholder category id 0"
            );
            $this->assertArrayHasKey(
                $catid,
                $expectedslots,
                "reference id {$reference->id} points at an unexpected category id {$catid} - " .
                    'in particular, the quiz\'s own top category here would mean the relocated ' .
                    'course-context top category was not resolved'
            );

            $category = $DB->get_record('question_categories', ['id' => $catid]);
            $this->assertNotFalse($category);
            $this->assertEquals(
                $category->contextid,
                $reference->questionscontextid,
                "reference id {$reference->id} (category '{$category->name}') has a stale questionscontextid"
            );
            $this->assertEquals(
                "{$category->id},{$category->contextid}",
                $filtercondition['cat'],
                "reference id {$reference->id} (category '{$category->name}') has a stale filtercondition['cat']"
            );
            $this->assertSame(
                $expectedslots[$catid],
                (bool) ($filtercondition['filter']['category']['filteroptions']['includesubcategories'] ?? false),
                "reference id {$reference->id} (category '{$category->name}') lost its includesubcategories flag"
            );
            $seen[$catid] = true;
        }

        // Every expected slot destination was restored exactly once - in particular, the
        // course-top slot (includesubcategories) is present and points at the relocated shared
        // bank's top category, not the quiz's own.
        $this->assertEqualsCanonicalizing(array_keys($expectedslots), array_keys($seen));

        // And the questions must have followed their categories: 6 in the relocated shared bank
        // (2 in "Default for qme-01" + 4 in "Level 1 category") and 3 in the quiz's own bank -
        // this is what the top slot's subtree (and its "Configure question" picker) can find.
        $countsql = "SELECT COUNT(DISTINCT q.id)
                       FROM {question} q
                       JOIN {question_versions} qv ON qv.questionid = q.id
                       JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                       JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                      WHERE qc.contextid = ?";
        $this->assertEquals(6, $DB->count_records_sql($countsql, [$bankcontextid]));
        $this->assertEquals(3, $DB->count_records_sql($countsql, [$quizcontextid]));
    }
}

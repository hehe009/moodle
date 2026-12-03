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

use backup;
use backup_controller;
use core_question\local\bank\condition;
use mod_quiz\quiz_settings;
use mod_quiz\structure;
use restore_controller;

/**
 * Test restoring a quiz containing random questions that draw from a shared question bank,
 * including one that draws from the bank's "top" category with subcategories included.
 *
 * The id mapping for a parentless "top" category is only resolved in the restore's final task
 * (restore_move_module_questions_categories), after the quiz activity step has already written
 * the slot's question_set_references row. The row must therefore keep enough information (the
 * original category id, see
 * {@see \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY}) for the final
 * task to point it at the RELOCATED bank's top category - not, as an earlier version of the
 * MDL-89552 fix did, at the quiz's own empty top category, which made the slot display as
 * "Random (Any category of this quiz)" with an empty "Configure question" picker.
 *
 * On a restored Moodle 4.x course backup this is the "Random (Any category in this course)"
 * case, where the old course-context top category is relocated into the course's default
 * shared question bank; the same mechanism is reproduced here with a plain course import
 * containing a shared qbank, which needs no legacy fixture.
 *
 * @package   mod_quiz
 * @copyright 2026 onwards
 * @author    Max Kan <max_kan@hotmail.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \restore_fix_question_set_references_context
 * @covers    \core_question\question_reference_manager
 * @covers    \qbank_managecategories\category_condition
 */
final class restore_random_top_category_test extends \advanced_testcase {
    /**
     * A random slot drawing from a relocated bank's top category must be restored pointing at
     * that bank's NEW top category, while a slot drawing from an ordinary subcategory keeps
     * working as the control case.
     */
    public function test_restore_random_question_from_shared_bank_top_category(): void {
        global $DB, $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();

        // A course with a shared question bank holding a category with questions...
        $course = $this->getDataGenerator()->create_course();
        $qbank = $this->getDataGenerator()->get_plugin_generator('mod_qbank')->create_instance(
            ['course' => $course->id]
        );
        $qbankcontext = \core\context\module::instance($qbank->cmid);
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category(['contextid' => $qbankcontext->id]);
        $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
        $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
        $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
        $topcategory = question_get_top_category($qbankcontext->id, true);

        // ...and a quiz with two random question slots drawing from that bank: one from the
        // ordinary category (control), and one from the bank's TOP category including
        // subcategories (the regression case - "any category in this course" on old backups).
        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance(
            ['course' => $course->id]
        );
        $quizsettings = quiz_settings::create_for_cmid($quiz->cmid);
        $structure = structure::create_for_quiz($quizsettings);
        $structure->add_random_questions(1, 1, [
            'cat' => "{$category->id},{$qbankcontext->id}",
            'sortdata' => [],
            'filter' => [
                'category' => [
                    'jointype' => condition::JOINTYPE_DEFAULT,
                    'values' => [$category->id],
                    'filteroptions' => ['includesubcategories' => false],
                ],
            ],
        ]);
        $structure->add_random_questions(2, 1, [
            'cat' => "{$topcategory->id},{$qbankcontext->id}",
            'sortdata' => [],
            'filter' => [
                'category' => [
                    'jointype' => condition::JOINTYPE_DEFAULT,
                    'values' => [$topcategory->id],
                    'filteroptions' => ['includesubcategories' => true],
                ],
            ],
        ]);
        $this->assertCount(2, $DB->get_records('question_set_references', [
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'usingcontextid' => $quizsettings->get_context()->id,
        ]));

        // Back up the whole course and restore it into another course on the same site.
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $course2 = $this->getDataGenerator()->create_course();
        $rc = new restore_controller(
            $backupid,
            $course2->id,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id,
            backup::TARGET_CURRENT_ADDING
        );
        $rc->execute_precheck();
        $precheckresults = $rc->get_precheck_results();
        $this->assertEmpty($precheckresults['errors'] ?? [], 'restore precheck reported errors');
        $rc->execute_plan();
        $rc->destroy();

        // Locate the restored quiz and qbank.
        $modinfo = get_fast_modinfo($course2->id);
        $newquiz = reset($modinfo->get_instances_of('quiz'));
        $newqbank = reset($modinfo->get_instances_of('qbank'));
        $newqbankcontextid = $newqbank->context->id;

        $newreferences = $DB->get_records('question_set_references', [
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'usingcontextid' => $newquiz->context->id,
        ]);
        $this->assertCount(2, $newreferences);

        // The restored bank's categories: the top category, and the ordinary category matched
        // by its stamp.
        $newtopcategory = question_get_top_category($newqbankcontextid, false);
        $this->assertNotFalse($newtopcategory);
        $newcategory = $DB->get_record('question_categories', [
            'contextid' => $newqbankcontextid,
            'stamp' => $category->stamp,
        ]);
        $this->assertNotFalse($newcategory);

        $bycategoryid = [];
        foreach ($newreferences as $reference) {
            $filtercondition = json_decode($reference->filtercondition, true);

            // The restore-only marker must never survive into restored data.
            $this->assertArrayNotHasKey(
                \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY,
                $filtercondition
            );

            // Whichever category the reference points at, its stored context must agree with
            // that category's real, current context, and the embedded 'cat' must match both.
            $catid = $filtercondition['filter']['category']['values'][0];
            $this->assertNotEquals(0, $catid, 'reference still points at the placeholder category id');
            $actualcategory = $DB->get_record('question_categories', ['id' => $catid]);
            $this->assertNotFalse($actualcategory, 'reference points at a non-existent category');
            $this->assertEquals($actualcategory->contextid, $reference->questionscontextid);
            $this->assertEquals("{$catid},{$actualcategory->contextid}", $filtercondition['cat']);

            $bycategoryid[$catid] = $filtercondition;
        }

        // Control case: the slot drawing from the ordinary category follows that category into
        // the relocated bank.
        $this->assertArrayHasKey($newcategory->id, $bycategoryid);
        $this->assertFalse($bycategoryid[$newcategory->id]['filter']['category']['filteroptions']['includesubcategories']);

        // Regression case: the slot drawing from the bank's TOP category (including
        // subcategories) must point at the restored bank's new top category - NOT at the quiz's
        // own top category, which is what an unresolved placeholder collapses onto and which
        // would leave the slot's "Configure question" picker empty.
        $this->assertArrayHasKey($newtopcategory->id, $bycategoryid);
        $this->assertTrue($bycategoryid[$newtopcategory->id]['filter']['category']['filteroptions']['includesubcategories']);
        $this->assertEquals($newqbankcontextid, $newtopcategory->contextid);

        // And the questions themselves must sit under that top category's tree in the restored
        // bank, so the random slot can actually find them.
        $questioncount = $DB->count_records_sql(
            "SELECT COUNT(*)
               FROM {question} q
               JOIN {question_versions} qv ON qv.questionid = q.id
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
              WHERE qc.contextid = ?",
            [$newqbankcontextid]
        );
        $this->assertEquals(3, $questioncount);
    }
}

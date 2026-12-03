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

namespace core_question;

use advanced_testcase;
use context_system;
use core_question\local\bank\question_version_status;
use core_question_generator;

/**
 * Unit tests for the {@see question_reference_manager} class.
 *
 * @package   core_question
 * @category  test
 * @copyright 2011 The Open University
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\core_question\question_reference_manager::class)]
final class question_reference_manager_test extends advanced_testcase {

    public function test_questions_with_references(): void {
        global $DB;
        $this->resetAfterTest();

        /** @var core_question_generator $questiongenerator */
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $systemcontext = context_system::instance();

        // Create three questions, each with three versions.
        // In each case, the third version is draft.
        $cat = $questiongenerator->create_question_category();
        $q1v1 = $questiongenerator->create_question('truefalse', null, ['name' => 'Q1V1', 'category' => $cat->id]);
        $q1v2 = $questiongenerator->update_question($q1v1, null, ['name' => 'Q1V2']);
        $q1v3 = $questiongenerator->update_question($q1v2, null,
                ['name' => 'Q1V3', 'status' => question_version_status::QUESTION_STATUS_DRAFT]);
        $q2v1 = $questiongenerator->create_question('truefalse', null, ['name' => 'Q2V1', 'category' => $cat->id]);
        $q2v2 = $questiongenerator->update_question($q2v1, null, ['name' => 'Q2V2']);
        $q2v3 = $questiongenerator->update_question($q2v2, null,
                ['name' => 'Q2V3', 'status' => question_version_status::QUESTION_STATUS_DRAFT]);
        $q3v1 = $questiongenerator->create_question('truefalse', null, ['name' => 'Q3V1', 'category' => $cat->id]);
        $q3v2 = $questiongenerator->update_question($q3v1, null, ['name' => 'Q3V2']);
        $q3v3 = $questiongenerator->update_question($q3v2, null,
                ['name' => 'Q3V3', 'status' => question_version_status::QUESTION_STATUS_DRAFT]);

        // Create specific references to Q2V1 and Q2V3.
        $DB->insert_record('question_references', ['usingcontextid' => $systemcontext->id,
                'component' => 'core_question', 'questionarea' => 'test', 'itemid' => 0,
                'questionbankentryid' => $q2v1->questionbankentryid, 'version' => 1]);
        $DB->insert_record('question_references', ['usingcontextid' => $systemcontext->id,
                'component' => 'core_question', 'questionarea' => 'test', 'itemid' => 1,
                'questionbankentryid' => $q2v1->questionbankentryid, 'version' => 3]);

        // Create an always-latest reference to Q3.
        $DB->insert_record('question_references', ['usingcontextid' => $systemcontext->id,
                'component' => 'core_question', 'questionarea' => 'test', 'itemid' => 2,
                'questionbankentryid' => $q3v1->questionbankentryid, 'version' => null]);

        // Verify which versions of Q1 are used.
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q1v1->id]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q1v2->id]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q1v3->id]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q1v1->id, $q1v2->id, $q1v3->id]));

        // Verify which versions of Q2 are used.
        $this->assertEqualsCanonicalizing([$q2v1->id],
                question_reference_manager::questions_with_references([$q2v1->id]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q2v2->id]));
        $this->assertEqualsCanonicalizing([$q2v3->id],
                question_reference_manager::questions_with_references([$q2v3->id]));
        $this->assertEqualsCanonicalizing([$q2v1->id, $q2v3->id],
                question_reference_manager::questions_with_references([$q2v1->id, $q2v2->id, $q2v3->id]));

        // Verify which versions of Q1 are used.
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q3v1->id]));
        $this->assertEqualsCanonicalizing([$q3v2->id],
                question_reference_manager::questions_with_references([$q3v2->id]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([$q3v3->id]));
        $this->assertEqualsCanonicalizing([$q3v2->id],
                question_reference_manager::questions_with_references([$q3v1->id, $q3v2->id, $q3v3->id]));

        // Do some combined queries.
        $this->assertEqualsCanonicalizing([$q2v1->id, $q2v3->id, $q3v2->id],
                question_reference_manager::questions_with_references([
                        $q1v1->id, $q1v2->id, $q1v3->id,
                        $q2v1->id, $q2v2->id, $q2v3->id,
                        $q3v1->id, $q3v2->id, $q3v3->id]));
        $this->assertEqualsCanonicalizing([$q2v1->id, $q2v3->id, $q3v2->id],
                question_reference_manager::questions_with_references([$q2v1->id, $q2v3->id, $q3v2->id]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([
                        $q1v1->id, $q1v2->id, $q1v3->id,
                        $q2v2->id,
                        $q3v1->id, $q3v3->id]));

        // Test some edge cases.
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([]));
        $this->assertEqualsCanonicalizing([],
                question_reference_manager::questions_with_references([-1]));

    }

    /**
     * Any question set references where questioncategoryid does not match filtercondition['cat'] should have the cat updated.
     *
     * @todo Deprecate in Moodle 6.0 (MDL-87844) for removal in 7.0 (MDL-87845).
     */
    public function test_fix_set_references_category_context(): void {
        global $DB;
        $this->resetAfterTest();

        $correctreference = (object) [
            'usingcontextid' => 1,
            'component' => 'core_question',
            'questionarea' => 'test',
            'itemid' => 1,
            'questionscontextid' => 2,
            'filtercondition' => json_encode(
                [
                    'filter' => [
                        'category' => [
                            'name' => 'category',
                            'jointype' => 1,
                            'values' => [1],
                            'filteroptions' => [
                                'includesubcategories' => 0,
                            ],
                        ],
                    ],
                    'cmid' => 1,
                    'courseid' => 1,
                    'cat' => '1,2',
                ],
            ),
        ];
        $correctreference->id = $DB->insert_record('question_set_references', $correctreference);

        $incorrectreference = (object) [
            'usingcontextid' => 1,
            'component' => 'core_question',
            'questionarea' => 'test',
            'itemid' => 2,
            'questionscontextid' => 4,
            'filtercondition' => json_encode(
                [
                    'filter' => [
                        'category' => [
                            'name' => 'category',
                            'jointype' => 1,
                            'values' => [6],
                            'filteroptions' => [
                                'includesubcategories' => 0,
                            ],
                        ],
                    ],
                    'cmid' => 1,
                    'courseid' => 1,
                    'cat' => '6,3',
                ],
            ),
        ];
        $incorrectreference->id = $DB->insert_record('question_set_references', $incorrectreference);

        $fixedcount = question_reference_manager::fix_set_references_category_context();

        $this->assertEquals(1, $fixedcount);

        $updatedcorrectrefrence = $DB->get_record('question_set_references', ['id' => $correctreference->id]);
        $this->assertEquals($correctreference, $updatedcorrectrefrence);

        $updatedincorrectrefrence = $DB->get_record('question_set_references', ['id' => $incorrectreference->id]);
        $this->assertEquals($incorrectreference->usingcontextid, $updatedincorrectrefrence->usingcontextid);
        $this->assertEquals($incorrectreference->questionscontextid, $updatedincorrectrefrence->questionscontextid);
        $filtercondition = json_decode($updatedincorrectrefrence->filtercondition, true);
        $this->assertEquals(
            implode(',', [$filtercondition['filter']['category']['values'][0], $updatedincorrectrefrence->questionscontextid]),
            $filtercondition['cat'],
        );
    }

    /**
     * A set reference whose questionscontextid and embedded filtercondition['cat'] already agree
     * with each other, but are both stale relative to question_categories.contextid, should still
     * be corrected by fix_stale_category_context() - this is the case
     * fix_set_references_category_context() cannot detect, because it only compares
     * a set reference's questionscontextid against its own filtercondition['cat'], not against
     * the category's actual current contextid.
     * @covers ::fix_stale_category_context
     */
    public function test_fix_stale_category_context(): void {
        global $DB;
        $this->resetAfterTest();

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $correctcategory = $questiongenerator->create_question_category();
        $movedcategory = $questiongenerator->create_question_category();

        // A reference that is already correct: questionscontextid matches the category's
        // current contextid, and so does the embedded filtercondition['cat'].
        $correctreference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $correctcategory->contextid,
            'filtercondition' => json_encode([
                'filter' => [
                    'category' => [
                        'name' => 'category',
                        'jointype' => 1,
                        'values' => [$correctcategory->id],
                        'filteroptions' => ['includesubcategories' => 0],
                    ],
                ],
                'cat' => "{$correctcategory->id},{$correctcategory->contextid}",
            ]),
        ];
        $correctreference->id = $DB->insert_record('question_set_references', $correctreference);

        // A reference that is internally self-consistent (questionscontextid agrees with its own
        // filtercondition['cat']) but both are stale: the category has since moved to a different
        // contextid than either of them records. fix_set_references_category_context() would not
        // detect this, since it only compares the two stored values against each other.
        $stalecontextid = $movedcategory->contextid + 1000; // Guaranteed to differ from the real one.
        $stalereference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 2,
            'questionscontextid' => $stalecontextid,
            'filtercondition' => json_encode([
                'filter' => [
                    'category' => [
                        'name' => 'category',
                        'jointype' => 1,
                        'values' => [$movedcategory->id],
                        'filteroptions' => ['includesubcategories' => 0],
                    ],
                ],
                'cat' => "{$movedcategory->id},{$stalecontextid}",
            ]),
        ];
        $stalereference->id = $DB->insert_record('question_set_references', $stalereference);

        // A legacy-format reference (pre-4.3 style, no 'filter' key) pointing at the same moved
        // category, to confirm the legacy conversion path is also corrected.
        $legacyreference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 3,
            'questionscontextid' => $stalecontextid,
            'filtercondition' => json_encode([
                'questioncategoryid' => $movedcategory->id,
                'includingsubcategories' => false,
            ]),
        ];
        $legacyreference->id = $DB->insert_record('question_set_references', $legacyreference);

        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(2, $fixedcount);

        // The already-correct reference must be left untouched.
        $updatedcorrect = $DB->get_record('question_set_references', ['id' => $correctreference->id]);
        $this->assertEquals($correctreference, $updatedcorrect);

        // The stale (but self-consistent) reference must now point at the category's real context.
        $updatedstale = $DB->get_record('question_set_references', ['id' => $stalereference->id]);
        $this->assertEquals($movedcategory->contextid, $updatedstale->questionscontextid);
        $stalefilter = json_decode($updatedstale->filtercondition, true);
        $this->assertEquals("{$movedcategory->id},{$movedcategory->contextid}", $stalefilter['cat']);

        // The legacy-format reference must also be corrected and converted.
        $updatedlegacy = $DB->get_record('question_set_references', ['id' => $legacyreference->id]);
        $this->assertEquals($movedcategory->contextid, $updatedlegacy->questionscontextid);
        $legacyfilter = json_decode($updatedlegacy->filtercondition, true);
        $this->assertEquals($movedcategory->id, $legacyfilter['filter']['category']['values'][0]);
        $this->assertEquals("{$movedcategory->id},{$movedcategory->contextid}", $legacyfilter['cat']);
    }

    /**
     * A set reference whose stored category id is the literal placeholder 0 - which can happen
     * when a category mapping (particularly a context's "top" category) has not been resolved
     * yet at the point the filter condition was written during a restore - must be recovered via
     * the reference's own usingcontextid, resolving to that context's top category, rather than
     * being treated as "no category present" and skipped.
     * @covers ::fix_stale_category_context
     */
    public function test_fix_stale_category_context_placeholder_zero(): void {
        global $DB;
        $this->resetAfterTest();

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $topcategory = question_get_top_category($category->contextid, true);

        $reference = (object) [
            'usingcontextid' => $category->contextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $category->contextid + 1000, // Deliberately wrong too.
            'filtercondition' => json_encode([
                'filter' => [
                    'category' => [
                        'name' => 'category',
                        'jointype' => 1,
                        'values' => [0],
                        'filteroptions' => ['includesubcategories' => true],
                    ],
                ],
                'cat' => "0,{$category->contextid}",
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(1, $fixedcount);

        $updated = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $this->assertEquals($topcategory->contextid, $updated->questionscontextid);
        $filter = json_decode($updated->filtercondition, true);
        $this->assertEquals($topcategory->id, $filter['filter']['category']['values'][0]);
        $this->assertEquals("{$topcategory->id},{$topcategory->contextid}", $filter['cat']);
    }

    /**
     * The $select/$params arguments to fix_stale_category_context() should scope which records
     * are checked, so callers (such as the restore step this was written for) can limit the
     * check to just the records relevant to them rather than scanning the whole table.
     * @covers ::fix_stale_category_context
     */
    public function test_fix_stale_category_context_scoped(): void {
        global $DB;
        $this->resetAfterTest();

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $stalecontextid = $category->contextid + 1000;

        $inscopereference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $stalecontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [$category->id], 'filteroptions' => ['includesubcategories' => 0]]],
                'cat' => "{$category->id},{$stalecontextid}",
            ]),
        ];
        $inscopereference->id = $DB->insert_record('question_set_references', $inscopereference);

        $outofscopereference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_someotherplugin',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $stalecontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [$category->id], 'filteroptions' => ['includesubcategories' => 0]]],
                'cat' => "{$category->id},{$stalecontextid}",
            ]),
        ];
        $outofscopereference->id = $DB->insert_record('question_set_references', $outofscopereference);

        $fixedcount = question_reference_manager::fix_stale_category_context(
            'component = :component',
            ['component' => 'mod_quiz']
        );
        $this->assertEquals(1, $fixedcount);

        $updatedinscope = $DB->get_record('question_set_references', ['id' => $inscopereference->id]);
        $this->assertEquals($category->contextid, $updatedinscope->questionscontextid);

        // The out-of-scope record must be left untouched, even though it also needed fixing.
        $updatedoutofscope = $DB->get_record('question_set_references', ['id' => $outofscopereference->id]);
        $this->assertEquals($stalecontextid, $updatedoutofscope->questionscontextid);
    }

    /**
     * A set reference whose stored filter condition has no 'cat' key at all (or a malformed one,
     * as produced by the pre-existing bug in fix_set_references_category_context() - see
     * MDL-89195, `explode(',', null)` on a row with no 'cat' key at all) must still be corrected
     * correctly. This method never reads the stored 'cat' value to decide anything - it derives
     * the category id from filter.category.values and looks up the category's real contextid
     * fresh from the database - it only ever writes 'cat', never parses it, so a row in this
     * known-bad shape should not behave any differently than a row with a normal 'cat' value.
     * @covers ::fix_stale_category_context
     */
    public function test_fix_stale_category_context_missing_cat_key(): void {
        global $DB;
        $this->resetAfterTest();

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $movedcategory = $questiongenerator->create_question_category();
        $stalecontextid = $movedcategory->contextid + 1000;

        $nocatkeyreference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $stalecontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [$movedcategory->id], 'filteroptions' => ['includesubcategories' => 0]]],
                // Deliberately no 'cat' key at all.
            ]),
        ];
        $nocatkeyreference->id = $DB->insert_record('question_set_references', $nocatkeyreference);

        $malformedcatreference = (object) [
            'usingcontextid' => 1,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 2,
            'questionscontextid' => $stalecontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [$movedcategory->id], 'filteroptions' => ['includesubcategories' => 0]]],
                // The malformed shape MDL-89195 describes fix_set_references_category_context()
                // producing: a leading comma with no category id before it.
                'cat' => ",{$stalecontextid}",
            ]),
        ];
        $malformedcatreference->id = $DB->insert_record('question_set_references', $malformedcatreference);

        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(2, $fixedcount);

        $updatednocatkey = $DB->get_record('question_set_references', ['id' => $nocatkeyreference->id]);
        $this->assertEquals($movedcategory->contextid, $updatednocatkey->questionscontextid);
        $nocatkeyfilter = json_decode($updatednocatkey->filtercondition, true);
        $this->assertEquals("{$movedcategory->id},{$movedcategory->contextid}", $nocatkeyfilter['cat']);

        $updatedmalformedcat = $DB->get_record('question_set_references', ['id' => $malformedcatreference->id]);
        $this->assertEquals($movedcategory->contextid, $updatedmalformedcat->questionscontextid);
        $malformedcatfilter = json_decode($updatedmalformedcat->filtercondition, true);
        $this->assertEquals("{$movedcategory->id},{$movedcategory->contextid}", $malformedcatfilter['cat']);
    }

    /**
     * Resolving a context's top category with $create=false must not insert anything, while the
     * write path (fix_stale_category_context) creates the missing top category when it needs
     * one. The CLI script's dry-run mode depends on the first guarantee.
     * @covers ::resolve_top_category_for_context
     * @covers ::fix_stale_category_context
     */
    public function test_resolve_top_category_for_context_create_flag(): void {
        global $DB;
        $this->resetAfterTest();

        // A page module has a module context but no question bank, so - unlike a quiz or a
        // qbank - nothing creates a top category for it.
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $contextid = \context_module::instance($page->cmid)->id;
        $this->assertEquals(
            0,
            $DB->count_records('question_categories', ['contextid' => $contextid]),
            'Test premise: the context should start with no question categories.'
        );

        $this->assertTrue(question_reference_manager::is_existing_module_context($contextid));

        // Read-only lookup: nothing to return, and nothing inserted.
        $this->assertNull(question_reference_manager::resolve_top_category_for_context($contextid, false));
        $this->assertEquals(0, $DB->count_records('question_categories', ['contextid' => $contextid]));

        // A placeholder reference for that context is repaired by the write path, which creates
        // the top category it needs.
        $reference = (object) [
            'usingcontextid' => $contextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $contextid + 1000,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [0], 'filteroptions' => ['includesubcategories' => true]]],
                'cat' => "0,{$contextid}",
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $this->assertEquals(1, question_reference_manager::fix_stale_category_context());

        $topcategories = $DB->get_records('question_categories', ['contextid' => $contextid, 'parent' => 0]);
        $this->assertCount(1, $topcategories);
        $top = reset($topcategories);
        $updated = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $this->assertEquals($contextid, $updated->questionscontextid);
        $filter = json_decode($updated->filtercondition, true);
        $this->assertEquals($top->id, $filter['filter']['category']['values'][0]);
        $this->assertEquals("{$top->id},{$contextid}", $filter['cat']);
    }

    /**
     * A placeholder reference whose usingcontextid no longer identifies an existing context
     * (a "dangling" context id, as can occur on a damaged site) must be skipped safely, not
     * throw.
     * @covers ::fix_stale_category_context
     * @covers ::resolve_top_category_for_context
     */
    public function test_fix_stale_category_context_dangling_context(): void {
        global $DB;
        $this->resetAfterTest();

        $danglingcontextid = $DB->get_field_sql('SELECT MAX(id) + 1000 FROM {context}');

        $reference = (object) [
            'usingcontextid' => $danglingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $danglingcontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [0], 'filteroptions' => ['includesubcategories' => true]]],
                'cat' => "0,{$danglingcontextid}",
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(0, $fixedcount);

        $unchanged = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $this->assertEquals($danglingcontextid, $unchanged->questionscontextid);
    }

    /**
     * A placeholder reference whose usingcontextid identifies a real, existing context that is
     * NOT a module-level context (e.g. a course context) must be skipped safely, not throw
     * "Attempt to read property on bool" from treating question_get_top_category()'s false
     * return value as an object.
     * @covers ::fix_stale_category_context
     * @covers ::resolve_top_category_for_context
     */
    public function test_fix_stale_category_context_non_module_context(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $coursecontextid = \context_course::instance($course->id)->id;

        $reference = (object) [
            'usingcontextid' => $coursecontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $coursecontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [0], 'filteroptions' => ['includesubcategories' => true]]],
                'cat' => "0,{$coursecontextid}",
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(0, $fixedcount);

        $unchanged = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $this->assertEquals($coursecontextid, $unchanged->questionscontextid);
    }

    /**
     * A marker recording an original category id whose mapping has since been resolved must be
     * applied to the placeholder reference and removed, so the subsequent
     * fix_stale_category_context() pass syncs the context from the RESOLVED category - even when
     * that category lives in a different context than the using context. This is the "any
     * category in this course" restore case: an old course-context top category is relocated
     * into a shared question bank, and the reference must follow it there rather than collapse
     * onto the using context's own (typically empty) top category.
     * @covers ::resolve_unmapped_category_markers
     * @covers ::fix_stale_category_context
     */
    public function test_resolve_unmapped_category_markers_resolved(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        // The context the reference is USING (a quiz-like module context)...
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $usingcontextid = \context_module::instance($quiz->cmid)->id;
        // ...and the relocated bank context the reference should end up pointing at.
        $qbank = $this->getDataGenerator()->get_plugin_generator('mod_qbank')->create_instance(
            ['course' => $course->id]
        );
        $bankcontextid = \context_module::instance($qbank->cmid)->id;
        $banktop = question_get_top_category($bankcontextid, true);

        $oldcategoryid = 12345;
        $reference = (object) [
            'usingcontextid' => $usingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $usingcontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [0], 'filteroptions' => ['includesubcategories' => true]]],
                'cat' => "0,{$usingcontextid}",
                \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY => $oldcategoryid,
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $updated = question_reference_manager::resolve_unmapped_category_markers(
            $DB->get_records('question_set_references'),
            fn($originalid) => $originalid == $oldcategoryid ? $banktop->id : false
        );
        $this->assertEquals(1, $updated);

        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(1, $fixedcount);

        $final = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $filter = json_decode($final->filtercondition, true);
        $this->assertEquals($banktop->id, $filter['filter']['category']['values'][0]);
        $this->assertEquals("{$banktop->id},{$bankcontextid}", $filter['cat']);
        $this->assertEquals($bankcontextid, $final->questionscontextid);
        $this->assertArrayNotHasKey(
            \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY,
            $filter
        );
        $this->assertTrue($filter['filter']['category']['filteroptions']['includesubcategories']);
    }

    /**
     * A marker whose mapping is STILL unresolved must be removed while leaving the placeholder
     * category id 0 in place, so fix_stale_category_context()'s using-context top category
     * fallback applies exactly as it did before markers existed.
     * @covers ::resolve_unmapped_category_markers
     * @covers ::fix_stale_category_context
     */
    public function test_resolve_unmapped_category_markers_unresolved(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $usingcontextid = \context_module::instance($quiz->cmid)->id;

        $reference = (object) [
            'usingcontextid' => $usingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $usingcontextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [0], 'filteroptions' => ['includesubcategories' => true]]],
                'cat' => "0,{$usingcontextid}",
                \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY => 12345,
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $updated = question_reference_manager::resolve_unmapped_category_markers(
            $DB->get_records('question_set_references'),
            fn($originalid) => false
        );
        $this->assertEquals(1, $updated);

        $markerrow = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $markerfilter = json_decode($markerrow->filtercondition, true);
        $this->assertArrayNotHasKey(
            \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY,
            $markerfilter
        );
        $this->assertEquals(0, $markerfilter['filter']['category']['values'][0]);

        // The placeholder now falls back to the using context's own top category, as before.
        $fixedcount = question_reference_manager::fix_stale_category_context();
        $this->assertEquals(1, $fixedcount);

        $usingtop = question_get_top_category($usingcontextid, true);
        $final = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $filter = json_decode($final->filtercondition, true);
        $this->assertEquals($usingtop->id, $filter['filter']['category']['values'][0]);
        $this->assertEquals($usingcontextid, $final->questionscontextid);
    }

    /**
     * Records without a marker must be ignored entirely by resolve_unmapped_category_markers:
     * the mapping resolver must not be called for them and the stored row must not be touched.
     * @covers ::resolve_unmapped_category_markers
     */
    public function test_resolve_unmapped_category_markers_no_marker(): void {
        global $DB;
        $this->resetAfterTest();

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();

        $reference = (object) [
            'usingcontextid' => $category->contextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $category->contextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [$category->id], 'filteroptions' => ['includesubcategories' => false]]],
                'cat' => "{$category->id},{$category->contextid}",
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $resolvercalled = false;
        $updated = question_reference_manager::resolve_unmapped_category_markers(
            $DB->get_records('question_set_references'),
            function ($originalid) use (&$resolvercalled) {
                $resolvercalled = true;
                return false;
            }
        );
        $this->assertEquals(0, $updated);
        $this->assertFalse($resolvercalled);
        $this->assertEquals(
            $reference->filtercondition,
            $DB->get_field('question_set_references', 'filtercondition', ['id' => $reference->id])
        );
    }

    /**
     * A row whose questionscontextid already agrees with the category's authoritative context
     * but whose embedded 'cat' value is stale (e.g. left behind as the restore placeholder
     * "0,<ctx>" when a later restore step could only resolve the filter's category value) must
     * still be corrected: the question bank view parses 'cat' directly and rejects a category
     * id of 0 with invalidcategoryeditq.
     * @covers ::fix_stale_category_context
     */
    public function test_fix_stale_category_context_stale_cat_key(): void {
        global $DB;
        $this->resetAfterTest();

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();

        $reference = (object) [
            'usingcontextid' => $category->contextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
            'questionscontextid' => $category->contextid,
            'filtercondition' => json_encode([
                'filter' => ['category' => ['name' => 'category', 'jointype' => 1,
                    'values' => [$category->id], 'filteroptions' => ['includesubcategories' => true]]],
                'cat' => "0,{$category->contextid}",
            ]),
        ];
        $reference->id = $DB->insert_record('question_set_references', $reference);

        $this->assertEquals(1, question_reference_manager::fix_stale_category_context());

        $updated = $DB->get_record('question_set_references', ['id' => $reference->id]);
        $filter = json_decode($updated->filtercondition, true);
        $this->assertEquals("{$category->id},{$category->contextid}", $filter['cat']);
        $this->assertEquals($category->contextid, $updated->questionscontextid);
        $this->assertEquals($category->id, $filter['filter']['category']['values'][0]);
    }

    /**
     * A placeholder reference whose recorded questionscontextid is a COURSE context (an old
     * course-context bank, "any category in this course" in Moodle 4.x) must resolve to the top
     * category of the course's system-type shared question bank - the same deterministic helper
     * choice the restore made when relocating the bank - and NOT to the using context's own top.
     * @covers ::resolve_placeholder_top_category
     */
    public function test_resolve_placeholder_top_category_course_context(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $usingcontextid = \context_module::instance($quiz->cmid)->id;
        $coursecontextid = \context_course::instance($course->id)->id;
        $bank = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
        $banktop = question_get_top_category($bank->context->id, true);
        // The using context also has a top category, which must NOT be picked.
        $usingtop = question_get_top_category($usingcontextid, true);

        $set = (object) [
            'usingcontextid' => $usingcontextid,
            'questionscontextid' => $coursecontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
        ];

        $resolution = question_reference_manager::resolve_placeholder_top_category($set, false);
        $this->assertNull($resolution['blocker']);
        $this->assertNotNull($resolution['top']);
        $this->assertEquals($banktop->id, $resolution['top']->id);
        $this->assertEquals($bank->context->id, $resolution['contextid']);
        $this->assertNotEquals($usingtop->id, $resolution['top']->id);
    }

    /**
     * A placeholder reference whose recorded questionscontextid is a MODULE context must resolve
     * to that context's top category - both when it is the using context itself (an old
     * "any category of this quiz" reference) and when it is a different shared bank.
     * @covers ::resolve_placeholder_top_category
     */
    public function test_resolve_placeholder_top_category_module_context(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $usingcontextid = \context_module::instance($quiz->cmid)->id;
        $usingtop = question_get_top_category($usingcontextid, true);
        $otherbank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $othercontextid = \context_module::instance($otherbank->cmid)->id;
        $othertop = question_get_top_category($othercontextid, true);

        $ownset = (object) [
            'usingcontextid' => $usingcontextid,
            'questionscontextid' => $usingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
        ];
        $resolution = question_reference_manager::resolve_placeholder_top_category($ownset, false);
        $this->assertNull($resolution['blocker']);
        $this->assertEquals($usingtop->id, $resolution['top']->id);
        $this->assertEquals($usingcontextid, $resolution['contextid']);

        $otherset = (object) [
            'usingcontextid' => $usingcontextid,
            'questionscontextid' => $othercontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 2,
        ];
        $resolution = question_reference_manager::resolve_placeholder_top_category($otherset, false);
        $this->assertNull($resolution['blocker']);
        $this->assertEquals($othertop->id, $resolution['top']->id);
        $this->assertEquals($othercontextid, $resolution['contextid']);
    }

    /**
     * When the questionscontextid is a course context but the course has no system-type shared
     * bank (e.g. it was deleted after the restore), the record must be reported as unresolvable
     * and NO bank may be created - not even on the apply path ($create = true).
     * @covers ::resolve_placeholder_top_category
     */
    public function test_resolve_placeholder_top_category_no_system_bank(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $set = (object) [
            'usingcontextid' => \context_module::instance($quiz->cmid)->id,
            'questionscontextid' => \context_course::instance($course->id)->id,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
        ];

        foreach ([false, true] as $create) {
            $resolution = question_reference_manager::resolve_placeholder_top_category($set, $create);
            $this->assertEquals('nosystembank', $resolution['blocker']);
            $this->assertNull($resolution['top']);
            $this->assertNull($resolution['contextid']);
        }
        $this->assertEquals(
            0,
            $DB->count_records('qbank', ['course' => $course->id]),
            'A repair must never invent a shared question bank'
        );
    }

    /**
     * A missing or dangling questionscontextid falls back to the using context's top category
     * (the historical behaviour); when neither context is usable, the record is reported as
     * unresolvable instead of throwing.
     * @covers ::resolve_placeholder_top_category
     */
    public function test_resolve_placeholder_top_category_invalid_contexts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $usingcontextid = \context_module::instance($quiz->cmid)->id;
        $danglingcontextid = $DB->get_field_sql('SELECT MAX(id) + 1000 FROM {context}');

        $fallbackset = (object) [
            'usingcontextid' => $usingcontextid,
            'questionscontextid' => $danglingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 1,
        ];
        $resolution = question_reference_manager::resolve_placeholder_top_category($fallbackset, true);
        $this->assertNull($resolution['blocker']);
        $this->assertNotNull($resolution['top']);
        $this->assertEquals($usingcontextid, $resolution['top']->contextid);

        $unresolvableset = (object) [
            'usingcontextid' => 0,
            'questionscontextid' => $danglingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => 2,
        ];
        $resolution = question_reference_manager::resolve_placeholder_top_category($unresolvableset, true);
        $this->assertEquals('novalidcontext', $resolution['blocker']);
        $this->assertNull($resolution['top']);
    }
}

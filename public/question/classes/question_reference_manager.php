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

use core_question\local\bank\question_version_status;

/**
 * This class should provide an API for managing question_references.
 *
 * Unfortunately, question_references were introduced in the DB structure
 * without an nice API. This class is being added later, and is currently
 * terribly incomplete, but hopefully it can be improved in time.
 *
 * @package    core_question
 * @copyright  2023 The Open University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_reference_manager {
    /**
     * Return a list of those questions from the list passed in, which are referenced.
     *
     * A question is referenced if either:
     * - There is a question_reference pointing at exactly that version of that question; or
     * - There is an 'always latest' reference, and the question id is the latest non-draft version
     *   of that question_bank_entry.
     *
     * @param array $questionids a list of question ids to check.
     * @return array a list of the question ids from the input array which are referenced.
     */
    public static function questions_with_references(array $questionids): array {
        global $DB;

        if (empty($questionids)) {
            return [];
        }

        [$qidtest, $params] = $DB->get_in_or_equal($questionids, SQL_PARAMS_NAMED, 'outerqid');
        [$lqidtest, $lparams] = $DB->get_in_or_equal($questionids, SQL_PARAMS_NAMED, 'innerqid');

        return $DB->get_fieldset_sql("
            SELECT qv.questionid

              FROM {question_versions} qv

         -- This is a performant to get the latest non-draft version for each
         -- question_bank_entry that relates to one of our questionids.
         LEFT JOIN (
                       SELECT lqv.questionbankentryid,
                              MAX(lv.version) AS latestusableversion
                         FROM {question_versions} lqv
                         JOIN {question_versions} lv ON lv.questionbankentryid = lqv.questionbankentryid
                        WHERE lqv.questionid $lqidtest
                          AND lv.status <> :draft
                     GROUP BY lqv.questionbankentryid
                   ) latestversions ON latestversions.questionbankentryid = qv.questionbankentryid

              JOIN {question_references} qr ON qr.questionbankentryid = qv.questionbankentryid
                       AND (qr.version = qv.version OR qr.version IS NULL AND qv.version = latestversions.latestusableversion)

             WHERE qv.questionid $qidtest
            ", array_merge($params, $lparams, ['draft' => question_version_status::QUESTION_STATUS_DRAFT]));
    }

    /**
     * This will transform set reference filter conditions to use the new filter structure.
     *
     * Previously filterconditions had questioncategoryid, includesubcategories and tags options.
     * These have been replaced by the new category and tags filters. This function convers the old
     * pre-4.3 filter condition structure to the new one.
     *
     * @param array $filtercondition Pre-4.3 filter condition.
     * @param bool $maptags Map tags to tags with the same name, creating them if necessary. If not, just convert existing IDs to
     *     the new structure.
     * @return array Post-4.3 filter condition.
     */
    public static function convert_legacy_set_reference_filter_condition(array $filtercondition, bool $maptags = true): array {
        global $DB;
        if (!isset($filtercondition['filter'])) {
            $filtercondition['filter'] = [];

            // Question category filter.
            if (isset($filtercondition['questioncategoryid'])) {
                $filtercondition['filter']['category'] = [
                    'jointype' => \qbank_managecategories\category_condition::JOINTYPE_DEFAULT,
                    'values' => [$filtercondition['questioncategoryid']],
                    'filteroptions' => ['includesubcategories' => $filtercondition['includingsubcategories']],
                ];
            }

            // Tag filters.
            if (isset($filtercondition['tags'])) {
                // Get the names of the tags in the condition. Find or create corresponding tags,
                // and set their ids in the new condition.
                if ($maptags) {
                    $oldtags = array_map(fn($oldtag) => explode(',', $oldtag)[1], $filtercondition['tags']);
                    $questiontagcollid = \core_tag_area::get_collection('core_question', 'question');
                    $newtags = \core_tag_tag::create_if_missing($questiontagcollid, $oldtags);
                    $newtagids = array_map(fn($newtag) => $newtag->id, $newtags);
                } else {
                    $newtagids = array_map(fn($oldtag) => explode(',', $oldtag)[0], $filtercondition['tags']);
                }

                $filtercondition['filter']['qtagids'] = [
                    'jointype' => \qbank_tagquestion\tag_condition::JOINTYPE_DEFAULT,
                    'values' => array_values($newtagids),
                ];
                unset($filtercondition['tags']);
            }
            // Add additional default properties to the filtercondition.
            if (isset($filtercondition['questioncategoryid'])) {
                $category = $DB->get_record('question_categories', ['id' => $filtercondition['questioncategoryid']]);
                if ($category) {
                    $filtercondition['cat'] = "{$category->id},{$category->contextid}";
                } else {
                    $filtercondition['cat'] = '';
                }
            }
            $filtercondition['tabname'] = 'questions';
            $filtercondition['qpage'] = 0;
            $filtercondition['qperpage'] = 100;
            $filtercondition['jointype'] = \core\output\datafilter::JOINTYPE_ALL;
            unset($filtercondition['questioncategoryid']);
            unset($filtercondition['includingsubcategories']);
        } else if (isset($filtercondition['filter']['category']['includesubcategories'])) {
            $filtercondition['filter']['category']['filteroptions'] =
                ['includesubcategories' => $filtercondition['filter']['category']['includesubcategories']];
            unset($filtercondition['filter']['category']['includesubcategories']);
        }
        return $filtercondition;
    }

    /**
     * Ensure consistency of filter 'cat' parameter and questioncontextid in all set references.
     *
     * Some set references may have been moved to a different context, but the filter condition not updated with the context ID.
     * Since the filter condition is JSON-encoded, we have to check each set reference record for inconsistencies.
     *
     * This is used in a CLI script to fix bad data due to MDL-86691.
     *
     * @return int The number of records that were updated.
     * @todo Deprecate in Moodle 6.0 (MDL-87844) for removal in 7.0 (MDL-87845).
     */
    public static function fix_set_references_category_context(): int {
        global $DB;
        $updates = 0;
        $sets = $DB->get_recordset('question_set_references');
        foreach ($sets as $set) {
            $filtercondition = json_decode($set->filtercondition, true);
            [$catid, $catcontext] = explode(',', $filtercondition['cat']);
            if ($catcontext != $set->questionscontextid) {
                $filtercondition['cat'] = implode(',', [$catid, $set->questionscontextid]);
                $set->filtercondition = json_encode($filtercondition);
                $DB->update_record('question_set_references', $set);
                $updates++;
            }
        }
        $sets->close();
        return $updates;
    }

    /**
     * Ensure consistency of filter 'cat' parameter and questionscontextid against the CURRENT,
     * authoritative contextid of the question category each set reference actually points at.
     *
     * @param string $select Optional SQL WHERE clause (without the "WHERE" keyword) to restrict
     *     which question_set_references rows are checked, for example to scope this to a single
     *     component/questionarea or a specific set of usingcontextid values. Empty string (the
     *     default) checks every row in the table.
     * @param array $params Query parameters for placeholders used in $select.
     * @return int The number of records that were updated.
     */
    public static function fix_stale_category_context(string $select = '', array $params = []): int {
        global $DB;
        $updates = 0;
        $sets = $DB->get_recordset_select('question_set_references', $select, $params);
        foreach ($sets as $set) {
            if (self::fix_stale_category_context_for_reference($set)) {
                $updates++;
            }
        }
        $sets->close();
        return $updates;
    }

    /**
     * Resolve restore-time markers recording an original question category id whose restore id
     * mapping did not exist yet when the filter condition was first written.
     *
     * \qbank_managecategories\category_condition::restore_filtercondition() leaves such a
     * reference pointing at the placeholder category id 0 and records the original id under
     * \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY. This happens for
     * parentless "top" categories, whose final id is only assigned later in the restore, in
     * restore_move_module_questions_categories(). Once every category relocation/merge has run,
     * this method applies the now-complete mapping and removes the marker - call it from the
     * restore's final task (see restore_fix_question_set_references_context) before
     * {@see self::fix_stale_category_context()}, which then syncs questionscontextid and the
     * embedded 'cat' value with the resolved category's authoritative context.
     *
     * Records whose marker still cannot be resolved are left pointing at the placeholder id (the
     * marker is removed regardless), so fix_stale_category_context()'s using-context fallback
     * applies to them afterwards.
     *
     * @param iterable $sets question_set_references records to check.
     * @param callable $mappingresolver Callback which takes the original category id and returns
     *     the mapped new id, or a falsy value while it remains unresolved. A restore step passes
     *     a lookup against the restore's id mappings
     *     (restore_dbops::get_backup_ids_record(..., 'question_category', ...)).
     * @return int The number of records that were updated.
     */
    public static function resolve_unmapped_category_markers(iterable $sets, callable $mappingresolver): int {
        global $DB;
        $markerkey = \qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY;
        $updates = 0;
        foreach ($sets as $set) {
            $filtercondition = json_decode($set->filtercondition, true);
            if (!is_array($filtercondition) || !array_key_exists($markerkey, $filtercondition)) {
                continue;
            }
            $oldcategoryid = $filtercondition[$markerkey];
            unset($filtercondition[$markerkey]);
            $newcategoryid = (int) $mappingresolver($oldcategoryid);
            if ($newcategoryid && isset($filtercondition['filter']['category']['values'][0])) {
                $filtercondition['filter']['category']['values'][0] = $newcategoryid;
            }
            $set->filtercondition = json_encode($filtercondition);
            $DB->update_record('question_set_references', $set);
            $updates++;
        }
        return $updates;
    }

    /**
     * Resolve the intended top category for a set reference whose filter condition still carries
     * the placeholder category id 0, for retroactive repair of restores performed before the
     * restore-time fix existed (see
     * question/cli/fix_stale_set_reference_category_context.php).
     *
     * The stored questionscontextid records the context the ORIGINAL (pre-restore) reference
     * pointed at, which is what discriminates the placeholder's meaning:
     * - CONTEXT_COURSE: the original drew from a course-context bank ("any category in this
     *   course" in Moodle 4.x). Course contexts hold no banks on this branch; restore relocates
     *   such a bank into the course's default system-type shared question bank, so the intended
     *   target is that bank's top category. A bank is never created here: a repair tool should
     *   not invent modules, and a missing bank makes the record unresolvable instead.
     * - CONTEXT_MODULE: the original drew from that module's bank - either the using context's
     *   own bank ("any category of this quiz") or a different shared bank - so the target is
     *   that context's top category.
     * - missing/invalid, or any other level: fall back to the using context's top category,
     *   which is the historical behaviour.
     *
     * This is deliberately NOT used by the restore path: during a restore the placeholder is
     * resolved through the recorded original category id instead
     * (see {@see self::resolve_unmapped_category_markers()}), which is exact rather than
     * inferred, so restore behaviour is unaffected by this method.
     *
     * @param \stdClass $set A question_set_references record carrying the placeholder id.
     * @param bool $create Whether the target context's top category may be created if it does
     *     not exist yet. Pass false for a read-only preview (dry run), true for the apply step.
     * @return array With keys:
     *     'top' => ?\stdClass the resolved top category, or null when it does not exist yet
     *         (and $create is false) or resolution is blocked;
     *     'contextid' => ?int the context the top category belongs (or would belong) to;
     *     'blocker' => ?string a short machine-readable reason ('coursedeleted',
     *         'nosystembank', 'novalidcontext') when resolution is impossible even with
     *         $create true, otherwise null.
     */
    public static function resolve_placeholder_top_category(\stdClass $set, bool $create): array {
        $qctxid = (int) ($set->questionscontextid ?? 0);
        $qcontext = $qctxid ? \core\context::instance_by_id($qctxid, IGNORE_MISSING) : false;

        if ($qcontext && $qcontext->contextlevel === CONTEXT_COURSE) {
            $course = get_course($qcontext->instanceid);
            if (!$course) {
                return ['top' => null, 'contextid' => null, 'blocker' => 'coursedeleted'];
            }
            // The same helper - and so the same deterministic default instance - that the
            // restore used when it relocated the old course-context bank. Never create here.
            $bank = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type(
                $course,
                false
            );
            if (!$bank) {
                return ['top' => null, 'contextid' => null, 'blocker' => 'nosystembank'];
            }
            return [
                'top' => self::resolve_top_category_for_context($bank->context->id, $create),
                'contextid' => (int) $bank->context->id,
                'blocker' => null,
            ];
        }

        if ($qcontext && $qcontext->contextlevel === CONTEXT_MODULE) {
            return [
                'top' => self::resolve_top_category_for_context($qctxid, $create),
                'contextid' => $qctxid,
                'blocker' => null,
            ];
        }

        // Missing or unusable questionscontextid: the historical using-context fallback.
        if (!empty($set->usingcontextid) && self::is_existing_module_context((int) $set->usingcontextid)) {
            $usingctxid = (int) $set->usingcontextid;
            return [
                'top' => self::resolve_top_category_for_context($usingctxid, $create),
                'contextid' => $usingctxid,
                'blocker' => null,
            ];
        }
        return ['top' => null, 'contextid' => null, 'blocker' => 'novalidcontext'];
    }

    /**
     * Whether a context id, as read from stored data, identifies an existing module context.
     *
     * Only a module context can have a question bank top category. The id is not assumed to be
     * valid: the context row may be gone, or it may be a different level entirely.
     *
     * @param int $contextid
     * @return bool
     */
    public static function is_existing_module_context(int $contextid): bool {
        $context = \core\context::instance_by_id($contextid, IGNORE_MISSING);
        return $context && $context->contextlevel === CONTEXT_MODULE;
    }

    /**
     * Resolve the top category for a context, safely.
     *
     * question_get_top_category() assumes its $contextid argument is a real, existing,
     * CONTEXT_MODULE-level context - it throws if the context row is gone, and returns false
     * (not an exception) for any non-module context, which a naive caller can easily turn into a
     * fatal "Attempt to read property on bool" by accessing ->id on the result. Both states are
     * reachable here: usingcontextid on a question_set_references row is not guaranteed to still
     * point at a context that exists, or at a module-level one, particularly on a site with the
     * kind of pre-existing data corruption this class exists to repair.
     *
     * @param int $contextid A context id, as read from stored data - not assumed to be valid.
     * @param bool $create Passed through to question_get_top_category(). Pass false to guarantee
     *     this is read-only (no question_categories row will be inserted as a side effect).
     * @return \stdClass|null The top category, or null if $contextid does not identify an
     *     existing, module-level context (see {@see is_existing_module_context()}), or - when
     *     $create is false - if no top category exists for it yet.
     */
    public static function resolve_top_category_for_context(int $contextid, bool $create): ?\stdClass {
        if (!self::is_existing_module_context($contextid)) {
            return null;
        }
        $topcategory = question_get_top_category($contextid, $create);
        return $topcategory ?: null;
    }

    /**
     * Correct a single question_set_references row's questionscontextid and embedded
     * filtercondition['cat'] value, if they disagree with the current, authoritative contextid
     * of the question category the reference's filter condition actually points at.
     *
     * @param \stdClass $set A record from the question_set_references table.
     * @return bool True if the record was stale and has been corrected, false if it was already
     *     consistent, or could not be checked (for example because its filter condition could not
     *     be parsed, the category it refers to no longer exists, or - for a placeholder category
     *     id of 0 - its usingcontextid is not an existing module context).
     */
    protected static function fix_stale_category_context_for_reference(\stdClass $set): bool {
        global $DB;

        $filtercondition = json_decode($set->filtercondition, true);
        if (!is_array($filtercondition)) {
            return false;
        }
        if (!array_key_exists('filter', $filtercondition)) {
            $filtercondition = self::convert_legacy_set_reference_filter_condition($filtercondition);
        }

        $catid = $filtercondition['filter']['category']['values'][0] ?? null;
        if ($catid === null) {
            return false;
        }

        $catidwasplaceholder = ((int) $catid === 0);
        if ($catidwasplaceholder) {
            if (empty($set->usingcontextid)) {
                return false;
            }
            // This is the write path, so creating the context's top category if it does not
            // exist yet is intended here.
            $topcategory = self::resolve_top_category_for_context((int) $set->usingcontextid, true);
            if (!$topcategory) {
                // Usingcontextid does not identify an existing, module-level context, so there
                // is nothing safe to substitute. Leave the record alone.
                return false;
            }
            $catid = $topcategory->id;
        }

        $category = $DB->get_record('question_categories', ['id' => $catid]);
        if (!$category) {
            return false;
        }

        $authoritativecontextid = (int) $category->contextid;
        $expectedcat = "{$catid},{$authoritativecontextid}";
        // A stored 'cat' that disagrees with the category id and its authoritative context is
        // stale in its own right - e.g. left behind as the restore placeholder "0,<ctx>" when a
        // later step could only resolve the filter's category value - and must be synced even
        // when questionscontextid already matches, since the question bank view parses 'cat'
        // directly and rejects a category id of 0.
        $catstale = array_key_exists('cat', $filtercondition) && (string) $filtercondition['cat'] !== $expectedcat;
        if (!$catidwasplaceholder && !$catstale && (int) $set->questionscontextid === $authoritativecontextid) {
            return false;
        }

        // Cast to int: the id may come from a DB record (string under some drivers) or from
        // stored JSON of either type; restored/added rows always store an int here.
        $filtercondition['filter']['category']['values'][0] = (int) $catid;
        $filtercondition['cat'] = $expectedcat;
        // Defensive hygiene: a restore-time unmapped-category marker left behind by an
        // interrupted restore is meaningless outside the restore that wrote it.
        unset($filtercondition[\qbank_managecategories\category_condition::UNMAPPED_CATEGORYID_KEY]);
        $set->questionscontextid = $authoritativecontextid;
        $set->filtercondition = json_encode($filtercondition);
        $DB->update_record('question_set_references', $set);
        return true;
    }
}

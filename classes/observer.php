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

namespace availability_competency;

/**
 * Observers of core competency events, registered in db/events.php.
 *
 * The cleanup after a competency is deleted is adapted from the cleanup after a cohort is deleted in
 * availability_cohort by moodle-an-hochschulen e.V., whose copyright line is kept below.
 *
 * @package    availability_competency
 * @copyright 2026 Anderson Blaine (anderson@blaine.com.br)
 * @copyright 2026 Alexander Bias <bias@alexanderbias.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Queues the removal of the conditions on a deleted competency that can never be met again, if enabled.
     *
     * Nobody counts as proficient in a deleted competency, so a condition requiring proficiency in it could
     * never be met again ({@see self::remove_competencies_from_tree()} has the exact rule). Core fires this event
     * once per removed competency, after the deletion is committed, including the competency's descendants and
     * every competency of a deleted framework. The removal scans every activity and section of the site, so
     * it runs in an ad hoc task rather than in the request that deleted the competency, and the first task
     * to run cleans up after every deletion still waiting in the queue.
     *
     * @param \core\event\competency_deleted $event The competency_deleted event.
     * @return void
     */
    public static function competency_deleted(\core\event\competency_deleted $event): void {
        // The cleanup is opt-in; the setting defaults to off.
        if (!get_config('availability_competency', 'cleanuponcompetencydeletion')) {
            return;
        }

        $task = new task\remove_deleted_competency();
        $task->set_custom_data(['competencyid' => (int)$event->objectid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Observer for the competency_evidence_created event.
     *
     * Adding evidence is how core writes every rating, in a course and site-wide alike, so the
     * ratings the condition has read during this request are dropped to let a rating given earlier
     * in the same request unlock the item straight away. Refreshing on this event follows
     * availability_competencies by ssystems GmbH.
     *
     * @param \core\event\competency_evidence_created $event The competency_evidence_created event.
     * @return void
     */
    public static function competency_evidence_created(\core\event\competency_evidence_created $event): void {
        condition::wipe_static_cache();
    }

    /**
     * Removes the conditions on deleted competencies that can never be met again, in all course modules and sections.
     *
     * Run by {@see task\remove_deleted_competency}, which logs what this returns.
     *
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @return array One object per item changed: table ('course_modules' or 'course_sections'), id, courseid,
     *     before (the previous availability JSON) and after (the new JSON, or null when no restriction is left).
     */
    public static function remove_competencies_from_availability(array $competencyids): array {
        global $DB;

        $changes = [];

        $transaction = $DB->start_delegated_transaction();

        // The LIKE only narrows the candidates; the tree walk decides by condition type and competency ID. The order
        // makes two cleanups running at once lock the items one after the other instead of deadlocking.
        foreach (['course_modules', 'course_sections'] as $table) {
            $select = $DB->sql_like('availability', '?');
            $recordset = $DB->get_recordset_select(
                $table,
                $select,
                ['%"competency"%'],
                'id',
                'id, course AS courseid, availability'
            );

            foreach ($recordset as $record) {
                $change = self::remove_competencies_from_item($table, $record, $competencyids);
                if ($change !== null) {
                    $changes[] = $change;
                }
            }
            $recordset->close();
        }

        $transaction->allow_commit();

        // As after core's restore, clearing is enough: modinfo is rebuilt on its next read.
        foreach (array_unique(array_column($changes, 'courseid')) as $courseid) {
            rebuild_course_cache($courseid, true);
        }

        return $changes;
    }

    /**
     * Removes the conditions from one item, working from the restriction it holds now rather than from the scan's.
     *
     * @param string $table The item's table, 'course_modules' or 'course_sections'.
     * @param \stdClass $record The item as the scan read it: id, courseid and availability.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @return \stdClass|null The change, as remove_competencies_from_availability() returns it, or null when the
     *     item needs none.
     */
    protected static function remove_competencies_from_item(string $table, \stdClass $record, array $competencyids): ?\stdClass {
        global $DB;

        // Only an item that needs a change is locked.
        if (self::remove_competencies_from_json($record->availability, $competencyids) === $record->availability) {
            return null;
        }

        $before = static::lock_availability($table, (int)$record->id);
        if (!$before) {
            // Somebody else removed the restriction, or the item itself, since the scan read it.
            return null;
        }
        $after = self::remove_competencies_from_json($before, $competencyids);
        if ($after === $before) {
            return null;
        }
        $DB->set_field($table, 'availability', $after, ['id' => $record->id]);

        return (object)[
            'table' => $table,
            'id' => (int)$record->id,
            'courseid' => (int)$record->courseid,
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * Locks an item until the transaction ends, and reads the restriction it holds.
     *
     * Core has no lock on a restriction, and the scan reads it long before it is replaced. An update that changes
     * nothing takes the row's lock on every database, so nobody can save another restriction until the commit.
     * An update that compared the restriction in its WHERE would need no lock, but Oracle, which Moodle 4.5
     * supports, refuses to compare a text column.
     *
     * @param string $table The item's table, 'course_modules' or 'course_sections'.
     * @param int $id The item's ID.
     * @return string|null|false The availability JSON, null for no restriction, or false when the item is gone.
     */
    protected static function lock_availability(string $table, int $id) {
        global $DB;

        $DB->execute("UPDATE {{$table}} SET course = course WHERE id = ?", [$id]);
        return $DB->get_field($table, 'availability', ['id' => $id]);
    }

    /**
     * An availability JSON without the conditions on the deleted competencies that can never be met again.
     *
     * @param string $availability The availability JSON.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @return string|null The new JSON, the very same string when there is nothing to remove, or null when no
     *     restriction is left.
     */
    protected static function remove_competencies_from_json(string $availability, array $competencyids): ?string {
        $tree = json_decode($availability);
        if ($tree === null || !isset($tree->c) || !is_array($tree->c)) {
            return $availability;
        }
        if (!self::remove_competencies_from_tree($tree, $competencyids)) {
            return $availability;
        }
        // An item left without restrictions stores null, as \core_availability\info::update_after_restore() does.
        return empty($tree->c) ? null : json_encode($tree);
    }

    /**
     * Removes, in place, the conditions on the deleted competency that can never be met again.
     *
     * Nobody counts as proficient in a deleted competency, so each condition on it now has a fixed result: a
     * "proficient" condition always fails and a "not proficient" one always passes, each inverted under a negated
     * operator ('!&' or '!|') on its path, which core pushes down to the children
     * ({@see \core_availability\tree::get_logic_flags()}). Only the conditions that always fail are removed.
     * AND and OR only grow when a failing child goes, so no item ever loses access: under AND the item opens,
     * which is the purpose of the setting, and under OR nothing changes. Conditions that always pass stay, as
     * removing them could close an item. A nested subtree emptied this way is dropped, being a failing child
     * itself; one that was already empty counts as met and is left alone.
     *
     * Core has no API that removes one condition from a stored tree: the availability form rebuilds the whole
     * tree in the browser, and {@see \core_availability\info::update_dependency_id_across_course()} only remaps
     * IDs. Only a root tree with op '&' or '!|' carries showc, one flag per child of c, and it is kept parallel to c.
     *
     * The result is then checked by verify_competency_removal(). If that fails, which would be a bug, the
     * tree is reported as unchanged so that the caller does not write it back.
     *
     * @param \stdClass $tree The root tree, holding a list of children in its c property.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @return bool True if the tree was changed (and verified), false otherwise.
     */
    protected static function remove_competencies_from_tree(\stdClass $tree, array $competencyids): bool {
        // A deep copy for the check: clone would share the child objects that the removal changes in place.
        $original = json_decode(json_encode($tree));

        // Core evaluates the root with $not = false.
        $changed = self::remove_competencies_from_tree_recursive($tree, $competencyids, false);

        if (!$changed) {
            return false;
        }

        if (!self::verify_competency_removal($original, $tree, $competencyids)) {
            debugging(
                'The availability tree manipulation after the deletion of competencies ' . implode(', ', $competencyids)
                    . ' could not be verified and was therefore skipped. This is a bug in availability_competency'
                    . ' and should be reported.',
                DEBUG_DEVELOPER
            );
            return false;
        }

        return true;
    }

    /**
     * Recursive worker of remove_competencies_from_tree(), which describes the rules it applies.
     *
     * @param \stdClass $tree The (sub)tree node to process, holding a list of children in its c property.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @param bool $not The negation core passes to this node, true when an odd number of negated operators lie above it.
     * @return bool True if the tree was changed, false otherwise.
     */
    protected static function remove_competencies_from_tree_recursive(\stdClass $tree, array $competencyids, bool $not): bool {
        if (!isset($tree->c) || !is_array($tree->c)) {
            return false;
        }

        $childnot = self::is_negated($tree) ? !$not : $not;
        $haveshowc = isset($tree->showc) && is_array($tree->showc);

        // Rebuilt by appending rather than with unset(), so that c and showc stay parallel and still encode as JSON arrays.
        $changed = false;
        $newchildren = [];
        $newshowc = [];
        foreach ($tree->c as $index => $child) {
            if (isset($child->c)) {
                if (self::remove_competencies_from_tree_recursive($child, $competencyids, $childnot)) {
                    $changed = true;
                    if (empty($child->c)) {
                        continue;
                    }
                }
            } else if (self::is_unmeetable($child, $competencyids, $childnot)) {
                $changed = true;
                continue;
            }
            $newchildren[] = $child;
            if ($haveshowc) {
                $newshowc[] = $tree->showc[$index];
            }
        }

        if ($changed) {
            $tree->c = $newchildren;
            if ($haveshowc) {
                $tree->showc = $newshowc;
            }
        }

        return $changed;
    }

    /**
     * Whether a tree's operator negates its children, as '!&' (not all of) and '!|' (none of) do.
     *
     * @param \stdClass $tree The (sub)tree node.
     * @return bool
     */
    protected static function is_negated(\stdClass $tree): bool {
        return isset($tree->op) && ($tree->op === '!&' || $tree->op === '!|');
    }

    /**
     * Whether a leaf is a condition on the deleted competency that always fails.
     *
     * The competency counts as not held, so the condition always fails when it requires proficiency and is
     * evaluated as is, or requires its absence and is evaluated negated.
     *
     * @param \stdClass $leaf A leaf of the tree.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @param bool $not The negation core passes to this leaf.
     * @return bool
     */
    protected static function is_unmeetable(\stdClass $leaf, array $competencyids, bool $not): bool {
        if (!isset($leaf->type) || $leaf->type !== 'competency') {
            return false;
        }
        if (!isset($leaf->competencyid) || !in_array((int)$leaf->competencyid, $competencyids, true)) {
            return false;
        }
        return !empty($leaf->proficient) !== $not;
    }

    /**
     * Whether the edit removed exactly the conditions that always fail and nothing else.
     *
     * Checks that no condition on the competency that always fails is left, that every other condition of the
     * original (those on the competency that always pass included) is still there and nothing was added, and
     * that every showc still has one flag per child.
     *
     * @param \stdClass $original The pristine original tree.
     * @param \stdClass $result The manipulated tree.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @return bool True if the manipulation is verified to be correct, false otherwise.
     */
    protected static function verify_competency_removal(\stdClass $original, \stdClass $result, array $competencyids): bool {
        $originalunmeetable = [];
        $originalkept = [];
        self::collect_leaves($original, $competencyids, false, $originalunmeetable, $originalkept);

        $resultunmeetable = [];
        $resultkept = [];
        self::collect_leaves($result, $competencyids, false, $resultunmeetable, $resultkept);

        if (!empty($resultunmeetable)) {
            return false;
        }

        // Sorted: the check is about which conditions survive, not their order.
        sort($originalkept);
        sort($resultkept);
        if ($originalkept !== $resultkept) {
            return false;
        }

        if (!self::verify_showc_integrity($result)) {
            return false;
        }

        return true;
    }

    /**
     * Collects the leaf conditions of a tree as JSON strings: those on the competency that always fail, and all others.
     *
     * @param \stdClass $tree The (sub)tree node to process.
     * @param int[] $competencyids The IDs of the deleted competencies.
     * @param bool $not The negation core passes to this node.
     * @param array $unmeetable Collects the conditions on the competency that always fail (by reference).
     * @param array $kept Collects every other condition (by reference).
     * @return void
     */
    protected static function collect_leaves(
        \stdClass $tree,
        array $competencyids,
        bool $not,
        array &$unmeetable,
        array &$kept
    ): void {
        if (!isset($tree->c) || !is_array($tree->c)) {
            return;
        }
        $childnot = self::is_negated($tree) ? !$not : $not;
        foreach ($tree->c as $child) {
            if (isset($child->c)) {
                self::collect_leaves($child, $competencyids, $childnot, $unmeetable, $kept);
            } else if (self::is_unmeetable($child, $competencyids, $childnot)) {
                $unmeetable[] = json_encode($child);
            } else {
                $kept[] = json_encode($child);
            }
        }
    }

    /**
     * Recursively verifies that the parallel showc array of each node matches the number of that node's children.
     *
     * @param \stdClass $tree The (sub)tree node to process.
     * @return bool True if the showc arrays are consistent, false otherwise.
     */
    protected static function verify_showc_integrity(\stdClass $tree): bool {
        if (!isset($tree->c) || !is_array($tree->c)) {
            return true;
        }
        if (isset($tree->showc) && is_array($tree->showc) && count($tree->showc) !== count($tree->c)) {
            return false;
        }
        foreach ($tree->c as $child) {
            if (isset($child->c) && !self::verify_showc_integrity($child)) {
                return false;
            }
        }
        return true;
    }
}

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

namespace availability_competency\task;

/**
 * Removes the conditions on a deleted competency that can never be met again, for the optional cleanup setting.
 *
 * Queued by {@see \availability_competency\observer::competency_deleted()}, one task per competency. The task that
 * runs first does the work of all that wait behind it, because each scans every activity and section of the site and
 * deleting a framework queues as many tasks as it had competencies. The task log
 * keeps each changed item's previous restriction, the only way back since the change is not otherwise recorded.
 *
 * @package    availability_competency
 * @copyright  2026 Anderson Blaine (anderson@blaine.com.br)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remove_deleted_competency extends \core\task\adhoc_task {
    /**
     * Name shown in the list of ad hoc tasks.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_remove_deleted_competency', 'availability_competency');
    }

    /**
     * Removes the conditions on the competencies of this task and of the ones waiting, logging every item it changes.
     *
     * A task without a competency ID can never succeed, so it logs and returns instead of throwing,
     * which would retry it forever.
     *
     * @return void
     */
    public function execute() {
        global $DB;

        $competencyid = self::competencyid_of($this);
        if ($competencyid <= 0) {
            mtrace('No competency ID given, nothing to remove.');
            return;
        }

        $competencyids = [$competencyid];
        $waiting = [];
        // A running task is left to its own process: a second cleanup of the same competency finds nothing to do.
        foreach (\core\task\manager::get_adhoc_tasks(self::class, false, true) as $task) {
            if ((int)$task->get_id() !== (int)$this->get_id() && self::competencyid_of($task) > 0) {
                $waiting[] = (int)$task->get_id();
                $competencyids[] = self::competencyid_of($task);
            }
        }
        $competencyids = array_values(array_unique($competencyids));
        mtrace('Removing the restrictions on deleted competencies: ' . implode(', ', $competencyids) . '.');

        $changed = 0;
        foreach (\availability_competency\observer::remove_competencies_from_availability($competencyids) as $change) {
            if ($change->left) {
                mtrace("left {$change->table} id {$change->id} in course {$change->courseid} as it is: it kept being"
                    . ' changed by somebody else. The report cli/report_conditions.php lists it.');
                continue;
            }
            $changed++;
            mtrace("changed {$change->table} id {$change->id} in course {$change->courseid}.");
            mtrace('  Previous availability: ' . $change->before);
            mtrace('  New availability: ' . ($change->after ?? 'none'));
        }
        mtrace("{$changed} item(s) changed.");

        // Their work is committed. As core completes a task: \core\task\manager::delete_adhoc_task() is newer than 4.5.
        if ($waiting) {
            $DB->delete_records_list('task_adhoc', 'id', $waiting);
        }
    }

    /**
     * The competency a task was queued for.
     *
     * @param \core\task\adhoc_task $task The task.
     * @return int Its ID, or 0 when the task names none.
     */
    private static function competencyid_of(\core\task\adhoc_task $task): int {
        return (int)($task->get_custom_data()->competencyid ?? 0);
    }
}

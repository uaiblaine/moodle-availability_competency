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

/**
 * Unit tests for the event observer.
 *
 * @package    availability_competency
 * @copyright  2026 Anderson Blaine (anderson@blaine.com.br)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace availability_competency;

/**
 * Unit tests for the event observer.
 *
 * Coverage is declared in this docblock rather than with a CoversClass attribute because the
 * plugin still supports Moodle 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * The cleanup tests are adapted from the observer tests of availability_cohort by
 * moodle-an-hochschulen e.V., whose copyright line is kept below.
 *
 * @copyright  2026 Anderson Blaine (anderson@blaine.com.br)
 * @copyright  2026 Moodle an Hochschulen e.V. <kontakt@moodle-an-hochschulen.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \availability_competency\observer
 */
final class observer_test extends \advanced_testcase {
    /**
     * Load required libraries and prepare the environment.
     */
    public function setUp(): void {
        global $CFG;

        $this->resetAfterTest();

        // We need the course library for rebuild_course_cache().
        require_once($CFG->dirroot . '/course/lib.php');

        // Deleting competencies through the core competency API requires the manage capability.
        $this->setAdminUser();

        parent::setUp();
    }

    /**
     * Data provider which runs each test once with the cleanup setting enabled and once with it disabled.
     *
     * @return array
     */
    public static function cleanup_enabled_provider(): array {
        return [
            'Cleanup enabled' => [true],
            'Cleanup disabled' => [false],
        ];
    }

    /**
     * Tests that a restriction which only requires the deleted competency is removed (if the cleanup is enabled).
     *
     * @dataProvider cleanup_enabled_provider
     * @param bool $cleanupenabled Whether the cleanup setting is enabled.
     */
    public function test_only_competency_condition_is_removed(bool $cleanupenabled): void {
        $this->set_cleanup($cleanupenabled);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();

        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);

        $this->delete_competency($competency);

        if ($cleanupenabled) {
            // The whole restriction should be gone now.
            $this->assertNull($this->get_availability($page->cmid));
        } else {
            // The restriction should still be in place.
            $this->assert_availability_unchanged($page->cmid, $structure);
        }
    }

    /**
     * Tests that only the competency condition is removed, keeping the other conditions and their showc entries.
     *
     * @dataProvider cleanup_enabled_provider
     * @param bool $cleanupenabled Whether the cleanup setting is enabled.
     */
    public function test_competency_condition_is_removed_but_others_are_kept(bool $cleanupenabled): void {
        $this->set_cleanup($cleanupenabled);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();

        // The showc flags differ, so keeping the removed condition's flag instead of the date's is caught.
        $datecondition = \availability_date\condition::get_json('>=', time());
        $structure = \core_availability\tree::get_root_json(
            [$this->get_competency_json($competency), $datecondition],
            \core_availability\tree::OP_AND,
            [false, true]
        );
        $this->set_availability($page->cmid, $course->id, $structure);

        $this->delete_competency($competency);

        if ($cleanupenabled) {
            // The date condition should remain, with its showc entry kept in sync.
            $tree = json_decode($this->get_availability($page->cmid));
            $this->assertNotNull($tree);
            $this->assertCount(1, $tree->c);
            $this->assertEquals('date', $tree->c[0]->type);
            $this->assertEquals([true], $tree->showc);
        } else {
            // The whole restriction should still be in place.
            $this->assert_availability_unchanged($page->cmid, $structure);
        }
    }

    /**
     * Tests that a restriction referring to a different competency is left untouched.
     *
     * @dataProvider cleanup_enabled_provider
     * @param bool $cleanupenabled Whether the cleanup setting is enabled.
     */
    public function test_unrelated_conditions_are_untouched(bool $cleanupenabled): void {
        $this->set_cleanup($cleanupenabled);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $othercompetency = $this->create_competency();

        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($othercompetency)]);
        $this->set_availability($page->cmid, $course->id, $structure);
        // Control: a second page restricted by the deleted competency shows whether the cleanup ran.
        $controlpage = $generator->create_module('page', ['course' => $course->id]);
        $controlstructure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($controlpage->cmid, $course->id, $controlstructure);

        $this->delete_competency($competency);

        // Unchanged either way: the restriction names only the other competency.
        $this->assert_availability_unchanged($page->cmid, $structure);
        if ($cleanupenabled) {
            $this->assertNull($this->get_availability($controlpage->cmid));
        } else {
            $this->assert_availability_unchanged($controlpage->cmid, $controlstructure);
        }
    }

    /**
     * Tests that a subtree which was already empty is kept, so that a tree not naming the competency stays as it was.
     *
     * Core treats an empty subtree as met, so under an OR it opens the item; dropping it would change access.
     */
    public function test_already_empty_subtree_is_kept(): void {
        $this->set_cleanup(true);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $controlpage = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $othercompetency = $this->create_competency();

        $emptysubtree = \core_availability\tree::get_nested_json([]);
        $structure = \core_availability\tree::get_root_json(
            [$this->get_competency_json($othercompetency), $emptysubtree],
            \core_availability\tree::OP_OR
        );
        $this->set_availability($page->cmid, $course->id, $structure);
        // Control: shows that the cleanup ran.
        $controlstructure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($controlpage->cmid, $course->id, $controlstructure);

        $this->delete_competency($competency);

        $this->assertNull($this->get_availability($controlpage->cmid));
        $this->assert_availability_unchanged($page->cmid, $structure);
    }

    /**
     * Tests that the cleanup runs in an ad hoc task, and only when the setting is enabled.
     *
     * @dataProvider cleanup_enabled_provider
     * @param bool $cleanupenabled Whether the cleanup setting is enabled.
     */
    public function test_cleanup_runs_in_an_adhoc_task(bool $cleanupenabled): void {
        $this->set_cleanup($cleanupenabled);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);

        \core_competency\api::delete_competency($competency);

        // Nothing changes in the request that deleted the competency.
        $this->assert_availability_unchanged($page->cmid, $structure);
        $tasks = \core\task\manager::get_adhoc_tasks(task\remove_deleted_competency::class);
        $this->assertCount($cleanupenabled ? 1 : 0, $tasks);

        $this->run_cleanup_tasks();
        if ($cleanupenabled) {
            $this->assertNull($this->get_availability($page->cmid));
        } else {
            $this->assert_availability_unchanged($page->cmid, $structure);
        }
    }

    /**
     * Tests that the cleanup is off on a site where the setting was never saved.
     */
    public function test_cleanup_is_off_when_never_configured(): void {
        unset_config('cleanuponcompetencydeletion', 'availability_competency');
        $this->assertFalse(get_config('availability_competency', 'cleanuponcompetencydeletion'));

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);

        \core_competency\api::delete_competency($competency);

        $this->assertSame([], \core\task\manager::get_adhoc_tasks(task\remove_deleted_competency::class));
        $this->assert_availability_unchanged($page->cmid, $structure);
    }

    /**
     * Tests that a task without a competency ID finishes without touching any restriction.
     *
     * @covers \availability_competency\task\remove_deleted_competency
     */
    public function test_task_without_competency_does_nothing(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);

        $task = new task\remove_deleted_competency();
        $task->set_custom_data([]);
        $this->expectOutputString("No competency ID given, nothing to remove.\n");
        $task->execute();

        $this->assert_availability_unchanged($page->cmid, $structure);
    }

    /**
     * Tests that the condition is also removed from a nested subtree and that an emptied subtree is dropped.
     *
     * @dataProvider cleanup_enabled_provider
     * @param bool $cleanupenabled Whether the cleanup setting is enabled.
     */
    public function test_competency_condition_is_removed_from_nested_subtree(bool $cleanupenabled): void {
        $this->set_cleanup($cleanupenabled);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $mixedpage = $generator->create_module('page', ['course' => $course->id]);
        $emptypage = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();

        // Case 1: A date condition AND a nested OR subtree which requires the competency or a date.
        $datecondition = \availability_date\condition::get_json('>=', time());
        $nested = \core_availability\tree::get_nested_json(
            [$this->get_competency_json($competency), $datecondition],
            \core_availability\tree::OP_OR
        );
        $mixedstructure = \core_availability\tree::get_root_json([$datecondition, $nested]);
        $this->set_availability($mixedpage->cmid, $course->id, $mixedstructure);

        // Case 2: A nested subtree which only requires the competency, so the whole tree becomes empty afterwards.
        $emptynested = \core_availability\tree::get_nested_json([$this->get_competency_json($competency)]);
        $emptystructure = \core_availability\tree::get_root_json([$emptynested]);
        $this->set_availability($emptypage->cmid, $course->id, $emptystructure);

        $this->delete_competency($competency);

        if ($cleanupenabled) {
            // Case 1: The nested subtree should now hold only the date condition, the root still two children.
            $mixedtree = json_decode($this->get_availability($mixedpage->cmid));
            $this->assertCount(2, $mixedtree->c);
            $this->assertCount(1, $mixedtree->c[1]->c);
            $this->assertEquals('date', $mixedtree->c[1]->c[0]->type);

            // Case 2: The emptied subtree should have been dropped, leaving no restriction at all.
            $this->assertNull($this->get_availability($emptypage->cmid));
        } else {
            // Both restrictions should still be in place.
            $this->assert_availability_unchanged($mixedpage->cmid, $mixedstructure);
            $this->assert_availability_unchanged($emptypage->cmid, $emptystructure);
        }
    }

    /**
     * Tests that the cleanup also covers restrictions placed on course sections.
     *
     * @dataProvider cleanup_enabled_provider
     * @param bool $cleanupenabled Whether the cleanup setting is enabled.
     */
    public function test_competency_condition_is_removed_from_section(bool $cleanupenabled): void {
        global $DB;

        $this->set_cleanup($cleanupenabled);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 1], ['createsections' => true]);
        $competency = $this->create_competency();
        $sectionid = (int)$DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1]);

        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $DB->set_field('course_sections', 'availability', json_encode($structure), ['id' => $sectionid]);
        rebuild_course_cache($course->id, true);

        $this->delete_competency($competency);

        $availability = $DB->get_field('course_sections', 'availability', ['id' => $sectionid]);
        if ($cleanupenabled) {
            // The whole restriction should be gone now.
            $this->assertNull($availability);
        } else {
            // The restriction should still be in place.
            $this->assertEquals(json_encode($structure), $availability);
        }
    }

    /**
     * Every operator, requirement and date outcome of a root tree [condition on the competency, date].
     *
     * The condition is removed exactly when it can never be met again, which depends on its requirement and
     * on the negation its operator pushes down to it.
     *
     * @return array
     */
    public static function operator_provider(): array {
        $cases = [];
        $removed = [
            '&' => [1 => true, 0 => false],
            '|' => [1 => true, 0 => false],
            '!&' => [1 => false, 0 => true],
            '!|' => [1 => false, 0 => true],
        ];
        foreach ($removed as $op => $byproficient) {
            foreach ($byproficient as $proficient => $expected) {
                foreach (['date passed' => true, 'date ahead' => false] as $datelabel => $datepassed) {
                    $cases["op {$op}, proficient {$proficient}, {$datelabel}"] = [$op, $proficient, $datepassed, $expected];
                }
            }
        }
        return $cases;
    }

    /**
     * Tests that only conditions that can never be met again are removed, and that no learner loses access.
     *
     * @dataProvider operator_provider
     * @param string $op Operator of the root tree.
     * @param int $proficient 1 when the condition requires proficiency, 0 when it requires its absence.
     * @param bool $datepassed Whether the date condition is met.
     * @param bool $expectremoved Whether the competency condition should be removed.
     */
    public function test_only_unmeetable_conditions_are_removed(
        string $op,
        int $proficient,
        bool $datepassed,
        bool $expectremoved
    ): void {
        $this->set_cleanup(true);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();

        $date = \availability_date\condition::get_json('>=', $datepassed ? time() - DAYSECS : time() + DAYSECS);
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency, $proficient), $date], $op);
        $this->set_availability($page->cmid, $course->id, $structure);

        \core_competency\api::delete_competency($competency);
        condition::wipe_static_cache();
        $availablebefore = $this->is_available_to($course->id, $page->cmid, $student->id);

        $this->run_cleanup_tasks();

        $tree = json_decode($this->get_availability($page->cmid));
        if ($expectremoved) {
            $this->assertCount(1, $tree->c);
            $this->assertEquals('date', $tree->c[0]->type);
        } else {
            $this->assert_availability_unchanged($page->cmid, $structure);
        }
        if ($availablebefore) {
            $this->assertTrue($this->is_available_to($course->id, $page->cmid, $student->id));
        }
    }

    /**
     * Tests that negations accumulate through nested trees, as core pushes them down.
     */
    public function test_negation_accumulates_through_nested_trees(): void {
        $this->set_cleanup(true);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();

        // Under '!&' then '!|' the two negations cancel out: "proficient" fails and goes, emptying its subtree.
        $nested = \core_availability\tree::get_nested_json(
            [$this->get_competency_json($competency, 1)],
            \core_availability\tree::OP_NOT_OR
        );
        $date = \availability_date\condition::get_json('>=', time());
        $structure = \core_availability\tree::get_root_json([$nested, $date], \core_availability\tree::OP_NOT_AND);
        $this->set_availability($page->cmid, $course->id, $structure);

        $this->delete_competency($competency);

        $tree = json_decode($this->get_availability($page->cmid));
        $this->assertCount(1, $tree->c);
        $this->assertEquals('date', $tree->c[0]->type);
        $this->assertEquals('!&', $tree->op);
    }

    /**
     * Tests that the task logs each changed item with its previous restriction.
     */
    public function test_task_logs_the_previous_restriction(): void {
        $this->set_cleanup(true);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);

        $log = $this->delete_competency($competency);

        $this->assertStringContainsString("changed course_modules id {$page->cmid} in course {$course->id}.", $log);
        $this->assertStringContainsString('Previous availability: ' . json_encode($structure), $log);
        $this->assertStringContainsString('New availability: none', $log);
        $this->assertStringContainsString('1 item(s) changed.', $log);
    }

    /**
     * A restriction saved while the cleanup runs is kept, and the deleted competency goes from it as well.
     *
     * The log's record of the previous restriction is the saved one, which is the one that was replaced.
     */
    public function test_a_restriction_saved_during_the_cleanup_is_kept(): void {
        $read = \availability_date\condition::get_json('>=', 1900000000);
        $saved = \availability_date\condition::get_json('>=', 2000000000);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $controlpage = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->get_competency_json($this->create_competency());
        $before = \core_availability\tree::get_root_json([$competency, $read]);
        $concurrent = \core_availability\tree::get_root_json([$competency, $saved]);
        $this->set_availability($page->cmid, $course->id, $before);
        $this->set_availability($controlpage->cmid, $course->id, $before);

        $observer = $this->get_racing_observer((int)$page->cmid, json_encode($concurrent));
        $changes = $observer::remove_competencies_from_availability([$competency->competencyid]);

        $this->assertSame(0, $observer::$cmid, 'Precondition: the other save happened.');
        $this->assertSame(
            json_encode(\core_availability\tree::get_root_json([$saved])),
            $this->get_availability($page->cmid)
        );
        // Control: an item nobody else saves is cleaned from what the scan read.
        $this->assertSame(
            json_encode(\core_availability\tree::get_root_json([$read])),
            $this->get_availability($controlpage->cmid)
        );
        $this->assertSame(
            [(int)$page->cmid => json_encode($concurrent), (int)$controlpage->cmid => json_encode($before)],
            array_column($changes, 'before', 'id')
        );
    }

    /**
     * A restriction or an item removed while the cleanup runs is not brought back, and is not reported as changed.
     *
     * @dataProvider removal_provider
     * @param string|null|false $save What the racing observer does to the item: null for no restriction, false to delete it.
     */
    public function test_a_restriction_removed_during_the_cleanup_stays_removed($save): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $controlpage = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->get_competency_json($this->create_competency());
        $date = \availability_date\condition::get_json('>=', 2000000000);
        $structure = \core_availability\tree::get_root_json([$competency, $date]);
        $this->set_availability($page->cmid, $course->id, $structure);
        $this->set_availability($controlpage->cmid, $course->id, $structure);

        $observer = $this->get_racing_observer((int)$page->cmid, $save);
        $changes = $observer::remove_competencies_from_availability([$competency->competencyid]);

        $this->assertSame($save, $DB->get_field('course_modules', 'availability', ['id' => $page->cmid]));
        $this->assertSame([(int)$controlpage->cmid], array_column($changes, 'id'));
    }

    /**
     * What somebody may remove while the cleanup runs, as the database then answers for the item's restriction.
     *
     * @return array
     */
    public static function removal_provider(): array {
        return [
            'the restriction' => [null],
            'the item' => [false],
        ];
    }

    /**
     * A restriction saved without the deleted competency while the cleanup runs is left alone and not reported.
     */
    public function test_a_restriction_saved_without_the_competency_is_left_alone(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $controlpage = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);
        $this->set_availability($controlpage->cmid, $course->id, $structure);
        $date = \availability_date\condition::get_json('>=', 2000000000);
        $saved = json_encode(\core_availability\tree::get_root_json([$date]));

        $observer = $this->get_racing_observer((int)$page->cmid, $saved);
        $changes = $observer::remove_competencies_from_availability([$competency]);

        $this->assertSame($saved, $this->get_availability($page->cmid));
        $this->assertSame([(int)$controlpage->cmid], array_column($changes, 'id'));
    }

    /**
     * Nobody can save another restriction between the moment the cleanup reads an item's and the moment it replaces it.
     *
     * Shown with a second connection to the database, as another request has. How long it waits for a lock is
     * set in each database's own words, so the test knows the two families this plugin is tested on. An item that
     * needs no change is never locked.
     */
    public function test_an_item_is_locked_while_its_restriction_is_replaced(): void {
        global $DB;

        $timeouts = [
            'postgres' => "SET lock_timeout = '500ms'",
            'mysql' => 'SET SESSION innodb_lock_wait_timeout = 1',
        ];
        if (!isset($timeouts[$DB->get_dbfamily()])) {
            $this->markTestSkipped('The lock timeout of this database is not known here.');
        }
        // The other connection only sees what is committed.
        $this->preventResetByRollback();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);
        $otherpage = $generator->create_module('page', ['course' => $course->id]);
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($this->create_competency())]);
        $this->set_availability($otherpage->cmid, $course->id, $structure);

        $config = $DB->export_dbconfig();
        $other = \moodle_database::get_driver_instance($config->dbtype, $config->dblibrary);
        $other->connect(
            $config->dbhost,
            $config->dbuser,
            $config->dbpass,
            $config->dbname,
            $config->prefix,
            $config->dboptions ?? []
        );
        $other->execute($timeouts[$DB->get_dbfamily()]);

        $observer = $this->get_observer_with_another_connection($other);
        $observer::remove_competencies_from_availability([$competency]);

        $this->assertSame([(int)$page->cmid => 'refused'], $observer::$outcomes);
        $this->assertNull($this->get_availability($page->cmid));
        // Control: once the cleanup has committed, the same save goes through.
        $this->assertSame('saved', $observer::save_from_the_other_connection('course_modules', (int)$page->cmid));
        $other->dispose();
    }

    /**
     * The statements of the cleanup lock an item before reading its restriction, and compare no restriction with =.
     *
     * Read before the lock, the restriction could be older than one another request saved while the cleanup waited
     * for it. And Oracle, which Moodle 4.5 supports and no pipeline of this plugin runs on, refuses = on a text column.
     */
    public function test_the_statements_of_the_cleanup(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $this->set_availability($page->cmid, $course->id, $structure);

        ob_start();
        $DB->set_debug(true);
        observer::remove_competencies_from_availability([$competency]);
        $DB->set_debug(false);
        $statements = ob_get_clean();

        $this->assertNull($this->get_availability($page->cmid));
        $lock = '^UPDATE \S*course_modules\S* SET course = course\b';
        $read = '^SELECT availability\b';
        $write = '^UPDATE \S*course_modules\S* SET availability\b';
        $this->assertMatchesRegularExpression("/{$lock}.*{$read}.*{$write}/ms", $statements);
        $this->assertDoesNotMatchRegularExpression('/\bWHERE\b.*\bavailability\b(\s+COLLATE\s+\S+)?\s*(=|<>)/i', $statements);
    }

    /**
     * The cleanup goes through the items in the order of their IDs, whatever order the database holds them in.
     *
     * Two cleanups may run at once, and each keeps the items it changed locked until it ends.
     */
    public function test_items_are_cleaned_in_the_order_of_their_ids(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $competency = $this->create_competency();
        $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competency)]);
        $cmids = [];
        for ($i = 0; $i < 3; $i++) {
            $cmids[] = (int)$generator->create_module('page', ['course' => $course->id])->cmid;
        }
        // PostgreSQL moves a row that is updated behind the others.
        foreach (array_reverse($cmids) as $cmid) {
            $this->set_availability($cmid, $course->id, $structure);
        }

        $changes = observer::remove_competencies_from_availability([$competency]);

        $this->assertSame($cmids, array_column($changes, 'id'));
    }

    /**
     * One task cleans up after every deletion waiting in the queue, so a deleted framework costs one scan of the site.
     *
     * @covers \availability_competency\task\remove_deleted_competency
     */
    public function test_one_task_cleans_up_after_every_queued_deletion(): void {
        global $DB;

        $this->set_cleanup(true);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $lpg = $generator->get_plugin_generator('core_competency');
        $framework = $lpg->create_framework();
        $pages = [];
        $competencies = [];
        for ($i = 0; $i < 3; $i++) {
            $competency = $lpg->create_competency(['competencyframeworkid' => $framework->get('id')]);
            $competencies[] = (int)$competency->get('id');
            $pages[] = $generator->create_module('page', ['course' => $course->id]);
            $structure = \core_availability\tree::get_root_json([$this->get_competency_json($competencies[$i])]);
            $this->set_availability($pages[$i]->cmid, $course->id, $structure);
        }
        // Controls: a restriction on a competency of another framework, and a deletion another process is cleaning up after.
        $keptpage = $generator->create_module('page', ['course' => $course->id]);
        $keptstructure = \core_availability\tree::get_root_json([$this->get_competency_json($this->create_competency())]);
        $this->set_availability($keptpage->cmid, $course->id, $keptstructure);
        \core_competency\api::delete_framework($framework->get('id'));
        $tasks = \core\task\manager::get_adhoc_tasks(task\remove_deleted_competency::class);
        $this->assertCount(3, $tasks, 'Precondition: one task for each deleted competency.');
        $running = array_pop($tasks);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $running->get_id()]);
        $runningindex = array_search((int)$running->get_custom_data()->competencyid, $competencies, true);
        $first = reset($tasks);

        ob_start();
        $first->execute();
        $log = ob_get_clean();

        foreach ($pages as $index => $page) {
            if ($index === $runningindex) {
                $this->assertNotNull($this->get_availability($page->cmid));
            } else {
                $this->assertNull($this->get_availability($page->cmid));
            }
        }
        $this->assert_availability_unchanged($keptpage->cmid, $keptstructure);
        $this->assertStringContainsString('2 item(s) changed.', $log);
        // The waiting task has nothing left to do; core removes the one that ran when it completes it.
        $this->assertEqualsCanonicalizing(
            [$first->get_id(), $running->get_id()],
            array_keys(\core\task\manager::get_adhoc_tasks(task\remove_deleted_competency::class))
        );
    }

    /**
     * An observer whose cleanup finds that somebody else saved an item's restriction after the scan read it.
     *
     * @param int $cmid The course module somebody else saves.
     * @param string|null|false $save The availability JSON they save; null for no restriction, false to delete the item.
     * @return observer
     */
    protected function get_racing_observer(int $cmid, $save): observer {
        $observer = new class extends observer {
            /** @var int The course module somebody else saves. */
            public static $cmid = 0;

            /** @var string|null|false What they save. */
            public static $save = null;

            #[\Override]
            protected static function lock_availability(string $table, int $id) {
                global $DB;
                if ($table === 'course_modules' && $id === self::$cmid) {
                    self::$cmid = 0;
                    if (self::$save === false) {
                        $DB->delete_records($table, ['id' => $id]);
                    } else {
                        $DB->set_field($table, 'availability', self::$save, ['id' => $id]);
                    }
                }
                return parent::lock_availability($table, $id);
            }
        };
        $observer::$cmid = $cmid;
        $observer::$save = $save;
        return $observer;
    }

    /**
     * An observer whose cleanup sees another connection try to save each item right after reading its restriction.
     *
     * @param \moodle_database $connection The other connection, which gives up waiting for a lock.
     * @return observer
     */
    protected function get_observer_with_another_connection(\moodle_database $connection): observer {
        $observer = new class extends observer {
            /** @var \moodle_database|null The other connection. */
            public static $connection = null;

            /** @var string[] What became of each save, by the ID of the item. */
            public static $outcomes = [];

            #[\Override]
            protected static function lock_availability(string $table, int $id) {
                $availability = parent::lock_availability($table, $id);
                self::$outcomes[$id] = self::save_from_the_other_connection($table, $id);
                return $availability;
            }

            /**
             * Saves a restriction from the other connection.
             *
             * @param string $table The item's table.
             * @param int $id The item's ID.
             * @return string 'saved', or 'refused' when it gave up waiting for the lock.
             */
            public static function save_from_the_other_connection(string $table, int $id): string {
                try {
                    self::$connection->set_field($table, 'availability', '{"op":"&","c":[],"showc":[]}', ['id' => $id]);
                } catch (\dml_write_exception $exception) {
                    return 'refused';
                }
                return 'saved';
            }
        };
        $observer::$connection = $connection;
        $observer::$outcomes = [];
        return $observer;
    }

    /**
     * Deletes a competency through core's API and runs the cleanup task it may have queued.
     *
     * @param int $competencyid The competency ID.
     * @return string What the task logged.
     */
    protected function delete_competency(int $competencyid): string {
        \core_competency\api::delete_competency($competencyid);
        return $this->run_cleanup_tasks();
    }

    /**
     * Runs the queued cleanup tasks.
     *
     * @return string What the tasks logged, captured because tests must not print.
     */
    protected function run_cleanup_tasks(): string {
        ob_start();
        $this->runAdhocTasks(task\remove_deleted_competency::class);
        return ob_get_clean();
    }

    /**
     * Creates a competency framework with one competency and returns the competency ID.
     *
     * @return int The competency ID.
     */
    protected function create_competency(): int {
        $lpg = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $framework = $lpg->create_framework();
        $competency = $lpg->create_competency(['competencyframeworkid' => $framework->get('id')]);

        return (int)$competency->get('id');
    }

    /**
     * Builds a stored competency condition on the given competency.
     *
     * It carries no scope, like a condition saved before 1.2.0; the observer reads type, competency ID and
     * proficient only.
     *
     * @param int $competencyid The competency ID which the condition names.
     * @param int $proficient 1 when proficiency is required, 0 when its absence is.
     * @return \stdClass The condition structure.
     */
    protected function get_competency_json(int $competencyid, int $proficient = 1): \stdClass {
        return (object)[
            'type' => 'competency',
            'competencyid' => $competencyid,
            'proficient' => $proficient,
        ];
    }

    /**
     * Enables or disables the cleanup of restrictions on competency deletion.
     *
     * @param bool $cleanupenabled Whether the cleanup should be enabled.
     */
    protected function set_cleanup(bool $cleanupenabled): void {
        set_config('cleanuponcompetencydeletion', $cleanupenabled ? 1 : 0, 'availability_competency');
    }

    /**
     * Sets the availability restriction of a course module and rebuilds the course cache.
     *
     * @param int $cmid The course module ID.
     * @param int $courseid The course ID.
     * @param \stdClass $structure The availability tree structure.
     */
    protected function set_availability(int $cmid, int $courseid, \stdClass $structure): void {
        global $DB;

        $DB->set_field('course_modules', 'availability', json_encode($structure), ['id' => $cmid]);
        rebuild_course_cache($courseid, true);
    }

    /**
     * Whether a course module is available to a user, evaluated afresh.
     *
     * @param int $courseid The course ID.
     * @param int $cmid The course module ID.
     * @param int $userid The user ID.
     * @return bool
     */
    protected function is_available_to(int $courseid, int $cmid, int $userid): bool {
        rebuild_course_cache($courseid, true);
        return get_fast_modinfo($courseid, $userid)->get_cm($cmid)->available;
    }

    /**
     * Returns the raw availability restriction of a course module directly from the database.
     *
     * @param int $cmid The course module ID.
     * @return string|null The availability JSON or null.
     */
    protected function get_availability(int $cmid): ?string {
        global $DB;

        return $DB->get_field('course_modules', 'availability', ['id' => $cmid]);
    }

    /**
     * Asserts that the availability restriction of a course module still equals the given (unchanged) structure.
     *
     * @param int $cmid The course module ID.
     * @param \stdClass $structure The availability tree structure which was originally set.
     */
    protected function assert_availability_unchanged(int $cmid, \stdClass $structure): void {
        $this->assertEquals(json_encode($structure), $this->get_availability($cmid));
    }
}

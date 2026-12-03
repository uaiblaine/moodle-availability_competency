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
 * Seed the demo data behind the CAMP screenshots (development sites only, CLI).
 *
 * Builds, through core's competency, course, enrolment and generator APIs: one competency
 * framework with its own scale and three competencies, one course linked to them, a teacher and
 * three students, and two assignments restricted by "Restriction by competency". One student is
 * rated proficient in "Source evaluation" in the course through core's competency API.
 *
 * Idempotent and additive: every record it creates is found again by the prefix "ACDEMO" (the
 * idnumber of the framework, competencies, course and course modules, the scale name) or
 * "acdemo." (usernames). A second run creates nothing and never changes a record it did not
 * create.
 *
 * Usage, piped to the stack's PHP CLI:
 *   docker exec -i -u www-data m503-webserver-1 php < docs/screenshots/tools/seed_camp_demo.php
 *
 * @package    availability_competency
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require('/var/www/html/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/course/lib.php');

use core_competency\api;

\core\session\manager::set_user(get_admin());
api::require_enabled();

$generator = new testing_data_generator();
$tag = 'ACDEMO';

// Users.
$userdefs = [
    'acdemo.teacher' => ['Maya', 'Chen', 'editingteacher'],
    'acdemo.s01' => ['Daniel', 'Okafor', 'student'],
    'acdemo.s02' => ['Priya', 'Raman', 'student'],
    'acdemo.s03' => ['Lucas', 'Meyer', 'student'],
];
$users = [];
foreach ($userdefs as $username => [$first, $last]) {
    $id = $DB->get_field('user', 'id', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id]);
    if ($id) {
        mtrace("found user {$username}");
    } else {
        $id = $generator->create_user([
            'username' => $username,
            'firstname' => $first,
            'lastname' => $last,
            'email' => $username . '@example.com',
            'password' => 'Demo-' . random_string(12) . '!1',
        ])->id;
        mtrace("created user {$username}");
    }
    $users[$username] = (int) $id;
}

// Scale: a two-level scale whose top level is proficient.
$scalename = $tag . ' competency scale';
$scaleid = $DB->get_field('scale', 'id', ['name' => $scalename, 'courseid' => 0]);
if ($scaleid) {
    mtrace('found scale');
} else {
    $scale = new grade_scale([
        'name' => $scalename,
        'scale' => 'Not yet competent,Competent',
        'courseid' => 0,
        'userid' => get_admin()->id,
        'description' => 'Two levels: a learner is proficient at "Competent".',
        'descriptionformat' => FORMAT_HTML,
        'standard' => 1,
    ], false);
    $scaleid = $scale->insert();
    mtrace('created scale');
}
$scaleconfig = json_encode([
    ['scaleid' => (string) $scaleid],
    ['id' => 1, 'scaledefault' => 1, 'proficient' => 0],
    ['id' => 2, 'scaledefault' => 0, 'proficient' => 1],
]);

// Framework and competencies.
$fwid = $DB->get_field('competency_framework', 'id', ['idnumber' => $tag . '-FW']);
if ($fwid) {
    mtrace('found framework');
} else {
    $fwid = api::create_framework((object) [
        'shortname' => 'Research skills',
        'idnumber' => $tag . '-FW',
        'description' => '<p>The skills a learner builds in an introductory research course.</p>',
        'descriptionformat' => FORMAT_HTML,
        'scaleid' => $scaleid,
        'scaleconfiguration' => $scaleconfig,
        'contextid' => context_system::instance()->id,
        'visible' => 1,
    ])->get('id');
    mtrace('created framework');
}
$comps = [];
$compdefs = [
    $tag . '-C1' => ['Source evaluation', 'Judge whether a source is reliable and relevant.'],
    $tag . '-C2' => ['Data analysis', 'Summarise a data set and explain what it shows.'],
    $tag . '-C3' => ['Academic writing', 'Report findings clearly, with references.'],
];
foreach ($compdefs as $idnumber => [$name, $description]) {
    $id = $DB->get_field('competency', 'id', ['competencyframeworkid' => $fwid, 'idnumber' => $idnumber]);
    if ($id) {
        mtrace("found competency {$name}");
    } else {
        $id = api::create_competency((object) [
            'shortname' => $name,
            'idnumber' => $idnumber,
            'description' => '<p>' . s($description) . '</p>',
            'descriptionformat' => FORMAT_HTML,
            'competencyframeworkid' => $fwid,
            'parentid' => 0,
        ])->get('id');
        mtrace("created competency {$name}");
    }
    $comps[$idnumber] = (int) $id;
}

// Course.
$course = $DB->get_record('course', ['idnumber' => $tag . '-RM101']);
if ($course) {
    mtrace('found course');
} else {
    $course = $generator->create_course([
        'fullname' => 'Research methods 101',
        'shortname' => $tag . '-RM101',
        'idnumber' => $tag . '-RM101',
        'summary' => 'An introduction to finding, analysing and reporting evidence.',
        'format' => 'topics',
        'numsections' => 3,
        'enablecompletion' => 1,
    ]);
    mtrace('created course');
}
foreach ($userdefs as $username => [, , $role]) {
    $context = context_course::instance($course->id);
    if (!is_enrolled($context, $users[$username])) {
        $generator->enrol_user($users[$username], $course->id, $role);
        mtrace("enrolled {$username} as {$role}");
    }
}
foreach ($comps as $compid) {
    api::add_competency_to_course($course->id, $compid);
}

// Sections and activities. The restriction of each assignment names the competency before it.
$sections = [
    1 => 'Finding evidence',
    2 => 'Working with data',
    3 => 'Reporting',
];
foreach ($sections as $number => $name) {
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => $number]);
    if ($section && $section->name !== $name && $section->name === null) {
        course_update_section($course, $section, ['name' => $name]);
    }
}
$activities = [
    [$tag . '-RM101_1', 1, 'page', 'Reading guide: judging a source', null],
    [$tag . '-RM101_2', 2, 'assign', 'Analyse a survey data set', $tag . '-C1'],
    [$tag . '-RM101_3', 3, 'assign', 'Write a short research report', $tag . '-C2'],
];
$cmids = [];
foreach ($activities as [$cmidnumber, $section, $modname, $name, $needs]) {
    $cmid = $DB->get_field('course_modules', 'id', ['course' => $course->id, 'idnumber' => $cmidnumber]);
    if ($cmid) {
        mtrace("found activity {$name}");
    } else {
        $record = [
            'course' => $course->id,
            'section' => $section,
            'name' => $name,
            'idnumber' => $cmidnumber,
            'intro' => '<p>' . s($name) . '.</p>',
            'introformat' => FORMAT_HTML,
        ];
        if ($modname === 'page') {
            $record['content'] = '<p>Check who wrote a source, when, and what evidence it gives.</p>';
        } else {
            $record['assignsubmission_onlinetext_enabled'] = 1;
            $record['duedate'] = 0;
        }
        $cmid = (int) $generator->create_module($modname, $record)->cmid;
        if ($needs !== null) {
            $availability = json_encode([
                'op' => '&',
                'c' => [[
                    'type' => 'competency',
                    'competencyid' => $comps[$needs],
                    'proficient' => 1,
                    'scope' => 'course',
                ]],
                'showc' => [true],
            ]);
            $DB->set_field('course_modules', 'availability', $availability, ['id' => $cmid]);
        }
        mtrace("created activity {$name}");
    }
    $cmids[$cmidnumber] = (int) $cmid;
}
rebuild_course_cache($course->id, true);

// One student already proficient in "Source evaluation" in this course; a rating is never replaced.
$ucc = \core_competency\user_competency_course::get_record([
    'userid' => $users['acdemo.s01'],
    'courseid' => $course->id,
    'competencyid' => $comps[$tag . '-C1'],
]);
if ($ucc && $ucc->get('grade') !== null) {
    mtrace('found rating of acdemo.s01');
} else {
    api::grade_competency_in_course(
        $course->id,
        $users['acdemo.s01'],
        $comps[$tag . '-C1'],
        2,
        'Source evaluation task passed in the first week.'
    );
    mtrace('rated acdemo.s01 proficient in Source evaluation');
}

mtrace("course id {$course->id}; cmids " . implode(',', $cmids));

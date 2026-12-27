# Changelog

All notable changes to this project will be documented in this file.

## [1.2.2]

Version `2026101203`, for Moodle 4.5 to 5.3. No database changes.

### Upgrading from 1.2.1

- Nothing to configure, and no stored restriction or setting changes. Every restriction evaluates as before.
- Cleanup tasks queued before the upgrade run with the new code, the first of them for all.
- The log of the cleanup task is worded differently: it names every competency it cleaned up after in one line,
  and the lines of the items it changed no longer repeat the competency. Adjust any script that reads it.

### Fixed

- With "Clean up restrictions on competency deletion" enabled, a restriction a teacher saves while the
  cleanup is running is no longer overwritten with the older one the cleanup had read. The cleanup locks each
  item it changes, works from the restriction the item holds at that moment, and records that one in its log
  as the previous restriction.

### Changed

- Deleting a competency framework scans the activities and sections of the site once instead of once for each
  of its competencies: the first cleanup task to run does the work of all that wait in the queue.
- A course page no longer looks up the name of each competency its restrictions use to evaluate them; the
  name is read only where a restriction is described.

### Package and documentation

- The package carries `LICENSE` beside `COPYING.txt`, both the GNU GPL v3 text, and no longer the configuration
  files of the development tools (`phpcs.xml.dist`, `phpunit.xml.dist`).
- Release zips and GitHub downloads carry `lang/pt_br`; the package of the Moodle plugins directory is
  English-only, and sites that install from there get the translation through AMOS.
- The code adapted from availability_cohort (the cleanup on competency deletion and its tests) and
  from availability_competencies (the test data generator) keeps its holders' copyright lines.
- README: a "Data stored" section (no tables and no personal data; what core keeps for a
  restriction and for the cleanup task), the setting's stored name, the requirements and a
  "Translations" section.
- Tests: `tests/marketplace_readiness_test.php` pins the licence files, the languages shipped,
  data-only lang files, setting names, the boilerplate and the privacy cover of core rows;
  `tests/upstream_credits_test.php` pins the upstream copyright lines. Mutation spec in `mutations/`.

## [1.2.1]

- Support Moodle 5.3; CI runs the full matrix on 5.3.
- A Behat scenario opens a restricted activity directly as a learner who does not meet the
  restriction. `require_login()` builds the restriction description before it sets the page
  context, which is why the competency name is formatted late (in core's `info::format_info()`) and
  never with `format_string()` in `get_description()`; a `format_string()` there raises the
  "$PAGE->context was not set" debugging notice. The same defect was fixed in
  moodle-an-hochschulen/moodle-availability_cohort (issue #22); this plugin has avoided it since
  1.2.0.

## [1.2.0]

### Upgrading from 1.0.x or 1.1.0

The upgrade changes no stored data: restrictions saved by earlier versions have no scope and keep
reading the course rating, and the form shows them as "Yes – In this course" or "No – In this course".
Some restrictions do evaluate differently, and a few open to learners who did not have access before:

- A restriction on a competency no longer linked to the course was closed for everyone; it now
  follows the ratings, so learners rated proficient in the course get access.
- A restriction requiring **not** to be proficient in a competency that was deleted, or that names no
  competency (the form of earlier versions could save a restriction without one when its competency
  had been unlinked), was closed for everyone; it is now met by everyone.
- Pages that failed for guests, for roles without `moodle/competency:coursecompetencyview` and while
  competencies were disabled now load and evaluate the restrictions.
- Restoring, importing or duplicating now keeps competency restrictions instead of dropping them,
  which opened the item to everyone.

Recommended steps:

1. Back up the database; the plugin cannot be downgraded otherwise.
2. Keep a copy of the current restrictions, the only way to recover a competency the old form already
   lost, for example `SELECT id, course, availability FROM mdl_course_modules WHERE availability LIKE
   '%"type":"competency"%'` and the same on `mdl_course_sections` (adjust the table prefix).
3. Upgrade every site that exchanges course backups at the same time: earlier versions read a
   "Global" restriction as "In this course".
4. Upgrade in maintenance mode and run
   `php availability/condition/competency/cli/report_conditions.php` (under `public/` on Moodle 5.1
   and later). Review each restriction it lists as `nocompetency`, `missing` or `notlinked`, for
   example by choosing its competency again or linking the competency to the course, before leaving
   maintenance mode.
5. Decide whether to enable "Clean up restrictions on competency deletion" on the upgrade settings
   page. It stays disabled unless enabled, and deletions made before the upgrade are not revisited.

### Changes

- Feature: each condition now reads either the rating given in the course ("Yes – In this course",
  "No – In this course") or the learner's global proficiency ("Yes – Global", "No – Global"). The
  choice is stored as `scope` in the condition; conditions saved before this release carry no scope
  and keep reading the course rating. The restriction text says "in this course" for the course
  rating and nothing more for the global one ("You must be proficient in the competency X"). Idea of
  evaluating the global proficiency from ssystems-de/moodle-availability_competencies (ssystems GmbH).
- Bugfix: evaluating a restriction no longer goes through the competency API, which threw for guests,
  for roles without `moodle/competency:coursecompetencyview` and whenever competencies were disabled,
  breaking the whole course page. The stored ratings are read directly, which also stops a record being
  created in `competency_usercompcourse` on every first read. Approach from
  ssystems-de/moodle-availability_competencies (ssystems GmbH).
- Behaviour change: a rating keeps counting after its competency is unlinked from the course, after the
  course is moved to another category and while competencies are disabled; these only stop new ratings.
  A competency that no longer exists counts as not proficient, so a "not proficient" restriction on it
  is met.
- Bugfix: restoring or duplicating no longer drops the condition (which opened the item to everyone).
  The competency is remapped through the restore mapping; on another site without a mapping the
  condition points at no competency and the restore log says so. Approach from
  ssystems-de/moodle-availability_competencies (ssystems GmbH).
- Bugfix: editing an item whose competency is no longer linked to the course silently replaced the
  competency with none. The form now keeps the stored competency as an option marked as not linked, so
  saving the item never drops its condition. Flagging such a competency in the form, and reporting an
  unchosen competency with its own message ("Select a competency."), are ideas from
  ssystems-de/moodle-availability_competencies (ssystems GmbH), which flags it with a badge; keeping it
  selectable is this plugin's own.
- The competency list in the form is sorted alphabetically for the current language and built once
  per form. Idea from ssystems-de/moodle-availability_competencies (ssystems GmbH).
- Restriction descriptions defer formatting the competency name to core, as core requires for
  descriptions built while the course cache is populated. Also done in
  ssystems-de/moodle-availability_competencies (ssystems GmbH).
- The form uses the select class of each Moodle branch (`custom-select` on 4.5, `form-select` from
  5.0) and the Bootstrap 5 spacing utilities, which 4.5 bridges.
- Ratings are read once per user and course per request and refreshed when evidence is added, an
  idea from ssystems-de/moodle-availability_competencies (ssystems GmbH).
- A condition with a negative competency ID is rejected as corrupt; 0 stays valid, as it is what a
  restore stores for a competency it could not map.
- The description of the "Clean up restrictions on competency deletion" setting now says what an
  orphaned restriction does: nobody counts as proficient in a deleted competency.
- README: how the plugin works, its (absent) capabilities, the Moodle releases it supports, and a note
  on setting "Upon course completion" to "Do nothing" for competencies linked only to restrict access.
- New read-only command line report, `cli/report_conditions.php`, listing the restrictions whose
  competency is none (for example saved by the form of earlier versions), deleted or no longer linked
  to the course, with the link to edit each activity or section.
- CI now calls the moodle-an-hochschulen reusable workflow once per supported branch (4.05, 5.00,
  5.01, 5.02), with pushes limited to main and MOODLE_*_STABLE and superseded pull request runs
  cancelled.
- Behat: a data generator for activity restrictions, adapted from the one of
  ssystems-de/moodle-availability_competencies (ssystems GmbH), and a scenario checking that editing an
  activity keeps a restriction on a competency no longer linked to the course.
- Behaviour change of the cleanup on competency deletion: it removes only the conditions on the deleted
  competency that can never be met again (a "proficient" condition, or a "not proficient" one under a
  "must not" group), taking the negation of enclosing groups into account. Conditions the deleted
  competency now always meets stay: removing them, as 1.1.0 did, could make an item unavailable, for
  example "not proficient in X, or date", open to everyone, became "date". The task's log keeps each
  changed item's previous restriction. Restrictions already removed by 1.1.0 cannot be restored.
- The cleanup of restrictions on a deleted competency now runs in an ad hoc task, one per competency,
  instead of scanning every activity and section inside the request that deleted it (a framework
  deletion fired one site-wide scan per competency). It also no longer drops a nested restriction set
  that was already empty, which changed the access of items that never named the deleted competency.
- Ratings read during a request are kept for at most a minute and a thousand entries, so a long-lived
  process such as a cron runner sees ratings given meanwhile in another process.
- Tests: the condition is now tested against the database (scopes, unlinking, disabled competencies,
  missing competencies, guests, capability overrides, restore, duplication), plus the frontend, the
  cleanup setting (off when never saved, registered disabled by default), Behat scenarios for the form
  and a check of the form's Bootstrap class names. Wiping the static
  cache in setUp() and creating the backup_ids temporary table for the restore tests follow the tests
  of ssystems-de/moodle-availability_competencies (ssystems GmbH).

## [1.1.0]

- Bugfix (ported from moodle-an-hochschulen/moodle-availability_cohort): optionally remove orphaned
  competency restrictions when a competency is deleted, so that affected activities and sections do
  not stay hidden from everyone. Controlled by the new admin setting "Clean up restrictions on
  competency deletion" (disabled by default).
- Fix phpcs warnings (final test classes, coverage annotations, lang string ordering, inline comment)
- Rebuild the YUI form module build files from source with the core grunt toolchain

## [1.0.1]

- Add Privacy API support (null_provider — no personal data stored)
- Refactor YUI form module: add GPL header, JSDoc, and Moodle code style
- Add YUI module metadata file (yui/src/form/meta/form.json)

## [1.0]

- Initial stable release for Moodle 4.5 and 5.1
- Competency-based availability restrictions for activities and sections
- Support for single and multiple competency requirements
- Proficiency level matching
- YUI-based form interface for teachers
- Proper integration with Moodle's availability API

## [Previous]

- Bootstrap Update: Replace custom-select class with form-select
- Initial commit: Plugin structure and competency check

<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace report_completiondoctor\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/completion/criteria/completion_criteria_activity.php');
require_once($CFG->dirroot . '/completion/criteria/completion_criteria_role.php');
require_once($CFG->dirroot . '/completion/criteria/completion_criteria_self.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

// The attribute comes before the docblock: moodle-cs reads @covers from a docblock directly above the
// class when it checks against Moodle 4.5, and PHPUnit 11 (Moodle 5.x) reads the attribute.
#[\PHPUnit\Framework\Attributes\CoversClass(scan::class)]
/**
 * Tests for the Completion Doctor course scan.
 *
 * @package    report_completiondoctor
 * @category   test
 * @copyright  2026 Hooknot Digital <rohin@hooknotdigital.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_completiondoctor\local\scan
 */
final class scan_test extends \advanced_testcase {
    /**
     * Keep completion and availability enabled and both completion tasks healthy.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('enableavailability', 1);
        $now = time();
        $this->set_task('\\core\\task\\completion_regular_task', ['lastruntime' => $now - 30, 'nextruntime' => $now + 30]);
        $this->set_task(
            '\\core\\task\\completion_daily_task',
            ['lastruntime' => $now - HOURSECS, 'nextruntime' => $now + 20 * HOURSECS]
        );
    }

    /**
     * Learners with the same main blocker on the same activity group together even when their
     * individual verdict text differs (for instance different grades or remaining rules), and
     * learners with different blockers stay in separate groups.
     */
    public function test_groups_by_stable_blocker_and_activity(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $quiz = $generator->create_module('assign', [
            'course' => $course->id,
            'name' => 'Quiz 2',
            'grade' => 100,
            'gradepass' => 50,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 1,
            'completionsubmit' => 1,
        ]);
        $reading = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading A',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$quiz->cmid, $reading->cmid]);

        $s1 = $generator->create_and_enrol($course, 'student', ['firstname' => 'Alice', 'lastname' => 'Alpha']);
        $s2 = $generator->create_and_enrol($course, 'student', ['firstname' => 'Bob', 'lastname' => 'Beta']);
        $s3 = $generator->create_and_enrol($course, 'student', ['firstname' => 'Cara', 'lastname' => 'Gamma']);

        $this->grade($course, $quiz, $s1, 30);
        $this->grade($course, $quiz, $s2, 42);
        $this->submit_assign($quiz->id, $s2->id);
        $this->grade($course, $quiz, $s3, 80);
        $this->submit_assign($quiz->id, $s3->id);
        $this->complete_activity($course, (int) $quiz->cmid, $s3);

        $data = (new scan(get_course($course->id)))->run();

        $this->assertSame('', $data['empty']);
        $this->assertCount(2, $data['groups']);
        $this->assertSame('grade:cm:' . $quiz->cmid, $data['groups'][0]['key']);
        $this->assertSame(2, $data['groups'][0]['count']);
        $this->assertSame(
            '2 learners: ' . get_string('scangroupgrade', 'report_completiondoctor', 'Quiz 2'),
            $data['groups'][0]['heading']
        );
        // The heading covers both learners, so it holds neither grade.
        $this->assertStringNotContainsString('30', $data['groups'][0]['heading']);
        $this->assertStringNotContainsString('42', $data['groups'][0]['heading']);
        $this->assertSame('notdonemanual:cm:' . $reading->cmid, $data['groups'][1]['key']);
        $this->assertSame(1, $data['groups'][1]['count']);
    }

    /**
     * Every learner's blocker shown by the scan equals the first entry of engine::diagnose()
     * (or the verdict message when requirements look met without task problems).
     */
    public function test_main_blocker_matches_single_diagnosis(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $assign = $generator->create_module('assign', [
            'course' => $course->id,
            'name' => 'Essay',
            'grade' => 100,
            'gradepass' => 50,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 1,
        ]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Locked page',
            'completion' => COMPLETION_TRACKING_MANUAL,
            'availability' => json_encode(\core_availability\tree::get_root_json([
                \availability_date\condition::get_json('>=', time() + DAYSECS),
            ])),
        ]);
        $manual = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Checklist',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$assign->cmid, $page->cmid, $manual->cmid]);

        $failing = $generator->create_and_enrol($course, 'student', ['lastname' => 'Adams']);
        $restricted = $generator->create_and_enrol($course, 'student', ['lastname' => 'Baker']);
        $notdone = $generator->create_and_enrol($course, 'student', ['lastname' => 'Clark']);
        $notrechecked = $generator->create_and_enrol($course, 'student', ['lastname' => 'Davis']);

        $this->grade($course, $assign, $failing, 25);
        $this->grade($course, $assign, $restricted, 80);
        $this->complete_activity($course, (int) $assign->cmid, $restricted);

        $this->grade($course, $assign, $notdone, 80);
        $this->complete_activity($course, (int) $assign->cmid, $notdone);
        $this->complete_activity($course, (int) $page->cmid, $notdone);

        $this->grade($course, $assign, $notrechecked, 80);
        $this->complete_activity($course, (int) $assign->cmid, $notrechecked);
        $this->complete_activity($course, (int) $page->cmid, $notrechecked);
        $DB->insert_record('course_modules_completion', [
            'coursemoduleid' => $manual->cmid,
            'userid' => $notrechecked->id,
            'completionstate' => COMPLETION_COMPLETE,
            'timemodified' => time(),
        ]);
        \cache::make('core', 'completion')->purge();
        $manualcriterion = $DB->get_record('course_completion_criteria', [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'moduleinstance' => $manual->cmid,
        ], '*', MUST_EXIST);
        $DB->insert_record('course_completion_crit_compl', [
            'userid' => $notrechecked->id,
            'course' => $course->id,
            'criteriaid' => $manualcriterion->id,
            'timecompleted' => time(),
        ]);
        $DB->set_field('course_completions', 'reaggregate', 0, ['course' => $course->id, 'userid' => $notrechecked->id]);

        $course = get_course($course->id);
        $data = (new scan($course))->run();

        $byuser = [];
        foreach ($data['groups'] as $group) {
            foreach ($group['learners'] as $entry) {
                $byuser[$entry['id']] = $entry['blocker'];
            }
        }

        foreach ([$failing, $restricted, $notdone, $notrechecked] as $user) {
            $diagnosis = (new engine($course, $user))->diagnose();
            $expected = $diagnosis['verdict']['blockers'][0]['text'] ?? $diagnosis['verdict']['message'];
            $this->assertSame($expected, $byuser[(int) $user->id]);
        }
    }

    /**
     * Separate groups: a non-editing teacher sees and counts only learners in their own groups,
     * while an editing teacher sees everyone.
     */
    public function test_separate_groups_restrict_learners_and_counts(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course([
            'enablecompletion' => 1,
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);

        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $editor = $generator->create_and_enrol($course, 'editingteacher');
        $mine = $generator->create_and_enrol($course, 'student', ['firstname' => 'My', 'lastname' => 'Learner']);
        $other = $generator->create_and_enrol($course, 'student', ['firstname' => 'Other', 'lastname' => 'Learner']);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $mine->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $other->id]);
        $course = get_course($course->id);

        $this->setUser($teacher);
        $data = (new scan($course))->run();
        $this->assertSame(1, $data['total']);
        $this->assertSame(get_string('scansummaryonegroups', 'report_completiondoctor'), $data['summary']);
        $this->assertSame([(int) $mine->id], array_column($data['groups'][0]['learners'], 'id'));

        $this->setUser($editor);
        $all = (new scan($course))->run();
        $this->assertSame(2, $all['total']);
        $this->assertSame(2, $all['groups'][0]['count']);
    }

    /**
     * Learners with a suspended enrolment or suspended site account, and teachers, are excluded.
     */
    public function test_suspended_and_non_tracked_users_are_excluded(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);

        $active = $generator->create_and_enrol($course, 'student');
        $generator->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $generator->create_and_enrol($course, 'student', ['suspended' => 1]);
        $generator->create_and_enrol($course, 'editingteacher');

        $data = (new scan(get_course($course->id)))->run();

        $this->assertSame(1, $data['total']);
        $this->assertSame([(int) $active->id], array_column($data['groups'][0]['learners'], 'id'));
    }

    /**
     * Large courses work in pages of 25 learners in a stable order and state which slice the
     * counts cover without showing the page count as the course total.
     */
    public function test_paging_diagnoses_one_page_and_states_range(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);

        for ($i = 1; $i <= 28; $i++) {
            $generator->create_and_enrol($course, 'student', [
                'firstname' => 'Learner',
                'lastname' => sprintf('User%02d', $i),
            ]);
        }
        $course = get_course($course->id);

        $page0 = (new scan($course))->run(0);
        $this->assertTrue($page0['ispaged']);
        $this->assertSame(28, $page0['total']);
        $this->assertSame(1, $page0['from']);
        $this->assertSame(25, $page0['to']);
        $this->assertStringContainsString('Learners 1 to 25 of 28', $page0['summary']);
        $this->assertSame(25, $page0['groups'][0]['count']);
        $this->assertStringStartsWith('25 learners:', $page0['groups'][0]['heading']);
        $this->assertSame('Learner User01', $page0['groups'][0]['learners'][0]['name']);
        $this->assertSame('Learner User25', $page0['groups'][0]['learners'][24]['name']);

        $page1 = (new scan($course))->run(1);
        $this->assertTrue($page1['ispaged']);
        $this->assertSame(28, $page1['total']);
        $this->assertSame(26, $page1['from']);
        $this->assertSame(28, $page1['to']);
        $this->assertStringContainsString('Learners 26 to 28 of 28', $page1['summary']);
        $this->assertSame(3, $page1['groups'][0]['count']);
        $this->assertSame('Learner User26', $page1['groups'][0]['learners'][0]['name']);
        $this->assertSame('Learner User28', $page1['groups'][0]['learners'][2]['name']);

        // Out-of-range pages clamp safely.
        $clamped = (new scan($course))->run(99);
        $this->assertSame(1, $clamped['page']);
        $this->assertSame(3, $clamped['groups'][0]['count']);
    }

    /**
     * One learner whose diagnosis throws an exception does not break the scan; that learner
     * appears as "could not be checked".
     */
    public function test_failing_learner_shows_could_not_be_checked(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);
        $healthy = $generator->create_and_enrol($course, 'student', ['lastname' => 'Alpha']);
        $broken = $generator->create_and_enrol($course, 'student', ['lastname' => 'Beta']);
        $course = get_course($course->id);

        $brokenid = (int) $broken->id;
        $scan = new class ($course, $brokenid) extends scan {
            /** @var int User id that throws during diagnosis. */
            private $brokenid;

            /**
             * Store the failing user id.
             *
             * @param \stdClass $course Course record.
             * @param int $brokenid User id to fail on.
             */
            public function __construct(\stdClass $course, int $brokenid) {
                parent::__construct($course);
                $this->brokenid = $brokenid;
            }

            /**
             * Throw for the chosen learner and diagnose everyone else normally.
             *
             * @param \stdClass $user Learner record.
             * @return array|null
             */
            protected function diagnose_learner(\stdClass $user): ?array {
                if ((int) $user->id === $this->brokenid) {
                    throw new \RuntimeException('Simulated diagnosis failure');
                }
                return parent::diagnose_learner($user);
            }
        };

        $data = $scan->run();

        $this->assertDebuggingCalled('Completion Doctor could not check user ' . $brokenid . ': RuntimeException');
        $this->assertCount(2, $data['groups']);
        $this->assertSame('notdonemanual:cm:' . $page->cmid, $data['groups'][0]['key']);
        $this->assertSame([(int) $healthy->id], array_column($data['groups'][0]['learners'], 'id'));
        $this->assertSame('1 learner: could not be checked', $data['groups'][1]['heading']);
        $this->assertSame([(int) $broken->id], array_column($data['groups'][1]['learners'], 'id'));
        $this->assertSame(
            get_string('scanlearnerfailed', 'report_completiondoctor'),
            $data['groups'][1]['learners'][0]['blocker']
        );
    }

    /**
     * Empty state: everyone complete (both for the whole course and within separate groups).
     */
    public function test_empty_state_everyone_complete(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course([
            'enablecompletion' => 1,
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);

        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $done = $generator->create_and_enrol($course, 'student');
        $incomplete = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $done->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $incomplete->id]);
        $this->complete_activity($course, (int) $page->cmid, $done);
        (new \completion_completion(['course' => $course->id, 'userid' => $done->id]))->mark_complete();
        $course = get_course($course->id);

        $this->setUser($teacher);
        $groupdata = (new scan($course))->run();
        $this->assertSame('everyonecomplete', $groupdata['empty']);
        $this->assertTrue($groupdata['iscomplete']);
        $this->assertSame(get_string('scanemptyeveryonecompletegroups', 'report_completiondoctor'), $groupdata['emptymessage']);

        // Complete the second learner too so the whole course is complete.
        $this->setAdminUser();
        $this->complete_activity($course, (int) $page->cmid, $incomplete);
        (new \completion_completion(['course' => $course->id, 'userid' => $incomplete->id]))->mark_complete();
        $alldata = (new scan($course))->run();
        $this->assertSame('everyonecomplete', $alldata['empty']);
        $this->assertTrue($alldata['iscomplete']);
        $this->assertSame(get_string('scanemptyeveryonecomplete', 'report_completiondoctor'), $alldata['emptymessage']);
    }

    /**
     * A last page with one learner on it is worded for one learner.
     */
    public function test_page_with_one_learner_is_worded_for_one(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $page = $generator->create_module('page', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $this->set_activity_criteria($course, [$page->cmid]);
        for ($i = 1; $i <= 26; $i++) {
            $generator->create_and_enrol($course, 'student');
        }

        $data = (new scan(get_course($course->id)))->run(1);

        $this->assertSame(
            'Learner 26 of the 26 in this course who have not completed it. The counts below cover this 1 learner.',
            $data['summary']
        );
    }

    /**
     * Empty state: no course completion criteria set.
     */
    public function test_empty_state_no_criteria(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $generator->create_and_enrol($course, 'student');

        $data = (new scan(get_course($course->id)))->run();

        $this->assertSame('nocriteria', $data['empty']);
        $this->assertFalse($data['iscomplete']);
        // A learner's activities can be checked all the same.
        $this->assertSame(
            'No course completion criteria are set yet, so the course cannot be marked complete.'
                . ' You can still choose a learner above to check their activities.',
            $data['emptymessage']
        );
        $this->assertCount(1, $data['emptyactions']);
    }

    /**
     * With no criteria set, a viewer is told to choose a learner only when there is one to choose.
     */
    public function test_empty_state_no_criteria_and_no_learner_to_choose(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course([
            'enablecompletion' => 1,
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $course = get_course($course->id);
        $nocriteria = get_string('scanemptynocriteria', 'report_completiondoctor');

        // Nobody to check in the course yet.
        $data = (new scan($course))->run();
        $this->assertSame('nocriteria', $data['empty']);
        $this->assertSame($nocriteria, $data['emptymessage']);

        // A learner is there, but this teacher is in no group: they are told why they find nobody.
        $generator->create_and_enrol($course, 'student');
        $this->setUser($teacher);
        $data = (new scan($course))->run();
        $this->assertSame('nocriteria', $data['empty']);
        $this->assertStringStartsWith($nocriteria, $data['emptymessage']);
        $this->assertStringEndsWith(get_string('nogroupsnotice', 'report_completiondoctor'), $data['emptymessage']);
        $this->assertStringNotContainsString('choose a learner', $data['emptymessage']);
    }

    /**
     * A condition on an activity of a removed type is a criterion, also when it is the only one.
     */
    public function test_only_condition_is_an_activity_of_a_removed_type(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $learners = [$generator->create_and_enrol($course, 'student'), $generator->create_and_enrol($course, 'student')];
        $DB->insert_record('course_completion_criteria', ['course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY, 'module' => 'gone', 'moduleinstance' => 99999999]);

        $data = (new scan(get_course($course->id)))->run();

        $this->assertSame('', $data['empty']);
        $this->assertSame(['missing:cm:99999999'], array_column($data['groups'], 'key'));
        $this->assertEqualsCanonicalizing(
            array_map(fn(\stdClass $learner): int => (int) $learner->id, $learners),
            array_column($data['groups'][0]['learners'], 'id')
        );
    }

    /**
     * The learners of a page share what is the same for the whole course.
     */
    public function test_learners_of_a_page_share_what_is_the_same_for_the_course(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $generator->create_and_enrol($course, 'student');
        $DB->insert_record('course_completion_criteria', ['course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY, 'module' => 'gone', 'moduleinstance' => 99999999]);

        $scan = new scan(get_course($course->id));
        $scan->run();

        $shared = (new \ReflectionProperty($scan, 'shared'))->getValue($scan);
        $this->assertTrue(isset($shared['missingactivities']));
    }

    /**
     * A cause that is the same for all learners of a group is said in full once, above its table.
     */
    public function test_cause_shared_by_a_group_is_said_once(): void {
        global $DB, $OUTPUT;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $generator->create_and_enrol($course, 'student');
        $DB->insert_record('course_completion_criteria', ['course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY, 'module' => 'gone', 'moduleinstance' => 99999999]);
        $gone = get_string('missingactivity', 'report_completiondoctor', 'gone');
        $text = get_string('problemmissing', 'report_completiondoctor', $gone);

        // One learner: the row says it.
        $group = (new scan(get_course($course->id)))->run()['groups'][0];
        $this->assertSame('', $group['cause']);
        $this->assertSame('', $group['learners'][0]['short']);
        $this->assertSame($text, $group['learners'][0]['blocker']);

        $generator->create_and_enrol($course, 'student');
        $generator->create_and_enrol($course, 'student');
        $data = (new scan(get_course($course->id)))->run();
        $this->assertCount(1, $data['groups']);
        $this->assertSame(get_string('scansharedcause', 'report_completiondoctor', $text), $data['groups'][0]['cause']);
        $short = get_string('scangroupmissing', 'report_completiondoctor', $gone);
        $this->assertSame([$short, $short, $short], array_column($data['groups'][0]['learners'], 'short'));

        $html = $OUTPUT->render_from_template('report_completiondoctor/scan', $data);
        $this->assertSame(1, substr_count($html, 'Saving the course completion conditions again removes it.'));
        $this->assertSame(3, substr_count($html, '<td>' . s($short) . '</td>'));
    }

    /**
     * What is different for one learner stays in their row, next to the short form of the shared cause.
     */
    public function test_shared_cause_leaves_the_rest_in_the_row(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $assign = $generator->create_module('assign', [
            'course' => $course->id,
            'name' => 'Essay',
            'visible' => 0,
            'grade' => 100,
            'gradepass' => 50,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 1,
        ]);
        $this->set_activity_criteria($course, [$assign->cmid]);
        $failing = $generator->create_and_enrol($course, 'student', ['lastname' => 'Adams']);
        $generator->create_and_enrol($course, 'student', ['lastname' => 'Baker']);
        $this->grade($course, $assign, $failing, 30);

        $group = (new scan(get_course($course->id)))->run()['groups'][0];

        $this->assertSame(2, $group['count']);
        $hidden = get_string('problemhidden', 'report_completiondoctor', 'Essay');
        $this->assertSame(get_string('scansharedcause', 'report_completiondoctor', $hidden), $group['cause']);
        $label = get_string('scangrouphiddenactivity', 'report_completiondoctor', 'Essay');
        $this->assertStringStartsWith($label . '. Essay: grade 30.00', $group['learners'][0]['short']);
        $this->assertStringNotContainsString($hidden, $group['learners'][0]['short']);
        $this->assertSame($label, $group['learners'][1]['short']);
    }

    /**
     * A learner's own result stays in their row, also when others have the same one.
     */
    public function test_own_results_are_not_a_shared_cause(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $assign = $generator->create_module('assign', [
            'course' => $course->id,
            'name' => 'Essay',
            'grade' => 100,
            'gradepass' => 50,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 1,
        ]);
        $this->set_activity_criteria($course, [$assign->cmid]);
        $this->grade($course, $assign, $generator->create_and_enrol($course, 'student'), 30);
        $this->grade($course, $assign, $generator->create_and_enrol($course, 'student'), 30);

        $group = (new scan(get_course($course->id)))->run()['groups'][0];

        $this->assertSame(2, $group['count']);
        $this->assertSame('', $group['cause']);
        $this->assertSame(['', ''], array_column($group['learners'], 'short'));
    }

    /**
     * Empty state: completion switched off for the course or for the site.
     */
    public function test_empty_state_completion_off(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 0]);
        $generator->create_and_enrol($course, 'student');

        $coursedata = (new scan(get_course($course->id)))->run();
        $this->assertSame('completionoff', $coursedata['empty']);
        $this->assertSame(get_string('scanemptycourseoff', 'report_completiondoctor'), $coursedata['emptymessage']);

        $DB->set_field('course', 'enablecompletion', 1, ['id' => $course->id]);
        rebuild_course_cache($course->id, true);
        set_config('enablecompletion', 0);

        $sitedata = (new scan(get_course($course->id)))->run();
        $this->assertSame('completionoff', $sitedata['empty']);
        $this->assertSame(get_string('scanemptysiteoff', 'report_completiondoctor'), $sitedata['emptymessage']);
    }

    /**
     * Empty state: no learners the viewer may see (empty course, or separate-groups viewer in no group).
     */
    public function test_empty_state_no_learners(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course([
            'enablecompletion' => 1,
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $course = get_course($course->id);

        // No learners enrolled at all.
        $this->setAdminUser();
        $emptycourse = (new scan($course))->run();
        $this->assertSame('nolearners', $emptycourse['empty']);
        $this->assertSame(get_string('scanemptynolearners', 'report_completiondoctor'), $emptycourse['emptymessage']);

        // Enrol a learner in group 1 while the teacher is in no group.
        $group = $generator->create_group(['courseid' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $this->setUser($teacher);
        $nogroup = (new scan($course))->run();
        $this->assertSame('nolearners', $nogroup['empty']);
        $this->assertSame(get_string('nogroupsnotice', 'report_completiondoctor'), $nogroup['emptymessage']);
    }

    /**
     * The scan template escapes markup in names and renders learner diagnosis links.
     */
    public function test_scan_template_escapes_names_and_links_to_diagnosis(): void {
        global $OUTPUT;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $page = $generator->create_module('page', [
            'course' => $course->id,
            'name' => 'Q&A <b>bold</b>',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->set_activity_criteria($course, [$page->cmid]);
        $student = $generator->create_and_enrol($course, 'student', ['firstname' => 'Sam', 'lastname' => 'Student']);

        $data = (new scan(get_course($course->id)))->run();
        $html = $OUTPUT->render_from_template('report_completiondoctor/scan', $data);

        $link = new \moodle_url('/report/completiondoctor/index.php', ['courseid' => $course->id, 'userid' => $student->id]);
        $this->assertStringContainsString('href="' . $link->out() . '"', $html);
        $this->assertStringContainsString('Sam Student', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('Q&amp;A', $html);
    }

    // Helpers.

    /**
     * Set activity completion criteria on a course.
     *
     * @param \stdClass $course Course record.
     * @param int[] $cmids Course module ids.
     */
    private function set_activity_criteria(\stdClass $course, array $cmids): void {
        $data = (object) ['id' => $course->id, 'criteria_activity' => array_fill_keys($cmids, 1)];
        (new \completion_criteria_activity())->update_config($data);
    }

    /**
     * Give a learner a grade in an assignment's grade item.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $assign Assignment instance.
     * @param \stdClass $user User record.
     * @param float $grade Grade value.
     */
    private function grade(\stdClass $course, \stdClass $assign, \stdClass $user, float $grade): void {
        $item = \grade_item::fetch([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'assign',
            'iteminstance' => $assign->id,
            'itemnumber' => 0,
        ]);
        $item->update_final_grade($user->id, $grade, 'test');
    }

    /**
     * Record a submitted assignment record so the submission completion rule is satisfied.
     *
     * @param int $assignid Assignment instance id.
     * @param int $userid User id.
     */
    private function submit_assign(int $assignid, int $userid): void {
        global $DB;
        $DB->insert_record('assign_submission', [
            'assignment' => $assignid,
            'userid' => $userid,
            'status' => 'submitted',
            'latest' => 1,
            'attemptnumber' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Mark an activity complete for a learner and its course completion criterion.
     *
     * @param \stdClass $course Course record.
     * @param int $cmid Course module id.
     * @param \stdClass $user User record.
     */
    private function complete_activity(\stdClass $course, int $cmid, \stdClass $user): void {
        global $DB;
        $cm = get_fast_modinfo($course->id)->get_cm($cmid);
        (new \completion_info(get_course($course->id)))->update_state($cm, COMPLETION_COMPLETE, $user->id);
        $criterion = $DB->get_record('course_completion_criteria', [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'moduleinstance' => $cmid,
        ], '*', MUST_EXIST);
        $completion = new \completion_criteria_completion([
            'course' => $course->id,
            'userid' => $user->id,
            'criteriaid' => $criterion->id,
        ]);
        if (!$completion->is_complete()) {
            $completion->mark_complete();
        }
    }

    /**
     * Update fields on a scheduled task record.
     *
     * @param string $classname Fully qualified task class name with leading backslash.
     * @param array $fields Column values to set.
     */
    private function set_task(string $classname, array $fields): void {
        global $DB;
        $record = $DB->get_record('task_scheduled', ['classname' => $classname], '*', MUST_EXIST);
        foreach ($fields as $name => $value) {
            $record->$name = $value;
        }
        $DB->update_record('task_scheduled', $record);
    }

    /**
     * Learners who have used all quiz attempts without passing (Q1) group together under one
     * heading for the quiz, while a learner who passed is excluded from that group.
     */
    public function test_groups_learners_with_quiz_no_attempts_left(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $quizgenerator = $generator->get_plugin_generator('mod_quiz');
        $quiz = $quizgenerator->create_instance([
            'course' => $course->id,
            'name' => 'Final Quiz',
            'grade' => 100.0,
            'sumgrades' => 1.0,
            'attempts' => 1,
            'questionsperpage' => 0,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 1,
            'completionattemptsexhausted' => 0,
        ]);
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $cat = $questiongenerator->create_question_category();
        $question = $questiongenerator->create_question('numerical', null, ['category' => $cat->id]);
        quiz_add_quiz_question($question->id, $quiz);

        $item = \grade_item::fetch([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'quiz',
            'iteminstance' => $quiz->id,
            'itemnumber' => 0,
        ]);
        $item->gradepass = 50;
        $item->update();

        $this->set_activity_criteria($course, [(int) $quiz->cmid]);

        $s1 = $generator->create_and_enrol($course, 'student', ['firstname' => 'Alice', 'lastname' => 'Alpha']);
        $s2 = $generator->create_and_enrol($course, 'student', ['firstname' => 'Bob', 'lastname' => 'Beta']);
        $passed = $generator->create_and_enrol($course, 'student', ['firstname' => 'Cara', 'lastname' => 'Gamma']);

        $this->finish_quiz_attempt($quiz, $s1, [1 => ['answer' => '0']]);
        $this->finish_quiz_attempt($quiz, $s2, [1 => ['answer' => '0']]);
        $this->finish_quiz_attempt($quiz, $passed, [1 => ['answer' => '3.14']]);
        $this->complete_activity($course, (int) $quiz->cmid, $passed);
        (new \completion_completion(['course' => $course->id, 'userid' => $passed->id]))->mark_complete();

        $data = (new scan(get_course($course->id)))->run();

        $this->assertSame('', $data['empty']);
        $this->assertCount(1, $data['groups']);
        $this->assertSame('quiznoattempts:cm:' . $quiz->cmid, $data['groups'][0]['key']);
        $this->assertSame(2, $data['groups'][0]['count']);
        $this->assertSame(
            '2 learners: ' . get_string('scangroupquiznoattempts', 'report_completiondoctor', 'Final Quiz'),
            $data['groups'][0]['heading']
        );
        $names = array_column($data['groups'][0]['learners'], 'name');
        $this->assertSame(['Alice Alpha', 'Bob Beta'], $names);
    }

    /**
     * Start, submit responses to, and finish a quiz attempt for a learner.
     *
     * @param \stdClass $quiz
     * @param \stdClass $user
     * @param array $tosubmit Responses keyed by slot number.
     */
    private function finish_quiz_attempt(\stdClass $quiz, \stdClass $user, array $tosubmit): void {
        $quizobj = \mod_quiz\quiz_settings::create((int) $quiz->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);

        $timenow = time();
        $attempt = quiz_create_attempt($quizobj, 1, false, $timenow, false, (int) $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $timenow);
        quiz_attempt_save_started($quizobj, $quba, $attempt);

        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submitted_actions($timenow, false, $tosubmit);
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        if (method_exists($attemptobj, 'process_submit')) {
            // Moodle 5.0 and later submit first and grade after.
            $attemptobj->process_submit($timenow, false);
            $attemptobj->process_grade_submission($timenow);
        } else {
            $attemptobj->process_finish($timenow, false);
        }
    }
}

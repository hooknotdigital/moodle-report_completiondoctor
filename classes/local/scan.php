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

use completion_info;
use context_course;
use context_system;
use moodle_url;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/completionlib.php');

/**
 * Course scan: summarises who has not completed a course and what blocks them, one page at a time.
 *
 * Read-only. Uses engine::diagnose() as the single source of truth for each learner's main
 * blocker and learners::incomplete_page() for access, separate groups and paging.
 *
 * @package    report_completiondoctor
 * @copyright  2026 Hooknot Digital <rohin@hooknotdigital.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scan {
    /** @var int Learners diagnosed per page load. */
    public const PAGE_SIZE = learners::SCAN_PAGE_SIZE;

    /** @var string Group key for a learner whose diagnosis threw an error. */
    protected const ERROR_KEY = 'error:checkfailed';

    /** @var int Sort order placing failed checks after normal blocker groups. */
    protected const ERROR_ORDER = 1000;

    /** @var \stdClass Course record. */
    protected $course;

    /** @var context_course Course context. */
    protected $context;

    /** @var \ArrayObject What the diagnoses have in common, so that it is looked up once (see engine). */
    protected $shared;

    /**
     * Set up a scan for one course.
     *
     * @param \stdClass $course Course record.
     */
    public function __construct(\stdClass $course) {
        $this->course = $course;
        $this->context = context_course::instance($course->id);
        $this->shared = new \ArrayObject();
    }

    /**
     * Run the scan for one page of incomplete learners and return template-ready data.
     *
     * @param int $page Zero-based page index.
     * @param int $perpage Learners per page.
     * @return array Data for templates/scan.mustache.
     */
    public function run(int $page = 0, int $perpage = self::PAGE_SIZE): array {
        global $DB;
        if (!completion_info::is_enabled_for_site()) {
            return $this->setting_empty_state(
                'completionoff',
                'scanemptysiteoff',
                has_capability('moodle/site:config', context_system::instance())
                    ? new moodle_url('/admin/settings.php', ['section' => 'optionalsubsystems'])
                    : null,
                'linkadvancedfeatures',
                'askadmin'
            );
        }

        if (empty($this->course->enablecompletion)) {
            return $this->setting_empty_state(
                'completionoff',
                'scanemptycourseoff',
                has_capability('moodle/course:update', $this->context)
                    ? new moodle_url('/course/edit.php', ['id' => $this->course->id])
                    : null,
                'linkcoursesettings',
                'askeditor'
            );
        }

        // Not completion_info::has_criteria(): newer versions of Moodle leave out the conditions on
        // activities whose type was removed, and those keep the course incomplete.
        if (!$DB->record_exists('course_completion_criteria', ['course' => $this->course->id])) {
            $result = $this->setting_empty_state(
                'nocriteria',
                'scanemptynocriteria',
                has_capability('moodle/course:update', $this->context)
                    ? new moodle_url('/course/completion.php', ['id' => $this->course->id])
                    : null,
                'linkcompletionsettings',
                'askeditor'
            );
            // Activities can be checked all the same, when there is a learner to choose.
            $note = null;
            if (learners::count_for_course($this->course) > 0) {
                $note = 'scannocriterialearner';
            } else if (!learners::can_diagnose_anyone($this->course)) {
                $note = 'nogroupsnotice';
            }
            if ($note !== null) {
                $result['emptymessage'] = get_string('sentences', 'report_completiondoctor', (object) [
                    'first' => $result['emptymessage'],
                    'second' => get_string($note, 'report_completiondoctor'),
                ]);
            }
            return $result;
        }

        $result = learners::incomplete_page($this->course, $page, $perpage);
        if ($result->total === 0) {
            if (learners::count_for_course($this->course) === 0) {
                if (!learners::can_diagnose_anyone($this->course)) {
                    return $this->empty_result('nolearners', get_string('nogroupsnotice', 'report_completiondoctor'));
                }
                $stringid = learners::limited_to_own_groups($this->course)
                    ? 'scanemptynolearnersgroups' : 'scanemptynolearners';
                return $this->empty_result('nolearners', get_string($stringid, 'report_completiondoctor'));
            }
            $stringid = learners::limited_to_own_groups($this->course)
                ? 'scanemptyeveryonecompletegroups' : 'scanemptyeveryonecomplete';
            return $this->empty_result('everyonecomplete', get_string($stringid, 'report_completiondoctor'));
        }

        $identityfields = \core_user\fields::get_identity_fields($this->context);
        $groups = [];
        $blockers = [];
        foreach ($result->users as $learner) {
            try {
                $blocker = $this->diagnose_learner($learner);
            } catch (\Throwable $e) {
                debugging('Completion Doctor could not check user ' . $learner->id . ': ' . get_class($e), DEBUG_DEVELOPER);
                $blocker = [
                    'key' => self::ERROR_KEY,
                    'label' => get_string('scangroupfailed', 'report_completiondoctor'),
                    'order' => self::ERROR_ORDER,
                    'text' => get_string('scanlearnerfailed', 'report_completiondoctor'),
                ];
            }
            if ($blocker === null) {
                $blocker = [
                    'key' => 'complete',
                    'label' => get_string('scangroupcomplete', 'report_completiondoctor'),
                    'order' => self::ERROR_ORDER - 1,
                    'text' => get_string('verdictcomplete', 'report_completiondoctor'),
                ];
            }

            $key = $blocker['key'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'label' => $blocker['label'],
                    'order' => $blocker['order'],
                    'learners' => [],
                ];
            }
            $groups[$key]['learners'][] = [
                'id' => (int) $learner->id,
                'name' => fullname($learner),
                'identity' => learners::identity($learner, $identityfields),
                'url' => (new moodle_url('/report/completiondoctor/index.php', [
                    'courseid' => $this->course->id,
                    'userid' => $learner->id,
                ]))->out(false),
                'blocker' => $blocker['text'],
                'short' => '',
            ];
            $blockers[$key][] = $blocker;
        }

        $sorted = array_values($groups);
        usort($sorted, function (array $a, array $b): int {
            $aerr = $a['key'] === self::ERROR_KEY ? 1 : 0;
            $berr = $b['key'] === self::ERROR_KEY ? 1 : 0;
            if ($aerr !== $berr) {
                return $aerr <=> $berr;
            }
            return [count($b['learners']), $a['order'], $a['label']]
                <=> [count($a['learners']), $b['order'], $b['label']];
        });

        foreach ($sorted as $index => &$group) {
            $count = count($group['learners']);
            $group['index'] = $index;
            $group['count'] = $count;
            $group['heading'] = $count === 1
                ? get_string('scangroupcountone', 'report_completiondoctor', $group['label'])
                : get_string('scangroupcount', 'report_completiondoctor', (object) [
                    'count' => $count,
                    'blocker' => $group['label'],
                ]);
            $group['cause'] = '';
            $common = $this->common_cause($blockers[$group['key']]);
            if ($common !== null) {
                $group['cause'] = get_string('scansharedcause', 'report_completiondoctor', $common['text']);
                foreach ($common['shorts'] as $row => $short) {
                    $group['learners'][$row]['short'] = $short;
                }
            }
        }
        unset($group);

        $from = $result->page * $result->perpage + 1;
        $to = $from + count($result->users) - 1;
        $ispaged = $result->total > $result->perpage;

        return [
            'empty' => '',
            'iscomplete' => false,
            'emptymessage' => '',
            'emptyactions' => [],
            'summary' => $this->summary_text($from, $to, $result->total, count($result->users), $ispaged),
            'groups' => $sorted,
            'hasgroups' => !empty($sorted),
            'total' => $result->total,
            'page' => $result->page,
            'perpage' => $result->perpage,
            'from' => $from,
            'to' => $to,
            'ispaged' => $ispaged,
            'pagingbar' => '',
        ];
    }

    /**
     * Run engine::diagnose() for one learner and return their main blocker.
     *
     * @param \stdClass $user Learner record.
     * @return array|null Main blocker (key, label, order, text, cause, more), or null when complete.
     */
    protected function diagnose_learner(\stdClass $user): ?array {
        $engine = new engine($this->course, $user, $this->shared);
        $engine->diagnose();
        return $engine->main_blocker();
    }

    /**
     * The cause that all learners of a group share, so that it is said once and not in every row.
     *
     * @param array[] $blockers The main blockers of the group's learners, in the order of its rows.
     * @return array|null With text (the cause in full) and shorts (what is left to say in each row),
     *     or null when each row has to say it itself.
     */
    protected function common_cause(array $blockers): ?array {
        if (
            count($blockers) < 2 || ($blockers[0]['cause'] ?? '') === ''
            || count(array_unique(array_column($blockers, 'cause'))) > 1
        ) {
            return null;
        }
        if (count(array_unique(array_column($blockers, 'text'))) === 1) {
            return ['text' => $blockers[0]['text'], 'shorts' => array_column($blockers, 'label')];
        }
        $shorts = [];
        foreach ($blockers as $blocker) {
            $shorts[] = $blocker['more'] === '' ? $blocker['label'] : get_string('withnote', 'report_completiondoctor', (object) [
                'text' => $blocker['label'],
                'note' => $blocker['more'],
            ]);
        }
        return ['text' => $blockers[0]['cause'], 'shorts' => $shorts];
    }

    /**
     * Build the summary sentence stating how many learners are covered on this page.
     *
     * @param int $from One-based index of the first learner on this page.
     * @param int $to One-based index of the last learner on this page.
     * @param int $total Total incomplete learners the viewer may see.
     * @param int $shown Learners shown on this page.
     * @param bool $ispaged Whether the list spans more than one page.
     * @return string
     */
    protected function summary_text(int $from, int $to, int $total, int $shown, bool $ispaged): string {
        $limited = learners::limited_to_own_groups($this->course);
        if ($ispaged) {
            $stringid = $shown === 1 ? 'scansummarypagedone' : 'scansummarypaged';
            return get_string(
                $limited ? $stringid . 'groups' : $stringid,
                'report_completiondoctor',
                (object) ['from' => $from, 'to' => $to, 'total' => $total, 'shown' => $shown]
            );
        }
        if ($total === 1) {
            return get_string($limited ? 'scansummaryonegroups' : 'scansummaryone', 'report_completiondoctor');
        }
        return get_string($limited ? 'scansummarygroups' : 'scansummary', 'report_completiondoctor', $total);
    }

    /**
     * Build an empty state caused by a site or course setting, with a link or who to ask.
     *
     * @param string $state Empty state identifier.
     * @param string $messageid Language string id for the explanation.
     * @param moodle_url|null $url Settings URL if the viewer may change it there.
     * @param string $labelid Language string id for the link label.
     * @param string $askid Language string id for whom to ask when no link is shown.
     * @return array
     */
    protected function setting_empty_state(
        string $state,
        string $messageid,
        ?moodle_url $url,
        string $labelid,
        string $askid
    ): array {
        $message = get_string($messageid, 'report_completiondoctor');
        $actions = [];
        if ($url) {
            $actions[] = [
                'url' => $url->out(false),
                'label' => get_string($labelid, 'report_completiondoctor'),
            ];
        } else {
            $message = get_string('sentences', 'report_completiondoctor', (object) [
                'first' => $message,
                'second' => get_string($askid, 'report_completiondoctor'),
            ]);
        }
        return $this->empty_result($state, $message, $actions);
    }

    /**
     * Build template data for an empty state.
     *
     * @param string $state One of 'completionoff', 'nocriteria', 'nolearners', 'everyonecomplete'.
     * @param string $message Plain-text explanation.
     * @param array $actions Optional action links, each with url and label.
     * @return array
     */
    protected function empty_result(string $state, string $message, array $actions = []): array {
        return [
            'empty' => $state,
            'iscomplete' => $state === 'everyonecomplete',
            'emptymessage' => $message,
            'emptyactions' => $actions,
            'summary' => '',
            'groups' => [],
            'hasgroups' => false,
            'total' => 0,
            'page' => 0,
            'perpage' => self::PAGE_SIZE,
            'from' => 0,
            'to' => 0,
            'ispaged' => false,
            'pagingbar' => '',
        ];
    }
}

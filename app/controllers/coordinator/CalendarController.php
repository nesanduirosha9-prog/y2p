<?php

namespace app\controllers\coordinator;

use app\controllers\WorkloadGuards;
use app\core\Clock;
use app\core\Controller;
use app\core\Database;
use app\core\Request;
use app\core\Response;
use app\models\AcademicCalendar;
use app\models\AcademicYearImport;
use app\models\CalendarWriter;
use app\models\NotificationModel;
use app\models\TermModel;
use app\services\WorkloadNotifier;
use DomainException;
use InvalidArgumentException;

// CalendarController: the "Academic Calendar" page (Administration nav), for
// the Coordinator and the In-Charge (Phase 9, step 1b). When the university
// re-issues its calendar (a week closed, a holiday declared), they change the
// semester's weeks here, and Workload follows: week numbers, the teaching
// end, the semester hours (teaching weeks x weekly hours), which days duties,
// requests and leave may take.
//   index()    GET  /calendar[?term=]             the page (any term; archived read-only)
//   preview()  POST /calendar/{term}/preview      what a change would do (nothing saved)
//   save()     PUT  /calendar/{term}              apply it, if nothing changed since the preview
// Body of preview / save: { start_date? (a draft), weeks: [{kind, name}], holidays: [{date, name}], token (save) }
//
// "New academic year" (AcademicYearImport): the next year's semesters, as
// drafts, copied from last year or pasted from the issued calendar.
//   newYearPreview()  POST /calendar/new-year/preview   what would be saved (nothing saved)
//   newYearSave()     POST /calendar/new-year           save it as drafts, if nothing changed since
// Body: { year: '2026/27', mode: 'copy'|'paste', source?, start? (copy), text? (paste), token (save) }
class CalendarController extends Controller
{
    use WorkloadGuards;

    // A change can cancel duties: the duty board's lock. The hours change too:
    // the matrix's lock is taken as well (save()).
    private const LOCK_NAME = 'staffsync_duties';
    private const LOCK_BUSY = 'Someone else is changing duties right now. Try again.';

    public function __construct()
    {
        $this->setLayout('dashboard');
    }

    public function index(Request $request)
    {
        $denied = $this->requirePosition('coordinator', 'in_charge');
        if ($denied !== null) {
            return $denied;
        }
        // Drafts too: the next semester's calendar is set up before it is published.
        $term = TermModel::pick($request->getQueryParams()['term'] ?? null, true);

        return $this->render('calendar', [
            'title' => 'Academic Calendar — StaffSync',
            'css_file' => ['/css/directory.css', '/css/workload_matrix.css', '/css/term_picker.css', '/css/scheduler.css', '/css/academic_calendar.css'],
            'active' => 'calendar',
            'pageTitle' => 'Academic Calendar',
            'notificationCount' => (new NotificationModel())->unreadCount($_SESSION['staff_code']),
            'term' => $term,
            'isCurrentTerm' => $term !== null && $term['status'] === 'published',
            'terms' => TermModel::all(true),
            'calendarData' => $term === null ? null : self::payload($term),
            'newYear' => AcademicYearImport::defaults(),
        ]);
    }

    /** POST /calendar/{term}/preview */
    public function preview(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator', 'in_charge')) {
            return;
        }
        [$term, $cal] = $this->read($request, $response, $params);
        $response->json(['success' => true, 'preview' => (new CalendarWriter())->preview($term, $cal, Clock::today())]);
    }

    /** PUT /calendar/{term} */
    public function save(Request $request, Response $response, array $params = [])
    {
        if (!$this->guardJson($response, 'position', 'coordinator', 'in_charge')) {
            return;
        }
        $this->lock($response);
        $got = Database::getConnection()->query("SELECT GET_LOCK('staffsync_matrix', 5)")->fetchColumn();
        if ((int) $got !== 1) {
            $response->json(['success' => false, 'message' => 'Someone else is changing the allocations right now. Try again.'], 409);
        }
        [$term, $cal] = $this->read($request, $response, $params);
        $token = $this->text($request->getBody(), 'token');

        try {
            $done = (new CalendarWriter())->save($term, $cal, $token, $_SESSION['staff_code'], Clock::today());
        } catch (DomainException $e) {
            WorkloadNotifier::discard();
            $response->json(['success' => false, 'message' => $e->getMessage()], 409);
            return;
        } catch (\Throwable $e) {
            WorkloadNotifier::discard();
            error_log('CalendarController::save: ' . $e->getMessage());
            $response->json(['success' => false, 'message' => 'Could not save the calendar. Nothing was changed.'], 500);
            return;
        }
        WorkloadNotifier::flush();

        $response->json([
            'success'  => true,
            'applied'  => $done,
            'calendar' => self::payload(TermModel::find($term['id'])),
        ]);
    }

    /** POST /calendar/new-year/preview */
    public function newYearPreview(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator', 'in_charge')) {
            return;
        }
        try {
            $plan = (new AcademicYearImport())->plan($request->getBody());
        } catch (InvalidArgumentException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 400);
            return;
        } catch (DomainException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 409);
            return;
        } catch (\Throwable $e) {
            error_log('CalendarController::newYearPreview: ' . $e->getMessage());
            $response->json(['success' => false, 'message' => 'Could not read that. Nothing was changed.'], 500);
            return;
        }
        $response->json(['success' => true, 'plan' => self::planOut($plan)]);
    }

    /** POST /calendar/new-year */
    public function newYearSave(Request $request, Response $response)
    {
        if (!$this->guardJson($response, 'position', 'coordinator', 'in_charge')) {
            return;
        }
        // One new year at a time: the overlap check reads the other terms
        // (the (year, semester) key alone doesn't stop two years overlapping).
        $got = Database::getConnection()->query("SELECT GET_LOCK('staffsync_new_year', 5)")->fetchColumn();
        if ((int) $got !== 1) {
            $response->json(['success' => false, 'message' => 'Someone else is setting up a year right now. Try again.'], 409);
            return;
        }
        $body = $request->getBody();
        try {
            $plan = (new AcademicYearImport())->save($body, $this->text($body, 'token'), $_SESSION['staff_code']);
        } catch (InvalidArgumentException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 400);
            return;
        } catch (DomainException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 409);
            return;
        } catch (\Throwable $e) {
            error_log('CalendarController::newYearSave: ' . $e->getMessage());
            $response->json(['success' => false, 'message' => 'Could not save the new year. Nothing was changed.'], 500);
            return;
        }
        $response->json(['success' => true, 'plan' => self::planOut($plan)]);
    }

    // --- internals -----------------------------------------------------------

    /** The plan as the page needs it: without each semester's raw calendar. */
    private static function planOut(array $plan): array
    {
        $plan['semesters'] = array_map(function ($s) {
            unset($s['calendar']);
            return $s;
        }, $plan['semesters']);
        return $plan;
    }

    /** The term from the URL and the calendar from the body; answers 404 / 400 / 409 itself. */
    private function read(Request $request, Response $response, array $params): array
    {
        $term = TermModel::find((string) ($params['term'] ?? ''));
        if ($term === null) {
            $response->json(['success' => false, 'message' => 'No such semester.'], 404);
        }
        try {
            $cal = (new CalendarWriter())->parse($term, $request->getBody(), Clock::today());
        } catch (InvalidArgumentException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (DomainException $e) {
            $response->json(['success' => false, 'message' => $e->getMessage()], 409);
        }
        return [$term, $cal];
    }

    /**
     * What js/academic_calendar.js draws:
     *   term      id, label, status, start_date, weeks, end (teaching), term_end
     *   weeks     every week: from, to, kind, name, number (teaching), locked (passed: can't change)
     *   holidays  [{date, name, locked}]
     *   kinds     ['teaching' => 'Teaching', …] (the week kinds)
     *   editable  false for an archived term
     */
    public static function payload(array $term): array
    {
        $today = Clock::today();
        $published = $term['status'] === 'published';
        $last = AcademicCalendar::lastChange($term);
        $byName = null;
        if ($last !== null) {
            $stmt = Database::getConnection()->prepare("SELECT name FROM staff WHERE code = ?");
            $stmt->execute([$last['by']]);
            $byName = $stmt->fetchColumn() ?: $last['by'];
        }
        return [
            'term' => [
                'id' => $term['id'], 'label' => $term['label'], 'status' => $term['status'],
                'start_date' => $term['start_date'], 'weeks' => $term['weeks'],
                'end' => $term['end'], 'term_end' => $term['term_end'],
            ],
            // A week that has started (Monday before today) is locked, as in CalendarWriter::parse().
            'weeks' => array_map(fn($w) => $w + ['locked' => $published && $w['from'] < $today], AcademicCalendar::weeks($term)),
            'holidays' => array_map(fn($d, $n) => ['date' => $d, 'name' => $n, 'locked' => $published && $d < $today],
                                    array_keys(AcademicCalendar::holidays($term)), AcademicCalendar::holidays($term)),
            'kinds' => array_intersect_key(AcademicCalendar::LABELS, array_flip(AcademicCalendar::WEEK_KINDS)),
            'editable' => $term['status'] !== 'archived',
            'canMoveStart' => !$published && $term['status'] !== 'archived',
            'today' => $today,
            'maxWeeks' => CalendarWriter::MAX_WEEKS,
            'lastChange' => $last === null ? null : ['by' => $last['by'], 'name' => $byName, 'at' => $last['at']],
        ];
    }
}

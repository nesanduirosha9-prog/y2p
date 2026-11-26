<?php

namespace app\models;

use app\core\Database;
use app\core\Uuid;

// AllocationLogModel: allocation_log (migration 048), the Workload page's
// History tab.
//
// The log is APPEND-ONLY: this class only ever INSERTs. Nothing in the
// application UPDATEs or DELETEs a log row, so History is a record of what
// happened that nobody can edit afterwards. The tables that hold the CURRENT
// state (engagement_staff, duty_assignments) delete rows freely, because
// every change to them writes its event here first.
//
// record() uses the shared Database::getConnection(), the same PDO object
// the caller is using, so when a model calls it inside an open transaction
// the log row commits or rolls back together with the change it describes.
//
// Writers: CourseWorkloadModel (matrix changes, kind = 'course'); later
// DutyModel (duty changes, kind = 'duty'). The reader for the History tab,
// history(), is added in Phase 5.
class AllocationLogModel
{
    /**
     * Writes one event. $r needs kind, event_date, staff_code, how,
     * course_code, course_name and title; every other column is optional and
     * stored as NULL when left out. The id is generated here.
     */
    public function record(array $r): void
    {
        $optional = [
            'note'           => null,
            'lecturer_code'  => null,
            'lecturer_name'  => null,
            'start_hour'     => null,
            'duration_hours' => null,
            'duty_id'        => null,
            'engagement_id'  => null,
            'actor_code'     => null,
        ];

        // + keeps the left side's keys: the values given in $r win, and any
        // optional column $r did not mention falls back to NULL.
        $params = ['id' => Uuid::v4()] + $r + $optional;

        Database::getConnection()->prepare(
            "INSERT INTO allocation_log (id, kind, event_date, staff_code, how, note,
                    course_code, course_name, lecturer_code, lecturer_name, title,
                    start_hour, duration_hours, duty_id, engagement_id, actor_code)
             VALUES (:id, :kind, :event_date, :staff_code, :how, :note,
                    :course_code, :course_name, :lecturer_code, :lecturer_name, :title,
                    :start_hour, :duration_hours, :duty_id, :engagement_id, :actor_code)"
        )->execute($params);
    }
}

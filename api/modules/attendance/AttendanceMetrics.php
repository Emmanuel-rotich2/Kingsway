<?php

namespace App\API\Modules\attendance;

use App\API\Services\ReadReplicaService;

/**
 * One rule for every attendance figure, so the dashboards, reports, a
 * learner's percentage and the parent portal always agree.
 *
 *  - School attendance counts CLASS registers only. Boarding roll calls and
 *    activity registers have their own reports.
 *  - A learner has ONE status per school day: the best of that day's
 *    sessions (present > late > absent with permission > absent). Marking
 *    the morning and the afternoon does not count the learner twice.
 *  - Attended = present + late. Excused = absent with an approved permission.
 *    Absent = absent without permission.
 *  - Rate = attended days / marked days.
 *
 * Aggregates read the student_attendance projection.
 */
final class AttendanceMetrics
{
    /**
     * A derived table of one row per enrollment and day:
     * (student_academic_enrollment_id, date, day_rank) where day_rank is
     * 4 present, 3 late, 2 excused, 1 absent. $where filters raw rows of
     * `sa` (the attendance table) and is ANDed with the class-register rule.
     */
    public static function studentDays(string $where = '1=1'): string
    {
        return "(SELECT sa.student_academic_enrollment_id, sa.date,
                        MAX(CASE sa.status
                                WHEN 'present' THEN 4
                                WHEN 'late' THEN 3
                                WHEN 'absent' THEN IF(sa.absence_reason = 'permission' OR sa.permission_id IS NOT NULL, 2, 1)
                                ELSE 0 END) AS day_rank
                   FROM " . ReadReplicaService::qualifiedRef('student_attendance') . " sa
                  WHERE COALESCE(sa.register_type, 'class') = 'class' AND ({$where})
                  GROUP BY sa.student_academic_enrollment_id, sa.date)";
    }

    /** SELECT columns aggregating a studentDays() table aliased `d`. */
    public static function dayColumns(string $alias = 'd'): string
    {
        return "COUNT(*) AS total_days,
                SUM({$alias}.day_rank = 4) AS present_days,
                SUM({$alias}.day_rank = 3) AS late_days,
                SUM({$alias}.day_rank >= 3) AS attended_days,
                SUM({$alias}.day_rank = 2) AS excused_days,
                SUM({$alias}.day_rank = 1) AS absent_days";
    }

    /** Normalise an aggregate row and add the rate. */
    public static function figures(?array $row): array
    {
        $row = $row ?: [];
        $total = (int) ($row['total_days'] ?? 0);
        $attended = (int) ($row['attended_days'] ?? 0);
        return [
            'total_days' => $total,
            'present_days' => (int) ($row['present_days'] ?? 0),
            'late_days' => (int) ($row['late_days'] ?? 0),
            'attended_days' => $attended,
            'excused_days' => (int) ($row['excused_days'] ?? 0),
            'absent_days' => (int) ($row['absent_days'] ?? 0),
            'attendance_rate' => self::rate($attended, $total),
        ];
    }

    public static function rate(int|float $attended, int|float $total, int $places = 1): float
    {
        return $total > 0 ? round(100 * $attended / $total, $places) : 0.0;
    }
}

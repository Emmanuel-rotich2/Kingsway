<?php
namespace App\API\Modules\attendance;

use App\Database\Database;
use PDO;
use App\API\Services\ReadReplicaService;

class StudentAttendanceManager
{
    protected $db;
    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }

    public function create($studentId, $date, $status, $streamId = null, $markedBy = null)
    {
        $sql = "INSERT INTO student_attendance (student_academic_enrollment_id, date, status, marked_by, created_at)
                SELECT sae.id, :date, :status, :marked_by, NOW()
                FROM student_academic_enrollments sae
                JOIN students s ON s.id=sae.student_id
                LEFT JOIN admission_applications aa ON aa.id=s.application_id
                JOIN academic_year_class_streams aycs ON aycs.id = sae.academic_year_class_stream_id
                WHERE sae.student_id = :student_id AND sae.enrollment_status = 'active'
                AND COALESCE(CASE WHEN s.entry_source = 'admission' THEN aa.enrolled_at END, CASE WHEN s.entry_source IS NULL OR s.entry_source <> 'admission' THEN sae.enrolled_on END) <= :eligible_date
                AND (aycs.id = :stream_id OR :stream_id_null IS NULL)
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'date' => $date,
            'status' => $status,
            'marked_by' => $markedBy,
            'student_id' => $studentId,
            'stream_id' => $streamId,
            'stream_id_null' => $streamId,
            'eligible_date' => $date,
        ]);
        return true;
    }

    /**
     * Get full attendance history for a student, grouped by academic year, term, and class.
     */
    public function getStudentAttendanceHistory($studentId)
    {
        $sql = "SELECT sa.*,
                       CONCAT(p.first_name, ' ', p.last_name) as student_name
                FROM " . ReadReplicaService::qualifiedRef("student_attendance") . " sa
                JOIN " . ReadReplicaService::qualifiedRef("student_academic_enrollments") . " sae ON sa.student_academic_enrollment_id = sae.id
                JOIN " . ReadReplicaService::qualifiedRef("students") . " s ON sae.student_id = s.id
                JOIN " . ReadReplicaService::qualifiedRef("persons") . " p ON p.id = s.person_id
                WHERE sae.student_id = ?
                ORDER BY sa.date DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$studentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Attendance summary for a learner, one row per academic year, by the
     * shared rule (AttendanceMetrics): school days, not sessions; late counts
     * as attended; excused absences are shown apart.
     */
    public function getStudentAttendanceSummary($studentId)
    {
        $sae = ReadReplicaService::qualifiedRef("student_academic_enrollments");
        $sql = "SELECT sae.academic_year_id, " . AttendanceMetrics::dayColumns('d') . "
                  FROM " . AttendanceMetrics::studentDays("sa.student_academic_enrollment_id IN (SELECT id FROM {$sae} WHERE student_id = ?)") . " d
                  JOIN {$sae} sae ON sae.id = d.student_academic_enrollment_id
                 GROUP BY sae.academic_year_id
                 ORDER BY sae.academic_year_id DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$studentId]);
        return array_map(static fn ($r) => ['academic_year_id' => (int) $r['academic_year_id']] + AttendanceMetrics::figures($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Get attendance for all students in a class stream context for a given academic year.
     */
    public function getClassAttendance($streamId, $yearId = null)
    {
        $sql = "SELECT sa.*,
                       CONCAT(p.first_name, ' ', p.last_name) as student_name
                FROM " . ReadReplicaService::qualifiedRef("student_attendance") . " sa
                JOIN " . ReadReplicaService::qualifiedRef("student_academic_enrollments") . " sae ON sa.student_academic_enrollment_id = sae.id
                JOIN " . ReadReplicaService::qualifiedRef("students") . " s ON sae.student_id = s.id
                JOIN " . ReadReplicaService::qualifiedRef("persons") . " p ON p.id = s.person_id
                WHERE sae.academic_year_class_stream_id = ?";
        $params = [$streamId];
        if ($yearId) {
            $sql .= " AND sae.academic_year_id = ?";
            $params[] = $yearId;
        }
        $sql .= " ORDER BY sa.date DESC, p.last_name LIMIT 500";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A learner's attendance rate (attended school days / marked school days). */
    public function getAttendancePercentage($studentId, $yearId = null)
    {
        $sae = ReadReplicaService::qualifiedRef("student_academic_enrollments");
        $filter = "sa.student_academic_enrollment_id IN (SELECT id FROM {$sae} WHERE student_id = ?" . ($yearId ? " AND academic_year_id = ?" : "") . ")";
        $stmt = $this->db->prepare("SELECT " . AttendanceMetrics::dayColumns('d') . " FROM " . AttendanceMetrics::studentDays($filter) . " d");
        $stmt->execute($yearId ? [$studentId, $yearId] : [$studentId]);
        return AttendanceMetrics::figures($stmt->fetch(PDO::FETCH_ASSOC))['attendance_rate'];
    }

    /**
     * Learners in a stream whose unexcused absences exceed the threshold share
     * of marked school days. Absences with an approved permission are not
     * truancy and do not count.
     */
    public function getChronicAbsentees($streamId, $yearId = null, $threshold = 0.2)
    {
        $sae = ReadReplicaService::qualifiedRef("student_academic_enrollments");
        $filter = "sa.student_academic_enrollment_id IN (SELECT id FROM {$sae} WHERE academic_year_class_stream_id = ?" . ($yearId ? " AND academic_year_id = ?" : "") . ")";
        $sql = "SELECT sae.student_id, CONCAT(p.first_name, ' ', p.last_name) AS student_name, " . AttendanceMetrics::dayColumns('d') . ",
                       SUM(d.day_rank = 1) / COUNT(*) AS absent_ratio
                  FROM " . AttendanceMetrics::studentDays($filter) . " d
                  JOIN {$sae} sae ON sae.id = d.student_academic_enrollment_id
                  JOIN " . ReadReplicaService::qualifiedRef("students") . " s ON s.id = sae.student_id
                  JOIN " . ReadReplicaService::qualifiedRef("persons") . " p ON p.id = s.person_id
                 GROUP BY sae.student_id, p.first_name, p.last_name
                HAVING absent_ratio > ?
                 ORDER BY absent_ratio DESC";
        $params = $yearId ? [$streamId, $yearId, (float) $threshold] : [$streamId, (float) $threshold];
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return array_map(static fn ($r) => [
            'student_id' => (int) $r['student_id'], 'student_name' => $r['student_name'],
            'absent_ratio' => round((float) $r['absent_ratio'], 3),
        ] + AttendanceMetrics::figures($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function read($studentId, $date = null, $streamId = null)
    {
        $sql = "SELECT sa.* FROM student_attendance sa
                JOIN student_academic_enrollments sae ON sa.student_academic_enrollment_id = sae.id
                WHERE sae.student_id = :student_id";
        $params = ['student_id' => $studentId];
        if ($date) {
            $sql .= " AND sa.date = :date";
            $params['date'] = $date;
        }
        if ($streamId) {
            $sql .= " AND sae.academic_year_class_stream_id = :stream_id";
            $params['stream_id'] = $streamId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function update($attendanceId, $status)
    {
        $sql = "UPDATE student_attendance SET status = :status WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['status' => $status, 'id' => $attendanceId]);
        return true;
    }

    public function delete($attendanceId)
    {
        $sql = "DELETE FROM student_attendance WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['id' => $attendanceId]);
        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\API\Services;

use App\API\Includes\FileLogger;
use PDO;
use RuntimeException;

/**
 * Indiscipline reporting. Any staff member reports a case about a learner or
 * a staff member; it goes to the Deputy Head (Discipline), who manages it.
 * The Director, the School Administrator and the Headteacher read every case
 * but do not change it. The reporter gets a case number and follows the
 * status of what they reported (not the confidential details of the action).
 *
 * Learner cases: discipline_incidents. Staff cases: staff_disciplinary_cases
 * (created through StaffDisciplineService so they share its case numbers).
 */
final class DisciplineReportService
{
    public const MANAGE_ROLES = [63];
    public const READ_ROLES = [3, 4, 5, 63];

    public const LEARNER_TYPES = [
        'lateness' => 'Lateness', 'absent_without_permission' => 'Absent or out of bounds without permission',
        'fighting' => 'Fighting', 'bullying' => 'Bullying or teasing', 'disrespect' => 'Disrespect or rudeness',
        'dishonesty' => 'Dishonesty or cheating', 'property_damage' => 'Damaging property', 'theft' => 'Taking what is not theirs',
        'uniform' => 'Uniform or grooming', 'forbidden_items' => 'Forbidden items (phones, drugs, weapons)',
        'class_disruption' => 'Disrupting lessons', 'other' => 'Other',
    ];
    public const STAFF_CATEGORIES = [
        'lateness_absence' => 'Lateness or absence', 'misconduct' => 'Misconduct', 'negligence' => 'Negligence of duty',
        'insubordination' => 'Insubordination', 'harassment' => 'Harassment', 'dishonesty' => 'Dishonesty', 'other' => 'Other',
    ];

    public function __construct(private PDO $db, ?NotificationService $notifier = null)
    {
        $this->notifier = $notifier ?? new NotificationService($db);
    }

    private NotificationService $notifier;

    public static function canManage(array $roleIds): bool
    {
        return (bool) array_intersect(array_map('intval', $roleIds), self::MANAGE_ROLES);
    }

    public static function canRead(array $roleIds): bool
    {
        return (bool) array_intersect(array_map('intval', $roleIds), self::READ_ROLES);
    }

    public function meta(array $roleIds): array
    {
        return [
            'learner_types' => self::LEARNER_TYPES,
            'staff_categories' => self::STAFF_CATEGORIES,
            'severities' => ['low' => 'Minor', 'medium' => 'Serious', 'high' => 'Very serious'],
            'can' => ['manage' => self::canManage($roleIds), 'read_all' => self::canRead($roleIds)],
        ];
    }

    /** Staff members to report about (not the reporter). */
    public function staffOptions(int $exceptUserId): array
    {
        $rows = $this->db->query('SELECT staff_id, full_name, staff_no, user_id FROM ' . ReadReplicaService::qualifiedRef('staff_directory')
            . " WHERE staff_status = 'active' ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['staff_id'];
            if (isset($out[$id]) || (int) $r['user_id'] === $exceptUserId) continue;
            $out[$id] = ['id' => $id, 'label' => trim($r['full_name'] . ($r['staff_no'] ? ' (' . $r['staff_no'] . ')' : ''))];
        }
        return array_values($out);
    }

    public function report(array $d, int $userId): array
    {
        $about = (string) ($d['about'] ?? '');
        $date = (string) ($d['incident_date'] ?? '');
        $dt = \DateTime::createFromFormat('!Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) throw new RuntimeException('Enter the date it happened.');
        if ($date > date('Y-m-d')) throw new RuntimeException('The date cannot be in the future.');
        $desc = trim((string) ($d['description'] ?? ''));
        if (mb_strlen($desc) < 10) throw new RuntimeException('Describe what happened (at least a sentence).');
        $severity = in_array($d['severity'] ?? '', ['low', 'medium', 'high'], true) ? $d['severity'] : 'medium';
        $action = trim((string) ($d['action_taken'] ?? '')) ?: null;

        if ($about === 'learner') {
            $type = (string) ($d['type'] ?? '');
            if (!isset(self::LEARNER_TYPES[$type])) throw new RuntimeException('Choose what the learner did.');
            $studentId = (int) ($d['student_id'] ?? 0);
            $e = $this->db->prepare("SELECT id, academic_year_id FROM student_academic_enrollments WHERE student_id = ? AND enrollment_status = 'active' ORDER BY id LIMIT 1");
            $e->execute([$studentId]);
            $enr = $e->fetch(PDO::FETCH_ASSOC);
            if (!$enr) throw new RuntimeException('Choose a learner who is enrolled in the school.');
            $t = $this->db->prepare('SELECT id FROM academic_year_terms WHERE academic_year_id = ? AND opening_date <= ? ORDER BY opening_date DESC LIMIT 1');
            $t->execute([(int) $enr['academic_year_id'], $date]);
            $termId = (int) $t->fetchColumn() ?: null;
            $this->db->prepare("INSERT INTO discipline_incidents
                    (student_academic_enrollment_id, academic_year_term_id, type, severity, incident_date, location, description, action_taken,
                     reported_by, case_level, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'deputy', ?)")
                ->execute([(int) $enr['id'], $termId, $type, $severity, $date,
                    !empty($d['location']) ? mb_substr(trim((string) $d['location']), 0, 150) : null,
                    mb_substr($desc, 0, 10000), $action, $userId, $severity === 'high' ? 'escalated' : 'pending']);
            $id = (int) $this->db->lastInsertId();
            $no = sprintf('DSC-%s-%05d', substr($date, 0, 4), $id);
            $this->db->prepare('UPDATE discipline_incidents SET case_no = ? WHERE id = ?')->execute([$no, $id]);
            $subject = $this->learnerName($studentId);
            $route = 'discipline_cases';
        } elseif ($about === 'staff') {
            $cat = (string) ($d['category'] ?? '');
            if (!isset(self::STAFF_CATEGORIES[$cat])) throw new RuntimeException('Choose what the staff member did.');
            $staffId = (int) ($d['staff_id'] ?? 0);
            $s = $this->db->prepare('SELECT person_id FROM staff WHERE id = ?');
            $s->execute([$staffId]);
            $person = $s->fetchColumn();
            if ($person === false) throw new RuntimeException('Choose the staff member.');
            $me = $this->db->prepare('SELECT person_id FROM users WHERE id = ?');
            $me->execute([$userId]);
            if ((int) $person === (int) $me->fetchColumn()) throw new RuntimeException('You cannot report yourself.');
            $case = (new StaffDisciplineService($this->db))->createCase([
                'staff_id' => $staffId, 'category' => $cat, 'severity' => $severity, 'incident_date' => $date,
                'description' => mb_substr($desc, 0, 10000), 'action_taken' => $action,
            ], $userId);
            $id = (int) ($case['id'] ?? 0);
            $no = (string) ($case['case_no'] ?? ('SDC-' . $id));
            $subject = $this->staffName($staffId);
            $route = 'staff_discipline';
        } else {
            throw new RuntimeException('Choose whether the case is about a learner or a staff member.');
        }

        $this->push($userId, "Case {$no} received",
            "Your report about {$subject} has gone to the Deputy Head (Discipline). Your case number is {$no}.", 'medium', $route, $id);
        $this->push(array_values(array_diff($this->notifier->resolveRecipients(['role:63']), [$userId])),
            ($severity === 'high' ? 'Very serious ' : 'New ') . "discipline case {$no}",
            ($about === 'learner' ? 'Learner: ' : 'Staff member: ') . $subject . '. ' . mb_substr($desc, 0, 160), $severity === 'high' ? 'high' : 'medium', $route, $id);
        FileLogger::write('discipline', ['type' => 'case_reported', 'about' => $about, 'case_id' => $id, 'case_no' => $no, 'by' => $userId]);
        return ['id' => $id, 'case_no' => $no, 'about' => $about, 'subject' => $subject];
    }

    /** The cases this user reported, with their status only. */
    public function myReports(int $userId): array
    {
        $out = [];
        $st = $this->db->prepare('SELECT id, case_no, type, severity, incident_date, status, resolved_at, created_at, student_academic_enrollment_id
                                    FROM discipline_incidents WHERE reported_by = ? ORDER BY id DESC LIMIT 200');
        $st->execute([$userId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $e = $this->db->prepare('SELECT student_id FROM student_academic_enrollments WHERE id = ?');
            $e->execute([(int) $r['student_academic_enrollment_id']]);
            $out[] = ['about' => 'learner', 'case_no' => $r['case_no'], 'subject' => $this->learnerName((int) $e->fetchColumn()),
                'what' => self::LEARNER_TYPES[$r['type']] ?? ucfirst(str_replace('_', ' ', (string) $r['type'])),
                'severity' => $r['severity'], 'incident_date' => $r['incident_date'], 'status' => $this->statusLabel((string) $r['status']),
                'closed' => $r['status'] === 'resolved', 'created_at' => $r['created_at']];
        }
        $st = $this->db->prepare('SELECT id, case_no, staff_id, category, severity, incident_date, status, created_at
                                    FROM staff_disciplinary_cases WHERE created_by = ? ORDER BY id DESC LIMIT 200');
        $st->execute([$userId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['about' => 'staff', 'case_no' => $r['case_no'], 'subject' => $this->staffName((int) $r['staff_id']),
                'what' => self::STAFF_CATEGORIES[$r['category']] ?? ucfirst(str_replace('_', ' ', (string) $r['category'])),
                'severity' => $r['severity'], 'incident_date' => $r['incident_date'], 'status' => $this->statusLabel((string) $r['status']),
                'closed' => in_array($r['status'], ['resolved', 'dismissed'], true), 'created_at' => $r['created_at']];
        }
        usort($out, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return $out;
    }

    private function statusLabel(string $s): string
    {
        return ['pending' => 'With the Deputy Head (Discipline)', 'open' => 'With the Deputy Head (Discipline)', 'in_review' => 'Being looked into',
            'escalated' => 'Being looked into (serious)', 'resolved' => 'Dealt with', 'dismissed' => 'Closed without action'][$s] ?? $s;
    }

    private function push($to, string $title, string $msg, string $priority, string $route, int $id): void
    {
        if (!$to) return;
        try {
            $this->notifier->push($to, 'discipline_case', $title, $msg, $priority, [
                'action_url' => 'home.php?route=' . $route, 'reference_type' => 'discipline_' . $route, 'reference_id' => $id,
            ]);
        } catch (\Throwable $e) {
            FileLogger::write('discipline', ['type' => 'notify_failed', 'case_id' => $id, 'error' => $e->getMessage()]);
        }
    }

    private function learnerName(int $studentId): string
    {
        $s = $this->db->prepare('SELECT admission_no, person_id FROM students WHERE id = ?');
        $s->execute([$studentId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ? trim($this->personName((int) $r['person_id']) . ' (' . $r['admission_no'] . ')') : 'a learner';
    }

    private function staffName(int $staffId): string
    {
        $s = $this->db->prepare('SELECT person_id FROM staff WHERE id = ?');
        $s->execute([$staffId]);
        $p = $s->fetchColumn();
        return $p !== false ? ($this->personName((int) $p) ?: 'a staff member') : 'a staff member';
    }

    private function personName(int $personId): string
    {
        $p = $this->db->prepare('SELECT first_name, last_name FROM persons WHERE id = ?');
        $p->execute([$personId]);
        $r = $p->fetch(PDO::FETCH_ASSOC);
        return $r ? trim($r['first_name'] . ' ' . $r['last_name']) : '';
    }
}

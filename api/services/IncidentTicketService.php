<?php

declare(strict_types=1);

namespace App\API\Services;

use App\API\Includes\FileLogger;
use PDO;
use RuntimeException;

/**
 * Incident tickets: one ticketing system for every incident, raised by staff
 * or parents.
 *
 *  - Domain 'system' (bugs, failures, sign-in and access problems, wrong data)
 *    goes to the System Administrator.
 *  - Domain 'school' is routed by category to a queue:
 *      emergency  -> School Administrator + Director
 *      finance    -> Accountant
 *      academic   -> Headteacher + Deputy Head (Academic)
 *      class      -> the learner's class teacher (Deputy Head (Academic) if none)
 *      welfare    -> Deputy Head (Discipline) + Chaplain
 *      operations -> School Administrator
 *    The School Administrator and the Director see every school ticket and
 *    can assign it to a person or a department, answer it and resolve it.
 *  - Whoever opens a ticket gets its number at once and in a notification,
 *    and is told when it is assigned, answered and resolved.
 *  - A ticket past its response time is escalated (processSla, run by the
 *    ticker).
 *
 * The tables are new and have no read projection; reads are simple keyed
 * filters on the primary and every count is done in PHP.
 */
final class IncidentTicketService
{
    public const ROLE_SYSADMIN = 2;
    public const ROLE_DIRECTOR = 3;
    public const ROLE_SCHOOL_ADMIN = 4;
    public const ROLE_HEADTEACHER = 5;
    public const ROLE_DEPUTY_ACADEMIC = 6;
    public const ROLE_ACCOUNTANT = 10;
    public const ROLE_CHAPLAIN = 24;
    public const ROLE_DEPUTY_DISCIPLINE = 63;

    /** Who works each queue (role ids). The class queue is the class teacher. */
    public const QUEUES = [
        'emergency' => ['label' => 'Emergencies', 'roles' => [3, 4]],
        'finance' => ['label' => 'Finance', 'roles' => [10]],
        'academic' => ['label' => 'Academics', 'roles' => [5, 6]],
        'class' => ['label' => 'Class teacher', 'roles' => []],
        'welfare' => ['label' => 'Welfare', 'roles' => [63, 24]],
        'operations' => ['label' => 'School office', 'roles' => [4]],
        'system' => ['label' => 'System support', 'roles' => [2]],
    ];

    /**
     * Categories people choose from. parents: whether a parent may use it.
     * learner: 'required' | 'optional' | 'none'.
     */
    public const CATEGORIES = [
        // Emergencies
        'fire' => ['group' => 'Emergency', 'label' => 'Fire or smoke', 'domain' => 'school', 'queue' => 'emergency', 'priority' => 'emergency', 'parents' => true, 'learner' => 'none'],
        'medical_emergency' => ['group' => 'Emergency', 'label' => 'Medical emergency or serious injury', 'domain' => 'school', 'queue' => 'emergency', 'priority' => 'emergency', 'parents' => true, 'learner' => 'optional'],
        'security_threat' => ['group' => 'Emergency', 'label' => 'Security threat or intruder', 'domain' => 'school', 'queue' => 'emergency', 'priority' => 'emergency', 'parents' => true, 'learner' => 'none'],
        'missing_learner' => ['group' => 'Emergency', 'label' => 'Missing learner', 'domain' => 'school', 'queue' => 'emergency', 'priority' => 'emergency', 'parents' => true, 'learner' => 'required'],
        'other_emergency' => ['group' => 'Emergency', 'label' => 'Other emergency', 'domain' => 'school', 'queue' => 'emergency', 'priority' => 'emergency', 'parents' => true, 'learner' => 'optional'],
        // Finance
        'payment_wrong_account' => ['group' => 'Fees and payments', 'label' => 'Fee paid to the wrong account or learner', 'domain' => 'school', 'queue' => 'finance', 'priority' => 'high', 'parents' => true, 'learner' => 'optional'],
        'payment_not_reflected' => ['group' => 'Fees and payments', 'label' => 'Payment not showing on the fee statement', 'domain' => 'school', 'queue' => 'finance', 'priority' => 'high', 'parents' => true, 'learner' => 'optional'],
        'fee_statement_error' => ['group' => 'Fees and payments', 'label' => 'Wrong fee statement, invoice or receipt', 'domain' => 'school', 'queue' => 'finance', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'refund_request' => ['group' => 'Fees and payments', 'label' => 'Overpayment or refund', 'domain' => 'school', 'queue' => 'finance', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'other_finance' => ['group' => 'Fees and payments', 'label' => 'Other money matter', 'domain' => 'school', 'queue' => 'finance', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        // Academics
        'exams_marks' => ['group' => 'Learning', 'label' => 'Exams, marks or report forms', 'domain' => 'school', 'queue' => 'academic', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'timetable_lessons' => ['group' => 'Learning', 'label' => 'Timetable, missed lessons or teacher absence', 'domain' => 'school', 'queue' => 'academic', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'learning_materials' => ['group' => 'Learning', 'label' => 'Books and learning materials', 'domain' => 'school', 'queue' => 'academic', 'priority' => 'low', 'parents' => true, 'learner' => 'optional'],
        'other_academic' => ['group' => 'Learning', 'label' => 'Other learning matter', 'domain' => 'school', 'queue' => 'academic', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        // Class level
        'class_learner_concern' => ['group' => 'Class', 'label' => 'Concern about a learner in class', 'domain' => 'school', 'queue' => 'class', 'priority' => 'normal', 'parents' => true, 'learner' => 'required'],
        'class_matter' => ['group' => 'Class', 'label' => 'Classroom matter (homework, books, seating)', 'domain' => 'school', 'queue' => 'class', 'priority' => 'low', 'parents' => true, 'learner' => 'required'],
        // Welfare
        'learner_welfare' => ['group' => 'Welfare', 'label' => 'Bullying, wellbeing or a learner at risk', 'domain' => 'school', 'queue' => 'welfare', 'priority' => 'high', 'parents' => true, 'learner' => 'optional'],
        'health_concern' => ['group' => 'Welfare', 'label' => 'Health concern (not an emergency)', 'domain' => 'school', 'queue' => 'welfare', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        // School office / operations
        'facilities' => ['group' => 'School office', 'label' => 'Broken property, water or electricity', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'normal', 'parents' => false, 'learner' => 'none'],
        'safety_hazard' => ['group' => 'School office', 'label' => 'Safety hazard or accident', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'high', 'parents' => true, 'learner' => 'optional'],
        'transport' => ['group' => 'School office', 'label' => 'Transport and school bus', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'catering' => ['group' => 'School office', 'label' => 'Meals and kitchen', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'boarding' => ['group' => 'School office', 'label' => 'Boarding and dormitory', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        'hr_staff' => ['group' => 'School office', 'label' => 'Staff matter (HR, harassment, working conditions)', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'normal', 'parents' => false, 'learner' => 'none'],
        'other' => ['group' => 'School office', 'label' => 'Something else', 'domain' => 'school', 'queue' => 'operations', 'priority' => 'normal', 'parents' => true, 'learner' => 'optional'],
        // System
        'system_bug' => ['group' => 'The system', 'label' => 'Something in the system is not working', 'domain' => 'system', 'queue' => 'system', 'priority' => 'normal', 'parents' => true, 'learner' => 'none'],
        'system_down' => ['group' => 'The system', 'label' => 'The system is down or very slow', 'domain' => 'system', 'queue' => 'system', 'priority' => 'urgent', 'parents' => true, 'learner' => 'none'],
        'access_problem' => ['group' => 'The system', 'label' => 'Cannot sign in, or a page I need is missing', 'domain' => 'system', 'queue' => 'system', 'priority' => 'high', 'parents' => true, 'learner' => 'none'],
        'data_error' => ['group' => 'The system', 'label' => 'Wrong information shown in the system', 'domain' => 'system', 'queue' => 'system', 'priority' => 'normal', 'parents' => true, 'learner' => 'none'],
    ];

    /** Response time by priority, in hours. */
    public const SLA_HOURS = ['emergency' => 1, 'urgent' => 4, 'high' => 24, 'normal' => 72, 'low' => 168];

    public const PRIORITY_LABELS = ['emergency' => 'Emergency', 'urgent' => 'Urgent', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'];

    public const STATUS_LABELS = [
        'open' => 'Open', 'assigned' => 'Assigned', 'in_progress' => 'Being worked on',
        'waiting_on_reporter' => 'Waiting for your reply', 'resolved' => 'Resolved', 'closed' => 'Closed', 'cancelled' => 'Cancelled',
    ];

    private const ACTIVE = ['open', 'assigned', 'in_progress', 'waiting_on_reporter'];
    private const REOPEN_DAYS = 14;

    private NotificationService $notifier;

    public function __construct(private PDO $db, ?NotificationService $notifier = null)
    {
        $this->notifier = $notifier ?? new NotificationService($db);
    }

    // ── Actor ──────────────────────────────────────────────────────────

    /**
     * $actor: user_id, role_ids, type ('staff'|'parent'), staff_id, parent_id.
     * Adds the queues the actor works and their departments.
     */
    public function actor(array $actor): array
    {
        $roles = array_map('intval', $actor['role_ids'] ?? []);
        $queues = [];
        foreach (self::QUEUES as $q => $def) {
            if (array_intersect($roles, $def['roles'])) $queues[] = $q;
        }
        $staffId = (int) ($actor['staff_id'] ?? 0);
        $departments = [];
        if ($staffId) {
            try {
                $st = $this->db->prepare('SELECT department_id FROM ' . ReadReplicaService::qualifiedRef('staff_department_assignments')
                    . ' WHERE staff_id = ? AND (effective_to IS NULL OR effective_to >= CURDATE())');
                $st->execute([$staffId]);
                $departments = array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
            } catch (\Throwable) {
                $departments = [];
            }
        }
        return $actor + [
            'role_ids' => $roles,
            'queues' => $queues,
            'departments' => $departments,
            'school_manager' => (bool) array_intersect($roles, [self::ROLE_DIRECTOR, self::ROLE_SCHOOL_ADMIN]),
            'system_manager' => in_array(self::ROLE_SYSADMIN, $roles, true),
            'is_parent' => ($actor['type'] ?? 'staff') === 'parent',
        ];
    }

    // ── Meta ───────────────────────────────────────────────────────────

    public function meta(array $a): array
    {
        $cats = [];
        foreach (self::CATEGORIES as $code => $c) {
            if ($a['is_parent'] && !$c['parents']) continue;
            $cats[] = ['code' => $code, 'group' => $c['group'], 'label' => $c['label'], 'domain' => $c['domain'],
                'priority' => $c['priority'], 'learner' => $c['learner'], 'goes_to' => $this->queueLabel($c['queue'])];
        }
        $handler = $this->isHandlerAnywhere($a);
        $out = [
            'categories' => $cats,
            'priorities' => self::PRIORITY_LABELS,
            'statuses' => self::STATUS_LABELS,
            'queues' => array_map(static fn ($q) => $q['label'], self::QUEUES),
            'can' => [
                'handle' => $handler,
                'see_all_school' => $a['school_manager'],
                'see_all_system' => $a['system_manager'],
                'assign' => $handler,
            ],
            'learners' => $a['is_parent'] ? $this->parentChildren((int) ($a['parent_id'] ?? 0)) : [],
        ];
        if ($handler) {
            $out['departments'] = $this->departments();
            $out['assignees'] = $this->assignees();
        }
        return $out;
    }

    /** Learner search for staff (current year enrollments). */
    public function searchLearners(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $st = $this->db->prepare('SELECT student_id, admission_no, full_name, class_name, stream_name FROM '
            . ReadReplicaService::qualifiedRef('student_directory')
            . " WHERE enrollment_status = 'active' AND (full_name LIKE ? OR admission_no LIKE ?)
                ORDER BY full_name, is_current_year DESC, academic_year_start_date DESC LIMIT 60");
        $st->execute([$like, $like]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sid = (int) $r['student_id'];
            if (isset($out[$sid])) continue; // one line per learner (an incoming-year enrollment can also be active)
            $out[$sid] = ['id' => $sid, 'label' => trim($r['full_name'] . ' (' . $r['admission_no'] . ')' . ($r['class_name'] ? ', ' . $r['class_name'] . ' ' . $r['stream_name'] : ''))];
            if (count($out) >= 20) break;
        }
        return array_values($out);
    }

    // ── Create ─────────────────────────────────────────────────────────

    public function create(array $d, array $a): array
    {
        $code = (string) ($d['category'] ?? '');
        $cat = self::CATEGORIES[$code] ?? null;
        if (!$cat) throw new RuntimeException('Choose what the ticket is about.');
        if ($a['is_parent'] && !$cat['parents']) throw new RuntimeException('Choose what the ticket is about.');
        $title = trim((string) ($d['title'] ?? ''));
        $desc = trim((string) ($d['description'] ?? ''));
        if ($title === '') throw new RuntimeException('Give the ticket a short title.');
        if (mb_strlen($desc) < 5) throw new RuntimeException('Describe what happened.');

        $studentId = (int) ($d['student_id'] ?? 0) ?: null;
        if ($cat['learner'] === 'required' && !$studentId) throw new RuntimeException('Choose the learner this is about.');
        if ($cat['learner'] === 'none') $studentId = null;
        $learner = null;
        if ($studentId) {
            if ($a['is_parent'] && !in_array($studentId, array_column($this->parentChildren((int) ($a['parent_id'] ?? 0)), 'id'), true)) {
                throw new RuntimeException('Choose one of your children.');
            }
            $learner = $this->learner($studentId);
            if (!$learner) throw new RuntimeException('That learner was not found.');
        }

        $priority = (string) ($d['priority'] ?? '');
        if (!isset(self::PRIORITY_LABELS[$priority]) || $a['is_parent']) $priority = $cat['priority'];
        // Only a real emergency category is an emergency; nobody can raise "facilities" to emergency.
        if ($priority === 'emergency' && $cat['queue'] !== 'emergency') $priority = 'urgent';
        if ($cat['queue'] === 'emergency') $priority = 'emergency';

        $queue = $cat['queue'];
        $queueStaff = null;
        if ($queue === 'class') $queueStaff = $learner['class_teacher_id'] ? (int) $learner['class_teacher_id'] : null;

        $occurred = null;
        if (!empty($d['occurred_at'])) {
            $ts = strtotime((string) $d['occurred_at']);
            if ($ts === false) throw new RuntimeException('Enter a valid date and time for when it happened.');
            if ($ts > time() + 300) throw new RuntimeException('When it happened cannot be in the future.');
            $occurred = date('Y-m-d H:i:s', $ts);
        }

        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO incident_tickets
                    (domain, category, queue, queue_staff_id, priority, title, description, location, occurred_at,
                     reporter_user_id, reporter_type, student_id, class_stream_id, due_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $cat['domain'], $code, $queue, $queueStaff, $priority,
                    mb_substr($title, 0, 180), mb_substr($desc, 0, 10000),
                    !empty($d['location']) ? mb_substr(trim((string) $d['location']), 0, 180) : null,
                    $occurred, (int) $a['user_id'], $a['is_parent'] ? 'parent' : 'staff',
                    $studentId, $learner['academic_year_class_stream_id'] ?? null,
                    date('Y-m-d H:i:s', time() + 3600 * self::SLA_HOURS[$priority]),
                ]);
            $id = (int) $this->db->lastInsertId();
            $no = sprintf('%s-%s-%05d', $cat['domain'] === 'system' ? 'SYS' : 'INC', date('Y'), $id);
            $this->db->prepare('UPDATE incident_tickets SET ticket_no = ? WHERE id = ?')->execute([$no, $id]);
            $this->event($id, (int) $a['user_id'], 'created', null, null, 'open');
            if ($own) $this->db->commit();
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }

        $ticket = $this->row($id);
        $goesTo = $queue === 'class' && !$queueStaff ? 'the Deputy Head (Academic)' : ($queue === 'class' ? 'the class teacher' : $this->queueLabel($queue));
        $this->notify((int) $a['user_id'], "Ticket {$no} received",
            "We received your ticket \"{$ticket['title']}\". Your ticket number is {$no}. It has gone to {$goesTo}.",
            $priority === 'emergency' ? 'high' : 'medium', $ticket, $a['is_parent']);
        $this->notify($this->queueRecipients($ticket, (int) $a['user_id']),
            ($priority === 'emergency' ? 'EMERGENCY ' : 'New ticket ') . $no,
            self::CATEGORIES[$code]['label'] . ': ' . $ticket['title'] . ($ticket['location'] ? ' (' . $ticket['location'] . ')' : ''),
            in_array($priority, ['emergency', 'urgent', 'high'], true) ? 'high' : 'medium', $ticket, false);
        FileLogger::write('incidents', ['type' => 'ticket_created', 'ticket_id' => $id, 'ticket_no' => $no, 'queue' => $queue, 'priority' => $priority, 'by' => (int) $a['user_id']]);

        return ['id' => $id, 'ticket_no' => $no, 'goes_to' => $goesTo, 'priority' => $priority, 'due_at' => $ticket['due_at']];
    }

    // ── Read ───────────────────────────────────────────────────────────

    /**
     * view: mine (raised by me) | assigned (to me or my department) |
     *       queue (my queues) | all (everything I may see).
     */
    public function list(array $a, array $f = []): array
    {
        [$scopeSql, $params] = $this->scopeSql($a);
        $view = (string) ($f['view'] ?? 'all');
        $where = ["($scopeSql)"];
        if ($view === 'mine') { $where[] = 't.reporter_user_id = ?'; $params[] = (int) $a['user_id']; }
        elseif ($view === 'assigned') {
            $or = ['t.assigned_user_id = ?']; $params[] = (int) $a['user_id'];
            if ($a['departments']) $or[] = 't.assigned_department_id IN (' . implode(',', $a['departments']) . ')';
            $where[] = '(' . implode(' OR ', $or) . ')';
        } elseif ($view === 'queue') {
            [$qSql, $qParams] = $this->handlerSql($a);
            $where[] = "($qSql)"; $params = array_merge($params, $qParams);
            $where[] = 't.reporter_user_id <> ?'; $params[] = (int) $a['user_id'];
        }
        if (!empty($f['status'])) {
            if ($f['status'] === 'active') $where[] = "t.status IN ('" . implode("','", self::ACTIVE) . "')";
            elseif (isset(self::STATUS_LABELS[$f['status']])) { $where[] = 't.status = ?'; $params[] = $f['status']; }
        }
        if (!empty($f['domain']) && in_array($f['domain'], ['school', 'system'], true)) { $where[] = 't.domain = ?'; $params[] = $f['domain']; }
        if (!empty($f['queue']) && isset(self::QUEUES[$f['queue']])) { $where[] = 't.queue = ?'; $params[] = $f['queue']; }
        if (!empty($f['priority']) && isset(self::PRIORITY_LABELS[$f['priority']])) { $where[] = 't.priority = ?'; $params[] = $f['priority']; }
        if (!empty($f['q'])) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], trim((string) $f['q'])) . '%';
            $where[] = '(t.ticket_no LIKE ? OR t.title LIKE ? OR t.description LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        $st = $this->db->prepare('SELECT t.* FROM incident_tickets t WHERE ' . implode(' AND ', $where)
            . " ORDER BY FIELD(t.status,'open','assigned','in_progress','waiting_on_reporter','resolved','closed','cancelled'),
                       FIELD(t.priority,'emergency','urgent','high','normal','low'), t.id DESC LIMIT 500");
        $st->execute($params);
        $rows = $this->present($st->fetchAll(PDO::FETCH_ASSOC), $a);

        $summary = ['active' => 0, 'emergency' => 0, 'overdue' => 0, 'resolved' => 0, 'unassigned' => 0];
        foreach ($rows as $r) {
            if (in_array($r['status'], self::ACTIVE, true)) {
                $summary['active']++;
                if ($r['priority'] === 'emergency') $summary['emergency']++;
                if ($r['overdue']) $summary['overdue']++;
                if (!$r['assigned_user_id'] && !$r['assigned_department_id']) $summary['unassigned']++;
            } elseif ($r['status'] === 'resolved' || $r['status'] === 'closed') $summary['resolved']++;
        }
        return ['tickets' => $rows, 'summary' => $summary];
    }

    public function get(int $id, array $a): array
    {
        $t = $this->visible($id, $a);
        $handler = $this->isHandler($t, $a);
        $sql = 'SELECT id, actor_user_id, event_type, visibility, body, from_status, to_status, meta, created_at FROM incident_ticket_events WHERE ticket_id = ?';
        if (!$handler) $sql .= " AND visibility = 'public'";
        $st = $this->db->prepare($sql . ' ORDER BY id');
        $st->execute([$id]);
        $events = $st->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->userNames(array_column($events, 'actor_user_id'));
        foreach ($events as &$e) {
            $e['actor_name'] = $e['actor_user_id'] ? ($names[(int) $e['actor_user_id']] ?? 'Someone') : 'The system';
            $e['is_me'] = (int) $e['actor_user_id'] === (int) $a['user_id'];
            $e['meta'] = $e['meta'] ? json_decode((string) $e['meta'], true) : null;
        }
        unset($e);
        $row = $this->present([$t], $a)[0];
        $mine = (int) $t['reporter_user_id'] === (int) $a['user_id'];
        $active = in_array($t['status'], self::ACTIVE, true);
        $row['events'] = $events;
        $row['can'] = [
            'handle' => $handler,
            'reply' => $active || $t['status'] === 'resolved',
            'note' => $handler,
            'assign' => $handler && $active,
            'status' => $handler && $active,
            'resolve' => $handler && $active,
            'reopen' => $mine && $t['status'] === 'resolved' && $this->withinReopenWindow($t),
            'close' => ($mine || $handler) && $t['status'] === 'resolved',
            'cancel' => $mine && $active,
        ];
        return $row;
    }

    // ── Actions ────────────────────────────────────────────────────────

    public function reply(int $id, string $body, bool $internal, array $a): array
    {
        $t = $this->visible($id, $a);
        $handler = $this->isHandler($t, $a);
        $body = trim($body);
        if ($body === '') throw new RuntimeException('Write your reply.');
        if ($internal && !$handler) throw new RuntimeException('Only the people handling a ticket can add internal notes.', 403);
        if (in_array($t['status'], ['closed', 'cancelled'], true)) throw new RuntimeException('This ticket is closed. Open a new ticket if you need more help.', 409);
        $mine = (int) $t['reporter_user_id'] === (int) $a['user_id'];

        $this->event($id, (int) $a['user_id'], $internal ? 'note' : 'reply', mb_substr($body, 0, 10000), null, null, $internal ? 'internal' : 'public');
        if (!$internal && $handler && !$mine && !$t['first_response_at']) {
            $this->db->prepare('UPDATE incident_tickets SET first_response_at = NOW() WHERE id = ?')->execute([$id]);
        }
        if (!$internal && $mine && $t['status'] === 'waiting_on_reporter') {
            $this->setStatusRaw($t, 'in_progress', (int) $a['user_id'], null);
        }
        if (!$internal) {
            if ($mine) {
                $this->notify($this->workerRecipients($t, (int) $a['user_id']), "Reply on {$t['ticket_no']}",
                    $this->userName((int) $a['user_id']) . ': ' . mb_substr($body, 0, 180), 'medium', $t, false);
            } else {
                $this->notify((int) $t['reporter_user_id'], "Update on your ticket {$t['ticket_no']}",
                    mb_substr($body, 0, 200), 'medium', $t, $t['reporter_type'] === 'parent');
            }
        }
        return $this->get($id, $a);
    }

    public function assign(int $id, array $d, array $a): array
    {
        $t = $this->visible($id, $a);
        if (!$this->isHandler($t, $a)) throw new RuntimeException('Only the people handling this ticket can assign it.', 403);
        if (!in_array($t['status'], self::ACTIVE, true)) throw new RuntimeException('This ticket is no longer open.', 409);
        $userId = (int) ($d['user_id'] ?? 0) ?: null;
        $deptId = (int) ($d['department_id'] ?? 0) ?: null;
        if (!$userId && !$deptId) throw new RuntimeException('Choose a person or a department.');
        $label = [];
        if ($userId) {
            $ok = $this->db->prepare("SELECT 1 FROM users WHERE id = ? AND status = 'active'");
            $ok->execute([$userId]);
            if (!$ok->fetchColumn()) throw new RuntimeException('That person was not found.');
            $label[] = $this->userName($userId);
        }
        if ($deptId) {
            $dept = $this->departmentName($deptId);
            if ($dept === null) throw new RuntimeException('That department was not found.');
            $label[] = $dept;
        }
        $note = trim((string) ($d['note'] ?? ''));
        $to = $t['status'] === 'open' ? 'assigned' : $t['status'];
        $this->db->prepare('UPDATE incident_tickets SET assigned_user_id = ?, assigned_department_id = ?, status = ? WHERE id = ?')
            ->execute([$userId, $deptId, $to, $id]);
        $this->event($id, (int) $a['user_id'], 'assigned', $note !== '' ? mb_substr($note, 0, 4000) : null, $t['status'], $to, 'public',
            ['user_id' => $userId, 'department_id' => $deptId, 'label' => implode(' / ', $label)]);
        $fresh = $this->row($id);
        $recipients = [];
        if ($userId) $recipients[] = $userId;
        if ($deptId) $recipients = array_merge($recipients, $this->departmentUserIds($deptId));
        $this->notify(array_values(array_diff(array_unique($recipients), [(int) $a['user_id']])), "Ticket {$t['ticket_no']} assigned to you",
            $t['title'] . ($note !== '' ? ' — ' . mb_substr($note, 0, 160) : ''), $t['priority'] === 'emergency' ? 'high' : 'medium', $fresh, false);
        $this->notify((int) $t['reporter_user_id'], "Your ticket {$t['ticket_no']} is being handled",
            'It has been assigned to ' . implode(' / ', $label) . '.', 'medium', $fresh, $t['reporter_type'] === 'parent');
        return $this->get($id, $a);
    }

    public function setStatus(int $id, string $status, ?string $note, array $a): array
    {
        $t = $this->visible($id, $a);
        if (!$this->isHandler($t, $a)) throw new RuntimeException('Only the people handling this ticket can change its status.', 403);
        if (!in_array($status, ['in_progress', 'waiting_on_reporter'], true)) throw new RuntimeException('Choose a valid status.');
        if (!in_array($t['status'], self::ACTIVE, true)) throw new RuntimeException('This ticket is no longer open.', 409);
        if ($status === 'waiting_on_reporter' && trim((string) $note) === '') throw new RuntimeException('Say what you need from the person who opened the ticket.');
        $this->setStatusRaw($t, $status, (int) $a['user_id'], $note);
        if ($note !== null && trim($note) !== '' && !$t['first_response_at']) {
            $this->db->prepare('UPDATE incident_tickets SET first_response_at = NOW() WHERE id = ?')->execute([$id]);
        }
        if ($status === 'waiting_on_reporter') {
            $this->notify((int) $t['reporter_user_id'], "Your reply is needed on {$t['ticket_no']}", mb_substr((string) $note, 0, 200), 'high', $t, $t['reporter_type'] === 'parent');
        }
        return $this->get($id, $a);
    }

    public function resolve(int $id, string $resolution, array $a): array
    {
        $t = $this->visible($id, $a);
        if (!$this->isHandler($t, $a)) throw new RuntimeException('Only the people handling this ticket can resolve it.', 403);
        if (!in_array($t['status'], self::ACTIVE, true)) throw new RuntimeException('This ticket is no longer open.', 409);
        $resolution = trim($resolution);
        if (mb_strlen($resolution) < 5) throw new RuntimeException('Write the solution or what was done.');
        $this->db->prepare("UPDATE incident_tickets SET status = 'resolved', resolution = ?, resolved_by = ?, resolved_at = NOW(),
                                   first_response_at = COALESCE(first_response_at, NOW()) WHERE id = ?")
            ->execute([mb_substr($resolution, 0, 10000), (int) $a['user_id'], $id]);
        $this->event($id, (int) $a['user_id'], 'resolved', mb_substr($resolution, 0, 10000), $t['status'], 'resolved');
        $this->notify((int) $t['reporter_user_id'], "Ticket {$t['ticket_no']} resolved",
            mb_substr($resolution, 0, 220) . ' If this did not solve it, reopen the ticket within ' . self::REOPEN_DAYS . ' days.',
            'medium', $t, $t['reporter_type'] === 'parent');
        FileLogger::write('incidents', ['type' => 'ticket_resolved', 'ticket_id' => $id, 'by' => (int) $a['user_id']]);
        return $this->get($id, $a);
    }

    public function reopen(int $id, string $reason, array $a): array
    {
        $t = $this->visible($id, $a);
        if ((int) $t['reporter_user_id'] !== (int) $a['user_id']) throw new RuntimeException('Only the person who opened the ticket can reopen it.', 403);
        if ($t['status'] !== 'resolved' || !$this->withinReopenWindow($t)) throw new RuntimeException('This ticket can no longer be reopened. Open a new ticket and quote ' . $t['ticket_no'] . '.', 409);
        $reason = trim($reason);
        if ($reason === '') throw new RuntimeException('Say why the problem is not solved.');
        $to = $t['assigned_user_id'] || $t['assigned_department_id'] ? 'assigned' : 'open';
        $this->db->prepare('UPDATE incident_tickets SET status = ?, reopened_count = reopened_count + 1, resolved_at = NULL,
                                   due_at = ?, escalation_level = 0, escalated_at = NULL WHERE id = ?')
            ->execute([$to, date('Y-m-d H:i:s', time() + 3600 * self::SLA_HOURS[$t['priority']]), $id]);
        $this->event($id, (int) $a['user_id'], 'reopened', mb_substr($reason, 0, 4000), 'resolved', $to);
        $this->notify($this->workerRecipients($t, (int) $a['user_id']), "Ticket {$t['ticket_no']} reopened", mb_substr($reason, 0, 200), 'high', $t, false);
        return $this->get($id, $a);
    }

    public function close(int $id, array $a): array
    {
        $t = $this->visible($id, $a);
        $mine = (int) $t['reporter_user_id'] === (int) $a['user_id'];
        if (!$mine && !$this->isHandler($t, $a)) throw new RuntimeException('You cannot close this ticket.', 403);
        if ($t['status'] !== 'resolved') throw new RuntimeException('Only a resolved ticket can be closed.', 409);
        $this->db->prepare("UPDATE incident_tickets SET status = 'closed', closed_at = NOW() WHERE id = ?")->execute([$id]);
        $this->event($id, (int) $a['user_id'], 'closed', $mine ? 'Confirmed solved by the person who opened it.' : null, 'resolved', 'closed');
        return $this->get($id, $a);
    }

    public function cancel(int $id, string $reason, array $a): array
    {
        $t = $this->visible($id, $a);
        if ((int) $t['reporter_user_id'] !== (int) $a['user_id']) throw new RuntimeException('Only the person who opened the ticket can withdraw it.', 403);
        if (!in_array($t['status'], self::ACTIVE, true)) throw new RuntimeException('This ticket is no longer open.', 409);
        $this->db->prepare("UPDATE incident_tickets SET status = 'cancelled', closed_at = NOW() WHERE id = ?")->execute([$id]);
        $this->event($id, (int) $a['user_id'], 'cancelled', trim($reason) !== '' ? mb_substr(trim($reason), 0, 2000) : null, $t['status'], 'cancelled');
        $this->notify($this->workerRecipients($t, (int) $a['user_id']), "Ticket {$t['ticket_no']} withdrawn", $t['title'], 'low', $t, false);
        return $this->get($id, $a);
    }

    // ── SLA (ticker) ───────────────────────────────────────────────────

    /**
     * Escalate open tickets past their response time: first to the queue's
     * managers (School Administrator + Director, or the System
     * Administrator), then — one more response time later — to the
     * Director as well. Each level fires once.
     */
    public function processSla(?int $now = null): array
    {
        $now = $now ?? time();
        $st = $this->db->prepare("SELECT * FROM incident_tickets
                                   WHERE status IN ('open','assigned','in_progress') AND due_at IS NOT NULL AND due_at <= ? AND escalation_level < 2
                                   ORDER BY due_at LIMIT 100");
        $st->execute([date('Y-m-d H:i:s', $now)]);
        $done = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $sla = 3600 * self::SLA_HOURS[$t['priority']];
            $level = (int) $t['escalation_level'];
            $target = strtotime((string) $t['due_at']) + ($level * $sla);
            if ($now < $target) continue;
            $next = $level + 1;
            $upd = $this->db->prepare('UPDATE incident_tickets SET escalation_level = ?, escalated_at = NOW() WHERE id = ? AND escalation_level = ?');
            $upd->execute([$next, (int) $t['id'], $level]);
            if (!$upd->rowCount()) continue;
            $who = $t['domain'] === 'system' ? ['role:' . self::ROLE_SYSADMIN]
                : ($next === 1 ? ['role:' . self::ROLE_SCHOOL_ADMIN, 'role:' . self::ROLE_DIRECTOR] : ['role:' . self::ROLE_DIRECTOR, 'role:' . self::ROLE_SCHOOL_ADMIN]);
            $recipients = array_merge($this->notifier->resolveRecipients($who), $this->workerRecipients($t, 0));
            $this->event((int) $t['id'], null, 'escalated', $next === 1 ? 'Not answered within the response time. Escalated.' : 'Still not resolved. Escalated again.', null, null, 'internal', ['level' => $next]);
            $this->notify(array_values(array_unique($recipients)), "Overdue ticket {$t['ticket_no']}",
                self::PRIORITY_LABELS[$t['priority']] . ' ticket not handled in time: ' . $t['title'], 'high', $t, false);
            $done++;
        }
        return ['escalated' => $done];
    }

    // ── Internals ──────────────────────────────────────────────────────

    private function isHandlerAnywhere(array $a): bool
    {
        return !$a['is_parent'] && ($a['school_manager'] || $a['system_manager'] || $a['queues'] || $a['departments'] || $this->isClassTeacher($a) || $this->hasAssignments($a));
    }

    private function isClassTeacher(array $a): bool
    {
        if (empty($a['staff_id'])) return false;
        $st = $this->db->prepare('SELECT 1 FROM incident_tickets WHERE queue_staff_id = ? LIMIT 1');
        $st->execute([(int) $a['staff_id']]);
        return (bool) $st->fetchColumn() || in_array(self::ROLE_DEPUTY_ACADEMIC, $a['role_ids'], true) || in_array(7, $a['role_ids'], true);
    }

    private function hasAssignments(array $a): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM incident_tickets WHERE assigned_user_id = ? LIMIT 1');
        $st->execute([(int) $a['user_id']]);
        return (bool) $st->fetchColumn();
    }

    /** SQL (alias t) for tickets the actor works on, not counting their own reports. */
    private function handlerSql(array $a): array
    {
        if ($a['is_parent']) return ['1 = 0', []];
        $or = ['t.assigned_user_id = ?'];
        $params = [(int) $a['user_id']];
        if ($a['departments']) $or[] = 't.assigned_department_id IN (' . implode(',', $a['departments']) . ')';
        if ($a['school_manager']) $or[] = "t.domain = 'school'";
        if ($a['system_manager']) $or[] = "t.domain = 'system'";
        $queues = array_values(array_diff($a['queues'], ['class']));
        if ($queues) $or[] = "t.queue IN ('" . implode("','", $queues) . "')";
        if (!empty($a['staff_id'])) { $or[] = "(t.queue = 'class' AND t.queue_staff_id = ?)"; $params[] = (int) $a['staff_id']; }
        // A class ticket with no class teacher goes to the Deputy Head (Academic).
        if (in_array(self::ROLE_DEPUTY_ACADEMIC, $a['role_ids'], true)) $or[] = "(t.queue = 'class' AND t.queue_staff_id IS NULL)";
        return [implode(' OR ', $or), $params];
    }

    private function scopeSql(array $a): array
    {
        [$h, $p] = $this->handlerSql($a);
        return ["t.reporter_user_id = ? OR $h", array_merge([(int) $a['user_id']], $p)];
    }

    private function visible(int $id, array $a): array
    {
        [$scope, $params] = $this->scopeSql($a);
        $st = $this->db->prepare("SELECT t.* FROM incident_tickets t WHERE t.id = ? AND ($scope)");
        $st->execute(array_merge([$id], $params));
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) throw new RuntimeException('Ticket not found.', 404);
        return $t;
    }

    private function isHandler(array $t, array $a): bool
    {
        [$h, $p] = $this->handlerSql($a);
        $st = $this->db->prepare("SELECT 1 FROM incident_tickets t WHERE t.id = ? AND ($h)");
        $st->execute(array_merge([(int) $t['id']], $p));
        return (bool) $st->fetchColumn();
    }

    private function row(int $id): array
    {
        $st = $this->db->prepare('SELECT * FROM incident_tickets WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function setStatusRaw(array $t, string $to, int $userId, ?string $note): void
    {
        $this->db->prepare('UPDATE incident_tickets SET status = ? WHERE id = ?')->execute([$to, (int) $t['id']]);
        $this->event((int) $t['id'], $userId, 'status', $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 4000) : null, $t['status'], $to);
    }

    private function event(int $ticketId, ?int $actor, string $type, ?string $body, ?string $from, ?string $to, string $visibility = 'public', ?array $meta = null): void
    {
        $this->db->prepare('INSERT INTO incident_ticket_events (ticket_id, actor_user_id, event_type, visibility, body, from_status, to_status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ticketId, $actor ?: null, $type, $visibility, $body, $from, $to, $meta ? json_encode($meta) : null]);
    }

    private function withinReopenWindow(array $t): bool
    {
        return !empty($t['resolved_at']) && strtotime((string) $t['resolved_at']) >= time() - 86400 * self::REOPEN_DAYS;
    }

    private function queueLabel(string $queue): string
    {
        return match ($queue) {
            'emergency' => 'the School Administrator and the Director',
            'finance' => 'the Accounts office',
            'academic' => 'the Headteacher and the Deputy Head (Academic)',
            'class' => 'the class teacher',
            'welfare' => 'the Deputy Head (Discipline) and the Chaplain',
            'operations' => 'the School Administrator',
            'system' => 'the System Administrator',
            default => 'the school',
        };
    }

    /** Users who work a new ticket's queue. */
    private function queueRecipients(array $t, int $exclude): array
    {
        $who = [];
        if ($t['queue'] === 'class') {
            $who[] = $t['queue_staff_id'] ? 'staff:' . (int) $t['queue_staff_id'] : 'role:' . self::ROLE_DEPUTY_ACADEMIC;
        } else {
            foreach (self::QUEUES[$t['queue']]['roles'] ?? [] as $r) $who[] = 'role:' . $r;
        }
        // The School Administrator follows every school ticket that is urgent or worse.
        if ($t['domain'] === 'school' && in_array($t['priority'], ['urgent', 'emergency', 'high'], true)) $who[] = 'role:' . self::ROLE_SCHOOL_ADMIN;
        return array_values(array_diff($this->notifier->resolveRecipients($who), [$exclude]));
    }

    /** Users working an existing ticket: the assignee/department, else the queue. */
    private function workerRecipients(array $t, int $exclude): array
    {
        $ids = [];
        if ($t['assigned_user_id']) $ids[] = (int) $t['assigned_user_id'];
        if ($t['assigned_department_id']) $ids = array_merge($ids, $this->departmentUserIds((int) $t['assigned_department_id']));
        if (!$ids) $ids = $this->queueRecipients($t, $exclude);
        return array_values(array_diff(array_unique($ids), [$exclude]));
    }

    private function notify($recipients, string $title, string $message, string $priority, array $t, bool $parent): void
    {
        if (!$recipients) return;
        try {
            $this->notifier->push($recipients, 'incident_ticket', $title, $message, $priority, [
                'action_url' => $parent ? 'parent_portal.php?route=tickets&ticket=' . (int) $t['id'] : 'home.php?route=incident_tickets&ticket=' . (int) $t['id'],
                'reference_type' => 'incident_ticket',
                'reference_id' => (int) $t['id'],
            ]);
        } catch (\Throwable $e) {
            FileLogger::write('incidents', ['type' => 'ticket_notify_failed', 'ticket_id' => (int) ($t['id'] ?? 0), 'error' => $e->getMessage()]);
        }
    }

    private function present(array $rows, array $a): array
    {
        if (!$rows) return [];
        $users = $this->userNames(array_merge(array_column($rows, 'reporter_user_id'), array_column($rows, 'assigned_user_id'), array_column($rows, 'resolved_by')));
        $depts = [];
        foreach (array_unique(array_filter(array_map('intval', array_column($rows, 'assigned_department_id')))) as $d) $depts[$d] = $this->departmentName($d);
        $learners = [];
        foreach (array_unique(array_filter(array_map('intval', array_column($rows, 'student_id')))) as $s) $learners[$s] = $this->learner($s);
        $teachers = $this->staffNames(array_column($rows, 'queue_staff_id'));
        $now = time();
        return array_map(function ($r) use ($users, $depts, $learners, $teachers, $now, $a) {
            $l = $r['student_id'] ? ($learners[(int) $r['student_id']] ?? null) : null;
            $active = in_array($r['status'], self::ACTIVE, true);
            $cat = self::CATEGORIES[$r['category']] ?? ['label' => ucfirst(str_replace('_', ' ', $r['category'])), 'group' => ''];
            return [
                'id' => (int) $r['id'], 'ticket_no' => $r['ticket_no'], 'domain' => $r['domain'],
                'category' => $r['category'], 'category_label' => $cat['label'], 'group' => $cat['group'],
                'queue' => $r['queue'], 'queue_label' => self::QUEUES[$r['queue']]['label'] ?? $r['queue'],
                'class_teacher_name' => $r['queue_staff_id'] ? ($teachers[(int) $r['queue_staff_id']] ?? '') : '',
                'priority' => $r['priority'], 'priority_label' => self::PRIORITY_LABELS[$r['priority']] ?? $r['priority'],
                'title' => $r['title'], 'description' => $r['description'], 'location' => $r['location'], 'occurred_at' => $r['occurred_at'],
                'reporter_user_id' => (int) $r['reporter_user_id'], 'reporter_type' => $r['reporter_type'],
                'reporter_name' => $users[(int) $r['reporter_user_id']] ?? '', 'is_mine' => (int) $r['reporter_user_id'] === (int) $a['user_id'],
                'student_id' => $r['student_id'] ? (int) $r['student_id'] : null,
                'learner_name' => $l ? trim($l['full_name'] . ' (' . $l['admission_no'] . ')') : '',
                'learner_class' => $l ? trim(($l['class_name'] ?? '') . ' ' . ($l['stream_name'] ?? '')) : '',
                'assigned_user_id' => $r['assigned_user_id'] ? (int) $r['assigned_user_id'] : null,
                'assigned_user_name' => $r['assigned_user_id'] ? ($users[(int) $r['assigned_user_id']] ?? '') : '',
                'assigned_department_id' => $r['assigned_department_id'] ? (int) $r['assigned_department_id'] : null,
                'assigned_department_name' => $r['assigned_department_id'] ? ($depts[(int) $r['assigned_department_id']] ?? '') : '',
                'status' => $r['status'], 'status_label' => self::STATUS_LABELS[$r['status']] ?? $r['status'],
                'resolution' => $r['resolution'], 'resolved_by_name' => $r['resolved_by'] ? ($users[(int) $r['resolved_by']] ?? '') : '',
                'resolved_at' => $r['resolved_at'], 'closed_at' => $r['closed_at'], 'first_response_at' => $r['first_response_at'],
                'due_at' => $r['due_at'], 'overdue' => $active && $r['due_at'] && strtotime((string) $r['due_at']) < $now,
                'escalation_level' => (int) $r['escalation_level'], 'reopened_count' => (int) $r['reopened_count'],
                'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ];
        }, $rows);
    }

    private function learner(int $studentId): ?array
    {
        $st = $this->db->prepare('SELECT student_id, admission_no, full_name, class_name, stream_name, class_teacher_id, academic_year_class_stream_id FROM '
            . ReadReplicaService::qualifiedRef('student_directory')
            . " WHERE student_id = ? ORDER BY (enrollment_status = 'active') DESC, is_current_year DESC, academic_year_start_date ASC LIMIT 1");
        $st->execute([$studentId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) return $r;
        // Not yet in the read model: fall back to the learner's own record.
        $s = $this->db->prepare('SELECT id AS student_id, admission_no, person_id FROM students WHERE id = ?');
        $s->execute([$studentId]);
        $s = $s->fetch(PDO::FETCH_ASSOC);
        if (!$s) return null;
        $p = $this->persons([(int) $s['person_id']]);
        return ['student_id' => $s['student_id'], 'admission_no' => $s['admission_no'], 'full_name' => $p[(int) $s['person_id']] ?? '',
            'class_name' => '', 'stream_name' => '', 'class_teacher_id' => null, 'academic_year_class_stream_id' => null];
    }

    private function parentChildren(int $parentId): array
    {
        if ($parentId <= 0) return [];
        $st = $this->db->prepare('SELECT student_id FROM student_parents WHERE parent_id = ?');
        $st->execute([$parentId]);
        $out = [];
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $sid) {
            $l = $this->learner($sid);
            if ($l) $out[] = ['id' => $sid, 'label' => trim($l['full_name'] . ($l['class_name'] ? ', ' . $l['class_name'] . ' ' . $l['stream_name'] : ''))];
        }
        return $out;
    }

    private function departments(): array
    {
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'name' => $r['name']],
            $this->db->query("SELECT id, name FROM departments WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC));
    }

    private function departmentName(int $id): ?string
    {
        $st = $this->db->prepare('SELECT name FROM departments WHERE id = ?');
        $st->execute([$id]);
        $n = $st->fetchColumn();
        return $n === false ? null : (string) $n;
    }

    private function departmentUserIds(int $deptId): array
    {
        $st = $this->db->prepare('SELECT staff_id FROM ' . ReadReplicaService::qualifiedRef('staff_department_assignments')
            . ' WHERE department_id = ? AND (effective_to IS NULL OR effective_to >= CURDATE())');
        $st->execute([$deptId]);
        $staff = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $head = $this->db->prepare('SELECT head_id FROM departments WHERE id = ?');
        $head->execute([$deptId]);
        if ($h = (int) $head->fetchColumn()) $staff[] = $h;
        return $staff ? $this->notifier->userIdsForStaff($staff) : [];
    }

    private function assignees(): array
    {
        $rows = $this->db->query('SELECT user_id, full_name, role_name, department_name FROM ' . ReadReplicaService::qualifiedRef('staff_directory')
            . " WHERE staff_status = 'active' AND user_id IS NOT NULL AND user_status = 'active' ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            if (!isset($out[$id])) $out[$id] = ['id' => $id, 'name' => $r['full_name'], 'roles' => []];
            if ($r['role_name'] && !in_array($r['role_name'], $out[$id]['roles'], true)) $out[$id]['roles'][] = $r['role_name'];
        }
        return array_values(array_map(static fn ($p) => ['id' => $p['id'], 'label' => $p['name'] . ($p['roles'] ? ' (' . implode(', ', $p['roles']) . ')' : '')], $out));
    }

    private function userName(int $id): string
    {
        return $this->userNames([$id])[$id] ?? 'Someone';
    }

    private function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $rows = $this->db->query('SELECT id, person_id, username FROM users WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $persons = $this->persons(array_column($rows, 'person_id'));
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id']] = ($persons[(int) $r['person_id']] ?? '') ?: (string) $r['username'];
        return $out;
    }

    private function staffNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $rows = $this->db->query('SELECT id, person_id FROM staff WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $persons = $this->persons(array_column($rows, 'person_id'));
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id']] = $persons[(int) $r['person_id']] ?? '';
        return $out;
    }

    private function persons(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $out = [];
        foreach ($this->db->query('SELECT id, first_name, last_name FROM persons WHERE id IN (' . implode(',', $ids) . ')') as $p) {
            $out[(int) $p['id']] = trim($p['first_name'] . ' ' . $p['last_name']);
        }
        return $out;
    }
}

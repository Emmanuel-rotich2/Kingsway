<?php

namespace App\API\Services;

use PDO;
use RuntimeException;

/**
 * Staff suspensions. Only the School Administrator or the Director suspends a
 * staff member or lifts a suspension. While a suspension covers today the
 * staff member cannot sign in, and every API call they make is refused
 * (checked in AuthMiddleware and at sign-in / token refresh).
 *
 * Keyed reads on the primary: a suspension takes effect at once.
 */
final class StaffSuspensionService
{
    public const DECIDE_ROLES = [3, 4];

    public function __construct(private PDO $db) {}

    public static function canDecide(array $roleIds): bool
    {
        return (bool) array_intersect(array_map('intval', $roleIds), self::DECIDE_ROLES);
    }

    /** The suspension covering today for this user, or null. */
    public static function activeForUser(PDO $db, int $userId): ?array
    {
        if ($userId <= 0) return null;
        $u = $db->prepare('SELECT person_id FROM users WHERE id = ?');
        $u->execute([$userId]);
        $personId = (int) $u->fetchColumn();
        if (!$personId) return null;
        $s = $db->prepare('SELECT id FROM staff WHERE person_id = ?');
        $s->execute([$personId]);
        $staffIds = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        if (!$staffIds) return null;
        $q = $db->prepare("SELECT id, staff_id, start_date, end_date FROM staff_suspensions
                            WHERE staff_id IN (" . implode(',', $staffIds) . ") AND status = 'active'
                              AND start_date <= CURDATE() AND end_date >= CURDATE()
                            ORDER BY end_date DESC LIMIT 1");
        $q->execute();
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function message(array $suspension): string
    {
        return sprintf('Your staff account is suspended until %s. Please contact the School Administrator.',
            date('j M Y', strtotime((string) $suspension['end_date'])));
    }

    public function list(?string $status = null): array
    {
        $sql = 'SELECT id, staff_id, start_date, end_date, reason, status, imposed_by, imposed_at, lifted_by, lifted_at, lift_reason FROM staff_suspensions';
        $params = [];
        if ($status) { $sql .= ' WHERE status = ?'; $params[] = $status; }
        $stmt = $this->db->prepare($sql . ' ORDER BY start_date DESC, id DESC LIMIT 300');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $staff = $this->staffNames(array_column($rows, 'staff_id'));
        $users = $this->userNames(array_merge(array_column($rows, 'imposed_by'), array_column($rows, 'lifted_by')));
        $today = date('Y-m-d');
        return array_map(static fn ($r) => $r + [
            'staff_name' => $staff[(int) $r['staff_id']]['name'] ?? 'Staff member',
            'staff_no' => $staff[(int) $r['staff_id']]['staff_no'] ?? '',
            'imposed_by_name' => $users[(int) $r['imposed_by']] ?? '',
            'lifted_by_name' => $r['lifted_by'] ? ($users[(int) $r['lifted_by']] ?? '') : '',
            'in_effect' => $r['status'] === 'active' && $r['start_date'] <= $today && $r['end_date'] >= $today,
        ], $rows);
    }

    public function suspend(array $d, int $userId): array
    {
        $staffId = (int) ($d['staff_id'] ?? 0);
        $from = (string) ($d['start_date'] ?? '');
        $to = (string) ($d['end_date'] ?? '');
        $reason = trim((string) ($d['reason'] ?? ''));
        if ($staffId <= 0) throw new RuntimeException('Choose the staff member.');
        foreach ([$from, $to] as $date) {
            $dt = \DateTime::createFromFormat('!Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date) throw new RuntimeException('Enter the first and last day of the suspension.');
        }
        if ($to < $from) throw new RuntimeException('The last day cannot be before the first day.');
        if ($reason === '') throw new RuntimeException('Give the reason for the suspension.');
        $chk = $this->db->prepare('SELECT 1 FROM staff WHERE id = ?');
        $chk->execute([$staffId]);
        if (!$chk->fetchColumn()) throw new RuntimeException('Staff member not found.', 404);
        $mine = $this->db->prepare('SELECT person_id FROM staff WHERE id = ?');
        $mine->execute([$staffId]);
        $person = (int) $mine->fetchColumn();
        $me = $this->db->prepare('SELECT person_id FROM users WHERE id = ?');
        $me->execute([$userId]);
        if ($person && $person === (int) $me->fetchColumn()) throw new RuntimeException('You cannot suspend yourself.');
        $this->db->prepare('INSERT INTO staff_suspensions (staff_id, start_date, end_date, reason, imposed_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$staffId, $from, $to, mb_substr($reason, 0, 5000), $userId]);
        $id = (int) $this->db->lastInsertId();
        \App\API\Includes\FileLogger::write('staff', ['type' => 'staff_suspended', 'suspension_id' => $id, 'staff_id' => $staffId, 'by' => $userId, 'from' => $from, 'to' => $to]);
        return ['id' => $id];
    }

    public function lift(int $id, ?string $reason, int $userId): array
    {
        $stmt = $this->db->prepare("UPDATE staff_suspensions SET status = 'lifted', lifted_by = ?, lifted_at = NOW(), lift_reason = ? WHERE id = ? AND status = 'active'");
        $stmt->execute([$userId, $reason ? mb_substr(trim($reason), 0, 2000) : null, $id]);
        if (!$stmt->rowCount()) throw new RuntimeException('That suspension is not active.', 409);
        \App\API\Includes\FileLogger::write('staff', ['type' => 'staff_suspension_lifted', 'suspension_id' => $id, 'by' => $userId]);
        return ['id' => $id, 'status' => 'lifted'];
    }

    private function staffNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $rows = $this->db->query('SELECT id, person_id, staff_no FROM staff WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $persons = $this->persons(array_column($rows, 'person_id'));
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id']] = ['name' => $persons[(int) $r['person_id']] ?? '', 'staff_no' => $r['staff_no']];
        return $out;
    }

    private function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $rows = $this->db->query('SELECT id, person_id FROM users WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC);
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

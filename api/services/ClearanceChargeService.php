<?php

namespace App\API\Services;

use App\Database\Database;
use InvalidArgumentException;
use PDO;

/**
 * Lost, damaged or unreturned items found during a learner's clearance.
 *
 * A department records the item and its replacement cost; the charge is
 * billed to the learner's fee account through one extra-charge obligation
 * per learner and year ("Clearance: lost or damaged items"), whose amount is
 * the sum of their charges and whose waived amount is the sum written off.
 * The fee balance (and so the Finance line of the clearance) follows it, and
 * it shows on the fee statement. The extra charge and its schedule are
 * created per year and kept inactive, so the automatic extra-charge billing
 * never applies them to anyone.
 *
 * The library's own records are read too: books a learner still holds and
 * unpaid fines must be returned, paid or charged here before the Library
 * line can be cleared.
 */
class ClearanceChargeService
{
    public const CHARGE_NAME = 'Clearance: lost or damaged items';
    /** Lines (departments) that raise charges. */
    public const CHARGING_LINES = ['property', 'kitchen', 'library', 'talent', 'boarding', 'deputy', 'headteacher'];
    public const KINDS = ['lost' => 'Lost', 'damaged' => 'Damaged', 'unreturned' => 'Not returned', 'fine' => 'Library fine', 'other' => 'Other'];
    /** Fee balances refresh every 60 s; Finance waits this long after a charge changes. */
    public const SETTLE_SECONDS = 120;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getInstance()->getConnection();
    }

    /** [student id][line] => charges (all statuses), for the leavers of a year. */
    public function chargesFor(array $studentIds, int $yearId): array
    {
        $ids = array_values(array_filter(array_map('intval', $studentIds)));
        if (!$ids) return [];
        $out = [];
        try {
            $stmt = $this->db->prepare(
                "SELECT id, student_id, clearance_type, kind, item, description, amount, status, source_type, source_id,
                        created_by, created_at, resolved_by, resolved_at, resolution_note
                   FROM clearance_charges
                  WHERE academic_year_id = ? AND student_id IN (" . implode(',', $ids) . ")
                  ORDER BY id"
            );
            $stmt->execute([$yearId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $c['amount'] = (float) $c['amount'];
                $c['kind_label'] = self::KINDS[$c['kind']] ?? $c['kind'];
                $out[(int) $c['student_id']][$c['clearance_type']][] = $c;
            }
        } catch (\PDOException $tableMissing) {
            return [];
        }
        return $out;
    }

    /** Seconds since the learner's charges last changed (null when never). */
    public function secondsSinceLastChange(int $studentId, int $yearId): ?int
    {
        try {
            $stmt = $this->db->prepare(
                "SELECT TIMESTAMPDIFF(SECOND, MAX(updated_at), NOW()) FROM clearance_charges WHERE student_id = ? AND academic_year_id = ?"
            );
            $stmt->execute([$studentId, $yearId]);
            $v = $stmt->fetchColumn();
            return $v === null || $v === false ? null : (int) $v;
        } catch (\PDOException $tableMissing) {
            return null;
        }
    }

    /**
     * What the library's records still hold against the learner: books not
     * returned and unpaid fines, each with the clearance charge that settles
     * it (if any).
     */
    public function libraryOutstanding(int $studentId, int $yearId): array
    {
        $charged = [];
        foreach (($this->chargesFor([$studentId], $yearId)[$studentId]['library'] ?? []) as $c) {
            if ($c['status'] !== 'cancelled' && $c['source_type']) $charged[$c['source_type'] . ':' . $c['source_id']] = $c;
        }
        $books = [];
        $fines = [];
        try {
            $stmt = $this->db->prepare(
                "SELECT id, book_id, issued_date, due_date, status FROM library_issues
                  WHERE borrower_type = 'student' AND borrower_id = ? AND returned_date IS NULL AND status IN ('issued', 'overdue', 'lost')"
            );
            $stmt->execute([$studentId]);
            $issues = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $titles = [];
            $bookIds = array_values(array_unique(array_map(static fn ($i) => (int) $i['book_id'], $issues)));
            if ($bookIds) {
                $t = $this->db->prepare("SELECT id, title, isbn FROM library_books WHERE id IN (" . implode(',', array_fill(0, count($bookIds), '?')) . ")");
                $t->execute($bookIds);
                foreach ($t->fetchAll(PDO::FETCH_ASSOC) as $b) $titles[(int) $b['id']] = $b;
            }
            foreach ($issues as $i) {
                $b = $titles[(int) $i['book_id']] ?? [];
                $books[] = [
                    'issue_id' => (int) $i['id'],
                    'title' => $b['title'] ?? ('Book #' . (int) $i['book_id']),
                    'isbn' => $b['isbn'] ?? null,
                    'issued_date' => $i['issued_date'],
                    'due_date' => $i['due_date'],
                    'charge' => $charged['library_issue:' . (int) $i['id']] ?? null,
                ];
            }
            $issueIds = [];
            $all = $this->db->prepare("SELECT id FROM library_issues WHERE borrower_type = 'student' AND borrower_id = ?");
            $all->execute([$studentId]);
            $issueIds = array_map('intval', $all->fetchAll(PDO::FETCH_COLUMN));
            if ($issueIds) {
                $f = $this->db->prepare(
                    "SELECT id, issue_id, fine_amount, days_overdue FROM library_fines
                      WHERE fine_status = 'pending' AND issue_id IN (" . implode(',', array_fill(0, count($issueIds), '?')) . ")"
                );
                $f->execute($issueIds);
                foreach ($f->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $fines[] = [
                        'fine_id' => (int) $row['id'],
                        'issue_id' => (int) $row['issue_id'],
                        'amount' => (float) $row['fine_amount'],
                        'days_overdue' => (int) $row['days_overdue'],
                        'charge' => $charged['library_fine:' . (int) $row['id']] ?? null,
                    ];
                }
            }
        } catch (\PDOException $libraryNotInstalled) {
            return ['books' => [], 'fines' => [], 'unsettled' => 0];
        }
        $unsettled = count(array_filter($books, static fn ($b) => $b['charge'] === null))
            + count(array_filter($fines, static fn ($f) => $f['charge'] === null));
        return ['books' => $books, 'fines' => $fines, 'unsettled' => $unsettled];
    }

    /**
     * Record a lost / damaged / unreturned item (or move a library book or
     * fine) and bill it to the fee account.
     */
    public function add(array $learner, int $yearId, string $line, array $input, ?int $userId): int
    {
        if (!in_array($line, self::CHARGING_LINES, true)) {
            throw new InvalidArgumentException('Charges are recorded by the departments only.', 422);
        }
        if ($learner['document'] !== null) {
            throw new InvalidArgumentException('The ' . strtolower($learner['document_label']) . ' has been issued; no more charges can be added.', 422);
        }
        $sourceType = null;
        $sourceId = null;
        $kind = (string) ($input['kind'] ?? 'lost');
        $item = trim((string) ($input['item'] ?? ''));
        $amount = round((float) ($input['amount'] ?? 0), 2);
        if (!empty($input['checklist_entry_id'])) {
            $sourceType = 'checklist';
            $sourceId = (int) $input['checklist_entry_id'];
        } elseif ($line === 'library' && !empty($input['library_issue_id'])) {
            $sourceType = 'library_issue';
            $sourceId = (int) $input['library_issue_id'];
            $book = null;
            foreach ($this->libraryOutstanding((int) $learner['student_id'], $yearId)['books'] as $b) if ($b['issue_id'] === $sourceId) $book = $b;
            if (!$book) throw new InvalidArgumentException('That book is not out on this learner.', 422);
            if ($book['charge']) throw new InvalidArgumentException('That book is already charged.', 422);
            $item = $item !== '' ? $item : $book['title'];
            if (!in_array($kind, ['lost', 'damaged'], true)) $kind = 'lost';
        } elseif ($line === 'library' && !empty($input['library_fine_id'])) {
            $sourceType = 'library_fine';
            $sourceId = (int) $input['library_fine_id'];
            $fine = null;
            foreach ($this->libraryOutstanding((int) $learner['student_id'], $yearId)['fines'] as $f) if ($f['fine_id'] === $sourceId) $fine = $f;
            if (!$fine) throw new InvalidArgumentException('That fine is not pending on this learner.', 422);
            if ($fine['charge']) throw new InvalidArgumentException('That fine is already on the fee account.', 422);
            $kind = 'fine';
            $item = 'Library fine (' . $fine['days_overdue'] . ' days overdue)';
            $amount = round($fine['amount'], 2);
        }
        if (!isset(self::KINDS[$kind])) throw new InvalidArgumentException('Choose what happened to the item.', 422);
        if ($item === '') throw new InvalidArgumentException('Name the item.', 422);
        if ($amount <= 0 || $amount > 1000000) throw new InvalidArgumentException('Enter the replacement cost in KES.', 422);

        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "INSERT INTO clearance_charges (student_id, academic_year_id, transfer_request_id, clearance_type, kind, item, description, amount, source_type, source_id, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                (int) $learner['student_id'], $yearId, $learner['transfer_id'] ?: null, $line, $kind,
                mb_substr($item, 0, 200), ($d = trim((string) ($input['description'] ?? ''))) !== '' ? mb_substr($d, 0, 500) : null,
                $amount, $sourceType, $sourceId, $userId,
            ]);
            $chargeId = (int) $this->db->lastInsertId();
            $this->syncObligation($learner, $yearId, $userId);
            if ($own) $this->db->commit();
            return $chargeId;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Cancel a charge recorded by mistake (the department that raised it). */
    public function cancel(array $learner, int $yearId, int $chargeId, string $line, ?string $note, ?int $userId): void
    {
        $this->resolve($learner, $yearId, $chargeId, 'cancelled', $note, $userId, $line);
    }

    /** Write a charge off (School Administrator), with the reason. */
    public function waive(array $learner, int $yearId, int $chargeId, ?string $note, ?int $userId): void
    {
        if ($note === null || trim($note) === '') throw new InvalidArgumentException('Give the reason for writing this charge off.', 422);
        $this->resolve($learner, $yearId, $chargeId, 'waived', $note, $userId, null);
    }

    private function resolve(array $learner, int $yearId, int $chargeId, string $status, ?string $note, ?int $userId, ?string $line): void
    {
        $stmt = $this->db->prepare("SELECT * FROM clearance_charges WHERE id = ? AND student_id = ? AND academic_year_id = ?");
        $stmt->execute([$chargeId, (int) $learner['student_id'], $yearId]);
        $charge = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$charge) throw new InvalidArgumentException('Charge not found.', 404);
        if ($charge['status'] !== 'charged') throw new InvalidArgumentException('This charge is already ' . $charge['status'] . '.', 422);
        if ($line !== null && $charge['clearance_type'] !== $line) throw new InvalidArgumentException('Only the department that recorded it can cancel it.', 403);
        if ($learner['document'] !== null) {
            throw new InvalidArgumentException('The ' . strtolower($learner['document_label']) . ' has been issued; the charges are final.', 422);
        }
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "UPDATE clearance_charges SET status = ?, resolved_by = ?, resolved_at = NOW(), resolution_note = ? WHERE id = ?"
            )->execute([$status, $userId, $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null, $chargeId]);
            $this->syncObligation($learner, $yearId, $userId);
            if ($own) $this->db->commit();
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Bring the learner's fee-account obligation in line with their charges. */
    private function syncObligation(array $learner, int $yearId, ?int $userId): void
    {
        $studentId = (int) $learner['student_id'];
        $enrolmentId = (int) $learner['enrollment_id'];
        $sum = $this->db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN status IN ('charged', 'waived') THEN amount ELSE 0 END), 0) AS due,
                    COALESCE(SUM(CASE WHEN status = 'waived' THEN amount ELSE 0 END), 0) AS waived
               FROM clearance_charges WHERE student_id = ? AND academic_year_id = ?"
        );
        $sum->execute([$studentId, $yearId]);
        $t = $sum->fetch(PDO::FETCH_ASSOC);
        $due = round((float) $t['due'], 2);
        $waived = round((float) $t['waived'], 2);
        $scheduleId = $this->scheduleFor($yearId, $userId);

        $find = $this->db->prepare("SELECT id FROM extra_charge_student_obligations WHERE student_academic_enrollment_id = ? AND schedule_id = ? LIMIT 1");
        $find->execute([$enrolmentId, $scheduleId]);
        $obligationId = (int) $find->fetchColumn();
        $status = $due <= 0 ? 'cancelled' : ($waived >= $due ? 'waived' : 'pending');
        if ($obligationId > 0) {
            $this->db->prepare(
                "UPDATE extra_charge_student_obligations SET unit_price = ?, amount_due = ?, amount_waived = ?, status = ? WHERE id = ?"
            )->execute([$due, $due, $waived, $status, $obligationId]);
        } elseif ($due > 0) {
            $term = $this->db->prepare("SELECT id FROM academic_year_terms WHERE academic_year_id = ? ORDER BY closing_date DESC, id DESC LIMIT 1");
            $term->execute([$yearId]);
            $termId = (int) $term->fetchColumn();
            if ($termId <= 0) throw new InvalidArgumentException('The year has no terms to bill the charge to.', 422);
            $this->db->prepare(
                "INSERT INTO extra_charge_student_obligations
                    (student_academic_enrollment_id, schedule_id, academic_year_term_id, due_date, quantity, unit_price, amount_due, amount_waived, status)
                 VALUES (?, ?, ?, CURDATE(), 1, ?, ?, ?, ?)"
            )->execute([$enrolmentId, $scheduleId, $termId, $due, $due, $waived, $status]);
            $obligationId = (int) $this->db->lastInsertId();
        }
        if ($obligationId > 0) {
            $this->db->prepare("UPDATE clearance_charges SET obligation_id = ? WHERE student_id = ? AND academic_year_id = ? AND obligation_id IS NULL")
                ->execute([$obligationId, $studentId, $yearId]);
        }
    }

    /** The year's (inactive) clearance extra charge and schedule, created on first use. */
    private function scheduleFor(int $yearId, ?int $userId): int
    {
        $find = $this->db->prepare(
            "SELECT s.id FROM extra_charge_schedules s WHERE s.extra_charge_id = (
                SELECT id FROM extra_charges WHERE academic_year_id = ? AND name = ? ORDER BY id LIMIT 1) ORDER BY s.id LIMIT 1"
        );
        $find->execute([$yearId, self::CHARGE_NAME]);
        $id = (int) $find->fetchColumn();
        if ($id > 0) return $id;

        $charge = $this->db->prepare("SELECT id FROM extra_charges WHERE academic_year_id = ? AND name = ? ORDER BY id LIMIT 1");
        $charge->execute([$yearId, self::CHARGE_NAME]);
        $chargeId = (int) $charge->fetchColumn();
        if ($chargeId <= 0) {
            $this->db->prepare(
                "INSERT INTO extra_charges (academic_year_id, name, description, amount, calculation_mode, charge_frequency, billing_model,
                                            billing_frequency, visible_on_fee_structure, scope, target_scope, status, created_by)
                 VALUES (?, ?, ?, 0, 'fixed', 'one_time', 'added_to_fees', 'one_time', 0, 'specific_students', 'existing_students', 'inactive', ?)"
            )->execute([$yearId, self::CHARGE_NAME, 'Items a leaving learner lost, damaged or did not return, recorded at clearance. Billed per learner; never applied automatically.', $userId]);
            $chargeId = (int) $this->db->lastInsertId();
        }
        $year = $this->db->prepare("SELECT start_date FROM academic_years WHERE id = ?");
        $year->execute([$yearId]);
        $this->db->prepare(
            "INSERT INTO extra_charge_schedules (extra_charge_id, frequency, starts_on, status) VALUES (?, 'one_time', ?, 'inactive')"
        )->execute([$chargeId, (string) ($year->fetchColumn() ?: date('Y-m-d'))]);
        return (int) $this->db->lastInsertId();
    }
}

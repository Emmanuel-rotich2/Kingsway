<?php

namespace App\API\Services;

use App\Database\Database;
use InvalidArgumentException;
use PDO;

/**
 * The checklist behind each line of a learner's clearance form.
 *
 * Every department checks its items one by one:
 *   returns  - what the learner hands back (sports kit, balls, mattress,
 *              desk, keys ...): returned, never issued, lost or damaged.
 *              Lost and damaged items are charged to the fee account with
 *              their replacement cost (ClearanceChargeService), so the debt
 *              follows the learner to the Finance line.
 *   receives - what the school owes the learner (certificates, medals,
 *              report cards, belongings or documents in its keeping):
 *              handed over, or nothing due.
 * The system adds its own checks from the records it holds: fee arrears and
 * money owed back to the learner (Finance), books out and unpaid fines
 * (Library), open discipline cases (Deputy Headteacher).
 * A line is signed only when every item is settled and every system check
 * passes.
 */
class ClearanceChecklistService
{
    public const OUTCOMES = [
        'returns' => ['returned' => 'Returned', 'not_issued' => 'Never issued', 'lost' => 'Lost (charge)', 'damaged' => 'Damaged (charge)'],
        'receives' => ['given' => 'Handed over / done', 'none_due' => 'Nothing due'],
    ];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getInstance()->getConnection();
    }

    /** Create the learner's checklist from the templates (lines that apply to them). */
    public function ensure(array $learner, int $yearId): void
    {
        try {
            $templates = $this->db->query(
                "SELECT id, clearance_type, label, direction, boarders_only, sort_order FROM clearance_checklist_templates WHERE is_active = 1"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $tableMissing) {
            return;
        }
        $required = [];
        foreach ($learner['checks'] as $c) if ($c['required']) $required[$c['type']] = true;
        $insert = $this->db->prepare(
            "INSERT IGNORE INTO clearance_checklist_entries (student_id, academic_year_id, clearance_type, template_id, label, direction, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($templates as $t) {
            if (!isset($required[$t['clearance_type']])) continue;
            if ((int) $t['boarders_only'] === 1 && empty($learner['is_boarder'])) continue;
            $insert->execute([(int) $learner['student_id'], $yearId, $t['clearance_type'], (int) $t['id'], $t['label'], $t['direction'], (int) $t['sort_order']]);
        }
    }

    /** [student id][line] => checklist entries. */
    public function entriesFor(array $studentIds, int $yearId, array $signers = []): array
    {
        $ids = array_values(array_filter(array_map('intval', $studentIds)));
        if (!$ids) return [];
        try {
            $stmt = $this->db->prepare(
                "SELECT id, student_id, clearance_type, label, direction, outcome, cost, charge_id, note, checked_by, checked_at
                   FROM clearance_checklist_entries
                  WHERE academic_year_id = ? AND student_id IN (" . implode(',', $ids) . ")
                  ORDER BY sort_order, id"
            );
            $stmt->execute([$yearId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $tableMissing) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $r['id'] = (int) $r['id'];
            $r['cost'] = $r['cost'] !== null ? (float) $r['cost'] : null;
            $r['outcome_label'] = $r['outcome'] === 'pending' ? 'Not checked' : (self::OUTCOMES[$r['direction']][$r['outcome']] ?? $r['outcome']);
            $r['checked_by_name'] = $r['checked_by'] ? ($signers[(int) $r['checked_by']] ?? null) : null;
            $out[(int) $r['student_id']][$r['clearance_type']][] = $r;
        }
        return $out;
    }

    /** Every user id that checked an item (for names on the form). */
    public function checkerIds(array $entries): array
    {
        $ids = [];
        array_walk_recursive($entries, static function ($v, $k) use (&$ids) { if ($k === 'checked_by' && $v) $ids[] = (int) $v; });
        return array_values(array_unique($ids));
    }

    /**
     * Check one item. Lost / damaged items need their replacement cost and
     * are charged to the fee account; changing the outcome away from lost /
     * damaged cancels that charge.
     */
    public function record(array $learner, int $yearId, int $entryId, string $outcome, ?float $cost, ?string $note, ?int $userId): string
    {
        $stmt = $this->db->prepare("SELECT * FROM clearance_checklist_entries WHERE id = ? AND student_id = ? AND academic_year_id = ?");
        $stmt->execute([$entryId, (int) $learner['student_id'], $yearId]);
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$entry) throw new InvalidArgumentException('Checklist item not found.', 404);
        if ($learner['document'] !== null) {
            throw new InvalidArgumentException('The ' . strtolower($learner['document_label']) . ' has been issued; the checklist is final.', 422);
        }
        $allowed = self::OUTCOMES[$entry['direction']] ?? [];
        if ($outcome !== 'pending' && !isset($allowed[$outcome])) throw new InvalidArgumentException('Choose what was found for this item.', 422);
        $charges = new ClearanceChargeService($this->db);
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        $chargeable = in_array($outcome, ['lost', 'damaged'], true);
        if ($chargeable && (!$cost || $cost <= 0)) {
            throw new InvalidArgumentException('Enter the replacement or repair cost (KES) of "' . $entry['label'] . '"; it is charged to the fee account.', 422);
        }

        $this->db->beginTransaction();
        try {
            $chargeId = $entry['charge_id'] ? (int) $entry['charge_id'] : null;
            $sameCharge = $chargeId && $chargeable && $entry['outcome'] === $outcome && abs((float) $entry['cost'] - (float) $cost) < 0.005;
            if ($chargeId && !$sameCharge) {
                $status = $this->db->prepare("SELECT status FROM clearance_charges WHERE id = ?");
                $status->execute([$chargeId]);
                if ($status->fetchColumn() === 'charged') {
                    $charges->cancel($learner, $yearId, $chargeId, $entry['clearance_type'], 'Checklist item changed', $userId);
                }
                $chargeId = null;
            }
            if ($chargeable && !$sameCharge) {
                $chargeId = $charges->add($learner, $yearId, $entry['clearance_type'], [
                    'checklist_entry_id' => $entryId,
                    'kind' => $outcome,
                    'item' => $entry['label'],
                    'description' => $note,
                    'amount' => $cost,
                ], $userId);
            }
            $this->db->prepare(
                "UPDATE clearance_checklist_entries SET outcome = ?, cost = ?, charge_id = ?, note = ?, checked_by = ?, checked_at = ? WHERE id = ?"
            )->execute([
                $outcome, $chargeable ? round((float) $cost, 2) : null, $chargeId, $note,
                $outcome === 'pending' ? null : $userId, $outcome === 'pending' ? null : date('Y-m-d H:i:s'), $entryId,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return (string) $entry['clearance_type'];
    }

    /** A department adds an item for this learner only. */
    public function addItem(array $learner, int $yearId, string $line, string $label, string $direction): void
    {
        $label = trim($label);
        if ($label === '') throw new InvalidArgumentException('Name the item to check.', 422);
        if (!isset(self::OUTCOMES[$direction])) throw new InvalidArgumentException('Say whether the learner returns it or receives it.', 422);
        if ($learner['document'] !== null) {
            throw new InvalidArgumentException('The ' . strtolower($learner['document_label']) . ' has been issued; the checklist is final.', 422);
        }
        $this->db->prepare(
            "INSERT IGNORE INTO clearance_checklist_entries (student_id, academic_year_id, clearance_type, label, direction, sort_order)
             VALUES (?, ?, ?, ?, ?, 1000)"
        )->execute([(int) $learner['student_id'], $yearId, $line, mb_substr($label, 0, 200), $direction]);
    }

    /** Open discipline cases of the learner (all their years at the school). */
    public function openDisciplineCases(int $studentId): int
    {
        try {
            $e = $this->db->prepare("SELECT id FROM " . ReadReplicaService::qualifiedRef('student_academic_enrollments') . " WHERE student_id = ?");
            $e->execute([$studentId]);
            $ids = array_map('intval', $e->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) return 0;
            $d = $this->db->prepare(
                "SELECT status FROM discipline_incidents WHERE student_academic_enrollment_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")"
            );
            $d->execute($ids);
            return count(array_filter($d->fetchAll(PDO::FETCH_COLUMN), static fn ($s) => !in_array($s, ['resolved', 'closed', 'dismissed'], true)));
        } catch (\Throwable $unavailable) {
            return 0;
        }
    }
}

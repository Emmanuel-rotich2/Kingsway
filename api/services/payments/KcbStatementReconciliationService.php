<?php

namespace App\API\Services\payments;

use PDO;
use RuntimeException;

/**
 * Reconciles KCB's own statement for the school's KCB accounts (fees and
 * transport) against the school's records.
 *
 * A statement line is "recorded" when its bank reference is already a
 * payment's provider transaction, a payout, a recorded bank movement, or an
 * unmatched-payment case. A credit no notification delivered is held in the
 * unmatched-payments queue under provider kcb_buni with the bank reference as
 * its transaction id: allocating it later produces the same receipt a late
 * IPN would, so the money cannot be receipted twice. A debit the school has
 * not recorded stays open until it is recorded as a withdrawal or charge.
 */
class KcbStatementReconciliationService
{
    public const PROVIDER = 'kcb_buni';
    public const HELD_REASON = 'On the KCB statement, but no payment notification reached the school';

    private PDO $db;
    private ?KcbFundsTransferService $kcb;

    public function __construct(PDO $db, ?KcbFundsTransferService $kcb = null)
    {
        $this->db = $db;
        $this->kcb = $kcb;
    }

    /** @return list<array<string,mixed>> Active KCB bank accounts. */
    public function kcbAccounts(): array
    {
        $kind = $this->db->query("SELECT id FROM financial_account_kinds WHERE code = 'bank' LIMIT 1");
        $kindId = (int) $kind->fetchColumn();
        if ($kindId <= 0) {
            return [];
        }
        $stmt = $this->db->prepare(
            "SELECT id, account_name, account_identifier, bank_name, currency
               FROM school_financial_accounts
              WHERE account_kind_id = ? AND status = 'active' AND bank_name LIKE '%KCB%'
              ORDER BY id"
        );
        $stmt->execute([$kindId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed>|null */
    public function account(int $accountId): ?array
    {
        foreach ($this->kcbAccounts() as $account) {
            if ((int) $account['id'] === $accountId) {
                return $account;
            }
        }
        return null;
    }

    /**
     * KCB's statement for the period with each line marked against the
     * school's records. Reads only.
     *
     * @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    public function classify(array $account, string $from, string $to): array
    {
        $result = [
            'source' => 'unavailable',
            'message' => '',
            'lines' => [],
            'credits' => 0.0,
            'debits' => 0.0,
            'not_in_school_records' => 0,
            'closing_bank_balance' => null,
        ];
        try {
            $statement = $this->client()->getAccountStatement([
                'account_number' => (string) $account['account_identifier'],
                'currency' => (string) ($account['currency'] ?: 'KES'),
                'from' => $from,
                'to' => $to,
            ]);
        } catch (\Throwable $e) {
            $result['source'] = 'kcb_failed';
            $result['message'] = $e->getMessage();
            return $result;
        }
        if (($statement['status'] ?? '') !== 'success') {
            $result['source'] = 'kcb_failed';
            $result['message'] = (string) ($statement['message'] ?: 'KCB did not return a statement.');
            return $result;
        }

        $lines = $statement['lines'];
        $recorded = $this->recordedAs(array_column($lines, 'reference'));
        foreach ($lines as $line) {
            $key = strtoupper(trim((string) $line['reference']));
            $line['recorded_as'] = $key !== '' ? ($recorded[$key] ?? null) : null;
            $line['in_school_records'] = $line['recorded_as'] !== null;
            if ($line['direction'] === 'credit') {
                $result['credits'] += $line['amount'];
            } else {
                $result['debits'] += $line['amount'];
            }
            if (!$line['in_school_records']) {
                $result['not_in_school_records']++;
            }
            if ($line['balance'] !== null) {
                $result['closing_bank_balance'] = $line['balance'];
            }
            $result['lines'][] = $line;
        }
        $result['credits'] = round($result['credits'], 2);
        $result['debits'] = round($result['debits'], 2);
        $result['source'] = 'kcb_live';
        $result['message'] = (string) ($statement['message'] ?? '');
        return $result;
    }

    /**
     * Hold a statement credit the school has no record of in the
     * unmatched-payments queue, where finance assigns it to a learner.
     *
     * @param array<string,mixed> $account
     * @param array<string,mixed> $line
     * @return array<string,mixed>
     */
    public function holdCredit(array $account, array $line): array
    {
        $reference = strtoupper(trim((string) ($line['reference'] ?? '')));
        $amount = (float) ($line['amount'] ?? 0);
        if (($line['direction'] ?? '') !== 'credit' || $reference === '' || $amount <= 0) {
            throw new RuntimeException('Only a KCB credit with a bank reference can be sent to unmatched payments.');
        }
        if (isset($this->recordedAs([$reference])[$reference])) {
            return ['status' => 'already_recorded', 'reference' => $reference];
        }
        $narration = substr(trim((string) ($line['narration'] ?? '')), 0, 150);
        return (new PaymentRoutingService($this->db))->holdUnmatched(
            self::PROVIDER,
            [
                'source' => 'kcb_statement',
                'transactionReference' => $reference,
                'accountNumber' => (string) $account['account_identifier'],
                'transactionDate' => (string) ($line['date'] ?? ''),
                'narration' => $narration,
                'amount' => $amount,
            ],
            $reference,
            $amount,
            (string) $account['account_identifier'],
            $narration !== '' ? $narration : $reference,
            self::HELD_REASON
        );
    }

    /**
     * Ticker job: pull the recent KCB statement of every KCB account, hold
     * unrecorded credits for allocation, and keep the statement lines in
     * financial_statement_lines with their matching status.
     *
     * @return array<string,mixed>
     */
    public function sync(int $days = 3): array
    {
        $days = max(1, min(31, $days));
        $from = date('Y-m-d', strtotime('-' . $days . ' days'));
        $to = date('Y-m-d');
        $closed = $this->closeSettledHolds();
        $accounts = [];
        foreach ($this->kcbAccounts() as $account) {
            $accounts[] = $this->syncAccount($account, $from, $to);
        }
        return ['from' => $from, 'to' => $to, 'holds_closed' => $closed, 'accounts' => $accounts];
    }

    /**
     * @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    private function syncAccount(array $account, string $from, string $to): array
    {
        $summary = [
            'financial_account_id' => (int) $account['id'],
            'status' => 'ok',
            'lines' => 0,
            'stored' => 0,
            'held_for_allocation' => 0,
            'debits_to_record' => 0,
            'message' => '',
        ];
        $statement = $this->classify($account, $from, $to);
        if ($statement['source'] !== 'kcb_live') {
            $summary['status'] = 'kcb_unavailable';
            $summary['message'] = $statement['message'];
            return $summary;
        }

        $toStore = [];
        foreach ($statement['lines'] as $line) {
            $summary['lines']++;
            if ($line['reference'] === '') {
                continue;
            }
            if (!$line['in_school_records'] && $line['direction'] === 'credit') {
                try {
                    $this->holdCredit($account, $line);
                    $line['recorded_as'] = 'unmatched_queue';
                    $line['in_school_records'] = true;
                    $summary['held_for_allocation']++;
                } catch (\Throwable $e) {
                    $summary['message'] = $e->getMessage();
                }
            } elseif (!$line['in_school_records']) {
                $summary['debits_to_record']++;
            }
            $toStore[] = $line;
        }
        $summary['stored'] = $this->storeLines((int) $account['id'], $toStore);
        return $summary;
    }

    /**
     * Keep statement lines once per account and bank reference, and mark a
     * stored open line matched once the school has recorded it.
     *
     * @param list<array<string,mixed>> $lines
     */
    private function storeLines(int $accountId, array $lines): int
    {
        if ($lines === []) {
            return 0;
        }
        $existing = [];
        $refs = array_values(array_unique(array_map(static fn ($l) => strtoupper((string) $l['reference']), $lines)));
        $imports = $this->db->prepare(
            'SELECT id FROM financial_statement_imports WHERE provider_code = ? AND financial_account_id = ?'
        );
        $imports->execute([self::PROVIDER, $accountId]);
        $importIds = array_map('intval', $imports->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($importIds !== []) {
            $sql = 'SELECT id, provider_transaction_id, matching_status FROM financial_statement_lines
                     WHERE import_id IN (' . implode(',', array_fill(0, count($importIds), '?')) . ')
                       AND provider_transaction_id IN (' . implode(',', array_fill(0, count($refs), '?')) . ')';
            $stmt = $this->db->prepare($sql);
            $stmt->execute(array_merge($importIds, $refs));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $existing[strtoupper((string) $row['provider_transaction_id'])] = $row;
            }
        }

        $new = [];
        $settle = $this->db->prepare(
            "UPDATE financial_statement_lines SET matching_status = 'matched', matched_reference = ?, resolved_at = NOW(),
                    resolution_reason = 'Recorded in the school books'
              WHERE id = ? AND matching_status = 'unmatched'"
        );
        foreach ($lines as $line) {
            $ref = strtoupper((string) $line['reference']);
            if (isset($existing[$ref])) {
                if ($line['in_school_records'] && $existing[$ref]['matching_status'] === 'unmatched') {
                    $settle->execute([(string) $line['recorded_as'], (int) $existing[$ref]['id']]);
                }
                continue;
            }
            $new[$ref] = $line;
        }
        if ($new === []) {
            return 0;
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO financial_statement_imports (import_reference, provider_code, financial_account_id, imported_by, row_count)
                 VALUES (?, ?, ?, 0, ?)'
            )->execute([bin2hex(random_bytes(16)), self::PROVIDER, $accountId, count($new)]);
            $importId = (int) $this->db->lastInsertId();
            $insert = $this->db->prepare(
                'INSERT INTO financial_statement_lines
                    (import_id, provider_transaction_id, transaction_date, value_date, amount, currency, raw_reference,
                     normalized_reference, raw_payload, matching_status, matched_reference)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($new as $ref => $line) {
                $date = $this->lineDate((string) $line['date']);
                $signed = $line['direction'] === 'credit' ? $line['amount'] : -1 * $line['amount'];
                $insert->execute([
                    $importId,
                    $ref,
                    $date !== null ? $date . ' 00:00:00' : null,
                    $date,
                    $signed,
                    'KES',
                    $ref,
                    $ref,
                    (string) json_encode($line),
                    $line['in_school_records'] ? 'matched' : 'unmatched',
                    $line['recorded_as'],
                ]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return count($new);
    }

    /**
     * A credit held from the statement whose notification later arrived is
     * already receipted under the same transaction; close the hold so the
     * money is not shown, or allocated, twice.
     */
    private function closeSettledHolds(): int
    {
        $open = $this->db->prepare(
            "SELECT id, provider_transaction_id FROM payment_unmatched_cases WHERE status = 'unmatched' AND reason = ? LIMIT 500"
        );
        $open->execute([self::HELD_REASON]);
        $cases = $open->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($cases === []) {
            return 0;
        }
        $refs = array_values(array_filter(array_column($cases, 'provider_transaction_id')));
        if ($refs === []) {
            return 0;
        }
        $paid = $this->db->prepare(
            'SELECT provider_transaction_id, student_id FROM payments
              WHERE provider_transaction_id IN (' . implode(',', array_fill(0, count($refs), '?')) . ")
                AND status = 'confirmed'"
        );
        $paid->execute($refs);
        $byRef = [];
        foreach ($paid->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $byRef[(string) $row['provider_transaction_id']] = (int) $row['student_id'];
        }
        $close = $this->db->prepare(
            "UPDATE payment_unmatched_cases SET status = 'resolved', matching_status = 'matched', resolved_student_id = ?, resolved_at = NOW()
              WHERE id = ? AND status = 'unmatched'"
        );
        $closed = 0;
        foreach ($cases as $case) {
            $ref = (string) $case['provider_transaction_id'];
            if (isset($byRef[$ref])) {
                $close->execute([$byRef[$ref] ?: null, (int) $case['id']]);
                $closed += $close->rowCount();
            }
        }
        return $closed;
    }

    /**
     * Where each bank reference already sits in the school's records.
     *
     * @param list<string> $references
     * @return array<string,string> REFERENCE => payment|payout|bank_movement|unmatched_queue
     */
    public function recordedAs(array $references): array
    {
        $refs = array_values(array_unique(array_filter(array_map(
            static fn ($r) => strtoupper(trim((string) $r)),
            $references
        ))));
        if ($refs === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($refs), '?'));
        $found = [];
        $lookups = [
            ['payment', "SELECT provider_transaction_id FROM payments WHERE provider_transaction_id IN ($in)"],
            ['payout', "SELECT transaction_id FROM disbursement_transactions WHERE transaction_id IN ($in)"],
            ['payout', "SELECT transaction_ref FROM disbursement_transactions WHERE transaction_ref IN ($in)"],
            ['bank_movement', "SELECT transaction_ref FROM bank_transactions WHERE transaction_ref IN ($in)"],
            ['unmatched_queue', "SELECT provider_transaction_id FROM payment_unmatched_cases WHERE provider_transaction_id IN ($in)"],
        ];
        foreach ($lookups as [$kind, $sql]) {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($refs);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $ref) {
                $key = strtoupper((string) $ref);
                $found[$key] ??= $kind;
            }
        }
        return $found;
    }

    private function lineDate(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $value, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        $ts = strtotime($value);
        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    private function client(): KcbFundsTransferService
    {
        return $this->kcb ??= new KcbFundsTransferService();
    }
}

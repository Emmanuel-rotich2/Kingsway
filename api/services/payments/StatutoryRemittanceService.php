<?php

namespace App\API\Services\payments;

use App\Database\Database;
use PDO;
use RuntimeException;

/** Submits an approved statutory remittance and tracks its final callback. */
class StatutoryRemittanceService
{
    private $db;
    private $kcb;
    private $financialAccounts;

    public function __construct(?PDO $db = null, ?KcbFundsTransferService $kcb = null)
    {
        $this->db = $db ?: Database::getInstance()->getConnection();
        $this->kcb = $kcb ?: new KcbFundsTransferService();
        $this->financialAccounts = new FinancialAccountService($this->db);
    }

    /**
     * Director approval before the accountant may send the remittance.
     */
    public function approve(int $remittanceId, int $directorUserId): array
    {
        if ($directorUserId <= 0) throw new RuntimeException('Director user id is required.');
        $stmt = $this->db->prepare("SELECT id, status, approved_by FROM statutory_remittances WHERE id = ? LIMIT 1");
        $stmt->execute([$remittanceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Statutory remittance not found.');
        if (!in_array((string) $row['status'], ['pending', 'filed', 'partial', 'overdue'], true)) {
            throw new RuntimeException('Only an open remittance can be approved for payment.');
        }
        if (!empty($row['approved_by'])) {
            return ['id' => $remittanceId, 'status' => 'already_approved', 'approved_by' => (int) $row['approved_by']];
        }
        $this->db->prepare("UPDATE statutory_remittances SET approved_by = ?, approved_at = NOW() WHERE id = ?")
            ->execute([$directorUserId, $remittanceId]);
        \App\API\Includes\FileLogger::write('payments', [
            'type' => 'statutory_approval',
            'remittance_id' => $remittanceId,
            'approved_by' => $directorUserId,
            'status' => 'approved',
        ]);
        return ['id' => $remittanceId, 'status' => 'approved', 'approved_by' => $directorUserId];
    }

    public function initiate(int $remittanceId, int $userId, array $data): array
    {
        $stmt = $this->db->prepare("SELECT * FROM statutory_remittances WHERE id = ? LIMIT 1");
        $stmt->execute([$remittanceId]);
        $remittance = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$remittance) throw new RuntimeException('Statutory remittance not found.');
        if (empty($remittance['approved_by']) || empty($remittance['approved_at'])) {
            throw new RuntimeException('The Director must approve this remittance before payment can be sent.');
        }
        if ((int) $remittance['approved_by'] === $userId) {
            throw new RuntimeException('The Director who approved this remittance cannot also send the payment. Ask an accountant to send it.');
        }

        $accountStmt = $this->db->prepare("SELECT * FROM statutory_agency_accounts WHERE id = ? AND agency = ? AND active = 1 LIMIT 1");
        $accountStmt->execute([(int) ($data['agency_account_id'] ?? 0), $remittance['agency']]);
        $account = $accountStmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) throw new RuntimeException('A matching active agency payment account is required.');
        $source = $this->financialAccounts->requireFor((int) ($data['source_financial_account_id'] ?? 0), 'statutory', 'buni_transfer', true, $userId);

        $amount = (float) ($data['amount'] ?? ((float) $remittance['total_deducted'] - (float) $remittance['amount_remitted']));
        if ($amount <= 0) throw new RuntimeException('No outstanding statutory amount remains.');
        $reference = strtoupper(substr((string) ($data['payment_reference'] ?? ('TAX' . $remittance['agency'] . date('ym') . bin2hex(random_bytes(2)))), 0, 12));
        $idempotency = 'STAT-' . $remittanceId . '-' . sha1($reference);

        $providerId = $this->db->prepare("SELECT id FROM payment_providers WHERE code = 'kcb_buni' AND environment = ? LIMIT 1");
        $providerId->execute([defined('KCB_ENVIRONMENT') ? KCB_ENVIRONMENT : 'sandbox']);
        $provider = $providerId->fetchColumn() ?: null;
        $attempt = $this->db->prepare("INSERT INTO statutory_remittance_attempts (remittance_id, agency_account_id, source_financial_account_id, provider_id, idempotency_key, amount, channel, status, created_by) VALUES (?, ?, ?, ?, ?, ?, 'kcb_bank', 'created', ?)");
        $attempt->execute([$remittanceId, $account['id'], (int) $source['id'], $provider, $idempotency, $amount, $userId]);
        $attemptId = (int) $this->db->lastInsertId();

        $disbursement = $this->db->prepare(
            "INSERT INTO disbursement_transactions
                (disbursement_type, payment_purpose, statutory_remittance_attempt_id, source_financial_account_id,
                 idempotency_reference, recipient_name, amount, account_number, bank_code, bank_name,
                 channel, status, submitted_by, approved_by)
             VALUES ('other', 'statutory', ?, ?, ?, ?, ?, ?, ?, ?, 'kcb_bank', 'pending', ?, ?)"
        );
        $disbursement->execute([
            $attemptId, (int) $source['id'], $idempotency, $account['account_name'], $amount,
            $account['account_number'], $account['bank_code'], $account['bank_name'], $userId, $userId,
        ]);
        $disbursementId = (int) $this->db->lastInsertId();

        $result = $this->kcb->transferFunds([
            'account_number' => $account['account_number'],
            'bank_name' => $account['bank_name'],
            'bank_code' => $account['bank_code'],
            'amount' => $amount,
            'narration' => substr($remittance['agency'] . ' statutory remittance ' . $reference, 0, 35),
            'beneficiary_name' => $account['account_name'],
            'transaction_reference' => $reference,
            'debit_account_number' => $source['account_identifier'],
            'source_financial_account_id' => (int) $source['id'],
            'idempotency_reference' => $idempotency,
        ]);
        $outcome = (new KcbTransferReconciliationService($this->db, $this->kcb))
            ->recordSubmission($disbursementId, $result, $reference, $userId);
        $this->db->prepare("UPDATE statutory_remittance_attempts SET status = ?, provider_reference = ?, request_payload = ?, response_payload = ? WHERE id = ?")
            ->execute([
                $outcome === 'failed' ? 'failed' : 'pending',
                $result['transaction_ref'] ?? $reference,
                json_encode($data),
                json_encode($result),
                $attemptId,
            ]);

        return [
            'status' => $outcome === 'failed' ? 'failed' : 'pending',
            'attempt_id' => $attemptId,
            'disbursement_id' => $disbursementId,
            'transaction_ref' => $result['transaction_ref'] ?? $reference,
            'submission' => $outcome,
        ];
    }
}

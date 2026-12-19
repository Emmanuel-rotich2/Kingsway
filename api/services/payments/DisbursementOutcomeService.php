<?php

namespace App\API\Services\payments;

use PDO;

/**
 * Applies a provider's final payout outcome to the business record it pays:
 * payroll leg or legacy payslip, supplier expense, parent refund, or
 * statutory remittance. Shared by the KCB Funds Transfer notification and the
 * Daraja B2C result so every payout type closes the same way on both rails.
 *
 * Runs inside the caller's transaction; the disbursement row itself is
 * updated by the caller.
 */
class DisbursementOutcomeService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<string,mixed> $disbursement disbursement_transactions row
     * @return bool whether the linked payslip is now fully paid
     */
    public function settle(array $disbursement, bool $succeeded, string $reference, string $message = ''): bool
    {
        $id = (int) $disbursement['id'];
        $fullyPaid = false;

        if (!empty($disbursement['payroll_payout_leg_id'])) {
            $outcome = (new PayrollPayoutService($this->db))->applyDisbursementOutcome($id);
            $fullyPaid = $succeeded && (bool) ($outcome['fully_paid'] ?? false);
        } elseif (!empty($disbursement['payslip_id'])) {
            if ($succeeded) {
                $this->db->prepare("UPDATE payslips SET payslip_status='paid', payment_status='paid', payment_reference=?, paid_at=NOW(), notes=CONCAT(COALESCE(notes,''), '\nPayout confirmed: ', ?) WHERE id=?")
                    ->execute([$reference, $message, $disbursement['payslip_id']]);
                $this->db->prepare("UPDATE payroll_runs pr JOIN payslips ps ON ps.payroll_month=pr.month AND ps.payroll_year=pr.year SET pr.status=CASE WHEN NOT EXISTS (SELECT 1 FROM payslips x WHERE x.payroll_month=pr.month AND x.payroll_year=pr.year AND x.payment_status <> 'paid') THEN 'paid' ELSE 'processing' END, pr.workflow=CASE WHEN NOT EXISTS (SELECT 1 FROM payslips x WHERE x.payroll_month=pr.month AND x.payroll_year=pr.year AND x.payment_status <> 'paid') THEN 'completed' ELSE 'processing' END WHERE ps.id=?")
                    ->execute([$disbursement['payslip_id']]);
            } else {
                $this->db->prepare("UPDATE payslips SET payment_status='failed', notes=CONCAT(COALESCE(notes,''), '\nPayout failed: ', ?) WHERE id=?")
                    ->execute([$message, $disbursement['payslip_id']]);
            }
        }

        if (!empty($disbursement['expense_id'])) {
            if ($succeeded) {
                $this->db->prepare("UPDATE supplier_payment_requests SET status='paid', payment_reference=? WHERE disbursement_id=?")
                    ->execute([$reference, $id]);
                // A partly paid expense stays payment_pending until its
                // supplier requests cover the full amount.
                $this->db->prepare(
                    "UPDATE expenses e
                     SET e.status = IF((SELECT COALESCE(SUM(r.amount),0) FROM supplier_payment_requests r WHERE r.expense_id = e.id AND r.status = 'paid') >= e.amount - 0.01, 'paid', e.status),
                         e.paid_at = IF((SELECT COALESCE(SUM(r.amount),0) FROM supplier_payment_requests r WHERE r.expense_id = e.id AND r.status = 'paid') >= e.amount - 0.01, NOW(), e.paid_at),
                         e.reference_number = ?
                     WHERE e.id = ?"
                )->execute([$reference, $disbursement['expense_id']]);
            } else {
                $this->db->prepare("UPDATE supplier_payment_requests SET status='failed' WHERE disbursement_id=?")
                    ->execute([$id]);
                $this->db->prepare(
                    "UPDATE expenses e SET e.status='approved'
                     WHERE e.id=? AND e.status='payment_pending'
                       AND NOT EXISTS (SELECT 1 FROM supplier_payment_requests r WHERE r.expense_id=e.id AND r.status='payment_pending')"
                )->execute([$disbursement['expense_id']]);
            }
        }

        if (!empty($disbursement['refund_request_id'])) {
            $refundId = (int) $disbursement['refund_request_id'];
            if ($succeeded) {
                $this->db->prepare("UPDATE parent_refund_requests SET status='paid', provider_reference=?, completed_at=NOW(), updated_at=NOW() WHERE id=?")
                    ->execute([$reference, $refundId]);
            } else {
                // The credit stays reserved: the refund is retried from the
                // reconciliation queue or cancelled, which releases it.
                $this->db->prepare("UPDATE parent_refund_requests SET status='failed', provider_reference=?, updated_at=NOW() WHERE id=?")
                    ->execute([$reference, $refundId]);
            }
        }

        if (!empty($disbursement['statutory_remittance_attempt_id'])) {
            $attemptId = (int) $disbursement['statutory_remittance_attempt_id'];
            if ($succeeded) {
                $this->db->prepare("UPDATE statutory_remittance_attempts SET status='paid', provider_reference=?, completed_at=NOW() WHERE id=?")
                    ->execute([$reference, $attemptId]);
                $this->db->prepare(
                    "UPDATE statutory_remittances r
                     JOIN statutory_remittance_attempts a ON a.remittance_id = r.id
                     SET r.amount_remitted = r.amount_remitted + a.amount,
                         r.status = CASE WHEN r.amount_remitted + a.amount >= r.total_deducted THEN 'paid' ELSE 'partial' END,
                         r.remittance_date = CURDATE()
                     WHERE a.id = ?"
                )->execute([$attemptId]);
            } else {
                $this->db->prepare("UPDATE statutory_remittance_attempts SET status='failed', provider_reference=? WHERE id=?")
                    ->execute([$reference, $attemptId]);
            }
        }

        return $fullyPaid;
    }
}

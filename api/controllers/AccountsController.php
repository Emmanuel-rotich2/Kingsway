<?php

namespace App\API\Controllers;

use App\API\Modules\finance\FinanceAPI;

class AccountsController extends BaseController
{
    protected $api;

    public function __construct($request = null)
    {
        parent::__construct($request);
        $this->api = $this->contract('App\API\Modules\finance\FinanceAPI');
    }

    private function canView()
    {
        return $this->userHasAny(
            ['finance.view'],
            [3, 4, 10],
            ['accountant', 'finance', 'admin', 'director', 'school administrator']
        );
    }

    private function canManage()
    {
        return $this->userHasAny(
            ['finance.manage'],
            [10],
            ['accountant', 'finance', 'admin', 'director']
        );
    }

    private function canAccessBankAccountsPage()
    {
        return $this->userHasAny(
            [],
            [3, 4],
            ['director', 'school administrator']
        );
    }

    private function canRecordBankMovement()
    {
        return $this->canAccessBankAccountsPage();
    }

    // GET /api/accounts/bank-accounts
    public function getBankAccounts($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canView()) {
            return $this->forbidden('Insufficient permissions');
        }

        // Bank accounts are financial accounts. The old bank_accounts table is
        // no longer a source of truth; expose only normalized bank accounts.
        $result = $this->api->listBankAccounts();
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to load bank accounts');
        }

        $accounts = $result['data']['bank_accounts'] ?? [];
        return $this->success(['bank_accounts' => $accounts]);
    }

    // GET /api/accounts/{id}/bank-accounts/statement
    public function getBankAccountsStatement($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canAccessBankAccountsPage()) {
            return $this->forbidden('Insufficient permissions');
        }
        if (!$id) {
            return $this->badRequest('Bank account ID required');
        }

        $result = $this->api->bankAccountStatement((int) $id, $data);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to load bank account statement');
        }

        return $this->success($result['data'] ?? []);
    }

    // POST /api/accounts/{id}/bank-accounts/transaction-query
    public function postBankAccountsTransactionQuery($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canAccessBankAccountsPage()) {
            return $this->forbidden('Insufficient permissions');
        }
        if (!$id) {
            return $this->badRequest('Bank account ID required');
        }

        $reference = is_array($data) ? (string) ($data['reference'] ?? '') : '';
        $result = $this->api->queryBankTransaction((int) $id, $reference);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'KCB transaction query failed');
        }

        return $this->success($result['data'] ?? []);
    }

    // POST /api/accounts/{id}/bank-accounts/hold-credit
    public function postBankAccountsHoldCredit($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canRecordBankMovement()) {
            return $this->forbidden('Insufficient permissions');
        }
        if (!$id) {
            return $this->badRequest('Bank account ID required');
        }

        $data = is_array($data) ? $data : [];
        $result = $this->api->holdKcbStatementCredit((int) $id, (string) ($data['reference'] ?? ''), (string) ($data['date'] ?? ''));
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Could not send the credit to unmatched payments');
        }

        return $this->success($result['data'] ?? [], $result['message'] ?? 'Sent to unmatched payments');
    }

    // GET /api/accounts/{id}/bank-accounts/reconciliations
    public function getBankAccountsReconciliations($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canAccessBankAccountsPage()) {
            return $this->forbidden('Insufficient permissions');
        }
        if (!$id) {
            return $this->badRequest('Bank account ID required');
        }

        $result = $this->api->listReconciliationSignoffs((int) $id);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to load reconciliation sign-offs');
        }

        return $this->success($result['data'] ?? ['signoffs' => []]);
    }

    // POST /api/accounts/{id}/bank-accounts/reconciliations
    public function postBankAccountsReconciliations($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canAccessBankAccountsPage()) {
            return $this->forbidden('Insufficient permissions');
        }
        if (!$id) {
            return $this->badRequest('Bank account ID required');
        }

        $result = $this->api->signOffReconciliation((int) $id, is_array($data) ? $data : [], (int) $this->getUserId());
        if (($result['code'] ?? 200) >= 400) {
            return $this->unprocessable($result['message'] ?? 'Reconciliation could not be signed off', $result['data'] ?? null);
        }

        return $this->success($result['data'] ?? [], $result['message'] ?? 'Reconciliation signed off');
    }

    // POST /api/accounts/{id}/bank-accounts/withdrawal
    public function postBankAccountsWithdrawal($id = null, $data = [], $segments = [])
    {
        $data = is_array($data) ? $data : [];
        $data['movement_type'] = $data['movement_type'] ?? 'withdrawal';
        return $this->postBankAccountsMovement($id, $data, $segments);
    }

    // POST /api/accounts/{id}/bank-accounts/movement
    public function postBankAccountsMovement($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canRecordBankMovement()) {
            return $this->forbidden('Insufficient permissions');
        }
        if (!$id) {
            return $this->badRequest('Bank account ID required');
        }

        $result = $this->api->recordBankAccountMovement((int) $id, is_array($data) ? $data : [], (int) $this->getUserId());
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to record bank movement');
        }

        return $this->success($result['data'] ?? ['id' => null], $result['message'] ?? 'Bank movement recorded');
    }

    // POST /api/accounts/bank-accounts - create/update
    public function postBankAccounts($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        if (empty($data['account_name']) || empty($data['account_number'])) {
            return $this->badRequest('Missing required fields');
        }
        $purpose = $data['purpose'] ?? 'operations';
        $ledgerByPurpose = [
            'fees' => '110001', 'transport' => '110002', 'uniforms' => '110003',
            'operations' => '110090', 'payroll' => '110090', 'suppliers' => '110090',
        ];
        $payload = [
            'account_name' => $data['account_name'],
            'account_kind' => 'bank',
            'account_identifier' => $data['account_number'],
            'bank_name' => $data['bank_name'] ?? null,
            'currency' => 'KES',
            'purposes' => [$purpose],
            'channels' => ['bank_transfer'],
            'ledger_code' => $data['ledger_code'] ?? ($ledgerByPurpose[$purpose] ?? '110090'),
        ];
        $result = $this->api->createFinancialAccount($payload, (int) $this->getUserId());
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to create bank account');
        }

        return $this->success($result['data'] ?? ['id' => null], $result['message'] ?? 'Bank account created');
    }

    // PUT /api/accounts/bank-accounts/{id} - update normalized account
    public function putBankAccounts($id = null, $data = [], $segments = [])
    {
        if (!$this->user || !$this->canManage()) return $this->forbidden('Insufficient permissions');
        if (!$id) return $this->badRequest('Bank account ID required');
        $purpose = $data['purpose'] ?? 'operations';
        $ledgerByPurpose = ['fees'=>'110001','transport'=>'110002','uniforms'=>'110003','operations'=>'110090','payroll'=>'110090','suppliers'=>'110090'];
        $payload = [
            'account_name' => $data['account_name'] ?? '',
            'account_identifier' => $data['account_number'] ?? '',
            'bank_name' => $data['bank_name'] ?? null,
            'purposes' => [$purpose], 'channels' => ['bank_transfer'],
            'ledger_code' => $data['ledger_code'] ?? ($ledgerByPurpose[$purpose] ?? '110090'),
        ];
        $result = $this->api->updateFinancialAccount((int) $id, $payload, (int) $this->getUserId());
        if (($result['code'] ?? 200) >= 400) return $this->error($result['message'] ?? 'Failed to update bank account');
        return $this->success($result['data'] ?? ['id' => $id], $result['message'] ?? 'Bank account updated');
    }

    // DELETE /api/accounts/bank-accounts/{id} - close, never physically delete
    public function deleteBankAccounts($id = null, $data = [], $segments = [])
    {
        if (!$this->user || !$this->canManage()) return $this->forbidden('Insufficient permissions');
        if (!$id) return $this->badRequest('Bank account ID required');
        $result = $this->api->verifyFinancialAccount((int) $id, (int) $this->getUserId(), 'closed');
        if (($result['code'] ?? 200) >= 400) return $this->error($result['message'] ?? 'Failed to close bank account');
        return $this->success($result['data'] ?? ['id' => $id], 'Bank account closed');
    }

    // GET /api/accounts/bank-transactions
    public function getBankTransactions($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canView()) {
            return $this->forbidden('Insufficient permissions');
        }

        $bankId = $_GET['bank_id'] ?? $data['bank_id'] ?? null;
        $result = $this->api->listBankTransactions($bankId);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to load bank transactions');
        }

        return $this->success($result['data'] ?? ['transactions' => []]);
    }

    // POST /api/accounts/bank-transactions - create manual entry
    public function postBankTransactions($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->createBankTransaction($data);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to record bank transaction');
        }

        return $this->success($result['data'] ?? ['id' => null], $result['message'] ?? 'Bank transaction recorded');
    }

    // PUT /api/accounts/bank-transactions/{id} - update or reconcile
    public function putBankTransactions($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->updateBankTransaction($id, $data);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to update bank transaction');
        }

        return $this->success($result['data'] ?? ['id' => $id], $result['message'] ?? 'Bank transaction updated');
    }

    // DELETE /api/accounts/bank-transactions/{id} - delete manual entry
    public function deleteBankTransactions($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->deleteBankTransaction($id);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to delete bank transaction');
        }

        return $this->success($result['data'] ?? ['id' => $id], $result['message'] ?? 'Bank transaction deleted');
    }

    // GET /api/accounts/bank-transactions/{id}/journal - get journal for transaction
    public function getBankTransactionJournal($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canView()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->getBankTransactionJournal($id);
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to load journal');
        }

        return $this->success($result['data'] ?? ['journal' => []]);
    }

    // ControllerRouter derives the method name from the plural route segment
    // /bank-transactions/{id}/journal. Preserve that established route while
    // delegating to the canonical singular handler.
    public function getBankTransactionsJournal($id = null, $data = [], $segments = [])
    {
        return $this->getBankTransactionJournal($id, $data, $segments);
    }

    // PATCH /api/accounts/financial-accounts/{id}/activate - activate financial account
    public function patchActivateFinancialAccount($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->activateFinancialAccount($id, $this->getUserId());
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to activate financial account');
        }

        return $this->success($result['data'] ?? ['id' => $id], $result['message'] ?? 'Financial account activated');
    }

    // PATCH /api/accounts/financial-accounts/{id}/deactivate - deactivate financial account
    public function patchDeactivateFinancialAccount($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->deactivateFinancialAccount($id, $this->getUserId());
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to deactivate financial account');
        }

        return $this->success($result['data'] ?? ['id' => $id], $result['message'] ?? 'Financial account deactivated');
    }

    // DELETE /api/accounts/financial-accounts/{id} - delete financial account
    public function deleteFinancialAccount($id = null, $data = [], $segments = [])
    {
        if (!$this->user) {
            return $this->unauthorized('Authentication required');
        }
        if (!$this->canManage()) {
            return $this->forbidden('Insufficient permissions');
        }

        $result = $this->api->deleteFinancialAccount($id, $this->getUserId());
        if (($result['code'] ?? 200) >= 400) {
            return $this->error($result['message'] ?? 'Failed to delete financial account');
        }

        return $this->success($result['data'] ?? ['id' => $id], $result['message'] ?? 'Financial account deleted');
    }
}

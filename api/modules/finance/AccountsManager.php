<?php

namespace App\API\Modules\finance;

use App\API\Includes\BaseAPI;
use PDO;
use Exception;
use function App\API\Includes\formatResponse;
use App\API\Services\payments\KcbFundsTransferService;
use App\API\Services\payments\KcbStatementReconciliationService;
use App\API\Services\payments\ReferenceNormalizer;
use App\API\Services\ReadReplicaService;
use App\API\Services\NotificationService;
use App\API\Services\AccountingPostingService;

/**
 * AccountsManager
 *
 * Bank account and bank transaction business logic.
 */
class AccountsManager extends BaseAPI
{
    public function __construct()
    {
        parent::__construct('finance');
    }

    public function listFinancialAccounts(): array
    {
        $stmt = $this->db->query("SELECT a.*, k.code account_kind, p.code provider_code, c.account_code ledger_code,
            sa.account_name settlement_account_name, sa.account_identifier settlement_account_identifier,
            GROUP_CONCAT(DISTINCT r.collection_product ORDER BY r.collection_product SEPARATOR ',') collection_products,
            GROUP_CONCAT(DISTINCT r.reference_policy ORDER BY r.reference_policy SEPARATOR ',') reference_policies,
            GROUP_CONCAT(DISTINCT fp.code ORDER BY fp.code SEPARATOR ',') purposes
            FROM " . ReadReplicaService::qualifiedRef("school_financial_accounts") . " a
            JOIN financial_account_kinds k ON k.id=a.account_kind_id
            LEFT JOIN payment_providers p ON p.id=a.provider_id
            LEFT JOIN " . ReadReplicaService::qualifiedRef("chart_of_accounts") . " c ON c.id=a.ledger_account_id
            LEFT JOIN " . ReadReplicaService::qualifiedRef("school_financial_accounts") . " sa ON sa.id=a.settlement_financial_account_id
            LEFT JOIN " . ReadReplicaService::qualifiedRef("payment_collection_routes") . " r ON r.financial_account_id=a.id AND r.active=1
            LEFT JOIN school_financial_account_purposes ap ON ap.financial_account_id=a.id
            LEFT JOIN financial_account_purposes fp ON fp.id=ap.purpose_id
            GROUP BY a.id ORDER BY a.account_name");
        return formatResponse(true, ['accounts' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function financialAccountSetupOptions(): array
    {
        return formatResponse(true, [
            'kinds' => $this->db->query('SELECT code,name FROM financial_account_kinds ORDER BY name')->fetchAll(PDO::FETCH_ASSOC),
            'purposes' => $this->db->query('SELECT code,name FROM financial_account_purposes ORDER BY name')->fetchAll(PDO::FETCH_ASSOC),
            'channels' => $this->db->query('SELECT code,name FROM financial_channels ORDER BY name')->fetchAll(PDO::FETCH_ASSOC),
            'providers' => $this->db->query("SELECT code,display_name,environment FROM payment_providers WHERE active=1 ORDER BY display_name")->fetchAll(PDO::FETCH_ASSOC),
            'ledger_accounts' => $this->db->query("SELECT account_code,account_name FROM chart_of_accounts WHERE status='active' AND is_postable=1 ORDER BY account_code")->fetchAll(PDO::FETCH_ASSOC),
            'settlement_accounts' => $this->db->query("SELECT a.id,a.account_name,a.account_identifier,k.code account_kind FROM " . ReadReplicaService::qualifiedRef("school_financial_accounts") . " a JOIN financial_account_kinds k ON k.id=a.account_kind_id WHERE a.status IN ('active','pending_verification') AND k.code IN ('bank','cash','clearing') ORDER BY a.account_name")->fetchAll(PDO::FETCH_ASSOC),
            'roles' => $this->db->query("SELECT id,name FROM roles WHERE id NOT IN (2) ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    public function updateFinancialAccount(int $id, array $data, int $userId): array
    {
        $name=trim((string)($data['account_name']??'')); $identifier=trim((string)($data['account_identifier']??''));
        $purposes=[]; $hasChannels=array_key_exists('channels',$data); $channels=array_values(array_filter((array)($data['channels']??[])));
        if ($id<=0 || $name==='' || $identifier==='') return formatResponse(false,null,'Account name, identifier and transaction purposes are required');
        try {
            $this->db->beginTransaction();
            $old=$this->db->prepare('SELECT * FROM school_financial_accounts WHERE id=? FOR UPDATE'); $old->execute([$id]); $before=$old->fetch(PDO::FETCH_ASSOC);
            if (!$before) throw new Exception('Financial account not found');
            $kindCodeStmt=$this->db->prepare('SELECT code FROM financial_account_kinds WHERE id=?'); $kindCodeStmt->execute([(int)$before['account_kind_id']]);
            $kindCode=(string)$kindCodeStmt->fetchColumn(); $purposes=$this->purposeCodesForAccount($data,$kindCode);
            if (!$purposes) throw new Exception('Select at least one transaction or collection purpose.');
            $ledger=$this->db->prepare("SELECT id FROM chart_of_accounts WHERE account_code=? AND status='active' AND is_postable=1"); $ledger->execute([(string)($data['ledger_code']??$before['ledger_account_id'])]);
            $ledgerId=(int)$ledger->fetchColumn(); if(!$ledgerId) throw new Exception('A valid postable ledger account is required');
            $providerId = $before['provider_id'];
            if (array_key_exists('provider_code', $data)) {
                $providerId = null;
                if ((string)$data['provider_code'] !== '') {
                    $provider = $this->db->prepare('SELECT id FROM payment_providers WHERE code=? AND active=1 ORDER BY id DESC LIMIT 1');
                    $provider->execute([(string)$data['provider_code']]);
                    $providerId = (int)$provider->fetchColumn() ?: null;
                    if (!$providerId) throw new Exception('Unknown payment provider');
                }
            }
            $settlementId=$this->settlementAccountId($data, $id, $kindCode);
            $this->db->prepare('UPDATE school_financial_accounts SET account_name=?,provider_id=?,settlement_financial_account_id=?,account_identifier=?,normalized_account_identifier=?,bank_name=?,currency=?,ledger_account_id=? WHERE id=?')
                ->execute([$name,$providerId,$settlementId,$identifier,(new ReferenceNormalizer())->accountIdentifier($identifier),$data['bank_name']??$before['bank_name'],$data['currency']??$before['currency'],$ledgerId,$id]);
            $this->db->prepare('DELETE FROM school_financial_account_purposes WHERE financial_account_id=?')->execute([$id]);
            $p=$this->db->prepare('SELECT id FROM financial_account_purposes WHERE code=?'); $pi=$this->db->prepare('INSERT INTO school_financial_account_purposes(financial_account_id,purpose_id) VALUES(?,?)');
            foreach($purposes as $code){$pid=$this->purposeId((string)$code,$data);$pi->execute([$id,$pid]);}
            if ($hasChannels) {
                $this->db->prepare('DELETE FROM school_financial_account_channels WHERE financial_account_id=?')->execute([$id]);
                $c=$this->db->prepare('SELECT id FROM financial_channels WHERE code=?'); $ci=$this->db->prepare('INSERT INTO school_financial_account_channels(financial_account_id,channel_id) VALUES(?,?)');
                foreach($channels as $code){$c->execute([$code]);$cid=(int)$c->fetchColumn();if(!$cid)throw new Exception('Unknown financial channel: '.$code);$ci->execute([$id,$cid]);}
                $this->db->prepare('DELETE rc FROM payment_collection_route_channels rc JOIN payment_collection_routes r ON r.id=rc.route_id LEFT JOIN school_financial_account_channels ac ON ac.financial_account_id=r.financial_account_id AND ac.channel_id=rc.channel_id WHERE r.financial_account_id=? AND ac.channel_id IS NULL')->execute([$id]);
            }
            // Collection points have their own CRUD workflow. Editing a real
            // bank/cash account must never remove or rewrite its routes.
            if (!empty($data['sync_collection_routes'])) {
                $data['collection_purposes'] = array_key_exists('collection_purposes', $data)
                    ? array_values(array_intersect(['fees','transport','uniforms'], (array)$data['collection_purposes']))
                    : array_values(array_intersect(['fees','transport','uniforms'], $purposes));
                $this->syncCollectionRoutes($id, $providerId, $identifier, $data['collection_purposes'], $settlementId, $data);
            }
            $this->syncFeeStructureDisplay($id, $data, $userId);
            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,before_state,after_state) VALUES(?,?,?,?,?,?)')->execute([$userId,'updated','school_financial_account',$id,json_encode($before),json_encode($data)]);
            $this->db->commit(); return formatResponse(true,['id'=>$id],'Financial account updated; verification status unchanged.');
        } catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return $this->handleException($e);}
    }

    public function financialAccountPermissions(int $id): array
    {
        $s=$this->db->prepare('SELECT p.id AS role_id,p.name,COALESCE(ap.can_receive,0) can_receive,COALESCE(ap.can_disburse,0) can_disburse FROM ' . ReadReplicaService::masterRef('roles') . ' p LEFT JOIN school_financial_account_permissions ap ON ap.role_id=p.id AND ap.financial_account_id=? WHERE p.id NOT IN (2) ORDER BY p.name');
        $s->execute([$id]);
        return formatResponse(true,['permissions'=>$s->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function createFinancialAccount(array $data, int $userId): array
    {
        $name=trim((string)($data['account_name']??'')); $kind=trim((string)($data['account_kind']??''));
        $identifier=trim((string)($data['account_identifier']??'')); $purposes=[];
        $channels=array_values(array_filter((array)($data['channels']??[])));
        if ($name===''||$kind===''||$identifier==='') return formatResponse(false,null,'account_name, account_kind and account_identifier are required');
        $normalizer=new ReferenceNormalizer(); $normalized=$normalizer->accountIdentifier($identifier);
        $this->db->beginTransaction();
        try {
            $kindStmt=$this->db->prepare('SELECT id FROM financial_account_kinds WHERE code=?');$kindStmt->execute([$kind]);$kindId=(int)$kindStmt->fetchColumn();
            if(!$kindId)throw new Exception('Unknown financial account kind');
            $purposes=$this->purposeCodesForAccount($data,$kind);
            if (!$purposes) throw new Exception('Select at least one transaction or collection purpose.');
            $providerId=null;if(!empty($data['provider_code'])){$s=$this->db->prepare('SELECT id FROM payment_providers WHERE code=? AND active=1 ORDER BY id DESC LIMIT 1');$s->execute([(string)$data['provider_code']]);$providerId=(int)$s->fetchColumn()?:null;}
            $ledgerId=null;if(!empty($data['ledger_code'])){$s=$this->db->prepare("SELECT id FROM chart_of_accounts WHERE account_code=? AND status='active' AND is_postable=1");$s->execute([(string)$data['ledger_code']]);$ledgerId=(int)$s->fetchColumn()?:null;}
            if(!$ledgerId)throw new Exception('A valid postable ledger account is required');
            // Super admin accounts are auto-verified; others need manual verification
            $isSuperAdmin = false;
            if ($userId > 0) {
                // System Administrator (role id 2, scope='system', is_system=1)
                // is the super admin. `is_system` lives on `roles`.
                $roleCheck = $this->db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.is_system=1 LIMIT 1");
                $roleCheck->execute([$userId]);
                $isSuperAdmin = (bool)$roleCheck->fetchColumn();
            }
            $initialStatus = $isSuperAdmin ? 'active' : 'pending_verification';
            $verifiedBy = $isSuperAdmin ? $userId : null;
            $verifiedAt = $isSuperAdmin ? 'NOW()' : null;

            $i = $this->db->prepare("INSERT INTO school_financial_accounts(account_name,account_kind_id,provider_id,ledger_account_id,account_identifier,normalized_account_identifier,bank_name,currency,status,verified_by,verified_at,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())");
            $i->execute([$name,$kindId,$providerId,$ledgerId,$identifier,$normalized,$data['bank_name']??null,$data['currency']??'KES',$initialStatus,$verifiedBy,$verifiedAt]);$id=(int)$this->db->lastInsertId();
            $settlementId=$this->settlementAccountId($data, $id, $kind);
            $this->db->prepare('UPDATE school_financial_accounts SET settlement_financial_account_id=? WHERE id=?')->execute([$settlementId,$id]);
            $p=$this->db->prepare('SELECT id FROM financial_account_purposes WHERE code=?');$pi=$this->db->prepare('INSERT INTO school_financial_account_purposes(financial_account_id,purpose_id) VALUES(?,?)');
            foreach($purposes as $code){$purposeId=$this->purposeId((string)$code,$data);$pi->execute([$id,$purposeId]);}
            $c=$this->db->prepare('SELECT id FROM financial_channels WHERE code=?');$ci=$this->db->prepare('INSERT INTO school_financial_account_channels(financial_account_id,channel_id) VALUES(?,?)');
            foreach($channels as $code){$c->execute([(string)$code]);$channelId=(int)$c->fetchColumn();if(!$channelId)throw new Exception('Unknown financial channel: '.$code);$ci->execute([$id,$channelId]);}
            $data['collection_purposes'] = array_key_exists('collection_purposes', $data)
                ? array_values(array_intersect(['fees','transport','uniforms'], (array)$data['collection_purposes']))
                : array_values(array_intersect(['fees','transport','uniforms'], $purposes));
            $this->syncCollectionRoutes($id, $providerId, $identifier, $data['collection_purposes'], $settlementId, $data, $isSuperAdmin);
            $this->syncFeeStructureDisplay($id, $data, $userId);
            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,after_state) VALUES(?,?,?,?,?)')->execute([$userId,'created','school_financial_account',$id,json_encode(['name'=>$name,'kind'=>$kind,'purposes'=>$purposes,'channels'=>$channels])]);
            $this->db->commit();return formatResponse(true,['id'=>$id,'status'=>$initialStatus],'Financial account created' . ($isSuperAdmin ? ' and auto-verified' : ' and awaiting verification'));
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return $this->handleException($e);}
    }

    /** Keep the provider/account/purpose routes used by incoming payment callbacks in sync. */
    private function syncCollectionRoutes(int $accountId, ?int $providerId, string $identifier, array $purposes, ?int $settlementId = null, array $data = [], bool $isSuperAdmin = false): void
    {
        $normalizer = new ReferenceNormalizer();
        $normalized = $normalizer->accountIdentifier($identifier);
        // Preserve failover priorities chosen in Payment Integration Settings;
        // this sync only rebuilds route rows when the account itself changes.
        $priorities = [];
        $priorityRows = $this->db->prepare('SELECT purpose, priority FROM payment_collection_routes WHERE financial_account_id=?');
        $priorityRows->execute([$accountId]);
        foreach ($priorityRows->fetchAll(PDO::FETCH_KEY_PAIR) as $purposeKey => $priorityValue) {
            $priorities[(string) $purposeKey] = (int) $priorityValue;
        }
        if ($providerId) {
            // Remove legacy rows that pre-date financial_account_id as well as
            // rows belonging to this account, preventing duplicate-key clashes.
            $this->db->prepare('DELETE FROM payment_collection_routes WHERE financial_account_id=? OR (provider_id=? AND (normalized_account_identifier=? OR account_identifier=?))')->execute([$accountId,$providerId,$normalized,$identifier]);
        } else {
            $this->db->prepare('DELETE FROM payment_collection_routes WHERE financial_account_id=?')->execute([$accountId]);
            return;
        }
        $providerCode = '';
        if ($providerId) { $p=$this->db->prepare('SELECT code FROM payment_providers WHERE id=?'); $p->execute([$providerId]); $providerCode=(string)$p->fetchColumn(); }
        $product = trim((string)($data['collection_product'] ?? '')) ?: (in_array($providerCode, ['mpesa_daraja','safaricom_daraja','payhero'], true) ? (($data['account_product'] ?? 'paybill') === 'till' ? 'till' : 'paybill') : ($providerCode === 'kcb_buni' ? 'buni' : 'bank_collection'));
        $route = $this->db->prepare('INSERT INTO payment_collection_routes (provider_id,financial_account_id,settlement_financial_account_id,account_identifier,normalized_account_identifier,collection_product,reference_policy,reference_label,purpose,reference_prefix,priority) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $routeChannel = $this->db->prepare('INSERT IGNORE INTO payment_collection_route_channels (route_id,channel_id) SELECT ?,fc.id FROM financial_channels fc WHERE fc.code=?');
        foreach (array_intersect(['fees','transport','uniforms'], $purposes) as $purpose) {
            $prefix = $purpose === 'transport' ? 'TRN' : ($purpose === 'uniforms' ? 'U' : 'FEE');
            $policy = trim((string)($data['reference_policy'] ?? '')) ?: ($purpose === 'fees' || ($purpose === 'transport' && $product === 'bank_collection') ? 'admission_no' : ($purpose === 'transport' ? 'transport_reference' : 'uniform_reference'));
            $label = trim((string)($data['reference_label'] ?? '')) ?: null;
            $route->execute([$providerId,$accountId,$settlementId ?: $accountId,$identifier,$normalizer->accountIdentifier($identifier),$product,$policy,$label,$purpose,$prefix,$priorities[$purpose] ?? 100]);
            $routeId = (int)$this->db->lastInsertId();
            // Super admin routes are auto-activated
            if ($isSuperAdmin) {
                $this->db->prepare('UPDATE payment_collection_routes SET active=1 WHERE id=?')->execute([$routeId]);
            }
            foreach ($this->collectionChannelCodes($accountId, $purpose, $data) as $channelCode) {
                $routeChannel->execute([$routeId, $channelCode]);
            }
        }
    }

    /** Account channels are the maximum; cash is additionally controlled per collection purpose. */
    private function collectionChannelCodes(int $accountId, string $purpose, array $data): array
    {
        $s=$this->db->prepare('SELECT c.code FROM ' . ReadReplicaService::qualifiedRef('school_financial_account_channels') . ' ac JOIN financial_channels c ON c.id=ac.channel_id WHERE ac.financial_account_id=?');
        $s->execute([$accountId]); $codes=array_map('strval',$s->fetchAll(PDO::FETCH_COLUMN));
        $overrides=(array)($data['collection_channel_overrides'] ?? []);
        if ($purpose === 'fees' || (array_key_exists($purpose,$overrides) && empty($overrides[$purpose]['cash']))) {
            $codes=array_values(array_diff($codes,['cash']));
        }
        if (!empty($overrides[$purpose]['cash']) && in_array('cash',$codes,true) === false) {
            // The account-level channel permission remains mandatory.
            $codes=array_values(array_diff($codes,['cash']));
        }
        return $codes;
    }

    private function settlementAccountId(array $data, int $accountId = 0, string $kindCode = ''): ?int
    {
        $requested = array_key_exists('settlement_financial_account_id', $data) ? (int)$data['settlement_financial_account_id'] : 0;
        if ($requested <= 0) {
            if ($kindCode === 'mobile_money') throw new Exception('A mobile-money Paybill or Till account must have a settlement financial account.');
            return $accountId > 0 ? $accountId : null;
        }
        $s=$this->db->prepare("SELECT a.id FROM " . ReadReplicaService::qualifiedRef("school_financial_accounts") . " a JOIN financial_account_kinds k ON k.id=a.account_kind_id WHERE a.id=? AND a.status IN ('active','pending_verification') AND k.code IN ('bank','cash','clearing')");
        $s->execute([$requested]);
        if (!$s->fetchColumn()) throw new Exception('Selected settlement financial account does not exist or is not usable.');
        return $requested;
    }

    private function syncFeeStructureDisplay(int $accountId, array $data, int $userId): void
    {
        $sql = 'INSERT INTO school_financial_account_fee_display
                (financial_account_id,show_on_fee_structure,display_order,display_title,reference_label,reference_value,instructions,updated_by)
                VALUES (?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE show_on_fee_structure=VALUES(show_on_fee_structure),
                display_order=VALUES(display_order),display_title=VALUES(display_title),
                reference_label=VALUES(reference_label),reference_value=VALUES(reference_value),
                instructions=VALUES(instructions),updated_by=VALUES(updated_by)';
        $this->db->prepare($sql)->execute([
            $accountId,
            !empty($data['show_on_fee_structure']) ? 1 : 0,
            max(0, (int)($data['fee_display_order'] ?? 0)),
            trim((string)($data['fee_display_title'] ?? '')) ?: null,
            trim((string)($data['fee_reference_label'] ?? '')) ?: null,
            trim((string)($data['fee_reference_value'] ?? '')) ?: null,
            trim((string)($data['fee_display_instructions'] ?? '')) ?: null,
            $userId ?: null,
        ]);
    }

    /** Persist exactly the purposes selected for this account. Collection points are separate. */
    private function purposeCodesForAccount(array $data, string $kindCode): array
    {
        return array_values(array_unique(array_filter(array_map('strval', (array)($data['purposes'] ?? [])))));
    }

    /** Allow administrators to add a named operational purpose without changing the schema. */
    private function purposeId(string $code, array $data): int
    {
        $stmt = $this->db->prepare('SELECT id FROM financial_account_purposes WHERE code=?');
        $stmt->execute([$code]);
        $id = (int)$stmt->fetchColumn();
        if ($id) return $id;
        $custom = (array)($data['custom_purposes'] ?? []);
        $name = trim((string)($custom[$code] ?? ''));
        if ($name === '' || !preg_match('/^[a-z][a-z0-9_]{1,39}$/', $code)) throw new Exception('Unknown account purpose: '.$code);
        $this->db->prepare('INSERT INTO financial_account_purposes(code,name) VALUES(?,?)')->execute([$code,$name]);
        return (int)$this->db->lastInsertId();
    }

    public function verifyFinancialAccount(int $id, int $userId, string $status = 'active'): array
    {
        if (!in_array($status, ['active', 'suspended', 'closed'], true)) {
            return formatResponse(false, null, 'Invalid financial account status.');
        }
        try {
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT * FROM school_financial_accounts WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
            $account = $q->fetch(PDO::FETCH_ASSOC);
            if (!$account) throw new Exception('Financial account not found.');
            $u = $this->db->prepare("UPDATE school_financial_accounts SET status=?, verified_by=?, verified_at=NOW() WHERE id=?");
            $u->execute([$status, $userId, $id]);
            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,before_state,after_state) VALUES(?,?,?,?,?,?)')
                ->execute([$userId, 'status_changed', 'school_financial_account', $id, json_encode($account), json_encode(['status' => $status])]);
            $this->db->commit();
            return formatResponse(true, ['id' => $id, 'status' => $status], 'Financial account status updated.');
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->handleException($e);
        }
    }

    public function setFinancialAccountPermissions(int $id, array $permissions, int $userId): array
    {
        try {
            $this->db->beginTransaction();
            $check = $this->db->prepare('SELECT id FROM school_financial_accounts WHERE id=?');
            $check->execute([$id]);
            if (!$check->fetchColumn()) throw new Exception('Financial account not found.');
            $this->db->prepare('DELETE FROM school_financial_account_permissions WHERE financial_account_id=?')->execute([$id]);
            $insert = $this->db->prepare('INSERT INTO school_financial_account_permissions(financial_account_id,role_id,can_receive,can_disburse) VALUES(?,?,?,?)');
            foreach ($permissions as $permission) {
                $roleId = (int)($permission['role_id'] ?? 0);
                if (!$roleId) throw new Exception('Every account permission requires a role_id.');
                $insert->execute([$id, $roleId, !empty($permission['can_receive']) ? 1 : 0, !empty($permission['can_disburse']) ? 1 : 0]);
            }
            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,after_state) VALUES(?,?,?,?,?)')
                ->execute([$userId, 'permissions_replaced', 'school_financial_account', $id, json_encode($permissions)]);
            $this->db->commit();
            return formatResponse(true, ['id' => $id], 'Financial account permissions updated.');
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->handleException($e);
        }
    }

    /** List normalized bank accounts; legacy bank_accounts is not a source of truth. */
    public function listBankAccounts()
    {
        // This endpoint is the read-only school bank-account view. Do not
        // join payment_collection_routes here: collection points and their
        // provider metadata belong to payment-integration configuration.
        $stmt = $this->db->query(
            "SELECT id, account_name, account_identifier, normalized_account_identifier,
                    bank_name, currency, status, is_primary, created_at, updated_at,
                    account_kind_id, ledger_account_id
               FROM " . ReadReplicaService::qualifiedRef('school_financial_accounts') . "
              ORDER BY account_name"
        );
        $rows = [];
        $kcb = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $kindStmt = $this->db->prepare('SELECT code FROM financial_account_kinds WHERE id = ? LIMIT 1');
            $kindStmt->execute([(int) $row['account_kind_id']]);
            if ((string) $kindStmt->fetchColumn() !== 'bank') {
                continue;
            }
            $row['account_kind'] = 'bank';
            $row['ledger_code'] = $this->ledgerCodeForAccount($row);
            $row['account_number'] = $row['account_identifier'];
            $row['expected_balance'] = $this->bookBalance((int) $row['id'], (string) $row['account_identifier']);
            $row['available_balance'] = null;
            $row['ledger_balance'] = null;
            $row['balance'] = null;
            $row['balance_difference'] = null;
            $row['balance_mismatch'] = false;
            $row['balance_source'] = 'unavailable';
            $row['balance_message'] = '';
            $row['balance_inquired_at'] = null;
            if (!$this->isKcbAccount($row)) {
                $row['balance_source'] = 'not_kcb';
                $row['balance_message'] = 'Live balance inquiry is available for KCB accounts.';
                $rows[] = $row;
                continue;
            }
            try {
                $kcb ??= new KcbFundsTransferService();
                $inquiry = $kcb->getAccountBalance([
                    'account_number' => (string) $row['account_identifier'],
                    'currency' => (string) ($row['currency'] ?: 'KES'),
                ]);
                if (($inquiry['status'] ?? '') === 'success') {
                    $row['available_balance'] = (float) $inquiry['available_balance'];
                    $row['ledger_balance'] = (float) $inquiry['ledger_balance'];
                    $row['balance'] = (float) $inquiry['available_balance'];
                    $row['balance_source'] = 'kcb_live';
                    $row['balance_inquired_at'] = date('c');
                    $row['balance_message'] = (string) ($inquiry['message'] ?? '');
                    $this->applyBalanceComparison($row);
                } else {
                    $row['balance_source'] = 'kcb_failed';
                    $row['balance_message'] = (string) ($inquiry['message'] ?: 'KCB did not return a balance.');
                }
            } catch (\Throwable $e) {
                $row['balance_source'] = 'kcb_failed';
                $row['balance_message'] = $e->getMessage();
            }
            $rows[] = $row;
        }
        return formatResponse(true, ['bank_accounts' => $rows]);
    }

    /**
     * Account statement for one school bank account over a selected period.
     * Credits are confirmed receipts, still-unmatched KCB credits, and recorded
     * unrecorded bank credits. Debits are completed payouts, payout charges,
     * and recorded bank withdrawals or charges.
     *
     * @param array<string,mixed> $filters
     */
    public function bankAccountStatement(int $accountId, array $filters = [])
    {
        if ($accountId <= 0) {
            return formatResponse(false, null, 'Bank account ID required');
        }
        $accountStmt = $this->db->prepare(
            "SELECT id, account_name, account_identifier, bank_name, currency, status, account_kind_id
               FROM " . ReadReplicaService::qualifiedRef('school_financial_accounts') . "
              WHERE id = ?
              LIMIT 1"
        );
        $accountStmt->execute([$accountId]);
        $account = $accountStmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            return formatResponse(false, null, 'Bank account not found');
        }
        $kindStmt = $this->db->prepare('SELECT code FROM financial_account_kinds WHERE id = ? LIMIT 1');
        $kindStmt->execute([(int) $account['account_kind_id']]);
        if ((string) $kindStmt->fetchColumn() !== 'bank') {
            return formatResponse(false, null, 'Bank account not found');
        }

        $from = $this->statementDate($filters['from'] ?? $filters['date_from'] ?? '', date('Y-m-01'));
        $to = $this->statementDate($filters['to'] ?? $filters['date_to'] ?? '', date('Y-m-d'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $fromStart = $from . ' 00:00:00';
        $toEnd = $to . ' 23:59:59';

        $movements = array_merge(
            $this->statementCredits($accountId, (string) $account['account_identifier'], null, $toEnd),
            $this->statementDebits($accountId, null, $toEnd),
            $this->statementManualMovements($accountId, null, $toEnd)
        );
        usort($movements, static function (array $a, array $b): int {
            return [$a['occurred_at'], $a['sort_id']] <=> [$b['occurred_at'], $b['sort_id']];
        });

        $opening = 0.0;
        $period = [];
        foreach ($movements as $row) {
            $signed = $row['direction'] === 'credit' ? (float) $row['amount'] : -1 * (float) $row['amount'];
            if ($row['occurred_at'] < $fromStart) {
                $opening += $signed;
                continue;
            }
            $period[] = $row;
        }

        $running = $opening;
        $credits = 0.0;
        $debits = 0.0;
        foreach ($period as &$row) {
            if ($row['direction'] === 'credit') {
                $credits += (float) $row['amount'];
                $running += (float) $row['amount'];
            } else {
                $debits += (float) $row['amount'];
                $running -= (float) $row['amount'];
            }
            $row['running_balance'] = round($running, 2);
        }
        unset($row);

        $expected = $this->bookBalance($accountId, (string) $account['account_identifier']);
        $live = [
            'available_balance' => null,
            'ledger_balance' => null,
            'expected_balance' => $expected,
            'balance_difference' => null,
            'balance_mismatch' => false,
            'balance_source' => $this->isKcbAccount($account) ? 'unavailable' : 'not_kcb',
            'balance_message' => $this->isKcbAccount($account) ? '' : 'Live balance inquiry is available for KCB accounts.',
            'balance_inquired_at' => null,
        ];
        if ($this->isKcbAccount($account)) {
            try {
                $inquiry = (new KcbFundsTransferService())->getAccountBalance([
                    'account_number' => (string) $account['account_identifier'],
                    'currency' => (string) ($account['currency'] ?: 'KES'),
                ]);
                if (($inquiry['status'] ?? '') === 'success') {
                    $live['available_balance'] = (float) $inquiry['available_balance'];
                    $live['ledger_balance'] = (float) $inquiry['ledger_balance'];
                    $live['balance_source'] = 'kcb_live';
                    $live['balance_inquired_at'] = date('c');
                    $live['balance_message'] = (string) ($inquiry['message'] ?? '');
                    $comparison = [
                        'id' => $accountId,
                        'account_name' => $account['account_name'],
                        'account_identifier' => $account['account_identifier'],
                        'expected_balance' => $expected,
                        'available_balance' => $live['available_balance'],
                        'balance_source' => 'kcb_live',
                    ];
                    $this->applyBalanceComparison($comparison);
                    $live['balance_difference'] = $comparison['balance_difference'];
                    $live['balance_mismatch'] = $comparison['balance_mismatch'];
                } else {
                    $live['balance_source'] = 'kcb_failed';
                    $live['balance_message'] = (string) ($inquiry['message'] ?: 'KCB did not return a balance.');
                }
            } catch (\Throwable $e) {
                $live['balance_source'] = 'kcb_failed';
                $live['balance_message'] = $e->getMessage();
            }
        }

        return formatResponse(true, [
            'account' => [
                'id' => (int) $account['id'],
                'account_name' => $account['account_name'],
                'account_number' => $account['account_identifier'],
                'bank_name' => $account['bank_name'],
                'currency' => $account['currency'] ?: 'KES',
                'status' => $account['status'],
            ],
            'period' => ['from' => $from, 'to' => $to],
            'live_balance' => $live,
            'expected_balance' => $expected,
            'opening_balance' => round($opening, 2),
            'credits' => round($credits, 2),
            'debits' => round($debits, 2),
            'closing_balance' => round($running, 2),
            'lines' => $period,
            'kcb_statement' => $this->kcbStatement($account, $from, $to),
        ]);
    }

    /**
     * KCB's own statement for the period, each bank line marked as found or
     * missing in the school's records so differences can be traced.
     *
     * @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    private function kcbStatement(array $account, string $from, string $to): array
    {
        if (!$this->isKcbAccount($account)) {
            return [
                'source' => 'not_kcb',
                'message' => 'The KCB statement is available for KCB accounts.',
                'lines' => [],
                'credits' => 0.0,
                'debits' => 0.0,
                'not_in_school_records' => 0,
                'closing_bank_balance' => null,
            ];
        }
        return (new KcbStatementReconciliationService($this->db))->classify($account, $from, $to);
    }

    /**
     * Send a KCB statement credit the school has no record of to the
     * unmatched-payments queue. The line is re-read from KCB so only a real
     * bank credit, with KCB's amount, can be held.
     *
     * @return array<string,mixed>
     */
    public function holdKcbStatementCredit(int $accountId, string $reference, string $date): array
    {
        $account = $this->bankAccountRow($accountId);
        if ($account === null || !$this->isKcbAccount($account)) {
            return formatResponse(false, null, 'KCB bank account not found');
        }
        $reference = strtoupper(trim($reference));
        $day = $this->statementDate($date, '');
        if ($reference === '' || $day === '') {
            return formatResponse(false, null, 'Bank reference and date are required');
        }
        $service = new KcbStatementReconciliationService($this->db);
        $statement = $service->classify($account, $day, $day);
        if ($statement['source'] !== 'kcb_live') {
            return formatResponse(false, null, $statement['message'] ?: 'KCB statement unavailable');
        }
        foreach ($statement['lines'] as $line) {
            if (strtoupper((string) $line['reference']) !== $reference) {
                continue;
            }
            if ($line['in_school_records']) {
                return formatResponse(false, null, 'This bank line is already in the school records');
            }
            try {
                $held = $service->holdCredit($account, $line);
            } catch (\Throwable $e) {
                return formatResponse(false, null, $e->getMessage());
            }
            return formatResponse(true, $held, 'Sent to unmatched payments for allocation to a learner');
        }
        return formatResponse(false, null, 'KCB has no credit with that reference on that date');
    }

    /**
     * Monthly reconciliation sign-offs of one bank account, newest first.
     *
     * @return array<string,mixed>
     */
    public function listReconciliationSignoffs(int $accountId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, period_month, period_end, bank_closing_balance, bank_balance_source, book_closing_balance,
                    statement_lines, notes, signed_by, signed_at
               FROM bank_reconciliation_signoffs
              WHERE financial_account_id = ?
              ORDER BY period_month DESC
              LIMIT 36'
        );
        $stmt->execute([$accountId]);
        return formatResponse(true, ['signoffs' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }

    /**
     * Sign off a finished month for one bank account. It closes only when
     * the bank's closing balance equals the school's book balance and, for a
     * KCB account, every line on KCB's statement is in the school records.
     *
     * @param array<string,mixed> $data {month: YYYY-MM, bank_closing_balance?: number, notes?: string}
     * @return array<string,mixed>
     */
    public function signOffReconciliation(int $accountId, array $data, int $userId): array
    {
        $account = $this->bankAccountRow($accountId);
        if ($account === null) {
            return formatResponse(false, null, 'Bank account not found');
        }
        $month = trim((string) ($data['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return formatResponse(false, null, 'Month must be YYYY-MM');
        }
        $from = $month . '-01';
        $to = date('Y-m-t', strtotime($from));
        if ($to >= date('Y-m-d')) {
            return formatResponse(false, null, 'A month can be signed off once it has ended');
        }
        $notes = substr(trim((string) ($data['notes'] ?? '')), 0, 500);

        $book = $this->bookBalanceAt($accountId, (string) $account['account_identifier'], $to . ' 23:59:59');
        $bank = null;
        $source = 'entered';
        $lines = 0;
        if ($this->isKcbAccount($account)) {
            $statement = (new KcbStatementReconciliationService($this->db))->classify($account, $from, $to);
            if ($statement['source'] === 'kcb_live') {
                if ($statement['not_in_school_records'] > 0) {
                    return formatResponse(false, null, $statement['not_in_school_records'] . ' line(s) on the KCB statement are not in the school records. Record them before signing off.');
                }
                $lines = count($statement['lines']);
                if ($statement['closing_bank_balance'] !== null) {
                    $bank = (float) $statement['closing_bank_balance'];
                    $source = 'kcb_statement';
                }
            }
        }
        if ($bank === null) {
            $entered = $data['bank_closing_balance'] ?? null;
            if ($entered === null || $entered === '' || !is_numeric($entered)) {
                return formatResponse(false, null, 'Enter the closing balance shown on the bank statement for ' . $to);
            }
            if ($notes === '') {
                return formatResponse(false, null, 'Say which statement the closing balance was taken from');
            }
            $bank = (float) $entered;
        }

        $difference = round($bank - $book, 2);
        if (abs($difference) >= 0.01) {
            return formatResponse(false, [
                'bank_closing_balance' => round($bank, 2),
                'book_closing_balance' => $book,
                'difference' => $difference,
            ], 'The bank balance differs from the books by KES ' . number_format($difference, 2) . '. Record the difference before signing off.');
        }

        try {
            $this->db->prepare(
                'INSERT INTO bank_reconciliation_signoffs
                    (financial_account_id, period_month, period_end, bank_closing_balance, bank_balance_source,
                     book_closing_balance, statement_lines, notes, signed_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$accountId, $month, $to, round($bank, 2), $source, $book, $lines, $notes !== '' ? $notes : null, $userId]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return formatResponse(false, null, $month . ' is already signed off for this account');
            }
            throw $e;
        }
        return formatResponse(true, [
            'month' => $month,
            'period_end' => $to,
            'bank_closing_balance' => round($bank, 2),
            'bank_balance_source' => $source,
            'book_closing_balance' => $book,
        ], 'Reconciliation for ' . $month . ' signed off');
    }

    /** School book balance of a bank account at the end of a given moment. */
    private function bookBalanceAt(int $accountId, string $accountIdentifier, string $toEnd): float
    {
        $total = 0.0;
        foreach (array_merge(
            $this->statementCredits($accountId, $accountIdentifier, null, $toEnd),
            $this->statementDebits($accountId, null, $toEnd),
            $this->statementManualMovements($accountId, null, $toEnd)
        ) as $row) {
            $total += $row['direction'] === 'credit' ? (float) $row['amount'] : -1 * (float) $row['amount'];
        }
        return round($total, 2);
    }

    /**
     * Look up one bank reference with the KCB Transaction Query API and say
     * whether it touched this account and whether the school has recorded it.
     *
     * @return array<string,mixed>
     */
    public function queryBankTransaction(int $accountId, string $reference): array
    {
        $account = $this->bankAccountRow($accountId);
        if ($account === null) {
            return formatResponse(false, null, 'Bank account not found');
        }
        if (!$this->isKcbAccount($account)) {
            return formatResponse(false, null, 'Transaction query is available for KCB accounts');
        }
        $reference = strtoupper(trim($reference));
        if ($reference === '') {
            return formatResponse(false, null, 'Enter the bank transaction reference');
        }

        try {
            $query = (new KcbFundsTransferService())->queryTransaction(['reference' => $reference]);
        } catch (\Throwable $e) {
            return formatResponse(false, null, $e->getMessage());
        }

        $accountNumber = (string) $account['account_identifier'];
        $direction = null;
        if ($query['credit_account'] === $accountNumber) {
            $direction = 'credit';
        } elseif ($query['debit_account'] === $accountNumber) {
            $direction = 'debit';
        }

        $recordedAs = (new KcbStatementReconciliationService($this->db))->recordedAs([$reference])[$reference] ?? null;

        return formatResponse(true, [
            'reference' => $reference,
            'found' => (bool) $query['found'],
            'amount' => $query['amount'],
            'currency' => $query['currency'],
            'transaction_date' => $query['transaction_date'],
            'narration' => $query['narration'],
            'debit_account' => $query['debit_account'],
            'credit_account' => $query['credit_account'],
            'touches_this_account' => $direction !== null,
            'direction' => $direction,
            'in_school_records' => $recordedAs !== null,
            'recorded_as' => $recordedAs,
            'message' => $query['message'],
        ]);
    }

    /**
     * Record a bank withdrawal, bank charge, or unrecorded bank credit that
     * happened outside the school's own payout and collection flows.
     *
     * @param array<string,mixed> $data
     */
    public function recordBankAccountMovement(int $accountId, array $data, int $actorUserId): array
    {
        $account = $this->bankAccountRow($accountId);
        if ($account === null) {
            return formatResponse(false, null, 'Bank account not found');
        }

        $type = strtolower(trim((string) ($data['movement_type'] ?? 'withdrawal')));
        if (!in_array($type, ['withdrawal', 'charge', 'unrecorded_credit'], true)) {
            return formatResponse(false, null, 'Movement type must be withdrawal, charge, or unrecorded credit');
        }
        $amount = $data['amount'] ?? null;
        if ($amount === null || !is_numeric($amount) || (float) $amount <= 0) {
            return formatResponse(false, null, 'A withdrawal amount greater than zero is required');
        }
        $amount = round((float) $amount, 2);
        $channel = strtolower(trim((string) ($data['channel'] ?? '')));
        $allowedChannels = ['atm', 'branch', 'agent', 'internet_banking', 'other'];
        if ($type === 'withdrawal' && !in_array($channel, $allowedChannels, true)) {
            return formatResponse(false, null, 'Select where the withdrawal was done: ATM, branch, agent, internet banking, or other');
        }
        if ($channel === '') {
            $channel = 'other';
        }
        if (!in_array($channel, $allowedChannels, true)) {
            return formatResponse(false, null, 'Unknown bank channel');
        }
        $narration = trim((string) ($data['narration'] ?? $data['description'] ?? ''));
        if ($narration === '') {
            return formatResponse(false, null, 'Describe where the money went or where the difference came from');
        }
        $date = trim((string) ($data['transaction_date'] ?? $data['date'] ?? ''));
        if ($date === '') {
            $date = date('Y-m-d H:i:s');
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date .= ' 12:00:00';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date)) {
            return formatResponse(false, null, 'Transaction date must be YYYY-MM-DD');
        }

        $marker = [
            'withdrawal' => 'bank_withdrawal',
            'charge' => 'bank_charge',
            'unrecorded_credit' => 'bank_unrecorded_credit',
        ][$type];
        $reference = trim((string) ($data['reference'] ?? $data['transaction_ref'] ?? ''));
        if ($reference === '') {
            $reference = strtoupper(substr($marker, 5, 2)) . $accountId . date('ymdHis') . random_int(10, 99);
        }
        if (strlen($reference) > 100) {
            return formatResponse(false, null, 'Reference must be 100 characters or fewer');
        }

        try {
            $dup = $this->db->prepare('SELECT id FROM bank_transactions WHERE transaction_ref = ? LIMIT 1');
            $dup->execute([$reference]);
            if ($dup->fetchColumn()) {
                return formatResponse(false, null, 'That bank reference is already recorded');
            }

            $stmt = $this->db->prepare(
                'INSERT INTO bank_transactions
                    (transaction_ref, amount, transaction_date, bank_name, account_number, financial_account_id,
                     narration, bank_reference, normalized_reference, source_type, deposit_channel, status,
                     matching_status, reconciled, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "manual_entry", ?, "recorded", "matched", 1, NOW())'
            );
            $stmt->execute([
                $reference,
                $amount,
                $date,
                $account['bank_name'],
                $account['account_identifier'],
                $accountId,
                $narration,
                $reference,
                $marker,
                $channel,
            ]);
            $id = (int) $this->db->lastInsertId();
            $journal = $this->postBankMovementJournal($type, $id, $account, $amount, $actorUserId, $narration);
            $expected = $this->bookBalance($accountId, (string) $account['account_identifier']);

            return formatResponse(true, [
                'id' => $id,
                'transaction_ref' => $reference,
                'movement_type' => $type,
                'amount' => $amount,
                'expected_balance' => $expected,
                'journal' => $journal,
            ], 'Bank movement recorded');
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /** @param array<string,mixed> $account */
    private function isKcbAccount(array $account): bool
    {
        return stripos((string) ($account['bank_name'] ?? ''), 'kcb') !== false;
    }

    /** @return array<string,mixed>|null */
    private function bankAccountRow(int $accountId): ?array
    {
        if ($accountId <= 0) {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT id, account_name, account_identifier, bank_name, currency, status, account_kind_id, ledger_account_id
               FROM " . ReadReplicaService::qualifiedRef('school_financial_accounts') . "
              WHERE id = ?
              LIMIT 1"
        );
        $stmt->execute([$accountId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            return null;
        }
        $kindStmt = $this->db->prepare('SELECT code FROM financial_account_kinds WHERE id = ? LIMIT 1');
        $kindStmt->execute([(int) $account['account_kind_id']]);
        if ((string) $kindStmt->fetchColumn() !== 'bank') {
            return null;
        }
        $account['ledger_code'] = $this->ledgerCodeForAccount($account);
        return $account;
    }

    /** @param array<string,mixed> $account */
    private function ledgerCodeForAccount(array $account): ?string
    {
        $ledgerId = (int) ($account['ledger_account_id'] ?? 0);
        if ($ledgerId <= 0) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT account_code FROM ' . ReadReplicaService::qualifiedRef('chart_of_accounts') . ' WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$ledgerId]);
        $code = $stmt->fetchColumn();
        return $code !== false ? (string) $code : null;
    }

    private function bookBalance(int $accountId, string $accountIdentifier): float
    {
        $toEnd = date('Y-m-d') . ' 23:59:59';
        $movements = array_merge(
            $this->statementCredits($accountId, $accountIdentifier, null, $toEnd),
            $this->statementDebits($accountId, null, $toEnd),
            $this->statementManualMovements($accountId, null, $toEnd)
        );
        $balance = 0.0;
        foreach ($movements as $row) {
            $balance += ($row['direction'] ?? '') === 'credit' ? (float) $row['amount'] : -1 * (float) $row['amount'];
        }
        return round($balance, 2);
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function statementManualMovements(int $accountId, ?string $fromStart, string $toEnd): array
    {
        $sql = "SELECT id, transaction_ref, amount, transaction_date, narration, deposit_channel, normalized_reference
                  FROM bank_transactions
                 WHERE financial_account_id = ?
                   AND source_type = 'manual_entry'
                   AND status = 'recorded'
                   AND normalized_reference IN ('bank_withdrawal', 'bank_charge', 'bank_unrecorded_credit')
                   AND transaction_date <= ?";
        $params = [$accountId, $toEnd];
        if ($fromStart !== null) {
            $sql .= ' AND transaction_date >= ?';
            $params[] = $fromStart;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $marker = (string) $row['normalized_reference'];
            $isCredit = $marker === 'bank_unrecorded_credit';
            $channel = str_replace('_', ' ', (string) ($row['deposit_channel'] ?: 'bank'));
            $label = $marker === 'bank_charge'
                ? 'Bank charge'
                : ($isCredit ? 'Unrecorded bank credit' : 'Bank withdrawal');
            $lines[] = [
                'sort_id' => 'm' . $row['id'],
                'occurred_at' => (string) $row['transaction_date'],
                'direction' => $isCredit ? 'credit' : 'debit',
                'amount' => (float) $row['amount'],
                'reference' => (string) ($row['transaction_ref'] ?: ''),
                'description' => $label . ' via ' . $channel . (!empty($row['narration']) ? ': ' . $row['narration'] : ''),
                'source' => $marker,
            ];
        }
        return $lines;
    }

    /** @param array<string,mixed> $row */
    private function applyBalanceComparison(array &$row): void
    {
        $expected = round((float) ($row['expected_balance'] ?? 0), 2);
        $live = round((float) ($row['available_balance'] ?? 0), 2);
        $difference = round($expected - $live, 2);
        $row['expected_balance'] = $expected;
        $row['balance_difference'] = $difference;
        $row['balance_mismatch'] = abs($difference) >= 0.01;
        if ($row['balance_mismatch']) {
            $this->notifySchoolAdminOfMismatch($row);
        }
    }

    /** @param array<string,mixed> $row */
    private function notifySchoolAdminOfMismatch(array $row): void
    {
        $accountName = (string) ($row['account_name'] ?? 'bank account');
        $accountNumber = (string) ($row['account_identifier'] ?? '');
        $expected = number_format((float) $row['expected_balance'], 2);
        $live = number_format((float) $row['available_balance'], 2);
        $difference = (float) $row['balance_difference'];
        $direction = $difference > 0
            ? 'The books are higher than KCB, so a withdrawal or charge may not have been recorded.'
            : 'KCB is higher than the books, so a credit may not have been recorded.';
        try {
            (new NotificationService($this->db))->push(
                'role:4',
                'bank_balance_mismatch',
                'KCB balance mismatch on ' . $accountName,
                $accountName . ' (' . $accountNumber . '): live KCB balance KES ' . $live
                    . ', expected book balance KES ' . $expected
                    . ', difference KES ' . number_format(abs($difference), 2) . '. '
                    . $direction . ' Record where the difference is on Bank Accounts.',
                'high',
                [
                    'dedup_minutes' => 120,
                    'action_url' => 'home.php?route=bank_accounts',
                    'reference_type' => 'school_financial_account',
                    'reference_id' => (int) ($row['id'] ?? 0),
                ]
            );
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[AccountsManager] balance mismatch notification failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    private function postBankMovementJournal(string $type, int $sourceId, array $account, float $amount, int $actorUserId, string $narration): array
    {
        $bankLedger = (string) ($account['ledger_code'] ?? '');
        if ($bankLedger === '') {
            return ['status' => 'skipped', 'reason' => 'no_ledger'];
        }
        $cashLedger = '110090';
        $clearingLedger = '110100';
        $chargeLedger = '520001';
        $amountText = number_format($amount, 2, '.', '');
        try {
            $journals = new AccountingPostingService($this->db);
            if ($type === 'unrecorded_credit') {
                return $journals->post('bank_transaction', $sourceId, 'bank_unrecorded_credit', $narration, [
                    ['account_code' => $bankLedger, 'debit' => $amountText, 'description' => 'Unrecorded credit into ' . $account['account_name']],
                    ['account_code' => $clearingLedger, 'credit' => $amountText, 'description' => 'Unrecorded bank credit pending classification'],
                ], $actorUserId);
            }
            if ($type === 'charge') {
                return $journals->post('bank_transaction', $sourceId, 'bank_charge', $narration, [
                    ['account_code' => $chargeLedger, 'debit' => $amountText, 'description' => 'Bank charge'],
                    ['account_code' => $bankLedger, 'credit' => $amountText, 'description' => 'Charge from ' . $account['account_name']],
                ], $actorUserId);
            }
            return $journals->post('bank_transaction', $sourceId, 'bank_withdrawal', $narration, [
                ['account_code' => $cashLedger, 'debit' => $amountText, 'description' => 'Cash withdrawn from ' . $account['account_name']],
                ['account_code' => $bankLedger, 'credit' => $amountText, 'description' => 'Withdrawal from ' . $account['account_name']],
            ], $actorUserId);
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[AccountsManager] bank movement journal failed: ' . $e->getMessage());
            return ['status' => 'failed', 'reason' => $e->getMessage()];
        }
    }

    private function statementDate(string $value, string $fallback): string
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }
        return $fallback;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function statementCredits(int $accountId, string $accountIdentifier, ?string $fromStart, string $toEnd): array
    {
        $payments = ReadReplicaService::qualifiedRef('payments');
        $sql = "SELECT id, receipt_no, reference, amount, payment_date, payment_purpose, method, status
                  FROM {$payments}
                 WHERE financial_account_id = ? AND status = 'confirmed' AND payment_date <= ?";
        $params = [$accountId, $toEnd];
        if ($fromStart !== null) {
            $sql .= ' AND payment_date >= ?';
            $params[] = $fromStart;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $lines[] = [
                'sort_id' => 'p' . $row['id'],
                'occurred_at' => (string) $row['payment_date'],
                'direction' => 'credit',
                'amount' => (float) $row['amount'],
                'reference' => (string) ($row['receipt_no'] ?: $row['reference'] ?: ''),
                'description' => ucfirst((string) $row['payment_purpose']) . ' receipt ' . (string) ($row['reference'] ?: $row['receipt_no'] ?: ''),
                'source' => 'payment',
            ];
        }

        $unmatched = ReadReplicaService::qualifiedRef('payment_unmatched_cases');
        $uSql = "SELECT id, provider_transaction_id, reference_value, amount, created_at, purpose_candidate, reason
                   FROM {$unmatched}
                  WHERE account_identifier = ? AND status = 'unmatched' AND created_at <= ?";
        $uParams = [$accountIdentifier, $toEnd];
        if ($fromStart !== null) {
            $uSql .= ' AND created_at >= ?';
            $uParams[] = $fromStart;
        }
        $uStmt = $this->db->prepare($uSql);
        $uStmt->execute($uParams);
        foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $lines[] = [
                'sort_id' => 'u' . $row['id'],
                'occurred_at' => (string) $row['created_at'],
                'direction' => 'credit',
                'amount' => (float) $row['amount'],
                'reference' => (string) ($row['provider_transaction_id'] ?: $row['reference_value'] ?: ''),
                'description' => 'Unmatched credit ' . (string) ($row['reference_value'] ?: '') . ' — ' . (string) $row['reason'],
                'source' => 'unmatched',
            ];
        }
        return $lines;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function statementDebits(int $accountId, ?string $fromStart, string $toEnd): array
    {
        $sql = "SELECT id, disbursement_type, payment_purpose, recipient_name, amount, bank_charges,
                       transaction_ref, completed_at, created_at
                  FROM disbursement_transactions
                 WHERE source_financial_account_id = ? AND status = 'completed'
                   AND COALESCE(completed_at, created_at) <= ?";
        $params = [$accountId, $toEnd];
        if ($fromStart !== null) {
            $sql .= ' AND COALESCE(completed_at, created_at) >= ?';
            $params[] = $fromStart;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $when = (string) ($row['completed_at'] ?: $row['created_at']);
            $purpose = (string) ($row['payment_purpose'] ?: $row['disbursement_type']);
            $lines[] = [
                'sort_id' => 'd' . $row['id'],
                'occurred_at' => $when,
                'direction' => 'debit',
                'amount' => (float) $row['amount'],
                'reference' => (string) ($row['transaction_ref'] ?: ''),
                'description' => ucfirst($purpose) . ' payout' . (!empty($row['recipient_name']) ? ' to ' . $row['recipient_name'] : ''),
                'source' => 'disbursement',
            ];
            $charges = (float) ($row['bank_charges'] ?? 0);
            if ($charges > 0) {
                $lines[] = [
                    'sort_id' => 'c' . $row['id'],
                    'occurred_at' => $when,
                    'direction' => 'debit',
                    'amount' => $charges,
                    'reference' => (string) ($row['transaction_ref'] ?: ''),
                    'description' => 'Bank charges on ' . $purpose . ' payout',
                    'source' => 'bank_charges',
                ];
            }
        }
        return $lines;
    }

    /**
     * Create a new bank account.
     */
    public function createBankAccount($data)
    {
        return formatResponse(false, null, 'Legacy bank account writes are disabled. Use normalized financial accounts.');
    }

    /**
     * List bank transactions, optionally filtered by account number or bank name.
     */
    public function listBankTransactions($bankId = null)
    {
        try {
            if ($bankId) {
                $stmt = $this->db->prepare('SELECT bt.*, a.account_name, a.account_identifier FROM ' . ReadReplicaService::qualifiedRef('bank_transactions') . ' bt LEFT JOIN school_financial_accounts a ON a.id=bt.financial_account_id WHERE bt.financial_account_id = ? OR bt.account_number = ? ORDER BY bt.transaction_date DESC LIMIT 500');
                $stmt->execute([$bankId, $bankId]);
            } else {
                $stmt = $this->db->query('SELECT bt.*, a.account_name, a.account_identifier FROM ' . ReadReplicaService::qualifiedRef('bank_transactions') . ' bt LEFT JOIN school_financial_accounts a ON a.id=bt.financial_account_id ORDER BY bt.transaction_date DESC LIMIT 500');
            }
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            return formatResponse(true, ['transactions' => $rows]);
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Create a manual bank transaction entry.
     */
    public function createBankTransaction($data)
    {
        try {
            $amount = $data['amount'] ?? null;
            if ($amount === null || !is_numeric($amount)) {
                return formatResponse(false, null, 'A valid amount is required');
            }

            $transactionRef = $data['reference'] ?? $data['transaction_ref'] ?? 'BT-' . date('YmdHis');
            $bankName = $data['bank_name'] ?? null;
            $accountNumber = $data['account_number'] ?? null;
            $status = $data['status'] ?? 'pending';
            if (!in_array($status, ['pending', 'processed', 'failed'], true)) {
                $status = 'pending';
            }

            if (!empty($data['account_id'])) {
                $stmt = $this->db->prepare('SELECT bank_name, account_identifier AS account_no FROM school_financial_accounts WHERE id = ? LIMIT 1');
                $stmt->execute([(int) $data['account_id']]);
                $account = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($account) {
                    $bankName = $bankName ?? $account['bank_name'];
                    $accountNumber = $accountNumber ?? $account['account_no'];
                }
            }

            $stmt = $this->db->prepare(
                'INSERT INTO bank_transactions
                    (transaction_ref, amount, transaction_date, bank_name, account_number, narration,
                     sender_name, sender_account, source_type, status, reconciled, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, "manual_entry", ?, 0, NOW())'
            );
            $stmt->execute([
                $transactionRef,
                $amount,
                $data['date'] ?? $data['transaction_date'] ?? date('Y-m-d H:i:s'),
                $bankName,
                $accountNumber,
                $data['description'] ?? $data['narration'] ?? null,
                $data['sender_name'] ?? null,
                $data['sender_account'] ?? null,
                $status,
            ]);

            return formatResponse(true, ['id' => $this->db->lastInsertId()], 'Bank transaction recorded');
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Update a manual bank transaction, or mark it as reconciled.
     */
    public function updateBankTransaction($id, $data)
    {
        try {
            $id = (int) $id;

            if (!empty($data['reconciled'])) {
                // Only flip the reconciled flag. Do NOT set status='processed':
                // trg_bank_payment_processed fires on status='processed' with a
                // student_id and would credit the student fee balance a second time.
                $stmt = $this->db->prepare('UPDATE bank_transactions SET reconciled = 1, reconciled_at = NOW() WHERE id = ?');
                $stmt->execute([$id]);
                return formatResponse(true, ['id' => $id], 'Transaction reconciled');
            }

            $stmt = $this->db->prepare(
                'UPDATE bank_transactions
                    SET transaction_ref = ?, amount = ?, transaction_date = ?, bank_name = ?,
                        account_number = ?, narration = ?, sender_name = ?, sender_account = ?
                  WHERE id = ? AND source_type = "manual_entry"'
            );
            $stmt->execute([
                $data['reference'] ?? $data['transaction_ref'] ?? null,
                $data['amount'] ?? null,
                $data['date'] ?? $data['transaction_date'] ?? null,
                $data['bank_name'] ?? null,
                $data['account_number'] ?? null,
                $data['description'] ?? $data['narration'] ?? null,
                $data['sender_name'] ?? null,
                $data['sender_account'] ?? null,
                $id,
            ]);

            if ($stmt->rowCount() === 0) {
                return formatResponse(false, null, 'Transaction not found or not editable');
            }

            return formatResponse(true, ['id' => $id], 'Transaction updated');
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Delete a manual bank transaction entry.
     */
    public function deleteBankTransaction($id)
    {
        try {
            $id = (int) $id;
            $stmt = $this->db->prepare('DELETE FROM bank_transactions WHERE id = ? AND source_type = "manual_entry"');
            $stmt->execute([$id]);

            if ($stmt->rowCount() === 0) {
                return formatResponse(false, null, 'Transaction not found or not deletable');
            }

            return formatResponse(true, ['id' => $id], 'Transaction deleted');
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Get journal entries for a bank transaction.
     */
    public function getBankTransactionJournal($id)
    {
        try {
            $id = (int) $id;
            $stmt = $this->db->prepare(
                'SELECT jl.id, jl.journal_batch_id, jl.line_number, jl.description,
                        jl.debit_amount, jl.credit_amount, jl.entity_type, jl.entity_id,
                        ca.account_code, ca.account_name, jb.batch_number, jb.posted_at
                   FROM accounting_journal_lines jl
                   JOIN accounting_journal_batches jb ON jb.id = jl.journal_batch_id
                   JOIN chart_of_accounts ca ON ca.id = jl.chart_account_id
                   JOIN accounting_source_links sl ON sl.journal_batch_id = jb.id
                  WHERE sl.source_type = "bank_transaction" AND sl.source_id = ?
                  ORDER BY jl.line_number'
            );
            $stmt->execute([$id]);
            $lines = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            return formatResponse(true, ['journal' => $lines]);
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Activate a financial account (super admin only - auto-verified).
     */
    public function activateFinancialAccount(int $id, int $userId): array
    {
        try {
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT * FROM school_financial_accounts WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
            $account = $q->fetch(PDO::FETCH_ASSOC);
            if (!$account) throw new Exception('Financial account not found.');

            $u = $this->db->prepare("UPDATE school_financial_accounts SET status='active', verified_by=?, verified_at=NOW() WHERE id=?");
            $u->execute([$userId, $id]);

            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,before_state,after_state) VALUES(?,?,?,?,?,?)')
                ->execute([$userId, 'activated', 'school_financial_account', $id, json_encode($account), json_encode(['status' => 'active'])]);

            $this->db->commit();
            return formatResponse(true, ['id' => $id, 'status' => 'active'], 'Financial account activated.');
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->handleException($e);
        }
    }

    /**
     * Deactivate a financial account.
     */
    public function deactivateFinancialAccount(int $id, int $userId): array
    {
        try {
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT * FROM school_financial_accounts WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
            $account = $q->fetch(PDO::FETCH_ASSOC);
            if (!$account) throw new Exception('Financial account not found.');

            $u = $this->db->prepare("UPDATE school_financial_accounts SET status='suspended' WHERE id=?");
            $u->execute([$id]);

            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,before_state,after_state) VALUES(?,?,?,?,?,?)')
                ->execute([$userId, 'deactivated', 'school_financial_account', $id, json_encode($account), json_encode(['status' => 'suspended'])]);

            $this->db->commit();
            return formatResponse(true, ['id' => $id, 'status' => 'suspended'], 'Financial account deactivated.');
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->handleException($e);
        }
    }

    /**
     * Delete a financial account (only if no transactions exist).
     */
    public function deleteFinancialAccount(int $id, int $userId): array
    {
        try {
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT * FROM school_financial_accounts WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
            $account = $q->fetch(PDO::FETCH_ASSOC);
            if (!$account) throw new Exception('Financial account not found.');

            // Check for dependencies
            $deps = $this->db->prepare('SELECT COUNT(*) FROM payments WHERE financial_account_id=?');
            $deps->execute([$id]);
            if ((int)$deps->fetchColumn() > 0) throw new Exception('Cannot delete account with existing transactions.');

            $deps2 = $this->db->prepare('SELECT COUNT(*) FROM bank_transactions WHERE financial_account_id=?');
            $deps2->execute([$id]);
            if ((int)$deps2->fetchColumn() > 0) throw new Exception('Cannot delete account with existing bank transactions.');

            $deps3 = $this->db->prepare('SELECT COUNT(*) FROM payment_collection_routes WHERE financial_account_id=?');
            $deps3->execute([$id]);
            if ((int)$deps3->fetchColumn() > 0) throw new Exception('Cannot delete account with collection routes. Delete routes first.');

            $this->db->prepare('DELETE FROM school_financial_account_purposes WHERE financial_account_id=?')->execute([$id]);
            $this->db->prepare('DELETE FROM school_financial_account_channels WHERE financial_account_id=?')->execute([$id]);
            $this->db->prepare('DELETE FROM school_financial_account_permissions WHERE financial_account_id=?')->execute([$id]);
            $this->db->prepare('DELETE FROM school_financial_account_fee_display WHERE financial_account_id=?')->execute([$id]);
            $this->db->prepare('DELETE FROM school_financial_accounts WHERE id=?')->execute([$id]);

            $this->db->prepare('INSERT INTO accounting_audit_events(actor_user_id,action,entity_type,entity_id,before_state) VALUES(?,?,?,?,?)')
                ->execute([$userId, 'deleted', 'school_financial_account', $id, json_encode($account)]);

            $this->db->commit();
            return formatResponse(true, ['id' => $id], 'Financial account deleted.');
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->handleException($e);
        }
    }
}

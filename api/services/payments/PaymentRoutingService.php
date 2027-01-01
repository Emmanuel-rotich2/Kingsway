<?php
declare(strict_types=1);

namespace App\API\Services\payments;

use PDO;
use RuntimeException;
use App\API\Services\FinancialPostingCoordinator;
use App\API\Services\PhoneNumberNormalizer;
use App\API\Services\ReadReplicaService;

/** Resolves incoming money to fees or transport without guessing. */
class PaymentRoutingService
{
    private $db;
    private ReferenceNormalizer $normalizer;
    private FinancialPostingCoordinator $posting;

    public function __construct(PDO $db) { $this->db = $db; $this->normalizer = new ReferenceNormalizer(); $this->posting = new FinancialPostingCoordinator($db); }

    public function generateReference(string $purpose, int $studentId, ?int $transportIntentId = null, ?int $uniformSaleId = null): array
    {
        if (!in_array($purpose, ['fees','transport','uniforms'], true) || !$studentId) throw new RuntimeException('purpose and student_id are required');
        if ($purpose === 'transport' && !$transportIntentId) throw new RuntimeException('transport_intent_id is required for a transport payment reference');
        if ($purpose === 'uniforms' && !$uniformSaleId) throw new RuntimeException('uniform_sale_id is required for a uniform payment reference');
        $s=$this->db->prepare('SELECT admission_no FROM students WHERE id=? AND status IN ("active","enrolled")'); $s->execute([$studentId]); $admission=$s->fetchColumn();
        if (!$admission) throw new RuntimeException('Active student not found');
        // Fees are intentionally paid with the learner's bare admission
        // number (for example KPS1). Transport and uniforms are the only
        // purpose-prefixed parent-facing references.
        if ($purpose === 'fees') {
            return ['reference'=>(new ReferenceNormalizer())->reference((string)$admission),'purpose'=>'fees','student_id'=>$studentId,'expires_at'=>date('Y-m-d H:i:s',time()+2592000)];
        }
        $prefix=$purpose==='transport'?'TRN':'U'; $reference=$prefix.'-'.$admission.'-'.strtoupper(bin2hex(random_bytes(4)));
        $normalizedReference = $this->normalizer->reference($reference);
        $i=$this->db->prepare('INSERT INTO payment_routing_references (reference,normalized_reference,purpose,student_id,transport_intent_id,uniform_sale_id,expires_at) VALUES (?,?,?,?,?,?,DATE_ADD(NOW(), INTERVAL 30 DAY))'); $i->execute([$reference,$normalizedReference,$purpose,$studentId,$transportIntentId,$uniformSaleId]);
        return ['reference'=>$reference,'purpose'=>$purpose,'student_id'=>$studentId,'expires_at'=>date('Y-m-d H:i:s',time()+2592000)];
    }

    public function routeIncoming(string $providerCode, array $payload, string $providerTransactionId, float $amount, ?string $accountIdentifier = null, ?string $reference = null): array
    {
        if ($amount <= 0 || $providerTransactionId === '') throw new RuntimeException('Provider transaction ID and positive amount are required');
        $providerId=$this->providerId($providerCode); $accountIdentifier=$accountIdentifier ?: $this->extract($payload,['creditAccountIdentifier','ShortCode','BusinessShortCode','accountNumber','account_identifier','tillNumber']); $reference=$reference ?: $this->extract($payload,['BillRefNumber','customerReference','customer_reference','businessKey','invoiceNumber','invoice_number','accountReference','narration']);
        $rawReference=trim((string)$reference); $reference=$this->normalizer->reference($rawReference); $accountIdentifier=$this->normalizer->accountIdentifier($accountIdentifier);
        $routePurpose=$this->accountPurpose($providerId,$accountIdentifier);
        $referenceRow=$this->reference($rawReference);
        $referencePurpose=$referenceRow['purpose'] ?? $this->prefixPurpose($reference);
        if ($routePurpose && $referencePurpose && $routePurpose !== $referencePurpose) return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'conflict','Collection account and reference identify different ledgers',$payload);
        $purpose=$referencePurpose ?: $routePurpose;
        if (!$referenceRow && ($purpose === 'fees' || $purpose === null)) {
            // A collection account serving several purposes (the school holds
            // one Daraja paybill for fees, transport and uniforms) cannot
            // identify the ledger on its own, so a bare admission number
            // arrives with no purpose at all. Admission numbers are reusable
            // parent-facing references, so a match on an active learner is a
            // fee payment — the same reading the legacy bank and Buni paths
            // give it. FEE-<admission> is the explicit alias of the same
            // reading. A reference that matches no learner keeps no purpose
            // and is rejected below rather than misallocated.
            $admissionLookup = $rawReference;
            if ($purpose === 'fees' && preg_match('/^FEE-(.+)$/i', $reference, $feeMatch)) {
                $admissionLookup = trim((string) $feeMatch[1]);
            }
            $student=$this->db->prepare('SELECT id FROM students WHERE admission_no=? AND status IN ("active","enrolled") LIMIT 1');
            $student->execute([$admissionLookup]);
            $studentId=(int)$student->fetchColumn();
            if ($studentId) { $purpose='fees'; $referenceRow=['id'=>0,'student_id'=>$studentId,'purpose'=>'fees']; }
        }
        if (!$purpose || !$referenceRow) {
            // Separate transport collection accounts may use the student's
            // admission number as the customer reference. Host-to-host cash
            // deposits credit that account directly; the IPN then carries the
            // settlement account and the bare admission number. Same-account
            // routing still requires an explicit TRN/T- reference.
            if ($purpose === 'transport') {
                $admission = '';
                if (preg_match('/^TRN-(.+)$/i', $reference, $transportMatch)) {
                    // T-<admission> is a parent-facing alias. ReferenceNormalizer
                    // has already canonicalized it to TRN-<admission>.
                    $admission = trim((string) $transportMatch[1]);
                } elseif ($routePurpose === 'transport') {
                    $admission = $rawReference;
                }
                if ($admission !== '') {
                    $s=$this->db->prepare('SELECT id FROM students WHERE admission_no=? AND status IN ("active","enrolled") LIMIT 1'); $s->execute([$admission]); $studentId=(int)$s->fetchColumn();
                    if ($studentId) {
                        $dup=$this->db->prepare("SELECT id FROM transport_entitlement_payments WHERE provider_reference=? LIMIT 1");
                        $dup->execute([$providerTransactionId]);
                        if ($dup->fetchColumn()) {
                            return ['status'=>'processed','purpose'=>'transport','student_id'=>$studentId,'reference'=>$reference,'provider_transaction_id'=>$providerTransactionId,'duplicate'=>true];
                        }
                        $e=$this->db->prepare("SELECT e.id, e.amount_due, COALESCE((SELECT SUM(a.amount) FROM transport_entitlement_payment_allocations a JOIN transport_entitlement_payments p ON p.id=a.payment_id AND p.payment_status='confirmed' WHERE a.entitlement_id=e.id),0) AS paid FROM " . ReadReplicaService::qualifiedRef("student_transport_entitlements") . " e JOIN transport_entitlement_periods p ON p.id=e.period_id WHERE e.student_id=? AND e.entitlement_status='active' AND p.period_start<=CURDATE() AND p.period_end>=CURDATE() ORDER BY DATEDIFF(p.period_end,p.period_start) ASC,e.id DESC LIMIT 1"); $e->execute([$studentId]); $ent=$e->fetch(PDO::FETCH_ASSOC);
                        $entitlementId=(int)($ent['id'] ?? 0);
                        $remaining = $ent ? max(0, (float)$ent['amount_due'] - (float)$ent['paid']) : 0;
                        $financialAccountId = $this->accountFinancialId($providerId, $accountIdentifier, 'transport');
                        if ($entitlementId && $financialAccountId) {
                            if ($amount > $remaining + 0.01) {
                                return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'transport','Transport payment exceeds the active entitlement balance',$payload);
                            }
                            try {
                                if ((new TransportPaymentService($this->db))->reconcileEntitlement($entitlementId,$studentId,$amount,$providerCode,$providerTransactionId,$financialAccountId)) {
                                    return ['status'=>'processed','purpose'=>'transport','student_id'=>$studentId,'reference'=>$reference,'provider_transaction_id'=>$providerTransactionId];
                                }
                            } catch (\Throwable $error) {
                                return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'transport',$error->getMessage(),$payload);
                            }
                        }
                        if (!$entitlementId) {
                            return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'transport','No active transport entitlement for this learner',$payload);
                        }
                        if (!$financialAccountId) {
                            return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'transport','Transport collection account is not mapped to a financial ledger account',$payload);
                        }
                    }
                }
            }
            return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,$purpose ?: 'unknown',$rawReference ? 'Reference is not registered' : 'Payment has no routable reference or account',$payload);
        }
        $channelCode = $this->channelCode($providerCode, $payload);
        if (!$this->routeAllowsChannel($providerId, $accountIdentifier, $purpose, $channelCode)) {
            return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,$purpose,'This collection route does not allow the payment channel '.$channelCode,$payload);
        }
        if ($routePurpose && $routePurpose !== $purpose) return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'conflict','Routing conflict',$payload);
        $feePaymentId=null;
        if ($purpose==='transport') {
            try {
                $ok=(new TransportPaymentService($this->db))->reconcileIntentReference($reference,$amount,$providerCode,$providerTransactionId);
            } catch (\Throwable $error) {
                return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'transport',$error->getMessage(),$payload);
            }
            if (!$ok) return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'transport','Transport reference has no active payment intent',$payload);
        } elseif ($purpose==='uniforms') {
            try {
                $ok=(new UniformPaymentService($this->db))->reconcileReference($reference,$amount,$providerCode,$providerTransactionId,$this->accountFinancialId($providerId,$accountIdentifier,'uniforms'));
            } catch (\Throwable $error) {
                return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'uniforms',$error->getMessage(),$payload);
            }
            if (!$ok) return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'uniforms','Uniform reference has no active sale/payment intent',$payload);
        } else {
            $financialAccountId=$this->accountFinancialId($providerId,$accountIdentifier,'fees');
            if (!$financialAccountId) return $this->unmatched($providerId,$providerTransactionId,$accountIdentifier,$amount,$rawReference,$reference,'fees','Fees collection account is not mapped to a financial ledger account',$payload);
            $feePaymentId=$this->recordFee($referenceRow['student_id'],$amount,$providerCode,$reference,$providerTransactionId,$payload,$financialAccountId);
            if (!empty($feePaymentId)) {
                // The provider transaction id and the payer contact are the
                // only facts a parent can present later; keep them indexed on
                // the payment row rather than in the free-text notes.
                $this->persistPaymentTraceability($feePaymentId,$providerTransactionId,$payload);
            }
        }
        if (!empty($referenceRow['id'])) {
            $this->db->prepare("UPDATE payment_routing_references SET status='consumed' WHERE id=? AND status='active'")->execute([(int)$referenceRow['id']]);
        }
        $this->announceFamilyPayment((int)$referenceRow['student_id'], $purpose);
        if (!empty($feePaymentId)) {
            // Queue the parent receipt only after the fee ledger has been
            // credited, so term/annual balances are post-payment.
            //
            // The channel decides who is told, not the provider: a prompt
            // (safaricom_stk / kcb_buni_ipn / payhero_stk) debited one line so
            // that line gets the receipt, while a deposit, Lipa Karo or a
            // cheque goes to the household's contacts on record.
            $railChannel = (string)($this->extract($payload, ['channel', 'rail_channel', 'payment_channel']) ?: $providerCode);
            (new FeePaymentReceiptNotifier($this->db))->notify(
                (int)$referenceRow['student_id'],
                $amount,
                $reference,
                $railChannel,
                $providerTransactionId,
                $this->extract($payload,['MSISDN','phone_number','payerPhone','phone','mobile'])
            );
        }
        return ['status'=>'processed','purpose'=>$purpose,'student_id'=>(int)$referenceRow['student_id'],'reference'=>$reference,'provider_transaction_id'=>$providerTransactionId];
    }

    /**
     * Tell the payer's family in real time that money landed: a
     * family:<studentId>-scoped descriptor so the parent portal's fee view
     * refreshes live for the guardian. Descriptor-only (no amount, no payer
     * identity — PHP re-authorizes any follow-up fetch); fire-and-forget so a
     * realtime outage can never disturb the money path. Staff finance
     * dashboards are informed separately through the finance-scoped
     * PAYMENT_ALERT published by FinancialPostingCoordinator.
     */
    private function announceFamilyPayment(int $studentId, string $purpose): void
    {
        if ($studentId < 1) return;
        try {
            \App\API\Services\RealtimeGatewayPublisher::publish('DATA_CHANGED', 'family:' . $studentId, [
                'domain' => 'finance',
                'action' => 'payment_posted',
                'method' => $purpose,
                'targets' => ['fees', 'payments', 'finance'],
            ]);
        } catch (\Throwable $error) {
            \App\API\Includes\FileLogger::write('realtime', [
                'event' => 'gateway.family_payment_alert_failed',
                'exception' => get_class($error),
            ]);
        }
    }

    /**
     * Record a received payment that has no automatic ledger (payroll recovery,
     * department income, unresolvable cheques) in the shared unmatched queue so
     * finance allocates it from the unmatched-payments screen. Money that
     * arrived is never dropped; a replayed notification updates the same case
     * (uq_unmatched_provider_tx).
     */
    public function holdUnmatched(string $providerCode, array $payload, string $providerTransactionId, float $amount, ?string $accountIdentifier, string $rawReference, string $reason): array
    {
        if ($amount <= 0) throw new RuntimeException('A positive amount is required');
        $providerId = $this->providerId($providerCode);
        $tx = trim($providerTransactionId) !== ''
            ? trim($providerTransactionId)
            : 'BANK-' . $rawReference . '-' . number_format($amount, 2, '.', '') . '-' . sha1(json_encode($payload) ?: '');
        return $this->unmatched(
            $providerId,
            $tx,
            $this->normalizer->accountIdentifier((string) $accountIdentifier),
            $amount,
            $rawReference,
            $this->normalizer->reference($rawReference),
            'unknown',
            $reason,
            $payload
        );
    }

    public function listRoutes(): array { return $this->db->query("SELECT r.*,p.code provider_code,sa.account_name settlement_account_name,sa.account_identifier settlement_account_identifier,(SELECT GROUP_CONCAT(DISTINCT fc.code ORDER BY fc.code SEPARATOR ',') FROM " . ReadReplicaService::qualifiedRef("payment_collection_route_channels") . " rch JOIN financial_channels fc ON fc.id=rch.channel_id WHERE rch.route_id=r.id) route_channels FROM " . ReadReplicaService::qualifiedRef("payment_collection_routes") . " r JOIN payment_providers p ON p.id=r.provider_id LEFT JOIN " . ReadReplicaService::qualifiedRef("school_financial_accounts") . " sa ON sa.id=COALESCE(r.settlement_financial_account_id,r.financial_account_id) WHERE r.active=1 ORDER BY p.code,r.account_identifier,r.purpose")->fetchAll(PDO::FETCH_ASSOC); }

    public function isConfiguredAccount(string $providerCode, ?string $account): bool
    {
        if (!$account) return false;
        return $this->matchRoute($this->providerId($providerCode), $this->normalizer->accountIdentifier($account)) !== null;
    }

    /**
     * Buni collection point that accepts IPN credits for one purpose.
     * Till notifications do not name the credited account, so the payer
     * reference selects fees or transport and this point supplies the ledger.
     */
    public function collectionPointForPurpose(string $providerCode, string $purpose): ?string
    {
        if (!in_array($purpose, ['fees', 'transport', 'uniforms'], true)) {
            return null;
        }
        $providerId = $this->providerId($providerCode);
        $routes = ReadReplicaService::qualifiedRef('payment_collection_routes');
        $stmt = $this->db->prepare(
            "SELECT account_identifier FROM {$routes}
              WHERE active=1 AND provider_id=? AND purpose=? AND collection_product='buni'
              ORDER BY priority ASC, id ASC LIMIT 1"
        );
        $stmt->execute([$providerId, $purpose]);
        $identifier = $stmt->fetchColumn();

        return $identifier !== false && $identifier !== null && $identifier !== '' ? (string) $identifier : null;
    }

    /**
     * Read-only validation resolution: which ledger should a payment for this
     * reference be credited to, and does it resolve to a known learner?
     *
     * Provider validation callbacks (KCB Buni IPN /ipn/1.0.0/validation) are
     * PRE-AUTHORISATION: the provider asks whether to accept the money before
     * the customer has paid. Answering must never create a ledger entry, so
     * this mirrors routeIncoming()'s resolution without any of its posting,
     * reference consumption, or family/receipt side effects.
     *
     * @return array{ok:bool,purpose:?string,student_id:int,student_name:string,financial_account_id:?int,reason:string}
     */
    public function resolveReference(string $providerCode, ?string $reference, ?string $accountIdentifier = null): array
    {
        $rawReference = trim((string) $reference);
        $reference = $this->normalizer->reference($rawReference);
        $accountIdentifier = $this->normalizer->accountIdentifier((string) $accountIdentifier);
        $providerId = $this->providerId($providerCode);

        $routePurpose = $this->accountPurpose($providerId, $accountIdentifier);
        $referenceRow = $this->reference($rawReference);
        $referencePurpose = $referenceRow['purpose'] ?? $this->prefixPurpose($reference);

        // Resolve the purpose first (same order as routeIncoming): a bare
        // admission number carries no prefix, so the collection account's
        // purpose is what identifies it as a fees bill.
        $purpose = $referencePurpose ?: $routePurpose;

        $studentId = (int) ($referenceRow['student_id'] ?? 0);
        if ($studentId <= 0 && !$referenceRow && ($purpose === 'fees' || $purpose === null)) {
            // A collection account shared by several purposes cannot identify
            // the ledger by itself, so an admission-number reference falls
            // through with no purpose. Admission numbers are reusable
            // parent-facing references: when one resolves to an active learner
            // it is a fee payment, the same reading the legacy bank and Buni
            // paths give it.
            $s = $this->db->prepare('SELECT id FROM students WHERE admission_no=? AND status IN ("active","enrolled") LIMIT 1');
            $s->execute([$rawReference]);
            $studentId = (int) $s->fetchColumn();
            if ($studentId > 0 && $purpose === null) {
                $purpose = 'fees';
            }
        }
        if ($studentId <= 0 && !$referenceRow && $purpose === 'transport') {
            // Host-to-host deposits and T-/TRN- liquid-money references both
            // identify the learner by admission number on a transport account.
            $admission = $rawReference;
            if (preg_match('/^TRN-(.+)$/i', $reference, $transportMatch)) {
                $admission = trim((string) $transportMatch[1]);
            }
            $s = $this->db->prepare('SELECT id FROM students WHERE admission_no=? AND status IN ("active","enrolled") LIMIT 1');
            $s->execute([$admission]);
            $studentId = (int) $s->fetchColumn();
        }

        if ($purpose === null && $studentId > 0) {
            $purpose = 'fees';
        }
        $reason = '';
        if ($purpose === null) {
            $reason = 'Reference does not resolve to a known payment purpose';
        } elseif ($studentId <= 0) {
            $reason = 'Reference is not registered';
        } elseif ($routePurpose !== null && $referencePurpose !== null && $routePurpose !== $referencePurpose) {
            $reason = 'Collection account and reference identify different ledgers';
        }

        $financialAccountId = $purpose !== null
            ? $this->accountFinancialId($providerId, $accountIdentifier, $purpose)
            : null;

        // Destination account for the provider to credit: prefer the route's
        // settlement school account, then the route identifier itself, then
        // any active collection point for this purpose. Never invent one from
        // environment variables.
        $collectionAccountIdentifier = null;
        if ($purpose !== null) {
            if ($accountIdentifier !== '') {
                $matched = $this->matchRoute($providerId, $accountIdentifier, $purpose);
                $collectionAccountIdentifier = $matched['destination'] ?? null;
            }
            if (!$collectionAccountIdentifier) {
                $c = $this->db->prepare(
                    'SELECT COALESCE(settlement_financial_account_id, financial_account_id) AS financial_account_id, account_identifier
                     FROM ' . ReadReplicaService::qualifiedRef('payment_collection_routes') . '
                     WHERE provider_id=? AND active=1 AND purpose=?
                     ORDER BY priority ASC, id ASC LIMIT 1'
                );
                $c->execute([$providerId, $purpose]);
                $route = $c->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($route) {
                    $collectionAccountIdentifier = $this->accountIdentifierFor((int) $route['financial_account_id'])
                        ?: (string) $route['account_identifier'];
                }
            }
        }

        $studentName = '';
        if ($studentId > 0) {
            $n = $this->db->prepare("SELECT CONCAT(COALESCE(p.first_name,''),' ',COALESCE(p.last_name,'')) FROM students s LEFT JOIN persons p ON p.id=s.person_id WHERE s.id=? LIMIT 1");
            $n->execute([$studentId]);
            $studentName = trim((string) $n->fetchColumn());
        }

        return [
            'ok' => $reason === '',
            'purpose' => $purpose,
            'student_id' => $studentId,
            'student_name' => $studentName,
            'financial_account_id' => $financialAccountId,
            'collection_account_identifier' => $collectionAccountIdentifier !== null ? (string) $collectionAccountIdentifier : null,
            'reason' => $reason,
        ];
    }

    public function saveRoute(array $data): array
    {
        $routeId=(int)($data['id']??0); $financialAccountId=(int)($data['financial_account_id']??0); $purpose=(string)($data['purpose']??'');
        if ($financialAccountId<=0 || !in_array($purpose,['fees','transport','uniforms'],true)) throw new RuntimeException('An existing school account and one incoming purpose are required.');
        $account=$this->db->prepare('SELECT a.account_identifier,a.normalized_account_identifier,a.provider_id,a.settlement_financial_account_id,p.code provider_code FROM ' . ReadReplicaService::masterRef('school_financial_accounts') . ' a LEFT JOIN payment_providers p ON p.id=a.provider_id WHERE a.id=? LIMIT 1'); $account->execute([$financialAccountId]); $accountRow=$account->fetch(PDO::FETCH_ASSOC);
        if (!$accountRow) throw new RuntimeException('Selected school account was not found.');
        $code=(string)($data['provider_code']??$accountRow['provider_code']??''); $accountIdentifier=trim((string)($data['account_identifier']??$accountRow['account_identifier']??'')); $displayName=trim((string)($data['display_name']??'')); $prefix=trim((string)($data['reference_prefix']??($purpose==='transport'?'TRN':($purpose==='uniforms'?'U':'FEE'))));
        if (!$code || $accountIdentifier==='' || $prefix==='') throw new RuntimeException('Provider, collection identifier and reference prefix are required.');
        $pid=$this->providerId($code); $normalized=$this->normalizer->accountIdentifier($accountIdentifier); $settlement=(int)($data['settlement_financial_account_id']??$accountRow['settlement_financial_account_id']??$financialAccountId); $product=(string)($data['collection_product']??'bank_collection'); $policy=(string)($data['reference_policy']??($purpose==='fees' || ($purpose==='transport' && (($data['collection_product']??'bank_collection')==='bank_collection'))?'admission_no':($purpose==='transport'?'transport_reference':'uniform_reference')));
        $priority=max(0,(int)($data['priority']??100));
        if (in_array($product,['paybill','till','buni'],true) && $settlement<=0) throw new RuntimeException('A Paybill, Till or Buni point must have a settlement school account.');
        $this->db->beginTransaction();
        try {
            if ($routeId) {
                $q=$this->db->prepare('UPDATE payment_collection_routes SET provider_id=?,display_name=?,show_on_fee_structure=?,display_order=?,display_title=?,display_reference_label=?,display_reference_value=?,display_instructions=?,display_updated_by=?,financial_account_id=?,settlement_financial_account_id=?,account_identifier=?,normalized_account_identifier=?,collection_product=?,reference_policy=?,reference_label=?,purpose=?,reference_prefix=?,priority=?,active=1 WHERE id=?');
                $q->execute([$pid,$displayName?:null,!empty($data['show_on_fee_structure'])?1:0,max(0,(int)($data['display_order']??0)),trim((string)($data['display_title']??''))?:null,trim((string)($data['display_reference_label']??''))?:null,trim((string)($data['display_reference_value']??''))?:null,trim((string)($data['display_instructions']??''))?:null,(int)($data['updated_by']??0)?:null,$financialAccountId,$settlement,$accountIdentifier,$normalized,$product,$policy,trim((string)($data['reference_label']??''))?:null,$purpose,$prefix,$priority,$routeId]);
                $exists=$this->db->prepare('SELECT 1 FROM payment_collection_routes WHERE id=?'); $exists->execute([$routeId]); if (!$exists->fetchColumn()) throw new RuntimeException('Collection route not found.');
            } else {
                $q=$this->db->prepare('SELECT id FROM payment_collection_routes WHERE provider_id=? AND normalized_account_identifier=? AND purpose=? LIMIT 1'); $q->execute([$pid,$normalized,$purpose]); $routeId=(int)$q->fetchColumn();
                if ($routeId) { $data['id']=$routeId; $this->db->commit(); return $this->saveRoute($data); }
                $q=$this->db->prepare('INSERT INTO payment_collection_routes (provider_id,display_name,show_on_fee_structure,display_order,display_title,display_reference_label,display_reference_value,display_instructions,display_updated_by,financial_account_id,settlement_financial_account_id,account_identifier,normalized_account_identifier,collection_product,reference_policy,reference_label,purpose,reference_prefix,priority) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $q->execute([$pid,$displayName?:null,!empty($data['show_on_fee_structure'])?1:0,max(0,(int)($data['display_order']??0)),trim((string)($data['display_title']??''))?:null,trim((string)($data['display_reference_label']??''))?:null,trim((string)($data['display_reference_value']??''))?:null,trim((string)($data['display_instructions']??''))?:null,(int)($data['updated_by']??0)?:null,$financialAccountId,$settlement,$accountIdentifier,$normalized,$product,$policy,trim((string)($data['reference_label']??''))?:null,$purpose,$prefix,$priority]); $routeId=(int)$this->db->lastInsertId();
            }
            $this->db->prepare('DELETE FROM payment_collection_route_channels WHERE route_id=?')->execute([$routeId]);
            $channels=(array)($data['channels']??[]); if (!$channels) { $q=$this->db->prepare('SELECT c.code FROM ' . ReadReplicaService::masterRef('school_financial_account_channels') . ' ac JOIN financial_channels c ON c.id=ac.channel_id WHERE ac.financial_account_id=?'); $q->execute([$financialAccountId]); $channels=$q->fetchAll(PDO::FETCH_COLUMN); }
            if ($purpose==='fees') $channels=array_values(array_diff($channels,['cash']));
            $insert=$this->db->prepare('INSERT INTO payment_collection_route_channels(route_id,channel_id) SELECT ?,id FROM financial_channels WHERE code=?'); foreach (array_unique($channels) as $channel) $insert->execute([$routeId,$channel]);
            $this->db->commit(); return ['id'=>$routeId,'display_name'=>$displayName,'provider_code'=>$code,'financial_account_id'=>$financialAccountId,'account_identifier'=>$accountIdentifier,'purpose'=>$purpose,'collection_product'=>$product,'reference_policy'=>$policy,'priority'=>$priority,'route_channels'=>implode(',',array_unique($channels))];
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public function updateRoute(int $id, array $data): array { if ($id<=0) throw new RuntimeException('Collection route ID is required.'); $data['id']=$id; return $this->saveRoute($data); }
    public function deleteRoute(int $id): array { if ($id<=0) throw new RuntimeException('Collection route ID is required.'); $s=$this->db->prepare("UPDATE payment_collection_routes SET active=0 WHERE id=? AND active=1"); $s->execute([$id]); if (!$s->rowCount()) throw new RuntimeException('Collection route not found or already inactive.'); return ['id'=>$id,'status'=>'inactive']; }

    /**
     * List unallocated payments for the reconciliation queue.
     *
     * A blank status means "every case", so a payment that was already
     * allocated stays visible with who allocated it and when — an operator
     * answering a parent's "where did my money go" needs the history, not just
     * the live queue. An unrecognised status is inferred to mean the default
     * queue rather than silently returning nothing.
     */
    public function listUnmatchedCases(array $filters=[]): array
    {
        $base = 'SELECT u.*,p.code provider_code FROM '
            . ReadReplicaService::qualifiedRef('payment_unmatched_cases')
            . ' u JOIN payment_providers p ON p.id=u.provider_id';
        $order = ' ORDER BY u.created_at DESC LIMIT 300';

        $status = trim((string) ($filters['status'] ?? 'unmatched'));
        $params = [];
        if ($status === '') {
            $sql = $base . $order;
        } elseif (in_array($status, ['unmatched', 'resolved', 'rejected'], true)) {
            $sql = $base . ' WHERE u.status=?' . $order;
            $params[] = $status;
        } else {
            $sql = $base . ' WHERE u.status="unmatched"' . $order;
        }

        $s = $this->db->prepare($sql);
        $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public function resolveCase(int $id, array $data, int $userId): array
    {
        $purpose=(string)($data['purpose']??''); $studentId=(int)($data['student_id']??0); $feePaymentId=null; $feeCase=null; $this->db->beginTransaction();
        try {
            $s=$this->db->prepare(
                "SELECT u.*, p.code AS provider_code
                 FROM payment_unmatched_cases u
                 LEFT JOIN payment_providers p ON p.id = u.provider_id
                 WHERE u.id=? AND u.status='unmatched' FOR UPDATE"
            );
            $s->execute([$id]);
            $c=$s->fetch(PDO::FETCH_ASSOC);
            if (!$c) throw new RuntimeException('Unmatched payment case not found');
            $providerCode = ProviderCodes::canonical((string) ($c['provider_code'] ?? 'generic_bank')) ?: 'generic_bank';
            $financialAccountId=(int)($data['financial_account_id']??0);
            if ($financialAccountId <= 0) throw new RuntimeException('financial_account_id is required');
            $accountCheck=$this->db->prepare("SELECT id FROM school_financial_accounts WHERE id=? AND status='active' LIMIT 1");
            $accountCheck->execute([$financialAccountId]);
            if (!$accountCheck->fetchColumn()) throw new RuntimeException('Selected school account was not found or is inactive.');
            if ($purpose==='fees') {
                if (!$studentId) throw new RuntimeException('student_id and financial_account_id are required');
                $providerTransactionId=(string)($c['provider_transaction_id'] ?: ('UNMATCHED-'.$id));
                $feePaymentId=$this->recordFee($studentId,(float)$c['amount'],$providerCode,$c['reference_value'] ?: '',$providerTransactionId,json_decode($c['raw_payload'],true)?:[],$financialAccountId);
                $feeCase=$c;
                $feeCase['provider_code']=$providerCode;
            }
            elseif ($purpose==='transport') {
                $entitlement=(int)($data['entitlement_id']??0);
                if (!$studentId||!$entitlement) throw new RuntimeException('student_id, entitlement_id and financial_account_id are required');
                (new TransportPaymentService($this->db))->reconcileEntitlement($entitlement,$studentId,(float)$c['amount'],$providerCode,$c['provider_transaction_id'] ?: ('UNMATCHED-'.$id),$financialAccountId);
            }
            elseif ($purpose==='uniforms') {
                $saleId=(int)($data['uniform_sale_id']??0);
                $orderId=(int)($data['uniform_catalog_order_id']??$data['order_id']??0);
                if (!$saleId && !$orderId) throw new RuntimeException('uniform_sale_id or uniform_catalog_order_id and financial_account_id are required');
                if ($orderId) {
                    $ok=(new UniformPaymentService($this->db))->reconcileReference(
                        (string)($c['normalized_reference'] ?: $c['reference_value'] ?: ('UC-ORDER-'.$orderId)),
                        (float)$c['amount'],
                        $providerCode,
                        (string)($c['provider_transaction_id'] ?: ('UNMATCHED-'.$id)),
                        $financialAccountId
                    );
                    if (!$ok) throw new RuntimeException('Uniform catalogue order could not be confirmed from this unmatched payment.');
                } else {
                    (new UniformPaymentService($this->db))->recordManualSale($saleId,(float)$c['amount'],$c['provider_transaction_id'] ?: ('UNMATCHED-'.$id),$userId,$financialAccountId);
                }
            }
            else throw new RuntimeException('purpose must be fees, transport or uniforms');
            $this->db->prepare("UPDATE payment_unmatched_cases SET status='resolved',purpose_candidate=?,resolved_student_id=?,resolved_by=?,resolved_at=NOW() WHERE id=?")->execute([$purpose,$studentId ?: null,$userId,$id]); $this->db->commit();
            if ($feePaymentId && $feeCase) {
                (new FeePaymentReceiptNotifier($this->db))->notify(
                    $studentId,
                    (float)$feeCase['amount'],
                    (string)($feeCase['reference_value'] ?: ''),
                    (string)($feeCase['provider_code'] ?: 'generic_bank'),
                    (string)($feeCase['provider_transaction_id'] ?: '')
                );
            }
            return ['id'=>$id,'status'=>'resolved','purpose'=>$purpose,'student_id'=>$studentId];
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    /**
     * Persist the provider transaction id and the payer contact on the payment.
     *
     * A parent who disputes a payment presents an M-Pesa/Safaricom message:
     * the provider transaction id and the sending number. Before these
     * columns existed the id survived only inside the free-text `notes`
     * (a full-table LIKE scan) and the paying number was not stored at all.
     *
     * @param array<string,mixed> $payload provider callback payload
     */
    private function persistPaymentTraceability(int $paymentId,string $providerTransactionId,array $payload): void
    {
        try {
            $phone=$this->extract($payload,['MSISDN','phone_number','phoneNumber','payerPhone','payer_phone','phone','mobile']);
            $phone=$phone!==null && $phone!=='' ? PhoneNumberNormalizer::normalize((string)$phone) : null;
            $name=$this->extract($payload,['payerName','payer_name','customerName','customer_name','senderName','sender_name','name']);
            $name=$name!==null && trim((string)$name)!=='' ? trim((string)$name) : null;
            if ($providerTransactionId==='' && $phone===null && $name===null) return;
            $this->db->prepare('UPDATE payments SET provider_transaction_id=COALESCE(?,provider_transaction_id),payer_phone=COALESCE(?,payer_phone),payer_name=COALESCE(?,payer_name) WHERE id=?')
                ->execute([$providerTransactionId!==''?$providerTransactionId:null,$phone,$name,$paymentId]);
        } catch (\Throwable $e) {
            // Never fail a posted payment for audit metadata.
            \App\API\Services\Logger::legacyError('[PaymentRoutingService] payment traceability update failed: '.$e->getMessage());
        }
    }

    private function recordFee(int $studentId,float $amount,string $provider,string $reference,string $providerTransactionId,array $payload,int $financialAccountId): ?int
    {
        $reference = $this->normalizer->reference($reference);
        // Admission numbers are reusable parent-facing references, not
        // idempotency keys. Use the provider transaction identity so the same
        // learner can make multiple legitimate fee payments. Canonicalise the
        // provider code so aliases (mpesa / safaricom_daraja) share one hash.
        $provider = ProviderCodes::canonical($provider) ?: $provider;
        $receiptNo = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $provider), 0, 8)) . '-' . strtoupper(substr(hash('sha256', $provider . '|' . $providerTransactionId), 0, 16));
        $existing = $this->db->prepare('SELECT id FROM payments WHERE receipt_no=? LIMIT 1');
        $existing->execute([$receiptNo]);
        if ($existing->fetchColumn()) {
            $findExisting = $this->db->prepare('SELECT id FROM payments WHERE receipt_no=? ORDER BY id DESC LIMIT 1');
            $findExisting->execute([$receiptNo]);
            $pid = (int)$findExisting->fetchColumn();
            if ($pid > 0) {
                try {
                    $this->db->prepare("UPDATE payments SET financial_account_id=COALESCE(financial_account_id,?),payment_purpose=COALESCE(NULLIF(payment_purpose,''),?) WHERE id=?")->execute([$financialAccountId,'fees',$pid]);
                } catch (\Throwable $e) {}
                try {
                    $this->posting->postIncoming('payment',$pid,$financialAccountId,'fees',(string)$amount,0,$reference);
                } catch (\Throwable $e) {
                    // Idempotent: already posted or handled elsewhere
                }
                return $pid;
            }
            return null;
        }

        $owns = !$this->db->inTransaction();
        if ($owns) { $this->db->beginTransaction(); }
        try {
            // student_parents is a 4NF junction table with a composite key;
            // there is intentionally no surrogate id column to order by.
            $p=$this->db->prepare('SELECT parent_id FROM student_parents WHERE student_id=? ORDER BY is_primary_contact DESC,parent_id ASC LIMIT 1'); $p->execute([$studentId]); $parent=$p->fetchColumn() ?: null;
            // A KCB M-Pesa Express prompt is M-Pesa money on a bank provider.
            $method=in_array($this->extract($payload,['payment_method']),['mpesa','bank_transfer'],true) ? $this->extract($payload,['payment_method']) : (in_array(ProviderCodes::canonical($provider),['safaricom_daraja','payhero'],true)?'mpesa':'bank_transfer');
            $sp=$this->db->prepare('CALL sp_process_student_payment(?,?,?,?,?,?,?,?,?)'); $sp->execute([$studentId,$parent,$amount,$method,$reference,$receiptNo,1,date('Y-m-d H:i:s'),'Provider transaction '.$providerTransactionId.' confirmed; routed incoming payment: '.json_encode($payload)]); $sp->closeCursor();
            $find=$this->db->prepare('SELECT id FROM payments WHERE receipt_no=? ORDER BY id DESC LIMIT 1'); $find->execute([$receiptNo]); $paymentId=(int)$find->fetchColumn();
            if (!$paymentId) throw new RuntimeException('Fee payment procedure did not create a payment record.');
            $this->db->prepare('UPDATE payments SET financial_account_id=?,payment_purpose=? WHERE id=?')->execute([$financialAccountId,'fees',$paymentId]);
            $this->posting->postIncoming('payment',$paymentId,$financialAccountId,'fees',(string)$amount,0,$reference);
            if ($owns) { $this->db->commit(); }
            return $paymentId;
        } catch (\Throwable $e) {
            if ($owns && $this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function providerId(string $code): int { $code = ProviderCodes::canonical($code); $env = defined('APP_ENV') ? (string)constant('APP_ENV') : 'sandbox'; $s=$this->db->prepare('SELECT id FROM payment_providers WHERE code=? AND active=1 ORDER BY environment=IF(?="production", "production", "sandbox") DESC,id LIMIT 1'); $s->execute([$code,$env]); $id=$s->fetchColumn(); if (!$id) { $s2=$this->db->prepare('SELECT id FROM payment_providers WHERE code=? AND active=1 ORDER BY id LIMIT 1'); $s2->execute([$code]); $id=$s2->fetchColumn(); } if (!$id) throw new RuntimeException('Payment provider is not configured: '.$code); return (int)$id; }
    private function accountPurpose(int $providerId,string $account): ?string
    {
        $matched = $this->matchRoute($providerId, $account);
        return $matched['purpose'] ?? null;
    }

    /**
     * Match a collection point or the school settlement account that a
     * host-to-host deposit actually credits. KCB validation may identify the
     * biller with organizationReference; the later IPN carries
     * creditAccountIdentifier, which can be either the collection point or
     * the credited school account.
     *
     * @return array{id:int,purpose:string,financial_account_id:int,destination:string,normalized_account_identifier:string}|null
     */
    private function matchRoute(int $providerId, string $account, ?string $purpose = null): ?array
    {
        if ($account === '') {
            return null;
        }
        $routes = ReadReplicaService::qualifiedRef('payment_collection_routes');
        $sql = "SELECT id, purpose,
                       COALESCE(settlement_financial_account_id, financial_account_id) AS financial_account_id,
                       account_identifier, normalized_account_identifier
                FROM {$routes}
                WHERE active=1 AND normalized_account_identifier=?";
        $params = [$account];
        if ($this->providerCode($providerId) !== 'generic_bank') {
            $sql .= ' AND provider_id=?';
            $params[] = $providerId;
        }
        if ($purpose !== null) {
            $sql .= ' AND purpose=?';
            $params[] = $purpose;
        }
        $sql .= ' ORDER BY priority ASC, id ASC';
        $s = $this->db->prepare($sql);
        $s->execute($params);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            $accountId = $this->financialAccountIdByIdentifier($account);
            if ($accountId) {
                $sql = "SELECT id, purpose,
                               COALESCE(settlement_financial_account_id, financial_account_id) AS financial_account_id,
                               account_identifier, normalized_account_identifier
                        FROM {$routes}
                        WHERE active=1
                          AND (settlement_financial_account_id=? OR financial_account_id=?)";
                $params = [$accountId, $accountId];
                if ($this->providerCode($providerId) !== 'generic_bank') {
                    $sql .= ' AND provider_id=?';
                    $params[] = $providerId;
                }
                if ($purpose !== null) {
                    $sql .= ' AND purpose=?';
                    $params[] = $purpose;
                }
                $sql .= ' ORDER BY priority ASC, id ASC';
                $s = $this->db->prepare($sql);
                $s->execute($params);
                $rows = $s->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        if ($rows === []) {
            return null;
        }
        $purposes = array_values(array_unique(array_map(static fn(array $row): string => (string) $row['purpose'], $rows)));
        if (count($purposes) !== 1) {
            return null;
        }
        $row = $rows[0];
        $financialAccountId = (int) $row['financial_account_id'];
        return [
            'id' => (int) $row['id'],
            'purpose' => (string) $row['purpose'],
            'financial_account_id' => $financialAccountId,
            'destination' => $this->accountIdentifierFor($financialAccountId) ?: (string) $row['account_identifier'],
            'normalized_account_identifier' => (string) $row['normalized_account_identifier'],
        ];
    }

    private function financialAccountIdByIdentifier(string $account): ?int
    {
        $s = $this->db->prepare(
            'SELECT id FROM ' . ReadReplicaService::qualifiedRef('school_financial_accounts') . '
             WHERE normalized_account_identifier=? LIMIT 1'
        );
        $s->execute([$account]);
        $id = $s->fetchColumn();
        return $id ? (int) $id : null;
    }

    private function accountIdentifierFor(int $financialAccountId): ?string
    {
        if ($financialAccountId <= 0) {
            return null;
        }
        $s = $this->db->prepare(
            'SELECT account_identifier FROM ' . ReadReplicaService::qualifiedRef('school_financial_accounts') . '
             WHERE id=? LIMIT 1'
        );
        $s->execute([$financialAccountId]);
        $identifier = $s->fetchColumn();
        return $identifier !== false && $identifier !== null && $identifier !== '' ? (string) $identifier : null;
    }
    private function reference(string $ref): ?array { $normalized=$this->normalizer->reference($ref); if ($normalized==='') return null; $s=$this->db->prepare('SELECT * FROM payment_routing_references WHERE (normalized_reference=? OR reference=?) AND status IN ("active","consumed") AND (expires_at IS NULL OR expires_at>=NOW()) LIMIT 1'); $s->execute([$normalized,$ref]); return $s->fetch(PDO::FETCH_ASSOC) ?: null; }
    private function prefixPurpose(string $ref): ?string { return $this->normalizer->purposeFromReference($ref); }
    private function accountFinancialId(int $providerId, string $account, ?string $purpose = null): ?int
    {
        $matched = $this->matchRoute($providerId, $account, $purpose);
        return ($matched && $matched['financial_account_id'] > 0) ? $matched['financial_account_id'] : null;
    }
    private function providerCode(int $providerId): string { $s=$this->db->prepare('SELECT code FROM payment_providers WHERE id=?'); $s->execute([$providerId]); return (string)$s->fetchColumn(); }
    private function channelCode(string $providerCode, array $payload): string
    {
        $explicit = trim((string)($payload['channel'] ?? ''));
        // Older callers used provider-neutral aliases; map them to the
        // canonical financial_channels codes used by payment_collection_routes.
        $aliases = [
            'mpesa_stk' => $providerCode === 'payhero' ? 'payhero_stk' : 'safaricom_stk',
            'mpesa_c2b' => 'safaricom_c2b',
            'buni_ipn' => 'kcb_buni_ipn',
        ];
        if ($explicit !== '' && $explicit !== 'auto') return $aliases[$explicit] ?? $explicit;
        return match (ProviderCodes::canonical($providerCode)) {
            'safaricom_daraja' => 'safaricom_c2b',
            'kcb_buni' => 'kcb_buni_ipn',
            'payhero' => 'payhero_stk',
            default => 'bank_transfer',
        };
    }
    private function routeAllowsChannel(int $providerId, string $account, string $purpose, string $channel): bool
    {
        $matched = $this->matchRoute($providerId, $account, $purpose);
        $routeId = (int) ($matched['id'] ?? 0);
        if (!$routeId) return false;
        $count=$this->db->prepare('SELECT COUNT(*) FROM payment_collection_route_channels WHERE route_id=?'); $count->execute([$routeId]);
        if (!(int)$count->fetchColumn()) return true;
        $allowed=$this->db->prepare('SELECT 1 FROM ' . ReadReplicaService::masterRef('payment_collection_route_channels') . ' rc JOIN financial_channels c ON c.id=rc.channel_id WHERE rc.route_id=? AND c.code=? LIMIT 1'); $allowed->execute([$routeId,$channel]);
        return (bool)$allowed->fetchColumn();
    }
    private function extract(array $payload,array $keys): ?string { foreach ($keys as $key) if (isset($payload[$key]) && $payload[$key]!=='') return (string)$payload[$key]; return null; }
    private function unmatched(int $providerId,string $tx, string $account,float $amount,string $rawReference,string $normalizedReference,string $purpose,string $reason,array $payload): array { $s=$this->db->prepare('INSERT INTO payment_unmatched_cases (provider_id,provider_transaction_id,account_identifier,amount,reference_value,normalized_reference,purpose_candidate,reason,raw_payload) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE reason=VALUES(reason),normalized_reference=VALUES(normalized_reference),raw_payload=VALUES(raw_payload)'); $s->execute([$providerId,$tx,$account?:null,$amount,$rawReference?:null,$normalizedReference?:null,$purpose,$reason,json_encode($payload)]); return ['status'=>'unmatched','reason'=>$reason,'provider_transaction_id'=>$tx,'reference'=>$rawReference,'normalized_reference'=>$normalizedReference]; }
}

<?php

namespace App\API\Services\payments;

use Exception;

/**
 * KCB Buni funds-transfer client.
 *
 * This class owns transport and authentication only. Payment/disbursement
 * persistence remains in DisbursementManager and callback processing remains
 * in PaymentsAPI so a provider retry cannot create a second business payment.
 *
 * Transport runs on the Python platform relay first with a PHP stream
 * fallback via PaymentGatewayTransport; curl is never used because this
 * shared host's PHP runtime does not load the curl extension.
 */
class KcbFundsTransferService
{
    private $consumerKey;
    private $consumerSecret;
    private $apiKey;
    private $baseUrl;
    private $tokenEndpoint;
    private $revokeEndpoint;
    private $debitAccount;
    private $companyCode;
    private $transactionType;

    /** KCB FT specification, Appendix 2: participant codes keyed by bank name. */
    private const BANK_CODES = [
        'KCB' => '01', 'STANCHART' => '02', 'ABSA' => '03', 'BANK OF INDIA' => '05', 'BANK OF BARODA' => '06',
        'NCBA' => '07', 'PRIME' => '10', 'COOP' => '11', 'NBK' => '12', 'M-ORIENTAL' => '14',
        'CITI' => '16', 'HABIB AG ZURICH' => '17', 'MIDDLE EAST' => '18', 'BANK OF AFRICA' => '19',
        'CONSOLIDATED' => '23', 'CREDIT' => '25', 'ACCESS' => '26', 'STANBIC' => '31', 'ABC' => '35',
        'ECO' => '43', 'ECOBANK' => '43', 'SPIRE' => '49', 'PARAMOUNT' => '50', 'KINGDOM' => '51',
        'GT' => '53', 'VICTORIA' => '54', 'GUARDIAN' => '55', 'I&M' => '57', 'DEVELOPMENT' => '59',
        'SBM' => '60', 'HOUSING FINANCE' => '61', 'DTB' => '63', 'MAYFAIR' => '65', 'SIDIAN' => '66',
        'EQUITY' => '68', 'FAMILY' => '70', 'GULF AFRICAN' => '72', 'FIRST COMMUNITY' => '74',
        'DIB' => '75', 'UBA' => '76', 'KWFT' => '78', 'FAULU' => '79', 'POST' => '99', 'MPESA' => 'MPESA',
    ];

    /** @var array<string, array{token:string, expires_at:int}> */
    private static $tokenCache = [];

    public function __construct()
    {
        $this->consumerKey = defined('KCB_CONSUMER_KEY') ? (string) KCB_CONSUMER_KEY : '';
        $this->consumerSecret = defined('KCB_CONSUMER_SECRET') ? (string) KCB_CONSUMER_SECRET : '';
        $this->apiKey = defined('KCB_API_KEY') ? (string) KCB_API_KEY : '';
        $this->baseUrl = rtrim(defined('KCB_BASE_URL') ? (string) KCB_BASE_URL : '', '/');
        $this->tokenEndpoint = defined('KCB_TOKEN_ENDPOINT') ? (string) KCB_TOKEN_ENDPOINT : $this->baseUrl . '/token';
        $this->revokeEndpoint = defined('KCB_REVOKE_ENDPOINT') ? (string) KCB_REVOKE_ENDPOINT : $this->baseUrl . '/revoke';
        // The source account is transaction-specific. Configuration is never
        // used as an implicit debit account; callers must pass the verified
        // financial-account identifier selected for this transaction.
        $this->debitAccount = '';
        $this->companyCode = defined('KCB_COMPANY_CODE') ? (string) KCB_COMPANY_CODE : '';
        // KCB FT Appendix 1 codes for transfers to other banks: PL (PesaLink),
        // EF (EFT) or RT (RTGS). KCB-to-KCB is always IF, M-Pesa always MO.
        $interbank = strtoupper(defined('KCB_FUNDS_TRANSFER_INTERBANK_TYPE') ? (string) KCB_FUNDS_TRANSFER_INTERBANK_TYPE : 'PL');
        $this->transactionType = in_array($interbank, ['PL', 'EF', 'RT'], true) ? $interbank : 'PL';
    }

    /**
     * Obtain a Buni OAuth client-credentials token.
     *
     * @throws Exception
     */
    public function getAccessToken(): string
    {
        if ($this->consumerKey === '' || $this->consumerSecret === '' || $this->baseUrl === '') {
            throw new Exception('KCB Buni credentials or base URL are not configured.');
        }

        $cacheKey = hash('sha256', $this->baseUrl . '|' . $this->consumerKey);
        $cached = self::$tokenCache[$cacheKey] ?? null;
        if (is_array($cached) && $cached['expires_at'] > time() + 60) {
            return $cached['token'];
        }

        $response = $this->requestAbsolute($this->tokenEndpoint, 'POST', [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . base64_encode($this->consumerKey . ':' . $this->consumerSecret),
        ], http_build_query(['grant_type' => 'client_credentials']));

        $token = (string) ($response['access_token'] ?? '');
        if ($token === '') {
            throw new Exception('KCB Buni did not return an access token.');
        }

        self::$tokenCache[$cacheKey] = [
            'token' => $token,
            'expires_at' => time() + (int) ($response['expires_in'] ?? 3600),
        ];

        return $token;
    }

    /**
     * Shared authenticated JSON request for the other Buni adapters.
     * The operation-specific services own their payload and response mapping.
     */
    public function requestJson(string $path, array $payload, array $headers = []): array
    {
        $requestHeaders = array_merge($this->jsonHeaders($this->getAccessToken()), $headers);
        return $this->request($path, 'POST', $this->headerMap($requestHeaders), (string) json_encode($payload));
    }

    /**
     * Initiate a transfer. This method does not mark a payment complete;
     * final state comes from the KCB callback/reconciliation path.
     */
    public function transferFunds(array $data): array
    {
        // 'not_sent' and 'rejected' mean KCB holds no transfer, so the payment
        // may be reopened; 'uncertain' means the request may have reached KCB
        // and only the notification or a status inquiry can settle it.
        $submission = 'not_sent';
        try {
            $accountNumber = preg_replace('/\s+/', '', (string) ($data['account_number'] ?? ''));
            $bankName = trim((string) ($data['bank_name'] ?? ''));
            $amount = (float) ($data['amount'] ?? 0);

            if ($accountNumber === '' || !preg_match('/^[0-9]{6,10}$/', $accountNumber)) {
                throw new Exception('A valid beneficiary account number is required.');
            }
            if ($bankName === '') {
                throw new Exception('Beneficiary bank is required.');
            }
            if ($amount <= 0) {
                throw new Exception('Transfer amount must be greater than zero.');
            }
            $debitAccount = preg_replace('/\s+/', '', (string) ($data['debit_account_number'] ?? $data['source_account_number'] ?? ''));
            if ($debitAccount === '' || $this->companyCode === '') {
                throw new Exception('KCB debit account is not configured.');
            }

            $reference = strtoupper(substr((string) ($data['transaction_reference'] ?? $this->generateReference()), 0, 12));
            $bankCode = trim((string) ($data['bank_code'] ?? '')) !== ''
                ? strtoupper(trim((string) $data['bank_code']))
                : $this->getBankCode($bankName);
            $requestedType = strtoupper(trim((string) ($data['transaction_type'] ?? '')));
            $transactionType = match (true) {
                $bankCode === '01' => 'IF',
                $bankCode === 'MPESA' => 'MO',
                in_array($requestedType, ['PL', 'EF', 'RT'], true) => $requestedType,
                default => $this->transactionType,
            };
            $payload = [
                'companyCode' => $this->companyCode,
                'transactionType' => $transactionType,
                'debitAccountNumber' => $debitAccount,
                'creditAccountNumber' => $accountNumber,
                'debitAmount' => $amount,
                'paymentDetails' => substr(trim((string) ($data['narration'] ?? 'Payment')), 0, 35),
                'transactionReference' => $reference,
                'currency' => 'KES',
                'beneficiaryDetails' => substr(trim((string) ($data['beneficiary_name'] ?? '')), 0, 35),
            ];

            $payload['beneficiaryBankCode'] = $bankCode;

            $path = defined('KCB_FUNDS_TRANSFER_PATH')
                ? (string) KCB_FUNDS_TRANSFER_PATH
                : '/fundstransfer/1.0.0/api/v1/transfer';
            $headers = $this->headerMap($this->jsonHeaders($this->getAccessToken()));
            $submission = 'uncertain';
            $response = $this->request($path, 'POST', $headers, (string) json_encode($payload));

            $this->logTransaction($accountNumber, $amount, $response);

            // FT v1.4 returns statusCode/merchantID/retrievalRefNumber at the
            // top level. Accept the older nested-header envelope as well.
            $header = is_array($response['header'] ?? null) ? $response['header'] : $response;
            $statusCode = (string) ($header['statusCode'] ?? '');
            if ($statusCode === '0') {
                return [
                    'status' => 'pending',
                    'submission' => 'accepted',
                    'message' => 'KCB transfer accepted for processing.',
                    'transaction_ref' => $header['retrievalRefNumber'] ?? $reference,
                    // KCB FT callbacks correlate with merchantId. Keep the
                    // gateway message ID as a fallback for older responses.
                    'request_id' => $header['merchantID'] ?? ($header['merchantId'] ?? ($header['messageID'] ?? null)),
                    'response' => $response,
                ];
            }

            if ($statusCode !== '') {
                $submission = 'rejected';
            }
            throw new Exception((string) ($header['statusDescription'] ?? $header['statusMessage'] ?? 'KCB transfer was rejected.'));
        } catch (Exception $e) {
            \App\API\Services\Logger::legacyError('[KcbFundsTransferService] ' . $e->getMessage());
            $this->logError($e->getMessage());
            return [
                'status' => 'error',
                'submission' => $submission,
                'message' => $submission === 'uncertain'
                    ? 'KCB did not confirm the transfer request; its status will be checked with KCB.'
                    : 'KCB transfer could not be initiated: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Query Buni for the final state of a previously accepted transfer.
     *
     * The status-inquiry product is a separately subscribed wildcard API. KCB
     * may return different envelopes by subscription, so normalization is
     * deliberately conservative: an unfamiliar response is never treated as
     * a failure and therefore can never unlock an unsafe retry.
     */
    public function getTransferStatus(array $data): array
    {
        $transactionReference = trim((string) ($data['transaction_reference'] ?? $data['transactionReference'] ?? ''));
        $merchantId = trim((string) ($data['merchant_id'] ?? $data['merchantId'] ?? ''));
        if ($transactionReference === '' && $merchantId === '') {
            throw new Exception('A KCB transaction reference or merchant ID is required for status inquiry.');
        }

        $payload = ['transactionReference' => $transactionReference];
        if ($merchantId !== '') {
            $payload['merchantId'] = $merchantId;
        }
        if ($this->companyCode !== '') {
            $payload['companyCode'] = $this->companyCode;
        }

        $path = defined('KCB_TRANSFER_STATUS_PATH')
            ? (string) KCB_TRANSFER_STATUS_PATH
            : '/kcb/bi/ips/p2p/transfer/status/inquiry/1.0.0';
        $response = $this->requestJson($path, $payload);
        $normalized = $this->normalizeTransferStatusResponse($response);
        $normalized['request_payload'] = $payload;
        $normalized['response'] = $response;
        return $normalized;
    }

    /**
     * Get KCB account balance.
     *
     * @param array $data {account_number: string, currency: string}
     * @return array {status, available_balance, ledger_balance, currency}
     */
    public function getAccountBalance(array $data): array
    {
        $accountNumber = preg_replace('/\s+/', '', (string) ($data['account_number'] ?? ''));
        if ($accountNumber === '' || !preg_match('/^[0-9]{6,10}$/', $accountNumber)) {
            throw new Exception('A valid account number is required for balance inquiry.');
        }
        $currency = strtoupper(trim((string) ($data['currency'] ?? 'KES')));

        $payload = [
            'companyCode' => $this->companyCode,
            'accountNumber' => $accountNumber,
            'currency' => $currency,
        ];

        $path = defined('KCB_ACCOUNT_BALANCE_PATH')
            ? (string) KCB_ACCOUNT_BALANCE_PATH
            : '/accountservices/1.0.0/api/v1/balance';

        $response = $this->requestJson($path, $payload);
        $flat = $this->flattenResponse($response);
        $statusCode = (string) ($flat['statusCode'] ?? $flat['status_code'] ?? '1');

        return [
            'status' => $statusCode === '0' ? 'success' : 'failed',
            'available_balance' => (float) ($flat['availableBalance'] ?? $flat['available_balance'] ?? 0),
            'ledger_balance' => (float) ($flat['ledgerBalance'] ?? $flat['ledger_balance'] ?? 0),
            'currency' => (string) ($flat['currency'] ?? $currency),
            'message' => (string) ($flat['statusDescription'] ?? $flat['status_description'] ?? $flat['message'] ?? ''),
            'response' => $response,
        ];
    }

    /**
     * KCB Account Statement API: the bank's own movements on a school
     * account for a date range, used to reconcile against school records.
     *
     * @param array $data {account_number: string, from: Y-m-d, to: Y-m-d, currency?: string}
     * @return array {status, account_number, from, to, lines, message, request_payload, response}
     */
    public function getAccountStatement(array $data): array
    {
        $accountNumber = preg_replace('/\s+/', '', (string) ($data['account_number'] ?? ''));
        if ($accountNumber === '' || !preg_match('/^[0-9]{6,16}$/', $accountNumber)) {
            throw new Exception('A valid account number is required for the account statement.');
        }
        $from = (string) ($data['from'] ?? '');
        $to = (string) ($data['to'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new Exception('Statement dates must be YYYY-MM-DD.');
        }

        $payload = [
            'companyCode' => $this->companyCode,
            'accountNumber' => $accountNumber,
            'currency' => strtoupper(trim((string) ($data['currency'] ?? 'KES'))),
            'startDate' => $from,
            'endDate' => $to,
        ];

        $path = defined('KCB_ACCOUNT_STATEMENT_PATH')
            ? (string) KCB_ACCOUNT_STATEMENT_PATH
            : '/accountservices/1.0.0/api/v1/statement';

        $response = $this->requestJson($path, $payload);
        $flat = $this->flattenResponse($response);
        $statusCode = (string) ($flat['statusCode'] ?? $flat['status_code'] ?? '');
        $lines = array_map([$this, 'normalizeStatementLine'], $this->findStatementRows($response));
        $ok = $statusCode === '0' || ($statusCode === '' && $lines !== []);

        return [
            'status' => $ok ? 'success' : 'failed',
            'account_number' => $accountNumber,
            'from' => $from,
            'to' => $to,
            'lines' => $ok ? $lines : [],
            'message' => (string) ($flat['statusDescription'] ?? $flat['statusMessage'] ?? $flat['message'] ?? ''),
            'request_payload' => $payload,
            'response' => $response,
        ];
    }

    /**
     * KCB Transaction Query API (core-banking TransactionInfo): looks up one
     * transaction by its bank reference, whatever channel it came through.
     *
     * @param array $data {reference: string, reference_type?: string}
     * @return array {status, found, reference, amount, debit_account, credit_account, transaction_date, narration, message, request_payload, response}
     */
    public function queryTransaction(array $data): array
    {
        $reference = strtoupper(trim((string) ($data['reference'] ?? $data['transaction_reference'] ?? '')));
        if ($reference === '' || !preg_match('/^[A-Z0-9._\-\/]{4,40}$/', $reference)) {
            throw new Exception('A valid bank transaction reference is required.');
        }
        $referenceType = strtoupper(trim((string) ($data['reference_type'] ?? 'FT.REF')));

        $payload = [
            'header' => [
                'messageID' => $this->uuid(),
                'featureCode' => '101',
                'featureName' => 'FinancialInquiries',
                'serviceCode' => '1004',
                'serviceName' => 'TransactionInfo',
                'serviceSubCategory' => 'ACCOUNT',
                'minorServiceVersion' => '1.0',
                'channelCode' => '206',
                'channelName' => 'ibank',
                'routeCode' => '001',
                'timeStamp' => date('YmdHis'),
                'serviceMode' => 'sync',
                'subscribeEvents' => '1',
                'callBackURL' => '',
            ],
            'requestPayload' => [
                'transactionInfo' => [
                    'primaryData' => [
                        'businessKey' => $reference,
                        'businessKeyType' => $referenceType,
                    ],
                    'additionalDetails' => [
                        'companyCode' => $this->companyCode,
                    ],
                ],
            ],
        ];

        $path = defined('KCB_TRANSACTION_QUERY_PATH')
            ? (string) KCB_TRANSACTION_QUERY_PATH
            : '/v1/core/t24/querytransaction/1.0.0/api/transactioninfo';

        $response = $this->requestJson($path, $payload);
        $flat = $this->flattenResponse($response);
        $statusCode = (string) ($flat['statusCode'] ?? $flat['status_code'] ?? '');
        $amount = $flat['transactionAmount'] ?? $flat['amount'] ?? $flat['creditAmount'] ?? $flat['debitAmount'] ?? null;

        return [
            'status' => $statusCode === '0' ? 'success' : 'failed',
            'found' => $statusCode === '0' && $amount !== null,
            'reference' => $reference,
            'amount' => $amount !== null ? (float) $amount : null,
            'currency' => (string) ($flat['currency'] ?? $flat['transactionCurrency'] ?? 'KES'),
            'debit_account' => (string) ($flat['debitAccountNumber'] ?? $flat['debitAccount'] ?? ''),
            'credit_account' => (string) ($flat['creditAccountNumber'] ?? $flat['creditAccount'] ?? ''),
            'transaction_date' => (string) ($flat['transactionDate'] ?? $flat['valueDate'] ?? $flat['bookingDate'] ?? ''),
            'narration' => (string) ($flat['narration'] ?? $flat['paymentDetails'] ?? $flat['narrative'] ?? ''),
            'message' => (string) ($flat['statusDescription'] ?? $flat['statusMessage'] ?? $flat['message'] ?? ''),
            'request_payload' => $payload,
            'response' => $response,
        ];
    }

    /**
     * Validate KCB account (name check) before transfer.
     *
     * @param array $data {account_number: string, bank_code: string}
     * @return array {status, account_name, account_number, bank_code, message}
     */
    public function validateAccount(array $data): array
    {
        $accountNumber = preg_replace('/\s+/', '', (string) ($data['account_number'] ?? ''));
        if ($accountNumber === '' || !preg_match('/^[0-9]{6,10}$/', $accountNumber)) {
            throw new Exception('A valid account number is required for account validation.');
        }
        $bankCode = trim((string) ($data['bank_code'] ?? ''));
        if ($bankCode === '') {
            throw new Exception('Bank code is required for account validation.');
        }

        $payload = [
            'companyCode' => $this->companyCode,
            'accountNumber' => $accountNumber,
            'bankCode' => $bankCode,
        ];

        $path = defined('KCB_ACCOUNT_VALIDATE_PATH')
            ? (string) KCB_ACCOUNT_VALIDATE_PATH
            : '/accountservices/1.0.0/api/v1/validate';

        $response = $this->requestJson($path, $payload);
        $flat = $this->flattenResponse($response);
        $statusCode = (string) ($flat['statusCode'] ?? $flat['status_code'] ?? '1');

        return [
            'status' => $statusCode === '0' ? 'success' : 'failed',
            'account_name' => (string) ($flat['accountName'] ?? $flat['account_name'] ?? $flat['beneficiaryName'] ?? ''),
            'account_number' => $accountNumber,
            'bank_code' => $bankCode,
            'message' => (string) ($flat['statusDescription'] ?? $flat['status_description'] ?? $flat['message'] ?? ''),
            'response' => $response,
        ];
    }

    /** @return array{normalized_status:string,provider_status:string,message:string,transaction_reference:?string,transaction_id:?string,charges:float} */
    public function normalizeTransferStatusResponse(array $response): array
    {
        $flat = $this->flattenResponse($response);
        $providerStatus = strtoupper(trim((string) (
            $flat['transactionStatus']
            ?? $flat['transactionstatus']
            ?? $flat['statusDescription']
            ?? $flat['statusdescription']
            ?? $flat['statusMessage']
            ?? $flat['statusmessage']
            ?? $flat['status']
            ?? ''
        )));
        // Do not interpret a generic envelope statusCode/resultCode as the
        // transfer result; it may only mean that the inquiry itself succeeded.
        $statusCode = strtoupper(trim((string) ($flat['transactionStatusCode'] ?? '')));

        $successValues = ['SUCCESS', 'SUCCESSFUL', 'COMPLETED', 'COMPLETE', 'PAID', 'PROCESSED'];
        $failureValues = ['FAILED', 'FAILURE', 'REJECTED', 'DECLINED', 'CANCELLED', 'CANCELED', 'REVERSED'];
        $pendingValues = ['PENDING', 'PROCESSING', 'IN PROGRESS', 'IN_PROGRESS', 'QUEUED', 'ACCEPTED', 'INITIATED'];
        if (in_array($providerStatus, $successValues, true) || $statusCode === '0') {
            $normalized = 'successful';
        } elseif (in_array($providerStatus, $failureValues, true)) {
            $normalized = 'failed';
        } elseif (in_array($providerStatus, $pendingValues, true)) {
            $normalized = 'pending';
        } else {
            $normalized = 'unknown';
        }

        return [
            'normalized_status' => $normalized,
            'provider_status' => $providerStatus,
            'message' => (string) ($flat['transactionMessage'] ?? $flat['statusDescription'] ?? $flat['statusMessage'] ?? ''),
            'transaction_reference' => isset($flat['transactionReference']) ? (string) $flat['transactionReference'] : null,
            'transaction_id' => isset($flat['ftReference']) ? (string) $flat['ftReference'] : (isset($flat['transactionId']) ? (string) $flat['transactionId'] : null),
            'charges' => (float) ($flat['charges'] ?? 0),
        ];
    }

    /**
     * Revoke the currently cached client-credentials token. This is intended
     * for credential rotation/security incidents, not after every API call.
     */
    public function revokeAccessToken(): array
    {
        $token = $this->getAccessToken();
        $this->requestAbsoluteAllowEmpty($this->revokeEndpoint, 'POST', [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . base64_encode($this->consumerKey . ':' . $this->consumerSecret),
        ], http_build_query(['token' => $token, 'token_type_hint' => 'access_token']));
        $cacheKey = hash('sha256', $this->baseUrl . '|' . $this->consumerKey);
        unset(self::$tokenCache[$cacheKey]);
        return ['revoked' => true, 'revoked_at' => gmdate('c')];
    }

    /**
     * Transport-backed request against the configured Buni base URL.
     *
     * @param array<string,string> $headers Header name => value map.
     * @throws Exception
     */
    private function request(string $path, string $method, array $headers, ?string $body = null): array
    {
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        if ($this->apiKey !== '') {
            // Buni is backed by WSO2 API Manager; its API-key scheme uses
            // the standard `apikey` header, not a database/API key payload.
            $headers['apikey'] = $this->apiKey;
        }
        return $this->sendJson($url, $method, $headers, $body, 'KCB request');
    }

    /**
     * @param array<string,string> $headers Header name => value map.
     * @throws Exception
     */
    private function requestAbsolute(string $url, string $method, array $headers, ?string $body = null): array
    {
        return $this->sendJson($url, $method, $headers, $body, 'KCB request');
    }

    private function requestAbsoluteAllowEmpty(string $url, string $method, array $headers, ?string $body = null): void
    {
        $result = PaymentGatewayTransport::send($method, $url, $headers, $body, 30);
        if ($result['error'] !== '' || $result['http_code'] <= 0) {
            throw new Exception(
                'KCB token revocation failed: ' .
                ($result['error'] !== '' ? $result['error'] : 'no response from provider')
            );
        }
        if ($result['http_code'] < 200 || $result['http_code'] >= 300) {
            throw new Exception('KCB token revocation returned HTTP ' . $result['http_code'] . '.');
        }
    }

    /**
     * @param array<string,string> $headers Header name => value map.
     * @throws Exception
     */
    private function sendJson(string $url, string $method, array $headers, ?string $body, string $label): array
    {
        $result = PaymentGatewayTransport::send($method, $url, $headers, $body);
        if ($result['error'] !== '' || $result['http_code'] <= 0) {
            throw new Exception(
                $label . ' failed: ' .
                ($result['error'] !== '' ? $result['error'] : 'no response from provider')
            );
        }
        if (!is_array($result['data'])) {
            throw new Exception('KCB returned a non-JSON response (HTTP ' . $result['http_code'] . ').');
        }
        if ($result['http_code'] < 200 || $result['http_code'] >= 300) {
            throw new Exception('KCB returned HTTP ' . $result['http_code'] . '.');
        }
        return $result['data'];
    }

    /**
     * Accept both "Name: value" header lines and name => value maps.
     *
     * @param array<int|string,string> $headers
     * @return array<string,string>
     */
    private function headerMap(array $headers): array
    {
        $map = [];
        foreach ($headers as $key => $value) {
            if (is_int($key)) {
                $parts = explode(':', (string) $value, 2);
                if (count($parts) === 2) {
                    $map[trim($parts[0])] = trim($parts[1]);
                }
                continue;
            }
            $map[trim((string) $key)] = trim((string) $value);
        }
        return $map;
    }

    /** Flatten provider envelopes while preserving the first occurrence of a key. */
    private function flattenResponse(array $value): array
    {
        $flat = [];
        $walk = function (array $node) use (&$walk, &$flat): void {
            foreach ($node as $key => $item) {
                if (is_array($item)) {
                    $walk($item);
                } elseif (!array_key_exists((string) $key, $flat)) {
                    $flat[(string) $key] = $item;
                }
            }
        };
        $walk($value);
        return $flat;
    }

    /** First list of transaction rows found anywhere in a statement envelope. */
    private function findStatementRows(array $node): array
    {
        foreach (['transactions', 'statement', 'statementLines', 'statementDetails', 'transactionList', 'entries'] as $key) {
            if (isset($node[$key]) && is_array($node[$key]) && array_is_list($node[$key])) {
                return array_values(array_filter($node[$key], 'is_array'));
            }
        }
        foreach ($node as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (array_is_list($item) && $item !== [] && is_array($item[0])) {
                return array_values(array_filter($item, 'is_array'));
            }
            $rows = $this->findStatementRows($item);
            if ($rows !== []) {
                return $rows;
            }
        }
        return [];
    }

    /** @return array{date:string,reference:string,narration:string,direction:string,amount:float,balance:?float} */
    private function normalizeStatementLine(array $row): array
    {
        $credit = (float) ($row['creditAmount'] ?? $row['credit'] ?? 0);
        $debit = (float) ($row['debitAmount'] ?? $row['debit'] ?? 0);
        if ($credit <= 0 && $debit <= 0) {
            $amount = (float) ($row['amount'] ?? $row['transactionAmount'] ?? 0);
            $type = strtoupper((string) ($row['drCr'] ?? $row['debitCredit'] ?? $row['transactionType'] ?? $row['type'] ?? ''));
            if (in_array($type, ['D', 'DR', 'DEBIT'], true) || $amount < 0) {
                $debit = abs($amount);
            } else {
                $credit = abs($amount);
            }
        }
        $balance = $row['runningBalance'] ?? $row['balance'] ?? $row['closingBalance'] ?? null;

        return [
            'date' => (string) ($row['transactionDate'] ?? $row['valueDate'] ?? $row['bookingDate'] ?? $row['date'] ?? ''),
            'reference' => (string) ($row['transactionReference'] ?? $row['reference'] ?? $row['ftReference'] ?? $row['transactionId'] ?? ''),
            'narration' => (string) ($row['narration'] ?? $row['description'] ?? $row['narrative'] ?? $row['transactionDetails'] ?? ''),
            'direction' => $credit > 0 ? 'credit' : 'debit',
            'amount' => round($credit > 0 ? $credit : $debit, 2),
            'balance' => $balance !== null ? round((float) $balance, 2) : null,
        ];
    }

    private function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function jsonHeaders(string $token): array
    {
        return [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ];
    }

    private function generateReference(): string
    {
        return 'KWA' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 9));
    }

    private function getBankCode(string $bankName): string
    {
        $key = strtoupper(trim(preg_replace('/\s+/', ' ', $bankName)));
        $key = trim((string) preg_replace('/\s+(BANK|KENYA|LIMITED|LTD|PLC)\b\.?/', '', $key));
        $key = trim((string) preg_replace('/\s+OF$/', '', $key));
        if (isset(self::BANK_CODES[$key])) {
            return self::BANK_CODES[$key];
        }
        $aliases = [
            'KCB BANK' => '01', 'KENYA COMMERCIAL' => '01', 'STANDARD CHARTERED' => '02', 'BARCLAYS' => '03',
            'CO-OPERATIVE' => '11', 'COOPERATIVE' => '11', 'CO-OP' => '11', 'NATIONAL' => '12', 'NATIONAL OF' => '12',
            'DEVELOPMENT OF' => '59', 'GT' => '53',
            'ORIENTAL' => '14', 'CITIBANK' => '16', 'HABIB' => '17', 'GUARANTY TRUST' => '53',
            'DIAMOND TRUST' => '63', 'HFC' => '61', 'HOUSING FINANCE' => '61', 'POSTBANK' => '99',
            'POST' => '99', 'M-PESA' => 'MPESA', 'SAFARICOM' => 'MPESA', 'I & M' => '57',
        ];
        if (isset($aliases[$key])) {
            return $aliases[$key];
        }
        throw new Exception('Beneficiary bank "' . $bankName . '" is not in KCB\'s bank code list.');
    }

    private function logTransaction(string $account, float $amount, array $response): void
    {
        \App\API\Services\Logger::legacyError(
            '[' . date('Y-m-d H:i:s') . '] KCB Transfer - Account: ' . $account .
            ', Amount: ' . $amount . ', Response: ' . json_encode($response) . "\n",
            3,
            __DIR__ . '/../../../logs/kcb_transfers.log'
        );
    }

    private function logError(string $message): void
    {
        \App\API\Services\Logger::legacyError(
            '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n",
            3,
            __DIR__ . '/../../../logs/kcb_transfer_errors.log'
        );
    }
}

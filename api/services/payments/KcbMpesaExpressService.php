<?php

namespace App\API\Services\payments;

use Exception;

/**
 * KCB Buni M-Pesa Express adapter.
 *
 * This is intentionally separate from Daraja STK Push: both initiate an
 * M-Pesa prompt but they have different authentication, headers, endpoint,
 * and acknowledgement envelopes.
 *
 * RAIL ROLE: primary STK rail for fees and transport via
 * `CollectionRailResolver::STK_PROVIDER_ORDER`. Both purposes settle to KCB
 * bank accounts, so KCB Buni skips aggregator margin entirely: the prompt is
 * pushed against the school's own Safaricom shortcode/passkey and the money
 * settles into KCB directly. There is no service wallet to fund and no
 * per-transaction service charge.
 *
 * The result envelope is answered by the purpose-aware
 * `PaymentsAPI::processKcbMpesaExpressCallback`, which routes fees, transport
 * and uniforms through the same reference router the Buni IPNs use.
 */
class KcbMpesaExpressService
{
    private $client;
    private $path;

    public function __construct(?KcbFundsTransferService $client = null)
    {
        $this->client = $client ?: new KcbFundsTransferService();
        $this->path = defined('KCB_MPESA_EXPRESS_PATH')
            ? (string) KCB_MPESA_EXPRESS_PATH . '/stkpush'
            : '/mm/api/request/1.0.0/stkpush';
    }

    public function initiate(array $data): array
    {
        $phone = preg_replace('/\D+/', '', (string) ($data['phone_number'] ?? $data['phoneNumber'] ?? ''));
        $amount = (int) ($data['amount'] ?? 0);
        $invoice = trim((string) ($data['invoice_number'] ?? $data['invoiceNumber'] ?? ''));
        $callback = trim((string) ($data['callback_url'] ?? $data['callbackUrl'] ?? ''));

        if (!preg_match('/^2547\d{8}$/', $phone)) {
            throw new Exception('A Safaricom number in 2547XXXXXXXX format is required.');
        }
        if ($amount <= 0) {
            throw new Exception('The M-Pesa Express amount must be a positive whole number.');
        }
        if ($invoice === '' || $callback === '') {
            throw new Exception('Invoice number and callback URL are required.');
        }
        if (!preg_match('#^https://#i', $callback)) {
            throw new Exception('Buni callback URL must use HTTPS and be publicly reachable.');
        }

        $messageId = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($data['message_id'] ?? 'KWA' . bin2hex(random_bytes(8)))), 0, 32);
        // With sharedShortCode the prompt is paid to KCB's paybill 522533, so
        // the organisation shortcode and passkey stay empty unless a caller
        // explicitly supplies its own.
        $payload = [
            'phoneNumber' => $phone,
            'amount' => (string) $amount,
            'invoiceNumber' => self::formatInvoice((string) ($data['collection_account'] ?? ''), self::stripAccountPrefix($invoice)),
            'sharedShortCode' => (bool) ($data['shared_short_code'] ?? true),
            'orgShortCode' => (string) ($data['org_short_code'] ?? ''),
            'orgPassKey' => (string) ($data['org_pass_key'] ?? ''),
            'callbackUrl' => $callback,
            'transactionDescription' => substr(trim((string) ($data['description'] ?? 'School fees')), 0, 13),
        ];

        // Swagger requires routeCode, operation and messageId on every STK push.
        $response = $this->client->requestJson($this->path, $payload, [
            'routeCode: ' . (defined('KCB_MPESA_ROUTE_CODE') ? (string) KCB_MPESA_ROUTE_CODE : '207'),
            'operation: ' . (defined('KCB_MPESA_OPERATION') ? (string) KCB_MPESA_OPERATION : 'STKPush'),
            'messageId: ' . $messageId,
        ]);

        $header = is_array($response['header'] ?? null) ? $response['header'] : [];
        $body = is_array($response['response'] ?? null) ? $response['response'] : [];
        $success = (string) ($header['statusCode'] ?? '') === '0'
            || (int) ($body['ResponseCode'] ?? -1) === 0;

        return [
            'status' => $success ? 'pending' : 'failed',
            'accepted' => $success,
            'message_id' => $messageId,
            'checkout_request_id' => $body['CheckoutRequestID'] ?? null,
            'merchant_request_id' => $body['MerchantRequestID'] ?? null,
            // The default is deliberately provider-agnostic: this adapter also
            // serves the parent uniform catalogue, where the message is printed
            // verbatim. Never name the rail (see PaymentMethodLabels).
            'message' => $body['CustomerMessage'] ?? $header['statusDescription'] ?? 'Payment request received. Check your phone.',
            'callback_url' => $callback,
            'response' => $response,
        ];
    }

    /** Longest invoiceNumber KCB accepts. */
    public const INVOICE_MAX_LENGTH = 30;

    /**
     * KCB's specification formats invoiceNumber as "<KCB account>-<reference>".
     * The account is the school financial account that the KCB collection
     * point for the purpose pays into (Payment Integration Settings); parents
     * only ever use the bare reference (KPS001, T-KPS001). A reference that
     * already carries the prefix is not prefixed twice, and an over-long value
     * is refused rather than cut, because a truncated reference would credit
     * no learner.
     *
     * @throws Exception
     */
    public static function formatInvoice(string $account, string $reference): string
    {
        $account = trim($account);
        $reference = trim($reference);
        if ($account !== '' && stripos($reference, $account . '-') === 0) {
            $reference = substr($reference, strlen($account) + 1);
        }
        if ($reference === '') {
            throw new Exception('A payment reference is required.');
        }
        $invoice = $account !== '' ? $account . '-' . $reference : $reference;
        if (strlen($invoice) > self::INVOICE_MAX_LENGTH) {
            throw new Exception('The payment reference is too long for M-Pesa Express.');
        }

        return $invoice;
    }

    /**
     * Removes the "<account>-" prefix of invoiceNumber, so a reference KCB
     * echoes back resolves like the bare reference the parent typed. School
     * references never start with a run of digits, so a numeric account or
     * till followed by "-" is always the prefix.
     */
    public static function stripAccountPrefix(string $reference): string
    {
        $reference = trim($reference);

        return preg_match('/^\d{5,}-(.+)$/', $reference, $m) ? $m[1] : $reference;
    }

    /**
     * KCB's result callback uses Safaricom's envelope: Body.stkCallback with
     * CallbackMetadata.Item as a Name/Value list.
     *
     * @return array{merchant_request_id:string, checkout_request_id:string, result_code:?string, result_desc:string, amount:float, receipt:string, phone:string, transaction_date:string}|null
     */
    public static function parseResultCallback(array $payload): ?array
    {
        $callback = $payload['Body']['stkCallback'] ?? null;
        if (!is_array($callback)) {
            return null;
        }
        $items = [];
        foreach ((array) ($callback['CallbackMetadata']['Item'] ?? []) as $item) {
            if (is_array($item) && isset($item['Name'])) {
                $items[(string) $item['Name']] = $item['Value'] ?? null;
            }
        }

        return [
            'merchant_request_id' => (string) ($callback['MerchantRequestID'] ?? ''),
            'checkout_request_id' => (string) ($callback['CheckoutRequestID'] ?? ''),
            'result_code' => isset($callback['ResultCode']) ? (string) $callback['ResultCode'] : null,
            'result_desc' => (string) ($callback['ResultDesc'] ?? ''),
            'amount' => (float) ($items['Amount'] ?? 0),
            'receipt' => (string) ($items['MpesaReceiptNumber'] ?? ''),
            'phone' => (string) ($items['PhoneNumber'] ?? ''),
            'transaction_date' => (string) ($items['TransactionDate'] ?? ''),
        ];
    }
}

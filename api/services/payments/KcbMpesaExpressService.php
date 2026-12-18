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
            'invoiceNumber' => self::invoiceNumber($invoice, (string) ($data['purpose'] ?? 'fees')),
            'sharedShortCode' => (bool) ($data['shared_short_code'] ?? true),
            'orgShortCode' => (string) ($data['org_short_code'] ?? ''),
            'orgPassKey' => (string) ($data['org_pass_key'] ?? ''),
            'callbackUrl' => $callback,
            'transactionDescription' => substr(trim((string) ($data['description'] ?? 'School fees')), 0, 30),
        ];

        // KCB's specification asks for the Bearer token and JSON body only.
        $response = $this->client->requestJson($this->path, $payload);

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
     * KCB's specification formats invoiceNumber as "<KCB till>-<reference>".
     * Parents only ever use the bare reference (ADM0001, T-ADM0001); the
     * account part is added here when one is configured for the purpose, and
     * the bare reference is sent when none is. A reference that already
     * carries the prefix is not prefixed twice, and an over-long value is
     * refused rather than cut, because a truncated reference would credit no
     * learner.
     *
     * @throws Exception
     */
    public static function invoiceNumber(string $reference, string $purpose): string
    {
        return self::formatInvoice(self::collectionAccount($purpose), self::stripAccountPrefix($reference));
    }

    /** @throws Exception */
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

    /** The KCB account or till that receives prompts for one purpose. */
    public static function collectionAccount(string $purpose): string
    {
        $fees = defined('KCB_STK_FEES_ACCOUNT') ? trim((string) KCB_STK_FEES_ACCOUNT) : '';
        switch (strtolower(trim($purpose))) {
            case 'transport':
                return defined('KCB_STK_TRANSPORT_ACCOUNT') ? trim((string) KCB_STK_TRANSPORT_ACCOUNT) : '';
            case 'uniforms':
            case 'uniform':
                $uniforms = defined('KCB_STK_UNIFORMS_ACCOUNT') ? trim((string) KCB_STK_UNIFORMS_ACCOUNT) : '';
                return $uniforms !== '' ? $uniforms : $fees;
            default:
                return $fees;
        }
    }

    /**
     * Removes a configured "<account>-" prefix, so a reference KCB echoes back
     * from invoiceNumber resolves like the bare reference the parent typed.
     */
    public static function stripAccountPrefix(string $reference): string
    {
        $reference = trim($reference);
        foreach (['fees', 'transport', 'uniforms'] as $purpose) {
            $account = self::collectionAccount($purpose);
            if ($account !== '' && stripos($reference, $account . '-') === 0) {
                return substr($reference, strlen($account) + 1);
            }
        }

        return $reference;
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

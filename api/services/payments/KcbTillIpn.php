<?php

declare(strict_types=1);

namespace App\API\Services\payments;

/**
 * KCB Buni Till IPN contract.
 *
 * The till notification is a nested envelope. Its notificationData does not
 * carry creditAccountIdentifier; the credited ledger is decided from the payer
 * reference and, when KCB sends one, the till or organisation short code.
 * The acknowledgement is the nested header + responsePayload shape, not the
 * flat account-notification receipt.
 */
class KcbTillIpn
{
    /**
     * @return array<string, mixed>|null
     */
    public static function notificationData(array $payload): ?array
    {
        $nested = $payload['requestPayload']['additionalData']['notificationData'] ?? null;

        return is_array($nested) ? $nested : null;
    }

    /**
     * Flatten a till notification to the fields the payment router already reads.
     *
     * @return array<string, string>
     */
    public static function flatten(array $payload): array
    {
        $nested = self::notificationData($payload) ?? [];
        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];
        $primary = is_array($payload['requestPayload']['primaryData'] ?? null)
            ? $payload['requestPayload']['primaryData']
            : [];

        $till = self::firstString([
            $nested['tillNumber'] ?? null,
            $nested['organizationShortCode'] ?? null,
            $primary['tillNumber'] ?? null,
            $primary['organizationShortCode'] ?? null,
            $header['tillNumber'] ?? null,
        ]);

        return [
            'transactionReference' => (string) ($nested['transactionID'] ?? ''),
            'requestId' => (string) ($header['originatorConversationID'] ?? ($header['messageID'] ?? '')),
            'channelCode' => (string) ($header['channelCode'] ?? ''),
            'timestamp' => (string) ($header['timeStamp'] ?? ''),
            'transactionAmount' => (string) ($nested['transactionAmt'] ?? '0'),
            'currency' => (string) ($nested['currency'] ?? 'KES'),
            'customerReference' => (string) ($nested['businessKey'] ?? ''),
            'customerName' => trim(($nested['firstName'] ?? '') . ' ' . ($nested['middleName'] ?? '') . ' ' . ($nested['lastName'] ?? '')),
            'customerMobileNumber' => (string) ($nested['debitMSISDN'] ?? ''),
            'balance' => (string) ($nested['balance'] ?? ''),
            'narration' => (string) ($nested['narration'] ?? ''),
            'creditAccountIdentifier' => '',
            'organizationShortCode' => (string) ($nested['organizationShortCode'] ?? ($primary['organizationShortCode'] ?? '')),
            'tillNumber' => $till,
        ];
    }

    /**
     * @return array{header: array<string, string>, responsePayload: array{transactionInfo: array{transactionId: string}}}
     */
    public static function acknowledgement(array $payload, string $transactionId, string $statusCode, string $statusMessage): array
    {
        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];

        return [
            'header' => [
                'messageID' => (string) ($header['messageID'] ?? ''),
                'originatorConversationID' => (string) ($header['originatorConversationID'] ?? ''),
                'statusCode' => $statusCode,
                'statusMessage' => $statusMessage,
            ],
            'responsePayload' => [
                'transactionInfo' => [
                    'transactionId' => $transactionId,
                ],
            ],
        ];
    }

    /**
     * @param array<int, mixed> $values
     */
    private static function firstString(array $values): string
    {
        foreach ($values as $value) {
            $text = trim((string) $value);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }
}

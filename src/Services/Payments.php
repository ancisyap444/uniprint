<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Http;

/**
 * GCash payments.
 *
 * driver = "paymongo"  -> EXTERNAL API: PayMongo Checkout (TEST mode, no real money)
 *   Create:   POST https://api.paymongo.com/v1/checkout_sessions
 *             Header Authorization: Basic base64("<secret key>:")
 *             Body  { "data": { "attributes": { line_items, payment_method_types: ["gcash"], success_url, ... } } }
 *             201/200 -> data.id (cs_...), data.attributes.checkout_url  (we redirect the student there)
 *   Verify:   GET  https://api.paymongo.com/v1/checkout_sessions/{id}  -> attributes.payments[].attributes.status = "paid"
 *   Webhook:  PayMongo POSTs "checkout_session.payment.paid" to /api/webhooks/paymongo,
 *             signed with HMAC-SHA256 in the Paymongo-Signature header.
 *   Refund:   POST https://api.paymongo.com/v1/refunds
 *
 * driver = "simulated" -> a built-in practice checkout page (works offline, no keys).
 *
 * Cash payments do not go through this class: they are marked paid when the job is claimed.
 */
final class Payments
{
    private const API = 'https://api.paymongo.com/v1';

    public static function driver(): string
    {
        $driver = (string) Config::get('payments.driver', 'simulated');
        if ($driver === 'paymongo' && (string) Config::get('payments.paymongo_secret') === '') {
            return 'simulated';
        }
        return $driver === 'paymongo' ? 'paymongo' : 'simulated';
    }

    /** Starts a checkout and returns the URL the browser should open. */
    public static function startCheckout(array $job): array
    {
        $appUrl = rtrim((string) Config::get('app_url'), '/');

        if (self::driver() === 'simulated') {
            $ref = 'SIM-' . strtoupper(bin2hex(random_bytes(4)));
            Database::update('print_jobs', ['payment_ref' => $ref], 'id = ?', [$job['id']]);
            return ['driver' => 'simulated', 'checkout_url' => "$appUrl/app/pay.html?ref=" . urlencode($job['ref'])];
        }

        $res = Http::request('POST', self::API . '/checkout_sessions', self::authHeader(), [
            'data' => ['attributes' => [
                'line_items' => [[
                    'name' => 'UniPrint job ' . $job['ref'],
                    'description' => mb_substr($job['title'], 0, 100),
                    'amount' => (int) round((float) $job['amount'] * 100),   // PayMongo uses centavos
                    'currency' => 'PHP',
                    'quantity' => 1,
                ]],
                'payment_method_types' => ['gcash'],
                'description' => 'UniPrint print job ' . $job['ref'],
                'reference_number' => $job['ref'],
                'send_email_receipt' => false,
                'show_description' => true,
                'show_line_items' => true,
                'success_url' => "$appUrl/app/job.html?ref=" . urlencode($job['ref']) . '&paid=1',
                'cancel_url' => "$appUrl/app/job.html?ref=" . urlencode($job['ref']) . '&cancelled=1',
            ]],
        ]);

        if (!in_array($res['status'], [200, 201], true) || empty($res['json']['data']['id'])) {
            $detail = $res['error'] ?? ($res['json']['errors'][0]['detail'] ?? ('HTTP ' . $res['status']));
            throw ApiException::upstream('PayMongo could not start the GCash checkout: ' . $detail);
        }
        $session = $res['json']['data'];
        Database::update('print_jobs', ['payment_ref' => $session['id']], 'id = ?', [$job['id']]);
        return ['driver' => 'paymongo', 'checkout_url' => $session['attributes']['checkout_url']];
    }

    /** Asks PayMongo whether the checkout was paid. Returns the payment id, or null if not yet paid. */
    public static function fetchPaidPaymentId(string $checkoutId): ?string
    {
        $res = Http::request('GET', self::API . '/checkout_sessions/' . urlencode($checkoutId), self::authHeader());
        if ($res['status'] !== 200 || !$res['json']) {
            throw ApiException::upstream('Could not check the payment with PayMongo (HTTP ' . $res['status'] . ').');
        }
        foreach ($res['json']['data']['attributes']['payments'] ?? [] as $payment) {
            if (($payment['attributes']['status'] ?? '') === 'paid') {
                return $payment['id'];
            }
        }
        return null;
    }

    /** Refund a paid GCash job. Returns true if the money was returned automatically. */
    public static function refund(array $job, string $reason): bool
    {
        if (self::driver() === 'simulated' || str_starts_with((string) $job['payment_ref'], 'SIM-')) {
            return true;
        }
        if (empty($job['payment_txn_id'])) {
            return false;
        }
        $res = Http::request('POST', self::API . '/refunds', self::authHeader(), [
            'data' => ['attributes' => [
                'amount' => (int) round((float) $job['amount'] * 100),
                'payment_id' => $job['payment_txn_id'],
                'reason' => 'requested_by_customer',
                'notes' => mb_substr($reason, 0, 200),
            ]],
        ]);
        return in_array($res['status'], [200, 201], true);
    }

    /**
     * Verifies the Paymongo-Signature header:  t=<timestamp>,te=<test sig>,li=<live sig>
     * signature = HMAC-SHA256("<timestamp>.<raw body>", webhook secret)
     */
    public static function verifyWebhookSignature(?string $header, string $rawBody): bool
    {
        $secret = (string) Config::get('payments.paymongo_webhook_secret');
        if ($secret === '' || $header === null) {
            return false;
        }
        $parts = [];
        foreach (explode(',', $header) as $kv) {
            [$k, $v] = array_pad(explode('=', trim($kv), 2), 2, '');
            $parts[$k] = $v;
        }
        if (empty($parts['t'])) {
            return false;
        }
        $expected = hash_hmac('sha256', $parts['t'] . '.' . $rawBody, $secret);
        $given = $parts['te'] ?? '';
        if ($given === '') {
            $given = $parts['li'] ?? '';
        }
        return $given !== '' && hash_equals($expected, $given);
    }

    private static function authHeader(): array
    {
        return ['Authorization' => 'Basic ' . base64_encode(Config::get('payments.paymongo_secret') . ':')];
    }
}

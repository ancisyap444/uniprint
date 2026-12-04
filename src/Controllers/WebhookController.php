<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Services\Jobs;
use UniPrint\Services\Payments;

/**
 * POST /api/webhooks/paymongo
 *
 * A webhook is the reverse of a normal API call: PayMongo calls US when something happens.
 * After a student pays, PayMongo sends the event "checkout_session.payment.paid".
 * We trust it only if the Paymongo-Signature header matches an HMAC-SHA256 of the body
 * computed with our webhook secret. (Needs a public URL, so it works on the live server.)
 */
final class WebhookController
{
    public function paymongo(Request $r): array
    {
        if (!Payments::verifyWebhookSignature($r->header('paymongo-signature'), $r->rawBody())) {
            throw new ApiException(401, 'invalid_signature', 'Webhook signature check failed.');
        }
        $event = json_decode($r->rawBody(), true);
        $type = $event['data']['attributes']['type'] ?? '';
        if ($type !== 'checkout_session.payment.paid') {
            return ['received' => true, 'ignored' => $type];
        }

        $session = $event['data']['attributes']['data'] ?? [];
        $sessionId = $session['id'] ?? '';
        $paymentId = $session['attributes']['payments'][0]['id'] ?? null;

        $ref = Database::value('SELECT ref FROM print_jobs WHERE payment_ref = ?', [$sessionId]);
        if ($ref) {
            $job = Jobs::find((string) $ref);
            if ($job['status'] === 'pending_payment') {      // idempotent: a repeated webhook does nothing
                Jobs::transition($job, 'queued', null, ['payment_txn_id' => $paymentId]);
            }
        }
        return ['received' => true];
    }
}

<?php

namespace App\Http\Controllers;

use App\Jobs\Inbound\ProcessThreePlWebhookJob;
use App\Models\EcomAccount;
use App\Models\WebhookLog;
use App\Services\Ecom\ThreePl\ThreePlProviders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A 3PL (WareIQ, ShipBob, ...) calls this when one of its orders changes, so
 * shipments, tracking and delivery reach the ERP at once instead of at the next
 * scheduled sync. The call only says which order changed: the order is then read
 * from the 3PL's API, so nothing in the body is trusted for data.
 *
 * One address per 3PL account: /api/webhooks/3pl/{account id}. How a call is
 * checked against the account's webhook secret is up to the 3PL's provider
 * (WareIQ: a header with the secret; ShipBob: a signature).
 */
class ThreePlWebhookController extends Controller
{
    public function status(Request $request, int $account): Response
    {
        $ecom    = EcomAccount::forDriver('3pl')->active()->find($account);
        $secret  = (string) $ecom?->decryptedWebhookSecret();
        $raw     = $request->getContent();
        $headers = array_map(fn ($values) => (string) ($values[0] ?? ''), $request->headers->all());

        $provider = $ecom === null ? null : app(ThreePlProviders::class)->for($ecom);

        // Same answer for an unknown account, no secret set and a wrong secret.
        if ($provider === null || $secret === '' || !$provider->verifyWebhook($raw, $headers, $secret)) {
            return response('Unauthorized.', 401);
        }

        // Some 3PLs resend a call with the same id (ShipBob: webhook-id).
        $callId = ($headers['webhook-id'] ?? '') !== '' ? substr($headers['webhook-id'], 0, 100) : null;
        if ($callId !== null && WebhookLog::where('shopify_webhook_id', $callId)->exists()) {
            return response('Already received.', 200);
        }

        $target = $provider->webhookTarget($headers, (array) $request->json()->all());

        $log = WebhookLog::create([
            'source'             => '3pl',
            'topic'              => 'order_status',
            'shopify_webhook_id' => $callId,
            'shop_domain'        => $ecom->name,
            'payload'            => $raw,
            'hmac_valid'         => true,
            'processed'          => false,
        ]);

        if ($target === null) {
            // Nothing to do, and not an error: the Webhooks page counts processing_error as one.
            $log->update(['processed' => true]);

            return response('Ignored.', 200);
        }

        ProcessThreePlWebhookJob::dispatch($log->id, $ecom->id, $target['reference'] ?? null, $target['order_id'] ?? null);
        $log->update(['job_dispatched_at' => now()]);

        return response('OK', 200);
    }
}

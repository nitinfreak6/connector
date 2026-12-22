<?php

namespace App\Http\Middleware;

use App\Services\ConnectorAccountContext;
use App\Services\ConnectorRegistry;
use App\Services\Ecom\EcomInterface;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Driver-agnostic webhook verification.
 *
 * Replaces VerifyShopifyWebhook. The shop type comes from the webhook address
 * (webhooks/{driver}/...). The signature header is read from that driver's
 * registry config, and verification is delegated to its adapter via
 * EcomInterface::verifyWebhook() — so a new ecom platform needs no middleware
 * change, only its verifyWebhook() implementation and a
 * 'webhooks.signature_header' entry in config/connectors.php.
 */
class VerifyEcomWebhook
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorAccountContext $accountContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $driver = strtolower((string) $request->route('driver'));
        if (!$this->registry->hasAdapter($driver)) {
            $driver = $this->settings->ecomDriver();
        }

        return $this->accountContext->withEcomDriver($driver, fn () => $this->verify($request, $next, $driver));
    }

    private function verify(Request $request, Closure $next, string $driver): Response
    {
        $this->accountContext->bindFromShopDomain($request->header('X-Shopify-Shop-Domain', ''));

        try {
            $cfg    = $this->registry->webhookConfig($driver);
            $header = $cfg['signature_header'] ?? null;

            if (!$header) {
                abort(500, "No webhook signature header configured for ecom driver [{$driver}].");
            }

            $rawBody   = $request->getContent();
            $signature = $request->header($header, '');

            // Resolved here, once the calling store is selected.
            if (!app(EcomInterface::class)->verifyWebhook($rawBody, $signature)) {
                abort(401, 'Invalid webhook signature.');
            }

            $request->attributes->set('raw_body', $rawBody);

            return $next($request);
        } finally {
            $this->accountContext->clear();
        }
    }
}

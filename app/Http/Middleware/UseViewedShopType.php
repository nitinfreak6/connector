<?php

namespace App\Http\Middleware;

use App\Models\EcomAccount;
use App\Services\ConnectorAccountContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Screens show one shop type at a time: the store being opened, else the one
 * picked in the sidebar, else the one from Global Settings.
 */
class UseViewedShopType
{
    public const SESSION_KEY = 'shop_type';

    public function __construct(private readonly ConnectorAccountContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->route('account');

        if ($account instanceof EcomAccount) {
            $this->context->setEcomDriverScope($account->driver);
        } elseif ($picked = $request->session()->get(self::SESSION_KEY)) {
            if (in_array($picked, $this->context->activeEcomDrivers(), true)) {
                $this->context->setEcomDriverScope($picked);
            }
        }

        try {
            return $next($request);
        } finally {
            $this->context->setEcomDriverScope(null);
        }
    }
}

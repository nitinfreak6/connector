<?php

namespace App\Http\Controllers\Dashboard\Concerns;

use App\Services\ConnectorAccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait RunsForAllConnectorAccounts
{
    /**
     * Run once per active Shopify account unless already inside an account loop (cron/UI).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function whenNotAccountLoop(Request $request, callable $action): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        if ($request->attributes->get('_account_loop')) {
            return $action($request);
        }

        return $this->forAllAccounts($request, function ($req) use ($action) {
            $req->attributes->set('_account_loop', true);

            return $action($req);
        });
    }

    /**
     * Run for every configured ecom store (fetch from Shopify — one pass per store).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllEcomStores(Request $request, callable $action): JsonResponse
    {
        $ctx = app(ConnectorAccountContext::class);

        if (!$ctx->usesAccounts()) {
            $response = $action($request);

            return $response instanceof JsonResponse
                ? $response
                : response()->json(['level' => 'success', 'message' => 'OK']);
        }

        $messages     = [];
        $hasError     = false;
        $totalFetched = 0;
        $refreshTable = false;

        $ctx->runForEachConfiguredEcomStore(function ($ecom) use ($request, $action, &$messages, &$hasError, &$totalFetched, &$refreshTable) {
            $response = $action($request);

            if ($response instanceof JsonResponse) {
                $data    = $response->getData(true);
                $level   = $data['level'] ?? ($response->getStatusCode() >= 400 ? 'error' : 'success');
                $message = trim((string) ($data['message'] ?? ''));
                $label   = $ecom
                    ? ($ecom->name ?: $ecom->shopHandle())
                    : app(ConnectorAccountContext::class)->pairLabel();

                $messages[] = ($label ?: 'Store') . ': ' . ($message !== '' ? $message : 'OK');
                $totalFetched += (int) ($data['fetched'] ?? 0);
                $refreshTable = $refreshTable || !empty($data['refresh_table']);

                if ($level === 'error') {
                    $hasError = true;
                }
            }
        });

        return response()->json([
            'level'         => $hasError ? 'error' : 'success',
            'message'       => implode("\n", $messages),
            'fetched'       => $totalFetched,
            'refresh_table' => $refreshTable || $totalFetched > 0,
        ]);
    }

    /**
     * Run for every ecom store in entity field config (fetch from Shopify).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllEntityEcomStores(
        Request $request,
        string $entityType,
        string $direction,
        callable $action
    ): JsonResponse {
        $ctx = app(ConnectorAccountContext::class);

        if (!$ctx->usesAccounts()) {
            $response = $action($request);

            return $response instanceof JsonResponse
                ? $response
                : response()->json(['level' => 'success', 'message' => 'OK']);
        }

        $messages     = [];
        $hasError     = false;
        $totalFetched = 0;
        $refreshTable = false;

        $ctx->runForEachConfiguredEntityStore($entityType, $direction, function ($ecom) use ($request, $action, &$messages, &$hasError, &$totalFetched, &$refreshTable) {
            $response = $action($request);

            if ($response instanceof JsonResponse) {
                $data    = $response->getData(true);
                $level   = $data['level'] ?? ($response->getStatusCode() >= 400 ? 'error' : 'success');
                $message = trim((string) ($data['message'] ?? ''));
                $label   = $ecom
                    ? ($ecom->name ?: $ecom->shopHandle())
                    : app(ConnectorAccountContext::class)->pairLabel();

                $messages[] = ($label ?: 'Store') . ': ' . ($message !== '' ? $message : 'OK');
                $totalFetched += (int) ($data['fetched'] ?? 0);
                $refreshTable = $refreshTable || !empty($data['refresh_table']);

                if ($level === 'error') {
                    $hasError = true;
                }
            }
        });

        return response()->json([
            'level'         => $hasError ? 'error' : 'success',
            'message'       => implode("\n", $messages),
            'fetched'       => $totalFetched,
            'refresh_table' => $refreshTable || $totalFetched > 0,
        ]);
    }

    /**
     * Run for every distinct ERP account in entity field config (fetch from ERP).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllEntityErpAccounts(
        Request $request,
        string $entityType,
        string $direction,
        callable $action
    ): JsonResponse {
        $ctx = app(ConnectorAccountContext::class);

        if (!$ctx->usesAccounts()) {
            $response = $action($request);

            return $response instanceof JsonResponse
                ? $response
                : response()->json(['level' => 'success', 'message' => 'OK']);
        }

        $messages     = [];
        $hasError     = false;
        $totalFetched = 0;
        $refreshTable = false;

        $ctx->runForEachConfiguredEntityErpAccount($entityType, $direction, function ($erp) use ($request, $action, &$messages, &$hasError, &$totalFetched, &$refreshTable) {
            $response = $action($request);

            if ($response instanceof JsonResponse) {
                $data    = $response->getData(true);
                $level   = $data['level'] ?? ($response->getStatusCode() >= 400 ? 'error' : 'success');
                $message = trim((string) ($data['message'] ?? ''));
                $label   = $erp ? $erp->displayLabel() : app(ConnectorAccountContext::class)->pairLabel();

                $messages[] = ($label ?: 'ERP') . ': ' . ($message !== '' ? $message : 'OK');
                $totalFetched += (int) ($data['fetched'] ?? 0);
                $refreshTable = $refreshTable || !empty($data['refresh_table']);

                if ($level === 'error') {
                    $hasError = true;
                }
            }
        });

        $level = $hasError ? 'error' : ($totalFetched > 0 || $refreshTable ? 'success' : 'info');

        return response()->json([
            'level'         => $level,
            'message'       => implode("\n", $messages),
            'fetched'       => $totalFetched,
            'refresh_table' => $refreshTable || $totalFetched > 0,
        ]);
    }

    /**
     * Run for every entity field-config store×ERP pair (push / ERP fetch).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllEntityPairs(
        Request $request,
        string $entityType,
        string $direction,
        callable $action
    ): JsonResponse {
        $ctx = app(ConnectorAccountContext::class);

        if (!$ctx->usesAccounts()) {
            $response = $action($request);

            return $response instanceof JsonResponse
                ? $response
                : response()->json(['level' => 'success', 'message' => 'OK']);
        }

        $messages      = [];
        $hasError      = false;
        $totalFetched  = 0;
        $refreshTable  = false;
        $hasWarning    = false;

        $ctx->runForEachConfiguredEntityPair($entityType, $direction, function ($pair) use ($request, $action, &$messages, &$hasError, &$totalFetched, &$refreshTable, &$hasWarning) {
            $response = $action($request);

            if ($response instanceof JsonResponse) {
                $data      = $response->getData(true);
                $level     = $data['level'] ?? ($response->getStatusCode() >= 400 ? 'error' : 'success');
                $message   = trim((string) ($data['message'] ?? ''));
                $label     = app(ConnectorAccountContext::class)->pairLabel();

                $messages[] = ($label ?: 'Connection') . ': ' . ($message !== '' ? $message : 'OK');
                $totalFetched += (int) ($data['fetched'] ?? 0);
                $refreshTable = $refreshTable || !empty($data['refresh_table']);

                if ($level === 'error') {
                    $hasError = true;
                } elseif ($level === 'warning') {
                    $hasWarning = true;
                }
            }
        });

        $level = $hasError ? 'error' : ($hasWarning ? 'warning' : ($totalFetched > 0 || $refreshTable ? 'success' : 'info'));

        return response()->json([
            'level'         => $level,
            'message'       => implode("\n", $messages),
            'fetched'       => $totalFetched,
            'refresh_table' => $refreshTable || $totalFetched > 0,
        ]);
    }

    /**
     * Run for every ecom store in product field config (fetch from Shopify).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllProductEcomStores(Request $request, callable $action): JsonResponse
    {
        return $this->forAllEntityEcomStores($request, 'product', 'ecom_to_erp', $action);
    }

    /**
     * Run for every product field-config store×ERP pair (push).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllProductPairs(Request $request, callable $action): JsonResponse
    {
        $settings = app(\App\Services\SettingsService::class);
        $syncMode = $settings->productSyncMode();

        $direction = match (true) {
            $syncMode === 'bidirectional' => $request->input('direction') === 'ecom_to_erp'
                ? 'ecom_to_erp'
                : 'erp_to_ecom',
            $syncMode === 'ecom_to_erp' => 'ecom_to_erp',
            default                     => 'erp_to_ecom',
        };

        return $this->forAllEntityPairs($request, 'product', $direction, $action);
    }

    /**
     * Run for every configured store×ERP pair (push / ERP-scoped actions).
     *
     * @param  callable(Request): JsonResponse|\Illuminate\Http\RedirectResponse  $action
     */
    protected function forAllAccounts(Request $request, callable $action): JsonResponse
    {
        $ctx = app(ConnectorAccountContext::class);

        if (!$ctx->usesAccounts()) {
            $response = $action($request);

            return $response instanceof JsonResponse
                ? $response
                : response()->json(['level' => 'success', 'message' => 'OK']);
        }

        $messages = [];
        $hasError = false;

        $ctx->runForEachActivePair(function ($pair) use ($request, $action, &$messages, &$hasError) {
            $response = $action($request);

            if ($response instanceof JsonResponse) {
                $data      = $response->getData(true);
                $level     = $data['level'] ?? ($response->getStatusCode() >= 400 ? 'error' : 'success');
                $message   = trim((string) ($data['message'] ?? ''));
                $label     = app(ConnectorAccountContext::class)->pairLabel();

                $messages[] = ($label ?: 'Connection') . ': ' . ($message !== '' ? $message : 'OK');

                if ($level === 'error') {
                    $hasError = true;
                }
            }
        });

        return response()->json([
            'level'   => $hasError ? 'error' : 'success',
            'message' => implode("\n", $messages),
        ]);
    }
}

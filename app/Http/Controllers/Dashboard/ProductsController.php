<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dashboard\Concerns\HandlesAjaxSyncResponses;
use App\Jobs\Ecom\FetchEcomProductsJob;
use App\Jobs\Erp\FetchErpProductsJob;
use App\Models\ErpAccount;
use App\Models\ProductCache;
use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\SettingsService;
use App\Services\Sync\EcomToErpProductState;
use App\Services\Sync\ProductSyncService;
use App\Support\ErpId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductsController extends Controller
{
    use HandlesAjaxSyncResponses;
    use Concerns\RunsForAllConnectorAccounts;
    use Concerns\ResolvesSyncListingContext;

    public function __construct(
        private readonly SettingsService $settings,
    ) {}

    public function index(Request $request)
    {
        if ($redirect = $this->redirectIfStaleListingDirection($request, 'product', 'dashboard.products')) {
            return $redirect;
        }

        $ctx = $this->listingContext($request);

        $products = $this->queryProducts(
            $ctx['syncMode'],
            $ctx['search'],
            $ctx['status'],
            $ctx['perPage'],
            $ctx['direction']
        );

        $stats = match($ctx['syncMode']) {
            'erp_to_ecom'   => $this->getErpToEcomStats(),
            'ecom_to_erp'   => $this->getEcomToErpStats(),
            'bidirectional' => $this->getBidirectionalStats(),
            default         => [],
        };

        return view('dashboard.products', array_merge($ctx, compact('products', 'stats')));
    }

    public function rows(Request $request): JsonResponse
    {
        $ctx = $this->listingContext($request);

        $products = $this->queryProducts(
            $ctx['syncMode'],
            $ctx['search'],
            $ctx['status'],
            $ctx['perPage'],
            $ctx['direction']
        );

        return response()->json([
            'html' => $this->renderProductsRowsHtml($products, $ctx),
        ]);
    }

    private function listingContext(Request $request): array
    {
        $filters = $this->syncListingFilters($request, 'product');

        return array_merge($filters, [
            'shopifyStore' => $this->settings->shopifyShop() ?: config('shopify.shop', '—'),
        ]);
    }

    private function queryProducts(string $syncMode, ?string $search, string $status, int $perPage, string $direction)
    {
        return match($syncMode) {
            'erp_to_ecom'   => $this->getErpToEcomProducts($search, $status, $perPage),
            'ecom_to_erp'   => $this->getEcomToErpProducts($search, $status, $perPage),
            'bidirectional' => $this->getBidirectionalProducts($search, $status, $perPage, $direction),
            default         => collect([]),
        };
    }

    private function renderProductsRowsHtml($products, array $ctx): string
    {
        return view('dashboard.partials.products-table-rows', array_merge($ctx, [
            'products' => $products,
        ]))->render();
    }

    private function renderProductRowHtml($product, array $ctx): string
    {
        return view('dashboard.partials.products-table-row', array_merge($ctx, [
            'product'  => $product,
            'rowIndex' => abs(crc32(
                ($product->ecom_id ?? $product->ecom_product_id ?? $product->erp_id ?? $product->odoo_id ?? '0')
            )),
        ]))->render();
    }

    private function findEcomToErpProductRow(string $ecomId)
    {
        $query = SyncMapping::where('sync_mappings.entity_type', 'product')
            ->where('sync_mappings.ecom_id', (string) $ecomId)
            ->whereIn('sync_mappings.last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
            ->leftJoin('product_cache', function ($join) {
                $join->on('product_cache.ecom_product_id', '=', 'sync_mappings.ecom_id');
            })
            ->select([
                'sync_mappings.*',
                'product_cache.name as product_name',
                'product_cache.default_code as sku',
                'product_cache.ecom_status as cache_ecom_status',
                'product_cache.ecom_message as cache_ecom_message',
            ]);

        $validPairs = app(\App\Services\ConnectorAccountContext::class)->configuredEntityPairs('product', 'ecom_to_erp');
        if ($validPairs->isNotEmpty()) {
            \App\Services\Sync\EntityPairScope::applyListingFilter($query, 'product', 'ecom_to_erp');
        }

        $product = $query->orderByDesc('sync_mappings.last_synced_at')->first();

        if (!$product) {
            return null;
        }

        $product->display_status = EcomToErpProductState::displayStatus($product);
        $product->sync_message   = $product->display_status === \App\Services\Sync\SyncEntityState::STATUS_SENT
            ? null
            : ($product->sync_message ?: ($product->cache_ecom_message ?? null));

        return $product;
    }

    // ── Fetch: ERP → cache only (no push) ───────────────────────────────────
    public function fetch(Request $request)
    {
        if (!$request->attributes->get('_account_loop')) {
            return $this->forAllEntityErpAccounts($request, 'product', 'erp_to_ecom', function ($req) {
                $req->attributes->set('_account_loop', true);

                return $this->fetch($req);
            });
        }

        // Use ProductCacheService directly instead of FetchErpProductsJob
        // to avoid ShouldBeUnique lock issues and ensure autoPush is never triggered.
        try {
            $erp   = app(\App\Services\Erp\ErpInterface::class);
            $cache = app(\App\Services\ProductCacheService::class);
            $state = \App\Models\SyncQueueState::forType('products');

            $ctx = app(\App\Services\ConnectorAccountContext::class);
            $needsFullSync = $request->boolean('full')
                || ProductCache::needsFullSyncForErpAccount($ctx->erpAccountId());

            if ($needsFullSync) {
                return $this->fetchAllErpProducts($request, $erp, $cache, $state);
            }

            $writeDate = $state->getErpWriteDate();
            $products  = $erp->getProductsModifiedSince($writeDate);

            if ($products === []) {
                // Baseline cursor but ERP returned nothing — retry as full import.
                if ($writeDate <= '2000-01-01 00:00:01') {
                    return $this->fetchAllErpProducts($request, $erp, $cache, $state);
                }

                $state->markComplete($writeDate, 'nothing_changed');

                return $this->productActionResponse(
                    $request,
                    'info',
                    'No new or updated products in ' . $this->settings->erpDisplayName() . ' since last sync.',
                    ['fetched' => 0]
                );
            }

            $fetched         = 0;
            $latestWriteDate = $writeDate;

            foreach ($products as $product) {
                $cache->cacheProduct($product);
                $fetched++;
                if (($product['write_date'] ?? '') > $latestWriteDate) {
                    $latestWriteDate = $product['write_date'];
                }
            }

            // Advance cursor by 1 second
            $cursor = date('Y-m-d H:i:s', strtotime($latestWriteDate) + 1);
            $state->markComplete($cursor, "synced:{$fetched}");

            return $this->productActionResponse(
                $request,
                'success',
                "{$fetched} product(s) fetched from " . $this->settings->erpDisplayName() . '. Use "Push to ' . $this->settings->ecomDisplayName() . '" to sync.',
                ['fetched' => $fetched, 'refresh_table' => true]
            );

        } catch (\Throwable $e) {
            return $this->productActionResponse(
                $request,
                'error',
                'Fetch from ERP failed: ' . $e->getMessage(),
                status: 500
            );
        }
    }

    /** Full ERP product import — used when cache is empty or ?full=1 is passed. */
    private function fetchAllErpProducts(
        Request $request,
        \App\Services\Erp\ErpInterface $erp,
        \App\Services\ProductCacheService $cache,
        \App\Models\SyncQueueState $state,
    ): RedirectResponse|JsonResponse {
        $pageSize        = max(1, (int) config('sync.product_page_size', 100));
        $offset          = 0;
        $fetched         = 0;
        $latestWriteDate = '2000-01-01 00:00:00';

        do {
            $products = $erp->getAllActiveProducts($offset, $pageSize);

            if ($products === []) {
                break;
            }

            foreach ($products as $product) {
                $cache->cacheProduct($product);
                $fetched++;

                if (($product['write_date'] ?? '') > $latestWriteDate) {
                    $latestWriteDate = $product['write_date'];
                }
            }

            $offset += count($products);
        } while (count($products) === $pageSize);

        if ($fetched === 0) {
            $state->markComplete($latestWriteDate, 'api_empty:0');

            return $this->productActionResponse(
                $request,
                'warning',
                'No products returned from ' . $this->settings->erpDisplayName()
                    . '. Check ERP credentials and that Items exist in this ERP account.',
                ['fetched' => 0]
            );
        }

        $cursor = date('Y-m-d H:i:s', strtotime($latestWriteDate) + 1);
        $state->markComplete($cursor, "full_sync:{$fetched}");

        return $this->productActionResponse(
            $request,
            'success',
            "{$fetched} product(s) fetched from " . $this->settings->erpDisplayName() . ' (full sync). Use "Push to ' . $this->settings->ecomDisplayName() . '" to sync.',
            ['fetched' => $fetched, 'refresh_table' => true]
        );
    }

    // ── Pull: Ecom → local (fetch only, no push to ERP) ─────────────────────
    public function pull(Request $request)
    {
        if (!$request->attributes->get('_account_loop')) {
            return $this->forAllProductEcomStores($request, function ($req) {
                $req->attributes->set('_account_loop', true);

                return $this->pull($req);
            });
        }

        try {
            FetchEcomProductsJob::dispatchSync(fullSync: false);

            $notes = \App\Models\SyncQueueState::forType('products')->fresh()->notes ?? '';

            if ($notes === 'api_empty:0') {
                return $this->productActionResponse(
                    $request,
                    'warning',
                    'No products returned from ' . $this->settings->ecomDisplayName()
                        . '. Check the store API token, scopes, and that products exist in Shopify.',
                    ['fetched' => 0]
                );
            }

            if (str_starts_with($notes, 'checked:')) {
                preg_match('/checked:(\d+)(?::skipped:(\d+))?/', $notes, $m);
                $checked = (int) ($m[1] ?? 0);
                $skipped = (int) ($m[2] ?? 0);

                return $this->productActionResponse(
                    $request,
                    'info',
                    "{$checked} product(s) checked from " . $this->settings->ecomDisplayName()
                        . " — none changed since last fetch" . ($skipped > 0 ? " ({$skipped} unchanged)." : '.'),
                    ['fetched' => 0, 'checked' => $checked, 'skipped' => $skipped]
                );
            }

            if ($notes === 'nothing_changed' || str_starts_with($notes, 'fetched:0')) {
                return $this->productActionResponse(
                    $request,
                    'info',
                    'No new or updated products in ' . $this->settings->ecomDisplayName() . ' since last sync.',
                    ['fetched' => 0]
                );
            }

            if (str_starts_with($notes, 'fetched:')) {
                preg_match('/fetched:(\d+)(?::skipped:(\d+))?/', $notes, $m);
                $fetched = (int) ($m[1] ?? 0);
                $skipped = isset($m[2]) ? (int) $m[2] : 0;
                $skipNote = $skipped > 0 ? " ({$skipped} unchanged skipped)" : '';
                return $this->productActionResponse(
                    $request,
                    'success',
                    "{$fetched} product(s) updated{$skipNote}. Click Push to " . $this->settings->erpDisplayName() . ' to sync.',
                    ['fetched' => $fetched, 'skipped' => $skipped, 'refresh_table' => true]
                );
            }

            return $this->productActionResponse(
                $request,
                'success',
                'Products fetched from ' . $this->settings->ecomDisplayName() . '. Click Push to ' . $this->settings->erpDisplayName() . '.',
                ['refresh_table' => true]
            );
        } catch (\Throwable $e) {
            return $this->productActionResponse(
                $request,
                'error',
                'Fetch from ' . $this->settings->ecomDisplayName() . ' failed: ' . $e->getMessage(),
                status: 500
            );
        }
    }

    // ── Post all: direction-aware push ───────────────────────────────────────
    // ecom_to_erp: push pulled Shopify products → Odoo
    // erp_to_ecom: push cached Odoo products → Shopify
    public function postAll(Request $request)
    {
        if (!$request->attributes->get('_account_loop')) {
            return $this->forAllProductPairs($request, function ($req) {
                $req->attributes->set('_account_loop', true);

                return $this->postAll($req);
            });
        }

        $syncMode   = $this->settings->productSyncMode();
        $ecomDriver = $this->settings->ecomDriver();
        $pushDirection = $syncMode === 'bidirectional'
            ? ($request->input('direction') === 'ecom_to_erp' ? 'ecom_to_erp' : 'erp_to_ecom')
            : $syncMode;

        // ── Shopify → Odoo (ecom_to_erp) ─────────────────────────────────
        if ($pushDirection === 'ecom_to_erp') {
            $this->ensurePendingPairMappingsForCurrentStore();
            $pending = $this->ecomToErpPushableQuery()->get();

            if ($pending->isEmpty()) {
                return $this->productActionResponse(
                    $request,
                    'info',
                    'No products pending push to ' . $this->settings->erpDisplayName() . '. Run "Fetch from ' . $this->settings->ecomDisplayName() . '" first, or retry failed products.',
                    ['pushed' => 0]
                );
            }

            $pushed      = 0;
            $failed      = 0;
            $ecom        = app(\App\Services\Ecom\EcomInterface::class);
            $syncService = app(ProductSyncService::class);

            foreach ($pending as $mapping) {
                try {
                    $mapping->bindToContext();

                    SyncMapping::ensureForCurrentPair('product', [
                        'ecom_id'     => (string) $mapping->ecom_id,
                        'ecom_driver' => $mapping->ecom_driver
                            ?? app(\App\Services\SettingsService::class)->ecomDriver(),
                    ]);

                    // Fetch fresh product data from ecom
                    $ecomProduct = $ecom->getProduct($mapping->ecom_id);

                    if (empty($ecomProduct)) {
                        $meta = is_array($mapping->metadata)
                            ? $mapping->metadata
                            : json_decode($mapping->metadata ?? '{}', true);
                        $ecomProduct = $meta['product'] ?? $meta;
                    }

                    if (empty($ecomProduct)) {
                        \Illuminate\Support\Facades\Log::warning("postAll ecom_to_erp: no data for ecom#{$mapping->ecom_id}");
                        $failed++;
                        continue;
                    }

                    // Config-driven push — same path as webhooks (product_field_configs)
                    $syncService->syncEcomProductToErp($ecomProduct);

                    $pushed++;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("postAll ecom_to_erp: failed for ecom#{$mapping->ecom_id}: " . $e->getMessage());
                    EcomToErpProductState::markFailed($mapping->ecom_id, $e->getMessage());
                    $failed++;
                }
            }

            $msg = "{$pushed} product(s) pushed to " . $this->settings->erpDisplayName() . ".";
            if ($failed) {
                $msg .= " {$failed} failed — check logs.";
            }

            return $this->productActionResponse(
                $request,
                $failed ? 'warning' : 'success',
                $msg,
                ['pushed' => $pushed, 'failed' => $failed, 'refresh_table' => true]
            );
        }

        // ── ERP → Ecom (erp_to_ecom or bidirectional) ───────────────────
        $ecomJobClass = app(\App\Services\ConnectorRegistry::class)->job($ecomDriver, 'push_product');

        if (!$ecomJobClass) {
            return $this->productActionResponse(
                $request,
                'error',
                "No push job registered for ecom driver [{$ecomDriver}]."
            );
        }

        $amazonEnabled = $this->settings->isAmazonChannelEnabled();

        // Push pending, updated, and legacy failed rows (scoped to current ERP account).
        $erpIdCol  = ProductCache::erpIdColumn();
        $erpDriver = $this->settings->erpDriver();
        $ctx       = app(\App\Services\ConnectorAccountContext::class);
        $erpIds    = SyncMapping::where('entity_type', 'product')
            ->where('erp_driver', $erpDriver)
            ->whereNotNull('erp_id')
            ->when($ctx->erpAccountId(), fn ($q) => $q->where('erp_account_id', $ctx->erpAccountId()))
            ->pluck('erp_id')
            ->unique()
            ->values();

        $records = ProductCache::query()
            ->forErpToEcomListing()
            ->when(
                $ctx->erpAccountId() && ProductCache::hasErpAccountColumn(),
                fn ($q) => $q->where('erp_account_id', $ctx->erpAccountId())
            )
            ->when($erpIds->isNotEmpty(), fn ($q) => $q->whereIn($erpIdCol, $erpIds))
            ->get();

        if ($records->isEmpty()) {
            return $this->productActionResponse(
                $request,
                'info',
                'No products pending push. Fetch from ' . $this->settings->erpDisplayName() . ' first.',
                ['queued' => 0]
            );
        }

        $queued  = 0;
        $failed  = 0;
        $skipped = 0;
        $lastError = null;

        foreach ($records as $record) {
            $erpId = ErpId::normalize($record->$erpIdCol);
            if ($erpId === 0 || $erpId === '0' || $erpId === '') {
                continue;
            }

            $keys           = ['erp_id' => (string) $erpId, 'erp_driver' => $erpDriver];
            $accountMapping = SyncMapping::claimErpFetchForCurrentPair('product', $keys);

            // Skip if already sent to this store and ERP write_date unchanged since last fetch.
            if ($accountMapping?->ecom_status === ProductCache::STATUS_SENT && $record->fetched_at) {
                $product      = app(\App\Services\Erp\ErpInterface::class)->getProductById($erpId);
                $erpWriteDate = $product['write_date'] ?? null;
                if ($erpWriteDate && !\Carbon\Carbon::parse($erpWriteDate)->isAfter(\Carbon\Carbon::parse($record->fetched_at))) {
                    $skipped++;
                    continue;
                }
            }

            try {
                $recordAccountId = ProductCache::hasErpAccountColumn()
                    ? ($record->erp_account_id ?? $ctx->erpAccountId())
                    : $ctx->erpAccountId();
                SyncMapping::bindProductContextForErpId($erpId, 'erp_to_ecom', $recordAccountId);
                SyncMapping::claimErpFetchForCurrentPair('product', $keys);
                $ecomJobClass::dispatchSync($erpId);
                $queued++;
            } catch (\Throwable $e) {
                $failed++;
                $lastError = $e->getMessage();
                \Illuminate\Support\Facades\Log::error(
                    "postAll erp_to_ecom: failed for erp#{$erpId}: " . $e->getMessage()
                );
            }

            if ($amazonEnabled) {
                try {
                    \App\Jobs\Amazon\PushProductToAmazonJob::dispatchSync($erpId);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error(
                        "postAll amazon: failed for erp#{$erpId}: " . $e->getMessage()
                    );
                }
            }
        }

        if ($queued === 0 && $failed === 0) {
            return $this->productActionResponse(
                $request,
                'info',
                "All products already pushed and unchanged." . ($skipped > 0 ? " {$skipped} skipped." : ''),
                ['queued' => 0, 'skipped' => $skipped, 'refresh_table' => true]
            );
        }

        $skipNote = $skipped > 0 ? " ({$skipped} already up to date skipped)" : '';
        $msg      = "{$queued} product(s) pushed to " . $this->settings->ecomDisplayName() . ".{$skipNote}";
        if ($failed > 0) {
            $msg .= " {$failed} failed.";
            if ($lastError) {
                $msg .= ' ' . \Illuminate\Support\Str::limit($lastError, 240);
            }
        }

        $level = $failed > 0 ? ($queued > 0 ? 'warning' : 'error') : 'success';

        return $this->productActionResponse(
            $request,
            $level,
            $msg,
            ['queued' => $queued, 'failed' => $failed, 'skipped' => $skipped, 'refresh_table' => true]
        );
    }

    // ── Show product detail ───────────────────────────────────────────────────

    public function show(Request $request, string $id)
    {
        $syncMode = $this->settings->productSyncMode();

        if ($syncMode === 'ecom_to_erp') {
            return $this->showEcomToErp($request, $id);
        }

        return $this->showErpToEcom($request, ErpId::normalize($id));
    }

    private function erpAccountIdFromRequest(Request $request): ?int
    {
        $raw = $request->query('erp_account_id') ?? $request->input('erp_account_id');

        return ($raw !== null && $raw !== '') ? (int) $raw : null;
    }

    private function bindProductContextForErpId(int|string $erpId, ?int $erpAccountId = null): ?int
    {
        SyncMapping::bindProductContextForErpId($erpId, 'erp_to_ecom', $erpAccountId);

        return $erpAccountId ?? app(ConnectorAccountContext::class)->erpAccountId();
    }

    /** @return array{0: int|string, 1: ?int} */
    private function productShowRouteParams(int|string $erpId, ?int $erpAccountId): array
    {
        $params = ['odooId' => $erpId];

        if ($erpAccountId) {
            $params['erp_account_id'] = $erpAccountId;
        }

        return $params;
    }

    private function showErpToEcom(Request $request, int|string $erpId)
    {
        if ($erpId === 0 || $erpId === '0') {
            return redirect()->route('dashboard.products')
                ->with('error', 'Invalid product ID.');
        }

        $lookup       = (string) $erpId;
        $erpAccountId = $this->bindProductContextForErpId($erpId, $this->erpAccountIdFromRequest($request));
        $productCache = ProductCache::findByErpId($erpId, $erpAccountId);

        if (!$productCache || !$productCache->cacheExists()) {
            try {
                if ($productCache?->default_code) {
                    $this->bindProductContextForErpId($productCache->default_code, $erpAccountId);
                }

                $productCache = app(\App\Services\ProductCacheService::class)
                    ->fetchAndCacheSingle($erpId, forceRefetch: true);

                $erpId        = ErpId::normalize($productCache->{ProductCache::erpIdColumn()} ?? $erpId);
                $erpAccountId = $productCache->erp_account_id ?? $erpAccountId;
                $lookup       = (string) $erpId;
            } catch (\Throwable $e) {
                return redirect()->route('dashboard.products')
                    ->with('error', "Product #{$lookup} not found in {$this->settings->erpDisplayName()}: {$e->getMessage()}");
            }
        }

        if (ProductCache::hasErpAccountColumn() && $productCache->erp_account_id) {
            $productCache->loadMissing('erpAccount');
            $erpAccountId = $productCache->erp_account_id;
        }

        $data = $productCache->readCache();

        $syncLog = SyncLog::where('entity_type', 'product')
            ->where('entity_id', (string) $erpId)
            ->whereIn('direction', ['erp_to_ecom', 'odoo_to_shopify', 'erp_to_shopify'])
            ->latest()
            ->first();

        // Only build the outgoing payload when the product has actually been
        // pushed at least once. Before that the Shopify tab shows a placeholder.
        $ecomPayload = null;
        if ($syncLog) {
            // Prefer the exact payload that was sent (stored on the log row).
            // Fall back to rebuilding it live so the tab is never blank on old logs.
            if ($syncLog->request_payload) {
                $decoded     = json_decode($syncLog->request_payload, true);
                $ecomPayload = $decoded ?? [];
            }

            if (empty($ecomPayload)) {
                try {
                    SyncMapping::bindProductContextForErpId($erpId);
                    $shopifyService = app(\App\Services\Shopify\ShopifyProductService::class);
                    $ecomPayload    = $shopifyService->buildPayload(
                        $data['template']         ?? [],
                        $data['variants']         ?? [],
                        $data['attribute_values'] ?? [],
                        ['vendors' => $data['vendors'] ?? []],
                    );
                } catch (\Throwable $e) {
                    $ecomPayload = ['_error' => $e->getMessage()];
                }
            }
        }

        $ecomResponse = null;
        if ($syncLog?->response_payload) {
            $ecomResponse = json_decode($syncLog->response_payload, true) ?? $syncLog->response_payload;
        }

        $odooId = $erpId;
        $shopifyStore = $this->settings->shopifyShop();
        $apiVersion  = $this->settings->shopifyVersion() ?: '2024-01';

        $syncMode = 'erp_to_ecom';
        $erpAccountLabel = $productCache->erpAccount?->displayLabel()
            ?? ($erpAccountId ? ErpAccount::find($erpAccountId)?->displayLabel() : null);

        return view('dashboard.products-detail', compact(
            'syncMode', 'erpId', 'odooId', 'data', 'shopifyStore', 'apiVersion', 'productCache', 'syncLog',
            'ecomPayload', 'ecomResponse', 'erpAccountId', 'erpAccountLabel'
        ));
    }

    private function showEcomToErp(Request $request, string $id)
    {
        $ids = [
            'ecom_account_id' => is_numeric($request->query('ecom_account_id')) ? (int) $request->query('ecom_account_id') : null,
            'erp_account_id'  => is_numeric($request->query('erp_account_id')) ? (int) $request->query('erp_account_id') : null,
        ];
        SyncMapping::bindAccountPair($ids['ecom_account_id'], $ids['erp_account_id']);

        $mapping = SyncMapping::resolveEntityRow(
            'product',
            $id,
            ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'],
            $ids['ecom_account_id'],
            $ids['erp_account_id'],
            'ecom_id',
        );

        if (!$mapping) {
            return redirect()->route('dashboard.products')->with('error', "No product mapping found for ID #{$id}.");
        }

        // ── Load cached JSON from storage (mirrors erp_to_ecom readCache) ──
        $filePath  = 'ecom_products/' . $mapping->ecom_id . '.json';
        $cacheData = null;

        if (Storage::disk('local')->exists($filePath)) {
            $raw       = Storage::disk('local')->get($filePath);
            $cacheData = $raw ? json_decode($raw, true) : null;
        }

        // Fallback: rebuild from SyncMapping metadata if file missing
        if (!$cacheData) {
            $meta      = is_array($mapping->metadata) ? $mapping->metadata : json_decode($mapping->metadata ?? '{}', true);
            $cacheData = [
                'fetched_at'  => $mapping->last_synced_at?->toISOString(),
                'ecom_id'     => $mapping->ecom_id,
                'ecom_driver' => $mapping->ecom_driver ?? $this->settings->ecomDriver(),
                'product'     => $meta,
            ];
        }

        // ── Push log (create/update) — includes failed attempts ──
        $pushLog = SyncLog::where('entity_type', 'product')
            ->where('entity_id', $mapping->ecom_id)
            ->whereIn('direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
            ->whereIn('action', ['create', 'update'])
            ->whereIn('status', ['success', 'failed'])
            ->latest()
            ->first();

        // What was sent TO the ERP and what ERP returned (only present after an actual push)
        $erpPayload = null;
        if ($pushLog?->request_payload) {
            $decoded    = json_decode($pushLog->request_payload, true) ?? [];
            $erpPayload = $this->resolveEcomToErpDisplayPayload($decoded);
            $erpPayload = $this->formatErpPayloadForDisplay($erpPayload);
        }

        // Rebuild from field config when no push log payload yet (preview or failed before RPC)
        if (empty($erpPayload) && !empty($cacheData['product'])) {
            try {
                $erpPayload = app(\App\Services\FieldMappingService::class)->buildErpProductPayload(
                    $cacheData['product'],
                    $this->settings->ecomDriver(),
                    $this->settings->erpDriver()
                );
                $erpPayload = $this->formatErpPayloadForDisplay(['values' => $erpPayload]);
            } catch (\Throwable $e) {
                $erpPayload = ['_error' => $e->getMessage()];
            }
        }

        $erpResponse = $pushLog?->response_payload
            ? (json_decode($pushLog->response_payload, true) ?? $pushLog->response_payload)
            : null;

        $shopifyStore = $this->settings->shopifyShop() ?: config('shopify.shop', '—');
        $apiVersion   = $this->settings->shopifyVersion() ?: '2024-01';

        return view('dashboard.products-detail', [
            'syncMode'     => 'ecom_to_erp',
            'erpId'        => $mapping->erp_id ?: null,
            'odooId'       => $mapping->erp_id ?: null,
            'ecomId'       => $mapping->ecom_id,
            'data'         => $cacheData,
            'productCache' => null,
            'syncLog'      => $pushLog,      // null until actually pushed to ERP
            'ecomPayload'  => $erpPayload,   // payload sent to ERP
            'ecomResponse' => $erpResponse,  // ERP response
            'mapping'      => $mapping,
            'shopifyStore' => $shopifyStore,
            'apiVersion'   => $apiVersion,
        ]);
    }

    // ── Single product actions ─────────────────────────────────────────────────

    public function fetchSingle(Request $request, string $erpId)
    {
        try {
            $cacheService = app(\App\Services\ProductCacheService::class);
            $erpId        = ErpId::normalize($erpId);
            $erpAccountId = $this->bindProductContextForErpId($erpId, $this->erpAccountIdFromRequest($request));
            $before       = ProductCache::findByErpId($erpId, $erpAccountId)?->fetched_at;

            $cache = $cacheService->fetchAndCacheSingle($erpId);

            // Detect if the cache was actually updated (fetched_at changed) or skipped
            $after = $cache->fresh()->fetched_at;
            $wasSkipped = $before && $after && \Carbon\Carbon::parse($before)->eq(\Carbon\Carbon::parse($after));
            $routeParams = $this->productShowRouteParams(
                $erpId,
                $cache->erp_account_id ?? $erpAccountId
            );

            if ($wasSkipped) {
                return redirect()->route('dashboard.products.show', $routeParams)->with('info', "Product #{$erpId} is up to date — no changes in " . $this->settings->erpDisplayName() . ".");
            }

            return redirect()->route('dashboard.products.show', $routeParams)->with('success', "Product #{$erpId} fetched from " . $this->settings->erpDisplayName() . '.');
        } catch (\Throwable $e) {
            return redirect()->route('dashboard.products.show', $this->productShowRouteParams(
                $erpId,
                $this->erpAccountIdFromRequest($request)
            ))->with('error', 'Fetch failed: ' . $e->getMessage());
        }
    }

    public function postSingle(Request $request, string $erpId)
    {
        $erpId        = ErpId::normalize($erpId);
        $erpAccountId = $this->bindProductContextForErpId($erpId, $this->erpAccountIdFromRequest($request));
        $ctx          = $this->listingContext($request);

        try {
            $ecomDriver   = $this->settings->ecomDriver();
            $ecomJobClass = app(\App\Services\ConnectorRegistry::class)->job($ecomDriver, 'push_product');

            if (!$ecomJobClass) {
                return $this->productActionResponse(
                    $request,
                    'error',
                    "No push job registered for driver [{$ecomDriver}]."
                );
            }

            $cache = ProductCache::findByErpId($erpId, $erpAccountId);

            if (!$cache?->cacheExists()) {
                try {
                    $cache = app(\App\Services\ProductCacheService::class)
                        ->fetchAndCacheSingle($erpId, forceRefetch: true);
                    $erpId        = ErpId::normalize($cache->{ProductCache::erpIdColumn()} ?? $erpId);
                    $erpAccountId = $cache->erp_account_id ?? $erpAccountId;
                } catch (\Throwable $e) {
                    return $this->productActionResponse(
                        $request,
                        'error',
                        "Product #{$erpId} has no cached data. Fetch from {$this->settings->erpDisplayName()} first. {$e->getMessage()}",
                        ['product_id' => $erpId, 'refresh_table' => true]
                    );
                }
            }

            if ($cache && $cache->ecom_status === ProductCache::STATUS_SENT) {
                $product      = app(\App\Services\Erp\ErpInterface::class)->getProductById($erpId);
                $erpWriteDate = $product['write_date'] ?? null;

                if ($erpWriteDate && $cache->fetched_at) {
                    $erpWrittenAt = \Carbon\Carbon::parse($erpWriteDate);
                    $fetchedAt    = \Carbon\Carbon::parse($cache->fetched_at);

                    if (!$erpWrittenAt->isAfter($fetchedAt)) {
                        return $this->productActionResponse(
                            $request,
                            'info',
                            "Product #{$erpId} already pushed and unchanged — skipped.",
                            array_merge(
                                $this->erpRowPayload($ctx, $erpId, $cache),
                                ['product_id' => $erpId, 'skipped' => true]
                            )
                        );
                    }
                }
            }

            $erpDriver = $this->settings->erpDriver();
            SyncMapping::bindProductContextForErpId($erpId, 'erp_to_ecom', $erpAccountId);
            SyncMapping::claimErpFetchForCurrentPair('product', [
                'erp_id'     => (string) $erpId,
                'erp_driver' => $erpDriver,
            ]);

            $ecomJobClass::dispatchSync($erpId);

            $cache = ProductCache::findByErpId($erpId, $erpAccountId);

            return $this->productActionResponse(
                $request,
                'success',
                "Product #{$erpId} pushed to " . $this->settings->ecomDisplayName() . '.',
                array_merge(
                    $this->erpRowPayload($ctx, $erpId, $cache),
                    ['product_id' => $erpId]
                )
            );
        } catch (\Throwable $e) {
            $cache = ProductCache::findByErpId($erpId, $erpAccountId);

            return $this->productActionResponse(
                $request,
                'error',
                'Push failed: ' . $e->getMessage(),
                array_merge(
                    $cache ? $this->erpRowPayload($ctx, $erpId, $cache) : [],
                    ['product_id' => $erpId, 'refresh_table' => true]
                ),
                status: 500
            );
        }
    }

    public function refresh(Request $request, string $erpId)
    {
        return $this->fetchSingle($request, $erpId);
    }

    // ── Private data helpers ──────────────────────────────────────────────────

    private function getErpToEcomProducts(?string $search, string $status, int $perPage)
    {
        $query = ProductCache::query()
            ->forErpToEcomListing()
            ->when(
                \App\Models\ErpAccount::active()->count() > 1 && ProductCache::hasErpAccountColumn(),
                fn ($q) => $q->with('erpAccount')
            )
            ->orderByDesc('fetched_at');

        if ($search) {
            $query->search($search);
        }

        if (in_array($status, ['sent', 'updated', 'pending'])) {
            if ($status === 'sent') {
                $query->ecomStatus(ProductCache::STATUS_SENT);
            } elseif ($status === 'updated') {
                $query->ecomStatus(ProductCache::STATUS_UPDATED);
            } else {
                $col = ProductCache::ecomStatusColumn();
                $query->where(function ($q) use ($col) {
                    $q->whereIn($col, [ProductCache::STATUS_PENDING, ProductCache::STATUS_FAILED])
                      ->orWhereNull($col);
                });
            }
        }

        return $this->attachErpAccountLabelsToProductCache(
            $query->paginate($perPage)->withQueryString()
        );
    }

    private function getEcomToErpProducts(?string $search, string $status, int $perPage)
    {
        $query = SyncMapping::where('sync_mappings.entity_type', 'product')
            ->whereIn('sync_mappings.last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
            ->with(['ecomAccount', 'erpAccount'])
            ->orderByDesc('sync_mappings.last_synced_at');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('sync_mappings.ecom_id', 'like', "%{$search}%")
                  ->orWhere('sync_mappings.erp_id', 'like', "%{$search}%")
                  ->orWhere('sync_mappings.ecom_handle', 'like', "%{$search}%");
            });
        }

        $query->leftJoin('product_cache', function ($join) {
            // Ecom → ERP cache rows are keyed by ecom_product_id (the fetch job
            // never sets erp_id on them), so join on the ecom id — the stable
            // shared key in this direction. Joining on erp_id silently misses
            // and the view falls back to the handle, showing a stale name.
            $join->on('product_cache.ecom_product_id', '=', 'sync_mappings.ecom_id');
        });

        $validPairs = app(\App\Services\ConnectorAccountContext::class)->configuredEntityPairs('product', 'ecom_to_erp');
        if ($validPairs->isNotEmpty()) {
            \App\Services\Sync\EntityPairScope::applyListingFilter($query, 'product', 'ecom_to_erp');
        }

        $query->select([
            'sync_mappings.*',
            'product_cache.name as product_name',
            'product_cache.default_code as sku',
            'product_cache.ecom_status as cache_ecom_status',
            'product_cache.ecom_message as cache_ecom_message',
        ]);

        if ($status !== 'all') {
            if ($status === 'sent' || $status === 'success') {
                $query->whereIn('sync_mappings.ecom_status', EcomToErpProductState::SYNCED_STATUSES);
            } elseif ($status === 'updated') {
                $query->where('sync_mappings.ecom_status', EcomToErpProductState::STATUS_UPDATED);
            } elseif ($status === 'pending') {
                $query->where(function ($q) {
                    $q->whereIn('sync_mappings.ecom_status', [
                        EcomToErpProductState::STATUS_PENDING,
                        EcomToErpProductState::STATUS_FAILED,
                    ])->orWhereNull('sync_mappings.ecom_status');
                });
            }
        }

        $results = $query->paginate($perPage)->withQueryString();

        $results->getCollection()->transform(function ($product) {
            $product->display_status = EcomToErpProductState::displayStatus($product);

            if ($product->display_status === \App\Services\Sync\SyncEntityState::STATUS_SENT) {
                $product->sync_message = null;
            } else {
                $product->sync_message = $product->sync_message ?: ($product->cache_ecom_message ?? null);
            }

            return $product;
        });

        return $results;
    }

    /** @param \Illuminate\Contracts\Pagination\LengthAwarePaginator $results */
    private function attachErpAccountLabelsToProductCache($results)
    {
        $multiAccount = \App\Models\ErpAccount::active()->count() > 1
            || \App\Models\EcomAccount::active()->count() > 1;

        if (!$multiAccount) {
            return $results;
        }

        $erpCol = ProductCache::erpIdColumn();
        $erpIds = $results->getCollection()
            ->flatMap(fn ($row) => [$row->{$erpCol} ?? null, $row->odoo_id ?? null])
            ->filter(fn ($id) => $id !== null && $id !== '' && $id !== '0')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        if ($erpIds->isEmpty()) {
            return $results;
        }

        $mappings = SyncMapping::where('entity_type', 'product')
            ->whereIn('erp_id', $erpIds)
            ->whereIn('last_sync_direction', ['erp_to_ecom', 'odoo_to_shopify', 'erp_to_shopify'])
            ->with(['erpAccount', 'ecomAccount'])
            ->orderByDesc('last_synced_at')
            ->get();

        $results->getCollection()->transform(function ($product) use ($mappings, $erpCol) {
            $erpId         = (string) ($product->{$erpCol} ?? $product->odoo_id ?? '');
            $erpAccountId  = ProductCache::hasErpAccountColumn() ? (int) ($product->erp_account_id ?? 0) : 0;

            $candidates = $mappings->filter(function ($m) use ($erpId, $erpAccountId) {
                if ((string) $m->erp_id !== $erpId) {
                    return false;
                }

                return !$erpAccountId || (int) ($m->erp_account_id ?? 0) === $erpAccountId;
            });

            $match = $candidates->first(fn ($m) => $m->ecom_account_id && $m->erp_account_id)
                ?? $candidates->first(fn ($m) => $m->erp_account_id)
                ?? $candidates->first();

            $product->erp_account_label = (ProductCache::hasErpAccountColumn() && $product->erp_account_id)
                ? ($product->erpAccount?->displayLabel() ?? $match?->erpAccountLabel() ?? '—')
                : ($match?->erpAccountLabel() ?? '—');

            if ($match) {
                $displayStatus = ProductCache::normalizeDisplayStatus($match->ecom_status);
                if ($match->ecom_id && $displayStatus === ProductCache::STATUS_SENT) {
                    $product->ecom_product_id    = $match->ecom_id;
                    $product->shopify_product_id = $match->ecom_id;
                } elseif ($displayStatus !== ProductCache::STATUS_SENT) {
                    $product->ecom_product_id    = null;
                    $product->shopify_product_id = null;
                }
                if ($match->ecom_status) {
                    $product->ecom_status    = $match->ecom_status;
                    $product->shopify_status = $match->ecom_status;
                }
                if ($match->sync_message) {
                    $product->ecom_message    = $match->sync_message;
                    $product->shopify_message = $match->sync_message;
                }
                if ($match->last_synced_at) {
                    $product->ecom_synced_at    = $match->last_synced_at;
                    $product->shopify_synced_at = $match->last_synced_at;
                }
            }

            return $product;
        });

        return $results;
    }

    private function getBidirectionalProducts(?string $search, string $status, int $perPage, string $direction)
    {
        return $direction === 'ecom_to_erp'
            ? $this->getEcomToErpProducts($search, $status, $perPage)
            : $this->getErpToEcomProducts($search, $status, $perPage);
    }

    private function getErpToEcomStats(): array
    {
        $col = ProductCache::ecomStatusColumn();
        $base = ProductCache::query()->forErpToEcomListing();

        return [
            'total'   => (clone $base)->count(),
            'sent'    => (clone $base)->ecomStatus(ProductCache::STATUS_SENT)->count(),
            'updated' => (clone $base)->where($col, ProductCache::STATUS_UPDATED)->count(),
            'pending' => (clone $base)->where(function ($q) use ($col) {
                $q->whereIn($col, [ProductCache::STATUS_PENDING, ProductCache::STATUS_FAILED])
                  ->orWhereNull($col);
            })->count(),
        ];
    }

    private function getEcomToErpStats(): array
    {
        $base = SyncMapping::where('entity_type', 'product')
            ->whereIn('last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo']);

        $total = (clone $base)->count();

        $sent = (clone $base)->whereIn('ecom_status', EcomToErpProductState::SYNCED_STATUSES)->count();

        $updated = (clone $base)->where('ecom_status', EcomToErpProductState::STATUS_UPDATED)->count();

        $pending = (clone $base)->where(function ($q) {
            $q->whereIn('ecom_status', [
                EcomToErpProductState::STATUS_PENDING,
                EcomToErpProductState::STATUS_FAILED,
            ])->orWhereNull('ecom_status');
        })->count();

        return [
            'total'   => $total,
            'sent'    => $sent,
            'updated' => $updated,
            'pending' => $pending,
        ];
    }

    private function getBidirectionalStats(): array
    {
        return [
            'erp_to_ecom' => $this->getErpToEcomStats(),
            'ecom_to_erp' => $this->getEcomToErpStats(),
            'total'       => ProductCache::query()->forErpToEcomListing()->count()
                + SyncMapping::where('entity_type', 'product')
                    ->whereIn('last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
                    ->count(),
        ];
    }

    // ── Pull single product from Ecom → store as pending (ecom_to_erp) ────
    public function pullSingle(string $ecomId)
    {
        try {
            $ecom    = app(\App\Services\Ecom\EcomInterface::class);
            $product = $ecom->getProduct($ecomId);

            if (empty($product)) {
                return redirect()->route('dashboard.products')->with('error', "Product #{$ecomId} not found in " . $this->settings->ecomDisplayName() . '.');
            }

            $existing = SyncMapping::where('entity_type', 'product')
                ->where('ecom_id', (string) $ecomId)
                ->first();

            if ($existing && !EcomToErpProductState::productChangedSinceLastSync($existing, $product)) {
                return redirect()->route('dashboard.products')->with('info',
                    "Product #{$ecomId} is up to date in " . $this->settings->ecomDisplayName() . ' — no changes to fetch.'
                );
            }

            $cacheData = [
                'fetched_at'  => now()->toISOString(),
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $this->settings->ecomDriver(),
                'product'     => $product,
            ];
            $filePath = 'ecom_products/' . $ecomId . '.json';
            Storage::disk('local')->put($filePath, json_encode($cacheData, JSON_PRETTY_PRINT));

            EcomToErpProductState::markFetched(
                (string) $ecomId,
                $product,
                $existing,
                $filePath,
                $cacheData,
                $this->settings->ecomDriver()
            );

            SyncLog::create([
                'direction'       => SyncLog::DIRECTION_ECOM_TO_ERP,
                'entity_type'     => 'product',
                'entity_id'       => (string) $ecomId,
                'action'          => 'fetch',
                'status'          => SyncLog::STATUS_SUCCESS,
                'request_payload' => json_encode($product),
                'synced_at'       => now(),
            ]);

            $fetchStatus = EcomToErpProductState::fetchStatus($existing, $product);
            $statusLabel = $fetchStatus === EcomToErpProductState::STATUS_UPDATED ? 'marked updated' : 'fetched';

            return redirect()->route('dashboard.products')->with('success',
                "Product #{$ecomId} {$statusLabel}. Click Push to " . $this->settings->erpDisplayName() . ' to sync.'
            );
        } catch (\Throwable $e) {
            return redirect()->route('dashboard.products')->with('error', 'Fetch failed: ' . $e->getMessage());
        }
    }

    // ── Push single product from local → ERP (ecom_to_erp) ────────────────
    public function pushSingleToErp(Request $request, string $ecomId)
    {
        $ctx = $this->listingContext($request);

        try {
            $mapping = SyncMapping::where('entity_type', 'product')
                ->where('ecom_id', (string) $ecomId)
                ->when($request->input('ecom_account_id'), fn ($q, $id) => $q->where('ecom_account_id', $id))
                ->when($request->input('erp_account_id'), fn ($q, $id) => $q->where('erp_account_id', $id))
                ->orderByDesc('last_synced_at')
                ->first();

            if (!$mapping) {
                return $this->productActionResponse(
                    $request,
                    'error',
                    "No data for product #{$ecomId}. Run Fetch first.",
                    ['product_id' => $ecomId]
                );
            }

            $mapping->bindToContext();

            SyncMapping::ensureForCurrentPair('product', [
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $mapping->ecom_driver
                    ?? app(\App\Services\SettingsService::class)->ecomDriver(),
            ]);

            $mapping = SyncMapping::findForAccountStrict('product', [
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $mapping->ecom_driver
                    ?? app(\App\Services\SettingsService::class)->ecomDriver(),
            ]) ?? $mapping;

            if (!EcomToErpProductState::needsPush($mapping)) {
                $product = $this->findEcomToErpProductRow($ecomId);

                return $this->productActionResponse(
                    $request,
                    'info',
                    "Product #{$ecomId} is already synced and unchanged. Fetch from " . $this->settings->ecomDisplayName() . ' first if you edited it.',
                    array_merge(
                        $product ? $this->ecomRowPayload($ctx, $ecomId, $product) : [],
                        ['product_id' => $ecomId, 'skipped' => true]
                    )
                );
            }

            $ecom = app(\App\Services\Ecom\EcomInterface::class);
            $ecomProduct = $ecom->getProduct($ecomId);

            if (empty($ecomProduct)) {
                $meta = is_array($mapping->metadata)
                    ? $mapping->metadata
                    : json_decode($mapping->metadata ?? '{}', true);
                $ecomProduct = $meta;
            }

            if (empty($ecomProduct)) {
                return $this->productActionResponse(
                    $request,
                    'error',
                    "No product data for #{$ecomId}. Run Fetch first.",
                    ['product_id' => $ecomId]
                );
            }

            $wasCreate   = !$mapping->erp_id || $mapping->erp_id === '0';
            $syncService = app(ProductSyncService::class);
            $erpId       = $syncService->syncEcomProductToErp($ecomProduct);

            $action  = $wasCreate ? 'created in' : 'updated in';
            $product = $this->findEcomToErpProductRow($ecomId);

            return $this->productActionResponse(
                $request,
                'success',
                "Product #{$ecomId} {$action} " . $this->settings->erpDisplayName() . " (ID: #{$erpId}).",
                array_merge(
                    $product ? $this->ecomRowPayload($ctx, $ecomId, $product) : [],
                    ['product_id' => $ecomId, 'erp_id' => $erpId]
                )
            );
        } catch (\Throwable $e) {
            EcomToErpProductState::markFailed($ecomId, $e->getMessage());

            $message = $e->getMessage();
            if (strlen($message) > 400) {
                $message = substr($message, 0, 400) . '…';
            }

            $product = $this->findEcomToErpProductRow($ecomId);

            return $this->productActionResponse(
                $request,
                'error',
                'Push failed: ' . $message,
                array_merge(
                    $product ? $this->ecomRowPayload($ctx, $ecomId, $product) : [],
                    ['product_id' => $ecomId]
                ),
                status: 500
            );
        }
    }

    /** Ensure each product has a pending row for the current field-config pair before push. */
    private function ensurePendingPairMappingsForCurrentStore(): void
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        $ecomAccountId = $ctx->ecomAccountId();
        $erpAccountId  = $ctx->erpAccountId();

        if (!$ecomAccountId || !$erpAccountId) {
            return;
        }

        if (!$ctx->isConfiguredEntityPair('product', 'ecom_to_erp', $ecomAccountId, $erpAccountId)) {
            return;
        }

        $driver = app(\App\Services\SettingsService::class)->ecomDriver();

        $ecomIds = SyncMapping::where('entity_type', 'product')
            ->where('ecom_account_id', $ecomAccountId)
            ->whereIn('last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
            ->pluck('ecom_id')
            ->unique();

        foreach ($ecomIds as $ecomId) {
            if (SyncMapping::findForAccountStrict('product', [
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $driver,
            ])) {
                continue;
            }

            SyncMapping::ensureForCurrentPair('product', [
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $driver,
            ]);
        }
    }

    private function ecomToErpPushableQuery()
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);

        $query = SyncMapping::where('entity_type', 'product')
            ->whereIn('last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
            ->where(function ($q) {
                $q->whereIn('ecom_status', [
                    EcomToErpProductState::STATUS_PENDING,
                    EcomToErpProductState::STATUS_UPDATED,
                    EcomToErpProductState::STATUS_FAILED,
                ])->orWhereNull('ecom_status');
            });

        if ($ctx->ecomAccountId()) {
            $query->where('ecom_account_id', $ctx->ecomAccountId());
        }

        if ($ctx->erpAccountId()) {
            $query->where(function ($q) use ($ctx) {
                $q->where('erp_account_id', $ctx->erpAccountId())
                    ->orWhereNull('erp_account_id');
            });
        }

        return $query;
    }

    /**
     * Flatten stored Odoo wire logs into the values actually written, or pass through previews.
     */
    private function resolveEcomToErpDisplayPayload(array $logged): array
    {
        if (!empty($logged['mapped_payload']) && is_array($logged['mapped_payload']) && empty($logged['values'])) {
            $logged['values'] = $logged['mapped_payload'];
        }

        if (!empty($logged['values']) && is_array($logged['values'])) {
            return $logged;
        }

        if (empty($logged['rpc_calls'])) {
            return $logged;
        }

        foreach (array_reverse($logged['rpc_calls']) as $call) {
            $method = $call['method'] ?? '';
            $args   = $call['args'] ?? [];

            if ($method === 'create' && isset($args[0]) && is_array($args[0])) {
                return [
                    '_rpc'   => [
                        'endpoint' => $call['endpoint'] ?? null,
                        'model'    => $call['model'] ?? 'product.template',
                        'method'   => 'create',
                    ],
                    'values' => $args[0],
                ];
            }

            if ($method === 'write' && isset($args[1]) && is_array($args[1])) {
                return [
                    '_rpc'   => [
                        'endpoint' => $call['endpoint'] ?? null,
                        'model'    => $call['model'] ?? 'product.template',
                        'method'   => 'write',
                        'ids'      => $args[0] ?? [],
                    ],
                    'values' => $args[1],
                ];
            }
        }

        return $logged;
    }

    /**
     * Show Odoo many2one fields in read-style [id, "label"] on the info page.
     * Actual XML-RPC write still sends integer IDs only.
     */
    private function formatErpPayloadForDisplay(?array $payload): ?array
    {
        if (empty($payload)) {
            return $payload;
        }

        if ($this->settings->erpDriver() !== 'odoo') {
            return $payload;
        }

        if (isset($payload['values']) && is_array($payload['values'])) {
            $payload['values'] = $this->formatOdooMany2OneFields($payload['values']);
            return $payload;
        }

        return $this->formatOdooMany2OneFields($payload);
    }

    private function formatOdooMany2OneFields(array $values): array
    {
        return app(\App\Services\Odoo\OdooFieldNormalizer::class)
            ->formatMany2OneForDisplay('product.template', $values);
    }

    private function erpRowPayload(array $ctx, int|string $erpId, ?ProductCache $cache): array
    {
        if (!$cache) {
            return ['row_id' => 'erp-' . $erpId];
        }

        return [
            'row_id'   => 'erp-' . $erpId,
            'row_html' => $this->renderProductRowHtml($cache->fresh(), $ctx),
        ];
    }

    private function ecomRowPayload(array $ctx, string $ecomId, $product): array
    {
        return [
            'row_id'   => 'ecom-' . $ecomId,
            'row_html' => $this->renderProductRowHtml($product, $ctx),
        ];
    }

    private function productActionResponse(
        Request $request,
        string $level,
        string $message,
        array $data = [],
        int $status = 422,
    ): RedirectResponse|JsonResponse {
        if ($request->expectsJson()) {
            $httpStatus = $level === 'error' ? $status : 200;

            return response()->json(array_merge([
                'level'   => $level,
                'message' => $message,
            ], $data), $httpStatus);
        }

        return redirect()->route('dashboard.products')->with($level, $message);
    }

    public function destroy(Request $request, string $id)
    {
        $removedRowId = $this->productRemovedRowId($id);

        return $this->destroySyncEntity(
            $request,
            app(\App\Services\Sync\UniversalSyncService::class),
            'product',
            $id,
            'dashboard.products',
            removedRowId: $removedRowId,
        );
    }

    public function destroyBulk(Request $request)
    {
        return $this->destroySyncEntitiesBulk(
            $request,
            app(\App\Services\Sync\UniversalSyncService::class),
            'product',
            'dashboard.products',
            fn (string $id) => $this->productRemovedRowId($id),
        );
    }

    private function productRemovedRowId(string $id): string
    {
        if (ctype_digit($id)) {
            return 'erp-' . $id;
        }

        return 'ecom-' . $id;
    }
}
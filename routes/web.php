<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Dashboard\InventoryController;
use App\Http\Controllers\Dashboard\OrdersController;
use App\Http\Controllers\Dashboard\OverviewController;
use App\Http\Controllers\Dashboard\ProductsController;
use App\Http\Controllers\Dashboard\EcomAccountsController;
use App\Http\Controllers\Dashboard\MappingDefaultsController;
use App\Http\Controllers\Dashboard\SettingsController;
use App\Http\Controllers\Dashboard\SyncLogsController;
use App\Http\Controllers\Dashboard\UsersController;
use App\Http\Controllers\Dashboard\WebhooksController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Dashboard\MappingController;
use App\Http\Controllers\Dashboard\ProductCacheController;
use App\Http\Controllers\Dashboard\ProductFieldConfigController;
use App\Http\Controllers\Dashboard\CustomersController;
use App\Http\Controllers\Dashboard\AlertsController;

/*
|--------------------------------------------------------------------------
| Auth
|--------------------------------------------------------------------------
*/
Route::get('/', fn () => redirect()->route('login'));

Route::middleware('guest')->group(function () {
    Route::get('/login',  [LoginController::class, 'showLogin'])->name('login');
    Route::post('/login', [LoginController::class, 'login']);
});

Route::post('/logout', [LoginController::class, 'logout'])->name('logout')->middleware('auth');

/*
|--------------------------------------------------------------------------
| Dashboard (auth required)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'shoptype'])->prefix('dashboard')->name('dashboard')->group(function () {

    // Which shop type the screens show, when more than one is connected.
    Route::post('/shop-type', function (\Illuminate\Http\Request $request) {
        $request->session()->put(\App\Http\Middleware\UseViewedShopType::SESSION_KEY, (string) $request->input('shop_type'));

        return redirect()->route('dashboard');
    })->name('.shop-type');

    // Overview
    Route::get('/', [OverviewController::class, 'index'])->name('');

    // ── Products (feature flag: products) ────────────────────────────────
    Route::middleware('feature:products')->prefix('products')->name('.products')->group(function () {
        Route::get('/',                 [ProductsController::class, 'index'])      ->name('');
        Route::get('/rows',             [ProductsController::class, 'rows'])       ->name('.rows');
        Route::get('/{odooId}',         [ProductsController::class, 'show'])       ->name('.show');
        Route::post('/fetch',           [ProductsController::class, 'fetch'])      ->name('.fetch');
        Route::post('/pull',            [ProductsController::class, 'pull'])       ->name('.pull');
        Route::post('/post-all',        [ProductsController::class, 'postAll'])    ->name('.post-all');
        Route::post('/{odooId}/fetch',  [ProductsController::class, 'fetchSingle'])->name('.fetch-single');
        Route::post('/{ecomId}/pull-single', [ProductsController::class, 'pullSingle'])      ->name('.pull-single');
        Route::post('/{ecomId}/push-to-erp', [ProductsController::class, 'pushSingleToErp']) ->name('.push-single-to-erp');
        Route::post('/{odooId}/post',   [ProductsController::class, 'postSingle']) ->name('.post-single');
        Route::patch('/{odooId}/refresh',[ProductsController::class, 'refresh'])   ->name('.refresh');
        Route::delete('/bulk',           [ProductsController::class, 'destroyBulk'])->name('.destroy-bulk');
        Route::delete('/{id}',           [ProductsController::class, 'destroy'])  ->name('.destroy');
    });

    // ── Orders (feature flag: orders) ────────────────────────────────────
    Route::middleware('feature:orders')->group(function () {
        Route::get('/orders', [OrdersController::class, 'index'])->name('.orders');
        Route::prefix('orders')->name('.orders')->group(function () {
            Route::get('/rows',                [OrdersController::class, 'rows'])              ->name('.rows');
            Route::post('/fetch',                [OrdersController::class, 'fetch'])         ->name('.fetch');
            Route::post('/pull',                 [OrdersController::class, 'pull'])          ->name('.pull');
            Route::post('/post-sales',           [OrdersController::class, 'postSales'])     ->name('.post-sales');
            Route::post('/post-single/{ecomId}', [OrdersController::class, 'postSingle'])   ->name('.post-single');
            Route::post('/fetch-dispatch',       [OrdersController::class, 'fetchDispatch']) ->name('.fetch-dispatch');
            Route::post('/post-dispatch',        [OrdersController::class, 'postDispatch'])  ->name('.post-dispatch');
            Route::get('/{erpId}/sales-info',    [OrdersController::class, 'salesInfo'])     ->name('.sales-info');
            Route::get('/by-ecom/{ecomId}/sales-info', [OrdersController::class, 'salesInfoByEcom'])->name('.sales-info-by-ecom');
            Route::get('/{erpId}/dispatch-info', [OrdersController::class, 'dispatchInfo'])  ->name('.dispatch-info');
            Route::get('/{erpId}',               [OrdersController::class, 'show'])          ->name('.show');
            Route::post('/{erpId}/push',         [OrdersController::class, 'push'])          ->name('.push');
            Route::post('/{ecomId}/sync-back',   [OrdersController::class, 'syncBack'])      ->name('.sync-back');
            Route::post('/{erpId}/fetch-dispatch',    [OrdersController::class, 'fetchDispatchSingle']) ->name('.fetch-dispatch-single');
            Route::post('/{erpId}/post-dispatch',     [OrdersController::class, 'postDispatchSingle'])  ->name('.post-dispatch-single');
            Route::delete('/dispatch/{id}',           [OrdersController::class, 'destroyDispatch'])   ->name('.destroy-dispatch');
            Route::delete('/bulk',                    [OrdersController::class, 'destroyBulk'])       ->name('.destroy-bulk');
            Route::delete('/{id}',                    [OrdersController::class, 'destroy'])           ->name('.destroy');
        });
    });

    // ── Inventory (feature flag: inventory) ──────────────────────────────
    Route::middleware('feature:inventory')->group(function () {
        Route::get('/inventory',                     [InventoryController::class, 'index'])           ->name('.inventory');
        Route::get('/inventory/rows',                [InventoryController::class, 'rows'])            ->name('.inventory.rows');
        Route::post('/inventory/fetch-stock',        [InventoryController::class, 'fetchStock'])      ->name('.inventory.fetch-stock');
        Route::post('/inventory/post-stock',         [InventoryController::class, 'postStock'])       ->name('.inventory.post-stock');
        Route::post('/inventory/{id}/fetch-stock',[InventoryController::class, 'fetchStockSingle'])->name('.inventory.fetch-stock-single');
        Route::post('/inventory/{id}/post-stock', [InventoryController::class, 'postStockSingle']) ->name('.inventory.post-stock-single');
        Route::delete('/inventory/bulk',          [InventoryController::class, 'destroyBulk'])     ->name('.inventory.destroy-bulk');
        Route::delete('/inventory/{id}',          [InventoryController::class, 'destroy'])         ->name('.inventory.destroy');
        Route::get('/inventory/{id}/stock-info',  [InventoryController::class, 'stockInfo'])       ->name('.inventory.stock-info');
    });

    // ── Product Cache (no feature flag — always available) ───────────────
    Route::prefix('product-cache')->name('.product-cache')->group(function () {
        Route::get('/',                  [ProductCacheController::class, 'index'])     ->name('.index');
        Route::get('/{odooId}',          [ProductCacheController::class, 'show'])      ->name('.show');
        Route::post('/fetch',            [ProductCacheController::class, 'fetchAll'])  ->name('.fetch');
        Route::post('/{odooId}/refresh', [ProductCacheController::class, 'refresh'])   ->name('.refresh');
        Route::post('/post-ecom',        [ProductCacheController::class, 'postEcom'])  ->name('.post-ecom');
        Route::post('/post-shopify',     [ProductCacheController::class, 'postShopify'])->name('.post-shopify');
        Route::post('/post-amazon',      [ProductCacheController::class, 'postAmazon'])->name('.post-amazon');
        Route::delete('/{odooId}/clear', [ProductCacheController::class, 'clear'])     ->name('.clear');
        Route::delete('/clear-all',      [ProductCacheController::class, 'clearAll'])  ->name('.clear-all');
    });

    // ── Field Config (view) ──────────────────────────────────────────────
    Route::prefix('product-field-config')->name('.product-field-config')->middleware('role:view-settings')->group(function () {
        Route::get('/', [ProductFieldConfigController::class, 'index'])->name('.index');
    });

    // ── Field Config (manage) ────────────────────────────────────────────
    Route::prefix('product-field-config')->name('.product-field-config')->middleware('role:manage-settings')->group(function () {
        Route::get('/{config}',           [ProductFieldConfigController::class, 'show'])           ->name('.show');
        Route::post('/',                  [ProductFieldConfigController::class, 'store'])          ->name('.store');
        Route::post('/fetch-ecom-fields', [ProductFieldConfigController::class, 'fetchEcomFields'])->name('.fetch-ecom-fields');
        Route::post('/fetch-erp-fields',  [ProductFieldConfigController::class, 'fetchErpFields']) ->name('.fetch-erp-fields');
        Route::put('/{config}',           [ProductFieldConfigController::class, 'update'])         ->name('.update');
        Route::delete('/{config}',        [ProductFieldConfigController::class, 'destroy'])        ->name('.destroy');
        Route::patch('/{config}/toggle',  [ProductFieldConfigController::class, 'toggle'])         ->name('.toggle');
    });

    // ── Customers (feature flag: customers) ──────────────────────────────
    Route::middleware('feature:customers')->prefix('customers')->name('.customers')->group(function () {
        Route::get('/',                    [CustomersController::class, 'index'])->name('');
        Route::get('/rows',                [CustomersController::class, 'rows'])->name('.rows');
        Route::post('/fetch',              [CustomersController::class, 'fetch'])->name('.fetch');
        Route::post('/pull',               [CustomersController::class, 'pull'])->name('.pull');
        Route::post('/post',               [CustomersController::class, 'postCustomers'])->name('.post');
        Route::post('/{id}/fetch',         [CustomersController::class, 'fetchCustomerSingle'])->name('.fetch-single');
        Route::post('/{id}/post',          [CustomersController::class, 'postCustomerSingle'])->name('.post-single');
        Route::delete('/bulk',             [CustomersController::class, 'destroyBulk'])->name('.destroy-bulk');
        Route::get('/{id}/info',           [CustomersController::class, 'customerInfo'])->name('.info');
        Route::delete('/{id}',             [CustomersController::class, 'destroy'])->name('.destroy');
    });

    // ── Logs ─────────────────────────────────────────────────────────────
    Route::get('/logs',       [SyncLogsController::class, 'index'])->name('.logs');
    Route::get('/logs/{log}', [SyncLogsController::class, 'show'])->name('.logs.show');

    // ── Webhooks ─────────────────────────────────────────────────────────
    Route::get('/webhooks', [WebhooksController::class, 'index'])
        ->middleware('role:view-webhooks')
        ->name('.webhooks');

    // ── Sync trigger ─────────────────────────────────────────────────────
    Route::post('/sync/trigger', [SettingsController::class, 'triggerSync'])
        ->middleware('role:trigger-sync')
        ->name('.sync.trigger');

    // ── Settings (view) ───────────────────────────────────────────────────
    Route::middleware('role:view-settings')->group(function () {
        Route::get('/settings/erp', fn () => redirect()->route('dashboard.settings.erp.accounts.index'))
            ->name('.settings.erp');

        Route::prefix('settings/erp/accounts')->name('.settings.erp.accounts.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Dashboard\ErpAccountsController::class, 'index'])->name('index');
        });

        Route::get('/settings/ecom', fn () => redirect()->route('dashboard.settings.ecom.accounts.index'))
            ->name('.settings.ecom');

        Route::prefix('settings/ecom/accounts')->name('.settings.ecom.accounts.')->group(function () {
            Route::get('/', [EcomAccountsController::class, 'index'])->name('index');
        });

        Route::get('/settings/mapping-defaults', [MappingDefaultsController::class, 'index'])->name('.settings.mapping-defaults');
        Route::get('/settings',                  [SettingsController::class, 'index'])     ->name('.settings');
    });

    // ── Settings (manage) ─────────────────────────────────────────────────
    Route::middleware('role:manage-settings')->group(function () {
        Route::put('/settings/erp', [SettingsController::class, 'update'])->name('.settings.erp.update');

        Route::prefix('settings/erp/accounts')->name('.settings.erp.accounts.')->group(function () {
            Route::get('/create',         [\App\Http\Controllers\Dashboard\ErpAccountsController::class, 'create']) ->name('create');
            Route::get('/{account}/edit', [\App\Http\Controllers\Dashboard\ErpAccountsController::class, 'edit'])   ->name('edit');
            Route::post('/',              [\App\Http\Controllers\Dashboard\ErpAccountsController::class, 'store'])  ->name('store');
            Route::put('/{account}',      [\App\Http\Controllers\Dashboard\ErpAccountsController::class, 'update']) ->name('update');
            Route::delete('/{account}',   [\App\Http\Controllers\Dashboard\ErpAccountsController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('settings/ecom/accounts')->name('.settings.ecom.accounts.')->group(function () {
            Route::get('/create',        [EcomAccountsController::class, 'create']) ->name('create');
            Route::get('/{account}/edit',[EcomAccountsController::class, 'edit'])   ->name('edit');
            Route::post('/',             [EcomAccountsController::class, 'store'])  ->name('store');
            Route::put('/{account}',     [EcomAccountsController::class, 'update']) ->name('update');
            Route::delete('/{account}',  [EcomAccountsController::class, 'destroy'])->name('destroy');
        });

        Route::put('/settings/mapping-defaults', [MappingDefaultsController::class, 'update'])->name('.settings.mapping-defaults.update');
        Route::put('/settings',                  [SettingsController::class, 'update'])  ->name('.settings.update');
        Route::get('/settings/{setting}/reveal', [SettingsController::class, 'reveal'])  ->name('.settings.reveal');
    });

    // ── Users (admin only) ───────────────────────────────────────────────
    Route::middleware('role:manage-users')->prefix('users')->name('.users')->group(function () {
        Route::get('/',          [UsersController::class, 'index'])  ->name('.index');
        Route::get('/create',    [UsersController::class, 'create']) ->name('.create');
        Route::post('/',         [UsersController::class, 'store'])  ->name('.store');
        Route::get('/{user}',    [UsersController::class, 'edit'])   ->name('.edit');
        Route::put('/{user}',    [UsersController::class, 'update']) ->name('.update');
        Route::delete('/{user}', [UsersController::class, 'destroy'])->name('.destroy');
    });

    // ── Mappings (view) ───────────────────────────────────────────────────
    Route::middleware('role:view-settings')->prefix('mappings')->name('.mappings')->group(function () {
        Route::get('/{type}', [MappingController::class, 'index'])->name('.index');
    });

    // ── Mappings (manage) ─────────────────────────────────────────────────
    Route::middleware('role:manage-settings')->prefix('mappings')->name('.mappings')->group(function () {
        Route::post('/{type}',                   [MappingController::class, 'store'])  ->name('.store');
        Route::put('/{type}/{mapping}',          [MappingController::class, 'update']) ->name('.update');
        Route::delete('/{type}/{mapping}',       [MappingController::class, 'destroy'])->name('.destroy');
        Route::patch('/{type}/{mapping}/toggle', [MappingController::class, 'toggle']) ->name('.toggle');
        Route::post('/{type}/import',            [MappingController::class, 'import']) ->name('.import');
        Route::post('/{type}/fetch-erp-fields',  [MappingController::class, 'fetchErpFields']) ->name('.fetch-erp-fields');
        Route::post('/{type}/fetch-ecom-fields', [MappingController::class, 'fetchEcomFields'])->name('.fetch-ecom-fields');
    });

    // ── Alerts & Notifications ────────────────────────────────────────────
    Route::prefix('alerts')->name('.alerts')->middleware('role:manage-settings')->group(function () {
        Route::get('/',              [AlertsController::class, 'index'])  ->name('.index');
        Route::get('/create',        [AlertsController::class, 'create']) ->name('.create');
        Route::post('/',             [AlertsController::class, 'store'])  ->name('.store');
        Route::get('/{alert}/edit',  [AlertsController::class, 'edit'])   ->name('.edit');
        Route::put('/{alert}',       [AlertsController::class, 'update']) ->name('.update');
        Route::patch('/{alert}/toggle', [AlertsController::class, 'toggle'])->name('.toggle');
        Route::delete('/',           [AlertsController::class, 'destroy'])->name('.destroy');
    });

});

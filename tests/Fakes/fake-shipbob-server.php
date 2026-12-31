<?php

/*
|--------------------------------------------------------------------------
| Fake ShipBob API for local testing (no ShipBob account needed)
|--------------------------------------------------------------------------
| Answers the ShipBob calls the 3PL adapter makes, keeping data in a JSON file.
|
| Start:   php -S localhost:8002 tests/Fakes/fake-shipbob-server.php
| Connect: in .env set THREEPL_SANDBOX_URL=http://localhost:8002, run
|          php artisan config:clear, then add a 3PL account with environment
|          Sandbox and any token (or the one in FAKE_SHIPBOB_TOKEN).
|
| Test controls (not part of ShipBob):
|   POST /_fake/stock  {"sku": "A1", "on_hand": 25}
|   POST /_fake/ship   {"order_id": 5000001, "carrier": "UPS", "tracking_number": "1Z..."}
|                      add "partial": true to ship only the first line; call again to ship the rest
|   POST /_fake/deliver {"order_id": 5000001}   mark its shipped parcels as delivered
|   POST /_fake/return {"order_id": 5000001, "status": "Awaiting Arrival"}   return its first parcel;
|                      call again with "Arrived", "Completed" or "Cancelled" to move it on
|   GET  /_fake/state  everything stored
|   POST /_fake/reset  start empty
|
| It follows the adapter's reading of ShipBob's docs; the real API may differ.
*/

const FAKE_CHANNEL_ID = 1001;

$stateFile = getenv('FAKE_SHIPBOB_STATE') ?: dirname(__DIR__, 2) . '/storage/app/fake-shipbob.json';

function fake_state_load(string $file): array
{
    $empty = ['next_id' => 5000001, 'products' => [], 'inventory' => [], 'orders' => [], 'requests' => []];
    if (!is_file($file)) {
        return $empty;
    }

    return json_decode((string) file_get_contents($file), true) ?: $empty;
}

function fake_state_save(string $file, array $state): void
{
    $state['requests'] = array_slice($state['requests'], -200);
    file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function fake_reply(int $status, mixed $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function fake_error(int $status, string $message): never
{
    fake_reply($status, ['title' => $message, 'status' => $status]);
}

function fake_id(array &$state): int
{
    return $state['next_id']++;
}

function fake_now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

/** Page a list ShipBob-style: {items, next, prev}; next carries its own query string. */
function fake_page(array $items, array $query): array
{
    $size  = max(1, min(250, (int) ($query['PageSize'] ?? 50)));
    $page  = max(1, (int) ($query['Page'] ?? 1));
    $slice = array_slice(array_values($items), ($page - 1) * $size, $size);
    $more  = count($items) > $page * $size;

    $query['PageSize'] = $size;
    $next = $more ? '?' . http_build_query(['Page' => $page + 1] + $query) : '';

    return ['items' => $slice, 'next' => $next, 'prev' => $page > 1 ? '?' . http_build_query(['Page' => $page - 1] + $query) : ''];
}

function fake_inventory_view(array $inv): array
{
    return [
        'inventory_id'               => $inv['inventory_id'],
        'sku'                        => $inv['sku'],
        'name'                       => $inv['name'],
        'total_on_hand_quantity'     => $inv['on_hand'],
        'total_committed_quantity'   => $inv['committed'],
        'total_fulfillable_quantity' => max(0, $inv['on_hand'] - $inv['committed']),
        'total_sellable_quantity'    => max(0, $inv['on_hand'] - $inv['committed']),
        'total_awaiting_quantity'    => 0,
        'total_backordered_quantity' => 0,
    ];
}

function fake_product_view(array $state, array $product): array
{
    foreach ($product['variants'] as &$variant) {
        $inv = $state['inventory'][$variant['sku']] ?? null;
        $variant['inventory'] = $inv ? [
            'inventory_id'        => $inv['inventory_id'],
            'on_hand_qty'         => $inv['on_hand'],
            'fulfillable_quantity' => max(0, $inv['on_hand'] - $inv['committed']),
        ] : null;
    }

    return $product;
}

function fake_variant(array &$state, array $input, ?array $old = null): array
{
    $sku = trim((string) ($input['sku'] ?? ''));
    if ($sku === '') {
        fake_error(422, 'Each variant needs a sku.');
    }

    $variant = array_merge($old ?? ['id' => fake_id($state), 'status' => 'Active'], array_intersect_key(
        $input,
        array_flip(['sku', 'name', 'gtin', 'upc', 'weight', 'dimension', 'barcodes'])
    ));

    $state['inventory'][$sku] ??= [
        'inventory_id' => fake_id($state),
        'sku'          => $sku,
        'name'         => (string) ($variant['name'] ?? $sku),
        'on_hand'      => 0,
        'committed'    => 0,
    ];

    return $variant;
}

function fake_sku_owner(array $state, string $sku): ?int
{
    foreach ($state['products'] as $product) {
        foreach ($product['variants'] as $variant) {
            if ($variant['sku'] === $sku) {
                return (int) $product['id'];
            }
        }
    }

    return null;
}

function fake_find_order(array $state, array $input): ?string
{
    if (!empty($input['order_id']) && isset($state['orders'][(string) $input['order_id']])) {
        return (string) $input['order_id'];
    }
    foreach ($state['orders'] as $id => $order) {
        if (($input['reference_id'] ?? null) !== null && $order['reference_id'] === $input['reference_id']) {
            return (string) $id;
        }
    }

    return null;
}

// ── Request ─────────────────────────────────────────────────────────────

$method = $_SERVER['REQUEST_METHOD'];
$uri    = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$query  = $_GET;
$raw    = (string) file_get_contents('php://input');
$body   = $raw !== '' ? json_decode($raw, true) : null;

if ($raw !== '' && !is_array($body)) {
    fake_error(400, 'Body is not valid JSON.');
}
$body ??= [];

$state = fake_state_load($stateFile);

// Test controls.
if (str_starts_with($uri, '/_fake/')) {
    $action = substr($uri, 7);

    if ($action === 'state') {
        fake_reply(200, $state);
    }
    if ($action === 'reset' && $method === 'POST') {
        @unlink($stateFile);
        fake_reply(200, ['ok' => true]);
    }
    if ($action === 'stock' && $method === 'POST') {
        $sku = (string) ($body['sku'] ?? '');
        if (!isset($state['inventory'][$sku])) {
            fake_error(404, "No product with SKU {$sku}. Sync products first.");
        }
        $state['inventory'][$sku]['on_hand'] = (int) ($body['on_hand'] ?? 0);
        fake_state_save($stateFile, $state);
        fake_reply(200, fake_inventory_view($state['inventory'][$sku]));
    }
    if ($action === 'ship' && $method === 'POST') {
        $id = fake_find_order($state, $body);
        if ($id === null) {
            fake_error(404, 'Order not found.');
        }
        $order = &$state['orders'][$id];
        if ($order['status'] === 'Cancelled') {
            fake_error(422, 'Order is cancelled.');
        }

        // Lines already in a Completed shipment are done; a second call ships what is left.
        $done = [];
        foreach ($order['shipments'] as $s) {
            if (($s['status'] ?? '') === 'Completed') {
                foreach ($s['products'] as $p) {
                    $done[$p['reference_id']] = true;
                }
            }
        }
        $lines = array_values(array_filter($order['products'], fn ($p) => !isset($done[$p['reference_id']])));
        if ($lines === []) {
            fake_error(422, 'Order has already shipped.');
        }

        $partial = !empty($body['partial']) && count($lines) > 1;
        $ship    = $partial ? [array_shift($lines)] : $lines;

        $order['shipments'] = array_values(array_filter($order['shipments'], fn ($s) => ($s['status'] ?? '') === 'Completed'));
        $order['shipments'][] = [
            'id'                      => fake_id($state),
            'order_id'                => (int) $id,
            'reference_id'            => $order['reference_id'],
            'status'                  => 'Completed',
            'created_date'            => $order['created_date'],
            'actual_fulfillment_date' => fake_now(),
            'tracking'                => [
                'carrier'         => (string) ($body['carrier'] ?? 'USPS'),
                'tracking_number' => (string) ($body['tracking_number'] ?? ('FAKE' . $id . '-' . count($order['shipments']))),
                'tracking_url'    => 'https://tracking.example/' . rawurlencode((string) ($body['tracking_number'] ?? ('FAKE' . $id))),
            ],
            'products'                => array_map(fn ($p) => [
                'id'              => $p['id'],
                'reference_id'    => $p['reference_id'],
                'sku'             => $p['sku'],
                'name'            => $p['name'] ?? $p['sku'],
                'inventory_items' => [['id' => $state['inventory'][$p['sku']]['inventory_id'], 'name' => $p['sku'], 'quantity' => $p['quantity']]],
            ], $ship),
        ];

        if ($partial) {
            $order['shipments'][] = [
                'id' => fake_id($state), 'order_id' => (int) $id, 'reference_id' => $order['reference_id'],
                'status' => 'Processing', 'created_date' => $order['created_date'], 'tracking' => null,
                'products' => array_map(fn ($p) => [
                    'id' => $p['id'], 'reference_id' => $p['reference_id'], 'sku' => $p['sku'],
                    'inventory_items' => [['quantity' => $p['quantity']]],
                ], $lines),
            ];
        }

        foreach ($ship as $p) {
            $inv = &$state['inventory'][$p['sku']];
            $inv['on_hand']   = max(0, $inv['on_hand'] - $p['quantity']);
            $inv['committed'] = max(0, $inv['committed'] - $p['quantity']);
            unset($inv);
        }

        $order['status'] = $partial ? 'PartiallyFulfilled' : 'Fulfilled';
        $result = $order;
        unset($order);
        fake_state_save($stateFile, $state);
        fake_reply(200, $result);
    }

    if ($action === 'deliver' && $method === 'POST') {
        // Marks the shipments that have left the warehouse as delivered to the customer.
        $id = fake_find_order($state, $body);
        if ($id === null) {
            fake_error(404, 'Order not found.');
        }
        $count = 0;
        foreach ($state['orders'][$id]['shipments'] as &$s) {
            if (($s['status'] ?? '') === 'Completed' && empty($s['delivery_date'])) {
                $s['delivery_date'] = fake_now();
                $count++;
            }
        }
        unset($s);
        fake_state_save($stateFile, $state);
        fake_reply(200, ['delivered_shipments' => $count, 'order' => $state['orders'][$id]]);
    }

    if ($action === 'return' && $method === 'POST') {
        // Creates a return of an order's first shipment, or moves it on:
        // {"reference_id": "SO1", "status": "Awaiting Arrival|Arrived|Completed|Cancelled"}
        $id = fake_find_order($state, $body);
        if ($id === null || empty($state['orders'][$id]['shipments'])) {
            fake_error(404, 'No shipped order found.');
        }
        $shipment = $state['orders'][$id]['shipments'][0];
        $key      = (string) $shipment['id'];
        $status   = (string) ($body['status'] ?? 'Awaiting Arrival');

        $return = $state['returns'][$key] ?? [
            'id'                   => fake_id($state),
            'original_shipment_id' => $shipment['id'],
            'store_order_id'       => $state['orders'][$id]['reference_id'],
            'return_type'          => (string) ($body['return_type'] ?? 'Customer Generated'),
            'insert_date'          => fake_now(),
            'inventory'            => array_map(fn ($p) => [
                'sku' => $p['sku'], 'name' => $p['name'] ?? $p['sku'],
                'quantity' => array_sum(array_column($p['inventory_items'] ?? [], 'quantity')), 'action_taken' => [],
            ], $shipment['products'] ?? []),
        ];
        $return['status'] = $status;
        if ($status === 'Completed') {
            foreach ($return['inventory'] as &$item) {
                $item['action_taken'] = [['action' => 'Restock', 'quantity_processed' => $item['quantity']]];
            }
            unset($item);
        }
        $state['returns'][$key] = $return;
        fake_state_save($stateFile, $state);
        fake_reply(200, $return);
    }

    fake_error(404, 'Unknown test control.');
}

// Everything else is the ShipBob API: /{version}/...
if (!preg_match('#^/(\d{4}-\d{2}|1\.0)(/.*)$#', $uri, $m)) {
    fake_error(404, 'Path must start with an API version, e.g. /2026-07/channel.');
}
$path = rtrim($m[2], '/');

$token    = (string) preg_replace('/^Bearer\s+/i', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
$expected = (string) getenv('FAKE_SHIPBOB_TOKEN');
if ($token === '' || ($expected !== '' && !hash_equals($expected, $token))) {
    fake_error(401, 'Unauthorized');
}

$state['requests'][] = ['at' => fake_now(), 'call' => "{$method} {$path}", 'query' => $query];
$state['request_total'] = ($state['request_total'] ?? 0) + 1; // the list above keeps only the last 200

// Channels
if ($method === 'GET' && $path === '/channel') {
    fake_state_save($stateFile, $state);
    fake_reply(200, ['items' => [[
        'id'               => FAKE_CHANNEL_ID,
        'name'             => 'Fake connector channel',
        'application_name' => 'Fake ShipBob',
        'scopes'           => ['channels_read', 'orders_read', 'orders_write', 'products_read', 'products_write', 'inventory_read', 'fulfillments_read'],
    ]], 'next' => '']);
}

// Products
if ($path === '/product' && $method === 'GET') {
    $items = array_filter($state['products'], function ($p) use ($query) {
        if (isset($query['ProductId']) && !in_array((string) $p['id'], explode(',', (string) $query['ProductId']), true)) {
            return false;
        }
        if (isset($query['SKU']) && !in_array($query['SKU'], array_column($p['variants'], 'sku'), true)) {
            return false;
        }

        return true;
    });
    $page = fake_page(array_map(fn ($p) => fake_product_view($state, $p), $items), $query);
    fake_state_save($stateFile, $state);
    fake_reply(200, $page);
}

if ($path === '/product' && $method === 'POST') {
    $name = trim((string) ($body['name'] ?? ''));
    if ($name === '' || empty($body['variants']) || !is_array($body['variants'])) {
        fake_error(422, 'name and at least one variant are required.');
    }
    foreach ($body['variants'] as $v) {
        if (fake_sku_owner($state, (string) ($v['sku'] ?? '')) !== null) {
            fake_error(422, "SKU {$v['sku']} already exists.");
        }
    }

    $product = ['id' => fake_id($state), 'name' => $name, 'type' => 'Regular', 'created_on' => fake_now(), 'variants' => []];
    foreach ($body['variants'] as $v) {
        $product['variants'][] = fake_variant($state, $v);
    }
    $state['products'][(string) $product['id']] = $product;
    fake_state_save($stateFile, $state);
    fake_reply(201, fake_product_view($state, $product));
}

if (preg_match('#^/product/(\d+)$#', $path, $pm) && $method === 'PATCH') {
    $product = $state['products'][$pm[1]] ?? fake_error(404, 'Product not found.');
    if (isset($body['name'])) {
        $product['name'] = (string) $body['name'];
    }

    $byId = array_column($product['variants'], null, 'id');
    foreach ($body['variants'] ?? [] as $v) {
        if (isset($v['id'])) {
            $old = $byId[$v['id']] ?? fake_error(422, "Variant {$v['id']} does not belong to product {$pm[1]}.");
            if (($v['sku'] ?? $old['sku']) !== $old['sku']) {
                fake_error(422, 'The sku of an existing variant cannot be changed.');
            }
            $byId[$v['id']] = fake_variant($state, $v, $old);
        } else {
            $owner = fake_sku_owner($state, (string) ($v['sku'] ?? ''));
            if ($owner !== null) {
                fake_error(422, "SKU {$v['sku']} already exists; send the variant id to update it.");
            }
            $new = fake_variant($state, $v);
            $byId[$new['id']] = $new;
        }
    }
    $product['variants'] = array_values($byId);
    $state['products'][$pm[1]] = $product;
    fake_state_save($stateFile, $state);
    fake_reply(200, fake_product_view($state, $product));
}

// Orders
if ($path === '/order' && $method === 'GET') {
    $orders = array_values($state['orders']);
    if (isset($query['ReferenceIds'])) {
        $refs   = explode(',', (string) $query['ReferenceIds']);
        $orders = array_values(array_filter($orders, fn ($o) => in_array($o['reference_id'], $refs, true)));
    }
    $limit = max(1, (int) ($query['Limit'] ?? 50));
    $page  = max(1, (int) ($query['Page'] ?? 1));
    fake_state_save($stateFile, $state);
    fake_reply(200, array_slice($orders, ($page - 1) * $limit, $limit));
}

if ($path === '/order' && $method === 'POST') {
    $headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
    if ((int) ($headers['shipbob_channel_id'] ?? $_SERVER['HTTP_SHIPBOB_CHANNEL_ID'] ?? 0) !== FAKE_CHANNEL_ID) {
        fake_error(422, 'shipbob_channel_id header is missing or not a channel of this token.');
    }

    $errors = [];
    foreach (['reference_id', 'shipping_method'] as $field) {
        if (trim((string) ($body[$field] ?? '')) === '') {
            $errors[] = "{$field} is required";
        }
    }
    $recipient = (array) ($body['recipient'] ?? []);
    foreach (['name' => $recipient['name'] ?? '', 'address.address1' => $recipient['address']['address1'] ?? '',
        'address.city' => $recipient['address']['city'] ?? '', 'address.country' => $recipient['address']['country'] ?? ''] as $field => $value) {
        if (trim((string) $value) === '') {
            $errors[] = "recipient.{$field} is required";
        }
    }
    $country = (string) ($recipient['address']['country'] ?? '');
    if ($country !== '' && !preg_match('/^[A-Z]{2}$/', $country)) {
        $errors[] = 'recipient.address.country must be a 2-letter country code';
    }
    if (empty($body['products']) || !is_array($body['products'])) {
        $errors[] = 'products are required';
    }
    foreach ($body['products'] ?? [] as $i => $p) {
        $sku = (string) ($p['reference_id'] ?? $p['sku'] ?? '');
        if (!isset($state['inventory'][$sku])) {
            $errors[] = "products[{$i}]: no product with SKU {$sku}";
        }
        if (!is_int($p['quantity'] ?? null) || $p['quantity'] < 1) {
            $errors[] = "products[{$i}].quantity must be a whole number above 0";
        }
    }
    foreach ($state['orders'] as $existing) {
        if ($existing['reference_id'] === ($body['reference_id'] ?? null)) {
            $errors[] = 'reference_id already used by order ' . $existing['id'];
        }
    }
    if ($errors !== []) {
        fake_reply(422, ['title' => 'Validation failed', 'status' => 422, 'errors' => $errors]);
    }

    $id    = fake_id($state);
    $order = [
        'id'              => $id,
        'created_date'    => fake_now(),
        'purchase_date'   => $body['purchase_date'] ?? null,
        'reference_id'    => (string) $body['reference_id'],
        'order_number'    => (string) ($body['order_number'] ?? $body['reference_id']),
        'status'          => 'Processing',
        'type'            => (string) ($body['type'] ?? 'DTC'),
        'channel'         => ['id' => FAKE_CHANNEL_ID, 'name' => 'Fake connector channel'],
        'shipping_method' => (string) $body['shipping_method'],
        'gift_message'    => $body['gift_message'] ?? null,
        'recipient'       => $recipient,
        'products'        => [],
        'shipments'       => [],
    ];
    foreach ($body['products'] as $p) {
        $sku = (string) ($p['reference_id'] ?? $p['sku']);
        $order['products'][] = [
            'id' => fake_id($state), 'reference_id' => $sku, 'sku' => $sku, 'quantity' => $p['quantity'],
            'name' => $p['name'] ?? $state['inventory'][$sku]['name'], 'unit_price' => $p['unit_price'] ?? null,
        ];
        $state['inventory'][$sku]['committed'] += $p['quantity'];
    }
    $order['shipments'][] = ['id' => fake_id($state), 'order_id' => $id, 'reference_id' => $order['reference_id'], 'status' => 'Processing'];

    $state['orders'][(string) $id] = $order;
    fake_state_save($stateFile, $state);
    fake_reply(201, $order);
}

// Returns and single shipments
if ($path === '/return' && $method === 'GET') {
    $page = fake_page(array_values($state['returns'] ?? []), $query);
    fake_state_save($stateFile, $state);
    fake_reply(200, $page);
}

if (preg_match('#^/shipment/(\d+)$#', $path, $om) && $method === 'GET') {
    foreach ($state['orders'] as $order) {
        foreach ($order['shipments'] as $shipment) {
            if ((string) $shipment['id'] === $om[1]) {
                fake_state_save($stateFile, $state);
                fake_reply(200, $shipment);
            }
        }
    }
    fake_error(404, 'Shipment not found.');
}

if (preg_match('#^/order/(\d+)$#', $path, $om) && $method === 'GET') {
    $order = $state['orders'][$om[1]] ?? fake_error(404, 'Order not found.');
    fake_state_save($stateFile, $state);
    fake_reply(200, $order);
}

if (preg_match('#^/order/(\d+)/shipment$#', $path, $om) && $method === 'GET') {
    $order = $state['orders'][$om[1]] ?? fake_error(404, 'Order not found.');
    fake_state_save($stateFile, $state);
    fake_reply(200, $order['shipments']);
}

if (preg_match('#^/order/(\d+):cancel$#', $path, $om) && $method === 'POST') {
    if (!isset($state['orders'][$om[1]])) {
        fake_error(404, 'Order not found.');
    }
    $order = &$state['orders'][$om[1]];
    $ok = in_array($order['status'], ['Processing', 'Exception', 'OnHold'], true);
    if ($ok) {
        foreach ($order['products'] as $p) {
            $state['inventory'][$p['sku']]['committed'] = max(0, $state['inventory'][$p['sku']]['committed'] - $p['quantity']);
        }
        $order['status'] = 'Cancelled';
        foreach ($order['shipments'] as &$s) {
            $s['status'] = 'Cancelled';
        }
        unset($s);
    }
    $result = ['order_id' => (int) $om[1], 'status' => $ok ? 'Success' : 'Failure'];
    unset($order);
    fake_state_save($stateFile, $state);
    fake_reply(200, $result);
}

// Webhook subscriptions (as in the 2026-07 OpenAPI file: https url, whsec_ + 32 base64 characters)
if ($path === '/webhook' && $method === 'POST') {
    $topics = $body['topics'] ?? null;
    $url    = (string) ($body['url'] ?? '');
    $secret = $body['secret'] ?? null;
    if (!is_array($topics) || $topics === [] || !str_starts_with($url, 'https://')) {
        fake_reply(422, ['title' => 'topics and an https url are required', 'status' => 422]);
    }
    if ($secret !== null && !preg_match('#^whsec_[a-zA-Z0-9+/]{32}$#', (string) $secret)) {
        fake_reply(422, ['title' => 'secret must look like whsec_ followed by 32 base64 characters', 'status' => 422]);
    }
    $hook = [
        'id'          => (string) fake_id($state),
        'url'         => $url,
        'topics'      => array_values($topics),
        'description' => $body['description'] ?? null,
        'secret'      => $secret ?? ('whsec_' . base64_encode(random_bytes(24))),
        'enabled'     => true,
        'created_at'  => fake_now(),
    ];
    $state['webhooks'][$hook['id']] = $hook;
    fake_state_save($stateFile, $state);
    fake_reply(200, array_diff_key($hook, ['enabled' => 1]));
}

if ($path === '/webhook' && $method === 'GET') {
    // The list never shows the secret.
    $page = fake_page(array_map(fn ($h) => array_diff_key($h, ['secret' => 1]), array_values($state['webhooks'] ?? [])), $query);
    fake_state_save($stateFile, $state);
    fake_reply(200, $page);
}

if (preg_match('#^/webhook/(\d+)$#', $path, $wm) && $method === 'DELETE') {
    if (!isset($state['webhooks'][$wm[1]])) {
        fake_error(404, 'Webhook subscription not found.');
    }
    unset($state['webhooks'][$wm[1]]);
    fake_state_save($stateFile, $state);
    http_response_code(204);
    exit;
}

// Inventory
if ($path === '/inventory-level' && $method === 'GET') {
    $ids   = array_filter(explode(',', (string) ($query['InventoryIds'] ?? '')));
    $items = array_filter($state['inventory'], fn ($i) => $ids === [] || in_array((string) $i['inventory_id'], $ids, true));
    $page  = fake_page(array_map('fake_inventory_view', $items), $query);
    fake_state_save($stateFile, $state);
    fake_reply(200, $page);
}

fake_state_save($stateFile, $state);
fake_error(404, "The fake server has no {$method} {$path}.");

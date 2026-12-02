<?php
/*
 * TIENDA: puente entre el carrito de /tienda y el pago de Stripe.
 *   GET  ?existencias      -> qué artículos quedan (para tachar tallas agotadas)
 *   POST {lineas, codigo}  -> comprueba precios y existencias, crea el pago en Stripe y devuelve su dirección
 * Los precios salen del catálogo del servidor (tienda-lib.php), nunca del navegador.
 */
require __DIR__ . '/tienda-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function responde(array $d, int $c = 200): void {
    http_response_code($c);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['existencias'])) {
    $e = tienda_existencias();
    $r = [];
    foreach (tienda_catalogo() as $sku => $a) $r[$sku] = ['hay' => $e[$sku] > 0, 'precio' => $a['precio']];
    responde(['ok' => true, 'articulos' => $r]);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responde(['ok' => false, 'error' => 'Método no permitido.'], 405);

$cfg = tienda_cfg();
if ($cfg['stripe_secreto'] === '') responde(['ok' => false, 'error' => 'La tienda está en mantenimiento. Vuelve a intentarlo en un rato.'], 503);
if (!cupo('tienda_pago_' . md5(ip_visitante()), 20, 3600) || !cupo('tienda_pago_total', 300, 3600))
    responde(['ok' => false, 'error' => 'Demasiados intentos seguidos. Espera un poco y vuelve a probar.'], 429);

$E = json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true);
if (!is_array($E) || !is_array($E['lineas'] ?? null)) responde(['ok' => false, 'error' => 'Carrito no válido.'], 400);

/* 1. Carrito: solo artículos del catálogo, cantidades razonables y que haya existencias */
$cat = tienda_catalogo();
$exist = tienda_existencias();
$lineas = [];
foreach (array_slice($E['lineas'], 0, 20) as $l) {
    if (!is_array($l)) continue;
    $sku = (string) ($l['sku'] ?? '');
    $n = (int) ($l['q'] ?? 0);
    if (!isset($cat[$sku]) || $n < 1) continue;
    $lineas[$sku] = min(TIENDA_MAX_UNIDADES, ($lineas[$sku] ?? 0) + $n);
}
if (!$lineas) responde(['ok' => false, 'error' => 'Tu carrito está vacío.'], 400);
foreach ($lineas as $sku => $n) {
    if ($exist[$sku] < 1) responde(['ok' => false, 'error' => tienda_nombre($cat[$sku]) . ' se ha agotado. Quítalo del carrito para seguir.', 'agotado' => $sku], 409);
    if ($exist[$sku] < $n) responde(['ok' => false, 'error' => 'Solo quedan ' . $exist[$sku] . ' de ' . tienda_nombre($cat[$sku]) . '.', 'agotado' => $sku], 409);
}

/* 2. Código de descuento (si lo han escrito en la web): tiene que existir y estar activo en Stripe */
$codigo = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($E['codigo'] ?? '')));
$promo = null; $descuento = 0;
$sub = tienda_importes($lineas)['subtotal'];
if ($codigo !== '') {
    $r = stripe('GET', '/v1/promotion_codes', ['code' => $codigo, 'active' => 'true', 'limit' => 1]);
    $promo = $r['data'][0] ?? null;
    if (!$promo) responde(['ok' => false, 'error' => 'El código «' . $codigo . '» no existe o ha caducado.'], 400);
    $cupon = $promo['coupon'] ?? ($promo['promotion']['coupon'] ?? null);
    if (is_string($cupon)) { $cupon = stripe('GET', '/v1/coupons/' . rawurlencode($cupon)); }
    if (is_array($cupon)) {
        if (!empty($cupon['percent_off'])) $descuento = (int) round($sub * $cupon['percent_off'] / 100);
        elseif (!empty($cupon['amount_off'])) $descuento = min($sub, (int) $cupon['amount_off']);
    }
}
$imp = tienda_importes($lineas, $descuento);

/* 3. Crear el pago en Stripe */
$web = rtrim($cfg['web'], '/');
$p = [
    'mode' => 'payment',
    'locale' => 'es',
    'success_url' => $web . '/tienda?pedido=ok',
    'cancel_url' => $web . '/tienda?pedido=cancelado',
    'shipping_address_collection' => ['allowed_countries' => ['ES']],
    'phone_number_collection' => ['enabled' => 'true'],
    'billing_address_collection' => 'auto',
    'expires_at' => time() + 3600,
    'metadata' => ['lineas' => json_encode($lineas), 'origen' => 'dashcams.es'],
    'payment_intent_data' => ['description' => 'Pedido tienda Dashcams España'],
    'shipping_options' => [[ 'shipping_rate_data' => [
        'type' => 'fixed_amount',
        'display_name' => $imp['envio'] === 0 ? 'Envío gratis' : ($imp['camiseta'] ? 'Envío con seguimiento' : 'Carta ordinaria (sin seguimiento)'),
        'fixed_amount' => ['amount' => $imp['envio'], 'currency' => 'eur'],
        'delivery_estimate' => ['minimum' => ['unit' => 'business_day', 'value' => 2], 'maximum' => ['unit' => 'business_day', 'value' => $imp['camiseta'] ? 5 : 7]],
    ]]],
    'line_items' => [],
];
foreach ($lineas as $sku => $n) {
    $a = $cat[$sku];
    $p['line_items'][] = ['quantity' => $n, 'price_data' => ['currency' => 'eur', 'unit_amount' => $a['precio'],
        'product_data' => ['name' => tienda_nombre($a), 'images' => [tienda_foto($a)], 'metadata' => ['sku' => $sku]]]];
}
if ($promo) { $p['discounts'] = [['promotion_code' => $promo['id']]]; $p['metadata']['codigo'] = $codigo; }
else $p['allow_promotion_codes'] = 'true';

$s = stripe('POST', '/v1/checkout/sessions', $p);
if (($s['_codigo'] ?? 0) !== 200 || empty($s['url'])) {
    error_log('tienda: Stripe respondió ' . ($s['_codigo'] ?? 0) . ' ' . substr(json_encode($s['error'] ?? $s), 0, 300));
    responde(['ok' => false, 'error' => 'No hemos podido abrir el pago. Vuelve a intentarlo en un minuto.'], 502);
}
responde(['ok' => true, 'url' => $s['url']]);

<?php
/*
 * AVISOS DE STRIPE: cuando un pago se completa, Stripe llama aquí.
 * Comprueba la firma, vuelve a pedir el pago a Stripe (para no fiarse de nada que llegue de fuera),
 * guarda el pedido, descuenta existencias y manda los correos (a Jose y al cliente).
 * En Stripe: Desarrolladores > Webhooks > https://dashcams.es/stripe-webhook.php
 * con los eventos checkout.session.completed y checkout.session.async_payment_succeeded.
 */
require __DIR__ . '/tienda-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function fin(int $c, string $m = ''): void { http_response_code($c); echo json_encode(['ok' => $c < 300, 'm' => $m]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fin(405);
$cuerpo = (string) file_get_contents('php://input', false, null, 0, 1000000);
$cfg = tienda_cfg();
if (!stripe_firma_valida($cuerpo, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $cfg['stripe_webhook'])) fin(400, 'firma');

$ev = json_decode($cuerpo, true);
$tipo = (string) ($ev['type'] ?? '');
if (!in_array($tipo, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) fin(200, 'ignorado');
$id = (string) ($ev['data']['object']['id'] ?? ($ev['related_object']['id'] ?? ''));
if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $id)) fin(400, 'sin sesión');

/* Datos de verdad: se piden a Stripe con la clave secreta */
$s = stripe('GET', '/v1/checkout/sessions/' . rawurlencode($id));
if (($s['_codigo'] ?? 0) !== 200) fin(500, 'stripe');
if (($s['payment_status'] ?? '') !== 'paid') fin(200, 'pendiente de pago');

/* ¿Ya lo tenemos? (Stripe puede repetir avisos) */
$hecho = tienda_json_cambiar(tienda_datos('sesiones.json'), function (&$d) use ($id) {
    if (isset($d[$id])) return $d[$id];
    $d[$id] = 'procesando';
    return null;
});
if ($hecho !== null && $hecho !== 'procesando') fin(200, 'repetido ' . $hecho);

$cat = tienda_catalogo();
$lin = json_decode((string) ($s['metadata']['lineas'] ?? ''), true);
$lineas = [];
if (is_array($lin)) foreach ($lin as $sku => $n) if (isset($cat[$sku]) && (int) $n > 0)
    $lineas[] = ['sku' => $sku, 'nombre' => tienda_nombre($cat[$sku]), 'producto' => $cat[$sku]['producto'], 'talla' => $cat[$sku]['talla'], 'cant' => (int) $n, 'precio' => $cat[$sku]['precio']];

$cli = $s['customer_details'] ?? [];
$env = $s['shipping_details'] ?? ($s['collected_information']['shipping_details'] ?? []);
$dir = $env['address'] ?? ($cli['address'] ?? []);
$td = $s['total_details'] ?? [];

/* Número de pedido correlativo: DE-0001, DE-0002... */
$num = tienda_json_cambiar(tienda_datos('contador.json'), function (&$d) { $d['ultimo'] = (int) ($d['ultimo'] ?? 0) + 1; return sprintf('DE-%04d', $d['ultimo']); });
$pedido = [
    'num' => $num,
    'fecha' => date('c'),
    'estado' => 'pendiente',
    'cliente' => ['nombre' => (string) ($cli['name'] ?? ''), 'correo' => (string) ($cli['email'] ?? ''), 'telefono' => (string) ($cli['phone'] ?? '')],
    'envio' => ['nombre' => (string) ($env['name'] ?? ($cli['name'] ?? '')), 'linea1' => (string) ($dir['line1'] ?? ''), 'linea2' => (string) ($dir['line2'] ?? ''),
                'cp' => (string) ($dir['postal_code'] ?? ''), 'ciudad' => (string) ($dir['city'] ?? ''), 'provincia' => (string) ($dir['state'] ?? ''), 'pais' => (string) ($dir['country'] ?? 'ES')],
    'lineas' => $lineas,
    'importes' => ['subtotal' => (int) ($s['amount_subtotal'] ?? 0), 'descuento' => (int) ($td['amount_discount'] ?? 0),
                   'envio' => (int) ($td['amount_shipping'] ?? ($s['shipping_cost']['amount_total'] ?? 0)), 'total' => (int) ($s['amount_total'] ?? 0)],
    'codigo' => (string) ($s['metadata']['codigo'] ?? ''),
    'con_seguimiento' => (bool) array_filter($lineas, function ($l) use ($cat) { return $cat[$l['sku']]['tipo'] === 'camiseta'; }),
    'seguimiento' => '',
    'fecha_envio' => '',
    'notas' => '',
    'stripe' => ['sesion' => $id, 'pago' => (string) (is_array($s['payment_intent'] ?? null) ? $s['payment_intent']['id'] : ($s['payment_intent'] ?? ''))],
];
tienda_pedido_guardar($pedido);
$cambios = [];
foreach ($lineas as $l) $cambios[$l['sku']] = -$l['cant'];
tienda_existencias_cambiar($cambios);
tienda_json_cambiar(tienda_datos('sesiones.json'), function (&$d) use ($id, $num) { $d[$id] = $num; });

/* Correo para Jose */
$dirtxt = tienda_direccion($pedido['envio']);
$txt = "Nuevo pedido $num\n\n";
foreach ($lineas as $l) $txt .= $l['cant'] . ' × ' . $l['nombre'] . "\n";
$txt .= "\nTotal cobrado: " . eur($pedido['importes']['total']) . ($pedido['codigo'] ? ' (código ' . $pedido['codigo'] . ')' : '') . "\n\nEnviar a:\n$dirtxt\nTeléfono: {$pedido['cliente']['telefono']}\nCorreo: {$pedido['cliente']['correo']}\n\nPanel: {$cfg['web']}/pedidos\n";
$html = '<p style="margin:0 0 14px;">Ha entrado un pedido. Prepáralo y márcalo como enviado en el panel.</p>' . tienda_resumen_html($pedido)
    . '<p style="margin:18px 0 6px;font-weight:bold;">Enviar a</p><p style="margin:0;white-space:pre-line;">' . h($dirtxt) . '</p>'
    . '<p style="margin:10px 0 0;font-size:14px;color:#55577a;">' . h($pedido['cliente']['telefono']) . ' · ' . h($pedido['cliente']['correo']) . '</p>'
    . '<p style="margin:22px 0 0;"><a href="' . h($cfg['web']) . '/pedidos?ver=' . h($num) . '" style="display:inline-block;padding:12px 22px;background:#fbb80c;color:#1f2147;font-weight:bold;text-decoration:none;border-radius:10px;">Abrir en el panel</a></p>';
tienda_correo($cfg['aviso'], "🛒 Pedido $num · " . eur($pedido['importes']['total']), "Nuevo pedido $num", $html, $txt, $pedido['cliente']['correo']);

/* Correo para el cliente */
$nombre = trim(explode(' ', $pedido['cliente']['nombre'])[0] ?? '');
$txt = '¡Gracias' . ($nombre ? ", $nombre" : '') . "! Hemos recibido tu pedido $num.\n\n";
foreach ($lineas as $l) $txt .= $l['cant'] . ' × ' . $l['nombre'] . "\n";
$txt .= "\nTotal: " . eur($pedido['importes']['total']) . "\n\nLo enviaremos a:\n$dirtxt\n\n" . ($pedido['con_seguimiento'] ? 'Te mandaremos el número de seguimiento cuando salga.' : 'Va por carta ordinaria, sin seguimiento. Te avisaremos cuando salga.') . "\n\nJose, de Dashcams España\n";
$html = '<p style="margin:0 0 14px;">¡Gracias' . ($nombre ? ', ' . h($nombre) : '') . '! Hemos recibido tu pedido <strong>' . h($num) . '</strong>.</p>' . tienda_resumen_html($pedido)
    . '<p style="margin:18px 0 6px;font-weight:bold;">Lo enviaremos a</p><p style="margin:0;white-space:pre-line;">' . h($dirtxt) . '</p>'
    . '<p style="margin:18px 0 0;">' . ($pedido['con_seguimiento'] ? 'Cuando salga te mandaremos el número de seguimiento de Correos.' : 'Va por carta ordinaria, sin seguimiento. Te avisaremos cuando salga.') . '</p>'
    . '<p style="margin:18px 0 0;">Jose, de Dashcams España</p>';
tienda_correo($pedido['cliente']['correo'], "Tu pedido $num de Dashcams España", 'Pedido recibido', $html, $txt);

fin(200, $num);

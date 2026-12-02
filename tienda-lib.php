<?php
/*
 * TIENDA PROPIA CON STRIPE — funciones comunes (no se abre directamente: lo bloquea .htaccess).
 * La usan tienda.php (carrito -> pago), stripe-webhook.php (pago confirmado -> pedido) y pedidos.php (panel).
 *
 * Necesita «tienda-config.php» FUERA de public_html (una carpeta por encima), con:
 *
 *   <?php return [
 *     'stripe_secreto' => 'sk_test_...',        // clave secreta de Stripe (empieza por sk_test_ en pruebas, sk_live_ en real)
 *     'stripe_webhook' => 'whsec_...',          // secreto del webhook (Stripe > Desarrolladores > Webhooks)
 *     'panel_hash'     => '',                   // contraseña del panel cifrada (la genera el propio panel la primera vez)
 *     'remitente'      => 'pedidos@dashcams.es',// buzón del dominio desde el que salen los correos
 *     'aviso'          => 'dashcams.esp@gmail.com', // aquí llega el aviso de cada pedido
 *     'remite'         => "Dashcams España\nCalle ...\n08000 Ciudad (Provincia)", // remite para las etiquetas
 *   ];
 *
 * Los pedidos y las existencias se guardan en la carpeta «tienda-datos», también fuera de public_html.
 */

date_default_timezone_set('Europe/Madrid');

const TIENDA_ENVIO_GRATIS = 3500;   // céntimos: envío gratis desde 35 €
const TIENDA_ENVIO_CARTA  = 199;    // solo llaveros: carta ordinaria sin seguimiento
const TIENDA_ENVIO_PAQ    = 299;    // con camiseta: envío con seguimiento
const TIENDA_MAX_UNIDADES = 10;     // por artículo

/* Catálogo: el precio que se cobra sale SIEMPRE de aquí, nunca de lo que mande el navegador. */
function tienda_catalogo(): array {
    $cdn = 'https://cdn.shopify.com/s/files/1/1084/6978/0810/files/';
    $cam = ['producto' => 'Camiseta Edición Especial Ibiza98', 'tipo' => 'camiseta', 'precio' => 3000, 'foto' => 'ibiza98.jpg', 'foto_cdn' => $cdn . 'Ibiza1.png?v=1790799606&width=800'];
    return [
        'ibiza98-s'  => $cam + ['talla' => 'S',  'inicial' => 5],
        'ibiza98-m'  => $cam + ['talla' => 'M',  'inicial' => 10],
        'ibiza98-l'  => $cam + ['talla' => 'L',  'inicial' => 10],
        'ibiza98-xl' => $cam + ['talla' => 'XL', 'inicial' => 5],
        'llavero-gracias-a' => ['producto' => 'Llavero «Gracias A»', 'tipo' => 'llavero', 'precio' => 599, 'talla' => '', 'inicial' => 49, 'foto' => 'llavero-gracias-a.jpg', 'foto_cdn' => $cdn . 'LLGA1.png?v=1790803943&width=800'],
        'llavero-escudo'    => ['producto' => 'Llavero Dashcams España', 'tipo' => 'llavero', 'precio' => 599, 'talla' => '', 'inicial' => 99, 'foto' => 'llavero-escudo.jpg', 'foto_cdn' => $cdn . 'LLDH1.png?v=1790805177&width=800'],
    ];
}
function tienda_nombre(array $art): string { return $art['producto'] . ($art['talla'] !== '' ? ' (talla ' . $art['talla'] . ')' : ''); }
/* Foto pública del artículo: la de la web si ya está copiada en /img/tienda, si no la de Shopify */
function tienda_foto(array $art): string {
    return is_file(__DIR__ . '/img/tienda/' . $art['foto']) ? 'https://dashcams.es/img/tienda/' . $art['foto'] : $art['foto_cdn'];
}

/* ---------- Configuración y carpeta de datos ---------- */
function tienda_cfg(): array {
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    foreach ([__DIR__ . '/../tienda-config.php', __DIR__ . '/tienda-config.php'] as $f) {
        if (is_file($f)) { $r = require $f; if (is_array($r)) $c = $r; break; }
    }
    $c += ['stripe_secreto' => '', 'stripe_webhook' => '', 'panel_hash' => '', 'remitente' => 'pedidos@dashcams.es',
           'aviso' => 'dashcams.esp@gmail.com', 'remite' => 'Dashcams España', 'stripe_api' => 'https://api.stripe.com',
           'datos' => __DIR__ . '/../tienda-datos', 'web' => 'https://dashcams.es'];
    return $c;
}
function tienda_datos(string $archivo = ''): string {
    $d = rtrim(tienda_cfg()['datos'], '/');
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\n"); }
    if (!is_dir($d . '/pedidos')) @mkdir($d . '/pedidos', 0700, true);
    return $d . ($archivo !== '' ? '/' . $archivo : '');
}
/* Lee y escribe un JSON con bloqueo, para que dos pedidos a la vez no se pisen */
function tienda_json_cambiar(string $ruta, callable $cambio) {
    $h = fopen($ruta, 'c+');
    if (!$h) throw new RuntimeException('No se puede abrir ' . basename($ruta));
    flock($h, LOCK_EX);
    $datos = json_decode((string) stream_get_contents($h), true);
    if (!is_array($datos)) $datos = [];
    $res = $cambio($datos);
    ftruncate($h, 0); rewind($h);
    fwrite($h, json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($h); flock($h, LOCK_UN); fclose($h);
    return $res;
}
function tienda_json_leer(string $ruta): array {
    if (!is_file($ruta)) return [];
    $d = json_decode((string) file_get_contents($ruta), true);
    return is_array($d) ? $d : [];
}

/* ---------- Existencias ---------- */
function tienda_existencias(): array {
    $e = tienda_json_leer(tienda_datos('existencias.json'));
    $r = [];
    foreach (tienda_catalogo() as $sku => $a) $r[$sku] = isset($e[$sku]) ? max(0, (int) $e[$sku]) : $a['inicial'];
    return $r;
}
function tienda_existencias_cambiar(array $cambios, bool $absoluto = false): void {
    $cat = tienda_catalogo();
    tienda_json_cambiar(tienda_datos('existencias.json'), function (&$e) use ($cambios, $absoluto, $cat) {
        foreach ($cat as $sku => $a) if (!isset($e[$sku])) $e[$sku] = $a['inicial'];
        foreach ($cambios as $sku => $n) {
            if (!isset($cat[$sku])) continue;
            $e[$sku] = max(0, $absoluto ? (int) $n : (int) $e[$sku] + (int) $n);
        }
    });
}

/* ---------- Pedidos ---------- */
function tienda_pedido_ruta(string $num): string {
    if (!preg_match('/^DE-\d{4,6}$/', $num)) throw new InvalidArgumentException('Pedido no válido');
    return tienda_datos('pedidos/' . $num . '.json');
}
function tienda_pedido(string $num): ?array { try { $p = tienda_json_leer(tienda_pedido_ruta($num)); return $p ?: null; } catch (Throwable $e) { return null; } }
function tienda_pedido_guardar(array $p): void {
    $f = tienda_pedido_ruta($p['num']);
    file_put_contents($f . '.tmp', json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($f . '.tmp', $f);
}
function tienda_pedidos(): array {
    $l = [];
    foreach (glob(tienda_datos('pedidos') . '/DE-*.json') ?: [] as $f) { $p = tienda_json_leer($f); if ($p) $l[] = $p; }
    usort($l, function ($a, $b) { return strcmp($b['num'], $a['num']); });
    return $l;
}

/* ---------- Stripe ---------- */
function stripe(string $metodo, string $ruta, array $datos = []): array {
    $cfg = tienda_cfg();
    if ($cfg['stripe_secreto'] === '') throw new RuntimeException('Stripe sin configurar');
    $url = rtrim($cfg['stripe_api'], '/') . $ruta;
    $q = http_build_query($datos, '', '&');
    if ($metodo === 'GET' && $q !== '') { $url .= '?' . $q; $q = ''; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cfg['stripe_secreto'], 'Content-Type: application/x-www-form-urlencoded'],
    ]);
    if ($metodo !== 'GET') curl_setopt($ch, CURLOPT_POSTFIELDS, $q);
    $r = curl_exec($ch);
    $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = json_decode((string) $r, true);
    if (!is_array($d)) $d = [];
    $d['_codigo'] = $c;
    return $d;
}
/* Comprueba la firma que Stripe pone en cada aviso (Stripe-Signature: t=...,v1=...) */
function stripe_firma_valida(string $cuerpo, string $cabecera, string $secreto, int $tolerancia = 300): bool {
    if ($secreto === '' || $cabecera === '') return false;
    $t = null; $firmas = [];
    foreach (explode(',', $cabecera) as $parte) {
        $kv = explode('=', trim($parte), 2);
        if (count($kv) !== 2) continue;
        if ($kv[0] === 't') $t = $kv[1];
        elseif ($kv[0] === 'v1') $firmas[] = $kv[1];
    }
    if ($t === null || !ctype_digit($t) || !$firmas || abs(time() - (int) $t) > $tolerancia) return false;
    $esperada = hash_hmac('sha256', $t . '.' . $cuerpo, $secreto);
    foreach ($firmas as $f) if (hash_equals($esperada, $f)) return true;
    return false;
}

/* ---------- Cálculos ---------- */
/* $lineas = [sku => cantidad]. Devuelve los importes en céntimos. $descuento en céntimos (si se conoce). */
function tienda_importes(array $lineas, int $descuento = 0): array {
    $cat = tienda_catalogo();
    $sub = 0; $camiseta = false;
    foreach ($lineas as $sku => $n) { $sub += $cat[$sku]['precio'] * $n; if ($cat[$sku]['tipo'] === 'camiseta') $camiseta = true; }
    // El envío gratis se decide con el precio ANTES del descuento: un código nunca hace pagar envío.
    $envio = $sub >= TIENDA_ENVIO_GRATIS ? 0 : ($camiseta ? TIENDA_ENVIO_PAQ : TIENDA_ENVIO_CARTA);
    return ['subtotal' => $sub, 'descuento' => $descuento, 'envio' => $envio, 'total' => max(0, $sub - $descuento) + $envio, 'camiseta' => $camiseta];
}
function eur(int $c): string { return number_format($c / 100, 2, ',', '.') . ' €'; }
function h($t): string { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); }

/* ---------- Seguridad común ---------- */
function ip_visitante(): string {
    $r = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if ($r !== '' && filter_var($r, FILTER_VALIDATE_IP)) return $r;
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'desconocida');
}
function cupo(string $nombre, int $max, int $segundos, int $peso = 1): bool {
    $f = sys_get_temp_dir() . '/dashcams_cupo_' . preg_replace('/[^a-z0-9_]/', '', strtolower($nombre));
    $hd = @fopen($f, 'c+');
    if (!$hd) return true;
    flock($hd, LOCK_EX);
    $ahora = time(); $vivos = []; $suma = 0;
    foreach (explode(',', (string) stream_get_contents($hd)) as $e) {
        [$t, $p] = array_pad(explode(':', $e, 2), 2, '1');
        if ((int) $t > $ahora - $segundos) { $vivos[] = (int) $t . ':' . (int) $p; $suma += (int) $p; }
    }
    $ok = $suma + $peso <= $max;
    if ($ok) $vivos[] = $ahora . ':' . $peso;
    ftruncate($hd, 0); rewind($hd); fwrite($hd, implode(',', $vivos));
    flock($hd, LOCK_UN); fclose($hd);
    return $ok;
}

/* ---------- Correos ---------- */
function tienda_correo(string $para, string $asunto, string $titulo, string $html, string $texto, string $responder = ''): bool {
    $cfg = tienda_cfg();
    $limpio = function ($t) { return trim(preg_replace('/[\r\n]+/', ' ', (string) $t)); };
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) return false;
    $cuerpo_html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($titulo) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#eeedf3;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eeedf3;"><tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#1f2147;">'
        . '<tr><td align="center" style="background:#1f2147;padding:24px;"><img src="https://dashcams.es/logo-dashcams.png" width="60" height="60" alt="Dashcams España" style="display:block;border:0;border-radius:12px;">'
        . '<h1 style="margin:12px 0 0;font-size:24px;line-height:1.2;color:#ffffff;">' . h($titulo) . '</h1></td></tr>'
        . '<tr><td style="padding:26px 30px;font-size:16px;line-height:1.6;">' . $html . '</td></tr>'
        . '<tr><td align="center" style="padding:0 30px 24px;font-size:13px;color:#6a6c8a;">Dashcams España · <a href="https://dashcams.es/tienda" style="color:#6a6c8a;">dashcams.es/tienda</a> · ¿Dudas? Responde a este correo.</td></tr>'
        . '</table></td></tr></table></body></html>';
    $fr = 'b_' . bin2hex(random_bytes(12));
    $cuerpo = "--$fr\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($texto))
        . "--$fr\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($cuerpo_html)) . "--$fr--\r\n";
    $cab = 'From: =?UTF-8?B?' . base64_encode('Dashcams España') . "?= <{$cfg['remitente']}>\r\n";
    if ($responder !== '' && filter_var($responder, FILTER_VALIDATE_EMAIL)) $cab .= 'Reply-To: ' . $limpio($responder) . "\r\n";
    $cab .= "MIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$fr\"\r\n";
    return @mail($para, '=?UTF-8?B?' . base64_encode($limpio($asunto)) . '?=', $cuerpo, $cab, '-f' . $cfg['remitente']);
}
/* Tabla de artículos e importes para los correos */
function tienda_resumen_html(array $p): string {
    $f = '';
    foreach ($p['lineas'] as $l) $f .= '<tr><td style="padding:6px 0;">' . h($l['cant'] . ' × ' . $l['nombre']) . '</td><td align="right" style="padding:6px 0;white-space:nowrap;">' . eur($l['cant'] * $l['precio']) . '</td></tr>';
    $i = $p['importes'];
    $f .= '<tr><td style="padding:6px 0;border-top:1px solid #e3e2ec;">Envío</td><td align="right" style="padding:6px 0;border-top:1px solid #e3e2ec;">' . ($i['envio'] ? eur($i['envio']) : 'Gratis') . '</td></tr>';
    if ($i['descuento']) $f .= '<tr><td style="padding:6px 0;">Descuento' . ($p['codigo'] ? ' (' . h($p['codigo']) . ')' : '') . '</td><td align="right" style="padding:6px 0;">−' . eur($i['descuento']) . '</td></tr>';
    $f .= '<tr><td style="padding:8px 0;font-weight:bold;font-size:18px;">Total</td><td align="right" style="padding:8px 0;font-weight:bold;font-size:18px;">' . eur($i['total']) . '</td></tr>';
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:15px;">' . $f . '</table>';
}
function tienda_direccion(array $e): string {
    return implode("\n", array_filter([$e['nombre'] ?? '', $e['linea1'] ?? '', $e['linea2'] ?? '', trim(($e['cp'] ?? '') . ' ' . ($e['ciudad'] ?? '')), $e['provincia'] ?? '', ($e['pais'] ?? '') !== 'ES' ? ($e['pais'] ?? '') : '']));
}

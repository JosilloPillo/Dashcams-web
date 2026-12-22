<?php
/*
 * CONTADOR DE USO DE LAS APPS (dashcams.es/contador.php) — propio y anónimo.
 *
 * Las apps de la web (Buscador de PK, Gasolineras baratas, Parte amistoso y la página de la app
 * de Android) avisan aquí cuando alguien las abre o hace algo (buscar, planificar una ruta,
 * crear el PDF...). Se guardan solo totales por día: cuántas personas y cuántas veces.
 *
 * Privacidad:
 *  - No pone cookies ni guarda nada en el móvil del visitante (no hace falta aviso de cookies).
 *  - Para no contar dos veces a la misma persona en un día se usa una huella de su IP y su
 *    navegador cifrada con una clave aleatoria que cambia cada día. Al día siguiente se borran
 *    la clave y las huellas, y solo quedan los totales: ya no hay forma de saber quién fue.
 *  - No se guarda la IP, ni la ubicación, ni lo que se busca.
 *
 * Los totales se ven en el panel privado: dashcams.es/pedidos → pestaña «Apps».
 * Los datos van a <carpeta de datos de la tienda>/uso/dia-AAAA-MM-DD.json (fuera de public_html).
 */
require __DIR__ . '/tienda-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

const USO_APPS = [
    'app'                 => ['abrir', 'descarga', 'descarga_ios'],
    'buscador-pk'         => ['abrir', 'buscar', 'donde_estoy', 'ayuda'],
    'gasolineras-baratas' => ['abrir', 'buscar', 'ruta', 'gpx', 'descarga'],
    'parte-amistoso'      => ['abrir', 'empezar', 'pdf'],
];
const USO_MAX_PERSONA = 60; // como mucho, avisos por persona, app y día (evita que alguien infle los números)

date_default_timezone_set('Europe/Madrid');

function uso_dir(): string {
    $d = tienda_datos('uso');
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}

/* Quita la clave del día y las huellas de los días que ya han terminado: solo quedan los totales */
function uso_cerrar_dias_pasados(string $hoy): void {
    $dir = uso_dir();
    $marca = $dir . '/ultimo-dia.txt';
    if (@file_get_contents($marca) === $hoy) return;
    foreach (glob($dir . '/dia-*.json') ?: [] as $f) {
        if (basename($f) === "dia-$hoy.json") continue;
        tienda_json_cambiar($f, function (&$d) { unset($d['sal'], $d['vistos']); });
    }
    @file_put_contents($marca, $hoy, LOCK_EX);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit; }

$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|headless|lighthouse|pagespeed|preview|python|curl|wget|java\/|go-http/i', $ua)) { http_response_code(204); exit; }

$in = json_decode((string) file_get_contents('php://input', false, null, 0, 400), true);
$app = is_array($in) ? (string) ($in['a'] ?? '') : '';
$acc = is_array($in) ? (string) ($in['e'] ?? '') : '';
if (!isset(USO_APPS[$app]) || !in_array($acc, USO_APPS[$app], true)) { http_response_code(400); exit; }

/* Freno general por si alguien bombardea el contador */
if (!cupo('uso_apps', 6000, 600)) { http_response_code(429); exit; }

$hoy = date('Y-m-d');
try {
    uso_cerrar_dias_pasados($hoy);
    tienda_json_cambiar(uso_dir() . "/dia-$hoy.json", function (&$d) use ($app, $acc, $ua) {
        if (empty($d['sal'])) $d['sal'] = bin2hex(random_bytes(16));
        $huella = $app . '|' . substr(hash_hmac('sha256', ip_visitante() . '|' . $ua, $d['sal']), 0, 20);
        $n = (int) ($d['vistos'][$huella] ?? 0);
        if ($n >= USO_MAX_PERSONA) return;
        $d['vistos'][$huella] = $n + 1;
        if ($n === 0) $d['apps'][$app]['personas'] = (int) ($d['apps'][$app]['personas'] ?? 0) + 1;
        $d['apps'][$app]['acciones'][$acc] = (int) ($d['apps'][$app]['acciones'][$acc] ?? 0) + 1;
    });
} catch (Throwable $e) {
    http_response_code(500); exit;
}
http_response_code(204);

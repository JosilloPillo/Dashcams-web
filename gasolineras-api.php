<?php
/*
 * HISTÓRICO DE PRECIOS PARA LA APP «GASOLINERAS BARATAS» (dashcams.es/gasolineras-api.php)
 *
 * Varias veces al día descarga los precios oficiales de toda España del Ministerio para la
 * Transición Ecológica (un combustible cada vez) y guarda solo la MEDIA de cada provincia y la de
 * España. Así la tendencia («3 céntimos menos que hace una semana») es la misma para todo el mundo.
 *
 * Usos:
 *   GET  ?c=g95&prov=28    → serie de la provincia 28 y de España para gasolina 95 (la usa la app)
 *   GET  ?prueba=1         → comprueba si este servidor llega al Ministerio (para hacer pruebas)
 *   CLI  php gasolineras-api.php recoger      → recoge todos los combustibles (tarea programada de hPanel)
 *
 * Si no hay tarea programada, se recoge sola: cuando alguien pide un combustible cuyos datos tienen
 * más de 4 horas, se le contesta con lo que hay y después se descargan los nuevos.
 *
 * Privacidad: la app solo envía el código de provincia y el combustible (nunca la ubicación). No se
 * guarda nada de quien pregunta. Los datos van a <carpeta de datos de la tienda>/gasolineras/ (fuera de public_html).
 */
require __DIR__ . '/tienda-lib.php';

date_default_timezone_set('Europe/Madrid');
@ini_set('memory_limit', '512M'); // el listado de toda España pesa bastante

const GAS_RAIZ = 'https://energia.serviciosmin.gob.es/ServiciosRestCarburantes/PreciosCarburantes/';
// Clave de la app → código de producto del Ministerio
const GAS_PRODUCTOS = ['g95' => 1, 'gA' => 4, 'g98' => 3, 'gAp' => 5, 'g95p' => 20, 'glp' => 17, 'gnc' => 18, 'ad' => 26];
const GAS_CADUCA = 4 * 3600;     // a partir de 4 horas se vuelve a descargar
const GAS_DIAS = 400;            // días que se guardan
const GAS_RELLENO = 3;           // días antiguos que se intentan rellenar en cada recogida (si el Ministerio da históricos)

function gas_dir(): string {
    $d = tienda_datos('gasolineras');
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}

function gas_get(string $url, int $timeout = 60): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_ENCODING => '',                       // acepta gzip
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'DashcamsEspana-Gasolineras/1.0 (+https://dashcams.es)',
    ]);
    $t0 = microtime(true);
    $cuerpo = curl_exec($ch);
    $r = ['codigo' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'error' => curl_error($ch),
          'segundos' => round(microtime(true) - $t0, 1), 'cuerpo' => $cuerpo === false ? '' : (string) $cuerpo];
    curl_close($ch);
    return $r;
}

function gas_num($v): ?float {
    $s = trim((string) $v);
    if ($s === '') return null;
    $f = (float) str_replace(',', '.', $s);
    return $f > 0 ? $f : null;
}

/* Medias por provincia y de España (solo venta al público) de un listado del Ministerio */
function gas_medias(string $json): ?array {
    $j = json_decode($json, true);
    if (!is_array($j) || empty($j['ListaEESSPrecio'])) return null;
    $suma = []; $n = [];
    foreach ($j['ListaEESSPrecio'] as $e) {
        if (($e['Tipo Venta'] ?? '') === 'R') continue;
        $p = gas_num($e['PrecioProducto'] ?? '');
        $prov = (string) ($e['IDProvincia'] ?? '');
        if ($p === null || $p < 0.3 || $p > 5 || !preg_match('/^\d\d$/', $prov)) continue;
        $suma[$prov] = ($suma[$prov] ?? 0) + $p; $n[$prov] = ($n[$prov] ?? 0) + 1;
        $suma['ES'] = ($suma['ES'] ?? 0) + $p; $n['ES'] = ($n['ES'] ?? 0) + 1;
    }
    if (empty($n['ES'])) return null;
    $m = [];
    foreach ($suma as $k => $s) $m[$k] = round($s / $n[$k], 4);
    ksort($m);
    return $m;
}

/* Descarga un combustible (hoy y, si se puede, algún día antiguo que falte) y lo guarda */
function gas_recoger(string $c): array {
    $id = GAS_PRODUCTOS[$c];
    $archivo = gas_dir() . "/hist-$c.json";
    $hoy = (int) date('Ymd');
    $r = gas_get(GAS_RAIZ . 'EstacionesTerrestres/FiltroProducto/' . $id);
    $m = $r['codigo'] === 200 ? gas_medias($r['cuerpo']) : null;
    $info = ['c' => $c, 'codigo' => $r['codigo'], 'error' => $r['error'], 'segundos' => $r['segundos'], 'ok' => $m !== null];

    tienda_json_cambiar($archivo, function (&$d) use ($m, $hoy, $info) {
        $d['intento'] = time();
        if ($m !== null) { $d['dias'][(string) $hoy] = $m; $d['actualizado'] = time(); }
        $d['ultimo'] = $info;
    });

    // Relleno: si el Ministerio da históricos (EstacionesTerrestresHist), se van completando días pasados
    $d = tienda_json_leer($archivo);
    if ($m !== null && empty($d['sin_historico'])) {
        $hechos = 0;
        for ($i = 1; $i <= 60 && $hechos < GAS_RELLENO; $i++) {
            $dia = strtotime("-$i day");
            $k = date('Ymd', $dia);
            if (isset($d['dias'][$k])) continue;
            $h = gas_get(GAS_RAIZ . 'EstacionesTerrestresHist/FiltroProducto/' . date('d-m-Y', $dia) . '/' . $id, 90);
            $mh = $h['codigo'] === 200 ? gas_medias($h['cuerpo']) : null;
            $hechos++;
            if ($mh === null) {
                // No hay históricos (o falla): no se vuelve a intentar
                tienda_json_cambiar($archivo, function (&$x) use ($h) { $x['sin_historico'] = ['codigo' => $h['codigo'], 'cuando' => time()]; });
                break;
            }
            tienda_json_cambiar($archivo, function (&$x) use ($k, $mh) { $x['dias'][$k] = $mh; });
        }
    }

    // Solo los últimos GAS_DIAS días
    tienda_json_cambiar($archivo, function (&$x) {
        if (empty($x['dias'])) return;
        ksort($x['dias']);
        $x['dias'] = array_slice($x['dias'], -GAS_DIAS, null, true);
    });
    return $info;
}

/* Recoge un combustible si toca, sin que dos visitas lo hagan a la vez */
function gas_recoger_si_toca(string $c): void {
    $d = tienda_json_leer(gas_dir() . "/hist-$c.json");
    if (time() - (int) ($d['intento'] ?? 0) < GAS_CADUCA) return;
    $cerrojo = fopen(gas_dir() . "/recogiendo-$c.lock", 'c');
    if (!$cerrojo || !flock($cerrojo, LOCK_EX | LOCK_NB)) return;
    @set_time_limit(300);
    try { gas_recoger($c); } finally { flock($cerrojo, LOCK_UN); fclose($cerrojo); }
}

// ---------------------------------------------------------------- tarea programada
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'recoger') { fwrite(STDERR, "Uso: php gasolineras-api.php recoger\n"); exit(1); }
    @set_time_limit(0);
    foreach (array_keys(GAS_PRODUCTOS) as $c) {
        $i = gas_recoger($c);
        echo $c . ': ' . ($i['ok'] ? 'ok' : 'fallo') . ' (HTTP ' . $i['codigo'] . ', ' . $i['segundos'] . " s)\n";
    }
    exit(0);
}

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: https://dashcams.es');

function gas_salir(array $datos, int $codigo = 200, int $cache = 0): void {
    http_response_code($codigo);
    header($cache > 0 ? "Cache-Control: public, max-age=$cache" : 'Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ---------------------------------------------------------------- prueba de conexión
if (isset($_GET['prueba'])) {
    $a = gas_get(GAS_RAIZ . 'EstacionesTerrestres/FiltroProvinciaProducto/28/1', 30);
    $j = json_decode($a['cuerpo'], true);
    $h = gas_get(GAS_RAIZ . 'EstacionesTerrestresHist/FiltroProvinciaProducto/' . date('d-m-Y', strtotime('-7 day')) . '/28/1', 30);
    $jh = json_decode($h['cuerpo'], true);
    gas_salir([
        'llega_al_ministerio' => $a['codigo'] === 200 && !empty($j['ListaEESSPrecio']),
        'hoy' => ['http' => $a['codigo'], 'error' => $a['error'], 'segundos' => $a['segundos'],
                  'gasolineras_madrid' => is_array($j) ? count($j['ListaEESSPrecio'] ?? []) : 0, 'fecha' => $j['Fecha'] ?? null],
        'hace_una_semana' => ['http' => $h['codigo'], 'error' => $h['error'], 'segundos' => $h['segundos'],
                              'gasolineras_madrid' => is_array($jh) ? count($jh['ListaEESSPrecio'] ?? []) : 0, 'fecha' => $jh['Fecha'] ?? null],
        'servidor' => gethostname(),
    ]);
    exit;
}

// ---------------------------------------------------------------- serie para la app
$c = (string) ($_GET['c'] ?? '');
$prov = (string) ($_GET['prov'] ?? '');
if (!isset(GAS_PRODUCTOS[$c])) { gas_salir(['error' => 'combustible'], 400); exit; }
if ($prov !== '' && (!preg_match('/^\d\d$/', $prov) || (int) $prov < 1 || (int) $prov > 52)) { gas_salir(['error' => 'provincia'], 400); exit; }

$d = tienda_json_leer(gas_dir() . "/hist-$c.json");
$serie = function (string $k) use ($d): array {
    $s = [];
    foreach (($d['dias'] ?? []) as $dia => $m) if (isset($m[$k])) $s[] = [(int) $dia, $m[$k]];
    return array_slice($s, -180);
};
gas_salir([
    'c' => $c,
    'actualizado' => isset($d['actualizado']) ? date('c', (int) $d['actualizado']) : null,
    'provincia' => $prov !== '' ? $serie($prov) : [],
    'espana' => $serie('ES'),
], 200, 900);

// Contestado: si los datos son viejos, se descargan ahora (el que pregunta no espera)
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
else { @ob_end_flush(); @flush(); }
ignore_user_abort(true);
gas_recoger_si_toca($c);

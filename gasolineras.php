<?php
/*
 * Gasolineras más baratas: precios oficiales del Ministerio para la Transición Ecológica.
 *
 * El listado completo (unas 11.500 estaciones, 12 MB) se descarga como mucho cada 30 minutos, se reduce a lo que
 * usa la web y se guarda en la carpeta «gasolineras-datos», fuera de public_html. Cada consulta busca en esa copia.
 *
 * Petición: POST JSON {"lat":41.37,"lng":2.07,"km":10,"c":"g95"}  (POST para que las coordenadas no queden en los
 * registros de acceso del servidor). No se guarda nada de la consulta.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const FUENTE = 'https://energia.serviciosmin.gob.es/ServiciosRestCarburantes/PreciosCarburantes/EstacionesTerrestres/';
const CADUCA = 1800;          // 30 minutos, como el Ministerio
const MAX_KM = 50;
const MAX_RESULTADOS = 50;
/* Combustibles que mostramos: clave corta => campo del Ministerio */
const COMB = [
    'g95'  => 'Precio Gasolina 95 E5',
    'g95p' => 'Precio Gasolina 95 E5 Premium',
    'g98'  => 'Precio Gasolina 98 E5',
    'gA'   => 'Precio Gasoleo A',
    'gAp'  => 'Precio Gasoleo Premium',
    'glp'  => 'Precio Gases licuados del petróleo',
    'gnc'  => 'Precio Gas Natural Comprimido',
    'ad'   => 'Precio Adblue',
];

function salir(int $code, array $datos): void { http_response_code($code); echo json_encode($datos, JSON_UNESCAPED_UNICODE); exit; }

function ip_visitante(): string {
    $r = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if ($r !== '' && filter_var($r, FILTER_VALIDATE_IP)) return $r;
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'desconocida');
}
/* Cupo con ventana de tiempo en un archivo temporal con bloqueo (igual que en clips.php). */
function cupo(string $nombre, int $max, int $segundos, int $peso = 1): bool {
    $f = sys_get_temp_dir() . '/dashcams_cupo_' . preg_replace('/[^a-z0-9_]/', '', strtolower($nombre));
    $h = @fopen($f, 'c+');
    if (!$h) return true;
    flock($h, LOCK_EX);
    $ahora = time(); $vivos = []; $suma = 0;
    foreach (explode(',', (string) stream_get_contents($h)) as $e) {
        [$t, $p] = array_pad(explode(':', $e, 2), 2, '1');
        if ((int) $t > $ahora - $segundos) { $vivos[] = (int) $t . ':' . (int) $p; $suma += (int) $p; }
    }
    $ok = $suma + $peso <= $max;
    if ($ok) $vivos[] = $ahora . ':' . $peso;
    ftruncate($h, 0); rewind($h); fwrite($h, implode(',', $vivos));
    flock($h, LOCK_UN); fclose($h);
    return $ok;
}

function num(string $v): ?float { $v = trim($v); if ($v === '') return null; $f = (float) str_replace(',', '.', $v); return $f > 0 ? $f : null; }

/* Descarga y reduce el listado del Ministerio. Devuelve null si falla. */
function descargar(): ?array {
    @ini_set('memory_limit', '768M');   // el listado completo ocupa 12 MB y al leerlo crece bastante
    $ch = curl_init(FUENTE);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'dashcams.es (gasolineras)']);
    $txt = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($txt) || $code !== 200) return null;
    $j = json_decode($txt, true);
    if (!is_array($j) || empty($j['ListaEESSPrecio'])) return null;
    $est = [];
    foreach ($j['ListaEESSPrecio'] as $e) {
        $la = trim((string) ($e['Latitud'] ?? '')); $ln = trim((string) ($e['Longitud (WGS84)'] ?? ''));
        if ($la === '' || $ln === '') continue;
        $lat = (float) str_replace(',', '.', $la); $lng = (float) str_replace(',', '.', $ln);
        if ($lat < 27 || $lat > 44.5 || $lng < -18.5 || $lng > 4.6) continue;
        $p = [];
        foreach (COMB as $k => $campo) { $v = num((string) ($e[$campo] ?? '')); if ($v !== null) $p[$k] = $v; }
        if (!$p) continue;
        $est[] = [
            'id' => (string) ($e['IDEESS'] ?? ''), 'lat' => round($lat, 6), 'lng' => round($lng, 6),
            'r' => trim((string) ($e['Rótulo'] ?? '')), 'd' => trim((string) ($e['Dirección'] ?? '')),
            'm' => trim((string) ($e['Municipio'] ?? '')), 'pr' => trim((string) ($e['Provincia'] ?? '')),
            'cp' => trim((string) ($e['C.P.'] ?? '')), 'h' => trim((string) ($e['Horario'] ?? '')),
            'v' => ($e['Tipo Venta'] ?? 'P') === 'R' ? 'R' : 'P', 'p' => $p,
        ];
    }
    return $est ? ['fecha' => (string) ($j['Fecha'] ?? ''), 'est' => $est] : null;
}

/* Copia local: se renueva si tiene más de 30 minutos; si el Ministerio falla, se usa la anterior. */
function datos(): ?array {
    $dir = __DIR__ . '/../gasolineras-datos';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $f = $dir . '/precios.json';
    $edad = is_file($f) ? time() - filemtime($f) : PHP_INT_MAX;
    if ($edad > CADUCA) {
        $lk = @fopen($dir . '/descarga.lock', 'c');
        if ($lk && flock($lk, LOCK_EX | LOCK_NB)) {          // solo una petición descarga; las demás usan la copia
            clearstatcache(true, $f);
            if (!is_file($f) || time() - filemtime($f) > CADUCA) {
                $nuevo = descargar();
                if ($nuevo) { $tmp = $f . '.tmp'; file_put_contents($tmp, json_encode($nuevo, JSON_UNESCAPED_UNICODE)); rename($tmp, $f); }
                elseif (is_file($f)) @touch($f, time() - CADUCA + 300); // reintenta en 5 minutos
            }
            flock($lk, LOCK_UN);
        }
        if ($lk) fclose($lk);
    }
    if (!is_file($f)) return null;
    $d = json_decode((string) file_get_contents($f), true);
    return is_array($d) ? $d : null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') salir(405, ['error' => 'metodo']);
$ip = ip_visitante();
if (!cupo('gas_' . md5($ip), 60, 600) || !cupo('gas_global', 6000, 3600)) salir(429, ['error' => 'cupo']);

$q = json_decode((string) file_get_contents('php://input', false, null, 0, 2000), true);
if (!is_array($q)) salir(400, ['error' => 'peticion']);
$lat = (float) ($q['lat'] ?? 0); $lng = (float) ($q['lng'] ?? 0);
$km = max(1, min(MAX_KM, (int) ($q['km'] ?? 10)));
$c = (string) ($q['c'] ?? 'g95');
if (!isset(COMB[$c])) $c = 'g95';
if ($lat < 27 || $lat > 44.5 || $lng < -18.5 || $lng > 4.6) salir(400, ['error' => 'fuera']);

$d = datos();
if (!$d) salir(503, ['error' => 'fuente']);

$R = 6371.0088; $la = deg2rad($lat); $cos = cos($la);
$dLatMax = $km / 111.2; $dLngMax = $km / (111.2 * max(0.2, $cos));
$cerca = [];
foreach ($d['est'] as $e) {
    if (!isset($e['p'][$c])) continue;
    if (abs($e['lat'] - $lat) > $dLatMax || abs($e['lng'] - $lng) > $dLngMax) continue;
    $dl = deg2rad($e['lat'] - $lat); $dn = deg2rad($e['lng'] - $lng);
    $h = sin($dl / 2) ** 2 + $cos * cos(deg2rad($e['lat'])) * sin($dn / 2) ** 2;
    $dist = 2 * $R * asin(min(1, sqrt($h)));
    if ($dist > $km) continue;
    $e['km'] = round($dist, 2);
    $e['precio'] = $e['p'][$c];
    $cerca[] = $e;
}
$n = count($cerca);
$publicas = array_values(array_filter($cerca, fn($e) => $e['v'] === 'P'));
$precios = array_column($publicas ?: $cerca, 'precio');
sort($precios);
$media = $precios ? array_sum($precios) / count($precios) : null;
usort($cerca, fn($a, $b) => [$a['precio'], $a['km']] <=> [$b['precio'], $b['km']]);
salir(200, [
    'fecha' => $d['fecha'], 'c' => $c, 'km' => $km, 'n' => $n,
    'media' => $media !== null ? round($media, 3) : null,
    'min' => $precios ? $precios[0] : null, 'max' => $precios ? end($precios) : null,
    'est' => array_slice($cerca, 0, MAX_RESULTADOS),
]);

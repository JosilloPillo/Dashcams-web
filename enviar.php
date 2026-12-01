<?php
/*
 * Recibe los formularios de la web (Contacto, Llavero e Instagram)
 * y los envía por correo a dashcams.esp@gmail.com.
 * Funciona en el alojamiento de Hostinger (PHP con mail()).
 * En GitHub Pages no se ejecuta: allí la web prepara el correo en la app del visitante.
 */

$DESTINO   = 'dashcams.esp@gmail.com';
$REMITENTE = 'tuclip@dashcams.es'; // debe ser un buzón que exista en el dominio
$TIPOS     = ['Contacto', 'Llavero', 'Mejores Amigos de Instagram'];

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/* IP real del visitante: la web va detrás de la CDN de Hostinger, que la pasa en X-Real-IP
   (REMOTE_ADDR es la de la CDN y la comparten muchos visitantes). */
function ip_visitante(): string {
    $r = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if ($r !== '' && filter_var($r, FILTER_VALIDATE_IP)) return $r;
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'desconocida');
}
/* Cupo con ventana de tiempo, guardado en un archivo temporal con bloqueo.
   Devuelve false si añadir $peso supera $max en los últimos $segundos (y entonces no lo apunta). */
function cupo(string $nombre, int $max, int $segundos, int $peso = 1): bool {
    $f = sys_get_temp_dir() . '/dashcams_cupo_' . preg_replace('/[^a-z0-9_]/', '', strtolower($nombre));
    $h = @fopen($f, 'c+');
    if (!$h) return true;
    flock($h, LOCK_EX);
    $ahora = time();
    $vivos = [];
    $suma = 0;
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

function responder($ok, $codigo = 200) {
    http_response_code($codigo);
    echo json_encode(['ok' => $ok]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') responder(false, 405);

// Campo trampa: los humanos no lo ven; si viene relleno es un robot.
if (!empty($_POST['web'])) responder(true);

$tipo = isset($_POST['_tipo']) ? trim($_POST['_tipo']) : '';
if (!in_array($tipo, $TIPOS, true)) responder(false, 400);

// Límites: 5 envíos cada 10 minutos por visitante y 40 por hora en total (frena a los robots que cambian de IP).
if (!cupo('form_ip_' . md5(ip_visitante()), 5, 600) || !cupo('form_total', 40, 3600)) responder(false, 429);
if (count($_POST) > 30) responder(false, 400);

// Recoger campos (PHP cambia los espacios de los nombres por «_»).
$lineas = [];
$nombre = '';
$correo = '';
foreach ($_POST as $clave => $valor) {
    if ($clave === 'web' || $clave === '_tipo' || is_array($valor)) continue;
    $etiqueta = str_replace('_', ' ', $clave);
    $valor    = trim(str_replace("\r", '', (string) $valor));
    if (mb_strlen($valor) > 5000) $valor = mb_substr($valor, 0, 5000);
    if (mb_strlen($etiqueta) > 60) continue;
    if ($valor === '') continue;
    if ($nombre === '' && stripos($etiqueta, 'Nombre') === 0) $nombre = $valor;
    if ($etiqueta === 'Correo') $correo = $valor;
    $lineas[] = $etiqueta . ': ' . $valor;
}
if (!$lineas || $nombre === '') responder(false, 400);

$limpio  = function ($t) { return trim(preg_replace('/[\r\n]+/', ' ', $t)); };
$asunto  = '=?UTF-8?B?' . base64_encode('[' . $tipo . '] ' . $limpio($nombre)) . '?=';
$cuerpo  = implode("\n", $lineas) . "\n\n--\nEnviado desde el formulario de dashcams.es";

$cabeceras  = 'From: =?UTF-8?B?' . base64_encode('Web Dashcams España') . "?= <{$REMITENTE}>\r\n";
if ($correo !== '' && filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    $cabeceras .= 'Reply-To: ' . $limpio($correo) . "\r\n";
}
$cabeceras .= "MIME-Version: 1.0\r\n";
$cabeceras .= "Content-Type: text/plain; charset=UTF-8\r\n";
$cabeceras .= "Content-Transfer-Encoding: 8bit\r\n";

responder(@mail($DESTINO, $asunto, $cuerpo, $cabeceras, '-f' . $REMITENTE) ? true : false, 200);

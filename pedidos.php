<?php
/*
 * PANEL DE PEDIDOS (dashcams.es/pedidos) — privado, con contraseña.
 * Ver pedidos, imprimir la dirección, marcar como enviado (avisa al cliente con el seguimiento),
 * cambiar existencias y descargar los pedidos en CSV.
 */
require __DIR__ . '/tienda-lib.php';

header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$cfg = tienda_cfg();
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('dce_panel');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (!empty($_SESSION['dentro']) && time() - (int) ($_SESSION['visto'] ?? 0) > 43200) { $_SESSION = []; session_regenerate_id(true); }
$_SESSION['visto'] = time();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
$URL = '/pedidos';

function pagina(string $titulo, string $cuerpo, bool $imprimir = false): void {
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
       . '<title>' . h($titulo) . ' · Pedidos Dashcams España</title><style>'
       . ':root{color-scheme:light dark;--f:#f3f2f7;--s:#fff;--t:#1f2147;--m:#5d5f7e;--l:#dcdbe7;--a:#fbb80c;--ok:#1d7a46;--mal:#b3261e}'
       . '@media(prefers-color-scheme:dark){:root{--f:#12132a;--s:#1c1e3d;--t:#ececf6;--m:#a9abc7;--l:#34365c}}'
       . '*{box-sizing:border-box}body{margin:0;background:var(--f);color:var(--t);font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}'
       . 'header{background:#1f2147;color:#fff;padding:.8rem 1rem;display:flex;gap:1rem;align-items:center;justify-content:space-between;flex-wrap:wrap}header a{color:#fff}header strong{font-size:1.1rem}'
       . 'nav.pes{display:flex;gap:.4rem;flex-wrap:wrap}nav.pes a{padding:.45rem .8rem;border-radius:999px;background:rgba(255,255,255,.12);text-decoration:none;font-weight:600;font-size:.92rem}nav.pes a[aria-current]{background:var(--a);color:#1f2147}'
       . 'main{max-width:60rem;margin:0 auto;padding:1rem}h1{font-size:1.5rem;margin:.5rem 0 1rem}h2{font-size:1.15rem;margin:1.25rem 0 .5rem}'
       . '.c{background:var(--s);border:1px solid var(--l);border-radius:12px;padding:1rem;margin-bottom:.75rem}'
       . '.ped{display:grid;grid-template-columns:auto 1fr auto;gap:.25rem 1rem;align-items:center;text-decoration:none;color:inherit}.ped:hover{border-color:var(--a)}'
       . '.n{font-weight:800}.muted{color:var(--m);font-size:.9rem}.tot{font-weight:800;white-space:nowrap;text-align:right}'
       . '.e{display:inline-block;padding:.1rem .55rem;border-radius:999px;font-size:.8rem;font-weight:700}.e.pendiente{background:#fde7a6;color:#5b4300}.e.enviado{background:#cdebd8;color:#0f4f2b}.e.cancelado{background:#eee;color:#555}'
       . 'label{display:block;font-weight:600;margin:.6rem 0 .25rem}input,textarea,select{width:100%;font:inherit;font-size:16px;padding:.6rem .7rem;border:1px solid var(--l);border-radius:10px;background:var(--f);color:var(--t)}'
       . 'button,.btn{display:inline-block;font:inherit;font-weight:700;padding:.7rem 1.1rem;border:0;border-radius:10px;background:var(--a);color:#1f2147;cursor:pointer;text-decoration:none;margin-top:.75rem}'
       . '.btn2{background:transparent;border:1px solid var(--l);color:var(--t)}.fila{display:flex;gap:.5rem;flex-wrap:wrap;align-items:center}'
       . 'table{width:100%;border-collapse:collapse}td,th{padding:.45rem .3rem;border-bottom:1px solid var(--l);text-align:left}td.r,th.r{text-align:right}'
       . '.aviso{padding:.7rem 1rem;border-radius:10px;margin-bottom:1rem;background:#cdebd8;color:#0f4f2b}.aviso.mal{background:#f6d4d1;color:#6b1610}'
       . 'pre{white-space:pre-wrap;font:inherit;margin:0}.dir{font-size:1.1rem}'
       . '@media(max-width:40rem){.ped{grid-template-columns:1fr auto}.ped .art{grid-column:1/-1}}'
       . ($imprimir ? '@media print{header,.noimp{display:none}body{background:#fff;color:#000}main{padding:0}.c{border:0}}' : '')
       . '</style></head><body>' . $cuerpo . '</body></html>';
    exit;
}
function cabecera(string $activa): string {
    $p = ['pendientes' => 'Por enviar', 'enviados' => 'Enviados', 'todos' => 'Todos', 'existencias' => 'Existencias', 'apps' => 'Apps'];
    $n = '';
    foreach ($p as $k => $t) $n .= '<a href="/pedidos?' . ($k === 'existencias' ? 'existencias=1' : ($k === 'apps' ? 'apps=1' : 'ver_lista=' . $k)) . '"' . ($k === $activa ? ' aria-current="page"' : '') . '>' . h($t) . '</a>';
    return '<header><strong>📦 Pedidos</strong><nav class="pes">' . $n . '</nav><form method="post" action="/pedidos" style="margin:0"><input type="hidden" name="csrf" value="' . h($GLOBALS['CSRF']) . '"><input type="hidden" name="accion" value="salir"><button class="btn2" style="margin:0;color:#fff;border-color:rgba(255,255,255,.4)">Salir</button></form></header>';
}
function volver(string $q = '', string $aviso = ''): void {
    if ($aviso !== '') $_SESSION['aviso'] = $aviso;
    header('Location: /pedidos' . ($q !== '' ? '?' . $q : ''), true, 303);
    exit;
}

/* ---------- Primera vez: crear la contraseña (solo enseña el texto cifrado para copiarlo en la configuración) ---------- */
if ($cfg['panel_hash'] === '') {
    $res = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['nueva'])) {
        $c = (string) $_POST['nueva'];
        if (mb_strlen($c) < 12) $res = '<p class="aviso mal">Usa al menos 12 caracteres (mejor una frase de varias palabras).</p>';
        else $res = '<p class="aviso">Copia esta línea en <strong>tienda-config.php</strong> (en lugar de <code>\'panel_hash\' => \'\'</code>) y guarda el archivo:</p><pre class="c">\'panel_hash\' => \'' . h(password_hash($c, PASSWORD_DEFAULT)) . '\',</pre>';
    }
    pagina('Crear contraseña', '<main><h1>Crear la contraseña del panel</h1>' . $res
        . '<div class="c"><p>El panel aún no tiene contraseña. Escribe la que quieras usar: aquí no se guarda nada, solo te da el texto cifrado para pegarlo en la configuración del servidor.</p>'
        . '<form method="post" action="/pedidos"><label for="nueva">Contraseña nueva</label><input id="nueva" name="nueva" type="password" autocomplete="new-password" minlength="12" required><button>Generar</button></form></div></main>');
}

/* ---------- Entrar ---------- */
if (empty($_SESSION['dentro'])) {
    $error = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['clave'])) {
        $ip = md5(ip_visitante());
        if (!cupo('panel_intento_' . $ip, 5, 900) || !cupo('panel_intento_total', 30, 3600)) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
        } elseif (password_verify((string) $_POST['clave'], $cfg['panel_hash'])) {
            session_regenerate_id(true);
            $_SESSION['dentro'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            volver();
        } else {
            usleep(400000);
            $error = 'Contraseña incorrecta.';
        }
    }
    pagina('Entrar', '<main style="max-width:24rem"><h1>📦 Pedidos</h1>' . ($error ? '<p class="aviso mal">' . h($error) . '</p>' : '')
        . '<form class="c" method="post" action="/pedidos"><label for="clave">Contraseña</label><input id="clave" name="clave" type="password" autocomplete="current-password" required autofocus><button>Entrar</button></form></main>');
}

/* ---------- Acciones (todas con CSRF) ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals($CSRF, (string) ($_POST['csrf'] ?? ''))) volver('', 'La sesión ha cambiado. Vuelve a intentarlo.');
    $acc = (string) ($_POST['accion'] ?? '');
    if ($acc === 'salir') { $_SESSION = []; session_destroy(); header('Location: /pedidos', true, 303); exit; }
    if ($acc === 'existencias') {
        $n = [];
        foreach (tienda_catalogo() as $sku => $a) if (isset($_POST['e'][$sku])) $n[$sku] = max(0, min(9999, (int) $_POST['e'][$sku]));
        tienda_existencias_cambiar($n, true);
        volver('existencias=1', 'Existencias guardadas.');
    }
    $num = (string) ($_POST['num'] ?? '');
    $p = tienda_pedido($num);
    if (!$p) volver('', 'Ese pedido no existe.');
    if ($acc === 'enviado') {
        $seg = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['seguimiento'] ?? '')));
        $p['estado'] = 'enviado';
        $p['seguimiento'] = substr($seg, 0, 40);
        $p['fecha_envio'] = date('c');
        tienda_pedido_guardar($p);
        $avisar = !empty($_POST['avisar']);
        if ($avisar) {
            $nombre = trim(explode(' ', $p['cliente']['nombre'])[0] ?? '');
            $loc = 'https://www.correos.es/es/es/herramientas/localizador/envios';
            $txt = '¡Hola' . ($nombre ? " $nombre" : '') . "! Tu pedido {$p['num']} ya está en camino.\n\n"
                . ($p['seguimiento'] ? "Número de seguimiento de Correos: {$p['seguimiento']}\nPuedes seguirlo en $loc\n\n" : "Va por carta ordinaria, sin número de seguimiento. Suele tardar unos días laborables.\n\n")
                . "Gracias por apoyar el canal.\nJose, de Dashcams España\n";
            $html = '<p style="margin:0 0 14px;">¡Hola' . ($nombre ? ' ' . h($nombre) : '') . '! Tu pedido <strong>' . h($p['num']) . '</strong> ya está en camino. 🚚</p>'
                . ($p['seguimiento'] ? '<p style="margin:0 0 6px;">Número de seguimiento de Correos:</p><p style="margin:0 0 16px;font-size:22px;font-weight:bold;letter-spacing:1px;">' . h($p['seguimiento']) . '</p>'
                    . '<p style="margin:0 0 16px;"><a href="' . h($loc) . '" style="display:inline-block;padding:12px 22px;background:#fbb80c;color:#1f2147;font-weight:bold;text-decoration:none;border-radius:10px;">Seguir mi envío en Correos</a></p>'
                  : '<p style="margin:0 0 16px;">Va por carta ordinaria, sin número de seguimiento. Suele tardar unos días laborables.</p>')
                . tienda_resumen_html($p) . '<p style="margin:18px 0 0;">Gracias por apoyar el canal.<br>Jose, de Dashcams España</p>';
            $ok = tienda_correo($p['cliente']['correo'], "Tu pedido {$p['num']} ya está en camino", 'Pedido enviado', $html, $txt, $cfg['aviso']);
            volver('ver=' . $p['num'], $ok ? 'Marcado como enviado y avisado el cliente.' : 'Marcado como enviado, pero el correo al cliente no ha salido.');
        }
        volver('ver=' . $p['num'], 'Marcado como enviado.');
    }
    if ($acc === 'pendiente') { $p['estado'] = 'pendiente'; $p['fecha_envio'] = ''; tienda_pedido_guardar($p); volver('ver=' . $p['num'], 'Vuelve a estar por enviar.'); }
    if ($acc === 'cancelar') {
        if ($p['estado'] !== 'cancelado' && !empty($_POST['reponer'])) { $c = []; foreach ($p['lineas'] as $l) $c[$l['sku']] = $l['cant']; tienda_existencias_cambiar($c); }
        $p['estado'] = 'cancelado'; tienda_pedido_guardar($p);
        volver('ver=' . $p['num'], 'Pedido cancelado. Recuerda devolver el dinero desde Stripe si no lo has hecho.');
    }
    if ($acc === 'nota') { $p['notas'] = mb_substr((string) ($_POST['notas'] ?? ''), 0, 2000); tienda_pedido_guardar($p); volver('ver=' . $p['num'], 'Nota guardada.'); }
    volver();
}

$aviso = '';
if (!empty($_SESSION['aviso'])) { $aviso = '<p class="aviso" role="status">' . h($_SESSION['aviso']) . '</p>'; unset($_SESSION['aviso']); }

/* ---------- CSV ---------- */
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="pedidos-dashcams-' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    $seguro = function ($v) { $v = (string) $v; return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; };   // que Excel no ejecute fórmulas
    fputcsv($o, ['Pedido', 'Fecha', 'Estado', 'Cliente', 'Correo', 'Teléfono', 'Dirección', 'Artículos', 'Subtotal', 'Descuento', 'Código', 'Envío', 'Total', 'Seguimiento', 'Fecha de envío', 'Pago Stripe'], ';');
    foreach (tienda_pedidos() as $p) {
        $art = implode(' | ', array_map(function ($l) { return $l['cant'] . ' x ' . $l['nombre']; }, $p['lineas']));
        $i = $p['importes'];
        fputcsv($o, array_map($seguro, [$p['num'], substr($p['fecha'], 0, 16), $p['estado'], $p['cliente']['nombre'], $p['cliente']['correo'], $p['cliente']['telefono'],
            str_replace("\n", ', ', tienda_direccion($p['envio'])), $art, number_format($i['subtotal'] / 100, 2, ',', ''), number_format($i['descuento'] / 100, 2, ',', ''), $p['codigo'],
            number_format($i['envio'] / 100, 2, ',', ''), number_format($i['total'] / 100, 2, ',', ''), $p['seguimiento'], substr($p['fecha_envio'], 0, 16), $p['stripe']['pago']]), ';');
    }
    exit;
}

/* ---------- Etiqueta para imprimir ---------- */
if (isset($_GET['etiqueta']) && ($p = tienda_pedido((string) $_GET['etiqueta']))) {
    pagina('Etiqueta ' . $p['num'], '<main><p class="noimp fila"><a class="btn btn2" href="/pedidos?ver=' . h($p['num']) . '">← Volver</a></p>'
        . '<div class="c" style="max-width:32rem;border:2px solid #000;color:#000;background:#fff">'
        . '<p class="muted" style="color:#333;margin:0 0 .3rem">Remite</p><pre style="font-size:.95rem">' . h($cfg['remite']) . '</pre>'
        . '<hr style="border:0;border-top:1px dashed #000;margin:1rem 0">'
        . '<p class="muted" style="color:#333;margin:0 0 .3rem">Destinatario · ' . h($p['num']) . '</p><pre style="font-size:1.45rem;font-weight:700;line-height:1.35">' . h(tienda_direccion($p['envio'])) . '</pre>'
        . ($p['cliente']['telefono'] ? '<p style="margin:.5rem 0 0;font-size:1.1rem">Tel. ' . h($p['cliente']['telefono']) . '</p>' : '')
        . '</div><div class="c" style="max-width:32rem"><strong>Contenido:</strong><ul style="margin:.4rem 0 0">'
        . implode('', array_map(function ($l) { return '<li>' . h($l['cant'] . ' × ' . $l['nombre']) . '</li>'; }, $p['lineas'])) . '</ul></div>'
        . '<p class="noimp muted">Usa «Imprimir» de tu navegador (Ctrl+P o compartir › Imprimir en el móvil).</p></main>', true);
}

/* ---------- Ficha de un pedido ---------- */
if (isset($_GET['ver']) && ($p = tienda_pedido((string) $_GET['ver']))) {
    $i = $p['importes'];
    $filas = '';
    foreach ($p['lineas'] as $l) $filas .= '<tr><td>' . h($l['cant']) . ' ×</td><td>' . h($l['nombre']) . '</td><td class="r">' . eur($l['cant'] * $l['precio']) . '</td></tr>';
    $filas .= '<tr><td></td><td>Envío</td><td class="r">' . ($i['envio'] ? eur($i['envio']) : 'Gratis') . '</td></tr>';
    if ($i['descuento']) $filas .= '<tr><td></td><td>Descuento ' . h($p['codigo']) . '</td><td class="r">−' . eur($i['descuento']) . '</td></tr>';
    $filas .= '<tr><th></th><th>Total cobrado</th><th class="r">' . eur($i['total']) . '</th></tr>';
    $f = '<input type="hidden" name="csrf" value="' . h($CSRF) . '"><input type="hidden" name="num" value="' . h($p['num']) . '">';
    $acciones = $p['estado'] === 'pendiente'
        ? '<form class="c" method="post" action="/pedidos">' . $f . '<input type="hidden" name="accion" value="enviado"><h2 style="margin-top:0">Marcar como enviado</h2>'
          . '<label for="seg">Número de seguimiento de Correos ' . ($p['con_seguimiento'] ? '' : '<span class="muted">(este pedido va por carta, normalmente sin seguimiento)</span>') . '</label>'
          . '<input id="seg" name="seguimiento" autocomplete="off" placeholder="Ej.: PQ4B2A0712345670128001X">'
          . '<label style="font-weight:400;display:flex;gap:.5rem;align-items:center"><input type="checkbox" name="avisar" value="1" checked style="width:auto"> Mandar un correo al cliente avisando</label>'
          . '<button>✅ Marcar como enviado</button></form>'
        : '<form class="c" method="post" action="/pedidos">' . $f . '<input type="hidden" name="accion" value="pendiente"><p style="margin:0">' . ($p['estado'] === 'enviado' ? 'Enviado el ' . h(date('d/m/Y H:i', strtotime($p['fecha_envio']))) . ($p['seguimiento'] ? ' · seguimiento <strong>' . h($p['seguimiento']) . '</strong>' : '') : 'Pedido cancelado.') . '</p><button class="btn2">Volver a «por enviar»</button></form>';
    pagina('Pedido ' . $p['num'], cabecera('') . '<main>' . $aviso
        . '<p class="fila"><a class="btn btn2" href="/pedidos">← Pedidos</a> <a class="btn" href="/pedidos?etiqueta=' . h($p['num']) . '">🖨️ Imprimir dirección</a></p>'
        . '<h1>' . h($p['num']) . ' <span class="e ' . h($p['estado']) . '">' . h($p['estado']) . '</span></h1>'
        . '<div class="c"><p class="muted" style="margin:0 0 .3rem">Enviar a</p><pre class="dir">' . h(tienda_direccion($p['envio'])) . '</pre>'
        . '<p style="margin:.6rem 0 0">' . h($p['cliente']['telefono']) . ($p['cliente']['telefono'] ? ' · ' : '') . '<a href="mailto:' . h($p['cliente']['correo']) . '">' . h($p['cliente']['correo']) . '</a></p>'
        . '<p class="muted" style="margin:.4rem 0 0">' . h(date('d/m/Y H:i', strtotime($p['fecha']))) . ' · ' . ($p['con_seguimiento'] ? 'Envío con seguimiento' : 'Carta ordinaria') . '</p></div>'
        . '<div class="c"><table>' . $filas . '</table></div>' . $acciones
        . '<form class="c" method="post" action="/pedidos">' . $f . '<input type="hidden" name="accion" value="nota"><label for="notas" style="margin-top:0">Notas internas</label><textarea id="notas" name="notas" rows="2">' . h($p['notas']) . '</textarea><button class="btn2">Guardar nota</button></form>'
        . ($p['estado'] !== 'cancelado' ? '<details class="c"><summary>Cancelar este pedido</summary><form method="post" action="/pedidos">' . $f . '<input type="hidden" name="accion" value="cancelar">'
          . '<p>El dinero no se devuelve solo: hazlo desde el panel de Stripe (Pagos › este pago › Reembolsar).</p><label style="font-weight:400;display:flex;gap:.5rem;align-items:center"><input type="checkbox" name="reponer" value="1" checked style="width:auto"> Devolver los artículos a las existencias</label><button class="btn2">Cancelar pedido</button></form></details>' : '')
        . '</main>');
}

/* ---------- Existencias ---------- */
if (isset($_GET['existencias'])) {
    $e = tienda_existencias();
    $filas = '';
    foreach (tienda_catalogo() as $sku => $a) $filas .= '<tr><td><label for="e-' . h($sku) . '" style="margin:0;font-weight:400">' . h(tienda_nombre($a)) . '</label></td><td class="r" style="width:7rem"><input id="e-' . h($sku) . '" name="e[' . h($sku) . ']" type="number" min="0" max="9999" inputmode="numeric" value="' . (int) $e[$sku] . '"' . ($e[$sku] === 0 ? ' style="border-color:var(--mal)"' : '') . '></td></tr>';
    pagina('Existencias', cabecera('existencias') . '<main>' . $aviso . '<h1>Existencias</h1><form class="c" method="post" action="/pedidos"><input type="hidden" name="csrf" value="' . h($CSRF) . '"><input type="hidden" name="accion" value="existencias">'
        . '<p class="muted" style="margin-top:0">Se descuentan solas con cada pedido. Cuando llegue mercancía, súmala aquí. Con 0, la talla sale agotada en la tienda.</p><table>' . $filas . '</table><button>Guardar</button></form></main>');
}

/* ---------- Uso de las apps (lo cuenta contador.php, sin cookies) ---------- */
if (isset($_GET['apps'])) {
    date_default_timezone_set('Europe/Madrid');
    $dias = (int) ($_GET['dias'] ?? 30);
    if (!in_array($dias, [7, 30, 90], true)) $dias = 30;
    $apps = ['buscador-pk' => ['Buscador de PK', ['buscar' => 'búsquedas de PK', 'donde_estoy' => '«¿en qué PK estoy?»', 'ayuda' => '«Pedir ayuda»']],
             'gasolineras-baratas' => ['Gasolineras baratas', ['buscar' => 'búsquedas', 'ruta' => 'rutas planificadas', 'gpx' => 'GPX descargados', 'descarga' => 'clics a Google Play']],
             'parte-amistoso' => ['Parte amistoso', ['empezar' => 'partes empezados', 'pdf' => 'PDF creados']],
             'app' => ['Página de la app dashcam', ['descarga' => 'clics a Google Play', 'descarga_ios' => 'clics a la App Store']]];
    $serie = [];
    for ($i = $dias - 1; $i >= 0; $i--) {
        $dia = date('Y-m-d', strtotime("-$i days"));
        $serie[$dia] = tienda_json_leer(tienda_datos('uso') . "/dia-$dia.json")['apps'] ?? [];
    }
    $hoy = date('Y-m-d');
    $num = function ($n) { return number_format((int) $n, 0, ',', '.'); };
    $per = '';
    foreach ([7, 30, 90] as $d) $per .= '<a class="btn' . ($d === $dias ? '' : ' btn2') . '" style="margin:0" href="/pedidos?apps=1&dias=' . $d . '">' . $d . ' días</a>';
    $tarjetas = '';
    foreach ($apps as $clave => [$nombre, $acciones]) {
        $pers = array_map(function ($d) use ($clave) { return (int) ($d[$clave]['personas'] ?? 0); }, $serie);
        $total = array_sum($pers); $max = max(1, max($pers));
        $abrir = 0; $acc = array_fill_keys(array_keys($acciones), 0);
        foreach ($serie as $d) {
            $abrir += (int) ($d[$clave]['acciones']['abrir'] ?? 0);
            foreach ($acciones as $k => $t) $acc[$k] += (int) ($d[$clave]['acciones'][$k] ?? 0);
        }
        $barras = '';
        foreach ($pers as $dia => $n) $barras .= '<span title="' . h(date('d/m', strtotime($dia)) . ': ' . $n . ($n === 1 ? ' persona' : ' personas')) . '" style="flex:1;min-width:2px;background:' . ($dia === $hoy ? 'var(--a)' : '#6b6fd6') . ';border-radius:2px 2px 0 0;height:' . max(2, round($n / $max * 100)) . '%"></span>';
        $lista = '';
        foreach ($acciones as $k => $t) $lista .= '<li><strong>' . $num($acc[$k]) . '</strong> ' . h($t) . '</li>';
        $tarjetas .= '<div class="c"><div class="fila" style="justify-content:space-between"><h2 style="margin:0">' . h($nombre) . '</h2><span class="muted">hoy: <strong style="color:var(--t)">' . $num($pers[$hoy] ?? 0) . '</strong></span></div>'
            . '<p style="margin:.4rem 0 .2rem;font-size:1.6rem;font-weight:800">' . $num($total) . ' <span class="muted" style="font-size:1rem;font-weight:400">personas en ' . $dias . ' días · ' . $num($abrir) . ' aperturas</span></p>'
            . '<div aria-hidden="true" style="display:flex;align-items:flex-end;gap:2px;height:64px;margin:.5rem 0;border-bottom:1px solid var(--l)">' . $barras . '</div>'
            . '<p class="muted" style="display:flex;justify-content:space-between;margin:0 0 .5rem;font-size:.8rem"><span>' . h(date('d/m', strtotime(array_key_first($serie)))) . '</span><span>hoy</span></p>'
            . '<ul style="margin:0;padding-left:1.1rem">' . $lista . '</ul></div>';
    }
    pagina('Uso de las apps', cabecera('apps') . '<main><h1>Uso de las apps</h1><p class="fila">' . $per . '</p>' . $tarjetas
        . '<p class="muted">«Personas» son visitantes distintos cada día: si alguien vuelve otro día, cuenta otra vez. Se cuentan sin cookies, así que salen todos, '
        . 'también los que rechazan el aviso de Google Analytics. No se cuentan los robots. Los días van de medianoche a medianoche, hora de Madrid.</p></main>');
}

/* ---------- Lista ---------- */
$vista = (string) ($_GET['ver_lista'] ?? 'pendientes');
if (!in_array($vista, ['pendientes', 'enviados', 'todos'], true)) $vista = 'pendientes';
$todos = tienda_pedidos();
$lista = array_filter($todos, function ($p) use ($vista) { return $vista === 'todos' || ($vista === 'pendientes' ? $p['estado'] === 'pendiente' : $p['estado'] === 'enviado'); });
$pend = count(array_filter($todos, function ($p) { return $p['estado'] === 'pendiente'; }));
$mes = date('Y-m'); $ventas = 0;
foreach ($todos as $p) if ($p['estado'] !== 'cancelado' && substr($p['fecha'], 0, 7) === $mes) $ventas += $p['importes']['total'];
$h = '';
foreach ($lista as $p) {
    $art = implode(', ', array_map(function ($l) { return $l['cant'] . '× ' . $l['producto'] . ($l['talla'] ? ' ' . $l['talla'] : ''); }, $p['lineas']));
    $h .= '<a class="c ped" href="/pedidos?ver=' . h($p['num']) . '"><span class="n">' . h($p['num']) . '</span><span>' . h($p['envio']['nombre'] ?: $p['cliente']['nombre']) . ' <span class="e ' . h($p['estado']) . '">' . h($p['estado']) . '</span><br><span class="muted">' . h(date('d/m H:i', strtotime($p['fecha']))) . ' · ' . h($p['envio']['ciudad']) . '</span></span>'
        . '<span class="tot">' . eur($p['importes']['total']) . '</span><span class="art muted" style="grid-column:2/-1">' . h($art) . '</span></a>';
}
if ($h === '') $h = '<p class="c muted">' . ($vista === 'pendientes' ? '🎉 No hay pedidos por enviar.' : 'Todavía no hay pedidos aquí.') . '</p>';
pagina('Pedidos', cabecera($vista) . '<main>' . $aviso
    . '<p class="fila muted"><span><strong style="color:var(--t)">' . $pend . '</strong> por enviar</span> · <span>Este mes: <strong style="color:var(--t)">' . eur($ventas) . '</strong></span> · <a href="/pedidos?csv=1">Descargar CSV</a></p>' . $h . '</main>');

<?php
declare(strict_types=1);

/*
 * CHASKI · /admin/ panel: first-run install, connection (webhook values, token, Page subscription, status),
 * rules (create, edit, on/off, delete), test a comment without sending, delivery log. Languages: en, ru, es.
 * Security: password hash only; HTTPS-only session cookie, 12 h; CSRF on every form; 5 failed attempts per IP / 15 min;
 * first-run install only accepts an App ID + App Secret that Meta confirms. Previous rule files kept in datos/historial/.
 */

function adm_e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adm_lang(): string
{
    static $l = null;
    if ($l === null) {
        $q = (string) ($_GET['lang'] ?? '');
        if (in_array($q, ['en', 'ru', 'es'], true)) {
            setcookie('chaski_lang', $q, ['expires' => time() + 31536000, 'path' => '/admin/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
            $_COOKIE['chaski_lang'] = $q;
        }
        $c = (string) ($_COOKIE['chaski_lang'] ?? '');
        $l = in_array($c, ['en', 'ru', 'es'], true) ? $c : 'en';
    }
    return $l;
}

function t(string $en): string
{
    static $d = null;
    $d ??= require __DIR__ . '/i18n.php';
    return $d[adm_lang()][$en] ?? $en;
}

function adm_sesion(): void
{
    $dir = CHASKI_DATOS . '/sesiones';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    session_save_path($dir);
    session_name('chaski');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/admin/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    ini_set('session.gc_maxlifetime', '43200');
    ini_set('session.use_strict_mode', '1');
    session_start();
    if (isset($_SESSION['dentro']) && time() - (int) ($_SESSION['desde'] ?? 0) > 43200) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

function adm_csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . adm_e((string) $_SESSION['csrf']) . '">';
}

function adm_ip(): string
{
    return (string) ($_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '?');
}

/** Failed attempts of this IP in the last 15 min. $sumar: true = add one, false = reset. */
function adm_intentos(?bool $sumar = null): int
{
    $f = CHASKI_DATOS . '/intentos.json';
    $d = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $ahora = time();
    foreach ($d as $ip => $ts) {
        $d[$ip] = array_values(array_filter((array) $ts, static fn ($x) => $ahora - (int) $x < 900));
        if ($d[$ip] === []) {
            unset($d[$ip]);
        }
    }
    $ip = adm_ip();
    if ($sumar === true) {
        $d[$ip][] = $ahora;
    } elseif ($sumar === false) {
        unset($d[$ip]);
    }
    file_put_contents($f, json_encode($d), LOCK_EX);
    @chmod($f, 0600);
    return count($d[$ip] ?? []);
}

function adm_pagina(string $titulo, string $cuerpo): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    $langs = '';
    foreach (['en' => 'EN', 'ru' => 'RU', 'es' => 'ES'] as $k => $v) {
        $langs .= $k === adm_lang() ? '<b>' . $v . '</b> ' : '<a href="?lang=' . $k . '">' . $v . '</a> ';
    }
    echo '<!doctype html><html lang="' . adm_lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . adm_e($titulo) . ' · CHASKI</title><style>'
        . 'body{font:15px/1.5 system-ui,-apple-system,sans-serif;margin:0;background:#fff;color:#111}'
        . 'main{max-width:900px;margin:0 auto;padding:24px 20px 60px}'
        . 'header{display:flex;justify-content:space-between;align-items:center;gap:12px;border-bottom:1px solid #ddd;padding-bottom:12px;margin-bottom:20px;flex-wrap:wrap}'
        . 'nav a{margin-right:14px}h1{font-size:20px;margin:0}h2{font-size:17px;margin:28px 0 10px}a{color:#0645ad}'
        . 'table{border-collapse:collapse;width:100%;font-size:14px}td,th{border-bottom:1px solid #eee;padding:7px 6px;text-align:left;vertical-align:top}'
        . 'label{display:block;font-weight:600;margin:16px 0 4px}small{color:#666;font-weight:400}'
        . 'input[type=text],input[type=password],input[type=url],textarea{width:100%;box-sizing:border-box;font:inherit;padding:8px;border:1px solid #bbb;border-radius:6px}'
        . 'textarea{min-height:90px}button,.boton{font:inherit;padding:8px 16px;border:1px solid #111;border-radius:6px;background:#111;color:#fff;cursor:pointer;text-decoration:none;display:inline-block}'
        . '.claro{background:#fff;color:#111}.peligro{background:#fff;color:#b00;border-color:#b00}'
        . '.aviso{padding:10px 14px;border-radius:6px;background:#f2f7ee;border:1px solid #9c6;margin-bottom:16px}.error{background:#fdf0f0;border-color:#d99}'
        . '.apagada{color:#999}.fila{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:20px}pre{white-space:pre-wrap;background:#f6f6f6;padding:10px;border-radius:6px}'
        . '.ok{color:#287a1e;font-weight:600}.no{color:#b00;font-weight:600}.idiomas{font-size:13px}'
        . '</style></head><body><main><div class="idiomas" style="text-align:right">' . $langs . '</div>' . $cuerpo . '</main></body></html>';
}

function adm_cabecera(): string
{
    return '<header><h1><a href="/admin/" style="color:inherit;text-decoration:none">CHASKI</a></h1>'
        . '<nav><a href="/admin/">' . t('Rules') . '</a><a href="/admin/conexion">' . t('Connection') . '</a></nav>'
        . '<form method="post" action="/admin/salir">' . adm_csrf() . '<button class="claro">' . t('Log out') . '</button></form></header>';
}

function adm_volver(string $aviso = '', bool $error = false, string $a = '/admin/'): never
{
    if ($aviso !== '') {
        $_SESSION['aviso'] = [$aviso, $error];
    }
    header('Location: ' . $a, true, 303);
    exit;
}

function adm_aviso(): string
{
    if (empty($_SESSION['aviso'])) {
        return '';
    }
    [$txt, $err] = $_SESSION['aviso'];
    unset($_SESSION['aviso']);
    return '<p class="aviso' . ($err ? ' error' : '') . '">' . adm_e((string) $txt) . '</p>';
}

function adm_reglas_crudas(): array
{
    $f = CHASKI_DATOS . '/reglas.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) && is_array($j['reglas'] ?? null) ? array_values($j['reglas']) : [];
}

function adm_guardar_reglas(array $reglas): void
{
    $f = CHASKI_DATOS . '/reglas.json';
    $hist = CHASKI_DATOS . '/historial';
    if (!is_dir($hist)) {
        mkdir($hist, 0700, true);
    }
    if (is_file($f)) {
        copy($f, $hist . '/reglas-' . gmdate('Ymd-His') . '.json');
        $viejas = glob($hist . '/reglas-*.json') ?: [];
        sort($viejas);
        foreach (array_slice($viejas, 0, max(0, count($viejas) - 20)) as $v) {
            unlink($v);
        }
    }
    $tmp = $f . '.tmp';
    file_put_contents($tmp, json_encode(['reglas' => array_values($reglas)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    chmod($tmp, 0600);
    rename($tmp, $f);
}

function adm_lineas(string $s): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R/u', $s) ?: []), static fn ($v) => $v !== ''));
}

function adm_fecha(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return t('never');
    }
    return (new DateTimeImmutable($iso))->format('Y-m-d H:i') . ' UTC';
}

function chaski_admin(string $ruta, string $metodo): void
{
    if (!is_dir(CHASKI_DATOS)) {
        mkdir(CHASKI_DATOS, 0700, true);
    }
    adm_sesion();
    adm_lang();
    header('Cache-Control: no-store');
    $s = chaski_secretos();

    if ($metodo === 'POST' && !(is_string($_POST['csrf'] ?? null) && hash_equals((string) $_SESSION['csrf'], $_POST['csrf']))) {
        http_response_code(403);
        adm_pagina('CHASKI', '<p>' . t('The page expired.') . ' <a href="/admin/">' . t('Open it again') . '</a>.</p>');
        return;
    }

    // ---------- First run: install ----------
    if ($s['admin_hash'] === '') {
        $error = '';
        if ($metodo === 'POST' && $ruta === '/admin/instalar') {
            $appId = trim((string) ($_POST['app_id'] ?? ''));
            $secret = trim((string) ($_POST['app_secret'] ?? ''));
            $c1 = (string) ($_POST['clave'] ?? '');
            if (adm_intentos() >= 5) {
                $error = t('Too many attempts. Wait 15 minutes.');
            } elseif (mb_strlen($c1) < 12 || $c1 !== (string) ($_POST['clave2'] ?? '')) {
                $error = t('The passwords do not match or are shorter than 12 characters.');
            } elseif (!ctype_digit($appId) || !preg_match('/^[a-f0-9]{16,64}$/D', $secret)) {
                adm_intentos(true);
                $error = t('Meta did not accept this App ID and App Secret:') . ' format';
            } else {
                chaski_guardar_secretos(['app_id' => $appId, 'app_secret' => $secret]);
                $r = chaski_api('GET', '/' . $appId, ['fields' => 'name'], null, $appId . '|' . $secret);
                if (!$r['ok']) {
                    chaski_guardar_secretos(['app_id' => '', 'app_secret' => '']);
                    adm_intentos(true);
                    $error = t('Meta did not accept this App ID and App Secret:') . ' ' . $r['error'];
                } else {
                    chaski_guardar_secretos(['admin_hash' => password_hash($c1, PASSWORD_DEFAULT),
                        'verify_token' => $s['verify_token'] !== '' ? $s['verify_token'] : bin2hex(random_bytes(24))]);
                    if (!is_file(CHASKI_DATOS . '/reglas.json')) {
                        adm_guardar_reglas([]);
                    }
                    chaski_db();
                    session_regenerate_id(true);
                    $_SESSION['dentro'] = true;
                    $_SESSION['desde'] = time();
                    adm_volver(t('Done.'), false, '/admin/conexion');
                }
            }
        }
        adm_pagina(t('Install CHASKI'), '<h1>' . t('Install CHASKI') . '</h1><p>' . t('Paste your Meta app data and choose a password for this panel. CHASKI checks the App Secret with Meta before saving.') . '</p>'
            . ($error !== '' ? '<p class="aviso error">' . adm_e($error) . '</p>' : '')
            . '<form method="post" action="/admin/instalar" style="max-width:480px">' . adm_csrf()
            . '<label for="app_id">' . t('App ID') . ' <small>' . t('developers.facebook.com → your app → App settings → Basic') . '</small></label><input type="text" id="app_id" name="app_id" inputmode="numeric" required>'
            . '<label for="app_secret">' . t('App Secret') . '</label><input type="password" id="app_secret" name="app_secret" autocomplete="off" required>'
            . '<label for="clave">' . t('Panel password (min. 12 characters)') . '</label><input type="password" id="clave" name="clave" autocomplete="new-password" minlength="12" required>'
            . '<label for="clave2">' . t('Repeat the password') . '</label><input type="password" id="clave2" name="clave2" autocomplete="new-password" minlength="12" required>'
            . '<div class="fila"><button>' . t('Install') . '</button></div></form>');
        return;
    }

    // ---------- Log in ----------
    if (empty($_SESSION['dentro'])) {
        $error = '';
        if ($metodo === 'POST' && $ruta === '/admin/entrar') {
            if (adm_intentos() >= 5) {
                $error = t('Too many attempts. Wait 15 minutes.');
            } elseif (password_verify((string) ($_POST['clave'] ?? ''), $s['admin_hash'])) {
                adm_intentos(false);
                session_regenerate_id(true);
                $_SESSION['dentro'] = true;
                $_SESSION['desde'] = time();
                adm_volver();
            } else {
                adm_intentos(true);
                $error = t('Wrong password.');
            }
        }
        adm_pagina(t('Log in'), '<h1>CHASKI</h1>' . ($error !== '' ? '<p class="aviso error">' . adm_e($error) . '</p>' : '')
            . '<form method="post" action="/admin/entrar" style="max-width:340px">' . adm_csrf()
            . '<label for="clave">' . t('Password') . '</label><input type="password" id="clave" name="clave" autocomplete="current-password" required autofocus>'
            . '<div class="fila"><button>' . t('Log in') . '</button></div></form>');
        return;
    }

    // ---------- Actions ----------
    if ($metodo === 'POST') {
        $reglas = adm_reglas_crudas();
        $i = isset($_POST['i']) && ctype_digit((string) $_POST['i']) ? (int) $_POST['i'] : -1;
        switch ($ruta) {
            case '/admin/salir':
                $_SESSION = [];
                session_destroy();
                header('Location: /admin/', true, 303);
                exit;
            case '/admin/token':
                [$ok, $msg] = chaski_conectar_token(trim((string) ($_POST['user_token'] ?? '')), (string) ($_POST['usuario'] ?? ''));
                if ($ok) {
                    $sub = chaski_api('POST', '/' . chaski_pagina() . '/subscribed_apps', ['subscribed_fields' => 'feed']);
                    $msg .= $sub['ok'] ? ' · ' . t('Page subscribed to the app') . ': ' . t('yes') : ' · ' . t('Page subscribed to the app') . ': ' . $sub['error'];
                }
                adm_volver($msg, !$ok, '/admin/conexion');
            case '/admin/suscribir':
                // Instagram comments/messages are chosen in the app dashboard; the Page only needs to be subscribed to the app.
                $sub = chaski_api('POST', '/' . chaski_pagina() . '/subscribed_apps', ['subscribed_fields' => 'feed']);
                adm_volver($sub['ok'] ? t('Done.') : $sub['error'], !$sub['ok'], '/admin/conexion');
            case '/admin/guardar':
                $palabras = array_values(array_filter(array_map('trim', preg_split('/[,\n]+/u', (string) ($_POST['palabras'] ?? '')) ?: []), static fn ($v) => chaski_norm($v) !== ''));
                $post = trim((string) ($_POST['post'] ?? ''));
                $enlace = trim((string) ($_POST['enlace'] ?? ''));
                $errores = [];
                if ($palabras === []) {
                    $errores[] = t('Add at least one keyword.');
                }
                if ($post === '' || (!in_array(mb_strtolower($post), ['all', 'todos', '*'], true) && chaski_codigo_post($post) === '' && !ctype_digit($post))) {
                    $errores[] = t('The post must be an Instagram post or reel link, or "all".');
                }
                if ($enlace !== '' && !preg_match('~^https?://\S+$~', $enlace)) {
                    $errores[] = t('The link must start with https://');
                }
                if (trim((string) ($_POST['mensaje'] ?? '')) === '' && $enlace === '') {
                    $errores[] = t('Write the private message.');
                }
                if ($errores !== []) {
                    adm_volver(implode(' ', $errores), true);
                }
                $txt = static fn (string $k, int $max) => mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST[$k] ?? ''))), 0, $max);
                $nueva = [
                    'nombre' => $txt('nombre', 80) ?: 'rule ' . (count($reglas) + 1),
                    'activa' => isset($_POST['activa']),
                    'post' => $post,
                    'palabras' => $palabras,
                    'exacta' => isset($_POST['exacta']),
                    'mensaje' => $txt('mensaje', 900),
                    'enlace' => $enlace,
                    'exige_seguir' => isset($_POST['exige_seguir']),
                    'respuesta_publica' => array_slice(array_map(static fn ($v) => mb_substr($v, 0, 300), adm_lineas((string) ($_POST['publicas'] ?? ''))), 0, 20),
                ];
                if ($txt('mensaje_seguir', 900) !== '') {
                    $nueva['mensaje_seguir'] = $txt('mensaje_seguir', 900);
                }
                if ($txt('mensaje_no_sigue', 900) !== '') {
                    $nueva['mensaje_no_sigue'] = $txt('mensaje_no_sigue', 900);
                }
                if ($i >= 0 && isset($reglas[$i])) {
                    $reglas[$i] = $nueva;
                } else {
                    $reglas[] = $nueva;
                }
                adm_guardar_reglas($reglas);
                adm_volver(t('Rule saved.') . ' «' . $nueva['nombre'] . '»');
            case '/admin/borrar':
                if (isset($reglas[$i])) {
                    array_splice($reglas, $i, 1);
                    adm_guardar_reglas($reglas);
                    adm_volver(t('Rule deleted (a copy stays in the history).'));
                }
                adm_volver();
            case '/admin/onoff':
                if (isset($reglas[$i])) {
                    $reglas[$i]['activa'] = !($reglas[$i]['activa'] ?? true);
                    adm_guardar_reglas($reglas);
                }
                adm_volver();
        }
        adm_volver();
    }

    // ---------- Connection ----------
    if ($ruta === '/admin/conexion') {
        $e = chaski_estado();
        $si = static fn (bool $v) => $v ? '<span class="ok">✓</span> ' : '<span class="no">✗</span> ';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'your-domain');
        $html = adm_cabecera() . adm_aviso();
        if (str_starts_with(realpath(CHASKI_APP) ?: '', (realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '/nonexistent')) ?: '/nonexistent') . '/')) {
            $html .= '<p class="aviso error">' . t('Warning: chaski-app is inside the public folder. On nginx it may be downloadable. Move it next to the public folder.') . '</p>';
        }
        $html .= '<h2>1. ' . t('Webhook') . '</h2><p>' . t('Paste these two values in Meta: your app → Use cases → Instagram → Customize → Webhooks → product «Instagram». Then subscribe the fields «comments» and «messages».') . '</p>'
            . '<label>' . t('Callback URL') . '</label><input type="text" readonly value="https://' . adm_e($host) . '/webhook/">'
            . '<label>' . t('Verify token') . '</label><input type="text" readonly value="' . adm_e($s['verify_token']) . '">'
            . '<p>' . $si(!empty($e['verificado'])) . (!empty($e['verificado']) ? t('Verified by Meta') . ' · ' . adm_fecha($e['verificado']) : t('Not verified yet')) . '<br>'
            . $si(!empty($e['ultimo_evento'])) . t('Last event received') . ': ' . adm_fecha($e['ultimo_evento'] ?? null) . '</p>';

        $html .= '<h2>2. ' . t('Instagram account') . '</h2>';
        if ($s['page_token'] !== '') {
            $html .= '<p>' . $si(true) . t('Connected') . ': <b>@' . adm_e($s['ig_username']) . '</b> (Page ' . adm_e($s['page_id']) . ')';
            $dbg = chaski_api('GET', '/debug_token', ['input_token' => $s['page_token']], null, $s['app_id'] . '|' . $s['app_secret']);
            if ($dbg['ok']) {
                $d = $dbg['data']['data'] ?? [];
                $exp = (int) ($d['expires_at'] ?? 0);
                $faltan = array_diff(['instagram_basic', 'instagram_manage_comments', 'instagram_manage_messages', 'pages_manage_metadata', 'pages_read_engagement', 'pages_show_list'], (array) ($d['scopes'] ?? []));
                $html .= '<br>' . $si(!empty($d['is_valid'])) . t('Token expires') . ': ' . ($exp === 0 ? t('never') : gmdate('Y-m-d', $exp))
                    . '<br>' . $si($faltan === []) . t('Missing permissions') . ': ' . adm_e(implode(', ', $faltan) ?: t('none'));
            } else {
                $html .= '<br>' . $si(false) . adm_e($dbg['error']);
            }
            $sub = chaski_api('GET', '/' . chaski_pagina() . '/subscribed_apps');
            $suscrita = false;
            foreach ((array) ($sub['data']['data'] ?? []) as $a) {
                $suscrita = $suscrita || (string) ($a['id'] ?? '') === $s['app_id'];
            }
            $html .= '<br>' . $si($suscrita) . t('Page subscribed to the app') . ': ' . ($suscrita ? t('yes') : t('no')) . '</p>';
            if (!$suscrita) {
                $html .= '<form method="post" action="/admin/suscribir">' . adm_csrf() . '<button>' . t('Subscribe the Page') . '</button></form>';
            }
        } else {
            $html .= '<p>' . $si(false) . t('Not connected') . '</p>';
        }
        $html .= '<form method="post" action="/admin/token" style="margin-top:16px">' . adm_csrf()
            . '<p><small>' . t('Paste a User token from the Graph API Explorer (developers.facebook.com/tools/explorer → your app → User Token → add the permissions → Generate Access Token → «Edit settings» → tick your Page and your Instagram). CHASKI turns it into a Page token that does not expire and never shows it.') . '</small></p>'
            . '<label for="user_token">User token</label><input type="password" id="user_token" name="user_token" autocomplete="off" required>'
            . '<label for="usuario">' . t('Instagram username (optional, if you have several)') . '</label><input type="text" id="usuario" name="usuario" value="' . adm_e($s['ig_username']) . '">'
            . '<div class="fila"><button>' . t('Connect') . '</button></div></form>';
        adm_pagina(t('Connection'), $html);
        return;
    }

    // ---------- Rule editor ----------
    if ($ruta === '/admin/regla') {
        $reglas = adm_reglas_crudas();
        $i = isset($_GET['i']) && ctype_digit((string) $_GET['i']) && isset($reglas[(int) $_GET['i']]) ? (int) $_GET['i'] : -1;
        $r = $i >= 0 ? $reglas[$i] : ['activa' => true, 'respuesta_publica' => [CHASKI_PUBLICA_DEFECTO]];
        $html = adm_cabecera() . '<h2>' . ($i >= 0 ? t('Edit rule') : t('New rule')) . '</h2>'
            . '<form method="post" action="/admin/guardar">' . adm_csrf() . '<input type="hidden" name="i" value="' . $i . '">'
            . '<label for="nombre">' . t('Name') . ' <small>' . t('(only for you)') . '</small></label><input type="text" id="nombre" name="nombre" value="' . adm_e((string) ($r['nombre'] ?? '')) . '">'
            . '<label for="post">' . t('Post') . ' <small>' . t('— link to the post or reel, or "all" for every post') . '</small></label><input type="text" id="post" name="post" required value="' . adm_e(implode(', ', (array) ($r['post'] ?? ''))) . '" placeholder="https://www.instagram.com/p/…/">'
            . '<label for="palabras">' . t('Keywords') . ' <small>' . t('— separated by commas; case, punctuation and emojis do not matter. Add common typos too.') . '</small></label><textarea id="palabras" name="palabras" required style="min-height:60px">' . adm_e(implode(', ', (array) ($r['palabras'] ?? []))) . '</textarea>'
            . '<label><input type="checkbox" name="exacta"' . (!empty($r['exacta']) ? ' checked' : '') . '> ' . t('Only when the comment is exactly the keyword (otherwise containing it is enough)') . '</label>'
            . '<label for="mensaje">' . t('Private message') . '</label><textarea id="mensaje" name="mensaje">' . adm_e((string) ($r['mensaje'] ?? '')) . '</textarea>'
            . '<label for="enlace">' . t('Link') . ' <small>' . t('— goes under the message') . '</small></label><input type="url" id="enlace" name="enlace" value="' . adm_e((string) ($r['enlace'] ?? '')) . '" placeholder="https://">'
            . '<label for="publicas">' . t('Public replies') . ' <small>' . t('— one per line, CHASKI picks one at random. Empty = no public reply') . '</small></label><textarea id="publicas" name="publicas" style="min-height:130px">' . adm_e(implode("\n", (array) ($r['respuesta_publica'] ?? []))) . '</textarea>'
            . '<label><input type="checkbox" name="exige_seguir"' . (!empty($r['exige_seguir']) ? ' checked' : '') . '> ' . t('Followers only') . ' <small>' . t('— asks to follow and send the keyword by DM, then checks (Meta does not allow checking before they message you)') . '</small></label>'
            . '<label for="mensaje_seguir">' . t('Message asking to follow') . ' <small>' . t('{PALABRA} = the keyword, {cuenta} = your username') . '</small></label><textarea id="mensaje_seguir" name="mensaje_seguir" placeholder="' . adm_e(CHASKI_SEGUIR_DEFECTO) . '">' . adm_e((string) ($r['mensaje_seguir'] ?? '')) . '</textarea>'
            . '<label for="mensaje_no_sigue">' . t('Message when they still do not follow') . '</label><textarea id="mensaje_no_sigue" name="mensaje_no_sigue" placeholder="' . adm_e(CHASKI_NO_SIGUE_DEFECTO) . '">' . adm_e((string) ($r['mensaje_no_sigue'] ?? '')) . '</textarea>'
            . '<label><input type="checkbox" name="activa"' . (($r['activa'] ?? true) ? ' checked' : '') . '> ' . t('Active') . '</label>'
            . '<div class="fila"><button>' . t('Save') . '</button><a class="boton claro" href="/admin/">' . t('Cancel') . '</a></div></form>';
        if ($i >= 0) {
            $html .= '<form method="post" action="/admin/borrar" style="margin-top:40px">' . adm_csrf() . '<input type="hidden" name="i" value="' . $i . '"><button class="peligro">' . t('Delete this rule') . '</button></form>';
        }
        adm_pagina(t('Rule'), $html);
        return;
    }

    // ---------- Home: rules, test, log ----------
    $html = adm_cabecera() . adm_aviso();
    if ($s['page_token'] === '' || empty(chaski_estado()['verificado'])) {
        $html .= '<p class="aviso error"><a href="/admin/conexion">' . t('Connection') . '</a>: ' . ($s['page_token'] === '' ? t('Not connected') : t('Not verified yet')) . '</p>';
    }
    $html .= '<div class="fila" style="justify-content:space-between;margin-top:0"><h2 style="margin:0">' . t('Rules') . '</h2><a class="boton" href="/admin/regla">' . t('+ New rule') . '</a></div>';
    $reglas = adm_reglas_crudas();
    if ($reglas === []) {
        $html .= '<p>' . t('No rules yet.') . '</p>';
    } else {
        $html .= '<table><tr><th>' . t('Rule') . '</th><th>' . t('Keywords') . '</th><th>' . t('Post') . '</th><th></th></tr>';
        foreach ($reglas as $i => $r) {
            $on = (bool) ($r['activa'] ?? true);
            $post = implode(', ', (array) ($r['post'] ?? ''));
            $codigo = chaski_codigo_post($post);
            $html .= '<tr class="' . ($on ? '' : 'apagada') . '"><td><a href="/admin/regla?i=' . $i . '">' . adm_e((string) ($r['nombre'] ?? '—')) . '</a>' . ($on ? '' : ' (' . t('off') . ')') . '</td>'
                . '<td>' . adm_e(implode(', ', (array) ($r['palabras'] ?? []))) . '</td>'
                . '<td>' . ($codigo !== '' ? '<a href="https://www.instagram.com/p/' . adm_e($codigo) . '/" target="_blank" rel="noopener">' . adm_e($codigo) . '</a>' : adm_e($post)) . '</td>'
                . '<td><form method="post" action="/admin/onoff">' . adm_csrf() . '<input type="hidden" name="i" value="' . $i . '"><button class="claro">' . ($on ? t('Turn off') : t('Turn on')) . '</button></form></td></tr>';
        }
        $html .= '</table>';
    }
    $texto = (string) ($_GET['probar'] ?? '');
    $html .= '<h2>' . t('Test a comment') . '</h2><form method="get" action="/admin/" class="fila" style="margin-top:0">'
        . '<input type="text" name="probar" value="' . adm_e($texto) . '" placeholder="' . adm_e(t('Type a comment, e.g. "guide pls!"')) . '" style="flex:1;min-width:220px"><button class="claro">' . t('Test') . '</button></form>';
    if ($texto !== '') {
        $hit = null;
        foreach (chaski_reglas() as $r) {
            if ($r['activa'] && ($p = chaski_coincide($texto, $r['palabras'], $r['exacta'])) !== null) {
                $hit = [$r, $p];
                break;
            }
        }
        if ($hit === null) {
            $html .= '<p class="aviso error">' . t('No active rule matches this text.') . '</p>';
        } else {
            [$r, $p] = $hit;
            $priv = $r['exige_seguir'] ? chaski_plantilla($r['mensaje_seguir'], $p) : chaski_con_enlace($r);
            $html .= '<div class="aviso">' . t('Matches') . ' «' . adm_e($r['nombre']) . '» ' . t('with the keyword') . ' «' . adm_e($p) . '».<br><b>' . t('Private message:') . '</b><pre>' . adm_e($priv) . '</pre>'
                . '<b>' . t('Public reply (one at random):') . '</b><pre>' . adm_e(implode("\n", array_map(static fn ($v) => chaski_plantilla($v, $p), $r['respuesta_publica'])) ?: t('— none —')) . '</pre></div>';
        }
    }
    $html .= '<h2>' . t('Latest deliveries') . ' <small>' . t('(deleted automatically after 90 days)') . '</small></h2>';
    $filas = chaski_db()->query('SELECT * FROM registro ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    if ($filas === []) {
        $html .= '<p>' . t('No deliveries yet.') . '</p>';
    } else {
        $html .= '<table><tr><th>' . t('Date') . ' (UTC)</th><th>' . t('Rule') . '</th><th>' . t('Keyword') . '</th><th>' . t('User') . '</th><th>' . t('Result') . '</th></tr>';
        foreach ($filas as $f) {
            $u = (string) $f['usuario'];
            $html .= '<tr><td>' . adm_e(substr((string) $f['fecha'], 5, 11)) . '</td><td>' . adm_e($f['regla']) . '</td><td>' . adm_e($f['palabra']) . '</td>'
                . '<td>' . ($u !== '' ? '<a href="https://www.instagram.com/' . adm_e(ltrim($u, '@')) . '/" target="_blank" rel="noopener">' . adm_e($u) . '</a>' : '—') . '</td>'
                . '<td>' . adm_e($f['resultado']) . ($f['detalle'] !== '' ? '<br><small>' . adm_e($f['detalle']) . '</small>' : '') . '</td></tr>';
        }
        $html .= '</table>';
    }
    adm_pagina(t('Panel'), $html);
}

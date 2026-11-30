<?php
declare(strict_types=1);

/*
 * CHASKI — a small, self-hosted Instagram comment-to-DM autoresponder (MIT licence, by Denis Espinoza).
 *
 * Someone comments a keyword on your post → they get one private message with your text and link,
 * and their comment gets a public reply ("Sent you a DM 👆").
 * Optional "follow first" rules: Meta only lets you check whether someone follows you AFTER that person has
 * messaged you (a comment is not consent). So the private reply asks them to follow and send the keyword by DM;
 * when they do, CHASKI checks and sends the link.
 *
 * Meta endpoints used ("Instagram API with Facebook Login", graph.facebook.com):
 *   private reply   POST /{page-id}/messages   {"recipient":{"comment_id":…},"message":{"text":…}}   (1 per comment, within 7 days)
 *   direct message  POST /{page-id}/messages   {"recipient":{"id":<IGSID>},"message":{"text":…}}    (24 h after their message)
 *   public reply    POST /{ig-comment-id}/replies   {"message":…}
 *   follows you?    GET  /{IGSID}?fields=username,is_user_follow_business   (only after they messaged you)
 *   webhook         GET hub.mode/hub.verify_token/hub.challenge · POST signed with X-Hub-Signature-256 (App Secret)
 *
 * Data lives only on your server, in chaski-app/datos/ (never in git):
 *   secretos.php   App ID/Secret, Page token, verify token, panel password hash
 *   reglas.json    your rules (edited in /admin/)
 *   chaski.sqlite  delivery log (date, rule, keyword, @username, result) + de-duplication; auto-deleted after 90 days
 *   estado.json    connection status shown in /admin/ (webhook verified, last event)
 */

if (!defined('CHASKI_APP')) {
    define('CHASKI_APP', __DIR__);
}
define('CHASKI_DATOS', CHASKI_APP . '/datos');
const CHASKI_GRAPH = 'https://graph.facebook.com/v27.0';
const CHASKI_DIAS_REGISTRO = 90;
const CHASKI_PUBLICA_DEFECTO = 'Sent you a DM 👆';
const CHASKI_SEGUIR_DEFECTO = 'This one is for followers of @{cuenta} 🙌 Follow and send me the word «{PALABRA}» here — I will send it right away.';
const CHASKI_NO_SIGUE_DEFECTO = 'I don\'t see the follow yet. Follow @{cuenta} and send «{PALABRA}» again — I will send the link right away.';

/* ---------- Configuración ---------- */

function chaski_secretos(bool $recargar = false): array
{
    static $s = null;
    if ($s === null || $recargar) {
        $f = CHASKI_DATOS . '/secretos.php';
        $l = is_file($f) ? require $f : [];
        $s = array_map('strval', (is_array($l) ? $l : [])) + [
            'app_id' => '', 'app_secret' => '', 'verify_token' => '', 'user_token' => '',
            'page_token' => '', 'page_id' => '', 'ig_user_id' => '', 'ig_username' => '', 'graph_url' => '', 'admin_hash' => '',
            'home_url' => '', 'panel_lang' => '',
        ];
    }
    return $s;
}

function chaski_guardar_secretos(array $nuevos): void
{
    $s = array_merge(chaski_secretos(true), $nuevos);
    $php = "<?php\n// CHASKI · server secrets. Never commit this file, never paste it into a chat.\nreturn " . var_export($s, true) . ";\n";
    $f = CHASKI_DATOS . '/secretos.php';
    $tmp = $f . '.tmp';
    file_put_contents($tmp, $php);
    chmod($tmp, 0600);
    rename($tmp, $f);
    chaski_secretos(true);
}

/** Reglas de datos/reglas.json, completadas con sus valores por defecto. Un archivo roto → ninguna regla (y queda en el log). */
function chaski_reglas(): array
{
    static $r = null;
    if ($r !== null) {
        return $r;
    }
    $f = CHASKI_DATOS . '/reglas.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!is_array($j) || !is_array($j['reglas'] ?? null)) {
        error_log('[CHASKI] reglas.json missing or invalid JSON');
        return $r = [];
    }
    $r = [];
    foreach ($j['reglas'] as $i => $x) {
        if (!is_array($x)) {
            continue;
        }
        $palabras = array_values(array_filter(array_map('strval', (array) ($x['palabras'] ?? [])), static fn ($p) => chaski_norm($p) !== ''));
        if ($palabras === []) {
            continue;
        }
        $exige = (bool) ($x['exige_seguir'] ?? false);
        $r[] = [
            'nombre' => (string) ($x['nombre'] ?? ('rule ' . ($i + 1))),
            'activa' => (bool) ($x['activa'] ?? true),
            'post' => array_values(array_map('strval', (array) ($x['post'] ?? 'todos'))),
            'palabras' => $palabras,
            'exacta' => (bool) ($x['exacta'] ?? false),
            'mensaje' => (string) ($x['mensaje'] ?? ''),
            'enlace' => (string) ($x['enlace'] ?? ''),
            'exige_seguir' => $exige,
            'mensaje_seguir' => (string) ($x['mensaje_seguir'] ?? CHASKI_SEGUIR_DEFECTO),
            'mensaje_no_sigue' => (string) ($x['mensaje_no_sigue'] ?? CHASKI_NO_SIGUE_DEFECTO),
            'respuesta_publica' => array_values(array_filter(array_map('strval', (array) ($x['respuesta_publica'] ?? CHASKI_PUBLICA_DEFECTO)), static fn ($v) => trim($v) !== '')), // una o varias: se elige una al azar
            'directo' => (bool) ($x['directo'] ?? $exige),
        ];
    }
    return $r;
}

/** Small status file for the /admin/ connection page. */
function chaski_estado(?array $cambios = null): array
{
    $f = CHASKI_DATOS . '/estado.json';
    $e = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    if ($cambios !== null) {
        $e = array_merge($e, $cambios);
        if (is_dir(CHASKI_DATOS)) {
            file_put_contents($f, json_encode($e), LOCK_EX);
            @chmod($f, 0600);
        }
    }
    return $e;
}

/**
 * Short-lived User token (Graph API Explorer) → long-lived token → Page token of the Page linked to the Instagram account.
 * Saves page_token, page_id, ig_user_id, ig_username. → [ok, message]
 */
function chaski_conectar_token(string $userToken, string $preferido = ''): array
{
    $s = chaski_secretos();
    if ($s['app_id'] === '' || $s['app_secret'] === '') {
        return [false, 'App ID / App Secret missing'];
    }
    $largo = chaski_api('GET', '/oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => $s['app_id'],
        'client_secret' => $s['app_secret'], 'fb_exchange_token' => $userToken], null, $userToken);
    if (!$largo['ok'] || empty($largo['data']['access_token'])) {
        return [false, 'Meta: ' . $largo['error']];
    }
    $lt = (string) $largo['data']['access_token'];
    $campos = 'id,name,access_token,instagram_business_account{id,username}';
    $candidatas = (array) (chaski_api('GET', '/me/accounts', ['fields' => $campos], null, $lt)['data']['data'] ?? []);
    // Pages owned by a Business portfolio are not listed by /me/accounts: ask each Page the token was granted for.
    $dbg = chaski_api('GET', '/debug_token', ['input_token' => $lt], null, $s['app_id'] . '|' . $s['app_secret']);
    foreach ((array) ($dbg['data']['data']['granular_scopes'] ?? []) as $g) {
        if (($g['scope'] ?? '') === 'pages_show_list') {
            foreach ((array) ($g['target_ids'] ?? []) as $id) {
                $p = chaski_api('GET', '/' . $id, ['fields' => $campos], null, $lt);
                if ($p['ok']) {
                    $candidatas[] = $p['data'];
                }
            }
        }
    }
    $preferido = ltrim(trim($preferido), '@');
    foreach ($candidatas as $p) {
        $ig = $p['instagram_business_account'] ?? null;
        if (!is_array($ig) || empty($p['access_token'])) {
            continue;
        }
        if ($preferido !== '' && strcasecmp((string) ($ig['username'] ?? ''), $preferido) !== 0) {
            continue;
        }
        chaski_guardar_secretos(['page_token' => (string) $p['access_token'], 'page_id' => (string) $p['id'],
            'ig_user_id' => (string) $ig['id'], 'ig_username' => (string) ($ig['username'] ?? ''), 'user_token' => '']);
        return [true, ($p['name'] ?? '?') . ' → @' . ($ig['username'] ?? '?')];
    }
    return [false, 'No Facebook Page with a linked Instagram professional account was found in this token. In the login window choose "Edit settings" and tick your Page and your Instagram account.'];
}

/* ---------- Palabras clave ---------- */

/** Sin mayúsculas, sin signos ni emojis, ё = е, espacios simples. */
function chaski_norm(string $s): string
{
    $s = str_replace('ё', 'е', mb_strtolower($s, 'UTF-8'));
    $s = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    return trim((string) preg_replace('/\s+/u', ' ', $s));
}

/** → la palabra clave (tal como está escrita en la regla) que aparece en el texto, o null. */
function chaski_coincide(string $texto, array $palabras, bool $exacta): ?string
{
    $t = chaski_norm($texto);
    foreach ($palabras as $p) {
        $n = chaski_norm($p);
        if ($exacta ? $t === $n : str_contains(' ' . $t . ' ', ' ' . $n . ' ')) {
            return $p;
        }
    }
    return null;
}

function chaski_plantilla(string $texto, string $palabra): string
{
    $cuenta = chaski_secretos()['ig_username'];
    return strtr($texto, ['{cuenta}' => $cuenta, '{PALABRA}' => mb_strtoupper($palabra, 'UTF-8'), '{palabra}' => $palabra]);
}

function chaski_con_enlace(array $r): string
{
    return trim($r['mensaje'] . ($r['enlace'] !== '' ? "\n\n" . $r['enlace'] : ''));
}

/* ---------- Posts ---------- */

/** Código corto de un enlace de Instagram (/p/XXXX/, /reel/XXXX/) o del propio código. */
function chaski_codigo_post(string $s): string
{
    if (preg_match('~instagram\.com/(?:[A-Za-z0-9_.]+/)?(?:p|reels?|tv)/([A-Za-z0-9_-]+)~', $s, $m)) {
        return $m[1];
    }
    return preg_match('/^[A-Za-z0-9_-]{5,}$/D', $s) && !ctype_digit($s) ? $s : '';
}

function chaski_post_coincide(array $r, string $mediaId): bool
{
    foreach ($r['post'] as $p) {
        $p = trim($p);
        if ($p === '' ) {
            continue;
        }
        if (in_array(mb_strtolower($p), ['todos', '*', 'all'], true)) {
            return true;
        }
        if (ctype_digit($p)) {
            if ($p === $mediaId) {
                return true;
            }
            continue;
        }
        $codigo = chaski_codigo_post($p);
        if ($codigo !== '' && $mediaId !== '' && chaski_codigo_post(chaski_permalink($mediaId)) === $codigo) {
            return true;
        }
    }
    return false;
}

/** Enlace público de un post, preguntado a Meta una sola vez y guardado. */
function chaski_permalink(string $mediaId): string
{
    if (!ctype_digit($mediaId)) {
        return '';
    }
    $v = chaski_db()->prepare('SELECT permalink FROM medios WHERE id = ?');
    $v->execute([$mediaId]);
    $p = $v->fetchColumn();
    if (is_string($p)) {
        return $p;
    }
    $res = chaski_api('GET', '/' . $mediaId, ['fields' => 'permalink']);
    $p = (string) ($res['data']['permalink'] ?? '');
    if ($res['ok'] && $p !== '') {
        chaski_db()->prepare('INSERT OR REPLACE INTO medios (id, permalink, fecha) VALUES (?, ?, ?)')->execute([$mediaId, $p, gmdate('c')]);
    }
    return $p;
}

/* ---------- Base de datos: registro y duplicados ---------- */

function chaski_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        if (!is_dir(CHASKI_DATOS)) {
            mkdir(CHASKI_DATOS, 0700, true);
        }
        $pdo = new PDO('sqlite:' . CHASKI_DATOS . '/chaski.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('CREATE TABLE IF NOT EXISTS registro (id INTEGER PRIMARY KEY, fecha TEXT NOT NULL, tipo TEXT NOT NULL, regla TEXT NOT NULL,
            palabra TEXT NOT NULL, usuario TEXT NOT NULL, resultado TEXT NOT NULL, detalle TEXT NOT NULL DEFAULT \'\')');
        $pdo->exec('CREATE TABLE IF NOT EXISTS vistos (clave TEXT PRIMARY KEY, fecha TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS medios (id TEXT PRIMARY KEY, permalink TEXT NOT NULL, fecha TEXT NOT NULL)');
    }
    return $pdo;
}

/** true la primera vez que llega ese comentario o mensaje (Meta reintenta durante 36 h). */
function chaski_primera_vez(string $clave): bool
{
    $q = chaski_db()->prepare('INSERT OR IGNORE INTO vistos (clave, fecha) VALUES (?, ?)');
    $q->execute([$clave, gmdate('c')]);
    return $q->rowCount() === 1;
}

function chaski_registrar(string $tipo, string $regla, string $palabra, string $usuario, string $resultado, string $detalle = ''): void
{
    $db = chaski_db();
    $db->prepare('INSERT INTO registro (fecha, tipo, regla, palabra, usuario, resultado, detalle) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([gmdate('Y-m-d H:i:s'), $tipo, $regla, $palabra, $usuario, $resultado, mb_substr($detalle, 0, 300)]);
    $limite = gmdate('c', time() - CHASKI_DIAS_REGISTRO * 86400);
    $db->prepare('DELETE FROM registro WHERE fecha < ?')->execute([str_replace('T', ' ', substr($limite, 0, 19))]);
    $db->prepare('DELETE FROM vistos WHERE fecha < ?')->execute([$limite]);
}

/* ---------- API de Meta ---------- */

/** → ['ok' => bool, 'data' => array, 'error' => string]. El token va como access_token (forma documentada) + appsecret_proof. */
function chaski_api(string $metodo, string $ruta, array $params = [], ?array $json = null, ?string $token = null): array
{
    $s = chaski_secretos();
    $token ??= $s['page_token'];
    if ($token === '') {
        return ['ok' => false, 'data' => [], 'error' => 'no Page token yet: connect your account in /admin/ → Connection'];
    }
    $params['access_token'] = $token;
    if ($s['app_secret'] !== '' && !str_contains($token, '|')) { // un token de app (id|secreto) no lleva prueba
        $params['appsecret_proof'] = hash_hmac('sha256', $token, $s['app_secret']);
    }
    $url = rtrim($s['graph_url'] ?: CHASKI_GRAPH, '/') . $ruta . '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_CUSTOMREQUEST => $metodo,
    ]);
    if ($json !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if (!is_string($body)) {
        return ['ok' => false, 'data' => [], 'error' => 'no answer from Meta: ' . $err];
    }
    $data = json_decode($body, true);
    $data = is_array($data) ? $data : [];
    if ($code >= 200 && $code < 300 && !isset($data['error'])) {
        return ['ok' => true, 'data' => $data, 'error' => ''];
    }
    $e = $data['error'] ?? [];
    $msg = trim(($e['message'] ?? ('HTTP ' . $code)) . (isset($e['code']) ? ' (código ' . $e['code'] . (isset($e['error_subcode']) ? '/' . $e['error_subcode'] : '') . ')' : ''));
    return ['ok' => false, 'data' => $data, 'error' => $msg];
}

function chaski_pagina(): string
{
    return chaski_secretos()['page_id'] ?: 'me';
}

function chaski_respuesta_privada(string $commentId, string $texto): array
{
    return chaski_api('POST', '/' . chaski_pagina() . '/messages', [], ['recipient' => ['comment_id' => $commentId], 'message' => ['text' => $texto]]);
}

function chaski_directo(string $igsid, string $texto): array
{
    return chaski_api('POST', '/' . chaski_pagina() . '/messages', [], ['recipient' => ['id' => $igsid], 'message' => ['text' => $texto]]);
}

/** an id that came in a webhook: only digits, letters, _ and - (it goes into the path of a Meta API call) */
function chaski_id_valido(string $id): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id);
}

function chaski_respuesta_publica(string $commentId, string $texto): array
{
    if (!chaski_id_valido($commentId)) {
        return ['ok' => false, 'data' => [], 'error' => 'invalid comment id'];
    }
    return chaski_api('POST', '/' . $commentId . '/replies', [], ['message' => $texto]);
}

/** Perfil de quien escribió (solo funciona después de que esa persona haya mandado un mensaje). */
function chaski_perfil(string $igsid): array
{
    if (!chaski_id_valido($igsid)) {
        return ['ok' => false, 'data' => [], 'error' => 'invalid user id'];
    }
    return chaski_api('GET', '/' . $igsid, ['fields' => 'username,is_user_follow_business']);
}

/* ---------- Webhook ---------- */

function chaski_peticion(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('Strict-Transport-Security: max-age=31536000');
    header('Cache-Control: no-store');
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $ruta = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($ruta === '/robots.txt') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "User-agent: *\nDisallow: /\n";
        return;
    }
    if ($ruta === '/') {
        // Optional: send visitors of the root to your own page about CHASKI (datos/secretos.php → 'home_url' => 'https://…').
        $home = chaski_secretos()['home_url'];
        if (preg_match('~^https://\S+$~', $home)) {
            header('Location: ' . $home, true, 301);
            return;
        }
        // Health check only: shows no data.
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html><meta charset=\"utf-8\"><meta name=\"robots\" content=\"noindex\"><title>CHASKI</title>"
            . "<body style=\"font:16px/1.5 system-ui,sans-serif;margin:3rem\"><h1 style=\"font-size:1.4rem\">CHASKI</h1><p>Running.</p></body>\n";
        return;
    }
    if ($ruta === '/admin') {
        header('Location: /admin/', true, 301);
        return;
    }
    if (str_starts_with($ruta, '/admin/')) {
        require_once CHASKI_APP . '/admin.php';
        chaski_admin($ruta, $metodo);
        return;
    }
    if ($ruta !== '/webhook/' && $ruta !== '/webhook') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "404\n";
        return;
    }
    if ($metodo === 'GET') {
        chaski_verificar();
        return;
    }
    if ($metodo === 'POST') {
        chaski_recibir();
        return;
    }
    http_response_code(405);
    header('Allow: GET, POST');
}

/** Verificación de Meta: PHP convierte hub.mode → hub_mode en $_GET. */
function chaski_verificar(): void
{
    $s = chaski_secretos();
    $tok = (string) ($_GET['hub_verify_token'] ?? '');
    $reto = (string) ($_GET['hub_challenge'] ?? '');
    header('Content-Type: text/plain; charset=utf-8');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $s['verify_token'] !== '' && hash_equals($s['verify_token'], $tok)
        && preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $reto)) {
        chaski_estado(['verificado' => gmdate('c')]);
        echo $reto;
        return;
    }
    http_response_code(403);
    echo "forbidden\n";
}

function chaski_firma_valida(string $cuerpo, string $cabecera): bool
{
    $secreto = chaski_secretos()['app_secret'];
    return $secreto !== '' && str_starts_with($cabecera, 'sha256=')
        && hash_equals(hash_hmac('sha256', $cuerpo, $secreto), substr($cabecera, 7));
}

function chaski_recibir(): void
{
    $cuerpo = (string) file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024);
    if (!chaski_firma_valida($cuerpo, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))) {
        error_log('[CHASKI] event rejected: invalid signature');
        http_response_code(403);
        return;
    }
    // Meta pide un 200 rápido: se contesta primero y se trabaja después.
    ignore_user_abort(true);
    set_time_limit(90);
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: 15');
    header('Connection: close');
    echo 'EVENT_RECEIVED';
    echo "\n";
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
    try {
        chaski_estado(['ultimo_evento' => gmdate('c')]);
        $datos = json_decode($cuerpo, true);
        chaski_evento(is_array($datos) ? $datos : []);
    } catch (Throwable $e) {
        error_log('[CHASKI] ' . get_class($e) . ': ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    }
}

function chaski_evento(array $d): void
{
    if (($d['object'] ?? '') !== 'instagram') {
        return;
    }
    $mia = chaski_secretos()['ig_user_id'];
    foreach ((array) ($d['entry'] ?? []) as $entrada) {
        if (!is_array($entrada)) {
            continue;
        }
        $cuenta = (string) ($entrada['id'] ?? '');
        if ($mia !== '' && $cuenta !== $mia) {
            continue; // otra cuenta unida a la app: no es asunto de estas reglas
        }
        foreach ((array) ($entrada['changes'] ?? []) as $c) {
            if (is_array($c) && ($c['field'] ?? '') === 'comments' && is_array($c['value'] ?? null)) {
                chaski_comentario($cuenta, $c['value']);
            }
        }
        foreach ((array) ($entrada['messaging'] ?? []) as $m) {
            if (is_array($m)) {
                chaski_mensaje($cuenta, $m);
            }
        }
    }
}

/** Comentario con palabra clave → respuesta privada (texto + enlace, o «suscríbete») y respuesta pública. */
function chaski_comentario(string $cuenta, array $v): void
{
    $s = chaski_secretos();
    $cid = (string) ($v['comment_id'] ?? $v['id'] ?? '');
    $uid = (string) ($v['from']['id'] ?? '');
    $user = (string) ($v['from']['username'] ?? '');
    $texto = (string) ($v['text'] ?? '');
    $media = (string) ($v['media']['id'] ?? '');
    if ($cid === '' || $uid === '' || $texto === '' || !chaski_id_valido($cid) || !chaski_id_valido($uid)) {
        return;
    }
    // Los comentarios de la propia cuenta (incluidas las respuestas públicas del bot) nunca disparan nada.
    if ($uid === $cuenta || ($s['ig_user_id'] !== '' && $uid === $s['ig_user_id'])
        || ($s['ig_username'] !== '' && strcasecmp($user, $s['ig_username']) === 0)) {
        return;
    }
    foreach (chaski_reglas() as $r) {
        if (!$r['activa'] || ($palabra = chaski_coincide($texto, $r['palabras'], $r['exacta'])) === null || !chaski_post_coincide($r, $media)) {
            continue;
        }
        if (!chaski_primera_vez('c:' . $cid)) {
            return;
        }
        $usuario = $user !== '' ? '@' . $user : '';
        $sigue = null;
        if ($r['exige_seguir']) {
            $p = chaski_perfil($uid); // casi siempre falla aquí (sin mensaje previo no hay consentimiento): se pide seguir
            $sigue = $p['ok'] ? !empty($p['data']['is_user_follow_business']) : null;
        }
        $conEnlace = !$r['exige_seguir'] || $sigue === true;
        $envio = chaski_respuesta_privada($cid, $conEnlace ? chaski_con_enlace($r) : chaski_plantilla($r['mensaje_seguir'], $palabra));
        if (!$envio['ok']) {
            chaski_registrar('comment', $r['nombre'], $palabra, $usuario, 'error', $envio['error']);
            return;
        }
        $detalle = '';
        if ($r['respuesta_publica'] !== []) {
            $pub = chaski_respuesta_publica($cid, chaski_plantilla($r['respuesta_publica'][array_rand($r['respuesta_publica'])], $palabra));
            $detalle = $pub['ok'] ? '' : 'public reply: ' . $pub['error'];
        }
        chaski_registrar('comment', $r['nombre'], $palabra, $usuario, $conEnlace ? 'sent' : 'asked to follow', $detalle);
        return;
    }
}

/** Mensaje directo con palabra clave (reglas con «directo») → comprueba si sigue y manda el enlace. */
function chaski_mensaje(string $cuenta, array $m): void
{
    $msg = $m['message'] ?? null;
    if (!is_array($msg) || !empty($msg['is_echo']) || !empty($msg['is_deleted']) || !empty($msg['is_self'])) {
        return;
    }
    $uid = (string) ($m['sender']['id'] ?? '');
    $texto = (string) ($msg['text'] ?? '');
    if ($uid === '' || $uid === $cuenta || $texto === '' || !chaski_id_valido($uid)) {
        return;
    }
    foreach (chaski_reglas() as $r) {
        if (!$r['activa'] || !$r['directo'] || ($palabra = chaski_coincide($texto, $r['palabras'], $r['exacta'])) === null) {
            continue;
        }
        $mid = (string) ($msg['mid'] ?? '');
        if ($mid !== '' && !chaski_primera_vez('m:' . $mid)) {
            return;
        }
        $p = chaski_perfil($uid);
        $usuario = $p['ok'] && !empty($p['data']['username']) ? '@' . $p['data']['username'] : '';
        $noSigue = $r['exige_seguir'] && $p['ok'] && empty($p['data']['is_user_follow_business']);
        $envio = chaski_directo($uid, $noSigue ? chaski_plantilla($r['mensaje_no_sigue'], $palabra) : chaski_con_enlace($r));
        $detalle = $envio['ok'] ? ($r['exige_seguir'] && !$p['ok'] ? 'could not check the follow (' . $p['error'] . '); sent anyway' : '') : $envio['error'];
        chaski_registrar('dm', $r['nombre'], $palabra, $usuario, $envio['ok'] ? ($noSigue ? 'asked to follow' : 'sent') : 'error', $detalle);
        return;
    }
}

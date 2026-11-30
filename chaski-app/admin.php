<?php
declare(strict_types=1);

/*
 * CHASKI · /admin/ panel. Layout after Denis's own web cabinet (QPhorus, Figma «ESPINOZA-SITE»), in his colours and without a
 * background image: a fixed left sidebar (logo, sections with icons, the rule list that scrolls when there are many, footer),
 * the page title and the account block on top, full-width status cards with a coloured round icon, pill buttons.
 * Pages: Overview · Rules (search) · Rule editor · Test · Log (filter + pages) · Connection. First-run install and log in.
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
        $def = (string) (chaski_secretos()['panel_lang'] ?? 'en');
        $l = in_array($c, ['en', 'ru', 'es'], true) ? $c : (in_array($def, ['en', 'ru', 'es'], true) ? $def : 'en');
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

/** IP of the visitor. Only REMOTE_ADDR by default: headers like X-Real-IP can be invented by anyone. Behind a proxy that sets
 *  one, name it in datos/secretos.php → 'ip_header' => 'HTTP_X_REAL_IP' (or 'HTTP_CF_CONNECTING_IP' behind Cloudflare). */
function adm_ip(): string
{
    $h = (string) (chaski_secretos()['ip_header'] ?? '');
    $ip = $h !== '' && preg_match('/^HTTP_[A-Z_]+$/D', $h) ? trim(explode(',', (string) ($_SERVER[$h] ?? ''))[0]) : '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
}

/**
 * Login protection.
 * · Per IP: 5 failures in 15 min block that IP.
 * · Global (attacks from many IPs): 30 failures in 15 min close the login for everyone except trusted IPs, and each new global
 *   lock lasts twice as long as the previous one (15 min → 30 → 1 h → … → 24 h); the level resets after 24 quiet hours.
 * · Trusted IPs: the last 5 IPs that logged in with the right password (60 days). They are never hit by the global lock.
 * · Alert: each global lock sends an email to 'alert_email' in datos/secretos.php (if set).
 * Returns the number of failures that count for this IP; ≥ 5 means «blocked».
 */
function adm_intentos(?bool $sumar = null): int
{
    $f = CHASKI_DATOS . '/intentos.json';
    $d = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $fallos = (array) ($d['fallos'] ?? []);
    $lock = (array) ($d['lock'] ?? []);
    $conf = (array) ($d['confianza'] ?? []);
    $ahora = time();
    foreach ($fallos as $ip => $ts) {
        $fallos[$ip] = array_values(array_filter((array) $ts, static fn ($x) => $ahora - (int) $x < 900));
        if ($fallos[$ip] === []) {
            unset($fallos[$ip]);
        }
    }
    $conf = array_filter($conf, static fn ($x) => $ahora - (int) $x < 60 * 86400);
    $ip = adm_ip();
    if ($sumar === true) {
        $fallos[$ip][] = $ahora;
    } elseif ($sumar === false) {
        unset($fallos[$ip]);
        $conf[$ip] = $ahora;                       // login correcto: IP de confianza
        arsort($conf);
        $conf = array_slice($conf, 0, 5, true);
    }
    $total = array_sum(array_map('count', $fallos));
    if ($total >= 30 && $ahora >= (int) ($lock['until'] ?? 0)) {
        $nivel = $ahora - (int) ($lock['until'] ?? 0) < 86400 ? (int) ($lock['level'] ?? 0) + 1 : 1;
        $dur = min(86400, 900 * 2 ** ($nivel - 1));
        $lock = ['until' => $ahora + $dur, 'level' => $nivel];
        adm_alerta($dur, count($fallos), $total);
        $fallos = [];                              // the lock replaces the counted failures
    }
    file_put_contents($f, json_encode(['fallos' => $fallos, 'lock' => $lock, 'confianza' => $conf]), LOCK_EX);
    @chmod($f, 0600);
    $global = $ahora < (int) ($lock['until'] ?? 0) && !isset($conf[$ip]);
    return $global ? max(5, count($fallos[$ip] ?? [])) : count($fallos[$ip] ?? []);
}

/** email when the login is closed for everyone (datos/secretos.php → 'alert_email') */
function adm_alerta(int $dur, int $ips, int $fallos): void
{
    $to = (string) (chaski_secretos()['alert_email'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'chaski'));
    $min = (int) round($dur / 60);
    $body = "CHASKI · {$host}\n\n"
        . "The admin login was closed for {$min} min after {$fallos} failed passwords from {$ips} different IPs in 15 minutes.\n"
        . "Your bot keeps answering comments. Your trusted IPs (where you logged in before) can still log in.\n\n"
        . "Вход в панель закрыт на {$min} мин: {$fallos} неверных паролей с {$ips} разных IP за 15 минут.\n"
        . "Бот продолжает отвечать на комментарии. С ваших доверенных IP (откуда вы уже входили) войти можно.\n";
    @mail($to, '=?UTF-8?B?' . base64_encode("CHASKI · вход закрыт на {$min} мин") . '?=', $body,
        "From: CHASKI <chaski@{$host}>\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit");
}

/* ───────────────────────────── look ───────────────────────────── */

const ADM_CSS = <<<'CSS'
@font-face{font-family:"Nunito Display";src:url(/assets/nunito-display-700.woff2) format("woff2");font-weight:700;font-display:swap}
@font-face{font-family:"Nunito Display";src:url(/assets/nunito-display-600.woff2) format("woff2");font-weight:600;font-display:swap}
:root{color-scheme:dark;--bg:#0D0D11;--side:#16161D;--ink:#EDEDED;--soft:#C6C6C6;--muted:#929292;--line:rgba(255,255,255,.12);
  --accent:#E9353F;--accent-light:#F45D4C;--ok:#5FC88A;--warn:#F5B941;--ruby:linear-gradient(160deg,var(--accent-light),var(--accent) 62%)}
*{box-sizing:border-box}
html{background:var(--bg)}
body{margin:0;min-height:100dvh;color:var(--ink);font:400 15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#121216}
a{color:inherit}
h1,h2,h3,.display{font-family:"Nunito Display",system-ui,sans-serif;font-weight:600;margin:0;letter-spacing:.005em}
svg.i{width:20px;height:20px;flex:none;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
/* ── estructura: menú lateral + contenido ── */
.app{display:grid;grid-template-columns:268px 1fr;min-height:100dvh}
.side{position:sticky;top:0;height:100dvh;display:flex;flex-direction:column;gap:6px;padding:26px 16px 18px;
  background:linear-gradient(180deg,#3A2125 0%,#2A2229 30%,#25252D 62%,#27272F 100%);border-right:1px solid rgba(233,53,63,.8)}
.logo{display:flex;align-items:center;gap:12px;padding:0 8px 26px;text-decoration:none}
.logo img{width:40px;height:40px;border-radius:50%;object-fit:cover;box-shadow:0 0 0 2px rgba(255,255,255,.16),0 0 22px rgba(233,53,63,.35)}
.logo b{font-family:"Nunito Display",sans-serif;font-weight:700;font-size:21px;letter-spacing:.1em}
.nav a{display:flex;align-items:center;gap:12px;padding:10px 14px;border-radius:8px;text-decoration:none;color:var(--ink);font-size:16px;border:1px solid transparent}
.nav a svg{color:var(--accent-light)}
.nav a:hover{background:rgba(255,255,255,.04);color:var(--ink)}
.nav a.on{color:var(--accent-light);background:rgba(233,53,63,.16);border-color:rgba(244,93,76,.85)}
.nav a.on svg{color:var(--accent-light)}
.nav .count{margin-left:auto;font-size:12px;color:var(--muted)}
.rules{margin:2px 0 6px 22px;padding-left:12px;border-left:1px solid var(--line);max-height:34dvh;overflow:auto;scrollbar-width:thin}
.rules a{display:flex;align-items:center;gap:9px;padding:6px 8px;border-radius:8px;font-size:13.5px;color:var(--muted);text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rules a:hover,.rules a.on{color:var(--ink);background:rgba(255,255,255,.05)}
.dot{width:8px;height:8px;border-radius:50%;flex:none;background:var(--muted)}
.dot.on{background:var(--ok);box-shadow:0 0 8px var(--ok)}
.side .foot{margin-top:auto;padding:14px 8px 0;border-top:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;font-size:12px;color:var(--muted)}
.langs{display:flex;gap:2px;letter-spacing:.06em}
.langs a,.langs b{padding:3px 7px;border-radius:999px;text-decoration:none}
.langs b{color:var(--ink);background:rgba(255,255,255,.1)}
.main{padding:30px clamp(18px,3.5vw,48px) 64px;min-width:0}
.bar{display:flex;align-items:center;gap:16px;margin-bottom:30px}
.bar h1{font-size:27px;font-weight:400;font-family:"Nunito Display",system-ui,sans-serif;flex:1}
.who{display:flex;align-items:center;gap:12px;text-align:right;font-size:14px}
.who small{display:block;color:var(--muted);font-size:12px}
.who img{width:40px;height:40px;border-radius:50%;object-fit:cover;box-shadow:0 0 0 2px rgba(255,255,255,.2)}
@media (max-width:900px){.app{grid-template-columns:1fr}.side{position:static;height:auto;flex-direction:row;flex-wrap:wrap;align-items:center;padding:12px}
  .logo{padding:0 8px}.nav{display:flex;flex-wrap:wrap;gap:4px}.rules,.side .foot{display:none}.who span{display:none}}
/* ── tarjetas (estilo cabinet: fondo translúcido, borde fino, icono redondo de color) ── */
.stack{display:grid;gap:18px}
.card{position:relative;border-radius:8px;padding:22px 24px;background:linear-gradient(90deg,rgba(255,255,255,.035),rgba(0,0,0,.18));border:1px solid rgba(255,255,255,.2)}
.card.st{display:grid;grid-template-columns:48px 1fr;gap:18px;align-items:start}
.card.ok{background:linear-gradient(90deg,rgba(95,200,138,.16),rgba(95,200,138,.04));border-color:rgba(127,217,163,.7)}
.card.err{background:linear-gradient(90deg,rgba(233,53,63,.16),rgba(233,53,63,.04));border-color:rgba(244,93,76,.75)}
.ico{width:48px;height:48px;border-radius:50%;display:grid;place-items:center;color:#fff;background:var(--ruby);box-shadow:0 0 22px rgba(233,53,63,.35)}
.ico svg.i{width:22px;height:22px}
.ok .ico{background:linear-gradient(160deg,#7FD9A3,#43A86C);color:#0b1710;box-shadow:0 0 22px rgba(95,200,138,.35)}
.err .ico{background:linear-gradient(160deg,#F7A6A9,#D9646A)}
.card h3{font-size:18px;font-weight:600}
.ok h3{color:var(--ok)}.err h3{color:#ff8a8f}.card h3.accent{color:#ff8a8f}
.card p{margin:4px 0 0;color:var(--soft)}
.card.warn{background:linear-gradient(90deg,rgba(245,185,65,.14),rgba(245,185,65,.04));border-color:rgba(245,185,65,.7)}
.warn .ico{background:linear-gradient(160deg,#F9D27A,#E0A12E);color:#1d1503;box-shadow:0 0 22px rgba(245,185,65,.35)}.warn h3{color:var(--warn)}
.steps{list-style:none;margin:14px 0 0;padding:0;display:grid;gap:12px;counter-reset:s}
.steps li{display:grid;grid-template-columns:34px 1fr;gap:14px;align-items:start;color:var(--soft)}
.steps li::before{counter-increment:s;content:counter(s);width:34px;height:34px;border-radius:50%;display:grid;place-items:center;font-family:"Nunito Display",sans-serif;color:#fff;background:var(--ruby)}
.gloss{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}
.gloss h3{font-size:16px;color:var(--accent-light)}.gloss p{font-size:14px}
.sub{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px;margin-top:18px}
.sub .card{box-shadow:none;background:rgba(0,0,0,.22)}
.grid3{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
@media (max-width:760px){.grid3{grid-template-columns:1fr}}
.kicker{font-size:11.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
.num{font-family:"Nunito Display",sans-serif;font-weight:700;font-size:40px;line-height:1.05;margin-top:8px}
.num.ok{color:var(--ok)}.num.err{color:#ff8a8f}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:8px 0 16px}
.head h2{font-size:21px}
/* ── botones píldora ── */
.btn{display:inline-flex;align-items:center;gap:8px;border:0;cursor:pointer;font:500 14.5px/1 system-ui,sans-serif;padding:9px 18px;border-radius:999px;text-decoration:none;
  color:#fff;background:var(--ruby);box-shadow:0 0 18px rgba(233,53,63,.3);margin-top:14px}
.btn:hover{filter:brightness(1.07)}
.btn.ghost{background:rgba(255,255,255,.06);box-shadow:inset 0 0 0 1px var(--line);color:var(--ink)}
.btn.danger{background:transparent;box-shadow:inset 0 0 0 1px rgba(233,53,63,.7);color:#ff8a8f}
.btn.sm{padding:8px 14px;font-size:13px;margin-top:0}
.btn svg.i{width:17px;height:17px}
.btn:focus-visible,a:focus-visible,input:focus-visible,textarea:focus-visible,button:focus-visible{outline:2px solid var(--accent-light);outline-offset:3px}
/* ── formularios ── */
label.f{display:block;font-size:11.5px;letter-spacing:.12em;text-transform:uppercase;color:var(--soft);margin:18px 0 7px}
label.f small{display:block;text-transform:none;letter-spacing:0;font-size:13px;color:var(--muted);margin-top:3px}
input[type=text],input[type=password],input[type=url],input[type=search],textarea{width:100%;font:inherit;color:var(--ink);padding:12px 16px;border-radius:12px;
  background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.16);outline:none}
input:focus,textarea:focus{border-color:rgba(244,93,76,.85);box-shadow:0 0 0 4px rgba(233,53,63,.16)}
textarea{min-height:96px;resize:vertical}
.check{display:flex;gap:12px;align-items:flex-start;margin-top:14px;cursor:pointer}
.check input{width:19px;height:19px;accent-color:var(--accent);margin-top:2px}
.field{position:relative}.field svg.i{position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--accent-light);width:18px;height:18px}
.field input{padding-left:46px;border-radius:999px}
/* ── interruptor, píldoras, reglas ── */
.switch{position:relative;width:50px;height:28px;border-radius:999px;border:0;cursor:pointer;background:rgba(255,255,255,.14);padding:0}
.switch i{position:absolute;top:3px;left:3px;width:22px;height:22px;border-radius:50%;background:#fff;transition:left .2s}
.switch.on{background:var(--ruby);box-shadow:0 0 16px rgba(233,53,63,.45)}.switch.on i{left:25px}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.chip{padding:4px 11px;border-radius:999px;font-size:13px;background:rgba(255,255,255,.06);border:1px solid var(--line)}
.chip.ruby{background:var(--ruby);border-color:transparent;color:#fff}
.rule .top{display:flex;align-items:center;gap:14px}.rule .top h3{flex:1}
.rule .msg{color:var(--soft);font-size:14px;white-space:pre-line;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;margin-top:12px}
.rule.off{opacity:.55}
.meta{display:flex;flex-wrap:wrap;gap:16px;color:var(--muted);font-size:13px;margin-top:12px;align-items:center}
.bubble{max-width:460px;padding:14px 18px;border-radius:20px 20px 20px 6px;background:linear-gradient(160deg,rgba(74,36,40,.85),rgba(22,22,29,.9));border:1px solid rgba(233,53,63,.45);white-space:pre-line}
/* ── registro ── */
table{border-collapse:collapse;width:100%;font-size:14px}
th{font-weight:500;color:var(--muted);text-align:left;font-size:11.5px;letter-spacing:.12em;text-transform:uppercase;padding:0 12px 10px}
td{padding:13px 12px;border-top:1px solid rgba(255,255,255,.07);vertical-align:top}
.badge{display:inline-flex;align-items:center;gap:7px;font-weight:600;font-size:13px}
.badge::before{content:"";width:8px;height:8px;border-radius:50%;background:currentColor;box-shadow:0 0 9px currentColor}
.badge.ok{color:var(--ok)}.badge.warn{color:var(--warn)}.badge.err{color:#ff8a8f}
small.d{display:block;color:var(--muted);font-size:12px;margin-top:3px}
.tabs{display:flex;gap:6px;flex-wrap:wrap}
.tabs a{padding:7px 14px;border-radius:999px;text-decoration:none;font-size:13.5px;color:var(--soft);border:1px solid var(--line)}
.tabs a.on{color:#ff8a8f;background:rgba(233,53,63,.12);border-color:rgba(233,53,63,.75)}
.pager{display:flex;justify-content:space-between;align-items:center;margin-top:16px;color:var(--muted);font-size:13px}
.note{padding:12px 16px;border-radius:12px;margin:0 0 18px;background:rgba(95,200,138,.1);border:1px solid rgba(95,200,138,.5)}
.note.err{background:rgba(233,53,63,.1);border-color:rgba(233,53,63,.6)}
.code{font:13px/1.4 ui-monospace,SFMono-Regular,Menlo,monospace;padding:12px 14px;border-radius:10px;background:rgba(0,0,0,.35);border:1px solid var(--line);word-break:break-all;user-select:all}
/* ── entrada e instalación: dos mitades, sin imagen ── */
.auth{min-height:100dvh;display:grid;grid-template-columns:1fr 1fr}
.auth .l{display:flex;flex-direction:column;justify-content:center;padding:56px clamp(28px,6vw,96px);
  background:radial-gradient(700px 460px at 20% 30%,rgba(233,53,63,.26),transparent 65%),radial-gradient(520px 380px at 80% 85%,rgba(244,93,76,.14),transparent 60%),#0B0B0F;border-right:1px solid rgba(233,53,63,.45)}
.auth .l .kicker{color:var(--accent-light)}
.auth .l h2{font-family:"Nunito Display",sans-serif;font-weight:700;font-size:clamp(34px,4.2vw,52px);line-height:1.08;margin:14px 0 18px;max-width:14ch}
.auth .l p{color:var(--soft);max-width:38ch;margin:0}
.auth .r{display:flex;flex-direction:column;justify-content:center;align-items:center;padding:56px 28px;background:linear-gradient(180deg,#23232C,#16161D)}
.auth .box{width:100%;max-width:380px;text-align:center}
.auth .box .logo{justify-content:center;padding:0 0 22px}
.auth .box h1{font-size:26px}.auth .box > p{color:var(--soft);margin:6px 0 10px}
.auth form{text-align:left}.auth .btn{width:100%;justify-content:center;margin-top:24px}
@media (max-width:860px){.auth{grid-template-columns:1fr}.auth .l{padding:40px 24px}}
CSS;

/** iconos de línea (24 × 24) */
function adm_icon(string $n): string
{
    $p = [
        'overview' => '<rect x="3" y="3" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="2"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="2"/>',
        'rules' => '<path d="M4 6h10M4 12h16M4 18h12"/><circle cx="18" cy="6" r="2"/>',
        'test' => '<path d="M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.7 3h10.6A2 2 0 0 0 19 18l-5-9V3"/><path d="M7.5 14h9"/>',
        'log' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'link' => '<path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1"/><path d="M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'x' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'send' => '<path d="M21 3L10 14"/><path d="M21 3l-7 18-4-7-7-4 18-7z"/>',
        'lock' => '<rect x="4" y="10" width="16" height="11" rx="2.5"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3"/>',
        'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'out' => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 16l-4-4 4-4M6 12h10"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
        'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 0 1 4.8.9c0 1.7-2.4 2.3-2.4 3.8"/><path d="M12 17.2h.01"/>',
    ][$n] ?? '';
    return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true">' . $p . '</svg>';
}

function adm_pagina(string $titulo, string $cuerpo): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Strict-Transport-Security: max-age=31536000');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    echo '<!doctype html><html lang="' . adm_lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . adm_e($titulo) . ' · CHASKI</title>'
        . '<link rel="preload" href="/assets/nunito-display-600.woff2" as="font" type="font/woff2" crossorigin><style>' . ADM_CSS . '</style></head><body>'
        . $cuerpo . '</body></html>';
}

function adm_langs(): string
{
    $o = '';
    foreach (['en' => 'EN', 'ru' => 'RU', 'es' => 'ES'] as $k => $v) {
        $o .= $k === adm_lang() ? '<b>' . $v . '</b>' : '<a href="?lang=' . $k . '" hreflang="' . $k . '">' . $v . '</a>';
    }
    return '<nav class="langs" aria-label="Language">' . $o . '</nav>';
}

/** el armazón de las páginas con sesión: menú lateral (con la lista de reglas, que hace scroll si son muchas) + barra con la cuenta */
function adm_shell(string $activa, string $titulo, string $contenido, int $reglaActiva = -1): void
{
    $s = chaski_secretos();
    $reglas = adm_reglas_crudas();
    $item = static fn (string $href, string $key, string $icon, string $label, string $extra = '') =>
        '<a href="' . $href . '"' . ($activa === $key ? ' class="on" aria-current="page"' : '') . '>' . adm_icon($icon) . '<span>' . $label . '</span>' . $extra . '</a>';
    // en el menú, las 10 últimas (las más nuevas arriba); si hay más, «ver todo» lleva a la lista completa (Denis, 30.11.2026)
    $lista = '';
    foreach (array_slice(array_reverse($reglas, true), 0, 10, true) as $i => $r) {
        $on = (bool) ($r['activa'] ?? true);
        $lista .= '<a href="/admin/regla?i=' . $i . '"' . ($i === $reglaActiva ? ' class="on"' : '') . ' title="' . adm_e((string) ($r['nombre'] ?? '')) . '"><span class="dot' . ($on ? ' on' : '') . '"></span>' . adm_e((string) ($r['nombre'] ?? '—')) . '</a>';
    }
    $user = $s['ig_username'] !== '' ? '@' . $s['ig_username'] : 'Instagram';
    adm_pagina($titulo, '<div class="app"><aside class="side">'
        . '<a class="logo" href="/admin/"><img src="/assets/chaski-mark.webp" alt=""><b>CHASKI</b></a>'
        . '<nav class="nav">'
        . $item('/admin/', 'home', 'overview', t('Overview'))
        . $item('/admin/reglas', 'reglas', 'rules', t('Rules'), '<span class="count">' . count($reglas) . '</span>')
        . ($lista !== '' ? '<div class="rules">' . $lista . (count($reglas) > 10 ? '<a href="/admin/reglas" style="color:var(--accent-light)">' . t('See all') . ' →</a>' : '') . '</div>' : '')
        . $item('/admin/probar', 'probar', 'test', t('Test'))
        . $item('/admin/registro', 'registro', 'log', t('Log'))
        . $item('/admin/conexion', 'conexion', 'link', t('Connect to Meta'))
        . $item('/admin/ayuda', 'ayuda', 'help', t('Help'))
        . '</nav><div class="foot"><span>' . t('Open source · MIT') . '</span>' . adm_langs() . '</div></aside>'
        . '<main class="main"><div class="bar"><h1>' . adm_e($titulo) . '</h1>'
        . '<div class="who"><span>' . adm_e($user) . '<small>' . t('Your rules, your server, your data.') . '</small></span><img src="/assets/chaski-mark.webp" alt=""></div>'
        . '<form method="post" action="/admin/salir">' . adm_csrf() . '<button class="btn ghost sm" title="' . t('Log out') . '">' . adm_icon('out') . '</button></form></div>'
        . adm_aviso() . $contenido . '</main></div>');
}

/** entrada e instalación: dos mitades como el cabinet, sin imagen de fondo */
function adm_auth(string $titulo, string $sub, string $form): void
{
    adm_pagina($titulo, '<main class="auth"><section class="l"><span class="kicker">CHASKI · ' . t('Open source · MIT') . '</span>'
        . '<h2>' . t('Your own comment-to-DM autoresponder for Instagram.') . '</h2><p>' . t('Someone comments a keyword under your post and gets your link in their DM within seconds. On your own server, without a subscription.') . '</p>'
        . '<p style="margin-top:18px"><a class="btn ghost" href="/admin/ayuda">' . adm_icon('help') . t('What you need to know') . '</a></p></section>'
        . '<section class="r"><div class="box"><a class="logo" href="/admin/"><img src="/assets/chaski-mark.webp" alt=""><b>CHASKI</b></a>'
        . '<h1>' . adm_e($titulo) . '</h1><p>' . $sub . '</p>' . $form . '<div class="row" style="justify-content:center;margin-top:22px">' . adm_langs() . '</div></div></section></main>');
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
    return '<p class="note' . ($err ? ' err' : '') . '">' . adm_e((string) $txt) . '</p>';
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

/** clase de un resultado del registro (acepta también las etiquetas antiguas en español) */
function adm_tipo(string $r): string
{
    return ['sent' => 'ok', 'enviado' => 'ok', 'asked to follow' => 'warn', 'pidió seguir' => 'warn'][$r] ?? 'err';
}

function adm_badge(string $r): string
{
    $k = adm_tipo($r);
    return '<span class="badge ' . $k . '">' . adm_e(['ok' => t('sent'), 'warn' => t('asked to follow'), 'err' => t('error')][$k]) . '</span>';
}

/** filas de la tabla del registro */
function adm_tabla(array $filas): string
{
    if ($filas === []) {
        return '<p style="margin:6px 12px 12px;color:var(--soft)">' . t('No deliveries yet.') . '</p>';
    }
    $h = '<table><tr><th>' . t('Date') . ' (UTC)</th><th>' . t('Rule') . '</th><th>' . t('Keyword') . '</th><th>' . t('User') . '</th><th>' . t('Result') . '</th></tr>';
    foreach ($filas as $f) {
        $u = (string) $f['usuario'];
        $h .= '<tr><td>' . adm_e(substr((string) $f['fecha'], 5, 11)) . '</td><td>' . adm_e($f['regla']) . '</td><td><span class="chip">' . adm_e($f['palabra']) . '</span></td>'
            . '<td>' . ($u !== '' ? '<a href="https://www.instagram.com/' . adm_e(ltrim($u, '@')) . '/" target="_blank" rel="noopener">' . adm_e($u) . '</a>' : '—') . '</td>'
            . '<td>' . adm_badge((string) $f['resultado']) . ($f['detalle'] !== '' ? '<small class="d">' . adm_e($f['detalle']) . '</small>' : '') . '</td></tr>';
    }
    return $h . '</table>';
}

/** tarjeta de estado: icono redondo de color, título, texto y lo que haga falta debajo */
function adm_estado(string $tipo, string $icono, string $titulo, string $texto, string $extra = ''): string
{
    return '<section class="card st ' . $tipo . '"><div class="ico">' . adm_icon($icono) . '</div><div><h3>' . $titulo . '</h3><p>' . $texto . '</p>' . $extra . '</div></section>';
}

/** «Помощь»: antes de empezar, el minicurso en 5 pasos y el glosario (help.php, el mismo texto que GLOSSARY.md) */
function adm_ayuda(): string
{
    $h = require __DIR__ . '/help.php';
    $l = adm_lang();
    $pasos = '';
    foreach ($h['course']['steps'] as $s) {
        $pasos .= '<li>' . adm_e($s[$l]) . '</li>';
    }
    $glos = '';
    foreach ($h['glossary'] as $g) {
        $glos .= '<div class="card"><h3>' . adm_e($g['term'][$l]) . '</h3><p>' . adm_e($g['def'][$l]) . '</p></div>';
    }
    return '<div class="stack">' . adm_estado('warn', 'help', adm_e($h['before']['title'][$l]), adm_e($h['before']['text'][$l]),
            '<div class="row"><a class="btn" href="https://github.com/espinozaru/chaski/blob/main/AI_SETUP_PROMPT.md" target="_blank" rel="noopener">' . t('AI setup prompt') . ' ↗</a></div>')
        . '<section class="card"><h3 class="accent">' . adm_e($h['course']['title'][$l]) . '</h3><ol class="steps">' . $pasos . '</ol></section>'
        . '<div><div class="head"><h2>' . t('Glossary') . '</h2></div><div class="gloss">' . $glos . '</div></div></div>';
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
        adm_auth('CHASKI', t('The page expired.'), '<a class="btn" href="/admin/">' . t('Open it again') . ' ' . adm_icon('arrow') . '</a>');
        return;
    }

    // ---------- Help: open to everyone, also before installing or logging in ----------
    if ($ruta === '/admin/ayuda' && $metodo === 'GET') {
        if (!empty($_SESSION['dentro']) && $s['admin_hash'] !== '') {
            adm_shell('ayuda', t('Help'), adm_ayuda());
        } else {
            adm_pagina(t('Help'), '<main class="main" style="max-width:1100px;margin:0 auto"><div class="bar"><a class="logo" href="/admin/" style="padding:0"><img src="/assets/chaski-mark.webp" alt=""><b>CHASKI</b></a>'
                . '<h1 style="margin-left:18px">' . t('Help') . '</h1>' . adm_langs() . '</div>' . adm_ayuda() . '<a class="btn ghost" href="/admin/">← CHASKI</a></main>');
        }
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
            } elseif ($s['app_secret'] !== '' && !(hash_equals($s['app_id'], $appId) && hash_equals($s['app_secret'], $secret))) {
                // Already configured (e.g. set up by hand): only the owner of THIS app may set the panel password, never someone with another app.
                adm_intentos(true);
                $error = t('This server is already connected to another Meta app. Use its App ID and App Secret.');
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
        adm_auth(t('Install CHASKI'), t('Paste your Meta app data and choose a password for this panel. CHASKI checks the App Secret with Meta before saving.'),
            ($error !== '' ? '<p class="note err">' . adm_e($error) . '</p>' : '')
            . '<form method="post" action="/admin/instalar">' . adm_csrf()
            . '<label class="f" for="app_id">' . t('App ID') . '<small>' . t('developers.facebook.com → your app → App settings → Basic') . '</small></label><div class="field">' . adm_icon('key') . '<input type="text" id="app_id" name="app_id" inputmode="numeric" required></div>'
            . '<label class="f" for="app_secret">' . t('App Secret') . '</label><div class="field">' . adm_icon('lock') . '<input type="password" id="app_secret" name="app_secret" autocomplete="off" required></div>'
            . '<label class="f" for="clave">' . t('Panel password (min. 12 characters)') . '</label><div class="field">' . adm_icon('lock') . '<input type="password" id="clave" name="clave" autocomplete="new-password" minlength="12" required></div>'
            . '<label class="f" for="clave2">' . t('Repeat the password') . '</label><div class="field">' . adm_icon('lock') . '<input type="password" id="clave2" name="clave2" autocomplete="new-password" minlength="12" required></div>'
            . '<button class="btn">' . t('Install') . ' ' . adm_icon('arrow') . '</button></form>');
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
        adm_auth(t('Log in'), t('Your rules, your server, your data.'),
            ($error !== '' ? '<p class="note err">' . adm_e($error) . '</p>' : '')
            . '<form method="post" action="/admin/entrar">' . adm_csrf()
            . '<label class="f" for="clave">' . t('Password') . '</label><div class="field">' . adm_icon('lock') . '<input type="password" id="clave" name="clave" autocomplete="current-password" required autofocus></div>'
            . '<button class="btn">' . t('Log in') . ' ' . adm_icon('arrow') . '</button></form>');
        return;
    }

    // ---------- Actions ----------
    if ($metodo === 'POST') {
        $reglas = adm_reglas_crudas();
        $i = isset($_POST['i']) && ctype_digit((string) $_POST['i']) ? (int) $_POST['i'] : -1;
        $back = in_array((string) ($_POST['back'] ?? ''), ['/admin/', '/admin/reglas'], true) ? (string) $_POST['back'] : '/admin/reglas';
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
                    $msg .= ' · ' . t('Page subscribed to the app') . ': ' . ($sub['ok'] ? t('yes') : $sub['error']);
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
                    adm_volver(implode(' ', $errores), true, '/admin/regla' . ($i >= 0 ? '?i=' . $i : ''));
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
                adm_volver(t('Rule saved.') . ' «' . $nueva['nombre'] . '»', false, '/admin/reglas');
            case '/admin/borrar':
                if (isset($reglas[$i])) {
                    array_splice($reglas, $i, 1);
                    adm_guardar_reglas($reglas);
                    adm_volver(t('Rule deleted (a copy stays in the history).'), false, '/admin/reglas');
                }
                adm_volver('', false, '/admin/reglas');
            case '/admin/onoff':
                if (isset($reglas[$i])) {
                    $reglas[$i]['activa'] = !($reglas[$i]['activa'] ?? true);
                    adm_guardar_reglas($reglas);
                }
                adm_volver('', false, $back);
        }
        adm_volver();
    }

    $db = chaski_db();
    $reglas = adm_reglas_crudas();
    $estado = chaski_estado();
    $conectado = $s['page_token'] !== '';
    $verificado = !empty($estado['verificado']);

    // tarjeta de una regla (portada y lista de reglas)
    $tarjeta = static function (int $i, array $r, string $back): string {
        $on = (bool) ($r['activa'] ?? true);
        $post = implode(', ', (array) ($r['post'] ?? ''));
        $codigo = chaski_codigo_post($post);
        $chips = '';
        foreach (array_slice((array) ($r['palabras'] ?? []), 0, 10) as $p) {
            $chips .= '<span class="chip">' . adm_e((string) $p) . '</span>';
        }
        return '<article class="card rule' . ($on ? '' : ' off') . '"><div class="top"><h3>' . adm_e((string) ($r['nombre'] ?? '—')) . '</h3>'
            . '<form method="post" action="/admin/onoff">' . adm_csrf() . '<input type="hidden" name="i" value="' . $i . '"><input type="hidden" name="back" value="' . $back . '">'
            . '<button class="switch' . ($on ? ' on' : '') . '" aria-label="' . ($on ? t('Turn off') : t('Turn on')) . '"><i></i></button></form></div>'
            . '<div class="chips">' . $chips . '</div>'
            . '<div class="msg">' . adm_e(trim((string) ($r['mensaje'] ?? '') . ' ' . (string) ($r['enlace'] ?? ''))) . '</div>'
            . '<div class="meta"><span>' . t('Post') . ': ' . ($codigo !== '' ? '<a href="https://www.instagram.com/p/' . adm_e($codigo) . '/" target="_blank" rel="noopener">' . adm_e($codigo) . ' ↗</a>' : adm_e($post)) . '</span>'
            . '<span>' . t('Public replies') . ': ' . count((array) ($r['respuesta_publica'] ?? [])) . '</span>' . (!empty($r['exige_seguir']) ? '<span class="chip ruby">' . t('Followers only') . '</span>' : '')
            . '<a class="btn ghost sm" style="margin-left:auto" href="/admin/regla?i=' . $i . '">' . t('Edit') . '</a></div></article>';
    };

    // ---------- Connection ----------
    if ($ruta === '/admin/conexion') {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'your-domain');
        $html = '';
        if (str_starts_with(realpath(CHASKI_APP) ?: '', (realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '/nonexistent')) ?: '/nonexistent') . '/')) {
            $html .= '<p class="note err">' . t('Warning: chaski-app is inside the public folder. On nginx it may be downloadable. Move it next to the public folder.') . '</p>';
        }
        $wh = '<div class="sub"><div class="card"><span class="kicker">' . t('Callback URL') . '</span><div class="code" style="margin-top:8px">https://' . adm_e($host) . '/webhook/</div></div>'
            . '<div class="card"><span class="kicker">' . t('Verify token') . '</span><div class="code" style="margin-top:8px">' . adm_e($s['verify_token']) . '</div></div></div>'
            . '<div class="meta"><span class="badge ' . ($verificado ? 'ok' : 'err') . '">' . ($verificado ? t('Verified by Meta') . ' · ' . adm_e(adm_fecha($estado['verificado'])) : t('Not verified yet')) . '</span>'
            . '<span class="badge ' . (!empty($estado['ultimo_evento']) ? 'ok' : 'warn') . '">' . t('Last event received') . ': ' . adm_e(adm_fecha($estado['ultimo_evento'] ?? null)) . '</span></div>';
        $html .= '<div class="stack">' . adm_estado('', 'key', '0 · ' . t('Your Meta app'),
            t('CHASKI works only through Meta\'s official API, so you need your own Meta app (free). Create it once; the AI prompt walks you through every screen.'),
            '<div class="row"><a class="btn" href="https://github.com/espinozaru/chaski/blob/main/AI_SETUP_PROMPT.md" target="_blank" rel="noopener">' . t('AI setup prompt') . ' ↗</a>'
            . '<a class="btn ghost" href="https://developers.facebook.com/apps/" target="_blank" rel="noopener">developers.facebook.com ↗</a></div>')
            . adm_estado($verificado ? 'ok' : 'err', $verificado ? 'check' : 'link', '1 · ' . t('Webhook'),
            t('Paste these two values in Meta: your app → Use cases → Instagram → Customize → Webhooks → product «Instagram». Then subscribe the fields «comments» and «messages».'), $wh);
        $info = '';
        if ($conectado) {
            $dbg = chaski_api('GET', '/debug_token', ['input_token' => $s['page_token']], null, $s['app_id'] . '|' . $s['app_secret']);
            $info .= '<div class="meta"><span class="badge ok">' . t('Connected') . ': @' . adm_e($s['ig_username']) . '</span>';
            if ($dbg['ok']) {
                $d = $dbg['data']['data'] ?? [];
                $exp = (int) ($d['expires_at'] ?? 0);
                $faltan = array_diff(['instagram_basic', 'instagram_manage_comments', 'instagram_manage_messages', 'pages_manage_metadata', 'pages_read_engagement', 'pages_show_list'], (array) ($d['scopes'] ?? []));
                $info .= '<span class="badge ' . (!empty($d['is_valid']) ? 'ok' : 'err') . '">' . t('Token expires') . ': ' . ($exp === 0 ? t('never') : gmdate('Y-m-d', $exp)) . '</span>'
                    . '<span class="badge ' . ($faltan === [] ? 'ok' : 'err') . '">' . t('Missing permissions') . ': ' . adm_e(implode(', ', $faltan) ?: t('none')) . '</span>';
            } else {
                $info .= '<span class="badge err">' . adm_e($dbg['error']) . '</span>';
            }
            $sub = chaski_api('GET', '/' . chaski_pagina() . '/subscribed_apps');
            $suscrita = false;
            foreach ((array) ($sub['data']['data'] ?? []) as $a) {
                $suscrita = $suscrita || (string) ($a['id'] ?? '') === $s['app_id'];
            }
            $info .= '<span class="badge ' . ($suscrita ? 'ok' : 'err') . '">' . t('Page subscribed to the app') . ': ' . ($suscrita ? t('yes') : t('no')) . '</span></div>';
            if (!$suscrita) {
                $info .= '<form method="post" action="/admin/suscribir">' . adm_csrf() . '<button class="btn sm" style="margin-top:12px">' . t('Subscribe the Page') . '</button></form>';
            }
        }
        $info .= '<form method="post" action="/admin/token">' . adm_csrf()
            . '<label class="f" for="user_token">User token<small>' . t('Paste a User token from the Graph API Explorer (developers.facebook.com/tools/explorer → your app → User Token → add the permissions → Generate Access Token → «Edit settings» → tick your Page and your Instagram). CHASKI turns it into a Page token that does not expire and never shows it.') . '</small></label>'
            . '<input type="password" id="user_token" name="user_token" autocomplete="off" required>'
            . '<label class="f" for="usuario">' . t('Instagram username (optional, if you have several)') . '</label><input type="text" id="usuario" name="usuario" value="' . adm_e($s['ig_username']) . '">'
            . '<button class="btn">' . t('Connect') . ' ' . adm_icon('arrow') . '</button></form>';
        $html .= adm_estado($conectado ? 'ok' : 'err', $conectado ? 'check' : 'key', '2 · ' . t('Instagram account'), $conectado ? '@' . adm_e($s['ig_username']) : t('Not connected'), $info) . '</div>';
        adm_shell('conexion', t('Connect to Meta'), $html);
        return;
    }

    // ---------- Rule editor ----------
    if ($ruta === '/admin/regla') {
        $i = isset($_GET['i']) && ctype_digit((string) $_GET['i']) && isset($reglas[(int) $_GET['i']]) ? (int) $_GET['i'] : -1;
        $r = $i >= 0 ? $reglas[$i] : ['activa' => true, 'respuesta_publica' => [CHASKI_PUBLICA_DEFECTO]];
        $html = '<form method="post" action="/admin/guardar">' . adm_csrf() . '<input type="hidden" name="i" value="' . $i . '"><div class="stack">'
            . '<section class="card"><h3 class="accent">' . t('When someone comments') . '</h3>'
            . '<label class="f" for="nombre">' . t('Name') . '<small>' . t('(only for you)') . '</small></label><input type="text" id="nombre" name="nombre" value="' . adm_e((string) ($r['nombre'] ?? '')) . '">'
            . '<label class="f" for="post">' . t('Post') . '<small>' . t('— link to the post or reel, or "all" for every post') . '</small></label><input type="text" id="post" name="post" required value="' . adm_e(implode(', ', (array) ($r['post'] ?? ''))) . '" placeholder="https://www.instagram.com/p/…/">'
            . '<label class="f" for="palabras">' . t('Keywords') . '<small>' . t('— separated by commas; case, punctuation and emojis do not matter. Add common typos too.') . '</small></label><textarea id="palabras" name="palabras" required style="min-height:70px">' . adm_e(implode(', ', (array) ($r['palabras'] ?? []))) . '</textarea>'
            . '<label class="check"><input type="checkbox" name="exacta"' . (!empty($r['exacta']) ? ' checked' : '') . '><span>' . t('Only when the comment is exactly the keyword (otherwise containing it is enough)') . '</span></label>'
            . '<label class="check"><input type="checkbox" name="activa"' . (($r['activa'] ?? true) ? ' checked' : '') . '><span>' . t('Active') . '</span></label></section>'
            . '<section class="card"><h3 class="accent">' . t('CHASKI answers') . '</h3>'
            . '<label class="f" for="mensaje">' . t('Private message') . '</label><textarea id="mensaje" name="mensaje">' . adm_e((string) ($r['mensaje'] ?? '')) . '</textarea>'
            . '<label class="f" for="enlace">' . t('Link') . '<small>' . t('— goes under the message') . '</small></label><input type="url" id="enlace" name="enlace" value="' . adm_e((string) ($r['enlace'] ?? '')) . '" placeholder="https://">'
            . '<label class="f" for="publicas">' . t('Public replies') . '<small>' . t('— one per line, CHASKI picks one at random. Empty = no public reply') . '</small></label><textarea id="publicas" name="publicas" style="min-height:130px">' . adm_e(implode("\n", (array) ($r['respuesta_publica'] ?? []))) . '</textarea></section>'
            . '<section class="card"><label class="check" style="margin-top:0"><input type="checkbox" name="exige_seguir"' . (!empty($r['exige_seguir']) ? ' checked' : '') . '><span><b>' . t('Followers only') . '</b><br><span style="color:var(--muted)">' . t('— asks to follow and send the keyword by DM, then checks (Meta does not allow checking before they message you)') . '</span></span></label>'
            . '<label class="f" for="mensaje_seguir">' . t('Message asking to follow') . '<small>' . t('{PALABRA} = the keyword, {cuenta} = your username') . '</small></label><textarea id="mensaje_seguir" name="mensaje_seguir" placeholder="' . adm_e(CHASKI_SEGUIR_DEFECTO) . '">' . adm_e((string) ($r['mensaje_seguir'] ?? '')) . '</textarea>'
            . '<label class="f" for="mensaje_no_sigue">' . t('Message when they still do not follow') . '</label><textarea id="mensaje_no_sigue" name="mensaje_no_sigue" placeholder="' . adm_e(CHASKI_NO_SIGUE_DEFECTO) . '">' . adm_e((string) ($r['mensaje_no_sigue'] ?? '')) . '</textarea></section>'
            . '</div><div class="row"><button class="btn">' . t('Save') . '</button><a class="btn ghost" href="/admin/reglas">' . t('Cancel') . '</a></div></form>';
        if ($i >= 0) {
            $html .= '<form method="post" action="/admin/borrar" style="margin-top:30px">' . adm_csrf() . '<input type="hidden" name="i" value="' . $i . '"><button class="btn danger sm">' . t('Delete this rule') . '</button></form>';
        }
        adm_shell('reglas', $i >= 0 ? t('Edit rule') : t('New rule'), $html, $i);
        return;
    }

    // ---------- Rules (with search: ready for many) ----------
    if ($ruta === '/admin/reglas') {
        $q = trim((string) ($_GET['q'] ?? ''));
        $html = '<div class="head"><form method="get" action="/admin/reglas" class="row" style="flex:1;max-width:520px"><div class="field" style="flex:1">' . adm_icon('search')
            . '<input type="search" name="q" value="' . adm_e($q) . '" placeholder="' . adm_e(t('Search rules')) . '"></div></form>'
            . '<a class="btn" style="margin-top:0" href="/admin/regla">' . adm_icon('plus') . t('New rule') . '</a></div><div class="stack">';
        // las más nuevas primero, en páginas de 20 (Denis, 30.11.2026)
        $hits = [];
        foreach (array_reverse($reglas, true) as $i => $r) {
            if ($q === '' || str_contains(chaski_norm(($r['nombre'] ?? '') . ' ' . implode(' ', (array) ($r['palabras'] ?? []))), chaski_norm($q))) {
                $hits[$i] = $r;
            }
        }
        $por = 20;
        $pags = max(1, (int) ceil(count($hits) / $por));
        $pag = min($pags, max(1, (int) ($_GET['p'] ?? 1)));
        foreach (array_slice($hits, ($pag - 1) * $por, $por, true) as $i => $r) {
            $html .= $tarjeta($i, $r, '/admin/reglas');
        }
        if ($hits === []) {
            $html .= '<div class="card"><p style="margin:0">' . t('No rules yet.') . '</p></div>';
        }
        $link = static fn (int $p) => '/admin/reglas?' . http_build_query(array_filter(['q' => $q, 'p' => $p > 1 ? $p : null]));
        $html .= '</div>' . ($pags > 1 ? '<div class="pager"><span>' . count($hits) . ' · ' . t('Page') . ' ' . $pag . ' / ' . $pags . '</span><span class="row">'
            . ($pag > 1 ? '<a class="btn ghost sm" href="' . adm_e($link($pag - 1)) . '">← ' . t('Previous') . '</a>' : '')
            . ($pag < $pags ? '<a class="btn ghost sm" href="' . adm_e($link($pag + 1)) . '">' . t('Next') . ' →</a>' : '') . '</span></div>' : '');
        adm_shell('reglas', t('Rules'), $html);
        return;
    }

    // ---------- Test ----------
    if ($ruta === '/admin/probar') {
        $texto = (string) ($_GET['probar'] ?? '');
        $html = '<div class="card"><span class="kicker">' . t('Nothing is sent') . '</span><form method="get" action="/admin/probar" class="row" style="margin-top:12px">'
            . '<input type="text" name="probar" value="' . adm_e($texto) . '" placeholder="' . adm_e(t('Type a comment, e.g. "guide pls!"')) . '" style="flex:1;min-width:220px"><button class="btn" style="margin-top:0">' . t('Test') . '</button></form></div>';
        if ($texto !== '') {
            $hit = null;
            foreach (chaski_reglas() as $r) {
                if ($r['activa'] && ($p = chaski_coincide($texto, $r['palabras'], $r['exacta'])) !== null) {
                    $hit = [$r, $p];
                    break;
                }
            }
            if ($hit === null) {
                $html .= '<div style="margin-top:18px">' . adm_estado('err', 'x', t('No active rule matches this text.'), adm_e($texto)) . '</div>';
            } else {
                [$r, $p] = $hit;
                $priv = $r['exige_seguir'] ? chaski_plantilla($r['mensaje_seguir'], $p) : chaski_con_enlace($r);
                $pubs = '';
                foreach ($r['respuesta_publica'] as $v) {
                    $pubs .= '<span class="chip">' . adm_e(chaski_plantilla($v, $p)) . '</span>';
                }
                $html .= '<div style="margin-top:18px">' . adm_estado('ok', 'check', t('Matches') . ' «' . adm_e($r['nombre']) . '»', t('with the keyword') . ' «' . adm_e($p) . '»',
                    '<div class="sub"><div class="card"><span class="kicker">' . t('Private message:') . '</span><div class="bubble" style="margin-top:12px">' . adm_e($priv) . '</div></div>'
                    . '<div class="card"><span class="kicker">' . t('Public reply (one at random):') . '</span><div class="chips">' . ($pubs !== '' ? $pubs : '<span class="chip">' . t('— none —') . '</span>') . '</div></div></div>') . '</div>';
            }
        }
        adm_shell('probar', t('Test a comment'), $html);
        return;
    }

    // ---------- Log (filter + pages) ----------
    if ($ruta === '/admin/registro') {
        $filtro = (string) ($_GET['r'] ?? '');
        $grupos = ['ok' => ['sent', 'enviado'], 'warn' => ['asked to follow', 'pidió seguir'], 'err' => ['error']];
        $pag = max(1, (int) ($_GET['p'] ?? 1));
        $por = 50;
        $where = isset($grupos[$filtro]) ? ' WHERE resultado IN (' . implode(',', array_fill(0, count($grupos[$filtro]), '?')) . ')' : '';
        $args = $grupos[$filtro] ?? [];
        $tot = $db->prepare('SELECT COUNT(*) FROM registro' . $where);
        $tot->execute($args);
        $total = (int) $tot->fetchColumn();
        $q = $db->prepare('SELECT * FROM registro' . $where . ' ORDER BY id DESC LIMIT ' . $por . ' OFFSET ' . (($pag - 1) * $por));
        $q->execute($args);
        $tabs = '';
        foreach (['' => t('All'), 'ok' => t('sent'), 'warn' => t('asked to follow'), 'err' => t('error')] as $k => $lbl) {
            $tabs .= '<a href="/admin/registro' . ($k !== '' ? '?r=' . $k : '') . '"' . ($filtro === $k ? ' class="on"' : '') . '>' . $lbl . '</a>';
        }
        $pags = max(1, (int) ceil($total / $por));
        $link = static fn (int $p) => '/admin/registro?' . http_build_query(array_filter(['r' => $filtro, 'p' => $p]));
        $html = '<div class="head"><nav class="tabs">' . $tabs . '</nav><span class="kicker">' . t('(deleted automatically after 90 days)') . '</span></div>'
            . '<div class="card" style="padding:16px 10px 10px">' . adm_tabla($q->fetchAll(PDO::FETCH_ASSOC)) . '</div>'
            . '<div class="pager"><span>' . $total . ' · ' . t('Page') . ' ' . $pag . ' / ' . $pags . '</span><span class="row">'
            . ($pag > 1 ? '<a class="btn ghost sm" href="' . $link($pag - 1) . '">← ' . t('Previous') . '</a>' : '')
            . ($pag < $pags ? '<a class="btn ghost sm" href="' . $link($pag + 1) . '">' . t('Next') . ' →</a>' : '') . '</span></div>';
        adm_shell('registro', t('Latest deliveries'), $html);
        return;
    }

    // ---------- Overview ----------
    $desde = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $cuenta = static function (array $res) use ($db, $desde): int {
        $q = $db->prepare('SELECT COUNT(*) FROM registro WHERE fecha >= ? AND resultado IN (' . implode(',', array_fill(0, count($res), '?')) . ')');
        $q->execute(array_merge([$desde], $res));
        return (int) $q->fetchColumn();
    };
    $activas = count(array_filter($reglas, static fn ($r) => (bool) ($r['activa'] ?? true)));
    $html = '<div class="stack">';
    $html .= ($conectado && $verificado)
        ? adm_estado('ok', 'check', t('CHASKI is working'), '@' . adm_e($s['ig_username']) . ' · ' . t('Verified by Meta') . ' · ' . t('Last event received') . ': ' . adm_e(adm_fecha($estado['ultimo_evento'] ?? null)))
        : adm_estado('err', 'link', t('Left to connect'), $conectado ? t('Not verified yet') : t('Not connected'), '<a class="btn" href="/admin/conexion">' . t('Connection') . ' ' . adm_icon('arrow') . '</a>');
    $html .= '<div class="grid3"><div class="card"><span class="kicker">' . t('Active rules') . '</span><div class="num">' . $activas . '</div></div>'
        . '<div class="card"><span class="kicker">' . t('Sent · 30 days') . '</span><div class="num ok">' . $cuenta(['sent', 'enviado']) . '</div></div>'
        . '<div class="card"><span class="kicker">' . t('Errors · 30 days') . '</span><div class="num err">' . $cuenta(['error']) . '</div></div></div>';
    $html .= '<div><div class="head"><h2>' . t('Rules') . '</h2><a class="btn sm" href="/admin/regla">' . adm_icon('plus') . t('New rule') . '</a></div><div class="stack">';
    foreach (array_slice($reglas, 0, 3, true) as $i => $r) {
        $html .= $tarjeta($i, $r, '/admin/');
    }
    $html .= (count($reglas) > 3 ? '<a class="btn ghost sm" href="/admin/reglas">' . t('All rules') . ' →</a>' : '') . '</div></div>';
    $html .= '<div><div class="head"><h2>' . t('Latest deliveries') . '</h2><a class="btn ghost sm" href="/admin/registro">' . t('All deliveries') . ' →</a></div>'
        . '<div class="card" style="padding:16px 10px 10px">' . adm_tabla($db->query('SELECT * FROM registro ORDER BY id DESC LIMIT 6')->fetchAll(PDO::FETCH_ASSOC)) . '</div></div></div>';
    adm_shell('home', t('Overview'), $html);
}

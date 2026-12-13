<?php
declare(strict_types=1);

/*
 * Prihlásenie cez spoločné prihlásenie (SSO) – pre webový prehľad aj Android aplikáciu.
 *
 *   web:  sso_web.php?target=web                     → po prihlásení  ../web/#sso_code=…
 *   app:  sso_web.php?target=app&challenge=…&device=… → po prihlásení  trasnik://sso?code=…
 *
 * Kód je jednorazový (3 min) a vymení sa za token cez POST /sso/exchange
 * (aplikácia musí poslať aj code_verifier – PKCE, aby kód nemohla zneužiť iná appka).
 */

$config = require __DIR__ . '/config.php';
require __DIR__ . '/lib/sso.php';
require __DIR__ . '/lib/sso_client.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sso = ct_sso_cfg($config);
if (!$sso) {
    http_response_code(404);
    exit('Spoločné prihlásenie nie je na serveri zapnuté.');
}

function ct_pdo(array $c): PDO
{
    static $pdo = null;
    return $pdo ??= new PDO(
        "mysql:host={$c['db_host']};port={$c['db_port']};dbname={$c['db_name']};charset=utf8mb4",
        $c['db_user'], $c['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
}

$script = str_replace('\\', '/', (string)$_SERVER['SCRIPT_NAME']);
$apiDir = rtrim(dirname($script), '/');

SsoClient::init([
    'auth_url'        => (string)$sso['auth_url'],
    'client_id'       => (string)$sso['client_id'],
    'client_secret'   => (string)$sso['client_secret'],
    'callback_url'    => ct_sso_base_url() . $script,
    'session_name'    => 'CT_SSO_SID',
    'cookie_path'     => $apiDir . '/',
    'session_days'    => 1,
    'recheck_minutes' => 0,
    'on_login'        => function (array $s) use ($config, $script): string {
        $req = $_SESSION['ct_sso_req'] ?? null;
        if (!is_array($req)) {
            throw new RuntimeException('Prihlásenie vypršalo, skúste to znova.');
        }
        $pdo = ct_pdo($config);
        $u = ct_sso_local_user($pdo, $s);
        $_SESSION['ct_sso_code'] = ct_sso_create_code($pdo, (int)$u['id'], $req['challenge'], $req['device']);
        return $script . '?done=1';
    },
]);

// 1) návrat zo SSO
if (isset($_GET['sso_token'], $_GET['state'])) {
    SsoClient::handleCallback();
}

// 2) hotovo → odovzdaj kód webu alebo aplikácii
if (isset($_GET['done'])) {
    $req = $_SESSION['ct_sso_req'] ?? null;
    $code = $_SESSION['ct_sso_code'] ?? null;
    unset($_SESSION['ct_sso_req'], $_SESSION['ct_sso_code'], $_SESSION['sso_user']);
    if (!is_array($req) || !$code) {
        header('Location: ' . ct_sso_web_path($sso, $apiDir));
        exit;
    }
    if ($req['target'] === 'app') {
        header('Location: trasnik://sso?code=' . $code);
        // niektoré prehliadače vlastnú schému nepresmerujú automaticky – ponúkni tlačidlo
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<div style="font-family:system-ui;text-align:center;margin-top:4rem">'
            . '<p>Prihlásenie je hotové.</p><p><a href="trasnik://sso?code=' . $code . '" style="font-size:1.2rem">Pokračovať do aplikácie Trasník</a></p></div>';
        exit;
    }
    header('Location: ' . ct_sso_web_path($sso, $apiDir) . '#sso_code=' . $code);
    exit;
}

// 3) začiatok prihlásenia
$target = ($_GET['target'] ?? 'web') === 'app' ? 'app' : 'web';
$challenge = null;
if ($target === 'app') {
    $challenge = (string)($_GET['challenge'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
        http_response_code(400);
        exit('Chýba overovací kód aplikácie.');
    }
}
$_SESSION['ct_sso_req'] = [
    'target'    => $target,
    'challenge' => $challenge,
    'device'    => $target === 'app' ? mb_substr((string)($_GET['device'] ?? 'Android'), 0, 100) : 'Web (SSO)',
];
SsoClient::login($script . '?done=1');

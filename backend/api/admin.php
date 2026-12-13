<?php
declare(strict_types=1);

/*
 * Správa servera Trasníka – aktualizácie z GitHubu (záloha, update, vrátenie).
 * Prístup iba cez spoločné prihlásenie (SSO) s rolou „admin appky“.
 */

$config = require __DIR__ . '/config.php';
require __DIR__ . '/lib/sso.php';
require __DIR__ . '/lib/sso_client.php';
require __DIR__ . '/lib/updater.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$sso = ct_sso_cfg($config);
if (!$sso) {
    http_response_code(404);
    exit('Správa servera vyžaduje spoločné prihlásenie (sekcia sso v config.php).');
}
$script = str_replace('\\', '/', (string)$_SERVER['SCRIPT_NAME']);
SsoClient::init([
    'auth_url'      => (string)$sso['auth_url'],
    'client_id'     => (string)$sso['client_id'],
    'client_secret' => (string)$sso['client_secret'],
    'callback_url'  => ct_sso_base_url() . $script,
    'session_name'  => 'CT_ADMIN_SID',
    'cookie_path'   => rtrim(dirname($script), '/') . '/',
    'session_days'  => 1,
]);
if (isset($_GET['sso_token'], $_GET['state'])) {
    SsoClient::handleCallback();
}
if (isset($_GET['logout'])) {
    SsoClient::logout();
}
$u = SsoClient::requireLogin('admin');

if (empty($_SESSION['ct_admin_csrf'])) {
    $_SESSION['ct_admin_csrf'] = bin2hex(random_bytes(24));
}
$pdo = new PDO(
    "mysql:host={$config['db_host']};port={$config['db_port']};dbname={$config['db_name']};charset=utf8mb4",
    $config['db_user'], $config['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$root = dirname(__DIR__);
$up = new AppUpdater([
    'repo'          => (string)($config['update']['repo'] ?? 'richardgogola12/CarTracking'),
    'github_token'  => (string)($config['update']['github_token'] ?? ''),
    'app_dir'       => $root,
    'pdo'           => $pdo,
    'table_prefix'  => 'CarTracking_',
    'preserve'      => ['api/config.php', 'backups/'],
    'backup_dir'    => $root . '/backups',
    'asset_pattern' => '/^Trasnik-server.*\.zip$/i',
]);
$panel = $up->adminPanel($_SESSION['ct_admin_csrf']);
$h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="sk" data-bs-theme="auto"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Trasník – správa servera</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head><body class="bg-body-tertiary">
<main class="container py-4" style="max-width:52rem">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0">Trasník – správa servera</h1>
    <div class="small"><?= $h($u['name']) ?> · <a href="?logout=1">Odhlásiť</a></div>
  </div>
  <?= $panel ?>
  <p class="small text-body-secondary">Záloha obsahuje súbory servera (bez <code>api/config.php</code>) a tabuľky <code>CarTracking_*</code>. PHP <?= $h(PHP_VERSION) ?></p>
</main>
</body></html>

<?php
declare(strict_types=1);

/**
 * Spoločné prihlásenie (SSO) pre Trasník.
 * API server je klientom SSO: prehliadač aj aplikácia sa prihlásia na SSO,
 * server vydá jednorazový kód a ten sa vymení za bežný token Trasníka (POST /sso/exchange).
 */

function ct_sso_cfg(array $config): ?array
{
    $s = $config['sso'] ?? null;
    if (!is_array($s) || empty($s['auth_url']) || empty($s['client_id']) || empty($s['client_secret'])) {
        return null;
    }
    return $s;
}

/** Doplní stĺpec sso_user_id a tabuľku jednorazových kódov (bez ručnej migrácie). */
function ct_sso_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$pdo->query("SHOW COLUMNS FROM CarTracking_users LIKE 'sso_user_id'")->fetch()) {
        $pdo->exec('ALTER TABLE CarTracking_users ADD COLUMN sso_user_id INT UNSIGNED NULL DEFAULT NULL, ADD UNIQUE KEY uq_ct_users_sso (sso_user_id)');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS CarTracking_sso_codes (
        code_hash  CHAR(64) NOT NULL PRIMARY KEY,
        user_id    INT UNSIGNED NOT NULL,
        challenge  VARCHAR(128) NULL,
        device     VARCHAR(100) NULL,
        expires_at DATETIME NOT NULL,
        used       TINYINT(1) NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/** Lokálny účet pre SSO používateľa: prepojený → rovnaký e-mail → nový. */
function ct_sso_local_user(PDO $pdo, array $s): array
{
    ct_sso_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM CarTracking_users WHERE sso_user_id = ?');
    $st->execute([(int)$s['id']]);
    $u = $st->fetch();
    if (!$u && !empty($s['email'])) {
        $st = $pdo->prepare('SELECT * FROM CarTracking_users WHERE email = ? AND sso_user_id IS NULL');
        $st->execute([strtolower((string)$s['email'])]);
        $u = $st->fetch();
        if ($u) {
            $pdo->prepare('UPDATE CarTracking_users SET sso_user_id = ? WHERE id = ?')->execute([(int)$s['id'], $u['id']]);
        }
    }
    if (!$u) {
        $email = strtolower((string)($s['email'] ?? ''));
        $st = $pdo->prepare('SELECT 1 FROM CarTracking_users WHERE email = ?');
        $st->execute([$email]);
        if ($email === '' || $st->fetch()) {
            $email = preg_replace('/[^a-z0-9._-]/', '', strtolower((string)$s['username'])) . '.sso' . (int)$s['id'] . '@sso.invalid';
        }
        $pdo->prepare('INSERT INTO CarTracking_users (name, email, password_hash, sso_user_id) VALUES (?, ?, ?, ?)')
            ->execute([mb_substr((string)($s['name'] ?: $s['username']), 0, 100), $email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), (int)$s['id']]);
        $st = $pdo->prepare('SELECT * FROM CarTracking_users WHERE id = ?');
        $st->execute([(int)$pdo->lastInsertId()]);
        $u = $st->fetch();
    }
    return $u;
}

function ct_sso_b64u(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function ct_sso_create_code(PDO $pdo, int $userId, ?string $challenge, ?string $device): string
{
    ct_sso_schema($pdo);
    $code = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO CarTracking_sso_codes (code_hash, user_id, challenge, device, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 3 MINUTE))')
        ->execute([hash('sha256', $code), $userId, $challenge, $device ? mb_substr($device, 0, 100) : null]);
    if (random_int(1, 20) === 1) {
        $pdo->exec('DELETE FROM CarTracking_sso_codes WHERE expires_at < NOW() - INTERVAL 1 DAY');
    }
    return $code;
}

/** Overí jednorazový kód (+ PKCE pre aplikáciu) a vráti [user, device] alebo null. */
function ct_sso_redeem(PDO $pdo, string $code, string $verifier): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $code)) return null;
    ct_sso_schema($pdo);
    $pdo->beginTransaction();
    $st = $pdo->prepare('SELECT * FROM CarTracking_sso_codes WHERE code_hash = ? AND used = 0 AND expires_at > NOW() FOR UPDATE');
    $st->execute([hash('sha256', $code)]);
    $row = $st->fetch();
    if ($row) {
        $pdo->prepare('UPDATE CarTracking_sso_codes SET used = 1 WHERE code_hash = ?')->execute([$row['code_hash']]);
    }
    $pdo->commit();
    if (!$row) return null;
    if ($row['challenge'] !== null && !hash_equals($row['challenge'], ct_sso_b64u(hash('sha256', $verifier, true)))) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM CarTracking_users WHERE id = ?');
    $st->execute([(int)$row['user_id']]);
    $u = $st->fetch();
    return $u ? [$u, $row['device']] : null;
}

/** Adresa skriptu v rámci servera (napr. /cartracking/api/sso_web.php). */
function ct_sso_base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', (string)($_SERVER['HTTP_HOST'] ?? '')) ? $_SERVER['HTTP_HOST'] : 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** Cesta k webovému prehľadu (priečinok web vedľa api). */
function ct_sso_web_path(array $sso, string $apiDir): string
{
    if (!empty($sso['web_path'])) return (string)$sso['web_path'];
    return rtrim(dirname(rtrim($apiDir, '/')), '/') . '/web/';
}

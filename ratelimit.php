<?php
// Limitation des tentatives d'authentification, partagée par api.php (api/helpers.php) et index.php
// (auth.php). Auparavant : l'API comptait par REMOTE_ADDR, et le web comptait en SESSION (contournable
// en ne renvoyant pas le cookie).
if (!defined('LOGIN_MAX_ATTEMPTS')) define('LOGIN_MAX_ATTEMPTS', 10); // échecs max par IP sur la fenêtre
if (!defined('LOGIN_WINDOW')) define('LOGIN_WINDOW', 900);            // 15 minutes

/**
 * IP réelle du client.
 *
 * Derrière cloudflared, REMOTE_ADDR vaut la passerelle Docker (172.x) pour TOUT le monde : compter par
 * REMOTE_ADDR revenait à un compteur global, 10 échecs de n'importe qui bloquaient tout le monde.
 * CF-Connecting-IP n'est cru que si la connexion arrive d'une adresse privée/locale (le proxy) : depuis
 * une IP publique, l'en-tête serait forgeable.
 */
function client_ip() {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $fromProxy = !filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if ($fromProxy && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
    return $remote;
}

// $bucket sépare les compteurs : des inscriptions ne doivent pas consommer les essais de connexion.
function rate_limit_key($bucket) {
    return ($bucket === 'login' ? '' : $bucket . ':') . client_ip();
}

// Lecture seule : appelée à chaque requête authentifiée par identifiants (apps), elle ne doit pas écrire.
function check_rate_limit($db, $bucket = 'login') {
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempt_time >= ?");
        $stmt->execute([rate_limit_key($bucket), time() - LOGIN_WINDOW]);
        return (int) $stmt->fetchColumn() < LOGIN_MAX_ATTEMPTS;
    } catch (PDOException $e) {
        return true; // table absente (instance jamais passée par api.php) : rien à compter
    }
}

function record_login_attempt($db, $bucket = 'login') {
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT, attempt_time INTEGER)");
    $db->prepare("DELETE FROM login_attempts WHERE attempt_time < ?")->execute([time() - LOGIN_WINDOW]);
    $db->prepare("INSERT INTO login_attempts (ip, attempt_time) VALUES (?, ?)")->execute([rate_limit_key($bucket), time()]);
}

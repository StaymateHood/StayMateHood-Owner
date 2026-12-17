<?php
/**
 * owner_web/api/bootstrap.php
 * ---------------------------
 * Shared start-up of the owner-web APIs (they live in the owner-web SUBDOMAIN: owner.urneststay.in/api/ ... and /rooms/rooms.php, which loads this file from ../api/).
 *
 *   Database / JWT key : the subdomain's OWN dbconn.php and env.php, one folder above api/ (owner.urneststay.in/dbconn.php).
 *                        They point at the same database as the main API (urneststay_dev), so the web and the apps see
 *                        the same data. Nothing is copied from another site.
 *   Libraries          : none needed. The Bearer token is checked here (HS256, with the same secret_key as the apps), so
 *                        no vendor/ folder is required in the subdomain.
 *   Dues logic         : pending_months_helper.php + rent_history_helper.php in this folder (copies of payments/...).
 *                        Keep them in sync if the pending rules in the main project ever change.
 *
 * Which dbconn.php / env.php is used (first folder that has both):
 *   1. api_root in api/config.php          (only if you want to point at another folder)
 *   2. this folder, if dbconn.php is next to it (files directly in the subdomain root), else the folder above
 *   3. /home/<account>/public_html, /home/<account>/dev.urneststay.in
 *   4. two folders up                           (local XAMPP: htdocs/urnest/owner_web/api -> htdocs/urnest)
 *
 * After it runs: $API_ROOT, $conn (mysqli), $secret_key, get_pending_months() and owner_web_auth_user() are available.
 */
$API_ROOT = null;
$candidates = [];
if (is_file(__DIR__ . '/config.php')) {
    $cfg = include __DIR__ . '/config.php';
    if (is_array($cfg) && !empty($cfg['api_root'])) $candidates[] = rtrim($cfg['api_root'], '/\\');
}
$candidates[] = __DIR__;           // the files sit directly in the subdomain root, next to dbconn.php
$candidates[] = dirname(__DIR__);  // or in a sub-folder of it (e.g. api/)
$acctHome = dirname($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
$candidates[] = $acctHome . '/public_html';
$candidates[] = $acctHome . '/dev.urneststay.in';
$candidates[] = dirname(__DIR__, 2);
foreach ($candidates as $c) {
    if (is_file($c . '/dbconn.php') && is_file($c . '/env.php')) { $API_ROOT = $c; break; }
}
if ($API_ROOT === null) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "dbconn.php / env.php not found. Put the folder that has them in owner_web/api/config.php (api_root)."]);
    exit;
}

include $API_ROOT . '/dbconn.php';
require $API_ROOT . '/env.php';

/* the dues logic: the MAIN site's file (urneststay.in = /home/<account>/public_html/payments/pending_months_helper.php),
   the very file the app uses - so the website and the app always show the same Amount Pending and a fix made there
   reaches the website at once. 'main_site_root' in config.php can point at it; otherwise it is the folder next to this
   site. Only if it cannot be found: this folder's copy, else the API root's payments/. */
$__mainRoot = '';
if (is_file(__DIR__ . '/config.php')) {
    $__cfg = include __DIR__ . '/config.php';
    if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
}
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';
if ($__mainRoot !== '' && is_file($__mainRoot . '/payments/pending_months_helper.php')) {
    require_once $__mainRoot . '/payments/pending_months_helper.php';
    $PENDING_HELPER_USED = 'main site';
} elseif (is_file(__DIR__ . '/pending_months_helper.php')) {
    require_once __DIR__ . '/pending_months_helper.php';
    $PENDING_HELPER_USED = 'website copy';
} else {
    require_once $API_ROOT . '/payments/pending_months_helper.php';
    $PENDING_HELPER_USED = 'api root';
}

if (!function_exists('owner_web_auth_user')) {
    function owner_web_b64url_decode($s) { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

    /* user id (the token's "sub") of a valid Bearer token, or null with the reason in $err */
    function owner_web_auth_user($secret_key, &$err = null)
    {
        $h = function_exists('getallheaders') ? getallheaders() : [];
        $auth = $h['Authorization'] ?? $h['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (!$auth || stripos($auth, 'Bearer ') !== 0) { $err = "Authorization token missing"; return null; }
        $parts = explode('.', trim(substr($auth, 7)));
        if (count($parts) !== 3) { $err = "Token error: Wrong number of segments"; return null; }
        $head = json_decode(owner_web_b64url_decode($parts[0]), true);
        if (!is_array($head) || ($head['alg'] ?? '') !== 'HS256') { $err = "Token error: Unsupported algorithm"; return null; }
        $sig = owner_web_b64url_decode($parts[2]);
        $calc = hash_hmac('sha256', $parts[0] . '.' . $parts[1], (string)$secret_key, true);
        if (!hash_equals($calc, $sig)) { $err = "Token error: Signature verification failed"; return null; }
        $payload = json_decode(owner_web_b64url_decode($parts[1]), true);
        if (!is_array($payload)) { $err = "Token error: Invalid payload"; return null; }
        if (isset($payload['exp']) && (int)$payload['exp'] <= time()) { $err = "Token error: Expired token"; return null; }
        $uid = (int)($payload['sub'] ?? 0);
        if ($uid <= 0) { $err = "Token error: Invalid token"; return null; }
        return $uid;
    }
}

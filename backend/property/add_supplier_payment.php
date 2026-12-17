<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/property/add_supplier_payment.php    Header: Authorization: Bearer <owner jwt>
 * ------------------------------------------------------------------------------------------------------
 * "To pay" of the Water supply page: record a payment to the supplier. It has NO code of its own: it runs the
 * app's file urneststay.in/property/add_supplier_payment.php (same fields, same answer):
 *   POST supplier_id, property_id, amount, payment_method (Cash | UPI) ...
 *
 * Website only: the owner comes from the TOKEN. owner_id is filled in from it (an owner_id sent in the request is
 * replaced), so one owner can never act as another.
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';
$__target = $__mainRoot . '/property/add_supplier_payment.php';
function __wsFail($code, $msg) { http_response_code($code); header('Content-Type: application/json'); echo json_encode(["success" => false, "message" => $msg]); exit; }
if ($__mainRoot === '' || !is_file($__target) || !is_file($__mainRoot . '/env.php'))
    __wsFail(500, "The app's property/add_supplier_payment.php was not found - set main_site_root in backend/config.php");

/* the owner = the token's user (HS256, the app's secret key) */
require $__mainRoot . '/env.php';   // $secret_key
$__h = function_exists('getallheaders') ? getallheaders() : [];
$__auth = $__h['Authorization'] ?? $__h['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!$__auth || stripos($__auth, 'Bearer ') !== 0) __wsFail(401, "Authorization token missing");
$__p = explode('.', trim(substr($__auth, 7)));
$__b64 = function ($s) { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); };
if (count($__p) !== 3) __wsFail(401, "Token error: Wrong number of segments");
if (!hash_equals(hash_hmac('sha256', $__p[0] . '.' . $__p[1], (string)$secret_key, true), $__b64($__p[2]))) __wsFail(401, "Token error: Signature verification failed");
$__pl = json_decode($__b64($__p[1]), true);
if (!is_array($__pl) || (isset($__pl['exp']) && (int)$__pl['exp'] <= time())) __wsFail(401, "Token error: Expired token");
$__uid = (int)($__pl['sub'] ?? 0);
if ($__uid <= 0) __wsFail(401, "Token error: Invalid token");
$_GET['owner_id'] = $_POST['owner_id'] = $_REQUEST['owner_id'] = (string)$__uid;

unset($__cfg, $__h, $__auth, $__p, $__pl);
chdir(dirname($__target));   // the app's file loads ../dbconn.php from its own folder
require $__target;

<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/payments/verify_payment.php
 * The Approve / Reject buttons of Verify payments. POST payment_id + status (Completed = approve, Rejected = reject).
 * It has NO code of its own: it runs the app's own file, urneststay.in/payments/verify_payment.php, so the website and the app always
 * behave the same. Same parameters, same answer. 'main_site_root' in ../config.php can point at the main site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';
$__target = $__mainRoot . '/payments/verify_payment.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's payments/verify_payment.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php, ../env.php, ../vendor/ ... from its own folder
require $__target;

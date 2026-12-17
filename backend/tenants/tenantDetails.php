<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/tenants/tenantDetails.php
 * -----------------------------------------------------
 * The tenant panel of the owner website (click a tenant in the Tenants list). It has NO code of its own: it runs the app's
 * own file, urneststay.in/tenants/tenantDetails.php, so the website and the app always show the same tenant details.
 * Same parameters (GET tenant_user_id + booking_id, Authorization: Bearer <token>), same answer.
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . '/tenants/tenantDetails.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's tenants/tenantDetails.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php, ../env.php, ../vendor/ from its own folder
require $__target;

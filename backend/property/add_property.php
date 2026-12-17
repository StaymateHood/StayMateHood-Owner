<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/property/add_property.php
 * -----------------------------------------------------
 * "Add property" of the owner website. It has NO code of its own: it runs the app's own file,
 * urneststay.in/property/add_property.php, so the website and the app create a PG exactly the same way (same fields,
 * same answer, same subscription check) and a fix there is a fix here at once.
 * Photos (PG images, common area, room photos, UPI QR) are saved by that file in urneststay.in/uploads/..., so they open
 * in the app and on the website.
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . '/property/add_property.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's property/add_property.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php, ../vendor/, ../env.php from its own folder
require $__target;

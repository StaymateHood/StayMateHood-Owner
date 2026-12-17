<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/property/add_room.php   (same as backend/rooms/add_room.php - the same path as the app: property/add_room.php)
 * ----------------------------------------------
 * "Add room" of the owner website. It has NO code of its own: it runs the app's own file,
 * urneststay.in/property/add_room.php, so the website and the app add a room exactly the same way (same fields, same answer).
 * That file saves room photos in <document root>/uploads/rooms/ - so the document root is set to the MAIN site's folder
 * first: the photos land on urneststay.in and open in the app and on the website.
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . '/property/add_room.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's property/add_room.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
$_SERVER['DOCUMENT_ROOT'] = $__mainRoot;   // photos -> urneststay.in/uploads/rooms/
chdir(dirname($__target));                 // the app's file loads ../dbconn.php from its own folder
require $__target;

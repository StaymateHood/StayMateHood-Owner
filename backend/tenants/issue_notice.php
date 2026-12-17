<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/tenants/issue_notice.php
 * ----------------------------------------------------
 * Tenant panel -> "Give notice" -> the "Issue notice" pop-up of the owner website. It has NO code of its own: it runs the
 * app's own file, urneststay.in/notice_period/issue_notice.php, so the website and the app issue notices exactly the same way.
 * Same parameters, same answer:
 *   GET  ?booking_id=396                 -> the pop-up's data (tenant, rent due, deposit held, default last date, can_issue)
 *   POST booking_id, last_date, reason, rent_payment, cleanliness, conduct, issue_notes   -> issues the notice
 * Header: Authorization: Bearer <owner jwt>  (the app's file checks the token and that the booking is this owner's).
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . '/notice_period/issue_notice.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's notice_period/issue_notice.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php, ../env.php, ../vendor/ from its own folder
require $__target;

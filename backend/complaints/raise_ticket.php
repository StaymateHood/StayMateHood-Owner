<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/complaints/raise_ticket.php
 * --------------------------------------------------------
 * Raise a complaint (ticket) - the app's own API. It has NO code of its own: it runs the app's file
 * urneststay.in/tickets/raise_ticket.php, so a complaint raised here is saved, numbered and notified to the owner
 * exactly like one raised in the app (same fields, same answer). The photo is saved in urneststay.in/tickets/uploads/.
 *
 * POST form-data, Header: Authorization: Bearer <tenant token>  (the token = who raised it)
 *   property_id, room_id, subject, description, ticket_type (General|Billing|Technical|Maintenance|Other),
 *   priority (Low|Medium|High|Urgent|Normal), attachments (photo, optional)
 *
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . '/tickets/raise_ticket.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's tickets/raise_ticket.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php, ../vendor/, ../env.php, ../notifications/ and saves photos in uploads/ from its own folder
require $__target;

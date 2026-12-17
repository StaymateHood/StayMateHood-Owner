<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/tenants/checkout_tenant.php          Header: Authorization: Bearer <owner jwt>
 * ----------------------------------------------------------------------------------------------------------
 * Tenant panel -> "Checkout" pop-up of the owner website (Step 1 Exit review, Step 2 Settlement). No code of its own -
 * it runs the app's files, so the website and the app check out exactly the same way:
 *
 *   GET  ?booking_id=473   -> the pop-up's data = the app's notice_period/issue_notice.php GET:
 *                              tenant_name, room_number, bed_number, since, rent_per_month, rent_due, deposit_held,
 *                              notice { issued_on, last_date, reason, review { rent_payment, cleanliness, conduct,
 *                              issue_notes, overall_verdict } }  <- pre-fills the Exit review ("Filled from the notice")
 *   POST                   -> the app's property/checkout_tenant.php:
 *                              booking_id (required), checkout_date (YYYY-MM-DD, default today, not future),
 *                              rent_payment, cleanliness, conduct, room_condition, notes (or issue_notes), skip_review=1,
 *                              deposit_refunded, deposit_deducted, deposit_settled, note (checkout note)
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    ? '/property/checkout_tenant.php'          // Checkout
    : '/notice_period/issue_notice.php');      // GET: the pop-up's data
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's file was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php, ../env.php, ../vendor/ from its own folder
require $__target;

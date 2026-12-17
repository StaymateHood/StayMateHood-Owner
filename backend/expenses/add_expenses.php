<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/expenses/add_expenses.php
 * -----------------------------------------------------
 * Add expense - the app's own API. It has NO code of its own: it runs urneststay.in/expenses/add_expenses.php
 * (same fields, same answer). Receipts are saved in urneststay.in/uploads/expenses/, so they open in the app too.
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';

$__target = $__mainRoot . '/expenses/add_expenses.php';
header('Content-Type: application/json');
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "The app's expenses/add_expenses.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);
chdir(dirname($__target));   // the app's file loads ../dbconn.php from its own folder
require $__target;

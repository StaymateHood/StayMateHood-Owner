<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * POST owner.urneststay.in/backend/payments/upload_statement.php      Header: Authorization: Bearer <owner jwt>
 * --------------------------------------------------------------------------------------------------------------
 * The "Upload statement" button of Verify payments. Body = form-data:
 *   property_id   (required)
 *   statement     (required) the bank's account statement export - .csv, .xlsx or .xls (PDF cannot be read reliably)
 *   bank_name     (optional) e.g. "Axis Bank" - shown on the Statement card
 *
 * The money that came in is saved (BANK_STATEMENT_CREDITS, created automatically; a credit already saved from an earlier
 * upload is not saved twice) and every waiting claim is compared with it by its UTR. Nothing is approved here - the owner
 * still approves (or uses "Approve N matched"). Open get_owner_payments.php afterwards for the matched page.
 *
 * Answer: { success, message, statement: { statement_id, bank_name, credits, new_credits, statement_to, statement_to_label },
 *           matched_in_bank, needs_a_look, not_in_statement }
 */
header('Content-Type: application/json');
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]);
});
require_once __DIR__ . '/../bootstrap.php';     // $conn, $secret_key, owner_web_auth_user()
require_once __DIR__ . '/statement_helper.php';
/* PhpSpreadsheet for Excel files: this site's vendor/, else the main site's (urneststay.in) */
$__docRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), "/\\");
$__cfgV = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
$__mainV = (is_array($__cfgV) && !empty($__cfgV['main_site_root'])) ? rtrim($__cfgV['main_site_root'], "/\\") : ($__docRoot !== '' ? dirname($__docRoot) . '/public_html' : '');
foreach ([__DIR__ . '/../vendor/autoload.php', ($__mainV !== '' ? $__mainV . '/vendor/autoload.php' : '')] as $__a) {
    if ($__a !== '' && is_file($__a)) { require_once $__a; break; }
}

function usOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') usOut(["success" => false, "message" => "Use POST with the statement file"], 405);
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) usOut(["success" => false, "message" => $authErr], 401);

$property_id = (int)($_POST['property_id'] ?? 0);
if ($property_id <= 0) usOut(["success" => false, "message" => "property_id is required"], 400);
$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) usOut(["success" => false, "message" => "You are not the owner of this property"], 403);

$f = $_FILES['statement'] ?? ($_FILES['file'] ?? null);
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) usOut(["success" => false, "message" => "Attach the bank statement file as 'statement'"], 400);
if ($f['size'] > 10 * 1024 * 1024) usOut(["success" => false, "message" => "The file is larger than 10 MB"], 400);
$ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
$bank = mb_substr(trim((string)($_POST['bank_name'] ?? '')), 0, 80);

try {
    $parsed = stParse(stReadRows($f['tmp_name'], $ext));
} catch (\Throwable $e) {
    usOut(["success" => false, "code" => "CANNOT_READ", "message" => $e->getMessage()], 400);
}
if (!$parsed['credits']) usOut(["success" => false, "code" => "NO_CREDITS", "message" => "No money coming in was found in this statement (" . $parsed['rows_read'] . " transactions read)"], 400);

stEnsureTables($conn);
$dates = array_column($parsed['credits'], 'txn_at');
$from = min($dates); $to = max($dates);
$cnt = count($parsed['credits']); $fname = mb_substr((string)$f['name'], 0, 255);
$conn->begin_transaction();
try {
    $s = $conn->prepare("INSERT INTO BANK_STATEMENTS (property_id, owner_id, bank_name, file_name, rows_read, credits, statement_from, statement_to) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $s->bind_param("iissiiss", $property_id, $owner_id, $bank, $fname, $parsed['rows_read'], $cnt, $from, $to);
    $s->execute();
    $statement_id = (int)$conn->insert_id;
    $s->close();
    $new = 0;
    $ins = $conn->prepare("INSERT IGNORE INTO BANK_STATEMENT_CREDITS (statement_id, property_id, txn_at, description, ref_no, utr, payer, amount, fingerprint) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($parsed['credits'] as $c) {
        $fp = sha1(substr($c['txn_at'], 0, 10) . '|' . number_format($c['amount'], 2, '.', '') . '|' . $c['ref_no'] . '|' . $c['description']);
        $ins->bind_param("iisssssds", $statement_id, $property_id, $c['txn_at'], $c['description'], $c['ref_no'], $c['utr'], $c['payer'], $c['amount'], $fp);
        $ins->execute();
        if ($ins->affected_rows === 1) $new++;
    }
    $ins->close();
    $u = $conn->prepare("UPDATE BANK_STATEMENTS SET new_credits = ? WHERE statement_id = ?");
    $u->bind_param("ii", $new, $statement_id); $u->execute(); $u->close();
    $conn->commit();
} catch (\Throwable $e) {
    $conn->rollback();
    usOut(["success" => false, "message" => "Could not save the statement: " . $e->getMessage()], 500);
}

/* how the waiting claims compare now */
$byUtr = [];
foreach (stCredits($conn, $property_id) as $c) { if (!empty($c['utr']) && !isset($byUtr[$c['utr']])) $byUtr[$c['utr']] = $c; }
$q = $conn->prepare("SELECT p.amount, p.utr_number FROM PAYMENTS p JOIN BOOKINGS b ON b.booking_id = p.booking_id WHERE b.property_id = ? AND p.payment_status = 'Pending'");
$q->bind_param("i", $property_id); $q->execute();
$matched = 0; $look = 0; $notIn = 0;
foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $p) {
    $u = preg_replace('/\D/', '', (string)$p['utr_number']);
    if ($u === '' || !isset($byUtr[$u])) { $notIn++; continue; }
    if (abs((float)$byUtr[$u]['amount'] - (float)$p['amount']) < 0.01) $matched++; else $look++;
}
$q->close();

usOut([
    "success" => true,
    "message" => "Statement read: " . $cnt . " credit" . ($cnt === 1 ? "" : "s") . " (" . $new . " new)",
    "statement" => [
        "statement_id" => $statement_id, "bank_name" => $bank !== '' ? $bank : null, "file_name" => $fname,
        "transactions_read" => $parsed['rows_read'], "credits" => $cnt, "new_credits" => $new,
        "statement_from" => $from, "statement_to" => $to,
        "statement_to_label" => "statement to " . date('j M, g:i A', strtotime($to)),
    ],
    "matched_in_bank"  => $matched,
    "needs_a_look"     => $look,
    "not_in_statement" => $notIn,
]);

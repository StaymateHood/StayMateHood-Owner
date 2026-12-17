<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET owner.urneststay.in/backend/payments/get_owner_payments.php?property_id=242      Header: Authorization: Bearer <owner jwt>
 * ----------------------------------------------------------------------------------------------------------------
 * The "Verify payments" page of the owner website. It runs the app's own file (urneststay.in/payments/get_owner_payments.php,
 * the only real code) and gives its answer back with the names the page uses:
 *
 *   waiting_for_you         { count, claimed, claimed_label }                       "Waiting for you · 2 · ₹9,900 claimed"
 *   matched_in_bank         { count, note }        \
 *   needs_a_look            { count, note }         >  null counts until a bank statement is uploaded (not built yet)
 *   statement               null                   /
 *   payment_claims[]        { payment_id, tenant, room, submitted ("Yesterday, 8:05 PM"), paid_via, invoice ("Oct 2026"),
 *                             balance, balance_label, claimed, claimed_label, utr, bank_says, match, proof, booking_id, user_id }
 *                             bank_says / match = null until the statement feature exists
 *   credits_nobody_claimed  []                                                       (needs the statement)
 *   recently_decided[]      { payment_id, tenant, amount, amount_label, decision ("Approved"), receipt, claimed, decided_at }
 *
 * Approve / Reject = POST backend/payments/verify_payment.php (payment_id, status, optional approved_amount).
 * 'main_site_root' in ../config.php can point at the main site; otherwise it is the folder next to this site.
 */
$__mainRoot = '';
$__cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
if (is_array($__cfg) && !empty($__cfg['main_site_root'])) $__mainRoot = rtrim($__cfg['main_site_root'], "/\\");
if ($__mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $__mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';
$__target = $__mainRoot . '/payments/get_owner_payments.php';
if ($__mainRoot === '' || !is_file($__target)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "The app's payments/get_owner_payments.php was not found - set main_site_root in backend/config.php"]);
    exit;
}
unset($__cfg);

/* run the app's file and take its answer (an error answer of the app is passed on as it is) */
ob_start();
chdir(dirname($__target));
require $__target;
$__raw = ob_get_clean();
$__j = json_decode($__raw, true);
if (!is_array($__j) || empty($__j['success'])) { echo $__raw; exit; }

if (!function_exists('vpRs')) {
    function vpRs($v) { return "₹" . number_format((float)$v, 0); }
    /* "Today, 4:50 PM" / "Yesterday, 8:05 PM" / "18 Nov, 8:05 PM" */
    function vpWhen($dt)
    {
        if (empty($dt) || ($t = strtotime($dt)) === false) return null;
        $d = date('Y-m-d', $t);
        if ($d === date('Y-m-d'))                          return "Today, " . date('g:i A', $t);
        if ($d === date('Y-m-d', strtotime('-1 day')))     return "Yesterday, " . date('g:i A', $t);
        return date('j M, g:i A', $t);
    }
}

/* ---- the bank statement side (backend/payments/statement_helper.php): uploaded credits, matched to claims by UTR ---- */
require_once __DIR__ . '/statement_helper.php';
$__pid    = (int)($_GET['property_id'] ?? 0);
$__latest = null; $__credits = []; $__byUtr = [];
try {
    $__latest  = stLatest($conn, $__pid);
    $__credits = stCredits($conn, $__pid);
    foreach ($__credits as $c) { if (!empty($c['utr']) && !isset($__byUtr[$c['utr']])) $__byUtr[$c['utr']] = $c; }
} catch (\Throwable $e) { error_log('verify statement: ' . $e->getMessage()); }
/* UTRs already counted (Completed payments of this PG) -> "already paid" / "Already recorded" */
$__doneUtr = [];
try {
    $q = $conn->prepare("SELECT p.payment_id, p.utr_number, p.transaction_id, p.receipt_no, p.amount FROM PAYMENTS p JOIN BOOKINGS b ON b.booking_id = p.booking_id
                         WHERE b.property_id = ? AND p.payment_status = 'Completed'");
    $q->bind_param("i", $__pid); $q->execute();
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        foreach ([$r['utr_number'], $r['transaction_id']] as $k) { $k = preg_replace('/\D/', '', (string)$k); if (strlen($k) === 12) $__doneUtr[$k] = $r; }
    }
    $q->close();
} catch (\Throwable $e) { error_log('verify done utr: ' . $e->getMessage()); }

$claims = []; $__matched = 0; $__look = 0; $__matchedIds = []; $__claimUtrs = [];
foreach (($__j['payments'] ?? []) as $p) {
    $u = preg_replace('/\D/', '', (string)($p['utr_number'] ?? ''));
    if ($u !== '') $__claimUtrs[$u] = true;
    $bank = null; $match = null;
    if ($__latest !== null) {
        $c = $u !== '' ? ($__byUtr[$u] ?? null) : null;
        if ($c) {
            $bank = ["amount" => (float)$c['amount'], "amount_label" => vpRs($c['amount']),
                     "date" => $c['txn_at'], "date_label" => $c['txn_at'] ? date('j M', strtotime($c['txn_at'])) : null, "payer" => $c['payer']];
            if (isset($__doneUtr[$u]) && (int)$__doneUtr[$u]['payment_id'] !== (int)$p['payment_id']) { $match = "Already paid"; $__look++; }
            elseif (abs((float)$c['amount'] - (float)$p['amount']) < 0.01)                              { $match = "Matched in bank"; $__matched++; $__matchedIds[] = (int)$p['payment_id']; }
            else                                                                                          { $match = "Amount differs"; $__look++; }
        } else {
            $match = "Not in statement yet";
        }
    }
    $claims[] = [
        "payment_id"    => (int)$p['payment_id'],
        "tenant"        => $p['tenant_name'] ?? null,
        "room"          => isset($p['room_number']) && $p['room_number'] !== '' ? "Room " . $p['room_number'] : null,
        "submitted"     => vpWhen($p['payment_date'] ?? ($p['created_at'] ?? null)),
        "paid_via"      => $p['payment_method'] ?? null,
        "invoice"       => $p['invoice_month'] ?? null,
        "balance"       => isset($p['invoice_balance']) ? (float)$p['invoice_balance'] : null,
        "balance_label" => isset($p['invoice_balance']) ? "balance " . vpRs($p['invoice_balance']) : null,
        "claimed"       => (float)$p['amount'],
        "claimed_label" => vpRs($p['amount']),
        "utr"           => $p['utr_number'] ?? null,
        "bank_says"     => $bank,    // { amount_label "₹5,800", date_label "25 Oct", payer "DEEPAK NAIR" } - null when not in the statement
        "match"         => $match,   // "Matched in bank" | "Amount differs" | "Already paid" | "Not in statement yet" - null before any statement
        "can_approve_matched" => ($match === "Matched in bank"),
        /* the "Approve ₹2,000?" pop-up (Amount differs): approve only what the bank shows - send approve_amount as
           approved_amount to verify_payment.php; the difference stays pending on the invoice */
        "approve_amount"       => ($match === "Amount differs" && $bank && $bank['amount'] < (float)$p['amount']) ? $bank['amount'] : null,
        "approve_amount_label" => ($match === "Amount differs" && $bank && $bank['amount'] < (float)$p['amount']) ? vpRs($bank['amount']) : null,
        "difference"           => ($match === "Amount differs" && $bank) ? round(abs((float)$p['amount'] - $bank['amount']), 2) : null,
        "difference_label"     => ($match === "Amount differs" && $bank) ? vpRs(abs((float)$p['amount'] - $bank['amount'])) : null,
        "proof"         => !empty($p['payment_proof']) ? $p['payment_proof'] : null,
        "booking_id"    => (int)($p['booking_id'] ?? 0),
        "user_id"       => (int)($p['user_id'] ?? 0),
    ];
}

$decided = [];
foreach (($__j['recently_decided'] ?? []) as $d) {
    $decided[] = [
        "payment_id"   => (int)$d['payment_id'],
        "tenant"       => $d['tenant_name'] ?? null,
        "amount"       => (float)$d['amount'],
        "amount_label" => vpRs($d['amount']),
        "decision"     => $d['decision'],                     // "Approved" | "Rejected"
        "receipt"      => $d['receipt_no'] ?? null,           // "RCPT_11_0061" (approved)
        "claimed"      => isset($d['claimed_amount']) ? (float)$d['claimed_amount'] : (float)$d['amount'],
        "decided_at"   => vpWhen($d['decided_at'] ?? null),
    ];
}

$claimedTotal = (float)($__j['claimed_total'] ?? array_sum(array_column($claims, 'claimed')));

/* the "Statement" card */
$__statement = null;
if ($__latest) {
    $__statement = [
        "statement_id"       => (int)$__latest['statement_id'],
        "credits"            => (int)$__latest['credits'],
        "credits_label"      => (int)$__latest['credits'] . " credit" . ((int)$__latest['credits'] === 1 ? "" : "s"),
        "bank_name"          => $__latest['bank_name'] ?: null,
        "statement_to"       => $__latest['statement_to'],
        "statement_to_label" => $__latest['statement_to'] ? "statement to " . date('j M, g:i A', strtotime($__latest['statement_to'])) : null,
        "uploaded_at"        => $__latest['uploaded_at'],
    ];
}

/* "Credits nobody claimed": money in the bank with no waiting claim against it */
$__unclaimed = [];
foreach ($__credits as $c) {
    $u = (string)($c['utr'] ?? '');
    if ($u !== '' && isset($__claimUtrs[$u])) continue;   // a waiting claim has it - it is in the table above
    if ($u !== '' && isset($__doneUtr[$u])) {
        $state = "Already recorded"; $rcpt = $__doneUtr[$u]['receipt_no'] ?: null;
    } elseif (stLooksNotRent($c['description'])) {
        $state = "Not rent"; $rcpt = null;
    } else {
        $state = "Unclaimed"; $rcpt = null;   // nobody said they paid this - ask around / record it
    }
    $__unclaimed[] = [
        "credit_id"    => (int)$c['credit_id'],
        "description"  => $c['description'],               // "UPI/428149920013/GANESH K/okicici"
        "amount"       => (float)$c['amount'],
        "amount_label" => vpRs($c['amount']),
        "date"         => $c['txn_at'],
        "date_label"   => $c['txn_at'] ? date('j M Y', strtotime($c['txn_at'])) : null,
        "utr"          => $u !== '' ? $u : null,
        "payer"        => $c['payer'],
        "status"       => $state,                          // "Already recorded" | "Not rent" | "Unclaimed"
        "matches"      => $rcpt ? "matches " . $rcpt : null,  // "matches RCPT_10_0034"
    ];
    if (count($__unclaimed) >= 20) break;
}
echo json_encode([
    "success"         => true,
    "waiting_for_you" => ["count" => (int)($__j['awaiting_count'] ?? count($claims)), "claimed" => $claimedTotal, "claimed_label" => vpRs($claimedTotal) . " claimed"],
    "matched_in_bank" => ["count" => $__latest ? $__matched : null],
    "needs_a_look"    => ["count" => $__latest ? $__look : null],
    "statement"       => $__statement,                       // null = no statement uploaded yet
    "approve_matched" => ["count" => count($__matchedIds), "label" => "Approve " . count($__matchedIds) . " matched", "payment_ids" => $__matchedIds],
    "payment_claims"  => $claims,
    "credits_nobody_claimed" => $__unclaimed,
    "recently_decided" => $decided,
    // the "Reason (sent to tenant)" dropdown of the Reject pop-up; send the chosen text as reason to verify_payment.php
    "reject_reasons" => ["Payment not received in bank", "Amount does not match", "Wrong UTR / reference number", "Duplicate claim - already paid", "Paid for a different tenant", "Other"],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

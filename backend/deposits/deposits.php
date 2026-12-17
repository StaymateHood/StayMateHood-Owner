<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/deposits/deposits.php          Header: Authorization: Bearer <owner jwt>
 * ----------------------------------------------------------------------------------------------------
 * The "Security deposits" page of the owner website. Same data and same rule as the app:
 *   agreed    = BOOKINGS.security_deposit
 *   collected = a tenant's first payments fill the deposit:  min(all completed payments, agreed)
 *               (the dashboard's "deposit held" and property/checkout_tenant.php use this rule too)
 *   refunds   = TENANT_CHECKOUTS (saved by the checkout: deposit_held / deposit_refunded / deposit_deducted)
 *
 * GET ?property_id=256 [&tab=held|move_outs|ledger|past] [&month=2026-10] [&format=csv]
 *   cards         held_for_tenants { amount, tenants }, still_to_collect { amount, tenants },
 *                 refunds_coming_up { amount, move_outs, days: 30 }, refunded { amount, month_short, count }
 *   tabs[]        { key, label, count }      Held deposits / Move-outs / Ledger / Past tenants
 *   rows[]        the open tab's table:
 *     held        booking_id, user_id, tenant, initials, room ("102 · B2"), joined_label ("Joined 17 Feb"),
 *                 agreed, collected, balance, progress_pct, status (Fully held | Partial | Not collected), can_collect
 *     move_outs   booking_id, tenant, room, move_out_date, move_out_label, days_left, deposit_held, pending_dues,
 *                 refund_due (held - dues, never below 0), dues_over_deposit
 *     ledger      date, date_label, type (Collected | Refunded | Deducted), tenant, room, amount, method, receipt_no
 *     past        checkout_id, booking_id, tenant, room, checkout_date, deposit_held, refunded, deducted,
 *                 pending_dues, left_with_you, status (Settled | Kept against dues | To return)
 *   collect_options[]   the "Collect deposit" Tenant list: { booking_id, label "Dilip Kumar · Room 102 · ₹6,300 left",
 *                       agreed, collected, balance }
 *   month = the "Refunded · Oct" card and the Ledger filter (default this month for the card, all for the ledger)
 *   format=csv = the Export button (the open tab)
 *
 * POST form-data  "Record deposit" (the Collect deposit pop-up, the row's Collect, the tenant panel's "Collect ₹6,300")
 *   action=collect, booking_id, amount (up to the balance), date (YYYY-MM-DD or dd-mm-yyyy, default today),
 *   method (UPI | Cash | Bank)
 *   -> a completed payment (type "security") with a receipt number; it is a liability, never rent or profit.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user(), get_pending_months()

function dpOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function dpQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function dpInitials($name) {
    $w = preg_split('/\s+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    if (!$w) return '?';
    return mb_strtoupper(mb_substr($w[0], 0, 1) . (count($w) > 1 ? mb_substr($w[count($w) - 1], 0, 1) : ''));
}
function dpRupee($n) { return '₹' . number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2); }
function dpRoom($roomNo, $bed) { return $roomNo === null || $roomNo === '' ? null : $roomNo . ($bed ? ' · B' . (int)$bed : ''); }
/* RCPT_<month>_<4 digits> from RECEIPT_COUNTER - the same numbers every payment API uses */
function dpReceiptNo($conn) {
    $y = (int)date('Y'); $m = (int)date('m');
    $r = dpQ($conn, "SELECT last_number FROM RECEIPT_COUNTER WHERE year = ? AND month = ?", "ii", $y, $m)[0] ?? null;
    if (!$r) {
        $n = 1;
        $st = $conn->prepare("INSERT INTO RECEIPT_COUNTER (year, month, last_number) VALUES (?, ?, ?)");
        $st->bind_param("iii", $y, $m, $n);
    } else {
        $n = (int)$r['last_number'] + 1;
        $st = $conn->prepare("UPDATE RECEIPT_COUNTER SET last_number = ? WHERE year = ? AND month = ?");
        $st->bind_param("iii", $n, $y, $m);
    }
    $st->execute(); $st->close();
    return 'RCPT_' . date('m') . '_' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) dpOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) dpOut(["success" => false, "message" => "property_id is required"], 400);
$prop = dpQ($conn, "SELECT property_id, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) dpOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) dpOut(["success" => false, "message" => "This is not your property"], 403);

$LIVE = "'Approved','Active','Notice Given','Pending Clearance'";

/* every monthly tenant staying now, with what they have paid (completed payments only) */
function dpTenants($conn, $property_id, $LIVE, $booking_id = 0) {
    return dpQ($conn, "
        SELECT b.booking_id, b.user_id, b.start_date, b.rent_per_month, b.security_deposit, b.booking_status,
               b.notice_given_date, b.notice_period_days, b.bed_number, u.name, r.room_number,
               (SELECT IFNULL(SUM(p.amount), 0) FROM PAYMENTS p WHERE p.booking_id = b.booking_id AND p.payment_status = 'Completed') AS paid
        FROM BOOKINGS b
        JOIN USERS u     ON u.user_id = b.user_id
        LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ? AND IFNULL(b.booking_type, 'month') <> 'day'
          AND b.booking_status IN ($LIVE)" . ($booking_id > 0 ? " AND b.booking_id = " . (int)$booking_id : "") . "
        ORDER BY u.name", "i", $property_id);
}
function dpHeldRow($t) {
    $agreed = round((float)$t['security_deposit'], 2);
    $collected = round(min((float)$t['paid'], $agreed), 2);
    $balance = round(max(0, $agreed - $collected), 2);
    return [
        "booking_id"   => (int)$t['booking_id'],
        "user_id"      => (int)$t['user_id'],
        "tenant"       => $t['name'],
        "initials"     => dpInitials($t['name']),
        "room"         => dpRoom($t['room_number'], $t['bed_number']),
        "joined_label" => $t['start_date'] ? 'Joined ' . date('j M', strtotime($t['start_date'])) : null,
        "agreed"       => $agreed,
        "collected"    => $collected,
        "balance"      => $balance,
        "progress_pct" => $agreed > 0 ? (int)floor($collected / $agreed * 100) : 0,
        "status"       => $balance <= 0 ? 'Fully held' : ($collected > 0 ? 'Partial' : 'Not collected'),
        "can_collect"  => $balance > 0,
    ];
}

/* ================= POST: Record deposit ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($in['action'])) {
    if (strtolower(trim((string)$in['action'])) !== 'collect') dpOut(["success" => false, "message" => "action must be collect"], 400);
    $bid = (int)($in['booking_id'] ?? 0);
    if ($bid <= 0) dpOut(["success" => false, "message" => "booking_id is required"], 400);
    $t = dpTenants($conn, $property_id, $LIVE, $bid)[0] ?? null;
    if (!$t) dpOut(["success" => false, "message" => "Tenant not found in this property (or not staying now)"], 404);
    $row = dpHeldRow($t);
    if ($row['agreed'] <= 0) dpOut(["success" => false, "message" => "No security deposit is set for this tenant"], 400);
    if ($row['balance'] <= 0) dpOut(["success" => false, "message" => "Deposit is already fully collected"], 400);

    $amount = isset($in['amount']) && $in['amount'] !== '' ? round((float)$in['amount'], 2) : $row['balance'];
    if ($amount <= 0) dpOut(["success" => false, "message" => "Amount must be more than 0"], 400);
    if ($amount > $row['balance'] + 0.001)
        dpOut(["success" => false, "message" => "Only " . dpRupee($row['balance']) . " of the deposit is left to collect", "balance" => $row['balance']], 400);

    $d = trim((string)($in['date'] ?? ''));
    if ($d === '') $d = date('Y-m-d');
    $ts = strtotime(str_replace('/', '-', $d));
    if ($ts === false) dpOut(["success" => false, "message" => "date must be like 2026-10-25"], 400);
    $d = date('Y-m-d', $ts);
    if ($d > date('Y-m-d')) dpOut(["success" => false, "message" => "date cannot be in the future"], 400);
    $payDate = $d . ' ' . ($d === date('Y-m-d') ? date('H:i:s') : '12:00:00');

    $mIn = strtolower(trim((string)($in['method'] ?? 'cash')));
    $methods = ['upi' => 'upi', 'cash' => 'cash', 'bank' => 'bank'];
    if (!isset($methods[$mIn])) dpOut(["success" => false, "message" => "method must be UPI, Cash or Bank"], 400);
    $method = $methods[$mIn];

    $receipt = dpReceiptNo($conn);
    $txn = 'DEP_' . strtoupper(substr(bin2hex(random_bytes(7)), 0, 13));
    $uid = (int)$t['user_id'];
    $st = $conn->prepare("INSERT INTO PAYMENTS (user_id, booking_id, payment_type, amount, payment_status, transaction_id, payment_method,
                                                currency, payment_date, receipt_no, created_at, updated_at)
                          VALUES (?, ?, 'security', ?, 'Completed', ?, ?, 'INR', ?, ?, NOW(), NOW())");
    $st->bind_param("iidssss", $uid, $bid, $amount, $txn, $method, $payDate, $receipt);
    if (!$st->execute()) dpOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
    $pid = (int)$conn->insert_id;
    $st->close();

    $after = dpHeldRow(dpTenants($conn, $property_id, $LIVE, $bid)[0]);
    dpOut(["success" => true, "message" => "Deposit recorded", "payment_id" => $pid, "receipt_no" => $receipt,
           "amount" => $amount, "method" => $method, "date" => $d, "tenant" => $after]);
}

/* ================= GET: the page ================= */
$tab = strtolower(trim((string)($in['tab'] ?? 'held')));
if (!in_array($tab, ['held', 'move_outs', 'ledger', 'past'], true))
    dpOut(["success" => false, "message" => "tab must be one of: held, move_outs, ledger, past"], 400);
$month = trim((string)($in['month'] ?? ''));
if ($month !== '' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) dpOut(["success" => false, "message" => "month must be like 2026-10"], 400);
$cardMonth = $month !== '' ? $month : date('Y-m');

$tenants = dpTenants($conn, $property_id, $LIVE);

/* Held deposits */
$held = [];
foreach ($tenants as $t) if ((float)$t['security_deposit'] > 0) $held[] = dpHeldRow($t);
$statusRank = ['Not collected' => 0, 'Partial' => 1, 'Fully held' => 2];
usort($held, function ($a, $b) use ($statusRank) { return ($statusRank[$a['status']] <=> $statusRank[$b['status']]) ?: strcasecmp($a['tenant'], $b['tenant']); });

/* Move-outs in the next 30 days: an approved notice (its last day), or a booking marked Notice Given */
$today = date('Y-m-d'); $until = date('Y-m-d', strtotime('+30 days'));
$moveOuts = [];
$hasNotices = ($r = $conn->query("SHOW TABLES LIKE 'notices'")) && $r->num_rows > 0;
foreach ($tenants as $t) {
    $last = null;
    if ($hasNotices) {
        $n = dpQ($conn, "SELECT expected_vacate_date, confirmed_last_date FROM notices WHERE booking_id = ? AND status = 'Approved' ORDER BY notice_id DESC LIMIT 1",
                 "i", (int)$t['booking_id'])[0] ?? null;
        if ($n) $last = $n['confirmed_last_date'] ?: $n['expected_vacate_date'];
    }
    if (!$last && $t['booking_status'] === 'Notice Given' && $t['notice_given_date'] && (int)$t['notice_period_days'] > 0)
        $last = date('Y-m-d', strtotime($t['notice_given_date'] . ' + ' . (int)$t['notice_period_days'] . ' days'));
    if (!$last || $last > $until) continue;
    $heldAmt = round(min((float)$t['paid'], (float)$t['security_deposit']), 2);
    $dues = 0.0;
    foreach (get_pending_months($conn, (int)$t['booking_id'], (float)$t['rent_per_month'], (float)$t['security_deposit'], $t['start_date']) as $pm)
        if ($pm['period_start'] <= $today) $dues += (float)$pm['pending'];
    $dues = round($dues, 2);
    $days = (int)floor((strtotime($last) - strtotime($today)) / 86400);
    $moveOuts[] = [
        "booking_id"       => (int)$t['booking_id'],
        "user_id"          => (int)$t['user_id'],
        "tenant"           => $t['name'],
        "initials"         => dpInitials($t['name']),
        "room"             => dpRoom($t['room_number'], $t['bed_number']),
        "move_out_date"    => $last,
        "move_out_label"   => date('j M', strtotime($last)),
        "days_left"        => $days,                                // below 0 = the last day has passed, checkout not done yet
        "deposit_held"     => $heldAmt,
        "pending_dues"     => $dues,                                // rent due till today
        "refund_due"       => round(max(0, $heldAmt - $dues), 2),   // what to give back at checkout
        "dues_over_deposit"=> round(max(0, $dues - $heldAmt), 2),   // dues the deposit does not cover
    ];
}
usort($moveOuts, function ($a, $b) { return strcmp($a['move_out_date'], $b['move_out_date']); });

/* Past tenants (checked out) */
$hasCo = ($r = $conn->query("SHOW TABLES LIKE 'TENANT_CHECKOUTS'")) && $r->num_rows > 0;
$past = [];
if ($hasCo) {
    foreach (dpQ($conn, "SELECT c.*, u.name, r.room_number, b.bed_number FROM TENANT_CHECKOUTS c
                           LEFT JOIN USERS u ON u.user_id = c.user_id
                           LEFT JOIN ROOM r ON r.room_id = c.room_id
                           LEFT JOIN BOOKINGS b ON b.booking_id = c.booking_id
                          WHERE c.property_id = ? ORDER BY c.checkout_date DESC, c.checkout_id DESC", "i", $property_id) as $c) {
        $heldAmt = (float)$c['deposit_held']; $ref = (float)$c['deposit_refunded']; $ded = (float)$c['deposit_deducted'];
        $left = round(max(0, $heldAmt - $ref - $ded), 2);
        $past[] = [
            "checkout_id"   => (int)$c['checkout_id'],
            "booking_id"    => (int)$c['booking_id'],
            "tenant"        => $c['name'],
            "initials"      => dpInitials($c['name']),
            "room"          => dpRoom($c['room_number'], $c['bed_number']),
            "checkout_date" => $c['checkout_date'],
            "checkout_label"=> $c['checkout_date'] ? date('j M Y', strtotime($c['checkout_date'])) : null,
            "deposit_held"  => round($heldAmt, 2),
            "refunded"      => round($ref, 2),
            "deducted"      => round($ded, 2),
            "pending_dues"  => round((float)$c['pending_dues'], 2),
            "left_with_you" => $left,                               // held - refunded - deducted
            "status"        => $left <= 0 ? 'Settled' : ((float)$c['pending_dues'] > 0 ? 'Kept against dues' : 'To return'),
        ];
    }
}

/* Ledger: the deposit part of every payment (first payments fill the deposit) + refunds / deductions at checkout */
$ledger = [];
$pays = dpQ($conn, "SELECT p.booking_id, p.amount, p.payment_date, p.payment_method, p.receipt_no, b.security_deposit, b.bed_number,
                           u.name, r.room_number
                      FROM PAYMENTS p
                      JOIN BOOKINGS b  ON b.booking_id = p.booking_id
                      LEFT JOIN USERS u ON u.user_id = b.user_id
                      LEFT JOIN ROOM r  ON r.room_id = b.room_id
                     WHERE b.property_id = ? AND IFNULL(b.booking_type, 'month') <> 'day' AND b.security_deposit > 0
                       AND p.payment_status = 'Completed'
                     ORDER BY p.booking_id, p.payment_date, p.payment_id", "i", $property_id);
$run = [];
foreach ($pays as $p) {
    $bk = (int)$p['booking_id']; $dep = (float)$p['security_deposit'];
    $before = $run[$bk] ?? 0.0; $run[$bk] = $before + (float)$p['amount'];
    $part = min($run[$bk], $dep) - min($before, $dep);
    if ($part <= 0) continue;
    $ledger[] = ["date" => $p['payment_date'], "type" => "Collected", "tenant" => $p['name'], "room" => dpRoom($p['room_number'], $p['bed_number']),
                 "amount" => round($part, 2), "method" => $p['payment_method'], "receipt_no" => $p['receipt_no']];
}
foreach ($past as $c) {
    $when = $c['checkout_date'] . ' 23:59:59';
    if ($c['refunded'] > 0) $ledger[] = ["date" => $when, "type" => "Refunded", "tenant" => $c['tenant'], "room" => $c['room'], "amount" => $c['refunded'], "method" => null, "receipt_no" => null];
    if ($c['deducted'] > 0) $ledger[] = ["date" => $when, "type" => "Deducted", "tenant" => $c['tenant'], "room" => $c['room'], "amount" => $c['deducted'], "method" => null, "receipt_no" => null];
}
usort($ledger, function ($a, $b) { return strcmp($b['date'], $a['date']); });
foreach ($ledger as $i => $l) $ledger[$i]['date_label'] = date('j M Y', strtotime($l['date']));
if ($month !== '') $ledger = array_values(array_filter($ledger, function ($l) use ($month) { return substr($l['date'], 0, 7) === $month; }));

/* cards */
$heldAmt = 0.0; $heldCount = 0; $toCollect = 0.0; $toCollectCount = 0;
foreach ($held as $h) {
    if ($h['collected'] > 0) { $heldAmt += $h['collected']; $heldCount++; }
    if ($h['balance'] > 0) { $toCollect += $h['balance']; $toCollectCount++; }
}
$refundSoon = 0.0; foreach ($moveOuts as $m) $refundSoon += $m['refund_due'];
$refunded = 0.0; $refundedCount = 0;
foreach ($past as $c) if (substr((string)$c['checkout_date'], 0, 7) === $cardMonth && $c['refunded'] > 0) { $refunded += $c['refunded']; $refundedCount++; }

$collectOptions = [];
foreach ($held as $h) if ($h['balance'] > 0)
    $collectOptions[] = ["booking_id" => $h['booking_id'], "label" => $h['tenant'] . ($h['room'] ? ' · Room ' . explode(' · ', $h['room'])[0] : '') . ' · ' . dpRupee($h['balance']) . ' left',
                         "agreed" => $h['agreed'], "collected" => $h['collected'], "balance" => $h['balance']];

$lists = ["held" => $held, "move_outs" => $moveOuts, "ledger" => $ledger, "past" => $past];

/* Export button: the open tab as a .csv file */
if (strtolower((string)($in['format'] ?? '')) === 'csv') {
    $cols = ["held" => ["tenant", "room", "joined_label", "agreed", "collected", "balance", "status"],
             "move_outs" => ["tenant", "room", "move_out_date", "deposit_held", "pending_dues", "refund_due"],
             "ledger" => ["date_label", "type", "tenant", "room", "amount", "method", "receipt_no"],
             "past" => ["tenant", "room", "checkout_date", "deposit_held", "refunded", "deducted", "pending_dues", "left_with_you", "status"]][$tab];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="deposits-' . $tab . '-' . $property_id . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map(function ($c) { return ucwords(str_replace('_', ' ', $c)); }, $cols));
    foreach ($lists[$tab] as $row) fputcsv($out, array_map(function ($c) use ($row) { return $row[$c] ?? ''; }, $cols));
    fclose($out);
    exit;
}

dpOut([
    "success"     => true,
    "property_id" => $property_id,
    "tab"         => $tab,
    "cards" => [
        "held_for_tenants"  => ["amount" => round($heldAmt, 2), "tenants" => $heldCount],
        "still_to_collect"  => ["amount" => round($toCollect, 2), "tenants" => $toCollectCount],
        "refunds_coming_up" => ["amount" => round($refundSoon, 2), "move_outs" => count($moveOuts), "days" => 30],
        "refunded"          => ["amount" => round($refunded, 2), "count" => $refundedCount, "month" => $cardMonth,
                                "month_short" => date('M', strtotime($cardMonth . '-01'))],
    ],
    "tabs" => [
        ["key" => "held",      "label" => "Held deposits", "count" => count($held)],
        ["key" => "move_outs", "label" => "Move-outs",     "count" => count($moveOuts)],
        ["key" => "ledger",    "label" => "Ledger",        "count" => count($ledger)],
        ["key" => "past",      "label" => "Past tenants",  "count" => count($past)],
    ],
    "rows"            => $lists[$tab],
    "collect_options" => $collectOptions,
]);

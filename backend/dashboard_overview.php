<?php require_once __DIR__ . '/cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET or POST owner.urneststay.in/api/dashboard_overview.php?property_id=256      Header: Authorization: Bearer <jwt>
 * ---------------------------------------------------------------------------------------------------
 * Everything the Dashboard page of the owner web shows for ONE property, in one call (read only; no existing API is
 * changed). Only the owner of the property can call it. Optional: month=YYYY-MM (default = this month). The month
 * decides the collected / expenses / profit figures and the chart; pending, outstanding, occupancy and the collection
 * status are always "as of today".
 *
 *   strip                requests / visits / enquiries / verify  (the four chips at the top)
 *   cards                profit, collected, pending, outstanding, expenses, deposits (+ change % vs last month)
 *   chart                last 6 months: rent collected, expenses, profit
 *   occupancy            rooms, beds, occupied / on notice / vacant / reserved, rent still unrealised by empty beds
 *   rent_collection      Paid / Partial / Due soon / Overdue tenants and the collected %
 *   attention            payments to verify, open complaints, booking requests
 *   recent_transactions  the latest rent receipts
 *
 * Rules (the same as the rest of the app): rent collected = rent only (deposit excluded; a tenant's first payments fill
 * the deposit); pending / outstanding come from payments/pending_months_helper.php (get_pending_months).
 * Every section is built on its own: if one fails the others still return and the reason is listed in "errors".
 */
header('Content-Type: application/json');
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]);
});
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(["success" => false, "message" => "Server error: " . $err['message']]);
    }
});

require_once __DIR__ . '/bootstrap.php';   // database ($conn) and JWT key ($secret_key) of the subdomain's dbconn.php / env.php, get_pending_months()

function dbOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }

/* ---- JWT auth ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) dbOut(["success" => false, "message" => $authErr], 401);

$property_id = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? 0);
if ($property_id <= 0) dbOut(["success" => false, "message" => "property_id is required"], 400);

$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) dbOut(["success" => false, "message" => "You are not the owner of this property"], 403);

$errors = [];
$today  = date('Y-m-d');
$monthIn = $_GET['month'] ?? $_POST['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthIn)) $monthIn = date('Y-m');
$monthStart = $monthIn . '-01';
$nextStart  = date('Y-m-01', strtotime($monthStart . ' +1 month'));
$prevStart  = date('Y-m-01', strtotime($monthStart . ' -1 month'));
$LIVE = "'Approved','Active','Notice Given','Pending Clearance'";

/* rent collected between two dates (rent only, deposit excluded - the same formula as amount_collected) */
function dbCollected($conn, $property_id, $from, $to)
{
    $q = $conn->prepare("
        SELECT IFNULL(SUM(
            GREATEST(IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P WHERE P.booking_id = B.booking_id
                              AND P.payment_status = 'Completed' AND P.payment_date < ?), 0) - IFNULL(B.security_deposit, 0), 0)
          - GREATEST(IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P WHERE P.booking_id = B.booking_id
                              AND P.payment_status = 'Completed' AND P.payment_date < ?), 0) - IFNULL(B.security_deposit, 0), 0)
        ), 0)
        FROM BOOKINGS B WHERE B.property_id = ? AND B.booking_status <> 'Cancelled'");
    $q->bind_param("ssi", $to, $from, $property_id);
    $q->execute();
    $q->bind_result($v);
    $q->fetch();
    $q->close();
    return (float)$v;
}
function dbExpenses($conn, $property_id, $from, $to)
{
    $q = $conn->prepare("SELECT IFNULL(SUM(amount), 0), COUNT(*) FROM EXPENSES WHERE property_id = ? AND expense_date >= ? AND expense_date < ?");
    $q->bind_param("iss", $property_id, $from, $to);
    $q->execute();
    $q->bind_result($sum, $cnt);
    $q->fetch();
    $q->close();
    return [(float)$sum, (int)$cnt];
}
function dbChange($cur, $prev)
{
    return ((float)$prev > 0) ? (int)round((($cur - $prev) / $prev) * 100) : null;
}

/* ===== strip ===== */
$strip = null;
try {
    $q = $conn->prepare("SELECT COUNT(*) FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id WHERE b.property_id = ? AND b.booking_status = 'Pending Approval'");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($c_req); $q->fetch(); $q->close();
    $q = $conn->prepare("SELECT COUNT(*) FROM PROPERTY_VISITS WHERE property_id = ? AND status = 'upcoming'");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($c_vis); $q->fetch(); $q->close();
    $q = $conn->prepare("SELECT COUNT(*), IFNULL(SUM(status = 'needs_owner'), 0) FROM inquery_data WHERE property_id = ? AND status <> 'closed'");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($c_enq, $c_enq_owner); $q->fetch(); $q->close();
    $q = $conn->prepare("SELECT COUNT(*) FROM PAYMENTS P JOIN BOOKINGS B ON B.booking_id = P.booking_id WHERE B.property_id = ? AND P.payment_status = 'Pending'");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($c_ver); $q->fetch(); $q->close();
    $strip = ["requests" => (int)$c_req, "visits" => (int)$c_vis, "enquiries" => (int)$c_enq, "enquiries_need_owner" => (int)$c_enq_owner, "verify" => (int)$c_ver];
} catch (Throwable $e) { $errors[] = "strip: " . $e->getMessage(); }

/* ===== per-tenant pending (one pass, used by several cards) ===== */
$tenantsInfo = null;   // paid / partial / due soon / overdue + pending amounts
try {
    $q = $conn->prepare("
        SELECT b.booking_id, b.rent_per_month, b.security_deposit, b.start_date
        FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id
        WHERE b.property_id = ? AND b.booking_status IN ($LIVE) AND IFNULL(b.booking_type, 'month') <> 'day'");
    $q->bind_param("i", $property_id);
    $q->execute();
    $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
    $q->close();

    $ym = $monthIn;
    $t = ["paid" => 0, "partial" => 0, "due_soon" => 0, "overdue" => 0, "tenants" => count($rows),
          "pending_month" => 0.0, "pending_month_tenants" => 0, "arrears" => 0.0, "outstanding" => 0.0, "billed" => 0.0];
    foreach ($rows as $bk) {
        $t["billed"] += (float)$bk['rent_per_month'];
        $pm = get_pending_months($conn, (int)$bk['booking_id'], (float)$bk['rent_per_month'], (float)$bk['security_deposit'], $bk['start_date']);
        $owed = 0.0; $dueNow = false; $dueNowPaid = false; $dueSoon = false; $inMonth = 0.0;
        foreach ($pm as $m) {
            $pend = (float)$m['pending'];
            if ($pend <= 0) continue;
            $owed += $pend;
            if ($m['month'] < $ym) $t["arrears"] += $pend;
            if ($m['month'] === $ym) $inMonth += $pend;
            if ($m['period_start'] <= $today) { $dueNow = true; if ((float)$m['paid'] > 0) $dueNowPaid = true; }
            else $dueSoon = true;
        }
        $t["outstanding"] += $owed;
        $t["pending_month"] += $inMonth;
        if ($inMonth > 0) $t["pending_month_tenants"]++;
        if ($owed <= 0)            $t["paid"]++;
        elseif ($dueNow)           { if ($dueNowPaid) $t["partial"]++; else $t["overdue"]++; }
        elseif ($dueSoon)          $t["due_soon"]++;
    }
    $tenantsInfo = $t;
} catch (Throwable $e) { $errors[] = "tenants: " . $e->getMessage(); }

/* ===== cards ===== */
$cards = null; $collected_now = null;
try {
    $collected_now  = dbCollected($conn, $property_id, $monthStart, $nextStart);
    $collected_prev = dbCollected($conn, $property_id, $prevStart, $monthStart);
    list($exp_now, $exp_cnt)  = dbExpenses($conn, $property_id, $monthStart, $nextStart);
    list($exp_prev, $exp_pcnt) = dbExpenses($conn, $property_id, $prevStart, $monthStart);
    $profit_now = $collected_now - $exp_now; $profit_prev = $collected_prev - $exp_prev;

    // deposits: held = deposit money really paid; still to collect = deposit not yet paid (live tenants)
    $q = $conn->prepare("
        SELECT IFNULL(SUM(LEAST(IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P WHERE P.booking_id = B.booking_id AND P.payment_status = 'Completed'), 0), IFNULL(B.security_deposit, 0))), 0),
               IFNULL(SUM(IFNULL(B.security_deposit, 0)), 0)
        FROM BOOKINGS B WHERE B.property_id = ? AND B.booking_status IN ($LIVE) AND IFNULL(B.booking_type, 'month') <> 'day'");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($dep_held, $dep_total); $q->fetch(); $q->close();

    $billed = $tenantsInfo['billed'] ?? 0;
    $cards = [
        "profit" => ["amount" => (int)round($profit_now), "change_percent" => dbChange($profit_now, $profit_prev), "previous" => (int)round($profit_prev)],
        "collected" => ["amount" => (int)round($collected_now), "change_percent" => dbChange($collected_now, $collected_prev),
                        "billed" => (int)round($billed), "percent_of_billed" => $billed > 0 ? (int)round($collected_now / $billed * 100) : null],
        "pending" => ["amount" => (int)round($tenantsInfo['pending_month'] ?? 0), "tenants" => (int)($tenantsInfo['pending_month_tenants'] ?? 0)],
        // "Total outstanding" card = the Monthly Rent Roll, exactly as in the app (app dashboard: total_outstanding = rent roll):
        // the monthly rent of all current tenants. (The money still owed for all months is "dues_all_months" below.)
        "outstanding" => ["amount" => (int)round($billed), "label" => "Monthly Rent Roll", "tenants" => (int)($tenantsInfo['tenants'] ?? 0),
                          "arrears" => (int)round($tenantsInfo['arrears'] ?? 0)],
        "dues_all_months" => ["amount" => (int)round($tenantsInfo['outstanding'] ?? 0), "arrears" => (int)round($tenantsInfo['arrears'] ?? 0)],
        "expenses" => ["amount" => (int)round($exp_now), "entries" => $exp_cnt, "change_percent" => dbChange($exp_now, $exp_prev)],
        "deposits" => ["held" => (int)round($dep_held), "still_to_collect" => (int)round(max(0, $dep_total - $dep_held))],
        // NEW: the app's "Monthly Rent Roll" card (app dashboard field total_outstanding) = monthly rent of all current
        // tenants. Not the same as "outstanding" above, which is the money still owed for all months.
        "rent_roll" => ["amount" => (int)round($billed), "tenants" => (int)($tenantsInfo['tenants'] ?? 0)],
    ];
} catch (Throwable $e) { $errors[] = "cards: " . $e->getMessage(); }

/* ===== chart: last 6 months ===== */
$chart = [];
try {
    for ($i = 5; $i >= 0; $i--) {
        $ms = date('Y-m-01', strtotime($monthStart . " -$i month"));
        $me = date('Y-m-01', strtotime($ms . ' +1 month'));
        $col = dbCollected($conn, $property_id, $ms, $me);
        list($ex) = dbExpenses($conn, $property_id, $ms, $me);
        $chart[] = ["month" => date('Y-m', strtotime($ms)), "label" => date('M', strtotime($ms)),
                    "rent_collected" => (int)round($col), "expenses" => (int)round($ex), "profit" => (int)round($col - $ex),
                    "is_current" => ($i === 0)];
    }
} catch (Throwable $e) { $errors[] = "chart: " . $e->getMessage(); }

/* ===== occupancy ===== */
$occupancy = null;
try {
    $q = $conn->prepare("SELECT COUNT(*), IFNULL(SUM(capacity), 0), IFNULL(SUM(occupied), 0),
                                IFNULL(SUM(GREATEST(capacity - occupied, 0) * IFNULL(rent_per_bed, 0)), 0)
                         FROM ROOM WHERE property_id = ?");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($rooms, $beds, $occ, $unreal); $q->fetch(); $q->close();
    $q = $conn->prepare("SELECT IFNULL(SUM(booking_status = 'Notice Given'), 0), IFNULL(SUM(booking_status = 'Approved'), 0)
                         FROM BOOKINGS WHERE property_id = ? AND booking_status IN ('Notice Given','Approved')");
    $q->bind_param("i", $property_id); $q->execute(); $q->bind_result($on_notice, $reserved); $q->fetch(); $q->close();
    $beds = (int)$beds; $occ = (int)$occ;
    $occupancy = [
        "rooms" => (int)$rooms, "beds" => $beds, "occupied" => $occ, "on_notice" => (int)$on_notice,
        "vacant" => max(0, $beds - $occ), "reserved" => (int)$reserved,
        "percent" => $beds > 0 ? (int)round($occ / $beds * 100) : 0,
        "unrealised_per_month" => (int)round($unreal),
    ];
} catch (Throwable $e) { $errors[] = "occupancy: " . $e->getMessage(); }

/* ===== rent collection status ===== */
$rent_collection = null;
if ($tenantsInfo !== null && $cards !== null) {
    $tot = $tenantsInfo["tenants"];
    $rent_collection = [
        "month" => $monthIn, "invoices" => $tot,
        "paid" => $tenantsInfo["paid"], "partial" => $tenantsInfo["partial"],
        "due_soon" => $tenantsInfo["due_soon"], "overdue" => $tenantsInfo["overdue"],
        "collected_percent" => $cards["collected"]["percent_of_billed"],
    ];
}

/* ===== attention ===== */
$attention = ["verify_payments" => null, "complaints" => [], "booking_requests" => []];
try {
    $q = $conn->prepare("
        SELECT P.payment_id, P.amount, P.payment_method, u.name
        FROM PAYMENTS P JOIN BOOKINGS B ON B.booking_id = P.booking_id LEFT JOIN USERS u ON u.user_id = P.user_id
        WHERE B.property_id = ? AND P.payment_status = 'Pending' ORDER BY P.payment_date DESC, P.payment_id DESC LIMIT 50");
    $q->bind_param("i", $property_id); $q->execute();
    $res = $q->get_result(); $vp = []; $vsum = 0.0;
    while ($r = $res->fetch_assoc()) { $vp[] = ["payment_id" => (int)$r['payment_id'], "name" => $r['name'], "amount" => (float)$r['amount'], "method" => $r['payment_method']]; $vsum += (float)$r['amount']; }
    $q->close();
    $attention["verify_payments"] = ["count" => count($vp), "amount" => round($vsum, 2), "names" => array_values(array_unique(array_filter(array_column($vp, 'name')))), "payments" => $vp];
} catch (Throwable $e) { $errors[] = "attention.verify: " . $e->getMessage(); }
try {
    $q = $conn->prepare("
        SELECT t.ticket_id, t.subject, t.priority, t.status, t.created_at, r.room_number, DATEDIFF(CURDATE(), DATE(t.created_at)) AS age_days
        FROM TICKETS t LEFT JOIN ROOM r ON r.room_id = t.room_id
        WHERE t.property_id = ? AND t.status IN ('New','Open','Accepted','InProgress')
        ORDER BY FIELD(t.priority, 'Urgent','High','Medium','Normal','Low'), t.created_at ASC LIMIT 20");
    $q->bind_param("i", $property_id); $q->execute();
    $res = $q->get_result();
    while ($r = $res->fetch_assoc()) { $r['ticket_id'] = (int)$r['ticket_id']; $r['age_days'] = (int)$r['age_days']; $attention["complaints"][] = $r; }
    $q->close();
} catch (Throwable $e) { $errors[] = "attention.complaints: " . $e->getMessage(); }
try {
    $q = $conn->prepare("
        SELECT b.booking_id, b.start_date, b.room_type, b.booking_type, u.name, u.phone
        FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id
        WHERE b.property_id = ? AND b.booking_status = 'Pending Approval' ORDER BY b.booking_id DESC LIMIT 20");
    $q->bind_param("i", $property_id); $q->execute();
    $res = $q->get_result();
    while ($r = $res->fetch_assoc()) { $r['booking_id'] = (int)$r['booking_id']; $attention["booking_requests"][] = $r; }
    $q->close();
} catch (Throwable $e) { $errors[] = "attention.booking_requests: " . $e->getMessage(); }

/* ===== recent transactions ===== */
$recent = [];
try {
    $q = $conn->prepare("
        SELECT P.payment_id, P.amount, P.payment_method, P.payment_date, P.receipt_no, P.utr_number, P.transaction_id,
               u.name, r.room_number, b.bed_number
        FROM PAYMENTS P
        JOIN BOOKINGS b ON b.booking_id = P.booking_id
        LEFT JOIN USERS u ON u.user_id = P.user_id
        LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ? AND P.payment_status = 'Completed'
        ORDER BY P.payment_date DESC, P.payment_id DESC LIMIT 10");
    $q->bind_param("i", $property_id); $q->execute();
    $res = $q->get_result();
    while ($r = $res->fetch_assoc()) {
        $method = trim((string)$r['payment_method']);
        $ref = $r['receipt_no'] ?: ($r['utr_number'] ?: ($r['transaction_id'] ?: $method));
        $recent[] = [
            "payment_id" => (int)$r['payment_id'], "tenant" => $r['name'], "room" => $r['room_number'],
            "bed" => $r['bed_number'] !== null ? "B" . (int)$r['bed_number'] : null,
            "date" => $r['payment_date'], "mode" => $method, "reference" => $ref,
            "amount" => (float)$r['amount'], "status" => "Paid",
        ];
    }
    $q->close();
} catch (Throwable $e) { $errors[] = "recent_transactions: " . $e->getMessage(); }

dbOut([
    "success"             => true,
    "property_id"         => $property_id,
    "property_name"       => $prop['name'],
    "month"               => $monthIn,
    "strip"               => $strip,
    "cards"               => $cards,
    "chart"               => $chart,
    "occupancy"           => $occupancy,
    "rent_collection"     => $rent_collection,
    "attention"           => $attention,
    "recent_transactions" => $recent,
    "errors"              => $errors,
    // which dues file this answer used, and whether it has the Fully Paid toggle fix (so a mismatch with the app can be
    // traced in one look): "main site" = urneststay.in/payments/pending_months_helper.php, the app's own file
    "pending_helper" => (function () {
        $file = null;
        foreach (get_included_files() as $f) { if (basename($f) === 'pending_months_helper.php') { $file = $f; break; } }
        return [
            "used"            => $GLOBALS['PENDING_HELPER_USED'] ?? 'website copy (old bootstrap.php)',
            "file"            => $file ? basename(dirname($file)) . '/' . basename($file) : null,
            "has_toggle_fix"  => $file ? (strpos((string)@file_get_contents($file), 'billCap') !== false) : null,
        ];
    })(),
]);

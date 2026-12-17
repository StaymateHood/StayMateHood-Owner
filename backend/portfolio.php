<?php require_once __DIR__ . '/cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET or POST owner.urneststay.in/api/portfolio.php      Header: Authorization: Bearer <jwt>
 * ----------------------------------------------------------------------------------------
 * The Portfolio page of the owner web: ALL properties of the logged-in owner in one call (read only; no existing API is
 * changed). The owner comes from the token - nothing else has to be sent. Optional: month=YYYY-MM (default = this month).
 *
 *   header      property count, beds, cities, month
 *   cards       portfolio profit (+ margin), rent collected (+ % of billed), expenses, occupancy, total outstanding, deposits held
 *   properties  one row per property: name, type, area, since, beds, occupancy %, collected, expenses, profit,
 *               outstanding, health {score, label}
 *   totals      the Total row of the table
 *
 * Same rules as dashboard_overview.php (rent collected = rent only, the deposit excluded; outstanding = all months from
 * get_pending_months). The month decides collected / expenses / profit; occupancy, outstanding and deposits are "as of today".
 *
 * Health score (0-100), a simple blend the owner can read: 50% rent collected of billed, 30% occupancy,
 * 20% tenants not overdue.   80+ Excellent, 60+ Good, 40+ Watch, below that High risk.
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

function pfOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }

/* ---- JWT auth ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) pfOut(["success" => false, "message" => $authErr], 401);

$errors = [];
$today  = date('Y-m-d');
$monthIn = $_GET['month'] ?? $_POST['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthIn)) $monthIn = date('Y-m');
$monthStart = $monthIn . '-01';
$nextStart  = date('Y-m-01', strtotime($monthStart . ' +1 month'));
$LIVE = "'Approved','Active','Notice Given','Pending Clearance'";

/* rent collected between two dates (rent only, deposit excluded) - the same formula as dashboard_overview.php */
function pfCollected($conn, $property_id, $from, $to)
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

/* owner's properties */
$q = $conn->prepare("SELECT property_id, name, city, area, property_type, PG_type, property_category, is_active, YEAR(created_at) AS since_year
                     FROM PROPERTY WHERE owner_id = ? ORDER BY property_id ASC");
$q->bind_param("i", $owner_id);
$q->execute();
$props = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();

$rows = [];
$T = ["beds" => 0, "occupied" => 0, "billed" => 0.0, "collected" => 0.0, "expenses" => 0.0, "outstanding" => 0.0, "deposits_held" => 0.0];
$cities = [];

foreach ($props as $p) {
    $pid = (int)$p['property_id'];
    $row = ["property_id" => $pid, "name" => $p['name']];
    try {
        // beds
        $q = $conn->prepare("SELECT IFNULL(SUM(capacity), 0), IFNULL(SUM(occupied), 0) FROM ROOM WHERE property_id = ?");
        $q->bind_param("i", $pid); $q->execute(); $q->bind_result($beds, $occ); $q->fetch(); $q->close();
        $beds = (int)$beds; $occ = (int)$occ;

        // money of the month
        $collected = pfCollected($conn, $pid, $monthStart, $nextStart);
        $q = $conn->prepare("SELECT IFNULL(SUM(amount), 0) FROM EXPENSES WHERE property_id = ? AND expense_date >= ? AND expense_date < ?");
        $q->bind_param("iss", $pid, $monthStart, $nextStart); $q->execute(); $q->bind_result($exp); $q->fetch(); $q->close();
        $exp = (float)$exp;

        // tenants: billed rent, outstanding (all months), overdue, deposits held
        $q = $conn->prepare("
            SELECT b.booking_id, b.rent_per_month, b.security_deposit, b.start_date,
                   LEAST(IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P WHERE P.booking_id = b.booking_id AND P.payment_status = 'Completed'), 0),
                         IFNULL(b.security_deposit, 0)) AS dep_held
            FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id
            WHERE b.property_id = ? AND b.booking_status IN ($LIVE) AND IFNULL(b.booking_type, 'month') <> 'day'");
        $q->bind_param("i", $pid); $q->execute();
        $bks = $q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
        $billed = 0.0; $outstanding = 0.0; $overdue = 0; $depHeld = 0.0;
        foreach ($bks as $bk) {
            $billed  += (float)$bk['rent_per_month'];
            $depHeld += (float)$bk['dep_held'];
            $pm = get_pending_months($conn, (int)$bk['booking_id'], (float)$bk['rent_per_month'], (float)$bk['security_deposit'], $bk['start_date']);
            $owed = 0.0; $due = false; $paidPart = false;
            foreach ($pm as $m) {
                $pend = (float)$m['pending'];
                if ($pend <= 0) continue;
                $owed += $pend;
                if ($m['period_start'] <= $today) { $due = true; if ((float)$m['paid'] > 0) $paidPart = true; }
            }
            $outstanding += $owed;
            if ($due && !$paidPart) $overdue++;
        }
        $tenants = count($bks);

        $collPct = $billed > 0 ? min(100, $collected / $billed * 100) : 0;
        $occPct  = $beds > 0 ? $occ / $beds * 100 : 0;
        $notOverduePct = $tenants > 0 ? (1 - $overdue / $tenants) * 100 : 100;
        $score = (int)round(0.5 * $collPct + 0.3 * $occPct + 0.2 * $notOverduePct);
        $label = $score >= 80 ? 'Excellent' : ($score >= 60 ? 'Good' : ($score >= 40 ? 'Watch' : 'High risk'));

        $pgType = trim((string)$p['PG_type']);
        $typeLabel = in_array($pgType, ['Gents', 'Ladies'], true) ? $pgType . ' PG' : ($p['property_category'] ?: ($p['property_type'] ?: 'Property'));
        $city = trim((string)$p['city']);
        if ($city !== '' && !in_array($city, $cities, true)) $cities[] = $city;

        $row += [
            "type" => $typeLabel, "property_type" => $p['property_type'], "pg_type" => $pgType,
            "area" => trim((string)$p['area']) !== '' ? trim((string)$p['area']) : $city, "city" => $city,
            "since" => $p['since_year'] ? (int)$p['since_year'] : null, "is_active" => (int)$p['is_active'],
            "beds" => $beds, "occupied" => $occ, "occupancy_percent" => (int)round($occPct),
            "collected" => (int)round($collected), "expenses" => (int)round($exp), "profit" => (int)round($collected - $exp),
            "billed" => (int)round($billed), "outstanding" => (int)round($outstanding),
            "health" => ["score" => $score, "label" => $label],
        ];
        $T["beds"] += $beds; $T["occupied"] += $occ; $T["billed"] += $billed; $T["collected"] += $collected;
        $T["expenses"] += $exp; $T["outstanding"] += $outstanding; $T["deposits_held"] += $depHeld;
    } catch (Throwable $e) {
        $errors[] = "property $pid: " . $e->getMessage();
    }
    $rows[] = $row;
}

$profit = $T["collected"] - $T["expenses"];
pfOut([
    "success" => true,
    "month"   => $monthIn,
    "header"  => ["properties" => count($rows), "beds" => $T["beds"], "cities" => $cities],
    "cards"   => [
        "profit"      => ["amount" => (int)round($profit), "margin_percent" => $T["collected"] > 0 ? (int)round($profit / $T["collected"] * 100) : null],
        "collected"   => ["amount" => (int)round($T["collected"]), "billed" => (int)round($T["billed"]),
                          "percent_of_billed" => $T["billed"] > 0 ? (int)round($T["collected"] / $T["billed"] * 100) : null],
        "expenses"    => ["amount" => (int)round($T["expenses"])],
        "occupancy"   => ["percent" => $T["beds"] > 0 ? (int)round($T["occupied"] / $T["beds"] * 100) : 0, "occupied" => $T["occupied"], "beds" => $T["beds"]],
        "outstanding" => ["amount" => (int)round($T["outstanding"])],
        "deposits_held" => ["amount" => (int)round($T["deposits_held"])],
    ],
    "properties" => $rows,
    "totals"  => ["beds" => $T["beds"], "occupancy_percent" => $T["beds"] > 0 ? (int)round($T["occupied"] / $T["beds"] * 100) : 0,
                  "collected" => (int)round($T["collected"]), "expenses" => (int)round($T["expenses"]),
                  "profit" => (int)round($profit), "outstanding" => (int)round($T["outstanding"])],
    "errors"  => $errors,
]);

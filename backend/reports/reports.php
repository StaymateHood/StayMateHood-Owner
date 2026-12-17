<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/reports/reports.php          Header: Authorization: Bearer <owner jwt>
 * --------------------------------------------------------------------------------------------------
 * The "Reports" page of the owner website. The same rules as the dashboard (dashboard_overview.php):
 *   rent collected = rent only (a tenant's first payments fill the deposit; deposits are never income or profit)
 *   expenses       = EXPENSES of the PG, by expense_type (the app's categories)
 *   profit         = rent collected - expenses
 *   rent due       = payments/pending_months_helper.php (the same month-by-month dues the app shows)
 *   Daily guests are a separate book (Daily Stays) and are not in these figures.
 *
 * GET ?property_id=256 [&tab=profit_loss|rent_collection|occupancy|expenses] [&months=6|3|12] [&end=2026-10]
 *   months[]   { key "2026-05", label "May", label_full "May 2026", is_current (the "Oct · live" column) }
 *   tab = profit_loss (default)
 *     cards    six_month_profit { amount, margin_pct }, best_month { key, label, profit },
 *              avg_monthly_expenses { amount, top_categories [ { category, share_pct } ], top_two_share_pct }
 *     chart    { rent_collected[], expenses[], profit[] }  (one value per month, same order as months[])
 *     table    rows[] { label, type (income | expense | total_expenses | profit | margin), values[], total }
 *   tab = rent_collection
 *     cards    collected { amount }, collection_rate { pct }, pending_now { amount, tenants }
 *     table    rows[] (Rent due, Collected, Pending, Collection rate %, Tenants with dues)
 *   tab = occupancy
 *     cards    occupancy_now { pct, occupied, beds }, average { pct }, move_ins { count }, move_outs { count }
 *     table    rows[] (Beds, Occupied, Occupancy %, Move-ins, Move-outs)   (beds = rooms as they are today)
 *   tab = expenses
 *     cards    total { amount }, average { amount }, biggest { category, amount, share_pct }
 *     table    rows[] one per category (+ share_pct) and the Total row
 *   format=csv  -> the open tab's table as a .csv file (Export)
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user(), get_pending_months()

function rpOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function rpQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
/* rent collected between two dates - the dashboard's formula (dashboard_overview.php dbCollected) */
function rpCollected($conn, $property_id, $from, $to) {
    $r = rpQ($conn, "
        SELECT IFNULL(SUM(
            GREATEST(IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P WHERE P.booking_id = B.booking_id
                              AND P.payment_status = 'Completed' AND P.payment_date < ?), 0) - IFNULL(B.security_deposit, 0), 0)
          - GREATEST(IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P WHERE P.booking_id = B.booking_id
                              AND P.payment_status = 'Completed' AND P.payment_date < ?), 0) - IFNULL(B.security_deposit, 0), 0)
        ), 0) AS v
        FROM BOOKINGS B WHERE B.property_id = ? AND B.booking_status <> 'Cancelled'", "ssi", $to, $from, $property_id);
    return round((float)($r[0]['v'] ?? 0), 2);
}
function rpSum(array $a) { return round(array_sum($a), 2); }

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) rpOut(["success" => false, "message" => $authErr], 401);

$in = array_merge($_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) rpOut(["success" => false, "message" => "property_id is required"], 400);
$prop = rpQ($conn, "SELECT property_id, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) rpOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) rpOut(["success" => false, "message" => "This is not your property"], 403);

$tab = strtolower(trim((string)($in['tab'] ?? 'profit_loss')));
if (!in_array($tab, ['profit_loss', 'rent_collection', 'occupancy', 'expenses'], true))
    rpOut(["success" => false, "message" => "tab must be one of: profit_loss, rent_collection, occupancy, expenses"], 400);
$n = (int)($in['months'] ?? 6);
if (!in_array($n, [3, 6, 12], true)) rpOut(["success" => false, "message" => "months must be 3, 6 or 12"], 400);
$end = trim((string)($in['end'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $end) || $end > date('Y-m')) rpOut(["success" => false, "message" => "end must be a month like 2026-10, not in the future"], 400);

/* the months, oldest first */
$months = [];
for ($i = $n - 1; $i >= 0; $i--) {
    $k = date('Y-m', strtotime($end . '-01 -' . $i . ' month'));
    $months[] = ["key" => $k, "label" => date('M', strtotime($k . '-01')), "label_full" => date('M Y', strtotime($k . '-01')), "is_current" => $k === date('Y-m')];
}
$keys = array_column($months, 'key');
$from = $keys[0] . '-01';
$to   = date('Y-m-01', strtotime(end($keys) . '-01 +1 month'));
$today = date('Y-m-d');
$LIVE = "'Approved','Active','Notice Given','Pending Clearance'";

$out = ["success" => true, "property_id" => $property_id, "tab" => $tab, "months" => $months];

/* the months the PG was running (from its first stay or expense): averages use only these, so months before the PG
   started do not pull them down */
$firstR = rpQ($conn, "SELECT LEAST(IFNULL((SELECT MIN(start_date) FROM BOOKINGS WHERE property_id = ? AND booking_status <> 'Cancelled'), '9999-12-31'),
                                    IFNULL((SELECT MIN(expense_date) FROM EXPENSES WHERE property_id = ?), '9999-12-31')) AS d", "ii", $property_id, $property_id);
$firstMonth = substr((string)($firstR[0]['d'] ?? '9999-12'), 0, 7);
$activeKeys = array_values(array_filter($keys, function ($k) use ($firstMonth) { return $k >= $firstMonth; }));
$activeN = max(1, count($activeKeys));
$out['active_months'] = count($activeKeys);   // months of this report the PG was running
$table = [];

if ($tab === 'profit_loss' || $tab === 'expenses') {
    /* expenses per category per month */
    $cats = [];
    foreach (rpQ($conn, "SELECT IFNULL(NULLIF(TRIM(expense_type), ''), 'Other') AS cat, DATE_FORMAT(expense_date, '%Y-%m') AS m, SUM(amount) AS s
                           FROM EXPENSES WHERE property_id = ? AND expense_date >= ? AND expense_date < ? GROUP BY cat, m", "iss", $property_id, $from, $to) as $e) {
        if (!isset($cats[$e['cat']])) $cats[$e['cat']] = array_fill_keys($keys, 0.0);
        $cats[$e['cat']][$e['m']] = round((float)$e['s'], 2);
    }
    uksort($cats, function ($a, $b) use ($cats) { return array_sum($cats[$b]) <=> array_sum($cats[$a]); });   // biggest first
    $expM = array_fill_keys($keys, 0.0);
    foreach ($cats as $vals) foreach ($vals as $k => $v) $expM[$k] += $v;
    $expTotal = rpSum($expM);
    $catRows = [];
    foreach ($cats as $c => $vals) {
        $t = rpSum($vals);
        $catRows[] = ["label" => $c, "type" => "expense", "values" => array_values(array_map(function ($v) { return round($v, 2); }, $vals)),
                      "total" => $t, "share_pct" => $expTotal > 0 ? (int)round($t / $expTotal * 100) : 0];
    }
}

if ($tab === 'profit_loss') {
    $rent = []; foreach ($keys as $k) $rent[$k] = rpCollected($conn, $property_id, $k . '-01', date('Y-m-01', strtotime($k . '-01 +1 month')));
    $profit = []; foreach ($keys as $k) $profit[$k] = round($rent[$k] - $expM[$k], 2);
    $rentTotal = rpSum($rent); $profitTotal = rpSum($profit);
    $best = null; foreach ($months as $m) if ($best === null || $profit[$m['key']] > $profit[$best['key']]) $best = $m;
    $top = array_slice($catRows, 0, 3);
    $out['cards'] = [
        "six_month_profit"     => ["amount" => $profitTotal, "months" => $n, "margin_pct" => $rentTotal > 0 ? (int)round($profitTotal / $rentTotal * 100) : null],
        "best_month"           => ["key" => $best['key'], "label" => $best['label_full'], "profit" => $profit[$best['key']]],
        "avg_monthly_expenses" => ["amount" => round($expTotal / $activeN, 2), "over_months" => $activeN,
                                   "top_categories" => array_map(function ($r) { return ["category" => $r['label'], "share_pct" => $r['share_pct']]; }, $top),
                                   "top_two_share_pct" => (int)array_sum(array_column(array_slice($catRows, 0, 2), 'share_pct'))],
    ];
    $out['chart'] = ["rent_collected" => array_values($rent), "expenses" => array_values(array_map(function ($v) { return round($v, 2); }, $expM)), "profit" => array_values($profit)];
    $table[] = ["label" => "Rent collected", "type" => "income", "values" => array_values($rent), "total" => $rentTotal];
    foreach ($catRows as $r) { unset($r['share_pct']); $table[] = $r; }
    $table[] = ["label" => "Total expenses", "type" => "total_expenses", "values" => array_values(array_map(function ($v) { return round($v, 2); }, $expM)), "total" => $expTotal];
    $table[] = ["label" => "Profit", "type" => "profit", "values" => array_values($profit), "total" => $profitTotal];
    $table[] = ["label" => "Margin %", "type" => "margin",
                "values" => array_values(array_map(function ($k) use ($rent, $profit) { return $rent[$k] > 0 ? (int)round($profit[$k] / $rent[$k] * 100) : null; }, $keys)),
                "total" => $rentTotal > 0 ? (int)round($profitTotal / $rentTotal * 100) : null];
}

if ($tab === 'expenses') {
    $big = $catRows[0] ?? null;
    $out['cards'] = [
        "total"   => ["amount" => $expTotal],
        "average" => ["amount" => round($expTotal / $activeN, 2), "over_months" => $activeN],
        "biggest" => $big ? ["category" => $big['label'], "amount" => $big['total'], "share_pct" => $big['share_pct']] : null,
    ];
    $table = $catRows;
    $table[] = ["label" => "Total", "type" => "total_expenses", "values" => array_values(array_map(function ($v) { return round($v, 2); }, $expM)), "total" => $expTotal, "share_pct" => 100];
}

if ($tab === 'rent_collection') {
    /* the month-by-month dues of every monthly tenant staying now (the app's dues), by the month the rent is for */
    $due = array_fill_keys($keys, 0.0); $paid = array_fill_keys($keys, 0.0); $pend = array_fill_keys($keys, 0.0); $who = array_fill_keys($keys, 0);
    $pendingNow = 0.0; $pendingTenants = 0;
    foreach (rpQ($conn, "SELECT booking_id, rent_per_month, security_deposit, start_date FROM BOOKINGS
                          WHERE property_id = ? AND booking_status IN ($LIVE) AND IFNULL(booking_type, 'month') <> 'day'", "i", $property_id) as $b) {
        $owed = 0.0;
        foreach (get_pending_months($conn, (int)$b['booking_id'], (float)$b['rent_per_month'], (float)$b['security_deposit'], $b['start_date']) as $pm) {
            if ($pm['period_start'] <= $today) $owed += (float)$pm['pending'];
            $k = $pm['month'];
            if (!isset($due[$k])) continue;
            $due[$k] += (float)$pm['rent']; $paid[$k] += (float)$pm['paid']; $pend[$k] += (float)$pm['pending'];
            if ((float)$pm['pending'] > 0) $who[$k]++;
        }
        if ($owed > 0) { $pendingNow += $owed; $pendingTenants++; }
    }
    $rate = function ($k) use ($due, $paid) { return $due[$k] > 0 ? (int)round(min($paid[$k], $due[$k]) / $due[$k] * 100) : null; };
    $dueT = rpSum($due); $paidT = rpSum($paid);
    $out['cards'] = [
        "collected"       => ["amount" => $paidT],
        "collection_rate" => ["pct" => $dueT > 0 ? (int)round(min($paidT, $dueT) / $dueT * 100) : null],
        "pending_now"     => ["amount" => round($pendingNow, 2), "tenants" => $pendingTenants],
    ];
    $r2 = function ($a) { return array_values(array_map(function ($v) { return round($v, 2); }, $a)); };
    $table = [
        ["label" => "Rent due",          "type" => "due",       "values" => $r2($due),  "total" => $dueT],
        ["label" => "Collected",         "type" => "collected", "values" => $r2($paid), "total" => $paidT],
        ["label" => "Pending",           "type" => "pending",   "values" => $r2($pend), "total" => rpSum($pend)],
        ["label" => "Collection rate %", "type" => "rate",      "values" => array_map($rate, $keys), "total" => $out['cards']['collection_rate']['pct']],
        ["label" => "Tenants with dues", "type" => "count",     "values" => array_values($who), "total" => null],
    ];
    $out['note'] = "Tenants staying now; the rent of a month is counted in the month it is for.";
}

if ($tab === 'occupancy') {
    $beds = (int)(rpQ($conn, "SELECT IFNULL(SUM(capacity), 0) AS b FROM ROOM WHERE property_id = ?", "i", $property_id)[0]['b'] ?? 0);
    $hasCo = ($r = $conn->query("SHOW TABLES LIKE 'TENANT_CHECKOUTS'")) && $r->num_rows > 0;
    /* every stay with a bed: when it started and when it ended (checkout date; else the last update of a finished stay) */
    $stays = rpQ($conn, "SELECT b.booking_id, b.start_date, b.booking_status, b.updated_at, b.end_date, IFNULL(b.booking_type, 'month') AS bt"
                       . ($hasCo ? ", (SELECT MAX(c.checkout_date) FROM TENANT_CHECKOUTS c WHERE c.booking_id = b.booking_id) AS co" : ", NULL AS co") . "
                          FROM BOOKINGS b WHERE b.property_id = ? AND b.room_id IS NOT NULL AND b.start_date IS NOT NULL
                           AND b.booking_status IN ($LIVE, 'Completed')", "i", $property_id);
    $occ = []; $ins = array_fill_keys($keys, 0); $outs = array_fill_keys($keys, 0);
    foreach ($keys as $k) {
        $me = ($k === date('Y-m')) ? $today : date('Y-m-t', strtotime($k . '-01'));
        $c = 0;
        foreach ($stays as $s) {
            $endD = $s['booking_status'] === 'Completed' ? ($s['co'] ?: substr((string)$s['updated_at'], 0, 10)) : null;
            if ($s['start_date'] <= $me && ($endD === null || $endD > $me)) $c++;
        }
        $occ[$k] = min($c, $beds ?: $c);
    }
    if (isset($occ[date('Y-m')]))   // this month: the same number as the Rooms page / dashboard (ROOM.occupied)
        $occ[date('Y-m')] = (int)(rpQ($conn, "SELECT IFNULL(SUM(occupied), 0) AS o FROM ROOM WHERE property_id = ?", "i", $property_id)[0]['o'] ?? 0);
    foreach ($stays as $s) {
        if ($s['bt'] === 'day') continue;   // move-ins / move-outs = monthly tenants
        $mi = substr((string)$s['start_date'], 0, 7); if (isset($ins[$mi])) $ins[$mi]++;
        if ($s['booking_status'] === 'Completed') { $mo = substr((string)($s['co'] ?: $s['updated_at']), 0, 7); if (isset($outs[$mo])) $outs[$mo]++; }
    }
    $pct = function ($k) use ($occ, $beds) { return $beds > 0 ? (int)round($occ[$k] / $beds * 100) : null; };
    $pcts = array_map($pct, $keys);
    $valid = []; foreach ($keys as $i => $k) if ($pcts[$i] !== null && in_array($k, $activeKeys, true)) $valid[] = $pcts[$i];
    $now = end($keys);
    $out['cards'] = [
        "occupancy_now" => ["pct" => $pct($now), "occupied" => $occ[$now], "beds" => $beds],
        "average"       => ["pct" => $valid ? (int)round(array_sum($valid) / count($valid)) : null],
        "move_ins"      => ["count" => array_sum($ins)],
        "move_outs"     => ["count" => array_sum($outs)],
    ];
    $table = [
        ["label" => "Beds",        "type" => "beds",      "values" => array_fill(0, $n, $beds),     "total" => null],
        ["label" => "Occupied",    "type" => "occupied",  "values" => array_values($occ),           "total" => null],
        ["label" => "Occupancy %", "type" => "pct",       "values" => $pcts,                        "total" => $out['cards']['average']['pct']],
        ["label" => "Move-ins",    "type" => "move_ins",  "values" => array_values($ins),           "total" => array_sum($ins)],
        ["label" => "Move-outs",   "type" => "move_outs", "values" => array_values($outs),          "total" => array_sum($outs)],
    ];
    $out['note'] = "Occupied = beds with a tenant or daily guest at the end of each month (today for this month). Beds = rooms as they are today.";
}

$out['table'] = ["rows" => $table];

/* Export */
if (strtolower((string)($in['format'] ?? '')) === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report-' . $tab . '-' . $property_id . '-' . end($keys) . '.csv"');
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, array_merge([''], array_column($months, 'label_full'), ['Total']));
    foreach ($table as $r) fputcsv($f, array_merge([$r['label']], $r['values'], [$r['total']]));
    fclose($f);
    exit;
}

rpOut($out);

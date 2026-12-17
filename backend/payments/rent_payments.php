<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET owner.urneststay.in/backend/payments/rent_payments.php?property_id=242      Header: Authorization: Bearer <owner jwt>
 * ----------------------------------------------------------------------------------------------------------------
 * The "Rent & Payments" page of the owner website, in one call (read only). Only the owner of the property can call it.
 * One row = one monthly bill of one tenant. The bills, what was paid on each and what is still owed come from the SAME
 * month-by-month dues calculation the app uses (payments/pending_months_helper.php through bootstrap.php), so this page,
 * the Tenants page, the dashboard and the app always agree. Daily guests are not here (Daily Stays).
 *
 * Optional (can be combined):
 *   month    YYYY-MM the 4 cards are for (default: this month)
 *   period   current (default) = that month's bills + every older bill still unpaid ("This month + unpaid")
 *            YYYY-MM           = only the bills of that month
 *            all               = every bill
 *   search   tenant name, phone or room number
 *   tab      all (default) | unpaid | overdue | partial | due_soon | paid
 *   format   csv  -> the same rows as a CSV file (the "Export" button)
 *
 * Answer:
 *   cards    billed { amount, invoices } · collected { amount, percent } · pending { amount, overdue, partial, due_soon }
 *            · outstanding { amount, arrears }   (billed / collected / pending = bills of "month"; outstanding = every bill)
 *   periods  the dropdown: [ { key, label } ]       tabs [ { key, label, count } ]
 *   bills    [ { invoice_ref, booking_id, user_id, name, initials, room_bed, month, billing_period ("Oct 2026"),
 *                is_arrears, period_label ("5 Oct - 4 Nov 2026"), billed, paid, balance, waived, due_date, due_label,
 *                days_late, late_label ("20 days late"), status (Paid | Partial | Overdue | Due soon | Due) } ]
 *   showing  "Showing 22 of 25"
 *
 * Status of a bill: Paid = nothing owed (a "Fully Paid" toggle counts as paid) · Partial = part paid · Overdue = due date
 * passed, nothing paid · Due soon = due within 5 days · Due = later.
 * The "Collect" button = the existing record-payment API with the row's booking_id; "Remind all unpaid" = reminder_send.php
 * with the booking_ids of the unpaid rows.
 */
header('Content-Type: application/json');
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]);
});

require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, get_pending_months(), owner_web_auth_user()

function rpOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }

const RP_DUE_SOON_DAYS = 5;

/* ---- owner ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) rpOut(["success" => false, "message" => $authErr], 401);

$in = array_merge($_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) rpOut(["success" => false, "message" => "property_id is required"], 400);
$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) rpOut(["success" => false, "message" => "You are not the owner of this property"], 403);

$today  = date('Y-m-d');
/* Month-wise or year-wise. Any of these work:
     period=2026-10              -> October 2026 (cards + rows)
     period=2026                 -> the whole of 2026 (cards = the year's totals, rows = the year's bills)
     year=2026&month=10          -> the same as period=2026-10      year=2026 -> the same as period=2026
     period=current (default)    -> this month + every older bill still unpaid      period=all -> every bill
   "month=YYYY-MM" can still set the cards on its own (e.g. period=all&month=2026-10). */
$curYm = date('Y-m'); $curY = date('Y');
$yearIn   = preg_match('/^\d{4}$/', (string)($in['year'] ?? '')) ? (string)$in['year'] : null;
$monthRaw = trim((string)($in['month'] ?? ''));
if (preg_match('/^\d{1,2}$/', $monthRaw) && (int)$monthRaw >= 1 && (int)$monthRaw <= 12) {
    $monthRaw = ($yearIn ?? $curY) . '-' . str_pad((string)(int)$monthRaw, 2, '0', STR_PAD_LEFT);
}
$period = strtolower(trim((string)($in['period'] ?? '')));
if ($period === '') $period = preg_match('/^\d{4}-\d{2}$/', $monthRaw) ? $monthRaw : ($yearIn ?? 'current');
if ($period !== 'current' && $period !== 'all' && !preg_match('/^\d{4}(-\d{2})?$/', $period)) $period = 'current';
/* what the 4 cards are for: a month or a whole year */
if (preg_match('/^\d{4}-\d{2}$/', $monthRaw))          $month = $monthRaw;
elseif (preg_match('/^\d{4}(-\d{2})?$/', $period))      $month = $period;
else                                                     $month = $curYm;
$isYear     = (strlen($month) === 4);
$scopeStart = $isYear ? $month . '-01' : $month;          // bills before this are "older" (arrears)
$inScope    = function ($ym) use ($month, $isYear) { return $isYear ? substr($ym, 0, 4) === $month : $ym === $month; };
/* a month / year that has not started yet has no bills: say so instead of showing other months' bills */
foreach ([$month, $period] as $__v) {
    if ((preg_match('/^\d{4}-\d{2}$/', $__v) && $__v > $curYm) || (preg_match('/^\d{4}$/', $__v) && $__v > $curY)) {
        $what = strlen($__v) === 4 ? $__v : date('F Y', strtotime($__v . '-01'));
        rpOut(["success" => false, "code" => "FUTURE_MONTH",
               "message" => $what . " has not started yet - choose " . date('F Y') . " or earlier"], 400);
    }
}
$search = trim((string)($in['search'] ?? ($in['q'] ?? '')));
$tab    = strtolower(trim((string)($in['tab'] ?? 'all')));
if (!in_array($tab, ['all', 'unpaid', 'overdue', 'partial', 'due_soon', 'paid'], true)) $tab = 'all';

/* ---- current monthly tenants ---- */
$st = $conn->prepare("
    SELECT b.booking_id, b.user_id, b.bed_number, b.start_date, b.rent_per_month, b.security_deposit,
           u.name, u.phone, r.room_number
    FROM BOOKINGS b
    JOIN USERS u ON u.user_id = b.user_id
    LEFT JOIN ROOM r ON r.room_id = b.room_id
    WHERE b.property_id = ?
      AND b.booking_status IN ('Approved','Active','Notice Given','Pending Clearance')
      AND IFNULL(b.booking_type, 'month') <> 'day'");
$st->bind_param("i", $property_id);
$st->execute();
$tenants = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

/* ---- every bill ---- */
$bills = [];
foreach ($tenants as $t) {
    $bid  = (int)$t['booking_id'];
    $name = trim((string)$t['name']);
    $parts = preg_split('/\s+/', $name);
    $initials = strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : mb_substr($parts[0] ?? '', 1, 1)));
    $ph = preg_replace('/\D/', '', (string)$t['phone']);
    if (strlen($ph) === 12 && substr($ph, 0, 2) === '91') $ph = substr($ph, 2);

    foreach (get_pending_months($conn, $bid, (float)$t['rent_per_month'], (float)$t['security_deposit'], $t['start_date']) as $m) {
        $ym      = substr($m['period_start'], 0, 7);
        $billed  = round((float)$m['rent'], 2);
        $paid    = round((float)$m['paid'], 2);
        $balance = round((float)$m['pending'], 2);
        $waived  = round((float)($m['waived'] ?? 0), 2);
        $due     = $m['due_date'];
        $diff    = (int)floor((strtotime($today) - strtotime($due)) / 86400);   // > 0 = days late, <= 0 = days to go

        if ($balance <= 0.001)                  $status = 'Paid';
        elseif ($paid > 0)                      $status = 'Partial';
        elseif ($diff > 0)                      $status = 'Overdue';
        elseif (-$diff <= RP_DUE_SOON_DAYS)     $status = 'Due soon';
        else                                    $status = 'Due';

        $lateLabel = null;
        if ($balance > 0.001) {
            if ($diff > 0)       $lateLabel = $diff . " day" . ($diff === 1 ? "" : "s") . " late";
            elseif ($diff === 0) $lateLabel = "due today";
            else                 $lateLabel = "in " . (-$diff) . " day" . ($diff === -1 ? "" : "s");
        }

        $bills[] = [
            "invoice_ref"    => "INV-" . str_replace('-', '', $ym) . "-T" . str_pad((string)$bid, 3, '0', STR_PAD_LEFT),
            "booking_id"     => $bid,
            "user_id"        => (int)$t['user_id'],
            "name"           => $name,
            "initials"       => $initials,
            "phone"          => $ph,
            "room_number"    => $t['room_number'],
            "bed_number"     => $t['bed_number'] !== null ? (int)$t['bed_number'] : null,
            "room_bed"       => trim(($t['room_number'] ?? '') . ($t['bed_number'] ? ' · B' . (int)$t['bed_number'] : '')),
            "month"          => $ym,
            "billing_period" => date('M Y', strtotime($m['period_start'])),
            "is_arrears"     => ($ym < $scopeStart && $balance > 0.001),   // an older bill still owed
            "period_label"   => $m['label'],
            "period_start"   => $m['period_start'],
            "period_end"     => $m['period_end'],
            "billed"         => $billed,
            "paid"           => $paid,
            "balance"        => $balance,
            "waived"         => $waived,          // > 0 = closed with the "Fully Paid" toggle; this part was let go
            "due_date"       => $due,
            "due_label"      => date('j M', strtotime($due)),
            "days_late"      => ($balance > 0.001 && $diff > 0) ? $diff : 0,
            "late_label"     => $lateLabel,
            "status"         => $status,
        ];
    }
}

/* ---- the 4 cards: bills of the chosen month; outstanding = every bill ---- */
$mb = array_filter($bills, function ($b) use ($inScope) { return $inScope($b['month']); });
$billedSum = array_sum(array_column($mb, 'billed')) - array_sum(array_column($mb, 'waived'));   // a waived part is not money to collect
$paidSum   = array_sum(array_column($mb, 'paid'));
$pendSum   = array_sum(array_column($mb, 'balance'));
$count     = function ($list, $s) { return count(array_filter($list, function ($b) use ($s) { return $b['status'] === $s; })); };
$outstanding = array_sum(array_column($bills, 'balance'));
$arrears     = array_sum(array_map(function ($b) use ($scopeStart) { return $b['month'] < $scopeStart ? $b['balance'] : 0; }, $bills));
$arrMonths   = array_values(array_unique(array_map(function ($b) { return $b['month']; }, array_filter($bills, function ($b) use ($scopeStart) { return $b['month'] < $scopeStart && $b['balance'] > 0.001; }))));
sort($arrMonths);
$arrLabel = "no arrears";
if ($arrears > 0) {
    $names = array_map(function ($ym) { return date('M Y', strtotime($ym . '-01')); }, $arrMonths);
    $arrLabel = count($names) <= 2 ? "includes " . implode(" + ", $names) . " arrears" : "includes arrears from " . count($names) . " earlier months";
}
$cards = [
    "scope"       => $isYear ? "year" : "month",   // the cards are for one month or for a whole year
    "month"       => $month,                       // "2026-10" or "2026"
    "month_label" => $isYear ? $month : date('M', strtotime($month . '-01')),   // "Oct" / "2026"  -> "Billed · Oct" / "Billed · 2026"
    "billed"      => ["amount" => round($billedSum, 2), "invoices" => count($mb)],
    "collected"   => ["amount" => round($paidSum, 2), "percent" => $billedSum > 0 ? (int)round($paidSum / $billedSum * 100) : 0],
    "pending"     => ["amount" => round($pendSum, 2), "overdue" => $count($mb, 'Overdue'), "partial" => $count($mb, 'Partial'), "due_soon" => $count($mb, 'Due soon')],
    "outstanding" => ["amount" => round($outstanding, 2), "arrears" => round($arrears, 2),
                      "arrears_label" => $arrLabel],
];

/* ---- the period dropdown: months (newest first), then whole years, then everything ---- */
$months = array_values(array_unique(array_column($bills, 'month')));
rsort($months);
$years = array_values(array_unique(array_map(function ($ym) { return substr($ym, 0, 4); }, $months)));
$periods = [["key" => "current", "label" => "This month + unpaid", "type" => "current"]];
foreach ($months as $ym) $periods[] = ["key" => $ym, "label" => date('M y', strtotime($ym . '-01')), "type" => "month"];   // "Oct 26"
foreach ($years as $y)   $periods[] = ["key" => $y, "label" => "Year " . $y, "type" => "year"];
$periods[] = ["key" => "all", "label" => "All bills", "type" => "all"];
$years_list = $years;    // for a separate Year dropdown
$months_by_year = [];    // for a separate Month dropdown: { "2026": [ {month: 11, label: "November"} ... ] }
foreach ($months as $ym) $months_by_year[substr($ym, 0, 4)][] = ["month" => (int)substr($ym, 5, 2), "key" => $ym, "label" => date('M y', strtotime($ym . '-01'))];

/* ---- rows: period, then search, then the tab counts, then the tab ---- */
$rows = array_filter($bills, function ($b) use ($period, $inScope, $scopeStart) {
    if ($period === 'all') return true;
    if ($period === 'current') return $inScope($b['month']) || ($b['month'] < $scopeStart && $b['balance'] > 0.001);
    if (strlen($period) === 4) return substr($b['month'], 0, 4) === $period;   // a whole year
    return $b['month'] === $period;
});
if ($search !== '') {
    $qd = preg_match('/^[\d\s+\-]+$/', $search) ? preg_replace('/\D/', '', $search) : '';   // phone search only for a number (3+ digits)
    if (strlen($qd) < 3) $qd = '';
    $rows = array_filter($rows, function ($b) use ($search, $qd) {
        return mb_stripos($b['name'], $search) !== false
            || ($qd !== '' && strpos($b['phone'], $qd) !== false)
            || ($b['room_number'] !== null && mb_stripos((string)$b['room_number'], $search) !== false);
    });
}
$rows = array_values($rows);
$tabDefs = ["all" => "All", "unpaid" => "Unpaid", "overdue" => "Overdue", "partial" => "Partial", "due_soon" => "Due soon", "paid" => "Paid"];
$inTab = function ($b, $k) {
    switch ($k) {
        case 'unpaid':   return $b['balance'] > 0.001;
        case 'overdue':  return $b['status'] === 'Overdue';
        case 'partial':  return $b['status'] === 'Partial';
        case 'due_soon': return $b['status'] === 'Due soon';
        case 'paid':     return $b['status'] === 'Paid';
        default:         return true;
    }
};
$tabs = [];
foreach ($tabDefs as $k => $lbl) $tabs[] = ["key" => $k, "label" => $lbl, "count" => count(array_filter($rows, function ($b) use ($inTab, $k) { return $inTab($b, $k); }))];
$rows = array_values(array_filter($rows, function ($b) use ($inTab, $tab) { return $inTab($b, $tab); }));

/* most urgent first: the latest month first, then overdue / partial / due soon / due / paid, then the most days late */
$rank = ['Overdue' => 0, 'Partial' => 1, 'Due soon' => 2, 'Due' => 3, 'Paid' => 4];
usort($rows, function ($a, $b) use ($rank) {
    return strcmp($b['month'], $a['month']) ?: ($rank[$a['status']] <=> $rank[$b['status']]) ?: ($b['days_late'] <=> $a['days_late'])
        ?: strnatcmp((string)$a['room_number'], (string)$b['room_number']);
});

/* ---- Export ---- */
if (strtolower((string)($in['format'] ?? '')) === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rent-' . $property_id . '-' . $month . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Invoice', 'Tenant', 'Room', 'Billing period', 'Billed', 'Paid', 'Balance', 'Due date', 'Days late', 'Status']);
    foreach ($rows as $b) fputcsv($out, [$b['invoice_ref'], $b['name'], $b['room_bed'], $b['billing_period'] . ($b['is_arrears'] ? ' (arrears)' : ''),
                                          $b['billed'], $b['paid'], $b['balance'], $b['due_date'], $b['days_late'], $b['status']]);
    fclose($out);
    exit;
}

rpOut([
    "success"     => true,
    "property_id" => $property_id,
    "property"    => $prop['name'],
    "cards"       => $cards,
    "periods"     => $periods,
    "years"       => $years_list,        // for a Year dropdown
    "months_by_year" => $months_by_year, // for a Month dropdown after the year is picked
    "tabs"        => $tabs,
    "filters"     => ["scope" => $isYear ? "year" : "month", "month" => $month, "period" => $period, "search" => $search, "tab" => $tab],
    "count"       => count($rows),
    "showing"     => "Showing " . count($rows) . " of " . count($bills) . " bills",
    "bills"       => $rows,
]);

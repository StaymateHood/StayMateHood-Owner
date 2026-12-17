<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET owner.urneststay.in/backend/tenants/tenants.php?property_id=242      Header: Authorization: Bearer <owner jwt>
 * --------------------------------------------------------------------------------------------------------------
 * The "Tenants" page of the owner website, in one call (read only). Only the owner of the property can call it.
 *
 * Optional filters (all can be combined):
 *   search   the search box: tenant name, phone or room number   ("dilip", "94418", "203")   (q also accepted)
 *   floor    floor_number from floors[] ("All floors" = leave empty)
 *   tab      all (default) | unpaid | overdue | on_notice
 *   sort     room (default) | name | joined | rent | balance        order = asc (default) | desc
 *   format   csv  -> the same rows as a CSV file (the "Export" button)
 *
 * Answer:
 *   summary  { active_tenants, on_notice, kyc_pending, subtitle: "22 active tenants · 2 on notice · 4 KYC pending" }
 *   tabs     [ { key, label, count } ]   (counts after search + floor, before the tab)
 *   floors   [ { floor_number, label, tenants } ]   (the "All floors" dropdown)
 *   tenants  [ { booking_id, user_id, name, initials, subtitle ("Student · SVIMS"), room_number, bed_number, room_bed ("102 · B2"),
 *                floor_number, phone, phone_display ("+91 94418 09443"), joined ("17 Feb 2026"), joined_date, rent,
 *                deposit_paid, deposit_total, deposit_label ("₹6,300/₹12,600" or "₹10,400"), deposit_complete,
 *                balance, balance_label, rent_status (Paid | Partial | Overdue | Due), overdue_days,
 *                on_notice, notice_last_day, kyc_verified, profile_image } ]
 *   showing  "Showing 5 of 22"
 *
 * Balance / rent status come from the SAME dues calculation the app uses (payments/pending_months_helper.php through
 * bootstrap.php), so the website and the app always agree. Daily guests are not here (they are in Daily Stays).
 *   Paid     nothing owed
 *   Partial  something paid towards the bill that is due, the rest still owed
 *   Overdue  the bill's due date has passed and nothing was paid towards it
 *   Due      only the next bill is owed and its date has not come yet
 */
header('Content-Type: application/json');
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]);
});

require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, get_pending_months(), owner_web_auth_user()

function tnOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function tnOrdinal($n) { $n = (int)$n; $s = ['th', 'st', 'nd', 'rd']; $v = $n % 100; return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]); }
function tnRs($v) { return "₹" . number_format((float)$v, 0); }

/* ---- owner ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) tnOut(["success" => false, "message" => $authErr], 401);

$in = array_merge($_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) tnOut(["success" => false, "message" => "property_id is required"], 400);
$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) tnOut(["success" => false, "message" => "You are not the owner of this property"], 403);

$q      = trim((string)($in['search'] ?? ($in['q'] ?? '')));   // the search box
$floorF = (isset($in['floor']) && $in['floor'] !== '' && $in['floor'] !== 'all') ? (int)$in['floor'] : null;
$tab    = strtolower(trim((string)($in['tab'] ?? 'all')));
if (!in_array($tab, ['all', 'unpaid', 'overdue', 'on_notice'], true)) $tab = 'all';
$sort   = strtolower(trim((string)($in['sort'] ?? 'room')));
$desc   = strtolower((string)($in['order'] ?? 'asc')) === 'desc';
$today  = date('Y-m-d');

/* ---- every current monthly tenant of the PG ---- */
$hasKyc = ($t = $conn->query("SHOW TABLES LIKE 'USER_KYC'")) && $t->num_rows > 0;
$st = $conn->prepare("
    SELECT b.booking_id, b.user_id, b.bed_number, b.start_date, b.rent_per_month, b.security_deposit, b.booking_status, b.end_date,
           u.name, u.phone, u.profile_image, u.occupation, u.profession, u.office_college_address, IFNULL(u.is_kyc_verified, 0) AS is_kyc_verified,
           " . ($hasKyc ? "(SELECT k.status FROM USER_KYC k WHERE k.user_id = u.user_id ORDER BY k.kyc_id DESC LIMIT 1)" : "NULL") . " AS kyc_status,
           r.room_number, r.floor_number,
           IFNULL((SELECT SUM(p.amount) FROM PAYMENTS p WHERE p.booking_id = b.booking_id AND p.payment_status = 'Completed'), 0) AS paid_total
    FROM BOOKINGS b
    JOIN USERS u ON u.user_id = b.user_id
    LEFT JOIN ROOM r ON r.room_id = b.room_id
    WHERE b.property_id = ?
      AND b.booking_status IN ('Approved','Active','Notice Given','Pending Clearance')
      AND IFNULL(b.booking_type, 'month') <> 'day'");
$st->bind_param("i", $property_id);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

/* the last day of an open notice, per booking */
$noticeLast = [];
try {
    $nc = [];
    $r = $conn->query("SHOW COLUMNS FROM notices");
    while ($r && ($c = $r->fetch_assoc())) $nc[$c['Field']] = true;
    $le = isset($nc['confirmed_last_date']) ? "COALESCE(n.confirmed_last_date, n.expected_vacate_date)" : "n.expected_vacate_date";
    $nq = $conn->prepare("SELECT n.booking_id, $le AS last_day FROM notices n JOIN BOOKINGS b ON b.booking_id = n.booking_id
                          WHERE b.property_id = ? AND n.status IN ('Pending','Approved') ORDER BY n.notice_id ASC");
    $nq->bind_param("i", $property_id);
    $nq->execute();
    $nr = $nq->get_result();
    while ($x = $nr->fetch_assoc()) $noticeLast[(int)$x['booking_id']] = $x['last_day'];
    $nq->close();
} catch (\Throwable $e) { /* notices table missing: no last days */ }

$all = [];
foreach ($rows as $b) {
    $bid = (int)$b['booking_id'];

    /* balance + status from the app's dues calculation */
    $owed = 0.0; $cur = null; $dueNow = 0.0;
    $pm = get_pending_months($conn, $bid, (float)$b['rent_per_month'], (float)$b['security_deposit'], $b['start_date']);
    foreach ($pm as $m) {
        $owed += (float)$m['pending'];
        if ($m['period_start'] <= $today) { $dueNow += (float)$m['pending']; if ((float)$m['pending'] > 0 && $cur === null) $cur = $m; }
    }
    $overdueDays = 0;
    if ($owed <= 0.001) {
        $status = 'Paid';
    } elseif ($dueNow > 0.001) {
        // the oldest bill that is due and not fully paid decides Partial / Overdue
        $overdueDays = max(0, (int)floor((strtotime($today) - strtotime($cur['due_date'])) / 86400));
        $status = ((float)$cur['paid'] > 0) ? 'Partial' : ($overdueDays > 0 ? 'Overdue' : 'Due');
    } else {
        $status = 'Due';   // only the next bill, not due yet
    }

    $depTotal = (float)$b['security_deposit'];
    $depPaid  = min((float)$b['paid_total'], $depTotal);
    $kycOk    = ((int)$b['is_kyc_verified'] === 1) || (strcasecmp((string)$b['kyc_status'], 'Verified') === 0);
    $onNotice = ($b['booking_status'] === 'Notice Given') || isset($noticeLast[$bid]);

    $work = trim((string)($b['profession'] ?: $b['occupation']));
    $org  = trim((string)$b['office_college_address']);
    if ($org !== '' && strpos($org, ',') !== false) $org = trim(strtok($org, ','));   // "SVIMS, Tirupati" -> "SVIMS"
    $subtitle = trim(implode(' · ', array_filter([$work !== '' ? ucfirst($work) : '', $org])));

    $name = trim((string)$b['name']);
    $parts = preg_split('/\s+/', $name);
    $initials = strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : mb_substr($parts[0] ?? '', 1, 1)));

    $ph = preg_replace('/\D/', '', (string)$b['phone']);
    if (strlen($ph) === 12 && substr($ph, 0, 2) === '91') $ph = substr($ph, 2);
    $phoneDisplay = strlen($ph) === 10 ? '+91 ' . substr($ph, 0, 5) . ' ' . substr($ph, 5) : (string)$b['phone'];

    $img = trim((string)$b['profile_image']);
    $all[] = [
        "booking_id"        => $bid,
        "user_id"           => (int)$b['user_id'],
        "name"              => $name,
        "initials"          => $initials,
        "subtitle"          => $subtitle !== '' ? $subtitle : null,
        "room_number"       => $b['room_number'],
        "bed_number"        => $b['bed_number'] !== null ? (int)$b['bed_number'] : null,
        "room_bed"          => trim(($b['room_number'] ?? '') . ($b['bed_number'] ? ' · B' . (int)$b['bed_number'] : '')),
        "floor_number"      => $b['floor_number'] !== null ? (int)$b['floor_number'] : null,
        "phone"             => $ph,
        "phone_display"     => $phoneDisplay,
        "joined_date"       => $b['start_date'],
        "joined"            => $b['start_date'] ? date('j M Y', strtotime($b['start_date'])) : null,
        "rent"              => round((float)$b['rent_per_month'], 2),
        "rent_label"        => tnRs($b['rent_per_month']),
        "deposit_paid"      => round($depPaid, 2),
        "deposit_total"     => round($depTotal, 2),
        "deposit_complete"  => $depPaid + 0.001 >= $depTotal,
        "deposit_label"     => ($depPaid + 0.001 >= $depTotal) ? tnRs($depTotal) : tnRs($depPaid) . '/' . tnRs($depTotal),
        "balance"           => round($owed, 2),
        "balance_label"     => tnRs($owed),
        "rent_status"       => $status,
        "overdue_days"      => $overdueDays,
        "on_notice"         => $onNotice,
        "notice_last_day"   => $noticeLast[$bid] ?? ($b['booking_status'] === 'Notice Given' ? $b['end_date'] : null),
        "kyc_verified"      => $kycOk,
        "profile_image"     => $img !== '' ? 'https://urneststay.in/' . ltrim(str_replace('../', '', $img), '/') : '',
    ];
}

/* ---- header counts (whole PG) ---- */
$onNoticeCount = count(array_filter($all, function ($t) { return $t['on_notice']; }));
$kycPending    = count(array_filter($all, function ($t) { return !$t['kyc_verified']; }));
$summary = [
    "active_tenants" => count($all),
    "on_notice"      => $onNoticeCount,
    "kyc_pending"    => $kycPending,
    "subtitle"       => count($all) . " active tenant" . (count($all) === 1 ? "" : "s") . " · " . $onNoticeCount . " on notice · " . $kycPending . " KYC pending",
];

/* ---- floors dropdown ---- */
$floors = [];
foreach ($all as $t) {
    $fn = (int)($t['floor_number'] ?? 0);
    if (!isset($floors[$fn])) $floors[$fn] = ["floor_number" => $fn, "label" => $fn > 0 ? tnOrdinal($fn) . " Floor" : "Ground / other", "tenants" => 0];
    $floors[$fn]['tenants']++;
}
ksort($floors);

/* ---- search + floor, then the tab counts, then the tab ---- */
$base = array_values(array_filter($all, function ($t) use ($q, $floorF) {
    if ($floorF !== null && (int)($t['floor_number'] ?? 0) !== $floorF) return false;
    if ($q === '') return true;
    $qq = mb_strtolower($q); $qd = preg_match('/^[\d\s+\-]+$/', $q) ? preg_replace('/\D/', '', $q) : '';   // phone search only for a number (3+ digits)
    if (strlen($qd) < 3) $qd = '';
    return mb_stripos($t['name'], $q) !== false
        || ($qd !== '' && strpos($t['phone'], $qd) !== false)
        || ($t['room_number'] !== null && mb_stripos((string)$t['room_number'], $qq) !== false);
}));
$isUnpaid  = function ($t) { return $t['balance'] > 0; };
$isOverdue = function ($t) { return $t['rent_status'] === 'Overdue'; };
$isNotice  = function ($t) { return $t['on_notice']; };
$tabs = [
    ["key" => "all",       "label" => "All",       "count" => count($base)],
    ["key" => "unpaid",    "label" => "Unpaid",    "count" => count(array_filter($base, $isUnpaid))],
    ["key" => "overdue",   "label" => "Overdue",   "count" => count(array_filter($base, $isOverdue))],
    ["key" => "on_notice", "label" => "On notice", "count" => count(array_filter($base, $isNotice))],
];
$list = $tab === 'unpaid' ? array_filter($base, $isUnpaid) : ($tab === 'overdue' ? array_filter($base, $isOverdue) : ($tab === 'on_notice' ? array_filter($base, $isNotice) : $base));
$list = array_values($list);

/* ---- sort ---- */
usort($list, function ($a, $b) use ($sort) {
    switch ($sort) {
        case 'name':    return strcasecmp($a['name'], $b['name']);
        case 'joined':  return strcmp((string)$a['joined_date'], (string)$b['joined_date']);
        case 'rent':    return $a['rent'] <=> $b['rent'];
        case 'balance': return $a['balance'] <=> $b['balance'];
        default:        return strnatcmp((string)$a['room_number'], (string)$b['room_number']) ?: (($a['bed_number'] ?? 0) <=> ($b['bed_number'] ?? 0));
    }
});
if ($desc) $list = array_reverse($list);

/* ---- Export (CSV) ---- */
if (strtolower((string)($in['format'] ?? '')) === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tenants-' . $property_id . '-' . $today . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel shows ₹ and names correctly
    fputcsv($out, ['Tenant', 'Occupation', 'Room', 'Bed', 'Phone', 'Joined', 'Rent', 'Deposit paid', 'Deposit total', 'Balance', 'Rent status', 'On notice', 'KYC']);
    foreach ($list as $t) {
        fputcsv($out, [$t['name'], $t['subtitle'], $t['room_number'], $t['bed_number'], $t['phone_display'], $t['joined'], $t['rent'],
                       $t['deposit_paid'], $t['deposit_total'], $t['balance'], $t['rent_status'], $t['on_notice'] ? 'Yes' : 'No', $t['kyc_verified'] ? 'Verified' : 'Pending']);
    }
    fclose($out);
    exit;
}

tnOut([
    "success"     => true,
    "property_id" => $property_id,
    "property"    => $prop['name'],
    "summary"     => $summary,
    "tabs"        => $tabs,
    "floors"      => array_values($floors),
    "filters"     => ["search" => $q, "floor" => $floorF, "tab" => $tab, "sort" => $sort, "order" => $desc ? 'desc' : 'asc'],
    "count"       => count($list),
    "total"       => count($all),
    "showing"     => "Showing " . count($list) . " of " . count($all),
    "tenants"     => $list,
]);

<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET or POST owner.urneststay.in/rooms/rooms.php?property_id=256      Header: Authorization: Bearer <jwt>
 * -----------------------------------------------------------------------------------------------------
 * The Rooms & Beds page of the owner web for ONE property: floors -> rooms -> beds (read only; the app's
 * property/fetch_rooms.php is not changed). Only the owner of the property can call it.
 *
 *   floor_chips  "All floors" + one chip per floor (the buttons above the bed map)
 *   Optional  floor=2  returns only the 2nd floor in floors[] (the summary and floor_chips stay for the whole property)
 *   summary   rooms, beds, occupied, vacant, on_notice, occupancy %, and how many beds are in each colour
 *   floors[]  label ("1st Floor"), beds, occupied, occupancy %, and its rooms
 *   room      sharing, bath, badge ("Full" / "1 vacant"), rent per bed, rent still pending, open complaints, beds[]
 *   bed       label "B1", status, and the tenant on it
 *
 * Bed status (the legend of the page):
 *   paid      nothing is pending
 *   partial   rent that is already due, and part of it has been paid
 *   due       rent that is already due and nothing paid
 *   due_soon  only a bill that falls later this month is pending (not late yet)
 *   notice    the tenant gave notice (the rent state is still sent in "rent_status")
 *   daily     a daily guest (stay_type DAILY, badge "D"); they pay per day, so no monthly rent state is worked out here
 *   vacant    nobody on the bed
 * The rent state comes from payments/pending_months_helper.php (get_pending_months), the same logic as the web
 * Dashboard's "Rent collection status", so both pages agree.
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

/* the support files are either directly in the subdomain root (../bootstrap.php) or in its api/ folder */
require_once is_file(__DIR__ . '/../bootstrap.php') ? __DIR__ . '/../bootstrap.php' : __DIR__ . '/../api/bootstrap.php';   // database ($conn) and JWT key ($secret_key) of the subdomain's dbconn.php / env.php, get_pending_months()

function rmOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function rmOrdinal($n) { $n = (int)$n; $s = ['th', 'st', 'nd', 'rd']; $v = $n % 100; return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]); }

/* ---- JWT auth ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) rmOut(["success" => false, "message" => $authErr], 401);

$property_id = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? 0);
if ($property_id <= 0) rmOut(["success" => false, "message" => "property_id is required"], 400);

$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) rmOut(["success" => false, "message" => "You are not the owner of this property"], 403);

$errors = [];
$today  = date('Y-m-d');
$LIVE   = "'Approved','Active','Notice Given','Pending Clearance'";

/* ---- rooms ---- */
$q = $conn->prepare("SELECT * FROM ROOM WHERE property_id = ? ORDER BY floor_number ASC, room_number ASC");   // * so deposit_per_bed is included once Add rooms has created that column
$q->bind_param("i", $property_id);
$q->execute();
$roomRows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();

/* ---- live bookings with their person (a booking whose person no longer exists is not shown) ---- */
$q = $conn->prepare("
    SELECT b.booking_id, b.room_id, b.bed_number, b.booking_status, b.booking_type, b.rent_per_month, b.security_deposit,
           b.start_date, b.notice_given_date, u.user_id, u.name, u.phone, u.profile_image
    FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id
    WHERE b.property_id = ? AND b.booking_status IN ($LIVE)
    ORDER BY b.start_date ASC, b.booking_id ASC");
$q->bind_param("i", $property_id);
$q->execute();
$bkRows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();

/* ---- open complaints per room ---- */
$tickets = [];
try {
    $q = $conn->prepare("SELECT room_id, COUNT(*) FROM TICKETS WHERE property_id = ? AND status IN ('New','Open','Accepted','InProgress') GROUP BY room_id");
    $q->bind_param("i", $property_id);
    $q->execute();
    $q->bind_result($tr, $tc);
    while ($q->fetch()) { $tickets[(int)$tr] = (int)$tc; }
    $q->close();
} catch (Throwable $e) { $errors[] = "complaints: " . $e->getMessage(); }

/* ---- the rent state of every tenant (one pass) ---- */
$byRoom = [];
foreach ($bkRows as $bk) {
    $isDaily = (($bk['booking_type'] ?? '') === 'day');
    $owedNow = 0.0; $owedLater = 0.0; $dueNow = false; $dueNowPaid = false;
    $rentStatus = null;
    if (!$isDaily) {
        try {
            $pm = get_pending_months($conn, (int)$bk['booking_id'], (float)$bk['rent_per_month'], (float)$bk['security_deposit'], $bk['start_date']);
            foreach ($pm as $m) {
                $pend = (float)$m['pending'];
                if ($pend <= 0) continue;
                if ($m['period_start'] <= $today) { $owedNow += $pend; $dueNow = true; if ((float)$m['paid'] > 0) $dueNowPaid = true; }
                else $owedLater += $pend;
            }
            if ($dueNow)            $rentStatus = $dueNowPaid ? 'partial' : 'due';
            elseif ($owedLater > 0) $rentStatus = 'due_soon';
            else                    $rentStatus = 'paid';
        } catch (Throwable $e) { $errors[] = "booking " . $bk['booking_id'] . ": " . $e->getMessage(); }
    }
    $img = trim((string)$bk['profile_image']);
    $byRoom[(int)$bk['room_id']][] = [
        "booking_id" => (int)$bk['booking_id'], "user_id" => (int)$bk['user_id'], "name" => $bk['name'], "phone" => $bk['phone'],
        "profile_image" => $img !== '' ? "https://urneststay.in/" . ltrim($img, '/') : "",
        "rent_per_month" => (float)$bk['rent_per_month'], "joined" => $bk['start_date'],
        "bed_number" => $bk['bed_number'] !== null ? (int)$bk['bed_number'] : null,
        "on_notice" => ($bk['booking_status'] === 'Notice Given'), "notice_given_date" => $bk['notice_given_date'],
        "is_daily" => $isDaily, "rent_status" => $rentStatus, "owed_now" => $owedNow, "owed_later" => $owedLater,
    ];
}

/* ---- build floors -> rooms -> beds ---- */
$floors = []; $S = ["rooms" => 0, "beds" => 0, "occupied" => 0, "on_notice" => 0];
$colours = ["paid" => 0, "partial" => 0, "due" => 0, "due_soon" => 0, "notice" => 0, "daily" => 0, "vacant" => 0];

foreach ($roomRows as $r) {
    $rid = (int)$r['room_id'];
    $cap = max(0, (int)$r['capacity']);
    $tenants = $byRoom[$rid] ?? [];

    // a tenant with a bed number sits on it; one without takes the lowest free bed (oldest first)
    $slots = []; for ($i = 1; $i <= $cap; $i++) $slots[$i] = null;
    $placed = [];
    foreach ($tenants as $ti => $t) {
        $bn = $t['bed_number'];
        if ($bn !== null && $bn >= 1 && $bn <= $cap && $slots[$bn] === null) { $slots[$bn] = $ti; $placed[$ti] = true; }
    }
    foreach ($tenants as $ti => $t) {
        if (!empty($placed[$ti])) continue;
        $put = false;
        foreach ($slots as $bn => $occ) { if ($occ === null) { $slots[$bn] = $ti; $put = true; break; } }
        if (!$put) $slots[count($slots) + 1] = $ti;   // more tenants than beds: still listed, after the last bed
    }

    $beds = []; $roomPending = 0.0; $roomUpcoming = 0.0; $occupiedHere = 0;
    foreach ($slots as $bn => $ti) {
        if ($ti === null) {
            $beds[] = ["bed_number" => $bn, "label" => "B" . $bn, "status" => "vacant", "rent_status" => null, "stay_type" => null, "badge" => null, "due_amount" => 0, "tenant" => null];
            $colours["vacant"]++;
            continue;
        }
        $t = $tenants[$ti]; $occupiedHere++;
        if ($t['is_daily'])          $status = 'daily';
        elseif ($t['on_notice'])     $status = 'notice';
        else                         $status = $t['rent_status'] ?: 'paid';
        $colours[$status] = ($colours[$status] ?? 0) + 1;
        if ($t['on_notice']) $S["on_notice"]++;
        $roomPending  += $t['owed_now'];
        $roomUpcoming += $t['owed_later'];
        $beds[] = [
            "bed_number" => $bn, "label" => "B" . $bn, "status" => $status, "rent_status" => $t['rent_status'],
            "stay_type" => $t['is_daily'] ? 'DAILY' : 'MONTHLY', "badge" => $t['is_daily'] ? 'D' : null,
            "due_amount" => round($t['owed_now'], 2),
            "tenant" => ["user_id" => $t['user_id'], "booking_id" => $t['booking_id'], "name" => $t['name'], "phone" => $t['phone'],
                         "profile_image" => $t['profile_image'], "rent_per_month" => $t['rent_per_month'], "joined" => $t['joined'],
                         "notice_given_date" => $t['notice_given_date']],
        ];
    }
    $vacantHere = max(0, $cap - $occupiedHere);

    $fn = (int)$r['floor_number'];
    if (!isset($floors[$fn])) $floors[$fn] = ["floor_number" => $fn, "label" => $fn > 0 ? rmOrdinal($fn) . " Floor" : "Other", "rooms_count" => 0, "beds" => 0, "occupied" => 0, "occupancy_percent" => 0, "rooms" => []];
    $floors[$fn]["rooms_count"]++; $floors[$fn]["beds"] += $cap; $floors[$fn]["occupied"] += $occupiedHere;
    $S["rooms"]++; $S["beds"] += $cap; $S["occupied"] += $occupiedHere;

    $floors[$fn]["rooms"][] = [
        "room_id" => $rid, "room_number" => $r['room_number'], "room_type" => $r['room_type'],
        "sharing" => $r['room_type'], "attached_bath" => (bool)$r['attached_bath'], "bath" => $r['attached_bath'] ? "Attached bath" : "Common bath",
        "capacity" => $cap, "occupied" => $occupiedHere, "vacant" => $vacantHere,
        "badge" => $vacantHere === 0 ? "Full" : ($vacantHere . " vacant"),
        "rent_per_bed" => (float)$r['rent_per_bed'],
        "deposit_per_bed" => isset($r['deposit_per_bed']) && $r['deposit_per_bed'] !== null ? (float)$r['deposit_per_bed'] : null,
        "pending" => round($roomPending, 2), "upcoming" => round($roomUpcoming, 2), "has_dues" => $roomPending > 0,
        "open_complaints" => $tickets[$rid] ?? 0,
        "beds" => $beds,
    ];
}

ksort($floors);
$floorsOut = [];
foreach ($floors as $f) {
    $f["occupancy_percent"] = $f["beds"] > 0 ? (int)round($f["occupied"] / $f["beds"] * 100) : 0;
    $floorsOut[] = $f;
}

/* the chips above the bed map: "All floors" + one per floor (always the whole property, even when one floor is asked for) */
$floorChips = [["floor_number" => null, "label" => "All floors", "rooms" => $S["rooms"], "beds" => $S["beds"], "occupied" => $S["occupied"]]];
foreach ($floorsOut as $f) {
    $floorChips[] = ["floor_number" => $f["floor_number"], "label" => $f["label"], "rooms" => $f["rooms_count"], "beds" => $f["beds"], "occupied" => $f["occupied"]];
}
/* optional: floor=2 returns only that floor (floor_number); without it every floor comes back */
$selectedFloor = null;
if (isset($_GET['floor']) || isset($_POST['floor'])) {
    $fv = trim((string)($_GET['floor'] ?? $_POST['floor']));
    if ($fv !== '' && is_numeric($fv)) {
        $selectedFloor = (int)$fv;
        $floorsOut = array_values(array_filter($floorsOut, function ($f) use ($selectedFloor) { return $f["floor_number"] === $selectedFloor; }));
    }
}

rmOut([
    "success"       => true,
    "property_id"   => $property_id,
    "property_name" => $prop['name'],
    "selected_floor" => $selectedFloor,
    "floor_chips"   => $floorChips,
    "summary"       => [
        "rooms" => $S["rooms"], "beds" => $S["beds"], "occupied" => $S["occupied"], "vacant" => max(0, $S["beds"] - $S["occupied"]),
        "on_notice" => $S["on_notice"], "occupancy_percent" => $S["beds"] > 0 ? (int)round($S["occupied"] / $S["beds"] * 100) : 0,
        "beds_by_status" => $colours,
    ],
    "floors" => $floorsOut,
    "errors" => $errors,
]);

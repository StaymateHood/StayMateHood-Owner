<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * POST owner.urneststay.in/rooms/add_rooms.php      Header: Authorization: Bearer <jwt>
 * ----------------------------------------------------------------------------------------
 * The "Add rooms" window of the owner web: one room or a run of identical rooms in one go. Only the owner of the property
 * can use it. (The app's property/add_room.php - one room per call - is not changed.)
 *
 * Send (form-data or JSON):
 *   property_id       required
 *   floor             required   floor number (1 = 1st Floor, 0 = ground / other)
 *   count             optional   how many rooms, 1-50 (default 1)
 *   room_type         required   the sharing, e.g. "2 Sharing"   (beds = the number in it)
 *   bathroom          required   "attached" or "common"          (also accepted: attached_bath = 1 / 0)
 *   rent_per_bed      required   rent per bed per month
 *   deposit_per_bed   optional   deposit per bed (saved with the room, used as the default when a tenant is added)
 *   preview           optional   1 = only show what would be created (room numbers, beds, monthly total); nothing is saved
 *
 * Room numbers follow the floor: the next number after the highest one on that floor (101..104 exist -> 105, 106, ...);
 * an empty floor starts at floor x 100 + 1. A number that already exists in the property is skipped, never duplicated.
 * All rooms are created together or not at all. If the sharing type is not yet in the PG's price list (the one the
 * Update Property screen shows) it is added there with this rent.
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
require_once is_file(__DIR__ . '/../bootstrap.php') ? __DIR__ . '/../bootstrap.php' : __DIR__ . '/../api/bootstrap.php';

function arOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function arOrdinal($n) { $n = (int)$n; $s = ['th', 'st', 'nd', 'rd']; $v = $n % 100; return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') arOut(["success" => false, "message" => "Use POST"], 405);

/* ---- JWT auth ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) arOut(["success" => false, "message" => $authErr], 401);

/* ---- input ---- */
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$in = array_merge($_GET, $_POST, $in);

$property_id = (int)($in['property_id'] ?? 0);
$floor       = isset($in['floor']) && $in['floor'] !== '' ? (int)$in['floor'] : (isset($in['floor_number']) && $in['floor_number'] !== '' ? (int)$in['floor_number'] : null);
$count       = isset($in['count']) && $in['count'] !== '' ? (int)$in['count'] : 1;
$room_type   = trim((string)($in['room_type'] ?? ''));
$preview     = !empty($in['preview']) && $in['preview'] !== '0' && $in['preview'] !== 'false';
$rent        = isset($in['rent_per_bed']) && $in['rent_per_bed'] !== '' ? (float)$in['rent_per_bed'] : null;
$deposit     = isset($in['deposit_per_bed']) && $in['deposit_per_bed'] !== '' ? (float)$in['deposit_per_bed'] : null;

$bathRaw = strtolower(trim((string)($in['bathroom'] ?? '')));
if ($bathRaw === 'attached') $attached = 1;
elseif ($bathRaw === 'common') $attached = 0;
elseif (isset($in['attached_bath']) && $in['attached_bath'] !== '') $attached = in_array(strtolower((string)$in['attached_bath']), ['1', 'true', 'yes', 'attached'], true) ? 1 : 0;
else $attached = null;

if ($property_id <= 0)            arOut(["success" => false, "message" => "property_id is required"], 400);
if ($floor === null || $floor < 0 || $floor > 100) arOut(["success" => false, "message" => "floor is required (0 or more)"], 400);
if ($count < 1 || $count > 50)    arOut(["success" => false, "message" => "How many rooms must be between 1 and 50"], 400);
if ($room_type === '' || !preg_match('/(\d+)/', $room_type, $m)) arOut(["success" => false, "message" => "room_type is required, e.g. \"2 Sharing\""], 400);
$capacity = (int)$m[1];
if ($capacity < 1 || $capacity > 20) arOut(["success" => false, "message" => "Sharing must be between 1 and 20 beds"], 400);
if ($attached === null)           arOut(["success" => false, "message" => "bathroom is required (attached or common)"], 400);
if ($rent === null || $rent <= 0) arOut(["success" => false, "message" => "rent_per_bed is required and must be more than 0"], 400);
if ($deposit !== null && $deposit < 0) arOut(["success" => false, "message" => "deposit_per_bed cannot be negative"], 400);

$st = $conn->prepare("SELECT name, room_type, rent_per_bed, rent_per_room, rent_per_day, property_category FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) arOut(["success" => false, "message" => "You are not the owner of this property"], 403);

/* ---- room numbers: after the highest number on that floor, skipping any that exist ---- */
$q = $conn->prepare("SELECT room_number, floor_number FROM ROOM WHERE property_id = ?");
$q->bind_param("i", $property_id);
$q->execute();
$existing = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();
$taken = []; $maxFloor = null; $maxAll = 0;
foreach ($existing as $e) {
    $rn = trim((string)$e['room_number']);
    $taken[strtolower($rn)] = true;
    if (ctype_digit($rn)) {
        $n = (int)$rn;
        if ($n > $maxAll) $maxAll = $n;
        if ((int)$e['floor_number'] === $floor && ($maxFloor === null || $n > $maxFloor)) $maxFloor = $n;
    }
}
$next = $maxFloor !== null ? $maxFloor + 1 : ($floor > 0 ? $floor * 100 + 1 : max($maxAll + 1, 1));
$numbers = [];
while (count($numbers) < $count) {
    if (!isset($taken[strtolower((string)$next)])) { $numbers[] = (string)$next; $taken[strtolower((string)$next)] = true; }
    $next++;
}

$floorLabel = $floor > 0 ? arOrdinal($floor) . " Floor" : "the ground / other floor";
$perRoomMax = (int)round($rent * $capacity);
$plan = [
    "floor" => $floor, "floor_label" => $floor > 0 ? arOrdinal($floor) . " Floor" : "Other", "count" => $count, "room_numbers" => $numbers,
    "room_type" => $room_type, "beds_per_room" => $capacity, "total_beds" => $capacity * $count,
    "bathroom" => $attached ? "attached" : "common", "rent_per_bed" => $rent, "deposit_per_bed" => $deposit,
    "monthly_per_room_when_full" => $perRoomMax, "monthly_total_when_full" => $perRoomMax * $count,
    "summary" => ($count === 1 ? "Creates Room " . $numbers[0] : "Creates Rooms " . $numbers[0] . " to " . end($numbers))
                 . " on " . $floorLabel . ": " . $capacity . " bed" . ($capacity > 1 ? "s" : "") . ($count > 1 ? " each" : "")
                 . ", up to ₹" . number_format($perRoomMax * $count) . " a month when full.",
];
if ($preview) arOut(["success" => true, "preview" => true, "plan" => $plan]);

/* ---- the deposit column (added the first time it is used; nothing else reads it yet) ---- */
$depositSaved = false;
if ($deposit !== null) {
    try {
        $c = $conn->query("SHOW COLUMNS FROM ROOM LIKE 'deposit_per_bed'");
        if ($c && $c->num_rows === 0) $conn->query("ALTER TABLE ROOM ADD COLUMN deposit_per_bed INT NULL DEFAULT NULL");
        $c = $conn->query("SHOW COLUMNS FROM ROOM LIKE 'deposit_per_bed'");
        $depositSaved = ($c && $c->num_rows > 0);
    } catch (Throwable $e) { $depositSaved = false; }
}

/* ---- create the rooms (all or none) ---- */
$rentInt = (int)round($rent);
$rentRoom = (float)($rentInt * $capacity);
$subCat = (string)($prop['property_category'] ?? '');
$now = date('Y-m-d H:i:s');
$created = [];
$conn->begin_transaction();
try {
    foreach ($numbers as $rn) {
        if ($depositSaved) {
            $ins = $conn->prepare("INSERT INTO ROOM (property_id, room_number, room_type, floor_number, property_sub_category, capacity, occupied, attached_bath,
                                    rent_per_bed, rent_per_room, availability_status, images, room_photos, features, created_at, updated_at, deposit_per_bed)
                                   VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 'Available', '', '', '', ?, ?, ?)");
            $dep = (int)round($deposit);
            $ins->bind_param("issisiiidssi", $property_id, $rn, $room_type, $floor, $subCat, $capacity, $attached, $rentInt, $rentRoom, $now, $now, $dep);
        } else {
            $ins = $conn->prepare("INSERT INTO ROOM (property_id, room_number, room_type, floor_number, property_sub_category, capacity, occupied, attached_bath,
                                    rent_per_bed, rent_per_room, availability_status, images, room_photos, features, created_at, updated_at)
                                   VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 'Available', '', '', '', ?, ?)");
            $ins->bind_param("issisiiidss", $property_id, $rn, $room_type, $floor, $subCat, $capacity, $attached, $rentInt, $rentRoom, $now, $now);
        }
        if (!$ins->execute()) throw new Exception("Room $rn: " . $ins->error);
        $created[] = ["room_id" => (int)$conn->insert_id, "room_number" => $rn, "floor" => $floor, "room_type" => $room_type,
                      "capacity" => $capacity, "bathroom" => $attached ? "attached" : "common", "rent_per_bed" => $rentInt];
        $ins->close();
    }

    /* a sharing type the PG's price list does not have yet is added to it (the list the Update Property screen shows) */
    $priceList = "unchanged";
    $types = array_values(array_filter(array_map('trim', explode(',', (string)$prop['room_type'])), function ($v) { return $v !== ''; }));
    if (!in_array($room_type, $types, true)) {
        $n = count($types);
        $beds = array_pad(array_map('trim', explode(',', (string)$prop['rent_per_bed'])), $n, '');
        $rooms = array_pad(array_map('trim', explode(',', (string)$prop['rent_per_room'])), $n, '');
        $days = array_pad(array_map('trim', explode(',', (string)$prop['rent_per_day'])), $n, '');
        $types[] = $room_type; $beds[] = (string)$rentInt; $rooms[] = (string)$rentInt; $days[] = '';   // the list keeps the room price equal to the bed price, as the Update Property screen does
        $pu = $conn->prepare("UPDATE PROPERTY SET room_type = ?, rent_per_bed = ?, rent_per_room = ?, rent_per_day = ?, updated_at = NOW() WHERE property_id = ?");
        $t1 = implode(',', $types); $t2 = implode(',', array_slice($beds, 0, count($types))); $t3 = implode(',', array_slice($rooms, 0, count($types))); $t4 = implode(',', array_slice($days, 0, count($types)));
        $pu->bind_param("ssssi", $t1, $t2, $t3, $t4, $property_id);
        if (!$pu->execute()) throw new Exception("Price list: " . $pu->error);
        $pu->close();
        $priceList = "sharing type added to the PG price list";
    }
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    arOut(["success" => false, "message" => "Nothing was created: " . $e->getMessage()], 500);
}

arOut([
    "success" => true,
    "message" => $count === 1 ? "Room " . $numbers[0] . " added" : $count . " rooms added (" . $numbers[0] . " to " . end($numbers) . ")",
    "plan"    => $plan,
    "rooms"   => $created,
    "deposit_saved" => $depositSaved,
    "price_list"    => $priceList,
]);

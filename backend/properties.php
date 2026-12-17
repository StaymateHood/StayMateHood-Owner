<?php require_once __DIR__ . '/cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET or POST owner.urneststay.in/properties.php      Header: Authorization: Bearer <jwt>
 * ----------------------------------------------------------------------------------------
 * The list of the logged-in owner's properties for the owner web (property switcher, "Properties" pages). The owner comes
 * from the token - nothing else has to be sent. Optional: property_id=256 returns just that property.
 * (The app's property/get_owner_propeties.php is not changed; this carries the same fields, same names, under "data",
 * plus the type, area, beds and occupancy the web needs.)
 *
 *   { "success": true, "count": 3, "data": [
 *       { "property_id", "name", "is_active", "status" ("LIVE"/"OFF"), "type" ("Ladies PG"), "pg_type", "tenant_type",
 *         "address", "area", "city", "since", "floor_number", "rating", "cover_image", "images": [],
 *         "description", "amenities": [], "food_menu": [], "security_deposit", "notice_period",
 *         "room_type": [], "rent_per_room": [], "rent_per_bed": [], "rent_per_day": [],
 *         "rooms", "beds", "occupied", "vacant", "occupancy_percent" } ] }
 * An owner with no property gets success true and an empty list (not an error).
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

require_once __DIR__ . '/bootstrap.php';   // database ($conn) and JWT key ($secret_key) of the subdomain's dbconn.php / env.php

function plOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function plList($v) { $v = trim((string)$v); return $v === '' ? [] : array_map('trim', explode(',', $v)); }

/* ---- JWT auth ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) plOut(["success" => false, "message" => $authErr], 401);

$only = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? 0);

if ($only > 0) {
    $q = $conn->prepare("SELECT * FROM PROPERTY WHERE owner_id = ? AND property_id = ? ORDER BY property_id ASC");
    $q->bind_param("ii", $owner_id, $only);
} else {
    $q = $conn->prepare("SELECT * FROM PROPERTY WHERE owner_id = ? ORDER BY name ASC, property_id ASC");
    $q->bind_param("i", $owner_id);
}
$q->execute();
$props = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();

/* beds / rooms of every property in one query */
$beds = [];
$q = $conn->prepare("SELECT r.property_id, COUNT(*), IFNULL(SUM(r.capacity), 0), IFNULL(SUM(r.occupied), 0)
                     FROM ROOM r JOIN PROPERTY p ON p.property_id = r.property_id WHERE p.owner_id = ? GROUP BY r.property_id");
$q->bind_param("i", $owner_id);
$q->execute();
$q->bind_result($bp, $bRooms, $bBeds, $bOcc);
while ($q->fetch()) { $beds[(int)$bp] = [(int)$bRooms, (int)$bBeds, (int)$bOcc]; }
$q->close();

$base = "https://urneststay.in/";
$data = [];
foreach ($props as $p) {
    $pid = (int)$p['property_id'];

    /* the weekly food menu, exactly as the app's list builds it */
    $foodMenu = [];
    $days = explode(",", (string)($p['Day'] ?? '')); $mtypes = explode(",", (string)($p['meal_type'] ?? '')); $mnames = explode(",", (string)($p['meal_name'] ?? ''));
    $ix = 0;
    foreach ($days as $d) {
        foreach ($mtypes as $mt) {
            if (isset($mnames[$ix]) && trim($d) !== '') $foodMenu[] = ['day' => trim($d), 'meal_type' => trim($mt), 'meal_name' => trim($mnames[$ix])];
            $ix++;
        }
    }

    $images = plList($p['images'] ?? '');
    $cover = trim((string)($p['cover_image'] ?? ''));
    if ($cover === '' && $images) $cover = $images[0];

    $pgType = trim((string)($p['PG_type'] ?? ''));
    $type = in_array($pgType, ['Gents', 'Ladies'], true) ? $pgType . ' PG' : (($p['property_category'] ?? '') ?: (($p['property_type'] ?? '') ?: 'Property'));
    $city = trim((string)($p['city'] ?? ''));
    $area = trim((string)($p['area'] ?? ''));
    $b = $beds[$pid] ?? [0, 0, 0];

    $data[] = [
        "property_id"      => $pid,
        "name"             => $p['name'],
        "is_active"        => (int)$p['is_active'],
        "status"           => ((int)$p['is_active'] === 1) ? "LIVE" : "OFF",
        "type"             => $type,
        "pg_type"          => $pgType,
        "tenant_type"      => $p['tenant_type'] ?? null,
        "address"          => $p['address'],
        "area"             => $area !== '' ? $area : $city,
        "city"             => $city,
        "since"            => !empty($p['created_at']) ? (int)date('Y', strtotime($p['created_at'])) : null,
        "floor_number"     => $p['floor_number'] ?? null,
        "rating"           => $p['Rating'] ?? ($p['rating'] ?? null),
        "cover_image"      => $cover !== '' ? $base . ltrim($cover, '/') : "",
        "images"           => $images,
        "description"      => $p['description'] ?? null,
        "amenities"        => plList($p['amenities'] ?? ''),
        "food_menu"        => $foodMenu,
        "security_deposit" => (float)($p['security_deposit'] ?? 0),
        "notice_period"    => (int)($p['notice_period'] ?? 0),
        "room_type"        => plList($p['room_type'] ?? ''),
        "rent_per_room"    => plList($p['rent_per_room'] ?? ''),
        "rent_per_bed"     => plList($p['rent_per_bed'] ?? ''),
        "rent_per_day"     => plList($p['rent_per_day'] ?? ''),
        "rooms"            => $b[0],
        "beds"             => $b[1],
        "occupied"         => $b[2],
        "vacant"           => max(0, $b[1] - $b[2]),
        "occupancy_percent" => $b[1] > 0 ? (int)round($b[2] / $b[1] * 100) : 0,
    ];
}

plOut(["success" => true, "count" => count($data), "data" => $data]);

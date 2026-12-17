<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/settings/wifi.php          Header: Authorization: Bearer <owner jwt>
 * -----------------------------------------------------------------------------------------------
 * Settings -> Wi-Fi tab of the owner website. Data only (the frontend writes "1st Floor", "updated 12 Oct", ...).
 *
 * GET ?property_id=242
 *   floors[]        one per floor that has rooms:
 *                   { floor_number, rooms, tenants, wifi_id, network_name, password, password_updated_at }  (wifi_id null = not set)
 *   common_areas[]  { wifi_id, area_name, network_name, password, password_updated_at }
 *   reminders       { on_move_out: true|false, every_days: 60 (0 = off) }
 *
 * POST form-data (no action)  - whatever is sent is saved:
 *   floor network     floor_number, network_name, password            (creates it, or changes that floor's)
 *   Change password   wifi_id, password  [, network_name]
 *   Add common area   area_name, network_name, password
 *   Reminders         on_move_out (1/0), every_days (0-365)
 *   -> the same data as GET
 * POST action=remove  wifi_id    (a common area - hidden, never deleted)
 *
 * Saved in: WIFI_NETWORKS (new table, created automatically), PROPERTY.wifi_moveout_reminder / wifi_reminder_days (new columns).
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function wfOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function wfQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) throw new Exception($conn->error);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function wfExec($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) throw new Exception($conn->error);
    if ($types !== '') $st->bind_param($types, ...$args);
    if (!$st->execute()) throw new Exception($st->error);
    $id = $st->insert_id;
    $st->close();
    return $id;
}

function wfEnsure($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS WIFI_NETWORKS (
        wifi_id             INT AUTO_INCREMENT PRIMARY KEY,
        property_id         INT NOT NULL,
        scope               VARCHAR(10) NOT NULL DEFAULT 'floor',
        floor_number        INT DEFAULT NULL,
        area_name           VARCHAR(60) DEFAULT NULL,
        network_name        VARCHAR(32) NOT NULL,
        password            VARCHAR(63) NOT NULL,
        password_updated_at DATETIME DEFAULT NULL,
        is_active           TINYINT(1) NOT NULL DEFAULT 1,
        created_by          INT DEFAULT NULL,
        created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at          DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_property (property_id, scope)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $have = [];
    $r = $conn->query("SHOW COLUMNS FROM PROPERTY");
    if ($r) while ($c = $r->fetch_assoc()) $have[strtolower($c['Field'])] = true;
    if (empty($have['wifi_moveout_reminder'])) $conn->query("ALTER TABLE PROPERTY ADD COLUMN wifi_moveout_reminder TINYINT(1) NOT NULL DEFAULT 1");
    if (empty($have['wifi_reminder_days']))    $conn->query("ALTER TABLE PROPERTY ADD COLUMN wifi_reminder_days SMALLINT NOT NULL DEFAULT 60");
}

function wfPage($conn, $pid) {
    /* floors = the floors this PG has rooms on; tenants = monthly tenants living there now */
    $floors = [];
    foreach (wfQ($conn, "SELECT r.floor_number, COUNT(DISTINCT r.room_id) AS rooms,
                                COUNT(DISTINCT CASE WHEN b.booking_id IS NOT NULL THEN b.booking_id END) AS tenants
                         FROM ROOM r
                         LEFT JOIN BOOKINGS b ON b.room_id = r.room_id AND IFNULL(b.booking_type, '') <> 'day'
                              AND b.booking_status IN ('Approved','Active','Notice Given')
                         WHERE r.property_id = ?
                         GROUP BY r.floor_number ORDER BY r.floor_number", "i", $pid) as $f) {
        $fn = $f['floor_number'] !== null ? (int)$f['floor_number'] : 0;
        $floors[$fn] = ["floor_number" => $fn, "rooms" => (int)$f['rooms'], "tenants" => (int)$f['tenants'],
                        "wifi_id" => null, "network_name" => null, "password" => null, "password_updated_at" => null];
    }
    $common = [];
    foreach (wfQ($conn, "SELECT wifi_id, scope, floor_number, area_name, network_name, password, password_updated_at
                         FROM WIFI_NETWORKS WHERE property_id = ? AND is_active = 1 ORDER BY scope, floor_number, wifi_id", "i", $pid) as $w) {
        if ($w['scope'] === 'floor') {
            $fn = (int)$w['floor_number'];
            if (!isset($floors[$fn])) $floors[$fn] = ["floor_number" => $fn, "rooms" => 0, "tenants" => 0];
            $floors[$fn]['wifi_id'] = (int)$w['wifi_id'];
            $floors[$fn]['network_name'] = $w['network_name'];
            $floors[$fn]['password'] = $w['password'];
            $floors[$fn]['password_updated_at'] = $w['password_updated_at'];
        } else {
            $common[] = ["wifi_id" => (int)$w['wifi_id'], "area_name" => $w['area_name'], "network_name" => $w['network_name'],
                         "password" => $w['password'], "password_updated_at" => $w['password_updated_at']];
        }
    }
    ksort($floors);
    $p = wfQ($conn, "SELECT wifi_moveout_reminder, wifi_reminder_days FROM PROPERTY WHERE property_id = ?", "i", $pid)[0];
    return [
        "success"      => true,
        "property_id"  => $pid,
        "floors"       => array_values($floors),
        "common_areas" => $common,
        "reminders"    => ["on_move_out" => (int)$p['wifi_moveout_reminder'] === 1, "every_days" => (int)$p['wifi_reminder_days']],
    ];
}

/* ---------------- request ---------------- */
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) wfOut(["success" => false, "message" => $authErr], 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : $_GET;
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) { $j = json_decode($raw, true); if (is_array($j)) $in = array_merge($in, $j); }
}

$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) wfOut(["success" => false, "message" => "property_id is required"], 400);
if (!wfQ($conn, "SELECT 1 FROM PROPERTY WHERE property_id = ? AND owner_id = ?", "ii", $property_id, $owner_id))
    wfOut(["success" => false, "message" => "Property not found for this owner"], 404);

wfEnsure($conn);

if ($method === 'GET') wfOut(wfPage($conn, $property_id));
if ($method !== 'POST') wfOut(["success" => false, "message" => "Use GET or POST"], 405);

$has = function ($k) use ($in) { return array_key_exists($k, $in) && trim((string)$in[$k]) !== ''; };
$name = $has('network_name') ? trim((string)$in['network_name']) : null;
$pass = $has('password') ? (string)$in['password'] : null;
if ($name !== null && mb_strlen($name) > 32) wfOut(["success" => false, "message" => "network_name can be at most 32 characters"], 422);
if ($pass !== null && (strlen($pass) < 8 || strlen($pass) > 63)) wfOut(["success" => false, "message" => "password must be 8 to 63 characters"], 422);

$wifi_id = (int)($in['wifi_id'] ?? 0);
$row = null;
if ($wifi_id > 0) {
    $r = wfQ($conn, "SELECT wifi_id, scope, network_name, password FROM WIFI_NETWORKS WHERE wifi_id = ? AND property_id = ? AND is_active = 1", "ii", $wifi_id, $property_id);
    if (!$r) wfOut(["success" => false, "message" => "Wi-Fi network not found in this property"], 404);
    $row = $r[0];
}

$action = strtolower(trim((string)($in['action'] ?? '')));
if ($action === 'remove') {
    if (!$row) wfOut(["success" => false, "message" => "wifi_id is required"], 422);
    if ($row['scope'] !== 'common') wfOut(["success" => false, "message" => "Only a common area can be removed - change a floor's password instead"], 422);
    wfExec($conn, "UPDATE WIFI_NETWORKS SET is_active = 0 WHERE wifi_id = ?", "i", $wifi_id);
    wfOut(wfPage($conn, $property_id));
}
if ($action !== '') wfOut(["success" => false, "message" => "action must be remove (or nothing to save)"], 422);

$did = false;

/* Change password / rename an existing network */
if ($row) {
    if ($name === null && $pass === null) wfOut(["success" => false, "message" => "Send password and/or network_name"], 422);
    $newName = $name ?? $row['network_name'];
    $newPass = $pass ?? $row['password'];
    $passChanged = $pass !== null && $pass !== $row['password'];
    wfExec($conn, "UPDATE WIFI_NETWORKS SET network_name = ?, password = ?" . ($passChanged ? ", password_updated_at = NOW()" : "") . " WHERE wifi_id = ?",
           "ssi", $newName, $newPass, $wifi_id);
    $did = true;
}
/* a floor's network (new, or replace that floor's) */
elseif (array_key_exists('floor_number', $in) && trim((string)$in['floor_number']) !== '') {
    if (!preg_match('/^-?\d+$/', trim((string)$in['floor_number']))) wfOut(["success" => false, "message" => "floor_number must be a whole number"], 422);
    $fn = (int)$in['floor_number'];
    if (!wfQ($conn, "SELECT 1 FROM ROOM WHERE property_id = ? AND IFNULL(floor_number, 0) = ? LIMIT 1", "ii", $property_id, $fn))
        wfOut(["success" => false, "message" => "This property has no rooms on floor $fn"], 422);
    $ex = wfQ($conn, "SELECT wifi_id, network_name, password FROM WIFI_NETWORKS WHERE property_id = ? AND scope = 'floor' AND floor_number = ? AND is_active = 1 LIMIT 1", "ii", $property_id, $fn);
    if ($ex) {
        $newName = $name ?? $ex[0]['network_name'];
        $newPass = $pass ?? $ex[0]['password'];
        $passChanged = $pass !== null && $pass !== $ex[0]['password'];
        wfExec($conn, "UPDATE WIFI_NETWORKS SET network_name = ?, password = ?" . ($passChanged ? ", password_updated_at = NOW()" : "") . " WHERE wifi_id = ?",
               "ssi", $newName, $newPass, $ex[0]['wifi_id']);
    } else {
        if ($name === null || $pass === null) wfOut(["success" => false, "message" => "network_name and password are required for a new floor network"], 422);
        wfExec($conn, "INSERT INTO WIFI_NETWORKS (property_id, scope, floor_number, network_name, password, password_updated_at, created_by)
                       VALUES (?, 'floor', ?, ?, ?, NOW(), ?)", "iissi", $property_id, $fn, $name, $pass, $owner_id);
    }
    $did = true;
}
/* Add common area */
elseif ($has('area_name')) {
    $area = mb_substr(trim((string)$in['area_name']), 0, 60);
    if ($name === null || $pass === null) wfOut(["success" => false, "message" => "area_name, network_name and password are required"], 422);
    if (wfQ($conn, "SELECT 1 FROM WIFI_NETWORKS WHERE property_id = ? AND scope = 'common' AND is_active = 1 AND LOWER(area_name) = LOWER(?)", "is", $property_id, $area))
        wfOut(["success" => false, "message" => "This common area already has a network - change its password instead"], 409);
    wfExec($conn, "INSERT INTO WIFI_NETWORKS (property_id, scope, area_name, network_name, password, password_updated_at, created_by)
                   VALUES (?, 'common', ?, ?, ?, NOW(), ?)", "isssi", $property_id, $area, $name, $pass, $owner_id);
    $did = true;
}

/* Reminders */
if (array_key_exists('on_move_out', $in)) {
    $b = strtolower(trim((string)$in['on_move_out']));
    if (in_array($b, ['1', 'true', 'yes', 'on'], true)) $v = 1;
    elseif (in_array($b, ['0', 'false', 'no', 'off', ''], true)) $v = 0;
    else wfOut(["success" => false, "message" => "on_move_out must be 1 or 0"], 422);
    wfExec($conn, "UPDATE PROPERTY SET wifi_moveout_reminder = ? WHERE property_id = ?", "ii", $v, $property_id);
    $did = true;
}
if (array_key_exists('every_days', $in)) {
    $d = trim((string)$in['every_days']);
    if (!preg_match('/^\d+$/', $d) || (int)$d > 365) wfOut(["success" => false, "message" => "every_days must be a whole number from 0 to 365 (0 = off)"], 422);
    wfExec($conn, "UPDATE PROPERTY SET wifi_reminder_days = ? WHERE property_id = ?", "ii", (int)$d, $property_id);
    $did = true;
}

if (!$did) wfOut(["success" => false, "message" => "Send wifi_id + password, floor_number + network_name + password, area_name + network_name + password, or on_move_out / every_days"], 422);
wfOut(wfPage($conn, $property_id));

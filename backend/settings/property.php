<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/settings/property.php          Header: Authorization: Bearer <owner jwt>
 * -----------------------------------------------------------------------------------------------------
 * Settings -> Property tab of the owner website (PG name, Type, Contact number, Address, PG code).
 * Data only - the page's text and labels are the frontend's.
 *
 * GET  ?property_id=242
 *   property { property_id, name, pg_type, contact_number, owner_phone, address, area, landmark, city, state,
 *              zip_code, pg_code, updated_at }
 *     pg_type        PROPERTY.PG_type: Gents | Ladies | Coliving (null if never set)
 *     contact_number the PG's own contact number; the owner's login mobile until one is saved
 *     pg_code        URN-PG-<property_id, 4 digits> - the code tenants and suppliers connect with
 *
 * POST form-data   "Save changes"  (send only what changed; anything not sent stays as it is)
 *   property_id (required), name, pg_type (Gents | Ladies | Coliving), contact_number (10 digits, +91 / spaces ok),
 *   address, area, landmark, city, state, zip_code
 *   -> { success, property { ...same as GET } }
 *
 * The owner comes from the token. "Discard" = just GET again.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function spOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

/* the PG's own contact number (new column, added once; nothing else changes) */
function spEnsureContactColumn($conn) {
    $r = $conn->query("SHOW COLUMNS FROM PROPERTY LIKE 'contact_number'");
    if ($r && $r->num_rows === 0) $conn->query("ALTER TABLE PROPERTY ADD COLUMN contact_number VARCHAR(20) NULL DEFAULT NULL");
}

function spLoad($conn, $property_id, $owner_id) {
    $st = $conn->prepare("SELECT p.*, u.phone AS owner_phone FROM PROPERTY p LEFT JOIN USERS u ON u.user_id = p.owner_id
                          WHERE p.property_id = ? AND p.owner_id = ? LIMIT 1");
    $st->bind_param("ii", $property_id, $owner_id);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$p) return null;
    $own = ($p['contact_number'] ?? null);
    return [
        "property_id"    => (int)$p['property_id'],
        "name"           => $p['name'],
        "pg_type"        => $p['PG_type'] !== '' ? $p['PG_type'] : null,
        "contact_number" => ($own !== null && $own !== '') ? $own : $p['owner_phone'],
        "owner_phone"    => $p['owner_phone'],
        "address"        => $p['address'],
        "area"           => $p['area'],
        "landmark"       => $p['landmark'],
        "city"           => $p['city'],
        "state"          => $p['state'],
        "zip_code"       => $p['zip_code'],
        "pg_code"        => 'URN-PG-' . str_pad((string)(int)$p['property_id'], 4, '0', STR_PAD_LEFT),
        "updated_at"     => $p['updated_at'],
    ];
}

$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) spOut(["success" => false, "message" => $authErr], 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : $_GET;
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) { $j = json_decode($raw, true); if (is_array($j)) $in = array_merge($in, $j); }
}

$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) spOut(["success" => false, "message" => "property_id is required"], 400);

spEnsureContactColumn($conn);

if ($method === 'GET') {
    $p = spLoad($conn, $property_id, $owner_id);
    if (!$p) spOut(["success" => false, "message" => "Property not found for this owner"], 404);
    spOut(["success" => true, "property" => $p]);
}

if ($method !== 'POST') spOut(["success" => false, "message" => "Use GET or POST"], 405);

if (!spLoad($conn, $property_id, $owner_id)) spOut(["success" => false, "message" => "Property not found for this owner"], 404);

$set = []; $types = ''; $vals = [];

if (array_key_exists('name', $in)) {
    $name = trim((string)$in['name']);
    if ($name === '') spOut(["success" => false, "message" => "name cannot be empty"], 422);
    if (mb_strlen($name) > 255) spOut(["success" => false, "message" => "name is too long"], 422);
    $set[] = "name = ?"; $types .= 's'; $vals[] = $name;
}

if (array_key_exists('pg_type', $in)) {
    $t = strtolower(trim(preg_replace('/\s*pg\s*$/i', '', (string)$in['pg_type'])));   // "Gents PG" -> gents
    $map = ['gents' => 'Gents', 'ladies' => 'Ladies', 'coliving' => 'Coliving', 'co-living' => 'Coliving'];
    if (!isset($map[$t])) spOut(["success" => false, "message" => "pg_type must be Gents, Ladies or Coliving"], 422);
    $set[] = "PG_type = ?"; $types .= 's'; $vals[] = $map[$t];
}

if (array_key_exists('contact_number', $in)) {
    $d = preg_replace('/\D+/', '', (string)$in['contact_number']);
    if (strlen($d) === 12 && substr($d, 0, 2) === '91') $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    if (!preg_match('/^[6-9]\d{9}$/', $d)) spOut(["success" => false, "message" => "contact_number must be a valid 10-digit mobile number"], 422);
    $set[] = "contact_number = ?"; $types .= 's'; $vals[] = $d;
}

if (array_key_exists('address', $in)) {
    $a = trim((string)$in['address']);
    if ($a === '') spOut(["success" => false, "message" => "address cannot be empty"], 422);
    $set[] = "address = ?"; $types .= 's'; $vals[] = mb_substr($a, 0, 255);
}

foreach (['area' => 255, 'landmark' => 255, 'city' => 100, 'state' => 100, 'zip_code' => 20] as $col => $max) {
    if (!array_key_exists($col, $in)) continue;
    $v = trim((string)$in[$col]);
    if ($col === 'zip_code' && $v !== '' && !preg_match('/^\d{6}$/', $v)) spOut(["success" => false, "message" => "zip_code must be 6 digits"], 422);
    $set[] = "$col = ?"; $types .= 's'; $vals[] = mb_substr($v, 0, $max);
}

if (!$set) spOut(["success" => false, "message" => "Nothing to save"], 422);

$set[] = "updated_at = NOW()";
$sql = "UPDATE PROPERTY SET " . implode(', ', $set) . " WHERE property_id = ? AND owner_id = ?";
$types .= 'ii'; $vals[] = $property_id; $vals[] = $owner_id;
$st = $conn->prepare($sql);
$st->bind_param($types, ...$vals);
if (!$st->execute()) spOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
$st->close();

spOut(["success" => true, "property" => spLoad($conn, $property_id, $owner_id)]);

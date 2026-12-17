<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/settings/rent_rules.php          Header: Authorization: Bearer <owner jwt>
 * -------------------------------------------------------------------------------------------------------
 * Settings -> Rent rules tab of the owner website. Data only - the page's text and labels are the frontend's.
 *
 * GET  ?property_id=242
 *   rent_rules {
 *     property_id,
 *     bill_day             PROPERTY.monthly_rental_cycle (the existing column the app already saves)   1-28
 *     due_day              PROPERTY.rent_due_day        (new)  1-28, null = not set
 *     grace_days           PROPERTY.grace_period_days   (new)  days after the due day
 *     late_fee_per_day     PROPERTY.late_fee_per_day    (new)  0 = off
 *     notice_period_days   PROPERTY.notice_period       (the existing column)
 *     deposit_multiplier   PROPERTY.deposit_multiplier  (new)  e.g. 1.8 = 1.8 x rent, null = not set
 *     prorate_first_month  PROPERTY.prorate_first_month (new)  true | false  (default true = how bills work today)
 *     security_deposit     PROPERTY.security_deposit    (existing fixed amount the app uses - read only here)
 *     updated_at
 *   }
 *
 * POST form-data  "Save changes"  (send only what changed; anything not sent stays as it is)
 *   property_id (required), bill_day, due_day, grace_days, late_fee_per_day, notice_period_days,
 *   deposit_multiplier, prorate_first_month (1/0, true/false)
 *   -> { success, rent_rules { ...same as GET } }
 *
 * New columns are added to PROPERTY once, automatically (nothing existing changes). "Discard" = just GET again.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function rrOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

function rrEnsureColumns($conn) {
    $want = [
        'rent_due_day'        => "TINYINT NULL DEFAULT NULL",
        'grace_period_days'   => "SMALLINT NOT NULL DEFAULT 0",
        'late_fee_per_day'    => "DECIMAL(10,2) NOT NULL DEFAULT 0",
        'deposit_multiplier'  => "DECIMAL(5,2) NULL DEFAULT NULL",
        'prorate_first_month' => "TINYINT(1) NOT NULL DEFAULT 1",
    ];
    $have = [];
    $r = $conn->query("SHOW COLUMNS FROM PROPERTY");
    if ($r) while ($c = $r->fetch_assoc()) $have[strtolower($c['Field'])] = true;
    foreach ($want as $col => $def) if (empty($have[$col])) $conn->query("ALTER TABLE PROPERTY ADD COLUMN $col $def");
}

function rrLoad($conn, $property_id, $owner_id) {
    $st = $conn->prepare("SELECT property_id, monthly_rental_cycle, rent_due_day, grace_period_days, late_fee_per_day, notice_period,
                                 deposit_multiplier, prorate_first_month, security_deposit, updated_at
                          FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
    $st->bind_param("ii", $property_id, $owner_id);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$p) return null;
    return [
        "property_id"         => (int)$p['property_id'],
        "bill_day"            => $p['monthly_rental_cycle'] !== null ? (int)$p['monthly_rental_cycle'] : null,
        "due_day"             => $p['rent_due_day'] !== null ? (int)$p['rent_due_day'] : null,
        "grace_days"          => (int)$p['grace_period_days'],
        "late_fee_per_day"    => (float)$p['late_fee_per_day'],
        "notice_period_days"  => $p['notice_period'] !== null ? (int)$p['notice_period'] : null,
        "deposit_multiplier"  => $p['deposit_multiplier'] !== null ? (float)$p['deposit_multiplier'] : null,
        "prorate_first_month" => (int)$p['prorate_first_month'] === 1,
        "security_deposit"    => $p['security_deposit'] !== null ? (float)$p['security_deposit'] : null,
        "updated_at"          => $p['updated_at'],
    ];
}

$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) rrOut(["success" => false, "message" => $authErr], 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : $_GET;
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) { $j = json_decode($raw, true); if (is_array($j)) $in = array_merge($in, $j); }
}

$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) rrOut(["success" => false, "message" => "property_id is required"], 400);

rrEnsureColumns($conn);

if ($method === 'GET') {
    $r = rrLoad($conn, $property_id, $owner_id);
    if (!$r) rrOut(["success" => false, "message" => "Property not found for this owner"], 404);
    rrOut(["success" => true, "rent_rules" => $r]);
}
if ($method !== 'POST') rrOut(["success" => false, "message" => "Use GET or POST"], 405);
if (!rrLoad($conn, $property_id, $owner_id)) rrOut(["success" => false, "message" => "Property not found for this owner"], 404);

$set = []; $types = ''; $vals = [];
/* field sent => [column, min, max, integer?] */
$numbers = [
    'bill_day'           => ['monthly_rental_cycle', 1, 28,    true],
    'due_day'            => ['rent_due_day',         1, 28,    true],
    'grace_days'         => ['grace_period_days',    0, 60,    true],
    'late_fee_per_day'   => ['late_fee_per_day',     0, 10000, false],
    'notice_period_days' => ['notice_period',        0, 365,   true],
    'deposit_multiplier' => ['deposit_multiplier',   0, 12,    false],
];
foreach ($numbers as $field => [$col, $min, $max, $isInt]) {
    if (!array_key_exists($field, $in)) continue;
    $v = trim((string)$in[$field]);
    if ($v === '' && in_array($field, ['due_day', 'deposit_multiplier'], true)) {   // these two may be cleared
        $set[] = "$col = NULL";
        continue;
    }
    $ok = $isInt ? preg_match('/^\d+$/', $v) : is_numeric($v);
    if (!$ok || (float)$v < $min || (float)$v > $max)
        rrOut(["success" => false, "message" => "$field must be " . ($isInt ? "a whole number" : "a number") . " from $min to $max"], 422);
    $set[] = "$col = ?";
    if ($isInt) { $types .= 'i'; $vals[] = (int)$v; } else { $types .= 'd'; $vals[] = round((float)$v, 2); }
}

if (array_key_exists('prorate_first_month', $in)) {
    $b = strtolower(trim((string)$in['prorate_first_month']));
    if (in_array($b, ['1', 'true', 'yes', 'on'], true)) $pv = 1;
    elseif (in_array($b, ['0', 'false', 'no', 'off', ''], true)) $pv = 0;
    else rrOut(["success" => false, "message" => "prorate_first_month must be 1 or 0"], 422);
    $set[] = "prorate_first_month = ?"; $types .= 'i'; $vals[] = $pv;
}

if (!$set) rrOut(["success" => false, "message" => "Nothing to save"], 422);

$set[] = "updated_at = NOW()";
$types .= 'ii'; $vals[] = $property_id; $vals[] = $owner_id;
$st = $conn->prepare("UPDATE PROPERTY SET " . implode(', ', $set) . " WHERE property_id = ? AND owner_id = ?");
$st->bind_param($types, ...$vals);
if (!$st->execute()) rrOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
$st->close();

rrOut(["success" => true, "rent_rules" => rrLoad($conn, $property_id, $owner_id)]);

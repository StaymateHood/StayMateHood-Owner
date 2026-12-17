<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/settings/payments.php          Header: Authorization: Bearer <owner jwt>
 * ---------------------------------------------------------------------------------------------------
 * Settings -> Payments tab of the owner website (UPI ID, Bank account, Accepted methods). Data only.
 *
 * GET  ?property_id=242
 *   payments {
 *     property_id,
 *     upi_id, upi_payee_name, is_upi_verified       PROPERTY (the same columns the app saves)
 *     bank_name, bank_account_holder, bank_ifsc,
 *     bank_account_last4                            the full account number is never sent back
 *     accept_upi, accept_cash, accept_bank          true | false
 *     updated_at
 *   }
 *
 * POST form-data  "Save changes"  (send only what changed; anything not sent stays as it is)
 *   property_id (required)
 *   upi_id               name@bank  ("" clears it). A changed UPI ID is saved as not verified (is_upi_verified = 0).
 *   upi_payee_name       optional
 *   bank_name            e.g. Axis Bank
 *   bank_account_number  9-18 digits ("" clears all bank details)
 *   bank_ifsc            e.g. UTIB0001234
 *   bank_account_holder  optional
 *   accept_upi, accept_cash, accept_bank   1 / 0 (at least one must stay on)
 *   -> { success, payments { ...same as GET } }
 *
 * New PROPERTY columns (added once, automatically): bank_name, bank_account_number, bank_ifsc, bank_account_holder,
 * accept_upi, accept_cash, accept_bank. "Discard" = just GET again.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function pyOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

function pyEnsureColumns($conn) {
    $want = [
        'bank_name'           => "VARCHAR(100) NULL DEFAULT NULL",
        'bank_account_number' => "VARCHAR(20) NULL DEFAULT NULL",
        'bank_ifsc'           => "VARCHAR(11) NULL DEFAULT NULL",
        'bank_account_holder' => "VARCHAR(120) NULL DEFAULT NULL",
        'accept_upi'          => "TINYINT(1) NOT NULL DEFAULT 1",
        'accept_cash'         => "TINYINT(1) NOT NULL DEFAULT 1",
        'accept_bank'         => "TINYINT(1) NOT NULL DEFAULT 1",
    ];
    $have = [];
    $r = $conn->query("SHOW COLUMNS FROM PROPERTY");
    if ($r) while ($c = $r->fetch_assoc()) $have[strtolower($c['Field'])] = true;
    foreach ($want as $col => $def) if (empty($have[$col])) $conn->query("ALTER TABLE PROPERTY ADD COLUMN $col $def");
}

function pyLoad($conn, $property_id, $owner_id) {
    $st = $conn->prepare("SELECT property_id, upi_id, upi_payee_name, is_upi_verified, bank_name, bank_account_number, bank_ifsc,
                                 bank_account_holder, accept_upi, accept_cash, accept_bank, updated_at
                          FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
    $st->bind_param("ii", $property_id, $owner_id);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$p) return null;
    $acc = (string)($p['bank_account_number'] ?? '');
    $blank = function ($v) { return ($v === null || trim((string)$v) === '') ? null : $v; };
    return [
        "property_id"         => (int)$p['property_id'],
        "upi_id"              => $blank($p['upi_id']),
        "upi_payee_name"      => $blank($p['upi_payee_name']),
        "is_upi_verified"     => (int)$p['is_upi_verified'] === 1,
        "bank_name"           => $blank($p['bank_name']),
        "bank_account_holder" => $blank($p['bank_account_holder']),
        "bank_ifsc"           => $blank($p['bank_ifsc']),
        "bank_account_last4"  => $acc !== '' ? substr($acc, -4) : null,
        "accept_upi"          => (int)$p['accept_upi'] === 1,
        "accept_cash"         => (int)$p['accept_cash'] === 1,
        "accept_bank"         => (int)$p['accept_bank'] === 1,
        "updated_at"          => $p['updated_at'],
    ];
}

$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) pyOut(["success" => false, "message" => $authErr], 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : $_GET;
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) { $j = json_decode($raw, true); if (is_array($j)) $in = array_merge($in, $j); }
}

$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) pyOut(["success" => false, "message" => "property_id is required"], 400);

pyEnsureColumns($conn);

$cur = pyLoad($conn, $property_id, $owner_id);
if (!$cur) pyOut(["success" => false, "message" => "Property not found for this owner"], 404);
if ($method === 'GET') pyOut(["success" => true, "payments" => $cur]);
if ($method !== 'POST') pyOut(["success" => false, "message" => "Use GET or POST"], 405);

$set = []; $types = ''; $vals = [];
$add = function ($col, $t, $v) use (&$set, &$types, &$vals) { $set[] = "$col = ?"; $types .= $t; $vals[] = $v; };

/* UPI */
if (array_key_exists('upi_id', $in)) {
    $upi = trim((string)$in['upi_id']);
    if ($upi !== '' && !preg_match('/^[a-zA-Z0-9._\-]{2,}@[a-zA-Z]{2,}$/', $upi))
        pyOut(["success" => false, "message" => "upi_id must look like name@bank"], 422);
    $add('upi_id', 's', $upi);   // upi_id is NOT NULL in PROPERTY: cleared = ''
    if (strcasecmp($upi, (string)$cur['upi_id']) !== 0) $add('is_upi_verified', 'i', 0);
}
if (array_key_exists('upi_payee_name', $in)) $add('upi_payee_name', 's', mb_substr(trim((string)$in['upi_payee_name']), 0, 120));

/* Bank */
if (array_key_exists('bank_account_number', $in)) {
    $acc = preg_replace('/\s+/', '', (string)$in['bank_account_number']);
    if ($acc === '') {
        foreach (['bank_name', 'bank_account_number', 'bank_ifsc', 'bank_account_holder'] as $c) $set[] = "$c = NULL";
    } else {
        if (!preg_match('/^\d{9,18}$/', $acc)) pyOut(["success" => false, "message" => "bank_account_number must be 9 to 18 digits"], 422);
        $add('bank_account_number', 's', $acc);
    }
}
$clearingBank = isset($acc) && $acc === '';
if (!$clearingBank) {
    if (array_key_exists('bank_ifsc', $in)) {
        $ifsc = strtoupper(trim((string)$in['bank_ifsc']));
        if ($ifsc !== '' && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) pyOut(["success" => false, "message" => "bank_ifsc must look like UTIB0001234"], 422);
        $add('bank_ifsc', 's', $ifsc !== '' ? $ifsc : null);
    }
    if (array_key_exists('bank_name', $in)) {
        $bn = mb_substr(trim((string)$in['bank_name']), 0, 100);
        $add('bank_name', 's', $bn !== '' ? $bn : null);
    }
    if (array_key_exists('bank_account_holder', $in)) {
        $bh = mb_substr(trim((string)$in['bank_account_holder']), 0, 120);
        $add('bank_account_holder', 's', $bh !== '' ? $bh : null);
    }
    /* a new account number needs its IFSC */
    if (isset($acc) && $acc !== '' && !array_key_exists('bank_ifsc', $in) && $cur['bank_ifsc'] === null)
        pyOut(["success" => false, "message" => "bank_ifsc is required with a new bank account"], 422);
}

/* Accepted methods */
$flag = function ($k) use ($in) {
    $b = strtolower(trim((string)$in[$k]));
    if (in_array($b, ['1', 'true', 'yes', 'on'], true)) return 1;
    if (in_array($b, ['0', 'false', 'no', 'off', ''], true)) return 0;
    pyOut(["success" => false, "message" => "$k must be 1 or 0"], 422);
};
$methods = ['accept_upi' => $cur['accept_upi'] ? 1 : 0, 'accept_cash' => $cur['accept_cash'] ? 1 : 0, 'accept_bank' => $cur['accept_bank'] ? 1 : 0];
foreach (array_keys($methods) as $k) if (array_key_exists($k, $in)) { $methods[$k] = $flag($k); $add($k, 'i', $methods[$k]); }
if (array_sum($methods) === 0) pyOut(["success" => false, "message" => "Keep at least one accepted method on"], 422);

if (!$set) pyOut(["success" => false, "message" => "Nothing to save"], 422);

$set[] = "updated_at = NOW()";
$types .= 'ii'; $vals[] = $property_id; $vals[] = $owner_id;
$st = $conn->prepare("UPDATE PROPERTY SET " . implode(', ', $set) . " WHERE property_id = ? AND owner_id = ?");
$st->bind_param($types, ...$vals);
if (!$st->execute()) pyOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
$st->close();

pyOut(["success" => true, "payments" => pyLoad($conn, $property_id, $owner_id)]);

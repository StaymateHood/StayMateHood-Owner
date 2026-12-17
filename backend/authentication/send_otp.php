<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
header('Content-Type: application/json');
require_once __DIR__ . '/../bootstrap.php';   // the SAME database (and key) as every other website API - see config.php api_root

/* ===== WhatsApp OTP gateway (mandibook / BUZWAP) config ===== */
$WA_BASE   = 'http://whatsapp.mandibook.com/api/sendmsgutil.php';
$WA_USER   = 'UR_NEST';
$WA_PASS   = '123456';
$WA_SENDER = 'BUZWAP';
$WA_TEXT   = 'ur_auth';   // approved WhatsApp template name
$WA_PRIORITY = 'wa';
$WA_STYPE  = 'auth';

// Get form data
$phone            = $_POST['phone'] ?? '';
$verification_type = $_POST['verification_type'] ?? '';
$account_type     = $_POST['account_type'] ?? '';

// ignore stray spaces (a value typed as " partner" or " 9700652567" must not miss the match, or create a second user)
$phone             = trim((string)$phone);
$account_type      = trim((string)$account_type);
$verification_type = trim((string)$verification_type);

// Partner (supplier): sign in and sign up are the same first step - the mobile number gets an OTP. Whether the person is
// already a registered partner is decided AFTER the OTP is verified (see verify_otp_phone.php: partner.next_step).
// A name (optional) is only saved on a brand-new account.
$p_name = trim((string)($_POST['name'] ?? ''));

if (trim($phone) === '') {
    echo json_encode(["success" => false, "message" => "Phone is required."]);
    exit;
}

// Check user existence and role
$user_stmt = $conn->prepare("SELECT user_id, user_type FROM USERS WHERE phone = ? LIMIT 1");
$user_stmt->bind_param("s", $phone);
$user_stmt->execute();
$user_result = $user_stmt->get_result();
$is_new_user = false;
if ($user_result->num_rows === 0) {
    // New signup: create the user (same as the old signup_signin.php) when a
    // valid account type is sent; otherwise keep the old "User not found."
    if (!in_array($account_type, ['owner', 'tenant', 'partner'], true)) {
        echo json_encode(["success" => false, "message" => "User not found."]);
        exit;
    }
    $new_stmt = $conn->prepare(
        "INSERT INTO USERS (phone, user_type, is_active, created_at) VALUES (?, ?, 1, NOW())"
    );
    $new_stmt->bind_param("ss", $phone, $account_type);
    if (!$new_stmt->execute()) {
        echo json_encode(["success" => false, "message" => "Failed to create user: " . $conn->error]);
        exit;
    }
    $user_id     = $conn->insert_id;
    $user_type   = $account_type;
    $is_new_user = true;
    $new_stmt->close();
    if ($account_type === 'partner' && $p_name !== '') {
        $nm = $conn->prepare("UPDATE USERS SET name = ? WHERE user_id = ?");
        $nm->bind_param("si", $p_name, $user_id);
        $nm->execute();
        $nm->close();
    }
} else {
    $user_row  = $user_result->fetch_assoc();
    $user_id   = $user_row['user_id'];
    $user_type = $user_row['user_type'];
}

// Role check — user_type may be a comma list like "tenant,owner"
$roles = !empty($user_type) ? array_map('trim', explode(',', $user_type)) : [];
// ONE number for every role: a tenant can also log in as an owner (and an owner as a tenant / partner) - the missing
// role is added once the OTP is verified (verify_otp_phone.php). Only an unknown account_type is refused.
if ($account_type !== '' && !in_array($account_type, $roles) && !in_array($account_type, ['owner', 'tenant', 'partner'], true)) {
    echo json_encode([
        "success" => false,
        "message" => "Account type mismatch. Please use the correct account type."
    ]);
    exit;
}

/* DELETED ACCOUNT (Delete Account = soft delete). A role the user deleted does not get an OTP / a login any more:
   the reply says ACCOUNT_DELETED so the app can show "This account was deleted". Only when the user taps
   "Restore my account" does the app send restore=1 (on send_otp AND verify_otp_phone) - then the normal login
   brings the account back. */
$__restore = in_array(strtolower(trim((string)($_POST['restore'] ?? ''))), ['1', 'true', 'yes'], true);
if (!empty($user_id) && in_array($account_type, ['owner', 'tenant'], true) && !in_array($account_type, $roles) && !$__restore) {
    $__gc = $conn->query("SHOW COLUMNS FROM USERS LIKE 'deleted_roles'");
    if ($__gc && $__gc->num_rows > 0) {
        $__gs = $conn->prepare("SELECT deleted_roles, deleted_at FROM USERS WHERE user_id = ? LIMIT 1");
        $__guid = (int)$user_id;
        $__gs->bind_param("i", $__guid);
        $__gs->execute();
        $__gr = $__gs->get_result()->fetch_assoc() ?: [];
        $__gs->close();
        $__gdel = array_map('trim', explode(',', strtolower((string)($__gr['deleted_roles'] ?? ''))));
        if (in_array($account_type, $__gdel, true)) {
            $__gat = $__gr['deleted_at'] ?? null;
            $__gl = $conn->prepare("SELECT MAX(deleted_at) FROM ACCOUNT_DELETION_REQUESTS WHERE deleted_user_id = ? AND user_type = ?");
            if ($__gl) {
                $__gl->bind_param("is", $__guid, $account_type);
                $__gl->execute();
                $__gat = $__gl->get_result()->fetch_row()[0] ?? $__gat;
                $__gl->close();
            }
            echo json_encode([
                "success"      => false,
                "code"         => "ACCOUNT_DELETED",
                "message"      => "Your " . $account_type . " account was deleted. Tap Restore to get it back with all your data.",
                "account_type" => $account_type,
                "deleted_at"   => $__gat,
                "can_restore"  => true
            ]);
            exit;
        }
    }
}
// Generate 6-digit OTP
$otp_str    = strval(rand(1000, 9999));
$created_at = date("Y-m-d H:i:s");
$expires_at = date("Y-m-d H:i:s", strtotime("+10 minutes"));

// Store OTP
$insert_stmt = $conn->prepare(
    "INSERT INTO OTP_VERIFICATION_PHONE (user_id, phone, otp, created_at, expires_at, is_verified)
     VALUES (?, ?, ?, ?, ?, 0)"
);
$insert_stmt->bind_param("issss", $user_id, $phone, $otp_str, $created_at, $expires_at);

if (!$insert_stmt->execute()) {
    echo json_encode(["success" => false, "message" => "Failed to store OTP: " . $conn->error]);
    exit;
}
$insert_stmt->close();

/* ===== Send OTP via WhatsApp (mandibook gateway) ===== */
$wa_phone = normalize_phone($phone);   // 10 digits (from dbconn.php)
$wa_url = $WA_BASE . '?' . http_build_query([
    'user'     => $WA_USER,
    'pass'     => $WA_PASS,
    'sender'   => $WA_SENDER,
    'phone'    => $wa_phone,
    'text'     => $WA_TEXT,
    'priority' => $WA_PRIORITY,
    'stype'    => $WA_STYPE,
    'Params'   => $otp_str,     // the OTP injected into the template
]);

$ch = curl_init($wa_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT        => 12,
]);
$wa_response = curl_exec($ch);
$wa_error    = curl_error($ch);
curl_close($ch);

// Log for debugging (never store the OTP itself in a shared log in production)
@file_put_contents(
    __DIR__ . '/whatsapp_debug.log',
    date('c') . " | phone=$wa_phone | resp=" . $wa_response . " | err=" . $wa_error . "\n",
    FILE_APPEND
);

// Gateway returns "S.<id>" on success (e.g. "S.469391"); anything else = failure
$sent_ok = ($wa_error === '' && $wa_response !== false
            && stripos(ltrim((string)$wa_response), 'S.') === 0);

echo json_encode([
    "success"    => true,          // OTP stored; delivery attempted
    "message"    => $sent_ok ? "OTP sent successfully." : "OTP stored, but WhatsApp delivery may have failed.",
    "expires_at" => $expires_at,
    "user_id"    => $user_id,
    "delivered"  => $sent_ok,
    "is_new_user" => $is_new_user,
]);

$conn->close();
?>

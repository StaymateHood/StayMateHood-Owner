<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)

header('Content-Type: application/json');

ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../bootstrap.php';   // the SAME database (and key) as every other website API - see config.php api_root
require_once '../vendor/autoload.php';
// env.php ($secret_key) is loaded by bootstrap.php

use Firebase\JWT\JWT;

$jwt_issuer  = 'staymate';
$jwt_audience = 'staymate_user';

/*
|--------------------------------------------------------------------------
| GET FORM DATA
|--------------------------------------------------------------------------
*/

$otp          = trim($_POST['otp'] ?? '');
$phone        = trim($_POST['phone'] ?? '');
$account_type = trim($_POST['account_type'] ?? '');

// Partner (supplier): an optional name is saved only if the account has none yet
$p_name = trim((string)($_POST['name'] ?? ''));

/*
|--------------------------------------------------------------------------
| VALIDATION
|--------------------------------------------------------------------------
*/


if (empty($phone) || empty($otp)) {

    echo json_encode([
        "success" => false,
        "message" => "Phone and OTP are required."
    ]);
    exit;
}

$allowed_roles = ['owner', 'tenant', 'partner'];

if (!in_array($account_type, $allowed_roles)) {

    echo json_encode([
        "success" => false,
        "message" => "Invalid account type."
    ]);
    exit;
}

/*
|--------------------------------------------------------------------------
| CHECK USER EXISTENCE
|--------------------------------------------------------------------------
*/

$user_stmt = $conn->prepare("
    SELECT
        user_id,
        name,
        email,
        user_type
    FROM USERS
    WHERE phone = ?
    LIMIT 1
");

$user_stmt->bind_param("s", $phone);
$user_stmt->execute();

$user_result = $user_stmt->get_result();

if ($user_result->num_rows === 0) {

    echo json_encode([
        "success" => false,
        "message" => "User not found."
    ]);
    exit;
}

$user_row = $user_result->fetch_assoc();

$user_id    = $user_row['user_id'];
$user_name  = $user_row['name'];
$user_email = $user_row['email'];
$user_type  = $user_row['user_type'];

/*
|--------------------------------------------------------------------------
| ACCOUNT TYPE CHECK
|--------------------------------------------------------------------------
*/

$roles = !empty($user_type)
    ? array_map('trim', explode(',', $user_type))
    : [];

// anyone can log in as a partner with a valid OTP: an existing owner / tenant gets the partner role below, once the OTP
// is verified (never before). Whether they are already a registered partner is reported in the reply (partner.next_step).
$add_partner_role = ($account_type === 'partner' && !in_array('partner', $roles));
// ONE number for every role: an existing tenant logging in to the OWNER app / website gets the owner role (and an owner
// logging in to the tenant app the tenant role) - added below, only after the OTP is verified.
$add_role = in_array($account_type, ['owner', 'tenant'], true) && !in_array($account_type, $roles);
if ($account_type === 'partner') { require_once __DIR__ . '/../partner/partner_helpers.php'; }

if (!in_array($account_type, $roles) && !$add_partner_role && !$add_role) {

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
/*
|--------------------------------------------------------------------------
| VERIFY OTP  (real WhatsApp OTP only — static dev OTP "2000" removed)
|--------------------------------------------------------------------------
*/

$otp_stmt = $conn->prepare("
    SELECT id
    FROM OTP_VERIFICATION_PHONE
    WHERE phone = ?
    AND otp = ?
    AND is_verified = 0
    AND expires_at >= NOW()
    ORDER BY created_at DESC
    LIMIT 1
");

$otp_stmt->bind_param("ss", $phone, $otp);
$otp_stmt->execute();

$otp_result = $otp_stmt->get_result();

if ($otp_result->num_rows === 0) {

    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Invalid or expired OTP."
    ]);

    exit;
}

$otp_row = $otp_result->fetch_assoc();
$otp_id = $otp_row['id'];

$update_stmt = $conn->prepare("
    UPDATE OTP_VERIFICATION_PHONE
    SET is_verified = 1
    WHERE id = ?
");

$update_stmt->bind_param("i", $otp_id);
$update_stmt->execute();
$update_stmt->close();

$otp_stmt->close();

/*
|--------------------------------------------------------------------------
| MARK USER VERIFIED
|--------------------------------------------------------------------------
*/

$user_verify_stmt = $conn->prepare("
    UPDATE USERS
    SET is_verified = 1
    WHERE phone = ?
");

$user_verify_stmt->bind_param("s", $phone);
$user_verify_stmt->execute();
$user_verify_stmt->close();

/* a soft-deleted account (authentication/delete_account.php) logging in again: bring it back -
   active again, the role off deleted_roles (the role itself is added just below), and for the owner
   the PGs that the delete hid are shown again. Nothing happens for accounts that were never deleted. */
$__dc = $conn->query("SHOW COLUMNS FROM USERS LIKE 'deleted_roles'");
if ($__dc && $__dc->num_rows > 0 && in_array($account_type, ['owner', 'tenant'], true)) {
    $__ds = $conn->prepare("SELECT deleted_roles, deleted_at FROM USERS WHERE user_id = ? LIMIT 1");
    $__ds->bind_param("i", $user_id);
    $__ds->execute();
    $__dr = $__ds->get_result()->fetch_assoc();
    $__ds->close();
    $__droles = array_values(array_filter(array_map('trim', explode(',', strtolower((string)($__dr['deleted_roles'] ?? ''))))));
    if (in_array($account_type, $__droles, true) || !empty($__dr['deleted_at'])) {
        $__left = implode(',', array_values(array_diff($__droles, [$account_type])));
        $__left = ($__left === '') ? null : $__left;
        $__rs = $conn->prepare("UPDATE USERS SET is_active = 1, status = 'Active', deleted_at = NULL, deleted_roles = ? WHERE user_id = ?");
        $__rs->bind_param("si", $__left, $user_id);
        $__rs->execute();
        $__rs->close();
        $__pc = $conn->query("SHOW COLUMNS FROM PROPERTY LIKE 'account_deleted_at'");
        if ($account_type === 'owner' && $__pc && $__pc->num_rows > 0) {
            $__rp = $conn->prepare("UPDATE PROPERTY SET is_active = 1, account_deleted_at = NULL WHERE owner_id = ? AND account_deleted_at IS NOT NULL");
            $__rp->bind_param("i", $user_id);
            $__rp->execute();
            $__rp->close();
        }
    }
}

/* the new role (owner / tenant) on this same account */
if ($add_role) {
    $ar = $conn->prepare("UPDATE USERS SET user_type = CONCAT_WS(',', NULLIF(user_type, ''), ?) WHERE user_id = ?");
    $ar->bind_param("si", $account_type, $user_id);
    $ar->execute();
    $ar->close();
}

/*
|--------------------------------------------------------------------------
| PARTNER ONBOARDING (only when account_type = partner)
|--------------------------------------------------------------------------
*/
$is_new_partner = false;
if ($account_type === 'partner') {
    require_once __DIR__ . '/../partner/partner_helpers.php';
    if ($add_partner_role) {
        $pr = $conn->prepare("UPDATE USERS SET user_type = CONCAT_WS(',', NULLIF(user_type, ''), 'partner') WHERE user_id = ?");
        $pr->bind_param("i", $user_id);
        $pr->execute();
        $pr->close();
        $is_new_partner = true;
    }
    if ($p_name !== '' && trim((string)$user_name) === '') {
        $pn = $conn->prepare("UPDATE USERS SET name = ? WHERE user_id = ?");
        $pn->bind_param("si", $p_name, $user_id);
        $pn->execute();
        $pn->close();
        $user_name = $p_name;
    }
    if (!partnerHasProfile($conn, $user_id)) $is_new_partner = true;   // first time as a partner
    partnerEnsureProfile($conn, $user_id);
}

/*
|--------------------------------------------------------------------------
| JWT TOKEN GENERATION
|--------------------------------------------------------------------------
*/
$jwt_exp = 60 * 60 * 24 * 365 * 2; // 2 years


$issuedAt = time();
$expiration = $issuedAt + $jwt_exp;

$payload = [
    'iss'       => $jwt_issuer,
    'aud'       => $jwt_audience,
    'iat'       => $issuedAt,
    'exp'       => $expiration,
    'sub'       => $user_id,
    'phone'     => $phone,
    'name'      => $user_name,
    'email'     => $user_email,
    'user_type' => $account_type
];

$token = JWT::encode($payload, $secret_key, 'HS256');

/*
|--------------------------------------------------------------------------
| STORE TOKEN
|--------------------------------------------------------------------------
*/

/*
| NOTE: PUSH_TOKENS is for FCM device tokens ONLY.
| It is updated by /notifications/token_update.php after the app fetches
| its FCM token from Firebase. Do NOT store the JWT here — it caused
| hundreds of duplicate/invalid rows per user and 30-second API responses.
*/

/*
|--------------------------------------------------------------------------
| FETCH USER DETAILS
|--------------------------------------------------------------------------
*/

$details_stmt = $conn->prepare("
    SELECT
        name,
        email,
        phone,
        is_verified,
        is_property_added,
        profile_image,
        emergency_contact,
        is_details_updated
    FROM USERS
    WHERE user_id = ?
");

$details_stmt->bind_param("i", $user_id);
$details_stmt->execute();

$details_result = $details_stmt->get_result();
$user_info = $details_result->fetch_assoc();

$details_stmt->close();

/*
|--------------------------------------------------------------------------
| FETCH PROMOCODE
|--------------------------------------------------------------------------
*/

$promocode = null;

$promo_stmt = $conn->prepare("
    SELECT code
    FROM PROMOCODES
    WHERE user_id = ?
    LIMIT 1
");

$promo_stmt->bind_param("i", $user_id);
$promo_stmt->execute();

$promo_result = $promo_stmt->get_result();

if ($promo_result->num_rows > 0) {

    $promo_row = $promo_result->fetch_assoc();
    $promocode = $promo_row['code'];
}

$promo_stmt->close();

/*
|--------------------------------------------------------------------------
| RESPONSE
|--------------------------------------------------------------------------
*/

echo json_encode([
    "success" => true,
    "message" => "OTP verified successfully.",
    "token" => $token,
    "user" => [
        "user_id" => $user_id,
        "name" => $user_info['name'] ?? null,
        "email" => $user_info['email'] ?? null,
        "phone" => $user_info['phone'] ?? null,
        "user_type" => $account_type,
        "is_verified" => (bool)($user_info['is_verified'] ?? 0),
        "is_property_added" => (int)($user_info['is_property_added'] ?? 0),
        "profile_image" => $user_info['profile_image'] ?? null,
        "promocode" => $promocode,
        "emergency_contact" => $user_info['emergency_contact'] ?? null,
        "is_details_updated" => (bool)($user_info['is_details_updated'] ?? 0)
    ]
] + ($account_type === 'partner' ? ['partner' => partnerStatus($conn, $user_id, $is_new_partner)] : []));

$conn->close();
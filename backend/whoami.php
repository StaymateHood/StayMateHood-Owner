<?php require_once __DIR__ . '/cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET owner.urneststay.in/backend/whoami.php        Header: Authorization: Bearer <the token the website is using>
 * ----------------------------------------------------------------------------------------------------------
 * A check: WHICH database the website APIs use, and WHO the token belongs to there.
 *   database      the database name these APIs read (must be the app's database)
 *   api_root      the folder whose dbconn.php / env.php is used (config.php api_root)
 *   token_user_id the user_id inside the token
 *   user          that user in this database (name, phone, roles) - null = the token is from ANOTHER database
 *   properties    the PGs this user owns here (what the property switcher shows)
 * No password or secret is shown.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/bootstrap.php';

$db = null;
if ($r = $conn->query("SELECT DATABASE()")) { $db = $r->fetch_row()[0] ?? null; }

$err = null;
$uid = owner_web_auth_user($secret_key, $err);
$user = null; $props = [];
if ($uid) {
    $st = $conn->prepare("SELECT user_id, name, phone, user_type FROM USERS WHERE user_id = ? LIMIT 1");
    $st->bind_param("i", $uid); $st->execute();
    $user = $st->get_result()->fetch_assoc() ?: null; $st->close();
    $st = $conn->prepare("SELECT property_id, name FROM PROPERTY WHERE owner_id = ? ORDER BY property_id");
    $st->bind_param("i", $uid); $st->execute();
    $props = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
}

echo json_encode([
    "success"       => true,
    "database"      => $db,
    "api_root"      => $API_ROOT,
    "token_user_id" => $uid ?: null,
    "token_error"   => $uid ? null : $err,
    "user"          => $user,
    "properties"    => $props,
    "hint"          => !$uid ? "Send the website's token as Authorization: Bearer <token>"
                     : (!$user ? "This token's user_id does not exist in this database: the login was done on ANOTHER database. Log out and log in again."
                     : (!$props ? "This user owns no PG in this database (check the phone number used to log in)." : "OK")),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

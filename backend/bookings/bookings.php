<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET owner.urneststay.in/backend/bookings/bookings.php?property_id=242      Header: Authorization: Bearer <owner jwt>
 * ------------------------------------------------------------------------------------------------------------
 * The "Bookings" page of the owner website (read only): the requests waiting for the owner, and Recent decisions.
 *
 *   requests[]          a booking request still waiting (Pending Approval)
 *     booking_id, user_id, name, initials, phone, phone_display, requested_ago ("12 min ago"), source ("Urnest app"),
 *     kyc        { verified, label ("Aadhaar verified · Aadhaar XXXX-5521 · 24 · Male") }   (not verified -> verified false)
 *     wants      { room_type ("3 Sharing"), beds_free, label ("3 Sharing · 5 beds free") }
 *     move_in    "1 Nov 2026"          move_in_date "2026-11-01"
 *     note       null (requests do not carry a note yet)
 *     can_assign true when a bed of the wanted type is free -> "Approve & assign bed"; false -> "Waitlist" / "Offer another room"
 *     free_beds  [ { room_id, room_number, bed_number, label "Room 102 · Bed B2" } ]   of the wanted type (the bed to assign)
 *   other_free_beds[]   every free bed of the PG with its room_type (for "Offer another room")
 *   recent_decisions[]  { booking_id, name, room ("102 · B2" or null), move_in, status "Approved" | "Declined" | "Waitlisted", decided_at }
 *
 * The buttons - POST to this same file (owner token), form-data:
 *   Approve & assign bed / Offer another room : action=approve,  booking_id, room_id, bed_number
 *   Decline                                   : action=decline,  booking_id
 *   Waitlist                                  : action=waitlist, booking_id
 *   Everything is done on THIS site (owner website); urneststay.in is not changed:
 *     waitlist        - here (status 'Waitlisted', the tenant is told)
 *     approve/decline - here: the owner and the bed are checked, then urneststay.in's EXISTING bookings/getBookingResponse.php
 *                       (the app's approve/decline, unchanged: rent bills, room count, notifications) is called over https,
 *                       then the bed number and the decision are saved here.
 *   'main_site_url' in ../config.php = the main site's address (default https://urneststay.in).
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function bkOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE); exit; }
function bkAgo($dt) {
    if (empty($dt) || ($t = strtotime($dt)) === false) return null;
    $s = time() - $t;
    if ($s < 60) return "just now";
    if ($s < 3600) return floor($s / 60) . " min ago";
    if ($s < 86400) { $h = floor($s / 3600); return $h . " hr" . ($h == 1 ? "" : "s") . " ago"; }
    if ($s < 172800) return "Yesterday";
    return floor($s / 86400) . " days ago";
}

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) bkOut(["success" => false, "message" => $authErr], 401);

/* ================= POST: the buttons ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    $in = array_merge(is_array($in) ? $in : [], $_POST);
    $action = strtolower(trim((string)($in['action'] ?? '')));
    if (in_array($action, ['offer', 'assign'], true)) $action = 'approve';
    if ($action === 'reject') $action = 'decline';
    if (!in_array($action, ['approve', 'decline', 'waitlist'], true)) bkOut(["success" => false, "message" => "action is required: approve, decline or waitlist"], 400);
    $booking_id = (int)($in['booking_id'] ?? 0);
    if ($booking_id <= 0) bkOut(["success" => false, "message" => "booking_id is required"], 400);

    /* the request, and is it this owner's PG? */
    $s = $conn->prepare("SELECT b.booking_id, b.booking_status, b.property_id, b.user_id, b.room_type, p.owner_id, p.name AS pg_name
                         FROM BOOKINGS b JOIN PROPERTY p ON p.property_id = b.property_id WHERE b.booking_id = ? LIMIT 1");
    $s->bind_param("i", $booking_id); $s->execute(); $bk = $s->get_result()->fetch_assoc(); $s->close();
    if (!$bk) bkOut(["success" => false, "message" => "Booking not found."], 404);
    if ((int)$bk['owner_id'] !== (int)$owner_id) bkOut(["success" => false, "message" => "You are not the owner of this property"], 403);
    if (!in_array($bk['booking_status'], ['Pending Approval', 'Waitlisted'], true)) {
        bkOut(["success" => false, "message" => "This request is already " . ($bk['booking_status'] === 'Active' ? 'approved' : strtolower($bk['booking_status']))], 409);
    }

    /* the decision columns and the 'Waitlisted' status (added only if missing) */
    $cols = [];
    $r = $conn->query("SHOW COLUMNS FROM BOOKINGS");
    while ($r && ($c = $r->fetch_assoc())) $cols[$c['Field']] = $c['Type'];
    if (!isset($cols['request_decision']))   $conn->query("ALTER TABLE BOOKINGS ADD COLUMN request_decision VARCHAR(20) NULL DEFAULT NULL");
    if (!isset($cols['request_decided_at'])) $conn->query("ALTER TABLE BOOKINGS ADD COLUMN request_decided_at DATETIME NULL DEFAULT NULL");
    $decide = function ($d) use ($conn, $booking_id) {
        $u = $conn->prepare("UPDATE BOOKINGS SET request_decision = ?, request_decided_at = NOW() WHERE booking_id = ?");
        $u->bind_param("si", $d, $booking_id); $u->execute(); $u->close();
    };
    /* the app's notification function (urneststay.in/notifications/save_notification.php - it loads no database file) */
    $mainRoot = '';
    $cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
    if (is_array($cfg) && !empty($cfg['main_site_root'])) $mainRoot = rtrim($cfg['main_site_root'], "/\\");
    if ($mainRoot === '' && !empty($_SERVER['DOCUMENT_ROOT'])) $mainRoot = dirname(rtrim($_SERVER['DOCUMENT_ROOT'], "/\\")) . '/public_html';
    $mainUrl = (is_array($cfg) && !empty($cfg['main_site_url'])) ? rtrim($cfg['main_site_url'], '/') : 'https://urneststay.in';

    /* ---- Waitlist: done here ---- */
    if ($action === 'waitlist') {
        if (stripos((string)($cols['booking_status'] ?? ''), "'Waitlisted'") === false) {
            $conn->query("ALTER TABLE BOOKINGS MODIFY COLUMN booking_status ENUM('Pending Approval','Approved','Active','Notice Given','Pending Clearance','Completed','Cancelled','Waitlisted') DEFAULT 'Pending Approval'");
            $t = $conn->query("SHOW COLUMNS FROM BOOKINGS LIKE 'booking_status'");
            if (!$t || stripos((string)($t->fetch_assoc()['Type'] ?? ''), "'Waitlisted'") === false) {
                bkOut(["success" => false, "code" => "NO_WAITLIST_STATUS", "message" => "Could not add the 'Waitlisted' status to BOOKINGS - add it in phpMyAdmin and try again"], 500);
            }
        }
        $u = $conn->prepare("UPDATE BOOKINGS SET booking_status = 'Waitlisted', updated_at = NOW() WHERE booking_id = ?");
        $u->bind_param("i", $booking_id); $u->execute(); $u->close();
        $decide('Waitlisted');
        if ($mainRoot !== '' && is_file($mainRoot . '/notifications/save_notification.php')) {
            try {
                include_once $mainRoot . '/notifications/save_notification.php';
                $wType = trim((string)$bk['room_type']);
                if (function_exists('pushAndSaveNotification')) {
                    pushAndSaveNotification($conn, (int)$bk['user_id'], 'BOOKING_WAITLISTED', "You're on the waitlist",
                        "You're on the waitlist for a " . ($wType !== '' ? $wType . " " : "") . "bed at " . ($bk['pg_name'] ?: 'the PG') . ". You'll hear as soon as one is free for you.",
                        ["type" => "BOOKING_WAITLISTED", "booking_id" => (string)$booking_id, "property_id" => (string)$bk['property_id']]);
                }
            } catch (\Throwable $e) { error_log('bookings waitlist push: ' . $e->getMessage()); }
        }
        bkOut(["success" => true, "message" => "Added to the waitlist", "booking_id" => $booking_id, "booking_status" => "Waitlisted"]);
    }

    /* ---- Approve & assign bed / Offer another room: the room and bed are checked here ---- */
    $room_id = (int)($in['room_id'] ?? 0);
    $bed_number = (isset($in['bed_number']) && $in['bed_number'] !== '') ? (int)$in['bed_number'] : null;
    if ($action === 'approve') {
        if ($room_id <= 0) bkOut(["success" => false, "message" => "room_id is required"], 400);
        $s = $conn->prepare("SELECT capacity, property_id FROM ROOM WHERE room_id = ? LIMIT 1");
        $s->bind_param("i", $room_id); $s->execute(); $room = $s->get_result()->fetch_assoc(); $s->close();
        if (!$room || (int)$room['property_id'] !== (int)$bk['property_id']) bkOut(["success" => false, "message" => "That room is not in this PG."], 400);
        if ($bed_number !== null) {
            if ($bed_number < 1 || $bed_number > (int)$room['capacity']) bkOut(["success" => false, "message" => "This room has beds 1 to " . (int)$room['capacity'] . "."], 400);
            $s = $conn->prepare("SELECT 1 FROM BOOKINGS WHERE room_id = ? AND bed_number = ? AND booking_status IN ('Approved','Active','Notice Given','Pending Clearance') LIMIT 1");
            $s->bind_param("ii", $room_id, $bed_number); $s->execute(); $taken = $s->get_result()->num_rows > 0; $s->close();
            if ($taken) bkOut(["success" => false, "code" => "BED_TAKEN", "message" => "Bed B{$bed_number} is already taken - choose another bed."], 409);
        }
    }

    /* ---- the app's own approve / decline on urneststay.in (unchanged), over https ---- */
    $fields = ["booking_id" => $booking_id, "is_accepted" => $action === 'approve' ? '1' : '0'];
    if ($action === 'approve') {
        $fields["room_id"] = $room_id;
        foreach (['rent_per_month', 'security_deposit'] as $k) if (isset($in[$k]) && $in[$k] !== '') $fields[$k] = $in[$k];
    }
    $ch = curl_init($mainUrl . '/bookings/getBookingResponse.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10]);
    $raw = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
    $resp = json_decode((string)$raw, true);
    if (!is_array($resp)) bkOut(["success" => false, "message" => "urneststay.in did not answer" . ($err !== '' ? ": " . $err : ""), "raw" => mb_substr((string)$raw, 0, 300)], 502);

    /* ---- afterwards: the bed and the decision, from what really happened ---- */
    $s = $conn->prepare("SELECT booking_status FROM BOOKINGS WHERE booking_id = ?");
    $s->bind_param("i", $booking_id); $s->execute(); $s->bind_result($now); $s->fetch(); $s->close();
    if ($action === 'approve' && $now === 'Active') {
        $decide('Approved');
        if ($bed_number !== null) { $u = $conn->prepare("UPDATE BOOKINGS SET bed_number = ? WHERE booking_id = ?"); $u->bind_param("ii", $bed_number, $booking_id); $u->execute(); $u->close(); }
    } elseif ($action === 'decline' && $now === 'Cancelled') {
        $decide('Declined');
    }
    $resp['booking_status'] = $now;
    if ($action === 'approve') $resp['bed_number'] = $bed_number;
    bkOut($resp, !empty($resp['success']) ? 200 : 400);
}

$property_id = (int)($_GET['property_id'] ?? ($_POST['property_id'] ?? 0));
if ($property_id <= 0) bkOut(["success" => false, "message" => "property_id is required"], 400);
$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id); $st->execute(); $prop = $st->get_result()->fetch_assoc(); $st->close();
if (!$prop) bkOut(["success" => false, "message" => "You are not the owner of this property"], 403);

/* ---- every free bed of the PG ---- */
$freeBeds = [];
$rq = $conn->prepare("SELECT room_id, room_number, room_type, capacity, floor_number FROM ROOM WHERE property_id = ? ORDER BY floor_number, room_number");
$rq->bind_param("i", $property_id); $rq->execute(); $rooms = $rq->get_result()->fetch_all(MYSQLI_ASSOC); $rq->close();
$tq = $conn->prepare("SELECT room_id, bed_number FROM BOOKINGS WHERE property_id = ? AND room_id > 0 AND booking_status IN ('Approved','Active','Notice Given','Pending Clearance')");
$tq->bind_param("i", $property_id); $tq->execute();
$taken = [];
foreach ($tq->get_result()->fetch_all(MYSQLI_ASSOC) as $t) { $taken[(int)$t['room_id']][] = (int)$t['bed_number']; }
$tq->close();
foreach ($rooms as $r) {
    $rid = (int)$r['room_id']; $used = $taken[$rid] ?? []; $cap = (int)$r['capacity'];
    $unnumbered = count(array_filter($used, function ($b) { return $b <= 0; }));   // a live booking without a bed number still uses a bed
    $freeCount = max(0, $cap - count($used));
    for ($b = 1, $added = 0; $b <= $cap && $added < $freeCount; $b++) {
        if (in_array($b, $used, true)) continue;
        if ($unnumbered > 0) { $unnumbered--; continue; }
        $freeBeds[] = ["room_id" => $rid, "room_number" => $r['room_number'], "room_type" => $r['room_type'], "bed_number" => $b,
                       "floor_number" => (int)$r['floor_number'], "label" => "Room " . $r['room_number'] . " · Bed B" . $b];
        $added++;
    }
}
$normType = function ($t) { return strtolower(preg_replace('/\s+/', ' ', trim((string)$t))); };

/* ---- the requests waiting ---- */
$hasKyc = ($t = $conn->query("SHOW TABLES LIKE 'USER_KYC'")) && $t->num_rows > 0;
$q = $conn->prepare("
    SELECT b.booking_id, b.user_id, b.room_type, b.start_date, b.created_at,
           u.name, u.phone, u.gender, u.dob, u.aadhar_number, IFNULL(u.is_kyc_verified, 0) AS is_kyc_verified,
           " . ($hasKyc ? "(SELECT k.status FROM USER_KYC k WHERE k.user_id = u.user_id ORDER BY k.kyc_id DESC LIMIT 1) AS kyc_status,
           (SELECT k.dob FROM USER_KYC k WHERE k.user_id = u.user_id ORDER BY k.kyc_id DESC LIMIT 1) AS kyc_dob,
           (SELECT k.gender FROM USER_KYC k WHERE k.user_id = u.user_id ORDER BY k.kyc_id DESC LIMIT 1) AS kyc_gender" : "NULL AS kyc_status, NULL AS kyc_dob, NULL AS kyc_gender") . "
    FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id
    WHERE b.property_id = ? AND b.booking_status = 'Pending Approval'
    ORDER BY b.created_at DESC, b.booking_id DESC");
$q->bind_param("i", $property_id); $q->execute(); $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();

$requests = [];
foreach ($rows as $r) {
    $name = trim((string)$r['name']);
    $p = preg_split('/\s+/', $name);
    $initials = strtoupper(mb_substr($p[0] ?? '', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : mb_substr($p[0] ?? '', 1, 1)));
    $ph = preg_replace('/\D/', '', (string)$r['phone']);
    if (strlen($ph) === 12 && substr($ph, 0, 2) === '91') $ph = substr($ph, 2);

    $verified = ((int)$r['is_kyc_verified'] === 1) || (strcasecmp((string)$r['kyc_status'], 'Verified') === 0);
    $kycLabel = null;
    if ($verified) {
        $bits = ["Aadhaar verified"];
        $a = preg_replace('/\D/', '', (string)$r['aadhar_number']);
        if (strlen($a) >= 4) $bits[] = "Aadhaar XXXX-" . substr($a, -4);
        $dob = $r['kyc_dob'] ?: $r['dob'];
        if (!empty($dob) && strtotime($dob)) $bits[] = (string)(new DateTime($dob))->diff(new DateTime())->y;
        $g = trim((string)($r['kyc_gender'] ?: $r['gender']));
        if ($g !== '') $bits[] = ucfirst(strtolower($g));
        $kycLabel = implode(' · ', $bits);
    }

    $want = trim((string)$r['room_type']);
    $match = array_values(array_filter($freeBeds, function ($b) use ($want, $normType) { return $want === '' || $normType($b['room_type']) === $normType($want); }));
    $free = count($match);
    $requests[] = [
        "booking_id"    => (int)$r['booking_id'],
        "user_id"       => (int)$r['user_id'],
        "name"          => $name,
        "initials"      => $initials,
        "phone"         => $ph,
        "phone_display" => strlen($ph) === 10 ? '+91 ' . substr($ph, 0, 5) . ' ' . substr($ph, 5) : (string)$r['phone'],
        "requested_ago" => bkAgo($r['created_at']),
        "source"        => "Urnest app",   // requests do not record where they came from yet
        "kyc"           => ["verified" => $verified, "label" => $kycLabel],
        "wants"         => ["room_type" => $want !== '' ? $want : null, "beds_free" => $free,
                            "label" => ($want !== '' ? $want . " · " : "") . $free . " bed" . ($free === 1 ? "" : "s") . " free"],
        "move_in"       => !empty($r['start_date']) ? date('j M Y', strtotime($r['start_date'])) : null,
        "move_in_date"  => $r['start_date'],
        "note"          => null,
        "can_assign"    => $free > 0,
        "free_beds"     => array_map(function ($b) { return ["room_id" => $b['room_id'], "room_number" => $b['room_number'], "bed_number" => $b['bed_number'], "label" => $b['label']]; }, $match),
    ];
}

/* ---- Recent decisions (written by getBookingResponse.php from now on) ---- */
$recent = [];
$c = $conn->query("SHOW COLUMNS FROM BOOKINGS LIKE 'request_decided_at'");
if ($c && $c->num_rows > 0) {
    $q = $conn->prepare("
        SELECT b.booking_id, b.request_decision, b.request_decided_at, b.start_date, b.bed_number, u.name, r.room_number
        FROM BOOKINGS b JOIN USERS u ON u.user_id = b.user_id LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ? AND b.request_decided_at IS NOT NULL
        ORDER BY b.request_decided_at DESC LIMIT 20");
    $q->bind_param("i", $property_id); $q->execute();
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $recent[] = [
            "booking_id" => (int)$d['booking_id'],
            "name"       => $d['name'],
            "room"       => $d['room_number'] ? trim($d['room_number'] . ($d['bed_number'] ? " · B" . (int)$d['bed_number'] : "")) : null,
            "move_in"    => !empty($d['start_date']) ? date('j M Y', strtotime($d['start_date'])) : null,
            "status"     => $d['request_decision'],      // Approved | Declined | Waitlisted
            "decided_at" => $d['request_decided_at'],
        ];
    }
    $q->close();
}

bkOut([
    "success"          => true,
    "property_id"      => $property_id,
    "property"         => $prop['name'],
    "requests_count"   => count($requests),
    "requests"         => $requests,
    "other_free_beds"  => $freeBeds,
    "recent_decisions" => $recent,
]);

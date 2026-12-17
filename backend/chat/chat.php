<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/chat/chat.php          Header: Authorization: Bearer <owner jwt>
 * ------------------------------------------------------------------------------------------------
 * The "Chat" page of the owner website. Same chats as the app (same tables, same websocket).
 *
 * 1) Chat list (left side)        GET ?property_id=256 [&tab=all|tenants|enquiries|visits|groups] [&search=anil]
 *      tenants    = EVERY tenant staying in this PG now (monthly + daily), chatted yet or not
 *      enquiries  = EVERY enquiry made for this PG (inquery_data)
 *      visits     = EVERY visitor of this PG (PROPERTY_VISITS + VISITS tables), one row per person, latest visit
 *      all        = tenants + enquiries + visits          (groups only in their own tab)
 *
 *      unread_total   the red number on "Chat" in the side menu
 *      tabs[]         { key, label, count }
 *      chats[]        { chat_type, chat_id, user_id, name, initials, source, room, phone_display, status_label,
 *                       last_message, last_message_at, time_label, unread, can_chat }
 *                     last_message null = no chat yet (frontend shows its own "Start chat" text)
 *      socket         { url, user_id }   the SAME websocket the app uses
 *
 * 2) Open one chat (right side)   GET ?property_id=256&chat_type=tenant&chat_id=516
 *      chat_type / chat_id come from the list:  tenant / visit -> chat_id = the person's user_id
 *                                               enquiry -> enquiry id,  group -> group id
 *      Opening a chat marks its messages as read (and makes the 1-to-1 chat of this PG if there was none).
 *      chat        { name, initials, subtitle ("Visit booked · +91 99630 44556"), phone, phone_display, room, ... }
 *      messages[]  { message_id, from_me, sender_name, text, kind ("text" | "system" | "image" | "video" | "audio" | "file"),
 *                    attachment, time_label, date_label, created_at }
 *      last_message_id   the newest message id -> poll with &after=<last_message_id> to get only new messages
 *      send        what to do when the owner presses Send (add "message"):
 *                    via "socket" -> send  payload  as JSON on the websocket (tenant / visit / group: LIVE, like the app)
 *                    via "api"    -> POST  payload  to this file (enquiry)
 *                    api_payload  -> the POST to use when the websocket is not connected (works for every chat)
 *
 * WEBSOCKET (the app's own server):  connect  <socket.url>/?user_id=<socket.user_id>
 *      send      tenant / visit : {"type":"private","conversation_id":71,"receiver_id":631,"message":"Hi"}
 *                group          : {"type":"group","group_id":37,"message":"Hi all"}
 *      receive   {"type":"message", conversation_id, sender_id, message, message_id, created_at}   (1-to-1, also the echo of your own)
 *                {"type":"group_message", group_id, sender_id, sender_name, message, ...}
 *                {"type":"notification", ...}  -> refresh the list (unread counts)
 *
 * 3) Buttons                      POST form-data
 *      action=send  chat_type, chat_id, message     ALL chat types are sent by this API:
 *                     tenant / visit -> saved in their 1-to-1 chat of this PG (the same chat in the app) + push notification
 *                     group          -> saved in the PG group + push to the members
 *                     enquiry        -> saved in the enquiry chat (the owner takes over; MateBot stops replying)
 *                   response: sent { the new bubble }, push "sent" | "requested" | "failed"
 *      action=read  chat_type, chat_id              (mark a chat read)
 *
 * New messages: the page asks again every few seconds (open chat with &after=, the list for unread counts).
 * Optional live: the app's websocket <socket.url>/?user_id=<socket.user_id> also brings {"type":"message"} instantly.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function chOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE); exit; }
function chInitials($name) {
    $w = preg_split('/\s+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    if (!$w) return '?';
    $s = mb_substr($w[0], 0, 1) . (count($w) > 1 ? mb_substr($w[count($w) - 1], 0, 1) : '');
    return mb_strtoupper($s);
}
function chPhone($p) {
    $d = substr(preg_replace('/\D/', '', (string)$p), -10);
    return strlen($d) === 10 ? '+91 ' . substr($d, 0, 5) . ' ' . substr($d, 5) : ($p ?: null);
}
function chTime($dt) {          // list time: "5:48 PM" today, "Yesterday", "Mon", "5 Oct"
    if (empty($dt) || ($t = strtotime($dt)) === false) return null;
    $d = date('Y-m-d', $t);
    if ($d === date('Y-m-d')) return date('g:i A', $t);
    if ($d === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    if (time() - $t < 6 * 86400) return date('D', $t);
    return date('j M', $t);
}
function chDay($dt) {           // date line in the open chat: "Today", "Yesterday", "18 Nov 2026"
    $t = strtotime($dt); $d = date('Y-m-d', $t);
    if ($d === date('Y-m-d')) return 'Today';
    if ($d === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('j M Y', $t);
}
function chVisitText($at, $time) {   // "Visit booked for tomorrow, 11:00 AM"
    $t = strtotime($at); if ($t === false) return 'Visit booked';
    if (!empty($time) && ($tt = strtotime(date('Y-m-d', $t) . ' ' . $time)) !== false) $t = $tt;
    $d = date('Y-m-d', $t);
    $day = $d === date('Y-m-d') ? 'today' : ($d === date('Y-m-d', strtotime('+1 day')) ? 'tomorrow' : date('j M', $t));
    return 'Visit booked for ' . $day . ', ' . date('g:i A', $t);
}
function chQ($conn, $sql, $types = '', ...$args) {   // prepared query -> rows
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}

/* Photos / files / voice notes: the app keeps them INSIDE the message text as
   [[att]]{"t":"image","u":"https://...jpg","n":"x.jpg","s":1234,"d":0}  + optional caption on the next line */
function chAtt($msg) {
    if (!is_string($msg) || strncmp($msg, '[[att]]', 7) !== 0) return null;
    $rest = substr($msg, 7); $nl = strpos($rest, "\n");
    $a = json_decode($nl === false ? $rest : substr($rest, 0, $nl), true);
    if (!is_array($a) || empty($a['u'])) return null;
    return ["type" => (string)($a['t'] ?? 'file'), "url" => (string)$a['u'], "name" => (string)($a['n'] ?? ''),
            "size" => (int)($a['s'] ?? 0), "duration" => (int)($a['d'] ?? 0),
            "caption" => $nl === false ? '' : trim(substr($rest, $nl + 1))];
}
function chPreview($msg) {      // list line: "Photo", "Voice message", the file name, or the text itself
    $a = chAtt($msg);
    if (!$a) return $msg;
    if ($a['caption'] !== '') return $a['caption'];
    $map = ['image' => 'Photo', 'video' => 'Video', 'audio' => 'Voice message'];
    return $map[$a['type']] ?? ($a['name'] !== '' ? $a['name'] : 'File');
}
/* enquiries have no "read" flag in the app's tables -> one extra column remembers the last message the owner saw */
function chEnquiryReadCol($conn) {
    static $done = false; if ($done) return; $done = true;
    $r = $conn->query("SHOW COLUMNS FROM inquery_data LIKE 'owner_read_id'");
    if ($r && $r->num_rows === 0) @$conn->query("ALTER TABLE inquery_data ADD COLUMN owner_read_id INT NOT NULL DEFAULT 0");
}

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) chOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) chOut(["success" => false, "message" => "property_id is required"], 400);
$prop = chQ($conn, "SELECT property_id, name, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) chOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) chOut(["success" => false, "message" => "This is not your property"], 403);

$cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
$socket = [
    "url"     => (is_array($cfg) && !empty($cfg['socket_url'])) ? rtrim($cfg['socket_url'], '/') : 'wss://urneststay.in/socket',
    "user_id" => (int)$owner_id,
];


/* ---------- the owner's chats in this PG, by type ---------- */

/* the 1-to-1 chat (conversations / messages) between the owner and one person in THIS PG */
function chPrivate($conn, $owner_id, $property_id, $user_id, $create = false) {
    $c = chQ($conn, "SELECT c.conversation_id FROM conversations c
                       JOIN conversation_participants a ON a.conversation_id = c.conversation_id AND a.user_id = ?
                       JOIN conversation_participants b ON b.conversation_id = c.conversation_id AND b.user_id = ?
                      WHERE c.conversation_type = 'private' AND c.property_id = ?
                      ORDER BY c.conversation_id ASC LIMIT 1", "iii", $owner_id, $user_id, $property_id)[0] ?? null;   // same chat the app / reminders use
    $cid = $c ? (int)$c['conversation_id'] : 0;
    if ($cid <= 0) {
        /* a chat of these two with no PG on it (the websocket makes them without one): tag it with this PG so it is not lost
           (same as the reminders do - reminder/reminder_helper.php) */
        $c = chQ($conn, "SELECT c.conversation_id FROM conversations c
                           JOIN conversation_participants a ON a.conversation_id = c.conversation_id AND a.user_id = ?
                           JOIN conversation_participants b ON b.conversation_id = c.conversation_id AND b.user_id = ?
                          WHERE c.conversation_type = 'private' AND IFNULL(c.property_id, 0) = 0
                          ORDER BY c.conversation_id ASC LIMIT 1", "ii", $owner_id, $user_id)[0] ?? null;
        if ($c) {
            $cid = (int)$c['conversation_id'];
            $conn->query("UPDATE conversations SET property_id = " . (int)$property_id . " WHERE conversation_id = $cid AND IFNULL(property_id, 0) = 0");
        }
    }
    if ($cid <= 0 && $create && $user_id > 0) {   // no chat yet: make it for THIS PG
        if ($st = $conn->prepare("INSERT INTO conversations (conversation_type, property_id, created_by, created_at) VALUES ('private', ?, ?, NOW())")) {
            $st->bind_param("ii", $property_id, $owner_id);
            if ($st->execute()) {
                $cid = (int)$conn->insert_id;
                foreach ([(int)$owner_id, (int)$user_id] as $uid) $conn->query("INSERT INTO conversation_participants (conversation_id, user_id, joined_at) VALUES ($cid, $uid, NOW())");
            }
            $st->close();
        }
    }
    return $cid;
}
/* last message + unread of one 1-to-1 chat */
function chPrivateLast($conn, $owner_id, $cid) {
    if ($cid <= 0) return [null, null, 0];
    $m = chQ($conn, "SELECT message, created_at FROM messages WHERE conversation_id = ? ORDER BY message_id DESC LIMIT 1", "i", $cid)[0] ?? null;
    $u = (int)(chQ($conn, "SELECT COUNT(*) AS n FROM messages WHERE conversation_id = ? AND sender_id <> ? AND is_read = 0", "ii", $cid, $owner_id)[0]['n'] ?? 0);
    return [$m ? $m['message'] : null, $m ? $m['created_at'] : null, $u];
}
function chVisitStatus($at, $time, $status) {   // the visitor's line: booked / visited / cancelled
    $s = strtolower((string)$status);
    $t = strtotime($at); $day = $t ? date('j M', $t) : '';
    if ($s === 'cancel') return 'Visit cancelled · ' . $day;
    if ($s === 'complete' || ($t && date('Y-m-d', $t) < date('Y-m-d'))) return 'Visited on ' . $day;
    return chVisitText($at, $time);                                       // "Visit booked for tomorrow, 11:00 AM"
}

/* Tenants: everyone staying in this PG now (monthly + daily), with their chat if there is one */
function chTenantChats($conn, $owner_id, $property_id) {
    $rows = chQ($conn, "
        SELECT b.booking_id, b.user_id, b.bed_number, b.booking_status, IFNULL(b.booking_type, 'month') AS booking_type,
               u.name, u.phone, r.room_number
        FROM BOOKINGS b
        JOIN USERS u     ON u.user_id = b.user_id
        LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ? AND b.user_id <> ?
          AND b.booking_status IN ('Approved', 'Active', 'Notice Given', 'Pending Clearance')
        ORDER BY b.booking_id DESC", "ii", $property_id, $owner_id);
    $out = []; $seen = [];
    foreach ($rows as $r) {
        $uid = (int)$r['user_id'];
        if (isset($seen[$uid])) continue;          // one row per tenant (latest booking)
        $seen[$uid] = true;
        $cid = chPrivate($conn, $owner_id, $property_id, $uid);
        [$last, $lastAt, $unread] = chPrivateLast($conn, $owner_id, $cid);
        $daily = $r['booking_type'] === 'day';
        $out[] = [
            "chat_type" => "tenant", "chat_id" => $uid, "user_id" => $uid, "conversation_id" => $cid ?: null,
            "name" => $r['name'], "initials" => chInitials($r['name']), "source" => $daily ? "Daily guest" : "Tenant",
            "room" => $r['room_number'] ?: null,
            "status_label" => trim(($r['room_number'] ? 'Room ' . $r['room_number'] . ($r['bed_number'] ? ' · B' . (int)$r['bed_number'] : '') : '')
                                  . ($r['booking_status'] === 'Notice Given' ? ' · On notice' : ''), ' ·'),
            "phone_display" => chPhone($r['phone']),
            "last_message" => $last !== null ? chPreview($last) : null, "last_message_at" => $lastAt,
            "time_label" => chTime($lastAt), "unread" => $unread, "can_chat" => true,
        ];
    }
    return $out;
}

/* An enquiry where the person tapped "Talk to Owner" (webchat/enquiry/talk_to_owner.php) continues in the LIVE 1-to-1 chat
   of this PG - the chat they see in their app. Returns [conversation_id, the time the live chat started] or [0, null].
   (needs_owner / owner_replied only: while MateBot is still answering there is no live chat yet.) */
function chEnquiryLive($conn, $owner_id, $property_id, $enq) {
    if ((int)$owner_id <= 0 || !in_array($enq['status'] ?? '', ['needs_owner', 'owner_replied'], true) || (int)($enq['user_id'] ?? 0) <= 0) return [0, null];
    $cid = chPrivate($conn, $owner_id, $property_id, (int)$enq['user_id']);
    if ($cid <= 0) return [0, null];
    $since = chQ($conn, "SELECT MIN(created_at) AS t FROM enquiry_messages WHERE enquiry_id = ? AND role = 'bot' AND message LIKE 'You''re now connected with the owner%'",
                 "i", (int)$enq['id'])[0]['t'] ?? null;
    return [$cid, $since ?: ($enq['created_at'] ?? null)];
}

/* Enquiries: every enquiry made for this PG (the enquiry chat with MateBot / owner) */
function chEnquiryChats($conn, $property_id, $owner_id = 0) {
    chEnquiryReadCol($conn);
    $rows = chQ($conn, "
        SELECT iq.id, iq.user_id, iq.status, iq.created_at, iq.last_message_at, u.name, u.phone,
               (SELECT em.message    FROM enquiry_messages em WHERE em.enquiry_id = iq.id ORDER BY em.id DESC LIMIT 1) AS last_message,
               (SELECT em.created_at FROM enquiry_messages em WHERE em.enquiry_id = iq.id ORDER BY em.id DESC LIMIT 1) AS last_at,
               (SELECT COUNT(*) FROM enquiry_messages em WHERE em.enquiry_id = iq.id AND em.role = 'tenant'
                  AND em.id > GREATEST(iq.owner_read_id,
                        IFNULL((SELECT MAX(e2.id) FROM enquiry_messages e2 WHERE e2.enquiry_id = iq.id AND e2.role = 'owner'), 0))) AS waiting
        FROM inquery_data iq
        LEFT JOIN USERS u ON u.user_id = iq.user_id
        WHERE iq.property_id = ?
        ORDER BY iq.id DESC", "i", $property_id);
    $labels = ['ai_handling' => 'MateBot replying', 'needs_owner' => 'Waiting for you', 'owner_replied' => 'You replied', 'closed' => 'Closed'];
    $out = [];
    foreach ($rows as $r) {
        $at = $r['last_at'] ?: ($r['last_message_at'] ?: $r['created_at']);
        $last = $r['last_message'];
        /* unread = tenant messages the owner has not opened yet; while MateBot is still answering (ai_handling) it is 0 */
        $unread = in_array($r['status'], ['needs_owner', 'owner_replied'], true) ? (int)$r['waiting'] : 0;
        /* "Talk to Owner" tapped: the live chat's newest message + its unread count */
        [$liveCid] = chEnquiryLive($conn, $owner_id, $property_id, $r);
        if ($liveCid > 0) {
            [$lLast, $lAt, $lUnread] = chPrivateLast($conn, $owner_id, $liveCid);
            if ($lAt !== null && strtotime($lAt) >= strtotime((string)$at)) { $last = $lLast; $at = $lAt; }
            $unread += $lUnread;
        }
        $out[] = [
            "chat_type" => "enquiry", "chat_id" => (int)$r['id'], "user_id" => (int)$r['user_id'], "conversation_id" => $liveCid ?: null,
            "name" => $r['name'] ?: 'Guest', "initials" => chInitials($r['name'] ?: 'Guest'), "source" => "Enquiry",
            "room" => null, "status_label" => $labels[$r['status']] ?? 'Enquiry', "phone_display" => chPhone($r['phone']),
            "last_message" => $last !== null ? chPreview($last) : null, "last_message_at" => $at,
            "time_label" => chTime($at),
            "unread" => $unread,
            "can_chat" => true, "enquiry_status" => $r['status'],
            "live_chat" => $liveCid > 0,   // true = the person tapped "Talk to Owner": replies go to their live chat
        ];
    }
    return $out;
}

/* every visit of this PG from both tables: PROPERTY_VISITS (the app's visits now) + VISITS (older visit entries) */
function chAllVisits($conn, $property_id) {
    $v = [];
    foreach (chQ($conn, "SELECT pv.id, pv.user_id, pv.visited_at, pv.time, pv.status, u.name, u.phone
                           FROM PROPERTY_VISITS pv LEFT JOIN USERS u ON u.user_id = pv.user_id
                          WHERE pv.property_id = ?", "i", $property_id) as $r)
        $v[] = ["user_id" => (int)$r['user_id'], "name" => $r['name'], "phone" => $r['phone'],
                "at" => $r['visited_at'], "time" => $r['time'], "status" => $r['status'] ?: 'upcoming'];
    foreach (chQ($conn, "SELECT v.visit_id, v.user_id, v.name AS vname, v.contact, v.visited_date, u.name, u.phone
                           FROM VISITS v LEFT JOIN USERS u ON u.user_id = v.user_id
                          WHERE v.property_id = ?", "i", $property_id) as $r)
        $v[] = ["user_id" => (int)$r['user_id'], "name" => $r['name'] ?: $r['vname'], "phone" => $r['phone'] ?: $r['contact'],
                "at" => $r['visited_date'], "time" => null, "status" => 'upcoming'];
    return $v;
}

/* Visits: every visitor of this PG, one row per person (their latest visit) */
function chVisitChats($conn, $owner_id, $property_id) {
    $people = [];
    foreach (chAllVisits($conn, $property_id) as $v) {
        $key = $v['user_id'] > 0 ? 'u' . $v['user_id'] : 'p' . substr(preg_replace('/\D/', '', (string)$v['phone']), -10);
        if ($v['user_id'] === (int)$owner_id) continue;
        if (!isset($people[$key]) || strtotime($v['at']) > strtotime($people[$key]['at'])) $people[$key] = $v;
    }
    $out = [];
    foreach ($people as $v) {
        $uid = $v['user_id'];
        $cid = $uid > 0 ? chPrivate($conn, $owner_id, $property_id, $uid) : 0;
        [$last, $lastAt, $unread] = chPrivateLast($conn, $owner_id, $cid);
        $vl = chVisitStatus($v['at'], $v['time'], $v['status']);
        $out[] = [
            "chat_type" => "visit", "chat_id" => $uid > 0 ? $uid : null, "user_id" => $uid ?: null, "conversation_id" => $cid ?: null,
            "name" => $v['name'] ?: 'Visitor', "initials" => chInitials($v['name'] ?: 'Visitor'), "source" => "Visitor",
            "room" => null, "status_label" => $vl, "phone_display" => chPhone($v['phone']),
            "last_message" => $last !== null ? chPreview($last) : null, "last_message_at" => $lastAt,
            "time_label" => chTime($lastAt), "unread" => $unread,
            "can_chat" => $uid > 0,          // a walk-in with no Urnest account can only be called
            "visit_at" => $v['at'],
        ];
    }
    usort($out, function ($a, $b) { return strtotime($b['visit_at']) <=> strtotime($a['visit_at']); });   // newest visit first
    return $out;
}

/* Groups: the PG's group chat(s) the owner is in */
function chGroupChats($conn, $owner_id, $property_id) {
    $rows = chQ($conn, "
        SELECT g.group_id, g.name, g.last_message, g.last_message_time,
               (SELECT COUNT(*) FROM community_members x WHERE x.group_id = g.group_id) AS members,
               (SELECT COUNT(*) FROM community_messages cm2 WHERE cm2.group_id = g.group_id AND cm2.sender_id <> ?
                  AND cm2.created_at > IFNULL(m.last_read_at, m.joined_at)) AS unread
        FROM community_members m
        JOIN community_groups g ON g.group_id = m.group_id AND g.is_active = 1 AND g.property_id = ?
        WHERE m.user_id = ?
        GROUP BY g.group_id", "iii", $owner_id, $property_id, $owner_id);
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            "chat_type" => "group", "chat_id" => (int)$r['group_id'], "user_id" => null, "conversation_id" => null,
            "name" => $r['name'], "initials" => chInitials($r['name']), "source" => "Group",
            "room" => null, "status_label" => (int)$r['members'] . ' members', "phone_display" => null,
            "last_message" => $r['last_message'] !== null ? chPreview($r['last_message']) : null, "last_message_at" => $r['last_message_time'],
            "time_label" => chTime($r['last_message_time']), "unread" => (int)$r['unread'], "can_chat" => true,
        ];
    }
    return $out;
}

/* mark one chat as read (tenant / visit: $cid = their 1-to-1 conversation) */
function chMarkRead($conn, $owner_id, $type, $id, $cid = 0) {
    if ($type === 'tenant' || $type === 'visit') {
        if ($cid > 0 && ($st = $conn->prepare("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND sender_id <> ? AND is_read = 0"))) {
            $st->bind_param("ii", $cid, $owner_id); $st->execute(); $st->close();
        }
    } elseif ($type === 'group') {
        if ($st = $conn->prepare("UPDATE community_members SET last_read_at = NOW(), unread_count = 0 WHERE group_id = ? AND user_id = ?")) {
            $st->bind_param("ii", $id, $owner_id); $st->execute(); $st->close();
        }
    } elseif ($type === 'enquiry') {
        chEnquiryReadCol($conn);
        if ($st = $conn->prepare("UPDATE inquery_data SET owner_read_id = IFNULL((SELECT MAX(id) FROM enquiry_messages WHERE enquiry_id = ?), 0) WHERE id = ?")) {
            $st->bind_param("ii", $id, $id); $st->execute(); $st->close();
        }
    }
}

/* is this person a tenant / visitor of this PG?  (tenant / visit chat_id = user_id) */
function chPersonOk($conn, $property_id, $type, $user_id) {
    if ($type === 'tenant')
        return (bool)chQ($conn, "SELECT 1 FROM BOOKINGS WHERE user_id = ? AND property_id = ? LIMIT 1", "ii", $user_id, $property_id);
    return (bool)chQ($conn, "SELECT 1 FROM PROPERTY_VISITS WHERE user_id = ? AND property_id = ? UNION SELECT 1 FROM VISITS WHERE user_id = ? AND property_id = ? LIMIT 1",
                     "iiii", $user_id, $property_id, $user_id, $property_id);
}

/* the push notification to the tenant / group: urneststay.in's EXISTING webchat/notify_message.php (the same file the
   websocket server calls after it saves a message). Short wait only - notify_message.php keeps going after we hang up. */
function chNotify($cfg, array $params) {
    $base = (is_array($cfg) && !empty($cfg['main_site_url'])) ? rtrim($cfg['main_site_url'], '/') : 'https://urneststay.in';
    if (!function_exists('curl_init')) return "not sent (curl missing)";
    $ch = curl_init($base . '/webchat/notify_message.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($params),
                            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1500, CURLOPT_NOSIGNAL => 1]);
    $res = curl_exec($ch);
    $err = curl_errno($ch);
    curl_close($ch);
    if ($err === 28) return "requested";                       // timed out on our side = still being sent there
    if ($err) return "failed";                                 // could not reach urneststay.in (the message itself is saved)
    $j = json_decode((string)$res, true);
    return is_array($j) && !empty($j['success']) ? "sent" : "requested";
}

/* Send ONE message through the app's websocket (chat server), as the owner, like the app does.
   The chat server saves it, delivers it live to the tenant / group and sends the push.
   Returns the chat server's reply ({"type":"message", message_id, ...}) or null when the socket cannot be reached.
   Tries the server's own port first (same machine: 'socket_internal' in config.php, default tcp://127.0.0.1:8100),
   then the public address (socket_url, default wss://urneststay.in/socket). */
function chWsSend($cfg, $user_id, array $payload) {
    $targets = [];
    $internal = (is_array($cfg) && isset($cfg['socket_internal'])) ? (string)$cfg['socket_internal'] : 'tcp://127.0.0.1:8100';
    if ($internal !== '' && ($p = parse_url($internal)) && !empty($p['host']))
        $targets[] = ['tcp://' . $p['host'] . ':' . ($p['port'] ?? 8100), $p['host'] . ':' . ($p['port'] ?? 8100), rtrim($p['path'] ?? '', '/')];
    $pub = (is_array($cfg) && !empty($cfg['socket_url'])) ? (string)$cfg['socket_url'] : 'wss://urneststay.in/socket';
    if (($p = parse_url($pub)) && !empty($p['host'])) {
        $tls = ($p['scheme'] ?? 'wss') === 'wss';
        $port = $p['port'] ?? ($tls ? 443 : 80);
        $targets[] = [($tls ? 'ssl://' : 'tcp://') . $p['host'] . ':' . $port, $p['host'], rtrim($p['path'] ?? '', '/')];
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    foreach ($targets as [$addr, $host, $path]) {
        $ctx = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => explode(':', $host)[0]]]);
        $s = @stream_socket_client($addr, $en, $es, 2, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) continue;
        stream_set_timeout($s, 3);
        fwrite($s, "GET " . ($path === '' ? '' : $path) . "/?user_id=" . (int)$user_id . " HTTP/1.1\r\nHost: $host\r\nUpgrade: websocket\r\n"
                 . "Connection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $head = '';
        while (strpos($head, "\r\n\r\n") === false && !feof($s)) { $l = fgets($s); if ($l === false) break; $head .= $l; }
        if (strpos($head, ' 101') === false) { fclose($s); continue; }
        /* send (client frames must be masked) */
        $len = strlen($json); $mask = random_bytes(4); $m = '';
        for ($i = 0; $i < $len; $i++) $m .= $json[$i] ^ $mask[$i % 4];
        $hdr = chr(0x81) . ($len < 126 ? chr(0x80 | $len) : ($len < 65536 ? chr(0xFE) . pack('n', $len) : chr(0xFF) . pack('J', $len)));
        fwrite($s, $hdr . $mask . $m);
        /* wait for the chat server's echo of OUR message (max ~4 s) */
        stream_set_blocking($s, false);
        $buf = ''; $end = microtime(true) + 4; $found = null;
        while (microtime(true) < $end && $found === null) {
            $c = fread($s, 65536);
            if ($c === '' || $c === false) { if (feof($s)) break; usleep(30000); continue; }
            $buf .= $c;
            while (strlen($buf) >= 2) {
                $l = ord($buf[1]) & 0x7f; $off = 2;
                if ($l === 126) { if (strlen($buf) < 4) break; $l = unpack('n', substr($buf, 2, 2))[1]; $off = 4; }
                elseif ($l === 127) { if (strlen($buf) < 10) break; $l = unpack('J', substr($buf, 2, 8))[1]; $off = 10; }
                if (strlen($buf) < $off + $l) break;
                $op = ord($buf[0]) & 0x0f; $frame = substr($buf, $off, $l); $buf = substr($buf, $off + $l);
                if ($op !== 1) continue;
                $d = json_decode($frame, true);
                if (!is_array($d)) continue;
                if (($d['type'] ?? '') === 'error') { $found = false; break; }
                $mine = (int)($d['sender_id'] ?? 0) === (int)$user_id && (string)($d['message'] ?? '') === (string)$payload['message'];
                if ($mine && ($d['type'] ?? '') === 'message' && (int)($d['conversation_id'] ?? 0) === (int)($payload['conversation_id'] ?? -1)) $found = $d;
                if ($mine && ($d['type'] ?? '') === 'group_message' && (int)($d['group_id'] ?? 0) === (int)($payload['group_id'] ?? -1)) $found = $d;
            }
        }
        @fwrite($s, chr(0x88) . chr(0x80) . random_bytes(4));   // close frame
        fclose($s);
        if ($found) return $found;
        if ($found === false) return null;   // the chat server refused it - do not try the other address
        return ["unconfirmed" => true];      // sent, but no echo in time - the caller checks the table (never sent twice)
    }
    return null;
}

/* ================= POST: send / read ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action  = strtolower(trim((string)($in['action'] ?? '')));
    $type    = strtolower(trim((string)($in['chat_type'] ?? '')));
    $chat_id = (int)($in['chat_id'] ?? 0);
    if (!in_array($action, ['send', 'read'], true)) chOut(["success" => false, "message" => "action is required: send or read"], 400);
    if (!in_array($type, ['tenant', 'enquiry', 'visit', 'group'], true) || $chat_id <= 0)
        chOut(["success" => false, "message" => "chat_type (tenant, enquiry, visit, group) and chat_id are required"], 400);

    /* enquiry where the person tapped "Talk to Owner": it goes on in their live chat */
    $enqLive = null;
    if ($type === 'enquiry') {
        $eq = chQ($conn, "SELECT id, user_id, status, created_at FROM inquery_data WHERE id = ? AND property_id = ? LIMIT 1", "ii", $chat_id, $property_id)[0] ?? null;
        if ($eq) { [$lc] = chEnquiryLive($conn, $owner_id, $property_id, $eq); if ($lc > 0) $enqLive = $eq + ['cid' => $lc]; }
    }

    if ($action === 'read') {
        $cid = in_array($type, ['tenant', 'visit'], true) ? chPrivate($conn, $owner_id, $property_id, $chat_id) : 0;
        chMarkRead($conn, $owner_id, $type, $chat_id, $cid);
        if ($enqLive) chMarkRead($conn, $owner_id, 'tenant', (int)$enqLive['user_id'], (int)$enqLive['cid']);
        chOut(["success" => true, "message" => "Marked as read"]);
    }

    /* send */
    $text = trim((string)($in['message'] ?? ''));
    if ($text === '') chOut(["success" => false, "message" => "message is required"], 400);
    $oName = chQ($conn, "SELECT name FROM USERS WHERE user_id = ? LIMIT 1", "i", $owner_id)[0]['name'] ?? 'Owner';
    $now = date('Y-m-d H:i:s');
    $sentBubble = function ($mid) use ($oName, $text, $now) {
        return ["message_id" => $mid, "from_me" => true, "sender_name" => $oName, "text" => $text, "kind" => "text", "attachment" => null,
                "time_label" => date('g:i A', strtotime($now)), "date_label" => chDay($now), "created_at" => $now];
    };

    /* tenant / visitor: saved in their 1-to-1 chat of this PG (the same chat they see in the app), then the push */
    if ($enqLive) {
        /* the owner answers in the person's live chat; MateBot stays silent from now on */
        if ($enqLive['status'] !== 'owner_replied')
            $conn->query("UPDATE inquery_data SET status = 'owner_replied', last_message_at = NOW() WHERE id = " . (int)$enqLive['id']);
        $chat_id = (int)$enqLive['user_id'];   // below: the 1-to-1 chat with this person
    }
    if ($type === 'tenant' || $type === 'visit' || $enqLive) {
        if (!$enqLive && !chPersonOk($conn, $property_id, $type, $chat_id))
            chOut(["success" => false, "message" => ($type === 'tenant' ? "Tenant" : "Visitor") . " not found in this property"], 404);
        $cid = chPrivate($conn, $owner_id, $property_id, $chat_id, true);
        if ($cid <= 0) chOut(["success" => false, "message" => "Could not open the chat"], 500);
        /* messages.message is a latin1 column (same rule as the reminders): signs it cannot hold are changed, never fail the insert */
        $save = str_replace(['₹', '—', '–', '·', '’', '‘', '“', '”'], ['Rs ', '-', '-', '-', "'", "'", '"', '"'], $text);
        $save = preg_replace('/[^\x{0000}-\x{00FF}]/u', '?', $save);

        /* 1st choice: through the WEBSOCKET (the chat server saves it, the tenant's app shows it at once, push too) */
        $ws = chWsSend($cfg, (int)$owner_id, ["type" => "private", "conversation_id" => $cid, "receiver_id" => $chat_id, "message" => $save]);
        if ($ws && !empty($ws['unconfirmed'])) {   // sent but the echo was late: is it saved? then do not save it again
            usleep(500000);
            $ws = chQ($conn, "SELECT message_id FROM messages WHERE conversation_id = ? AND sender_id = ? AND message = ? AND created_at >= NOW() - INTERVAL 30 SECOND
                               ORDER BY message_id DESC LIMIT 1", "iis", $cid, $owner_id, $save)[0] ?? null;
        }
        if ($ws && !empty($ws['message_id'])) {
            $b = $sentBubble((int)$ws['message_id']); $b['text'] = $save;
            chOut(["success" => true, "message" => "Sent", "sent_via" => "websocket", "conversation_id" => $cid, "push" => "sent by chat server", "sent" => $b]);
        }

        /* websocket not reachable: save it here + push (the tenant sees it when the chat refreshes) */
        $st = $conn->prepare("INSERT INTO messages (conversation_id, sender_id, message, is_read, created_at) VALUES (?, ?, ?, 0, NOW())");
        $st->bind_param("iis", $cid, $owner_id, $save);
        if (!$st->execute()) chOut(["success" => false, "message" => "Could not save the message: " . $st->error], 500);
        $mid = (int)$conn->insert_id;
        $st->close();
        $push = chNotify($cfg, ["conversation_id" => $cid, "sender_id" => (int)$owner_id, "message" => mb_substr($save, 0, 200), "message_id" => $mid]);
        $b = $sentBubble($mid); $b['text'] = $save;
        chOut(["success" => true, "message" => "Sent", "sent_via" => "api", "conversation_id" => $cid, "push" => $push, "sent" => $b]);
    }

    /* group: same as the websocket server does for a group message */
    if ($type === 'group') {
        $mem = chQ($conn, "SELECT m.role FROM community_members m JOIN community_groups g ON g.group_id = m.group_id
                            WHERE m.group_id = ? AND m.user_id = ? AND g.property_id = ? LIMIT 1", "iii", $chat_id, $owner_id, $property_id)[0] ?? null;
        if (!$mem) chOut(["success" => false, "message" => "Group not found in this property"], 404);

        /* 1st choice: through the WEBSOCKET (members online see it at once) */
        $ws = chWsSend($cfg, (int)$owner_id, ["type" => "group", "group_id" => $chat_id, "message" => $text]);
        if ($ws && !empty($ws['unconfirmed'])) {
            usleep(500000);
            $ws = chQ($conn, "SELECT message_id FROM community_messages WHERE group_id = ? AND sender_id = ? AND message = ? AND created_at >= NOW() - INTERVAL 30 SECOND
                               ORDER BY message_id DESC LIMIT 1", "iis", $chat_id, $owner_id, $text)[0] ?? null;
        }
        if ($ws && !empty($ws['message_id'])) {
            chOut(["success" => true, "message" => "Sent", "sent_via" => "websocket", "push" => "sent by chat server", "sent" => $sentBubble((int)$ws['message_id'])]);
        }

        $st = $conn->prepare("INSERT INTO community_messages (group_id, sender_id, message, message_type, created_at) VALUES (?, ?, ?, 'text', NOW())");
        $st->bind_param("iis", $chat_id, $owner_id, $text);
        if (!$st->execute()) chOut(["success" => false, "message" => "Could not save the message: " . $st->error], 500);
        $mid = (int)$conn->insert_id;
        $st->close();
        if ($st = $conn->prepare("UPDATE community_groups SET last_message = ?, last_message_time = NOW(), last_activity = NOW() WHERE group_id = ?")) {
            $st->bind_param("si", $text, $chat_id); $st->execute(); $st->close();
        }
        $conn->query("UPDATE community_members SET unread_count = unread_count + 1 WHERE group_id = " . (int)$chat_id . " AND user_id <> " . (int)$owner_id);
        $push = chNotify($cfg, ["group_id" => $chat_id, "sender_id" => (int)$owner_id, "message" => mb_substr($text, 0, 200), "message_id" => $mid, "message_type" => "text"]);
        chOut(["success" => true, "message" => "Sent", "sent_via" => "api", "push" => $push, "sent" => $sentBubble($mid)]);
    }

    $enq =chQ($conn, "SELECT id, status FROM inquery_data WHERE id = ? AND property_id = ? LIMIT 1", "ii", $chat_id, $property_id)[0] ?? null;
    if (!$enq) chOut(["success" => false, "message" => "Enquiry not found in this property"], 404);

    /* the owner joins the enquiry first (same as the app's Take Over: MateBot stops replying) */
    if ($enq['status'] !== 'owner_replied') {
        $conn->query("UPDATE inquery_data SET status = 'owner_replied', last_message_at = NOW() WHERE id = " . (int)$chat_id);
        $conn->query("INSERT INTO enquiry_messages (enquiry_id, role, sender_id, sender_name, message, created_at)
                      VALUES (" . (int)$chat_id . ", 'bot', NULL, 'MateBot', 'Owner has joined the chat.', NOW())");
    }
    $st = $conn->prepare("INSERT INTO enquiry_messages (enquiry_id, role, sender_id, sender_name, message, created_at) VALUES (?, 'owner', ?, ?, ?, NOW())");
    $st->bind_param("iiss", $chat_id, $owner_id, $oName, $text);
    $st->execute();
    $mid = (int)$conn->insert_id;
    $st->close();
    $conn->query("UPDATE inquery_data SET last_message_at = NOW() WHERE id = " . (int)$chat_id);

    $now = date('Y-m-d H:i:s');
    chOut(["success" => true, "message" => "Sent", "sent" => [
        "message_id" => $mid, "from_me" => true, "sender_name" => $oName, "text" => $text, "kind" => "text", "attachment" => null,
        "time_label" => date('g:i A', strtotime($now)), "date_label" => chDay($now), "created_at" => $now,
    ]]);
}

/* ================= GET: open one chat ================= */
$type    = strtolower(trim((string)($in['chat_type'] ?? '')));
$chat_id = (int)($in['chat_id'] ?? 0);
if ($type !== '' || $chat_id > 0) {
    if (!in_array($type, ['tenant', 'enquiry', 'visit', 'group'], true) || $chat_id <= 0)
        chOut(["success" => false, "message" => "chat_type (tenant, enquiry, visit, group) and chat_id are required"], 400);

    $messages = []; $chat = null; $send = null;
    $addMsg = function ($id, $fromMe, $sender, $text, $at, $kind = 'text') use (&$messages) {
        $att = chAtt($text);   // photo / video / voice / file -> kind "image" | "video" | "audio" | "file", text = caption
        if ($att) { $kind = in_array($att['type'], ['image', 'video', 'audio'], true) ? $att['type'] : 'file'; $text = $att['caption']; unset($att['caption']); }
        $messages[] = [
            "message_id" => $id, "from_me" => $fromMe, "sender_name" => $sender, "text" => $text, "kind" => $kind,
            "attachment" => $att,   // null for a normal text message, else { type, url, name, size, duration }
            "time_label" => $at ? date('g:i A', strtotime($at)) : null, "date_label" => $at ? chDay($at) : null, "created_at" => $at,
        ];
    };

    if ($type === 'tenant' || $type === 'visit') {
        $other = $chat_id;   // the person's user_id
        if (!chPersonOk($conn, $property_id, $type, $other))
            chOut(["success" => false, "message" => ($type === 'tenant' ? "Tenant" : "Visitor") . " not found in this property"], 404);
        $cid = chPrivate($conn, $owner_id, $property_id, $other, true);
        $u = chQ($conn, "SELECT name, phone FROM USERS WHERE user_id = ? LIMIT 1", "i", $other)[0] ?? ['name' => null, 'phone' => null];
        $room = chQ($conn, "SELECT r.room_number, b.bed_number FROM BOOKINGS b JOIN ROOM r ON r.room_id = b.room_id
                             WHERE b.user_id = ? AND b.property_id = ? ORDER BY b.booking_id DESC LIMIT 1", "ii", $other, $property_id)[0] ?? null;
        $roomLabel = $room ? 'Room ' . $room['room_number'] . ($room['bed_number'] ? ' · B' . (int)$room['bed_number'] : '') : null;
        $visit = null;
        if ($type === 'visit') {
            foreach (chAllVisits($conn, $property_id) as $v)
                if ($v['user_id'] === $other && (!$visit || strtotime($v['at']) > strtotime($visit['at']))) $visit = $v;
        }
        $vl = $visit ? chVisitStatus($visit['at'], $visit['time'], $visit['status']) : null;
        $ph = chPhone($u['phone']);
        $chat = [
            "chat_type" => $type, "chat_id" => $other, "user_id" => $other, "conversation_id" => $cid ?: null,
            "name" => $u['name'], "initials" => chInitials($u['name']), "phone" => $u['phone'], "phone_display" => $ph,
            "room" => $roomLabel,
            "subtitle" => $type === 'visit'
                ? trim((strpos((string)$vl, 'Visit booked') === 0 ? 'Visit booked' : (string)$vl) . ($ph ? ' · ' . $ph : ''), ' ·')
                : trim(($roomLabel ?? 'Tenant') . ($ph ? ' · ' . $ph : '')),
        ];
        if ($cid > 0) {
            foreach (chQ($conn, "SELECT m.message_id, m.sender_id, m.message, m.created_at, u.name
                                   FROM messages m LEFT JOIN USERS u ON u.user_id = m.sender_id
                                  WHERE m.conversation_id = ? ORDER BY m.message_id", "i", $cid) as $m)
                $addMsg((int)$m['message_id'], (int)$m['sender_id'] === (int)$owner_id, $m['name'], $m['message'], $m['created_at']);
        }
        if ($vl && strpos($vl, 'Visit booked') === 0) {   // grey line "Visit booked for tomorrow, 11:00 AM" (after the older messages)
            $now = date('Y-m-d H:i:s');
            $pos = 0; foreach ($messages as $i => $m) { if (date('Y-m-d', strtotime($m['created_at'])) < date('Y-m-d')) $pos = $i + 1; }
            array_splice($messages, $pos, 0, [[
                "message_id" => null, "from_me" => false, "sender_name" => null, "text" => $vl, "kind" => "system", "attachment" => null,
                "time_label" => null, "date_label" => chDay($now), "created_at" => null,
            ]]);
        }
        chMarkRead($conn, $owner_id, $type, $other, $cid);
        $send = ["via" => "socket",   // live: the tenant's app gets it at once (same as the app's chat)
                 "payload"     => ["type" => "private", "conversation_id" => $cid, "receiver_id" => $other],
                 "api_payload" => ["action" => "send", "property_id" => $property_id, "chat_type" => $type, "chat_id" => $other]];   // if the socket is not connected
    } elseif ($type === 'enquiry') {
        $e = chQ($conn, "SELECT iq.id, iq.user_id, iq.status, iq.created_at, iq.move_in, iq.room_type, iq.budget_min, iq.budget_max,
                                iq.meals_required, iq.food_type, iq.tenant_type, u.name, u.phone
                           FROM inquery_data iq LEFT JOIN USERS u ON u.user_id = iq.user_id
                          WHERE iq.id = ? AND iq.property_id = ? LIMIT 1", "ii", $chat_id, $property_id)[0] ?? null;
        if (!$e) chOut(["success" => false, "message" => "Enquiry not found in this property"], 404);
        $chat = [
            "chat_type" => "enquiry", "chat_id" => $chat_id, "user_id" => (int)$e['user_id'], "conversation_id" => null,
            "name" => $e['name'] ?: 'Guest', "initials" => chInitials($e['name'] ?: 'Guest'),
            "phone" => $e['phone'], "phone_display" => chPhone($e['phone']), "room" => null,
            "subtitle" => trim('Enquiry' . (chPhone($e['phone']) ? ' · ' . chPhone($e['phone']) : '')),
            "enquiry_status" => $e['status'],                       // ai_handling / needs_owner / owner_replied / closed
            "bot_is_replying" => $e['status'] !== 'owner_replied',  // true = MateBot answers; your first message takes over
            "wants" => ["move_in" => $e['move_in'], "room_type" => $e['room_type'], "budget_min" => $e['budget_min'], "budget_max" => $e['budget_max'],
                        "meals_required" => $e['meals_required'], "food_type" => $e['food_type'], "tenant_type" => $e['tenant_type']],
        ];
        /* "Talk to Owner" tapped -> the conversation goes on in the person's LIVE chat (the one in their app) */
        [$liveCid, $liveSince] = chEnquiryLive($conn, $owner_id, $property_id, $e);
        $chat['conversation_id'] = $liveCid ?: null;
        $chat['live_chat']       = $liveCid > 0;
        $chat['bot_is_replying'] = $e['status'] === 'ai_handling';   // MateBot answers only while ai_handling

        /* the MateBot conversation. With a live chat its ids are NEGATIVE (-id) so they can never clash with the live chat's
           message ids, and polling with &after=<last_message_id> only ever brings new live messages. */
        foreach (chQ($conn, "SELECT id, role, sender_id, sender_name, message, created_at FROM enquiry_messages WHERE enquiry_id = ? ORDER BY id", "i", $chat_id) as $m) {
            $isSystem = $m['role'] === 'bot' && ($m['message'] === 'Owner has joined the chat.' || strpos($m['message'], "You're now connected with the owner") === 0);
            $addMsg($liveCid > 0 ? -(int)$m['id'] : (int)$m['id'], $m['role'] === 'owner', $m['role'] === 'bot' ? 'MateBot' : $m['sender_name'], $m['message'], $m['created_at'], $isSystem ? 'system' : 'text');
        }
        if ($liveCid > 0) {
            /* then the live chat from the moment they tapped "Talk to Owner" */
            foreach (chQ($conn, "SELECT m.message_id, m.sender_id, m.message, m.created_at, u.name
                                   FROM messages m LEFT JOIN USERS u ON u.user_id = m.sender_id
                                  WHERE m.conversation_id = ? AND m.created_at >= ? ORDER BY m.message_id", "is", $liveCid, (string)$liveSince) as $m)
                $addMsg((int)$m['message_id'], (int)$m['sender_id'] === (int)$owner_id, $m['name'], $m['message'], $m['created_at']);
            chMarkRead($conn, $owner_id, 'tenant', (int)$e['user_id'], $liveCid);   // live messages read too
        }
        chMarkRead($conn, $owner_id, "enquiry", $chat_id);
        $send = $liveCid > 0
            ? ["via" => "socket",   // live: the person's app gets it at once (same as a tenant chat)
               "payload"     => ["type" => "private", "conversation_id" => $liveCid, "receiver_id" => (int)$e['user_id']],
               "api_payload" => ["action" => "send", "property_id" => $property_id, "chat_type" => "enquiry", "chat_id" => $chat_id]]
            : ["via" => "api",      // enquiry chats are not on the websocket (same as the app)
               "payload"     => ["action" => "send", "property_id" => $property_id, "chat_type" => "enquiry", "chat_id" => $chat_id],
               "api_payload" => ["action" => "send", "property_id" => $property_id, "chat_type" => "enquiry", "chat_id" => $chat_id]];
    } else {   // group
        $g = chQ($conn, "SELECT g.group_id, g.name FROM community_groups g JOIN community_members m ON m.group_id = g.group_id AND m.user_id = ?
                          WHERE g.group_id = ? AND g.property_id = ? LIMIT 1", "iii", $owner_id, $chat_id, $property_id)[0] ?? null;
        if (!$g) chOut(["success" => false, "message" => "Group not found in this property"], 404);
        $cnt = (int)(chQ($conn, "SELECT COUNT(*) AS n FROM community_members WHERE group_id = ?", "i", $chat_id)[0]['n'] ?? 0);
        $chat = [
            "chat_type" => "group", "chat_id" => $chat_id, "user_id" => null, "conversation_id" => null,
            "name" => $g['name'], "initials" => chInitials($g['name']), "phone" => null, "phone_display" => null, "room" => null,
            "subtitle" => $cnt . ' member' . ($cnt === 1 ? '' : 's'),
        ];
        $rows = chQ($conn, "SELECT * FROM (SELECT cm.message_id, cm.sender_id, cm.message, cm.message_type, cm.created_at, u.name
                                             FROM community_messages cm LEFT JOIN USERS u ON u.user_id = cm.sender_id
                                            WHERE cm.group_id = ? ORDER BY cm.message_id DESC LIMIT 200) t ORDER BY message_id", "i", $chat_id);
        foreach ($rows as $m)
            $addMsg((int)$m['message_id'], (int)$m['sender_id'] === (int)$owner_id, $m['name'], $m['message'], $m['created_at'],
                    $m['message_type'] === 'system' ? 'system' : 'text');
        chMarkRead($conn, $owner_id, 'group', $chat_id);
        $send = ["via" => "socket",
                 "payload"     => ["type" => "group", "group_id" => $chat_id],
                 "api_payload" => ["action" => "send", "property_id" => $property_id, "chat_type" => "group", "chat_id" => $chat_id]];
    }

    /* polling: ?after=<last_message_id> gives only the messages that came after it (the page asks every few seconds) */
    $lastId = 0; foreach ($messages as $m) if ((int)$m['message_id'] > $lastId) $lastId = (int)$m['message_id'];
    $after = (int)($in['after'] ?? 0);
    if ($after > 0) $messages = array_values(array_filter($messages, function ($m) use ($after) { return (int)$m['message_id'] > $after; }));

    chOut(["success" => true, "chat" => $chat, "messages" => $messages, "last_message_id" => $lastId, "send" => $send, "socket" => $socket]);
}

/* ================= GET: chat list ================= */
$tab    = strtolower(trim((string)($in['tab'] ?? 'all')));
$search = trim((string)($in['search'] ?? ''));
if (!in_array($tab, ['all', 'tenants', 'enquiries', 'visits', 'groups'], true))
    chOut(["success" => false, "message" => "tab must be one of: all, tenants, enquiries, visits, groups"], 400);

$full = [
    "tenants"   => chTenantChats($conn, $owner_id, $property_id),
    "enquiries" => chEnquiryChats($conn, $property_id, $owner_id),
    "visits"    => chVisitChats($conn, $owner_id, $property_id),
    "groups"    => chGroupChats($conn, $owner_id, $property_id),
];

/* side-menu badge: every unread message once (a tenant who also visited has ONE 1-to-1 chat) - never filtered by search */
$unreadTotal = 0; $counted = [];
foreach ($full as $list) foreach ($list as $c) {
    $k = $c['conversation_id'] ? 'c' . $c['conversation_id'] : $c['chat_type'] . $c['chat_id'];
    if (isset($counted[$k])) continue;
    $counted[$k] = true; $unreadTotal += $c['unread'];
}

$byTab = $full;
if ($search !== '') {
    $s = mb_strtolower($search); $sd = preg_replace('/\D/', '', $search);
    foreach ($byTab as $k => $list) {
        $byTab[$k] = array_values(array_filter($list, function ($c) use ($s, $sd) {
            return mb_strpos(mb_strtolower((string)$c['name']), $s) !== false
                || ($c['room'] !== null && mb_strpos(mb_strtolower((string)$c['room']), $s) !== false)
                || ($sd !== '' && strpos(preg_replace('/\D/', '', (string)$c['phone_display']), $sd) !== false)
                || mb_strpos(mb_strtolower((string)$c['last_message']), $s) !== false;
        }));
    }
}

/* order: chats with messages newest first, then the ones with no chat yet */
$order = function (array $list, $noChatSort) {
    $with = array_values(array_filter($list, function ($c) { return $c['last_message_at'] !== null; }));
    $without = array_values(array_filter($list, function ($c) { return $c['last_message_at'] === null; }));
    usort($with, function ($a, $b) { return strtotime($b['last_message_at']) <=> strtotime($a['last_message_at']); });
    if ($noChatSort) usort($without, $noChatSort);
    return array_merge($with, $without);
};
$byRoom = function ($a, $b) { return strnatcasecmp((string)$a['status_label'], (string)$b['status_label']) ?: strcasecmp((string)$a['name'], (string)$b['name']); };
$byTab['tenants']   = $order($byTab['tenants'], $byRoom);     // no chat yet -> by room number
$byTab['enquiries'] = $order($byTab['enquiries'], null);
$byTab['visits']    = $order($byTab['visits'], null);         // no chat yet -> newest visit first
$byTab['groups']    = $order($byTab['groups'], null);
$all = $order(array_merge($byTab['tenants'], $byTab['enquiries'], $byTab['visits']), null);   // All = tenants + enquiries + visitors

chOut([
    "success"      => true,
    "property_id"  => $property_id,
    "unread_total" => $unreadTotal,
    "tab"          => $tab,
    "search"       => $search,
    "tabs" => [
        ["key" => "all",       "label" => "All",       "count" => count($all)],
        ["key" => "tenants",   "label" => "Tenants",   "count" => count($byTab['tenants'])],
        ["key" => "enquiries", "label" => "Enquiries", "count" => count($byTab['enquiries'])],
        ["key" => "visits",    "label" => "Visits",    "count" => count($byTab['visits'])],
        ["key" => "groups",    "label" => "Groups",    "count" => count($byTab['groups'])],
    ],
    "chats"  => $tab === 'all' ? $all : $byTab[$tab],
    "socket" => $socket,
]);

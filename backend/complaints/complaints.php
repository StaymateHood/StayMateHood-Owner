<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/complaints/complaints.php          Header: Authorization: Bearer <owner jwt>
 * ------------------------------------------------------------------------------------------------------
 * The "Complaints" page of the owner website. Same TICKETS table as the app: what tenants raise in the app shows here,
 * and what the owner changes here shows in the app.
 *
 * GET ?property_id=256 [&tab=open|past_deadline|resolved|all] [&room_id=273] [&search=geyser]
 *   cards          open { count, high_priority }, past_deadline { count }, average_fix_time { hours, label "17 hrs" } (last 30 days),
 *                  repair_spend { amount, month_short "Oct" } (resolved this month)
 *   alert          the yellow box: a room with 3+ complaints of one kind in 60 days
 *                  { room_id, room_number, category, count, days, repair_spend }   (null = nothing to warn)
 *                  "See history" = this same GET with &room_id=<alert.room_id>&tab=all
 *   tabs[]         Open / Past deadline / Resolved / All with counts
 *   complaints[]   { ticket_id, code "TK-118", title, description, category, room_id, room "Room 203" | "Common",
 *                    raised_by, raised_by_id, priority "High"|"Medium"|"Low", age_label "1d" | "10h", past_deadline,
 *                    deadline_at, assigned_to (null = Unassigned), status "Open"|"In progress"|"Resolved",
 *                    note, photo, repair_cost, created_at, resolved_at }
 *   form           for "Log complaint": categories[], priorities[], rooms[] { room_id, room_number, tenants[] { user_id, name } }
 *
 * Deadline by priority: High 24 h, Medium 48 h, Low 72 h (from when it was raised).
 *
 * POST form-data:
 *   action=add     title (subject), description, category, priority (High|Medium|Low), room_id (0 = Common),
 *                  raised_by (tenant user_id, optional - empty = you), assigned_to (optional), photo (file, optional)
 *   action=update  ticket_id + any of:
 *                    status       open | in_progress | resolved      (resolved -> the tenant gets "Request resolved" like in the app)
 *                    priority     High | Medium | Low
 *                    assigned_to  "ACT Fibernet" / "Ramesh (plumber)"   (empty = Unassigned)
 *                    note         text
 *                    repair_cost  amount spent (with status=resolved) -> also saved as a Maintenance expense
 *                    paid_via     Cash | UPI/Bank   (for that expense, default Cash)
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user(), $__mainRoot

function cpOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function cpQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
/* three columns added to TICKETS the first time (nothing existing changes):
   category (Electrical, Plumbing ...), assigned_to_name (a person or company, free text), repair_cost */
function cpSetup($conn) {
    $have = [];
    $r = $conn->query("SHOW COLUMNS FROM TICKETS");
    while ($r && ($c = $r->fetch_assoc())) $have[$c['Field']] = true;
    if (empty($have['category']))         @$conn->query("ALTER TABLE TICKETS ADD COLUMN category VARCHAR(50) NULL");
    if (empty($have['assigned_to_name'])) @$conn->query("ALTER TABLE TICKETS ADD COLUMN assigned_to_name VARCHAR(150) NULL");
    if (empty($have['repair_cost']))      @$conn->query("ALTER TABLE TICKETS ADD COLUMN repair_cost DECIMAL(12,2) NULL");
}
function cpPriority($p) {   // the app saves Low / Medium / High / Urgent / Normal -> the page shows High / Medium / Low
    $p = strtolower(trim((string)$p));
    if ($p === 'high' || $p === 'urgent') return 'High';
    if ($p === 'low') return 'Low';
    return 'Medium';   // Medium, Normal, empty
}
function cpStatus($s) {
    if (in_array($s, ['Resolved', 'Closed'], true)) return 'Resolved';
    if ($s === 'InProgress') return 'In progress';
    return 'Open';     // New, Open, Accepted
}
function cpAge($from, $to) {
    $s = max(0, strtotime($to) - strtotime($from));
    return $s < 86400 ? max(1, (int)floor($s / 3600)) . 'h' : (int)floor($s / 86400) . 'd';
}

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) cpOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) cpOut(["success" => false, "message" => "property_id is required"], 400);
$prop = cpQ($conn, "SELECT property_id, name, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) cpOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) cpOut(["success" => false, "message" => "This is not your property"], 403);
cpSetup($conn);
@$conn->query("SET SESSION sql_mode = ''");

$cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
$mainUrl  = (is_array($cfg) && !empty($cfg['main_site_url'])) ? rtrim($cfg['main_site_url'], '/') : 'https://urneststay.in';
$mainRoot = isset($__mainRoot) ? (string)$__mainRoot : '';

$CATEGORIES = ['Electrical', 'Plumbing', 'Internet', 'Appliance', 'Furniture', 'Cleaning', 'Food', 'Water', 'Security', 'Other'];
$HOURS = ['High' => 24, 'Medium' => 48, 'Low' => 72];

/* ================= POST: Log complaint / update ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($in['action'])) {
    $action = strtolower(trim((string)$in['action']));

    if ($action === 'add') {
        $title = trim((string)($in['title'] ?? $in['subject'] ?? ''));
        $desc  = trim((string)($in['description'] ?? ''));
        $cat   = trim((string)($in['category'] ?? ''));
        $pri   = cpPriority($in['priority'] ?? 'Medium');
        $room  = (int)($in['room_id'] ?? 0);
        $by    = (int)($in['raised_by'] ?? 0);
        $assg  = trim((string)($in['assigned_to'] ?? ''));
        if ($title === '') cpOut(["success" => false, "message" => "title is required"], 400);
        if ($room > 0 && !cpQ($conn, "SELECT 1 FROM ROOM WHERE room_id = ? AND property_id = ?", "ii", $room, $property_id))
            cpOut(["success" => false, "message" => "room_id is not in this property"], 400);
        if ($by > 0 && $by !== (int)$owner_id && !cpQ($conn, "SELECT 1 FROM BOOKINGS WHERE user_id = ? AND property_id = ? LIMIT 1", "ii", $by, $property_id))
            cpOut(["success" => false, "message" => "raised_by is not a tenant of this property"], 400);
        if ($by <= 0) $by = (int)$owner_id;

        /* photo: saved where the app saves complaint photos (urneststay.in/tickets/uploads/), stored the app's way */
        $photo = null;
        if (!empty($_FILES['photo']) && (int)$_FILES['photo']['error'] === UPLOAD_ERR_OK && $mainRoot !== '') {
            $ext = strtolower(pathinfo((string)$_FILES['photo']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) cpOut(["success" => false, "message" => "Only image files are allowed"], 400);
            $dir = rtrim($mainRoot, "/\\") . '/tickets/uploads/';
            if (!is_dir($dir)) @mkdir($dir, 0777, true);
            $name = uniqid('ticket_') . '.' . $ext;
            $tmp = $_FILES['photo']['tmp_name'];
            if (is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dir . $name) : @rename($tmp, $dir . $name)) $photo = 'uploads/' . $name;
        }
        $now = date('Y-m-d H:i:s');
        $type = 'Maintenance'; $status = 'Open'; $note = '';
        $assgDb = $assg !== '' ? $assg : null; $catDb = $cat !== '' ? $cat : null;
        $st = $conn->prepare("INSERT INTO TICKETS (user_id, property_id, room_id, subject, description, ticket_type, priority, status, place,
                                                   note, created_at, updated_at, attachments, category, assigned_to_name)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $place = $room > 0 ? 'My Room' : 'Common area';
        $st->bind_param("iiissssssssssss", $by, $property_id, $room, $title, $desc, $type, $pri, $status, $place, $note, $now, $now, $photo, $catDb, $assgDb);
        if (!$st->execute()) cpOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
        $tid = (int)$conn->insert_id; $st->close();
        cpOut(["success" => true, "message" => "Complaint logged", "ticket_id" => $tid, "code" => "TK-" . $tid]);
    }

    if ($action === 'update') {
        $tid = (int)($in['ticket_id'] ?? 0);
        if ($tid <= 0) cpOut(["success" => false, "message" => "ticket_id is required"], 400);
        $t = cpQ($conn, "SELECT * FROM TICKETS WHERE ticket_id = ? AND property_id = ? LIMIT 1", "ii", $tid, $property_id)[0] ?? null;
        if (!$t) cpOut(["success" => false, "message" => "Complaint not found in this property"], 404);

        $sets = []; $types = ''; $vals = []; $resolvedNow = false; $expenseId = null;
        if (isset($in['status']) && $in['status'] !== '') {
            $map = ['open' => 'Open', 'in_progress' => 'InProgress', 'inprogress' => 'InProgress', 'in progress' => 'InProgress',
                    'resolved' => 'Resolved', 'closed' => 'Closed'];
            $s = $map[strtolower(trim((string)$in['status']))] ?? null;
            if (!$s) cpOut(["success" => false, "message" => "status must be open, in_progress or resolved"], 400);
            $sets[] = "status = ?"; $types .= 's'; $vals[] = $s;
            if ($s === 'Resolved' || $s === 'Closed') {
                if (!in_array($t['status'], ['Resolved', 'Closed'], true)) { $sets[] = "resolved_at = NOW()"; $resolvedNow = $s === 'Resolved'; }
                if ($s === 'Closed') $sets[] = "closed_at = NOW()";
            } else {
                $sets[] = "resolved_at = NULL"; $sets[] = "closed_at = NULL";   // re-opened
            }
        }
        if (isset($in['priority']) && $in['priority'] !== '') { $sets[] = "priority = ?"; $types .= 's'; $vals[] = cpPriority($in['priority']); }
        if (array_key_exists('assigned_to', $in)) { $a = trim((string)$in['assigned_to']); $sets[] = "assigned_to_name = ?"; $types .= 's'; $vals[] = $a !== '' ? $a : null; }
        if (array_key_exists('note', $in)) { $sets[] = "note = ?"; $types .= 's'; $vals[] = trim((string)$in['note']); }
        if (isset($in['category']) && $in['category'] !== '') { $sets[] = "category = ?"; $types .= 's'; $vals[] = trim((string)$in['category']); }
        $cost = isset($in['repair_cost']) && $in['repair_cost'] !== '' ? (float)$in['repair_cost'] : null;
        if ($cost !== null) {
            if ($cost < 0) cpOut(["success" => false, "message" => "repair_cost cannot be negative"], 400);
            $sets[] = "repair_cost = ?"; $types .= 'd'; $vals[] = $cost;
        }
        if (!$sets) cpOut(["success" => false, "message" => "Nothing to update: send status, priority, assigned_to, note or repair_cost"], 400);
        $sets[] = "updated_at = NOW()";
        $types .= 'i'; $vals[] = $tid;
        $st = $conn->prepare("UPDATE TICKETS SET " . implode(', ', $sets) . " WHERE ticket_id = ?");
        $st->bind_param($types, ...$vals);
        if (!$st->execute()) cpOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
        $st->close();

        /* the repair cost also goes into Expenses (Maintenance), once per complaint */
        if ($cost !== null && $cost > 0 && (float)$t['repair_cost'] <= 0) {
            $pv = strtolower(trim((string)($in['paid_via'] ?? 'cash')));
            $pv = in_array($pv, ['upi', 'bank', 'upi/bank', 'online'], true) ? 'UPI/Bank' : 'Cash';
            $roomNo = $t['room_id'] ? (cpQ($conn, "SELECT room_number FROM ROOM WHERE room_id = ?", "i", (int)$t['room_id'])[0]['room_number'] ?? '') : '';
            $d = 'Repair: ' . $t['subject'] . ($roomNo !== '' ? ' - Room ' . $roomNo : '') . ' (TK-' . $tid . ')';
            $hasBy = ($r = $conn->query("SHOW COLUMNS FROM EXPENSES LIKE 'created_by'")) && $r->num_rows > 0;
            $today = date('Y-m-d'); $now = date('Y-m-d H:i:s'); $rid = $t['room_id'] ? (int)$t['room_id'] : null; $et = 'Maintenance'; $sub = ''; $rj = '[]';
            if ($hasBy) {
                $e = $conn->prepare("INSERT INTO EXPENSES (property_id, room_id, expense_type, sub_category, amount, paid_via, expense_date, description, receipt_image, created_at, updated_at, created_by)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $e->bind_param("iissdssssssi", $property_id, $rid, $et, $sub, $cost, $pv, $today, $d, $rj, $now, $now, $owner_id);
            } else {
                $e = $conn->prepare("INSERT INTO EXPENSES (property_id, room_id, expense_type, sub_category, amount, paid_via, expense_date, description, receipt_image, created_at, updated_at)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $e->bind_param("iissdssssss", $property_id, $rid, $et, $sub, $cost, $pv, $today, $d, $rj, $now, $now);
            }
            if ($e && $e->execute()) $expenseId = (int)$conn->insert_id;
            if ($e) $e->close();
        }

        /* resolved -> tell the tenant, the same notification the app sends (REQUEST_RESOLVED) */
        $notified = false;
        if ($resolvedNow && (int)$t['user_id'] > 0 && (int)$t['user_id'] !== (int)$owner_id
            && $mainRoot !== '' && is_file($mainRoot . '/notifications/save_notification.php')) {
            try {
                include_once $mainRoot . '/notifications/save_notification.php';
                if (function_exists('pushAndSaveNotification')) {
                    $nactions = [["id" => "ok", "label" => "Confirm fixed", "link" => "urnest://t/request/{$tid}/confirm"],
                                 ["id" => "reopen", "label" => "Not fixed", "link" => "urnest://t/request/{$tid}/reopen"]];
                    pushAndSaveNotification($conn, (int)$t['user_id'], 'Request', "Request resolved ✓",
                        "\"" . ($t['subject'] ?: 'Your request') . "\" is marked done. Tap to confirm it's fixed or re-open if not.",
                        ["type" => "REQUEST_RESOLVED", "link" => "urnest://t/request/{$tid}", "actions" => json_encode($nactions),
                         "channelId" => "urnest_requests", "collapse" => "req_{$tid}", "request_id" => (string)$tid]);
                    $notified = true;
                }
            } catch (\Throwable $e) { error_log('complaints resolve push: ' . $e->getMessage()); }
        }
        cpOut(["success" => true, "message" => "Complaint updated", "ticket_id" => $tid, "tenant_notified" => $notified, "expense_id" => $expenseId]);
    }

    cpOut(["success" => false, "message" => "action must be add or update"], 400);
}

/* ================= GET: the page ================= */
$tab    = strtolower(trim((string)($in['tab'] ?? 'open')));
$roomF  = (int)($in['room_id'] ?? 0);
$search = mb_strtolower(trim((string)($in['search'] ?? '')));
if (!in_array($tab, ['open', 'past_deadline', 'resolved', 'all'], true))
    cpOut(["success" => false, "message" => "tab must be one of: open, past_deadline, resolved, all"], 400);

$rows = cpQ($conn, "SELECT t.*, u.name AS raised_by_name, r.room_number, a.name AS assignee_name
                      FROM TICKETS t
                      LEFT JOIN USERS u ON u.user_id = t.user_id
                      LEFT JOIN ROOM r  ON r.room_id = t.room_id
                      LEFT JOIN USERS a ON a.user_id = t.assignee_id
                     WHERE t.property_id = ?
                     ORDER BY t.created_at DESC, t.ticket_id DESC", "i", $property_id);
$now = date('Y-m-d H:i:s');
$all = [];
foreach ($rows as $t) {
    $pri = cpPriority($t['priority']);
    $st  = cpStatus($t['status']);
    $deadline = date('Y-m-d H:i:s', strtotime($t['created_at']) + $HOURS[$pri] * 3600);
    $resolved = $st === 'Resolved';
    $photo = trim((string)($t['attachments'] ?: $t['image']));
    $all[] = [
        "ticket_id"     => (int)$t['ticket_id'],
        "code"          => "TK-" . $t['ticket_id'],
        "title"         => $t['subject'],
        "description"   => $t['description'],
        "category"      => $t['category'] ?: ($t['ticket_type'] ?: null),
        "room_id"       => (int)$t['room_id'] > 0 ? (int)$t['room_id'] : null,
        "room"          => (int)$t['room_id'] > 0 && $t['room_number'] !== null ? 'Room ' . $t['room_number'] : 'Common',
        "place"         => $t['place'],
        "raised_by"     => $t['raised_by_name'],
        "raised_by_id"  => $t['user_id'] !== null ? (int)$t['user_id'] : null,
        "priority"      => $pri,
        "age_label"     => cpAge($t['created_at'], $resolved && $t['resolved_at'] ? $t['resolved_at'] : $now),
        "past_deadline" => !$resolved && $now > $deadline,
        "deadline_at"   => $deadline,
        "assigned_to"   => $t['assigned_to_name'] ?: ($t['assignee_name'] ?: null),     // null = Unassigned
        "status"        => $st,
        "status_raw"    => $t['status'],
        "note"          => $t['note'] !== '' ? $t['note'] : null,
        "photo"         => $photo !== '' ? (preg_match('#^https?://#', $photo) ? $photo : $mainUrl . '/tickets/' . ltrim($photo, '/')) : null,
        "repair_cost"   => $t['repair_cost'] !== null ? (float)$t['repair_cost'] : null,
        "created_at"    => $t['created_at'],
        "resolved_at"   => $t['resolved_at'],
    ];
}

/* cards (always the whole PG) */
$open = array_filter($all, function ($c) { return $c['status'] !== 'Resolved'; });
$late = array_filter($open, function ($c) { return $c['past_deadline']; });
$fix = []; $spend = 0.0; $m0 = date('Y-m-01');
foreach ($all as $c) {
    if ($c['status'] !== 'Resolved' || !$c['resolved_at']) continue;
    if ($c['resolved_at'] >= date('Y-m-d H:i:s', strtotime('-30 days'))) $fix[] = (strtotime($c['resolved_at']) - strtotime($c['created_at'])) / 3600;
    if ($c['resolved_at'] >= $m0) $spend += (float)$c['repair_cost'];
}
$avg = $fix ? array_sum($fix) / count($fix) : null;
$avgLabel = $avg === null ? null : ($avg < 1 ? 'under 1 hr' : ($avg < 48 ? round($avg) . ' hrs' : round($avg / 24, 1) . ' days'));

/* alert: a room with 3+ complaints of the same kind in the last 60 days */
$alert = null; $groups = [];
$since = date('Y-m-d H:i:s', strtotime('-60 days'));
foreach ($all as $c) {
    if (!$c['room_id'] || $c['created_at'] < $since) continue;
    $k = $c['room_id'] . '|' . ($c['category'] ?? 'Other');
    $groups[$k][] = $c;
}
foreach ($groups as $k => $g) {
    if (count($g) < 3) continue;
    if ($alert && count($g) <= $alert['count']) continue;
    $alert = ["room_id" => $g[0]['room_id'], "room_number" => substr($g[0]['room'], 5), "category" => $g[0]['category'],
              "count" => count($g), "days" => 60, "repair_spend" => array_sum(array_map(function ($x) { return (float)$x['repair_cost']; }, $g))];
}

/* tabs + list */
$base = $all;
if ($roomF > 0) $base = array_values(array_filter($base, function ($c) use ($roomF) { return $c['room_id'] === $roomF; }));
if ($search !== '') $base = array_values(array_filter($base, function ($c) use ($search) {
    foreach (['title', 'description', 'room', 'raised_by', 'code', 'category', 'assigned_to'] as $f)
        if (mb_strpos(mb_strtolower((string)$c[$f]), $search) !== false) return true;
    return false;
}));
$tabLists = [
    "open"          => array_values(array_filter($base, function ($c) { return $c['status'] !== 'Resolved'; })),
    "past_deadline" => array_values(array_filter($base, function ($c) { return $c['past_deadline']; })),
    "resolved"      => array_values(array_filter($base, function ($c) { return $c['status'] === 'Resolved'; })),
    "all"           => $base,
];
$prioRank = ['High' => 0, 'Medium' => 1, 'Low' => 2];
foreach (['open', 'past_deadline'] as $k)   // most urgent first: past deadline, then priority, then oldest
    usort($tabLists[$k], function ($a, $b) use ($prioRank) {
        return ($b['past_deadline'] <=> $a['past_deadline']) ?: ($prioRank[$a['priority']] <=> $prioRank[$b['priority']]) ?: strcmp($a['created_at'], $b['created_at']);
    });

/* form options for "Log complaint" */
$roomsOut = [];
foreach (cpQ($conn, "SELECT r.room_id, r.room_number, b.user_id, u.name
                       FROM ROOM r
                       LEFT JOIN BOOKINGS b ON b.room_id = r.room_id AND b.property_id = r.property_id
                                           AND b.booking_status IN ('Approved','Active','Notice Given','Pending Clearance') AND b.user_id <> ?
                       LEFT JOIN USERS u ON u.user_id = b.user_id
                      WHERE r.property_id = ?
                      ORDER BY r.room_number + 0, r.room_number", "ii", $owner_id, $property_id) as $r) {
    $id = (int)$r['room_id'];
    if (!isset($roomsOut[$id])) $roomsOut[$id] = ["room_id" => $id, "room_number" => $r['room_number'], "tenants" => []];
    if ($r['user_id']) $roomsOut[$id]['tenants'][] = ["user_id" => (int)$r['user_id'], "name" => $r['name']];
}

cpOut([
    "success"     => true,
    "property_id" => $property_id,
    "tab"         => $tab,
    "room_id"     => $roomF ?: null,
    "cards" => [
        "open"             => ["count" => count($open), "high_priority" => count(array_filter($open, function ($c) { return $c['priority'] === 'High'; }))],
        "past_deadline"    => ["count" => count($late)],
        "average_fix_time" => ["hours" => $avg === null ? null : round($avg, 1), "label" => $avgLabel, "days" => 30],
        "repair_spend"     => ["amount" => round($spend, 2), "month_short" => date('M')],
    ],
    "alert" => $alert,
    "tabs" => [
        ["key" => "open",          "label" => "Open",          "count" => count($tabLists['open'])],
        ["key" => "past_deadline", "label" => "Past deadline", "count" => count($tabLists['past_deadline'])],
        ["key" => "resolved",      "label" => "Resolved",      "count" => count($tabLists['resolved'])],
        ["key" => "all",           "label" => "All",           "count" => count($tabLists['all'])],
    ],
    "complaints" => $tabLists[$tab],
    "form" => [
        "categories" => $CATEGORIES,
        "priorities" => ["High", "Medium", "Low"],
        "rooms"      => array_values($roomsOut),
    ],
]);

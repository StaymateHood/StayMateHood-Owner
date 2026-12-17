<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/staff/staff_tasks.php          Header: Authorization: Bearer <owner jwt>
 * ---------------------------------------------------------------------------------------------------
 * The daily checklist on each staff card: "TODAY · 0/4 DONE" + the tick boxes.
 * Tables (made automatically the first time): STAFF_TASKS (the list of each person), STAFF_TASK_DONE (ticked on a day).
 * A person's first look fills their list with the tasks of their role (the owner can add / edit / remove them after).
 * The staff themselves come from add_staff.php (STAFF table) - this file does not change them.
 *
 * GET ?property_id=256 [&date=2026-10-25] [&staff_id=2]
 *   date = the day of the ticks (default today)        staff_id = only that person
 *   staff[] { staff_id, name, role, date, done_count, total,
 *             tasks[] { task_id, title, done, done_at } }
 *
 * POST form-data (property_id + action):
 *   toggle   task_id, done (1 = tick, 0 = untick), date (default today)
 *   add      staff_id, title
 *   edit     task_id, title
 *   remove   task_id                              (hidden; old ticks are kept)
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function tkOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function tkQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function tkExec($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) tkOut(["success" => false, "message" => "Database error: " . $conn->error], 500);
    if ($types !== '') $st->bind_param($types, ...$args);
    if (!$st->execute()) tkOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
    $id = (int)$conn->insert_id; $st->close();
    return $id;
}

/* the starting list of each role (from the Staff page design) */
$DEFAULTS = [
    'Manager'      => ['Collect rent and cash', 'Show rooms to visitors', 'Check-ins and check-outs', 'Follow up complaints'],
    'Cook'         => ['Breakfast by 7:30 AM', 'Lunch boxes by 12:00', 'Dinner by 8:30 PM', 'Kitchen stock count on Sunday'],
    'Housekeeping' => ['Clean corridors and stairs', 'Bathrooms on each floor', 'Room cleaning (alternate days)', 'Change bedsheets on Saturday'],
    'Maintenance'  => ['Check water motor and tank', 'Fix reported issues', 'Check lights and fans', 'Check drinking water filter'],
    'Security'     => ['Visitor entry log at the gate', 'Night round of all floors', 'Lock main gate by 10:30 PM', 'Check CCTV is working'],
    'Helper'       => ['Help in the kitchen', 'Clean common areas', 'Take out the garbage', 'Fill water cans'],
];

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) tkOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) tkOut(["success" => false, "message" => "property_id is required"], 400);
$prop = tkQ($conn, "SELECT property_id, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) tkOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) tkOut(["success" => false, "message" => "This is not your property"], 403);

if (!(($r = $conn->query("SHOW TABLES LIKE 'STAFF'")) && $r->num_rows > 0))
    tkOut(["success" => true, "property_id" => $property_id, "staff" => [], "message" => "No staff yet - add staff first"]);
$conn->query("CREATE TABLE IF NOT EXISTS STAFF_TASKS (
    task_id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, property_id INT NOT NULL, title VARCHAR(150) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_task_staff (staff_id, is_active)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS STAFF_TASK_DONE (
    id INT AUTO_INCREMENT PRIMARY KEY, task_id INT NOT NULL, staff_id INT NOT NULL, property_id INT NOT NULL, done_date DATE NOT NULL,
    done_by INT DEFAULT NULL, done_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_task_day (task_id, done_date), KEY idx_done_property_date (property_id, done_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function tkDate($v) {
    $v = trim((string)$v);
    if ($v === '') return date('Y-m-d');
    $t = strtotime(str_replace('/', '-', $v));
    if ($t === false) tkOut(["success" => false, "message" => "date must be like 2026-10-25"], 400);
    $d = date('Y-m-d', $t);
    if ($d > date('Y-m-d')) tkOut(["success" => false, "message" => "date cannot be in the future"], 400);
    return $d;
}
function tkTask($conn, $property_id, $task_id) {
    return tkQ($conn, "SELECT t.*, s.is_active AS staff_active FROM STAFF_TASKS t JOIN STAFF s ON s.staff_id = t.staff_id
                        WHERE t.task_id = ? AND t.property_id = ? AND t.is_active = 1 LIMIT 1", "ii", $task_id, $property_id)[0] ?? null;
}
function tkTitle($in) {
    $t = trim(preg_replace('/\s+/', ' ', (string)($in['title'] ?? '')));
    if ($t === '') tkOut(["success" => false, "message" => "title is required"], 400);
    return mb_substr($t, 0, 150);
}

/* ================= POST ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = strtolower(trim((string)($in['action'] ?? '')));

    if ($action === 'toggle') {
        $t = tkTask($conn, $property_id, (int)($in['task_id'] ?? 0));
        if (!$t) tkOut(["success" => false, "message" => "Task not found in this property"], 404);
        $d = tkDate($in['date'] ?? '');
        $done = in_array(strtolower(trim((string)($in['done'] ?? '1'))), ['1', 'true', 'yes', 'on'], true);
        if ($done) tkExec($conn, "INSERT IGNORE INTO STAFF_TASK_DONE (task_id, staff_id, property_id, done_date, done_by) VALUES (?, ?, ?, ?, ?)",
                          "iiisi", $t['task_id'], $t['staff_id'], $property_id, $d, $owner_id);
        else tkExec($conn, "DELETE FROM STAFF_TASK_DONE WHERE task_id = ? AND done_date = ?", "is", $t['task_id'], $d);
        $c = tkQ($conn, "SELECT COUNT(*) AS total, SUM(dn.id IS NOT NULL) AS done FROM STAFF_TASKS x
                          LEFT JOIN STAFF_TASK_DONE dn ON dn.task_id = x.task_id AND dn.done_date = ?
                          WHERE x.staff_id = ? AND x.is_active = 1", "si", $d, $t['staff_id'])[0];
        tkOut(["success" => true, "message" => $done ? "Done" : "Not done", "task_id" => (int)$t['task_id'], "staff_id" => (int)$t['staff_id'],
               "date" => $d, "done" => $done, "done_count" => (int)$c['done'], "total" => (int)$c['total']]);
    }

    if ($action === 'add') {
        $sid = (int)($in['staff_id'] ?? 0);
        $s = tkQ($conn, "SELECT staff_id FROM STAFF WHERE staff_id = ? AND property_id = ? AND is_active = 1 LIMIT 1", "ii", $sid, $property_id)[0] ?? null;
        if (!$s) tkOut(["success" => false, "message" => "Staff not found in this property"], 404);
        $title = tkTitle($in);
        $next = (int)(tkQ($conn, "SELECT IFNULL(MAX(sort_order), 0) + 1 AS n FROM STAFF_TASKS WHERE staff_id = ?", "i", $sid)[0]['n'] ?? 1);
        $tid = tkExec($conn, "INSERT INTO STAFF_TASKS (staff_id, property_id, title, sort_order) VALUES (?, ?, ?, ?)", "iisi", $sid, $property_id, $title, $next);
        tkOut(["success" => true, "message" => "Task added", "task_id" => $tid, "staff_id" => $sid, "title" => $title]);
    }

    if ($action === 'edit' || $action === 'remove') {
        $t = tkTask($conn, $property_id, (int)($in['task_id'] ?? 0));
        if (!$t) tkOut(["success" => false, "message" => "Task not found in this property"], 404);
        if ($action === 'edit') {
            $title = tkTitle($in);
            tkExec($conn, "UPDATE STAFF_TASKS SET title = ? WHERE task_id = ?", "si", $title, $t['task_id']);
            tkOut(["success" => true, "message" => "Task updated", "task_id" => (int)$t['task_id'], "title" => $title]);
        }
        tkExec($conn, "UPDATE STAFF_TASKS SET is_active = 0 WHERE task_id = ?", "i", $t['task_id']);
        tkOut(["success" => true, "message" => "Task removed", "task_id" => (int)$t['task_id']]);
    }

    tkOut(["success" => false, "message" => "action must be toggle, add, edit or remove"], 400);
}

/* ================= GET ================= */
$date = tkDate($in['date'] ?? '');
$only = (int)($in['staff_id'] ?? 0);
$staff = tkQ($conn, "SELECT staff_id, name, role FROM STAFF WHERE property_id = ? AND is_active = 1" . ($only > 0 ? " AND staff_id = " . $only : "") . "
                      ORDER BY FIELD(role, 'Manager','Cook','Housekeeping','Maintenance','Security','Helper'), name", "i", $property_id);
if ($only > 0 && !$staff) tkOut(["success" => false, "message" => "Staff not found in this property"], 404);

$out = [];
foreach ($staff as $s) {
    $sid = (int)$s['staff_id'];
    /* first look: fill the list with the role's tasks (only when this person never had any task) */
    if ((int)(tkQ($conn, "SELECT COUNT(*) AS n FROM STAFF_TASKS WHERE staff_id = ?", "i", $sid)[0]['n'] ?? 0) === 0) {
        foreach (($DEFAULTS[$s['role']] ?? []) as $i => $title)
            tkExec($conn, "INSERT INTO STAFF_TASKS (staff_id, property_id, title, sort_order) VALUES (?, ?, ?, ?)", "iisi", $sid, $property_id, $title, $i + 1);
    }
    $tasks = []; $done = 0;
    foreach (tkQ($conn, "SELECT t.task_id, t.title, dn.done_at FROM STAFF_TASKS t
                          LEFT JOIN STAFF_TASK_DONE dn ON dn.task_id = t.task_id AND dn.done_date = ?
                          WHERE t.staff_id = ? AND t.is_active = 1 ORDER BY t.sort_order, t.task_id", "si", $date, $sid) as $t) {
        $isDone = $t['done_at'] !== null;
        if ($isDone) $done++;
        $tasks[] = ["task_id" => (int)$t['task_id'], "title" => $t['title'], "done" => $isDone, "done_at" => $t['done_at']];
    }
    $out[] = [
        "staff_id"   => $sid,
        "name"       => $s['name'],
        "role"       => $s['role'],
        "date"       => $date,
        "done_count" => $done,
        "total"      => count($tasks),
        "tasks"      => $tasks,
    ];
}
tkOut(["success" => true, "property_id" => $property_id, "date" => $date, "staff" => $out]);

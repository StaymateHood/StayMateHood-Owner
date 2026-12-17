<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/staff/attendance.php          Header: Authorization: Bearer <owner jwt>
 * --------------------------------------------------------------------------------------------------
 * "Today's attendance" box of the Staff page. No action needed.
 *
 * GET  ?property_id=242 [&date=2026-10-25]
 *      { date, is_today, total, marked, not_marked, present (half day = 0.5),
 *        rows[] { staff_id, name, role, status } }        status: present | half_day | leave | absent | null (not marked)
 *
 * POST form-data
 *      one person (Present / Half day / Leave / Absent):  property_id, staff_id, status, date (optional, default today)
 *                  status = clear removes the mark
 *      everyone  ("Mark everyone present"):               property_id, (no staff_id), status (optional, default present), date
 *                  only people not marked yet that day are marked
 * Same tables as add_staff.php / staff.php (STAFF, STAFF_ATTENDANCE).
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function atOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function atQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function atExec($conn, $sql, $types, ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) atOut(["success" => false, "message" => "Database error: " . $conn->error], 500);
    $st->bind_param($types, ...$args);
    if (!$st->execute()) atOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
    $st->close();
}

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) atOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) atOut(["success" => false, "message" => "property_id is required"], 400);
$prop = atQ($conn, "SELECT owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) atOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) atOut(["success" => false, "message" => "This is not your property"], 403);

$hasStaff = ($r = $conn->query("SHOW TABLES LIKE 'STAFF'")) && $r->num_rows > 0;
if (!$hasStaff) atOut(["success" => false, "message" => "No staff yet - add staff first"], 404);
$conn->query("CREATE TABLE IF NOT EXISTS STAFF_ATTENDANCE (
    attendance_id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, property_id INT NOT NULL, att_date DATE NOT NULL,
    status VARCHAR(10) NOT NULL, marked_by INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_staff_day (staff_id, att_date), KEY idx_att_property_date (property_id, att_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$today = date('Y-m-d');
$date = $today;
if (isset($in['date']) && trim((string)$in['date']) !== '') {
    $t = strtotime(str_replace('/', '-', trim((string)$in['date'])));
    if ($t === false) atOut(["success" => false, "message" => "date must be like 2026-10-25"], 400);
    $date = date('Y-m-d', $t);
}
$STATUSES = ['present', 'half_day', 'leave', 'absent'];

/* ================= POST: mark ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ($date > $today) atOut(["success" => false, "message" => "Attendance cannot be marked for a future date"], 400);
    $sid = (int)($in['staff_id'] ?? 0);
    $status = strtolower(trim((string)($in['status'] ?? '')));

    if ($sid > 0) {   // one person
        $s = atQ($conn, "SELECT staff_id FROM STAFF WHERE staff_id = ? AND property_id = ? AND is_active = 1 LIMIT 1", "ii", $sid, $property_id)[0] ?? null;
        if (!$s) atOut(["success" => false, "message" => "Staff not found in this property"], 404);
        if ($status === 'clear') {
            atExec($conn, "DELETE FROM STAFF_ATTENDANCE WHERE staff_id = ? AND att_date = ?", "is", $sid, $date);
            atOut(["success" => true, "message" => "Attendance cleared", "staff_id" => $sid, "date" => $date, "status" => null]);
        }
        if (!in_array($status, $STATUSES, true)) atOut(["success" => false, "message" => "status must be present, half_day, leave, absent or clear"], 400);
        atExec($conn, "INSERT INTO STAFF_ATTENDANCE (staff_id, property_id, att_date, status, marked_by) VALUES (?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by = VALUES(marked_by), updated_at = NOW()",
               "iissi", $sid, $property_id, $date, $status, $owner_id);
        atOut(["success" => true, "message" => "Attendance saved", "staff_id" => $sid, "date" => $date, "status" => $status]);
    }

    /* everyone not marked yet ("Mark everyone present") */
    if ($status === '') $status = 'present';
    if (!in_array($status, $STATUSES, true)) atOut(["success" => false, "message" => "status must be present, half_day, leave or absent"], 400);
    $n = 0;
    foreach (atQ($conn, "SELECT s.staff_id FROM STAFF s LEFT JOIN STAFF_ATTENDANCE a ON a.staff_id = s.staff_id AND a.att_date = ?
                          WHERE s.property_id = ? AND s.is_active = 1 AND a.attendance_id IS NULL
                            AND (s.joined_date IS NULL OR s.joined_date <= ?)", "sis", $date, $property_id, $date) as $r) {
        atExec($conn, "INSERT INTO STAFF_ATTENDANCE (staff_id, property_id, att_date, status, marked_by) VALUES (?, ?, ?, ?, ?)",
               "iissi", $r['staff_id'], $property_id, $date, $status, $owner_id);
        $n++;
    }
    atOut(["success" => true, "message" => "Attendance saved", "date" => $date, "status" => $status, "marked" => $n]);
}

/* ================= GET: the box ================= */
$rows = []; $marked = 0; $present = 0.0;
foreach (atQ($conn, "SELECT s.staff_id, s.name, s.role, a.status FROM STAFF s
                      LEFT JOIN STAFF_ATTENDANCE a ON a.staff_id = s.staff_id AND a.att_date = ?
                      WHERE s.property_id = ? AND s.is_active = 1
                      ORDER BY FIELD(s.role, 'Manager','Cook','Housekeeping','Maintenance','Security','Helper'), s.name", "si", $date, $property_id) as $r) {
    if ($r['status'] !== null) { $marked++; if ($r['status'] === 'present') $present += 1; if ($r['status'] === 'half_day') $present += 0.5; }
    $rows[] = ["staff_id" => (int)$r['staff_id'], "name" => $r['name'], "role" => $r['role'], "status" => $r['status']];
}
atOut([
    "success"    => true,
    "property_id"=> $property_id,
    "date"       => $date,
    "is_today"   => $date === $today,
    "total"      => count($rows),
    "marked"     => $marked,
    "not_marked" => count($rows) - $marked,
    "present"    => $present,
    "rows"       => $rows,
]);

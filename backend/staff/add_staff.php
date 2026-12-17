<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/staff/add_staff.php          Header: Authorization: Bearer <owner jwt>
 * ---------------------------------------------------------------------------------------------
 * The "Staff" page of the owner website - ONE file for everything: Add staff, the staff list, today's attendance,
 * salaries and advances. POST with no action = Add staff.
 * Tables (made automatically the first time): STAFF, STAFF_ATTENDANCE, STAFF_PAYMENTS.
 * Every salary or advance paid is ALSO saved in EXPENSES as "Salaries", so it shows in Expenses, Reports and profit.
 *
 * GET ?property_id=256 [&date=2026-10-25] [&month=2026-10]
 *   date  = the attendance day (default today)      month = the salary month of the cards (default this month)
 *   Data only (the frontend writes all text, labels and formats):
 *   header        { people, payroll, marked }
 *   cards         present_today { present, total, not_marked, date }, monthly_payroll { amount, tenants, per_tenant },
 *                 salaries_paid { paid, total, due_names[] }, advances_out { amount, names[] }
 *   attendance    { date, is_today, rows[] { staff_id, name, role, status } }
 *                 status: present | half_day | leave | absent | null (not marked)
 *   staff[]       { staff_id, name, phone, role, joined_date, salary, pay_day, month_days (present + half days / 2), absent, leave,
 *                   salary_paid, salary_due, salary_status (paid | partly_paid | due | not_started), advance_out, advance_date,
 *                   pay_amount (due - advance cut; null = nothing to pay), advance_to_cut, app_access (true / false),
 *                   open_leads (Manager only: open enquiries + visits from today) }
 *   role values   Manager | Cook | Housekeeping | Maintenance | Security | Helper
 *
 * GET ?property_id=256&staff_id=2 [&month=2026-10]   the "Details" button: one person
 *   staff { ..., app_access }, attendance { counts, month_days, days[] { date, day, weekday, status, future, before_joining } },
 *   salary { paid, due, status, pay_amount }, advance { out, given_on }, payments[] (salary / advance history, newest first)
 *
 * POST form-data (property_id + action):
 *   (no action) / add   name, phone (10 digits, optional), role, monthly_salary, pay_day (1-31), joined (YYYY-MM-DD or dd-mm-yyyy),
 *                       app_access (1 / 0, default 0)
 *   update       staff_id + any of the fields above
 *   remove       staff_id                       (hidden: attendance and payments are kept)
 *   attendance   staff_id, status (present | half_day | leave | absent | clear), date (default today)
 *   attendance_all  status (default present), date   ("Mark everyone present": only people not marked yet)
 *   pay_salary   staff_id, month (default this month), amount (default what is due), advance_recovered (default: the whole
 *                advance still out, up to what is due - "comes off the next salary"; send 0 to not cut),
 *                method (cash | upi | bank), paid_on (default today), note
 *   advance      staff_id, amount, method, paid_on, note
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function stOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function stQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function stExec($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) stOut(["success" => false, "message" => "Database error: " . $conn->error], 500);
    if ($types !== '') $st->bind_param($types, ...$args);
    if (!$st->execute()) stOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
    $id = (int)$conn->insert_id; $st->close();
    return $id;
}
function stInitials($n) { $w = preg_split('/\s+/', trim((string)$n), -1, PREG_SPLIT_NO_EMPTY); return $w ? mb_strtoupper(mb_substr($w[0], 0, 1) . (count($w) > 1 ? mb_substr($w[count($w) - 1], 0, 1) : '')) : '?'; }
function stRupee($n) { return '₹' . number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2); }
function stDate($v, $field) {
    $v = trim((string)$v);
    $t = strtotime(str_replace('/', '-', $v));
    if ($v === '' || $t === false) stOut(["success" => false, "message" => "$field must be a date like 2026-10-25"], 400);
    return date('Y-m-d', $t);
}
function stSetup($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS STAFF (
        staff_id INT AUTO_INCREMENT PRIMARY KEY, property_id INT NOT NULL, owner_id INT NOT NULL,
        name VARCHAR(150) NOT NULL, phone VARCHAR(15) DEFAULT NULL, role VARCHAR(30) NOT NULL,
        monthly_salary DECIMAL(10,2) NOT NULL DEFAULT 0, pay_day TINYINT NOT NULL DEFAULT 1, joined_date DATE DEFAULT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1, left_date DATE DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT NULL,
        KEY idx_staff_property (property_id, is_active)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS STAFF_ATTENDANCE (
        attendance_id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, property_id INT NOT NULL, att_date DATE NOT NULL,
        status VARCHAR(10) NOT NULL, marked_by INT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT NULL,
        UNIQUE KEY uq_staff_day (staff_id, att_date), KEY idx_att_property_date (property_id, att_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS STAFF_PAYMENTS (
        payment_id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, property_id INT NOT NULL, type VARCHAR(10) NOT NULL,
        for_month CHAR(7) DEFAULT NULL, amount DECIMAL(10,2) NOT NULL, advance_recovered DECIMAL(10,2) NOT NULL DEFAULT 0,
        method VARCHAR(10) DEFAULT 'cash', paid_on DATE NOT NULL, note VARCHAR(255) DEFAULT NULL, expense_id INT DEFAULT NULL,
        created_by INT DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pay_staff (staff_id, type, for_month), KEY idx_pay_property (property_id, paid_on)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

$ROLES = ['Manager', 'Cook', 'Housekeeping', 'Maintenance', 'Security', 'Helper'];
$STATUSES = ['present', 'half_day', 'leave', 'absent'];

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) stOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) stOut(["success" => false, "message" => "property_id is required"], 400);
$prop = stQ($conn, "SELECT property_id, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) stOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) stOut(["success" => false, "message" => "This is not your property"], 403);
stSetup($conn);
/* app access on/off per person ("Staff app: ..." / "No app access · works from WhatsApp") - added once */
if (($r = $conn->query("SHOW COLUMNS FROM STAFF LIKE 'app_access'")) && $r->num_rows === 0)
    @$conn->query("ALTER TABLE STAFF ADD COLUMN app_access TINYINT(1) NOT NULL DEFAULT 0");
/* the attendance cut saved with a salary payment (pay_salary.php) - added once */
if (($r = $conn->query("SHOW COLUMNS FROM STAFF_PAYMENTS LIKE 'deduction'")) && $r->num_rows === 0)
    @$conn->query("ALTER TABLE STAFF_PAYMENTS ADD COLUMN deduction DECIMAL(10,2) NOT NULL DEFAULT 0");

/* Attendance cut of a month - the SAME rule as pay_salary.php:
   2 absent days a month are free; every absent day beyond them cuts salary / days in the month.
   Half day = half an absent day. Leave is not cut. Returns the cut still to apply (minus what earlier payments already cut). */
const ST_FREE_ABSENT_DAYS = 2;
function stAttendanceCut($conn, $s, $month) {
    $from = $month . '-01'; $to = date('Y-m-t', strtotime($from));
    $a = stQ($conn, "SELECT IFNULL(SUM(status = 'absent'), 0) AS ab, IFNULL(SUM(status = 'half_day'), 0) AS hd FROM STAFF_ATTENDANCE
                      WHERE staff_id = ? AND att_date BETWEEN ? AND ?", "iss", (int)$s['staff_id'], $from, $to)[0] ?? ['ab' => 0, 'hd' => 0];
    $beyond = max(0, (float)$a['ab'] + 0.5 * (float)$a['hd'] - ST_FREE_ABSENT_DAYS);
    $cut = round((float)$s['monthly_salary'] / (int)date('t', strtotime($from)) * $beyond);
    $done = (float)(stQ($conn, "SELECT IFNULL(SUM(deduction), 0) AS d FROM STAFF_PAYMENTS WHERE staff_id = ? AND type = 'salary' AND for_month = ?",
                        "is", (int)$s['staff_id'], $month)[0]['d'] ?? 0);
    return max(0.0, $cut - $done);
}

/* the last advance still being recovered: amount out + the date it was given ("Advance on 10 Oct") */
function stAdvanceInfo($conn, $sid) {
    $out = stAdvanceOut($conn, $sid);
    if ($out <= 0) return [0.0, null];
    $d = stQ($conn, "SELECT MAX(paid_on) AS d FROM STAFF_PAYMENTS WHERE staff_id = ? AND type = 'advance'", "i", $sid)[0]['d'] ?? null;
    return [$out, $d];
}
/* open leads for the Manager card: open enquiries + visits booked from today */
function stOpenLeads($conn, $property_id) {
    $n = 0;
    if (($r = $conn->query("SHOW TABLES LIKE 'inquery_data'")) && $r->num_rows > 0)
        $n += (int)(stQ($conn, "SELECT COUNT(*) AS n FROM inquery_data WHERE property_id = ? AND IFNULL(status, '') <> 'closed'", "i", $property_id)[0]['n'] ?? 0);
    if (($r = $conn->query("SHOW TABLES LIKE 'PROPERTY_VISITS'")) && $r->num_rows > 0)
        $n += (int)(stQ($conn, "SELECT COUNT(*) AS n FROM PROPERTY_VISITS WHERE property_id = ? AND DATE(visited_at) >= CURDATE()
                                AND IFNULL(status, 'upcoming') NOT IN ('cancel', 'complete')", "i", $property_id)[0]['n'] ?? 0);
    return $n;
}

/* one person of this PG (active only unless $any) */
function stStaff($conn, $property_id, $sid, $any = false) {
    return stQ($conn, "SELECT * FROM STAFF WHERE staff_id = ? AND property_id = ?" . ($any ? "" : " AND is_active = 1") . " LIMIT 1", "ii", $sid, $property_id)[0] ?? null;
}
/* advance given - advance recovered from salaries */
function stAdvanceOut($conn, $sid) {
    $r = stQ($conn, "SELECT IFNULL(SUM(CASE WHEN type = 'advance' THEN amount ELSE 0 END), 0) - IFNULL(SUM(advance_recovered), 0) AS o
                       FROM STAFF_PAYMENTS WHERE staff_id = ?", "i", $sid)[0] ?? ['o' => 0];
    return round(max(0, (float)$r['o']), 2);
}
/* salary of a month: settled (money given + advance cut + attendance cut) and what is still due */
function stSalaryMonth($conn, $s, $month) {
    $p = stQ($conn, "SELECT IFNULL(SUM(amount + advance_recovered + deduction), 0) AS p FROM STAFF_PAYMENTS WHERE staff_id = ? AND type = 'salary' AND for_month = ?",
             "is", (int)$s['staff_id'], $month)[0]['p'] ?? 0;
    $sal = (float)$s['monthly_salary'];
    $started = empty($s['joined_date']) || substr($s['joined_date'], 0, 7) <= $month;
    $due = $started ? round(max(0, $sal - (float)$p), 2) : 0.0;
    $status = !$started ? 'not_started' : ($due <= 0 ? 'paid' : ((float)$p > 0 ? 'partly_paid' : 'due'));
    return [round((float)$p, 2), $due, $status];
}
/* the money that left the PG also goes into Expenses as "Salaries" */
function stExpense($conn, $property_id, $owner_id, $amount, $method, $date, $desc) {
    if ($amount <= 0) return null;
    $pv = $method === 'cash' ? 'Cash' : 'UPI/Bank';
    $hasBy = ($r = $conn->query("SHOW COLUMNS FROM EXPENSES LIKE 'created_by'")) && $r->num_rows > 0;
    $et = 'Salaries'; $sub = ''; $rj = '[]'; $now = date('Y-m-d H:i:s');
    if ($hasBy)
        return stExec($conn, "INSERT INTO EXPENSES (property_id, expense_type, sub_category, amount, paid_via, expense_date, description, receipt_image, created_at, updated_at, created_by)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", "issdssssssi", $property_id, $et, $sub, $amount, $pv, $date, $desc, $rj, $now, $now, $owner_id);
    return stExec($conn, "INSERT INTO EXPENSES (property_id, expense_type, sub_category, amount, paid_via, expense_date, description, receipt_image, created_at, updated_at)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", "issdssssss", $property_id, $et, $sub, $amount, $pv, $date, $desc, $rj, $now, $now);
}
function stMethod($in) {
    $m = strtolower(trim((string)($in['method'] ?? 'cash')));
    if (!in_array($m, ['cash', 'upi', 'bank'], true)) stOut(["success" => false, "message" => "method must be cash, upi or bank"], 400);
    return $m;
}

/* ================= POST: the buttons ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = strtolower(trim((string)($in['action'] ?? '')));
    if ($action === '' || $action === 'add_staff') $action = 'add';   // no action = Add staff
    $today = date('Y-m-d');

    if ($action === 'add' || $action === 'update') {
        $s = null;
        if ($action === 'update') {
            $s = stStaff($conn, $property_id, (int)($in['staff_id'] ?? 0));
            if (!$s) stOut(["success" => false, "message" => "Staff not found in this property"], 404);
        }
        $name = array_key_exists('name', $in) ? trim((string)$in['name']) : ($s['name'] ?? '');
        if ($name === '') stOut(["success" => false, "message" => "Name is required"], 400);
        $phone = array_key_exists('phone', $in) ? substr(preg_replace('/\D/', '', (string)$in['phone']), -10) : ($s['phone'] ?? '');
        if ($phone !== '' && $phone !== null && strlen($phone) !== 10) stOut(["success" => false, "message" => "Mobile must be 10 digits"], 400);
        $role = $s['role'] ?? '';
        if (array_key_exists('role', $in)) {
            $role = '';
            foreach ($ROLES as $r) if (strcasecmp($r, trim((string)$in['role'])) === 0) $role = $r;
        }
        if ($role === '') stOut(["success" => false, "message" => "role must be one of: " . implode(', ', $ROLES)], 400);
        $sal = array_key_exists('monthly_salary', $in) ? $in['monthly_salary'] : ($s['monthly_salary'] ?? null);
        if ($sal === null || $sal === '' || !is_numeric($sal) || (float)$sal < 0) stOut(["success" => false, "message" => "monthly_salary must be a number (0 or more)"], 400);
        $pd = array_key_exists('pay_day', $in) ? (int)$in['pay_day'] : (int)($s['pay_day'] ?? 1);
        if ($pd < 1 || $pd > 31) stOut(["success" => false, "message" => "pay_day must be 1 to 31"], 400);
        $joined = array_key_exists('joined', $in) && $in['joined'] !== '' ? stDate($in['joined'], 'joined') : ($s['joined_date'] ?? $today);
        $sal = round((float)$sal, 2); $phoneDb = $phone !== '' ? $phone : null;
        $app = array_key_exists('app_access', $in) ? (in_array(strtolower(trim((string)$in['app_access'])), ['1', 'true', 'yes', 'on'], true) ? 1 : 0)
                                                   : (int)($s['app_access'] ?? 0);
        if ($action === 'add') {
            $sid = stExec($conn, "INSERT INTO STAFF (property_id, owner_id, name, phone, role, monthly_salary, pay_day, joined_date, app_access, created_at)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())", "iisssdisi", $property_id, $owner_id, $name, $phoneDb, $role, $sal, $pd, $joined, $app);
            stOut(["success" => true, "message" => "Staff added", "staff_id" => $sid]);
        }
        stExec($conn, "UPDATE STAFF SET name = ?, phone = ?, role = ?, monthly_salary = ?, pay_day = ?, joined_date = ?, app_access = ?, updated_at = NOW() WHERE staff_id = ?",
               "sssdisii", $name, $phoneDb, $role, $sal, $pd, $joined, $app, $s['staff_id']);
        stOut(["success" => true, "message" => "Staff updated", "staff_id" => (int)$s['staff_id']]);
    }

    if ($action === 'remove') {
        $s = stStaff($conn, $property_id, (int)($in['staff_id'] ?? 0));
        if (!$s) stOut(["success" => false, "message" => "Staff not found in this property"], 404);
        stExec($conn, "UPDATE STAFF SET is_active = 0, left_date = ?, updated_at = NOW() WHERE staff_id = ?", "si", $today, $s['staff_id']);
        stOut(["success" => true, "message" => "Staff removed", "staff_id" => (int)$s['staff_id']]);
    }

    if ($action === 'attendance' || $action === 'attendance_all') {
        $d = isset($in['date']) && $in['date'] !== '' ? stDate($in['date'], 'date') : $today;
        if ($d > $today) stOut(["success" => false, "message" => "Attendance cannot be marked for a future date"], 400);
        $st = strtolower(trim((string)($in['status'] ?? ($action === 'attendance_all' ? 'present' : ''))));
        if ($action === 'attendance') {
            $s = stStaff($conn, $property_id, (int)($in['staff_id'] ?? 0));
            if (!$s) stOut(["success" => false, "message" => "Staff not found in this property"], 404);
            if ($st === 'clear') {
                stExec($conn, "DELETE FROM STAFF_ATTENDANCE WHERE staff_id = ? AND att_date = ?", "is", $s['staff_id'], $d);
                stOut(["success" => true, "message" => "Attendance cleared", "staff_id" => (int)$s['staff_id'], "date" => $d, "status" => null]);
            }
            if (!in_array($st, $STATUSES, true)) stOut(["success" => false, "message" => "status must be present, half_day, leave, absent or clear"], 400);
            stExec($conn, "INSERT INTO STAFF_ATTENDANCE (staff_id, property_id, att_date, status, marked_by) VALUES (?, ?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by = VALUES(marked_by), updated_at = NOW()",
                   "iissi", $s['staff_id'], $property_id, $d, $st, $owner_id);
            stOut(["success" => true, "message" => "Attendance saved", "staff_id" => (int)$s['staff_id'], "date" => $d, "status" => $st]);
        }
        if (!in_array($st, $STATUSES, true)) stOut(["success" => false, "message" => "status must be present, half_day, leave or absent"], 400);
        $n = 0;
        foreach (stQ($conn, "SELECT s.staff_id FROM STAFF s LEFT JOIN STAFF_ATTENDANCE a ON a.staff_id = s.staff_id AND a.att_date = ?
                              WHERE s.property_id = ? AND s.is_active = 1 AND a.attendance_id IS NULL
                                AND (s.joined_date IS NULL OR s.joined_date <= ?)", "sis", $d, $property_id, $d) as $r) {
            stExec($conn, "INSERT INTO STAFF_ATTENDANCE (staff_id, property_id, att_date, status, marked_by) VALUES (?, ?, ?, ?, ?)",
                   "iissi", $r['staff_id'], $property_id, $d, $st, $owner_id);
            $n++;
        }
        stOut(["success" => true, "message" => $n . " marked " . str_replace('_', ' ', $st), "marked" => $n, "date" => $d]);
    }

    if ($action === 'pay_salary' || $action === 'advance') {
        $s = stStaff($conn, $property_id, (int)($in['staff_id'] ?? 0), true);
        if (!$s) stOut(["success" => false, "message" => "Staff not found in this property"], 404);
        $method = stMethod($in);
        $paidOn = isset($in['paid_on']) && $in['paid_on'] !== '' ? stDate($in['paid_on'], 'paid_on') : $today;
        if ($paidOn > $today) stOut(["success" => false, "message" => "paid_on cannot be in the future"], 400);
        $note = trim((string)($in['note'] ?? ''));
        $noteDb = $note !== '' ? mb_substr($note, 0, 255) : null;

        if ($action === 'advance') {
            $amt = round((float)($in['amount'] ?? 0), 2);
            if ($amt <= 0) stOut(["success" => false, "message" => "amount must be more than 0"], 400);
            $eid = stExpense($conn, $property_id, $owner_id, $amt, $method, $paidOn, 'Salary advance - ' . $s['name'] . ' (' . $s['role'] . ')');
            $pid = stExec($conn, "INSERT INTO STAFF_PAYMENTS (staff_id, property_id, type, amount, method, paid_on, note, expense_id, created_by)
                                  VALUES (?, ?, 'advance', ?, ?, ?, ?, ?, ?)", "iidsssii", $s['staff_id'], $property_id, $amt, $method, $paidOn, $noteDb, $eid, $owner_id);
            stOut(["success" => true, "message" => "Advance saved", "payment_id" => $pid, "expense_id" => $eid, "advance_out" => stAdvanceOut($conn, (int)$s['staff_id'])]);
        }

        $month = trim((string)($in['month'] ?? date('Y-m')));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > date('Y-m')) stOut(["success" => false, "message" => "month must be like 2026-10, not in the future"], 400);
        [, $due, $status] = stSalaryMonth($conn, $s, $month);
        if ($status === 'not_started') stOut(["success" => false, "message" => $s['name'] . " joined after " . date('M Y', strtotime($month . '-01'))], 400);
        if ($due <= 0) stOut(["success" => false, "message" => date('M Y', strtotime($month . '-01')) . " salary is already paid"], 400);
        $advOut = stAdvanceOut($conn, (int)$s['staff_id']);
        /* the advance "comes off the next salary": not sent = cut all of it (up to what is due); send 0 to not cut */
        $rec = isset($in['advance_recovered']) && $in['advance_recovered'] !== '' ? round((float)$in['advance_recovered'], 2) : round(min($advOut, $due), 2);
        if ($rec < 0 || $rec > $advOut + 0.001) stOut(["success" => false, "message" => "advance_recovered can be 0 to " . stRupee($advOut) . " (advance not yet recovered)"], 400);
        $amt = isset($in['amount']) && $in['amount'] !== '' ? round((float)$in['amount'], 2) : round($due - $rec, 2);
        if ($amt < 0 || ($amt == 0 && $rec == 0)) stOut(["success" => false, "message" => "amount must be more than 0"], 400);
        if ($amt + $rec > $due + 0.001) stOut(["success" => false, "message" => "Only " . stRupee($due) . " is due for " . date('M Y', strtotime($month . '-01'))], 400);
        $eid = stExpense($conn, $property_id, $owner_id, $amt, $method, $paidOn, 'Salary - ' . $s['name'] . ' (' . $s['role'] . ', ' . date('M Y', strtotime($month . '-01')) . ')');
        $pid = stExec($conn, "INSERT INTO STAFF_PAYMENTS (staff_id, property_id, type, for_month, amount, advance_recovered, method, paid_on, note, expense_id, created_by)
                              VALUES (?, ?, 'salary', ?, ?, ?, ?, ?, ?, ?, ?)", "iisddsssii",
                          $s['staff_id'], $property_id, $month, $amt, $rec, $method, $paidOn, $noteDb, $eid, $owner_id);
        [$paid, $dueAfter, $statusAfter] = stSalaryMonth($conn, $s, $month);
        stOut(["success" => true, "message" => "Salary saved", "payment_id" => $pid, "expense_id" => $eid, "month" => $month,
               "salary_paid" => $paid, "salary_due" => $dueAfter, "salary_status" => $statusAfter, "advance_out" => stAdvanceOut($conn, (int)$s['staff_id'])]);
    }

    stOut(["success" => false, "message" => "action must be add, update, remove, attendance, attendance_all, pay_salary or advance"], 400);
}

/* ================= GET: the page ================= */
$date = isset($in['date']) && $in['date'] !== '' ? stDate($in['date'], 'date') : date('Y-m-d');
$month = trim((string)($in['month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) stOut(["success" => false, "message" => "month must be like 2026-10"], 400);
$mFrom = $month . '-01'; $mTo = date('Y-m-t', strtotime($mFrom));
$mShort = date('M', strtotime($mFrom));

$staff = stQ($conn, "SELECT * FROM STAFF WHERE property_id = ? AND is_active = 1 ORDER BY FIELD(role, 'Manager','Cook','Housekeeping','Maintenance','Security','Helper'), name", "i", $property_id);
$marks = [];
foreach (stQ($conn, "SELECT staff_id, status FROM STAFF_ATTENDANCE WHERE property_id = ? AND att_date = ?", "is", $property_id, $date) as $a) $marks[(int)$a['staff_id']] = $a['status'];
$monthAtt = [];
foreach (stQ($conn, "SELECT staff_id, status, COUNT(*) AS n FROM STAFF_ATTENDANCE WHERE property_id = ? AND att_date BETWEEN ? AND ? GROUP BY staff_id, status",
             "iss", $property_id, $mFrom, $mTo) as $a) $monthAtt[(int)$a['staff_id']][$a['status']] = (int)$a['n'];

$openLeads = stOpenLeads($conn, $property_id);

/* ---- Details: one person (staff_id given) - the month's attendance day by day + payment history ---- */
$detailId = (int)($in['staff_id'] ?? 0);
if ($detailId > 0) {
    $s = stStaff($conn, $property_id, $detailId, true);
    if (!$s) stOut(["success" => false, "message" => "Staff not found in this property"], 404);
    $byDay = [];
    foreach (stQ($conn, "SELECT att_date, status FROM STAFF_ATTENDANCE WHERE staff_id = ? AND att_date BETWEEN ? AND ?", "iss", $detailId, $mFrom, $mTo) as $a)
        $byDay[$a['att_date']] = $a['status'];
    $days = []; $cnt = ['present' => 0, 'half_day' => 0, 'leave' => 0, 'absent' => 0, 'not_marked' => 0];
    $lastDay = $month === date('Y-m') ? date('Y-m-d') : $mTo;
    for ($d = $mFrom; $d <= $mTo; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $st = $byDay[$d] ?? null;
        $future = $d > $lastDay; $before = !empty($s['joined_date']) && $d < $s['joined_date'];
        if ($st) $cnt[$st]++; elseif (!$future && !$before) $cnt['not_marked']++;
        $days[] = ["date" => $d, "day" => (int)date('j', strtotime($d)), "weekday" => date('D', strtotime($d)), "status" => $st,
                   "future" => $future, "before_joining" => $before];
    }
    $pays = [];
    foreach (stQ($conn, "SELECT payment_id, type, for_month, amount, advance_recovered, method, paid_on, note FROM STAFF_PAYMENTS
                          WHERE staff_id = ? ORDER BY paid_on DESC, payment_id DESC", "i", $detailId) as $p)
        $pays[] = ["payment_id" => (int)$p['payment_id'], "type" => $p['type'], "for_month" => $p['for_month'],
                   "amount" => round((float)$p['amount'], 2), "advance_recovered" => round((float)$p['advance_recovered'], 2),
                   "method" => $p['method'], "paid_on" => $p['paid_on'], "note" => $p['note']];
    [$paid, $due, $sStatus] = stSalaryMonth($conn, $s, $month);
    [$adv, $advDate] = stAdvanceInfo($conn, $detailId);
    stOut([
        "success" => true, "property_id" => $property_id, "month" => $month,
        "staff" => ["staff_id" => $detailId, "name" => $s['name'], "phone" => $s['phone'], "role" => $s['role'],
                    "salary" => round((float)$s['monthly_salary'], 2), "pay_day" => (int)$s['pay_day'], "joined_date" => $s['joined_date'],
                    "app_access" => (int)($s['app_access'] ?? 0) === 1, "is_active" => (int)$s['is_active'] === 1, "left_date" => $s['left_date']],
        "attendance" => ["counts" => $cnt, "month_days" => $cnt['present'] + 0.5 * $cnt['half_day'], "days" => $days],
        "salary" => ["paid" => $paid, "due" => $due, "status" => $sStatus,
                     "attendance_cut" => $due > 0 ? round(min(stAttendanceCut($conn, $s, $month), $due), 2) : 0,
                     "pay_amount" => $due > 0 ? round(max(0, $due - min(stAttendanceCut($conn, $s, $month), $due) - min($adv, $due - min(stAttendanceCut($conn, $s, $month), $due))), 2) : null],
        "advance" => ["out" => $adv, "given_on" => $advDate],
        "payments" => $pays,
    ]);
}

$rows = []; $cards = []; $payroll = 0.0; $present = 0.0; $marked = 0; $paidCount = 0; $payable = 0; $dueNames = []; $advTotal = 0.0; $advNames = [];
foreach ($staff as $s) {
    $sid = (int)$s['staff_id'];
    $payroll += (float)$s['monthly_salary'];
    $st = $marks[$sid] ?? null;
    if ($st !== null) { $marked++; if ($st === 'present') $present += 1; if ($st === 'half_day') $present += 0.5; }
    $att = $monthAtt[$sid] ?? [];
    [$paid, $due, $sStatus] = stSalaryMonth($conn, $s, $month);
    if ($sStatus !== 'not_started') { $payable++; if ($sStatus === 'paid') $paidCount++; else $dueNames[] = $s['name']; }
    [$adv, $advDate] = stAdvanceInfo($conn, $sid);
    if ($adv > 0) { $advTotal += $adv; $advNames[] = $s['name']; }
    $cutNow = $due > 0 ? round(min(stAttendanceCut($conn, $s, $month), $due), 2) : 0.0;
    $advCut = $due > 0 ? round(min($adv, $due - $cutNow), 2) : 0.0;
    $rows[] = ["staff_id" => $sid, "name" => $s['name'], "role" => $s['role'], "status" => $st];
    $cards[] = [
        "staff_id"      => $sid,
        "name"          => $s['name'],
        "phone"         => $s['phone'],
        "role"          => $s['role'],
        "joined_date"   => $s['joined_date'],
        "salary"        => round((float)$s['monthly_salary'], 2),
        "pay_day"       => (int)$s['pay_day'],
        "month_days"    => ($att['present'] ?? 0) + 0.5 * ($att['half_day'] ?? 0),   // present + half days / 2
        "absent"        => $att['absent'] ?? 0,
        "leave"         => $att['leave'] ?? 0,
        "salary_paid"   => $paid,
        "salary_due"    => $due,
        "salary_status" => $sStatus,                                             // paid | partly_paid | due | not_started
        "advance_out"   => $adv,
        "advance_date"  => $advDate,                                             // latest advance (YYYY-MM-DD) or null
        "attendance_cut"=> $cutNow,                                              // absent beyond 2 days (pay_salary.php rule)
        "pay_amount"    => ($due > 0) ? round(max(0, $due - $cutNow - $advCut), 2) : null,   // due - attendance cut - advance cut; null = nothing to pay
        "advance_to_cut"=> $advCut,
        "app_access"    => (int)($s['app_access'] ?? 0) === 1,
        "open_leads"    => $s['role'] === 'Manager' ? $openLeads : null,          // Manager only: open enquiries + visits from today
    ];
}
$total = count($staff);
$tenants = (int)(stQ($conn, "SELECT COUNT(*) AS n FROM BOOKINGS WHERE property_id = ? AND IFNULL(booking_type, 'month') <> 'day'
                              AND booking_status IN ('Approved','Active','Notice Given','Pending Clearance')", "i", $property_id)[0]['n'] ?? 0);
$isToday = $date === date('Y-m-d');

stOut([
    "success"     => true,
    "property_id" => $property_id,
    "month"       => $month,
    "header"      => ["people" => $total, "payroll" => round($payroll, 2), "marked" => $marked],
    "cards" => [
        "present_today"   => ["present" => $present, "total" => $total, "not_marked" => $total - $marked, "date" => $date],
        "monthly_payroll" => ["amount" => round($payroll, 2), "tenants" => $tenants, "per_tenant" => $tenants > 0 ? (int)round($payroll / $tenants) : null],
        "salaries_paid"   => ["paid" => $paidCount, "total" => $payable, "due_names" => $dueNames],
        "advances_out"    => ["amount" => round($advTotal, 2), "names" => $advNames],
    ],
    "attendance" => ["date" => $date, "is_today" => $isToday, "rows" => $rows],
    "staff"      => $cards,
]);

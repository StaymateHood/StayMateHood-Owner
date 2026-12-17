<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/staff/pay_salary.php          Header: Authorization: Bearer <owner jwt>
 * --------------------------------------------------------------------------------------------------
 * The "Pay <name>" pop-up (the card's Pay button). No action needed. Data only - the frontend writes the text.
 *
 * Rule (the same in add_staff.php / staff.php): 2 absent days a month are free; every absent day beyond them cuts
 * salary / days in the month. Half day = half an absent day. Leave is not cut. An advance still owed comes off the salary.
 *
 * GET  ?property_id=242&staff_id=1 [&month=2026-10]      the pop-up
 *      staff_id, name, role, month, salary, already_settled, absent_days, half_days, leave_days, free_absent_days,
 *      absent_beyond, days_in_month, per_day, attendance_cut, advance_out, advance_date, advance_cut,
 *      suggested_pay (the "Pay now" box), salary_status (paid | partly_paid | due | not_started)
 *
 * POST form-data  "Record payment"
 *      property_id, staff_id, amount (the "Pay now" box; default suggested_pay), method (upi | cash | bank),
 *      month (default this month), paid_on (default today), note
 *      advance_recovered (optional: how much of the advance to cut; default = what the money leaves, up to the advance)
 *      The attendance cut and the advance cut are saved with it; the money paid goes into Expenses as "Salaries".
 *      Paying more than suggested (the owner agreed something else): the advance is cut less first (it stays owed),
 *      then the attendance cut. Paying less than suggested leaves the rest of the salary due.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

const PS_FREE_ABSENT_DAYS = 2;

function psOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function psQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function psExec($conn, $sql, $types, ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) psOut(["success" => false, "message" => "Database error: " . $conn->error], 500);
    $st->bind_param($types, ...$args);
    if (!$st->execute()) psOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
    $id = (int)$conn->insert_id; $st->close();
    return $id;
}
function psRupee($n) { return '₹' . number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2); }

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) psOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) psOut(["success" => false, "message" => "property_id is required"], 400);
$prop = psQ($conn, "SELECT owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) psOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) psOut(["success" => false, "message" => "This is not your property"], 403);
if (!(($r = $conn->query("SHOW TABLES LIKE 'STAFF'")) && $r->num_rows > 0)) psOut(["success" => false, "message" => "No staff yet - add staff first"], 404);
$conn->query("CREATE TABLE IF NOT EXISTS STAFF_PAYMENTS (
    payment_id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL, property_id INT NOT NULL, type VARCHAR(10) NOT NULL,
    for_month CHAR(7) DEFAULT NULL, amount DECIMAL(10,2) NOT NULL, advance_recovered DECIMAL(10,2) NOT NULL DEFAULT 0,
    method VARCHAR(10) DEFAULT 'cash', paid_on DATE NOT NULL, note VARCHAR(255) DEFAULT NULL, expense_id INT DEFAULT NULL,
    created_by INT DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pay_staff (staff_id, type, for_month), KEY idx_pay_property (property_id, paid_on)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if (($r = $conn->query("SHOW COLUMNS FROM STAFF_PAYMENTS LIKE 'deduction'")) && $r->num_rows === 0)
    @$conn->query("ALTER TABLE STAFF_PAYMENTS ADD COLUMN deduction DECIMAL(10,2) NOT NULL DEFAULT 0");
$hasAtt = ($r = $conn->query("SHOW TABLES LIKE 'STAFF_ATTENDANCE'")) && $r->num_rows > 0;

$sid = (int)($in['staff_id'] ?? 0);
if ($sid <= 0) psOut(["success" => false, "message" => "staff_id is required"], 400);
$s = psQ($conn, "SELECT * FROM STAFF WHERE staff_id = ? AND property_id = ? LIMIT 1", "ii", $sid, $property_id)[0] ?? null;
if (!$s) psOut(["success" => false, "message" => "Staff not found in this property"], 404);
$month = trim((string)($in['month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > date('Y-m')) psOut(["success" => false, "message" => "month must be like 2026-10, not in the future"], 400);

/* ---- the numbers of the pop-up ---- */
$salary = round((float)$s['monthly_salary'], 2);
$from = $month . '-01'; $to = date('Y-m-t', strtotime($from)); $dim = (int)date('t', strtotime($from));
$att = ['ab' => 0, 'hd' => 0, 'lv' => 0];
if ($hasAtt) $att = psQ($conn, "SELECT IFNULL(SUM(status = 'absent'), 0) AS ab, IFNULL(SUM(status = 'half_day'), 0) AS hd, IFNULL(SUM(status = 'leave'), 0) AS lv
                                 FROM STAFF_ATTENDANCE WHERE staff_id = ? AND att_date BETWEEN ? AND ?", "iss", $sid, $from, $to)[0] ?? $att;
$beyond = max(0, (float)$att['ab'] + 0.5 * (float)$att['hd'] - PS_FREE_ABSENT_DAYS);
$perDay = round($salary / $dim, 2);
$cutFull = round($salary / $dim * $beyond);
$prev = psQ($conn, "SELECT IFNULL(SUM(amount + advance_recovered + deduction), 0) AS settled, IFNULL(SUM(deduction), 0) AS ded
                     FROM STAFF_PAYMENTS WHERE staff_id = ? AND type = 'salary' AND for_month = ?", "is", $sid, $month)[0];
$settled = round((float)$prev['settled'], 2);
$started = empty($s['joined_date']) || substr($s['joined_date'], 0, 7) <= $month;
$remaining = $started ? round(max(0, $salary - $settled), 2) : 0.0;
$cutLeft = round(min(max(0, $cutFull - (float)$prev['ded']), $remaining), 2);
$adv = psQ($conn, "SELECT IFNULL(SUM(CASE WHEN type = 'advance' THEN amount ELSE 0 END), 0) - IFNULL(SUM(advance_recovered), 0) AS o,
                          MAX(CASE WHEN type = 'advance' THEN paid_on END) AS d FROM STAFF_PAYMENTS WHERE staff_id = ?", "i", $sid)[0];
$advOut = round(max(0, (float)$adv['o']), 2);
$advCut = round(min($advOut, max(0, $remaining - $cutLeft)), 2);
$suggested = round(max(0, $remaining - $cutLeft - $advCut), 2);
$status = !$started ? 'not_started' : ($remaining <= 0 ? 'paid' : ($settled > 0 ? 'partly_paid' : 'due'));

/* ================= POST: Record payment ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ((int)$s['is_active'] !== 1) psOut(["success" => false, "message" => "This staff member was removed"], 400);
    if ($status === 'not_started') psOut(["success" => false, "message" => $s['name'] . " joined after " . date('M Y', strtotime($from))], 400);
    if ($status === 'paid') psOut(["success" => false, "message" => date('M Y', strtotime($from)) . " salary is already paid"], 400);
    $amt = isset($in['amount']) && $in['amount'] !== '' ? round((float)$in['amount'], 2) : $suggested;
    if ($amt < 0) psOut(["success" => false, "message" => "amount cannot be negative"], 400);
    if ($amt > $remaining + 0.001)
        psOut(["success" => false, "message" => "Only " . psRupee($remaining) . " of the " . date('M Y', strtotime($from)) . " salary is left", "max_amount" => $remaining], 400);
    /* what the money does not cover: first the attendance cut, then the advance (paying more than suggested = the owner
       agreed something else: the advance is cut less first - it stays owed for a later salary - then the attendance cut) */
    $rest = round(max(0, $remaining - $amt), 2);
    if (isset($in['advance_recovered']) && $in['advance_recovered'] !== '') {
        $advCut = round((float)$in['advance_recovered'], 2);
        if ($advCut < 0 || $advCut > $advOut + 0.001 || $advCut > $rest + 0.001)
            psOut(["success" => false, "message" => "advance_recovered can be 0 to " . psRupee(min($advOut, $rest))], 400);
    }
    $ded = round(min($cutLeft, max(0, $rest - (isset($in['advance_recovered']) && $in['advance_recovered'] !== '' ? $advCut : 0))), 2);
    if (!(isset($in['advance_recovered']) && $in['advance_recovered'] !== '')) $advCut = round(min($advCut, max(0, $rest - $ded)), 2);
    if ($amt == 0 && $advCut == 0 && $ded == 0) psOut(["success" => false, "message" => "amount must be more than 0"], 400);
    $method = strtolower(trim((string)($in['method'] ?? 'cash')));
    if (!in_array($method, ['upi', 'cash', 'bank'], true)) psOut(["success" => false, "message" => "method must be upi, cash or bank"], 400);
    $paidOn = date('Y-m-d');
    if (isset($in['paid_on']) && trim((string)$in['paid_on']) !== '') {
        $t = strtotime(str_replace('/', '-', trim((string)$in['paid_on'])));
        if ($t === false) psOut(["success" => false, "message" => "paid_on must be like 2026-10-31"], 400);
        $paidOn = date('Y-m-d', $t);
        if ($paidOn > date('Y-m-d')) psOut(["success" => false, "message" => "paid_on cannot be in the future"], 400);
    }
    $note = trim((string)($in['note'] ?? ''));
    $noteDb = $note !== '' ? mb_substr($note, 0, 255) : null;

    /* the money paid -> Expenses (Salaries) */
    $eid = null;
    if ($amt > 0) {
        $pv = $method === 'cash' ? 'Cash' : 'UPI/Bank';
        $desc = 'Salary - ' . $s['name'] . ' (' . $s['role'] . ', ' . date('M Y', strtotime($from)) . ')';
        $hasBy = ($r = $conn->query("SHOW COLUMNS FROM EXPENSES LIKE 'created_by'")) && $r->num_rows > 0;
        $et = 'Salaries'; $sub = ''; $rj = '[]'; $now = date('Y-m-d H:i:s');
        $eid = $hasBy
            ? psExec($conn, "INSERT INTO EXPENSES (property_id, expense_type, sub_category, amount, paid_via, expense_date, description, receipt_image, created_at, updated_at, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", "issdssssssi", $property_id, $et, $sub, $amt, $pv, $paidOn, $desc, $rj, $now, $now, $owner_id)
            : psExec($conn, "INSERT INTO EXPENSES (property_id, expense_type, sub_category, amount, paid_via, expense_date, description, receipt_image, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", "issdssssss", $property_id, $et, $sub, $amt, $pv, $paidOn, $desc, $rj, $now, $now);
    }
    $pid = psExec($conn, "INSERT INTO STAFF_PAYMENTS (staff_id, property_id, type, for_month, amount, advance_recovered, deduction, method, paid_on, note, expense_id, created_by)
                          VALUES (?, ?, 'salary', ?, ?, ?, ?, ?, ?, ?, ?, ?)", "iisdddsssii",
                      $sid, $property_id, $month, $amt, $advCut, $ded, $method, $paidOn, $noteDb, $eid, $owner_id);
    $left = round(max(0, $remaining - $amt - $advCut - $ded), 2);
    psOut(["success" => true, "message" => "Payment recorded", "payment_id" => $pid, "expense_id" => $eid, "staff_id" => $sid, "month" => $month,
           "amount" => $amt, "advance_recovered" => $advCut, "attendance_cut" => $ded, "salary_due" => $left,
           "salary_status" => $left <= 0 ? 'paid' : 'partly_paid', "advance_out" => round($advOut - $advCut, 2)]);
}

/* ================= GET: the pop-up ================= */
psOut([
    "success"          => true,
    "staff_id"         => $sid,
    "name"             => $s['name'],
    "role"             => $s['role'],
    "month"            => $month,
    "salary"           => $salary,
    "already_settled"  => $settled,
    "absent_days"      => (int)$att['ab'],
    "half_days"        => (int)$att['hd'],
    "leave_days"       => (int)$att['lv'],
    "free_absent_days" => PS_FREE_ABSENT_DAYS,
    "absent_beyond"    => $beyond,               // 0 = "none"
    "days_in_month"    => $dim,
    "per_day"          => $perDay,
    "attendance_cut"   => $cutLeft,
    "advance_out"      => $advOut,               // 0 = "none"
    "advance_date"     => $adv['d'],
    "advance_cut"      => $advCut,
    "suggested_pay"    => $suggested,            // the "Pay now" box
    "salary_status"    => $status,
]);

<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/cashbook/cashbook.php          Header: Authorization: Bearer <owner jwt>
 * ---------------------------------------------------------------------------------------------------
 * The "Cash book" page of the owner website: the PG's cash box, held by the manager. Data only - the frontend writes
 * the text ("Should be with Ramesh right now", "9 days ago", ...).
 *
 *   cash IN   = PAYMENTS of this PG, Completed, payment_method "cash" (any letter case). "Cash (Owner)" is NOT counted:
 *               that is cash the owner took himself (Add tenant's default), it never was in the box.
 *   cash OUT  = EXPENSES of this PG paid_via "Cash" (spent by the manager)  - unless the expense is marked as paid by the
 *               owner (EXPENSES.cash_paid_by = 'owner', see action=expense_paid_by) -> card "Paid in cash by you"
 *             + handovers (CASH_HANDOVERS: to the owner, or deposited in the bank)
 *   COUNT     = the owner counts the cash (CASH_COUNTS): from then on the box starts from the COUNTED amount.
 *   Balance   = last count before that moment (or 0) + cash in - cash out after it.
 *
 * GET ?property_id=242 [&month=2026-10]          (default this month)
 *   manager             { staff_id, name } | null      (active STAFF of this PG with role Manager)
 *   cash_with_manager   the balance now (this month) / at the end of the month (a past month)
 *   opening_balance     the balance when the month started ("₹18,000 from September")
 *   cards               collected, collected_count, spent, spent_count, spent_categories[], handed_over, handover_count,
 *                       to_owner, to_bank, paid_by_owner, paid_by_owner_count
 *   last_count          { count_id, counted_at, expected, counted, difference, note } | null   (difference 0 = matched)
 *   days[]              newest first: { date, balance_after, entries[] } - entry: { type: payment | expense | handover | count,
 *                       id, at, amount, direction: in | out | none, + payment: booking_id, tenant_name, room_number, payment_type
 *                       / expense: expense_type, description / handover: given_to (owner | bank), note
 *                       / count: expected, counted, difference, note }
 *
 * POST action=handover   property_id, amount, given_to (me | owner | bank | bank_deposit), date (YYYY-MM-DD or DD-MM-YYYY,
 *                        default today), note (optional)                      -> "Record handover", answers with the page
 * POST action=count      property_id, counted, note (optional)               -> "Count cash now", answers with the page
 * POST action=expense_paid_by  property_id, expense_id, paid_by (owner | manager)   a cash expense the owner paid himself
 *
 * Tables / column (created automatically): CASH_HANDOVERS, CASH_COUNTS, EXPENSES.cash_paid_by.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()
date_default_timezone_set('Asia/Kolkata');

function cbOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function cbQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) throw new Exception($conn->error);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function cbExec($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) throw new Exception($conn->error);
    if ($types !== '') $st->bind_param($types, ...$args);
    if (!$st->execute()) throw new Exception($st->error);
    $id = $st->insert_id;
    $st->close();
    return $id;
}
function cbNum($v) { $f = round((float)$v, 2); return $f == floor($f) ? (int)$f : $f; }

/* the PG's manager (active STAFF, role Manager). Works whether or not STAFF / STAFF.app_access exist yet. */
function cbManager($conn, $pid) {
    try {
        $t = $conn->query("SHOW TABLES LIKE 'STAFF'");
        if (!$t || $t->num_rows === 0) return null;
        $c = $conn->query("SHOW COLUMNS FROM STAFF LIKE 'app_access'");
        $order = ($c && $c->num_rows > 0) ? "app_access DESC, staff_id DESC" : "staff_id DESC";
        $m = cbQ($conn, "SELECT staff_id, name FROM STAFF WHERE property_id = ? AND is_active = 1 AND LOWER(role) = 'manager'
                         ORDER BY $order LIMIT 1", "i", $pid);
        return $m ? ["staff_id" => (int)$m[0]['staff_id'], "name" => $m[0]['name']] : null;
    } catch (\Throwable $e) { return null; }
}

function cbEnsure($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS CASH_HANDOVERS (
        handover_id   INT AUTO_INCREMENT PRIMARY KEY,
        property_id   INT NOT NULL,
        amount        DECIMAL(10,2) NOT NULL,
        given_to      VARCHAR(10) NOT NULL DEFAULT 'owner',
        handover_date DATE NOT NULL,
        note          VARCHAR(255) DEFAULT NULL,
        created_by    INT DEFAULT NULL,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_property_date (property_id, handover_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS CASH_COUNTS (
        count_id    INT AUTO_INCREMENT PRIMARY KEY,
        property_id INT NOT NULL,
        counted_at  DATETIME NOT NULL,
        expected    DECIMAL(10,2) NOT NULL DEFAULT 0,
        counted     DECIMAL(10,2) NOT NULL,
        difference  DECIMAL(10,2) NOT NULL DEFAULT 0,
        note        VARCHAR(255) DEFAULT NULL,
        created_by  INT DEFAULT NULL,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_property_at (property_id, counted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $r = $conn->query("SHOW COLUMNS FROM EXPENSES LIKE 'cash_paid_by'");
    if ($r && $r->num_rows === 0) $conn->query("ALTER TABLE EXPENSES ADD COLUMN cash_paid_by VARCHAR(10) NULL DEFAULT NULL");
}

/* every cash movement of the PG between two moments (from exclusive, to inclusive), oldest first */
function cbEvents($conn, $pid, $from, $to) {
    $from = $from ?: '1970-01-01 00:00:00';
    $ev = [];
    foreach (cbQ($conn, "SELECT p.payment_id, p.amount, p.payment_date, p.payment_type, p.booking_id, u.name AS tenant_name, r.room_number
                         FROM PAYMENTS p
                         JOIN BOOKINGS b ON b.booking_id = p.booking_id
                         LEFT JOIN USERS u ON u.user_id = b.user_id
                         LEFT JOIN ROOM r ON r.room_id = b.room_id
                         WHERE b.property_id = ? AND p.payment_status = 'Completed' AND LOWER(TRIM(p.payment_method)) = 'cash'
                           AND p.payment_date > ? AND p.payment_date <= ?", "iss", $pid, $from, $to) as $p)
        $ev[] = ["type" => "payment", "id" => (int)$p['payment_id'], "at" => $p['payment_date'], "amount" => (float)$p['amount'],
                 "direction" => "in", "booking_id" => (int)$p['booking_id'], "tenant_name" => $p['tenant_name'],
                 "room_number" => $p['room_number'], "payment_type" => $p['payment_type']];
    /* an expense has only a date: it is placed at the time it was entered when entered that day, else at noon */
    foreach (cbQ($conn, "SELECT expense_id, amount, expense_type, description, cash_paid_by,
                                IF(DATE(created_at) = expense_date, created_at, CONCAT(expense_date, ' 12:00:00')) AS at
                         FROM EXPENSES WHERE property_id = ? AND paid_via = 'Cash'
                         HAVING at > ? AND at <= ?", "iss", $pid, $from, $to) as $e)
        $ev[] = ["type" => "expense", "id" => (int)$e['expense_id'], "at" => $e['at'], "amount" => (float)$e['amount'],
                 "direction" => $e['cash_paid_by'] === 'owner' ? "none" : "out", "paid_by" => $e['cash_paid_by'] === 'owner' ? 'owner' : 'manager',
                 "expense_type" => $e['expense_type'], "description" => $e['description']];
    foreach (cbQ($conn, "SELECT handover_id, amount, given_to, note,
                                IF(DATE(created_at) = handover_date, created_at, CONCAT(handover_date, ' 12:00:00')) AS at
                         FROM CASH_HANDOVERS WHERE property_id = ?
                         HAVING at > ? AND at <= ?", "iss", $pid, $from, $to) as $h)
        $ev[] = ["type" => "handover", "id" => (int)$h['handover_id'], "at" => $h['at'], "amount" => (float)$h['amount'],
                 "direction" => "out", "given_to" => $h['given_to'], "note" => $h['note']];
    foreach (cbQ($conn, "SELECT count_id, counted_at, expected, counted, difference, note FROM CASH_COUNTS
                         WHERE property_id = ? AND counted_at > ? AND counted_at <= ?", "iss", $pid, $from, $to) as $c)
        $ev[] = ["type" => "count", "id" => (int)$c['count_id'], "at" => $c['counted_at'], "amount" => (float)$c['counted'],
                 "direction" => "none", "expected" => cbNum($c['expected']), "counted" => cbNum($c['counted']),
                 "difference" => cbNum($c['difference']), "note" => $c['note']];
    usort($ev, function ($a, $b) { return strcmp($a['at'], $b['at']) ?: strcmp($a['type'], $b['type']) ?: ($a['id'] <=> $b['id']); });
    return $ev;
}

/* the balance at a moment: the last count before it, plus everything after that count */
function cbBalanceAt($conn, $pid, $at) {
    $c = cbQ($conn, "SELECT counted_at, counted FROM CASH_COUNTS WHERE property_id = ? AND counted_at <= ?
                     ORDER BY counted_at DESC, count_id DESC LIMIT 1", "is", $pid, $at);
    $bal = $c ? (float)$c[0]['counted'] : 0.0;
    foreach (cbEvents($conn, $pid, $c ? $c[0]['counted_at'] : null, $at) as $e) {
        if ($e['type'] === 'count') continue;
        if ($e['direction'] === 'in') $bal += $e['amount'];
        elseif ($e['direction'] === 'out') $bal -= $e['amount'];
    }
    return round($bal, 2);
}

function cbPage($conn, $pid, $month) {
    $mStart = $month . '-01 00:00:00';
    $mEnd   = date('Y-m-t', strtotime($mStart)) . ' 23:59:59';
    $now    = date('Y-m-d H:i:s');
    $until  = min($mEnd, $now);

    $opening = cbBalanceAt($conn, $pid, date('Y-m-d H:i:s', strtotime($mStart) - 1));
    $events  = cbEvents($conn, $pid, date('Y-m-d H:i:s', strtotime($mStart) - 1), $until);

    $cards = ["collected" => 0.0, "collected_count" => 0, "spent" => 0.0, "spent_count" => 0, "spent_categories" => [],
              "handed_over" => 0.0, "handover_count" => 0, "to_owner" => 0.0, "to_bank" => 0.0,
              "paid_by_owner" => 0.0, "paid_by_owner_count" => 0];
    $cats = [];
    $bal = $opening; $days = [];
    foreach ($events as $e) {
        if ($e['type'] === 'count') $bal = $e['amount'];
        elseif ($e['direction'] === 'in') $bal += $e['amount'];
        elseif ($e['direction'] === 'out') $bal -= $e['amount'];
        if ($e['type'] === 'payment') { $cards['collected'] += $e['amount']; $cards['collected_count']++; }
        if ($e['type'] === 'expense' && $e['direction'] === 'out') {
            $cards['spent'] += $e['amount']; $cards['spent_count']++;
            $k = trim((string)$e['expense_type']) !== '' ? $e['expense_type'] : 'Other';
            $cats[$k] = ($cats[$k] ?? 0) + $e['amount'];
        }
        if ($e['type'] === 'expense' && $e['direction'] === 'none') { $cards['paid_by_owner'] += $e['amount']; $cards['paid_by_owner_count']++; }
        if ($e['type'] === 'handover') {
            $cards['handed_over'] += $e['amount']; $cards['handover_count']++;
            if ($e['given_to'] === 'bank') $cards['to_bank'] += $e['amount']; else $cards['to_owner'] += $e['amount'];
        }
        $d = substr($e['at'], 0, 10);
        $e['amount'] = cbNum($e['amount']);
        if (!isset($days[$d])) $days[$d] = ["date" => $d, "balance_after" => 0, "entries" => []];
        $days[$d]['entries'][] = $e;
        $days[$d]['balance_after'] = cbNum($bal);
    }
    arsort($cats);
    $cards['spent_categories'] = array_keys($cats);
    foreach (['collected', 'spent', 'handed_over', 'to_owner', 'to_bank', 'paid_by_owner'] as $k) $cards[$k] = cbNum($cards[$k]);

    $lc = cbQ($conn, "SELECT count_id, counted_at, expected, counted, difference, note FROM CASH_COUNTS WHERE property_id = ?
                      ORDER BY counted_at DESC, count_id DESC LIMIT 1", "i", $pid);

    return [
        "success"           => true,
        "property_id"       => $pid,
        "month"             => $month,
        "manager"           => cbManager($conn, $pid),
        "cash_with_manager" => cbNum($bal),
        "opening_balance"   => cbNum($opening),
        "cards"             => $cards,
        "last_count"        => $lc ? ["count_id" => (int)$lc[0]['count_id'], "counted_at" => $lc[0]['counted_at'],
                                      "expected" => cbNum($lc[0]['expected']), "counted" => cbNum($lc[0]['counted']),
                                      "difference" => cbNum($lc[0]['difference']), "note" => $lc[0]['note']] : null,
        "days"              => array_values(array_reverse($days)),
    ];
}

/* ---------------- request ---------------- */
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) cbOut(["success" => false, "message" => $authErr], 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : $_GET;
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) { $j = json_decode($raw, true); if (is_array($j)) $in = array_merge($in, $j); }
}

$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) cbOut(["success" => false, "message" => "property_id is required"], 400);
if (!cbQ($conn, "SELECT 1 FROM PROPERTY WHERE property_id = ? AND owner_id = ?", "ii", $property_id, $owner_id))
    cbOut(["success" => false, "message" => "Property not found for this owner"], 404);

$month = trim((string)($in['month'] ?? ''));
if ($month === '') $month = date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) cbOut(["success" => false, "message" => "month must be YYYY-MM"], 422);
if ($month > date('Y-m')) cbOut(["success" => false, "message" => "month cannot be in the future"], 422);

cbEnsure($conn);

/* count_cash.php / record_handover.php load this file with $CB_FORCE_ACTION set: their GET is the pop-up's data,
   their POST is that one save (no action needed), and they answer with the saved record + the new balance */
$force = !empty($GLOBALS['CB_FORCE_ACTION']) ? $GLOBALS['CB_FORCE_ACTION'] : '';
function cbPopup($conn, $pid) {
    $lc = cbQ($conn, "SELECT count_id, counted_at, expected, counted, difference, note FROM CASH_COUNTS WHERE property_id = ?
                      ORDER BY counted_at DESC, count_id DESC LIMIT 1", "i", $pid);
    return [
        "success"     => true,
        "property_id" => $pid,
        "manager"     => cbManager($conn, $pid),
        "should_have" => cbNum(cbBalanceAt($conn, $pid, date('Y-m-d H:i:s'))),
        "today"       => date('Y-m-d'),
        "last_count"  => $lc ? ["count_id" => (int)$lc[0]['count_id'], "counted_at" => $lc[0]['counted_at'],
                                "expected" => cbNum($lc[0]['expected']), "counted" => cbNum($lc[0]['counted']),
                                "difference" => cbNum($lc[0]['difference']), "note" => $lc[0]['note']] : null,
    ];
}

if ($method === 'GET') cbOut($force ? cbPopup($conn, $property_id) : cbPage($conn, $property_id, $month));
if ($method !== 'POST') cbOut(["success" => false, "message" => "Use GET or POST"], 405);

$action = $force ?: strtolower(trim((string)($in['action'] ?? '')));
$amountOf = function ($key) use ($in) {
    $v = trim((string)($in[$key] ?? ''));
    if ($v === '' || !is_numeric($v) || (float)$v < 0) cbOut(["success" => false, "message" => "$key must be a number (0 or more)"], 422);
    return round((float)$v, 2);
};

if ($action === 'handover') {
    $amount = $amountOf('amount');
    if ($amount <= 0) cbOut(["success" => false, "message" => "amount must be more than 0"], 422);
    $to = strtolower(trim((string)($in['given_to'] ?? 'owner')));
    $map = ['me' => 'owner', 'owner' => 'owner', 'bank' => 'bank', 'bank deposit' => 'bank', 'bank_deposit' => 'bank'];
    if (!isset($map[$to])) cbOut(["success" => false, "message" => "given_to must be me or bank"], 422);
    $raw = trim((string)($in['date'] ?? ''));
    $date = date('Y-m-d');
    if ($raw !== '') {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) $date = $raw;
        elseif (preg_match('/^(\d{2})[-\/](\d{2})[-\/](\d{4})$/', $raw, $m)) $date = "$m[3]-$m[2]-$m[1]";
        else cbOut(["success" => false, "message" => "date must be YYYY-MM-DD or DD-MM-YYYY"], 422);
        if (date('Y-m-d', strtotime($date)) !== $date) cbOut(["success" => false, "message" => "date is not a real date"], 422);
        if ($date > date('Y-m-d')) cbOut(["success" => false, "message" => "date cannot be in the future"], 422);
    }
    $at = $date === date('Y-m-d') ? date('Y-m-d H:i:s') : $date . ' 12:00:00';
    $has = cbBalanceAt($conn, $property_id, $at);
    if ($amount > $has + 0.001) cbOut(["success" => false, "message" => "More than the cash the manager should have on that day", "should_have" => cbNum($has)], 422);
    $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 255);
    $hid = cbExec($conn, "INSERT INTO CASH_HANDOVERS (property_id, amount, given_to, handover_date, note, created_by) VALUES (?, ?, ?, ?, ?, ?)",
           "idsssi", $property_id, $amount, $map[$to], $date, $note, $owner_id);
    if ($force) cbOut(["success" => true, "property_id" => $property_id,
                       "handover" => ["handover_id" => (int)$hid, "amount" => cbNum($amount), "given_to" => $map[$to], "date" => $date, "note" => $note],
                       "should_have" => cbNum(cbBalanceAt($conn, $property_id, date('Y-m-d H:i:s')))]);
    cbOut(cbPage($conn, $property_id, substr($date, 0, 7) === $month ? $month : substr($date, 0, 7)));
}

if ($action === 'count') {
    $counted = $amountOf('counted');
    $now = date('Y-m-d H:i:s');
    $expected = cbBalanceAt($conn, $property_id, $now);
    $diff = round($counted - $expected, 2);
    $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 255);
    $cid = cbExec($conn, "INSERT INTO CASH_COUNTS (property_id, counted_at, expected, counted, difference, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)",
           "isdddsi", $property_id, $now, $expected, $counted, $diff, $note, $owner_id);
    if ($force) cbOut(["success" => true, "property_id" => $property_id,
                       "count" => ["count_id" => (int)$cid, "counted_at" => $now, "expected" => cbNum($expected),
                                   "counted" => cbNum($counted), "difference" => cbNum($diff), "note" => $note],
                       "should_have" => cbNum($counted)]);
    cbOut(cbPage($conn, $property_id, date('Y-m')));
}

if ($action === 'expense_paid_by') {
    $eid = (int)($in['expense_id'] ?? 0);
    $by = strtolower(trim((string)($in['paid_by'] ?? '')));
    if (!in_array($by, ['owner', 'manager'], true)) cbOut(["success" => false, "message" => "paid_by must be owner or manager"], 422);
    $e = cbQ($conn, "SELECT paid_via, expense_date FROM EXPENSES WHERE expense_id = ? AND property_id = ?", "ii", $eid, $property_id);
    if (!$e) cbOut(["success" => false, "message" => "Expense not found in this property"], 404);
    if ($e[0]['paid_via'] !== 'Cash') cbOut(["success" => false, "message" => "Only a cash expense can be marked"], 422);
    $v = $by === 'owner' ? 'owner' : null;
    cbExec($conn, "UPDATE EXPENSES SET cash_paid_by = ? WHERE expense_id = ?", "si", $v, $eid);
    cbOut(cbPage($conn, $property_id, substr($e[0]['expense_date'], 0, 7)));
}

cbOut(["success" => false, "message" => "action must be handover, count or expense_paid_by"], 422);

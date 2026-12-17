<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/electricity/electricity.php          Header: Authorization: Bearer <owner jwt>
 * ---------------------------------------------------------------------------------------------------------
 * The "Electricity" page of the owner website: monthly meter reading per room, units x rate, split equally between the
 * people living in that room that month. Data only - the page's text and labels are the frontend's.
 *
 * GET ?property_id=242 [&month=2026-10]          (default month = last month)
 *   month, rate_per_unit (null until set), billed (true once "Add to bills" ran for this month), billed_at
 *   cards       { units, rooms_read, rooms_total, to_collect, highest_room { room_id, room_number, units } | null,
 *                 provider_bill (Expenses "Electricity" in that month), recovered_pct (to_collect / provider_bill, or null) }
 *   rooms_missing[]   room_number of rooms with people and no reading yet (the "Enter readings for N more rooms" line)
 *   rows[]      room_id, room_number, floor_number, people, last_reading (null = first reading: send last_reading too),
 *               reading (this month, null = not entered), units, room_total, per_person,
 *               tenants[] { booking_id, user_id, name, amount }
 *
 * POST form-data   save readings (the "This month" boxes + the "₹ per unit" box) - no action needed
 *   property_id, month (YYYY-MM, default last month), rate_per_unit (optional),
 *   one room:   room_id, reading [, last_reading  - only for a room's very first reading]
 *   many rooms: readings = JSON {"301":1256,"302":1466}  (or readings[301]:1256 in Bulk Edit)
 *               last_readings = same shape, only for first readings
 *   reading:"" (empty) removes that room's reading for the month (not after the month was billed)
 *   -> the same data as GET
 *
 * POST action=add_to_bills   property_id, month          ("Add to October bills")
 *   needs a rate and a reading for every room that has people; saves each tenant's share in ELECTRICITY_CHARGES
 *   (one row per tenant per month; running it again updates the amounts) -> the same data as GET
 *
 * Tables (created automatically): ELECTRICITY_READINGS (one row per room per month), ELECTRICITY_CHARGES (per tenant).
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user()

function elOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function elQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) throw new Exception($conn->error);
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function elExec($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) throw new Exception($conn->error);
    if ($types !== '') $st->bind_param($types, ...$args);
    if (!$st->execute()) throw new Exception($st->error);
    $n = $st->affected_rows;
    $st->close();
    return $n;
}
function elNum($v) { $f = round((float)$v, 2); return $f == floor($f) ? (int)$f : $f; }

function elEnsureTables($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS ELECTRICITY_READINGS (
        reading_id    INT AUTO_INCREMENT PRIMARY KEY,
        property_id   INT NOT NULL,
        room_id       INT NOT NULL,
        month         CHAR(7) NOT NULL,
        last_reading  DECIMAL(12,2) NOT NULL DEFAULT 0,
        reading       DECIMAL(12,2) NOT NULL,
        rate_per_unit DECIMAL(10,2) DEFAULT NULL,
        created_by    INT DEFAULT NULL,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_room_month (room_id, month),
        KEY idx_property_month (property_id, month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS ELECTRICITY_CHARGES (
        charge_id     INT AUTO_INCREMENT PRIMARY KEY,
        property_id   INT NOT NULL,
        room_id       INT NOT NULL,
        booking_id    INT NOT NULL,
        user_id       INT DEFAULT NULL,
        month         CHAR(7) NOT NULL,
        units         DECIMAL(12,2) NOT NULL DEFAULT 0,
        room_people   INT NOT NULL DEFAULT 1,
        rate_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0,
        amount        DECIMAL(10,2) NOT NULL DEFAULT 0,
        status        VARCHAR(20) NOT NULL DEFAULT 'Pending',
        created_by    INT DEFAULT NULL,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_booking_month (booking_id, month),
        KEY idx_property_month (property_id, month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* the month's rate: what was saved for this month, else the last rate used in this PG, else the PG's per-unit charge */
function elRate($conn, $property_id, $month) {
    $r = elQ($conn, "SELECT rate_per_unit FROM ELECTRICITY_READINGS WHERE property_id = ? AND month = ? AND rate_per_unit IS NOT NULL
                     ORDER BY updated_at DESC LIMIT 1", "is", $property_id, $month);
    if ($r) return (float)$r[0]['rate_per_unit'];
    $r = elQ($conn, "SELECT rate_per_unit FROM ELECTRICITY_READINGS WHERE property_id = ? AND month < ? AND rate_per_unit IS NOT NULL
                     ORDER BY month DESC, updated_at DESC LIMIT 1", "is", $property_id, $month);
    if ($r) return (float)$r[0]['rate_per_unit'];
    $r = elQ($conn, "SELECT electricity_charge_type, electricity_charge_amount FROM PROPERTY WHERE property_id = ?", "i", $property_id);
    if ($r && $r[0]['electricity_charge_type'] === 'Unit' && (float)$r[0]['electricity_charge_amount'] > 0) return (float)$r[0]['electricity_charge_amount'];
    return null;
}

/* the room's reading before this month (null = never read) */
function elLastReading($conn, $room_id, $month) {
    $r = elQ($conn, "SELECT reading FROM ELECTRICITY_READINGS WHERE room_id = ? AND month < ? ORDER BY month DESC LIMIT 1", "is", $room_id, $month);
    return $r ? (float)$r[0]['reading'] : null;
}

/* the whole page for one month */
function elPage($conn, $property_id, $month) {
    $mStart = $month . '-01';
    $mEnd   = date('Y-m-t', strtotime($mStart));
    $rate   = elRate($conn, $property_id, $month);

    $rooms = elQ($conn, "SELECT room_id, room_number, floor_number FROM ROOM WHERE property_id = ?
                         ORDER BY floor_number, CAST(room_number AS UNSIGNED), room_number", "i", $property_id);
    $readings = [];
    foreach (elQ($conn, "SELECT room_id, last_reading, reading FROM ELECTRICITY_READINGS WHERE property_id = ? AND month = ?", "is", $property_id, $month) as $r)
        $readings[(int)$r['room_id']] = $r;

    /* who lived in each room in that month (monthly tenants; daily guests are not billed here) */
    $people = [];
    foreach (elQ($conn, "SELECT b.booking_id, b.user_id, b.room_id, u.name
                         FROM BOOKINGS b LEFT JOIN USERS u ON u.user_id = b.user_id
                         WHERE b.property_id = ? AND IFNULL(b.booking_type, '') <> 'day'
                           AND b.booking_status IN ('Approved','Active','Notice Given','Completed')
                           AND b.start_date <= ?
                           AND (b.booking_status <> 'Completed' OR b.end_date IS NULL OR b.end_date >= ?)
                         ORDER BY b.start_date, b.booking_id", "iss", $property_id, $mEnd, $mStart) as $b)
        $people[(int)$b['room_id']][] = $b;

    $billed = elQ($conn, "SELECT booking_id, amount, created_at, updated_at FROM ELECTRICITY_CHARGES WHERE property_id = ? AND month = ?", "is", $property_id, $month);
    $billedAt = null; $billedAmt = [];
    foreach ($billed as $c) { $billedAmt[(int)$c['booking_id']] = (float)$c['amount']; $t = $c['updated_at'] ?: $c['created_at']; if ($t > $billedAt) $billedAt = $t; }

    $rows = []; $units = 0.0; $collect = 0.0; $read = 0; $missing = []; $top = null;
    foreach ($rooms as $rm) {
        $rid = (int)$rm['room_id'];
        $ppl = $people[$rid] ?? [];
        $n = count($ppl);
        $rd = $readings[$rid] ?? null;
        $last = $rd ? (float)$rd['last_reading'] : elLastReading($conn, $rid, $month);
        $u = null; $total = null; $per = null;
        if ($rd) {
            $read++;
            $u = max(0, (float)$rd['reading'] - (float)$rd['last_reading']);
            $units += $u;
            if ($rate !== null) {
                $total = round($u * $rate, 2);
                $per = $n > 0 ? round($total / $n, 2) : null;
                if ($n > 0) $collect += $total;
            }
            if ($top === null || $u > $top['units']) $top = ["room_id" => $rid, "room_number" => $rm['room_number'], "units" => elNum($u)];
        } elseif ($n > 0) {
            $missing[] = $rm['room_number'];
        }
        $tenants = [];
        foreach ($ppl as $p) $tenants[] = ["booking_id" => (int)$p['booking_id'], "user_id" => (int)$p['user_id'], "name" => $p['name'],
                                           "amount" => $per, "billed_amount" => isset($billedAmt[(int)$p['booking_id']]) ? elNum($billedAmt[(int)$p['booking_id']]) : null];
        $rows[] = [
            "room_id"      => $rid,
            "room_number"  => $rm['room_number'],
            "floor_number" => $rm['floor_number'] !== null ? (int)$rm['floor_number'] : null,
            "people"       => $n,
            "last_reading" => $last !== null ? elNum($last) : null,
            "reading"      => $rd ? elNum($rd['reading']) : null,
            "units"        => $u !== null ? elNum($u) : null,
            "room_total"   => $total !== null ? elNum($total) : null,
            "per_person"   => $per !== null ? elNum($per) : null,
            "tenants"      => $tenants,
        ];
    }

    $bill = elQ($conn, "SELECT IFNULL(SUM(amount), 0) AS s FROM EXPENSES WHERE property_id = ? AND expense_type = 'Electricity'
                        AND expense_date BETWEEN ? AND ?", "iss", $property_id, $mStart, $mEnd);
    $providerBill = (float)($bill[0]['s'] ?? 0);

    return [
        "success"       => true,
        "property_id"   => $property_id,
        "month"         => $month,
        "rate_per_unit" => $rate !== null ? elNum($rate) : null,
        "billed"        => count($billed) > 0,
        "billed_at"     => $billedAt,
        "cards"         => [
            "units"         => elNum($units),
            "rooms_read"    => $read,
            "rooms_total"   => count($rooms),
            "to_collect"    => elNum($collect),
            "highest_room"  => $top,
            "provider_bill" => elNum($providerBill),
            "recovered_pct" => $providerBill > 0 ? (int)round($collect / $providerBill * 100) : null,
        ],
        "rooms_missing" => $missing,
        "rows"          => $rows,
    ];
}

/* ---------------- request ---------------- */
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) elOut(["success" => false, "message" => $authErr], 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : $_GET;
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw) { $j = json_decode($raw, true); if (is_array($j)) $in = array_merge($in, $j); }
}

$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) elOut(["success" => false, "message" => "property_id is required"], 400);
if (!elQ($conn, "SELECT 1 FROM PROPERTY WHERE property_id = ? AND owner_id = ?", "ii", $property_id, $owner_id))
    elOut(["success" => false, "message" => "Property not found for this owner"], 404);

$month = trim((string)($in['month'] ?? ''));
if ($month === '') $month = date('Y-m', strtotime('first day of last month'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) elOut(["success" => false, "message" => "month must be YYYY-MM"], 422);
if ($month > date('Y-m')) elOut(["success" => false, "message" => "month cannot be in the future"], 422);

elEnsureTables($conn);

if ($method === 'GET') elOut(elPage($conn, $property_id, $month));
if ($method !== 'POST') elOut(["success" => false, "message" => "Use GET or POST"], 405);

$action = strtolower(trim((string)($in['action'] ?? '')));
$isBilled = (bool)elQ($conn, "SELECT 1 FROM ELECTRICITY_CHARGES WHERE property_id = ? AND month = ? LIMIT 1", "is", $property_id, $month);

/* ---------- Add to bills ---------- */
if ($action === 'add_to_bills') {
    $page = elPage($conn, $property_id, $month);
    if ($page['rate_per_unit'] === null) elOut(["success" => false, "message" => "Set the rate per unit first"], 422);
    if ($page['rooms_missing']) elOut(["success" => false, "message" => "Enter readings for every room with people first",
                                        "rooms_missing" => $page['rooms_missing']], 422);
    $rate = (float)$page['rate_per_unit'];
    $conn->begin_transaction();
    try {
        $keep = [];
        foreach ($page['rows'] as $r) {
            if ($r['people'] <= 0 || $r['units'] === null) continue;
            foreach ($r['tenants'] as $t) {
                $keep[] = $t['booking_id'];
                elExec($conn, "INSERT INTO ELECTRICITY_CHARGES (property_id, room_id, booking_id, user_id, month, units, room_people, rate_per_unit, amount, created_by)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE room_id = VALUES(room_id), units = VALUES(units), room_people = VALUES(room_people),
                                   rate_per_unit = VALUES(rate_per_unit), amount = VALUES(amount), updated_at = NOW()",
                       "iiiisdiddi", $property_id, $r['room_id'], $t['booking_id'], $t['user_id'], $month,
                       $r['units'], $r['people'], $rate, $t['amount'], $owner_id);
            }
        }
        /* a tenant billed earlier for this month who is no longer in it (reading removed / room changed): removed, still Pending only */
        if ($keep) {
            $ph = implode(',', array_fill(0, count($keep), '?'));
            elExec($conn, "DELETE FROM ELECTRICITY_CHARGES WHERE property_id = ? AND month = ? AND status = 'Pending' AND booking_id NOT IN ($ph)",
                   "is" . str_repeat('i', count($keep)), $property_id, $month, ...$keep);
        }
        $conn->commit();
    } catch (\Throwable $e) {
        $conn->rollback();
        elOut(["success" => false, "message" => "Could not add to bills: " . $e->getMessage()], 500);
    }
    elOut(elPage($conn, $property_id, $month));
}
if ($action !== '' && $action !== 'save') elOut(["success" => false, "message" => "action must be add_to_bills (or nothing to save readings)"], 422);

/* ---------- save readings / rate ---------- */
$toMap = function ($v) {
    if (is_string($v)) { $j = json_decode($v, true); $v = is_array($j) ? $j : []; }
    $out = [];
    if (is_array($v)) foreach ($v as $k => $x) if ((int)$k > 0) $out[(int)$k] = is_string($x) ? trim($x) : $x;
    return $out;
};
$readings = $toMap($in['readings'] ?? []);
$lasts    = $toMap($in['last_readings'] ?? []);
if (isset($in['room_id']) && (int)$in['room_id'] > 0 && array_key_exists('reading', $in)) {
    $readings[(int)$in['room_id']] = is_string($in['reading']) ? trim($in['reading']) : $in['reading'];
    if (isset($in['last_reading']) && trim((string)$in['last_reading']) !== '') $lasts[(int)$in['room_id']] = trim((string)$in['last_reading']);
}

$rate = null;
if (array_key_exists('rate_per_unit', $in) && trim((string)$in['rate_per_unit']) !== '') {
    $rate = trim((string)$in['rate_per_unit']);
    if (!is_numeric($rate) || (float)$rate < 0 || (float)$rate > 100) elOut(["success" => false, "message" => "rate_per_unit must be a number from 0 to 100"], 422);
    $rate = round((float)$rate, 2);
}
if (!$readings && $rate === null) elOut(["success" => false, "message" => "Send room_id + reading, readings, or rate_per_unit"], 422);

/* the PG's rooms */
$roomNo = [];
foreach (elQ($conn, "SELECT room_id, room_number FROM ROOM WHERE property_id = ?", "i", $property_id) as $r) $roomNo[(int)$r['room_id']] = $r['room_number'];

/* check everything first, then save */
$plan = [];
foreach ($readings as $rid => $val) {
    if (!isset($roomNo[$rid])) elOut(["success" => false, "message" => "Room $rid is not in this property"], 422);
    $label = "Room " . $roomNo[$rid];
    if ($val === '' || $val === null) {
        if ($isBilled) elOut(["success" => false, "message" => "$label: this month is already added to bills - change the reading instead"], 409);
        $plan[] = ['delete', $rid];
        continue;
    }
    if (!is_numeric($val) || (float)$val < 0) elOut(["success" => false, "message" => "$label: reading must be a number"], 422);
    $last = elLastReading($conn, $rid, $month);
    if ($last === null) {
        $cur = elQ($conn, "SELECT last_reading FROM ELECTRICITY_READINGS WHERE room_id = ? AND month = ?", "is", $rid, $month);
        if (isset($lasts[$rid])) {
            if (!is_numeric($lasts[$rid]) || (float)$lasts[$rid] < 0) elOut(["success" => false, "message" => "$label: last_reading must be a number"], 422);
            $last = (float)$lasts[$rid];
        } elseif ($cur) {
            $last = (float)$cur[0]['last_reading'];
        } else {
            elOut(["success" => false, "message" => "$label: first reading - send last_reading (the meter's starting number) too", "room_id" => $rid], 422);
        }
    }
    if ((float)$val < $last) elOut(["success" => false, "message" => "$label: reading cannot be less than the last reading ($last)", "room_id" => $rid], 422);
    /* a later month already read: this reading cannot go above that month's reading (that month then starts from this one) */
    $next = elQ($conn, "SELECT month, reading FROM ELECTRICITY_READINGS WHERE room_id = ? AND month > ? ORDER BY month ASC LIMIT 1", "is", $rid, $month);
    if ($next && (float)$val > (float)$next[0]['reading'])
        elOut(["success" => false, "message" => "$label: reading cannot be more than " . elNum($next[0]['reading']) . " (the " . $next[0]['month'] . " reading)"], 422);
    $plan[] = ['save', $rid, $last, round((float)$val, 2)];
}

$conn->begin_transaction();
try {
    foreach ($plan as $p) {
        if ($p[0] === 'delete') {
            elExec($conn, "DELETE FROM ELECTRICITY_READINGS WHERE room_id = ? AND month = ?", "is", $p[1], $month);
            continue;
        }
        elExec($conn, "INSERT INTO ELECTRICITY_READINGS (property_id, room_id, month, last_reading, reading, rate_per_unit, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE last_reading = VALUES(last_reading), reading = VALUES(reading),
                           rate_per_unit = IFNULL(VALUES(rate_per_unit), rate_per_unit)",
               "iisdddi", $property_id, $p[1], $month, $p[2], $p[3], $rate, $owner_id);
        /* the next month started from this room's old number: it follows the corrected one */
        elExec($conn, "UPDATE ELECTRICITY_READINGS SET last_reading = ? WHERE room_id = ? AND month = (
                           SELECT m FROM (SELECT MIN(month) AS m FROM ELECTRICITY_READINGS WHERE room_id = ? AND month > ?) x)",
               "diis", $p[3], $p[1], $p[1], $month);
    }
    if ($rate !== null) {
        $hasRows = elQ($conn, "SELECT 1 FROM ELECTRICITY_READINGS WHERE property_id = ? AND month = ? LIMIT 1", "is", $property_id, $month);
        if ($hasRows) elExec($conn, "UPDATE ELECTRICITY_READINGS SET rate_per_unit = ? WHERE property_id = ? AND month = ?", "dis", $rate, $property_id, $month);
        else elOut(["success" => false, "message" => "Enter at least one reading for this month with the rate"], 422);
    }
    $conn->commit();
} catch (\Throwable $e) {
    $conn->rollback();
    elOut(["success" => false, "message" => "Could not save: " . $e->getMessage()], 500);
}
elOut(elPage($conn, $property_id, $month));

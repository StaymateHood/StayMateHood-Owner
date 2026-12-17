<?php require_once __DIR__ . '/cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * GET or POST owner.urneststay.in/api/today.php?property_id=256      Header: Authorization: Bearer <jwt>
 * ---------------------------------------------------------------------------------------
 * Everything the Today page of the owner web needs for ONE property, in one call. Only the owner of the property can call it.
 *
 *   cards             the four cards at the top: rent_to_collect, empty_beds, spent_this_month, profit_this_month
 *                     (same rules as dashboard/dashboard.php, which is not changed)
 *   visits            today's scheduled visits                           (PROPERTY_VISITS)
 *   rent_due          tenants who owe rent that is already due, with the months owed and how many days late
 *                     (month-wise logic of payments/pending_months_helper.php - the same one the dashboard uses)
 *   rent_upcoming     bills that only fall later this month (one group: who and how much)
 *   verify_payments   payments waiting for the owner to confirm ("they say they paid by UPI")   (PAYMENTS: Pending)
 *   complaints        open complaints                                    (TICKETS)
 *   booking_requests  booking requests waiting for approval              (BOOKINGS: Pending Approval)
 *   counts            how many of each, and "total" = the "N things need you today" number
 *
 * Every section is built on its own: if one fails, the others still come back and the reason is listed in "errors".
 */
header('Content-Type: application/json');
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]);
});
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(["success" => false, "message" => "Server error: " . $err['message']]);
    }
});

require_once __DIR__ . '/bootstrap.php';   // database ($conn) and JWT key ($secret_key) of the subdomain's dbconn.php / env.php, get_pending_months()

function todayOut(array $body, $code = 200) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }

/* ---- JWT auth ---- */
$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) todayOut(["success" => false, "message" => $authErr], 401);

$property_id = (int)($_GET['property_id'] ?? $_POST['property_id'] ?? 0);
if ($property_id <= 0) todayOut(["success" => false, "message" => "property_id is required"], 400);

$st = $conn->prepare("SELECT name FROM PROPERTY WHERE property_id = ? AND owner_id = ? LIMIT 1");
$st->bind_param("ii", $property_id, $owner_id);
$st->execute();
$prop = $st->get_result()->fetch_assoc();
$st->close();
if (!$prop) todayOut(["success" => false, "message" => "You are not the owner of this property"], 403);

$errors = [];
$today  = date('Y-m-d');

/* ===== 1) visits today ===== */
$visits = [];
try {
    $q = $conn->prepare("
        SELECT pv.id AS visit_id, pv.user_id, u.name, u.phone AS contact, pv.time, pv.note, pv.visited_at
        FROM PROPERTY_VISITS pv LEFT JOIN USERS u ON u.user_id = pv.user_id
        WHERE pv.property_id = ? AND pv.status = 'upcoming' AND DATE(pv.visited_at) = CURDATE()
        ORDER BY pv.time ASC, pv.id ASC LIMIT 50");
    $q->bind_param("i", $property_id);
    $q->execute();
    $r = $q->get_result();
    while ($row = $r->fetch_assoc()) {
        $visits[] = [
            "visit_id" => (int)$row['visit_id'], "user_id" => (int)$row['user_id'],
            "name" => $row['name'], "contact" => $row['contact'],
            "time" => $row['time'], "note" => $row['note'],
        ];
    }
    $q->close();
} catch (Throwable $e) { $errors[] = "visits: " . $e->getMessage(); }

/* ===== 2) rent due now + 3) bills that fall later this month ===== */
$rent_due = []; $rent_upcoming_people = [];
try {
    $q = $conn->prepare("
        SELECT b.booking_id, b.user_id, b.bed_number, b.rent_per_month, b.security_deposit, b.start_date,
               u.name, u.phone, r.room_number
        FROM BOOKINGS b
        JOIN USERS u ON u.user_id = b.user_id
        LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ?
          AND b.booking_status IN ('Approved','Active','Notice Given','Pending Clearance')
          AND IFNULL(b.booking_type, 'month') <> 'day'
        ORDER BY b.booking_id ASC");
    $q->bind_param("i", $property_id);
    $q->execute();
    $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
    $q->close();

    $todayDt = new DateTime($today);
    foreach ($rows as $bk) {
        $pm = get_pending_months($conn, (int)$bk['booking_id'], (float)$bk['rent_per_month'], (float)$bk['security_deposit'], $bk['start_date']);
        $owedNow = 0.0; $monthsNow = []; $firstDue = null; $owedLater = 0.0;
        foreach ($pm as $m) {
            $pend = (float)$m['pending'];
            if ($pend <= 0) continue;
            if ($m['period_start'] <= $today) {
                $owedNow += $pend;
                $monthsNow[] = date('M Y', strtotime($m['period_start']));
                if ($firstDue === null || $m['due_date'] < $firstDue) $firstDue = $m['due_date'];
            } else {
                $owedLater += $pend;
            }
        }
        if ($owedNow > 0) {
            $late = max(0, (int)$todayDt->diff(new DateTime($firstDue))->days * ($firstDue <= $today ? 1 : 0));
            $rent_due[] = [
                "booking_id" => (int)$bk['booking_id'], "user_id" => (int)$bk['user_id'],
                "name" => $bk['name'], "phone" => $bk['phone'],
                "room_number" => $bk['room_number'], "bed_number" => $bk['bed_number'] !== null ? (int)$bk['bed_number'] : null,
                "amount" => round($owedNow, 2),
                "months" => $monthsNow, "months_text" => implode(' + ', $monthsNow),
                "due_since" => $firstDue, "days_late" => $late,
                // a bill of this tenant that only falls later this month (on top of what is already due)
                "upcoming_amount" => round($owedLater, 2),
            ];
        } elseif ($owedLater > 0) {
            $rent_upcoming_people[] = [
                "booking_id" => (int)$bk['booking_id'], "user_id" => (int)$bk['user_id'],
                "name" => $bk['name'], "room_number" => $bk['room_number'], "amount" => round($owedLater, 2),
            ];
        }
    }
    usort($rent_due, function ($a, $b) { return $b['days_late'] <=> $a['days_late'] ?: $b['amount'] <=> $a['amount']; });
} catch (Throwable $e) { $errors[] = "rent_due: " . $e->getMessage(); }

$rent_upcoming = [
    "count"  => count($rent_upcoming_people),
    "amount" => round(array_sum(array_column($rent_upcoming_people, 'amount')), 2),
    "people" => $rent_upcoming_people,
];

/* ===== 4) payments waiting for the owner to confirm ===== */
$verify_payments = [];
try {
    $q = $conn->prepare("
        SELECT p.payment_id, p.booking_id, p.user_id, p.amount, p.payment_method, p.payment_date, p.utr_number,
               u.name, r.room_number
        FROM PAYMENTS p
        JOIN BOOKINGS b ON b.booking_id = p.booking_id
        LEFT JOIN USERS u ON u.user_id = p.user_id
        LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ? AND p.payment_status = 'Pending'
        ORDER BY p.payment_date DESC, p.payment_id DESC LIMIT 50");
    $q->bind_param("i", $property_id);
    $q->execute();
    $r = $q->get_result();
    while ($row = $r->fetch_assoc()) {
        $verify_payments[] = [
            "payment_id" => (int)$row['payment_id'], "booking_id" => (int)$row['booking_id'], "user_id" => (int)$row['user_id'],
            "name" => $row['name'], "room_number" => $row['room_number'],
            "amount" => (float)$row['amount'], "method" => $row['payment_method'],
            "paid_on" => $row['payment_date'], "utr_number" => $row['utr_number'],
        ];
    }
    $q->close();
} catch (Throwable $e) { $errors[] = "verify_payments: " . $e->getMessage(); }

/* ===== 5) open complaints ===== */
$complaints = [];
try {
    $q = $conn->prepare("
        SELECT t.ticket_id, t.subject, t.priority, t.status, t.created_at, r.room_number, u.name AS raised_by
        FROM TICKETS t
        LEFT JOIN ROOM r ON r.room_id = t.room_id
        LEFT JOIN USERS u ON u.user_id = t.user_id
        WHERE t.property_id = ? AND t.status IN ('New','Open','Accepted','InProgress')
        ORDER BY FIELD(t.priority, 'Urgent','High','Medium','Normal','Low'), t.created_at DESC LIMIT 50");
    $q->bind_param("i", $property_id);
    $q->execute();
    $r = $q->get_result();
    while ($row = $r->fetch_assoc()) {
        $row['ticket_id'] = (int)$row['ticket_id'];
        $complaints[] = $row;
    }
    $q->close();
} catch (Throwable $e) { $errors[] = "complaints: " . $e->getMessage(); }

/* ===== 6) booking requests waiting for approval ===== */
$booking_requests = [];
try {
    $q = $conn->prepare("
        SELECT b.booking_id, b.user_id, b.start_date, b.rent_per_month, b.room_type, b.booking_type, u.name, u.phone, r.room_number
        FROM BOOKINGS b
        JOIN USERS u ON u.user_id = b.user_id          -- a request whose person no longer exists cannot be approved: not listed
        LEFT JOIN ROOM r ON r.room_id = b.room_id
        WHERE b.property_id = ? AND b.booking_status = 'Pending Approval'
        ORDER BY b.booking_id DESC LIMIT 50");
    $q->bind_param("i", $property_id);
    $q->execute();
    $r = $q->get_result();
    while ($row = $r->fetch_assoc()) {
        $booking_requests[] = [
            "booking_id" => (int)$row['booking_id'], "user_id" => (int)$row['user_id'],
            "name" => $row['name'], "phone" => $row['phone'], "room_number" => $row['room_number'],
            "room_type" => $row['room_type'], "booking_type" => $row['booking_type'],
            "start_date" => $row['start_date'], "rent_per_month" => (float)$row['rent_per_month'],
        ];
    }
    $q->close();
} catch (Throwable $e) { $errors[] = "booking_requests: " . $e->getMessage(); }

$counts = [
    "visits"           => count($visits),
    "rent_due"         => count($rent_due),
    "rent_due_amount"  => round(array_sum(array_column($rent_due, 'amount')), 2),
    "verify_payments"  => count($verify_payments),
    "complaints"       => count($complaints),
    "booking_requests" => count($booking_requests),
];
$counts["total"] = $counts["visits"] + $counts["rent_due"] + $counts["verify_payments"] + $counts["complaints"] + $counts["booking_requests"];
// everything the PG still has to collect = what is due now + every bill that falls later this month.
// Equals "Rent to collect" (amount_pending) of dashboard/dashboard.php.
$counts["rent_to_collect"] = round(array_sum(array_column($rent_due, 'amount')) + array_sum(array_column($rent_due, 'upcoming_amount')) + $rent_upcoming['amount'], 2);

/* ===== The four cards at the top of the Today page =====
   Worked out with the same rules as dashboard/dashboard.php (which is left exactly as it is), so both show the same numbers:
     Rent to collect  = everything still pending (what is due now + bills falling later this month), and how many people owe it
     Empty beds       = ROOM capacity - occupied
     Spent this month = EXPENSES of this month
     Profit           = rent collected this month (deposit excluded) - spent this month */
$cards = null;
try {
    $q = $conn->prepare("
        SELECT IFNULL(SUM(
            GREATEST(
                IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P
                        WHERE P.booking_id = B.booking_id AND P.payment_status = 'Completed'), 0) - B.security_deposit, 0)
            - GREATEST(
                IFNULL((SELECT SUM(P.amount) FROM PAYMENTS P
                        WHERE P.booking_id = B.booking_id AND P.payment_status = 'Completed'
                          AND P.payment_date < DATE_FORMAT(CURDATE(), '%Y-%m-01')), 0) - B.security_deposit, 0)
        ), 0)
        FROM BOOKINGS B
        WHERE B.property_id = ? AND B.booking_status <> 'Cancelled'");
    $q->bind_param("i", $property_id);
    $q->execute();
    $q->bind_result($c_collected);
    $q->fetch();
    $q->close();

    $q = $conn->prepare("SELECT IFNULL(SUM(amount), 0) FROM EXPENSES
                         WHERE property_id = ? AND YEAR(expense_date) = YEAR(CURDATE()) AND MONTH(expense_date) = MONTH(CURDATE())");
    $q->bind_param("i", $property_id);
    $q->execute();
    $q->bind_result($c_spent);
    $q->fetch();
    $q->close();

    $q = $conn->prepare("SELECT IFNULL(SUM(capacity), 0), IFNULL(SUM(occupied), 0) FROM ROOM WHERE property_id = ?");
    $q->bind_param("i", $property_id);
    $q->execute();
    $q->bind_result($c_beds, $c_occ);
    $q->fetch();
    $q->close();

    $c_beds = (int)$c_beds; $c_occ = (int)$c_occ;
    $cards = [
        "rent_to_collect"   => ["amount" => (int)round($counts["rent_to_collect"]), "people" => count($rent_due) + count($rent_upcoming_people)],
        "empty_beds"        => ["vacant" => max(0, $c_beds - $c_occ), "occupied" => $c_occ, "total" => $c_beds, "text" => $c_occ . "/" . $c_beds],
        "spent_this_month"  => ["amount" => (int)round((float)$c_spent)],
        "profit_this_month" => ["amount" => (int)round((float)$c_collected - (float)$c_spent),
                                "rent_collected" => (int)round((float)$c_collected), "spent" => (int)round((float)$c_spent)],
    ];
} catch (Throwable $e) { $errors[] = "cards: " . $e->getMessage(); }

todayOut([
    "success"          => true,
    "property_id"      => $property_id,
    "property_name"    => $prop['name'],
    "date"             => $today,
    "cards"            => $cards,
    "counts"           => $counts,
    "visits"           => $visits,
    "rent_due"         => $rent_due,
    "rent_upcoming"    => $rent_upcoming,
    "verify_payments"  => $verify_payments,
    "complaints"       => $complaints,
    "booking_requests" => $booking_requests,
    "errors"           => $errors,
]);

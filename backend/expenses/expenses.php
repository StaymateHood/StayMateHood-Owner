<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
/**
 * owner.urneststay.in/backend/expenses/expenses.php          Header: Authorization: Bearer <owner jwt>
 * ---------------------------------------------------------------------------------------------------
 * The "Expenses" page of the owner website. Same EXPENSES table as the app (an expense added here shows in the app,
 * and the other way round).
 *
 * GET ?property_id=256 [&month=2026-10] [&category=Groceries] [&format=csv]
 *   month          "Oct 2026 · 14 entries" (default this month)     months[]  { value "2026-10", label "Oct 26" } for the dropdown
 *   cards
 *     spent                  { amount, month_short "Oct", change_pct 2, change "up"|"down"|null (vs last month), budget }
 *     budget_left            { amount (minus = over budget), used_pct, over_budget }
 *     paid_in_cash           { amount, upi_bank }
 *     cost_per_occupied_bed  { amount, occupied_beds }
 *   categories[]          the "All categories" dropdown (and the Add expense form)
 *   expenses[]            the table: { expense_id, date, date_label "24 Oct", description, category, method, amount,
 *                                      room_id, room_number, logged_by, receipts[] (urls), account_id }
 *   budget_by_category[]  { category, spent, budget, left, over_by, used_pct }   ("Budget by category")
 *   format=csv            the Export button (a .csv file of the month's expenses)
 *
 * POST form-data (the buttons):
 *   action=add         expense_type (category), amount, expense_date (YYYY-MM-DD), paid_via (Cash | UPI/Bank),
 *                      description, room_id, account_id, receipt_image (file, or receipt_image[] for many)
 *   action=update      expense_id + any of the fields above (new receipt files are added to the old ones)
 *   action=delete      expense_id                    (removed, same as the app's delete)
 *   action=set_budget  category, budget             (monthly budget of one category; 0 = no budget)
 *                      or budgets = {"Groceries":14000,"Electricity":6000}   (several at once)
 *
 * Budgets reset on the 1st: a budget is a monthly amount, so each month is compared with it from zero.
 */

header('Content-Type: application/json');
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(["success" => false, "message" => "Server error: " . $e->getMessage()]); });
require_once __DIR__ . '/../bootstrap.php';   // $conn, $secret_key, owner_web_auth_user(), $__mainRoot

function exOut(array $b, $code = 200) { http_response_code($code); echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function exQ($conn, $sql, $types = '', ...$args) {
    $st = $conn->prepare($sql);
    if (!$st) return [];
    if ($types !== '') $st->bind_param($types, ...$args);
    $st->execute();
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
/* two small additions to the database, made the first time (nothing existing changes):
   EXPENSE_BUDGETS  the monthly budget of each category of a PG
   EXPENSES.created_by  who added an expense ("Logged by"); the app's entries stay empty */
function exSetup($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS EXPENSE_BUDGETS (
        budget_id INT AUTO_INCREMENT PRIMARY KEY,
        property_id INT NOT NULL,
        category VARCHAR(255) NOT NULL,
        monthly_budget DECIMAL(12,2) NOT NULL DEFAULT 0,
        updated_at DATETIME NULL,
        UNIQUE KEY uq_prop_cat (property_id, category)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $r = $conn->query("SHOW COLUMNS FROM EXPENSES LIKE 'created_by'");
    if ($r && $r->num_rows === 0) @$conn->query("ALTER TABLE EXPENSES ADD COLUMN created_by INT NULL");
}
function exMethod($v) {   // the app saves 'Cash' / 'UPI/Bank'; accept a few other spellings
    $v = trim((string)$v);
    if ($v === '') return '';
    $map = ['cash' => 'Cash', 'upi' => 'UPI/Bank', 'bank' => 'UPI/Bank', 'upi/bank' => 'UPI/Bank', 'upi / bank' => 'UPI/Bank', 'online' => 'UPI/Bank'];
    return $map[strtolower($v)] ?? (in_array($v, ['Cash', 'UPI/Bank'], true) ? $v : null);
}

$authErr = null;
$owner_id = owner_web_auth_user($secret_key, $authErr);
if (!$owner_id) exOut(["success" => false, "message" => $authErr], 401);

$in = json_decode((string)file_get_contents('php://input'), true);
$in = array_merge(is_array($in) ? $in : [], $_GET, $_POST);
$property_id = (int)($in['property_id'] ?? 0);
if ($property_id <= 0) exOut(["success" => false, "message" => "property_id is required"], 400);
$prop = exQ($conn, "SELECT property_id, name, owner_id FROM PROPERTY WHERE property_id = ? LIMIT 1", "i", $property_id)[0] ?? null;
if (!$prop) exOut(["success" => false, "message" => "Property not found"], 404);
if ((int)$prop['owner_id'] !== (int)$owner_id) exOut(["success" => false, "message" => "This is not your property"], 403);
exSetup($conn);

$cfg = is_file(__DIR__ . '/../config.php') ? include __DIR__ . '/../config.php' : [];
$mainUrl  = (is_array($cfg) && !empty($cfg['main_site_url'])) ? rtrim($cfg['main_site_url'], '/') : 'https://urneststay.in';
$mainRoot = isset($__mainRoot) ? (string)$__mainRoot : '';

$DEFAULT_CATEGORIES = ['Groceries', 'Food', 'House Rent', 'Salaries', 'Electricity', 'Water', 'Gas', 'Internet',
                       'Maintenance', 'Cleaning', 'Transport', 'Diesel', 'Other'];   // the categories the app uses

/* receipts: saved where the app saves them (urneststay.in/uploads/expenses/), stored the app's way ("../uploads/expenses/x.jpg") */
function exSaveReceipts($mainRoot) {
    $saved = [];
    if (empty($_FILES['receipt_image']) || $mainRoot === '') return $saved;
    $dir = rtrim($mainRoot, "/\\") . '/uploads/expenses/';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $f = $_FILES['receipt_image'];
    $names = is_array($f['name']) ? $f['name'] : [$f['name']];
    $tmps  = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
    $errs  = is_array($f['error']) ? $f['error'] : [$f['error']];
    foreach ($names as $i => $n) {
        if ((int)$errs[$i] !== UPLOAD_ERR_OK) continue;
        $ext = strtolower(pathinfo((string)$n, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'heic'], true)) continue;
        $file = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$n);
        if (is_file($dir . $file)) $file = time() . '_' . $i . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$n);
        $ok = is_uploaded_file($tmps[$i]) ? move_uploaded_file($tmps[$i], $dir . $file) : @rename($tmps[$i], $dir . $file);
        if ($ok) $saved[] = '../uploads/expenses/' . $file;
    }
    return $saved;
}
function exReceiptUrls($json, $mainUrl) {
    $a = json_decode((string)$json, true);
    if (!is_array($a)) $a = ($json !== null && $json !== '' && $json !== '[]') ? [$json] : [];
    $out = [];
    foreach ($a as $p) {
        $p = (string)$p; if ($p === '') continue;
        $out[] = preg_match('#^https?://#', $p) ? $p : $mainUrl . '/' . ltrim(preg_replace('#^(\.\./)+#', '', $p), '/');
    }
    return $out;
}

/* ================= POST: the buttons ================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($in['action'])) {
    $action = strtolower(trim((string)$in['action']));

    if ($action === 'set_budget') {
        $list = [];
        if (!empty($in['budgets'])) {
            $b = is_array($in['budgets']) ? $in['budgets'] : json_decode((string)$in['budgets'], true);
            if (!is_array($b)) exOut(["success" => false, "message" => "budgets must be like {\"Groceries\":14000}"], 400);
            foreach ($b as $cat => $amt) $list[trim((string)$cat)] = (float)$amt;
        } else {
            $cat = trim((string)($in['category'] ?? ''));
            if ($cat === '' || !isset($in['budget'])) exOut(["success" => false, "message" => "category and budget are required"], 400);
            $list[$cat] = (float)$in['budget'];
        }
        foreach ($list as $cat => $amt) {
            if ($cat === '') continue;
            if ($amt < 0) exOut(["success" => false, "message" => "Budget cannot be negative"], 400);
            if ($amt == 0) {
                $st = $conn->prepare("DELETE FROM EXPENSE_BUDGETS WHERE property_id = ? AND category = ?");
                $st->bind_param("is", $property_id, $cat);
            } else {
                $st = $conn->prepare("INSERT INTO EXPENSE_BUDGETS (property_id, category, monthly_budget, updated_at) VALUES (?, ?, ?, NOW())
                                      ON DUPLICATE KEY UPDATE monthly_budget = VALUES(monthly_budget), updated_at = NOW()");
                $st->bind_param("isd", $property_id, $cat, $amt);
            }
            $st->execute(); $st->close();
        }
        exOut(["success" => true, "message" => "Budget saved", "budgets" => $list]);
    }

    if ($action === 'delete') {
        $eid = (int)($in['expense_id'] ?? 0);
        if ($eid <= 0) exOut(["success" => false, "message" => "expense_id is required"], 400);
        if (!exQ($conn, "SELECT 1 FROM EXPENSES WHERE expense_id = ? AND property_id = ?", "ii", $eid, $property_id))
            exOut(["success" => false, "message" => "Expense not found in this property"], 404);
        $st = $conn->prepare("DELETE FROM EXPENSES WHERE expense_id = ? AND property_id = ?");
        $st->bind_param("ii", $eid, $property_id); $st->execute(); $st->close();
        exOut(["success" => true, "message" => "Expense deleted", "expense_id" => $eid]);
    }

    if ($action === 'add' || $action === 'update') {
        $old = null;
        if ($action === 'update') {
            $eid = (int)($in['expense_id'] ?? 0);
            if ($eid <= 0) exOut(["success" => false, "message" => "expense_id is required"], 400);
            $old = exQ($conn, "SELECT * FROM EXPENSES WHERE expense_id = ? AND property_id = ? LIMIT 1", "ii", $eid, $property_id)[0] ?? null;
            if (!$old) exOut(["success" => false, "message" => "Expense not found in this property"], 404);
        }
        $pick = function ($k, $oldKey = null) use ($in, $old) {
            if (array_key_exists($k, $in)) return $in[$k];
            return $old ? $old[$oldKey ?? $k] : null;
        };
        $type   = trim(html_entity_decode((string)($pick('expense_type') ?? ($in['category'] ?? '')), ENT_QUOTES, 'UTF-8'));
        if ($type === '' && isset($in['category'])) $type = trim((string)$in['category']);
        $amount = $pick('amount');
        $date   = trim((string)$pick('expense_date'));
        $method = exMethod($pick('paid_via'));
        $desc   = trim((string)$pick('description'));
        $roomId = $pick('room_id'); $roomId = ($roomId === null || $roomId === '' || (int)$roomId <= 0) ? null : (int)$roomId;
        $accId  = $pick('account_id'); $accId = ($accId === null || $accId === '' || (int)$accId <= 0) ? null : (int)$accId;

        $errors = [];
        if ($type === '') $errors[] = "expense_type (category) is required";
        if ($amount === null || $amount === '' || !is_numeric($amount) || (float)$amount <= 0) $errors[] = "amount must be more than 0";
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $errors[] = "expense_date must be YYYY-MM-DD";
        if ($method === null) $errors[] = "paid_via must be Cash or UPI/Bank";
        if ($roomId && !exQ($conn, "SELECT 1 FROM ROOM WHERE room_id = ? AND property_id = ?", "ii", $roomId, $property_id)) $errors[] = "room_id is not in this property";
        if ($errors) exOut(["success" => false, "message" => implode('; ', $errors), "errors" => $errors], 400);
        $amount = (float)$amount;

        $receipts = $old ? (json_decode((string)$old['receipt_image'], true) ?: []) : [];
        $receipts = array_values(array_merge($receipts, exSaveReceipts($mainRoot)));
        $rjson = json_encode($receipts, JSON_UNESCAPED_SLASHES);
        $now = date('Y-m-d H:i:s');
        $methodDb = $method === '' ? null : $method;

        if ($action === 'add') {
            $sub = ''; $by = (int)$owner_id;
            $st = $conn->prepare("INSERT INTO EXPENSES (property_id, room_id, expense_type, sub_category, amount, paid_via, account_id, expense_date,
                                                        description, receipt_image, created_at, updated_at, created_by)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $st->bind_param("iissdsisssssi", $property_id, $roomId, $type, $sub, $amount, $methodDb, $accId, $date, $desc, $rjson, $now, $now, $by);
            if (!$st->execute()) exOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
            $eid = (int)$conn->insert_id; $st->close();
            exOut(["success" => true, "message" => "Expense added", "expense_id" => $eid, "receipts" => exReceiptUrls($rjson, $mainUrl)]);
        }
        $st = $conn->prepare("UPDATE EXPENSES SET expense_type = ?, amount = ?, paid_via = ?, expense_date = ?, description = ?, room_id = ?,
                                                  account_id = ?, receipt_image = ?, updated_at = ? WHERE expense_id = ? AND property_id = ?");
        $st->bind_param("sdsssiissii", $type, $amount, $methodDb, $date, $desc, $roomId, $accId, $rjson, $now, $eid, $property_id);
        if (!$st->execute()) exOut(["success" => false, "message" => "Could not save: " . $st->error], 500);
        $st->close();
        exOut(["success" => true, "message" => "Expense updated", "expense_id" => $eid, "receipts" => exReceiptUrls($rjson, $mainUrl)]);
    }

    exOut(["success" => false, "message" => "action must be add, update, delete or set_budget"], 400);
}

/* ================= GET: the page ================= */
$month = trim((string)($in['month'] ?? ''));
if ($month === '') $month = date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) exOut(["success" => false, "message" => "month must be like 2026-10"], 400);
$from = $month . '-01';
$to   = date('Y-m-t', strtotime($from));
$prevFrom = date('Y-m-01', strtotime($from . ' -1 month'));
$prevTo   = date('Y-m-t', strtotime($prevFrom));
$catFilter = trim((string)($in['category'] ?? ''));

/* the month's expenses (all categories - the cards and budgets always use everything) */
$rows = exQ($conn, "SELECT e.expense_id, e.expense_type, e.amount, e.paid_via, e.expense_date, e.description, e.receipt_image,
                           e.room_id, e.account_id, e.created_by, e.created_at, r.room_number, u.name AS logged_by
                      FROM EXPENSES e
                      LEFT JOIN ROOM r  ON r.room_id = e.room_id
                      LEFT JOIN USERS u ON u.user_id = e.created_by
                     WHERE e.property_id = ? AND e.expense_date BETWEEN ? AND ?
                     ORDER BY e.expense_date DESC, e.expense_id DESC", "iss", $property_id, $from, $to);

$spent = 0.0; $cash = 0.0; $upi = 0.0; $byCat = []; $list = [];
foreach ($rows as $r) {
    $amt = (float)$r['amount'];
    $cat = trim((string)$r['expense_type']) !== '' ? trim((string)$r['expense_type']) : 'Other';
    $spent += $amt;
    if ($r['paid_via'] === 'Cash') $cash += $amt; elseif ($r['paid_via'] === 'UPI/Bank') $upi += $amt;
    $byCat[$cat] = ($byCat[$cat] ?? 0) + $amt;
    if ($catFilter !== '' && strcasecmp($cat, $catFilter) !== 0) continue;
    $list[] = [
        "expense_id"   => (int)$r['expense_id'],
        "date"         => $r['expense_date'],
        "date_label"   => date('j M', strtotime($r['expense_date'])),
        "description"  => $r['description'] !== null && $r['description'] !== '' ? $r['description'] : $cat,
        "category"     => $cat,
        "method"       => $r['paid_via'] === 'UPI/Bank' ? 'UPI' : ($r['paid_via'] ?: null),   // "UPI" | "Cash" | null
        "paid_via"     => $r['paid_via'],
        "amount"       => round($amt, 2),
        "room_id"      => $r['room_id'] !== null ? (int)$r['room_id'] : null,
        "room_number"  => $r['room_number'],
        "account_id"   => $r['account_id'] !== null ? (int)$r['account_id'] : null,
        "logged_by"    => $r['logged_by'],      // who added it from the website; null = added in the app (not recorded there)
        "receipts"     => exReceiptUrls($r['receipt_image'], $mainUrl),
    ];
}
$prevSpent = (float)(exQ($conn, "SELECT COALESCE(SUM(amount), 0) AS s FROM EXPENSES WHERE property_id = ? AND expense_date BETWEEN ? AND ?",
                         "iss", $property_id, $prevFrom, $prevTo)[0]['s'] ?? 0);

/* budgets */
$budgets = [];
foreach (exQ($conn, "SELECT category, monthly_budget FROM EXPENSE_BUDGETS WHERE property_id = ?", "i", $property_id) as $b)
    $budgets[$b['category']] = (float)$b['monthly_budget'];
$budgetTotal = array_sum($budgets);

$cats = $DEFAULT_CATEGORIES;
foreach (exQ($conn, "SELECT DISTINCT expense_type FROM EXPENSES WHERE property_id = ? AND expense_type <> ''", "i", $property_id) as $c)
    if (!in_array($c['expense_type'], $cats, true)) $cats[] = $c['expense_type'];
foreach (array_keys($budgets) as $c) if (!in_array($c, $cats, true)) $cats[] = $c;

$budgetRows = [];
foreach (array_unique(array_merge(array_keys($budgets), array_keys($byCat))) as $cat) {
    $s = round($byCat[$cat] ?? 0, 2); $b = round($budgets[$cat] ?? 0, 2);
    $budgetRows[] = [
        "category" => $cat, "spent" => $s, "budget" => $b ?: null,
        "left"     => $b ? round(max(0, $b - $s), 2) : null,
        "over_by"  => ($b && $s > $b) ? round($s - $b, 2) : 0,
        "used_pct" => $b ? (int)round($s / $b * 100) : null,
    ];
}
usort($budgetRows, function ($a, $b) { return ($b['budget'] ?? 0) <=> ($a['budget'] ?? 0) ?: $b['spent'] <=> $a['spent']; });

/* occupied beds now (monthly + daily guests staying) */
$occ = (int)(exQ($conn, "SELECT COUNT(*) AS n FROM BOOKINGS WHERE property_id = ? AND room_id IS NOT NULL
                          AND booking_status IN ('Approved', 'Active', 'Notice Given', 'Pending Clearance')", "i", $property_id)[0]['n'] ?? 0);

/* months for the dropdown: every month that has an expense + this month */
$months = [];
foreach (exQ($conn, "SELECT DISTINCT DATE_FORMAT(expense_date, '%Y-%m') AS m FROM EXPENSES WHERE property_id = ? AND expense_date IS NOT NULL", "i", $property_id) as $m)
    $months[$m['m']] = true;
$months[date('Y-m')] = true; $months[$month] = true;
krsort($months);
$monthsOut = [];
foreach (array_keys($months) as $m) $monthsOut[] = ["value" => $m, "label" => date('M y', strtotime($m . '-01'))];

$changePct = $prevSpent > 0 ? (int)round(($spent - $prevSpent) / $prevSpent * 100) : null;

/* Export button: the month's expenses as a .csv file */
if (strtolower((string)($in['format'] ?? '')) === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="expenses-' . $property_id . '-' . $month . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel shows ₹ / Telugu etc. correctly
    fputcsv($out, ['Date', 'Description', 'Category', 'Method', 'Amount', 'Room', 'Logged by']);
    foreach ($list as $e) fputcsv($out, [$e['date'], $e['description'], $e['category'], $e['method'], $e['amount'], $e['room_number'], $e['logged_by']]);
    fclose($out);
    exit;
}

exOut([
    "success"     => true,
    "property_id" => $property_id,
    "month"       => $month,
    "month_label" => date('F Y', strtotime($from)),     // "October 2026"
    "entries"     => count($rows),
    "months"      => $monthsOut,
    "category"    => $catFilter !== '' ? $catFilter : null,
    "cards" => [
        "spent"                 => ["amount" => round($spent, 2), "month_short" => date('M', strtotime($from)),
                                    "change_pct" => $changePct === null ? null : abs($changePct),
                                    "change" => $changePct === null ? null : ($changePct > 0 ? 'up' : ($changePct < 0 ? 'down' : 'same')),
                                    "budget" => $budgetTotal ? round($budgetTotal, 2) : null],
        "budget_left"           => ["amount" => $budgetTotal ? round($budgetTotal - $spent, 2) : null,
                                    "used_pct" => $budgetTotal ? (int)round($spent / $budgetTotal * 100) : null,
                                    "over_budget" => $budgetTotal ? $spent > $budgetTotal : false],
        "paid_in_cash"          => ["amount" => round($cash, 2), "upi_bank" => round($upi, 2)],
        "cost_per_occupied_bed" => ["amount" => $occ > 0 ? (int)round($spent / $occ) : null, "occupied_beds" => $occ],
    ],
    "categories"         => $cats,
    "expenses"           => $list,
    "budget_by_category" => $budgetRows,
]);

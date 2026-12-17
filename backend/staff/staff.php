<?php
/**
 * owner.urneststay.in/backend/staff/staff.php          Header: Authorization: Bearer <owner jwt>
 * -------------------------------------------------------------------------------------------
 * The Staff page (show) and its buttons. Add staff = add_staff.php.
 *
 * GET ?property_id=242 [&date=2026-10-25] [&month=2026-10]   the page: header, cards, today's attendance, staff cards
 * GET ?property_id=242&staff_id=2 [&month=2026-10]            "Details" of one person
 * POST form-data  property_id + action:
 *   attendance (staff_id, status, date) · attendance_all (status, date) · pay_salary (staff_id, month, amount, advance_recovered,
 *   method, paid_on, note) · advance (staff_id, amount, method, paid_on, note) · update (staff_id + fields) · remove (staff_id)
 *
 * It runs add_staff.php (the same code and the same answers) - both files must be in this folder.
 */
if (!is_file(__DIR__ . '/add_staff.php')) {
    require_once __DIR__ . '/../cors.php';
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["success" => false, "message" => "add_staff.php is missing in backend/staff/ - upload it next to staff.php"]);
    exit;
}
/* a POST here must say what to do; adding staff is add_staff.php */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $__in = json_decode((string)file_get_contents('php://input'), true);
    $__action = strtolower(trim((string)($_POST['action'] ?? (is_array($__in) ? ($__in['action'] ?? '') : ''))));
    if ($__action === '' || $__action === 'add' || $__action === 'add_staff') {
        require_once __DIR__ . '/../cors.php';
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(["success" => false, "message" => "Send action: attendance, attendance_all, pay_salary, advance, update or remove. To add staff use add_staff.php"]);
        exit;
    }
}
require __DIR__ . '/add_staff.php';

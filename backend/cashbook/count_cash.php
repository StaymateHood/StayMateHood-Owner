<?php
/**
 * owner.urneststay.in/backend/cashbook/count_cash.php          Header: Authorization: Bearer <owner jwt>
 * -----------------------------------------------------------------------------------------------------
 * Cash book -> "Count cash now" pop-up. Uses cashbook.php (same file, same numbers) - upload both.
 *
 * GET  ?property_id=242
 *   { success, property_id, manager { staff_id, name } | null, should_have, today, last_count {...} | null }
 *
 * POST form-data   "Save count"
 *   property_id, counted (the cash counted), note (optional)
 *   -> { success, property_id, count { count_id, counted_at, expected, counted, difference, note }, should_have }
 *      difference = counted - expected (0 = matched). From now on the cash box starts from the counted amount.
 */
$CB_FORCE_ACTION = 'count';
require __DIR__ . '/cashbook.php';

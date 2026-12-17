<?php
/**
 * owner.urneststay.in/backend/cashbook/record_handover.php          Header: Authorization: Bearer <owner jwt>
 * ----------------------------------------------------------------------------------------------------------
 * Cash book -> "Record handover" pop-up. Uses cashbook.php (same file, same numbers) - upload both.
 *
 * GET  ?property_id=242
 *   { success, property_id, manager { staff_id, name } | null, should_have, today, last_count {...} | null }
 *
 * POST form-data   "Save"
 *   property_id, amount, given_to (me | bank deposit), date (YYYY-MM-DD or DD-MM-YYYY, default today), note (optional)
 *   -> { success, property_id, handover { handover_id, amount, given_to (owner | bank), date, note }, should_have }
 */
$CB_FORCE_ACTION = 'handover';
require __DIR__ . '/cashbook.php';

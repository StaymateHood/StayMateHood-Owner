<?php
/**
 * payments/rent_history_helper.php
 * --------------------------------
 * "A rent change applies from the next month" (Option A).
 *
 * When the owner changes a tenant's rent (Edit Tenant, or a room's sharing type), the months the
 * tenant has already paid keep the rent they were paid at; the new rent starts from the first month
 * that still has something to pay (or the next month when the current one is fully paid).
 *
 * The dates are kept in BOOKING_RENT_HISTORY (booking_id, effective_from, rent). The table is
 * created on first use (CREATE TABLE IF NOT EXISTS) - nothing to run by hand. A booking with no
 * rows there behaves exactly as before.
 *
 * Used by get_pending_months() (three copies: dashboard.php, dashboard_chart.php,
 * payments/pending_months_helper.php) and by the edit APIs that change a rent.
 */

if (!function_exists('rentHistoryEnsureTable')) {

    /* Call this BEFORE begin_transaction() - CREATE TABLE ends an open transaction in MySQL. */
    function rentHistoryEnsureTable($conn)
    {
        static $done = false;
        if ($done) return true;
        try {
            $conn->query("
                CREATE TABLE IF NOT EXISTS BOOKING_RENT_HISTORY (
                    id             INT AUTO_INCREMENT PRIMARY KEY,
                    booking_id     INT NOT NULL,
                    effective_from DATE NOT NULL,
                    rent           DECIMAL(10,2) NOT NULL,
                    created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_booking_from (booking_id, effective_from)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $done = true;
            return true;
        } catch (\Throwable $e) {
            error_log('rentHistoryEnsureTable: ' . $e->getMessage());
            return false;
        }
    }

    /* [['d' => 'YYYY-MM-DD', 'r' => rent], ...] oldest first; [] when none (or the table is missing). */
    function rentHistoryLoad($conn, $booking_id)
    {
        try {
            $st = $conn->prepare("SELECT effective_from, rent FROM BOOKING_RENT_HISTORY WHERE booking_id = ? ORDER BY effective_from ASC, id ASC");
            if (!$st) return [];
            $st->bind_param("i", $booking_id);
            $st->execute();
            $res = $st->get_result();
            $out = [];
            while ($r = $res->fetch_assoc()) { $out[] = ['d' => $r['effective_from'], 'r' => (float)$r['rent']]; }
            $st->close();
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /* The rent that applies to the period starting on $periodStart. */
    function rentForPeriod($hist, $periodStart, $default)
    {
        $rent = (float)$default;
        foreach ($hist as $h) {
            if ($h['d'] <= $periodStart) $rent = $h['r']; else break;
        }
        return $rent;
    }

    /**
     * Call when a booking's rent is changed from $old_rent to $new_rent (before or after the
     * BOOKINGS update - it only reads payments). Never throws; returns the date the new rent
     * starts from, or null when nothing was recorded.
     * Needs get_pending_months() (include payments/pending_months_helper.php first).
     */
    function recordRentChange($conn, $booking_id, $old_rent, $new_rent)
    {
        try {
            $booking_id = (int)$booking_id; $old_rent = (float)$old_rent; $new_rent = (float)$new_rent;
            if ($booking_id <= 0 || abs($old_rent - $new_rent) < 0.001) return null;
            if (!function_exists('get_pending_months') || !rentHistoryEnsureTable($conn)) return null;

            $st = $conn->prepare("SELECT IFNULL(security_deposit,0) AS dep, start_date FROM BOOKINGS WHERE booking_id = ? LIMIT 1");
            $st->bind_param("i", $booking_id);
            $st->execute();
            $b = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$b) return null;

            // Months as they stand BEFORE the change: the new rent starts at the first month that
            // still has something to pay; if every month is paid, at the month after the last one.
            $months = get_pending_months($conn, $booking_id, $old_rent, (float)$b['dep'], $b['start_date']);
            $effective = null;
            foreach ($months as $m) {
                if ((float)$m['pending'] > 0.001) { $effective = $m['period_start']; break; }
            }
            if ($effective === null) {
                if (!empty($months)) {
                    $last = end($months);
                    $effective = date('Y-m-d', strtotime($last['period_end'] . ' +1 day'));
                } else {
                    $effective = date('Y-m-d');
                }
            }

            $hist = rentHistoryLoad($conn, $booking_id);
            if (empty($hist)) {
                // first change for this booking: remember the rent that applied until now
                $ins = $conn->prepare("INSERT INTO BOOKING_RENT_HISTORY (booking_id, effective_from, rent) VALUES (?, '2000-01-01', ?)");
                $ins->bind_param("id", $booking_id, $old_rent);
                $ins->execute();
                $ins->close();
            }
            // a later edit replaces any change that was due to start on/after this date
            $del = $conn->prepare("DELETE FROM BOOKING_RENT_HISTORY WHERE booking_id = ? AND effective_from >= ?");
            $del->bind_param("is", $booking_id, $effective);
            $del->execute();
            $del->close();

            $ins = $conn->prepare("INSERT INTO BOOKING_RENT_HISTORY (booking_id, effective_from, rent) VALUES (?, ?, ?)");
            $ins->bind_param("isd", $booking_id, $effective, $new_rent);
            $ins->execute();
            $ins->close();
            return $effective;
        } catch (\Throwable $e) {
            error_log('recordRentChange: ' . $e->getMessage());
            return null;
        }
    }
}

<?php
/**
 * Month-wise pending logic, shared by payments/record_payment_monthwise.php.
 * This is the SAME function that dashboard/dashboard_chart.php and
 * dashboard/dashboard.php use to work out Amount Pending (copied so all of them
 * agree). If that logic ever changes, change it here too.
 */
if (is_file(__DIR__ . '/rent_history_helper.php')) { require_once __DIR__ . '/rent_history_helper.php'; }
if (!function_exists('get_pending_months')) {
function get_pending_months($conn, $booking_id, $rent_per_month, $security_deposit, $joined_date)
{
    $today      = new DateTime('today');
    $joined     = $joined_date ? new DateTime($joined_date) : clone $today;
    $joinDay    = (int)$joined->format('j');

    $stmt = $conn->prepare("
        SELECT IFNULL(SUM(amount), 0) AS paid
        FROM PAYMENTS
        WHERE booking_id = ? AND payment_status = 'Completed'
    ");
    $stmt->bind_param("i", $booking_id);
    $stmt->execute();
    $paidLifetime = (float)$stmt->get_result()->fetch_assoc()['paid'];
    $stmt->close();

    // Periods run from the JOIN DAY, not the calendar month: joined Aug 5 ->
    // period 1 = 5 Aug - 4 Sep, period 2 = 5 Sep - 4 Oct, period 3 = 5 Oct -
    // 4 Nov. A period counts once its start date has arrived and stays
    // Pending until paid (rent paid is applied oldest-first).
    $pool   = max(0.0, $paidLifetime - $security_deposit);
    $months = [];

    // Periods the owner marked "Fully Paid" (toggle -> BOOKING_RENT_CYCLE.
    // is_discounted = 1): whatever is still short in that period is waived,
    // so it is not pending.
    $discStarts = [];
    $dStmt = $conn->prepare("SELECT DATE(start_date) FROM BOOKING_RENT_CYCLE WHERE booking_id = ? AND is_discounted = 1");
    $dStmt->bind_param("i", $booking_id);
    $dStmt->execute();
    $dStmt->bind_result($dStart);
    while ($dStmt->fetch()) { $discStarts[] = $dStart; }
    $dStmt->close();

    // A month whose rent cycle is already fully PAID keeps the rent it was billed
    // and settled at. A later rent change (room sharing changed, owner edits the
    // rent) applies only to months that are still open, so it can never re-bill a
    // completed month. cycle start date => the cycle's room_rent.
    $settledRent = [];
    // $settledProof = rent money really recorded against that cycle (its own payments minus the
    // deposit part). A cycle marked Paid whose own payments do not add up to its rent is not trusted.
    $settledProof = [];
    $sStmt = $conn->prepare("SELECT DATE(c.start_date), c.room_rent,
        IFNULL((SELECT SUM(p.amount) FROM PAYMENTS p WHERE p.cycle_id = c.cycle_id AND p.payment_status = 'Completed'), 0) - IFNULL(c.security_amount, 0)
        FROM BOOKING_RENT_CYCLE c WHERE c.booking_id = ? AND c.rent_status = 'Paid' AND IFNULL(c.is_discounted, 0) = 0 AND c.room_rent > 0");
    $sStmt->bind_param("i", $booking_id);
    $sStmt->execute();
    $sStmt->bind_result($sStart, $sRent, $sProof);
    while ($sStmt->fetch()) { $settledRent[$sStart] = (float)$sRent; $settledProof[$sStart] = (float)$sProof; }
    $sStmt->close();

    // The bill is the truth: a period the owner marked "Fully Paid" (toggle) is charged at the rent on THAT bill
    // (e.g. a room change made the bill 8,500 while the old rent was 6,500), not at a rent worked out from other
    // payments. cycle start date => the bill's room_rent.
    $billedRent = [];
    $billedPaid = [];   // rent money really paid on that toggled bill (paid minus the deposit taken on it)
    $bStmt = $conn->prepare("SELECT DATE(start_date), room_rent, GREATEST(IFNULL(paid_amount, 0) - IFNULL(security_amount, 0), 0) FROM BOOKING_RENT_CYCLE
        WHERE booking_id = ? AND IFNULL(is_discounted, 0) = 1 AND room_rent > 0 AND rent_status <> 'Cancelled'");
    if ($bStmt) {
        $bStmt->bind_param("i", $booking_id);
        $bStmt->execute();
        $bStmt->bind_result($bStart, $bRent, $bPaid);
        while ($bStmt->fetch()) { $billedRent[$bStart] = (float)$bRent; $billedPaid[$bStart] = (float)$bPaid; }
        $bStmt->close();
    }

    // rent changes ("applies from the next month"): [] for a booking that never had one
    $rentHist = function_exists('rentHistoryLoad') ? rentHistoryLoad($conn, $booking_id) : [];

    // A rent edit applies from the first month NOT already covered at the old rent. The old rent is the
    // rent of the tenant's latest Paid bill whose own payments prove it. This needs no stored history,
    // so it also covers edits made before the history existed. (An explicit history, when present, wins.)
    $baseRent = 0.0;
    if (!$rentHist) {
        ksort($settledRent);
        foreach ($settledRent as $bcs => $bcr) { if (($settledProof[$bcs] ?? 0) + 0.001 >= (float)$bcr) $baseRent = (float)$bcr; }
    }
    // A bill the owner marked "Fully Paid" (toggle) also proves the old rent, when the payments recorded against that
    // bill really cover its rent (the toggle only waived what was still short). Without this, a tenant whose paid month
    // was toggled has no "old rent" to protect, and a later rent edit would be added to that already paid month.
    if (!$rentHist) {
        $baseCand = [];
        foreach ($settledRent as $bcs => $bcr) { if (($settledProof[$bcs] ?? 0) + 0.001 >= (float)$bcr) $baseCand[$bcs] = (float)$bcr; }
        $tq = $conn->prepare("SELECT DATE(c.start_date), c.room_rent,
            IFNULL((SELECT SUM(p.amount) FROM PAYMENTS p WHERE p.cycle_id = c.cycle_id AND p.payment_status = 'Completed'), 0) - IFNULL(c.security_amount, 0)
            FROM BOOKING_RENT_CYCLE c WHERE c.booking_id = ? AND c.rent_status = 'Paid' AND IFNULL(c.is_discounted, 0) = 1 AND c.room_rent > 0");
        if ($tq) {
            $tq->bind_param("i", $booking_id);
            $tq->execute();
            $tq->bind_result($tStart, $tRent, $tProof);
            while ($tq->fetch()) { if (abs((float)$tProof - (float)$tRent) <= 0.001) $baseCand[$tStart] = (float)$tRent; }
            $tq->close();
        }
        if ($baseCand) { ksort($baseCand); $baseRent = (float)end($baseCand); }
    }
    $useBase = ($baseRent > 0 && abs($baseRent - (float)$rent_per_month) > 0.001);

    $base   = new DateTime($joined->format('Y-m-01'));
    // Start date of period #n (0-based): join day in month (join month + n),
    // capped to that month's length (joined 31st -> 30th/28th in short months).
    $startOf = function ($n) use ($base, $joinDay) {
        $m   = (clone $base)->modify('+' . $n . ' month');
        $dim = (int)$m->format('t');
        return new DateTime($m->format('Y-m-') . str_pad((string)min($joinDay, $dim), 2, '0', STR_PAD_LEFT));
    };

    // First period to count = the period that contains the date the tenant
    // was ADDED to the app (or the join date, if that is later). Tenants who
    // were already staying for months before the app owe nothing earlier;
    // the cycle/payment recorded when they were added belongs to this first
    // counted period.
    $cStmt = $conn->prepare("SELECT DATE(created_at) FROM BOOKINGS WHERE booking_id = ? LIMIT 1");
    $cStmt->bind_param("i", $booking_id);
    $cStmt->execute();
    $cStmt->bind_result($createdDate);
    $cStmt->fetch();
    $cStmt->close();
    $anchor = max($joined->format('Y-m-d'), $createdDate ?: $joined->format('Y-m-d'));
    $n0 = 0;
    while ($n0 < 240 && $startOf($n0 + 1)->format('Y-m-d') <= $anchor) { $n0++; }
    $firstStart = $startOf($n0)->format('Y-m-d');

    // A rent change never reaches back into months that were already paid. Money paid BEFORE the change was saved
    // closes those months at the rent that applied then; the new rent starts from the first month that money did
    // not cover. (So a wrong start date saved for a change - or one saved before this rule - corrects itself here.)
    if ($rentHist) {
        $hRows = [];
        try {
            $hq = $conn->prepare("SELECT effective_from, rent, created_at FROM BOOKING_RENT_HISTORY WHERE booking_id = ? ORDER BY effective_from ASC, id ASC");
            if ($hq) {
                $hq->bind_param("i", $booking_id);
                $hq->execute();
                $hr = $hq->get_result();
                while ($hrow = $hr->fetch_assoc()) { $hRows[] = $hrow; }
                $hq->close();
            }
        } catch (\Throwable $e) { $hRows = []; }

        if ($hRows && count($hRows) === count($rentHist)) {
            // The history's first row is "the rent until the first change". If a bill that is proven paid (its own payments
            // cover it, "Fully Paid" toggle included) was billed at a different rent before that first change, the bill is
            // what was really paid - trust it over the saved starting rent (that one is wrong when an earlier edit was
            // made before rent changes were recorded).
            if (count($hRows) > 1 && $hRows[0]['effective_from'] <= '2000-01-01') {
                $proven = [];
                foreach ($settledRent as $pcs => $pcr) { if (abs(($settledProof[$pcs] ?? 0) - (float)$pcr) <= 0.001) $proven[$pcs] = (float)$pcr; }   // exactly paid only
                $pq = $conn->prepare("SELECT DATE(c.start_date), c.room_rent,
                    IFNULL((SELECT SUM(p.amount) FROM PAYMENTS p WHERE p.cycle_id = c.cycle_id AND p.payment_status = 'Completed'), 0) - IFNULL(c.security_amount, 0)
                    FROM BOOKING_RENT_CYCLE c WHERE c.booking_id = ? AND c.rent_status = 'Paid' AND IFNULL(c.is_discounted, 0) = 1 AND c.room_rent > 0");
                if ($pq) {
                    $pq->bind_param("i", $booking_id);
                    $pq->execute();
                    $pq->bind_result($pStartD, $pRentD, $pProofD);
                    while ($pq->fetch()) { if (abs((float)$pProofD - (float)$pRentD) <= 0.001) $proven[$pStartD] = (float)$pRentD; }
                    $pq->close();
                }
                ksort($proven);
                $firstChange = $hRows[1]['effective_from'];
                $provenBefore = null;
                foreach ($proven as $pcs => $pcr) {
                    // which of the tenant's periods is this bill for: the one that STARTS in the bill's calendar month
                    $pcMonth = substr($pcs, 0, 7); $pcPeriod = $pcs;
                    for ($pn = 0; $pn < 240; $pn++) {
                        $ps2 = $startOf($pn);
                        if ($ps2->format('Y-m') === $pcMonth) { $pcPeriod = $ps2->format('Y-m-d'); break; }
                        if ($ps2->format('Y-m') > $pcMonth) break;
                    }
                    if ($pcPeriod < $firstChange) $provenBefore = $pcr;
                }
                if ($provenBefore !== null && abs($provenBefore - (float)$hRows[0]['rent']) > 0.001) { $hRows[0]['rent'] = $provenBefore; }
            }
            $adjHist = [];
            foreach ($hRows as $hi => $h) {
                $eff = $h['effective_from'];
                if ($hi > 0 && !empty($h['created_at']) && $eff > '2000-01-01' && $adjHist) {
                    $pb = $conn->prepare("SELECT IFNULL(SUM(amount), 0) FROM PAYMENTS WHERE booking_id = ? AND payment_status = 'Completed' AND IFNULL(created_at, payment_date) < ?");
                    $paidBefore = 0.0;
                    if ($pb) {
                        $pb->bind_param("is", $booking_id, $h['created_at']);
                        $pb->execute();
                        $pb->bind_result($paidBefore);
                        $pb->fetch();
                        $pb->close();
                    }
                    $poolB = max(0.0, (float)$paidBefore - (float)$security_deposit);
                    $lastCovered = null;
                    for ($cn = $n0; $cn < 240; $cn++) {
                        $cs   = $startOf($cn)->format('Y-m-d');
                        $cost = rentForPeriod($adjHist, $cs, (float)$rent_per_month);   // the rent in force before this change
                        if ($poolB + 0.001 >= $cost && $cost > 0) { $poolB -= $cost; $lastCovered = $cn; } else { break; }
                    }
                    if ($lastCovered !== null && $eff <= $startOf($lastCovered)->format('Y-m-d')) {
                        $eff = $startOf($lastCovered + 1)->format('Y-m-d');   // first month the earlier payments did not cover
                    }
                }
                $adjHist[] = ['d' => $eff, 'r' => (float)$h['rent']];
                usort($adjHist, function ($a, $b) { return strcmp($a['d'], $b['d']); });
            }
            $rentHist = $adjHist;
        }
    }

    // A fully paid-up tenant becomes due for their NEXT period at the start of
    // the calendar month that period falls in (so in October, someone who paid
    // September is Pending for October). A tenant who still owes something is
    // not stacked with an extra period.
    $endOfMonth  = new DateTime('last day of this month');
    $owedSoFar   = 0.0;
    for ($n = $n0; $n < 240; $n++) {
        $pStart = $startOf($n);
        // Like a card statement: on the 1st of every month the bills that fall in that month are generated, so a
        // period starting later this month is already pending - even when an older bill is still unpaid.
        // Its due date is still the tenant's join day (due_date).
        if ($pStart > $today && $pStart > $endOfMonth) break;
        $pEnd    = $startOf($n + 1)->modify('-1 day');
        // rent for this period: the settled cycle's rent if the period was already
        // paid, otherwise the current monthly rent
        $periodRent = (float)$rent_per_month;
        // a rent change recorded for this booking applies from its start date onwards (see
        // payments/rent_history_helper.php); bookings with no history behave as before
        if ($rentHist) { $periodRent = rentForPeriod($rentHist, $pStart->format('Y-m-d'), (float)$rent_per_month); }
        elseif ($useBase) {
            // still covered by the money paid at the old rent -> keep the old rent; the first month that is not
            // covered is where the new rent starts
            // money already paid covers the NEW rent -> the tenant paid this period at the new rent (e.g. a room / sharing
            // change collected at the new price): charge it at the new rent, so that payment is not left over as a credit
            if ($pool + 0.001 >= (float)$rent_per_month) { $periodRent = (float)$rent_per_month; }
            elseif ($pool + 0.001 >= $baseRent) { $periodRent = $baseRent; } else { $useBase = false; }
        }
        $preRent = $periodRent;   // the rent that applies to this month before a settled bill is looked at
        foreach ($settledRent as $cs => $cr) {   // a month already settled by its own Paid bill keeps that bill's rent, whatever the history says
            // a bill belongs to the period that STARTS in the bill's calendar month (a bill dated the 1st is the month's bill, even
            // when the tenant's period runs from the 8th - it must not be pushed into the previous period)
            $cin = (substr($cs, 0, 7) === $pStart->format('Y-m'));
            $cob = ($n === $n0 && $cs < $firstStart);
            // only when the money actually paid covers that settled rent (a cycle marked
            // Paid without the payments behind it is not trusted)
            if ($cin || $cob) {
                if ($pool + 0.001 >= (float)$cr && ($settledProof[$cs] ?? 0) + 0.001 >= (float)$cr) {
                    $periodRent = (float)$cr;
                    // the money recorded against this bill already covers the CURRENT rent (higher than the billed one): it was paid at the current rent
                    if ((float)$rent_per_month > (float)$cr + 0.001 && ($settledProof[$cs] ?? 0) + 0.001 >= (float)$rent_per_month && $pool + 0.001 >= (float)$rent_per_month) { $periodRent = (float)$rent_per_month; }
                    // the bill is lower than the rent that applied to this month (an old / stale bill price) but the money recorded
                    // against it covers that rent: the month was paid at that rent - do not leave the difference as a credit
                    elseif ((float)$preRent > (float)$cr + 0.001 && ($settledProof[$cs] ?? 0) + 0.001 >= (float)$preRent && $pool + 0.001 >= (float)$preRent) { $periodRent = (float)$preRent; }
                }
                break;
            }
        }
        $billCap = null;   // a Fully Paid month takes from the money only what was really paid on its bill; the rest is waived and the
                            // money left over goes to the next months (rent 6,500, paid 3,000 + toggle -> the next month still needs 6,500)
        foreach ($billedRent as $bs => $br) {   // the bill the owner settled for this period decides its rent
            if ($bs >= $pStart->format('Y-m-d') && $bs <= $pEnd->format('Y-m-d')) {
                $periodRent = (float)$br;
                if (($billedPaid[$bs] ?? 0) > 0.001) { $billCap = min((float)$br, (float)$billedPaid[$bs]); }
                break;
            }
        }
        $paidThis = min($pool, $billCap ?? $periodRent);
        $pool    -= $paidThis;
        $pending  = max(0.0, $periodRent - $paidThis);

        // Fully Paid toggle on a cycle that starts inside this period. A
        // toggled cycle dated before the first counted period (the cycle made
        // when an already-staying tenant was added) counts for the first one.
        $waived = 0.0;
        foreach ($discStarts as $ds) {
            $inPeriod = ($ds >= $pStart->format('Y-m-d') && $ds <= $pEnd->format('Y-m-d'));
            $onboard  = ($n === $n0 && $ds < $firstStart);
            if ($inPeriod || $onboard) {
                $waived  = $pending;
                $pending = 0.0;
                break;
            }
        }
        $owedSoFar += $pending;
        $months[] = [
            "month_no"     => $n - $n0 + 1,
            "month"        => $pStart->format('Y-m'),
            "label"        => $pStart->format('j M') . ' - ' . $pEnd->format('j M Y'),
            "period_start" => $pStart->format('Y-m-d'),
            "period_end"   => $pEnd->format('Y-m-d'),
            "due_date"     => $pStart->format('Y-m-d'),
            "rent"         => round($periodRent, 2),
            "paid"         => round($paidThis, 2),
            "pending"      => round($pending, 2),
            "waived"       => round($waived, 2),
            "status"       => $pending > 0 ? 'Pending' : 'Paid',
        ];
    }
    return $months;
}
}

<?php
/**
 * backend/payments/statement_helper.php - the bank statement part of "Verify payments" (loaded by upload_statement.php and
 * get_owner_payments.php; not an API itself).
 *
 * A statement is the bank's own export (CSV or Excel). Every bank names its columns differently, so the columns are found
 * by their header words:
 *   date         Date / Txn Date / Transaction Date / Value Date / Tran Date
 *   description  Narration / Description / Particulars / Remarks / Details
 *   reference    Ref / Reference / Chq / Cheque / UTR / Transaction ID
 *   money in     Credit / Deposit / Cr Amount      (or Amount + a Cr/Dr column, or "1,234.00 Cr")
 * Only money that CAME IN is kept. The 12-digit UPI reference (UTR / RRN) is taken from the reference or the narration
 * ("UPI/428149920013/GANESH K/okicici" -> 428149920013, payer GANESH K).
 * A credit already saved from an earlier upload is not saved twice (same date, amount, reference and narration).
 */
if (!function_exists('stEnsureTables')) {

    function stEnsureTables($conn)
    {
        static $done = false;
        if ($done) return;
        $conn->query("CREATE TABLE IF NOT EXISTS BANK_STATEMENTS (
            statement_id   INT AUTO_INCREMENT PRIMARY KEY,
            property_id    INT NOT NULL,
            owner_id       INT NOT NULL,
            bank_name      VARCHAR(80)  DEFAULT NULL,
            file_name      VARCHAR(255) DEFAULT NULL,
            rows_read      INT NOT NULL DEFAULT 0,
            credits        INT NOT NULL DEFAULT 0,
            new_credits    INT NOT NULL DEFAULT 0,
            statement_from DATETIME DEFAULT NULL,
            statement_to   DATETIME DEFAULT NULL,
            uploaded_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            KEY idx_prop (property_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("CREATE TABLE IF NOT EXISTS BANK_STATEMENT_CREDITS (
            credit_id    INT AUTO_INCREMENT PRIMARY KEY,
            statement_id INT NOT NULL,
            property_id  INT NOT NULL,
            txn_at       DATETIME DEFAULT NULL,
            description  VARCHAR(500) DEFAULT NULL,
            ref_no       VARCHAR(100) DEFAULT NULL,
            utr          VARCHAR(30)  DEFAULT NULL,
            payer        VARCHAR(120) DEFAULT NULL,
            amount       DECIMAL(12,2) NOT NULL,
            fingerprint  CHAR(40) NOT NULL,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_fp (property_id, fingerprint),
            KEY idx_utr (property_id, utr)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done = true;
    }

    /* "1,234.50", "₹1,234", "1234.00 Cr", "(500)" -> 1234.5 ; "" -> null */
    function stAmount($v)
    {
        $s = trim((string)$v);
        if ($s === '' || $s === '-') return null;
        $neg = (strpos($s, '(') !== false && strpos($s, ')') !== false) || preg_match('/^-/', $s);
        $s = preg_replace('/[^\d.]/', '', str_replace(',', '', $s));
        if ($s === '' || !is_numeric($s)) return null;
        return $neg ? -(float)$s : (float)$s;
    }

    /* the many date styles of bank exports -> "Y-m-d H:i:s" (or null) */
    function stDate($v)
    {
        $s = trim(preg_replace('/\s+/', ' ', (string)$v));
        if ($s === '') return null;
        if (is_numeric($s) && (float)$s > 20000 && (float)$s < 80000) {   // an Excel day number
            $ts = (int)round(((float)$s - 25569) * 86400);
            return gmdate('Y-m-d H:i:s', $ts);
        }
        $fmts = ['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y h:i:s A', 'd/m/Y h:i A', 'd/m/Y', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd-m-Y',
                 'd/m/y H:i:s', 'd/m/y', 'd-m-y', 'd.m.Y', 'd-M-Y', 'd-M-y', 'd M Y', 'd M y', 'd M Y H:i', 'd-M-Y H:i:s',
                 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'M d, Y', 'j M Y'];
        foreach ($fmts as $f) {
            $d = DateTime::createFromFormat('!' . $f, $s);
            if ($d && $d->format($f) === $s) return $d->format('Y-m-d H:i:s');
        }
        foreach ($fmts as $f) {   // looser: allow single-digit day / month
            $d = DateTime::createFromFormat('!' . $f, $s);
            if ($d && (int)$d->format('Y') > 2000) return $d->format('Y-m-d H:i:s');
        }
        $t = strtotime($s);
        return $t ? date('Y-m-d H:i:s', $t) : null;
    }

    /* the 12-digit UPI reference (UTR / RRN) from the reference column or the narration */
    function stUtr($ref, $desc)
    {
        foreach ([(string)$ref, (string)$desc] as $s) {
            if (preg_match('/(?<!\d)(\d{12})(?!\d)/', $s, $m)) return $m[1];
        }
        return null;
    }

    /* the payer's name from a UPI / IMPS narration: "UPI/428149920013/GANESH K/okicici" -> "GANESH K" */
    function stPayer($desc, $utr)
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('#[/|\\\\]#', (string)$desc)), 'strlen'));
        $i = $utr !== null ? array_search($utr, $parts, true) : false;
        $after  = $i !== false ? array_slice($parts, $i + 1) : array_slice($parts, 1);
        $before = $i !== false ? array_reverse(array_slice($parts, 1, max(0, $i - 1))) : [];
        $skip = '/^(UPI|IMPS|NEFT|RTGS|CR|DR|P2A|P2M|PAYMENT|PAY|TRANSFER|RENT|ROOM.*|TO|FROM|BY|SELF|OK[A-Z]*|YBL|PAYTM|AXL|IBL|APL|SBI|HDFC|ICICI|AXIS)$/i';
        $isName = function ($p) use ($skip) { return preg_match('/^[A-Za-z][A-Za-z .]{2,}$/', $p) && !preg_match($skip, $p); };
        // a name usually has a space ("GANESH K", "DILIP KUMAR"): prefer such a part, right after the UTR, else right before it
        foreach ([$after, $before] as $list) foreach ($list as $p) { if ($isName($p) && strpos(trim($p), ' ') !== false) return strtoupper(trim($p)); }
        foreach ([$after, $before] as $list) foreach ($list as $p) { if ($isName($p)) return strtoupper(trim($p)); }
        return null;
    }

    /* every row of the uploaded file, as arrays of text */
    function stReadRows($path, $ext)
    {
        $ext = strtolower($ext);
        if ($ext === 'csv' || $ext === 'txt') {
            $raw = file_get_contents($path);
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', (string)$raw);
            $first = strtok($raw, "\n");
            $delim = ',';
            foreach ([',', ';', "\t", '|'] as $d) { if (substr_count((string)$first, $d) > substr_count((string)$first, $delim)) $delim = $d; }
            $rows = [];
            $fh = fopen('php://memory', 'r+'); fwrite($fh, $raw); rewind($fh);
            while (($r = fgetcsv($fh, 0, $delim)) !== false) $rows[] = $r;
            fclose($fh);
            return $rows;
        }
        if (in_array($ext, ['xlsx', 'xls', 'ods'], true)) {
            if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) throw new Exception("Excel files cannot be read on this server - please upload the statement as CSV");
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            return $book->getActiveSheet()->toArray(null, true, true, false);   // formatted text, as the bank shows it
        }
        throw new Exception("Please upload the bank statement as CSV or Excel (.csv, .xlsx, .xls). PDF cannot be read reliably.");
    }

    /* find the header row and the columns, then the credits */
    function stParse(array $rows)
    {
        /* a word starting with "=" must be the WHOLE header ("=cr" finds "CR" / "Cr." but not "Description") */
        $find = function ($cells, array $words) {
            foreach ($words as $w) {
                $exact = ($w[0] === '=');
                $w = ltrim($w, '=');
                foreach ($cells as $i => $c) {
                    $c = strtolower(trim(preg_replace('/\s+/', ' ', (string)$c)));
                    $c2 = rtrim($c, '.: ');
                    if ($exact ? ($c2 === $w) : ($c === $w || strpos($c, $w) !== false)) return $i;
                }
            }
            return null;
        };
        $hdr = null; $col = [];
        foreach ($rows as $ri => $r) {
            if ($ri > 40) break;
            $d = $find($r, ['txn date', 'transaction date', 'tran date', 'posting date', '=date', 'value date', 'date']);
            $cr = $find($r, ['credit', 'deposit', 'cr amount', 'cr amt', '=cr', '=cr(inr)', '=cr (inr)']);
            $am = $find($r, ['amount', '=amt']);
            if ($d !== null && ($cr !== null || $am !== null)) {
                $hdr = $ri;
                $col = [
                    'date'   => $d,
                    'desc'   => $find($r, ['narration', 'description', 'particulars', 'remarks', 'details', 'transaction remarks']),
                    'ref'    => $find($r, ['utr', 'ref', 'chq', 'cheque', 'transaction id', 'tran id']),
                    'credit' => $cr,
                    'debit'  => $find($r, ['debit', 'withdrawal', 'dr amount', 'dr amt', '=dr', '=dr(inr)', '=dr (inr)']),
                    'amount' => $cr === null ? $am : null,
                    'type'   => $find($r, ['cr/dr', 'dr/cr', 'cr / dr', 'dr / cr', 'dr/ cr', 'cr /dr', '=type', 'txn type', 'transaction type', 'debit/credit', 'credit/debit']),
                ];
                break;
            }
        }
        if ($hdr === null) throw new Exception("Could not find the Date and Credit / Amount columns in this file - is it the bank's account statement?");

        $credits = []; $read = 0;
        for ($i = $hdr + 1; $i < count($rows); $i++) {
            $r = $rows[$i];
            $dt = stDate($r[$col['date']] ?? '');
            if ($dt === null) continue;   // opening balance / blank / footer lines
            $read++;
            $amt = null;
            if ($col['credit'] !== null) {
                $amt = stAmount($r[$col['credit']] ?? '');
            } elseif ($col['amount'] !== null) {
                $raw = (string)($r[$col['amount']] ?? '');
                $a = stAmount($raw);
                $type = strtolower((string)($col['type'] !== null ? ($r[$col['type']] ?? '') : ''));
                if ($a !== null) {
                    if ($type !== '')                        $amt = (strpos($type, 'cr') !== false || strpos($type, 'credit') !== false) ? abs($a) : null;
                    elseif (preg_match('/cr\b/i', $raw))     $amt = abs($a);
                    elseif (preg_match('/dr\b/i', $raw))     $amt = null;
                    else                                     $amt = $a > 0 ? $a : null;
                }
            }
            if ($amt === null || $amt <= 0) continue;   // money that went out
            $desc = trim((string)($col['desc'] !== null ? ($r[$col['desc']] ?? '') : ''));
            $ref  = trim((string)($col['ref'] !== null ? ($r[$col['ref']] ?? '') : ''));
            $utr  = stUtr($ref, $desc);
            $credits[] = ["txn_at" => $dt, "description" => mb_substr($desc, 0, 500), "ref_no" => mb_substr($ref, 0, 100),
                          "utr" => $utr, "payer" => stPayer($desc, $utr), "amount" => round($amt, 2)];
        }
        return ["rows_read" => $read, "credits" => $credits];
    }

    /* the latest uploaded statement of the PG (the "Statement" card), or null */
    function stLatest($conn, $property_id)
    {
        stEnsureTables($conn);
        $st = $conn->prepare("SELECT * FROM BANK_STATEMENTS WHERE property_id = ? ORDER BY statement_id DESC LIMIT 1");
        $st->bind_param("i", $property_id);
        $st->execute();
        $s = $st->get_result()->fetch_assoc();
        $st->close();
        return $s ?: null;
    }

    /* every saved credit of the PG, newest first */
    function stCredits($conn, $property_id, $sinceDays = 120)
    {
        stEnsureTables($conn);
        $since = date('Y-m-d', strtotime("-{$sinceDays} days"));
        $st = $conn->prepare("SELECT * FROM BANK_STATEMENT_CREDITS WHERE property_id = ? AND (txn_at IS NULL OR txn_at >= ?) ORDER BY txn_at DESC, credit_id DESC");
        $st->bind_param("is", $property_id, $since);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    }

    /* credits that are not rent: bank interest, refunds, cashback, reversals */
    function stLooksNotRent($desc)
    {
        return (bool)preg_match('/\b(int(erest)?\.?\s*(pd|paid|cr|credit)?|interest|cashback|reversal|refund|rev\b|charges|dividend|salary)\b/i', (string)$desc);
    }
}

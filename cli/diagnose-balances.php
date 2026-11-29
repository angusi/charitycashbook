<?php

declare(strict_types=1);

/**
 * Read-only diagnostic: explains each fund's balance, comparing the current calculation
 * with the one used before the November 2026 review fixes, and checks the ledger for
 * entries that would make the two differ.
 *
 * Usage: php cli/diagnose-balances.php [--charity=<id>]
 *
 * Makes no changes to the database.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use CharityCashbook\Charity\FinancialYear;
use CharityCashbook\Charity\FundService;
use CharityCashbook\Core\Database;

$config = require __DIR__ . '/../config/config.php';
$db = new Database($config['db']);

$charityFilter = null;
foreach ($argv as $arg) {
    if (preg_match('/^--charity=(\d+)$/', $arg, $m)) {
        $charityFilter = (int) $m[1];
    }
}

function money($value): string
{
    return number_format((float) $value, 2, '.', ',');
}

function line(string $text = ''): void
{
    echo $text . "\n";
}

$applied = array_column($db->query("SELECT migration FROM migrations WHERE migration LIKE '2026_11_25%' ORDER BY migration"), 'migration');
line('Review-fix migrations applied: ' . count($applied) . ' of 6');
foreach ($applied as $m) {
    line("  $m");
}
line();

$charities = $charityFilter
    ? $db->query("SELECT * FROM charities WHERE id = ?", [$charityFilter])
    : $db->query("SELECT * FROM charities ORDER BY id");

$fundService = new FundService($db);
$today = date('Y-m-d');

foreach ($charities as $charity) {
    $cid = (int) $charity['id'];
    $yearStart = FinancialYear::currentStart($charity);
    line(str_repeat('=', 78));
    line("Charity #$cid {$charity['name']}");
    line("Year end {$charity['year_end_day']}/{$charity['year_end_month']}; current financial year starts $yearStart");
    $range = $db->queryOne("SELECT MIN(transaction_date) a, MAX(transaction_date) b, COUNT(*) n FROM transactions WHERE charity_id = ? AND is_deleted = FALSE", [$cid]);
    line("Transactions: {$range['n']} from {$range['a']} to {$range['b']}");
    line();

    $newTotal = 0.0;
    $oldTotal = 0.0;

    foreach ($fundService->getAll($cid, false) as $fund) {
        $fid = (int) $fund['id'];
        $opening = (float) ($fund['opening_balance'] ?? 0);
        $openingDate = $fund['opening_balance_date'] ?? null;

        $new = $fundService->calculateForFund($fund);

        // The calculation used before the review fixes
        $oldParams = [$fid];
        $oldDateRule = '';
        if (!empty($openingDate) && $opening != 0) {
            $oldDateRule = ' AND t.transaction_date > ?';
            $oldParams[] = $openingDate;
        }
        $old = $db->queryOne(
            "SELECT
                COALESCE(SUM(CASE WHEN t.transaction_type = 'receipt' THEN ABS(tfe.amount) ELSE 0 END), 0) r,
                COALESCE(SUM(CASE WHEN t.transaction_type = 'payment' THEN ABS(tfe.amount) ELSE 0 END), 0) p,
                COALESCE(SUM(CASE WHEN t.transaction_type = 'transfer' THEN tfe.amount ELSE 0 END), 0) tr
             FROM transaction_fund_entries tfe JOIN transactions t ON t.id = tfe.transaction_id
             WHERE tfe.fund_id = ? AND t.is_deleted = FALSE$oldDateRule",
            $oldParams
        );
        $oldBalance = $opening + $old['r'] - $old['p'] + $old['tr'];

        // Entries the new opening-date rule leaves out
        $excluded = ['n' => 0, 's' => 0];
        if (!empty($openingDate)) {
            $excluded = $db->queryOne(
                "SELECT COUNT(*) n, COALESCE(SUM(tfe.amount), 0) s FROM transaction_fund_entries tfe JOIN transactions t ON t.id = tfe.transaction_id
                 WHERE tfe.fund_id = ? AND t.is_deleted = FALSE AND t.transaction_date <= ?",
                [$fid, $openingDate]
            );
        }

        // Entries whose sign does not match the transaction type
        $signs = $db->queryOne(
            "SELECT
                SUM(t.transaction_type = 'receipt' AND tfe.amount < 0) neg_receipts,
                COALESCE(SUM(CASE WHEN t.transaction_type = 'receipt' AND tfe.amount < 0 THEN tfe.amount END), 0) neg_receipts_sum,
                SUM(t.transaction_type = 'payment' AND tfe.amount > 0) pos_payments,
                COALESCE(SUM(CASE WHEN t.transaction_type = 'payment' AND tfe.amount > 0 THEN tfe.amount END), 0) pos_payments_sum,
                SUM(t.charity_id <> ?) other_charity
             FROM transaction_fund_entries tfe JOIN transactions t ON t.id = tfe.transaction_id
             WHERE tfe.fund_id = ? AND t.is_deleted = FALSE",
            [$cid, $fid]
        );

        $active = $fund['is_active'] ? 'active' : 'INACTIVE';
        line(sprintf('Fund #%d %s (%s, %s)', $fid, $fund['name'], $fund['fund_type'] ?: '(blank type)', $active));
        line(sprintf('  opening %s as at %s', money($opening), $openingDate ?: '(no date)'));
        line(sprintf('  NOW:    receipts %s  payments %s  transfers in %s out %s  => balance %s',
            money($new['receipts']), money($new['payments']), money($new['transfers_in']), money($new['transfers_out']), money($new['balance'])));
        line(sprintf('  BEFORE: receipts %s  payments %s  transfers net %s  => balance %s%s',
            money($old['r']), money($old['p']), money($old['tr']), money($oldBalance), $fund['is_active'] ? '' : ' (was hidden: inactive)'));
        if ((int) $excluded['n'] > 0) {
            line(sprintf('  ! %d entries dated on/before the opening date (net %s) are now excluded', $excluded['n'], money($excluded['s'])));
        }
        if ((int) $signs['neg_receipts'] > 0) {
            line(sprintf('  ! %d receipt entries are stored negative (sum %s)', $signs['neg_receipts'], money($signs['neg_receipts_sum'])));
        }
        if ((int) $signs['pos_payments'] > 0) {
            line(sprintf('  ! %d payment entries are stored positive (sum %s)', $signs['pos_payments'], money($signs['pos_payments_sum'])));
        }
        if ((int) $signs['other_charity'] > 0) {
            line(sprintf('  ! %d entries belong to another charity\'s transactions', $signs['other_charity']));
        }

        $newTotal += (float) $new['balance'];
        if ($fund['is_active']) {
            $oldTotal += $oldBalance;
        }
    }

    line();
    line('Total of fund balances NOW (incl. inactive funds): ' . money($newTotal));
    line('Total of fund balances BEFORE (active funds only): ' . money($oldTotal));
    line();

    // Cash books: transactions on the opening date used to count, now they do not
    $books = $db->query("SELECT * FROM cash_books WHERE charity_id = ? ORDER BY id", [$cid]);
    foreach ($books as $book) {
        $sum = fn(string $op) => (float) $db->queryValue(
            "SELECT COALESCE(SUM(tce.amount), 0) FROM transaction_cashbook_entries tce JOIN transactions t ON t.id = tce.transaction_id
             WHERE tce.cash_book_id = ? AND t.is_deleted = FALSE AND t.transaction_date $op ?",
            [$book['id'], $book['opening_balance_date']]
        );
        $onDay = $db->queryOne(
            "SELECT COUNT(*) n, COALESCE(SUM(tce.amount), 0) s FROM transaction_cashbook_entries tce JOIN transactions t ON t.id = tce.transaction_id
             WHERE tce.cash_book_id = ? AND t.is_deleted = FALSE AND t.transaction_date = ?",
            [$book['id'], $book['opening_balance_date']]
        );
        $opening = (float) $book['opening_balance'];
        $active = !empty($book['is_active']) ? 'active' : 'INACTIVE';
        line(sprintf('Cash book #%d %s (%s)', $book['id'], $book['name'], $active));
        line(sprintf('  opening %s as at %s', money($opening), $book['opening_balance_date']));
        line(sprintf('  NOW balance %s   BEFORE balance %s', money($opening + $sum('>')), money($opening + $sum('>='))));
        if ((int) $onDay['n'] > 0) {
            line(sprintf('  ! %d entries dated ON the opening date (net %s) are now excluded', $onDay['n'], money($onDay['s'])));
        }
        $before = $sum('<');
        if (abs($before) >= 0.005) {
            line(sprintf('  ! entries dated BEFORE the opening date (net %s) were never counted', money($before)));
        }
    }
    if ($books) {
        line();
    }

    // Transactions the fund balances cannot see
    $noFund = $db->queryOne(
        "SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN transaction_type = 'receipt' THEN amount ELSE -amount END), 0) s
         FROM transactions t WHERE charity_id = ? AND is_deleted = FALSE AND transaction_type IN ('receipt', 'payment')
         AND NOT EXISTS (SELECT 1 FROM transaction_fund_entries tfe WHERE tfe.transaction_id = t.id)",
        [$cid]
    );
    line(sprintf('Receipts/payments with no fund entries: %d (net %s)', $noFund['n'], money($noFund['s'])));

    $mismatch = $db->query(
        "SELECT t.id, t.transaction_date, t.transaction_type, t.amount, COALESCE(SUM(tfe.amount), 0) fund_sum
         FROM transactions t JOIN transaction_fund_entries tfe ON tfe.transaction_id = t.id
         WHERE t.charity_id = ? AND t.is_deleted = FALSE AND t.transaction_type IN ('receipt', 'payment')
         GROUP BY t.id, t.transaction_date, t.transaction_type, t.amount
         HAVING ABS(ABS(fund_sum) - ABS(t.amount)) >= 0.005
            OR (t.transaction_type = 'receipt' AND fund_sum < 0)
            OR (t.transaction_type = 'payment' AND fund_sum > 0)
         ORDER BY t.transaction_date LIMIT 20",
        [$cid]
    );
    line('Receipts/payments whose fund entries do not match the amount or sign: ' . count($mismatch) . (count($mismatch) === 20 ? '+' : ''));
    foreach ($mismatch as $m) {
        line(sprintf('  #%d %s %s amount %s, fund entries %s', $m['id'], $m['transaction_date'], $m['transaction_type'], money($m['amount']), money($m['fund_sum'])));
    }

    $transfers = $db->query(
        "SELECT t.id, t.transaction_date, t.amount, COALESCE(SUM(tfe.amount), 0) s FROM transactions t
         JOIN transaction_fund_entries tfe ON tfe.transaction_id = t.id
         WHERE t.charity_id = ? AND t.is_deleted = FALSE AND t.transaction_type = 'transfer'
         GROUP BY t.id, t.transaction_date, t.amount HAVING ABS(s) >= 0.005 LIMIT 20",
        [$cid]
    );
    line('Transfers whose fund entries do not net to zero: ' . count($transfers));
    foreach ($transfers as $m) {
        line(sprintf('  #%d %s amount %s, fund entries net %s', $m['id'], $m['transaction_date'], money($m['amount']), money($m['s'])));
    }

    // Year to date, straight from the transactions table
    $ytd = $db->queryOne(
        "SELECT COALESCE(SUM(CASE WHEN transaction_type = 'receipt' THEN amount END), 0) r,
                COALESCE(SUM(CASE WHEN transaction_type = 'payment' THEN amount END), 0) p
         FROM transactions WHERE charity_id = ? AND is_deleted = FALSE AND transaction_date BETWEEN ? AND ?",
        [$cid, $yearStart, $today]
    );
    $all = $db->queryOne(
        "SELECT COALESCE(SUM(CASE WHEN transaction_type = 'receipt' THEN amount END), 0) r,
                COALESCE(SUM(CASE WHEN transaction_type = 'payment' THEN amount END), 0) p
         FROM transactions WHERE charity_id = ? AND is_deleted = FALSE",
        [$cid]
    );
    line(sprintf('Year to date (%s to %s) from transaction amounts: receipts %s, payments %s', $yearStart, $today, money($ytd['r']), money($ytd['p'])));
    line(sprintf('All time from transaction amounts: receipts %s, payments %s', money($all['r']), money($all['p'])));
    line();
}

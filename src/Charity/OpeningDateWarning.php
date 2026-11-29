<?php

declare(strict_types=1);

namespace CharityCashbook\Charity;

use CharityCashbook\Core\DatabaseInterface;
use CharityCashbook\Core\Money;

/**
 * Warns about transactions that a fund's or cash book's opening-balance date leaves out.
 *
 * The opening balance is the position at the close of its date, so transactions dated
 * on or before it are treated as already included in it and are not counted. That is
 * right when the opening balance really does include them, and silently wrong when it
 * does not (for example a new fund with a £0 opening balance whose first receipt is on
 * its opening date). Either way the user should be told, with the fix for each case.
 */
final class OpeningDateWarning
{
    /**
     * Fund entries dated on or before each fund's opening-balance date.
     *
     * @return array<int, array{count: int, net: string, first_date: string}> keyed by fund id
     */
    public static function fundExclusions(DatabaseInterface $db, int $charityId, ?int $fundId = null): array
    {
        return self::exclusions($db, 'funds', 'transaction_fund_entries', 'fund_id', $charityId, $fundId);
    }

    /**
     * Cash-book entries dated on or before each cash book's opening-balance date.
     *
     * @return array<int, array{count: int, net: string, first_date: string}> keyed by cash book id
     */
    public static function cashBookExclusions(DatabaseInterface $db, int $charityId, ?int $cashBookId = null): array
    {
        return self::exclusions($db, 'cash_books', 'transaction_cashbook_entries', 'cash_book_id', $charityId, $cashBookId);
    }

    /**
     * Warnings for a charity's funds (all of them, or one)
     *
     * @return list<array{name: string, url: string, summary: string, actions: list<string>}>
     */
    public static function forFunds(DatabaseInterface $db, int $charityId, ?int $fundId = null): array
    {
        $exclusions = self::fundExclusions($db, $charityId, $fundId);
        if (!$exclusions) {
            return [];
        }

        $warnings = [];
        $funds = $db->query("SELECT id, name, opening_balance, opening_balance_date FROM funds WHERE charity_id = ? ORDER BY display_order, name", [$charityId]);
        foreach ($funds as $fund) {
            if (isset($exclusions[(int) $fund['id']])) {
                $warnings[] = self::build($fund, $exclusions[(int) $fund['id']], "/charity/$charityId/funds/{$fund['id']}/edit");
            }
        }

        return $warnings;
    }

    /**
     * Warnings for a charity's cash books (all of them, or one)
     *
     * @return list<array{name: string, url: string, summary: string, actions: list<string>}>
     */
    public static function forCashBooks(DatabaseInterface $db, int $charityId, ?int $cashBookId = null): array
    {
        $exclusions = self::cashBookExclusions($db, $charityId, $cashBookId);
        if (!$exclusions) {
            return [];
        }

        $warnings = [];
        $books = $db->query("SELECT id, name, opening_balance, opening_balance_date FROM cash_books WHERE charity_id = ? ORDER BY display_order, name", [$charityId]);
        foreach ($books as $book) {
            if (isset($exclusions[(int) $book['id']])) {
                $warnings[] = self::build($book, $exclusions[(int) $book['id']], "/charity/$charityId/cashbooks/{$book['id']}/edit");
            }
        }

        return $warnings;
    }

    /**
     * One warning as a single line of text (for flash messages)
     */
    public static function asText(array $warning): string
    {
        return $warning['summary'] . ' ' . implode(' ', $warning['actions']);
    }

    /**
     * @param array $row a fund or cash book row (name, opening_balance, opening_balance_date)
     * @param array{count: int, net: string, first_date: string} $exclusion
     */
    public static function build(array $row, array $exclusion, string $url = ''): array
    {
        $count = (int) $exclusion['count'];
        $netPence = Money::toPence($exclusion['net']);
        $openingPence = Money::toPence($row['opening_balance'] ?? 0);
        $date = (string) $row['opening_balance_date'];
        $dayBefore = FinancialYear::addDays($exclusion['first_date'], -1);

        $summary = sprintf(
            '%s: %d %s dated on or before %s (net %s) %s not counted, because %s treated as already included in the opening balance of %s as at %s.',
            $row['name'],
            $count,
            $count === 1 ? 'transaction' : 'transactions',
            $date,
            self::pounds($netPence),
            $count === 1 ? 'is' : 'are',
            $count === 1 ? 'it is' : 'they are',
            self::pounds($openingPence),
            $date
        );

        if ($openingPence === 0) {
            $actions = [
                "If they should be counted, clear the opening balance date or change it to $dayBefore.",
            ];
        } else {
            $actions = [
                sprintf(
                    'If %s already includes them, change the opening balance to %s as at %s: the balance stays the same and this warning goes away.',
                    self::pounds($openingPence),
                    self::pounds($openingPence - $netPence),
                    $dayBefore
                ),
                "If it does not include them, change only the date to $dayBefore so they are counted.",
            ];
        }

        return [
            'name' => (string) $row['name'],
            'url' => $url,
            'summary' => $summary,
            'actions' => $actions,
        ];
    }

    private static function exclusions(DatabaseInterface $db, string $table, string $entryTable, string $column, int $charityId, ?int $id): array
    {
        $params = [$charityId];
        $idCondition = '';
        if ($id !== null) {
            $idCondition = ' AND o.id = ?';
            $params[] = $id;
        }

        $rows = $db->query(
            "SELECT o.id, COUNT(*) AS count, SUM(e.amount) AS net, MIN(t.transaction_date) AS first_date
             FROM $table o
             JOIN $entryTable e ON e.$column = o.id
             JOIN transactions t ON t.id = e.transaction_id
             WHERE o.charity_id = ? AND t.charity_id = o.charity_id AND t.is_deleted = FALSE
               AND o.opening_balance_date IS NOT NULL AND t.transaction_date <= o.opening_balance_date$idCondition
             GROUP BY o.id",
            $params
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id']] = [
                'count' => (int) $row['count'],
                'net' => Money::normalise($row['net'] ?? 0),
                'first_date' => (string) $row['first_date'],
            ];
        }

        return $result;
    }

    private static function pounds(int $pence): string
    {
        return ($pence < 0 ? '-' : '') . '£' . number_format(abs($pence) / 100, 2);
    }
}

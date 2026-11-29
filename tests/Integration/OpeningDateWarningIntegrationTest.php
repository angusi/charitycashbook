<?php

declare(strict_types=1);

namespace CharityCashbook\Tests\Integration;

use CharityCashbook\Charity\OpeningDateWarning;
use CharityCashbook\Charity\TransactionService;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Transactions left out by a fund's or cash book's opening-balance date are reported.
 *
 * Requires MariaDB - set DB_HOST env var to run these tests.
 */
class OpeningDateWarningIntegrationTest extends BaseIntegrationTest
{
    use LedgerFixtures;

    public function testFundAndCashBookExclusionsAreReported(): void
    {
        $charityId = $this->makeCharity();
        $userId = $this->makeUser($charityId);
        $receipts = $this->makeCategory($charityId, 'receipt');
        $rent = $this->makeFund($charityId, 'restricted', ['name' => 'Rent Fund', 'opening_balance_date' => '2026-03-30']);
        $clean = $this->makeFund($charityId, 'unrestricted', ['opening_balance_date' => '2026-01-01']);
        $book = $this->makeCashBook($charityId, '0.00', '2026-03-30');

        $tx = $this->getService(TransactionService::class);
        $tx->create($charityId, $userId, [
            'transaction_date' => '2026-03-30', 'amount' => '2916.00', 'description' => 'Grant',
            'operational_category_id' => $receipts['operational'], 'fund_id' => $rent, 'cash_book_id' => $book,
        ]);
        $tx->create($charityId, $userId, [
            'transaction_date' => '2026-04-02', 'amount' => '10.00', 'description' => 'Later',
            'operational_category_id' => $receipts['operational'], 'fund_id' => $clean,
        ]);
        // Another charity's fund with the same problem must not show up
        $other = $this->makeCharity();
        $this->makeFund($other, 'unrestricted', ['opening_balance_date' => '2030-01-01']);

        $db = $this->getDb();
        $this->assertSame([$rent => ['count' => 1, 'net' => '2916.00', 'first_date' => '2026-03-30']], OpeningDateWarning::fundExclusions($db, $charityId));
        $this->assertSame([], OpeningDateWarning::fundExclusions($db, $charityId, $clean));

        $funds = OpeningDateWarning::forFunds($db, $charityId);
        $this->assertCount(1, $funds);
        $this->assertStringStartsWith('Rent Fund: 1 transaction dated on or before 2026-03-30 (net £2,916.00)', $funds[0]['summary']);
        $this->assertSame("/charity/$charityId/funds/$rent/edit", $funds[0]['url']);

        $books = OpeningDateWarning::forCashBooks($db, $charityId);
        $this->assertCount(1, $books);
        $this->assertSame("/charity/$charityId/cashbooks/$book/edit", $books[0]['url']);

        // Clearing the date clears the warning
        $db->execute("UPDATE funds SET opening_balance_date = NULL WHERE id = ?", [$rent]);
        $this->assertSame([], OpeningDateWarning::forFunds($db, $charityId));

        // The warning box renders, with an Edit link only when allowed
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../src/Views'));
        $html = $twig->render('components/opening_date_warnings.html.twig', ['opening_warnings' => $books, 'can_edit' => true]);
        $this->assertStringContainsString('not counted because of an opening balance date', $html);
        $this->assertStringContainsString('change it to 2026-03-29', $html);
        $this->assertStringContainsString('/cashbooks/' . $book . '/edit', $html);
        $html = $twig->render('components/opening_date_warnings.html.twig', ['opening_warnings' => $books]);
        $this->assertStringNotContainsString('/edit', $html);
    }
}

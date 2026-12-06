<?php

declare(strict_types=1);

namespace Tests\Unit\Services\EnableBanking;

use App\Exceptions\ImporterErrorException;
use App\Services\EnableBanking\AccountReconciliation;
use App\Services\EnableBanking\Model\Account;
use Tests\TestCase;

final class AccountReconciliationTest extends TestCase
{
    public function testFallbackMatchesNormalizedIbanAndCurrencyAndRekeysAccountData(): void
    {
        $reconciliation = new AccountReconciliation();
        $old = Account::fromArray($this->account('old', 'gb82 west 1234 5698 7654 32', 'eur')->toArray());
        $snapshot = $reconciliation->snapshot([$old], ['old' => 123]);
        $new = $this->account('new', 'GB82WEST12345698765432', 'EUR');
        $this->assertNotSame($old->getIdentificationHash(), $new->getIdentificationHash());

        [$destinations, $newAccounts] = $reconciliation->rekey(
            $snapshot,
            [$new, $this->account('other-currency', 'GB82WEST12345698765432', 'GBP')],
            ['old' => ['name' => 'Keep this setting']]
        );
        $this->assertSame(['new' => 123], $destinations);
        $this->assertSame(['new' => ['name' => 'Keep this setting']], $newAccounts);
    }

    public function testFallbackCannotMatchTwoAccountsWithTheSameIbanAndCurrency(): void
    {
        $reconciliation = new AccountReconciliation();
        $iban = 'GB82WEST12345698765432';
        $snapshot = $reconciliation->snapshot([$this->account('old', $iban, 'EUR')], ['old' => 123]);

        $this->expectException(ImporterErrorException::class);
        $this->expectExceptionMessage(AccountReconciliation::REMAPPING_ERROR);
        $reconciliation->rekey($snapshot, [$this->account('first', $iban, 'EUR'), $this->account('second', $iban, 'EUR')], []);
    }

    public function testReauthorizationDoesNotCreateFireflyDestinations(): void
    {
        $this->expectException(ImporterErrorException::class);
        $this->expectExceptionMessage('requires an existing Firefly III destination');
        (new AccountReconciliation())->snapshot([$this->account('old', 'GB82WEST12345698765432', 'EUR')], ['old' => 0]);
    }

    private function account(string $uid, string $iban, string $currency): Account
    {
        return Account::fromArray(['uid' => $uid, 'iban' => $iban, 'currency' => $currency]);
    }
}

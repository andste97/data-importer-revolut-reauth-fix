<?php

declare(strict_types=1);

namespace App\Services\EnableBanking;

use App\Exceptions\ImporterErrorException;
use App\Services\EnableBanking\Model\Account;

final class AccountReconciliation
{
    public const string REMAPPING_ERROR = 'Could not uniquely match the selected Enable Banking accounts. Review and remap the accounts before trying again.';

    /**
     * @param list<Account> $accounts
     *
     * @return array<array-key, array{destination: int, identities: list<string>}>
     */
    public function snapshot(array $accounts, array $destinations): array
    {
        $index = $this->indexByIdentity($accounts);
        $byUid = [];
        foreach ($accounts as $account) {
            $byUid[$account->getUid()][] = $account;
        }

        $selected = [];
        foreach ($destinations as $uid => $destination) {
            if ((int) $destination <= 0) {
                throw new ImporterErrorException('Reauthorize, then fetch requires an existing Firefly III destination for every selected account.');
            }
            if (1 !== count($byUid[$uid] ?? [])) {
                throw new ImporterErrorException(self::REMAPPING_ERROR);
            }
            $identities = array_values(array_filter(
                $this->identities($byUid[$uid][0]),
                static fn (string $identity): bool => 1 === count($index[$identity])
            ));
            if ([] === $identities) {
                throw new ImporterErrorException(self::REMAPPING_ERROR);
            }
            $selected[$uid] = ['destination' => (int) $destination, 'identities' => $identities];
        }
        if ([] === $selected) {
            throw new ImporterErrorException('Select at least one Enable Banking account before reauthorizing.');
        }

        return $selected;
    }

    /**
     * @param array<array-key, array{destination: int, identities: list<string>}> $selected
     * @param list<Account>                                                      $fresh
     *
     * @return array{array<array-key, int>, array}
     */
    public function rekey(array $selected, array $fresh, array $newAccounts): array
    {
        $index = $this->indexByIdentity($fresh);
        $uidCounts = array_count_values(array_map(static fn (Account $account): string => $account->getUid(), $fresh));
        $destinations = [];
        $rekeyedNewAccounts = [];
        foreach ($selected as $oldUid => $selection) {
            $uid = '';
            foreach ($selection['identities'] as $identity) {
                $matches = $index[$identity] ?? [];
                if (1 === count($matches)) {
                    $uid = $matches[0];

                    break;
                }
            }
            if ('' === $uid || 1 !== $uidCounts[$uid] || array_key_exists($uid, $destinations)) {
                throw new ImporterErrorException(self::REMAPPING_ERROR);
            }
            $destinations[$uid] = $selection['destination'];
            if (array_key_exists($oldUid, $newAccounts)) {
                $rekeyedNewAccounts[$uid] = $newAccounts[$oldUid];
            }
        }

        return [$destinations, $rekeyedNewAccounts];
    }

    /** @param list<Account> $accounts */
    private function indexByIdentity(array $accounts): array
    {
        $index = [];
        foreach ($accounts as $account) {
            foreach ($this->identities($account) as $identity) {
                $index[$identity][] = $account->getUid();
            }
        }

        return $index;
    }

    /** @return list<string> */
    private function identities(Account $account): array
    {
        $keys = [];
        if ($account->hasBankIdentificationHash() && '' !== $account->getIdentificationHash()) {
            $keys[] = 'hash:'.$account->getIdentificationHash();
        }
        $currency = strtoupper(trim($account->getCurrency()));
        $iban = strtoupper(preg_replace('/\s+/', '', $account->getIban()) ?? '');
        if ('' !== $currency && '' !== $iban) {
            $keys[] = 'iban:'.hash('sha256', $currency.':'.$iban);
        }

        return $keys;
    }
}

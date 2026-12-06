<?php

/*
 * LinkController.php
 * Copyright (c) 2025 james@firefly-iii.org
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Http\Controllers\Import\EnableBanking;

use App\Exceptions\ImporterHttpException;
use App\Http\Controllers\Controller;
use App\Repository\ImportJob\ImportJobRepository;
use App\Services\EnableBanking\Authorization;
use App\Services\EnableBanking\Model\Account;
use App\Services\EnableBanking\Reauthorization;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Log;

/**
 * Class LinkController
 */
final class LinkController extends Controller
{
    private ImportJobRepository $repository;

    public function __construct(private readonly Authorization $authorization, private readonly Reauthorization $reauthorization)
    {
        parent::__construct();
        $this->repository = new ImportJobRepository();
    }

    /**
     * Build the authorization URL and redirect user to Enable Banking.
     *
     * @throws ImporterHttpException
     */
    public function build(string $identifier): Redirector|RedirectResponse
    {
        Log::debug(sprintf('Now at %s', __METHOD__));

        $importJob     = $this->repository->find($identifier);
        $configuration = $importJob->getConfiguration();
        abort_if(null !== $importJob->enableBankingReauthorization, 409, 'Use the import configuration to reauthorize Enable Banking.');

        if ('' === $configuration->getEnableBankingBank()) {
            Log::debug('Return back to selection because bank is not set');

            return redirect()->route('eb-select-bank.index', [$identifier]);
        }

        $response = $this->authorization->start($configuration, $identifier);

        // Save the auth ID for the callback
        $configuration->setEnableBankingAuthId($response->authId);
        $importJob->setConfiguration($configuration);
        $this->repository->saveToDisk($importJob);

        return redirect($response->url);
    }

    /**
     * Handle the callback from Enable Banking.
     *
     * @return Application|Redirector|RedirectResponse
     */
    public function callback(Request $request)
    {
        Log::debug(sprintf('Now at %s', __METHOD__));

        $state = $request->query('state');
        if (!is_string($state) || '' === trim($state)) {
            abort(400, 'Enable Banking callback missing state parameter.');
        }
        if (str_starts_with($state, Reauthorization::STATE_PREFIX)) {
            return $this->reauthorization->callback($request, $state);
        }

        $code = $request->query('code');
        if (!is_string($code) || '' === trim($code) || null !== $request->query('error')) {
            throw new ImporterHttpException('Enable Banking authorization failed or was cancelled.');
        }
        $identifier       = trim($state);
        $importJob        = $this->repository->find($identifier);
        $configuration    = $importJob->getConfiguration();
        abort_if(null !== $importJob->enableBankingReauthorization, 400, 'Invalid state for Enable Banking reauthorization.');

        // Check if we already have a session and accounts (e.g., user refreshed the callback page)
        $existingSessions = $configuration->getEnableBankingSessions();
        $existingAccounts = $importJob->getServiceAccounts();
        if (count($existingSessions) > 0 && count($existingAccounts) > 0) {
            Log::debug('Session already exists with accounts, redirecting to configuration.');

            return redirect(route('configure-import.index', [$identifier]));
        }

        // Exchange the code for a session
        try {
            $sessionResponse = $this->authorization->exchange($code);
        } catch (ImporterHttpException $e) {
            if (str_contains($e->getMessage(), 'ALREADY_AUTHORIZED')) {
                Log::warning('Enable Banking reported that the authorization code has already been used.');

                $route = [] === $existingSessions ? 'eb-select-bank.index' : 'configure-import.index';

                return redirect()->route($route, [$identifier, 'do_not_skip' => 'true'])->withErrors([
                    'enable_banking' => 'The authorization code has already been used. Please try connecting again.',
                ]);
            }

            throw $e;
        }

        Log::debug(sprintf('Got %d accounts from session response', count($sessionResponse->accounts)));

        // Save the session ID
        $configuration->addEnableBankingSession($sessionResponse->sessionId);
        $importJob->setConfiguration($configuration);

        // Parse and save accounts from the session response
        $accounts         = [];
        foreach ($sessionResponse->accounts as $accountData) {
            $accounts[] = Account::fromArray($accountData);
        }
        if (count($accounts) > 0) {
            Log::debug(sprintf('Saving %d accounts to import job', count($accounts)));
            $importJob->setServiceAccounts($accounts);
        }

        $importJob->setState('contains_content');
        $this->repository->saveToDisk($importJob);

        return redirect(route('configure-import.index', [$identifier]));
    }
}

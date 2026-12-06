<?php

/*
 * ConversionController.php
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

namespace App\Http\Controllers\Import;

use App\Exceptions\ImporterErrorException;
use App\Http\Controllers\Controller;
use App\Models\ImportJob;
use App\Repository\ImportJob\ImportJobRepository;
use App\Services\EnableBanking\Reauthorization;
use App\Services\Shared\Conversion\ConversionRoutineFactory;
use App\Services\Shared\Conversion\ConversionStatus;
use App\Services\Shared\Conversion\ConvertImportJob;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Class ConversionController
 */
final class ConversionController extends Controller
{
    private ImportJobRepository $repository;

    /**
     * StartController constructor.
     */
    public function __construct(private readonly ConvertImportJob $conversion)
    {
        parent::__construct();
        app('view')->share('pageTitle', 'Importing data...');
        $this->repository = new ImportJobRepository();
    }

    /**
     * @throws ImporterErrorException
     */
    public function index(string $identifier): Application|Factory|View|RedirectResponse
    {
        Log::debug(sprintf('[%s] Now in %s', config('importer.version'), __METHOD__));
        $mainTitle           = 'Convert the data';
        $importJob           = $this->repository->find($identifier);
        if (Reauthorization::isRequired($importJob)) {
            if (Reauthorization::completed($importJob)) {
                return redirect()->route(
                    'ready_for_submission' === $importJob->getState() ? 'submit-data.index' : ConvertImportJob::nextRoute($importJob),
                    [$identifier]
                );
            }

            return redirect()->route('configure-import.index', [$identifier, 'do_not_skip' => 'true'])
                ->withErrors(['Save the import configuration and approve fresh Enable Banking authorization to start downloading.']);
        }
        $configuration       = $importJob->getConfiguration();
        $flow                = $importJob->getFlow();
        $newAccountsToCreate = [];
        // default back to mapping
        $jobBackUrl          = $this->getJobBackUrl($flow, $identifier);
        $nextUrl             = route(ConvertImportJob::nextRoute($importJob), [$identifier]);

        // switch based on flow:
        $enabled             = config(sprintf('importer.providers.%s.enabled', $flow));
        if (null === $enabled || false === $enabled) {
            throw new ImporterErrorException(sprintf('[a] Not a supported flow: "%s"', $flow));
        }

        $factory             = new ConversionRoutineFactory($importJob);
        $routine             = $factory->createManager();
        if (true === config(sprintf('importer.providers.%s.supports_new_accounts', $flow))) {
            $newAccountsToCreate = $configuration->getNewAccounts();
        }
        if (null === $routine) {
            throw new ImporterErrorException(sprintf('Could not create routine manager for flow "%s"', $flow));
        }

        return view('import.007-convert.index', compact('mainTitle', 'identifier', 'jobBackUrl', 'flow', 'nextUrl', 'newAccountsToCreate'));
    }

    private function getJobBackUrl(string $flow, string $identifier): string
    {
        $jobBackUrl = route('configure-roles.index', [$identifier]);

        // Set appropriate back URL based on flow
        // All flows but the file flow go back to configuration
        if ('file' !== $flow) {
            $jobBackUrl = route('configure-import.index', [$identifier]);
        }

        return $jobBackUrl;
    }

    public function start(Request $request, string $identifier): JsonResponse
    {
        Log::debug(sprintf('Now at %s', __METHOD__));
        $importJob     = $this->repository->find($identifier);
        if ('eb' !== $importJob->getFlow()) {
            return $this->startConversion($request, $importJob);
        }

        $lock = $this->repository->conversionLock($identifier);
        if (!$lock->get()) {
            return response()->json(['error' => 'This Enable Banking import is already being updated.'], 409);
        }
        try {
            $importJob = $this->repository->find($identifier);
            if (Reauthorization::isRequired($importJob)) {
                if (Reauthorization::completed($importJob)) {
                    return response()->json($importJob->conversionStatus->toArray());
                }

                return response()->json(['error' => 'Fresh Enable Banking authorization must start this conversion.'], 409);
            }
            if (ConversionStatus::CONVERSION_RUNNING === $importJob->conversionStatus->getStatus()) {
                return response()->json(['error' => 'This Enable Banking conversion is already running.'], 409);
            }

            return $this->startConversion($request, $importJob);
        } finally {
            $lock->release();
        }
    }

    private function startConversion(Request $request, ImportJob $importJob): JsonResponse
    {
        $configuration = $importJob->getConfiguration();

        // Handle new account data for SimpleFIN
        $flow          = $importJob->getFlow();
        if (true === config(sprintf('importer.providers.%s.supports_new_accounts', $flow))) {
            Log::debug('Will see if new accounts need to be created.');
            $newAccountData = $request->get('new_account_data', []);
            if (count($newAccountData) > 0) {
                Log::debug('Updating configuration with detailed new account data', $newAccountData);

                // Update the configuration with the detailed account creation data
                $existingNewAccounts = $configuration->getNewAccounts();
                foreach ($newAccountData as $accountId => $accountDetails) {
                    if (array_key_exists($accountId, $existingNewAccounts) && null !== $existingNewAccounts[$accountId]) {
                        // Merge the detailed data with existing data
                        $existingNewAccounts[$accountId] = array_merge($existingNewAccounts[$accountId], [
                            'name'                => $accountDetails['name'],
                            'type'                => $accountDetails['type'],
                            'currency'            => $accountDetails['currency'],
                            'opening_balance'     => $accountDetails['opening_balance'],
                            'liability_type'      => $accountDetails['liability_type'] ?? null,
                            'liability_direction' => $accountDetails['liability_direction'] ?? null,
                        ]);
                    }
                }
                $configuration->setNewAccounts($existingNewAccounts);
            }
        }
        $importJob->setConfiguration($configuration);
        $importJob = $this->conversion->run($importJob);

        return response()->json($importJob->conversionStatus->toArray());
    }

    public function status(Request $request, string $identifier): JsonResponse
    {
        $importJob                    = $this->repository->find($identifier);
        $array                        = $importJob->conversionStatus->toArray();
        $array['instance_counter']    = $importJob->getInstanceCounter();
        $array['instance_identifier'] = $importJob->getInstanceIdentifier();

        return response()->json($array);
    }
}

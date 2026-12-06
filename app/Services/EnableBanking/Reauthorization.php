<?php

declare(strict_types=1);

namespace App\Services\EnableBanking;

use App\Exceptions\ImporterErrorException;
use App\Exceptions\ImporterHttpException;
use App\Models\ImportJob;
use App\Repository\ImportJob\ImportJobRepository;
use App\Services\EnableBanking\Model\Account;
use App\Services\Shared\Conversion\ConversionStatus;
use App\Services\Shared\Conversion\ConvertImportJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use TypeError;

final class Reauthorization
{
    public const string STATE_PREFIX = 'reauth.';
    private const int APPROVAL_TIMEOUT = 1800;
    private const string DOWNLOAD_ERROR = 'Conversion after Enable Banking approval failed. Check the importer logs and try again with fresh approval.';

    public function __construct(
        private readonly ImportJobRepository $repository,
        private readonly Authorization $authorization,
        private readonly AccountReconciliation $reconciliation,
        private readonly ConvertImportJob $conversion,
    ) {}

    public static function isRequired(ImportJob $job): bool
    {
        return 'eb' === $job->getFlow() && true === $job->getConfiguration()?->isEnableBankingReauthorizeBeforeFetch();
    }

    public static function completed(ImportJob $job): bool
    {
        return self::isRequired($job) && 'conversion' === ($job->enableBankingReauthorization['status'] ?? null)
            && ConversionStatus::CONVERSION_DONE === $job->conversionStatus->getStatus();
    }

    public static function isActive(ImportJob $job): bool
    {
        $attempt = $job->enableBankingReauthorization;

        return null !== $attempt && match ($attempt['status']) {
            'pending' => now()->timestamp < $attempt['expires_at'],
            'conversion' => !in_array($job->conversionStatus->getStatus(), [ConversionStatus::CONVERSION_DONE, ConversionStatus::CONVERSION_ERRORED], true),
            default => false,
        };
    }

    public function start(ImportJob $job, Request $request): RedirectResponse
    {
        $configuration = $job->getConfiguration();
        if (null === $configuration || '' === $configuration->getEnableBankingBank() || '' === $configuration->getEnableBankingCountry()) {
            $this->repository->saveToDisk($job);

            return $this->configurationError($job, 'Select the Enable Banking country and bank before reauthorizing.');
        }
        try {
            $selected = $this->reconciliation->snapshot($job->getServiceAccounts(), $configuration->getAccounts());
        } catch (ImporterErrorException $e) {
            $this->repository->saveToDisk($job);

            return $this->configurationError($job, $e->getMessage());
        }
        $state = self::STATE_PREFIX.$job->identifier.'.'.bin2hex(random_bytes(32));
        $job->enableBankingReauthorization = [
            'state_hash' => hash('sha256', $state),
            'browser_hash' => hash('sha256', $request->session()->getId()),
            'status' => 'pending',
            'expires_at' => now()->timestamp + self::APPROVAL_TIMEOUT,
            'resume' => 'conversion',
            'selected' => $selected,
        ];
        $job->conversionStatus = new ConversionStatus();
        $this->repository->saveToDisk($job);

        try {
            $response = $this->authorization->start($configuration, $state);
        } catch (ImporterHttpException) {
            return $this->fail($job, 'Could not start fresh Enable Banking authorization. Please try again.');
        }

        return redirect()->away($response->url);
    }

    public function callback(Request $request, string $state): RedirectResponse
    {
        if (1 !== preg_match('/^reauth\.([0-9a-f-]{36})\.[0-9a-f]{64}$/D', $state, $parts)) {
            abort(400, 'Invalid Enable Banking reauthorization state.');
        }
        $lock = $this->repository->conversionLock($parts[1]);
        if (!$lock->get()) {
            abort(409, 'This Enable Banking import is busy. Refresh the callback to check its result.');
        }
        try {
            $job = $this->repository->find($parts[1]);
            $attempt = $job->enableBankingReauthorization;
            $configuration = $job->getConfiguration();
            if (!self::isRequired($job) || null === $configuration || null === $attempt
                || !hash_equals($attempt['state_hash'], hash('sha256', $state))
                || !hash_equals($attempt['browser_hash'], hash('sha256', $request->session()->getId()))) {
                abort(400, 'Enable Banking reauthorization does not match this import and browser.');
            }
            if ('failed' === $attempt['status']) {
                return $this->configurationError($job, $attempt['error'] ?? self::DOWNLOAD_ERROR);
            }
            if ('conversion' === $attempt['status']) {
                return $this->conversionResult($job);
            }
            if (now()->timestamp >= $attempt['expires_at']) {
                return $this->fail($job, 'Enable Banking approval expired. Please start a new authorization.');
            }
            if (null !== $request->query('error')) {
                return $this->fail($job, 'Enable Banking approval was cancelled or declined. Please try again.');
            }
            $code = $request->query('code');
            if (!is_string($code) || '' === trim($code)) {
                return $this->fail($job, 'Enable Banking approval did not return an authorization code. Please try again.');
            }

            // Claim the attempt before calling the bank. A replay must never reuse this code.
            $job->refreshInstanceIdentifier();
            $job->enableBankingReauthorization['status'] = $attempt['resume'];
            $this->repository->saveToDisk($job);
        } finally {
            $lock->release();
        }

        try {
            $session = $this->authorization->exchange($code);
        } catch (ImporterHttpException|TypeError) {
            return $this->fail($job, 'Enable Banking could not exchange the fresh approval for a session. Please reauthorize and try again.');
        }
        if ('' === $session->sessionId
            || ('' !== $session->aspsp && $session->aspsp !== $configuration->getEnableBankingBank())
            || ('' !== $session->aspspCountry && $session->aspspCountry !== $configuration->getEnableBankingCountry())) {
            return $this->fail($job, 'Enable Banking did not return a valid session for the selected bank.');
        }

        $accounts = [];
        foreach ($session->accounts as $account) {
            if (!is_array($account)) {
                return $this->fail($job, AccountReconciliation::REMAPPING_ERROR);
            }
            try {
                $accounts[] = Account::fromArray($account);
            } catch (TypeError) {
                return $this->fail($job, AccountReconciliation::REMAPPING_ERROR);
            }
        }
        try {
            [$destinations, $newAccounts] = $this->reconciliation->rekey($attempt['selected'], $accounts, $configuration->getNewAccounts());
        } catch (ImporterErrorException $e) {
            return $this->fail($job, $e->getMessage());
        }

        $configuration->clearEnableBankingSessions();
        $configuration->addEnableBankingSession($session->sessionId);
        $configuration->setEnableBankingAuthId('');
        $configuration->setAccounts($destinations);
        $configuration->setNewAccounts($newAccounts);
        $job->setConfiguration($configuration);
        $job->setServiceAccounts($accounts);
        $job->setState('ready_for_conversion');

        $result = $this->conversion->run($job, true);
        if (ConversionStatus::CONVERSION_ERRORED === $result->conversionStatus->getStatus()) {
            return $this->fail($result, self::DOWNLOAD_ERROR);
        }

        return $this->conversionResult($result);
    }

    private function conversionResult(ImportJob $job): RedirectResponse
    {
        return match ($job->conversionStatus->getStatus()) {
            ConversionStatus::CONVERSION_DONE => redirect()->route(
                'ready_for_submission' === $job->getState() ? 'submit-data.index' : ConvertImportJob::nextRoute($job),
                [$job->identifier]
            ),
            ConversionStatus::CONVERSION_ERRORED => $this->configurationError($job, self::DOWNLOAD_ERROR),
            default => abort(409, 'Enable Banking reauthorization or conversion is already in progress. Refresh this callback to check its result.'),
        };
    }

    private function fail(ImportJob $job, string $error): RedirectResponse
    {
        $job->enableBankingReauthorization['status'] = 'failed';
        $job->enableBankingReauthorization['error'] = $error;
        $this->repository->saveToDisk($job);

        return $this->configurationError($job, $error);
    }

    private function configurationError(ImportJob $job, string $error): RedirectResponse
    {
        Log::warning($error);

        return redirect()->route('configure-import.index', [$job->identifier, 'do_not_skip' => 'true'])->withErrors(['enable_banking' => $error]);
    }
}

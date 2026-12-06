<?php

declare(strict_types=1);

namespace App\Services\Shared\Conversion;

use App\Exceptions\ImporterErrorException;
use App\Models\ImportJob;
use App\Repository\ImportJob\ImportJobRepository;
use Illuminate\Support\Facades\Log;

final class ConvertImportJob
{
    public function __construct(private readonly ImportJobRepository $repository) {}

    public static function nextRoute(ImportJob $importJob): string
    {
        return 'file' !== $importJob->getFlow() && $importJob->getConfiguration()?->isMapAllData()
            ? 'data-mapping.index'
            : 'submit-data.index';
    }

    public function run(ImportJob $importJob, bool $afterReauthorization = false): ImportJob
    {
        $flow = $importJob->getFlow();
        $configuration = $importJob->getConfiguration();
        if (!config(sprintf('importer.providers.%s.enabled', $flow)) || null === $configuration) {
            throw new ImporterErrorException(sprintf('Not a supported conversion flow: "%s"', $flow));
        }

        $importJob->refreshInstanceIdentifier();
        $importJob->conversionStatus->setStatus(ConversionStatus::CONVERSION_RUNNING);
        $this->repository->saveToDisk($importJob);

        $routine = null;
        try {
            $routine = (new ConversionRoutineFactory($importJob))->createManager();
            $transactions = $routine->start();
            $importJob = $routine->getImportJob();
            if ($afterReauthorization && [] !== $importJob->conversionStatus->errors) {
                throw new ImporterErrorException('Enable Banking reported an error during conversion.');
            }
        } catch (ImporterErrorException $e) {
            Log::error(sprintf('[%s] Conversion failed: %s', config('importer.version'), $e->getMessage()));
            $importJob = $routine?->getImportJob() ?? $importJob;
            $importJob->conversionStatus->setStatus(ConversionStatus::CONVERSION_ERRORED);
            $this->repository->saveToDisk($importJob);

            return $importJob;
        }

        $importJob->setConvertedTransactions($transactions);
        $mapping = $afterReauthorization ? 'data-mapping.index' === self::nextRoute($importJob) : (bool) $configuration->getDoMapping();
        $importJob->setState('file' !== $flow && $mapping ? 'configured_and_roles_defined' : 'ready_for_submission');
        $importJob->conversionStatus->setStatus(ConversionStatus::CONVERSION_DONE);
        $this->repository->saveToDisk($importJob);

        return $importJob;
    }
}

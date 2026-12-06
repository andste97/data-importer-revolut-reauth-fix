<?php

declare(strict_types=1);

namespace App\Services\EnableBanking;

use App\Exceptions\ImporterHttpException;
use App\Services\EnableBanking\Request\GetASPSPsRequest;
use App\Services\EnableBanking\Request\PostAuthRequest;
use App\Services\EnableBanking\Request\PostSessionRequest;
use App\Services\EnableBanking\Response\ASPSPsResponse;
use App\Services\EnableBanking\Response\AuthResponse;
use App\Services\EnableBanking\Response\SessionResponse;
use App\Services\Shared\Configuration\Configuration;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

final class Authorization
{
    private const int CONSENT_SAFETY_MARGIN = 86_400;

    public function start(Configuration $configuration, string $state): AuthResponse
    {
        $url = config('eb.url');
        $request = new PostAuthRequest($url);
        $request->setTimeOut(config('importer.connection.timeout'));
        $request->setAspsp($configuration->getEnableBankingBank());
        $request->setCountry($configuration->getEnableBankingCountry());
        $request->setState($state);
        $request->setRedirectUrl(route('eb-connect.callback'));
        $request->setValidUntil($this->consentValidUntil($url, $configuration->getEnableBankingCountry(), $configuration->getEnableBankingBank()));

        /** @var AuthResponse $response */
        $response = $request->post();
        if ('' === $response->url) {
            throw new ImporterHttpException('Enable Banking did not return an authorization URL.');
        }

        return $response;
    }

    public function exchange(#[SensitiveParameter] string $code): SessionResponse
    {
        $request = new PostSessionRequest(config('eb.url'), $code);
        $request->setTimeOut(config('importer.connection.timeout'));

        /** @var SessionResponse $response */
        $response = $request->post();

        return $response;
    }

    private function consentValidUntil(string $url, string $country, string $bankName): ?int
    {
        $request = new GetASPSPsRequest($url, $country);
        $request->setTimeOut(config('importer.connection.timeout'));

        try {
            /** @var ASPSPsResponse $banks */
            $banks = $request->get();
            foreach ($banks as $bank) {
                if ($bank->name === $bankName) {
                    return now()->getTimestamp() + $bank->maximumConsentValidity - self::CONSENT_SAFETY_MARGIN;
                }
            }
        } catch (ImporterHttpException $e) {
            Log::error(sprintf('Could not retrieve Enable Banking consent limits: %s', $e->getMessage()));

            return null;
        }
        Log::warning('Selected bank not found in the Enable Banking list, using default consent validity.');

        return null;
    }
}

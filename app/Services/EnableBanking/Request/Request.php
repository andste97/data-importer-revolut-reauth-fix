<?php

/*
 * Request.php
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

namespace App\Services\EnableBanking\Request;

use App\Exceptions\ImporterErrorException;
use App\Exceptions\ImporterHttpException;
use App\Services\EnableBanking\JWTManager;
use App\Services\Shared\Response\Response;
use DomainException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Class Request
 */
abstract class Request
{
    private string $base;
    private array $parameters = [];
    private float $timeOut    = 30.0;
    private string $url;

    public function addParameter(string $key, string $value): void
    {
        $this->parameters[$key] = $value;
    }

    abstract public function post(): Response;

    public function removeParameter(string $key): void
    {
        if (array_key_exists($key, $this->parameters)) {
            unset($this->parameters[$key]);
        }
    }

    public function setParameters(array $parameters): void
    {
        $this->parameters = $parameters;
    }

    public function setTimeOut(float $timeOut): void
    {
        $this->timeOut = $timeOut;
    }

    /**
     * @throws ImporterHttpException
     * @throws ImporterErrorException
     */
    protected function authenticatedGet(): array
    {
        $fullUrl = sprintf('%s/%s', $this->getBase(), $this->getUrl());

        if (count($this->parameters) > 0) {
            $fullUrl = sprintf('%s?%s', $fullUrl, http_build_query($this->parameters));
        }

        $client  = $this->getClient();

        try {
            $res = $client->request('GET', $fullUrl, ['headers' => $this->getHeaders()]);
        } catch (GuzzleException $e) {
            throw $this->apiError($e);
        }

        $body    = (string) $res->getBody();

        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ImporterHttpException(sprintf('Could not decode JSON: %s', $e->getMessage()));
        }

        Log::debug(sprintf('Enable Banking parsed response keys: %s', implode(', ', array_keys($json ?? []))));

        return $json ?? [];
    }

    public function getBase(): string
    {
        return $this->base;
    }

    public function setBase(string $base): void
    {
        $this->base = $base;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }

    protected function getClient(): Client
    {
        return app(Client::class, ['config' => ['connect_timeout' => $this->timeOut, 'timeout' => $this->timeOut]]);
    }

    protected function getHeaders(): array
    {
        Log::debug('Now in getHeaders()');
        try {
            $token = JWTManager::generateToken();
        } catch (DomainException) {
            throw new ImporterHttpException('Could not sign the Enable Banking request. Check the configured credentials.');
        }

        $headers         = [
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'Authorization' => sprintf('Bearer %s', $token),
            'User-Agent'    => sprintf('FF3-data-importer/%s', config('importer.version')),
        ];
        if (true === config('eb.add_import_ip_header')) {
            Log::debug('eb.add_import_ip_header is true, adding PSU-IP-Address header');
            $ip     = (string) config('eb.import_ip');
            if ('autodetect' === $ip) {
                $client = $this->getClient();
                $res    = $client->get('https://icanhazip.com/');
                $ip     = trim((string) $res->getBody());
                Log::debug(sprintf('IP is set to "autodetect", so detected IP %s', $ip));
            }
            $filter = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($filter) {
                Log::debug(sprintf('IP "%s" is valid.', $ip));
                $headers['PSU-IP-Address'] = $ip;
            }
            if (false === $filter) {
                Log::warning(sprintf('IP "%s" NOT is valid.', $ip));
            }
        }
        $filteredHeaders = $headers;
        unset($filteredHeaders['Authorization']);
        Log::debug('Call to getHeaders() with final headers (Authorization is removed): ', $filteredHeaders);

        return $headers;
    }

    /**
     * @throws ImporterHttpException
     */
    protected function authenticatedPost(array $data): array
    {
        $fullUrl = sprintf('%s/%s', $this->getBase(), $this->getUrl());

        $client  = $this->getClient();

        try {
            $res = $client->request('POST', $fullUrl, ['headers' => $this->getHeaders(), 'json' => $data]);
        } catch (GuzzleException $e) {
            throw $this->apiError($e);
        }

        $body    = (string) $res->getBody();

        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ImporterHttpException(sprintf('Could not decode JSON: %s', $e->getMessage()));
        }

        return $json ?? [];
    }

    private function apiError(GuzzleException $exception): ImporterHttpException
    {
        $response = $exception instanceof RequestException ? $exception->getResponse() : null;
        $status = $response?->getStatusCode() ?? 0;
        $body = (string) $response?->getBody();
        $message = 0 === $status ? 'Enable Banking could not be reached.' : sprintf('Enable Banking API returned HTTP %d.', $status);
        if (str_contains($body, 'ALREADY_AUTHORIZED')) {
            $message .= ' ALREADY_AUTHORIZED.';
        }
        $error = new ImporterHttpException($message);
        $error->statusCode = $status;
        $decodedBody = json_decode($body, true);
        $error->json = is_array($decodedBody) ? $decodedBody : [];

        return $error;
    }
}

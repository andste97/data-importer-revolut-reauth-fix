<?php

declare(strict_types=1);

namespace Tests\Feature\EnableBanking;

use App\Enums\ExitCode;
use App\Models\ImportJob;
use App\Repository\ImportJob\ImportJobRepository;
use App\Services\EnableBanking\AccountReconciliation;
use App\Services\EnableBanking\Model\Account;
use App\Services\EnableBanking\Reauthorization;
use App\Services\Shared\Configuration\Configuration;
use App\Services\Shared\Conversion\ConversionStatus;
use App\Services\Shared\Import\Status\SubmissionStatus;
use GrumpyDictator\FFIIIApiSupport\Request\GetAccountRequest;
use GrumpyDictator\FFIIIApiSupport\Request\GetAccountsRequest;
use GrumpyDictator\FFIIIApiSupport\Request\GetCurrencyRequest;
use GrumpyDictator\FFIIIApiSupport\Request\GetSearchAccountRequest;
use GrumpyDictator\FFIIIApiSupport\Request\SystemInformationRequest;
use GrumpyDictator\FFIIIApiSupport\Response\GetAccountResponse;
use GrumpyDictator\FFIIIApiSupport\Response\GetAccountsResponse;
use GrumpyDictator\FFIIIApiSupport\Response\GetCurrencyResponse;
use GrumpyDictator\FFIIIApiSupport\Response\SystemInformationResponse;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ReauthorizationTest extends TestCase
{
    private array $history = [];
    private MockHandler $bank;
    private ImportJobRepository $repository;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('import-jobs');
        $this->withoutVite();
        $this->repository = new ImportJobRepository();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'eb.application_id' => 'fake-application',
            'eb.private_key' => $pem,
            'eb.url' => 'https://bank.example.test',
            'importer.upload_path' => Storage::disk('import-jobs')->path(''),
            'importer.url' => 'https://firefly.example.test',
            'importer.access_token' => 'test-only',
            'importer.fake_data' => false,
        ]);
        $this->bank = new MockHandler();
        $stack = HandlerStack::create($this->bank);
        $stack->push(Middleware::history($this->history));
        $this->app->bind(Client::class, static fn (): Client => new Client(['handler' => $stack]));
        $this->withUnencryptedCookie(config('session.cookie'), str_repeat('a', 40));
    }

    public function testDisabledOptionKeepsSavedSessionFlow(): void
    {
        $job = $this->createJob();
        $this->get(route('eb-select-bank.index', [$job->identifier]))
            ->assertRedirectToRoute('configure-import.index', [$job->identifier]);
        $this->post(route('configure-import.post', [$job->identifier]), $this->form(false))
            ->assertRedirectToRoute('data-conversion.index', [$job->identifier]);
        $this->assertSame(['old-session'], $this->reload($job)->getConfiguration()->getEnableBankingSessions());
        $this->assertNull($this->reload($job)->enableBankingReauthorization);
        $this->assertSame([], $this->history);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('reviewSteps')]
    public function testApprovalFetchesImmediatelyAndReplaysDoNotFetchAgain(bool $mapping, string $nextRoute): void
    {
        $this->mockFireflyConversion();
        $job = $this->createJob();
        $state = $this->startApproval($job, $mapping);
        $this->assertSame('2024-01-15', $this->reload($job)->getConfiguration()->getDateNotBefore());
        $this->assertSame('', $this->reload($job)->getConfiguration()->getDateNotAfter());
        $this->get(route('configure-import.download', [$job->identifier]))
            ->assertJsonPath('enable_banking_reauthorize_before_fetch', true)
            ->assertJsonMissingPath('enable_banking_reauthorization');
        $this->post(route('configure-import.post', [$job->identifier]), $this->form(true))->assertConflict();
        $this->post(route('data-conversion.start', [$job->identifier]))->assertConflict();

        $this->bank->append(
            function () use ($job, $state): Response {
                $request = Request::create('/eb-callback', 'GET', ['code' => 'fake-code']);
                $request->setLaravelSession($this->app['session.store']);
                try {
                    $this->app->make(Reauthorization::class)->callback($request, $state);
                    $this->fail('A competing callback did not get rejected.');
                } catch (HttpException $e) {
                    $this->assertSame(409, $e->getStatusCode());
                }
                $this->assertSame(['old-session'], $this->reload($job)->getConfiguration()->getEnableBankingSessions());

                return $this->sessionResponse([
                    $this->account('fresh-uid', 'stable-identity'),
                    $this->account('fresh-unselected', 'unselected-identity'),
                    $this->account('newly-discovered', 'new-identity'),
                ]);
            },
            function () use ($job): Response {
                $saved = $this->reload($job);
                $this->assertSame('ready_for_conversion', $saved->getState());
                $this->assertSame(['fresh-session'], $saved->getConfiguration()->getEnableBankingSessions());
                $this->assertSame(['fresh-uid' => 42], $saved->getConfiguration()->getAccounts());

                return $this->bankJson(['transactions' => [], 'continuation_key' => 'next-page']);
            },
            $this->bankJson(['transactions' => [[
                'entry_reference' => 'entry-1',
                'booking_date' => '2024-02-01',
                'transaction_amount' => ['amount' => '5', 'currency' => 'EUR'],
                'debtor' => ['name' => 'Test sender'],
            ]]]),
        );

        $this->get($this->callbackUrl($state))->assertRedirectToRoute($nextRoute, [$job->identifier]);
        $saved = $this->reload($job);
        $this->assertSame(ConversionStatus::CONVERSION_DONE, $saved->conversionStatus->getStatus());
        $this->assertSame(SubmissionStatus::SUBMISSION_WAITING, $saved->submissionStatus->toArray()['status']);
        $this->assertCount(1, $saved->getConvertedTransactions());
        $transaction = $saved->getConvertedTransactions()[0];
        $this->assertSame(42, $transaction['transactions'][0]['destination_id']);
        $this->assertSame(hash('sha256', 'stable-identity').'-entry-1', $transaction['transactions'][0]['external_id']);
        $this->assertSame('cell', $saved->getConfiguration()->getDuplicateDetectionMethod());
        $this->assertFalse($transaction['error_if_duplicate_hash']);
        $this->assertFalse($transaction['apply_rules']);
        $this->assertFalse($transaction['fire_webhooks']);

        $this->get($this->callbackUrl($state))->assertRedirectToRoute($nextRoute, [$job->identifier]);
        $this->get(route('data-conversion.index', [$job->identifier]))->assertRedirectToRoute($nextRoute, [$job->identifier]);
        $this->post(route('data-conversion.start', [$job->identifier]))
            ->assertOk()->assertJsonPath('status', ConversionStatus::CONVERSION_DONE);
        if ($mapping) {
            $this->post(route('submit-data.start', [$job->identifier]))->assertConflict();
            $this->get(route('data-mapping.index', [$job->identifier]))->assertOk();
            $this->post(route('data-mapping.post', [$job->identifier]))
                ->assertRedirectToRoute('submit-data.index', [$job->identifier]);
            $this->get($this->callbackUrl($state))->assertRedirectToRoute('submit-data.index', [$job->identifier]);
        }
        $this->get(route('submit-data.index', [$job->identifier]))->assertOk();
        $this->assertSame(['/aspsps', '/auth', '/sessions', '/accounts/fresh-uid/transactions', '/accounts/fresh-uid/transactions'],
            array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $this->history));
        parse_str($this->history[3]['request']->getUri()->getQuery(), $firstPage);
        parse_str($this->history[4]['request']->getUri()->getQuery(), $secondPage);
        $this->assertSame(['date_from' => '2024-01-15', 'date_to' => now()->format('Y-m-d')], $firstPage);
        $this->assertSame($firstPage + ['continuation_key' => 'next-page'], $secondPage);
    }

    public static function reviewSteps(): array
    {
        return [
            'mapping' => [true, 'data-mapping.index'],
            'submission review' => [false, 'submit-data.index'],
        ];
    }

    public function testWrongBrowserAndStateDoNotConsumeApprovalButCancellationDoes(): void
    {
        $job = $this->createJob();
        $state = $this->startApproval($job);
        $other = $this->createJob();
        $this->get($this->callbackUrl(str_replace($job->identifier, $other->identifier, $state)))->assertBadRequest();
        $this->get('/eb-callback?code=fake-code')->assertBadRequest();
        $this->withUnencryptedCookie(config('session.cookie'), str_repeat('b', 40));
        $this->get($this->callbackUrl($state))->assertBadRequest();
        $this->assertSame('pending', $this->reload($job)->enableBankingReauthorization['status']);
        $this->withUnencryptedCookie(config('session.cookie'), str_repeat('a', 40));
        $this->get('/eb-callback?'.http_build_query(['state' => $state, 'error' => 'access_denied']))
            ->assertSessionHasErrors(['enable_banking' => 'Enable Banking approval was cancelled or declined. Please try again.']);
        $this->get($this->callbackUrl($state))->assertSessionHasErrors();
        $this->assertSame(['old-session'], $this->reload($job)->getConfiguration()->getEnableBankingSessions());
        $this->assertCount(2, $this->history);
    }

    #[DataProvider('approvalFailures')]
    public function testFailureDoesNotReportSuccessOrDownloadAgain(string $failure): void
    {
        $job = $this->createJob();
        $state = $this->startApproval($job);
        switch ($failure) {
            case 'missing code':
                $callback = '/eb-callback?'.http_build_query(['state' => $state]);
                $expected = 'Enable Banking approval did not return an authorization code. Please try again.';

                break;
            case 'exchange':
                $this->bank->append($this->bankJson(['error' => 'ALREADY_AUTHORIZED'], 409));
                $expected = 'Enable Banking could not exchange the fresh approval for a session. Please reauthorize and try again.';

                break;
            case 'missing':
                $this->bank->append($this->sessionResponse([$this->account('unrelated', 'unrelated-identity')]));
                $expected = AccountReconciliation::REMAPPING_ERROR;

                break;
            case 'ambiguous':
                $this->bank->append($this->sessionResponse([
                    $this->account('first-candidate', 'stable-identity'), $this->account('second-candidate', 'stable-identity'),
                ]));
                $expected = AccountReconciliation::REMAPPING_ERROR;

                break;
            default:
                $this->bank->append($this->sessionResponse([$this->account('fresh-uid', 'stable-identity')]), $this->bankJson(['error' => 'EXPIRED'], 422));
                $expected = 'Conversion after Enable Banking approval failed. Check the importer logs and try again with fresh approval.';
        }
        $this->get($callback ?? $this->callbackUrl($state))->assertSessionHasErrors(['enable_banking' => $expected]);
        $this->get($this->callbackUrl($state))->assertSessionHasErrors(['enable_banking' => $expected]);
        $saved = $this->reload($job);
        $this->assertSame('download' === $failure ? ['fresh-session'] : ['old-session'], $saved->getConfiguration()->getEnableBankingSessions());
        $this->assertSame([], $saved->getConvertedTransactions());
        if ('download' === $failure) {
            $this->assertSame(ConversionStatus::CONVERSION_ERRORED, $saved->conversionStatus->getStatus());
        }
        $this->assertCount(match ($failure) {
            'missing code' => 2,
            'download' => 4,
            default => 3,
        }, $this->history);
    }

    public static function approvalFailures(): array
    {
        return [['missing code'], ['exchange'], ['missing'], ['ambiguous'], ['download']];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnattendedImportsRejectInteractiveApproval(): void
    {
        Mockery::mock('overload:'.SystemInformationRequest::class)->shouldIgnoreMissing()
            ->shouldReceive('get')->andReturn(new SystemInformationResponse([
                'version' => 'develop', 'api_version' => '1', 'driver' => 'fake', 'os' => 'fake', 'php_version' => '8.5',
            ]));
        $disk = Storage::fake('configurations');
        $disk->put('revolut.json', '{"version":3,"flow":"eb","enable_banking_reauthorize_before_fetch":true}');
        $directory = rtrim($disk->path(''), '/');
        config([
            'importer.import_dir_allowlist' => [$directory],
            'importer.can_post_autoimport' => true,
            'importer.auto_import_secret' => 'test-autoimport-secret',
        ]);
        $this->artisan('importer:auto-import', ['directory' => $directory])
            ->expectsOutputToContain('not supported in unattended imports')
            ->assertExitCode(ExitCode::INTERACTIVE_APPROVAL_REQUIRED->value);
        $this->postJson('/autoimport', ['directory' => $directory, 'secret' => 'test-autoimport-secret'])
            ->assertUnprocessable()->assertJsonPath('error', fn (string $message): bool => str_contains($message, 'interactive bank approval'));
        $this->assertSame([], $this->history);
    }

    private function createJob(): ImportJob
    {
        $job = $this->repository->create();
        $job->setFlow('eb');
        $job->setInitialized(true);
        $job->setState('is_parsed');
        $job->setConfiguration(Configuration::fromArray([
            'flow' => 'eb', 'enable_banking_country' => 'GB', 'enable_banking_bank' => 'Revolut', 'enable_banking_sessions' => ['old-session'],
        ]));
        $job->setServiceAccounts([
            Account::fromArray($this->account('old-uid', 'stable-identity')),
            Account::fromArray($this->account('old-unselected', 'unselected-identity')),
        ]);
        $this->repository->saveToDisk($job);

        return $job;
    }

    private function startApproval(ImportJob $job, bool $mapping = false): string
    {
        $this->bank->append(
            $this->bankJson(['aspsps' => []]),
            function () use ($job, $mapping): Response {
                $saved = $this->reload($job);
                $this->assertSame('is_configured', $saved->getState());
                $this->assertTrue($saved->getConfiguration()->isEnableBankingReauthorizeBeforeFetch());
                $this->assertSame($mapping, $saved->getConfiguration()->isMapAllData());
                $this->assertSame(['old-uid' => 42], $saved->getConfiguration()->getAccounts());
                $this->assertSame(['old-session'], $saved->getConfiguration()->getEnableBankingSessions());

                return $this->bankJson(['url' => 'https://bank.example.test/approve', 'authorization_id' => 'fresh-auth']);
            },
        );
        $this->post(route('configure-import.post', [$job->identifier]), $this->form(true, $mapping))
            ->assertRedirect('https://bank.example.test/approve');
        $authorization = json_decode((string) $this->history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['name' => 'Revolut', 'country' => 'GB'], $authorization['aspsp']);

        return $authorization['state'];
    }

    private function form(bool $enabled, bool $mapping = false): array
    {
        return [
            'enable_banking_reauthorize_before_fetch' => $enabled ? '1' : '0',
            'default_account' => '42',
            'accounts' => ['old-uid' => '42', 'old-unselected' => '58'],
            'do_import' => ['old-uid' => '1'],
            'date_range' => 'range',
            'date_not_before' => '2024-01-15',
            'date_not_after' => '',
            'map_all_data' => $mapping ? '1' : '0',
            'ignore_duplicate_transactions' => '1',
            'duplicate_detection_method' => 'cell',
        ];
    }

    private function reload(ImportJob $job): ImportJob
    {
        return $this->repository->find($job->identifier);
    }

    private function account(string $uid, string $identity): array
    {
        return ['uid' => $uid, 'identification_hash' => $identity, 'currency' => 'EUR', 'display_name' => 'Same display name'];
    }

    private function sessionResponse(array $accounts): Response
    {
        return $this->bankJson(['session_id' => 'fresh-session', 'aspsp' => ['name' => 'Revolut'], 'accounts' => $accounts]);
    }

    private function callbackUrl(string $state): string
    {
        return '/eb-callback?'.http_build_query(['state' => $state, 'code' => 'fake-code']);
    }

    private function bankJson(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function mockFireflyConversion(): void
    {
        $destination = [
            'id' => 42, 'name' => 'Firefly destination', 'type' => 'asset', 'iban' => null, 'account_number' => null,
            'bic' => null, 'currency_code' => 'EUR', 'current_balance' => '0', 'current_balance_date' => null,
        ];
        Mockery::getConfiguration()->setConstantsMap([GetAccountsRequest::class => ['ALL' => 'all']]);
        Mockery::mock('overload:'.GetAccountsRequest::class)->shouldIgnoreMissing()
            ->shouldReceive('get')->andReturn(new GetAccountsResponse([]));
        $query = '';
        $search = Mockery::mock('overload:'.GetSearchAccountRequest::class)->shouldIgnoreMissing();
        $search->shouldReceive('setQuery')->andReturnUsing(static function (string $value) use (&$query): void {
            $query = $value;
        });
        $search->shouldReceive('get')->andReturnUsing(static function () use (&$query, $destination): GetAccountsResponse {
            return new GetAccountsResponse('42' === $query ? [$destination] : []);
        });
        Mockery::mock('overload:'.GetCurrencyRequest::class)->shouldIgnoreMissing()
            ->shouldReceive('get')->andReturn(new GetCurrencyResponse(['id' => '1', 'attributes' => ['name' => 'Euro', 'code' => 'EUR']]));
        Mockery::mock('overload:'.GetAccountRequest::class)->shouldIgnoreMissing()
            ->shouldReceive('get')->andReturn(new GetAccountResponse($destination));
    }
}

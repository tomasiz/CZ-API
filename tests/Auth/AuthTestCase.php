<?php

declare(strict_types=1);

namespace Casamiza\Tests\Auth;

use Casamiza\Domain\Audit\AuditLogRepositoryInterface;
use Casamiza\Domain\Auth\AuthUserRepositoryInterface;
use Casamiza\Domain\Auth\LoginAttemptRepositoryInterface;
use Casamiza\Domain\Auth\PasswordResetNotifierInterface;
use Casamiza\Domain\Auth\RefreshTokenRepositoryInterface;
use Casamiza\Domain\Company\CompanySettingsRepositoryInterface;
use Casamiza\Domain\Company\LogoStorageInterface;
use Casamiza\Domain\Cost\BeyondFeeRepositoryInterface;
use Casamiza\Domain\Cost\BeyondFileStorageInterface;
use Casamiza\Domain\Cost\BeyondStatementRepositoryInterface;
use Casamiza\Domain\Cost\ExchangeRatesInterface;
use Casamiza\Domain\Cost\GuestyCostFileStorageInterface;
use Casamiza\Domain\Cost\GuestyCostRepositoryInterface;
use Casamiza\Domain\Dashboard\DashboardRepositoryInterface;
use Casamiza\Domain\Extra\ExtraRepositoryInterface;
use Casamiza\Domain\Guest\GuestAccessTokenRepositoryInterface;
use Casamiza\Domain\Integration\IntegrationRepositoryInterface;
use Casamiza\Domain\Invoice\Document\DocumentRendererInterface;
use Casamiza\Domain\Invoice\InvoiceFileStorageInterface;
use Casamiza\Domain\Invoice\InvoiceRepositoryInterface;
use Casamiza\Domain\Knowledge\KnowledgeCategoryRepositoryInterface;
use Casamiza\Domain\Knowledge\MediaProcessorInterface;
use Casamiza\Domain\Knowledge\PropertyKnowledgeRepositoryInterface;
use Casamiza\Domain\Order\OrderRepositoryInterface;
use Casamiza\Domain\Owner\OwnerRepositoryInterface;
use Casamiza\Domain\OwnerStats\OwnerStatsRepositoryInterface;
use Casamiza\Domain\Property\CoverFetcherInterface;
use Casamiza\Domain\Property\CoverStorageInterface;
use Casamiza\Domain\Property\MediaStorageInterface;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\Statement\InvoicedMonthsInterface;
use Casamiza\Domain\Statement\StatementRepositoryInterface;
use Casamiza\Domain\Stock\StockAdjustmentRepositoryInterface;
use Casamiza\Domain\Stock\StockCommitmentsInterface;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use Casamiza\Domain\Team\InvitationNotifierInterface;
use Casamiza\Domain\Team\UserTokenRepositoryInterface;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\User\Role;
use Casamiza\Domain\User\User;
use Casamiza\Domain\User\UserRepositoryInterface;
use Casamiza\Domain\Webhook\WebhookEndpointRepositoryInterface;
use Casamiza\Infrastructure\Persistence\Database;
use Casamiza\Infrastructure\Security\PasswordHasher;
use Casamiza\Kernel;
use Casamiza\Shared\AfterResponse;
use Casamiza\Shared\Pause;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Casamiza\Tests\AppTestCase;
use Casamiza\Tests\Support\FakeCoverFetcher;
use Casamiza\Tests\Support\FakeDocumentRenderer;
use Casamiza\Tests\Support\FakeExchangeRates;
use Casamiza\Tests\Support\FakeMediaProcessor;
use Casamiza\Tests\Support\FixedClock;
use Casamiza\Tests\Support\ImmediateAfterResponse;
use Casamiza\Tests\Support\ImmediateTransaction;
use Casamiza\Tests\Support\InMemoryAuditLog;
use Casamiza\Tests\Support\InMemoryBeyondFees;
use Casamiza\Tests\Support\InMemoryBeyondFiles;
use Casamiza\Tests\Support\InMemoryBeyondStatements;
use Casamiza\Tests\Support\InMemoryCompanySettings;
use Casamiza\Tests\Support\InMemoryCoverStorage;
use Casamiza\Tests\Support\InMemoryDashboard;
use Casamiza\Tests\Support\InMemoryExtras;
use Casamiza\Tests\Support\InMemoryGuestAccessTokens;
use Casamiza\Tests\Support\InMemoryGuestyCostFiles;
use Casamiza\Tests\Support\InMemoryGuestyCosts;
use Casamiza\Tests\Support\InMemoryIntegrations;
use Casamiza\Tests\Support\InMemoryInvitationNotifier;
use Casamiza\Tests\Support\InMemoryInvoiceFiles;
use Casamiza\Tests\Support\InMemoryInvoices;
use Casamiza\Tests\Support\InMemoryKnowledgeCategories;
use Casamiza\Tests\Support\InMemoryLoginAttempts;
use Casamiza\Tests\Support\InMemoryLogoStorage;
use Casamiza\Tests\Support\InMemoryMediaStorage;
use Casamiza\Tests\Support\InMemoryOrders;
use Casamiza\Tests\Support\InMemoryOwners;
use Casamiza\Tests\Support\InMemoryOwnerStats;
use Casamiza\Tests\Support\InMemoryPasswordResetNotifier;
use Casamiza\Tests\Support\InMemoryProperties;
use Casamiza\Tests\Support\InMemoryPropertyKnowledge;
use Casamiza\Tests\Support\InMemoryPropertyMedia;
use Casamiza\Tests\Support\InMemoryRefreshTokens;
use Casamiza\Tests\Support\InMemoryReservations;
use Casamiza\Tests\Support\InMemoryServices;
use Casamiza\Tests\Support\InMemoryStatements;
use Casamiza\Tests\Support\InMemoryStockAdjustments;
use Casamiza\Tests\Support\InMemoryStockCommitments;
use Casamiza\Tests\Support\InMemoryStockItems;
use Casamiza\Tests\Support\InMemoryTenants;
use Casamiza\Tests\Support\InMemoryUsers;
use Casamiza\Tests\Support\InMemoryUserTokens;
use Casamiza\Tests\Support\InMemoryWebhookEndpoints;
use Casamiza\Tests\Support\InvoicedMonths;
use Casamiza\Tests\Support\RecordingPause;
use Casamiza\Tests\Support\StripeOverGuzzle;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Stripe\ApiRequestor;

/** Application câblée sur des dépôts en mémoire, avec deux tenants et une horloge figée. */
abstract class AuthTestCase extends AppTestCase
{
    protected const PASSWORD = 'a-long-test-password';

    protected FixedClock $clock;
    protected InMemoryUsers $users;
    protected InMemoryTenants $tenants;
    protected InMemoryRefreshTokens $refreshTokens;
    protected InMemoryLoginAttempts $attempts;
    protected InMemoryUserTokens $userTokens;
    protected InMemoryAuditLog $audit;
    protected InMemoryInvitationNotifier $notifier;
    protected InMemoryPasswordResetNotifier $resetNotifier;
    protected ImmediateAfterResponse $afterResponse;
    protected InMemoryIntegrations $integrations;
    protected InMemoryOwners $owners;
    protected InMemoryProperties $properties;
    protected InMemoryReservations $reservations;
    protected InMemoryExtras $extras;
    protected InMemoryStatements $statements;
    protected InvoicedMonths $invoiced;
    protected InMemoryInvoices $invoices;
    protected InMemoryInvoiceFiles $invoiceFiles;
    protected InMemoryDashboard $dashboard;
    protected InMemoryOwnerStats $ownerStats;
    protected InMemoryBeyondFees $beyondFees;
    protected InMemoryBeyondStatements $beyondStatements;
    protected InMemoryBeyondFiles $beyondFiles;
    protected InMemoryGuestyCosts $guestyCosts;
    protected InMemoryGuestyCostFiles $guestyCostFiles;
    protected FakeExchangeRates $exchangeRates;
    protected InMemoryCompanySettings $company;
    protected InMemoryLogoStorage $logos;
    protected InMemoryCoverStorage $covers;
    protected InMemoryPropertyMedia $propertyMedia;
    protected InMemoryKnowledgeCategories $knowledgeCategories;
    protected InMemoryPropertyKnowledge $propertyKnowledge;
    protected InMemoryMediaStorage $mediaStorage;
    protected FakeCoverFetcher $coverFetcher;
    protected InMemoryGuestAccessTokens $guestTokens;
    protected InMemoryWebhookEndpoints $webhookEndpoints;
    protected RecordingPause $pause;
    protected InMemoryServices $services;
    protected InMemoryStockItems $stockItems;
    protected InMemoryStockAdjustments $stockAdjustments;
    protected InMemoryStockCommitments $stockCommitments;
    protected InMemoryOrders $orders;
    protected FakeDocumentRenderer $renderer;
    protected TenantContext $context;

    /** Réponses de l'API des services tiers (aucun appel réseau réel dans les tests). */
    protected MockHandler $thirdParty;

    /** @var \ArrayObject<int, array{request: \Psr\Http\Message\RequestInterface}> appels envoyés aux services tiers */
    protected \ArrayObject $thirdPartyCalls;

    /** @return list<string> chemins appelés sur les services tiers, dans l'ordre */
    protected function thirdPartyPaths(): array
    {
        return array_values(array_map(
            static fn(array $call): string => $call['request']->getUri()->getPath(),
            $this->thirdPartyCalls->getArrayCopy(),
        ));
    }

    /** @var App<\Psr\Container\ContainerInterface|null> */
    protected App $app;

    /** @return array<string, mixed> réglages qu'un test remplace (voir `AppTestCase::settings()`) */
    protected function settingsOverrides(): array
    {
        return [];
    }

    /** @return array<string, mixed> définitions du conteneur qu'un test remplace */
    protected function containerOverrides(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $context = new TenantContext();
        $this->context = $context;
        $this->tenants = new InMemoryTenants();
        $this->users = new InMemoryUsers($context, $this->tenants);
        $this->refreshTokens = new InMemoryRefreshTokens();
        $this->attempts = new InMemoryLoginAttempts();
        $this->userTokens = new InMemoryUserTokens();
        $this->audit = new InMemoryAuditLog($context);
        $this->notifier = new InMemoryInvitationNotifier();
        $this->resetNotifier = new InMemoryPasswordResetNotifier($context);
        $this->afterResponse = new ImmediateAfterResponse();
        $this->integrations = new InMemoryIntegrations($context);
        $this->owners = new InMemoryOwners($context);
        $this->properties = new InMemoryProperties($context);
        $this->reservations = new InMemoryReservations($context, $this->owners, $this->properties);
        $this->extras = new InMemoryExtras($context);
        $this->statements = new InMemoryStatements($context);
        $this->invoices = new InMemoryInvoices($context, $this->properties);
        $this->invoiceFiles = new InMemoryInvoiceFiles();
        $this->dashboard = new InMemoryDashboard($context, $this->invoices, $this->properties, $this->owners);
        $this->ownerStats = new InMemoryOwnerStats($context, $this->invoices, $this->properties, $this->reservations, $this->owners);
        $this->beyondFees = new InMemoryBeyondFees($context, $this->reservations);
        $this->beyondStatements = new InMemoryBeyondStatements($context);
        $this->beyondFiles = new InMemoryBeyondFiles($context);
        $this->guestyCosts = new InMemoryGuestyCosts($context);
        $this->guestyCostFiles = new InMemoryGuestyCostFiles($context);
        $this->exchangeRates = new FakeExchangeRates();
        $this->invoiced = new InvoicedMonths($this->invoices, $context);
        $this->company = new InMemoryCompanySettings($context);
        $this->logos = new InMemoryLogoStorage();
        $this->covers = new InMemoryCoverStorage();
        $this->propertyMedia = new InMemoryPropertyMedia($context);
        $this->knowledgeCategories = new InMemoryKnowledgeCategories($context);
        $this->propertyKnowledge = new InMemoryPropertyKnowledge($context);
        $this->mediaStorage = new InMemoryMediaStorage();
        $this->coverFetcher = new FakeCoverFetcher();
        $this->guestTokens = new InMemoryGuestAccessTokens();
        $this->webhookEndpoints = new InMemoryWebhookEndpoints();
        $this->pause = new RecordingPause();
        $this->services = new InMemoryServices($context);
        $this->stockItems = new InMemoryStockItems($context);
        $this->stockAdjustments = new InMemoryStockAdjustments($context);
        $this->stockCommitments = new InMemoryStockCommitments($context);
        $this->orders = new InMemoryOrders($context, $this->reservations, $this->properties);
        $this->renderer = new FakeDocumentRenderer();
        $this->thirdParty = new MockHandler();
        $calls = new \ArrayObject();
        $this->thirdPartyCalls = $calls;
        $stack = HandlerStack::create($this->thirdParty);
        $stack->push(Middleware::history($calls));
        // La bibliothèque Stripe a son propre client HTTP, global : on le remplace par le même faux serveur.
        ApiRequestor::setHttpClient(new StripeOverGuzzle(new Client(['handler' => $stack])));

        $this->tenants->add(new Tenant('tenant-a', 'Conciergerie A', 'alpha'));
        $this->tenants->add(new Tenant('tenant-b', 'Conciergerie B', 'beta'));
        $hasher = new PasswordHasher(['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        $hash = $hasher->hash(self::PASSWORD);
        $this->users->add(new User('user-admin', 'tenant-a', 'Alice', 'Admin', 'alice@a.test', $hash, Role::Admin));
        $this->users->add(new User('user-manager', 'tenant-a', 'Marc', 'Manager', 'marc@a.test', $hash, Role::Manager));
        $this->users->add(new User('user-b', 'tenant-b', 'Bob', 'Autre', 'bob@b.test', $hash, Role::Admin));
        $this->users->add(new User('user-admin2', 'tenant-a', 'Zoé', 'Admin', 'zoe@a.test', $hash, Role::Admin));

        $settings = $this->settings(overrides: $this->settingsOverrides());
        $definitions = [
            Database::class => new Database($settings, new PDO('sqlite::memory:')),
            ClockInterface::class => $this->clock,
            TenantContext::class => $context,
            PasswordHasher::class => $hasher,
            AuthUserRepositoryInterface::class => $this->users,
            UserRepositoryInterface::class => $this->users,
            TenantRepositoryInterface::class => $this->tenants,
            RefreshTokenRepositoryInterface::class => $this->refreshTokens,
            LoginAttemptRepositoryInterface::class => $this->attempts,
            UserTokenRepositoryInterface::class => $this->userTokens,
            AuditLogRepositoryInterface::class => $this->audit,
            InvitationNotifierInterface::class => $this->notifier,
            PasswordResetNotifierInterface::class => $this->resetNotifier,
            AfterResponse::class => $this->afterResponse,
            IntegrationRepositoryInterface::class => $this->integrations,
            OwnerRepositoryInterface::class => $this->owners,
            PropertyRepositoryInterface::class => $this->properties,
            ReservationRepositoryInterface::class => $this->reservations,
            ExtraRepositoryInterface::class => $this->extras,
            StatementRepositoryInterface::class => $this->statements,
            InvoiceRepositoryInterface::class => $this->invoices,
            InvoiceFileStorageInterface::class => $this->invoiceFiles,
            DashboardRepositoryInterface::class => $this->dashboard,
            OwnerStatsRepositoryInterface::class => $this->ownerStats,
            BeyondFeeRepositoryInterface::class => $this->beyondFees,
            BeyondStatementRepositoryInterface::class => $this->beyondStatements,
            BeyondFileStorageInterface::class => $this->beyondFiles,
            GuestyCostRepositoryInterface::class => $this->guestyCosts,
            GuestyCostFileStorageInterface::class => $this->guestyCostFiles,
            ExchangeRatesInterface::class => $this->exchangeRates,
            InvoicedMonthsInterface::class => $this->invoiced,
            CompanySettingsRepositoryInterface::class => $this->company,
            LogoStorageInterface::class => $this->logos,
            CoverStorageInterface::class => $this->covers,
            PropertyMediaRepositoryInterface::class => $this->propertyMedia,
            KnowledgeCategoryRepositoryInterface::class => $this->knowledgeCategories,
            PropertyKnowledgeRepositoryInterface::class => $this->propertyKnowledge,
            MediaProcessorInterface::class => new FakeMediaProcessor(),
            MediaStorageInterface::class => $this->mediaStorage,
            CoverFetcherInterface::class => $this->coverFetcher,
            GuestAccessTokenRepositoryInterface::class => $this->guestTokens,
            WebhookEndpointRepositoryInterface::class => $this->webhookEndpoints,
            Pause::class => $this->pause,
            ServiceRepositoryInterface::class => $this->services,
            StockItemRepositoryInterface::class => $this->stockItems,
            StockAdjustmentRepositoryInterface::class => $this->stockAdjustments,
            StockCommitmentsInterface::class => $this->stockCommitments,
            OrderRepositoryInterface::class => $this->orders,
            DocumentRendererInterface::class => $this->renderer,
            ClientInterface::class => new Client(['handler' => $stack]),
            Transaction::class => new ImmediateTransaction(),
        ];
        $this->app = Kernel::createApp($settings, $this->containerOverrides() + $definitions, compileContainer: false);
    }

    /** @return array<string, string> */
    protected function browser(): array
    {
        return ['Origin' => self::ORIGIN];
    }

    protected function login(string $email = 'alice@a.test', string $password = self::PASSWORD): ResponseInterface
    {
        return $this->request($this->app, 'POST', '/v1/auth/login', $this->browser(), ['email' => $email, 'password' => $password]);
    }

    protected function accessToken(string $email = 'alice@a.test'): string
    {
        $data = $this->json($this->login($email))['data'];
        self::assertIsArray($data);

        return (string) $data['accessToken'];
    }

    /** @return array<string, string> */
    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    protected function refreshCookie(ResponseInterface $response): string
    {
        foreach ($response->getHeader('Set-Cookie') as $line) {
            if (preg_match('/^refresh_token=([^;]*);/', $line, $m)) {
                return $m[1];
            }
        }
        self::fail('Cookie refresh_token absent.');
    }

    protected function refresh(string $cookie): ResponseInterface
    {
        return $this->request($this->app, 'POST', '/v1/auth/refresh', $this->browser(), null, ['refresh_token' => $cookie]);
    }

    protected function errorCode(ResponseInterface $response): string
    {
        $error = $this->json($response)['error'];
        self::assertIsArray($error);

        return (string) $error['code'];
    }
}

<?php

declare(strict_types=1);

use Casamiza\Domain\Audit\AuditLog;
use Casamiza\Domain\Audit\AuditLogInterface;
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
use Casamiza\Domain\Guesty\GuestyAccountInterface;
use Casamiza\Domain\Guesty\GuestyDirectoryInterface;
use Casamiza\Domain\Guesty\GuestyLinkPublisherInterface;
use Casamiza\Domain\Guesty\GuestyReservationsInterface;
use Casamiza\Domain\Integration\IntegrationRepositoryInterface;
use Casamiza\Domain\Integration\ProviderRegistry;
use Casamiza\Domain\Invoice\Document\DocumentRendererInterface;
use Casamiza\Domain\Invoice\InvoiceFileStorageInterface;
use Casamiza\Domain\Invoice\InvoiceRepositoryInterface;
use Casamiza\Domain\Invoice\InvoiceRepositoryInvoicedMonths;
use Casamiza\Domain\Knowledge\KnowledgeCategoryRepositoryInterface;
use Casamiza\Domain\Knowledge\MediaProcessorInterface;
use Casamiza\Domain\Knowledge\PropertyKnowledgeRepositoryInterface;
use Casamiza\Domain\Mail\MailerInterface;
use Casamiza\Domain\Order\OrderRepositoryInterface;
use Casamiza\Domain\Order\SaleStockCommitments;
use Casamiza\Domain\Owner\OwnerRepositoryInterface;
use Casamiza\Domain\OwnerStats\OwnerStatsRepositoryInterface;
use Casamiza\Domain\Payment\CheckoutGatewayInterface;
use Casamiza\Domain\Payment\PaymentDomainGatewayInterface;
use Casamiza\Domain\Payment\WebhookVerifierInterface;
use Casamiza\Domain\Property\CoverFetcherInterface;
use Casamiza\Domain\Property\CoverStorageInterface;
use Casamiza\Domain\Property\MediaStorageInterface;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Reservation\StripeFeesGatewayInterface;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\Statement\InvoicedMonthsInterface;
use Casamiza\Domain\Statement\StatementRepositoryInterface;
use Casamiza\Domain\Stock\StockAdjustmentRepositoryInterface;
use Casamiza\Domain\Stock\StockCommitmentsInterface;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use Casamiza\Domain\Team\InvitationNotifierInterface;
use Casamiza\Domain\Team\UserTokenRepositoryInterface;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\User\UserRepositoryInterface;
use Casamiza\Domain\Webhook\WebhookEndpointRepositoryInterface;
use Casamiza\Infrastructure\Integration\FrankfurterExchangeRates;
use Casamiza\Infrastructure\Integration\GuestyClient;
use Casamiza\Infrastructure\Integration\GuestyCoverFetcher;
use Casamiza\Infrastructure\Integration\GuestyProvider;
use Casamiza\Infrastructure\Integration\MailerSendProvider;
use Casamiza\Infrastructure\Integration\StripeCheckoutClient;
use Casamiza\Infrastructure\Integration\StripeClient;
use Casamiza\Infrastructure\Integration\StripePaymentDomainClient;
use Casamiza\Infrastructure\Integration\StripeProvider;
use Casamiza\Infrastructure\Integration\StripeWebhookVerifier;
use Casamiza\Infrastructure\Mail\MailerSendInvitationNotifier;
use Casamiza\Infrastructure\Mail\MailerSendMailer;
use Casamiza\Infrastructure\Mail\MailerSendPasswordResetNotifier;
use Casamiza\Infrastructure\Media\FfmpegMediaProcessor;
use Casamiza\Infrastructure\Pdf\PdfDocumentRenderer;
use Casamiza\Infrastructure\Pdf\PdfFontDirectory;
use Casamiza\Infrastructure\Persistence\PdoAuditLogRepository;
use Casamiza\Infrastructure\Persistence\PdoAuthUserRepository;
use Casamiza\Infrastructure\Persistence\PdoBeyondFeeRepository;
use Casamiza\Infrastructure\Persistence\PdoBeyondStatementRepository;
use Casamiza\Infrastructure\Persistence\PdoCompanySettingsRepository;
use Casamiza\Infrastructure\Persistence\PdoDashboardRepository;
use Casamiza\Infrastructure\Persistence\PdoExtraRepository;
use Casamiza\Infrastructure\Persistence\PdoGuestAccessTokenRepository;
use Casamiza\Infrastructure\Persistence\PdoGuestyCostRepository;
use Casamiza\Infrastructure\Persistence\PdoIntegrationRepository;
use Casamiza\Infrastructure\Persistence\PdoInvoiceRepository;
use Casamiza\Infrastructure\Persistence\PdoKnowledgeCategoryRepository;
use Casamiza\Infrastructure\Persistence\PdoLoginAttemptRepository;
use Casamiza\Infrastructure\Persistence\PdoOrderRepository;
use Casamiza\Infrastructure\Persistence\PdoOwnerRepository;
use Casamiza\Infrastructure\Persistence\PdoOwnerStatsRepository;
use Casamiza\Infrastructure\Persistence\PdoPropertyKnowledgeRepository;
use Casamiza\Infrastructure\Persistence\PdoPropertyMediaRepository;
use Casamiza\Infrastructure\Persistence\PdoPropertyRepository;
use Casamiza\Infrastructure\Persistence\PdoRefreshTokenRepository;
use Casamiza\Infrastructure\Persistence\PdoReservationRepository;
use Casamiza\Infrastructure\Persistence\PdoServiceRepository;
use Casamiza\Infrastructure\Persistence\PdoStatementRepository;
use Casamiza\Infrastructure\Persistence\PdoStockAdjustmentRepository;
use Casamiza\Infrastructure\Persistence\PdoStockItemRepository;
use Casamiza\Infrastructure\Persistence\PdoTenantRepository;
use Casamiza\Infrastructure\Persistence\PdoTransaction;
use Casamiza\Infrastructure\Persistence\PdoUserRepository;
use Casamiza\Infrastructure\Persistence\PdoUserTokenRepository;
use Casamiza\Infrastructure\Persistence\PdoWebhookEndpointRepository;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Infrastructure\Storage\FileBeyondStorage;
use Casamiza\Infrastructure\Storage\FileCoverStorage;
use Casamiza\Infrastructure\Storage\FileGuestyCostStorage;
use Casamiza\Infrastructure\Storage\FileInvoiceStorage;
use Casamiza\Infrastructure\Storage\FileLogoStorage;
use Casamiza\Infrastructure\Storage\FileMediaStorage;
use Casamiza\Shared\AfterResponse;
use Casamiza\Shared\Pause;
use Casamiza\Shared\RequestContext;
use Casamiza\Shared\Settings;
use Casamiza\Shared\ShutdownAfterResponse;
use Casamiza\Shared\SleepPause;
use Casamiza\Shared\SystemClock;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;

use function DI\get;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;

return [
    ResponseFactoryInterface::class => get(ResponseFactory::class),
    ClockInterface::class => get(SystemClock::class),

    AuditLogRepositoryInterface::class => get(PdoAuditLogRepository::class),
    AuditLogInterface::class => get(AuditLog::class),
    AuthUserRepositoryInterface::class => get(PdoAuthUserRepository::class),
    RefreshTokenRepositoryInterface::class => get(PdoRefreshTokenRepository::class),
    LoginAttemptRepositoryInterface::class => get(PdoLoginAttemptRepository::class),
    TenantRepositoryInterface::class => get(PdoTenantRepository::class),
    GuestAccessTokenRepositoryInterface::class => get(PdoGuestAccessTokenRepository::class),
    WebhookEndpointRepositoryInterface::class => get(PdoWebhookEndpointRepository::class),
    ServiceRepositoryInterface::class => get(PdoServiceRepository::class),
    StockItemRepositoryInterface::class => get(PdoStockItemRepository::class),
    StockAdjustmentRepositoryInterface::class => get(PdoStockAdjustmentRepository::class),
    OrderRepositoryInterface::class => get(PdoOrderRepository::class),
    CheckoutGatewayInterface::class => get(StripeCheckoutClient::class),
    WebhookVerifierInterface::class => get(StripeWebhookVerifier::class),
    StockCommitmentsInterface::class => get(SaleStockCommitments::class),
    UserRepositoryInterface::class => get(PdoUserRepository::class),
    UserTokenRepositoryInterface::class => get(PdoUserTokenRepository::class),
    InvitationNotifierInterface::class => get(MailerSendInvitationNotifier::class),
    PasswordResetNotifierInterface::class => get(MailerSendPasswordResetNotifier::class),
    AfterResponse::class => get(ShutdownAfterResponse::class),
    Transaction::class => get(PdoTransaction::class),

    IntegrationRepositoryInterface::class => get(PdoIntegrationRepository::class),
    GuestyDirectoryInterface::class => get(GuestyClient::class),
    GuestyReservationsInterface::class => get(GuestyClient::class),
    GuestyAccountInterface::class => get(GuestyClient::class),
    GuestyLinkPublisherInterface::class => get(GuestyClient::class),
    Pause::class => get(SleepPause::class),
    StripeFeesGatewayInterface::class => get(StripeClient::class),
    OwnerRepositoryInterface::class => get(PdoOwnerRepository::class),
    PropertyRepositoryInterface::class => get(PdoPropertyRepository::class),
    PropertyMediaRepositoryInterface::class => get(PdoPropertyMediaRepository::class),
    KnowledgeCategoryRepositoryInterface::class => get(PdoKnowledgeCategoryRepository::class),
    PropertyKnowledgeRepositoryInterface::class => get(PdoPropertyKnowledgeRepository::class),
    // `ffmpeg` / `ffprobe` du serveur (HEIC, vidéos) ; chemins surchargeables par FFMPEG_BIN / FFPROBE_BIN.
    MediaProcessorInterface::class => static fn(): FfmpegMediaProcessor => new FfmpegMediaProcessor(
        (string) ($_ENV['FFMPEG_BIN'] ?? 'ffmpeg'),
        (string) ($_ENV['FFPROBE_BIN'] ?? 'ffprobe'),
        '',
        (string) ($_ENV['HEIF_CONVERT_BIN'] ?? 'heif-convert'),
    ),
    MediaStorageInterface::class => static fn(ContainerInterface $c): FileMediaStorage => new FileMediaStorage($c->get(Settings::class)->projectRoot . '/storage'),
    ReservationRepositoryInterface::class => get(PdoReservationRepository::class),
    ExtraRepositoryInterface::class => get(PdoExtraRepository::class),
    StatementRepositoryInterface::class => get(PdoStatementRepository::class),
    InvoiceRepositoryInterface::class => get(PdoInvoiceRepository::class),
    InvoicedMonthsInterface::class => get(InvoiceRepositoryInvoicedMonths::class),
    DashboardRepositoryInterface::class => get(PdoDashboardRepository::class),
    OwnerStatsRepositoryInterface::class => get(PdoOwnerStatsRepository::class),
    BeyondFeeRepositoryInterface::class => get(PdoBeyondFeeRepository::class),
    BeyondStatementRepositoryInterface::class => get(PdoBeyondStatementRepository::class),
    BeyondFileStorageInterface::class => static fn(ContainerInterface $c): FileBeyondStorage => new FileBeyondStorage($c->get(Settings::class)->projectRoot . '/storage', $c->get(TenantContext::class)),
    GuestyCostRepositoryInterface::class => get(PdoGuestyCostRepository::class),
    GuestyCostFileStorageInterface::class => static fn(ContainerInterface $c): FileGuestyCostStorage => new FileGuestyCostStorage($c->get(Settings::class)->projectRoot . '/storage', $c->get(TenantContext::class)),
    ExchangeRatesInterface::class => get(FrankfurterExchangeRates::class),
    CompanySettingsRepositoryInterface::class => get(PdoCompanySettingsRepository::class),
    InvoiceFileStorageInterface::class => static fn(ContainerInterface $c): FileInvoiceStorage => new FileInvoiceStorage($c->get(Settings::class)->projectRoot . '/storage', $c->get(TenantContext::class)),
    LogoStorageInterface::class => static fn(ContainerInterface $c): FileLogoStorage => new FileLogoStorage($c->get(Settings::class)->projectRoot . '/storage'),
    CoverStorageInterface::class => static fn(ContainerInterface $c): FileCoverStorage => new FileCoverStorage($c->get(Settings::class)->projectRoot . '/storage'),
    CoverFetcherInterface::class => static fn(ContainerInterface $c): GuestyCoverFetcher => new GuestyCoverFetcher($c->get(ClientInterface::class)),
    DocumentRendererInterface::class => static fn(ContainerInterface $c): PdfDocumentRenderer => new PdfDocumentRenderer(
        new PdfFontDirectory($c->get(Settings::class)->projectRoot . '/resources/pdf/fonts', $c->get(Settings::class)->projectRoot . '/storage/cache'),
        $c->get(Settings::class)->projectRoot . '/resources/pdf/images/specimen.png',
    ),
    ClientInterface::class => static fn(): Client => new Client(),
    Encryptor::class => static fn(ContainerInterface $c): Encryptor => new Encryptor($c->get(Settings::class)->encryptionKey),
    // Services tiers pris en charge : ajouter ici chaque nouveau fournisseur (Pennylane…).
    ProviderRegistry::class => static fn(ContainerInterface $c): ProviderRegistry => new ProviderRegistry([
        $c->get(GuestyProvider::class),
        $c->get(MailerSendProvider::class),
        $c->get(StripeProvider::class),
    ]),
    PaymentDomainGatewayInterface::class => get(StripePaymentDomainClient::class),
    MailerInterface::class => get(MailerSendMailer::class),

    LoggerInterface::class => static function (ContainerInterface $c): Logger {
        $settings = $c->get(Settings::class);
        $request = $c->get(RequestContext::class);
        $tenant = $c->get(TenantContext::class);

        $handler = new RotatingFileHandler($settings->logPath, 14, Logger::toMonologLevel($settings->logLevel));
        $handler->setFormatter(new JsonFormatter());

        $logger = new Logger('casamiza', [$handler]);
        // Corrèle chaque ligne de log à la requête et au tenant, sans jamais y mettre de donnée personnelle.
        $logger->pushProcessor(static function (LogRecord $record) use ($request, $tenant): LogRecord {
            return $record->with(extra: $record->extra + [
                'request_id' => $request->requestId(),
                'tenant_id' => $tenant->idOrNull(),
            ]);
        });

        return $logger;
    },
];

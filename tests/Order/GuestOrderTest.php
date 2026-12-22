<?php

declare(strict_types=1);

namespace Casamiza\Tests\Order;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Order\PaymentStatus;
use Casamiza\Domain\Order\SaleStatus;
use Casamiza\Domain\Order\SaleStockCommitments;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\ServiceStockLine;
use Casamiza\Domain\Service\SlotKind;
use Casamiza\Domain\Stock\StockCommitmentsInterface;
use Casamiza\Domain\Stock\StockItem;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;

use function DI\get;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * `POST /guest/orders` : prix, disponibilité et stock recalculés, un seul panier en attente par séjour, matériel retenu jusqu'à
 * l'échéance, session Stripe. Deux séjours du 10 au 13 octobre 2026 dans le même logement (horloge figée au 7).
 */
final class GuestOrderTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const GUEST_ORIGIN = 'http://alpha.localhost:5174';

    /** Les vraies ventes engagent le matériel. */
    protected function containerOverrides(): array
    {
        return [StockCommitmentsInterface::class => get(SaleStockCommitments::class)];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a', 'L-prop-a', null, 'Villa', '', 0.0, 0.0, null, guide: new PropertyGuide(beds: 4, timezone: 'Europe/Paris')));
        $this->reservation('res-a');
        $this->reservation('res-b');
        $this->stockItems->add(new StockItem('lit', 'Lit', 1, 0));
        $this->service('dodo', ServicePricing::Options, [$this->option('standard')], [new ServicePrice('standard', null, 1, 0.0, 35.0)], [new ServiceStockLine('standard', 'lit', 1)]);
        $this->service('panier', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 5.0, 20.0)], []);
        $this->context->reset();
        $this->connectStripe();
    }

    public function testAnOrderFreezesTheSalesAndOpensAStripeSession(): void
    {
        $this->thirdParty->append($this->session('cs_1'));

        $response = $this->order('res-a', [['serviceId' => 'dodo', 'optionId' => 'standard'], ['serviceId' => 'panier', 'quantity' => 2]]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertEquals(80.0, $data['amount']);
        self::assertSame('cs_1_secret', $data['clientSecret']);
        self::assertSame('pk_test_abc', $data['publishableKey']);
        self::assertSame('jean.dupont@example.com', $data['email']);

        $order = $this->only('res-a');
        self::assertSame($data['orderId'], $order->id);
        self::assertSame(PaymentStatus::Awaiting, $order->paymentStatus);
        self::assertSame('cs_1', $order->checkoutSessionId);
        self::assertEquals($this->clock->now()->modify('+31 minutes'), $order->expiresAt);
        self::assertSame([35.0, 45.0], array_map(static fn($s): float => $s->total, $order->sales));
        self::assertSame(SaleStatus::Pending, $order->sales[0]->status);
        self::assertSame(['lit' => 1], $order->sales[0]->stock);

        $call = $this->stripeCall(0);
        self::assertSame('/v1/checkout/sessions', $call['path']);
        self::assertSame('order-' . $order->id, $call['idempotency']);
        self::assertSame('elements', $call['body']['ui_mode']);
        self::assertSame((string) $order->expiresAt?->getTimestamp(), $call['body']['expires_at']);
        self::assertSame('http://alpha.localhost:5174/commande/' . $order->id, $call['body']['return_url']);
        $lines = $call['body']['line_items'];
        self::assertIsArray($lines);
        self::assertSame(['3500', '4500'], array_map(static fn(array $l): string => $l['price_data']['unit_amount'], array_values($lines)));
    }

    public function testAnOptionCanBeOrderedSeveralTimesWithinTheFreeMaterial(): void
    {
        $this->context->set('tenant-a');
        $this->stockItems->add(new StockItem('chaise', 'Chaise', 2, 0));
        $this->service('repas', ServicePricing::Options, [$this->option('chaise-haute')], [new ServicePrice('chaise-haute', null, 1, 0.0, 15.0)], [new ServiceStockLine('chaise-haute', 'chaise', 1)]);
        $this->context->reset();

        $tooMany = $this->order('res-a', [['serviceId' => 'repas', 'optionId' => 'chaise-haute', 'quantity' => 3]]);
        self::assertSame('stock_unavailable', $this->errorCode($tooMany));

        $this->thirdParty->append($this->session('cs_1'));
        $response = $this->order('res-a', [['serviceId' => 'repas', 'optionId' => 'chaise-haute', 'quantity' => 2]]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $sale = $this->only('res-a')->sales[0];
        self::assertSame(2, $sale->quantity);
        self::assertSame(30.0, $sale->total);
        self::assertSame(['chaise' => 2], $sale->stock);
    }

    public function testATimeSlotIsOrderedOnceOnly(): void
    {
        $this->context->set('tenant-a');
        $this->services->add(new Service('early', new LocalizedText(['fr' => 'early']), new LocalizedText(), 'gift', 20.0, false, ServiceMoment::Arrival, 0, true, 1, null, ServicePricing::Options, SlotKind::EarlyCheckin, null, [$this->option('h14')], [new ServicePrice('h14', null, 1, 0.0, 20.0)], false, null, []));
        $this->context->reset();

        // Un créneau est toujours sur demande : il ne passe pas par le panier, quelle que soit la quantité.
        $response = $this->order('res-a', [['serviceId' => 'early', 'optionId' => 'h14', 'quantity' => 2]]);

        self::assertSame('service_mode_changed', $this->errorCode($response));
    }

    public function testMaterialHeldByAnUnpaidCartIsNotSoldTwiceUntilItExpires(): void
    {
        $this->thirdParty->append($this->session('cs_1'), $this->session('cs_2'));
        self::assertSame(201, $this->order('res-a', [['serviceId' => 'dodo', 'optionId' => 'standard']])->getStatusCode());

        $refused = $this->order('res-b', [['serviceId' => 'dodo', 'optionId' => 'standard']]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame('stock_unavailable', $this->errorCode($refused));

        $this->clock->advance('+32 minutes');
        self::assertSame(201, $this->order('res-b', [['serviceId' => 'dodo', 'optionId' => 'standard']])->getStatusCode());
    }

    public function testANewCartClosesThePreviousSessionAndReleasesItsMaterial(): void
    {
        $this->thirdParty->append($this->session('cs_1'), new Response(200, [], '{"id":"cs_1","object":"checkout.session","status":"expired"}'), $this->session('cs_2'));
        $this->order('res-a', [['serviceId' => 'dodo', 'optionId' => 'standard']]);

        $response = $this->order('res-a', [['serviceId' => 'dodo', 'optionId' => 'standard']]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('/v1/checkout/sessions/cs_1/expire', $this->stripeCall(1)['path']);
        $this->context->set('tenant-a');
        self::assertSame([PaymentStatus::Expired, PaymentStatus::Awaiting], array_map(static fn(Order $o): PaymentStatus => $o->paymentStatus, $this->orders->all()));
        $this->context->reset();
    }

    public function testAPreviousCartAlreadyPaidIsRecordedAndBlocksASecondPayment(): void
    {
        $paid = '{"id":"cs_1","object":"checkout.session","status":"complete","payment_status":"paid","payment_intent":"pi_1"}';
        $this->thirdParty->append(
            $this->session('cs_1'),
            new Response(400, [], '{"error":{"type":"invalid_request_error","message":"not open"}}'),
            new Response(200, [], $paid),
            new Response(200, [], $paid),
        );
        $this->order('res-a', [['serviceId' => 'panier']]);

        $response = $this->order('res-a', [['serviceId' => 'panier']]);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('order_already_paid', $this->errorCode($response));
        self::assertSame(PaymentStatus::Paid, $this->only('res-a')->paymentStatus);
    }

    public function testTheGuestListCatchesUpOnAPaymentAndShowsOnlyRealOrders(): void
    {
        $this->thirdParty->append(
            $this->session('cs_1'),
            new Response(200, [], '{"id":"cs_1","object":"checkout.session","status":"complete","payment_status":"paid","payment_intent":"pi_1"}'),
        );
        $this->order('res-a', [['serviceId' => 'panier']]);

        $orders = $this->orderList('res-a');

        self::assertCount(1, $orders);
        self::assertSame('paid', $orders[0]['status']);
        self::assertStringContainsString('"icon":"gift"', (string) json_encode($orders));
        self::assertStringNotContainsString('cs_1', (string) json_encode($orders));
        self::assertStringNotContainsString('pi_1', (string) json_encode($orders));
        // Celle d'un autre séjour n'apparaît pas.
        self::assertSame([], $this->orderList('res-b'));
    }

    public function testAnAbandonedCartDisappearsFromTheList(): void
    {
        $this->thirdParty->append($this->session('cs_1'), new Response(200, [], '{"id":"cs_1","object":"checkout.session","status":"expired","payment_status":"unpaid"}'));
        $this->order('res-a', [['serviceId' => 'panier']]);

        self::assertSame([], $this->orderList('res-a'));
        self::assertSame(PaymentStatus::Expired, $this->only('res-a')->paymentStatus);
    }

    /** @return list<array<string, mixed>> */
    private function orderList(string $reservationId): array
    {
        $response = $this->request($this->app, 'GET', '/v1/guest/orders', $this->guestHeaders($reservationId));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    public function testAStripeFailureCancelsTheOrderAndFreesTheMaterial(): void
    {
        $this->thirdParty->append(new Response(403, [], '{"error":{"type":"invalid_request_error","message":"no permission"}}'));

        $response = $this->order('res-a', [['serviceId' => 'dodo', 'optionId' => 'standard']]);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('payment_unavailable', $this->errorCode($response));
        self::assertSame(PaymentStatus::Cancelled, $this->only('res-a')->paymentStatus);
    }

    public function testWithoutStripeKeysNothingCanBeOrdered(): void
    {
        $this->context->set('tenant-a');
        $this->integrations->delete(\Casamiza\Domain\Integration\Provider::Stripe);
        $this->context->reset();

        $response = $this->order('res-a', [['serviceId' => 'panier']]);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('payment_unavailable', $this->errorCode($response));
    }

    public function testRequestsUnknownServicesAndBadLinesAreRefused(): void
    {
        $this->context->set('tenant-a');
        // Préavis de 30 jours : déjà dépassé, ce service n'est plus qu'une demande.
        $this->service('tard', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 10.0)], [], 720);
        $this->context->reset();

        $cases = [
            'service_mode_changed' => [['serviceId' => 'tard']],
            'service_unavailable' => [['serviceId' => 'inconnu']],
            'stock_unavailable' => [['serviceId' => 'dodo', 'optionId' => 'standard'], ['serviceId' => 'double', 'optionId' => 'x']],
        ];
        $this->context->set('tenant-a');
        $this->service('double', ServicePricing::Options, [$this->option('x')], [new ServicePrice('x', null, 1, 0.0, 1.0)], [new ServiceStockLine('x', 'lit', 1)]);
        $this->context->reset();
        foreach ($cases as $code => $items) {
            $response = $this->order('res-a', $items);
            self::assertSame(422, $response->getStatusCode(), $code);
            self::assertSame($code, $this->errorCode($response));
        }

        foreach ([
            [],
            [['serviceId' => 'dodo']],
            [['serviceId' => 'panier', 'optionId' => 'standard']],
            [['serviceId' => 'panier'], ['serviceId' => 'panier']],
            [['serviceId' => 'panier', 'price' => 1]],
        ] as $items) {
            $response = $this->order('res-a', $items);
            self::assertSame('validation_failed', $this->errorCode($response), (string) json_encode($items));
        }
        // Aucun de ces refus n'a appelé Stripe au-delà de la connexion des clés.
        self::assertCount(4, $this->thirdPartyCalls);
    }

    public function testAnotherTenantsServiceCannotBeOrdered(): void
    {
        $this->context->set('tenant-b');
        $this->service('chez-b', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 10.0)], []);
        $this->context->reset();

        self::assertSame('service_unavailable', $this->errorCode($this->order('res-a', [['serviceId' => 'chez-b']])));
    }

    /** @param non-empty-string $id */
    private function reservation(string $id): void
    {
        $now = $this->clock->now();
        $this->reservations->add(Reservation::fromGuesty($id, new GuestyReservation(
            'G-' . $id,
            'L-prop-a',
            'airbnb2',
            [],
            '',
            'Jean Dupont',
            $now->modify('+3 days'),
            $now->modify('+6 days'),
            3,
            2,
            100.0,
            10.0,
            0.0,
            0.0,
            0.0,
            0.0,
            0.0,
            0.0,
            [],
            [],
            guestEmail: 'jean.dupont@example.com',
        ), null, 'prop-a'));
    }

    /**
     * @param list<ServiceOption> $options
     * @param list<ServicePrice> $prices
     * @param list<ServiceStockLine> $stock
     */
    private function service(string $id, ServicePricing $pricing, array $options, array $prices, array $stock, int $noticeHours = 0): void
    {
        $this->services->add(new Service($id, new LocalizedText(['fr' => $id]), new LocalizedText(), 'gift', 20.0, false, ServiceMoment::Arrival, $noticeHours, true, 1, null, $pricing, null, null, $options, $prices, false, null, $stock));
    }

    private function option(string $id): ServiceOption
    {
        return new ServiceOption($id, new LocalizedText(['fr' => $id]), new LocalizedText(), null, false, []);
    }

    private function connectStripe(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            $this->thirdParty->append(new Response(200, [], '{"object":"list","data":[]}'));
        }
        $response = $this->request($this->app, 'PUT', '/v1/settings/integrations/stripe', $this->bearer($this->accessToken()), ['publishableKey' => 'pk_test_abc', 'secretKey' => 'rk_test_secret']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->context->reset();
    }

    private function session(string $id): Response
    {
        return new Response(200, [], (string) json_encode(['id' => $id, 'object' => 'checkout.session', 'client_secret' => $id . '_secret']));
    }

    /** @param list<array<string, mixed>> $items */
    private function order(string $reservationId, array $items): ResponseInterface
    {
        return $this->request($this->app, 'POST', '/v1/guest/orders', $this->guestHeaders($reservationId), ['items' => $items]);
    }

    /** @return array<string, string> */
    private function guestHeaders(string $reservationId): array
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $this->context->set('tenant-a');
        $url = $container->get(GuestAccessService::class)->linkFor($reservationId)->url;
        $this->context->reset();
        $session = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => self::GUEST_ORIGIN], ['token' => substr($url, -43)]);
        $data = $this->json($session)['data'];
        self::assertIsArray($data);

        return ['Origin' => self::GUEST_ORIGIN] + $this->bearer((string) $data['accessToken']);
    }

    private function only(string $reservationId): Order
    {
        $this->context->set('tenant-a');
        $orders = array_values(array_filter($this->orders->all(), static fn(Order $o): bool => $o->reservationId === $reservationId));
        $this->context->reset();
        self::assertCount(1, $orders);

        return $orders[0];
    }

    /** @return array{path: string, idempotency: string, body: array<array-key, mixed>} appel à Stripe après les quatre de la connexion */
    private function stripeCall(int $index): array
    {
        $request = $this->thirdPartyCalls->getArrayCopy()[4 + $index]['request'] ?? null;
        self::assertNotNull($request);
        parse_str((string) $request->getBody(), $body);

        return ['path' => $request->getUri()->getPath(), 'idempotency' => $request->getHeaderLine('Idempotency-Key'), 'body' => $body];
    }
}

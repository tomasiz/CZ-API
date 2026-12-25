<?php

declare(strict_types=1);

namespace Casamiza\Tests\Order;

use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Order\OrderOrigin;
use Casamiza\Domain\Order\PaymentMethod;
use Casamiza\Domain\Order\PaymentStatus;
use Casamiza\Domain\Order\Sale;
use Casamiza\Domain\Order\SaleStatus;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/** `GET /sales`, suivi d'une vente et annulation avec remboursement : droits, isolation, rejeux. */
final class SaleTest extends AuthTestCase
{
    use ResetsTenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        for ($i = 0; $i < 4; ++$i) {
            $this->thirdParty->append(new Response(200, [], '{"object":"list","data":[]}'));
        }
        $response = $this->request($this->app, 'PUT', '/v1/settings/integrations/stripe', $this->bearer($this->accessToken()), [
            'publishableKey' => 'pk_test_abc',
            'secretKey' => 'rk_test_secret',
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->context->reset();
        $this->addOrder('order-1', 'tenant-a', PaymentStatus::Paid, [$this->sale('sale-1', SaleStatus::Accepted), $this->sale('sale-2', SaleStatus::Accepted)]);
        $this->addOrder('order-cart', 'tenant-a', PaymentStatus::Awaiting, [$this->sale('sale-cart', SaleStatus::Pending)]);
        $this->addOrder('order-b', 'tenant-b', PaymentStatus::Paid, [$this->sale('sale-b', SaleStatus::Accepted)]);
    }

    public function testTheListShowsSoldSalesOfTheTenantOnly(): void
    {
        $response = $this->call('GET', '/v1/sales');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $sales = $this->data($response);
        self::assertEqualsCanonicalizing(['sale-1', 'sale-2'], array_column($sales, 'id'));
        self::assertSame('https://dashboard.stripe.com/test/payments/pi_order-1', $sales[0]['paymentUrl']);
        self::assertStringNotContainsString('rk_test_secret', (string) $response->getBody());
    }

    public function testAManagerFollowsASaleButSeesNoStripeLinkAndCannotCancel(): void
    {
        $manager = $this->accessToken('marc@a.test');
        $this->context->reset();

        $list = $this->data($this->call('GET', '/v1/sales', token: $manager));
        self::assertNull($list[0]['paymentUrl']);

        $response = $this->call('PATCH', '/v1/sales/sale-1', ['status' => 'done', 'note' => 'Posé dans la chambre', 'returned' => true], $manager);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $sale = $this->stored('sale-1');
        self::assertSame(SaleStatus::Done, $sale->status);
        self::assertSame('Posé dans la chambre', $sale->followUp->note);
        self::assertNotNull($sale->followUp->returnedAt);

        self::assertSame(403, $this->call('POST', '/v1/sales/sale-1/cancel', token: $manager)->getStatusCode());

        // Effacer une note et décocher sont des modifications à part entière.
        self::assertSame(200, $this->call('PATCH', '/v1/sales/sale-1', ['note' => ''], $manager)->getStatusCode());
        self::assertSame(200, $this->call('PATCH', '/v1/sales/sale-1', ['returned' => false], $manager)->getStatusCode());
        self::assertSame('', $this->stored('sale-1')->followUp->note);
        self::assertNull($this->stored('sale-1')->followUp->returnedAt);
    }

    public function testInvalidChangesAreRefused(): void
    {
        foreach ([[], ['status' => 'cancelled'], ['assigneeId' => 'inconnu'], ['total' => 1]] as $body) {
            self::assertSame(422, $this->call('PATCH', '/v1/sales/sale-1', $body)->getStatusCode(), (string) json_encode($body));
        }
        self::assertSame(SaleStatus::Accepted, $this->stored('sale-1')->status);
    }

    public function testCancellingAPaidSaleRefundsItsLineOnce(): void
    {
        $this->thirdParty->append(new Response(200, [], '{"id":"re_1","object":"refund","status":"pending"}'));

        $response = $this->call('POST', '/v1/sales/sale-1/cancel', ['refund' => true]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $call = ($this->thirdPartyCalls[4] ?? self::fail('no_refund_call'))['request'];
        self::assertSame('/v1/refunds', $call->getUri()->getPath());
        self::assertSame('refund-sale-1', $call->getHeaderLine('Idempotency-Key'));
        parse_str((string) $call->getBody(), $body);
        self::assertSame('pi_order-1', $body['payment_intent']);
        self::assertSame('2500', $body['amount']);
        $sale = $this->stored('sale-1');
        self::assertSame(SaleStatus::Cancelled, $sale->status);
        self::assertSame(25.0, $sale->followUp->refundedAmount);
        self::assertSame('re_1', $sale->followUp->refundId);
        self::assertSame(SaleStatus::Accepted, $this->stored('sale-2')->status);

        $again = $this->call('POST', '/v1/sales/sale-1/cancel', ['refund' => true]);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('sale_not_cancellable', $this->errorCode($again));
        self::assertCount(5, $this->thirdPartyCalls);
    }

    public function testARefusedRefundLeavesTheSaleAsItWas(): void
    {
        $this->thirdParty->append(new Response(400, [], '{"error":{"type":"invalid_request_error","code":"balance_insufficient"}}'));

        $response = $this->call('POST', '/v1/sales/sale-1/cancel', ['refund' => true]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('refund_refused', $this->errorCode($response));
        self::assertSame(SaleStatus::Accepted, $this->stored('sale-1')->status);
    }

    public function testCancellingWithoutRefundNeverCallsStripe(): void
    {
        self::assertSame(422, $this->call('POST', '/v1/sales/sale-1/cancel')->getStatusCode());

        $response = $this->call('POST', '/v1/sales/sale-1/cancel', ['refund' => false]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $sale = $this->stored('sale-1');
        self::assertSame(SaleStatus::Cancelled, $sale->status);
        self::assertNull($sale->followUp->refundStatus);
        self::assertSame(0.0, $sale->followUp->refundedAmount);
        self::assertCount(4, $this->thirdPartyCalls);
    }

    public function testASaleCancelledWithoutRefundCanBeRefundedLaterOnce(): void
    {
        // Une vente encore ouverte ne se rembourse pas sans être annulée.
        self::assertSame(409, $this->call('POST', '/v1/sales/sale-1/refund')->getStatusCode());
        self::assertSame(200, $this->call('POST', '/v1/sales/sale-1/cancel', ['refund' => false])->getStatusCode());
        $manager = $this->accessToken('marc@a.test');
        $this->context->reset();
        self::assertSame(403, $this->call('POST', '/v1/sales/sale-1/refund', token: $manager)->getStatusCode());

        $this->thirdParty->append(new Response(200, [], '{"id":"re_1","object":"refund","status":"succeeded"}'));
        $response = $this->call('POST', '/v1/sales/sale-1/refund');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(25.0, $this->stored('sale-1')->followUp->refundedAmount);
        self::assertSame('re_1', $this->stored('sale-1')->followUp->refundId);
        $again = $this->call('POST', '/v1/sales/sale-1/refund');
        self::assertSame('sale_not_refundable', $this->errorCode($again));
        self::assertCount(5, $this->thirdPartyCalls);
        self::assertSame(404, $this->call('POST', '/v1/sales/sale-b/refund')->getStatusCode());
    }

    public function testASaleOfAnotherTenantIsNotFound(): void
    {
        self::assertSame(404, $this->call('PATCH', '/v1/sales/sale-b', ['status' => 'done'])->getStatusCode());
        self::assertSame(404, $this->call('POST', '/v1/sales/sale-b/cancel', ['refund' => true])->getStatusCode());
    }

    /** @param ?array<string, mixed> $body */
    private function call(string $method, string $path, ?array $body = null, ?string $token = null): ResponseInterface
    {
        $token ??= $this->accessToken();
        $this->context->reset();
        $response = $this->request($this->app, $method, $path, $this->bearer($token), $body);
        $this->context->reset();

        return $response;
    }

    /** @return list<array<string, mixed>> */
    private function data(ResponseInterface $response): array
    {
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> */
        return array_values($data);
    }

    private function sale(string $id, SaleStatus $status): Sale
    {
        return new Sale($id, 'prop-a', 'service', null, $status, new LocalizedText(['fr' => 'Panier']), new LocalizedText(), null, 1, 25.0, 0.0, 1, 25.0, 20.0, ServiceMoment::Arrival, $this->clock->now(), ['lit' => 1]);
    }

    /** @param list<Sale> $sales */
    private function addOrder(string $id, string $tenantId, PaymentStatus $status, array $sales): void
    {
        $paid = $status === PaymentStatus::Paid;
        $this->context->set($tenantId);
        $this->orders->add(new Order($id, 'res-' . $id, OrderOrigin::GuestApp, PaymentMethod::Online, $status, 25.0 * count($sales), 'cs_' . $id, $this->clock->now(), $this->clock->now(), $sales, $paid ? 'pi_' . $id : null, $paid ? $this->clock->now() : null));
        $this->context->reset();
    }

    private function stored(string $saleId): Sale
    {
        $this->context->set('tenant-a');
        $order = $this->orders->findBySaleId($saleId);
        $this->context->reset();
        $sale = array_find($order->sales ?? [], static fn(Sale $s): bool => $s->id === $saleId);
        self::assertNotNull($sale);

        return $sale;
    }
}

<?php

declare(strict_types=1);

namespace Casamiza\Tests\Order;

use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Order\OrderOrigin;
use Casamiza\Domain\Order\PaymentMethod;
use Casamiza\Domain\Order\PaymentStatus;
use Casamiza\Domain\Order\RefundStatus;
use Casamiza\Domain\Order\Sale;
use Casamiza\Domain\Order\SaleFollowUp;
use Casamiza\Domain\Order\SaleStatus;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * `POST /v1/webhooks/stripe/{tenant}` : signature vérifiée par la bibliothèque (donc à l'heure réelle, pas à l'horloge figée),
 * état **relu** chez Stripe, rejeux sans effet, aucun indice sur ce qui est refusé.
 */
final class StripeWebhookTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const SECRET = 'whsec_dGVzdHNlY3JldA';

    protected function setUp(): void
    {
        parent::setUp();
        for ($i = 0; $i < 4; ++$i) {
            $this->thirdParty->append(new Response(200, [], '{"object":"list","data":[]}'));
        }
        $response = $this->request($this->app, 'PUT', '/v1/settings/integrations/stripe', $this->bearer($this->accessToken()), [
            'publishableKey' => 'pk_test_abc',
            'secretKey' => 'rk_test_secret',
            'webhookSecret' => self::SECRET,
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->context->reset();
        $this->addOrder('order-1', 'cs_1', PaymentStatus::Awaiting);
    }

    public function testACompletedSessionIsReadBackAndTheOrderIsPaidOnce(): void
    {
        $this->thirdParty->append($this->state('complete', 'paid'));

        $response = $this->deliver('checkout.session.completed');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['outcome' => 'paid'], $this->json($response)['data']);
        $order = $this->order('order-1');
        self::assertSame(PaymentStatus::Paid, $order->paymentStatus);
        self::assertSame('pi_1', $order->paymentIntentId);
        self::assertEquals($this->clock->now(), $order->paidAt);
        self::assertSame(SaleStatus::Accepted, $order->sales[0]->status);

        // Rejeu : ni nouvel appel à Stripe, ni changement.
        self::assertSame(['outcome' => 'already_paid'], $this->json($this->deliver('checkout.session.completed'))['data']);
        self::assertCount(5, $this->thirdPartyCalls);
    }

    public function testTheMessageAloneNeverPaysAnOrder(): void
    {
        $this->thirdParty->append($this->state('open', 'unpaid'));

        self::assertSame(['outcome' => 'pending'], $this->json($this->deliver('checkout.session.completed'))['data']);
        self::assertSame(PaymentStatus::Awaiting, $this->order('order-1')->paymentStatus);
    }

    public function testAnExpiredSessionClosesTheOrder(): void
    {
        $this->thirdParty->append($this->state('expired', 'unpaid'));

        self::assertSame(['outcome' => 'expired'], $this->json($this->deliver('checkout.session.expired'))['data']);
        self::assertSame(PaymentStatus::Expired, $this->order('order-1')->paymentStatus);
    }

    public function testAStripeOutageAsksForARetry(): void
    {
        // Deux réponses : la bibliothèque réessaie une fois de son côté.
        $this->thirdParty->append(new Response(500, [], '{}'), new Response(500, [], '{}'));

        $response = $this->deliver('checkout.session.completed');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(PaymentStatus::Awaiting, $this->order('order-1')->paymentStatus);
    }

    public function testBadSignaturesAndUnknownTenantsLookTheSame(): void
    {
        foreach ([
            $this->deliver('checkout.session.completed', secret: 'whsec_autre'),
            $this->deliver('checkout.session.completed', at: time() - 3600),
            $this->deliver('checkout.session.completed', tenant: 'tenant-b'),
            $this->deliver('checkout.session.completed', tenant: 'inconnu'),
        ] as $response) {
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('webhook_not_found', $this->errorCode($response));
        }
        self::assertSame(PaymentStatus::Awaiting, $this->order('order-1')->paymentStatus);
        self::assertCount(4, $this->thirdPartyCalls);
    }

    public function testEventsThatDoNotConcernAKnownOrderAreAcknowledged(): void
    {
        foreach ([
            $this->deliver('refund.created'),
            $this->deliver('checkout.session.completed', reference: 'inconnue'),
            $this->deliver('checkout.session.completed', session: 'cs_autre'),
        ] as $response) {
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['outcome' => 'ignored'], $this->json($response)['data']);
        }
        self::assertCount(4, $this->thirdPartyCalls);
    }

    public function testARefundEventCopiesTheStateReadBackFromStripe(): void
    {
        $this->context->set('tenant-a');
        $sale = $this->orders->find('order-1')?->sales[0];
        self::assertNotNull($sale);
        $this->orders->updateSale($sale->with(SaleStatus::Cancelled, new SaleFollowUp(refundId: 're_1', refundStatus: RefundStatus::Pending, refundedAmount: 35.0)));
        $this->context->reset();
        $this->thirdParty->append(new Response(200, [], '{"id":"re_1","object":"refund","status":"failed"}'));

        $response = $this->deliver('refund.failed', session: 're_1');

        self::assertSame(['outcome' => 'refund_updated'], $this->json($response)['data']);
        self::assertSame(RefundStatus::Failed, $this->order('order-1')->sales[0]->followUp->refundStatus);
    }

    private function addOrder(string $id, string $session, PaymentStatus $status): void
    {
        $now = $this->clock->now();
        $this->context->set('tenant-a');
        $this->orders->add(new Order($id, 'res-a', OrderOrigin::GuestApp, PaymentMethod::Online, $status, 35.0, $session, $now->modify('+31 minutes'), $now, [
            new Sale('sale-' . $id, 'prop-a', 'dodo', null, SaleStatus::Pending, new LocalizedText(['fr' => 'Dodo']), new LocalizedText(), null, 1, 0.0, 35.0, 1, 35.0, 20.0, ServiceMoment::Arrival, $now),
        ]));
        $this->context->reset();
    }

    private function order(string $id): Order
    {
        $this->context->set('tenant-a');
        $order = $this->orders->find($id);
        $this->context->reset();
        self::assertNotNull($order);

        return $order;
    }

    private function state(string $status, string $payment): Response
    {
        return new Response(200, [], (string) json_encode([
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'status' => $status,
            'payment_status' => $payment,
            'payment_intent' => $payment === 'paid' ? 'pi_1' : null,
        ]));
    }

    private function deliver(
        string $type,
        string $tenant = 'tenant-a',
        string $reference = 'order-1',
        string $session = 'cs_1',
        string $secret = self::SECRET,
        ?int $at = null,
    ): ResponseInterface {
        $payload = (string) json_encode([
            'id' => 'evt_1',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => ['id' => $session, 'object' => 'checkout.session', 'client_reference_id' => $reference]],
        ]);
        $at ??= time();
        $signature = 't=' . $at . ',v1=' . hash_hmac('sha256', $at . '.' . $payload, $secret);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/v1/webhooks/stripe/' . $tenant)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Stripe-Signature', $signature)
            ->withBody((new StreamFactory())->createStream($payload));

        $response = $this->app->handle($request);
        $this->context->reset();

        return $response;
    }
}

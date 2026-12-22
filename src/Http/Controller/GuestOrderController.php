<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Order\CartCheckoutService;
use Casamiza\Domain\Order\CartLine;
use Casamiza\Domain\Order\GuestOrderListService;
use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\GuestOrderResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\UnauthorizedException;
use Casamiza\Shared\Exception\ValidationException;
use DateTimeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class GuestOrderController
{
    private const MAX_LINES = 20;
    private const MAX_QUANTITY = 100;

    public function __construct(
        private CartCheckoutService $checkout,
        private GuestOrderListService $list,
        private ServiceRepositoryInterface $services,
        private JsonResponder $json,
    ) {}

    /** « Mes commandes » : celles de la réservation du jeton, dans la langue de `Accept-Language`. */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }
        $locale = Locales::negotiate($request->getHeaderLine('Accept-Language'));
        $orders = $this->list->forReservation($claims->reservationId);
        // L'icône n'est pas figée à la vente : c'est un simple dessin, lu dans le catalogue du moment.
        $icons = [];
        foreach ($this->services->all() as $service) {
            $icons[$service->id] = $service->icon;
        }

        return $this->json->data(
            $response->withHeader('Cache-Control', 'no-store')->withAddedHeader('Vary', 'Accept-Language'),
            array_map(static fn(Order $order): array => GuestOrderResource::toArray($order, $locale, $icons), $orders),
        );
    }

    /** `{items: [{serviceId, optionId?, quantity?}]}` : la réservation vient du jeton, les prix sont calculés ici. */
    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }
        $order = $this->checkout->place(
            $claims->reservationId,
            $this->lines($request->getParsedBody()),
            Locales::negotiate($request->getHeaderLine('Accept-Language')),
        );

        return $this->json->data($response->withHeader('Cache-Control', 'no-store'), [
            'orderId' => $order->orderId,
            'amount' => $order->amount,
            'expiresAt' => $order->expiresAt->format(DateTimeInterface::ATOM),
            'clientSecret' => $order->clientSecret,
            'publishableKey' => $order->publishableKey,
            'email' => $order->email,
        ], 201);
    }

    /** @return non-empty-list<CartLine> */
    private function lines(mixed $body): array
    {
        $input = Input::fromBody($body);
        $input->allowOnly('items');
        $items = $input->objects('items', self::MAX_LINES);

        $lines = [];
        $seen = [];
        foreach ($items ?? [] as $index => $item) {
            $item->allowOnly('serviceId', 'optionId', 'quantity');
            $serviceId = $item->string('serviceId', 36);
            $optionId = $item->optionalString('optionId', 36);
            $quantity = $item->integer('quantity', 1, self::MAX_QUANTITY, 1);
            $key = $serviceId . '|' . ($optionId ?? '');
            if (isset($seen[$key])) {
                $item->fail('serviceId', 'duplicate');
            }
            $seen[$key] = true;
            $input->absorb('items.' . $index, $item);
            $lines[] = new CartLine($serviceId, $optionId, $quantity);
        }
        $input->assertValid();
        if ($lines === []) {
            throw new ValidationException(['items' => ['required']]);
        }

        return $lines;
    }
}

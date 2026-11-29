<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Casamiza\Tests\Support\Webp;
use Psr\Http\Message\ResponseInterface;

/**
 * Photos du chemin d'arrivée : `access.hasArrivalSteps` / `access.arrivalSteps` dans `GET /guest/guide` et
 * `GET /guest/arrival-steps/{n}`. Elles montrent la porte et la boîte à clés : **même fenêtre que les codes**.
 */
final class GuestArrivalStepsTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const ORIGIN_A = 'http://alpha.localhost:5174';
    private const ORIGIN_B = 'http://beta.localhost:5174';

    protected function setUp(): void
    {
        parent::setUp();
        $guide = new PropertyGuide(checkInTime: '16:00', checkOutTime: '10:00');
        $this->context->set('tenant-a');
        $this->properties->add((new Property('prop-a', 'L-a', null, 'Glycines', '27 rue Paul Colonna', 0.0, 0.0, null))->withGuide($guide, new PropertyAccess(null, '2405', null)));
        $this->properties->add((new Property('prop-a2', 'L-a2', null, 'Sans photo', '2 rue', 0.0, 0.0, null))->withGuide($guide, new PropertyAccess(null, null, null)));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add((new Property('prop-b', 'L-b', null, 'Chalet', '1 chemin', 0.0, 0.0, null))->withGuide($guide, new PropertyAccess(null, '9999', null)));
        $this->context->reset();

        $this->steps('tenant-a', 'prop-a', 3);

        $this->addStay('tenant-a', 'res-far', 'prop-a', '+10 days', '+13 days');
        $this->addStay('tenant-a', 'res-now', 'prop-a', '-1 day', '+2 days');
        $this->addStay('tenant-a', 'res-over', 'prop-a', '-4 days', '-1 hour');
        $this->addStay('tenant-a', 'res-none', 'prop-a2', '-1 day', '+2 days');
        $this->addStay('tenant-b', 'res-b', 'prop-b', '-1 day', '+2 days');
    }

    /** Trois photos distinctes pour un logement. */
    private function steps(string $tenant, string $propertyId, int $count): void
    {
        $this->context->set($tenant);
        $rows = [];
        for ($i = 1; $i <= $count; ++$i) {
            $content = Webp::bytes($i * 40);
            $path = $this->mediaStorage->put($tenant, $content, 'webp');
            $rows[] = new PropertyMedia('m-' . $propertyId . '-' . $i, $propertyId, MediaCollection::ArrivalStep, MediaKind::Image, $i, null, $path, 'image/webp', strlen($content), hash('sha256', $content));
        }
        $this->propertyMedia->replace($propertyId, MediaCollection::ArrivalStep, $rows);
        $this->context->reset();
    }

    /** @param non-empty-string $reservation */
    private function addStay(string $tenant, string $reservation, string $propertyId, string $checkIn, string $checkOut): void
    {
        $now = $this->clock->now();
        $this->context->set($tenant);
        $this->reservations->add(Reservation::fromGuesty($reservation, new GuestyReservation(
            'G-' . $reservation,
            'L-' . substr($propertyId, 5),
            'airbnb2',
            [],
            '',
            'Jean Dupont',
            $now->modify($checkIn),
            $now->modify($checkOut),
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
        ), null, $propertyId));
        $this->context->reset();
    }

    private function guestToken(string $tenant, string $reservation, string $origin = self::ORIGIN_A): string
    {
        $this->context->set($tenant);
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $url = $container->get(GuestAccessService::class)->linkFor($reservation)->url;
        $this->context->reset();
        $response = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => $origin], ['token' => substr($url, -43)]);
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return (string) $data['accessToken'];
    }

    private function get(string $path, string $token, string $origin = self::ORIGIN_A): ResponseInterface
    {
        return $this->request($this->app, 'GET', $path, ['Origin' => $origin] + $this->bearer($token));
    }

    /** @return array<array-key, mixed> */
    private function access(string $reservation, string $tenant = 'tenant-a', string $origin = self::ORIGIN_A): array
    {
        $response = $this->get('/v1/guest/guide', $this->guestToken($tenant, $reservation, $origin), $origin);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertIsArray($data['access']);

        return $data['access'];
    }

    public function testTheGuideAnnouncesTheStepsBeforeTheWindowButNeverTheirNumber(): void
    {
        $access = $this->access('res-far');

        self::assertSame('locked', $access['status']);
        self::assertTrue($access['hasArrivalSteps']);
        self::assertArrayNotHasKey('arrivalSteps', $access);
    }

    public function testTheGuideGivesTheNumberOfStepsWhileTheWindowIsOpen(): void
    {
        $access = $this->access('res-now');

        self::assertSame('open', $access['status']);
        self::assertTrue($access['hasArrivalSteps']);
        self::assertSame(3, $access['arrivalSteps']);
    }

    public function testTheNumberDisappearsAfterTheDeparture(): void
    {
        $access = $this->access('res-over');

        self::assertSame('ended', $access['status']);
        self::assertTrue($access['hasArrivalSteps']);
        self::assertArrayNotHasKey('arrivalSteps', $access);
    }

    public function testAPropertyWithoutStepsAnnouncesNothing(): void
    {
        $access = $this->access('res-none');

        self::assertFalse($access['hasArrivalSteps']);
        self::assertArrayNotHasKey('arrivalSteps', $access);
    }

    public function testAStepIsServedAsWebpWhileTheWindowIsOpen(): void
    {
        $token = $this->guestToken('tenant-a', 'res-now');

        $response = $this->get('/v1/guest/arrival-steps/2', $token);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/webp', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('private', $response->getHeaderLine('Cache-Control'));
        self::assertSame(Webp::bytes(80), (string) $response->getBody());
    }

    public function testAStepIsRevalidatedSoAnEditedPhotoShowsAtOnce(): void
    {
        $token = $this->guestToken('tenant-a', 'res-now');

        $first = $this->get('/v1/guest/arrival-steps/2', $token);
        self::assertSame('private, no-cache', $first->getHeaderLine('Cache-Control'));
        $etag = $first->getHeaderLine('ETag');
        self::assertNotSame('', $etag);
        self::assertStringContainsString('Authorization', $first->getHeaderLine('Vary'));

        // Photo inchangée : 304 sans corps
        $same = $this->request($this->app, 'GET', '/v1/guest/arrival-steps/2', ['Origin' => self::ORIGIN_A, 'If-None-Match' => $etag] + $this->bearer($token));
        self::assertSame(304, $same->getStatusCode());
        self::assertSame('', (string) $same->getBody());

        // Photo remplacée à la même position : nouvelle empreinte, image complète
        $this->context->reset();
        $this->context->set('tenant-a');
        $content = Webp::bytes(200);
        $path = $this->mediaStorage->put('tenant-a', $content, 'webp');
        $rows = $this->propertyMedia->listFor('prop-a', MediaCollection::ArrivalStep);
        $second = new PropertyMedia($rows[1]->id, 'prop-a', MediaCollection::ArrivalStep, MediaKind::Image, 2, null, $path, 'image/webp', strlen($content), hash('sha256', $content));
        $this->propertyMedia->replace('prop-a', MediaCollection::ArrivalStep, [$rows[0], $second, $rows[2]]);
        $this->context->reset();

        $changed = $this->request($this->app, 'GET', '/v1/guest/arrival-steps/2', ['Origin' => self::ORIGIN_A, 'If-None-Match' => $etag] + $this->bearer($token));
        self::assertSame(200, $changed->getStatusCode());
        self::assertSame($content, (string) $changed->getBody());
        self::assertNotSame($etag, $changed->getHeaderLine('ETag'));
    }

    public function testNoStepIsServedBeforeTheWindowOrAfterTheDeparture(): void
    {
        foreach (['res-far', 'res-over'] as $reservation) {
            $response = $this->get('/v1/guest/arrival-steps/1', $this->guestToken('tenant-a', $reservation));

            self::assertSame(404, $response->getStatusCode(), $reservation);
            self::assertSame('photo_not_found', $this->errorCode($response));
            self::assertStringNotContainsString('RIFF', (string) $response->getBody());
        }
    }

    public function testAnUnknownStepIsNotFound(): void
    {
        $token = $this->guestToken('tenant-a', 'res-now');

        foreach (['0', '4', '999'] as $position) {
            $response = $this->get('/v1/guest/arrival-steps/' . $position, $token);

            self::assertSame(404, $response->getStatusCode(), $position);
            self::assertSame('photo_not_found', $this->errorCode($response), $position);
        }
        self::assertSame(404, $this->get('/v1/guest/arrival-steps/abc', $token)->getStatusCode());
        self::assertSame(404, $this->get('/v1/guest/arrival-steps/1000', $token)->getStatusCode());
    }

    public function testAPropertyWithoutPhotosHasNoStep(): void
    {
        $response = $this->get('/v1/guest/arrival-steps/1', $this->guestToken('tenant-a', 'res-none'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($response));
    }

    public function testAnotherTenantNeverSeesTheStepsOfTheFirst(): void
    {
        $access = $this->access('res-b', 'tenant-b', self::ORIGIN_B);
        self::assertFalse($access['hasArrivalSteps']);

        $response = $this->get('/v1/guest/arrival-steps/1', $this->guestToken('tenant-b', 'res-b', self::ORIGIN_B), self::ORIGIN_B);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($response));
    }

    public function testAnAdministrationTokenOpensNothing(): void
    {
        $login = $this->json($this->login())['data'];
        self::assertIsArray($login);

        $response = $this->get('/v1/guest/arrival-steps/1', (string) $login['accessToken']);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testTheRouteNeedsAToken(): void
    {
        $response = $this->request($this->app, 'GET', '/v1/guest/arrival-steps/1', ['Origin' => self::ORIGIN_A]);

        self::assertSame(401, $response->getStatusCode());
    }
}

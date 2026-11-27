<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;

/**
 * `GET /guest/guide` : le livret d'accueil. Les informations pratiques sont toujours données ; le Wi-Fi, les codes et les
 * consignes d'arrivée **seulement** de 24 h avant l'arrivée jusqu'au départ (ils ouvrent un vrai logement).
 */
final class GuestGuideTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const ORIGIN_A = 'http://alpha.localhost:5174';
    private const SECRETS = ['wifi-secret', '2405', '2710'];

    protected function setUp(): void
    {
        parent::setUp();
        $guide = new PropertyGuide(
            checkInTime: '16:00',
            checkOutTime: '10:00',
            checkInNotes: 'Porte noire à gauche de la boîte à clés',
            checkOutInstructions: 'Brouillez le code',
            parkingInstructions: 'Rue principale',
            hostName: 'Conciergerie Casamea',
            contactPhone: '+33600000000',
            wifiName: 'Studio Glycines',
            latitude: 41.93,
            longitude: 8.73,
            amenities: ['Bouilloire'],
            coffeeMachine: 'Nespresso',
            tags: ['interne'],
            licenseNumber: 'LIC-1',
        );
        $access = new PropertyAccess('wifi-secret', '2405', '2710');
        $property = (new Property('prop-a', 'L-a', null, 'Glycines', '27 rue Paul Colonna', 0.0, 0.0, null))->withGuide($guide, $access);
        $this->context->set('tenant-a');
        $this->properties->add($property);
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add((new Property('prop-b', 'L-b', null, 'Chalet', '1 chemin', 0.0, 0.0, null))->withGuide(new PropertyGuide(checkInTime: '15:00'), new PropertyAccess(null, '9999', null)));
        $this->context->reset();

        // Séjours autour de « maintenant » : lointain, dans 12 h, en cours, terminé depuis 1 h.
        $this->addStay('tenant-a', 'res-far', 'prop-a', '+10 days', '+13 days');
        $this->addStay('tenant-a', 'res-soon', 'prop-a', '+12 hours', '+3 days');
        $this->addStay('tenant-a', 'res-now', 'prop-a', '-1 day', '+2 days');
        $this->addStay('tenant-a', 'res-over', 'prop-a', '-4 days', '-1 hour');
        $this->addStay('tenant-b', 'res-b', 'prop-b', '-1 day', '+2 days');
    }

    /** @param non-empty-string $reservation */
    private function addStay(string $tenant, string $reservation, string $propertyId, string $checkIn, string $checkOut): void
    {
        $now = $this->clock->now();
        $this->context->set($tenant);
        $this->reservations->add(Reservation::fromGuesty($reservation, new GuestyReservation(
            'G-' . $reservation,
            'L-' . substr($propertyId, -1),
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

    private function guide(string $token, string $origin = self::ORIGIN_A): ResponseInterface
    {
        return $this->request($this->app, 'GET', '/v1/guest/guide', ['Origin' => $origin] + $this->bearer($token));
    }

    /** @return array<string, mixed> */
    private function data(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<array-key, mixed>
     */
    private function access(array $data): array
    {
        self::assertIsArray($data['access']);

        return $data['access'];
    }

    public function testThePracticalInformationIsAlwaysGivenButNeverTheSecretsBeforeTheWindow(): void
    {
        $response = $this->guide($this->guestToken('tenant-a', 'res-far'));
        $data = $this->data($response);

        self::assertSame('27 rue Paul Colonna', $data['address']);
        self::assertSame('16:00', $data['checkInTime']);
        self::assertSame('10:00', $data['checkOutTime']);
        self::assertSame('Rue principale', $data['parking']);
        self::assertSame('Conciergerie Casamea', $data['hostName']);
        $access = $this->access($data);
        self::assertSame('locked', $access['status']);
        // L'existence du Wi-Fi et des codes est annoncée (pour dire « disponible la veille »), jamais leur valeur.
        self::assertTrue($access['hasWifi']);
        self::assertTrue($access['hasCodes']);
        self::assertTrue($access['hasArrivalNotes']);
        self::assertSame($this->clock->now()->modify('+10 days')->modify('-24 hours')->format('c'), $access['availableFrom']);
        foreach (['checkInNotes', 'wifiName', 'wifiPassword', 'doorCode', 'lockCode'] as $field) {
            self::assertNull($access[$field], $field . ' ne sort pas avant la fenêtre.');
        }
        $body = (string) $response->getBody();
        foreach (self::SECRETS + ['Porte noire', 'Studio Glycines'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
    }

    public function testTheAccessOpens24HoursBeforeArrival(): void
    {
        $access = $this->access($this->data($this->guide($this->guestToken('tenant-a', 'res-soon'))));

        self::assertSame('open', $access['status']);
        self::assertSame('wifi-secret', $access['wifiPassword']);
        self::assertSame('Studio Glycines', $access['wifiName']);
        self::assertSame('2405', $access['doorCode']);
        self::assertSame('2710', $access['lockCode']);
        self::assertSame('Porte noire à gauche de la boîte à clés', $access['checkInNotes']);
    }

    public function testTheAccessStaysOpenDuringTheStay(): void
    {
        $access = $this->access($this->data($this->guide($this->guestToken('tenant-a', 'res-now'))));

        self::assertSame('open', $access['status']);
        self::assertSame('2405', $access['doorCode']);
    }

    public function testTheAccessClosesAtCheckOut(): void
    {
        $response = $this->guide($this->guestToken('tenant-a', 'res-over'));
        $data = $this->data($response);

        self::assertSame('ended', $this->access($data)['status']);
        self::assertSame('Rue principale', $data['parking'], 'Les informations pratiques restent lisibles.');
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, (string) $response->getBody());
        }
    }

    public function testNothingForTheConciergerieLeaksAndTheAnswerIsNeverCached(): void
    {
        $response = $this->guide($this->guestToken('tenant-a', 'res-now'));
        $data = $this->data($response);

        self::assertSame(
            ['address', 'latitude', 'longitude', 'checkInTime', 'checkOutTime', 'checkOutInstructions', 'parking', 'trash', 'luggage', 'amenities', 'coffeeMachine', 'hostName', 'contactPhone', 'access'],
            array_keys($data),
        );
        self::assertSame(['Bouilloire'], $data['amenities']);
        self::assertSame('Nespresso', $data['coffeeMachine']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = (string) $response->getBody();
        foreach (['interne', 'LIC-1', 'tags', 'guesty', 'tenant'] as $internal) {
            self::assertStringNotContainsString($internal, $body);
        }
    }

    public function testEachTenantSeesOnlyItsOwnProperty(): void
    {
        $token = $this->guestToken('tenant-b', 'res-b', 'http://beta.localhost:5174');
        $data = $this->data($this->guide($token, 'http://beta.localhost:5174'));

        self::assertSame('1 chemin', $data['address']);
        self::assertSame('15:00', $data['checkInTime']);
        self::assertSame('9999', $this->access($data)['doorCode']);
        self::assertStringNotContainsString('2405', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testTheGuideNeedsAGuestToken(): void
    {
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/guide', ['Origin' => self::ORIGIN_A])->getStatusCode());
        $admin = $this->request($this->app, 'GET', '/v1/guest/guide', ['Origin' => self::ORIGIN_A] + $this->bearer($this->accessToken('alice@a.test')));
        self::assertSame(401, $admin->getStatusCode());
    }

    public function testTheSynchronisationKeepsTheGuideUpToDate(): void
    {
        $property = $this->properties->rows['tenant-a|prop-a'];
        $listing = new \Casamiza\Domain\Guesty\GuestyListing('L-a', 'Glycines', '', true, null, 0.0, 0.0, null, null, new PropertyGuide(checkInTime: '17:00'), new PropertyAccess(null, '0000', null));

        $merged = $property->mergedWith($listing, null, new DateTimeImmutable('2026-01-01 UTC'));

        self::assertSame('17:00', $merged->guide->checkInTime);
        self::assertSame('0000', $merged->access->doorCode);
        self::assertNull($merged->access->wifiPassword, 'Un champ retiré de Guesty est retiré ici aussi.');
    }
}

<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Psr\Http\Message\ResponseInterface;

/** `GET /guest/services` : le catalogue du séjour du voyageur (services actifs du logement, dans sa langue, avec leur date limite). */
final class GuestCatalogueTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const ORIGIN_A = 'http://alpha.localhost:5174';
    private const ORIGIN_B = 'http://beta.localhost:5174';

    protected function setUp(): void
    {
        parent::setUp();
        $now = $this->clock->now();
        foreach ([['tenant-a', 'res-a', 'prop-a'], ['tenant-b', 'res-b', 'prop-b']] as [$tenant, $reservation, $property]) {
            $this->context->set($tenant);
            $this->properties->add(new Property($property, 'L-' . $property, null, 'Villa ' . $property, '', 0.0, 0.0, null));
            $this->reservations->add(Reservation::fromGuesty($reservation, new GuestyReservation(
                'G-' . $reservation,
                'L-' . $property,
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
            ), null, $property));
            $this->context->reset();
        }
    }

    /** @param ?list<string> $propertyIds */
    private function addService(string $tenant, string $id, string $name, ServiceMoment $moment = ServiceMoment::During, int $deadline = 24, bool $active = true, ?array $propertyIds = null, int $position = 1): void
    {
        $this->context->set($tenant);
        $this->services->add(new Service($id, new LocalizedText(['fr' => $name]), new LocalizedText(['fr' => 'Description de ' . $name]), 'gift', 20.0, false, $moment, $deadline, $active, $position, $propertyIds, prices: [new ServicePrice(null, null, 1, 0.0, 25.0)]));
        $this->context->reset();
    }

    private function guestToken(string $tenant, string $reservation, string $origin): string
    {
        $this->context->set($tenant);
        $url = $this->container()->get(GuestAccessService::class)->linkFor($reservation)->url;
        $this->context->reset();
        $response = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => $origin], ['token' => substr($url, -43)]);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return (string) $data['accessToken'];
    }

    private function container(): \Psr\Container\ContainerInterface
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);

        return $container;
    }

    /** @param array<string, string> $headers */
    private function services(string $token, array $headers = []): ResponseInterface
    {
        return $this->request($this->app, 'GET', '/v1/guest/services', $headers + ['Origin' => self::ORIGIN_A] + $this->bearer($token));
    }

    /** @return list<array<string, mixed>> */
    private function offers(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    public function testTheVoyageurSeesTheActiveServicesOfHisProperty(): void
    {
        $this->addService('tenant-a', 'all', 'Pour tous', position: 1);
        $this->addService('tenant-a', 'mine', 'Pour ma villa', propertyIds: ['prop-a'], position: 2);
        $this->addService('tenant-a', 'other', 'Pour une autre villa', propertyIds: ['prop-other'], position: 3);
        $this->addService('tenant-a', 'off', 'Désactivé', active: false, position: 4);
        $this->addService('tenant-b', 'b', 'Chez B', position: 1);

        $offers = $this->offers($this->services($this->guestToken('tenant-a', 'res-a', self::ORIGIN_A)));

        self::assertSame(['Pour tous', 'Pour ma villa'], array_map(static fn(array $o): mixed => $o['name'], $offers));
    }

    public function testAnOfferExposesOnlyWhatAVoyageurNeeds(): void
    {
        $this->addService('tenant-a', 'late', 'Départ tardif', ServiceMoment::Departure, 24);

        $response = $this->services($this->guestToken('tenant-a', 'res-a', self::ORIGIN_A));
        $offer = $this->offers($response)[0];

        self::assertSame(['id', 'name', 'description', 'icon', 'moment', 'pricing', 'slotKind', 'mode', 'instantUntil', 'available', 'fixedPrice', 'unitPrice', 'maxQuantity', 'options'], array_keys($offer));
        self::assertSame('Description de Départ tardif', $offer['description']);
        self::assertEquals(25, $offer['unitPrice']);
        self::assertEquals(0, $offer['fixedPrice']);
        self::assertSame('per-unit', $offer['pricing']);
        self::assertSame('departure', $offer['moment']);
        // Le logement, la TVA, la position et les autres logements concernés ne sortent pas sur une page publique.
        $body = (string) $response->getBody();
        foreach (['prop-a', 'vatRate', 'position', 'propertyIds', 'active', 'noticeHours', 'needsValidation', 'stock'] as $internal) {
            self::assertStringNotContainsString($internal, $body);
        }
    }

    public function testTheOrderDeadlineFollowsTheMomentOfTheService(): void
    {
        $this->addService('tenant-a', 'arr', 'À l\'arrivée', ServiceMoment::Arrival, 24, position: 1);
        $this->addService('tenant-a', 'pre', 'Avant', ServiceMoment::BeforeArrival, 48, position: 2);
        $this->addService('tenant-a', 'dep', 'Au départ', ServiceMoment::Departure, 24, position: 3);
        $this->addService('tenant-a', 'dur', 'Pendant', ServiceMoment::During, 0, position: 4);

        $offers = $this->offers($this->services($this->guestToken('tenant-a', 'res-a', self::ORIGIN_A)));
        $until = array_column($offers, 'instantUntil', 'name');

        // L'horloge est figée au 2026-10-07 09:00 UTC ; arrivée dans 3 jours, départ dans 6 jours.
        self::assertSame('2026-10-09T09:00:00+00:00', $until["À l'arrivée"], 'Arrivée − 24 h.');
        self::assertSame('2026-10-08T09:00:00+00:00', $until['Avant'], 'Arrivée − 48 h.');
        self::assertSame('2026-10-12T09:00:00+00:00', $until['Au départ'], 'Départ − 24 h.');
        self::assertSame('2026-10-13T09:00:00+00:00', $until['Pendant'], 'Sans délai : jusqu\'au départ.');
        self::assertSame([true, true, true, true], array_column($offers, 'available'));
    }

    public function testAServiceBecomesARequestOnceItsNoticePassedButStaysAvailable(): void
    {
        $this->addService('tenant-a', 'late', 'Départ tardif', ServiceMoment::Departure, 24, position: 1);
        $this->addService('tenant-a', 'bef', 'Avant l\'arrivée', ServiceMoment::BeforeArrival, 96, position: 2);
        $token = $this->guestToken('tenant-a', 'res-a', self::ORIGIN_A);

        // Le préavis de 96 h avant l'arrivée (dans 3 jours = 72 h) est déjà dépassé : demande ; celui du départ, non : immédiat.
        $offers = $this->offers($this->services($token));
        self::assertSame(['Départ tardif' => 'instant', "Avant l'arrivée" => 'request'], array_column($offers, 'mode', 'name'));
        self::assertSame([true, true], array_column($offers, 'available'), 'Pas de limite dure : on peut toujours demander.');

        // 2026-10-12 09:00 : exactement la limite du départ tardif (départ J+6 moins 24 h) : encore immédiat.
        $this->clock->advance('+5 days');
        $token = $this->newAccessToken('tenant-a', 'res-a');
        self::assertSame('instant', array_column($this->offers($this->services($token)), 'mode', 'name')['Départ tardif']);

        // Une minute plus tard, la limite est passée (le jeton d'accès de 15 minutes est encore valable).
        $this->clock->advance('+1 minute');
        self::assertSame('request', array_column($this->offers($this->services($token)), 'mode', 'name')['Départ tardif']);
    }

    public function testAServiceNeedingValidationIsAlwaysARequest(): void
    {
        $this->context->set('tenant-a');
        $this->services->add(new Service('v', new LocalizedText(['fr' => 'Sur validation']), new LocalizedText(), 'gift', 20.0, true, ServiceMoment::During, 0, true, 1, null, prices: [new ServicePrice(null, null, 1, 0.0, 10.0)]));
        $this->context->reset();

        $offer = $this->offers($this->services($this->guestToken('tenant-a', 'res-a', self::ORIGIN_A)))[0];

        self::assertSame('request', $offer['mode']);
        self::assertNull($offer['instantUntil'], 'Toujours une demande : aucune date de bascule.');
    }

    public function testTheLanguageComesFromAcceptLanguageWithAFrenchFallback(): void
    {
        $this->context->set('tenant-a');
        $this->services->add(new Service('multi', new LocalizedText(['fr' => 'Panier', 'en' => 'Basket']), new LocalizedText(['en' => 'Only in English']), 'basket', 20.0, false, ServiceMoment::Arrival, 0, true, 1, null, prices: [new ServicePrice(null, null, 1, 0.0, 40.0)]));
        $this->context->reset();
        $token = $this->guestToken('tenant-a', 'res-a', self::ORIGIN_A);

        $nameFor = fn(string $header): mixed => $this->offers($this->services($token, $header === '' ? [] : ['Accept-Language' => $header]))[0]['name'];

        self::assertSame('Basket', $nameFor('en-US,en;q=0.9'), 'La langue demandée, quand elle est renseignée.');
        self::assertSame('Basket', $nameFor('de;q=0.5, en;q=0.9'), 'Par ordre de préférence.');
        // Langue non renseignée, non gérée, absente ou refusée : le français.
        foreach (['fr-FR,fr;q=0.9,en;q=0.8', 'de-DE,de;q=0.9', 'it', '', '*', 'zz', 'fr;q=0', 'es,pt;q=0.9'] as $header) {
            self::assertSame('Panier', $nameFor($header), $header);
        }
        $response = $this->services($token);
        self::assertStringContainsString('Accept-Language', $response->getHeaderLine('Vary'));
        // Une description qui n'existe pas en français retombe sur la première langue renseignée plutôt que sur un texte vide.
        self::assertSame('Only in English', $this->offers($response)[0]['description']);
        self::assertSame('Only in English', $this->offers($this->services($token, ['Accept-Language' => 'en']))[0]['description']);
    }

    public function testNegotiationPicksTheBestSupportedLanguage(): void
    {
        self::assertSame('fr', Locales::negotiate(''));
        self::assertSame('en', Locales::negotiate('en-US,en;q=0.9'));
        self::assertSame('fr', Locales::negotiate('fr-CA, fr;q=0.8'));
        self::assertSame('de', Locales::negotiate('de;q=0.9, fr;q=0.5'));
        self::assertSame('it', Locales::negotiate('es, pt;q=0.9, it;q=0.5'));
        self::assertSame('fr', Locales::negotiate('FR'));
        self::assertSame('fr', Locales::negotiate('es,pt;q=0.9'), 'Aucune langue gérée : le français.');
        self::assertSame('fr', Locales::negotiate('en;q=0, fr'), 'q=0 refuse la langue.');
        self::assertSame('fr', Locales::negotiate('not a language;;;'));
    }

    public function testTheCatalogueNeedsAGuestSessionAndStaysInsideItsTenant(): void
    {
        $this->addService('tenant-a', 'a', 'Chez A');
        $this->addService('tenant-b', 'b', 'Chez B');
        $tokenB = $this->guestToken('tenant-b', 'res-b', self::ORIGIN_B);

        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/services', ['Origin' => self::ORIGIN_A])->getStatusCode());
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/services', $this->bearer($this->accessToken()))->getStatusCode(), 'Un jeton d\'administration n\'ouvre pas le catalogue guest.');
        self::assertSame(['Chez B'], array_column($this->offers($this->services($tokenB, ['Origin' => self::ORIGIN_B])), 'name'));
    }

    public function testAnArchivedStayLosesTheCatalogue(): void
    {
        $this->addService('tenant-a', 'a', 'Chez A');
        $token = $this->guestToken('tenant-a', 'res-a', self::ORIGIN_A);
        $this->context->set('tenant-a');
        $reservation = $this->reservations->find('res-a');
        self::assertNotNull($reservation);
        $this->reservations->update($reservation->archived($this->clock->now()));
        $this->context->reset();

        $response = $this->services($token);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('guest_link_invalid', $this->errorCode($response));
    }

    /** Nouveau jeton d'accès pour le même lien (après un saut de l'horloge). */
    private function newAccessToken(string $tenant, string $reservation): string
    {
        return $this->guestToken($tenant, $reservation, $tenant === 'tenant-a' ? self::ORIGIN_A : self::ORIGIN_B);
    }
}

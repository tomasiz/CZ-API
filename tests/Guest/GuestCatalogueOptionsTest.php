<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Service\FixedPriceSource;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\SlotKind;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;

/**
 * `GET /guest/services` v2 : options, prix effectif pour le séjour, prix barré, créneaux early / late (horaire standard, rotation),
 * plafond de quantité par les lits. L'horloge est figée au 2026-10-07 09:00 UTC ; séjour du 10 au 13 octobre à 09:00 UTC, 3 nuits.
 */
final class GuestCatalogueOptionsTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const GUEST_ORIGIN = 'http://alpha.localhost:5174';

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a', 'L-prop-a', null, 'Villa', '', 0.0, 0.0, null, guide: new PropertyGuide(beds: 3, timezone: 'Europe/Paris', checkInTime: '15:00', checkOutTime: '11:00')));
        $this->addStay('res-a', 'prop-a', '+3 days', '+6 days');
        $this->context->reset();
    }

    /** @param non-empty-string $id */
    private function addStay(string $id, string $property, string $in, string $out): void
    {
        $now = $this->clock->now();
        $this->reservations->add(Reservation::fromGuesty($id, new GuestyReservation(
            'G-' . $id,
            'L-' . $property,
            'airbnb2',
            [],
            '',
            'Jean Dupont',
            $now->modify($in),
            $now->modify($out),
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
    }

    /**
     * @param list<ServiceOption> $options
     * @param list<ServicePrice> $prices
     */
    private function addService(string $id, string $name, ServicePricing $pricing, array $options, array $prices, ?SlotKind $slot = null, ServiceMoment $moment = ServiceMoment::Departure, ?int $max = null, bool $beds = false, ?FixedPriceSource $fixedFrom = null): void
    {
        $this->context->set('tenant-a');
        $this->services->add(new Service($id, new LocalizedText(['fr' => $name]), new LocalizedText(), 'gift', 20.0, false, $moment, 0, true, 1, null, $pricing, $slot, $max, $options, $prices, $beds, $fixedFrom));
        $this->context->reset();
    }

    /** @return array<string, mixed> */
    private function offer(): array
    {
        $this->context->set('tenant-a');
        $url = $this->container()->get(GuestAccessService::class)->linkFor('res-a')->url;
        $this->context->reset();
        $session = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => self::GUEST_ORIGIN], ['token' => substr($url, -43)]);
        $data = $this->json($session)['data'];
        self::assertIsArray($data);
        $response = $this->request($this->app, 'GET', '/v1/guest/services', ['Origin' => self::GUEST_ORIGIN] + $this->bearer((string) $data['accessToken']));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $offers = $this->json($response)['data'];
        self::assertIsArray($offers);
        self::assertIsArray($offers[0]);

        /** @var array<string, mixed> */
        return $offers[0];
    }

    private function container(): \Psr\Container\ContainerInterface
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);

        return $container;
    }

    /**
     * @param array<string, mixed> $offer
     * @return array<string, array<array-key, mixed>>
     */
    private function optionsOf(array $offer): array
    {
        self::assertIsArray($offer['options']);
        $byId = [];
        foreach ($offer['options'] as $option) {
            self::assertIsArray($option);
            $byId[(string) $option['id']] = $option;
        }

        return $byId;
    }

    private function babyPack(): void
    {
        $price = static fn(string $option, int $from, float $unit, ?string $property = null): ServicePrice => new ServicePrice($option, $property, $from, 0.0, $unit);
        $this->addService(
            'baby',
            'Pack bébé',
            ServicePricing::Options,
            [
                new ServiceOption('dodo', new LocalizedText(['fr' => 'Dodo']), new LocalizedText(), null, false),
                new ServiceOption('repas', new LocalizedText(['fr' => 'Repas']), new LocalizedText(), null, false),
                new ServiceOption('complet', new LocalizedText(['fr' => 'Complet']), new LocalizedText(), null, false, ['dodo', 'repas']),
            ],
            [$price('dodo', 1, 35), $price('dodo', 6, 55), $price('repas', 1, 30), $price('complet', 1, 55)],
            moment: ServiceMoment::BeforeArrival,
        );
    }

    public function testOptionsCarryTheirPriceForTheStayAndAStrikePriceForTheBundle(): void
    {
        $this->babyPack();

        $offer = $this->offer();
        $options = $this->optionsOf($offer);

        self::assertSame('options', $offer['pricing']);
        self::assertNull($offer['unitPrice']);
        self::assertSame(['dodo', 'repas', 'complet'], array_keys($options));
        self::assertEquals(35, $options['dodo']['price'], '3 nuits : palier à partir de 1 nuit.');
        self::assertEquals(55, $options['complet']['price']);
        self::assertEquals(65, $options['complet']['strikePrice'], '35 + 30 : jamais saisi à la main.');
        self::assertNull($options['dodo']['strikePrice']);
        self::assertSame([true, true, true], array_column($options, 'available'));
        self::assertTrue($offer['available']);
        self::assertSame('Complet', $options['complet']['label']);
    }

    public function testTheNightsOfTheStayPickTheTier(): void
    {
        $this->babyPack();
        $this->context->set('tenant-a');
        // Séjour de 7 nuits : palier à partir de 6 nuits (55 € le dodo, 85 € barré).
        $this->reservations->update(Reservation::fromGuesty('res-a', new GuestyReservation(
            'G-res-a',
            'L-prop-a',
            'airbnb2',
            [],
            '',
            'Jean Dupont',
            $this->clock->now()->modify('+3 days'),
            $this->clock->now()->modify('+10 days'),
            7,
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
        ), null, 'prop-a'));
        $this->context->reset();

        $options = $this->optionsOf($this->offer());

        self::assertEquals(55, $options['dodo']['price']);
        self::assertEquals(85, $options['complet']['strikePrice'], '55 + 30 au palier de 6 nuits.');
    }

    public function testALateCheckoutOffersOnlyHoursAfterTheStandardDeparture(): void
    {
        $this->addService(
            'late',
            'Départ tardif',
            ServicePricing::Options,
            [
                new ServiceOption('ten', new LocalizedText(), new LocalizedText(), '10:00', false),
                new ServiceOption('two', new LocalizedText(), new LocalizedText(), '14:00', false),
                new ServiceOption('four', new LocalizedText(), new LocalizedText(), '16:00', true),
            ],
            [new ServicePrice('ten', null, 1, 0.0, 5), new ServicePrice('two', null, 1, 0.0, 20), new ServicePrice('four', null, 1, 0.0, 30)],
            SlotKind::LateCheckout,
        );

        $offer = $this->offer();

        self::assertSame('request', $offer['mode'], 'Un créneau est toujours une demande.');
        self::assertNull($offer['instantUntil']);
        self::assertSame(['two', 'four'], array_keys($this->optionsOf($offer)), '10:00 est avant le départ standard de 11:00 : jamais montré.');
        self::assertSame('14:00', $this->optionsOf($offer)['two']['time']);
    }

    public function testNoStandardTimeMeansNoSlot(): void
    {
        $this->context->set('tenant-a');
        $property = $this->properties->find('prop-a');
        self::assertNotNull($property);
        $this->properties->update($property->withGuide(new PropertyGuide(beds: 3, timezone: 'Europe/Paris', checkInTime: '15:00'), new PropertyAccess()));
        $this->context->reset();
        $this->addService(
            'late',
            'Départ tardif',
            ServicePricing::Options,
            [new ServiceOption('two', new LocalizedText(), new LocalizedText(), '14:00', false)],
            [new ServicePrice('two', null, 1, 0.0, 20)],
            SlotKind::LateCheckout,
        );

        $offer = $this->offer();

        self::assertSame([], $offer['options']);
        self::assertFalse($offer['available'], 'Aucun créneau proposable : le service ne l\'est pas.');
    }

    public function testATurnoverGraysOutTheSlotsThatNeedNone(): void
    {
        $this->addService(
            'late',
            'Départ tardif',
            ServicePricing::Options,
            [
                new ServiceOption('two', new LocalizedText(), new LocalizedText(), '14:00', false),
                new ServiceOption('four', new LocalizedText(), new LocalizedText(), '16:00', true),
            ],
            [new ServicePrice('two', null, 1, 0.0, 20), new ServicePrice('four', null, 1, 0.0, 30)],
            SlotKind::LateCheckout,
        );
        $options = $this->optionsOf($this->offer());
        self::assertTrue($options['four']['available'], 'Aucune arrivée le jour du départ.');

        // Une réservation arrive le jour du départ (13/10 à 14:00 UTC, 16:00 à Paris) : « sans rotation » n'est plus possible.
        $this->context->set('tenant-a');
        $this->addStay('next', 'prop-a', '+6 days +5 hours', '+9 days');
        $this->context->reset();
        $options = $this->optionsOf($this->offer());
        self::assertTrue($options['two']['available'], 'Le créneau sans condition reste disponible.');
        self::assertFalse($options['four']['available'], 'Grisé, pas masqué.');
        self::assertArrayNotHasKey('reason', $options['four'], 'Aucune raison : rien ne révèle le séjour voisin.');
    }

    public function testTheDayOfAnotherStayIsTheDayOfTheProperty(): void
    {
        $this->addService(
            'late',
            'Départ tardif',
            ServicePricing::Options,
            [new ServiceOption('four', new LocalizedText(), new LocalizedText(), '16:00', true)],
            [new ServicePrice('four', null, 1, 0.0, 30)],
            SlotKind::LateCheckout,
        );
        $this->context->set('tenant-a');
        // Arrivée le 13/10 à 23:30 UTC = le 14/10 à 01:30 à Paris : pas le jour du départ du séjour (13/10 à Paris).
        $this->addStay('night', 'prop-a', '+6 days +14 hours +30 minutes', '+9 days');
        $this->context->reset();

        self::assertTrue($this->optionsOf($this->offer())['four']['available']);
    }

    public function testEarlyCheckinLooksAtTheStayThatLeavesOnTheArrivalDay(): void
    {
        $this->addService(
            'early',
            'Arrivée anticipée',
            ServicePricing::Options,
            [new ServiceOption('noon', new LocalizedText(), new LocalizedText(), '12:00', true)],
            [new ServicePrice('noon', null, 1, 0.0, 30)],
            SlotKind::EarlyCheckin,
            ServiceMoment::Arrival,
        );
        self::assertTrue($this->optionsOf($this->offer())['noon']['available']);

        $this->context->set('tenant-a');
        $this->addStay('before', 'prop-a', '-1 days', '+3 days -2 hours'); // part le 10/10 à 07:00 UTC
        $this->context->reset();
        self::assertFalse($this->optionsOf($this->offer())['noon']['available']);
    }

    public function testAServiceWithoutAFixedPartForThePropertyIsUnavailable(): void
    {
        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, null, 20.0)]);

        $offer = $this->offer();

        self::assertFalse($offer['available'], 'Partie fixe à renseigner : pas proposé.');
        self::assertNull($offer['fixedPrice']);
    }

    public function testAPropertyOverrideSuppliesTheFixedPart(): void
    {
        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], [
            new ServicePrice(null, null, 1, null, 20.0),
            new ServicePrice(null, 'prop-a', 1, 90.0, 20.0),
        ]);

        $offer = $this->offer();

        self::assertTrue($offer['available']);
        self::assertEquals(90, $offer['fixedPrice']);
        self::assertEquals(20, $offer['unitPrice']);
    }

    private function setCleaningFee(float $fee): void
    {
        $this->context->set('tenant-a');
        $property = $this->properties->find('prop-a');
        self::assertNotNull($property);
        $this->properties->update(new Property('prop-a', 'L-prop-a', null, 'Villa', '', $fee, 0.0, null, guide: $property->guide));
        $this->context->reset();
    }

    public function testTheFixedPartFollowsTheCleaningFeeOfThePropertyAndIsNeverCopied(): void
    {
        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, null, 20.0)], fixedFrom: FixedPriceSource::CleaningFee);

        // Ménage à 0 (le propriétaire le fait lui-même) : à renseigner à la main, le service n'est pas proposé.
        $offer = $this->offer();
        self::assertFalse($offer['available']);
        self::assertNull($offer['fixedPrice']);

        // Guesty donne un ménage à la synchro suivante : le prix suit, sans rien toucher au service.
        $this->setCleaningFee(66.0);
        $offer = $this->offer();
        self::assertTrue($offer['available']);
        self::assertEquals(66, $offer['fixedPrice']);

        // Il change encore : le nouveau montant est lu tout de suite.
        $this->setCleaningFee(72.0);
        self::assertEquals(72, $this->offer()['fixedPrice']);
    }

    public function testAHandEnteredFixedPartBeatsTheCleaningFee(): void
    {
        $this->setCleaningFee(66.0);
        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], [
            new ServicePrice(null, null, 1, null, 20.0),
            new ServicePrice(null, 'prop-a', 1, 90.0, 20.0),
        ], fixedFrom: FixedPriceSource::CleaningFee);

        self::assertEquals(90, $this->offer()['fixedPrice']);
    }

    public function testTheQuantityIsCappedByTheBedsAndTheConfiguredMaximum(): void
    {
        $prices = [new ServicePrice(null, null, 1, 0.0, 20.0)];

        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], $prices, beds: true);
        self::assertSame(3, $this->offer()['maxQuantity'], '3 lits.');

        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], $prices, max: 2, beds: true);
        self::assertSame(2, $this->offer()['maxQuantity'], 'Le plus petit des deux plafonds.');

        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], $prices, max: 5);
        self::assertSame(5, $this->offer()['maxQuantity']);

        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], $prices);
        self::assertNull($this->offer()['maxQuantity'], 'Sans plafond.');
    }

    public function testUnknownBedsMeanTheServiceIsNotOffered(): void
    {
        $this->context->set('tenant-a');
        $property = $this->properties->find('prop-a');
        self::assertNotNull($property);
        $this->properties->update($property->withGuide(new PropertyGuide(), new PropertyAccess()));
        $this->context->reset();
        $this->addService('refresh', 'Rafraîchissement', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 20.0)], beds: true);

        $offer = $this->offer();

        self::assertFalse($offer['available']);
        self::assertSame(0, $offer['maxQuantity']);
    }
}

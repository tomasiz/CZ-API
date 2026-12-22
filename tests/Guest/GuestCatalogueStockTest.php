<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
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
use Casamiza\Domain\Stock\StockItem;
use Casamiza\Domain\Stock\StockPeriod;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;

/**
 * `GET /guest/services` et le matériel (S2) : une option sans assez de matériel libre pour le séjour n'est pas disponible, la quantité
 * d'un service au prix unitaire est plafonnée par le stock libre, le matériel déjà engagé compte, un service sans matériel lié est
 * illimité, et le stock restant n'est jamais exposé. Séjour du 10 au 13 octobre 2026 (horloge figée au 7).
 */
final class GuestCatalogueStockTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const GUEST_ORIGIN = 'http://alpha.localhost:5174';

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a', 'L-prop-a', null, 'Villa', '', 0.0, 0.0, null, guide: new PropertyGuide(beds: 4, timezone: 'Europe/Paris', checkInTime: '15:00', checkOutTime: '11:00')));
        $now = $this->clock->now();
        $this->reservations->add(Reservation::fromGuesty('res-a', new GuestyReservation(
            'G-res-a',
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
        ), null, 'prop-a'));
        $this->context->reset();
    }

    private function item(string $id, int $quantity, int $buffer = 0): void
    {
        $this->context->set('tenant-a');
        $this->stockItems->add(new StockItem($id, $id, $quantity, $buffer));
        $this->context->reset();
    }

    /**
     * @param list<ServiceStockLine> $stock
     * @param list<ServiceOption> $options
     * @param list<ServicePrice> $prices
     */
    private function service(string $id, ServicePricing $pricing, array $options, array $prices, array $stock, bool $beds = false): void
    {
        $this->context->set('tenant-a');
        $this->services->add(new Service($id, new LocalizedText(['fr' => $id]), new LocalizedText(), 'gift', 20.0, false, ServiceMoment::Arrival, 0, true, 1, null, $pricing, null, null, $options, $prices, $beds, null, $stock));
        $this->context->reset();
    }

    private function option(string $id, string $label, string ...$includes): ServiceOption
    {
        return new ServiceOption($id, new LocalizedText(['fr' => $label]), new LocalizedText(), null, false, array_values($includes));
    }

    private function commit(string $item, int $quantity): void
    {
        $now = $this->clock->now();
        $this->stockCommitments->commit('tenant-a', $item, StockPeriod::fromStay('other-stay', $now->modify('+4 days'), $now->modify('+8 days'), $quantity));
    }

    /** @return array<string, array<string, mixed>> offres par nom de service */
    private function offers(): array
    {
        $this->context->set('tenant-a');
        $url = $this->container()->get(GuestAccessService::class)->linkFor('res-a')->url;
        $this->context->reset();
        $session = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => self::GUEST_ORIGIN], ['token' => substr($url, -43)]);
        $data = $this->json($session)['data'];
        self::assertIsArray($data);
        $response = $this->request($this->app, 'GET', '/v1/guest/services', ['Origin' => self::GUEST_ORIGIN] + $this->bearer((string) $data['accessToken']));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $list = $this->json($response)['data'];
        self::assertIsArray($list);

        $byName = [];
        foreach ($list as $offer) {
            self::assertIsArray($offer);
            $byName[(string) $offer['name']] = $offer;
        }

        /** @var array<string, array<string, mixed>> $byName */
        return $byName;
    }

    private function container(): \Psr\Container\ContainerInterface
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);

        return $container;
    }

    /**
     * @param array<string, mixed> $offer
     * @return array<string, bool> disponibilité de chaque option par identifiant
     */
    private static function availability(array $offer): array
    {
        self::assertIsArray($offer['options']);
        $result = [];
        foreach ($offer['options'] as $option) {
            self::assertIsArray($option);
            $result[(string) $option['id']] = (bool) $option['available'];
        }

        return $result;
    }

    /** Pack bébé : dodo (2 lits parapluie), repas (1 chaise), « complet » = dodo + repas. */
    private function packBaby(): void
    {
        $this->item('lit', 2);
        $this->item('chaise', 1);
        $this->service(
            'Pack bébé',
            ServicePricing::Options,
            [$this->option('dodo', 'Dodo'), $this->option('repas', 'Repas'), $this->option('complet', 'Complet', 'dodo', 'repas')],
            [new ServicePrice('dodo', null, 1, 0.0, 35.0), new ServicePrice('repas', null, 1, 0.0, 30.0), new ServicePrice('complet', null, 1, 0.0, 55.0)],
            [new ServiceStockLine('dodo', 'lit', 2), new ServiceStockLine('repas', 'chaise', 1)],
        );
    }

    public function testEnoughStockKeepsEveryOptionAvailable(): void
    {
        $this->packBaby();

        self::assertSame(['dodo' => true, 'repas' => true, 'complet' => true], self::availability($this->offers()['Pack bébé']));
    }

    public function testAnOptionWithoutEnoughMaterialIsUnavailableAndSoIsTheFormulaThatIncludesIt(): void
    {
        $this->packBaby();
        $this->commit('lit', 1); // il ne reste qu'un lit sur les deux : le dodo en demande deux

        $options = self::availability($this->offers()['Pack bébé']);

        self::assertSame(['dodo' => false, 'repas' => true, 'complet' => false], $options);
    }

    public function testCombinedFormulaNeedsWhatItsOptionsNeedAllTogether(): void
    {
        $this->item('lit', 2);
        // Deux options qui prennent chacune un lit : « complet » en prend deux, il n'y en a qu'un.
        $this->service(
            'Pack',
            ServicePricing::Options,
            [$this->option('a', 'A'), $this->option('b', 'B'), $this->option('ab', 'AB', 'a', 'b')],
            [new ServicePrice('a', null, 1, 0.0, 10.0), new ServicePrice('b', null, 1, 0.0, 10.0), new ServicePrice('ab', null, 1, 0.0, 15.0)],
            [new ServiceStockLine('a', 'lit', 1), new ServiceStockLine('b', 'lit', 1)],
        );
        $this->commit('lit', 1);

        self::assertSame(['a' => true, 'b' => true, 'ab' => false], self::availability($this->offers()['Pack']));
    }

    public function testEachOptionSaysHowManyTimesTheFreeMaterialAllowsIt(): void
    {
        $this->item('lit', 5);
        $this->service(
            'Pack',
            ServicePricing::Options,
            [$this->option('dodo', 'Dodo'), $this->option('libre', 'Libre')],
            [new ServicePrice('dodo', null, 1, 0.0, 35.0), new ServicePrice('libre', null, 1, 0.0, 10.0)],
            [new ServiceStockLine('dodo', 'lit', 2)],
        );

        $options = $this->offers()['Pack']['options'];
        self::assertIsArray($options);

        // Sans matériel lié : pas de plafond.
        self::assertSame([2, null], array_column($options, 'maxQuantity'));
    }

    public function testCommitmentsOutsideTheStayDoNotCount(): void
    {
        $this->packBaby();
        $now = $this->clock->now();
        $this->stockCommitments->commit('tenant-a', 'lit', StockPeriod::fromStay('later', $now->modify('+20 days'), $now->modify('+25 days'), 2));

        self::assertSame(['dodo' => true, 'repas' => true, 'complet' => true], self::availability($this->offers()['Pack bébé']));
    }

    public function testQuantityOfAUnitPricedServiceIsCappedByFreeStockAndBeds(): void
    {
        $this->item('kit', 7);
        // 2 kits par unité : 3 unités tiennent ; les lits (4) ne limitent pas.
        $this->service('Plage', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 20.0)], [new ServiceStockLine(null, 'kit', 2)], true);

        $offer = $this->offers()['Plage'];

        self::assertSame(3, $offer['maxQuantity']);
        self::assertTrue($offer['available']);
    }

    public function testNoFreeMaterialMakesAUnitPricedServiceUnavailable(): void
    {
        $this->item('kit', 3);
        $this->service('Plage', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 20.0)], [new ServiceStockLine(null, 'kit', 2)]);
        $this->commit('kit', 2); // 1 libre, il en faut 2 par unité

        $offer = $this->offers()['Plage'];

        self::assertSame(0, $offer['maxQuantity']);
        self::assertFalse($offer['available']);
    }

    public function testServiceWithoutLinkedMaterialIsUnlimited(): void
    {
        $this->service('Panier', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 20.0)], []);

        $offer = $this->offers()['Panier'];

        self::assertNull($offer['maxQuantity']);
        self::assertTrue($offer['available']);
    }

    public function testRemainingStockIsNeverExposed(): void
    {
        $this->packBaby();

        $body = json_encode($this->offers(), JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('stock', strtolower($body));
        self::assertStringNotContainsString('"lit"', $body);
    }

    public function testStockOfAnotherTenantIsIgnored(): void
    {
        // Même identifiant de matériel chez le tenant B : il ne compte jamais pour A.
        $this->context->set('tenant-b');
        $this->stockItems->add(new StockItem('lit', 'lit', 100, 0));
        $this->context->reset();
        $this->item('lit', 1);
        $this->service('Lit', ServicePricing::PerUnit, [], [new ServicePrice(null, null, 1, 0.0, 20.0)], [new ServiceStockLine(null, 'lit', 1)]);

        self::assertSame(1, $this->offers()['Lit']['maxQuantity']);
    }
}

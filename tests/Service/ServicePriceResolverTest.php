<?php

declare(strict_types=1);

namespace Casamiza\Tests\Service;

use Casamiza\Domain\Service\FixedPriceSource;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Domain\Service\ServicePriceResolver;
use PHPUnit\Framework\TestCase;

/** Prix effectif : surcharge du logement, sinon défaut ; palier de nuits ; partie fixe + unitaire × quantité. */
final class ServicePriceResolverTest extends TestCase
{
    /** @param list<ServicePrice> $prices */
    private function service(array $prices, ?FixedPriceSource $fixedFrom = null): Service
    {
        return new Service('s', new LocalizedText(['fr' => 'S']), new LocalizedText(), 'gift', 20.0, false, ServiceMoment::During, 0, true, 1, null, prices: $prices, fixedFrom: $fixedFrom);
    }

    public function testTheCleaningFeeOfThePropertyFillsAMissingFixedPart(): void
    {
        $prices = [new ServicePrice(null, null, 1, null, 20.0), new ServicePrice(null, 'p1', 1, 90.0, 20.0)];
        $resolver = new ServicePriceResolver();
        $service = $this->service($prices, FixedPriceSource::CleaningFee);

        self::assertSame(106.0, $resolver->resolve($service, null, 'p2', 2, 66.0)?->total(2), 'Ménage 66 € + 2 × 20 €.');
        self::assertSame(90.0, $resolver->resolve($service, null, 'p1', 2, 66.0)?->fixedPrice, 'Une ligne saisie l\'emporte sur Guesty.');
        self::assertNull($resolver->resolve($service, null, 'p2', 2, 0.0)?->total(), 'Ménage à 0 : à renseigner à la main.');
        self::assertNull($resolver->resolve($service, null, 'p2', 2, null)?->total());
        self::assertNull($resolver->resolve($this->service($prices), null, 'p2', 2, 66.0)?->total(), 'Sans `fixedFrom`, le ménage du logement est ignoré.');
    }

    public function testTheDefaultLineAppliesWhenAPropertyHasNoOwn(): void
    {
        $price = (new ServicePriceResolver())->resolve($this->service([new ServicePrice(null, null, 1, 0.0, 20.0)]), null, 'p1', 3);

        self::assertNotNull($price);
        self::assertSame(20.0, $price->total());
        self::assertSame(60.0, $price->total(3));
    }

    public function testAPropertyOverrideReplacesTheDefaultLines(): void
    {
        $service = $this->service([
            new ServicePrice(null, null, 1, 0.0, 20.0),
            new ServicePrice(null, 'p1', 1, 0.0, 15.0),
        ]);
        $resolver = new ServicePriceResolver();

        self::assertSame(15.0, $resolver->resolve($service, null, 'p1', 2)?->total());
        self::assertSame(20.0, $resolver->resolve($service, null, 'p2', 2)?->total(), 'Un autre logement garde le défaut.');
    }

    public function testTheTierIsTheHighestThresholdNotAboveTheNights(): void
    {
        $service = $this->service([
            new ServicePrice(null, null, 1, 0.0, 35.0),
            new ServicePrice(null, null, 6, 0.0, 55.0),
        ]);
        $resolver = new ServicePriceResolver();

        self::assertSame(35.0, $resolver->resolve($service, null, 'p1', 1)?->total());
        self::assertSame(35.0, $resolver->resolve($service, null, 'p1', 5)?->total());
        self::assertSame(55.0, $resolver->resolve($service, null, 'p1', 6)?->total());
        self::assertSame(55.0, $resolver->resolve($service, null, 'p1', 20)?->total());
    }

    public function testAPropertyWithoutAMatchingTierFallsBackToTheDefaultLines(): void
    {
        $service = $this->service([
            new ServicePrice(null, null, 1, 0.0, 20.0),
            new ServicePrice(null, 'p1', 4, 0.0, 10.0),
        ]);

        self::assertSame(20.0, (new ServicePriceResolver())->resolve($service, null, 'p1', 2)?->total());
        self::assertSame(10.0, (new ServicePriceResolver())->resolve($service, null, 'p1', 4)?->total());
    }

    public function testTheFixedPartAddsToTheUnitPriceAndAMissingOneMakesTheTotalUnknown(): void
    {
        $service = $this->service([
            new ServicePrice(null, null, 1, null, 20.0),
            new ServicePrice(null, 'p1', 1, 90.0, 20.0),
        ]);
        $resolver = new ServicePriceResolver();

        self::assertSame(130.0, $resolver->resolve($service, null, 'p1', 2)?->total(2), '90 € de partie fixe + 2 × 20 €.');
        self::assertNull($resolver->resolve($service, null, 'p2', 2)?->total(), 'Partie fixe à renseigner : pas de prix.');
    }

    public function testOptionsAreResolvedIndependently(): void
    {
        $service = $this->service([
            new ServicePrice('dodo', null, 1, 0.0, 35.0),
            new ServicePrice('repas', null, 1, 0.0, 30.0),
        ]);
        $resolver = new ServicePriceResolver();

        self::assertSame(30.0, $resolver->resolve($service, 'repas', 'p1', 2)?->total());
        self::assertNull($resolver->resolve($service, 'ghost', 'p1', 2));
        self::assertNull($resolver->resolve($service, null, 'p1', 2), 'Sans option, aucune ligne du service lui-même.');
    }
}

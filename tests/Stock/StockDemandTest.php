<?php

declare(strict_types=1);

namespace Casamiza\Tests\Stock;

use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\ServiceStockLine;
use Casamiza\Domain\Stock\StockAvailability;
use Casamiza\Domain\Stock\StockDemand;
use PHPUnit\Framework\TestCase;

/** Besoin en matériel d'une commande : dépliage des formules, quantités, cumul sur un panier, et ce que le stock libre permet. */
final class StockDemandTest extends TestCase
{
    private function pack(): Service
    {
        $label = new LocalizedText(['fr' => 'x']);

        return new Service(
            's',
            new LocalizedText(['fr' => 'Pack']),
            new LocalizedText(),
            'baby',
            20.0,
            false,
            ServiceMoment::Arrival,
            0,
            true,
            1,
            null,
            ServicePricing::Options,
            null,
            null,
            [
                new ServiceOption('dodo', $label, $label, null, false),
                new ServiceOption('repas', $label, $label, null, false),
                new ServiceOption('complet', $label, $label, null, false, ['dodo', 'repas']),
            ],
            [],
            false,
            null,
            [new ServiceStockLine('dodo', 'lit', 1), new ServiceStockLine('repas', 'chaise', 1), new ServiceStockLine('dodo', 'drap', 2)],
        );
    }

    public function testAnOptionConsumesItsOwnLines(): void
    {
        self::assertSame(['lit' => 1, 'drap' => 2], StockDemand::for($this->pack(), 'dodo')->units());
    }

    public function testAFormulaConsumesWhatItsOptionsConsume(): void
    {
        self::assertEqualsCanonicalizing(['lit' => 1, 'drap' => 2, 'chaise' => 1], StockDemand::for($this->pack(), 'complet')->units());
    }

    public function testQuantityMultipliesAndAnOptionWithoutMaterialNeedsNothing(): void
    {
        self::assertSame(['lit' => 3, 'drap' => 6], StockDemand::for($this->pack(), 'dodo', 3)->units());
        self::assertTrue(StockDemand::for($this->pack(), 'inconnue')->isEmpty());
    }

    public function testACartAddsUpPerMaterial(): void
    {
        $cart = StockDemand::for($this->pack(), 'dodo')->add(StockDemand::for($this->pack(), 'complet'));

        self::assertEqualsCanonicalizing(['lit' => 2, 'drap' => 4, 'chaise' => 1], $cart->units());
        self::assertTrue(StockDemand::none()->add(StockDemand::none())->isEmpty());
    }

    public function testFreeStockSaysHowManyTimesADemandFits(): void
    {
        $stock = new StockAvailability(['lit' => 3, 'drap' => 3, 'chaise' => 5]);

        self::assertSame(1, $stock->timesFits(StockDemand::for($this->pack(), 'dodo'))); // 3 draps pour 2 par unité
        self::assertSame(5, $stock->timesFits(StockDemand::for($this->pack(), 'repas')));
        self::assertNull($stock->timesFits(StockDemand::none()));
        self::assertSame(0, (new StockAvailability([]))->timesFits(StockDemand::for($this->pack(), 'repas')));
    }
}

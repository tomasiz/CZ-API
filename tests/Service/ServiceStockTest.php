<?php

declare(strict_types=1);

namespace Casamiza\Tests\Service;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Stock\StockItem;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Psr\Http\Message\ResponseInterface;

/** Matériel lié aux services et aux options (S2) : écriture, règles, remplacement, suppression d'un matériel lié, isolation. */
final class ServiceStockTest extends AuthTestCase
{
    use ResetsTenantContext;

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri = '/v1/services', ?array $json = null): ResponseInterface
    {
        return $this->request($this->app, $method, $uri, $this->bearer($this->accessToken('alice@a.test')), $json);
    }

    /** @return array<string, mixed> */
    private function data(ResponseInterface $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @return list<array<string, mixed>> */
    private function listing(): array
    {
        $response = $this->call('GET');
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    /** @return array<string, list<string>> */
    private function fieldErrors(ResponseInterface $response): array
    {
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $error = $this->json($response)['error'];
        self::assertIsArray($error);
        self::assertIsArray($error['fields']);

        /** @var array<string, list<string>> */
        return $error['fields'];
    }

    private function item(string $name = 'Lit parapluie', int $quantity = 2): string
    {
        return (string) $this->data($this->call('POST', '/v1/stock-items', ['name' => $name, 'quantity' => $quantity]), 201)['id'];
    }

    /** @return array<string, mixed> */
    private function perUnit(string $item, int $quantity = 2): array
    {
        return [
            'name' => ['fr' => 'Plage'],
            'icon' => 'gift',
            'moment' => 'arrival',
            'prices' => [['unitPrice' => 20]],
            'stock' => [['stockItemId' => $item, 'quantity' => $quantity]],
        ];
    }

    /** @return array<string, mixed> */
    private function pack(string $lit, string $chaise): array
    {
        return [
            'name' => ['fr' => 'Pack bébé'],
            'icon' => 'baby',
            'moment' => 'arrival',
            'pricing' => 'options',
            'options' => [
                ['id' => 'dodo', 'label' => ['fr' => 'Dodo']],
                ['id' => 'repas', 'label' => ['fr' => 'Repas']],
                ['id' => 'complet', 'label' => ['fr' => 'Complet'], 'includes' => ['dodo', 'repas']],
            ],
            'prices' => [
                ['optionId' => 'dodo', 'unitPrice' => 35],
                ['optionId' => 'repas', 'unitPrice' => 30],
                ['optionId' => 'complet', 'unitPrice' => 55],
            ],
            'stock' => [
                ['optionId' => 'dodo', 'stockItemId' => $lit, 'quantity' => 1],
                ['optionId' => 'repas', 'stockItemId' => $chaise, 'quantity' => 1],
            ],
        ];
    }

    public function testAUnitPricedServiceKeepsItsMaterial(): void
    {
        $kit = $this->item('Kit plage', 6);

        $created = $this->data($this->call('POST', '/v1/services', $this->perUnit($kit, 2)), 201);

        self::assertSame([['optionId' => null, 'stockItemId' => $kit, 'quantity' => 2]], $created['stock']);
        self::assertSame($created['stock'], $this->listing()[0]['stock'] ?? null);
    }

    public function testOptionsKeepTheirMaterialUnderTheirRealIds(): void
    {
        $lit = $this->item();
        $chaise = $this->item('Chaise haute', 1);

        $created = $this->data($this->call('POST', '/v1/services', $this->pack($lit, $chaise)), 201);

        self::assertIsArray($created['options']);
        self::assertIsArray($created['stock']);
        $dodo = $created['options'][0]['id'];
        $repas = $created['options'][1]['id'];
        self::assertNotSame('dodo', $dodo);
        self::assertCount(2, $created['stock']);
        self::assertSame($dodo, $created['stock'][0]['optionId']);
        self::assertSame($repas, $created['stock'][1]['optionId']);
        // La relecture donne la même chose.
        self::assertSame($created['stock'], $this->listing()[0]['stock'] ?? null);
    }

    public function testAFormulaThatIncludesOtherOptionsHasNoMaterialOfItsOwn(): void
    {
        $lit = $this->item();
        $body = $this->pack($lit, $this->item('Chaise haute', 1));
        $body['stock'][] = ['optionId' => 'complet', 'stockItemId' => $lit, 'quantity' => 1];

        self::assertSame(['stock.2.optionId' => ['not_allowed']], $this->fieldErrors($this->call('POST', '/v1/services', $body)));
    }

    public function testMaterialRules(): void
    {
        $lit = $this->item();

        // Service au prix unitaire : pas d'option ; quantité de 1 à 1000 ; pas deux fois le même matériel.
        $body = $this->perUnit($lit);
        $body['stock'] = [
            ['optionId' => 'x', 'stockItemId' => $lit, 'quantity' => 1],
            ['stockItemId' => $lit, 'quantity' => 1],
            ['stockItemId' => $lit, 'quantity' => 1],
        ];
        self::assertSame(
            ['stock.0.optionId' => ['not_allowed'], 'stock.2' => ['duplicate']],
            $this->fieldErrors($this->call('POST', '/v1/services', $body)),
        );

        $body['stock'] = [['stockItemId' => $lit, 'quantity' => 0]];
        self::assertSame(['stock.0.quantity' => ['out_of_range']], $this->fieldErrors($this->call('POST', '/v1/services', $body)));

        // Service à options : l'option est obligatoire et doit exister.
        $pack = $this->pack($lit, $lit);
        $pack['stock'] = [['stockItemId' => $lit, 'quantity' => 1], ['optionId' => 'inconnue', 'stockItemId' => $lit, 'quantity' => 1]];
        self::assertSame(
            ['stock.0.optionId' => ['required'], 'stock.1.optionId' => ['invalid_value']],
            $this->fieldErrors($this->call('POST', '/v1/services', $pack)),
        );
    }

    public function testUnknownMaterialIsRefused(): void
    {
        $body = $this->perUnit('00000000-0000-7000-8000-000000000000');

        self::assertSame(['stock.0.stockItemId' => ['invalid_value']], $this->fieldErrors($this->call('POST', '/v1/services', $body)));
    }

    public function testMaterialOfAnotherTenantIsRefusedAsUnknown(): void
    {
        $this->context->set('tenant-b');
        $this->stockItems->add(new StockItem('item-b', 'Lit B', 5, 0));
        $this->context->reset();

        self::assertSame(['stock.0.stockItemId' => ['invalid_value']], $this->fieldErrors($this->call('POST', '/v1/services', $this->perUnit('item-b'))));
    }

    public function testStockIsReplacedAsAWholeAndKeptWhenAbsent(): void
    {
        $kit = $this->item('Kit plage', 6);
        $other = $this->item('Parasol', 3);
        $id = (string) $this->data($this->call('POST', '/v1/services', $this->perUnit($kit)), 201)['id'];

        // Une modification qui n'en parle pas laisse le matériel tel quel.
        $kept = $this->data($this->call('PATCH', '/v1/services/' . $id, ['icon' => 'sun']));
        self::assertSame([['optionId' => null, 'stockItemId' => $kit, 'quantity' => 2]], $kept['stock']);

        // Envoyée, la liste remplace l'ancienne en entier.
        $replaced = $this->data($this->call('PATCH', '/v1/services/' . $id, ['stock' => [['stockItemId' => $other, 'quantity' => 1]]]));
        self::assertSame([['optionId' => null, 'stockItemId' => $other, 'quantity' => 1]], $replaced['stock']);

        self::assertSame([], $this->data($this->call('PATCH', '/v1/services/' . $id, ['stock' => []]))['stock']);
    }

    public function testRemovingAnOptionDropsItsMaterial(): void
    {
        $lit = $this->item();
        $chaise = $this->item('Chaise haute', 1);
        $created = $this->data($this->call('POST', '/v1/services', $this->pack($lit, $chaise)), 201);
        self::assertIsArray($created['options']);
        $dodo = $created['options'][0]['id'];

        // Le « complet » et le « repas » disparaissent sans renvoyer le matériel : seules les lignes du dodo restent.
        $patched = $this->data($this->call('PATCH', '/v1/services/' . $created['id'], [
            'options' => [['id' => $dodo, 'label' => ['fr' => 'Dodo']]],
            'prices' => [['optionId' => $dodo, 'unitPrice' => 35]],
        ]));

        self::assertSame([['optionId' => $dodo, 'stockItemId' => $lit, 'quantity' => 1]], $patched['stock']);
    }

    public function testAMaterialLinkedToAnActiveServiceCannotBeDeleted(): void
    {
        $kit = $this->item('Kit plage', 6);
        $service = (string) $this->data($this->call('POST', '/v1/services', $this->perUnit($kit)), 201)['id'];

        $refused = $this->call('DELETE', '/v1/stock-items/' . $kit);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('stock_item_in_use', $this->json($refused)['error']['code'] ?? null);

        // Désactivé, le service ne retient plus le matériel.
        $this->data($this->call('PATCH', '/v1/services/' . $service, ['active' => false]));
        self::assertSame(204, $this->call('DELETE', '/v1/stock-items/' . $kit)->getStatusCode());
    }

    public function testLinkChangesAreAudited(): void
    {
        $kit = $this->item('Kit plage', 6);
        $id = (string) $this->data($this->call('POST', '/v1/services', $this->perUnit($kit)), 201)['id'];

        $this->call('PATCH', '/v1/services/' . $id, ['stock' => [['stockItemId' => $kit, 'quantity' => 3]]]);

        $entry = null;
        foreach ($this->audit->entries as $candidate) {
            if ($candidate->action === AuditAction::ServiceUpdated) {
                $entry = $candidate;
            }
        }
        self::assertNotNull($entry);
        self::assertContains('stock', $entry->context['fields'] ?? []);
        self::assertArrayHasKey('stock', $entry->context);
    }
}

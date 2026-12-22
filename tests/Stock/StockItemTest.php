<?php

declare(strict_types=1);

namespace Casamiza\Tests\Stock;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Stock\StockPeriod;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;

/** Matériel prêté (`/stock-items`) : droits, ajustements, refus sous les engagements, suppression, isolation par tenant. */
final class StockItemTest extends AuthTestCase
{
    use ResetsTenantContext;

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri = '/v1/stock-items', ?array $json = null, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, $method, $uri, $this->bearer($this->accessToken($email)), $json);
    }

    /** @return array<string, mixed> */
    private function item(ResponseInterface $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    /** @return array<string, mixed> */
    private function create(string $name = 'Lit parapluie', int $quantity = 2, string $email = 'alice@a.test'): array
    {
        return $this->item($this->call('POST', '/v1/stock-items', ['name' => $name, 'quantity' => $quantity], $email), 201);
    }

    /** @return list<array<string, mixed>> */
    private function listing(string $email = 'alice@a.test'): array
    {
        $response = $this->call('GET', '/v1/stock-items', null, $email);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    private function commit(string $itemId, string $from, string $to, int $quantity = 1, string $reservation = 'res', string $tenant = 'tenant-a'): void
    {
        $this->stockCommitments->commit($tenant, $itemId, StockPeriod::fromStay($reservation, new DateTimeImmutable($from), new DateTimeImmutable($to), $quantity));
    }

    /** @return array<string, list<string>> */
    private function fieldErrors(ResponseInterface $response): array
    {
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('validation_failed', $this->errorCode($response));
        $error = $this->json($response)['error'];
        self::assertIsArray($error);
        self::assertIsArray($error['fields']);

        /** @var array<string, list<string>> */
        return $error['fields'];
    }

    public function testEveryoneReadsAndAdjustsButOnlyAdministratorsManageTheItems(): void
    {
        $item = $this->create();

        self::assertCount(1, $this->listing('marc@a.test'), 'Un gestionnaire voit le matériel.');
        $adjusted = $this->item($this->call('POST', '/v1/stock-items/' . $item['id'] . '/adjustments', ['delta' => -1, 'reason' => 'broken'], 'marc@a.test'));
        self::assertSame(1, $adjusted['quantity'], 'Un gestionnaire constate une casse.');
        self::assertCount(1, $this->item($this->call('GET', '/v1/stock-items/' . $item['id'] . '/adjustments', null, 'marc@a.test')) ?: []);

        foreach ([['POST', '/v1/stock-items', ['name' => 'Chaise']], ['PATCH', '/v1/stock-items/' . $item['id'], ['quantity' => 9]], ['DELETE', '/v1/stock-items/' . $item['id'], null]] as [$method, $uri, $json]) {
            $response = $this->call($method, $uri, $json, 'marc@a.test');
            self::assertSame(403, $response->getStatusCode(), $method);
            self::assertSame('forbidden', $this->errorCode($response));
        }
        self::assertSame(1, $this->listing()[0]['quantity']);
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/stock-items')->getStatusCode());
    }

    public function testCreationAppliesDefaultsAndSortsByName(): void
    {
        $this->create('Poussette', 1);
        $minimal = $this->item($this->call('POST', '/v1/stock-items', ['name' => '  Chaise haute  ']), 201);

        self::assertSame('Chaise haute', $minimal['name']);
        self::assertSame(0, $minimal['quantity']);
        self::assertSame(0, $minimal['bufferDays']);
        self::assertSame(['Chaise haute', 'Poussette'], array_map(static fn(array $i): mixed => $i['name'], $this->listing()));
        self::assertCount(2, $this->audit->of(AuditAction::StockItemCreated));
    }

    public function testTheListSaysHowManyUnitsAreInUseToday(): void
    {
        // Horloge figée au 2026-10-07.
        $id = (string) $this->create('Lit parapluie', 5)['id'];
        self::assertSame(0, $this->listing()[0]['inUse']);

        $this->commit($id, '2026-10-05', '2026-10-09', 1, 'res-now-a');
        $this->commit($id, '2026-10-06', '2026-10-12', 2, 'res-now-b');
        $this->commit($id, '2026-10-20', '2026-10-22', 5, 'res-later');
        $this->commit($id, '2026-10-03', '2026-10-07', 4, 'res-left-today'); // départ aujourd'hui : déjà reparti

        self::assertSame(3, $this->listing()[0]['inUse']);
    }

    public function testTheCleaningBufferCountsAsInUse(): void
    {
        $id = (string) $this->item($this->call('POST', '/v1/stock-items', ['name' => 'Chaise haute', 'quantity' => 2, 'bufferDays' => 2]), 201)['id'];
        $this->commit($id, '2026-10-03', '2026-10-07', 1, 'res-left-today');

        self::assertSame(1, $this->listing()[0]['inUse']);
    }

    public function testValidation(): void
    {
        self::assertSame(['name' => ['required']], $this->fieldErrors($this->call('POST', '/v1/stock-items', ['quantity' => 3])));
        $errors = $this->fieldErrors($this->call('POST', '/v1/stock-items', ['name' => 'X', 'quantity' => -1, 'bufferDays' => 'abc', 'color' => 'red']));
        self::assertSame(['out_of_range'], $errors['quantity']);
        self::assertSame(['invalid_type'], $errors['bufferDays']);
        self::assertSame(['unknown_field'], $errors['color']);

        $item = $this->create();
        self::assertSame(['name' => ['required']], $this->fieldErrors($this->call('PATCH', '/v1/stock-items/' . $item['id'], ['name' => ''])));
        self::assertSame(['delta' => ['required']], $this->fieldErrors($this->call('POST', '/v1/stock-items/' . $item['id'] . '/adjustments', ['reason' => 'lost'])));
        self::assertSame(['delta' => ['out_of_range']], $this->fieldErrors($this->call('POST', '/v1/stock-items/' . $item['id'] . '/adjustments', ['delta' => 0, 'reason' => 'lost'])));
        self::assertSame(['reason' => ['invalid_value']], $this->fieldErrors($this->call('POST', '/v1/stock-items/' . $item['id'] . '/adjustments', ['delta' => 1, 'reason' => 'stolen'])));
    }

    public function testAnAdjustmentChangesTheQuantityAndKeepsAHistory(): void
    {
        $item = $this->create('Lit parapluie', 2);
        $id = (string) $item['id'];

        $this->call('POST', "/v1/stock-items/{$id}/adjustments", ['delta' => 3, 'reason' => 'found', 'note' => 'Retrouvé dans la cave']);
        $this->call('POST', "/v1/stock-items/{$id}/adjustments", ['delta' => -2, 'reason' => 'lost']);

        self::assertSame(3, $this->listing()[0]['quantity']);
        $history = $this->json($this->call('GET', "/v1/stock-items/{$id}/adjustments"))['data'];
        self::assertIsArray($history);
        self::assertSame([-2, 3], array_map(static fn(array $a): mixed => $a['delta'], $history), 'Du plus récent au plus ancien.');
        self::assertSame(['lost', 'found'], array_map(static fn(array $a): mixed => $a['reason'], $history));
        self::assertSame([5, 2], array_map(static fn(array $a): mixed => $a['quantityBefore'], $history));
        self::assertSame('user-admin', $history[0]['userId']);
        self::assertSame('Retrouvé dans la cave', $history[1]['note']);

        $entry = $this->audit->of(AuditAction::StockAdjusted)[0];
        self::assertSame(['delta' => 3, 'reason' => 'found', 'from' => 2, 'to' => 5], $entry->context);
        self::assertStringNotContainsString('cave', json_encode($entry->context, JSON_THROW_ON_ERROR), 'La note libre reste hors du journal d\'audit.');
    }

    public function testTheQuantityCannotGoBelowZero(): void
    {
        $item = $this->create('Poussette', 1);

        $fields = $this->fieldErrors($this->call('POST', '/v1/stock-items/' . $item['id'] . '/adjustments', ['delta' => -2, 'reason' => 'lost']));

        self::assertSame(['delta' => ['below_zero']], $fields);
        self::assertSame(1, $this->listing()[0]['quantity']);
    }

    public function testEditingTheQuantityGoesThroughTheHistoryAsACorrection(): void
    {
        $item = $this->create('Poussette', 2);

        $updated = $this->item($this->call('PATCH', '/v1/stock-items/' . $item['id'], ['quantity' => 5, 'bufferDays' => 1, 'name' => 'Poussette double']));

        self::assertSame(['Poussette double', 5, 1], [$updated['name'], $updated['quantity'], $updated['bufferDays']]);
        $history = $this->json($this->call('GET', '/v1/stock-items/' . $item['id'] . '/adjustments'))['data'];
        self::assertIsArray($history);
        self::assertSame(['correction', 3, 2, 5], [$history[0]['reason'], $history[0]['delta'], $history[0]['quantityBefore'], $history[0]['quantityAfter']]);
        $context = $this->audit->of(AuditAction::StockItemUpdated)[0]->context;
        self::assertSame(['from' => 2, 'to' => 5], $context['quantity']);
    }

    public function testReducingBelowCommitmentsIsBlockedWithTheStaysInvolved(): void
    {
        $item = $this->create('Lit parapluie', 2);
        $id = (string) $item['id'];
        $this->commit($id, '2026-10-10', '2026-10-14', 1, 'res-a');
        $this->commit($id, '2026-10-12', '2026-10-16', 1, 'res-b');
        $this->commit($id, '2026-11-20', '2026-11-22', 1, 'res-later');
        $this->commit($id, '2026-09-01', '2026-09-05', 2, 'res-past');

        $blocked = $this->call('POST', "/v1/stock-items/{$id}/adjustments", ['delta' => -1, 'reason' => 'broken'], 'marc@a.test');

        self::assertSame(422, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame('stock_below_commitments', $this->errorCode($blocked));
        $error = $this->json($blocked)['error'];
        self::assertIsArray($error);
        self::assertIsArray($error['details']);
        self::assertSame(1, $error['details']['quantity']);
        self::assertSame(2, $error['details']['required']);
        self::assertSame([
            ['reservationId' => 'res-a', 'checkIn' => '2026-10-10', 'checkOut' => '2026-10-14', 'quantity' => 1],
            ['reservationId' => 'res-b', 'checkIn' => '2026-10-12', 'checkOut' => '2026-10-16', 'quantity' => 1],
        ], $error['details']['conflicts'], 'Le séjour passé et le séjour isolé ne sont pas en cause.');
        self::assertSame(2, $this->listing()[0]['quantity'], 'Rien n\'est changé.');
        self::assertSame([], $this->stockAdjustments->forItem($id), 'Ni historique ni audit pour un refus.');
        self::assertSame([], $this->audit->of(AuditAction::StockAdjusted));

        $patch = $this->call('PATCH', "/v1/stock-items/{$id}", ['quantity' => 1]);
        self::assertSame('stock_below_commitments', $this->errorCode($patch));
    }

    public function testReducingToWhatIsStillNeededIsAllowed(): void
    {
        $item = $this->create('Lit parapluie', 3);
        $id = (string) $item['id'];
        $this->commit($id, '2026-10-10', '2026-10-14', 1, 'res-a');
        $this->commit($id, '2026-10-12', '2026-10-16', 1, 'res-b');

        $result = $this->item($this->call('POST', "/v1/stock-items/{$id}/adjustments", ['delta' => -1, 'reason' => 'broken']));

        self::assertSame(2, $result['quantity']);
    }

    public function testRaisingTheBufferCannotCreateAnOverlap(): void
    {
        $item = $this->create('Lit parapluie', 1);
        $id = (string) $item['id'];
        $this->commit($id, '2026-10-10', '2026-10-12', 1, 'res-a');
        $this->commit($id, '2026-10-12', '2026-10-14', 1, 'res-b');

        $blocked = $this->call('PATCH', "/v1/stock-items/{$id}", ['bufferDays' => 1]);

        self::assertSame('stock_below_commitments', $this->errorCode($blocked));
        self::assertSame(0, $this->listing()[0]['bufferDays']);
    }

    public function testDeletionIsRefusedWhileStaysUseTheItem(): void
    {
        $busy = $this->create('Poussette', 1);
        $free = $this->create('Chaise haute', 1);
        $this->commit((string) $busy['id'], '2026-10-10', '2026-10-12');

        $refused = $this->call('DELETE', '/v1/stock-items/' . $busy['id']);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('stock_item_in_use', $this->errorCode($refused));

        self::assertSame(204, $this->call('DELETE', '/v1/stock-items/' . $free['id'])->getStatusCode());
        self::assertSame(['Poussette'], array_map(static fn(array $i): mixed => $i['name'], $this->listing()));
        self::assertSame(404, $this->call('DELETE', '/v1/stock-items/' . $free['id'])->getStatusCode());
        self::assertCount(1, $this->audit->of(AuditAction::StockItemDeleted));
    }

    public function testATenantNeverSeesOrChangesTheOthersItems(): void
    {
        $item = $this->create('Poussette', 2);
        $id = (string) $item['id'];

        self::assertSame([], $this->listing('bob@b.test'));
        foreach ([
            ['PATCH', "/v1/stock-items/{$id}", ['quantity' => 0]],
            ['DELETE', "/v1/stock-items/{$id}", null],
            ['GET', "/v1/stock-items/{$id}/adjustments", null],
            ['POST', "/v1/stock-items/{$id}/adjustments", ['delta' => -1, 'reason' => 'lost']],
        ] as [$method, $uri, $json]) {
            $response = $this->call($method, $uri, $json, 'bob@b.test');
            self::assertSame(404, $response->getStatusCode(), $method);
            self::assertSame('stock_item_not_found', $this->errorCode($response));
        }
        self::assertSame(2, $this->listing()[0]['quantity']);
    }

    public function testCommitmentsOfAnotherTenantDoNotBlock(): void
    {
        $item = $this->create('Poussette', 2);
        $this->commit((string) $item['id'], '2026-10-10', '2026-10-14', 2, 'res-b', 'tenant-b');

        $result = $this->item($this->call('POST', '/v1/stock-items/' . $item['id'] . '/adjustments', ['delta' => -2, 'reason' => 'lost']));

        self::assertSame(0, $result['quantity']);
    }
}

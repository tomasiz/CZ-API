<?php

declare(strict_types=1);

namespace Casamiza\Tests\Service;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Property\Property;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Psr\Http\Message\ResponseInterface;

/** Catalogue des ventes additionnelles (`/services`) : lecture pour tous, modification pour les administrateurs, isolation par tenant. */
final class ServiceCatalogueTest extends AuthTestCase
{
    use ResetsTenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a1', 'LA1', null, 'Villa A1', '', 0.0, 0.0, null));
        $this->properties->add(new Property('prop-a2', 'LA2', null, 'Villa A2', '', 0.0, 0.0, null));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add(new Property('prop-b1', 'LB1', null, 'Chalet B1', '', 0.0, 0.0, null));
        $this->context->reset();
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri = '/v1/services', ?array $json = null, string $email = 'alice@a.test'): ResponseInterface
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

    /** @return list<array<string, mixed>> */
    private function listing(string $email = 'alice@a.test'): array
    {
        $response = $this->call('GET', '/v1/services', null, $email);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    /** @return array<string, mixed> */
    private function validBody(string $name = 'Départ tardif'): array
    {
        return [
            'name' => ['fr' => $name],
            'description' => ['fr' => 'Libérez le logement plus tard.'],
            'icon' => 'log-out',
            'prices' => [['unitPrice' => 30]],
            'moment' => 'departure',
            'noticeHours' => 24,
            'needsValidation' => true,
        ];
    }

    /**
     * Prix unitaire de la première ligne de prix d'un service (la ligne par défaut d'un service sans option).
     *
     * @param array<array-key, mixed> $service
     */
    private function unitPrice(array $service): mixed
    {
        self::assertIsArray($service['prices']);
        self::assertIsArray($service['prices'][0]);

        return $service['prices'][0]['unitPrice'];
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

    public function testEveryoneReadsButOnlyAdministratorsWrite(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->validBody()), 201);

        self::assertCount(1, $this->listing('marc@a.test'), 'Un gestionnaire voit le catalogue.');
        foreach ([['POST', '/v1/services', $this->validBody()], ['PATCH', '/v1/services/' . $created['id'], ['prices' => [['unitPrice' => 1]]]], ['DELETE', '/v1/services/' . $created['id'], null]] as [$method, $uri, $json]) {
            $response = $this->call($method, $uri, $json, 'marc@a.test');
            self::assertSame(403, $response->getStatusCode(), $method);
            self::assertSame('forbidden', $this->errorCode($response));
        }
        self::assertEquals(30, $this->unitPrice($this->listing()[0]));
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/services')->getStatusCode());
    }

    public function testCreationAppliesDefaultsAndKeepsOrder(): void
    {
        $first = $this->item($this->call('POST', '/v1/services', $this->validBody('Premier')), 201);
        $second = $this->item($this->call('POST', '/v1/services', $this->validBody('Second')), 201);

        self::assertSame(['fr' => 'Premier'], $first['name']);
        self::assertSame(['fr' => 'Libérez le logement plus tard.'], $first['description']);
        self::assertEquals(20, $first['vatRate'], 'TVA de 20 % par défaut.');
        self::assertTrue($first['active']);
        self::assertTrue($first['needsValidation']);
        self::assertNull($first['propertyIds'], 'Tous les logements par défaut.');
        self::assertSame('departure', $first['moment']);
        self::assertSame(1, $first['position']);
        self::assertSame(2, $second['position']);
        self::assertSame(['Premier', 'Second'], array_map(static fn(array $s): mixed => $s['name']['fr'], $this->listing()));
    }

    public function testAMinimalServiceGetsEmptyTextsAsObjects(): void
    {
        $response = $this->call('POST', '/v1/services', ['name' => ['fr' => 'Bouteille'], 'icon' => 'wine', 'prices' => [['unitPrice' => '12,50']], 'moment' => 'arrival']);

        $created = $this->item($response, 201);
        self::assertSame(12.5, $this->unitPrice($created));
        self::assertSame('per-unit', $created['pricing']);
        self::assertSame([], $created['options']);
        self::assertNull($created['maxQuantity']);
        self::assertStringContainsString('"description":{}', (string) $response->getBody(), 'Une carte langue → texte vide reste un objet JSON.');
        self::assertFalse($created['needsValidation']);
        self::assertSame(0, $created['noticeHours']);
    }

    public function testTextsAreWrittenInEverySupportedLanguageAndReplacedAsAWhole(): void
    {
        $texts = ['fr' => 'Panier garni', 'en' => 'Welcome basket', 'it' => 'Cesto di benvenuto', 'de' => 'Willkommenskorb'];
        $created = $this->item($this->call('POST', '/v1/services', ['name' => $texts, 'description' => ['fr' => 'Produits locaux', 'en' => 'Local products']] + $this->validBody()), 201);

        self::assertSame($texts, $created['name']);
        self::assertSame(['fr' => 'Produits locaux', 'en' => 'Local products'], $created['description']);
        $uri = '/v1/services/' . $created['id'];

        // Un texte vide efface cette langue ; les autres sont gardées ; une carte est remplacée en entier.
        $cleared = $this->item($this->call('PATCH', $uri, ['name' => ['fr' => 'Panier garni', 'en' => '', 'it' => 'Cesto', 'de' => 'Willkommenskorb']]));
        self::assertSame(['fr' => 'Panier garni', 'it' => 'Cesto', 'de' => 'Willkommenskorb'], $cleared['name']);
        self::assertSame(['fr' => 'Panier garni'], $this->item($this->call('PATCH', $uri, ['name' => ['fr' => 'Panier garni']]))['name']);

        // Le français reste obligatoire pour le nom, même quand une autre langue est fournie.
        self::assertSame(['required'], $this->fieldErrors($this->call('PATCH', $uri, ['name' => ['en' => 'Only English']]))['name.fr']);
        // Une langue non gérée est refusée.
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('PATCH', $uri, ['name' => ['fr' => 'Panier', 'es' => 'Cesta']]))['name']);
        // Chaque langue a sa propre limite de longueur.
        self::assertSame(['too_long'], $this->fieldErrors($this->call('PATCH', $uri, ['name' => ['fr' => 'Panier', 'de' => str_repeat('a', 61)]]))['name.de']);
        self::assertSame(['too_long'], $this->fieldErrors($this->call('PATCH', $uri, ['description' => ['it' => str_repeat('a', 501)]]))['description.it']);
    }

    public function testCreationValidatesEveryField(): void
    {
        $errors = $this->fieldErrors($this->call('POST', '/v1/services', []));
        self::assertSame(['name.fr' => ['required'], 'icon' => ['required'], 'moment' => ['required']], $errors);

        $errors = $this->fieldErrors($this->call('POST', '/v1/services', [
            'icon' => 'Bad Icon!', 'vatRate' => 101, 'noticeHours' => 721, 'position' => -1, 'unknown' => 1,
        ] + $this->validBody()));
        self::assertSame(['invalid_format'], $errors['icon']);
        self::assertSame(['out_of_range'], $errors['vatRate']);
        self::assertSame(['out_of_range'], $errors['noticeHours']);
        self::assertSame(['out_of_range'], $errors['position']);
        self::assertSame(['unknown_field'], $errors['unknown']);

        self::assertSame(['out_of_range'], $this->fieldErrors($this->call('POST', '/v1/services', ['prices' => [['unitPrice' => -1]]] + $this->validBody()))['prices.0.unitPrice']);
        self::assertSame(['invalid_format'], $this->fieldErrors($this->call('POST', '/v1/services', ['prices' => [['unitPrice' => 1.234]]] + $this->validBody()))['prices.0.unitPrice']);
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', ['prices' => [[]]] + $this->validBody()))['prices.0.unitPrice']);
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', ['prices' => []] + $this->validBody()))['prices'], 'Un prix par défaut est obligatoire.');
        self::assertSame(['unknown_field'], $this->fieldErrors($this->call('POST', '/v1/services', ['price' => 5] + $this->validBody()))['price'], 'L\'ancien champ `price` n\'existe plus.');
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', ['moment' => 'later'] + $this->validBody()))['moment']);
        self::assertSame(['invalid_type'], $this->fieldErrors($this->call('POST', '/v1/services', ['needsValidation' => 'yes'] + $this->validBody()))['needsValidation']);

        self::assertSame(['too_long'], $this->fieldErrors($this->call('POST', '/v1/services', ['name' => ['fr' => str_repeat('a', 61)]] + $this->validBody()))['name.fr']);
        self::assertSame(['too_long'], $this->fieldErrors($this->call('POST', '/v1/services', ['description' => ['fr' => str_repeat('a', 501)]] + $this->validBody()))['description.fr']);
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', ['name' => ['xx' => 'Nom']] + $this->validBody()))['name']);
        self::assertSame(['invalid_type'], $this->fieldErrors($this->call('POST', '/v1/services', ['name' => 'Nom'] + $this->validBody()))['name']);
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', ['name' => ['fr' => '   ']] + $this->validBody()))['name.fr']);

        self::assertSame([], $this->listing(), 'Aucun service enregistré par une saisie refusée.');
    }

    public function testPropertiesMustBelongToTheTenant(): void
    {
        $selection = $this->item($this->call('POST', '/v1/services', $this->validBody() + ['propertyIds' => ['prop-a1', 'prop-a1', 'prop-a2']]), 201);
        self::assertSame(['prop-a1', 'prop-a2'], $selection['propertyIds'], 'Les doublons sont ignorés.');

        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', ['propertyIds' => []] + $this->validBody()))['propertyIds']);
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', ['propertyIds' => ['prop-b1']] + $this->validBody()))['propertyIds'], 'Le logement d\'un autre tenant est refusé comme un inconnu.');
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', ['propertyIds' => ['ghost']] + $this->validBody()))['propertyIds']);
        self::assertSame(['invalid_type'], $this->fieldErrors($this->call('POST', '/v1/services', ['propertyIds' => 'prop-a1'] + $this->validBody()))['propertyIds']);
        self::assertCount(1, $this->listing());
    }

    public function testUpdateIsPartial(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->validBody() + ['propertyIds' => ['prop-a1']]), 201);
        $uri = '/v1/services/' . $created['id'];

        $updated = $this->item($this->call('PATCH', $uri, ['prices' => [['unitPrice' => 45.5]], 'active' => false]));
        self::assertSame(45.5, $this->unitPrice($updated));
        self::assertFalse($updated['active']);
        self::assertSame(['fr' => 'Départ tardif'], $updated['name'], 'Les champs absents ne changent pas.');
        self::assertSame(['prop-a1'], $updated['propertyIds']);

        self::assertNull($this->item($this->call('PATCH', $uri, ['propertyIds' => null]))['propertyIds'], 'null = tous les logements.');
        self::assertSame(['prop-a2'], $this->item($this->call('PATCH', $uri, ['propertyIds' => ['prop-a2']]))['propertyIds']);
        self::assertSame(['fr' => 'Autre nom'], $this->item($this->call('PATCH', $uri, ['name' => ['fr' => 'Autre nom']]))['name']);
        self::assertSame(['fr' => 'Autre nom'], $this->listing()[0]['name']);

        self::assertSame(422, $this->call('PATCH', $uri, ['name' => []])->getStatusCode(), 'Un nom sans français est refusé.');
        self::assertSame(422, $this->call('PATCH', $uri, ['id' => 'x'])->getStatusCode(), 'L\'identifiant ne se modifie pas.');
    }

    public function testDeletionIsLogicalAndFinal(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->validBody()), 201);
        $uri = '/v1/services/' . $created['id'];

        self::assertSame(204, $this->call('DELETE', $uri)->getStatusCode());
        self::assertSame([], $this->listing());
        foreach (['DELETE', 'PATCH'] as $method) {
            $again = $this->call($method, $uri, $method === 'PATCH' ? ['active' => false] : null);
            self::assertSame(404, $again->getStatusCode(), $method);
            self::assertSame('service_not_found', $this->errorCode($again));
        }
        self::assertCount(1, $this->services->rows, 'La ligne est gardée (suppression logique).');
    }

    public function testATenantNeverSeesOrTouchesAnothersCatalogue(): void
    {
        $mine = $this->item($this->call('POST', '/v1/services', $this->validBody('Chez A')), 201);
        $theirs = $this->item($this->call('POST', '/v1/services', $this->validBody('Chez B'), 'bob@b.test'), 201);

        self::assertSame(['Chez A'], array_map(static fn(array $s): mixed => $s['name']['fr'], $this->listing()));
        self::assertSame(['Chez B'], array_map(static fn(array $s): mixed => $s['name']['fr'], $this->listing('bob@b.test')));
        foreach (['PATCH', 'DELETE'] as $method) {
            $response = $this->call($method, '/v1/services/' . $theirs['id'], $method === 'PATCH' ? ['active' => false] : null);
            self::assertSame(404, $response->getStatusCode(), $method);
            self::assertSame('service_not_found', $this->errorCode($response));
        }
        self::assertEquals(30, $this->unitPrice($this->listing('bob@b.test')[0]));
        self::assertNotSame($mine['id'], $theirs['id']);
    }

    public function testChangesAreAudited(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->validBody()), 201);
        $uri = '/v1/services/' . $created['id'];
        $this->call('PATCH', $uri, ['prices' => [['unitPrice' => 35]]]);
        $this->call('PATCH', $uri, ['prices' => [['unitPrice' => 35]]]); // inchangé : rien n'est journalisé
        $this->call('DELETE', $uri);

        self::assertSame([AuditAction::ServiceCreated, AuditAction::ServiceUpdated, AuditAction::ServiceDeleted], array_values(array_filter(
            $this->audit->actions(),
            static fn(AuditAction $a): bool => in_array($a, [AuditAction::ServiceCreated, AuditAction::ServiceUpdated, AuditAction::ServiceDeleted], true),
        )));
        $update = $this->audit->of(AuditAction::ServiceUpdated)[0];
        self::assertSame('Départ tardif', $update->targetLabel);
        self::assertSame(['prices'], $update->context['fields'] ?? null);
        $line = static fn(float $unit): array => ['optionId' => null, 'propertyId' => null, 'minNights' => 1, 'fixedPrice' => 0.0, 'unitPrice' => $unit];
        self::assertSame(['from' => [$line(30.0)], 'to' => [$line(35.0)]], $update->context['prices'] ?? null);
    }
}

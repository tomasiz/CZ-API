<?php

declare(strict_types=1);

namespace Casamiza\Tests\Service;

use Casamiza\Domain\Property\Property;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Psr\Http\Message\ResponseInterface;

/** Catalogue v2 : options, créneaux, inclusions et lignes de prix (`/services`, administrateurs). */
final class ServiceOptionsTest extends AuthTestCase
{
    use ResetsTenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a1', 'LA1', null, 'Villa A1', '', 0.0, 0.0, null));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add(new Property('prop-b1', 'LB1', null, 'Chalet B1', '', 0.0, 0.0, null));
        $this->context->reset();
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri = '/v1/services', ?array $json = null): ResponseInterface
    {
        return $this->request($this->app, $method, $uri, $this->bearer($this->accessToken('alice@a.test')), $json);
    }

    /** @return array<string, mixed> */
    private function item(ResponseInterface $response, int $status = 200): array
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

    /** @return array<string, mixed> */
    private function packBaby(): array
    {
        return [
            'name' => ['fr' => 'Pack bébé'],
            'icon' => 'baby',
            'moment' => 'before-arrival',
            'pricing' => 'options',
            'options' => [
                ['id' => 'dodo', 'label' => ['fr' => 'Dodo']],
                ['id' => 'repas', 'label' => ['fr' => 'Repas']],
                ['id' => 'complet', 'label' => ['fr' => 'Complet'], 'includes' => ['dodo', 'repas']],
            ],
            'prices' => [
                ['optionId' => 'dodo', 'unitPrice' => 35],
                ['optionId' => 'dodo', 'minNights' => 6, 'unitPrice' => 55],
                ['optionId' => 'repas', 'unitPrice' => 30],
                ['optionId' => 'complet', 'unitPrice' => 55],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function lateCheckout(): array
    {
        return [
            'name' => ['fr' => 'Départ tardif'],
            'icon' => 'log-out',
            'moment' => 'departure',
            'pricing' => 'options',
            'slotKind' => 'late-checkout',
            'options' => [
                ['id' => 'a', 'time' => '14:00', 'requiresNoTurnover' => false],
                ['id' => 'b', 'time' => '16:00', 'requiresNoTurnover' => true],
            ],
            'prices' => [['optionId' => 'a', 'unitPrice' => 20], ['optionId' => 'b', 'unitPrice' => 30]],
        ];
    }

    public function testAServiceWithOptionsKeepsThemInOrderWithRealIdentifiers(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->packBaby()), 201);

        self::assertSame('options', $created['pricing']);
        self::assertIsArray($created['options']);
        self::assertSame(['Dodo', 'Repas', 'Complet'], array_map(static fn(array $o): mixed => $o['label']['fr'], $created['options']));
        $ids = array_map(static fn(array $o): mixed => $o['id'], $created['options']);
        self::assertNotContains('dodo', $ids, 'Les clés de la requête sont remplacées par de vrais identifiants.');
        self::assertSame([$ids[0], $ids[1]], $created['options'][2]['includes'], 'Les inclusions suivent les nouveaux identifiants.');
        self::assertIsArray($created['prices']);
        self::assertSame($ids[0], $created['prices'][0]['optionId']);
        self::assertCount(4, $created['prices']);
        self::assertSame(6, $created['prices'][1]['minNights']);
    }

    public function testAnExistingOptionKeepsItsIdentityWhenTheServiceIsEdited(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->packBaby()), 201);
        self::assertIsArray($created['options']);
        [$dodo, $repas, $complet] = $created['options'];
        $uri = '/v1/services/' . $created['id'];

        $updated = $this->item($this->call('PATCH', $uri, [
            'options' => [
                ['id' => $dodo['id'], 'label' => ['fr' => 'Lit parapluie']],
                ['id' => $complet['id'], 'label' => ['fr' => 'Complet'], 'includes' => [$dodo['id'], 'poussette']],
                ['id' => 'poussette', 'label' => ['fr' => 'Poussette']],
            ],
            'prices' => [
                ['optionId' => $dodo['id'], 'unitPrice' => 35],
                ['optionId' => $complet['id'], 'unitPrice' => 55],
                ['optionId' => 'poussette', 'unitPrice' => 25],
            ],
        ]));

        self::assertIsArray($updated['options']);
        self::assertSame($dodo['id'], $updated['options'][0]['id']);
        self::assertSame($complet['id'], $updated['options'][1]['id']);
        self::assertNotSame('poussette', $updated['options'][2]['id']);
        self::assertSame([$dodo['id'], $updated['options'][2]['id']], $updated['options'][1]['includes']);
        self::assertNotContains($repas['id'], array_map(static fn(array $o): mixed => $o['id'], $updated['options']), 'Une option absente de la liste est supprimée.');
    }

    public function testPricesAloneCanBeChangedWithoutResendingOptions(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->packBaby()), 201);
        self::assertIsArray($created['options']);
        $dodo = $created['options'][0]['id'];

        $updated = $this->item($this->call('PATCH', '/v1/services/' . $created['id'], ['prices' => [
            ['optionId' => $dodo, 'unitPrice' => 40],
            ['optionId' => $created['options'][1]['id'], 'unitPrice' => 30],
            ['optionId' => $created['options'][2]['id'], 'unitPrice' => 55],
        ]]));

        self::assertCount(3, $updated['prices'] ?? []);
        self::assertCount(3, $updated['options'] ?? []);
    }

    public function testASlotServiceNeedsATimeAndNoLabel(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->lateCheckout()), 201);

        self::assertSame('late-checkout', $created['slotKind']);
        self::assertIsArray($created['options']);
        self::assertSame(['14:00', '16:00'], array_map(static fn(array $o): mixed => $o['time'], $created['options']));
        self::assertSame([false, true], array_map(static fn(array $o): mixed => $o['requiresNoTurnover'], $created['options']));

        $body = $this->lateCheckout();
        $body['options'][0]['time'] = null;
        $body['options'][1]['time'] = '25:00';
        $errors = $this->fieldErrors($this->call('POST', '/v1/services', $body));
        self::assertSame(['required'], $errors['options.0.time']);
        self::assertSame(['invalid_format'], $errors['options.1.time']);
    }

    public function testATimeOrATurnoverFlagOnAClassicOptionIsRefused(): void
    {
        $body = $this->packBaby();
        $body['options'][0]['time'] = '14:00';
        $body['options'][0]['requiresNoTurnover'] = true;
        $body['options'][1]['label'] = [];
        $errors = $this->fieldErrors($this->call('POST', '/v1/services', $body));

        self::assertSame(['not_allowed'], $errors['options.0.time']);
        self::assertSame(['not_allowed'], $errors['options.0.requiresNoTurnover']);
        self::assertSame(['required'], $errors['options.1.label.fr']);
    }

    public function testInclusionsStayInsideTheServiceAndOneLevelDeep(): void
    {
        $body = $this->packBaby();
        $body['options'][2]['includes'] = ['dodo', 'ghost'];
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['options.2.includes']);

        $body = $this->packBaby();
        $body['options'][2]['includes'] = ['complet'];
        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['options.2.includes'], 'Une option ne s\'inclut pas elle-même.');

        $body = $this->packBaby();
        $body['options'][0]['includes'] = ['repas'];
        $body['options'][1]['includes'] = ['dodo'];
        self::assertArrayHasKey('options.0.includes', $this->fieldErrors($this->call('POST', '/v1/services', $body)), 'Pas de cycle ni d\'inclusion en cascade.');

        $body = $this->lateCheckout();
        $body['options'][1]['includes'] = ['a'];
        self::assertSame(['not_allowed'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['options.1.includes']);
    }

    public function testPricingRulesTieOptionsAndPricesTogether(): void
    {
        // Sans option, pas de tarification par options.
        $body = ['pricing' => 'options', 'options' => [], 'prices' => []] + $this->packBaby();
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['options']);

        // Un service au prix unitaire n'a ni option, ni sens de créneau.
        $body = ['pricing' => 'per-unit', 'prices' => [['unitPrice' => 5]], 'slotKind' => 'early-checkin'] + $this->packBaby();
        $errors = $this->fieldErrors($this->call('POST', '/v1/services', $body));
        self::assertSame(['not_allowed'], $errors['options']);
        self::assertSame(['not_allowed'], $errors['slotKind']);

        // Chaque option a un prix par défaut dès la première nuit.
        $body = $this->packBaby();
        array_splice($body['prices'], 3, 1);
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['prices']);
        $body = $this->packBaby();
        $body['prices'][0]['minNights'] = 2;
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['prices'], 'Un palier à partir de 2 nuits ne remplace pas le prix par défaut.');

        // Une ligne vise une option du service, et pas deux fois la même case.
        $body = $this->packBaby();
        $body['prices'][] = ['optionId' => 'ghost', 'unitPrice' => 1];
        $body['prices'][] = ['optionId' => 'dodo', 'unitPrice' => 36];
        $errors = $this->fieldErrors($this->call('POST', '/v1/services', $body));
        self::assertSame(['invalid_value'], $errors['prices.4.optionId']);
        self::assertSame(['duplicate'], $errors['prices.5']);

        $body = ['prices' => [['unitPrice' => 5, 'optionId' => 'x']]] + $this->packBaby();
        $body['pricing'] = 'per-unit';
        $body['options'] = [];
        unset($body['slotKind']);
        self::assertSame(['not_allowed'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['prices.0.optionId']);

        // Le plafond de quantité n'a de sens que pour le prix unitaire.
        $body = ['maxQuantity' => 3] + $this->packBaby();
        self::assertSame(['not_allowed'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['maxQuantity']);
        $body = ['limitToBeds' => true] + $this->packBaby();
        self::assertSame(['not_allowed'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['limitToBeds']);

        $body = ['pricing' => 'per-unit', 'options' => [], 'prices' => [['unitPrice' => 20]], 'limitToBeds' => true, 'maxQuantity' => 4] + $this->packBaby();
        $created = $this->item($this->call('POST', '/v1/services', $body), 201);
        self::assertTrue($created['limitToBeds']);
        self::assertSame(4, $created['maxQuantity']);
    }

    public function testDuplicateOptionKeysAreRefused(): void
    {
        $body = $this->packBaby();
        $body['options'][1]['id'] = 'dodo';

        self::assertSame(['duplicate'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['options.1.id']);
        $body = $this->packBaby();
        unset($body['options'][0]['id']);
        self::assertSame(['required'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['options.0.id']);
    }

    public function testPerPropertyPricesNeedARealPropertyOfTheTenant(): void
    {
        $body = ['prices' => [['unitPrice' => 20], ['propertyId' => 'prop-a1', 'minNights' => 3, 'fixedPrice' => 90, 'unitPrice' => 18]]] + $this->lateCheckout();
        $body = ['pricing' => 'per-unit', 'options' => [], 'slotKind' => null, 'maxQuantity' => 4] + $body;
        $created = $this->item($this->call('POST', '/v1/services', $body), 201);
        self::assertSame(4, $created['maxQuantity']);
        self::assertIsArray($created['prices']);
        self::assertSame('prop-a1', $created['prices'][1]['propertyId']);
        self::assertEquals(90, $created['prices'][1]['fixedPrice']);

        foreach (['prop-b1', 'ghost'] as $foreign) {
            $body['prices'][1]['propertyId'] = $foreign;
            self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', $body))['prices.1.propertyId'], $foreign);
        }
    }

    public function testAMissingFixedPartIsKeptAsNullAndAnAbsentOneIsZero(): void
    {
        $body = ['pricing' => 'per-unit', 'options' => [], 'slotKind' => null, 'prices' => [
            ['unitPrice' => 20, 'fixedPrice' => null],
            ['propertyId' => 'prop-a1', 'unitPrice' => 18],
        ]] + $this->lateCheckout();
        $created = $this->item($this->call('POST', '/v1/services', $body), 201);

        self::assertIsArray($created['prices']);
        self::assertNull($created['prices'][0]['fixedPrice'], 'null : partie fixe à renseigner.');
        self::assertEquals(0, $created['prices'][1]['fixedPrice'], 'Absente : pas de partie fixe.');
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function refreshBody(array $extra = []): array
    {
        return $extra + [
            'name' => ['fr' => 'Rafraîchissement'],
            'icon' => 'sparkles',
            'moment' => 'during',
            'limitToBeds' => true,
            'prices' => [['unitPrice' => 20, 'fixedPrice' => null]],
        ];
    }

    private function addProperties(): void
    {
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a2', 'LA2', null, 'Villa A2', '', 66.0, 0.0, null));
        $this->properties->add(new Property('prop-a3', 'LA3', null, 'Ancienne villa', '', 0.0, 0.0, $this->clock->now()));
        $this->context->reset();
    }

    public function testTheFlagListsActivePropertiesWhoseFixedPartIsStillToBeEntered(): void
    {
        $this->addProperties();

        // Ménage de Guesty : seul prop-a1 (ménage à 0) reste à renseigner ; l'archivé n'est jamais signalé.
        $created = $this->item($this->call('POST', '/v1/services', $this->refreshBody(['fixedFrom' => 'cleaning-fee'])), 201);
        self::assertSame('cleaning-fee', $created['fixedFrom']);
        self::assertSame(['prop-a1'], $created['needsFixedPrice']);

        // Une ligne saisie à la main avec un montant fixe lève le drapeau.
        $uri = '/v1/services/' . $created['id'];
        $fixed = $this->item($this->call('PATCH', $uri, ['prices' => [
            ['unitPrice' => 20, 'fixedPrice' => null],
            ['propertyId' => 'prop-a1', 'unitPrice' => 20, 'fixedPrice' => 80],
        ]]));
        self::assertSame([], $fixed['needsFixedPrice']);
        self::assertSame([], $this->listing()[0]['needsFixedPrice']);

        // Saisi logement par logement : tous les logements actifs du service sont à renseigner.
        $manual = $this->item($this->call('POST', '/v1/services', $this->refreshBody()), 201);
        self::assertSame(['prop-a1', 'prop-a2'], $manual['needsFixedPrice']);

        // Limité à une sélection : seuls ses logements comptent.
        $selection = $this->item($this->call('POST', '/v1/services', $this->refreshBody(['propertyIds' => ['prop-a2']])), 201);
        self::assertSame(['prop-a2'], $selection['needsFixedPrice']);

        // Un montant fixe déjà donné (même 0) : rien à renseigner.
        $classic = $this->item($this->call('POST', '/v1/services', $this->refreshBody(['prices' => [['unitPrice' => 20]]])), 201);
        self::assertSame([], $classic['needsFixedPrice']);
    }

    public function testTheFixedPartSourceFollowsItsRules(): void
    {
        $errors = $this->fieldErrors($this->call('POST', '/v1/services', ['fixedFrom' => 'cleaning-fee'] + $this->packBaby()));
        self::assertSame(['not_allowed'], $errors['fixedFrom'], 'Pas pour un service à options.');

        $withFixed = $this->refreshBody(['fixedFrom' => 'cleaning-fee', 'prices' => [['unitPrice' => 20, 'fixedPrice' => 10]]]);
        self::assertSame(['not_allowed'], $this->fieldErrors($this->call('POST', '/v1/services', $withFixed))['fixedFrom'], 'La ligne par défaut a déjà un montant fixe.');

        self::assertSame(['invalid_value'], $this->fieldErrors($this->call('POST', '/v1/services', $this->refreshBody(['fixedFrom' => 'linen-fee'])))['fixedFrom']);

        $created = $this->item($this->call('POST', '/v1/services', $this->refreshBody(['fixedFrom' => 'cleaning-fee'])), 201);
        $cleared = $this->item($this->call('PATCH', '/v1/services/' . $created['id'], ['fixedFrom' => null]));
        self::assertNull($cleared['fixedFrom'], 'null : le montant se saisit logement par logement.');
    }

    public function testOptionsAndPricesAreRemovedWithTheirService(): void
    {
        $created = $this->item($this->call('POST', '/v1/services', $this->packBaby()), 201);
        self::assertSame(204, $this->call('DELETE', '/v1/services/' . $created['id'])->getStatusCode());
        self::assertSame([], $this->item($this->call('GET'))); // aucun service listé
    }
}

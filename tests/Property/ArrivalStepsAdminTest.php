<?php

declare(strict_types=1);

namespace Casamiza\Tests\Property;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Property\ArrivalStepsImportService;
use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Tests\Auth\AuthTestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Photos du chemin d'arrivée gérées depuis l'administration : ajout à la fin ou à une position, remplacement, suppression,
 * ordre. Administrateurs et gestionnaires ; une liste ordonnée sans trou (1, 2, 3…).
 */
final class ArrivalStepsAdminTest extends AuthTestCase
{
    private const MANAGER = 'marc@a.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a', 'L-a', null, 'Glycines', '27 rue', 0.0, 0.0, null));
        $this->properties->add(new Property('prop-a2', 'L-a2', null, 'Casa Lara', '1 rue', 0.0, 0.0, null));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add(new Property('prop-b', 'L-b', null, 'Chalet', '2 chemin', 0.0, 0.0, null));
        $this->context->reset();
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri, ?array $json = null, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, $method, $uri, $this->bearer($this->accessToken($email)), $json);
    }

    /** @param array<string, string> $fields */
    private function upload(string $uri, string $content, array $fields = [], string $email = 'alice@a.test'): ResponseInterface
    {
        $file = new UploadedFile((new StreamFactory())->createStream($content), 'photo.bin', 'application/octet-stream', strlen($content), UPLOAD_ERR_OK);
        $request = (new ServerRequestFactory())->createServerRequest('POST', $uri, ['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('Authorization', 'Bearer ' . $this->accessToken($email))
            ->withUploadedFiles(['file' => $file]);
        if ($fields !== []) {
            $request = $request->withParsedBody($fields);
        }

        return $this->app->handle($request);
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

    /** @return list<array{id: string, position: int, version: string}> */
    private function steps(string $propertyId = 'prop-a', string $email = 'alice@a.test'): array
    {
        $response = $this->call('GET', "/v1/properties/{$propertyId}/arrival-steps", null, $email);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array{id: string, position: int, version: string}> $data */
        return $data;
    }

    /** @return list<string> identifiants dans l'ordre */
    private function ids(string $propertyId = 'prop-a'): array
    {
        return array_map(static fn(array $step): string => $step['id'], $this->steps($propertyId));
    }

    private function add(string $content, string $propertyId = 'prop-a', ?int $position = null, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->upload("/v1/properties/{$propertyId}/arrival-steps", $content, $position === null ? [] : ['position' => (string) $position], $email);
    }

    private function bytes(string $propertyId, string $stepId): string
    {
        $response = $this->call('GET', "/v1/properties/{$propertyId}/arrival-steps/{$stepId}/file");
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/webp', $response->getHeaderLine('Content-Type'));

        return (string) $response->getBody();
    }

    public function testPhotosAreAddedAtTheEndThenInsertedAtAPosition(): void
    {
        $a = (string) $this->data($this->add('IMG-a'), 201)['id'];
        $b = (string) $this->data($this->add('IMG-b'), 201)['id'];
        $c = (string) $this->data($this->add('IMG-c'), 201)['id'];
        self::assertSame([$a, $b, $c], $this->ids());

        // Insertion à la position 2 : les suivantes sont décalées, la numérotation reste 1, 2, 3, 4.
        $x = $this->data($this->add('IMG-x', 'prop-a', 2), 201);
        self::assertSame(2, $x['position']);
        self::assertSame([$a, (string) $x['id'], $b, $c], $this->ids());
        self::assertSame([1, 2, 3, 4], array_column($this->steps(), 'position'));
        self::assertSame('webp:IMG-x', $this->bytes('prop-a', (string) $x['id']));

        // La position « N + 1 » ajoute à la fin ; l'ancienne route par position suit le nouvel ordre.
        $last = $this->data($this->add('IMG-last', 'prop-a', 5), 201);
        self::assertSame(5, $last['position']);
        self::assertSame('webp:IMG-x', (string) $this->call('GET', '/v1/properties/prop-a/arrival-steps/2')->getBody());
        self::assertSame(5, $this->data($this->call('GET', '/v1/properties/prop-a'))['arrivalStepsCount']);

        // L'autre logement n'est pas touché.
        self::assertSame([], $this->steps('prop-a2'));
    }

    public function testReplacingAPhotoKeepsItsIdAndPositionAndChangesItsVersion(): void
    {
        $a = $this->data($this->add('IMG-a'), 201);
        $this->add('IMG-b');
        $before = $this->mediaStorage->files;

        $replaced = $this->data($this->upload("/v1/properties/prop-a/arrival-steps/{$a['id']}/file", 'IMG-new'));
        self::assertSame($a['id'], $replaced['id']);
        self::assertSame(1, $replaced['position']);
        self::assertNotSame($a['version'], $replaced['version']);
        self::assertSame('webp:IMG-new', $this->bytes('prop-a', (string) $a['id']));
        self::assertCount(count($before), $this->mediaStorage->files, 'l\'ancien fichier est supprimé');
        self::assertNotContains('webp:IMG-a', $this->mediaStorage->files);
        self::assertSame($replaced['version'], $this->steps()[0]['version']);

        self::assertSame(404, $this->upload('/v1/properties/prop-a/arrival-steps/inconnu/file', 'IMG-x')->getStatusCode());
    }

    public function testRemovingAPhotoClosesTheGapAndDeletesItsFile(): void
    {
        $ids = [];
        foreach (['IMG-a', 'IMG-b', 'IMG-c'] as $content) {
            $ids[] = (string) $this->data($this->add($content), 201)['id'];
        }
        $filesBefore = count($this->mediaStorage->files);

        self::assertSame(204, $this->call('DELETE', "/v1/properties/prop-a/arrival-steps/{$ids[1]}")->getStatusCode());
        self::assertSame([$ids[0], $ids[2]], $this->ids());
        self::assertSame([1, 2], array_column($this->steps(), 'position'));
        self::assertCount($filesBefore - 1, $this->mediaStorage->files);

        $again = $this->call('DELETE', "/v1/properties/prop-a/arrival-steps/{$ids[1]}");
        self::assertSame(404, $again->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($again));
    }

    public function testTheOrderIsSetAsAWholeAndRefusesAnythingElseThanTheExactSteps(): void
    {
        $ids = [];
        foreach (['IMG-a', 'IMG-b', 'IMG-c'] as $content) {
            $ids[] = (string) $this->data($this->add($content), 201)['id'];
        }
        $reversed = array_reverse($ids);

        self::assertSame(204, $this->call('PUT', '/v1/properties/prop-a/arrival-steps/order', ['ids' => $reversed], self::MANAGER)->getStatusCode());
        self::assertSame($reversed, $this->ids());
        self::assertSame('webp:IMG-c', (string) $this->call('GET', '/v1/properties/prop-a/arrival-steps/1')->getBody());

        foreach ([array_slice($reversed, 1), [...$reversed, 'inconnu'], [$reversed[0], $reversed[0], $reversed[1]]] as $bad) {
            $refused = $this->call('PUT', '/v1/properties/prop-a/arrival-steps/order', ['ids' => $bad]);
            self::assertSame(422, $refused->getStatusCode());
            self::assertSame(['ids' => ['invalid_value']], $this->json($refused)['error']['fields'] ?? null);
        }
        self::assertSame(422, $this->call('PUT', '/v1/properties/prop-a/arrival-steps/order', ['ids' => $reversed, 'x' => 1])->getStatusCode());
        self::assertSame($reversed, $this->ids());
    }

    public function testRefusedFilesLeaveNothingBehind(): void
    {
        $this->add('IMG-a');
        $files = count($this->mediaStorage->files);

        foreach ([['VID-clip', 'unsupported_media_type'], ['texte', 'unsupported_media_type'], ['BROKEN', 'invalid_file']] as [$content, $code]) {
            $refused = $this->add($content);
            self::assertSame(422, $refused->getStatusCode(), $content);
            self::assertSame(['file' => [$code]], $this->json($refused)['error']['fields'] ?? null, $content);
        }
        self::assertCount(1, $this->steps());
        self::assertCount($files, $this->mediaStorage->files);

        // Position hors de 1 à N + 1
        foreach ([0, 3, 99] as $position) {
            $refused = $this->add('IMG-b', 'prop-a', $position);
            self::assertSame(422, $refused->getStatusCode(), (string) $position);
            self::assertArrayHasKey('position', $this->json($refused)['error']['fields'] ?? []);
        }

        // Aucun fichier
        $none = $this->call('POST', '/v1/properties/prop-a/arrival-steps', []);
        self::assertSame(422, $none->getStatusCode());
        self::assertSame(['file' => ['required']], $this->json($none)['error']['fields'] ?? null);
    }

    public function testThereIsAMaximumOfThirtySteps(): void
    {
        $this->context->set('tenant-a');
        $rows = [];
        for ($i = 1; $i <= ArrivalStepsImportService::MAX_STEPS; ++$i) {
            $path = $this->mediaStorage->put('tenant-a', 'x' . $i, 'webp');
            $rows[] = new PropertyMedia('s-' . $i, 'prop-a', MediaCollection::ArrivalStep, MediaKind::Image, $i, null, $path, 'image/webp', 2, hash('sha256', 'x' . $i));
        }
        $this->propertyMedia->replace('prop-a', MediaCollection::ArrivalStep, $rows);
        $this->context->reset();

        $refused = $this->add('IMG-31');
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(['file' => ['too_many_media']], $this->json($refused)['error']['fields'] ?? null);
        self::assertCount(ArrivalStepsImportService::MAX_STEPS, $this->steps());
    }

    public function testAManagerCanEditAndEveryActionIsAudited(): void
    {
        $first = (string) $this->data($this->add('IMG-a', 'prop-a', null, self::MANAGER), 201)['id'];
        $second = (string) $this->data($this->add('IMG-b', 'prop-a', null, self::MANAGER), 201)['id'];
        $this->call('PUT', '/v1/properties/prop-a/arrival-steps/order', ['ids' => [$second, $first]], self::MANAGER);
        $this->upload("/v1/properties/prop-a/arrival-steps/{$first}/file", 'IMG-c', [], self::MANAGER);
        $this->call('DELETE', "/v1/properties/prop-a/arrival-steps/{$second}", null, self::MANAGER);

        $actions = array_map(static fn($e): AuditAction => $e->action, $this->audit->entries);
        foreach ([AuditAction::ArrivalStepAdded, AuditAction::ArrivalStepsReordered, AuditAction::ArrivalStepReplaced, AuditAction::ArrivalStepRemoved] as $expected) {
            self::assertContains($expected, $actions, $expected->value);
        }
    }

    public function testAnotherTenantsStepsAreInvisibleAndUntouchable(): void
    {
        $step = (string) $this->data($this->add('IMG-a'), 201)['id'];

        // Le logement et les étapes du tenant A n'existent pas pour le tenant B
        foreach ([['GET', '/v1/properties/prop-a/arrival-steps'], ['POST', "/v1/properties/prop-a/arrival-steps/{$step}/file"], ['DELETE', "/v1/properties/prop-a/arrival-steps/{$step}"], ['PUT', '/v1/properties/prop-a/arrival-steps/order'], ['GET', "/v1/properties/prop-a/arrival-steps/{$step}/file"]] as [$method, $uri]) {
            $response = $method === 'POST' ? $this->upload($uri, 'IMG-b', [], 'bob@b.test') : $this->call($method, $uri, $method === 'PUT' ? ['ids' => [$step]] : null, 'bob@b.test');
            self::assertSame(404, $response->getStatusCode(), "{$method} {$uri}");
            self::assertSame('property_not_found', $this->errorCode($response), "{$method} {$uri}");
        }
        self::assertSame(404, $this->add('IMG-c', 'prop-a', null, 'bob@b.test')->getStatusCode());
        self::assertSame([$step], $this->ids());

        // Une étape d'un autre logement du même tenant n'est pas atteignable par l'identifiant d'un logement voisin
        $other = $this->call('DELETE', "/v1/properties/prop-a2/arrival-steps/{$step}");
        self::assertSame(404, $other->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($other));
    }

    public function testTheStoredOrderIsTheOneTheTravelerReadsByPosition(): void
    {
        // Les routes voyageur lisent par position : l'ordre fait à l'administration est celui du voyageur.
        $this->add('IMG-a');
        $this->add('IMG-b');
        $ids = $this->ids();
        $this->call('PUT', '/v1/properties/prop-a/arrival-steps/order', ['ids' => array_reverse($ids)]);

        $this->context->reset();
        $this->context->set('tenant-a');
        $first = $this->propertyMedia->find('prop-a', MediaCollection::ArrivalStep, 1);
        $this->context->reset();
        self::assertNotNull($first);
        self::assertSame($ids[1], $first->id);
        self::assertSame('webp:IMG-b', $this->mediaStorage->files[$first->path] ?? null);
    }
}

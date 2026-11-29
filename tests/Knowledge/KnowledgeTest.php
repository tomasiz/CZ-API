<?php

declare(strict_types=1);

namespace Casamiza\Tests\Knowledge;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Tests\Auth\AuthTestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Base de connaissance des logements : catégories d'informations (cinq prédéfinies lues dans Guesty à la volée, plus celles que
 * la conciergerie crée), texte interne qui s'ajoute à celui de Guesty, photos et vidéos. Administrateurs et gestionnaires.
 */
final class KnowledgeTest extends AuthTestCase
{
    private const MANAGER = 'marc@a.test';

    protected function setUp(): void
    {
        parent::setUp();
        $guide = new PropertyGuide(
            parkingInstructions: 'Places gratuites dans la rue',
            wifiName: 'Studio Glycines',
            coffeeMachine: 'Nespresso',
            checkInNotes: 'Porte noire',
            checkOutInstructions: 'Brouillez le code',
        );
        $this->context->set('tenant-a');
        $this->properties->add((new Property('prop-a', 'L-a', null, 'Glycines', '27 rue', 0.0, 0.0, null))->withGuide($guide, new PropertyAccess('wifi-secret', '2405', '2710')));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add((new Property('prop-b', 'L-b', null, 'Chalet', '1 chemin', 0.0, 0.0, null))->withGuide(new PropertyGuide(parkingInstructions: 'Cour'), new PropertyAccess()));
        $this->context->reset();
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri, ?array $json = null, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, $method, $uri, $this->bearer($this->accessToken($email)), $json);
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
    private function list(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    private function categoryId(string $code, string $email = 'alice@a.test'): string
    {
        foreach ($this->list($this->call('GET', '/v1/knowledge/categories', null, $email)) as $category) {
            if ($category['code'] === $code) {
                return (string) $category['id'];
            }
        }

        self::fail('catégorie introuvable : ' . $code);
    }

    private function customCategory(string $name = 'Télévision', string $email = 'alice@a.test'): string
    {
        return (string) $this->data($this->call('POST', '/v1/knowledge/categories', ['name' => ['fr' => $name], 'icon' => 'tv'], $email), 201)['id'];
    }

    private function upload(string $propertyId, string $categoryId, string $content, string $email = 'alice@a.test', ?string $label = null): ResponseInterface
    {
        $file = new UploadedFile((new StreamFactory())->createStream($content), 'fichier.bin', 'application/octet-stream', strlen($content), UPLOAD_ERR_OK);
        $request = (new ServerRequestFactory())->createServerRequest('POST', "/v1/properties/{$propertyId}/knowledge/{$categoryId}/media", ['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('Authorization', 'Bearer ' . $this->accessToken($email))
            ->withUploadedFiles(['file' => $file]);
        if ($label !== null) {
            $request = $request->withParsedBody(['label' => $label]);
        }

        return $this->app->handle($request);
    }

    /** @return array<string, mixed> l'entrée de la catégorie dans la base de connaissance du logement */
    private function entry(string $propertyId, string $code, string $email = 'alice@a.test'): array
    {
        foreach ($this->list($this->call('GET', "/v1/properties/{$propertyId}/knowledge", null, $email)) as $entry) {
            self::assertIsArray($entry['category']);
            if ($entry['category']['code'] === $code) {
                return $entry;
            }
        }

        self::fail('entrée introuvable : ' . $code);
    }

    /** @return list<string> identifiants des médias d'une catégorie, dans l'ordre */
    private function mediaIds(string $propertyId, string $code): array
    {
        $media = $this->entry($propertyId, $code)['media'];
        self::assertIsArray($media);

        return array_values(array_map(static fn(array $m): string => (string) $m['id'], $media));
    }

    public function testThereAreFivePredefinedCategoriesInOrderForEveryMember(): void
    {
        foreach (['alice@a.test', self::MANAGER] as $email) {
            $categories = $this->list($this->call('GET', '/v1/knowledge/categories', null, $email));

            self::assertSame(['wifi', 'coffee', 'parking', 'trash', 'luggage'], array_column($categories, 'code'));
            self::assertSame([true, true, true, true, true], array_column($categories, 'isPredefined'));
        }
    }

    public function testArrivalDepartureAndCodesAreNotCategories(): void
    {
        $codes = array_column($this->list($this->call('GET', '/v1/knowledge/categories')), 'code');

        foreach (['arrival', 'check-in', 'check-out', 'departure', 'codes'] as $notACategory) {
            self::assertNotContains($notACategory, $codes);
        }
    }

    public function testManagersAndAdminsCanCreateRenameAndDeleteACustomCategory(): void
    {
        $id = $this->customCategory('Télévision', self::MANAGER);

        $renamed = $this->data($this->call('PATCH', "/v1/knowledge/categories/{$id}", ['name' => ['fr' => 'TV', 'en' => 'TV set'], 'icon' => 'monitor'], 'alice@a.test'));
        self::assertSame(['fr' => 'TV', 'en' => 'TV set'], (array) $renamed['name']);
        self::assertFalse($renamed['isPredefined']);
        self::assertNull($renamed['code']);

        self::assertSame(204, $this->call('DELETE', "/v1/knowledge/categories/{$id}", null, self::MANAGER)->getStatusCode());
        self::assertNotContains($id, array_column($this->list($this->call('GET', '/v1/knowledge/categories')), 'id'));
    }

    public function testACustomCategoryNeedsAFrenchNameAndRefusesUnknownFields(): void
    {
        $response = $this->call('POST', '/v1/knowledge/categories', ['name' => ['en' => 'TV']]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['name.fr' => ['required']], $this->json($response)['error']['fields'] ?? null);

        self::assertSame(422, $this->call('POST', '/v1/knowledge/categories', ['name' => ['fr' => 'TV'], 'code' => 'wifi'])->getStatusCode());
        self::assertSame(422, $this->call('POST', '/v1/knowledge/categories', ['name' => ['fr' => 'TV'], 'icon' => 'Pas Valide'])->getStatusCode());
    }

    public function testPredefinedCategoriesCannotBeRenamedOrDeletedButCanBeReordered(): void
    {
        $parking = $this->categoryId('parking');

        $rename = $this->call('PATCH', "/v1/knowledge/categories/{$parking}", ['name' => ['fr' => 'Stationnement']]);
        self::assertSame(422, $rename->getStatusCode());
        self::assertSame(['name' => ['not_allowed']], $this->json($rename)['error']['fields'] ?? null);

        $delete = $this->call('DELETE', "/v1/knowledge/categories/{$parking}");
        self::assertSame(422, $delete->getStatusCode());
        self::assertSame('category_is_predefined', $this->errorCode($delete));

        self::assertSame(9, $this->data($this->call('PATCH', "/v1/knowledge/categories/{$parking}", ['position' => 9]))['position']);
    }

    public function testCategoriesAreReorderedAsAWholeAndTheNewOrderIsListed(): void
    {
        $tv = $this->customCategory('Télévision');
        $ids = array_column($this->list($this->call('GET', '/v1/knowledge/categories')), 'id');
        self::assertSame($tv, $ids[count($ids) - 1]);

        // Télévision passe en tête, une prédéfinie (Wi-Fi) passe en dernier : l'ordre est libre.
        $wifi = $this->categoryId('wifi');
        $order = array_merge([$tv], array_values(array_filter($ids, static fn(string $id): bool => $id !== $tv && $id !== $wifi)), [$wifi]);
        self::assertSame(204, $this->call('PUT', '/v1/knowledge/categories/order', ['ids' => $order], self::MANAGER)->getStatusCode());
        self::assertSame($order, array_column($this->list($this->call('GET', '/v1/knowledge/categories')), 'id'));

        // Une liste incomplète, avec un inconnu ou un champ en trop est refusée, l'ordre ne bouge pas.
        foreach ([array_slice($order, 1), [...$order, 'inconnu'], array_merge(['inconnu'], array_slice($order, 1))] as $bad) {
            $refused = $this->call('PUT', '/v1/knowledge/categories/order', ['ids' => $bad]);
            self::assertSame(422, $refused->getStatusCode());
            self::assertSame(['ids' => ['invalid_value']], $this->json($refused)['error']['fields'] ?? null);
        }
        self::assertSame(422, $this->call('PUT', '/v1/knowledge/categories/order', ['ids' => $order, 'x' => 1])->getStatusCode());
        self::assertSame($order, array_column($this->list($this->call('GET', '/v1/knowledge/categories')), 'id'));
    }

    public function testACategoryThatHoldsAnItemCannotBeDeleted(): void
    {
        $withText = $this->customCategory('Télévision');
        $this->call('PUT', "/v1/properties/prop-a/knowledge/{$withText}/text", ['text' => ['fr' => 'Chaîne 1']]);
        $blocked = $this->call('DELETE', "/v1/knowledge/categories/{$withText}");
        self::assertSame(409, $blocked->getStatusCode());
        self::assertSame('category_not_empty', $this->errorCode($blocked));

        // Une fois le texte effacé, elle se supprime.
        $this->call('PUT', "/v1/properties/prop-a/knowledge/{$withText}/text", ['text' => new \stdClass()]);
        self::assertSame(204, $this->call('DELETE', "/v1/knowledge/categories/{$withText}")->getStatusCode());

        $withMedia = $this->customCategory('Climatisation');
        $this->data($this->upload('prop-a', $withMedia, 'IMG-1'), 201);
        $blockedByMedia = $this->call('DELETE', "/v1/knowledge/categories/{$withMedia}");
        self::assertSame(409, $blockedByMedia->getStatusCode());
        self::assertSame('category_not_empty', $this->errorCode($blockedByMedia));
    }

    public function testGuestyTextIsReadOnTheFlyAndTheInternalTextCoexistsWithIt(): void
    {
        $parking = $this->entry('prop-a', 'parking');
        self::assertSame(['text' => 'Places gratuites dans la rue', 'wifiName' => null, 'wifiPassword' => null], $parking['guesty']);

        $wifi = $this->entry('prop-a', 'wifi');
        self::assertSame(['text' => null, 'wifiName' => 'Studio Glycines', 'wifiPassword' => 'wifi-secret'], $wifi['guesty']);
        self::assertSame('Nespresso', $this->entry('prop-a', 'coffee')['guesty']['text'] ?? null);

        // Bagages : rien chez Guesty, un texte interne s'ajoute, puis Guesty se remplit et les deux restent.
        self::assertNull($this->entry('prop-a', 'luggage')['guesty']);
        $luggage = $this->categoryId('luggage');
        $entry = $this->data($this->call('PUT', "/v1/properties/prop-a/knowledge/{$luggage}/text", ['text' => ['fr' => 'Consigne au rez-de-chaussée']]));
        self::assertNull($entry['guesty']);
        self::assertSame(['fr' => 'Consigne au rez-de-chaussée'], (array) $entry['internal']);

        $this->context->reset();
        $this->context->set('tenant-a');
        $property = $this->properties->find('prop-a');
        self::assertNotNull($property);
        $guide = $property->guide;
        $this->properties->update($property->withGuide(new PropertyGuide(luggageStorage: 'Pas de consigne', parkingInstructions: $guide->parkingInstructions), $property->access));
        $this->context->reset();

        $both = $this->entry('prop-a', 'luggage');
        self::assertSame('Pas de consigne', $both['guesty']['text'] ?? null);
        self::assertSame(['fr' => 'Consigne au rez-de-chaussée'], (array) $both['internal']);
    }

    public function testTheInternalTextIsKeptPerLanguageAndCanBeCleared(): void
    {
        $trash = $this->categoryId('trash');
        $uri = "/v1/properties/prop-a/knowledge/{$trash}/text";

        $entry = $this->data($this->call('PUT', $uri, ['text' => ['fr' => ' Local à gauche ', 'en' => 'Bins on the left', 'it' => '']]));
        self::assertSame(['fr' => 'Local à gauche', 'en' => 'Bins on the left'], (array) $entry['internal']);

        $cleared = $this->data($this->call('PUT', $uri, ['text' => new \stdClass()]));
        self::assertSame([], (array) $cleared['internal']);
        self::assertSame([], $this->propertyKnowledge->rows);
    }

    public function testTheInternalTextIsValidated(): void
    {
        $trash = $this->categoryId('trash');
        $uri = "/v1/properties/prop-a/knowledge/{$trash}/text";

        $tooLong = $this->call('PUT', $uri, ['text' => ['fr' => str_repeat('a', 2001)]]);
        self::assertSame(422, $tooLong->getStatusCode());
        self::assertSame(['text.fr' => ['too_long']], $this->json($tooLong)['error']['fields'] ?? null);

        self::assertSame(422, $this->call('PUT', $uri, ['text' => ['xx' => 'inconnue']])->getStatusCode());
        self::assertSame(422, $this->call('PUT', $uri, [])->getStatusCode());
        self::assertSame(422, $this->call('PUT', $uri, ['text' => ['fr' => 'a'], 'extra' => 1])->getStatusCode());
    }

    public function testThePasswordNeverGoesToTheAuditLog(): void
    {
        $wifi = $this->categoryId('wifi');

        $this->call('PUT', "/v1/properties/prop-a/knowledge/{$wifi}/text", ['text' => ['fr' => 'Mot de passe de secours : s3cr3t-interne']]);

        $entries = array_values(array_filter($this->audit->entries, static fn($e): bool => $e->action === AuditAction::PropertyKnowledgeTextUpdated));
        self::assertCount(1, $entries);
        self::assertStringNotContainsString('s3cr3t-interne', json_encode($entries[0]->context, JSON_THROW_ON_ERROR));
        self::assertSame(['fr'], $entries[0]->context['languages'] ?? null);
    }

    public function testPhotosAreStoredListedInOrderAndServed(): void
    {
        $coffee = $this->categoryId('coffee');

        $first = $this->data($this->upload('prop-a', $coffee, 'IMG-un', 'alice@a.test', 'Le bac à capsules'), 201);
        $second = $this->data($this->upload('prop-a', $coffee, 'IMG-deux', self::MANAGER), 201);

        self::assertSame([1, 2], [$first['position'], $second['position']]);
        self::assertSame(['image', 'image/webp', 'Le bac à capsules', false], [$first['kind'], $first['mime'], $first['label'], $first['hasPoster']]);
        self::assertArrayNotHasKey('path', $first);
        self::assertSame([(string) $first['id'], (string) $second['id']], $this->mediaIds('prop-a', 'coffee'));

        $file = $this->call('GET', '/v1/properties/prop-a/knowledge/media/' . $first['id'] . '/file');
        self::assertSame(200, $file->getStatusCode());
        self::assertSame('image/webp', $file->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Authorization', $file->getHeaderLine('Vary'));
        self::assertSame('webp:IMG-un', (string) $file->getBody());
    }

    public function testVideosKeepTheirDurationAPosterAndAreServedByRange(): void
    {
        $tv = $this->customCategory();
        $video = $this->data($this->upload('prop-a', $tv, 'VID-contenu'), 201);

        self::assertSame(['video', 'video/mp4', 42, true], [$video['kind'], $video['mime'], $video['durationSeconds'], $video['hasPoster']]);

        $uri = '/v1/properties/prop-a/knowledge/media/' . $video['id'] . '/file';
        $poster = $this->call('GET', $uri . '?poster=1');
        self::assertSame('image/webp', $poster->getHeaderLine('Content-Type'));
        self::assertSame('poster:VID-contenu', (string) $poster->getBody());

        $range = $this->request($this->app, 'GET', $uri, $this->bearer($this->accessToken()) + ['Range' => 'bytes=0-3']);
        self::assertSame(206, $range->getStatusCode());
        self::assertSame('mp4:', (string) $range->getBody());
        self::assertSame('bytes 0-3/15', $range->getHeaderLine('Content-Range'));

        $open = $this->request($this->app, 'GET', $uri, $this->bearer($this->accessToken()) + ['Range' => 'bytes=4-']);
        self::assertSame('VID-contenu', (string) $open->getBody());

        $outside = $this->request($this->app, 'GET', $uri, $this->bearer($this->accessToken()) + ['Range' => 'bytes=500-600']);
        self::assertSame(416, $outside->getStatusCode());
    }

    public function testUnsupportedBrokenAndTooLongFilesAreRefusedAndNothingIsKept(): void
    {
        $coffee = $this->categoryId('coffee');

        foreach ([['%PDF-1.4', 'unsupported_media_type'], ['LONG-video', 'video_too_long'], ['BROKEN-photo', 'invalid_file']] as [$content, $code]) {
            $response = $this->upload('prop-a', $coffee, $content);

            self::assertSame(422, $response->getStatusCode(), $content);
            self::assertSame(['file' => [$code]], $this->json($response)['error']['fields'] ?? null, $content);
        }
        self::assertSame([], $this->mediaStorage->files);
        self::assertSame([], $this->mediaIds('prop-a', 'coffee'));
    }

    public function testAFileIsRequired(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/v1/properties/prop-a/knowledge/' . $this->categoryId('coffee') . '/media', ['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('Authorization', 'Bearer ' . $this->accessToken());

        $response = $this->app->handle($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['file' => ['required']], $this->json($response)['error']['fields'] ?? null);
    }

    public function testACategoryHoldsTwentyMediaAtMost(): void
    {
        $coffee = $this->categoryId('coffee');
        for ($i = 1; $i <= 20; ++$i) {
            $this->data($this->upload('prop-a', $coffee, 'IMG-' . $i), 201);
        }

        $response = $this->upload('prop-a', $coffee, 'IMG-21');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['file' => ['too_many_media']], $this->json($response)['error']['fields'] ?? null);
        self::assertCount(20, $this->mediaStorage->files);
    }

    public function testLabelsOrderAndRemovalKeepPositionsContiguous(): void
    {
        $coffee = $this->categoryId('coffee');
        $ids = [];
        foreach (['IMG-a', 'IMG-b', 'IMG-c'] as $content) {
            $ids[] = (string) $this->data($this->upload('prop-a', $coffee, $content), 201)['id'];
        }

        $labelled = $this->data($this->call('PATCH', "/v1/properties/prop-a/knowledge/media/{$ids[0]}", ['label' => 'Machine ouverte']));
        self::assertSame('Machine ouverte', $labelled['label']);
        self::assertNull($this->data($this->call('PATCH', "/v1/properties/prop-a/knowledge/media/{$ids[0]}", ['label' => '']))['label']);

        $reversed = [$ids[2], $ids[1], $ids[0]];
        self::assertSame(204, $this->call('PUT', "/v1/properties/prop-a/knowledge/{$coffee}/media-order", ['ids' => $reversed])->getStatusCode());
        self::assertSame($reversed, $this->mediaIds('prop-a', 'coffee'));

        $partial = $this->call('PUT', "/v1/properties/prop-a/knowledge/{$coffee}/media-order", ['ids' => [$ids[0]]]);
        self::assertSame(422, $partial->getStatusCode());
        self::assertSame(['ids' => ['invalid_value']], $this->json($partial)['error']['fields'] ?? null);

        self::assertSame(204, $this->call('DELETE', "/v1/properties/prop-a/knowledge/media/{$ids[1]}")->getStatusCode());
        $remaining = $this->entry('prop-a', 'coffee')['media'];
        self::assertIsArray($remaining);
        self::assertSame([[$ids[2], 1], [$ids[0], 2]], array_map(static fn(array $m): array => [$m['id'], $m['position']], $remaining));
        self::assertCount(2, $this->mediaStorage->files, 'le fichier supprimé ne reste pas sur le disque');
    }

    public function testRemovingAVideoAlsoRemovesItsPoster(): void
    {
        $tv = $this->customCategory();
        $video = $this->data($this->upload('prop-a', $tv, 'VID-x'), 201);
        self::assertCount(2, $this->mediaStorage->files);

        $this->call('DELETE', '/v1/properties/prop-a/knowledge/media/' . $video['id']);

        self::assertSame([], $this->mediaStorage->files);
    }

    public function testTheKnowledgeBaseOfAnotherTenantIsOutOfReach(): void
    {
        $coffeeA = $this->categoryId('coffee');
        $media = (string) $this->data($this->upload('prop-a', $coffeeA, 'IMG-a'), 201)['id'];
        $coffeeB = $this->categoryId('coffee', 'bob@b.test');

        // Un logement d'un autre tenant : introuvable.
        $property = $this->call('GET', '/v1/properties/prop-b/knowledge');
        self::assertSame(404, $property->getStatusCode());
        self::assertSame('property_not_found', $this->errorCode($property));
        self::assertSame(404, $this->call('PUT', '/v1/properties/prop-b/knowledge/' . $coffeeA . '/text', ['text' => ['fr' => 'x']])->getStatusCode());

        // Une catégorie d'un autre tenant : introuvable aussi.
        $category = $this->call('PUT', "/v1/properties/prop-a/knowledge/{$coffeeB}/text", ['text' => ['fr' => 'x']]);
        self::assertSame(404, $category->getStatusCode());
        self::assertSame('category_not_found', $this->errorCode($category));
        self::assertSame(404, $this->call('PATCH', "/v1/knowledge/categories/{$coffeeA}", ['position' => 3], 'bob@b.test')->getStatusCode());

        // Un média d'un autre tenant : introuvable, qu'on le lise ou le supprime.
        self::assertSame(404, $this->call('GET', "/v1/properties/prop-b/knowledge/media/{$media}/file", null, 'bob@b.test')->getStatusCode());
        self::assertSame(404, $this->call('DELETE', "/v1/properties/prop-b/knowledge/media/{$media}", null, 'bob@b.test')->getStatusCode());
        self::assertSame([$media], $this->mediaIds('prop-a', 'coffee'));

        // Les catégories personnalisées ne se mélangent pas non plus.
        $this->customCategory('Télévision');
        self::assertNotContains('Télévision', array_map(static fn(array $c): string => (string) ((array) $c['name'])['fr'], array_filter($this->list($this->call('GET', '/v1/knowledge/categories', null, 'bob@b.test')), static fn(array $c): bool => !$c['isPredefined'])));
    }

    public function testEverythingNeedsAToken(): void
    {
        foreach ([['GET', '/v1/knowledge/categories'], ['POST', '/v1/knowledge/categories'], ['GET', '/v1/properties/prop-a/knowledge']] as [$method, $uri]) {
            self::assertSame(401, $this->request($this->app, $method, $uri, $this->browser())->getStatusCode(), $method . ' ' . $uri);
        }
    }
}

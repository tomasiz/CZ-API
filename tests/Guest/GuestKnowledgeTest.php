<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Knowledge\KnowledgeCategory;
use Casamiza\Domain\Knowledge\KnowledgeCategoryService;
use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Infrastructure\Security\JwtService;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Casamiza\Tests\Support\Webp;
use Psr\Http\Message\ResponseInterface;

/**
 * Base de connaissance côté voyageur : `GET /guest/knowledge`, les médias et le lien de lecture d'une vidéo. Les catégories
 * vides ou inactives ne sortent pas, le Wi-Fi suit la fenêtre d'accès (rien de secret avant l'ouverture, dans le texte
 * interne et les médias non plus), et un média n'est servi que pour le logement du séjour.
 */
final class GuestKnowledgeTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const ORIGIN_A = 'http://alpha.localhost:5174';
    private const ORIGIN_B = 'http://beta.localhost:5174';
    private const VIDEO = 'VIDEO-BYTES-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $guide = new PropertyGuide(
            checkInTime: '16:00',
            checkOutTime: '10:00',
            parkingInstructions: 'Places gratuites dans la rue',
            wifiName: 'Studio Glycines',
            coffeeMachine: 'Nespresso',
        );
        $this->context->set('tenant-a');
        $this->properties->add((new Property('prop-a', 'L-a', null, 'Glycines', '27 rue', 0.0, 0.0, null))->withGuide($guide, new PropertyAccess('wifi-secret', '2405', null)));
        $this->properties->add((new Property('prop-a2', 'L-a2', null, 'Autre', '2 rue', 0.0, 0.0, null))->withGuide(new PropertyGuide(), new PropertyAccess()));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add((new Property('prop-b', 'L-b', null, 'Chalet', '1 chemin', 0.0, 0.0, null))->withGuide(new PropertyGuide(parkingInstructions: 'Cour'), new PropertyAccess()));
        $this->context->reset();

        $this->addStay('tenant-a', 'res-far', 'prop-a', '+10 days', '+13 days');
        $this->addStay('tenant-a', 'res-now', 'prop-a', '-1 day', '+2 days');
        $this->addStay('tenant-a', 'res-over', 'prop-a', '-4 days', '-1 hour');
        $this->addStay('tenant-a', 'res-a2', 'prop-a2', '-1 day', '+2 days');
        $this->addStay('tenant-b', 'res-b', 'prop-b', '-1 day', '+2 days');
    }

    /** @param non-empty-string $reservation */
    private function addStay(string $tenant, string $reservation, string $propertyId, string $checkIn, string $checkOut): void
    {
        $now = $this->clock->now();
        $this->context->set($tenant);
        $this->reservations->add(Reservation::fromGuesty($reservation, new GuestyReservation(
            'G-' . $reservation,
            'L-' . substr($propertyId, 5),
            'airbnb2',
            [],
            '',
            'Jean Dupont',
            $now->modify($checkIn),
            $now->modify($checkOut),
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
        ), null, $propertyId));
        $this->context->reset();
    }

    /** @return array<string, KnowledgeCategory> catégories du tenant A par code (ou par nom français pour une personnalisée) */
    private function categories(string $tenant = 'tenant-a'): array
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $this->context->set($tenant);
        $result = [];
        foreach ($container->get(KnowledgeCategoryService::class)->all() as $category) {
            $result[$category->predefined->value ?? $category->name->in('fr')] = $category;
        }
        $this->context->reset();

        return $result;
    }

    private function addCustom(string $name, int $position, bool $active = true): KnowledgeCategory
    {
        $category = new KnowledgeCategory('cat-' . $name, null, new LocalizedText(['fr' => $name]), 'tv', $position, $active);
        $this->context->set('tenant-a');
        $this->knowledgeCategories->add($category);
        $this->context->reset();

        return $category;
    }

    private function internalText(string $propertyId, KnowledgeCategory $category, LocalizedText $text): void
    {
        $this->context->set('tenant-a');
        $this->propertyKnowledge->set($propertyId, $category->id, $text);
        $this->context->reset();
    }

    private function addMedia(string $id, string $propertyId, KnowledgeCategory $category, MediaKind $kind, int $position = 1, string $tenant = 'tenant-a'): PropertyMedia
    {
        $this->context->set($tenant);
        $content = $kind === MediaKind::Video ? self::VIDEO : Webp::bytes($position * 40);
        $path = $this->mediaStorage->put($tenant, $content, $kind === MediaKind::Video ? 'mp4' : 'webp');
        $poster = $kind === MediaKind::Video ? $this->mediaStorage->put($tenant, Webp::bytes(10), 'webp') : null;
        $media = new PropertyMedia($id, $propertyId, MediaCollection::Knowledge, $kind, $position, 'Légende ' . $id, $path, $kind === MediaKind::Video ? 'video/mp4' : 'image/webp', strlen($content), hash('sha256', $content), $category->id, $kind === MediaKind::Video ? 83 : null, $poster);
        $this->propertyMedia->add($media);
        $this->context->reset();

        return $media;
    }

    private function guestToken(string $tenant, string $reservation, string $origin = self::ORIGIN_A): string
    {
        $this->context->set($tenant);
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $url = $container->get(GuestAccessService::class)->linkFor($reservation)->url;
        $this->context->reset();
        $response = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => $origin], ['token' => substr($url, -43)]);
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return (string) $data['accessToken'];
    }

    /** @param array<string, string> $headers */
    private function get(string $path, string $token, string $origin = self::ORIGIN_A, array $headers = []): ResponseInterface
    {
        return $this->request($this->app, 'GET', $path, ['Origin' => $origin] + $headers + $this->bearer($token));
    }

    /** @return list<array<string, mixed>> */
    private function knowledge(string $reservation, string $tenant = 'tenant-a', string $origin = self::ORIGIN_A, string $language = 'fr'): array
    {
        $response = $this->get('/v1/guest/knowledge', $this->guestToken($tenant, $reservation, $origin), $origin, ['Accept-Language' => $language]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    /**
     * @param list<array<string, mixed>> $list
     * @return array<string, mixed>
     */
    private function byCode(array $list, string $code): array
    {
        foreach ($list as $item) {
            if (($item['code'] ?? $item['name']) === $code) {
                return $item;
            }
        }

        self::fail('catégorie absente : ' . $code);
    }

    /**
     * @param list<array<string, mixed>> $list
     * @return list<string>
     */
    private function keys(array $list): array
    {
        return array_map(static fn(array $c): string => (string) ($c['code'] ?? $c['name']), $list);
    }

    public function testOnlyCategoriesWithSomethingToShowAreListedInTheOrderOfTheAdministration(): void
    {
        $cats = $this->categories();
        // Guesty renseigne Wi-Fi, café et parking ; pas de poubelles ni de bagages
        $tv = $this->addCustom('Télévision', 6);
        $this->addMedia('m-tv', 'prop-a', $tv, MediaKind::Image);
        $this->addCustom('Climatisation', 7); // vide : absente
        $this->internalText('prop-a', $cats['luggage'], new LocalizedText(['fr' => 'Consigne à la réception']));

        $list = $this->knowledge('res-now');

        self::assertSame(['wifi', 'coffee', 'parking', 'luggage', 'Télévision'], $this->keys($list));

        // Remonter la télévision en tête : l'ordre des réglages est celui du voyageur
        $this->context->set('tenant-a');
        $this->knowledgeCategories->update(new KnowledgeCategory($tv->id, null, $tv->name, 'tv', 0));
        $this->context->reset();
        self::assertSame(['Télévision', 'wifi', 'coffee', 'parking', 'luggage'], $this->keys($this->knowledge('res-now')));
    }

    public function testAnInactiveCategoryIsNeverShown(): void
    {
        $tv = $this->addCustom('Télévision', 6, false);
        $this->addMedia('m-tv', 'prop-a', $tv, MediaKind::Image);
        $cats = $this->categories();
        $this->context->set('tenant-a');
        $parking = $cats['parking'];
        $this->knowledgeCategories->update(new KnowledgeCategory($parking->id, $parking->predefined, $parking->name, $parking->icon, $parking->position, false));
        $this->context->reset();

        $keys = $this->keys($this->knowledge('res-now'));

        self::assertNotContains('Télévision', $keys);
        self::assertNotContains('parking', $keys);
        // et son média n'est pas servi non plus
        self::assertSame(404, $this->get('/v1/guest/knowledge/media/m-tv/file', $this->guestToken('tenant-a', 'res-now'))->getStatusCode());
    }

    public function testTheGuestyTextAndTheInternalTextAreBothGivenInTheRequestedLanguage(): void
    {
        $cats = $this->categories();
        $this->internalText('prop-a', $cats['parking'], new LocalizedText(['fr' => 'Garage derrière', 'en' => 'Garage behind']));
        $tv = $this->addCustom('Télévision', 6);
        $tv = new KnowledgeCategory($tv->id, null, new LocalizedText(['fr' => 'Télévision', 'en' => 'Television']), 'tv', 6);
        $this->context->set('tenant-a');
        $this->knowledgeCategories->update($tv);
        $this->context->reset();
        $this->internalText('prop-a', $tv, new LocalizedText(['fr' => 'Mode TV']));

        $fr = $this->knowledge('res-now');
        $en = $this->knowledge('res-now', language: 'en-GB,en;q=0.9');
        $de = $this->knowledge('res-now', language: 'de');

        self::assertSame('Places gratuites dans la rue', $this->byCode($fr, 'parking')['text']);
        self::assertSame('Garage derrière', $this->byCode($fr, 'parking')['internal']);
        self::assertSame('Garage behind', $this->byCode($en, 'parking')['internal']);
        // Une langue sans traduction retombe sur le français
        self::assertSame('Mode TV', $this->byCode($de, 'Télévision')['internal']);
        self::assertSame('Television', $this->byCode($en, 'Television')['name']);
        // Une prédéfinie n'a pas de nom : l'application la traduit d'après son code
        self::assertNull($this->byCode($fr, 'parking')['name']);
    }

    public function testTheWifiIsOnlyAnnouncedBeforeTheWindowOpens(): void
    {
        $cats = $this->categories();
        $this->internalText('prop-a', $cats['wifi'], new LocalizedText(['fr' => 'Mot de passe de secours : tortue42']));
        $this->addMedia('m-box', 'prop-a', $cats['wifi'], MediaKind::Image);

        $response = $this->get('/v1/guest/knowledge', $this->guestToken('tenant-a', 'res-far'));
        $wifi = $this->byCode($this->knowledge('res-far'), 'wifi');

        self::assertTrue($wifi['locked']);
        self::assertArrayHasKey('availableFrom', $wifi);
        foreach (['text', 'wifiName', 'wifiPassword', 'internal', 'media'] as $key) {
            self::assertArrayNotHasKey($key, $wifi);
        }
        foreach (['wifi-secret', 'tortue42', 'Studio Glycines', 'm-box'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $response->getBody());
        }
        // Les autres catégories restent visibles
        self::assertContains('parking', $this->keys($this->knowledge('res-far')));
        // Et le média du Wi-Fi n'est pas servi
        self::assertSame(404, $this->get('/v1/guest/knowledge/media/m-box/file', $this->guestToken('tenant-a', 'res-far'))->getStatusCode());
    }

    public function testTheWifiIsGivenInFullWhileTheWindowIsOpenAndGoneAfterTheDeparture(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-box', 'prop-a', $cats['wifi'], MediaKind::Image);

        $wifi = $this->byCode($this->knowledge('res-now'), 'wifi');
        self::assertFalse($wifi['locked']);
        self::assertSame('wifi-secret', $wifi['wifiPassword']);
        self::assertSame('Studio Glycines', $wifi['wifiName']);
        self::assertIsArray($wifi['media']);
        self::assertCount(1, $wifi['media']);
        self::assertSame(200, $this->get('/v1/guest/knowledge/media/m-box/file', $this->guestToken('tenant-a', 'res-now'))->getStatusCode());

        $over = $this->knowledge('res-over');
        self::assertNotContains('wifi', $this->keys($over));
        self::assertSame(404, $this->get('/v1/guest/knowledge/media/m-box/file', $this->guestToken('tenant-a', 'res-over'))->getStatusCode());
    }

    public function testAMediaListsOnlyWhatTheTravellerNeeds(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-1', 'prop-a', $cats['parking'], MediaKind::Image, 1);
        $this->addMedia('m-2', 'prop-a', $cats['parking'], MediaKind::Video, 2);

        $media = $this->byCode($this->knowledge('res-now'), 'parking')['media'];

        self::assertIsArray($media);
        self::assertSame(['id', 'kind', 'label', 'durationSeconds', 'hasPoster'], array_keys($media[0]));
        self::assertSame('video', $media[1]['kind']);
        self::assertSame(83, $media[1]['durationSeconds']);
        self::assertTrue($media[1]['hasPoster']);
    }

    public function testAnImageIsServedAndAVideoPosterToo(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-1', 'prop-a', $cats['parking'], MediaKind::Image, 1);
        $this->addMedia('m-2', 'prop-a', $cats['parking'], MediaKind::Video, 2);
        $token = $this->guestToken('tenant-a', 'res-now');

        $image = $this->get('/v1/guest/knowledge/media/m-1/file', $token);
        $poster = $this->get('/v1/guest/knowledge/media/m-2/file?poster=1', $token);

        self::assertSame(200, $image->getStatusCode());
        self::assertSame('image/webp', $image->getHeaderLine('Content-Type'));
        self::assertSame(Webp::bytes(40), (string) $image->getBody());
        self::assertStringContainsString('Authorization', $image->getHeaderLine('Vary'));
        self::assertSame(200, $poster->getStatusCode());
        self::assertSame(Webp::bytes(10), (string) $poster->getBody());
    }

    public function testAMediaOfAnotherPropertyOrTenantIsNotFound(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-a', 'prop-a', $cats['parking'], MediaKind::Image);
        $catsB = $this->categories('tenant-b');
        $this->addMedia('m-b', 'prop-b', $catsB['parking'], MediaKind::Image, 1, 'tenant-b');

        // Même tenant, autre logement
        $other = $this->get('/v1/guest/knowledge/media/m-a/file', $this->guestToken('tenant-a', 'res-a2'));
        // Autre tenant : ni le média A pour B, ni l'inverse
        $b = $this->get('/v1/guest/knowledge/media/m-a/file', $this->guestToken('tenant-b', 'res-b', self::ORIGIN_B), self::ORIGIN_B);
        $a = $this->get('/v1/guest/knowledge/media/m-b/file', $this->guestToken('tenant-a', 'res-now'));

        foreach ([$other, $b, $a] as $response) {
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('media_not_found', $this->errorCode($response));
        }
        // Le logement sans contenu n'a aucune catégorie
        self::assertSame([], $this->knowledge('res-a2'));
        self::assertSame(['parking'], $this->keys($this->knowledge('res-b', 'tenant-b', self::ORIGIN_B)));
    }

    public function testAVideoIsPlayedThroughASignedLinkWithoutAnAuthorizationHeader(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-img', 'prop-a', $cats['parking'], MediaKind::Image, 1);
        $this->addMedia('m-vid', 'prop-a', $cats['parking'], MediaKind::Video, 2);
        $token = $this->guestToken('tenant-a', 'res-now');

        $link = $this->request($this->app, 'POST', '/v1/guest/knowledge/media/m-vid/link', ['Origin' => self::ORIGIN_A] + $this->bearer($token));
        self::assertSame(200, $link->getStatusCode(), (string) $link->getBody());
        self::assertSame('no-store', $link->getHeaderLine('Cache-Control'));
        $data = $this->json($link)['data'];
        self::assertIsArray($data);
        self::assertSame(15 * 60, $data['expiresIn']);
        $path = '/v1' . $data['path'];

        // Sans en-tête Authorization, avec une plage (comme un lecteur vidéo)
        $partial = $this->request($this->app, 'GET', $path, ['Range' => 'bytes=0-4']);
        self::assertSame(206, $partial->getStatusCode());
        self::assertSame('video/mp4', $partial->getHeaderLine('Content-Type'));
        self::assertSame('bytes 0-4/' . strlen(self::VIDEO), $partial->getHeaderLine('Content-Range'));
        self::assertSame('VIDEO', (string) $partial->getBody());
        self::assertSame(200, $this->request($this->app, 'GET', $path)->getStatusCode());

        // Une photo n'a pas de lien de lecture
        $image = $this->request($this->app, 'POST', '/v1/guest/knowledge/media/m-img/link', ['Origin' => self::ORIGIN_A] + $this->bearer($token));
        self::assertSame(404, $image->getStatusCode());
    }

    public function testASignedLinkIsRefusedWhenTamperedExpiredOrOfAnotherAudience(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-vid', 'prop-a', $cats['parking'], MediaKind::Video);
        $token = $this->guestToken('tenant-a', 'res-now');
        $link = $this->request($this->app, 'POST', '/v1/guest/knowledge/media/m-vid/link', ['Origin' => self::ORIGIN_A] + $this->bearer($token));
        $data = $this->json($link)['data'];
        self::assertIsArray($data);
        $path = '/v1' . $data['path'];

        // Falsifié
        self::assertSame(401, $this->request($this->app, 'GET', substr($path, 0, -3) . 'AAA')->getStatusCode());
        // Un jeton de session voyageur n'ouvre pas la lecture, ni l'inverse
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/media/' . $token)->getStatusCode());
        $linkToken = substr($path, strlen('/v1/guest/media/'));
        self::assertSame(401, $this->get('/v1/guest/me', $linkToken)->getStatusCode());
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/media/n-importe-quoi')->getStatusCode());

        // Expiré
        $this->clock->advance('+16 minutes');
        $expired = $this->request($this->app, 'GET', $path);
        self::assertSame(401, $expired->getStatusCode());
        self::assertSame('token_expired', $this->errorCode($expired));
    }

    public function testASignedLinkLosesItsValueWhenTheStayEnds(): void
    {
        $cats = $this->categories();
        $this->addMedia('m-vid', 'prop-a', $cats['wifi'], MediaKind::Video);
        $this->context->set('tenant-a');
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        // Lien émis pendant le séjour, relu après le départ : le service refait ses contrôles
        $issued = $container->get(JwtService::class)->issueGuestMedia('tenant-a', 'res-over', 'm-vid');
        $this->context->reset();

        $response = $this->request($this->app, 'GET', '/v1/guest/media/' . $issued->token);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('media_not_found', $this->errorCode($response));
    }

    public function testTheRoutesNeedAGuestToken(): void
    {
        $login = $this->json($this->login())['data'];
        self::assertIsArray($login);
        $admin = (string) $login['accessToken'];

        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/knowledge', ['Origin' => self::ORIGIN_A])->getStatusCode());
        self::assertSame(401, $this->get('/v1/guest/knowledge', $admin)->getStatusCode());
        self::assertSame(401, $this->get('/v1/guest/knowledge/media/x/file', $admin)->getStatusCode());
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/media/' . $admin)->getStatusCode());
    }

    public function testTheKnowledgeIsNeverCached(): void
    {
        $response = $this->get('/v1/guest/knowledge', $this->guestToken('tenant-a', 'res-now'));

        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Accept-Language', $response->getHeaderLine('Vary'));
    }
}

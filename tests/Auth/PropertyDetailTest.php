<?php

declare(strict_types=1);

namespace Casamiza\Tests\Auth;

use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Psr\Http\Message\ResponseInterface;

/** `GET /properties/{id}` et `/cover` : la fiche d'un logement dans l'administration. */
final class PropertyDetailTest extends AuthTestCase
{
    private const COVER = 'https://assets.guesty.com/a/original.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->coverFetcher->images[self::COVER] = 'WEBP';
        $this->context->set('tenant-a');
        $this->properties->add((new Property('prop-a', 'L-a', null, 'Glycines', '27 rue', 48.0, 17.0, null, false, 'Casamea | Studio', null, self::COVER))
            ->withGuide(new PropertyGuide(bedrooms: 1, checkInTime: '16:00', amenities: ['Wifi']), new PropertyAccess('wifi-secret', '2405', '2710')));
        $this->properties->add(new Property('prop-bare', 'L-bare', null, 'Sans photo', '', 0.0, 0.0, null));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add((new Property('prop-b', 'L-b', null, 'Chalet', '', 0.0, 0.0, null, false, null, null, self::COVER))->withGuide(new PropertyGuide(), new PropertyAccess(null, '9999', null)));
        $this->context->reset();
    }

    private function get(string $path, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, 'GET', $path, $this->bearer($this->accessToken($email)));
    }

    /** @return array<string, mixed> */
    private function data(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    public function testAnAdministratorSeesTheGuideAndTheAccessCodes(): void
    {
        $response = $this->get('/v1/properties/prop-a');
        $data = $this->data($response);

        self::assertSame('Glycines', $data['name']);
        self::assertSame('Casamea | Studio', $data['guestName']);
        self::assertTrue($data['hasCover']);
        self::assertIsArray($data['guide']);
        self::assertSame('16:00', $data['guide']['checkInTime']);
        self::assertSame(['Wifi'], $data['guide']['amenities']);
        self::assertSame(['wifiPassword' => 'wifi-secret', 'doorCode' => '2405', 'lockCode' => '2710'], $data['access']);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), 'Les codes ne sont jamais mis en cache.');
    }

    public function testAManagerSeesTheGuideButNeverTheCodes(): void
    {
        $response = $this->get('/v1/properties/prop-a', 'marc@a.test');
        $data = $this->data($response);

        self::assertIsArray($data['guide']);
        self::assertNull($data['access']);
        foreach (['wifi-secret', '2405', '2710'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $response->getBody());
        }
    }

    public function testTheListNeverCarriesTheCodes(): void
    {
        $response = $this->get('/v1/properties');
        self::assertSame(200, $response->getStatusCode());
        foreach (['wifi-secret', '2405', '2710', 'doorCode'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $response->getBody());
        }
    }

    public function testAnUnknownOrForeignPropertyIsNotFound(): void
    {
        $missing = $this->get('/v1/properties/nope');
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('property_not_found', $this->errorCode($missing));

        $foreign = $this->get('/v1/properties/prop-b');
        self::assertSame(404, $foreign->getStatusCode());
        self::assertStringNotContainsString('9999', (string) $foreign->getBody());
        self::assertSame(404, $this->get('/v1/properties/prop-b/cover')->getStatusCode());
    }

    public function testTheCoverIsServedToEveryRole(): void
    {
        foreach (['alice@a.test', 'marc@a.test'] as $email) {
            $response = $this->get('/v1/properties/prop-a/cover', $email);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('image/webp', $response->getHeaderLine('Content-Type'));
            self::assertSame('WEBP', (string) $response->getBody());
        }
        self::assertSame([self::COVER], $this->coverFetcher->fetched, 'Copiée une seule fois, puis servie depuis nos serveurs.');
    }

    public function testAPropertyWithoutPhotoAnswersNotFound(): void
    {
        $response = $this->get('/v1/properties/prop-bare/cover');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($response));
    }

    public function testItNeedsAnAccessToken(): void
    {
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/properties/prop-a')->getStatusCode());
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/properties/prop-a/cover')->getStatusCode());
    }
}

<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyListing;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;

/**
 * Ce que le voyageur voit de son logement : le **nom d'affichage** (saisi par un administrateur, jamais écrasé par la synchro,
 * à défaut le titre de l'annonce Guesty, à défaut le nom interne) et la **photo de couverture** (copiée à la première demande,
 * servie depuis nos serveurs, réservée au logement de la réservation du jeton).
 */
final class GuestPropertyDisplayTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const ORIGIN_A = 'http://alpha.localhost:5174';
    private const COVER_A = 'https://assets.guesty.com/a/original.jpg';
    private const COVER_B = 'https://assets.guesty.com/b/original.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->coverFetcher->images[self::COVER_A] = 'WEBP-A';
        $this->coverFetcher->images[self::COVER_B] = 'WEBP-B';
        $this->addStay('tenant-a', 'res-a', new Property('prop-a', 'L-a', null, 'Glycines', '1 rue Secrète', 0.0, 0.0, null, false, 'Casamea | Studio • Jardin', null, self::COVER_A));
        $this->addStay('tenant-b', 'res-b', new Property('prop-b', 'L-b', null, 'Chalet', '', 0.0, 0.0, null, false, null, null, self::COVER_B));
        $this->addStay('tenant-a', 'res-bare', new Property('prop-bare', 'L-bare', null, 'Sans photo', '', 0.0, 0.0, null));
    }

    /** @param non-empty-string $reservation */
    private function addStay(string $tenant, string $reservation, Property $property): void
    {
        $now = $this->clock->now();
        $this->context->set($tenant);
        $this->properties->add($property);
        $this->reservations->add(Reservation::fromGuesty($reservation, new GuestyReservation(
            'G-' . $reservation,
            $property->guestyId,
            'airbnb2',
            [],
            '',
            'Jean Dupont',
            $now->modify('+3 days'),
            $now->modify('+6 days'),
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
        ), null, $property->id));
        $this->context->reset();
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

    private function photo(string $token): ResponseInterface
    {
        return $this->request($this->app, 'GET', '/v1/guest/property-photo', ['Origin' => self::ORIGIN_A] + $this->bearer($token));
    }

    /** @return array<string, mixed> */
    private function stayOf(string $token): array
    {
        $response = $this->request($this->app, 'GET', '/v1/guest/me', ['Origin' => self::ORIGIN_A] + $this->bearer($token));
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertIsArray($data['property']);

        /** @var array<string, mixed> $property */
        $property = $data['property'];

        return $property;
    }

    /** @param array<string, mixed> $json */
    private function patch(string $propertyId, array $json, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, 'PATCH', '/v1/properties/' . $propertyId, $this->bearer($this->accessToken($email)), $json);
    }

    // ---- Nom d'affichage -----------------------------------------------------------------------------------------

    public function testTheVoyageurSeesTheGuestyTitleThenTheDisplayNameOfTheAdministrator(): void
    {
        $token = $this->guestToken('tenant-a', 'res-a');
        self::assertSame('Studio • Jardin', $this->stayOf($token)['name'], 'À défaut de nom saisi : le titre de l’annonce, sans le préfixe « Casamea | ».');

        $response = $this->patch('prop-a', ['displayName' => '  Studio Les Glycines  ']);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertSame('Studio Les Glycines', $data['displayName']);
        self::assertSame('Studio Les Glycines', $data['guestName']);
        self::assertSame('Glycines', $data['name'], 'Le nom interne ne change pas.');
        self::assertSame('Studio Les Glycines', $this->stayOf($token)['name']);

        // Vider le champ revient au titre de l'annonce.
        $cleared = $this->json($this->patch('prop-a', ['displayName' => '']))['data'];
        self::assertIsArray($cleared);
        self::assertNull($cleared['displayName']);
        self::assertSame('Studio • Jardin', $cleared['guestName']);
    }

    public function testWithoutAnyTitleTheInternalNameIsUsed(): void
    {
        $token = $this->guestToken('tenant-a', 'res-bare');
        self::assertSame('Sans photo', $this->stayOf($token)['name']);
    }

    public function testTheSynchronisationNeverOverwritesTheDisplayName(): void
    {
        $this->patch('prop-a', ['displayName' => 'Studio Les Glycines']);
        $property = $this->properties->rows['tenant-a|prop-a'];

        $merged = $property->mergedWith(new GuestyListing('L-a', 'Glycines', '', true, null, 0.0, 0.0, 'Nouveau titre', self::COVER_A), null, new DateTimeImmutable('2026-01-01 UTC'));

        self::assertSame('Studio Les Glycines', $merged->displayName);
        self::assertSame('Nouveau titre', $merged->guestyTitle, 'Le titre Guesty, lui, suit la synchro.');
    }

    public function testChangingTheDisplayNameIsAuditedOnlyWhenItChanges(): void
    {
        $this->patch('prop-a', ['displayName' => 'Studio Les Glycines']);
        $this->patch('prop-a', ['displayName' => 'Studio Les Glycines']);

        $entries = $this->audit->of(AuditAction::PropertyDisplayNameChanged);
        self::assertCount(1, $entries);
        self::assertSame('Glycines', $entries[0]->targetLabel);
        self::assertSame(['from' => null, 'to' => 'Studio Les Glycines'], $entries[0]->context);
    }

    public function testOnlyAnAdministratorCanSetItAndTheValueIsValidated(): void
    {
        self::assertSame(403, $this->patch('prop-a', ['displayName' => 'X'], 'marc@a.test')->getStatusCode());
        self::assertSame(422, $this->patch('prop-a', ['displayName' => str_repeat('a', 121)])->getStatusCode());
        self::assertSame(422, $this->patch('prop-a', ['displayName' => 'X', 'name' => 'Pirate'])->getStatusCode());
        self::assertNull($this->properties->rows['tenant-a|prop-a']->displayName);
    }

    public function testADisplayNameCannotBeSetOnAnotherTenantsProperty(): void
    {
        $response = $this->patch('prop-b', ['displayName' => 'Pirate']);

        self::assertSame(404, $response->getStatusCode());
        self::assertNull($this->properties->rows['tenant-b|prop-b']->displayName);
    }

    // ---- Photo de couverture -------------------------------------------------------------------------------------

    public function testTheStayAnnouncesAPhotoOnlyWhenThePropertyHasOne(): void
    {
        self::assertTrue($this->stayOf($this->guestToken('tenant-a', 'res-a'))['hasCover']);
        self::assertFalse($this->stayOf($this->guestToken('tenant-a', 'res-bare'))['hasCover']);
    }

    public function testThePhotoIsCopiedOnFirstRequestThenServedFromOurStorage(): void
    {
        $token = $this->guestToken('tenant-a', 'res-a');

        $first = $this->photo($token);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('image/webp', $first->getHeaderLine('Content-Type'));
        self::assertSame('private, max-age=86400', $first->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Authorization', $first->getHeaderLine('Vary'), 'Même adresse pour toutes les réservations : le cache doit varier selon le jeton.');
        self::assertSame('WEBP-A', (string) $first->getBody());

        $second = $this->photo($token);
        self::assertSame('WEBP-A', (string) $second->getBody());
        self::assertSame([self::COVER_A], $this->coverFetcher->fetched, 'Guesty n’est contacté qu’une fois.');
        self::assertCount(1, $this->covers->files);
        self::assertNotNull($this->properties->rows['tenant-a|prop-a']->coverPath);
    }

    public function testAChangedPhotoAddressIsFetchedAgain(): void
    {
        $token = $this->guestToken('tenant-a', 'res-a');
        $this->photo($token);
        $property = $this->properties->rows['tenant-a|prop-a'];

        $this->coverFetcher->images['https://assets.guesty.com/a/new.jpg'] = 'WEBP-NEW';
        $merged = $property->mergedWith(new GuestyListing('L-a', 'Glycines', '', true, null, 0.0, 0.0, null, 'https://assets.guesty.com/a/new.jpg'), null, new DateTimeImmutable('2026-01-01 UTC'));
        self::assertFalse($merged->hasFreshCover(), 'Une nouvelle adresse périme la copie.');
        $this->context->set('tenant-a');
        $this->properties->update($merged);
        $this->context->reset();

        self::assertSame('WEBP-NEW', (string) $this->photo($token)->getBody());
        self::assertCount(1, $this->covers->files, 'L’ancienne copie est supprimée.');
    }

    public function testAnUnchangedAddressKeepsTheCopy(): void
    {
        $this->photo($this->guestToken('tenant-a', 'res-a'));
        $property = $this->properties->rows['tenant-a|prop-a'];

        $merged = $property->mergedWith(new GuestyListing('L-a', 'Glycines', '', true, null, 0.0, 0.0, null, self::COVER_A), null, new DateTimeImmutable('2026-01-01 UTC'));

        self::assertTrue($merged->hasFreshCover());
        self::assertSame($property->coverPath, $merged->coverPath);
    }

    public function testNoPhotoOrAnUnreadableOneIsAnErrorTheAppHides(): void
    {
        $bare = $this->photo($this->guestToken('tenant-a', 'res-bare'));
        self::assertSame(404, $bare->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($bare));

        unset($this->coverFetcher->images[self::COVER_A]);
        $broken = $this->photo($this->guestToken('tenant-a', 'res-a'));
        self::assertSame(404, $broken->getStatusCode());
        self::assertSame('photo_not_found', $this->errorCode($broken));
        self::assertSame([], $this->covers->files);
    }

    public function testAVoyageurNeverGetsAnotherTenantsPhoto(): void
    {
        $token = $this->guestToken('tenant-b', 'res-b', 'http://beta.localhost:5174');

        $response = $this->request($this->app, 'GET', '/v1/guest/property-photo', ['Origin' => 'http://beta.localhost:5174'] + $this->bearer($token));

        self::assertSame('WEBP-B', (string) $response->getBody());
        self::assertSame([self::COVER_B], $this->coverFetcher->fetched, 'Seule la photo du logement du jeton est lue.');
    }

    public function testThePhotoNeedsAGuestToken(): void
    {
        $anonymous = $this->request($this->app, 'GET', '/v1/guest/property-photo', ['Origin' => self::ORIGIN_A]);
        self::assertSame(401, $anonymous->getStatusCode());

        // Un jeton d'administration n'ouvre pas la route (audiences distinctes).
        $admin = $this->request($this->app, 'GET', '/v1/guest/property-photo', ['Origin' => self::ORIGIN_A] + $this->bearer($this->accessToken('alice@a.test')));
        self::assertSame(401, $admin->getStatusCode());
    }
}

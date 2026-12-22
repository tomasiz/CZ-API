<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Guesty\GuestyAccountInterface;
use Casamiza\Domain\Guesty\GuestyCustomField;
use Casamiza\Domain\Guesty\GuestyDirectoryInterface;
use Casamiza\Domain\Guesty\GuestyLinkPublisherInterface;
use Casamiza\Domain\Guesty\GuestyListing;
use Casamiza\Domain\Guesty\GuestyOwner;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Guesty\GuestyReservationsInterface;
use Casamiza\Domain\Guesty\GuestyWebhook;
use Casamiza\Domain\Guesty\LinkPublication;
use Casamiza\Domain\Integration\CheckFailure;
use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Integration\Provider;
use Casamiza\Domain\Owner\OwnerType;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Pause;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Lecture des propriétaires et des logements de Guesty (Open API). Le jeton vient d'IntegrationService (cache chiffré,
 * 5 jetons par jour seulement) ; sur un 401 il est renouvelé une fois, pas davantage.
 *
 * Pagination : `/v1/listings` répond `{results, count, limit, skip}` ; `/v1/owners` ne la renvoie que si
 * `pagination=true` (sinon un tableau brut de tous les propriétaires, sans tenir compte de `limit`/`skip`).
 * Un tableau brut est donc traité comme une liste complète.
 *
 * @see https://open-api-docs.guesty.com/reference/ownersopenapicontroller_getall
 */
final readonly class GuestyClient implements GuestyDirectoryInterface, GuestyReservationsInterface, GuestyAccountInterface, GuestyLinkPublisherInterface
{
    private const PAGE_SIZE = 100;

    /** Pause entre deux pages d'une même ressource (bien en deçà des 15 requêtes par seconde de Guesty). */
    private const PAGE_PAUSE_MICROSECONDS = 100_000;

    /** Garde-fou contre une pagination qui ne se termine jamais (20 000 éléments). */
    private const MAX_PAGES = 200;

    /** Identifiants de réservation par requête (ils sont dans l'URL). */
    private const IDS_PER_REQUEST = 50;

    /** Sous-champs de `money` listés un à un : demander `money` en entier renvoie des centaines de lignes de détail. */
    private const RESERVATION_FIELDS = '_id listingId source status checkIn checkOut guest.fullName guest.email integration nightsCount guestsCount'
        . ' money.hostPayout money.hostServiceFee money.totalPaymentFees money.totalTaxes money.fareCleaning money.totalFees'
        . ' money.transientOccupancyTax money.fareAccommodationAdjusted money.payments atTimeOfConfirmation.taxes';

    /** Champs d'un logement lus pour le livret d'accueil (couchages, horaires, instructions, contact, Wi-Fi, codes, équipements). */
    private const GUIDE_FIELDS = 'propertyType bedrooms bathrooms beds accommodates areaSquareFeet timezone defaultCheckInTime'
        . ' defaultCheckOutTime checkInInstructions checkOutInstructions parkingInstructions trashCollectedOn luggageStorage'
        . ' hostName contactPhone wifiName wifiPassword doorCode lockCode amenities tags propertyLicenseNumber';

    /** Pauses (secondes) entre les relectures du secret d'un abonnement tout juste créé : 7 tentatives, 20 s au plus (prêt en ≈ 2 s). */
    private const SECRET_RETRY_SECONDS = [1.0, 1.0, 2.0, 3.0, 5.0, 8.0];

    /** Logements interrogés au plus pour retrouver les identifiants des champs de coûts. */
    private const FEE_LOOKUPS = 3;

    public function __construct(
        private ClientInterface $http,
        private IntegrationService $integrations,
        private LoggerInterface $logger,
        private Pause $pause,
    ) {}

    public function owners(): array
    {
        $rows = $this->fetchAll($this->session(), '/v1/owners', [
            'pagination' => 'true',
            'fields' => '_id fullName firstName lastName email phone address personalAddress active businessInformation listings',
        ]);

        $owners = [];
        foreach ($rows as $row) {
            $id = self::string($row['_id'] ?? null);
            if ($id === '') {
                continue;
            }
            $email = self::string($row['email'] ?? null);
            $firstName = self::withoutOwnerPrefix(self::string($row['firstName'] ?? null));
            $lastName = self::withoutOwnerPrefix(self::string($row['lastName'] ?? null), false);
            $name = self::withoutOwnerPrefix(self::string($row['fullName'] ?? null));
            if ($name === '') {
                $name = self::withoutOwnerPrefix($firstName . ' ' . $lastName, false);
            }
            if ($firstName === '' && $lastName === '' && $name !== '') {
                // Guesty ne sépare pas le nom : le dernier mot est le nom de famille.
                $cut = mb_strrpos($name, ' ');
                $firstName = $cut === false ? '' : trim(mb_substr($name, 0, $cut));
                $lastName = $cut === false ? $name : trim(mb_substr($name, $cut + 1));
            }
            $business = self::map($row['businessInformation'] ?? null);
            $commission = $business['ownerCommission'] ?? null;
            $businessType = self::string(self::map($business['businessType'] ?? null)['type'] ?? null);

            $owners[] = new GuestyOwner(
                guestyId: $id,
                name: $name !== '' ? $name : $email,
                firstName: $firstName,
                lastName: $lastName,
                email: $email,
                phone: self::string($row['phone'] ?? null),
                address: self::firstNonEmpty(
                    self::string($row['address'] ?? null),
                    self::string(self::map($row['personalAddress'] ?? null)['full'] ?? null),
                    self::string(self::map($business['address'] ?? null)['full'] ?? null),
                ),
                // INDIVIDUAL, ou rien de renseigné : particulier ; CORPORATION, OTHER (SAS…) : entreprise.
                type: $businessType === '' || $businessType === 'INDIVIDUAL' ? OwnerType::Individual : OwnerType::Company,
                commission: is_int($commission) || is_float($commission) ? (float) $commission : null,
                active: ($row['active'] ?? true) !== false,
                hasActiveListing: self::hasActiveListing($row['listings'] ?? null),
            );
        }

        return $owners;
    }

    public function listings(): array
    {
        $session = $this->session();
        $rows = $this->fetchAll($session, '/v1/listings', ['fields' => '_id title nickname address active owners customFields pictures ' . self::GUIDE_FIELDS]);
        $fieldIds = $this->feeFieldIds($session, $rows);

        $listings = [];
        foreach ($rows as $row) {
            $id = self::string($row['_id'] ?? null);
            if ($id === '') {
                continue;
            }
            $owners = $row['owners'] ?? null;
            $ownerId = null;
            foreach (is_array($owners) ? $owners : [] as $candidate) {
                if (is_string($candidate) && $candidate !== '') {
                    $ownerId = $candidate;
                    break;
                }
            }
            $name = self::firstNonEmpty(self::string($row['nickname'] ?? null), self::string($row['title'] ?? null));

            $listings[] = new GuestyListing(
                guestyId: $id,
                name: $name !== '' ? $name : $id,
                address: self::string(self::map($row['address'] ?? null)['full'] ?? null),
                active: ($row['active'] ?? true) !== false,
                ownerGuestyId: $ownerId,
                cleaningFee: self::customFieldAmount($row['customFields'] ?? null, $fieldIds['cleaning']),
                linenFee: self::customFieldAmount($row['customFields'] ?? null, $fieldIds['linen']),
                title: self::firstNonEmpty(self::string($row['title'] ?? null)) ?: null,
                coverUrl: self::coverUrl($row['pictures'] ?? null),
                guide: self::guide($row, self::customFieldText($row['customFields'] ?? null, $fieldIds['coffee'])),
                access: new PropertyAccess(
                    self::string($row['wifiPassword'] ?? null) ?: null,
                    self::string($row['doorCode'] ?? null) ?: null,
                    self::string($row['lockCode'] ?? null) ?: null,
                ),
            );
        }

        return $listings;
    }

    /**
     * Informations pratiques d'un logement (livret d'accueil) ; les secrets sont lus à part ({@see PropertyAccess}).
     *
     * @param array<array-key, mixed> $row
     */
    private static function guide(array $row, ?string $coffeeMachine): PropertyGuide
    {
        $address = self::map($row['address'] ?? null);
        $instructions = self::map($row['checkInInstructions'] ?? null);
        $area = $row['areaSquareFeet'] ?? null;
        $license = self::string($row['propertyLicenseNumber'] ?? null);

        return PropertyGuide::fromArray([
            'propertyType' => $row['propertyType'] ?? null,
            'bedrooms' => $row['bedrooms'] ?? null,
            'bathrooms' => $row['bathrooms'] ?? null,
            'beds' => $row['beds'] ?? null,
            'accommodates' => $row['accommodates'] ?? null,
            // Guesty stocke la surface en pieds carrés.
            'areaSquareMeters' => (is_int($area) || is_float($area)) && $area > 0 ? round($area * 0.09290304, 1) : null,
            'timezone' => $row['timezone'] ?? null,
            'latitude' => $address['lat'] ?? null,
            'longitude' => $address['lng'] ?? null,
            'checkInTime' => $row['defaultCheckInTime'] ?? null,
            'checkOutTime' => $row['defaultCheckOutTime'] ?? null,
            'checkInMethod' => $instructions['primaryCheckIn'] ?? null,
            'checkInNotes' => $instructions['notes'] ?? null,
            'checkOutInstructions' => $row['checkOutInstructions'] ?? null,
            'parkingInstructions' => $row['parkingInstructions'] ?? null,
            'trashInstructions' => $row['trashCollectedOn'] ?? null,
            'luggageStorage' => $row['luggageStorage'] ?? null,
            'hostName' => $row['hostName'] ?? null,
            'contactPhone' => $row['contactPhone'] ?? null,
            'wifiName' => $row['wifiName'] ?? null,
            'licenseNumber' => $license !== '' ? $license : null,
            'amenities' => $row['amenities'] ?? null,
            'tags' => $row['tags'] ?? null,
            'coffeeMachine' => $coffeeMachine,
        ]);
    }

    /**
     * Première photo de l'annonce (l'ordre de `pictures` est celui de Guesty : la première est la photo principale),
     * en pleine résolution (`original`), à défaut sa miniature. Seule une adresse https est retenue.
     */
    private static function coverUrl(mixed $pictures): ?string
    {
        $first = is_array($pictures) ? ($pictures[0] ?? null) : null;
        if (!is_array($first)) {
            return null;
        }
        foreach (['original', 'thumbnail'] as $key) {
            $url = self::string($first[$key] ?? null);
            if ($url !== '' && strlen($url) <= 1000 && str_starts_with($url, 'https://')) {
                return $url;
            }
        }

        return null;
    }

    public function reservations(\DateTimeImmutable $from, ?\DateTimeImmutable $before = null): array
    {
        // Le filtre de Guesty est au jour près (UTC) : on l'élargit au jour entier, l'appelant écarte l'excédent (minuit à Paris ≠ minuit UTC).
        $conditions = [
            ['field' => 'status', 'operator' => '$eq', 'value' => 'confirmed'],
            ['field' => 'checkOut', 'operator' => '$gte', 'value' => $from->format('Y-m-d')],
        ];
        if ($before !== null) {
            $day = $before->setTime(0, 0);
            $conditions[] = ['field' => 'checkOut', 'operator' => '$lt', 'value' => ($day < $before ? $day->modify('+1 day') : $day)->format('Y-m-d')];
        }
        $rows = $this->fetchAll($this->session(), '/v1/reservations', [
            'filters' => json_encode($conditions, JSON_THROW_ON_ERROR),
            'sort' => 'checkOut',
            'fields' => self::RESERVATION_FIELDS,
        ]);

        return $this->mapReservations($rows);
    }

    public function reservationsByIds(array $guestyIds): array
    {
        $session = $this->session();
        $reservations = [];
        // Les identifiants voyagent dans l'URL : par lots, quel que soit le statut (une annulation reste lisible).
        foreach (array_chunk(array_values(array_unique($guestyIds)), self::IDS_PER_REQUEST) as $chunk) {
            $rows = $this->fetchAll($session, '/v1/reservations', [
                'filters' => json_encode([['field' => '_id', 'operator' => '$in', 'value' => $chunk]], JSON_THROW_ON_ERROR),
                'fields' => self::RESERVATION_FIELDS,
            ]);
            array_push($reservations, ...$this->mapReservations($rows));
        }

        return $reservations;
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     * @return list<GuestyReservation>
     */
    private function mapReservations(array $rows): array
    {
        $reservations = [];
        foreach ($rows as $row) {
            $id = self::string($row['_id'] ?? null);
            $checkIn = self::date($row['checkIn'] ?? null);
            $checkOut = self::date($row['checkOut'] ?? null);
            if ($id === '' || $checkIn === null || $checkOut === null) {
                continue;
            }
            $listing = self::string($row['listingId'] ?? null);
            $integration = self::map($row['integration'] ?? null);
            $money = self::map($row['money'] ?? null);

            $reservations[] = new GuestyReservation(
                guestyId: $id,
                listingGuestyId: $listing !== '' ? $listing : self::string(self::map($row['listing'] ?? null)['_id'] ?? null),
                source: self::string($row['source'] ?? null),
                integrationKeys: array_map(strval(...), array_keys($integration)),
                platformRef: self::platformRef($integration),
                guest: self::string(self::map($row['guest'] ?? null)['fullName'] ?? null),
                checkIn: $checkIn,
                checkOut: $checkOut,
                nights: self::int($row['nightsCount'] ?? null),
                guests: self::int($row['guestsCount'] ?? null),
                hostPayout: self::amount($money['hostPayout'] ?? null),
                hostServiceFee: self::amount($money['hostServiceFee'] ?? null),
                totalPaymentFees: self::amount($money['totalPaymentFees'] ?? null),
                totalTaxes: self::amount($money['totalTaxes'] ?? null),
                fareCleaning: self::amount($money['fareCleaning'] ?? null),
                totalFees: self::amount($money['totalFees'] ?? null),
                transientOccupancyTax: self::amount($money['transientOccupancyTax'] ?? null),
                fareAccommodationAdjusted: self::amount($money['fareAccommodationAdjusted'] ?? null),
                payments: self::map($money['payments'] ?? null),
                confirmationTaxes: self::map(self::map($row['atTimeOfConfirmation'] ?? null)['taxes'] ?? null),
                // Une réponse sans statut n'est pas une annulation : on ne l'archive pas à tort.
                confirmed: !isset($row['status']) || $row['status'] === 'confirmed',
                guestEmail: self::email(self::map($row['guest'] ?? null)['email'] ?? null),
            );
        }

        return $reservations;
    }

    private static function email(mixed $value): string
    {
        $email = self::string($value);

        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
    }

    /**
     * Référence de la réservation côté plateforme : `integration.<platform>.reservationId` (Booking.com) ou `.id` (Airbnb).
     * La clé est `integration.platform` (`bookingCom`, `airbnb2`), pas `source` (« Booking.com »). Vide pour Abritel et les
     * réservations manuelles.
     *
     * @param array<array-key, mixed> $integration
     */
    private static function platformRef(array $integration): string
    {
        $details = self::map($integration[self::string($integration['platform'] ?? null)] ?? null);
        $ref = $details['reservationId'] ?? $details['id'] ?? null;

        return is_string($ref) || is_int($ref) ? trim((string) $ref) : '';
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function amount(mixed $value): float
    {
        return is_numeric($value) ? round((float) $value, 2) : 0.0;
    }

    /** @see https://open-api-docs.guesty.com/reference/accountswebhooklist */
    public function webhooks(): array
    {
        $body = $this->getJson($this->session(), '/v1/webhooks');
        // Un tableau d'abonnements ; par prudence, on accepte aussi une enveloppe `{results: […]}`.
        $rows = array_is_list($body) ? $body : self::map($body['results'] ?? null);

        $webhooks = [];
        foreach (self::rows($rows) as $row) {
            $webhooks[] = new GuestyWebhook(
                self::string($row['_id'] ?? null),
                self::string($row['url'] ?? null),
                array_values(array_filter(self::map($row['events'] ?? null), is_string(...))),
            );
        }

        return $webhooks;
    }

    /** @see https://open-api-docs.guesty.com/reference/accountswebhookcreate */
    public function createWebhook(string $url, array $events): GuestyWebhook
    {
        $body = $this->sendJson('POST', '/v1/webhooks', ['url' => $url, 'events' => $events]);
        $id = self::string($body['_id'] ?? null);
        if ($id === '') {
            $this->logger->warning('guesty_webhook_create_unrecognized', ['fields' => array_keys($body)]);

            throw CheckFailure::Unreachable->toException();
        }

        return new GuestyWebhook($id, self::string($body['url'] ?? $url), array_values(array_filter(self::map($body['events'] ?? $events), is_string(...))));
    }

    /** @see https://open-api-docs.guesty.com/reference/accountswebhookdelete */
    public function deleteWebhook(string $id): void
    {
        $this->sendJson('DELETE', '/v1/webhooks/' . rawurlencode($id));
    }

    /** @see https://open-api-docs.guesty.com/reference/svixsecretapicontroller_getsecret */
    public function webhookSecret(string $url): ?string
    {
        $body = $this->secretBody($url);
        if ($body === null) {
            return null;
        }

        // Constaté le 14/12/2026 : le secret est dans le champ `key` (`whsec_` + 32 caractères). Par prudence, on accepte aussi
        // d'autres noms probables, puis toute valeur qui ressemble à un secret Svix.
        $candidates = [$body['secret'] ?? null, $body['signingSecret'] ?? null, $body['signing_secret'] ?? null, $body['key'] ?? null];
        $data = $body['data'] ?? null;
        if (is_array($data)) {
            array_push($candidates, $data['secret'] ?? null, $data['key'] ?? null);
        }
        array_push($candidates, ...array_values($body));
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && str_starts_with($candidate, 'whsec_') && strlen($candidate) > 12) {
                return $candidate;
            }
        }
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                // Sans préfixe `whsec_` : on le garde tel quel, c'est probablement la partie base64 du secret.
                $this->logger->warning('guesty_webhook_secret_without_prefix', ['fields' => array_keys($body)]);

                return $candidate;
            }
        }
        // Seulement les NOMS des champs : jamais de valeur dans les journaux.
        $this->logger->warning('guesty_webhook_secret_unrecognized', ['fields' => array_keys($body)]);

        return null;
    }

    /**
     * Lit le secret en attendant que Guesty le publie : juste après la création d'un abonnement il répond 404 (constaté le
     * 14/12/2026 : 404 à t = 0, 200 dès t = 2 s, puis stable). Les autres statuts échouent tout de suite. Nul si le secret n'est
     * toujours pas là après la dernière tentative.
     *
     * @return array<array-key, mixed>|null
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    private function secretBody(string $url): ?array
    {
        $session = $this->session();
        $path = '/v1/webhooks-v2/secret';
        $delays = self::SECRET_RETRY_SECONDS;

        for ($attempt = 1; ; $attempt++) {
            $response = $this->sendOnce('GET', $path, null, ['url' => $url], $session->token);
            if ($response->getStatusCode() === 401 && !$session->renewed) {
                $session->token = $this->integrations->accessToken(Provider::Guesty->value, renew: true);
                $session->renewed = true;
                $response = $this->sendOnce('GET', $path, null, ['url' => $url], $session->token);
            }

            $status = $response->getStatusCode();
            if ($status === 200) {
                $decoded = json_decode((string) $response->getBody(), true);

                return is_array($decoded) ? $decoded : [];
            }
            if ($status !== 404) {
                throw $this->failure($status, 'GET', $path);
            }
            if ($delays === []) {
                $this->logger->warning('guesty_webhook_secret_not_ready', ['attempts' => $attempt]);

                return null;
            }
            $delay = (float) array_shift($delays);
            $this->logger->info('guesty_webhook_secret_pending', ['attempt' => $attempt, 'retry_in_seconds' => $delay]);
            $this->pause->seconds($delay);
        }
    }

    /**
     * @see https://open-api-docs.guesty.com/reference/reservationsopenapicontroller_updatereservationcustomfields
     */
    public function publishGuestAppUrl(string $guestyReservationId, string $url): LinkPublication
    {
        $session = $this->session();

        // Le champ se retrouve par son nom (l'identifiant est propre au compte), sur l'objet « reservation » seulement.
        $fieldId = null;
        foreach (self::rows($this->sendJson('GET', '/v1/accounts/me/custom-fields', session: $session)) as $field) {
            $names = [self::string($field['key'] ?? null), self::string($field['displayName'] ?? null)];
            if (($field['object'] ?? null) === 'reservation' && in_array('casamiza_app_url', array_map('strtolower', $names), true)) {
                $fieldId = self::string($field['fieldId'] ?? null);
                break;
            }
        }
        if ($fieldId === null || $fieldId === '') {
            return LinkPublication::FieldMissing;
        }

        $path = '/v1/reservations-v3/' . rawurlencode($guestyReservationId) . '/custom-fields';
        $current = $this->sendJson('GET', $path, session: $session);
        foreach (self::rows(self::map($current['customFields'] ?? null)) as $value) {
            if (($value['fieldId'] ?? null) === $fieldId && ($value['value'] ?? null) === $url) {
                return LinkPublication::Unchanged;
            }
        }

        $this->sendJson('PUT', $path, ['customFields' => [['fieldId' => $fieldId, 'value' => $url]]], session: $session);

        return LinkPublication::Written;
    }

    /**
     * Appel authentifié avec corps JSON facultatif ; un 401 renouvelle le jeton une fois. Un corps de réponse vide (204) donne `[]`.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     * @return array<array-key, mixed>
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    private function sendJson(string $method, string $path, ?array $json = null, array $query = [], ?GuestySession $session = null): array
    {
        $session ??= $this->session();
        $response = $this->sendOnce($method, $path, $json, $query, $session->token);
        if ($response->getStatusCode() === 401 && !$session->renewed) {
            $session->token = $this->integrations->accessToken(Provider::Guesty->value, renew: true);
            $session->renewed = true;
            $response = $this->sendOnce($method, $path, $json, $query, $session->token);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw $this->failure($status, $method, $path);
        }
        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Journalise (méthode, chemin, statut : jamais de corps) et traduit un statut d'échec en erreur de l'API. */
    private function failure(int $status, string $method, string $path): \Casamiza\Shared\Exception\ApiException
    {
        $this->logger->warning('guesty_request_failed', ['method' => $method, 'path' => preg_replace('#/[0-9a-f]{24}$#', '/{id}', $path), 'status' => $status]);

        return match ($status) {
            401 => CheckFailure::InvalidCredentials->toException(),
            403 => CheckFailure::Forbidden->toException(),
            429 => CheckFailure::RateLimited->toException(),
            400, 422 => new UnprocessableException('webhook_rejected'),
            default => CheckFailure::Unreachable->toException(),
        };
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     */
    private function sendOnce(string $method, string $path, ?array $json, array $query, string $token): ResponseInterface
    {
        $options = [
            'query' => $query,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
            'http_errors' => false,
            'timeout' => 30,
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            return $this->http->request($method, GuestyProvider::BASE_URI . $path, $options);
        } catch (GuzzleException) {
            throw CheckFailure::Unreachable->toException();
        }
    }

    /** @see https://open-api-docs.guesty.com/reference/accountscustomfieldlist */
    public function customFields(): array
    {
        $body = $this->getJson($this->session(), '/v1/accounts/me/custom-fields');

        $fields = [];
        foreach (self::rows($body) as $row) {
            $fieldId = self::string($row['fieldId'] ?? null);
            if ($fieldId === '') {
                continue;
            }
            $fields[] = new GuestyCustomField(
                $fieldId,
                self::string($row['key'] ?? null),
                self::string($row['displayName'] ?? null),
                self::string($row['object'] ?? null),
                self::string($row['type'] ?? null),
            );
        }

        return $fields;
    }

    /**
     * Identifiants des champs personnalisés `cout_ménage`, `cout_linge` et `machine_cafe` (modèle de capsules). Guesty ne
     * donne les noms des champs que logement par logement : on interroge celui qui en renseigne le plus (il les porte
     * presque sûrement tous), et on en essaie quelques autres si l'un manque. Les identifiants sont ceux du compte,
     * identiques pour tous les logements.
     *
     * @param list<array<array-key, mixed>> $rows
     * @return array{cleaning: string|null, linen: string|null, coffee: string|null}
     */
    private function feeFieldIds(GuestySession $session, array $rows): array
    {
        $candidates = array_filter($rows, static fn(array $row): bool => is_array($row['customFields'] ?? null) && $row['customFields'] !== []);
        usort($candidates, static fn(array $a, array $b): int => count(self::map($b['customFields'])) <=> count(self::map($a['customFields'])));

        $ids = ['cleaning' => null, 'linen' => null, 'coffee' => null];
        foreach (array_slice($candidates, 0, self::FEE_LOOKUPS) as $row) {
            $body = $this->getJson($session, '/v1/properties-api/custom-fields/' . rawurlencode(self::string($row['_id'] ?? null)));
            foreach (self::rows(self::map($body['customFields'] ?? null)) as $field) {
                $fieldId = self::string($field['fieldId'] ?? null);
                // « cout_ménage » : Guesty en garde parfois la version sans accent dans `displayName`.
                $names = array_map(
                    static fn(mixed $name): string => (string) preg_replace('/[^a-z_]/', '', strtolower(self::string($name))),
                    [$field['key'] ?? null, $field['displayName'] ?? null],
                );
                if ($fieldId === '') {
                    continue;
                }
                if (array_intersect($names, ['cout_mnage', 'cout_menage']) !== []) {
                    $ids['cleaning'] = $fieldId;
                } elseif (in_array('cout_linge', $names, true)) {
                    $ids['linen'] = $fieldId;
                } elseif (array_intersect($names, ['machine_cafe', 'machinecafe']) !== []) {
                    // `displayName` « machine_cafe », `key` « Machine Cafe ».
                    $ids['coffee'] = $fieldId;
                }
            }
            // Le modèle de capsules est facultatif : il se lit dans la même réponse, sans appel de plus pour le chercher.
            if ($ids['cleaning'] !== null && $ids['linen'] !== null) {
                break;
            }
        }

        return $ids;
    }

    /** Texte d'un champ personnalisé d'un logement ; nul s'il n'est pas renseigné (le nettoyage est fait par {@see PropertyGuide}). */
    private static function customFieldText(mixed $customFields, ?string $fieldId): ?string
    {
        if ($fieldId === null) {
            return null;
        }
        foreach (self::rows(self::map($customFields)) as $field) {
            if (($field['fieldId'] ?? null) === $fieldId) {
                $value = $field['value'] ?? null;

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }

    /** Montant d'un champ personnalisé numérique d'un logement ; 0 s'il n'est pas renseigné ou pas numérique. */
    private static function customFieldAmount(mixed $customFields, ?string $fieldId): float
    {
        if ($fieldId === null) {
            return 0.0;
        }
        foreach (self::rows(self::map($customFields)) as $field) {
            if (($field['fieldId'] ?? null) === $fieldId) {
                $value = $field['value'] ?? null;

                return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
            }
        }

        return 0.0;
    }

    /**
     * Parcourt toutes les pages d'une ressource.
     *
     * @param array<string, string> $query
     * @return list<array<array-key, mixed>>
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    private function fetchAll(GuestySession $session, string $path, array $query): array
    {
        $items = [];
        $skip = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            if ($page > 0) {
                // Open API : 15 requêtes par seconde, 120 par minute, 5 000 par heure.
                usleep(self::PAGE_PAUSE_MICROSECONDS);
            }
            $body = $this->getJson($session, $path, $query + ['limit' => (string) self::PAGE_SIZE, 'skip' => (string) $skip]);

            if (array_is_list($body)) {
                // Tableau brut : Guesty n'a pas paginé, c'est la liste complète.
                return array_merge($items, self::rows($body));
            }
            $results = $body['results'] ?? null;
            if (!is_array($results)) {
                throw CheckFailure::Unreachable->toException();
            }
            $rows = self::rows($results);
            $items = array_merge($items, $rows);
            $skip += count($results);

            $total = $body['count'] ?? null;
            if ($results === [] || (is_int($total) && $skip >= $total)) {
                return $items;
            }
        }

        throw CheckFailure::Unreachable->toException();
    }

    /**
     * GET authentifié ; sur un 401 le jeton est renouvelé une seule fois pour toute la session, puis l'appel rejoué.
     *
     * @param array<string, string> $params
     * @return array<array-key, mixed>
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    private function getJson(GuestySession $session, string $path, array $params = []): array
    {
        $response = $this->get($path, $params, $session->token);
        if ($response->getStatusCode() === 401 && !$session->renewed) {
            $session->token = $this->integrations->accessToken(Provider::Guesty->value, renew: true);
            $session->renewed = true;
            $response = $this->get($path, $params, $session->token);
        }

        return $this->decode($response);
    }

    private function session(): GuestySession
    {
        return new GuestySession($this->integrations->accessToken(Provider::Guesty->value));
    }

    /** @param array<string, string> $params */
    private function get(string $path, array $params, string $token): ResponseInterface
    {
        try {
            return $this->http->request('GET', GuestyProvider::BASE_URI . $path, [
                'query' => $params,
                'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
                'http_errors' => false,
                'timeout' => 30,
            ]);
        } catch (GuzzleException) {
            throw CheckFailure::Unreachable->toException();
        }
    }

    /** @return array<array-key, mixed> */
    private function decode(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status !== 200) {
            $failure = match ($status) {
                401 => CheckFailure::InvalidCredentials,
                403 => CheckFailure::Forbidden,
                429 => CheckFailure::RateLimited,
                default => CheckFailure::Unreachable,
            };

            throw $failure->toException();
        }
        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            throw CheckFailure::Unreachable->toException();
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $items
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $items): array
    {
        return array_values(array_filter($items, is_array(...)));
    }

    /** Vrai si un des logements embarqués dans le propriétaire est actif (un `active` absent compte comme actif). */
    private static function hasActiveListing(mixed $listings): bool
    {
        foreach (self::rows(self::map($listings)) as $listing) {
            if (($listing['active'] ?? true) !== false) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Nettoie un nom Guesty : espaces superflus retirés (Guesty en laisse en fin de prénom) et, pour un prénom ou un nom
     * complet, préfixe « P - » (convention du compte : « P - Prénom Nom ») qui n'a sa place ni en base ni sur les PDF.
     */
    private static function withoutOwnerPrefix(string $name, bool $prefix = true): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return $prefix ? trim((string) preg_replace('/^P\s*-\s*/u', '', $name)) : $name;
    }

    private static function firstNonEmpty(string ...$values): string
    {
        foreach ($values as $value) {
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}

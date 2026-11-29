<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Guest\GuestKnowledgeService;
use Casamiza\Domain\Service\Locales;
use Casamiza\Http\Resource\GuestKnowledgeResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Http\Response\MediaResponder;
use Casamiza\Infrastructure\Security\JwtService;
use Casamiza\Shared\Exception\UnauthorizedException;
use Casamiza\Shared\TenantContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Base de connaissance du logement du voyageur. La réservation vient du jeton, jamais d'un paramètre ; seul l'identifiant du
 * média est dans l'adresse (et le service vérifie qu'il appartient au logement du séjour).
 */
final readonly class GuestKnowledgeController
{
    public function __construct(
        private GuestKnowledgeService $knowledge,
        private JsonResponder $json,
        private JwtService $jwt,
        private TenantContext $tenant,
    ) {}

    /** Catégories visibles, dans l'ordre de la conciergerie, textes dans la langue de `Accept-Language`. */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $locale = Locales::negotiate($request->getHeaderLine('Accept-Language'));
        $categories = $this->knowledge->forReservation($this->claims($request)->reservationId, $locale);

        // Contient le mot de passe du Wi-Fi une fois l'accès ouvert : jamais en cache.
        return $this->json->data($response, array_map(GuestKnowledgeResource::toArray(...), $categories))
            ->withHeader('Cache-Control', 'no-store')
            ->withAddedHeader('Vary', 'Accept-Language');
    }

    /**
     * Octets d'une photo ou de l'aperçu d'une vidéo (`?poster=1`). Authentifiée : la guest-app la lit en `fetch`.
     *
     * @param array<string, string> $args
     */
    public function file(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $poster = ($request->getQueryParams()['poster'] ?? null) === '1';
        $file = $this->knowledge->file($this->claims($request)->reservationId, $args['mediaId'], $poster);

        // Revalidée : un média remplacé ou retiré ne doit pas rester dans le cache ; même adresse pour tous (le jeton désigne le logement).
        return MediaResponder::respond($request, $response, $file, $this->knowledge->open($file), 'private, no-cache')
            ->withAddedHeader('Vary', 'Authorization');
    }

    /**
     * Lien de lecture d'une vidéo : adresse signée valable quelques minutes, lisible par un `<video>`.
     *
     * @param array<string, string> $args
     */
    public function link(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $link = $this->knowledge->videoLink($this->claims($request)->reservationId, $args['mediaId']);

        return $this->json->data($response, ['path' => '/guest/media/' . $link['token'], 'expiresIn' => $link['expiresIn']])
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Lecture d'une vidéo par son lien signé (sans en-tête `Authorization`). Le jeton désigne le tenant, la réservation et le
     * média ; le service refait **tous** les contrôles (séjour, catégorie visible, fenêtre du Wi-Fi) à chaque requête.
     *
     * @param array<string, string> $args
     */
    public function stream(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $claims = $this->jwt->parseGuestMedia($args['token'] ?? '');
        $this->tenant->set($claims->tenantId);
        $file = $this->knowledge->file($claims->reservationId, $claims->mediaId, false);

        return MediaResponder::respond($request, $response, $file, $this->knowledge->open($file), 'private, max-age=600');
    }

    private function claims(ServerRequestInterface $request): GuestClaims
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }

        return $claims;
    }
}

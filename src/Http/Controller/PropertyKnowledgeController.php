<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Knowledge\MediaLimits;
use Casamiza\Domain\Knowledge\PropertyKnowledgeService;
use Casamiza\Domain\Knowledge\StoredMedia;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\KnowledgeResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Stream;

/** Base de connaissance d'un logement : administrateurs et gestionnaires. */
final readonly class PropertyKnowledgeController
{
    /** Taille d'un morceau de vidéo servi pour une requête `Range` sans borne de fin. */
    private const RANGE_CHUNK = 8 * 1024 * 1024;

    public function __construct(private PropertyKnowledgeService $knowledge, private JsonResponder $json) {}

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->json->data($response, array_map(KnowledgeResource::entry(...), $this->knowledge->forProperty($args['id'])));
    }

    /** @param array<string, string> $args */
    public function setText(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('text');
        $text = $input->localizedTexts('text', MediaLimits::MAX_TEXT, Locales::SUPPORTED);
        if ($text === null && !$input->hasError('text')) {
            $input->fail('text', 'required');
        }
        $input->assertValid();

        $entry = $this->knowledge->setText($args['id'], $args['categoryId'], new LocalizedText($text ?? []));

        return $this->json->data($response, KnowledgeResource::entry($entry));
    }

    /** @param array<string, string> $args */
    public function addMedia(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface) {
            throw new ValidationException(['file' => ['required']]);
        }
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException(['file' => ['too_large']]);
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException(['file' => ['invalid_file']]);
        }
        $body = $request->getParsedBody();
        $input = Input::fromBody(is_array($body) ? array_intersect_key($body, ['label' => true]) : []);
        $label = $input->optionalString('label', MediaLimits::MAX_LABEL);
        $input->assertValid();

        // La conversion d'une vidéo peut prendre du temps (sa durée plafonne à 3 minutes).
        @set_time_limit(900);
        $temporary = tempnam(sys_get_temp_dir(), 'upload-');
        if ($temporary === false) {
            throw new ValidationException(['file' => ['invalid_file']]);
        }
        try {
            $this->copy($file, $temporary);
            $media = $this->knowledge->addMedia($args['id'], $args['categoryId'], $temporary, (int) $file->getSize(), $label);
        } finally {
            @unlink($temporary);
        }

        return $this->json->data($response, KnowledgeResource::media($media), 201);
    }

    /** @param array<string, string> $args */
    public function setLabel(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('label');
        if (!$input->has('label')) {
            $input->fail('label', 'required');
        }
        $label = $input->optionalString('label', MediaLimits::MAX_LABEL);
        $input->assertValid();

        return $this->json->data($response, KnowledgeResource::media($this->knowledge->setLabel($args['id'], $args['mediaId'], $label)));
    }

    /** @param array<string, string> $args */
    public function reorder(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('ids');
        $ids = $input->nullableStringList('ids', MediaLimits::MAX_PER_CATEGORY, 36);
        if ($ids === null && !$input->hasError('ids')) {
            $input->fail('ids', 'required');
        }
        $input->assertValid();

        $this->knowledge->reorder($args['id'], $args['categoryId'], $ids ?? []);

        return $this->json->noContent($response);
    }

    /** @param array<string, string> $args */
    public function removeMedia(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->knowledge->removeMedia($args['id'], $args['mediaId']);

        return $this->json->noContent($response);
    }

    /**
     * Octets d'un média (ou de l'aperçu d'une vidéo avec `?poster=1`). Authentifiée : jamais d'adresse publique. Les vidéos se
     * lisent par morceaux (`Range`) pour ne pas être téléchargées en entier.
     *
     * @param array<string, string> $args
     */
    public function file(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $poster = ($request->getQueryParams()['poster'] ?? null) === '1';
        $file = $this->knowledge->file($args['id'], $args['mediaId'], $poster);
        $stream = $this->knowledge->open($file);

        $response = $response
            ->withHeader('Content-Type', $file->mime)
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('Cache-Control', 'private, max-age=300')
            // Même adresse pour tous : le jeton désigne le tenant, le cache du navigateur ne doit pas les mélanger.
            ->withHeader('Vary', 'Authorization');

        $range = $this->range($request->getHeaderLine('Range'), $file);
        if ($range === false) {
            fclose($stream);

            return $response->withStatus(416)->withHeader('Content-Range', 'bytes */' . $file->size);
        }
        if ($range === null) {
            return $response->withStatus(200)->withHeader('Content-Length', (string) $file->size)->withBody(new Stream($stream));
        }

        [$start, $end] = $range;
        $length = $end - $start + 1;
        $slice = fopen('php://temp', 'r+b');
        if ($slice === false) {
            fclose($stream);

            return $response->withStatus(416);
        }
        stream_copy_to_stream($stream, $slice, $length, $start);
        fclose($stream);
        rewind($slice);

        return $response
            ->withStatus(206)
            ->withHeader('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $file->size))
            ->withHeader('Content-Length', (string) $length)
            ->withBody(new Stream($slice));
    }

    /** Copie le fichier envoyé par morceaux (une vidéo peut peser 200 Mo : jamais en mémoire d'un bloc). */
    private function copy(UploadedFileInterface $file, string $destination): void
    {
        $source = $file->getStream();
        $target = fopen($destination, 'wb');
        if ($target === false) {
            throw new ValidationException(['file' => ['invalid_file']]);
        }
        try {
            while (!$source->eof()) {
                if (fwrite($target, $source->read(1024 * 1024)) === false) {
                    throw new ValidationException(['file' => ['invalid_file']]);
                }
            }
        } finally {
            fclose($target);
        }
    }

    /**
     * @return array{int, int}|false|null `null` sans en-tête `Range`, `false` si la plage est hors du fichier, sinon (début, fin)
     */
    private function range(string $header, StoredMedia $file): array|false|null
    {
        if ($header === '') {
            return null;
        }
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return false;
        }
        if ($m[1] === '') {
            // « les N derniers octets »
            $start = max(0, $file->size - (int) $m[2]);
            $end = $file->size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? min($file->size - 1, $start + self::RANGE_CHUNK - 1) : min((int) $m[2], $file->size - 1);
        }

        return $start > $end || $start >= $file->size ? false : [$start, $end];
    }
}

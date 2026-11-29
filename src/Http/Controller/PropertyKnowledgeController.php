<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Knowledge\MediaLimits;
use Casamiza\Domain\Knowledge\PropertyKnowledgeService;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\KnowledgeResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Http\Response\MediaResponder;
use Casamiza\Shared\Exception\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/** Base de connaissance d'un logement : administrateurs et gestionnaires. */
final readonly class PropertyKnowledgeController
{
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

        // Même adresse pour tous : le jeton désigne le tenant, le cache du navigateur ne doit pas les mélanger.
        return MediaResponder::respond($request, $response, $file, $stream, 'private, max-age=300')
            ->withHeader('Vary', 'Authorization');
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
}

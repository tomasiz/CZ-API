<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Property\ArrivalStepsImportService;
use Casamiza\Domain\Property\PropertyArrivalStepService;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/** Photos du chemin d'arrivée d'un logement : lecture et modification par les administrateurs et les gestionnaires. */
final readonly class PropertyArrivalStepController
{
    public function __construct(private PropertyArrivalStepService $steps, private JsonResponder $json) {}

    /** @param array<string, string> $args */
    public function index(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->json->data($response, array_map(self::resource(...), $this->steps->steps($args['id'])))
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Ajoute une photo (multipart : `file`, `position` facultative : à la fin si absente).
     *
     * @param array<string, string> $args
     */
    public function add(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $file = $this->uploadedFile($request);
        $body = $request->getParsedBody();
        $input = Input::fromBody(is_array($body) ? array_intersect_key($body, ['position' => true]) : []);
        $position = $input->has('position') ? $input->integer('position', 1, ArrivalStepsImportService::MAX_STEPS + 1, 1) : null;
        $input->assertValid();

        $step = $this->withUpload($file, fn(string $path): PropertyMedia => $this->steps->add($args['id'], $path, (int) $file->getSize(), $position));

        return $this->json->data($response, self::resource($step), 201);
    }

    /**
     * Remplace la photo d'une étape (POST : PHP ne remplit `$_FILES` que pour un POST).
     *
     * @param array<string, string> $args
     */
    public function replacePhoto(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $file = $this->uploadedFile($request);
        $step = $this->withUpload($file, fn(string $path): PropertyMedia => $this->steps->replacePhoto($args['id'], $args['stepId'], $path, (int) $file->getSize()));

        return $this->json->data($response, self::resource($step));
    }

    /** @param array<string, string> $args */
    public function reorder(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('ids');
        $ids = $input->nullableStringList('ids', ArrivalStepsImportService::MAX_STEPS, 36);
        if ($ids === null && !$input->hasError('ids')) {
            $input->fail('ids', 'required');
        }
        $input->assertValid();

        $this->steps->reorder($args['id'], $ids ?? []);

        return $this->json->noContent($response);
    }

    /** @param array<string, string> $args */
    public function remove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->steps->remove($args['id'], $args['stepId']);

        return $this->json->noContent($response);
    }

    /**
     * Photo d'une étape par son identifiant (la position change quand on réordonne). Lue en `fetch` avec le jeton de session.
     *
     * @param array<string, string> $args
     */
    public function file(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $response->getBody()->write($this->steps->stepById($args['id'], $args['stepId']));

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

    /** @return array{id: string, position: int, version: string} `version` change quand la photo est remplacée */
    private static function resource(PropertyMedia $step): array
    {
        return ['id' => $step->id, 'position' => $step->position, 'version' => substr($step->sha256, 0, 12)];
    }

    private function uploadedFile(ServerRequestInterface $request): UploadedFileInterface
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

        return $file;
    }

    /**
     * Copie le fichier envoyé dans un fichier temporaire (par morceaux, jamais d'un bloc en mémoire), appelle `$action`
     * puis le supprime.
     *
     * @param callable(string): PropertyMedia $action
     */
    private function withUpload(UploadedFileInterface $file, callable $action): PropertyMedia
    {
        $temporary = tempnam(sys_get_temp_dir(), 'upload-');
        if ($temporary === false) {
            throw new ValidationException(['file' => ['invalid_file']]);
        }
        try {
            $source = $file->getStream();
            $target = fopen($temporary, 'wb');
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

            return $action($temporary);
        } finally {
            @unlink($temporary);
        }
    }
}

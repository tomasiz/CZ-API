<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Knowledge\KnowledgeCategoryPatch;
use Casamiza\Domain\Knowledge\KnowledgeCategoryService;
use Casamiza\Domain\Knowledge\MediaLimits;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\KnowledgeResource;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Catégories d'informations : lecture pour tous les membres, création / modification / suppression pour les administrateurs et les gestionnaires. */
final readonly class KnowledgeCategoryController
{
    public function __construct(private KnowledgeCategoryService $categories, private JsonResponder $json) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response, array_map(KnowledgeResource::category(...), $this->categories->all()));
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $category = $this->categories->create($this->patch(Input::fromBody($request->getParsedBody())));

        return $this->json->data($response, KnowledgeResource::category($category), 201);
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->categories->update($args['id'], $this->patch(Input::fromBody($request->getParsedBody())));

        return $this->json->data($response, KnowledgeResource::category($category));
    }

    /** Ordre d'affichage : `{ids}` = toutes les catégories, dans le nouvel ordre. */
    public function reorder(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('ids');
        $ids = $input->nullableStringList('ids', 200, 36);
        if ($ids === null && !$input->hasError('ids')) {
            $input->fail('ids', 'required');
        }
        $input->assertValid();

        $this->categories->reorder($ids ?? []);

        return $this->json->noContent($response);
    }

    /** @param array<string, string> $args */
    public function remove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->categories->delete($args['id']);

        return $this->json->noContent($response);
    }

    private function patch(Input $input): KnowledgeCategoryPatch
    {
        $input->allowOnly('name', 'icon', 'position', 'active');

        $name = $input->localizedTexts('name', MediaLimits::MAX_CATEGORY_NAME, Locales::SUPPORTED);
        if ($name !== null && !isset($name[Locales::DEFAULT]) && !$input->hasError('name.' . Locales::DEFAULT)) {
            $input->fail('name.' . Locales::DEFAULT, 'required');
        }
        $icon = $input->optionalString('icon', 40);
        if ($icon !== null && preg_match('/^[a-z][a-z0-9-]{0,39}$/', $icon) !== 1) {
            $input->fail('icon');
            $icon = null;
        }

        $patch = new KnowledgeCategoryPatch(
            name: $name === null ? null : new LocalizedText($name),
            icon: $icon,
            position: $input->has('position') ? $input->integer('position', 0, 10000, 0) : null,
            active: $input->optionalBoolean('active'),
        );
        $input->assertValid();

        return $patch;
    }
}

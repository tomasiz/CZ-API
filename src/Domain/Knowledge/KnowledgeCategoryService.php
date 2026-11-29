<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Shared\Exception\ConflictException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;

/**
 * Catégories d'informations du tenant courant. Lecture pour tous les membres ; création, modification et suppression des
 * catégories **personnalisées** pour les administrateurs et les gestionnaires (décidé le 28/11/2026). Les cinq prédéfinies ne
 * se renomment ni ne se suppriment ; une catégorie qui contient des éléments (un texte ou un média, chez un logement
 * quelconque) ne se supprime pas.
 */
final readonly class KnowledgeCategoryService
{
    public const DEFAULT_ICON = 'book-open';

    public function __construct(
        private KnowledgeCategoryRepositoryInterface $categories,
        private PropertyKnowledgeRepositoryInterface $texts,
        private PropertyMediaRepositoryInterface $media,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private ClockInterface $clock,
    ) {}

    /** @return list<KnowledgeCategory> prédéfinies puis personnalisées, dans l'ordre des positions */
    public function all(): array
    {
        $this->ensurePredefined();

        return $this->categories->all();
    }

    /** Crée les catégories prédéfinies manquantes (filet de sécurité : la migration et `tenant:create` les posent déjà). Idempotent. */
    public function ensurePredefined(): void
    {
        $present = [];
        foreach ($this->categories->all() as $category) {
            if ($category->predefined !== null) {
                $present[$category->predefined->value] = true;
            }
        }
        foreach (PredefinedCategory::cases() as $predefined) {
            if (!isset($present[$predefined->value])) {
                $this->categories->add(new KnowledgeCategory(Uuid::uuid7()->toString(), $predefined, new LocalizedText(), $predefined->icon(), $predefined->position()));
            }
        }
    }

    /** @throws ValidationException `name.fr` : `required` */
    public function create(KnowledgeCategoryPatch $input): KnowledgeCategory
    {
        if ($input->name === null || !isset($input->name->values[Locales::DEFAULT])) {
            throw new ValidationException(['name.' . Locales::DEFAULT => ['required']]);
        }

        return $this->transaction->run(function () use ($input): KnowledgeCategory {
            // Les prédéfinies d'abord : la nouvelle catégorie vient après elles dans l'ordre d'affichage
            $this->ensurePredefined();
            $category = new KnowledgeCategory(
                Uuid::uuid7()->toString(),
                null,
                $input->name ?? new LocalizedText(),
                $input->icon ?? self::DEFAULT_ICON,
                $input->position ?? $this->categories->nextPosition(),
                $input->active ?? true,
            );
            $this->categories->add($category);
            $this->audit->record(AuditAction::KnowledgeCategoryCreated, 'knowledge_category', $category->id, $category->name->in(Locales::DEFAULT));

            return $category;
        });
    }

    /**
     * @throws NotFoundException `category_not_found`
     * @throws ValidationException `name`, `icon` : `not_allowed` sur une catégorie prédéfinie
     */
    public function update(string $id, KnowledgeCategoryPatch $patch): KnowledgeCategory
    {
        $before = $this->categories->find($id) ?? throw new NotFoundException('category_not_found');
        if ($before->isPredefined()) {
            $refused = array_keys(array_filter(['name' => $patch->name !== null, 'icon' => $patch->icon !== null]));
            if ($refused !== []) {
                throw new ValidationException(array_fill_keys($refused, ['not_allowed']));
            }
        }

        return $this->transaction->run(function () use ($before, $patch): KnowledgeCategory {
            $after = $before->patched($patch);
            $this->categories->update($after);

            $changed = array_keys(array_filter(
                ['name' => $before->name != $after->name, 'icon' => $before->icon !== $after->icon, 'position' => $before->position !== $after->position, 'active' => $before->active !== $after->active],
            ));
            if ($changed !== []) {
                $this->audit->record(AuditAction::KnowledgeCategoryUpdated, 'knowledge_category', $after->id, $this->label($after), ['fields' => $changed]);
            }

            return $after;
        });
    }

    /**
     * Fixe l'ordre d'affichage : `$orderedIds` doit contenir exactement les catégories existantes (prédéfinies comprises),
     * chacune reçoit sa place dans la liste (à partir de 1).
     *
     * @param list<string> $orderedIds
     * @throws ValidationException `ids` : `invalid_value`
     */
    public function reorder(array $orderedIds): void
    {
        $current = $this->all();
        $existing = array_map(static fn(KnowledgeCategory $c): string => $c->id, $current);
        $given = $orderedIds;
        sort($existing);
        sort($given);
        if ($existing !== $given) {
            throw new ValidationException(['ids' => ['invalid_value']]);
        }

        $byId = [];
        foreach ($current as $category) {
            $byId[$category->id] = $category;
        }
        $this->transaction->run(function () use ($orderedIds, $byId): void {
            foreach ($orderedIds as $index => $id) {
                $before = $byId[$id];
                if ($before->position === $index + 1) {
                    continue;
                }
                $this->categories->update($before->patched(new KnowledgeCategoryPatch(position: $index + 1)));
                $this->audit->record(AuditAction::KnowledgeCategoryUpdated, 'knowledge_category', $before->id, $this->label($before), ['fields' => ['position']]);
            }
        });
    }

    /**
     * @throws NotFoundException `category_not_found`
     * @throws UnprocessableException `category_is_predefined`
     * @throws ConflictException `category_not_empty`
     */
    public function delete(string $id): void
    {
        $category = $this->categories->find($id) ?? throw new NotFoundException('category_not_found');
        if ($category->isPredefined()) {
            throw new UnprocessableException('category_is_predefined');
        }
        if ($this->texts->countForCategory($category->id) + $this->media->countForCategory($category->id) > 0) {
            throw new ConflictException('category_not_empty');
        }

        $this->transaction->run(function () use ($category): void {
            if (!$this->categories->delete($category->id, $this->clock->now())) {
                throw new NotFoundException('category_not_found');
            }
            $this->audit->record(AuditAction::KnowledgeCategoryDeleted, 'knowledge_category', $category->id, $this->label($category));
        });
    }

    private function label(KnowledgeCategory $category): string
    {
        return $category->predefined->value ?? $category->name->in(Locales::DEFAULT);
    }
}

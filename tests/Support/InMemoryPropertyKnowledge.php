<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Knowledge\PropertyKnowledgeRepositoryInterface;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Shared\TenantContext;

/** Textes internes des logements en mémoire, bornés au tenant courant. */
final class InMemoryPropertyKnowledge implements PropertyKnowledgeRepositoryInterface
{
    /** @var array<string, LocalizedText> clé « tenant|logement|catégorie » */
    public array $rows = [];

    public function __construct(private readonly TenantContext $context) {}

    public function forProperty(string $propertyId): array
    {
        $prefix = $this->context->id() . '|' . $propertyId . '|';
        $texts = [];
        foreach ($this->rows as $key => $text) {
            if (str_starts_with($key, $prefix)) {
                $texts[substr($key, strlen($prefix))] = $text;
            }
        }

        return $texts;
    }

    public function set(string $propertyId, string $categoryId, LocalizedText $text): void
    {
        $key = $this->context->id() . '|' . $propertyId . '|' . $categoryId;
        if ($text->values === []) {
            unset($this->rows[$key]);

            return;
        }
        $this->rows[$key] = $text;
    }

    public function countForCategory(string $categoryId): int
    {
        $prefix = $this->context->id() . '|';

        return count(array_filter(
            array_keys($this->rows),
            static fn(string $key): bool => str_starts_with($key, $prefix) && str_ends_with($key, '|' . $categoryId),
        ));
    }
}

<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Knowledge\GuestyKnowledge;
use Casamiza\Domain\Knowledge\KnowledgeCategory;
use Casamiza\Domain\Knowledge\KnowledgeEntry;
use Casamiza\Domain\Property\PropertyMedia;

/**
 * Base de connaissance vue par l'administration. Le texte de Guesty (`guesty`) est en lecture seule ; le texte interne
 * (`internal`, une carte langue → texte) s'y ajoute. Jamais le chemin d'un fichier.
 */
final class KnowledgeResource
{
    /** @return array<string, mixed> */
    public static function category(KnowledgeCategory $c): array
    {
        return [
            'id' => $c->id,
            // Clé stable d'une catégorie prédéfinie (l'application la traduit) ; nulle pour une catégorie personnalisée.
            'code' => $c->predefined?->value,
            'isPredefined' => $c->isPredefined(),
            // Objet JSON même vide : une carte langue → texte (vide pour une prédéfinie).
            'name' => (object) $c->name->values,
            'icon' => $c->icon,
            'position' => $c->position,
            'active' => $c->active,
        ];
    }

    /** @return array<string, mixed> */
    public static function entry(KnowledgeEntry $e): array
    {
        return [
            'category' => self::category($e->category),
            'guesty' => $e->guesty === null ? null : self::guesty($e->guesty),
            'internal' => (object) $e->internal->values,
            'media' => array_map(self::media(...), $e->media),
        ];
    }

    /** @return array<string, mixed> */
    public static function media(PropertyMedia $m): array
    {
        return [
            'id' => $m->id,
            'categoryId' => $m->categoryId,
            'kind' => $m->kind->value,
            'position' => $m->position,
            'label' => $m->label,
            'mime' => $m->mime,
            'sizeBytes' => $m->sizeBytes,
            'durationSeconds' => $m->durationSeconds,
            'hasPoster' => $m->posterPath !== null,
        ];
    }

    /** @return array<string, mixed> */
    private static function guesty(GuestyKnowledge $g): array
    {
        return ['text' => $g->text, 'wifiName' => $g->wifiName, 'wifiPassword' => $g->wifiPassword];
    }
}

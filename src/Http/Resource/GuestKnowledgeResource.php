<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Guest\GuestKnowledgeCategory;
use Casamiza\Domain\Property\PropertyMedia;

/**
 * Catégorie de la base de connaissance vue par un voyageur. Jamais le chemin d'un fichier, ni la position, ni l'identifiant
 * du logement. Une catégorie verrouillée (Wi-Fi avant l'arrivée) n'a que son heure d'ouverture.
 */
final class GuestKnowledgeResource
{
    /** @return array<string, mixed> */
    public static function toArray(GuestKnowledgeCategory $c): array
    {
        $base = ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'icon' => $c->icon];
        if ($c->lockedUntil !== null) {
            return $base + ['locked' => true, 'availableFrom' => $c->lockedUntil->format('c')];
        }

        return $base + [
            'locked' => false,
            // Le texte de Guesty (Wi-Fi : nom du réseau et mot de passe) puis le texte interne de la conciergerie, qui s'y ajoute.
            'text' => $c->guesty?->text,
            'wifiName' => $c->guesty?->wifiName,
            'wifiPassword' => $c->guesty?->wifiPassword,
            'internal' => $c->internal === '' ? null : $c->internal,
            'media' => array_map(self::media(...), $c->media),
        ];
    }

    /** @return array<string, mixed> */
    private static function media(PropertyMedia $m): array
    {
        return [
            'id' => $m->id,
            'kind' => $m->kind->value,
            'label' => $m->label,
            'durationSeconds' => $m->durationSeconds,
            'hasPoster' => $m->posterPath !== null,
        ];
    }
}

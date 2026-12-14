<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

/** Issue de l'écriture du lien guest app dans le champ personnalisé d'une réservation Guesty. */
enum LinkPublication: string
{
    /** Le champ a été écrit (ou corrigé). */
    case Written = 'written';

    /** Le champ portait déjà ce lien : rien n'a été écrit. */
    case Unchanged = 'unchanged';

    /** Le compte Guesty n'a pas de champ `casamiza_app_url` sur les réservations. */
    case FieldMissing = 'field_missing';
}

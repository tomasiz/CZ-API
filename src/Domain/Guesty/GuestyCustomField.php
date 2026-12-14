<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

/** La définition d'un champ personnalisé du compte Guesty (`GET /v1/accounts/me/custom-fields`). */
final readonly class GuestyCustomField
{
    public function __construct(
        public string $fieldId,
        public string $key,
        public string $displayName,
        /** `listing` ou `reservation`. */
        public string $object,
        public string $type,
    ) {}
}

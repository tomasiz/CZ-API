<?php

declare(strict_types=1);

namespace Casamiza\Shared\Exception;

use RuntimeException;

/**
 * Erreur « métier » convertie en réponse `{error: {code, fields?}}`.
 * Elle porte un **code** `snake_case` (jamais une phrase) que le front traduit.
 */
abstract class ApiException extends RuntimeException
{
    /**
     * @param array<string, list<string>> $errors codes d'erreur par champ
     * @param array<string, mixed> $details données structurées qui expliquent l'erreur (jamais du texte rédigé), renvoyées dans `error.details`
     */
    public function __construct(
        private readonly string $errorCode,
        private readonly int $status,
        private readonly array $errors = [],
        private readonly array $details = [],
    ) {
        parent::__construct($errorCode);
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return $this->details;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }
}

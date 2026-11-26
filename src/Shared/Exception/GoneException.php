<?php

declare(strict_types=1);

namespace Casamiza\Shared\Exception;

/** Ressource qui a existé et n'est plus disponible (410) : un lien de la guest-app dont la période de validité est passée. */
final class GoneException extends ApiException
{
    public function __construct(string $code = 'gone')
    {
        parent::__construct($code, 410);
    }
}

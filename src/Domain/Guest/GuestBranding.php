<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/**
 * Habillage public de la guest-app d'un tenant : nom, couleurs, présence d'un logo. Les couleurs sont nulles tant que le
 * tenant n'en a pas choisi (le front garde alors celles de Casamiza) ; la couleur du texte posé dessus est calculée pour
 * rester lisible (contraste AA).
 */
final readonly class GuestBranding
{
    public function __construct(
        public string $name,
        public ?string $primaryColor,
        public ?string $primaryForeground,
        public ?string $primaryColorDark,
        public ?string $primaryForegroundDark,
        public bool $hasLogo,
    ) {}

    /** Habillage de Casamiza, pour une adresse qui ne correspond à aucun tenant actif. */
    public static function neutral(): self
    {
        return new self('Casamiza', null, null, null, null, false);
    }
}

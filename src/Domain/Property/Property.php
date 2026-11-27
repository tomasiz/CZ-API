<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

use Casamiza\Domain\Guesty\GuestyListing;
use DateTimeImmutable;

/**
 * Logement. Presque tout vient de Guesty et est réécrit à chaque synchronisation : nom interne, adresse, propriétaire,
 * coûts de ménage et de linge (champs personnalisés `cout_ménage` et `cout_linge`), titre public et photo de couverture.
 * Seuls échappent à la synchro : l'affectation manuelle du propriétaire et le **nom d'affichage** saisi par un administrateur.
 */
final readonly class Property
{
    /** @param non-empty-string $id */
    public function __construct(
        public string $id,
        public string $guestyId,
        public ?string $ownerId,
        public string $name,
        public string $address,
        public float $cleaningFee,
        public float $linenFee,
        public ?DateTimeImmutable $archivedAt,
        /** Vrai quand un administrateur a choisi le propriétaire : la synchronisation n'y touche plus. */
        public bool $ownerManual = false,
        /** Titre public de l'annonce chez Guesty (marketing), nul s'il est vide. */
        public ?string $guestyTitle = null,
        /** Nom saisi dans Casamiza pour le voyageur ; jamais écrasé par la synchronisation. */
        public ?string $displayName = null,
        /** Adresse de la première photo de l'annonce chez Guesty. */
        public ?string $coverSourceUrl = null,
        /** Copie réduite de cette photo (référence opaque du stockage) ; nulle tant qu'elle n'a pas été faite. */
        public ?string $coverPath = null,
        /** Adresse dont la copie a été faite : si elle diffère de `$coverSourceUrl`, la copie est périmée. */
        public ?string $coverCopiedFrom = null,
        /** Informations pratiques lues dans Guesty (livret d'accueil), réécrites à chaque synchronisation. */
        public PropertyGuide $guide = new PropertyGuide(),
        /** Wi-Fi et codes d'accès lus dans Guesty (secrets, chiffrés au repos par le dépôt). */
        public PropertyAccess $access = new PropertyAccess(),
    ) {}

    /** @param non-empty-string $id */
    public static function fromGuesty(string $id, GuestyListing $guesty, ?string $ownerId, DateTimeImmutable $now): self
    {
        return new self(
            $id,
            $guesty->guestyId,
            $ownerId,
            $guesty->name,
            $guesty->address,
            $guesty->cleaningFee,
            $guesty->linenFee,
            $guesty->active ? null : $now,
            guestyTitle: $guesty->title,
            coverSourceUrl: $guesty->coverUrl,
            guide: $guesty->guide,
            access: $guesty->access,
        );
    }

    /**
     * Le propriétaire de Guesty ne remplace celui de Casamiza que tant qu'aucun administrateur n'a choisi. Une nouvelle adresse
     * de photo périme la copie (voir {@see self::hasFreshCover()}) sans la supprimer : c'est le service qui la remplace.
     */
    public function mergedWith(GuestyListing $guesty, ?string $ownerId, DateTimeImmutable $now): self
    {
        return $this->with([
            'ownerId' => $this->ownerManual ? $this->ownerId : $ownerId,
            'name' => $guesty->name,
            'address' => $guesty->address,
            'cleaningFee' => $guesty->cleaningFee,
            'linenFee' => $guesty->linenFee,
            'archivedAt' => $guesty->active ? null : ($this->archivedAt ?? $now),
            'guestyTitle' => $guesty->title,
            'coverSourceUrl' => $guesty->coverUrl,
            'guide' => $guesty->guide,
            'access' => $guesty->access,
        ]);
    }

    /** Affectation par un administrateur (`null` = aucun propriétaire) : à partir de là, la synchronisation ne la change plus. */
    public function assignedTo(?string $ownerId): self
    {
        return $this->with(['ownerId' => $ownerId, 'ownerManual' => true]);
    }

    /** Nom d'affichage saisi par un administrateur (`null` ou vide = revenir au titre de Guesty). */
    public function withDisplayName(?string $displayName): self
    {
        return $this->with(['displayName' => $displayName === null || trim($displayName) === '' ? null : trim($displayName)]);
    }

    /** Informations pratiques et accès (venus de Guesty). */
    public function withGuide(PropertyGuide $guide, PropertyAccess $access): self
    {
        return $this->with(['guide' => $guide, 'access' => $access]);
    }

    /** Copie de la photo faite sur nos serveurs, à partir de l'adresse courante de la photo. */
    public function withCopiedCover(string $coverPath): self
    {
        return $this->with(['coverPath' => $coverPath, 'coverCopiedFrom' => $this->coverSourceUrl]);
    }

    /** Vrai si la copie existe et vient de l'adresse actuelle de la photo (sinon elle est à refaire). */
    public function hasFreshCover(): bool
    {
        return $this->coverPath !== null && $this->coverCopiedFrom === $this->coverSourceUrl;
    }

    /**
     * Nom montré au voyageur : celui de l'administrateur (tel que saisi), à défaut le titre de l'annonce **sans son
     * préfixe « Casamea | »**, à défaut le nom interne. Le titre Guesty reste stocké tel quel.
     */
    public function guestName(): string
    {
        if ($this->displayName !== null) {
            return $this->displayName;
        }
        if ($this->guestyTitle !== null) {
            $title = preg_replace('/^\s*Casamea\s*\|\s*/iu', '', $this->guestyTitle);
            if ($title !== null && trim($title) !== '') {
                return trim($title);
            }
        }

        return $this->name;
    }

    public function archived(DateTimeImmutable $now): self
    {
        return $this->with(['archivedAt' => $this->archivedAt ?? $now]);
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    /** Vrai si les deux logements ne diffèrent que par la date d'archivage exacte (archivé des deux côtés). */
    public function sameAs(self $other): bool
    {
        return $this->isArchived() === $other->isArchived()
            && $this->with(['archivedAt' => null]) == $other->with(['archivedAt' => null]);
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}

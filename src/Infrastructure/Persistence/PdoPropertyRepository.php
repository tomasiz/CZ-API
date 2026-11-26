<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Shared\TenantContext;
use JsonException;
use Throwable;
use UnexpectedValueException;

/** Logements du tenant courant. */
final class PdoPropertyRepository extends BaseRepository implements PropertyRepositoryInterface
{
    /** Le chiffreur sert au Wi-Fi et aux codes d'accès (`access_encrypted`) : ils n'existent en clair qu'en mémoire. */
    public function __construct(Database $database, TenantContext $tenant, private readonly Encryptor $encryptor)
    {
        parent::__construct($database, $tenant);
    }

    protected function table(): string
    {
        return 'properties';
    }

    public function all(): array
    {
        return array_map($this->hydrate(...), $this->select(suffix: 'ORDER BY name, id'));
    }

    public function find(string $id): ?Property
    {
        $row = $this->findRow($id);

        return $row === null ? null : $this->hydrate($row);
    }

    public function add(Property $property): void
    {
        $this->insertRow(['id' => $property->id, 'guesty_id' => $property->guestyId] + $this->values($property));
    }

    public function update(Property $property): void
    {
        $this->updateRow($property->id, $this->values($property));
    }

    /** @return array<string, mixed> */
    private function values(Property $property): array
    {
        return [
            'owner_id' => $property->ownerId,
            'owner_manual' => $property->ownerManual ? 1 : 0,
            'name' => $property->name,
            'address' => $property->address,
            'cleaning_fee' => $property->cleaningFee,
            'linen_fee' => $property->linenFee,
            'archived_at' => $property->archivedAt === null ? null : DbDate::toDb($property->archivedAt),
            'guesty_title' => $property->guestyTitle,
            'display_name' => $property->displayName,
            'cover_source_url' => $property->coverSourceUrl,
            'cover_path' => $property->coverPath,
            'cover_copied_from' => $property->coverCopiedFrom,
            'guide' => json_encode($property->guide->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'access_encrypted' => $property->access->isEmpty()
                ? null
                : $this->encryptor->encrypt(json_encode($property->access->toArray(), JSON_THROW_ON_ERROR)),
        ];
    }

    private function decodeGuide(mixed $json): PropertyGuide
    {
        try {
            return PropertyGuide::fromArray(is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null);
        } catch (JsonException) {
            return new PropertyGuide();
        }
    }

    /** Un secret illisible (clé changée, valeur abîmée) devient « aucun accès » : il sera réécrit à la prochaine synchro. */
    private function decodeAccess(mixed $encrypted): PropertyAccess
    {
        if (!is_string($encrypted) || $encrypted === '') {
            return new PropertyAccess();
        }
        try {
            return PropertyAccess::fromArray(json_decode($this->encryptor->decrypt($encrypted), true, 512, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return new PropertyAccess();
        }
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): Property
    {
        $id = (string) $row['id'];
        if ($id === '') {
            throw new UnexpectedValueException('Logement sans identifiant.');
        }

        return new Property(
            id: $id,
            guestyId: (string) $row['guesty_id'],
            ownerId: $row['owner_id'] === null ? null : (string) $row['owner_id'],
            name: (string) $row['name'],
            address: (string) $row['address'],
            cleaningFee: (float) $row['cleaning_fee'],
            linenFee: (float) $row['linen_fee'],
            archivedAt: DbDate::fromDbOrNull($row['archived_at']),
            ownerManual: (bool) $row['owner_manual'],
            guestyTitle: self::nullableString($row['guesty_title'] ?? null),
            displayName: self::nullableString($row['display_name'] ?? null),
            coverSourceUrl: self::nullableString($row['cover_source_url'] ?? null),
            coverPath: self::nullableString($row['cover_path'] ?? null),
            coverCopiedFrom: self::nullableString($row['cover_copied_from'] ?? null),
            guide: $this->decodeGuide($row['guide'] ?? null),
            access: $this->decodeAccess($row['access_encrypted'] ?? null),
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}

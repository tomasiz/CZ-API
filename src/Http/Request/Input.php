<?php

declare(strict_types=1);

namespace Casamiza\Http\Request;

use Casamiza\Shared\Exception\ValidationException;

/**
 * Lecture validée du corps JSON d'une requête. Les erreurs sont des codes par champ
 * (`required`, `invalid_type`, `too_long`, `invalid_email`) levés ensemble par assertValid().
 * Les champs non lus sont ignorés ; appeler les accesseurs pour chaque champ attendu.
 */
final class Input
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @param array<array-key, mixed> $data */
    private function __construct(private readonly array $data) {}

    public static function fromBody(mixed $parsedBody): self
    {
        return new self(is_array($parsedBody) ? $parsedBody : []);
    }

    public function string(string $field, int $max = 255, bool $trim = true): string
    {
        $value = $this->read($field, true, $max, $trim);

        return $value ?? '';
    }

    public function optionalString(string $field, int $max = 255, bool $trim = true): ?string
    {
        return $this->read($field, false, $max, $trim);
    }

    /** Le champ est-il présent dans le corps (même vide ou null) ? Distingue « inchangé » de « à effacer ». */
    public function has(string $field): bool
    {
        return array_key_exists($field, $this->data);
    }

    /** Le champ est-il présent avec une valeur (ni absent, ni null, ni chaîne vide) ? */
    public function hasValue(string $field): bool
    {
        $value = $this->data[$field] ?? null;

        return $value !== null && $value !== '';
    }

    /**
     * Liste d'objets JSON (`options`, `prices`…) : un `Input` par élément, null si le champ est absent ou null. Les erreurs
     * d'un élément se reportent avec `absorb("champ.$index", $element)` ; un élément qui n'est pas un objet est une erreur.
     *
     * @return array<int, self>|null clés = positions dans la liste d'origine
     */
    public function objects(string $field, int $maxItems): ?array
    {
        $value = $this->data[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return $this->invalid($field, 'invalid_type');
        }
        if (count($value) > $maxItems) {
            return $this->invalid($field, 'too_many');
        }
        $items = [];
        foreach ($value as $index => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                $this->errors[$field . '.' . $index][] = 'invalid_type';

                continue;
            }
            $items[$index] = new self($item);
        }

        return $items;
    }

    /** Reprend les erreurs d'un élément lu avec `objects()` sous le chemin `$path` (`options.0`). */
    public function absorb(string $path, self $child): void
    {
        foreach ($child->errors as $field => $codes) {
            foreach ($codes as $code) {
                $this->errors[$path . '.' . $field][] = $code;
            }
        }
    }

    /** Texte facultatif qui peut être vidé : `''` si absent, vide ou null. */
    public function text(string $field, int $max = 255): string
    {
        return $this->read($field, false, $max, true) ?? '';
    }

    /** Nombre facultatif entre `$min` et `$max` (nombre JSON ou chaîne numérique, virgule acceptée) ; null si absent ou vide. */
    public function optionalNumber(string $field, float $min, float $max): ?float
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return $this->invalid($field, 'invalid_type');
        }
        $number = (float) $value;
        if ($number < $min || $number > $max) {
            return $this->invalid($field, 'out_of_range');
        }

        return $number;
    }

    /** Booléen JSON obligatoire (`true` / `false`). */
    public function boolean(string $field): bool
    {
        $value = $this->data[$field] ?? null;
        if ($value === null) {
            $this->errors[$field][] = 'required';

            return false;
        }
        if (!is_bool($value)) {
            $this->errors[$field][] = 'invalid_type';

            return false;
        }

        return $value;
    }

    /** Booléen JSON facultatif : null si absent. */
    public function optionalBoolean(string $field): ?bool
    {
        $value = $this->data[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_bool($value)) {
            $this->errors[$field][] = 'invalid_type';

            return null;
        }

        return $value;
    }

    /**
     * Textes par langue (`{"fr": "…", "en": "…"}`) : null si le champ est absent. Les valeurs sont nettoyées (espaces retirés,
     * vides ignorées). Une langue hors de `$allowedLocales` ou un texte trop long est une erreur du champ.
     *
     * @param list<string> $allowedLocales
     * @return array<string, string>|null
     */
    public function localizedTexts(string $field, int $maxLength, array $allowedLocales): ?array
    {
        if (!array_key_exists($field, $this->data) || $this->data[$field] === null) {
            return null;
        }
        $raw = $this->data[$field];
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $this->errors[$field][] = 'invalid_type';

            return null;
        }
        $texts = [];
        foreach ($raw as $locale => $text) {
            if (!in_array((string) $locale, $allowedLocales, true)) {
                $this->errors[$field][] = 'invalid_value';

                return null;
            }
            if (!is_string($text)) {
                $this->errors[$field . '.' . $locale][] = 'invalid_type';

                continue;
            }
            $text = trim($text);
            if (mb_strlen($text) > $maxLength) {
                $this->errors[$field . '.' . $locale][] = 'too_long';

                continue;
            }
            if ($text !== '') {
                $texts[(string) $locale] = $text;
            }
        }

        return $texts;
    }

    /**
     * Liste de textes courts (identifiants) ou null : le champ doit être présent (voir `has()`), `null` signifie « tous ».
     *
     * @return list<string>|null
     */
    public function nullableStringList(string $field, int $maxItems, int $maxLength): ?array
    {
        $value = $this->data[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > $maxItems) {
            $this->errors[$field][] = is_array($value) ? 'too_many' : 'invalid_type';

            return null;
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > $maxLength) {
                $this->errors[$field][] = 'invalid_value';

                return null;
            }
            $items[$item] = $item;
        }

        return array_values($items);
    }

    /** Montant en euros (au plus 2 décimales, virgule acceptée, négatif accepté : un avoir) ; null si absent (obligatoire si `$required`). */
    public function money(string $field, bool $required, float $max = 100000): ?float
    {
        if (($this->data[$field] ?? null) === null || ($this->data[$field] ?? null) === '') {
            if ($required) {
                $this->errors[$field][] = 'required';
            }

            return null;
        }
        $number = $this->optionalNumber($field, -$max, $max);
        $raw = $this->data[$field] ?? null;
        $text = is_string($raw) ? str_replace(',', '.', trim($raw)) : (string) $raw;
        if ($number !== null && preg_match('/^-?\d+(\.\d{1,2})?$/', $text) !== 1) {
            return $this->invalid($field, 'invalid_format');
        }

        return $number;
    }

    /** Jour facultatif `AAAA-MM-JJ` (existant dans le calendrier), à minuit UTC ; null si absent. Sinon `invalid_date`. */
    public function optionalDate(string $field): ?\DateTimeImmutable
    {
        $value = $this->read($field, false, 10, true);
        if ($value === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $this->fail($field, 'invalid_date');

            return null;
        }

        return $date;
    }

    /** Une erreur a-t-elle déjà été relevée sur ce champ ? */
    public function hasError(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    /** Enregistre une erreur de format sur un champ (à lever avec assertValid()). */
    public function fail(string $field, string $code = 'invalid_format'): void
    {
        $this->errors[$field][] = $code;
    }

    /** Rejette tout champ hors liste (anti mass-assignment) : `unknown_field`. */
    public function allowOnly(string ...$fields): void
    {
        foreach (array_keys($this->data) as $key) {
            if (!in_array((string) $key, $fields, true)) {
                $this->errors[(string) $key] = ['unknown_field'];
            }
        }
    }

    public function email(string $field): string
    {
        $value = $this->string($field, 190);
        if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$field][] = 'invalid_email';
        }

        return $value;
    }

    /**
     * Valeur d'une énumération (`admin`, `manager`…) ; null si absente (invalide si `required`).
     *
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    public function optionalEnum(string $field, string $enum): ?\BackedEnum
    {
        $value = $this->read($field, false, 50, true);
        if ($value === null) {
            return null;
        }

        return $enum::tryFrom($value) ?? $this->invalid($field, 'invalid_value');
    }

    /**
     * Valeur obligatoire d'une énumération.
     *
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    public function enum(string $field, string $enum): ?\BackedEnum
    {
        $value = $this->read($field, true, 50, true);
        if ($value === null) {
            return null;
        }

        return $enum::tryFrom($value) ?? $this->invalid($field, 'invalid_value');
    }

    /**
     * Liste non vide de valeurs d'une énumération : un tableau JSON (`["invoice","recap"]`) ou, en paramètre d'URL, des
     * valeurs séparées par des virgules. Les doublons sont ignorés.
     *
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return list<T>
     */
    public function enumList(string $field, string $enum): array
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '' || $value === []) {
            $this->errors[$field][] = 'required';

            return [];
        }
        $items = is_string($value) ? explode(',', $value) : $value;
        if (!is_array($items) || count($items) > 10) {
            $this->errors[$field][] = 'invalid_type';

            return [];
        }
        $cases = [];
        foreach ($items as $item) {
            $case = is_string($item) ? $enum::tryFrom(trim($item)) : null;
            if ($case === null) {
                $this->errors[$field][] = 'invalid_value';

                return [];
            }
            $cases[$case->value] = $case;
        }

        return array_values($cases);
    }

    /**
     * Liste de valeurs séparées par des virgules (`a,b,c`), vide si absente. Au plus `$maxItems` valeurs de `$maxLength`
     * caractères ; les doublons sont ignorés.
     *
     * @return list<string>
     */
    public function stringList(string $field, int $maxItems = 100, int $maxLength = 64): array
    {
        $value = $this->read($field, false, $maxItems * ($maxLength + 1), true);
        if ($value === null) {
            return [];
        }
        $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn(string $item): bool => $item !== '')));
        if (count($items) > $maxItems) {
            return $this->invalidList($field, 'too_many');
        }
        foreach ($items as $item) {
            if (mb_strlen($item) > $maxLength) {
                return $this->invalidList($field, 'too_long');
            }
        }

        return $items;
    }

    /** Entier entre `$min` et `$max` (chaîne numérique acceptée) ; `$default` si absent. */
    public function integer(string $field, int $min, int $max, int $default): int
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value)) {
            $this->errors[$field][] = 'invalid_type';

            return $default;
        }
        if ($value < $min || $value > $max) {
            $this->errors[$field][] = 'out_of_range';

            return $default;
        }

        return $value;
    }

    public function assertValid(): void
    {
        if ($this->errors !== []) {
            throw new ValidationException($this->errors);
        }
    }

    /** @return list<string> */
    private function invalidList(string $field, string $code): array
    {
        $this->errors[$field][] = $code;

        return [];
    }

    private function invalid(string $field, string $code): null
    {
        $this->errors[$field][] = $code;

        return null;
    }

    private function read(string $field, bool $required, int $max, bool $trim): ?string
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                $this->errors[$field][] = 'required';
            }

            return null;
        }
        if (!is_string($value)) {
            $this->errors[$field][] = 'invalid_type';

            return null;
        }
        $value = $trim ? trim($value) : $value;
        if ($required && $value === '') {
            $this->errors[$field][] = 'required';

            return null;
        }
        if (mb_strlen($value) > $max) {
            $this->errors[$field][] = 'too_long';

            return null;
        }

        return $value;
    }
}

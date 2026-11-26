<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/** Texte de données écrit dans une ou plusieurs langues (`['fr' => '…']`). */
final readonly class LocalizedText
{
    /** @param array<string, string> $values texte par code de langue, sans valeur vide */
    public function __construct(public array $values = []) {}

    /** @param mixed $json valeur décodée de la colonne JSON */
    public static function fromJson(mixed $json): self
    {
        $values = [];
        if (is_string($json)) {
            $json = json_decode($json, true);
        }
        foreach (is_array($json) ? $json : [] as $locale => $text) {
            if (is_string($locale) && is_string($text) && $text !== '') {
                $values[$locale] = $text;
            }
        }

        return new self($values);
    }

    public function toJson(): string
    {
        return json_encode($this->values === [] ? new \stdClass() : $this->values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** Le texte dans la langue demandée, à défaut en français, à défaut dans la première langue renseignée, à défaut vide. */
    public function in(string $locale): string
    {
        return $this->values[$locale] ?? $this->values[Locales::DEFAULT] ?? (array_values($this->values)[0] ?? '');
    }
}

<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Langues des textes de données (nom et description des services), saisies à la main par les administrateurs. Le français est
 * la langue de référence et le repli ; ajouter une langue = l'ajouter à `SUPPORTED` **et à `LANGUAGES` du front d'administration**
 * (`features/upsales/languages.ts`), les textes existants restent valides (ils retombent sur le français).
 */
final class Locales
{
    public const DEFAULT = 'fr';

    /** @var list<string> */
    public const SUPPORTED = ['fr', 'en', 'it', 'de'];

    /**
     * Langue à servir d'après un en-tête `Accept-Language` (`fr-FR,fr;q=0.9,en;q=0.8`) : la première langue demandée que nous
     * gérons, par ordre de préférence, sinon le français.
     */
    public static function negotiate(string $acceptLanguage): string
    {
        $candidates = [];
        foreach (explode(',', $acceptLanguage) as $position => $part) {
            $pieces = explode(';', trim($part));
            $tag = strtolower(trim($pieces[0]));
            $quality = 1.0;
            foreach (array_slice($pieces, 1) as $parameter) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/', $parameter, $matches) === 1) {
                    $quality = (float) $matches[1];
                }
            }
            if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $tag) === 1 && $quality > 0) {
                $candidates[] = [$quality, $position, explode('-', $tag)[0]];
            }
        }
        usort($candidates, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        foreach ($candidates as [, , $language]) {
            if (in_array($language, self::SUPPORTED, true)) {
                return $language;
            }
        }

        return self::DEFAULT;
    }
}

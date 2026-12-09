<?php

declare(strict_types=1);

namespace App\Normalizer;

final class LabelNormalizer
{
    public function titleLanguage(string $value): string
    {
        return match (mb_strtolower(trim($value), 'UTF-8')) {
            'nl', 'nederlands', 'nederlandse titel', 'nederlandstalige titel' => 'Nederlands',
            'fr', 'frans', 'franse titel', 'frans titel', 'franstalige titel' => 'Frans',
            // Explicit language labels found in the export, including spelling variants.
            'en', 'engels', 'engelse', 'engles', 'nengels', 'engels (tavernier)', 'engelse titel', 'engelstalige titel' => 'Engels',
            'de', 'duits', 'duitse titel', 'duitstalige titel' => 'Duits',
            default => trim($value),
        };
    }

    /** @param list<string> $labels */
    public function explicitTitleLanguage(array $labels): ?string
    {
        $languages = array_unique(array_map($this->titleLanguage(...), $labels));
        if (count($languages) !== 1) return null;

        $language = reset($languages);
        return in_array($language, ['Nederlands', 'Frans', 'Engels', 'Duits'], true) ? $language : null;
    }

    /** @param non-empty-list<string> $labels */
    public function descriptionLanguageCode(array $labels): string
    {
        $codes = [];
        foreach ($labels as $label) {
            $code = match ($this->titleLanguage($label)) {
                'Nederlands' => 'nl',
                'Frans' => 'fr',
                'Engels' => 'en',
                'Duits' => 'de',
                default => trim($label),
            };
            if (!preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{1,8})*$/iD', $code)) {
                return 'und';
            }
            $codes[strtolower($code)] = $code;
        }

        return count($codes) === 1 ? reset($codes) : 'und';
    }

    /** Only known public labels; never substitute internal locations or packaging notes. */
    public function publicLocation(string $value): ?string
    {
        $value = trim($value);
        $allowed = [
            'Depot', 'In depot', 'Te zien op zaal', 'In bruikleen', 'In restauratie', 'Op reis',
            'Niet gelokaliseerd', 'Langdurig op andere locatie',
            'Œuvre exposée en salle', 'Work on display',
            'Œuvre non exposée en salle actuellement', 'Work currently not on display',
            "Œuvre d'art en cours de restauration", 'Work in the course of a conservation treatment',
            'Œuvre non localisée', 'Work of art not located',
            'Œuvre actuellement en prêt', 'Work on loan',
            'Gruuthusemuseum', 'Museum Sint-Janshospitaal', 'Volkskundemuseum',
            'Stadhuis', 'Belfort', 'O.L.V. ter Potterie', 'Groeningemuseum',
            'Brugse Vrije', 'Arentshuis', 'Gezellehuis', 'O.L.V.-kerk Museum',
        ];
        foreach ($allowed as $label) {
            if (mb_strtolower($value, 'UTF-8') === mb_strtolower($label, 'UTF-8')) {
                return $value;
            }
        }

        return preg_match('/^Nu te zien in (?:Mu\.ZEE|peiremuzee|de Venetiaanse Gaanderijen|Permekemuseum|Ensorhuis)$/iu', $value) === 1 ? $value : null;
    }

    public function productionPlace(string $value): string
    {
        return trim($value);
    }
}

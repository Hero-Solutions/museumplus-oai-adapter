<?php

declare(strict_types=1);

namespace App\Axiell;

use App\Mapping\RecordValues;
use RuntimeException;

/** Historical codes for individual works, never a global term dictionary. */
final class IconclassFallback
{
    private array $codes;

    /** @return array<string, array<string, string>> Motif type => exact term => code. */
    public function forRecord(?AxiellProfile $museum, RecordValues $record): array
    {
        if ($museum === null || $record->objectNumber === null) return [];

        $this->codes ??= $this->load();
        return $this->codes[$museum->value][$record->sourceIdentifier][$record->objectNumber] ?? [];
    }

    private function load(): array
    {
        $file = fopen(__DIR__.'/../../config/iconclass-fallback.csv', 'rb');
        if ($file === false) throw new RuntimeException('Cannot open Iconclass fallback table.');

        try {
            $columns = ['museum', 'museumplus_id', 'inventarisnummer', 'motieftype', 'term', 'iconclass'];
            if (fgetcsv($file, 0, ';', '"', '') !== $columns) {
                throw new RuntimeException('Unexpected Iconclass fallback columns.');
            }
            $codes = [];
            while (($row = fgetcsv($file, 0, ';', '"', '')) !== false) {
                if (count($row) !== count($columns) || in_array('', $row, true)) {
                    throw new RuntimeException('Incomplete Iconclass fallback row.');
                }
                [$museum, $id, $number, $type, $term, $code] = $row;
                if (!in_array($type, ['general', 'specific'], true) || isset($codes[$museum][$id][$number][$type][$term])) {
                    throw new RuntimeException('Invalid or duplicate Iconclass fallback for '.$id.' / '.$term);
                }
                $codes[$museum][$id][$number][$type][$term] = $code;
            }

            return $codes;
        } finally {
            fclose($file);
        }
    }
}

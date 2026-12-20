<?php

declare(strict_types=1);

namespace App\Mapping;

/** Check the URL and its declared type. The path may contain an old inventory number. */
final class DigitalReferenceValidator
{
    public function problem(string $url, string $description): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || !isset($parts['host'])) {
            return 'Invalid HTTP(S) identifier: '.$url;
        }

        $host = strtolower($parts['host']);
        $knownHost = in_array($host, ['museabrugge.be', 'www.museabrugge.be', 'collectie.museabrugge.be', 'mskgent.be', 'www.mskgent.be', 'muzee.be', 'www.muzee.be'], true);
        if (!$knownHost || preg_match('~^/collection/work/(id|data|representation)/[^/]+/?$~', $parts['path'] ?? '', $match) !== 1) {
            return null;
        }

        $labels = ['id' => 'workpid', 'data' => 'datapid', 'representation' => 'representationpid'];
        return $description === $labels[$match[1]] ? null : 'Identifier type does not match its URL: '.$url;
    }
}

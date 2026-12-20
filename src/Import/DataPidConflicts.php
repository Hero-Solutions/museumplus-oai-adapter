<?php

declare(strict_types=1);

namespace App\Import;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Choose one MuseumPlus ID per dataPID across the museum and VKC exports before the swap. */
final class DataPidConflicts
{
    private const FIELDS = 'id, museumplus_id, object_number, oai_xml, oai_xml_native';

    public static function resolve(Connection $db, string $table, callable $warn): void
    {
        if (!in_array($table, ['records_import', 'records_rebuild'], true)) {
            throw new \InvalidArgumentException('Expected an unpublished staging table.');
        }

        $byPid = [];
        foreach (self::assignments($db, $table) as $key => [$id, $number]) {
            $byPid[$key][$id] = $number;
        }
        $shared = array_filter($byPid, static fn (array $ids): bool => count($ids) > 1);
        unset($byPid);
        if (!$shared) return;

        // Only a current conflict needs history. A unique PID always follows the latest export.
        $previous = [];
        foreach (self::assignments($db, 'records') as $key => [$id]) {
            if (isset($shared[$key])) $previous[$key][$id] = true;
        }

        $keep = $candidates = [];
        foreach ($shared as $key => $claimants) {
            $candidates += $claimants;
            $owners = $previous[$key] ?? [];
            $owner = count($owners) === 1 ? array_key_first($owners) : null;
            if (isset($claimants[$owner])) {
                $keep[$key] = (string) $owner;
                $decision = 'Keeping PID on '.$owner.' (previous assignment).';
            } else {
                $keep[$key] = self::inventoryMatch($key, $claimants);
                $decision = $keep[$key] === null
                    ? 'No unique previous assignment or inventory match. PID withheld.'
                    : 'Keeping PID on '.$keep[$key].' (unique inventory match).';
            }
            $warn(sprintf(
                'Shared dataPID %s, MuseumPlus IDs %s. %s',
                $key,
                implode(', ', array_keys($claimants)),
                $decision,
            ));
        }

        // An interrupted import must never resume with only some conflicting PIDs removed.
        $db->transactional(static function () use ($db, $table, $candidates, $keep): void {
            foreach (self::matchingRows($db, $table, array_keys($candidates)) as $row) {
                $changed = [];
                foreach (self::references($row) as $key => [$column, $reference]) {
                    if (!array_key_exists($key, $keep) || $keep[$key] === (string) $row['museumplus_id']) continue;
                    $changed[$column] = $reference->ownerDocument;
                    $reference->parentNode->removeChild($reference);
                }
                if (!$changed) continue;
                $data = [];
                foreach ($changed as $column => $doc) {
                    $xml = $doc->saveXML($doc->documentElement);
                    if ($xml === false) throw new RuntimeException('Failed to serialize Adlib XML after dataPID check.');
                    $data[$column] = $xml."\n";
                }
                if ((int) $db->update($table, $data, ['id' => $row['id']]) !== 1) {
                    throw new RuntimeException('Failed to resolve a shared dataPID in staging.');
                }
            }
        });
    }

    /** @param array<int|string, string> $claimants MuseumPlus ID => first inventory number. */
    private static function inventoryMatch(string $pid, array $claimants): ?string
    {
        $parts = parse_url('//'.$pid);
        if (!preg_match('~^/collection/work/data/([^/]+)/?$~D', $parts['path'] ?? '', $match)) return null;

        $suffix = rawurldecode($match[1]);
        $brugge = in_array(strtolower($parts['host'] ?? ''), ['museabrugge.be', 'www.museabrugge.be', 'collectie.museabrugge.be'], true);
        $separators = $brugge ? ['.', '/', ' '] : ['/'];
        $matches = array_filter($claimants, static fn (string $number): bool =>
            $number !== '' && ($suffix === $number || $suffix === str_replace($separators, '_', $number))
        );

        return count($matches) === 1 ? (string) array_key_first($matches) : null;
    }

    /** @return iterable<string, array{string, string}> dataPID => MuseumPlus ID and first inventory number. */
    private static function assignments(Connection $db, string $table): iterable
    {
        $cursor = 0;
        $sql = 'SELECT '.self::FIELDS." FROM $table WHERE id > ? ORDER BY id LIMIT 100";
        while ($rows = $db->fetchAllAssociative($sql, [$cursor])) {
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                foreach (self::references($row) as $key => $_) {
                    yield $key => [(string) $row['museumplus_id'], trim($row['object_number'] ?? '')];
                }
            }
        }
    }

    private static function matchingRows(Connection $db, string $table, array $ids): iterable
    {
        $sql = 'SELECT '.self::FIELDS." FROM $table WHERE museumplus_id IN (?)";
        foreach (array_chunk($ids, 100) as $batch) {
            yield from $db->fetchAllAssociative($sql, [$batch], [ArrayParameterType::STRING]);
        }
    }

    private static function references(array $row): iterable
    {
        // The builder only renders authorised views. A PID in raw MuseumPlus XML alone has no claim.
        foreach (['oai_xml', 'oai_xml_native'] as $column) {
            $xml = $row[$column] ?? '';
            if (!str_contains($xml, 'datapid')) continue;
            $doc = new DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('Invalid Adlib XML during dataPID check.');
            $xpath = new DOMXPath($doc);
            foreach ($xpath->query('/record/Digital_reference[digital_reference.description="datapid"]/digital_reference') as $node) {
                // The Datahub fixes use the host and path, without the protocol.
                $key = preg_replace('~^https?://~i', '', trim($node->textContent));
                yield $key => [$column, $node->parentNode];
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\Record;
use App\Mapping\MuseumPlusExportParser;
use App\Mapping\MuseumPlusParsedRecord;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use DOMDocument;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class PublicationStatus
{
    public function __construct(
        private Connection $connection,
        private HttpClientInterface $http,
        private MuseumPlusExportParser $parser,
        private PublicationSelector $selector,
        private string $url,
        private string $username,
        private string $password,
        private int $timeout,
    ) {
    }

    /**
     * @param list<array{id:string, museum:string, objectNumber:string, dataPid:string}> $rows
     * @return list<array{id:string, status:string}>
     */
    public function check(string $set, array $rows): array
    {
        // The current OAI snapshot can only veto a removal. Absence proves nothing.
        $column = Record::PUBLICATION_COLUMNS[$set];
        $published = $this->connection->fetchAllAssociative(
            "SELECT museumplus_id, set_spec, object_number FROM records WHERE $column = 1 AND museumplus_id IN (?)",
            [array_column($rows, 'id')],
            [ArrayParameterType::STRING],
        );
        $pending = array_column($rows, null, 'id');
        $statuses = [];
        foreach ($published as $record) {
            $id = $record['museumplus_id'];
            $row = $pending[$id] ?? null;
            $statuses[$id] = $row && $record['set_spec'] === $row['museum'] && $record['object_number'] === $row['objectNumber']
                ? 'published' : 'unknown';
            unset($pending[$id]);
        }

        if ($pending) {
            foreach ($this->lookup(array_column($pending, 'id')) as $record) {
                $id = $record->museumplusId;
                if (!isset($pending[$id]) || isset($statuses[$id])) {
                    throw new RuntimeException('Unexpected or duplicate object in MuseumPlus batch.');
                }
                $statuses[$id] = $this->status($record, $pending[$id], $set);
            }
        }

        return array_map(static fn(array $row): array => [
            'id' => $row['id'],
            'status' => $statuses[$row['id']] ?? 'unknown',
        ], $rows);
    }

    /** @return list<MuseumPlusParsedRecord> */
    private function lookup(array $ids): array
    {
        if (!str_starts_with($this->url, 'https://')) {
            throw new RuntimeException('MuseumPlus requires HTTPS.');
        }
        $response = $this->http->request('POST', $this->url, [
            'auth_basic' => [$this->username, $this->password],
            'headers' => ['Accept' => 'application/octet-stream', 'Content-Type' => 'application/xml'],
            'body' => MuseumPlusSearch::xml($ids, count($ids), 0, MuseumPlusSearch::ID_FIELD_PATH),
            'timeout' => $this->timeout,
            'max_redirects' => 0,
        ]);
        if ($response->getStatusCode() !== 200) throw new RuntimeException('MuseumPlus lookup failed.');
        $xml = $response->getContent();
        if (stripos($xml, '<!DOCTYPE') !== false) throw new RuntimeException('Invalid MuseumPlus batch.');

        return $this->parser->parse($xml, strictBatch: true);
    }

    private function status(MuseumPlusParsedRecord $record, array $expected, string $set): string
    {
        $values = $record->values;
        if ($values->invalidFragments || $this->selector->museumProfile($values)?->value !== $expected['museum']
            || ($values->valuesByPath['Objectnummer::object_number'] ?? []) !== [$expected['objectNumber']]
            || count($values->valuesByPath['Naam_bewaarinstelling::institution.name'] ?? []) > 1
            || count($values->valuesByPath['__orgUnit'] ?? []) > 1) {
            return 'unknown';
        }
        $pids = [];
        $group = 'Persistente_uri::Digital_reference';
        foreach ($values->groupsByPath[$group] ?? [] as $reference) {
            $types = $reference[$group.'/digital_reference.description'] ?? [];
            if (!in_array('datapid', $types, true)) continue;
            if ($types !== ['datapid']) return 'unknown';
            array_push($pids, ...($reference[$group.'/digital_reference'] ?? []));
        }
        if ($pids !== [$expected['dataPid']]) return 'unknown';

        if (!$this->completeFlags($record)) return 'unknown';

        return in_array($set, $this->selector->select($values), true) ? 'published' : 'unpublished';
    }

    // The regular importer may ignore unknown values. A withdrawal needs a complete, recognised list.
    private function completeFlags(MuseumPlusParsedRecord $record): bool
    {
        $source = new DOMDocument();
        if (!$source->loadXML($record->museumplusXml, LIBXML_NONET)) return false;
        $object = $source->documentElement;
        foreach (['ID', 'priref', 'WebPublicationTxt'] as $name) {
            if ($object->getElementsByTagName($name)->length > 1) return false;
        }
        $field = $object->getElementsByTagName('WebPublicationTxt')->item(0);
        if (!$field || $field->parentNode !== $object || $field->childElementCount > 0) return false;
        $choices = new DOMDocument();
        if (!$choices->loadXML('<flags>'.$field->textContent.'</flags>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return false;
        }
        $flags = [];
        foreach ($choices->documentElement->childNodes as $node) {
            $flag = strtolower(trim($node->textContent));
            if ($node->nodeType === XML_TEXT_NODE && $flag === '') continue;
            if ($node->nodeName !== 'webpublication' || $node->childElementCount > 0
                || !in_array($flag, ['extranet', 'vkc datahub', 'europeana'], true)) return false;
            $flags[] = $flag;
        }
        $parsed = $record->values->valuesByPath['WebPublicationTxt::webpublication'] ?? [];
        return $flags && $flags === array_map(static fn(string $flag) => strtolower(trim($flag)), $parsed);
    }
}

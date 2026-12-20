<?php

declare(strict_types=1);

// Run with: php -n tests/import-resume.php
// No kernel/.env, database driver or real HTTP client. All settings are fake.

use App\Axiell\AxiellRecordMapper;
use App\Axiell\AxiellXmlRenderer;
use App\Command\ImportMuseumPlusRecordsCommand;
use App\Import\MuseumPlusRecordBuilder;
use App\Mapping\MuseumPlusExportParser;
use App\Mapping\XmlValueExtractor;
use App\Normalizer\CreatorNormalizer;
use App\Normalizer\DimensionNormalizer;
use App\Normalizer\LabelNormalizer;
use App\Tests\Support\MemoryImportConnection;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Support/MemoryImportConnection.php';
require __DIR__.'/Support/TemporaryRawArchive.php';

$testArchive = App\Tests\Support\temporaryRawArchive();

$_ENV = [
    'MUSEUMPLUS_EXPORT_URL' => 'https://museumplus.invalid/export',
    'MUSEUMPLUS_USERNAME' => 'fake-user',
    'MUSEUMPLUS_PASSWORD' => 'fake-password',
    'MUSEUMPLUS_WEBPUBLICATION_IDS' => '101',
    'MUSEUMPLUS_ORG_UNITS' => '',
    'MUSEUMPLUS_OAI_IDENTIFIER_PREFIX' => 'test:',
    'MUSEUMPLUS_DEFAULT_SET_SPEC' => 'test',
    'MUSEUMPLUS_TIMEOUT_SECONDS' => '1',
];

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function batch(array $ids): MockResponse
{
    return new MockResponse('<ObjectList>'.implode('', array_map(
        static fn (string $id): string => '<Object><ID>'.$id.'</ID></Object>',
        $ids,
    )).'</ObjectList>');
}

function database(): MemoryImportConnection
{
    $db = new MemoryImportConnection();
    $db->tables['records']['test:old'] = ['oai_identifier' => 'test:old', 'datestamp' => '2020-01-01 00:00:00'];

    return $db;
}

/** A fresh command and HTTP client simulate a new process using the saved database. */
function runImport(MemoryImportConnection $db, callable $factory, array $options = [], ?string $expectedError = null, ?App\Import\RawResponseArchive $archive = null, ?string &$display = null): array
{
    global $testArchive;
    $requests = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $factory): MockResponse {
        check($url === 'https://museumplus.invalid/export' && $method === 'POST', 'Only the fake export may be requested.');
        preg_match('/limit="(\d+)" offset="(\d+)"/', $options['body'], $match);
        $offset = (int) $match[2];
        $limit = (int) $match[1];
        $requests[] = [$offset, $limit];

        return $factory($offset, $limit, $options['body']);
    });
    $command = new ImportMuseumPlusRecordsCommand(
        $client,
        new MuseumPlusExportParser(new XmlValueExtractor()),
        new MuseumPlusRecordBuilder(
            new AxiellRecordMapper(new CreatorNormalizer(), new DimensionNormalizer(), new LabelNormalizer()),
            new AxiellXmlRenderer(new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'))),
        ),
        $db,
        $archive ?? $testArchive,
    );
    $tester = new CommandTester($command);
    $error = null;

    try {
        check($tester->execute($options, ['interactive' => false]) === 0, 'Command failed.');
    } catch (RuntimeException $exception) {
        $error = $exception;
    }

    if ($expectedError === null) {
        check($error === null, 'Unexpected error: '.($error?->getMessage() ?? ''));
    } else {
        check($error !== null && str_contains($error->getMessage(), $expectedError), 'Expected '.$expectedError.'; got '.($error?->getMessage() ?? 'success'));
    }

    $display = $tester->getDisplay();
    return $requests;
}

$db = database();
$pid = 'https://www.museabrugge.be/collection/work/data/OLD-1';
$object = '<MuseumTxt>&lt;institution.name&gt;Musea Brugge&lt;/institution.name&gt;</MuseumTxt>'
    .'<WebPublicationTxt>&lt;webpublication&gt;Extranet&lt;/webpublication&gt;</WebPublicationTxt>'
    .'<PIDsTxt>'.htmlspecialchars('<Digital_reference><digital_reference>'.$pid.'</digital_reference><digital_reference.description>datapid</digital_reference.description></Digital_reference>', ENT_XML1).'</PIDsTxt>';
$first = '<Object><ID>1</ID><NumberTxt>&lt;object_number&gt;OLD-1&lt;/object_number&gt;</NumberTxt>'.$object.'</Object>';
$second = '<Object><ID>2</ID>'.$object.'</Object>';
$firstVkc = str_replace('Extranet', 'VKC datahub', $first);
$both = 'Extranet&lt;/webpublication&gt;&lt;webpublication&gt;VKC datahub';
$secondBoth = str_replace('Extranet', $both, $second);
$unpublished = str_replace('Extranet', 'Europeana', $first);
foreach ([
    // Source records, expected museum owner, expected VKC owner.
    'inventory match' => [$firstVkc.$secondBoth, null, 1],
    'disjoint views' => [$firstVkc.$second, null, 1],
    'museum only' => [$first.$secondBoth, 1, null],
    'neither view' => [$unpublished.$secondBoth, 2, 2],
    'return after withdrawal' => [$firstVkc.$secondBoth, 2, 2],
    'previous owner absent' => [$first, 1, null],
    'previous owner returns' => [$secondBoth.$firstVkc, null, 1],
] as $scenario => [$objects, $museumOwner, $vkcOwner]) {
    $requests = runImport($db, static fn () => new MockResponse('<ObjectList>'.$objects.'</ObjectList>'), display: $display);
    check(count($requests) === 1, 'Unexpected additional MuseumPlus lookup for '.$scenario);
    foreach (['oai_xml_native' => $museumOwner, 'oai_xml' => $vkcOwner] as $column => $owner) {
        $ids = [];
        foreach ($db->tables['records'] as $row) {
            if (str_contains($row[$column] ?? '', $pid)) $ids[] = (int) $row['museumplus_id'];
        }
        check($ids === ($owner === null ? [] : [$owner]), 'Wrong dataPID owner in '.$column.' for '.$scenario);
    }
}
check(str_contains($display, 'Shared dataPID'), 'Import did not report the shared dataPID.');
echo "PASS: one dataPID owner across museum and VKC, automatic transfer after full withdrawal, no extra requests\n";

function noFetch(): MockResponse
{
    throw new LogicException('No HTTP request should be made.');
}

function interruptedImport(): MemoryImportConnection
{
    $db = database();
    runImport($db, static fn (int $offset): MockResponse => $offset === 0 ? batch(['1', '2']) : new MockResponse('Unauthorized', ['http_code' => 401]), ['--batch-size' => '2'], 'HTTP 401');

    return $db;
}

$db = database();
runImport($db, static fn (int $offset): MockResponse => $offset === 0 ? batch(['1', '2']) : new MockResponse('Bad gateway', ['http_code' => 502]), ['--batch-size' => '2'], 'after 4 attempts');
check(array_keys($db->tables['records']) === ['test:old'], 'Failed import replaced published records.');
check(count($db->tables['records_import']) === 2 && $db->tables['museumplus_import_state'][1]['next_offset'] === 2, 'First committed batch was lost.');
check(!$db->locked, 'Lock was not released on failure.');
$saved = $db->tables;
$requests = runImport($db, static fn (): MockResponse => new MockResponse('Offline', ['http_code' => 503]), ['--resume' => true, '--batch-size' => '2'], 'after 4 attempts');
check($db->tables === $saved && $requests === array_fill(0, 4, [2, 2]), 'Extended outage changed progress or refetched offset zero.');
$requests = runImport($db, static fn (): MockResponse => batch(['3', '4']), ['--batch-size' => '3']);
check($requests === [[2, 3]], 'Automatic resume or batch size change used the wrong offset.');
check(array_keys($db->tables['records']) === ['test:1', 'test:2', 'test:3', 'test:4'], 'Resumed result has missing or duplicate records.');
check(count(array_unique(array_column($db->tables['records'], 'datestamp'))) === 1, 'Resume changed the import datestamp.');
check($db->tables['museumplus_import_state'][1]['status'] === 'completed', 'Publication was not recorded.');
check(runImport($db, noFetch(...), ['--resume' => true]) === [] && $db->renames === 1, 'Completed import was swapped a second time.');
fwrite(STDOUT, "PASS: repeated outage, automatic resume, changed batch size and completed resume\n");

$db = interruptedImport();
$saved = $db->tables;
$db->failCheckpoint = true;
runImport($db, static fn (): MockResponse => batch(['3']), ['--resume' => true], 'checkpoint failure');
check($db->tables === $saved, 'Records were committed without their checkpoint.');
$db->failCheckpoint = false;
check(runImport($db, static fn (): MockResponse => batch(['3']), ['--resume' => true]) === [[2, 1000]], 'Failed batch was skipped.');
fwrite(STDOUT, "PASS: checkpoint failure rolls back records and replays only the failed batch\n");

$db = database();
$db->failInsertId = '2';
runImport($db, static fn (): MockResponse => batch(['1', '2']), ['--batch-size' => '2'], 'record insert failure');
check($db->tables['records_import'] === [] && $db->tables['museumplus_import_state'][1]['next_offset'] === 0, 'Half a batch survived rollback.');
$db->failInsertId = null;
runImport($db, static fn (): MockResponse => batch(['1', '2']), ['--resume' => true]);
check(count($db->tables['records']) === 2, 'Insert failure could not be resumed.');
fwrite(STDOUT, "PASS: failure halfway through saving a batch is atomic\n");

$db = interruptedImport();
$saved = $db->tables;
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '202';
runImport($db, noFetch(...), ['--resume' => true], 'settings changed');
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '101';
runImport($db, static fn (): MockResponse => new MockResponse('<html><body>Offline</body></html>'), ['--resume' => true], 'Expected an ObjectList');
runImport($db, static fn (): MockResponse => new MockResponse('<ObjectList><Object>'), ['--resume' => true], 'Could not parse');
check($db->tables === $saved, 'Bad configuration or invalid XML changed saved data.');
unset($db->tables['records_import']['test:2']);
runImport($db, noFetch(...), ['--resume' => true], 'does not match');
fwrite(STDOUT, "PASS: changed filter, error pages, broken XML and mismatched staging are rejected\n");

$db = interruptedImport();
$legacyHash = hash('sha256', json_encode(['https://museumplus.invalid/export', 'test.field', 'test-value', 'test:', 'test'], JSON_THROW_ON_ERROR));
check($db->tables['museumplus_import_state'][1]['source_hash'] !== $legacyHash, 'Old mapping checkpoint was accepted by the new profiles.');
$newState = $db->tables;
$db->tables['museumplus_import_state'][1]['source_hash'] = $legacyHash;
runImport($db, noFetch(...), ['--resume' => true], 'settings changed');
check($db->tables['museumplus_import_state'][1]['source_hash'] === $legacyHash, 'Refusal modified the old checkpoint.');
$db->tables = $newState;
$saved = $db->tables;
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '101,202';
runImport($db, noFetch(...), ['--resume' => true], 'settings changed');
check($db->tables === $saved, 'Adding a publication flag changed the old checkpoint.');

$db = interruptedImport();
$saved = $db->tables;
foreach (['101', '101,303', '202'] as $changedSelection) {
    $_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = $changedSelection;
    runImport($db, noFetch(...), ['--resume' => true], 'settings changed');
    check($db->tables === $saved, 'Changing the publication filter changed saved data.');
}
foreach ([', ,', '101,Extranet', '0', '101,"/><or>'] as $invalid) {
    $_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = $invalid;
    runImport($db, noFetch(...), ['--restart' => true], 'MUSEUMPLUS_WEBPUBLICATION_IDS');
    check($db->tables === $saved, 'Invalid publication IDs modified the checkpoint or staging.');
}
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = "\n202\r\n  101, 202\n";
// A nonempty publication selection takes precedence over the organisation codes.
$_ENV['MUSEUMPLUS_ORG_UNITS'] = 'org_1_TestMuseum';
$_ENV['MUSEUMPLUS_SEARCH_FIELD_PATH'] = 'ObjCategoryVoc';
$_ENV['MUSEUMPLUS_SEARCH_OPERAND'] = '999';
$requests = runImport($db, static function (int $offset, int $limit, string $body): MockResponse {
    check(str_contains($body, '<expert><or><equalsField fieldPath="ObjWebPublicationGrp.WebPublicationVoc" operand="101"/><equalsField fieldPath="ObjWebPublicationGrp.WebPublicationVoc" operand="202"/></or></expert>'), 'The import did not OR the publication flags.');
    check(!str_contains($body, '__orgUnit') && !str_contains($body, 'ObjCategoryVoc'), 'Old filters restricted the new publication selection.');

    return batch(['3']);
}, ['--resume' => true]);
check($requests === [[2, 1000]], 'Reordering or repeating publication IDs prevented a safe resume.');
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '101';
$_ENV['MUSEUMPLUS_ORG_UNITS'] = '';
unset($_ENV['MUSEUMPLUS_SEARCH_FIELD_PATH'], $_ENV['MUSEUMPLUS_SEARCH_OPERAND']);
fwrite(STDOUT, "PASS: publication OR filter reaches the export and takes precedence; changed selections block resume; invalid IDs preserve staging\n");

$db = interruptedImport();
$saved = $db->tables;
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '';
foreach (['', '101', 'org_1_Test,"/><or>'] as $invalid) {
    $_ENV['MUSEUMPLUS_ORG_UNITS'] = $invalid;
    runImport($db, noFetch(...), ['--restart' => true], 'MUSEUMPLUS_ORG_UNITS');
    check($db->tables === $saved, 'Invalid organisation codes modified saved data.');
}
$_ENV['MUSEUMPLUS_ORG_UNITS'] = "org_2_Test\norg_1_Test, org_2_Test";
runImport($db, noFetch(...), ['--resume' => true], 'settings changed');
check($db->tables === $saved, 'Changing filter type modified saved data on resume.');
$requests = runImport($db, static function (int $offset, int $limit, string $body): MockResponse {
    check(str_contains($body, '<expert><or><equalsField fieldPath="__orgUnit" operand="org_1_Test"/><equalsField fieldPath="__orgUnit" operand="org_2_Test"/></or></expert>'), 'The import did not OR the organisation codes.');

    return batch(['3']);
});
check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:3'], 'Switching to organisations did not start a fresh import.');
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '101';
$_ENV['MUSEUMPLUS_ORG_UNITS'] = '';
fwrite(STDOUT, "PASS: organisation fallback reaches the export and resets an incompatible checkpoint\n");

foreach (['filter', 'mapping'] as $change) {
    foreach (['fetching', 'ready', 'completed'] as $status) {
        $db = interruptedImport();
        if ($status === 'completed') {
            runImport($db, static fn (): MockResponse => batch(['3']), ['--resume' => true]);
        } else {
            $db->tables['museumplus_import_state'][1]['status'] = $status;
        }
        if ($change === 'filter') {
            $_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '202';
        } else {
            $db->tables['museumplus_import_state'][1]['source_hash'] = 'previous-mapping-version';
        }
        $saved = $db->tables;
        $scans = $db->importScans;
        $truncates = $db->importTruncates;
        $renames = $db->renames;
        runImport($db, noFetch(...), ['--resume' => true], 'settings changed');
        check($db->tables === $saved && !$db->locked, 'Strict resume changed incompatible '.$status.' progress.');
        $requests = runImport($db, static function () use ($db, $saved, $scans, $truncates): MockResponse {
            check($db->importScans === $scans && $db->importTruncates === $truncates + 1, 'Automatic restart scanned incompatible staging or did not clear it.');
            check($db->tables['records_import'] === [] && $db->tables['museumplus_import_state'][1]['next_offset'] === 0, 'Automatic restart reused incompatible records or skipped source positions.');
            check($db->tables['records'] === $saved['records'], 'Automatic restart changed published records before fetching.');
            return batch(['9']);
        }, display: $display);
        check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:9'], 'Changed '.$change.' did not publish a complete fresh import.');
        check($db->renames === $renames + 1 && $db->tables['museumplus_import_state'][1]['status'] === 'completed', 'Automatic restart did not publish exactly once.');
        if ($status !== 'completed') {
            check(str_contains($display, 'Restarting automatically from offset 0'), 'Automatic restart reason was not logged.');
        }
        $_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '101';
    }
}
fwrite(STDOUT, "PASS: default cron runs restart changed filters/mappings from zero; strict resume preserves incompatible progress\n");

foreach (['missing checkpoint', 'mismatched staging'] as $problem) {
    $db = interruptedImport();
    if ($problem === 'missing checkpoint') {
        $db->tables['museumplus_import_state'] = [];
    } else {
        unset($db->tables['records_import']['test:2']);
    }
    $requests = runImport($db, static function () use ($db): MockResponse {
        check($db->tables['records_import'] === [] && array_keys($db->tables['records']) === ['test:old'], 'Repair reused partial records or cleared published data.');
        return batch(['9']);
    }, display: $display);
    check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:9'], 'Default run did not recover from '.$problem.'.');
    check(str_contains($display, 'Restarting automatically from offset 0'), 'Repair of '.$problem.' was not logged.');
}
fwrite(STDOUT, "PASS: default runs recover missing checkpoints and mismatched staging with a fresh full import\n");

$db = interruptedImport();
$db->tables['museumplus_import_state'][1]['status'] = 'unknown';
$saved = $db->tables;
runImport($db, noFetch(...), [], 'Unknown import checkpoint status');
check($db->tables === $saved && !$db->locked, 'Unknown checkpoint status was changed or published.');
fwrite(STDOUT, "PASS: unknown checkpoint statuses still stop without modifying data\n");

$db = database();
$newExport = file_get_contents(__DIR__.'/fixtures/museumplus-priref.xml');
$requests = runImport($db, static fn (): MockResponse => new MockResponse($newExport));
check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:25001583'], 'The new export was skipped instead of stored.');
$row = $db->tables['records']['test:25001583'];
check($row['object_number'] === 'BL-2021-002' && $row['set_spec'] === 'musea_brugge' && str_contains($row['museumplus_xml'], 'Heilige Martinus'), 'The new export lost source metadata.');
check($row['publish_brugge'] === 0 && $row['publish_vkc'] === 0 && $row['oai_xml'] === '' && $row['oai_xml_native'] === null, 'The unflagged export was published.');
check($testArchive->read($row['raw_response_id']) === $newExport, 'Unpublished response bytes were lost.');
check($db->tables['museumplus_import_state'][1]['stored'] === 1 && $db->tables['museumplus_import_state'][1]['skipped'] === 0, 'The new export advanced as skipped.');
fwrite(STDOUT, "PASS: the unflagged priref export is stored byte-exactly without OAI metadata\n");

foreach ([
    '<Object><UnknownId>123</UnknownId><CreatorTxt>Test</CreatorTxt></Object>' => 'without an ID or priref',
    '<Object><ID>123</ID><priref>456</priref></Object>' => 'conflicting ID and priref',
] as $object => $message) {
    $db = interruptedImport();
    $saved = $db->tables;
    $requests = runImport($db, static fn (): MockResponse => new MockResponse('<ObjectList>'.$object.'</ObjectList>'), ['--resume' => true], $message);
    check($requests === [[2, 1000]] && $db->tables === $saved && !$db->locked && $db->renames === 0, 'An identity format error advanced, retried, skipped, published or changed stored data.');
}
fwrite(STDOUT, "PASS: identity format failures leave the checkpoint and both record tables unchanged\n");

$db = database();
$requests = runImport($db, static fn (int $offset): MockResponse => match ($offset) {
    0 => new MockResponse('<ObjectList><Object><priref>123</priref><TitleTxt_nl>unfinished'),
    1 => new MockResponse($newExport),
    default => batch([]),
}, ['--batch-size' => '1']);
check($requests === [[0, 1], [1, 1], [2, 1]] && array_keys($db->tables['records']) === ['test:25001583'], 'A truncated priref export broke isolation or lost the next record.');
check($db->tables['museumplus_import_errors'][1]['museumplus_id'] === '123', 'A truncated priref export was logged without its identifier.');
fwrite(STDOUT, "PASS: truncated priref exports retain existing isolation and error logging\n");

$db = interruptedImport();
$db->tables['museumplus_import_state'][1]['next_offset'] = 394000;
$db->tables['museumplus_import_state'][1]['skipped'] = 393998;
$saved = $db->tables;
$truncatedXml = '<ObjectList><Object><ID>discarded</ID></Object><Object><ID>3</ID><Tentoonstelling>';
$requests = runImport($db, static fn (): MockResponse => new MockResponse($truncatedXml), ['--resume' => true], 'Could not parse');
check($requests === [[394000, 1000]] && $db->tables === $saved, 'Unidentifiable truncated XML was retried, changed the checkpoint or stored partial records.');
check(!$db->locked && $db->renames === 0, 'Truncated XML left a lock or published incomplete data.');
$requests = runImport($db, static function () use ($db, $saved): MockResponse {
    check($db->tables === $saved, 'A partial XML document was stored before resuming.');

    return batch(['3']);
}, ['--resume' => true]);
check($requests === [[394000, 1000]], 'Resume refetched earlier batches or skipped the failed offset.');
check(array_keys($db->tables['records']) === ['test:1', 'test:2', 'test:3'], 'Recovered batch contains discarded partial records.');
check($db->tables['museumplus_import_state'][1]['next_offset'] === 394001 && $db->renames === 1, 'Recovered batch advanced or published incorrectly.');
fwrite(STDOUT, "PASS: unidentifiable truncated XML stops immediately and resumes without partial records\n");

$db = interruptedImport();
$db->tables['museumplus_import_state'] = [];
$saved = $db->tables;
runImport($db, noFetch(...), ['--resume' => true], 'No saved checkpoint');
check($db->tables === $saved, 'Legacy staging data was discarded.');
fwrite(STDOUT, "PASS: strict resume preserves unversioned legacy staging before any request\n");

$db = interruptedImport();
$scans = $db->importScans;
$truncates = $db->importTruncates;
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '303';
$requests = runImport($db, static function () use ($db, $scans, $truncates): MockResponse {
    check($db->importScans === $scans, 'Restart scanned the old staging table before discarding it.');
    check($db->importTruncates === $truncates + 1 && $db->tables['records_import'] === [], 'Restart did not truncate staging before fetching.');
    check($db->tables['museumplus_import_state'][1]['status'] === 'fetching' && $db->tables['museumplus_import_state'][1]['next_offset'] === 0, 'Restart did not finish resetting before fetching.');
    check(array_keys($db->tables['records']) === ['test:old'], 'Restart cleared published records before the new import finished.');

    return batch(['9']);
}, ['--restart' => true]);
$_ENV['MUSEUMPLUS_WEBPUBLICATION_IDS'] = '101';
check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:9'], 'Explicit restart did not reset the staging import.');
fwrite(STDOUT, "PASS: explicit restart truncates without scanning, accepts a changed source and starts from zero\n");

$db = interruptedImport();
$saved = $db->tables;
$truncates = $db->importTruncates;
$db->failStateInsert = true;
runImport($db, noFetch(...), ['--restart' => true], 'checkpoint insert failure');
check($db->tables === $saved && $db->importTruncates === $truncates && !$db->locked, 'A failed reset marker changed data or left a lock.');
$db->failStateInsert = false;
check(runImport($db, static fn (): MockResponse => batch(['3']), ['--resume' => true]) === [[2, 1000]], 'A failed reset marker made the original checkpoint unusable.');
fwrite(STDOUT, "PASS: failure saving the reset marker preserves the original import\n");

foreach (['before', 'after', 'checkpoint'] as $failurePoint) {
    $db = interruptedImport();
    $staging = $db->tables['records_import'];
    $published = $db->tables['records'];
    $db->failTruncate = $failurePoint === 'checkpoint' ? null : $failurePoint;
    $db->failCheckpoint = $failurePoint === 'checkpoint';
    runImport($db, noFetch(...), ['--restart' => true], $failurePoint === 'checkpoint' ? 'checkpoint failure' : $failurePoint.' truncate');
    check($db->tables['records_import'] === ($failurePoint === 'before' ? $staging : []), 'Truncate failure had unexpected staging contents.');
    check($db->tables['museumplus_import_state'][1]['status'] === 'resetting' && $db->tables['records'] === $published && !$db->locked, 'An interrupted reset left a usable checkpoint or changed published records.');

    $saved = $db->tables;
    runImport($db, noFetch(...), ['--resume' => true], 'Import reset was interrupted');
    check($db->tables === $saved && $db->renames === 0, 'Strict resume changed an interrupted reset or published an incomplete import.');

    $db->failTruncate = null;
    $db->failCheckpoint = false;
    $requests = runImport($db, static function () use ($db, $published): MockResponse {
        check($db->tables['records_import'] === [] && $db->tables['records'] === $published, 'Automatic reset recovery reused staging or changed published data.');
        return batch(['9']);
    }, display: $display);
    check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:9'], 'Restart could not recover an interrupted reset.');
    check(str_contains($display, 'Import reset was interrupted.'), 'Automatic reset recovery was not logged.');
}
fwrite(STDOUT, "PASS: default runs recover reset failures before/after truncate and before fetching; strict resume refuses\n");

$db = database();
runImport($db, static fn (int $offset): MockResponse => $offset === 0 ? batch(['1', '']) : new MockResponse('Unauthorized', ['http_code' => 401]), ['--batch-size' => '2'], 'HTTP 401');
check(count($db->tables['records_import']) === 1 && $db->tables['museumplus_import_state'][1]['next_offset'] === 2, 'Offset was derived from stored row count instead of fetched records.');
runImport($db, static fn (): MockResponse => batch([]), ['--resume' => true]);
check(count($db->tables['records']) === 1, 'Empty last page prevented publishing an earlier batch.');
fwrite(STDOUT, "PASS: skipped records advance the offset and an empty final page publishes saved batches\n");

$db = database();
runImport($db, static fn (): MockResponse => batch([]), [], 'zero records');
check(array_keys($db->tables['records']) === ['test:old'], 'Empty import replaced published records.');
runImport($db, noFetch(...), ['--resume' => true], 'zero records');
check(array_keys($db->tables['records']) === ['test:old'], 'Empty import replaced published records.');
$requests = runImport($db, static fn (): MockResponse => batch(['9']), display: $display);
check($requests === [[0, 1000]] && array_keys($db->tables['records']) === ['test:9'], 'A previous empty import blocked the next default run.');
check(str_contains($display, 'Previous import returned zero records.'), 'Retry of an empty import was not logged.');
fwrite(STDOUT, "PASS: empty imports never replace published data and the next default run fetches afresh\n");

foreach (['before', 'after'] as $failurePoint) {
    $db = database();
    $db->failRename = $failurePoint;
    runImport($db, static fn (): MockResponse => batch(['1']), [], $failurePoint === 'before' ? 'before atomic rename' : 'after atomic rename');
    check($db->tables['museumplus_import_state'][1]['status'] === ($failurePoint === 'before' ? 'ready' : 'completed'), 'Publication status was inconsistent.');
    $db->failRename = null;
    runImport($db, noFetch(...), ['--resume' => true]);
    check($db->renames === 1 && array_keys($db->tables['records']) === ['test:1'], 'Resume published twice or lost the new records.');
    runImport($db, static fn (): MockResponse => batch(['2']));
    check($db->renames === 2 && array_keys($db->tables['records']) === ['test:2'], 'A new import after completion failed.');
}
fwrite(STDOUT, "PASS: interruption before or after publication cannot swap records back\n");

$db = interruptedImport();
runImport($db, noFetch(...), ['--resume' => true, '--restart' => true], 'cannot');
$db->locked = true;
runImport($db, noFetch(...), ['--resume' => true], 'already running');
echo "PASS: incompatible options and concurrent import protection\n";

function brokenObject(int $id): string
{
    return '<ObjectList><Object><ID>'.$id.'</ID><Tentoonstelling>unfinished';
}

/** Simulate an export that truncates when it reaches a run of broken objects. */
function damagedExport(int $end, int $brokenOffset, int $brokenCount = 1): Closure
{
    return static function (int $offset, int $limit) use ($end, $brokenOffset, $brokenCount): MockResponse {
        $xml = '<ObjectList>';
        for ($position = $offset; $position < min($end, $offset + $limit); ++$position) {
            $xml .= '<Object><ID>'.($position + 1).'</ID>';
            if ($position >= $brokenOffset && $position < $brokenOffset + $brokenCount) {
                return new MockResponse($xml.'<Tentoonstelling>unfinished');
            }
            $xml .= '</Object>';
        }

        return new MockResponse($xml.'</ObjectList>');
    };
}

$db = interruptedImport();
$db->tables['museumplus_import_state'][1]['next_offset'] = 394800;
$requests = runImport($db, damagedExport(394812, 394807), ['--resume' => true, '--batch-size' => '8']);
check($requests === [
    [394800, 8], [394800, 4], [394804, 4], [394804, 2], [394806, 2], [394806, 1],
    [394807, 1], [394808, 1], [394809, 2], [394811, 4],
], 'Isolation did not halve at the same offset, probe the next object or gradually grow the batch size.');
check(count($db->tables['records']) === 13 && !isset($db->tables['records']['test:394808']), 'Isolation lost valid records or imported the broken object.');
check(isset($db->tables['records']['test:1'], $db->tables['records']['test:394812']), 'Earlier staging data or the final object was lost.');
$state = $db->tables['museumplus_import_state'][1];
check($state['next_offset'] === 394812 && $state['skipped'] === 1 && $state['status'] === 'completed', 'Automatic skip checkpoint/count was incorrect.');
$log = $db->tables['museumplus_import_errors'][1];
check($log['source_offset'] === 394807 && $log['museumplus_id'] === '394808' && $log['response_body'] === brokenObject(394808), 'Error log lost the exact offset, ID or raw bytes.');
check($log['source_hash'] === $state['source_hash'] && $log['import_datestamp'] === $state['datestamp'] && str_contains($log['error_message'], 'Could not parse MuseumPlus response'), 'Error log lacks import context or the error.');
runImport($db, static fn (): MockResponse => batch(['99']), ['--restart' => true]);
check($db->tables['museumplus_import_errors'][1] === $log, 'Publishing or restarting erased the error evidence.');
fwrite(STDOUT, "PASS: halving isolates one object, logs it, preserves all other records and restores batch size\n");

$db = database();
$attempt = 0;
$requests = runImport($db, static function (int $offset, int $limit) use (&$attempt): MockResponse {
    if (++$attempt === 1) {
        return new MockResponse(brokenObject(1));
    }

    return damagedExport(6, -1)($offset, $limit);
}, ['--batch-size' => '5']);
check($requests === [[0, 5], [0, 2], [2, 2], [4, 1], [5, 5]], 'Odd-sized recovery interval skipped a position or failed to restore the original size.');
check(count($db->tables['records']) === 6 && $db->tables['museumplus_import_errors'] === [], 'Transient batch truncation skipped or logged a healthy record.');
fwrite(STDOUT, "PASS: valid smaller batches recover without skipping, including odd batch sizes\n");

$db = database();
$requests = runImport($db, static fn (int $offset, int $limit): MockResponse => $limit === 1000
    ? new MockResponse('')
    : batch(['1', '2']), display: $display);
check($requests === [[0, 1000], [0, 500]], 'An empty HTTP 200 must reduce the limit at offset zero.');
check(str_contains($display, 'Empty HTTP 200') && array_keys($db->tables['records']) === ['test:1', 'test:2'], 'Empty response recovery was silent or lost records.');

$db = interruptedImport();
$saved = $db->tables;
$requests = runImport($db, static fn (): MockResponse => new MockResponse(" \r\n"), ['--resume' => true], '3 bytes');
check($requests === [[2, 1000], [2, 500], [2, 250], [2, 125]], 'Repeated blank responses did not stop after three reductions at the same offset.');
check($db->tables === $saved && !$db->locked, 'Blank responses changed the checkpoint, skipped a record or published a partial import.');
$requests = runImport($db, static fn (): MockResponse => batch(['3']), ['--resume' => true, '--batch-size' => '100']);
check($requests === [[2, 100]] && array_keys($db->tables['records']) === ['test:1', 'test:2', 'test:3'], 'Resume after an empty response lost progress.');
fwrite(STDOUT, "PASS: empty HTTP 200 responses reduce the limit without skipping, publishing early or losing progress\n");

$db = database();
$requests = runImport($db, static fn (int $offset): MockResponse => match ($offset) {
    0 => new MockResponse(brokenObject(1)),
    1 => batch(['2']),
    default => batch([]),
}, ['--batch-size' => '1']);
check($requests === [[0, 1], [1, 1], [2, 1]], 'Invalid singleton was retried instead of skipped immediately.');
check(array_keys($db->tables['records']) === ['test:2'] && $db->tables['museumplus_import_errors'][1]['response_body'] === brokenObject(1), 'Immediate skip failed to log the object or import its successor.');
fwrite(STDOUT, "PASS: the first invalid singleton response is logged and skipped without retries\n");

foreach (['failErrorLog' => 'error log failure', 'failCheckpoint' => 'checkpoint failure'] as $flag => $message) {
    $db = interruptedImport();
    $saved = $db->tables;
    $db->$flag = true;
    runImport($db, static fn (): MockResponse => new MockResponse(brokenObject(3)), ['--resume' => true, '--batch-size' => '1'], $message);
    check($db->tables === $saved && !$db->locked, 'Failed log/checkpoint write did not roll back the complete skip.');
}
fwrite(STDOUT, "PASS: error evidence and automatic skip checkpoint commit atomically\n");

$db = interruptedImport();
runImport($db, static fn (int $offset): MockResponse => $offset === 2 ? new MockResponse(brokenObject(3)) : new MockResponse('Unauthorized', ['http_code' => 401]), ['--resume' => true, '--batch-size' => '1'], 'HTTP 401');
check($db->tables['museumplus_import_state'][1]['next_offset'] === 3 && count($db->tables['museumplus_import_errors']) === 1, 'Automatic skip was lost after a later failure.');
$requests = runImport($db, damagedExport(4, -1), ['--resume' => true]);
check($requests === [[3, 1], [4, 2]] && count($db->tables['museumplus_import_errors']) === 1, 'Resume did not probe the next position or double-logged the skipped object.');
fwrite(STDOUT, "PASS: automatic skip survives interruption and resume never replays it\n");

foreach (['HTML', 'empty', 'multiple objects'] as $failure) {
    $db = interruptedImport();
    $saved = $db->tables;
    $requests = runImport($db, static function () use ($failure): MockResponse {
        return match ($failure) {
            'HTML' => new MockResponse('<html><body>Service unavailable</body></html>'),
            'empty' => new MockResponse(''),
            'multiple objects' => new MockResponse('<ObjectList><Object><ID>3</ID></Object><Object><ID>4</ID><Broken>'),
        };
    }, ['--resume' => true, '--batch-size' => '1'], 'invalid response at offset 2');
    check($db->tables === $saved && $requests === [[2, 1]], $failure.': uncertain failure skipped a record or retried.');
}
fwrite(STDOUT, "PASS: error pages, empty responses and ignored limits stop immediately without skipping\n");

foreach (['HTTP', 'transport'] as $failure) {
    $db = interruptedImport();
    $attempt = 0;
    $requests = runImport($db, static function (int $offset) use ($failure, &$attempt): MockResponse {
        if (++$attempt === 1) {
            if ($failure === 'transport') {
                throw new Symfony\Component\HttpClient\Exception\TransportException('Simulated interruption');
            }

            return new MockResponse('Unavailable', ['http_code' => 503]);
        }

        return match ($offset) {
            2 => new MockResponse(brokenObject(3)),
            3 => batch(['4']),
            default => batch([]),
        };
    }, ['--resume' => true, '--batch-size' => '1']);
    check($requests === [[2, 1], [2, 1], [3, 1], [4, 1]], 'Retry must apply to '.$failure.' failures only, not the following XML error.');
    check(array_keys($db->tables['records']) === ['test:1', 'test:2', 'test:4'] && count($db->tables['museumplus_import_errors']) === 1, 'Mixed failure skipped the wrong record or lost its log.');
}
fwrite(STDOUT, "PASS: transport and HTTP retries remain, followed by an immediate skip on invalid XML\n");

$db = interruptedImport();
$requests = runImport($db, damagedExport(30, 2, 8), ['--resume' => true, '--batch-size' => '8']);
check($requests === [
    [2, 8], [2, 4], [2, 2], [2, 1], [3, 1], [4, 1], [5, 1], [6, 1], [7, 1], [8, 1], [9, 1],
    [10, 1], [11, 2], [13, 4], [17, 8], [25, 8],
], 'Consecutive errors repeated the halving sequence or recovery did not grow up to the configured size.');
check(array_column($db->tables['museumplus_import_errors'], 'source_offset') === range(2, 9), 'Every broken position must be logged exactly once.');
check(count($db->tables['records']) === 22 && $db->tables['museumplus_import_state'][1]['next_offset'] === 30 && $db->tables['museumplus_import_state'][1]['skipped'] === 8, 'Consecutive skips lost good records or advanced incorrectly.');
fwrite(STDOUT, "PASS: long runs of invalid objects use one request each, then recover with growing batches\n");

$db = interruptedImport();
$requests = runImport($db, static fn (int $offset, int $limit): MockResponse => $offset === 6
    ? new MockResponse('Unauthorized', ['http_code' => 401])
    : damagedExport(30, 2, 8)($offset, $limit), ['--resume' => true, '--batch-size' => '8'], 'HTTP 401');
check($db->tables['museumplus_import_state'][1]['next_offset'] === 6 && $db->tables['museumplus_import_state'][1]['consecutive_invalid'] === 4, 'Interrupted streak lost its checkpoint.');
$requests = runImport($db, damagedExport(30, 2, 8), ['--resume' => true]);
check($requests === [[6, 1], [7, 1], [8, 1], [9, 1], [10, 1], [11, 2], [13, 4], [17, 8], [25, 16]], 'Resuming a broken streak restarted at the full batch size.');
check(array_column($db->tables['museumplus_import_errors'], 'source_offset') === range(2, 9) && $db->tables['museumplus_import_state'][1]['consecutive_invalid'] === 0, 'Resume duplicated error logs or did not reset the streak on valid data.');
fwrite(STDOUT, "PASS: resume remembers consecutive invalid objects and continues with single-record requests\n");

$db = database();
$requests = runImport($db, damagedExport(16, 0), ['--batch-size' => '5']);
check($requests === [[0, 5], [0, 2], [0, 1], [1, 1], [2, 2], [4, 4], [8, 5], [13, 5]], 'Recovery growth exceeded an odd configured batch size or skipped positions.');
check(count($db->tables['records']) === 15, 'Recovery to an odd batch size lost records.');
fwrite(STDOUT, "PASS: gradual recovery is capped at the configured batch size, including odd sizes\n");

// The former Axiell number of S-40 can now be an unrelated MuseumPlus ID.
$known = '<Object><priref>26245498</priref>'
    .'<MuseumTxt>&lt;institution.name>Museum voor Schone Kunsten Gent&lt;/institution.name></MuseumTxt>'
    .'<WebPublicationTxt>&lt;webpublication>Extranet&lt;/webpublication>&lt;webpublication>VKC datahub&lt;/webpublication></WebPublicationTxt>'
    .'<NumberTxt>&lt;object_number>S-40&lt;/object_number></NumberTxt></Object>';
$db = database();
runImport($db, static fn (): MockResponse => new MockResponse('<ObjectList>'.$known.'<Object><priref>310000001</priref></Object></ObjectList>'));
$row = $db->tables['records']['test:26245498'];
check($row['axiell_priref'] === '26245498' && $row['publish_msk'] === 1 && $row['publish_vkc'] === 1, 'Full import lost the MuseumPlus ID or museum/VKC pair.');
check($db->tables['records']['test:310000001']['axiell_priref'] === '310000001', 'Unrelated MuseumPlus ID was remapped.');
foreach (['oai_xml', 'oai_xml_native'] as $column) {
    $xml = new DOMDocument(); $xml->loadXML($row[$column], LIBXML_NONET);
    check($xml->getElementsByTagName('priref')->item(0)?->textContent === '26245498', 'Imported profile changed the MuseumPlus ID.');
}
echo "PASS: full import uses MuseumPlus IDs in both views without legacy number collisions\n";

$db = database();
runImport($db, static fn (): MockResponse => batch(['123', '123']), [], 'Duplicate key');
check(array_keys($db->tables['records']) === ['test:old'] && $db->tables['records_import'] === [] && $db->tables['museumplus_import_state'][1]['next_offset'] === 0, 'Duplicate MuseumPlus ID replaced records or advanced the checkpoint.');

// The raw response is the byte-exact source; mapped Object XML is only a convenience copy.
$testArchive = App\Tests\Support\temporaryRawArchive();
$db = database();
$body = "<?xml version='1.0' encoding='UTF-8'?>\r\n<ObjectList>\r\n";
foreach (['Musea Brugge','Museum voor Schone Kunsten Gent','Mu.ZEE, Kunstmuseum aan zee'] as $i=>$museum) {
    $body .= '<Object><priref>'.(901 + $i).'</priref><MuseumTxt>&lt;institution.name>'.$museum.'&lt;/institution.name></MuseumTxt><WebPublicationTxt>&lt;webpublication>Extranet&lt;/webpublication>&lt;webpublication>VKC datahub&lt;/webpublication></WebPublicationTxt><TitleTxt_nl>&lt;Title>&lt;title>Één &amp; twee&lt;/title>&lt;/Title></TitleTxt_nl><Empty></Empty></Object>'."\r\n";
}
$body .= "</ObjectList>\r\n";
$beforeFiles = glob($testArchive->directory().'/*.xml');
runImport($db, static fn (): MockResponse => new MockResponse($body));
$ids = [];
foreach ([901,902,903] as $id) {
    $row = $db->tables['records']['test:'.$id];
    $ids[] = $row['raw_response_id'];
    check($testArchive->read($row['raw_response_id']) === $body, 'Import did not retain exact raw bytes.');
    check($row['publish_vkc'] === 1 && $row['oai_xml_native'] !== null, 'Raw capture lost a mapped view.');
    check(str_contains($row['oai_xml'], 'Één &amp; twee'), 'Escaping repair did not reach mapped output.');
}
check(count(array_unique($ids)) === 1 && count(glob($testArchive->directory().'/*.xml')) === count($beforeFiles) + 1, 'The response must be archived once and shared by its records.');
$metadata = json_decode(file_get_contents($testArchive->directory().'/'.$ids[0].'.json'), true, flags: JSON_THROW_ON_ERROR);
check($metadata['offset'] === 0 && $metadata['limit'] === 1000, 'Capture lost request position.');

// Mapping/database failure leaves the captured source available for diagnosis.
$db = database(); $db->failInsertId = '1';
$beforeFiles = glob($testArchive->directory().'/*.xml');
runImport($db, static fn (): MockResponse => batch(['1']), [], 'record insert failure');
$savedFiles = array_values(array_diff(glob($testArchive->directory().'/*.xml'), $beforeFiles));
check(count($savedFiles) === 1 && $db->tables['records_import'] === [], 'Rollback removed the raw response or kept derived rows.');
check($testArchive->read(pathinfo($savedFiles[0], PATHINFO_FILENAME)) === '<ObjectList><Object><ID>1</ID></Object></ObjectList>', 'Rollback changed raw bytes.');

// Failing to write the metadata must stop before parsing/storage/checkpoint advancement.
$archive = App\Tests\Support\temporaryRawArchive();
$db = interruptedImport(); $before = $db->tables;
runImport($db, static function () use ($archive): MockResponse {
    $xml = glob($archive->directory().'/*.xml')[0];
    file_put_contents(substr($xml, 0, -4).'.json', 'occupied');
    return batch(['1']);
}, ['--resume'=>true], 'Cannot save raw response metadata', $archive);
check($db->tables === $before && !$db->locked, 'Archive failure modified records or left the lock held.');
echo "PASS: one exact source per batch linked to all museum/VKC outputs; raw bytes survive rollback; archive failure blocks storage\n";

$db = interruptedImport();
$firstRaw = $db->tables['records_import']['test:1']['raw_response_id'];
$original = $testArchive->read($firstRaw);
runImport($db, static fn (): MockResponse => batch(['3']), ['--resume'=>true]);
check($db->tables['records']['test:1']['raw_response_id'] === $firstRaw && $testArchive->read($firstRaw) === $original, 'Resume or publication changed the earlier raw source.');
check($db->tables['records']['test:3']['raw_response_id'] !== $firstRaw, 'Resumed batch reused the earlier capture.');
runImport($db, static fn (): MockResponse => batch(['4']), ['--restart'=>true]);
check(!file_exists($testArchive->directory().'/'.$firstRaw.'.xml'), 'Successful restart retained the preceding import archive.');
check(count(glob($testArchive->directory().'/*.xml')) === 1, 'Successful restart kept more than the active raw dataset.');
echo "PASS: resume preserves raw links; successful replacement removes the preceding raw dataset\n";

$testArchive = App\Tests\Support\temporaryRawArchive();
$db = database();
runImport($db, static fn (): MockResponse => batch(['1']));
$oldRaw = $db->tables['records']['test:1']['raw_response_id'];
$oldBody = $testArchive->read($oldRaw);
runImport($db, static function (int $offset) use ($testArchive, $oldRaw, $oldBody): MockResponse {
    check($testArchive->read($oldRaw) === $oldBody, 'Starting a replacement removed the active source.');
    return $offset === 0 ? batch(['1','2']) : new MockResponse('denied', ['http_code'=>401]);
}, ['--batch-size'=>'2'], 'HTTP 401');
$pendingRaw = $db->tables['records_import']['test:1']['raw_response_id'];
$pendingBody = $testArchive->read($pendingRaw);
check($oldRaw !== $pendingRaw && $testArchive->read($oldRaw) === $oldBody, 'Failed replacement damaged active raw data.');
runImport($db, static function () use ($testArchive, $oldRaw, $oldBody, $pendingRaw, $pendingBody): MockResponse {
    check($testArchive->read($oldRaw) === $oldBody && $testArchive->read($pendingRaw) === $pendingBody, 'Resume pruned active/staged sources for the same object ID.');
    return batch(['3']);
}, ['--resume'=>true]);
check(!file_exists($testArchive->directory().'/'.$oldRaw.'.xml') && $testArchive->read($pendingRaw) === $pendingBody, 'Publication removed the wrong source generation.');
check(count(glob($testArchive->directory().'/*.xml')) === 2, 'A completed replacement kept error responses or old sources.');

runImport($db, static fn (int $offset): MockResponse => $offset === 0 ? batch(['4']) : new MockResponse('denied', ['http_code'=>401]), ['--restart'=>true, '--batch-size'=>'1'], 'HTTP 401');
$discardedRaw = $db->tables['records_import']['test:4']['raw_response_id'];
runImport($db, static function () use ($testArchive, $pendingRaw, $pendingBody, $discardedRaw): MockResponse {
    check(!file_exists($testArchive->directory().'/'.$discardedRaw.'.xml'), 'Restart kept discarded staging sources.');
    check($testArchive->read($pendingRaw) === $pendingBody, 'Restart pruned a still-active source.');
    return batch(['5']);
}, ['--restart'=>true]);
check(count(glob($testArchive->directory().'/*.xml')) === 1, 'Restart did not replace the full raw dataset.');
echo "PASS: failed replacement and resume keep both generations; restart drops discarded staging only; publication retains just the new sources\n";

// Cleanup errors are warnings, including after a successful atomic publication.
$oldRaw = $db->tables['records']['test:5']['raw_response_id'];
runImport($db, static function () use ($db): MockResponse {
    $db->failRawReferences = true;
    return batch(['6']);
}, display: $display);
check(str_contains($display, 'Could not finish raw response cleanup'), 'Cleanup failure was not reported.');
check($db->tables['museumplus_import_state'][1]['status'] === 'completed' && isset($db->tables['records']['test:6']), 'Cleanup failure undid publication.');
check(file_exists($testArchive->directory().'/'.$oldRaw.'.xml'), 'Failed reference query deleted files.');
$db->failRawReferences = false;
$renames = $db->renames;
check(runImport($db, noFetch(...), ['--resume'=>true]) === [], 'Retrying cleanup made a new request.');
check($db->renames === $renames && !file_exists($testArchive->directory().'/'.$oldRaw.'.xml'), 'Cleanup retry republished or retained old raw files.');
echo "PASS: cleanup failures cannot undo publication; completed resume retries cleanup without fetching or swapping\n";

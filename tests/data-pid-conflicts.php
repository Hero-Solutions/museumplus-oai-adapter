<?php

declare(strict_types=1);

use App\Import\DataPidConflicts;
use App\Tests\Support\MemoryImportConnection;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Support/MemoryImportConnection.php';

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function adlib(string $id, array $pids, ?string $number): string
{
    $xml = '<record><priref>'.$id.'</priref>'
        .($number === null ? '' : '<object_number>'.$number.'</object_number>')
        .'<Digital_reference><digital_reference>https://example.org/collection/work/id/'.$id.'</digital_reference>'
        .'<digital_reference.description>workpid</digital_reference.description></Digital_reference>';
    foreach ($pids as $pid) {
        $xml .= '<Digital_reference><digital_reference>'.$pid.'</digital_reference>'
            .'<digital_reference.description>datapid</digital_reference.description></Digital_reference>';
    }

    return $xml."</record>\n";
}

function record(int $index, string $id, array $native, array $vkc, ?string $number = null): array
{
    return [
        'id' => $index, 'museumplus_id' => $id, 'set_spec' => 'musea_brugge', 'object_number' => $number,
        'oai_xml_native' => adlib($id, $native, $number), 'oai_xml' => adlib($id, $vkc, $number),
        'museumplus_xml' => '<Object><ID>'.$id.'</ID></Object>', 'publish_vkc' => 1,
    ];
}

$shared = 'https://example.org/collection/work/data/OLD-1';
$alias = 'http://example.org/collection/work/data/OLD-1';
$unique = 'https://example.org/collection/work/data/OLD-2';
foreach (['records_import', 'records_rebuild'] as $table) {
    foreach ([true, false] as $ownerFirst) {
        $db = new MemoryImportConnection();
        $previous = $db->tables['records'] = [
            record(1, '201', [$shared], []), record(2, '202', [], []),
        ];
        $db->tables[$table] = [
            'a' => record($ownerFirst ? 1 : 101, '201', [$shared], [$shared, $unique]),
            'b' => record($ownerFirst ? 101 : 1, '202', [$alias], [$shared], 'OLD-1'),
        ];
        for ($i = 2; $i <= 100; ++$i) $db->tables[$table][] = record($i, (string) $i, [], []);
        $warnings = [];
        $warn = static function (string $message) use (&$warnings): void { $warnings[] = $message; };
        DataPidConflicts::resolve($db, $table, $warn);
        $resolved = $db->tables[$table];
        check($resolved['a'] === record($ownerFirst ? 1 : 101, '201', [$shared], [$shared, $unique]), 'Previous owner lost the shared PID in one view or unique PID lost.');
        check($resolved['b'] === record($ownerFirst ? 101 : 1, '202', [], [], 'OLD-1'), 'Inventory match overrode the previous owner.');
        check($db->tables['records'] === $previous, 'Published data changed.');
        check(count($warnings) === 1 && str_contains($warnings[0], '201') && str_contains($warnings[0], '202'), 'Expected one warning for the two views.');
        DataPidConflicts::resolve($db, $table, $warn);
        check($resolved === $db->tables[$table] && count($warnings) === 1, 'Resuming changed resolved records.');
    }
}

// Conflicting historical assignments across the two views have no single previous owner.
$pid = 'https://www.museabrugge.be/collection/work/data/0001_GRO%2D05_II_1';
foreach (['records_import', 'records_rebuild'] as $table) {
    $db = new MemoryImportConnection();
    $db->tables['records'] = [record(1, '1', [$pid], []), record(2, '2', [], [$pid])];
    $db->tables[$table] = [
        record(1, '1', [$pid], [$pid], '0001.GRO-05/II 10'),
        record(2, '2', [$pid], [$pid], '0001.GRO-05/II 1'),
        record(3, '3', [$pid], [$pid]),
    ];
    $warnings = [];
    DataPidConflicts::resolve($db, $table, $warn);
    check($db->tables[$table] === [
        record(1, '1', [], [], '0001.GRO-05/II 10'),
        record(2, '2', [$pid], [$pid], '0001.GRO-05/II 1'),
        record(3, '3', [], []),
    ], 'Expected the one matching Bruges inventory number in both sets.');
    check(count($warnings) === 1 && str_contains($warnings[0], 'Keeping PID on 2 (unique inventory match)'), 'Missing reason for inventory fallback.');

    // The museum corrects the PID on 2. Its inventory number still matches the old PID.
    $db->tables['records'] = $db->tables[$table];
    $corrected = [
        record(1, '1', [$pid], [$pid], '0001.GRO-05/II 10'),
        record(2, '2', [$unique], [$unique], '0001.GRO-05/II 1'),
        record(3, '3', [], []),
    ];
    $warnings = [];
    foreach (['first', 'next'] as $run) {
        $db->tables[$table] = $corrected;
        DataPidConflicts::resolve($db, $table, $warn);
        check($db->tables[$table] === $corrected && !$warnings,
            "The $run $table after a museum correction must honour both unique PIDs without intervention.");
        $db->tables['records'] = $db->tables[$table];
    }
}
echo "PASS: a museum correction immediately overrides previous PID ownership in both sets\n";

$db = new MemoryImportConnection();
$pid = 'https://www.museabrugge.be/collection/work/data/BMV_00123';
$db->tables['records_import'] = [
    record(1, '1', [$pid], [$pid], 'BMV.00123'),
    record(2, '2', [$pid], [], 'BMV_00123'),
    record(3, '3', [], [$pid], 'BMV.123'),
];
DataPidConflicts::resolve($db, 'records_import', $warn);
check($db->tables['records_import'] === [
    record(1, '1', [], [], 'BMV.00123'),
    record(2, '2', [], [], 'BMV_00123'),
    record(3, '3', [], [], 'BMV.123'),
], 'Multiple inventory matches must withhold the PID in both views.');

// Two candidates never appear in the same view. The VKC winner cannot be published in the museum view.
$db->tables['records_import'] = [
    record(1, '1', [], [$pid], 'BMV.00123'),
    record(2, '2', [$pid], [], 'BMV.123'),
];
DataPidConflicts::resolve($db, 'records_import', $warn);
check($db->tables['records_import'] === [
    record(1, '1', [], [$pid], 'BMV.00123'),
    record(2, '2', [], [], 'BMV.123'),
], 'Separate sets kept different owners, changed eligibility or ignored leading zeros.');
echo "PASS: the museum and VKC use the same inventory decision without changing publication rights\n";

// A previously ambiguous PID with no inventory match has no known owner.
$db = new MemoryImportConnection();
$db->tables['records'] = [record(1, '1', [$shared], []), record(3, '3', [$shared], [])];
$db->tables['records_import'] = [record(1, '1', [$shared], [$shared]), record(2, '2', [$shared], [$shared])];
$snapshot = $db->tables;
$db->failInsertId = '2';
try {
    DataPidConflicts::resolve($db, 'records_import', $warn);
    throw new RuntimeException('Failed update was ignored.');
} catch (RuntimeException $exception) {
    check($exception->getMessage() === 'Simulated staging update failure', $exception->getMessage());
}
check($db->tables === $snapshot, 'Failed resolution left partial changes.');
$db->failInsertId = null;
DataPidConflicts::resolve($db, 'records_import', $warn);
check($db->tables['records_import'] === [record(1, '1', [], []), record(2, '2', [], [])], 'Arbitrary owner selected.');
$db->tables['records'] = $db->tables['records_import'];
$corrected = $db->tables['records_import'] = [record(1, '1', [$shared], [$shared]), record(2, '2', [$unique], [$unique])];
DataPidConflicts::resolve($db, 'records_import', $warn);
check($db->tables['records_import'] === $corrected, 'Corrected PIDs did not return automatically.');
try {
    DataPidConflicts::resolve($db, 'records', $warn);
    throw new RuntimeException('Published table accepted.');
} catch (InvalidArgumentException) {
}

echo "PASS: shared dataPIDs resolved across sets, batches, ordering, retries and rollback\n";

<?php

declare(strict_types=1);

// In-memory HTTP requests, synthetic XML, no application kernel, network or database.
use App\Controller\PublicationStatusController;
use App\Import\PublicationSelector;
use App\Import\PublicationStatus;
use App\Mapping\MuseumPlusExportParser;
use App\Mapping\XmlValueExtractor;
use App\Oai\BasicAuth;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$db = new class extends Connection {
    public array $queries = [];
    public array $published = [];
    public function __construct() {}
    protected function connect(): DriverConnection { throw new RuntimeException('No database allowed.'); }
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $this->queries[] = [$query, $params];
        return $this->published;
    }
};
$requests = [];
$upstream = '';
$code = 200;
$http = new MockHttpClient(static function ($method, $url, $options) use (&$requests, &$upstream, &$code) {
    $requests[] = [$method, $url, $options];
    return new MockResponse($upstream, ['http_code'=>$code]);
});
$access = [];
foreach (['central'=>'vkc', 'museum'=>'muzee'] as $name=>$set) {
    $access[$name] = ['password_hash'=>password_hash('fake', PASSWORD_BCRYPT, ['cost'=>4]), 'sets'=>[$set]];
}
$controller = new PublicationStatusController(new BasicAuth($access), new PublicationStatus(
    $db, $http, new MuseumPlusExportParser(new XmlValueExtractor()), new PublicationSelector(),
    'https://museumplus.invalid/export', 'test', 'fake', 60,
));

function row(int $id): array
{
    return ['id'=>(string)$id, 'museum'=>'muzee'];
}

function objectXml(int $id, ?string $flags, string $extra = ''): string
{
    $field = static fn(string $name, string $value): string => "<$name>".htmlspecialchars($value, ENT_XML1)."</$name>";
    $xml = '<Object><priref>'.$id.'</priref>'
        .$field('MuseumTxt', '<institution.name>Mu.ZEE, Kunstmuseum aan zee</institution.name>');
    if ($flags !== null) {
        $content = '';
        foreach ($flags === '' ? [] : explode('|', $flags) as $flag) $content .= "<webpublication>$flag</webpublication>";
        $xml .= $field('WebPublicationTxt', $content);
    }
    return $xml.$extra.'</Object>';
}

function callStatus(array $rows, string $set = 'vkc', string $name = 'central', bool $secure = true): Response
{
    global $controller;
    $url = ($secure ? 'https' : 'http').'://adapter.invalid/api/v1/publication-status';
    $headers = ['CONTENT_TYPE'=>'application/json'];
    if ($name !== '') $headers['HTTP_AUTHORIZATION'] = 'Basic '.base64_encode($name.':fake');
    return $controller(Request::create($url, 'POST', [], [], [], $headers, json_encode(['set'=>$set, 'records'=>$rows])));
}

check(callStatus([row(1)], name:'')->getStatusCode() === 401, 'No login accepted.');
check(callStatus([row(1)], secure:false)->getStatusCode() === 403, 'Insecure lookup accepted.');
check(callStatus([row(1)], 'muzee')->getStatusCode() === 403, 'Wrong scope.');
check(callStatus([['museum'=>'kmska']+row(1)])->getStatusCode() === 403, 'Non-EDB source accepted.');
check(callStatus([['museum'=>'mskObj']+row(1)], 'muzee', 'museum')->getStatusCode() === 403, 'Foreign museum accepted.');
foreach ([[], [row(1),row(1)], [['id'=>'1"/>']+row(1)], array_map('row',range(1,101))] as $input) {
    check(callStatus($input)->getStatusCode() === 400, 'Invalid request accepted.');
}
check(!$db->queries && !$requests, 'Rejected requests touched a data source.');

$db->published = [['museumplus_id'=>'1','set_spec'=>'muzee']];
check(callStatus([row(1)])->getStatusCode() === 200 && !$requests, 'Published items should need no direct lookup.');
check(!str_contains($db->queries[0][0], 'object_number'), 'Publication lookup still needs inventory metadata.');
$upstream = '<ObjectList>'.objectXml(2,' Extranet ').objectXml(3,'VKC datahub').objectXml(4,'Extranet|VKC datahub')
    .objectXml(5,'Europeana').objectXml(6,null).objectXml(7,'').objectXml(8,'other').objectXml(9,'Extranet')
    .objectXml(10,'Extranet').objectXml(11,'Extranet').objectXml(12,'Extranet','<priref>9</priref>').'</ObjectList>';
$rows = array_map('row', range(1,13));
$rows[8]['dataPid'] = 'https://museum.invalid/old';
$rows[9]['objectNumber'] = 'old';
$rows[10]['museum'] = 'mskObj';
$response = callStatus($rows);
check($response->getStatusCode() === 200 && $response->headers->hasCacheControlDirective('no-store'), 'Expected a private response.');
$body = json_decode($response->getContent(), true, flags:JSON_THROW_ON_ERROR);
check(!str_contains($response->getContent(), 'dataPid') && $body['set'] === 'vkc', 'Metadata leak.');
check(array_column($body['records'], 'status') === [
    'published','unpublished','published','published','unpublished',
    'unknown','unpublished','unknown','unpublished','unpublished','unknown','unknown','unknown',
], 'Incorrect VKC decisions: '.$response->getContent());
[$method,$url,$options] = $requests[0];
check($method === 'POST' && $url === 'https://museumplus.invalid/export' && $options['max_redirects'] === 0, 'Unsafe lookup.');
check(str_contains($options['body'], 'fieldPath="__id" operand="2"') && !str_contains($options['body'], 'operand="1"')
    && !str_contains($options['body'], 'WebPublication') && substr_count($options['body'], '<equalsField') === 12, 'Expected unfiltered search by technical ID.');
$db->published = [];
$upstream = '<ObjectList>'.objectXml(1,'VKC datahub').objectXml(2,'Extranet').objectXml(3,'Europeana').'</ObjectList>';
$data = json_decode(callStatus([row(1),row(2),row(3)],'muzee','museum')->getContent(), true);
check(array_column($data['records'], 'status') === ['unpublished','published','unpublished'], 'Wrong publication flag for the museum.');
check(str_contains(end($db->queries)[0], 'publish_muzee'), 'Wrong snapshot field.');

// MuseumPlus keeps the column when the last publication checkbox is cleared.
$upstream = '<ObjectList>'.objectXml(1, null, '<WebPublicationTxt/>')
    .objectXml(2, null, "<WebPublicationTxt> \n </WebPublicationTxt>")
    .objectXml(3, 'VKC datahub|Extranet').objectXml(4, null)
    .objectXml(5, null, '<WebPublicationTxt xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:nil="true"/>')
    .objectXml(6, '', '<WebPublicationTxt/>').objectXml(7, null, '<WebPublicationTxt>&lt;webpublication/&gt;</WebPublicationTxt>')
    .objectXml(8, null, '<WebPublicationTxt>&lt;broken&gt;</WebPublicationTxt>')
    .objectXml(9, null, '<WebPublicationTxt><!-- omitted --></WebPublicationTxt>').'</ObjectList>';
foreach (['vkc'=>'central', 'muzee'=>'museum'] as $set=>$account) {
    $result = json_decode(callStatus(array_map('row', range(1, 10)), $set, $account)->getContent(), true);
    check(array_column($result['records'], 'status') === [
        'unpublished', 'unpublished', 'published', 'unknown', 'unknown',
        'unknown', 'unknown', 'unknown', 'unknown', 'unknown',
    ], "Only an explicitly empty publication field confirms full withdrawal for $set.");
}

$sharedPid = '<PIDsTxt>&lt;Digital_reference>&lt;digital_reference>https://museum.invalid/group&lt;/digital_reference>'
    .'&lt;digital_reference.description>datapid&lt;/digital_reference.description>&lt;/Digital_reference></PIDsTxt>';
$upstream = '<ObjectList>'.objectXml(14, 'Extranet', $sharedPid)
    .objectXml(15, 'VKC datahub', $sharedPid.'<NumberTxt>&lt;object_number>NEW&lt;/object_number></NumberTxt>')
    .objectXml(16, 'Extranet', '<PIDsTxt>&lt;broken></PIDsTxt><NumberTxt>&lt;broken></NumberTxt>')
    .objectXml(17, 'Extranet', '<MuseumTxt>&lt;broken></MuseumTxt>').'</ObjectList>';
$data = json_decode(callStatus([row(14), row(15), row(16), row(17)])->getContent(), true);
check(array_column($data['records'], 'status') === ['unpublished', 'published', 'unpublished', 'unknown'],
    'Publication status must depend on MuseumPlus ID, museum and publication flags.');

foreach (['<error/>', '<ObjectList>', '<ObjectList>'.objectXml(1,'Extranet').'<error/></ObjectList>',
    '<ObjectList>'.objectXml(2,'Extranet').'</ObjectList>',
    '<ObjectList>'.str_repeat(objectXml(1,'Extranet'),2).'</ObjectList>'] as $upstream) {
    check(callStatus([row(1)])->getStatusCode() === 502, 'Invalid upstream batch accepted.');
}
$upstream = '<ObjectList/>';
$code = 401;
check(callStatus([row(1)])->getStatusCode() === 502, 'Upstream login failure accepted.');
echo "PASS: authenticated status lookup, snapshot veto, direct EDB search, source identity, per-set flags and error handling\n";

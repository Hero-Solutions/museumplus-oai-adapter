<?php
declare(strict_types=1);

// Synthetic MuseumPlus XML only. No kernel, environment or HTTP clients.
require dirname(__DIR__).'/vendor/autoload.php';

use App\Axiell\{AxiellProfile, AxiellRecordMapper, AxiellXmlRenderer};
use App\Mapping\{MuseumPlusExportParser, XmlValueExtractor};
use App\Normalizer\{CreatorNormalizer, DimensionNormalizer, LabelNormalizer};

function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function mapFixture(string $id = '123', string $number = 'REF-1', string $institution = 'Musea Brugge', string $materialNote = 'olieverf op doek', string $type = 'eigen afgebeeld object', AxiellProfile $profile = AxiellProfile::Vkc, ?string $materials = null, ?string $categories = null, array $extraFields = []): DOMXPath {
    $fields = [
        'NumberTxt'=>'<object_number>'.$number.'</object_number>',
        'MuseumTxt'=>'<institution.name>'.$institution.'</institution.name>',
        'MaterialTxt'=>$materials ?? '<Material><material>doek</material><material.notes>'.$materialNote.'</material.notes></Material>',
        'ContentSubjectTxt'=>'<Content_subject><content.subject>Voorwerp</content.subject><content.subject.type>'.$type.'</content.subject.type></Content_subject>',
        'ContentDateTxt'=>'<content.date.period>Parijs</content.date.period><content.date.period>19de eeuw</content.date.period>',
    ];
    if ($categories !== null) $fields['ObjectCategoryTxt'] = $categories;
    $fields = array_replace($fields, $extraFields);
    $source = '<ObjectList><Object><priref>'.$id.'</priref>';
    foreach ($fields as $field=>$fragment) $source .= '<'.$field.'>'.htmlspecialchars($fragment, ENT_XML1|ENT_QUOTES, 'UTF-8').'</'.$field.'>';
    $record = (new MuseumPlusExportParser(new XmlValueExtractor()))->parse($source.'</Object></ObjectList>')[0];
    $mapper = new AxiellRecordMapper(new CreatorNormalizer(), new DimensionNormalizer(), new LabelNormalizer());
    $renderer = new AxiellXmlRenderer(new Twig\Environment(new Twig\Loader\FilesystemLoader(dirname(__DIR__).'/templates')));
    $doc = new DOMDocument(); check($doc->loadXML($renderer->renderRecord($mapper->map($record->values, $profile)), LIBXML_NONET), 'Invalid output.');
    return new DOMXPath($doc);
}

$pairedFields = [
    'object_category'=>['ObjectCategoryTxt', 'Object_category'],
    'production.period'=>['PeriodTxt', 'Production_period'],
    'content.motif.general'=>['MotifGeneralTxt', null],
    'content.motif.specific'=>['MotifSpecificTxt', null],
    'acquisition.method'=>['AcquisitionTxt', 'Acquisition_source'],
];
foreach (AxiellProfile::cases() as $profile) {
    $x = mapFixture(profile: $profile);
    check($x->evaluate('string(/record/priref)') === '123', 'Wrong MuseumPlus ID in '.$profile->value);
    check($x->evaluate('count(/record/material_description | /record/Material/material/notes | /record/Material/material/source | /record/Material/material/term.number)') === 0.0, 'Unexpected material metadata in '.$profile->value);
    check($x->evaluate('count(/record/content.date.period)') === 2.0 && $x->evaluate('count(/record/Content_subject[content.subject="Parijs"])') === 0.0, 'Content dates were reinterpreted as subjects.');
    check($x->evaluate('string(/record/Content_subject/content.subject.type/value/@lang)') === 'source', 'Ambiguous subject type should retain its source label.');
    check($x->evaluate('string(/record/Material/material.notes)') === 'olieverf op doek', 'Current material note lost.');
    $x = mapFixture(profile: $profile, type: 'onderwerp');
    check($x->evaluate('string(/record/Content_subject/content.subject.type/value[3])') === 'onderwerp', 'Current enum label is not in the Catmandu Dutch slot.');
    check($x->evaluate('string(/record/Content_subject/content.subject.type/value[1])') === '' && $x->evaluate('string(/record/Content_subject/content.subject.type/value[2])') === '', 'Missing enum code or translation should stay empty.');
}
foreach (['K001583a-o', 'K001583a-n'] as $number) {
    $x = mapFixture('26271202', $number, 'Mu.ZEE, Kunstmuseum aan zee');
    check($x->evaluate('string(/record/priref)') === '26271202', 'Renumbering a work changed its priref.');
    check($x->evaluate('string(/record/object_number)') === $number, 'Current inventory number lost.');
}
foreach (['Mu.ZEE, Kunstmuseum aan zee' => AxiellProfile::Muzee, 'Musea Brugge' => AxiellProfile::Brugge] as $institution => $museum) {
    foreach ([$museum, AxiellProfile::Vkc] as $profile) {
        $fields = [];
        foreach ($pairedFields as $field => [$exportField,$group]) {
            $fields[$exportField] = '';
            foreach (['Testterm A','Onbekende term','Testterm B'] as $label) {
                $fragment = '<'.$field.'>'.$label.'</'.$field.'>';
                $fields[$exportField] .= $group === null ? $fragment : '<'.$group.'>'.$fragment.'</'.$group.'>';
            }
        }
        $x = mapFixture(institution: $institution, profile: $profile, extraFields: $fields);
        $needed = $profile === AxiellProfile::Vkc ? ['content.motif.general']
            : ($museum === AxiellProfile::Muzee ? array_keys($pairedFields) : ['object_category', 'production.period', 'content.motif.general']);
        foreach ($pairedFields as $field => $_) {
            check($x->evaluate('count(/record/'.$field.')') === 3.0, 'Current term lost.');
            check($x->evaluate('count(/record/'.$field.'.lref)') === (in_array($field, $needed, true) ? 3.0 : 0.0), 'Required key missing or unnecessary key generated: '.$field);
            foreach ($x->query('/record/'.$field.'.lref') as $key) {
                check(preg_match('/^[0-9a-f]{16}$/D', $key->textContent) === 1, 'Local key is not a short opaque ID.');
            }
        }
    }
}
foreach ([AxiellProfile::Msk, AxiellProfile::Vkc] as $profile) {
    $materials = '<Material><material>doek</material><material.fr>toile actuelle</material.fr><material.en>current canvas</material.en><material.source>https://current.invalid/</material.source><material.term.number>current-id</material.term.number></Material>'
        .'<Material><material>doek</material><material.en>English only</material.en></Material><Material><material>doek</material></Material>';
    $x = mapFixture(institution: 'Museum voor Schone Kunsten Gent', profile: $profile, materials: $materials, extraFields: [
        'CreatorTxt' => '<Production><creator>Testmaker</creator><creator.role>testrol</creator.role><birth.place>Testplaats</birth.place></Production>',
    ]);
    check($x->evaluate('string(/record/Material[1]/material/notes[1])') === 'toile actuelle' && $x->evaluate('string(/record/Material[1]/material/notes[2])') === 'current canvas', 'Explicit source translations lost.');
    check($x->evaluate('count(/record/Material[2]/material/notes)') === 2.0 && $x->evaluate('string(/record/Material[2]/material/notes[1])') === '' && $x->evaluate('string(/record/Material[2]/material/notes[2])') === 'English only', 'English shifted into French.');
    check($x->evaluate('count(/record/Material[3]/material/notes | /record/Production/creator.role/notes | /record/Production/creator/birth.place/notes)') === 0.0, 'Missing translations should stay empty.');
    check($x->evaluate('string(/record/Material[1]/material/source)') === 'https://current.invalid/' && $x->evaluate('string(/record/Material[1]/material/term.number)') === 'current-id', 'Source vocabulary reference lost.');
}
$x = mapFixture('222', 'MUZ-TEST', 'Mu.ZEE, Kunstmuseum aan zee', materialNote: "Arches\nets op papier", profile: AxiellProfile::Muzee);
check($x->evaluate('count(/record/material_description)') === 0.0, 'Material description inferred from a note.');
check($x->evaluate('string(/record/Material/material.notes)') === 'Arches ets op papier', 'Current material note lost or shortened.');
$x = mapFixture(extraFields: ['MaterialDescriptionTxt' => '<material_description>Current explicit display</material_description>']);
check($x->evaluate('string(/record/material_description)') === 'Current explicit display', 'Explicit material display lost.');
echo "PASS: MuseumPlus IDs, source translations, term keys and material descriptions\n";

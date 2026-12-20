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
$pid = 'https://muzee.be/collection/work/data/OLD-1';
foreach ([AxiellProfile::Muzee, AxiellProfile::Vkc] as $profile) {
    $renumbered = mapFixture(institution: 'Mu.ZEE, Kunstmuseum aan zee', profile: $profile, extraFields: [
        'NumberTxt' => '<object_number>NEW-1</object_number><object_number>NEW-2</object_number>',
        'PIDsTxt' => '<Digital_reference><digital_reference>'.$pid.'</digital_reference>'
            .'<digital_reference.description>datapid</digital_reference.description></Digital_reference>',
    ]);
    check($renumbered->evaluate('count(/record/object_number)') === 1.0
        && $renumbered->evaluate('string(/record/object_number)') === 'NEW-1'
        && $renumbered->evaluate('string(/record/Digital_reference/digital_reference)') === $pid,
        'Expected only the first inventory number and the unchanged dataPID in '.$profile->value);
}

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

$msk = 'Museum voor Schone Kunsten Gent';
$easel = static fn (string $references): string => '<Content_motif_specific>'
    .'<content.motif.specific>schildersezel</content.motif.specific>'
    .'<content.motif.specific.en>easel</content.motif.specific.en>'
    .'<broader_term>atelier</broader_term>'.$references.'</Content_motif_specific>';
$mixed = '<source>https://iconclass.org/</source><source>http://vocab.getty.edu/aat/</source><term.number>300079638</term.number>';
foreach ([AxiellProfile::Msk, AxiellProfile::Vkc] as $profile) {
    $x = mapFixture('26043039', '2019-VO-recto', $msk, profile: $profile, extraFields: [
        'MotifSpecificTxt' => $easel($mixed),
    ]);
    $path = '/record/content.motif.specific';
    check($x->evaluate('count('.$path.'/source)') === 2.0 && $x->evaluate('count('.$path.'/source.unlinked)') === 0.0, 'Unpaired or duplicate source.');
    check($x->evaluate('string('.$path.'/source[1])') === 'http://vocab.getty.edu/page/aat/' && $x->evaluate('string('.$path.'/term.number[1])') === '300079638', 'AAT link changed.');
    check($x->evaluate('string('.$path.'/source[2])') === 'http://iconclass.org/' && $x->evaluate('string('.$path.'/term.number[2])') === '48C5151', 'Missing Iconclass fallback.');
    check($x->evaluate('string('.$path.'/notes[2])') === 'easel' && $x->evaluate('string('.$path.'/broader_term)') === 'atelier', 'Motif context changed.');
}
foreach (['0', '48C9999'] as $code) {
    $x = mapFixture('26043039', '2019-VO-recto', $msk, extraFields: [
        'MotifSpecificTxt' => $easel($mixed.'<term.number>'.$code.'</term.number>'),
    ]);
    check($x->evaluate('count('.$path.'/term.number)') === 2.0 && $x->evaluate('string('.$path.'/term.number[2])') === $code, 'Current code must take priority.');
}
foreach ([
    ['999', '2019-VO-recto', $msk, $easel('')],
    ['26043039', 'changed', $msk, $easel('')],
    ['26043039', '2019-VO-recto', 'Musea Brugge', $easel('')],
    ['26043039', '2019-VO-recto', $msk, str_replace('schildersezel', 'ezel', $easel(''))],
    ['26043039', '2019-VO-recto', $msk, $easel('').$easel('<source>Iconclass</source>')],
    ['26043039', '2019-VO-recto', $msk, $easel('<term.number>45A</term.number>')],
] as [$id, $number, $institution, $motifs]) {
    $x = mapFixture($id, $number, $institution, extraFields: [
        'MotifSpecificTxt' => $motifs,
        'MotifGeneralTxt' => '<content.motif.general>schildersezel</content.motif.general>',
    ]);
    check($x->evaluate('count(//term.number[.="48C5151"] | //term.code[.="48C5151"])') === 0.0, 'Ambiguous or unrelated motif received a code.');
}
$x = mapFixture('26043037', '2019-UF', $msk, extraFields: [
    'MotifSpecificTxt' => '<Content_motif_specific><content.motif.specific>rivier,  stroom</content.motif.specific></Content_motif_specific>',
    'MotifGeneralTxt' => '<content.motif.general>landschappen</content.motif.general>',
]);
check($x->evaluate('string(/record/content.motif.specific/term.number)') === '25H213', 'Whitespace normalization differs from the exported label.');
check($x->evaluate('string(/record/content.motif.general/term.code)') === '25H', 'Missing general motif code.');
$topography = ['MotifGeneralTxt' => '<content.motif.general>topografie</content.motif.general>'];
$x = mapFixture('26589215', '0000.GRO0410.I', extraFields: $topography);
check($x->evaluate('string(/record/content.motif.general/term.code)') === '49I' && $x->evaluate('count(/record/content.motif.general.lref)') === 0.0, 'VKC Iconclass list must stay nested without local keys.');
$x = mapFixture('26589215', '0000.GRO0410.I', profile: AxiellProfile::Brugge, extraFields: $topography);
check($x->evaluate('string(/record/content.motif.general.term.code)') === '49I' && $x->evaluate('count(/record/content.motif.general.lref)') === 1.0, 'Brugge must retain the flat local term and key.');
echo "PASS: Iconclass fallback, exact work and motif matching, source priority and AAT pairing\n";

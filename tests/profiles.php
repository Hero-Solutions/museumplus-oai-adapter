<?php

declare(strict_types=1);

// Pure PHP fixtures; no kernel, environment, database or HTTP transport.
require __DIR__.'/mapping.php';

use App\Axiell\AxiellProfile;
use App\Import\PublicationSelector;
use App\Mapping\RecordValues;

$fields = [
    'MuseumTxt'=>'<institution.name>Musea Brugge</institution.name>',
    'NumberTxt'=>'<object_number>TEST-1</object_number>',
    'ObjectNameTxt'=>'<Object_name><object_name>schilderij</object_name></Object_name>',
    'ObjectCategoryTxt'=>'<Object_category><object_category>Onbekende testcategorie</object_category></Object_category>',
    'ObjectCategoryUri'=>'<object_category.uri>https://vocabulary.invalid/123</object_category.uri>',
    'MaterialTxt'=>'<Material><material>doek</material><material.notes>Geen materiaalbeschrijving</material.notes></Material>',
    'physical_description'=>'Een fysieke omschrijving',
    'CreatorTxt'=>'<Production><creator>Maker A</creator><creator.role>schilder</creator.role><creator.qualifier>naar</creator.qualifier></Production><Production><creator>Maker B</creator></Production>',
    'PeriodTxt'=>'<Production_period><production.period>20ste eeuw</production.period></Production_period>',
    'TranslatedTitleTxt'=>'<Titel_translation><title.translation>French title</title.translation><title.language>Franstalige titel</title.language></Titel_translation><Titel_translation><title.translation>Unlabelled title</title.translation></Titel_translation><Titel_translation><title.translation>English title</title.translation><title.language>Engelse titel</title.language></Titel_translation>',
    'CurrentLocationTxt'=>'<Current_location><current_location>intern adres</current_location><op>In depot;Œuvre non exposée en salle actuellement;Work currently not on display;verpakkingsdetails</op></Current_location>',
    'DocumentationTxt'=>'<Documentation><documentation.title>Boek A</documentation.title><author.name>Auteur A</author.name><publisher>Uitgever A</publisher><documentation.page_reference>12</documentation.page_reference></Documentation><Documentation><documentation.title>Boek B</documentation.title><year_of_publication>2020</year_of_publication></Documentation>',
    'ExhibitionTxt'=>'<Exhibition><exhibition>Tentoonstelling A</exhibition><exhibition.catalogue_number>15</exhibition.catalogue_number></Exhibition>',
    'ContentPersonTxt'=>'<Content_person><content.person.name>Persoon A</content.person.name><content.person.name.type>persoon</content.person.name.type><content.person.note>Notitie A</content.person.note></Content_person><Content_person><content.person.name>Persoon B</content.person.name></Content_person>',
    'ContentSubjectTxt' => <<<'XML'
        <Content_subject><content.subject>onderwerp A</content.subject><content.subject.type>onderwerp</content.subject.type></Content_subject>
        <Content_subject><content.subject>Brugge</content.subject><content.subject.lref>123</content.subject.lref><content.subject.type>afgebeelde locatie (eigen term)</content.subject.type></Content_subject>
        <Content_subject><content.subject>Ieper</content.subject><content.subject.type>eigen afgebeelde locatie</content.subject.type></Content_subject>
        XML,
    'AlternativeNumberTxt' => <<<'XML'
        <Alternative_number><alternative_number>IX.O.0228</alternative_number><alternative_number.type>alternatief objectnummer</alternative_number.type></Alternative_number>
        <Field_coll><field_coll.number>359</field_coll.number></Field_coll>
        <Field_coll><field_coll.number>00360</field_coll.number></Field_coll>
        XML,
    'AssociationSubjectTxt' => <<<'XML'
        <Associated_subject><association.subject>jaren 2020</association.subject></Associated_subject>
        <Associated_subject><association.subject.date.start>1952</association.subject.date.start></Associated_subject>
        <Associated_subject><association.subject>tentoonstelling</association.subject><association.subject.date.start>1954</association.subject.date.start></Associated_subject>
        XML,
    'DimensionTxt'=>'<Dimension><dimension.type>afmetingen object</dimension.type><dimension.value>88</dimension.value><dimension.notes>met lijst</dimension.notes></Dimension>',
];
foreach (AxiellProfile::cases() as $profile) {
    [$x, $warnings] = mapped($fields, $profile);
    $flat = in_array($profile, [AxiellProfile::Brugge,AxiellProfile::Muzee], true);
    foreach (['institution.name'=>'name','Object_name/object_name'=>'term','object_category'=>'term','Material/material'=>'term','Production/creator.role'=>'term','production.period'=>'term'] as $path=>$child) {
        check($x->evaluate('count(/record/'.$path.'/'.$child.')') === ($flat ? 0.0 : 1.0), 'Wrong shape for '.$profile->value.': '.$path);
        check($x->evaluate('string(/record/'.$path.')') !== '', 'Field lost in '.$profile->value.': '.$path);
    }
    check($x->evaluate('count(/record/Production[creator/name="Maker B"]/creator.role)') === 0.0, 'Creator role shifted.');
    $allowUnlabelled = in_array($profile, [AxiellProfile::Msk, AxiellProfile::Muzee], true);
    check($x->evaluate('count(/record/Titel_translation)') === ($allowUnlabelled ? 3.0 : 2.0), 'Unexpected translation count.');
    check($x->evaluate('string(/record/Titel_translation[1]/title.language)') === 'Frans' && $x->evaluate('string(/record/Titel_translation[last()]/title.language)') === 'Engels', 'Known language aliases not normalized.');
    check($x->evaluate('count(/record/Titel_translation[2][title.translation="Unlabelled title" and not(title.language)])') === ($allowUnlabelled ? 1.0 : 0.0), 'Unlabelled title handled incorrectly for destination.');
    check($x->evaluate('count(/record/Current_location/current_location/op)') === 3.0 && count($warnings) === ($allowUnlabelled ? 1 : 2), 'Location or title omissions not reported.');
    check($x->evaluate('count(/record/Documentation)') === 2.0 && $x->evaluate('string(/record/Documentation[1]/documentation.title/Author/author.name)') === 'Auteur A', 'Documentation missing.');
    check($x->evaluate('count(/record/Documentation[2]/documentation.title/Author)') === 0.0, 'Documentation author shifted.');
    check($x->evaluate('string(/record/Documentation[2]/documentation.title/Publisher/year_of_publication)') === '2020', 'Publication year lost.');
    check($x->evaluate('count(/record/Exhibition/exhibition/title)') === ($profile === AxiellProfile::Msk ? 1.0 : 0.0), 'Wrong exhibition profile.');
    check($x->evaluate('string(/record/Content_person[1]/content.person.name.type/value[@lang="1"])') === 'persoon', 'Person type shape wrong.');
    check($x->evaluate('count(/record/Content_person[2]/content.person.note)') === 0.0, 'Person note shifted.');
    check($x->evaluate('string(/record/Content_subject/content.subject.type/value[@lang="1"])') === 'onderwerp', 'Subject type missing.');
    check($x->evaluate('count(/record/Content_subject[content.subject.type/value[3]="geografie"])') === 2.0, 'Depicted location type missing from the Dutch slot.');
    check($x->evaluate('string(/record/Content_subject[content.subject="Brugge"]/content.subject.lref)') === '123', 'Depicted location lost its reference.');
    check($x->evaluate('count(/record/Alternative_number)') === 1.0 && $x->evaluate('string(/record/Alternative_number[alternative_number="IX.O.0228"]/alternative_number.type)') === 'alternatief objectnummer', 'Find numbers mixed with alternative numbers.');
    check($x->evaluate('string(/record/Field_coll[1]/field_coll.number)') === '359' && $x->evaluate('string(/record/Field_coll[2]/field_coll.number)') === '00360', 'Find numbers lost or merged.');
    check($x->evaluate('count(/record/Associated_subject[association.subject="jaren 2020" and not(association.subject.date.start)])') === 1.0, 'A subject inherited a date.');
    check($x->evaluate('string(/record/Associated_subject[not(association.subject)]/association.subject.date.start)') === '1952', 'Date-only subject row lost.');
    check($x->evaluate('string(/record/Associated_subject[association.subject="tentoonstelling"]/association.subject.date.start)') === '1954', 'Date shifted to another subject.');
    check($x->evaluate('count(/record/Dimension)') === 1.0 && $x->evaluate('string(/record/Dimension/dimension.type)') === 'afmetingen object', 'Guessed missing measurements.');
    check($x->evaluate('string(/record/Dimension/dimension.notes)') === 'met lijst', 'Dimension note lost.');
    check($x->evaluate('count(/record/material_description)') === 0.0, 'Material description inferred from a Brugge note.');
    if ($profile === AxiellProfile::Brugge) {
        check(preg_match('/^[0-9a-f]{16}$/D', $x->evaluate('string(/record/object_category.lref)')) === 1, 'Required short Brugge category key missing.');
    } else {
        check($x->evaluate('count(/record/object_category.lref)') === 0.0, 'Unnecessary category key generated outside the Brugge mapping.');
    }
    check($x->evaluate('string(/record/object_category.uri)') === 'https://vocabulary.invalid/123', 'Category URI lost.');
}
[$x] = mapped(['MaterialDescriptionTxt'=>'<material_description>olieverf op doek</material_description>'], AxiellProfile::Muzee);
check($x->evaluate('string(/record/material_description)') === 'olieverf op doek', 'Explicit material description missing.');
[$x] = mapped(['Vertaalde_titel'=>'<Title><title>Old export title</title><title.language>Onbekende taal</title.language></Title>']);
check($x->evaluate('count(/record/Titel_translation)') === 0.0, 'Unknown legacy language would trigger a Catmandu fallback.');

foreach ([AxiellProfile::Msk, AxiellProfile::Vkc] as $profile) {
    foreach (['Museum voor Schone Kunsten Gent', 'Sint-Baafskathedraal Gent'] as $institution) {
        [$x] = mapped(['MuseumTxt'=>'<institution.name>'.$institution.'</institution.name>'], $profile);
        check($x->evaluate('string(/record/institution.name/name)') === 'Museum voor Schone Kunsten Gent', 'MSK provider name changed.');
        check($x->evaluate('count(/record/institution.name/language_script)') === 2.0, 'MSK translations missing or duplicated in '.$profile->value);
        check($x->evaluate('string(/record/institution.name/language_script[1])') === 'Musée des Beaux-Arts de Gand', 'MSK French name missing from first Catmandu language slot.');
        check($x->evaluate('string(/record/institution.name/language_script[2])') === 'Museum of Fine Arts Ghent', 'MSK English name missing from second Catmandu language slot.');
        if ($institution !== 'Museum voor Schone Kunsten Gent') {
            check($x->evaluate('string(/record/institution.original_name)') === $institution, 'MSK affiliate name lost.');
        }
    }
}
foreach (['Musea Brugge'=>AxiellProfile::Brugge, 'Mu.ZEE, Kunstmuseum aan zee'=>AxiellProfile::Muzee] as $institution=>$nativeProfile) {
    foreach ([$nativeProfile, AxiellProfile::Vkc] as $profile) {
        [$x] = mapped(['MuseumTxt'=>'<institution.name>'.$institution.'</institution.name>'], $profile);
        check($x->evaluate('count(/record/institution.name/language_script)') === 0.0, 'MSK translations leaked into another museum.');
    }
}
echo "PASS: MSK institution translations in museum/VKC profiles and Catmandu language order; other museums unchanged\n";

$periodFields = ['PeriodTxt'=>'<Production_period><production.period>20ste eeuw</production.period><production.period.notes>Vrije bronnotitie</production.period.notes></Production_period>'
    .'<Production_period><production.period>onbekende periode</production.period></Production_period>'
    .'<Production_period><production.period>19de eeuw</production.period></Production_period>'];
foreach ([AxiellProfile::Msk, AxiellProfile::Vkc] as $profile) {
    [$x] = mapped($periodFields + ['MuseumTxt'=>'<institution.name>Museum voor Schone Kunsten Gent</institution.name>'], $profile);
    check($x->evaluate('count(/record/production.period)') === 3.0, 'MSK period count changed.');
    check($x->evaluate('count(/record/production.period/notes)') === 0.0, 'Historical period translations still emitted.');
    check($x->evaluate('count(/record/production.period[term="onbekende periode"]/notes)') === 0.0, 'Unknown period inherited translations.');
    check($x->evaluate('string(/record/production.period.notes)') === 'Vrije bronnotitie', 'Source period note changed into a translation.');
}
foreach (['Musea Brugge', 'Mu.ZEE, Kunstmuseum aan zee', 'Onbekende instelling'] as $institution) {
    [$x] = mapped($periodFields + ['MuseumTxt'=>'<institution.name>'.$institution.'</institution.name>'], AxiellProfile::Vkc);
    check($x->evaluate('count(/record/production.period/notes)') === 0.0, 'MSK period translations leaked into another museum.');
}
echo "PASS: period terms and source notes retained without historical translations\n";

$selector = new PublicationSelector();
$record = static fn(string $museum, string $number, array $tags): RecordValues => new RecordValues('test', $number, ['Naam_bewaarinstelling::institution.name'=>[$museum], 'WebPublicationTxt::webpublication'=>$tags], [], [], []);
foreach (['Museum voor Schone Kunsten Gent'=>'mskObj', 'Musea Brugge'=>'musea_brugge', 'Mu.ZEE, Kunstmuseum aan zee'=>'muzee'] as $museum=>$set) {
    foreach ([
        [[], []], [['Extranet'], [$set]], [['VKC datahub'], ['vkc']],
        [['Extranet','VKC datahub'], [$set,'vkc']],
        [[' extranet ','vkc DATAHUB','Extranet'], [$set,'vkc']],
        [['Internet','Geen Extranet','VKC datahub niet toegestaan','Extranet;VKC datahub'], []],
    ] as [$flags, $expected]) {
        check($selector->select($record($museum,'TEST',$flags)) === $expected, 'Publication flags select the wrong sets for '.$museum);
    }
}
$bothFlags = ['WebPublicationTxt::webpublication'=>['Extranet','VKC datahub']];
check($selector->select($record('Museum voor Schone Kunsten Gent','S-40',[])) === [], 'An old MSK inventory match bypassed publication flags.');
check($selector->select($record('Museum voor Schone Kunsten Gent','NEW-TEST',['Extranet'])) === ['mskObj'], 'Old inventory allowlist still restricts MSK.');
check($selector->select($record('Musea Brugge','S-40',['Extranet'])) === ['musea_brugge'], 'Inventory collision changed institution routing.');
check($selector->select($record('Stad Oostende','TEST',['Extranet'])) === ['muzee'], 'Related institution omitted.');
check($selector->select($record('Groeningemuseum','LP000G03',['Extranet'])) === ['musea_brugge'], 'Confirmed Groeningemuseum routing lost.');
check($selector->select(new RecordValues('test','LP000G03',$bothFlags + ['Naam_bewaarinstelling::institution.name'=>['Groeningemuseum'],'__orgUnit'=>['org_32_TestMuseum']],[],[],[])) === ['muzee','vkc'], 'Explicit organisation unit must precede the fallback label.');
check($selector->select($record('Unlisted museum','TEST',['Extranet','VKC datahub'])) === [], 'Unknown institution guessed from flags.');
check($selector->select(new RecordValues('25842813','1949-AU-9-verso',[])) === [], 'Record override bypassed publication flags.');
check($selector->select(new RecordValues('25842813','1949-AU-9-verso',$bothFlags)) === ['mskObj','vkc'], 'Locally verified record without institution lost.');
check($selector->select(new RecordValues('25842813','NEW-NUMBER',$bothFlags)) === ['mskObj','vkc'], 'Renumbering changed a configured museum assignment.');
check($selector->select(new RecordValues('25842813','1949-AU-9-verso',$bothFlags + ['Naam_bewaarinstelling::institution.name'=>['Musea Brugge']])) === ['musea_brugge','vkc'], 'Record override replaced a current explicit institution.');

[$x] = mapped(['MuseumTxt'=>'<institution.name>Groeningemuseum</institution.name>', 'CollectionTxt'=>'<collection>Groeningemuseum</collection><collection>Prenten</collection>'], AxiellProfile::Brugge);
check($x->evaluate('string(/record/institution.name)') === 'Musea Brugge' && $x->evaluate('string(/record/institution.original_name)') === 'Groeningemuseum', 'Affiliate provider/original name lost.');
check($x->evaluate('count(/record/collection)') === 1.0 && $x->evaluate('string(/record/collection)') === 'Prenten', 'Institution placeholder mixed with actual collections.');

$dimension = '<Dimension><dimension.type>afmetingen object</dimension.type><dimension.value>10</dimension.value><dimension.unit>cm</dimension.unit><dimension.part>beeld</dimension.part><dimension.notes>Notitie</dimension.notes></Dimension>';
[$x] = mapped(['DimensionTxt'=>$dimension.'<dimension.free>10 x 20 x 30 cm (hxbxd)</dimension.free>']);
check($x->evaluate('count(/record/Dimension)') === 3.0 && $x->evaluate('string(/record/Dimension[dimension.type="diepte"]/dimension.value)') === '30', 'Explicit complete dimensions not recovered.');
check($x->evaluate('count(/record/Dimension[dimension.part="beeld"])') === 3.0 && $x->evaluate('count(/record/Dimension/dimension.notes)') === 1.0, 'Dimension context duplicated or lost.');
foreach (['11 x 20 cm (hxb)','10 x 20 mm (hxb)','10 x 20 cm','10 x 20 cm (hxb), met lijst','10 x 20 x 30 cm (hxb)'] as $free) {
    [$x] = mapped(['DimensionTxt'=>$dimension.'<dimension.free>'.$free.'</dimension.free>']);
    check($x->evaluate('count(/record/Dimension)') === 1.0, 'Ambiguous/conflicting dimensions were inferred: '.$free);
}
[$x] = mapped(['DimensionTxt'=>$dimension.$dimension.'<dimension.free>10 x 20 cm (hxb)</dimension.free>']);
check($x->evaluate('count(/record/Dimension)') === 2.0, 'Free dimensions assigned to an arbitrary repeated group.');

// Production export examples: SM001028 (Mu.ZEE) and 2023-GC (MSK).
$dimensions = '<Dimension><dimension.type>Hoogte x Breedte</dimension.type><dimension.value>12 x 15</dimension.value><dimension.unit>cm</dimension.unit><dimension.part>plaat</dimension.part><dimension.precision>exact</dimension.precision><dimension.notes>zonder kader</dimension.notes></Dimension>'
    .'<Dimension><dimension.type>Hoogte x Breedte x Diepte</dimension.type><dimension.value>21 x 18.1 x 3.9</dimension.value><dimension.unit>cm</dimension.unit><dimension.part>geheel</dimension.part></Dimension>'
    .'<Dimension><dimension.type>Diameter</dimension.type><dimension.value>8</dimension.value><dimension.unit>mm</dimension.unit><dimension.part>lijst</dimension.part><dimension.precision>circa</dimension.precision></Dimension>'
    .'<dimension.free>12 x 15 cm (hxb)</dimension.free>';
foreach (AxiellProfile::cases() as $profile) {
    [$x] = mapped(['DimensionTxt'=>$dimensions], $profile);
    check($x->evaluate('count(/record/Dimension)') === 6.0, 'Wrong dimension count for '.$profile->value);
    $expected = [
        ['hoogte', '12', 'cm', 'plaat', 'exact', 'zonder kader'],
        ['breedte', '15', 'cm', 'plaat', 'exact', 'zonder kader'],
        ['hoogte', '21', 'cm', 'geheel', '', ''],
        ['breedte', '18.1', 'cm', 'geheel', '', ''],
        ['diepte', '3.9', 'cm', 'geheel', '', ''],
        ['diameter', '8', 'mm', 'lijst', 'circa', ''],
    ];
    foreach ($expected as $index => $row) {
        foreach (['type','value','unit','part','precision','notes'] as $column => $field) {
            check($x->evaluate('string(/record/Dimension['.($index + 1).']/dimension.'.$field.')') === $row[$column], 'Dimension '.$field.' changed or moved to another part in '.$profile->value);
        }
    }
    check($x->evaluate('string(/record/dimension.free)') === '12 x 15 cm (hxb)', 'Free-text dimension changed.');
}
echo "PASS: compound dimensions in all four sets retain their axes, values, units and source-group context\n";

$normalizer = new App\Normalizer\DimensionNormalizer();
foreach ([
    ['Breedte x Hoogte', '15 x 12', ['breedte','hoogte'], ['15','12']],
    [' Diameter × Hoogte ', '0 × 12,5', ['diameter','hoogte'], ['0','12,5']],
    ['Hoogte x Breedte x Diepte', '0 x 20 x 0', ['hoogte','breedte','diepte'], ['0','20','0']],
    ['Hoogte', '-5', ['hoogte'], ['-5']],
    ['afmetingen object', '10 x 20', ['hoogte','breedte'], ['10','20']],
    [null, '10 x 20', ['hoogte','breedte'], ['10','20']],
] as [$type, $value, $types, $values]) {
    $result = $normalizer->normalize([$value], ['cm'], ['beeld'], $type);
    check(array_column($result, 'type') === $types && array_column($result, 'value') === $values, 'Incorrect dimension order, zero or decimal value: '.$value);
}
foreach (['Hoogte','Breedte','Diepte','Diameter','Dikte','Lengte','Gewicht'] as $type) {
    check($normalizer->normalize(['8'], type: $type)[0]['type'] === strtolower($type), 'Single type does not match Catmandu: '.$type);
}
$result = $normalizer->normalize(['10 x 20 mm'], ['cm'], type: 'Hoogte x Breedte');
check(array_column($result, 'value') === ['10','20'] && array_column($result, 'unit') === ['mm','mm'], 'Explicit trailing unit lost.');
foreach ([
    ['Hoogte x Breedte', '10 x 20 x 30'],
    ['Hoogte x Breedte x Diepte', '10 x 20'],
    ['Hoogte x Breedte x Diepte', '10 x x 20'],
    ['Hoogte x Breedte', '10 x'],
    ['Hoogte x Breedte', '10 x onbekend'],
    ['hoogte', '10 x 20'],
    ['Onbekend type', '10 x 20'],
    [null, 'extra groot'],
    [null, 'ca. 10 min. (projectie)'],
] as [$type, $value]) {
    check($normalizer->normalize([$value], ['cm'], ['beeld'], $type) === [
        ['type'=>$type, 'value'=>$value, 'unit'=>'cm', 'part'=>'beeld'],
    ], 'Ambiguous dimension was split or text was lost: '.$value);
}
echo "PASS: explicit dimension order, zeros, decimals and legacy formats; ambiguous measurements remain intact\n";
echo "PASS: four mapping profiles, source grouping, explicit title languages and overlapping publication selection\n";

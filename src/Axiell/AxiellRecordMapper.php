<?php

declare(strict_types=1);

namespace App\Axiell;

use App\Mapping\RecordValues;
use App\Mapping\DigitalReferenceValidator;
use App\Normalizer\CreatorNormalizer;
use App\Normalizer\DimensionNormalizer;
use App\Normalizer\LabelNormalizer;

final class AxiellRecordMapper
{
    private const AAT = 'http://vocab.getty.edu/page/aat/';
    private const TGN = 'http://vocab.getty.edu/page/tgn/';
    private const ICONCLASS = 'http://iconclass.org/';

    public function __construct(
        private readonly CreatorNormalizer $creatorNormalizer,
        private readonly DimensionNormalizer $dimensionNormalizer,
        private readonly LabelNormalizer $labelNormalizer,
        private readonly DigitalReferenceValidator $digitalReferenceValidator = new DigitalReferenceValidator(),
        private readonly MuseumGroups $museumGroups = new MuseumGroups(),
        private readonly IconclassFallback $iconclassFallback = new IconclassFallback(),
    ) {
    }

    public function map(RecordValues $record, AxiellProfile $profile = AxiellProfile::Vkc): AxiellRecord
    {
        $elements = [];
        $warnings = [];
        $museum = $this->museumGroups->profile($record);
        $sourceInstitution = $this->first($record, 'Naam_bewaarinstelling::institution.name');

        $this->addText($elements, 'object_number', $this->first($record, 'Objectnummer::object_number'));
        $this->addText($elements, 'priref', $record->sourceIdentifier);
        $this->addNode($elements, 'institution.name', [
            AxiellElement::text('name', $museum === null ? $sourceInstitution : $this->museumGroups->name($museum)),
            // Existing MSK fixes interpret language_script by position: French, then English.
            AxiellElement::text('language_script', $museum === null ? null : $this->museumGroups->translatedName($museum, 'fr')),
            AxiellElement::text('language_script', $museum === null ? null : $this->museumGroups->translatedName($museum, 'en')),
        ]);
        if ($museum !== null && $sourceInstitution !== $this->museumGroups->name($museum)) $this->addText($elements, 'institution.original_name', $sourceInstitution);
        $this->addText($elements, 'administration_name', $this->first($record, 'Bewaarinstelling_lokaal::administration_name'));
        $this->addCollections($elements, $record, $sourceInstitution ?? ($museum === null ? null : $this->museumGroups->name($museum)));
        $this->addObjectCategory($elements, $record);
        $this->addObjectNames($elements, $record);
        $this->addTitles($elements, $record, $warnings, $profile, $museum);
        $this->addDescriptions($elements, $record, $profile);
        $workPids = $this->addDigitalReferences($elements, $record, $warnings);
        $this->addCurrentLocations($elements, $record, $warnings);
        $this->addDimensions($elements, $record);
        $this->addProduction($elements, $record, $warnings, $profile);
        $this->addSimpleRows($elements, 'Production_date', $record, [
            'production.date.start' => 'Productiedatum::Production/production.date.start',
            'production.date.end' => 'Productiedatum::Production/production.date.end',
            'production.date.start.prec' => 'Productiedatum::Production/production.date.start.prec',
            'production.date.end.prec' => 'Productiedatum::Production/production.date.end.prec',
            'production.date.notes' => 'Productiedatum::Production/production.date.notes',
        ]);
        $this->addProductionPeriods($elements, $record);
        $this->addMaterials($elements, $record);
        $physicalDescription = $this->first($record, 'Physical_description_NL');
        $this->addText($elements, 'physical_description', $physicalDescription);
        // Both Mu.ZEE fixes read material_description. Only fall back when it is empty.
        $this->addText($elements, 'material_description', $this->first($record, 'material_description')
            ?? $this->first($record, 'MaterialDescriptionTxt::material_description')
            ?? $this->first($record, 'MaterialDescriptionTxt')
            ?? ($museum === AxiellProfile::Muzee ? $physicalDescription : null));
        $this->addTechniques($elements, $record);
        $this->addAcquisitions($elements, $record);
        $this->addText($elements, 'current_owner', $this->first($record, 'Herkomst_eigendom::current_owner'));
        $this->addAlternativeNumbers($elements, $record, $workPids, $warnings);
        $this->addSimpleRows($elements, 'Field_coll', $record, [
            'field_coll.number' => 'Alternatief_nummer::Field_coll/field_coll.number',
        ]);
        $this->addText($elements, 'number_of_parts', $this->first($record, 'Aantal_onderdelen::number_of_parts'));
        $this->addText($elements, 'part', $this->first($record, 'Onderdeel_nummer::part'));
        $this->addText($elements, 'copy_number', $this->first($record, 'Exemplaar_nummer::copy_number'));
        $this->addText($elements, 'edition', $this->first($record, 'Editie::edition'));
        $this->addText($elements, 'print_state', $this->first($record, 'PrintState::print_state'));
        $this->addText($elements, 'credit_line', $this->first($record, 'CreditLine::credit_line'));
        $fallback = $this->iconclassFallback->forRecord($museum, $record);
        $this->addGeneralMotifs($elements, $record, $fallback['general'] ?? []);
        $this->addSpecificMotifs($elements, $record, $fallback['specific'] ?? []);
        $this->addDepictedContent($elements, $record);
        $this->addObjectRelations($elements, $record);
        $this->addDocumentation($elements, $record);
        foreach ($this->values($record, 'Term_stijl::school_style') as $style) $this->addText($elements, 'school_style', $style);
        $this->addText($elements, 'notes', $this->first($record, 'Opmerkingen::notes'));
        $this->addSimpleRows($elements, 'Condition', $record, [
            'condition' => 'Toestand::Condition/condition',
            'condition.date' => 'Toestand::Condition/condition.date',
            'condition.notes' => 'Toestand::Condition/condition.notes',
            'condition.part' => 'Toestand::Condition/condition.part',
            'condition.check.name' => 'Toestand::Condition/condition.check.name',
        ]);
        $this->addInscriptions($elements, $record);
        $this->addSimpleRows($elements, 'Rights', $record, [
            'rights.notes' => 'Rechten::Rights/rights.notes',
            'rights.type' => 'Rechten::Rights/rights.type',
            'rights.start' => 'Rechten::Rights/rights.start',
            'rights.end' => 'Rechten::Rights/rights.end',
            'rights.consent_status' => 'Rechten::Rights/rights.consent_status',
            'rights.holder' => 'Rechten::Rights/rights.holder',
        ]);
        $this->addSimpleRows($elements, 'Reproduction', $record, [
            'reproduction.reference' => 'Reproductie::Reproduction/reproduction.reference',
            'reproduction.reference.lref' => 'Reproductie::Reproduction/reproduction.reference.lref',
            'reproduction.type' => 'Reproductie::Reproduction/reproduction.type',
            'reproduction.notes' => 'Reproductie::Reproduction/reproduction.notes',
            'reproduction.date' => 'Reproductie::Reproduction/reproduction.date',
            'reproduction.original_file_name' => 'Reproductie::Reproduction/reproduction.original_file_name',
            'reproduction.webpublication' => 'Reproductie::Reproduction/reproduction.webpublication',
        ]);
        $this->addExhibitions($elements, $record, $warnings, $profile);
        $this->addAdditionalGroups($elements, $record);
        $this->addContentDates($elements, $record);
        foreach ($this->values($record, 'WebPublicationTxt::webpublication') as $tag) $elements[] = $this->enumeration('webpublication', $tag);
        $elements = $this->enumerations($elements, $warnings);
        $elements = $this->addLocalReferences($profile->elements($elements), $museum, $profile);
        return new AxiellRecord($record->objectNumber, $record->sourceIdentifier, $elements, $warnings);
    }

    /** Keep synthetic keys only where the existing fixes group terms by ID. */
    private function addLocalReferences(array $elements, ?AxiellProfile $museum, AxiellProfile $profile): array
    {
        $fields = match ([$museum, $profile]) {
            [AxiellProfile::Muzee, AxiellProfile::Muzee] => [
                'object_category', 'production.period', 'content.motif.general', 'content.motif.specific', 'acquisition.method',
            ],
            [AxiellProfile::Brugge, AxiellProfile::Brugge] => [
                'object_category', 'production.period', 'content.motif.general',
            ],
            [AxiellProfile::Muzee, AxiellProfile::Vkc], [AxiellProfile::Brugge, AxiellProfile::Vkc] => ['content.motif.general'],
            default => [],
        };
        if ($fields === []) return $elements;

        if ($profile === AxiellProfile::Vkc) {
            $needsKeys = array_any($elements, static function (AxiellElement $element): bool {
                if ($element->name !== 'content.motif.general') return false;
                $sources = array_filter($element->children, static fn (AxiellElement $child): bool => $child->name === 'source');
                return $sources === [] || !array_all($sources, static fn (AxiellElement $source): bool => self::vocabularySource($source->value ?? '') === self::ICONCLASS);
            });
            if (!$needsKeys) return $elements;
            // Mixed lists need a key for every row: the fixes consume IDs by position.
        }

        $paired = [];
        foreach ($elements as $element) {
            $paired[] = $element;
            if (!in_array($element->name, $fields, true)) continue;
            $label = $element->value;
            foreach ($element->children as $child) if ($child->name === 'term') $label = $child->value;
            if ($label === null || $label === '') throw new \LogicException('Cannot associate a term without a label: '.$element->name);
            // Short opaque IDs stay stable across objects, profiles and rebuilds.
            $key = substr(hash('sha256', $museum->value."\0".$element->name."\0".$label), 0, 16);
            $paired[] = new AxiellElement($element->name.'.lref', $key);
        }
        return $paired;
    }

    private function addExhibitions(array &$elements, RecordValues $record, array &$warnings, AxiellProfile $profile): void
    {
        foreach ($this->rows($record, [
            'exhibition' => 'Tentoonstelling::Exhibition/exhibition',
            'exhibition.reference_number' => 'Tentoonstelling::Exhibition/exhibition.reference_number',
            'exhibition.catalogue_number' => 'Tentoonstelling::Exhibition/exhibition.catalogue_number',
            'exhibition.date.start' => 'Tentoonstelling::Exhibition/exhibition.date.start',
            'exhibition.date.end' => 'Tentoonstelling::Exhibition/exhibition.date.end',
            'exhibition.lref' => 'Tentoonstelling::Exhibition/exhibition.lref',
            'exhibition.date' => 'Tentoonstelling::Exhibition/exhibition.date',
            'exhibition.notes' => 'Tentoonstelling::Exhibition/exhibition.notes',
            'exhibition.organiser' => 'Tentoonstelling::Exhibition/exhibition.organiser',
            'exhibition.venue.place' => 'Tentoonstelling::Exhibition/exhibition.venue.place',
        ]) as $row) {
            if (count($row['exhibition.date']) === 1
                && preg_match('/^(\d{4}(?:-\d{2}){0,2})\s+-\s+(\d{4}(?:-\d{2}){0,2})$/D', trim($row['exhibition.date'][0]), $range) === 1
                && $this->creatorNormalizer->lifeDate($range[1]) !== null
                && $this->creatorNormalizer->lifeDate($range[2]) !== null
                && strcmp($range[1], $range[2]) <= 0) {
                $start = $row['exhibition.date.start'];
                $end = $row['exhibition.date.end'];
                if (($start === [] || $start === [$range[1]]) && ($end === [] || $end === [$range[2]])) {
                    $row['exhibition.date.start'] = [$range[1]];
                    $row['exhibition.date.end'] = [$range[2]];
                } else {
                    $warnings[] = ['field' => 'Tentoonstelling', 'message' => 'Exhibition date range conflicts with explicit bounds; source fields retained.'];
                }
            }
            $children = [];
            foreach ($row as $name => $values) array_push($children, ...$this->texts($name, $values));
            if ($profile === AxiellProfile::Msk) {
                foreach (['venue' => 'exhibition.venue.place', 'organiser' => 'exhibition.organiser'] as $node => $field) {
                    foreach ($row[$field] as $value) {
                        $this->addNode($children, 'exhibition', [
                            AxiellElement::node($node, [AxiellElement::text($node, $value)]),
                        ]);
                    }
                }
            }
            $this->addNode($elements, 'Exhibition', $children);
        }
    }

    private function addCollections(array &$elements, RecordValues $record, ?string $institution): void
    {
        foreach ($this->rows($record, $this->termPaths('Naam_collectie::collection', 'collection')) as $row) {
            if ($row['term'] !== [] && $row['term'] !== [$institution]) {
                $elements[] = $this->termElement('collection', $row);
            }
        }
    }

    private function addProductionPeriods(array &$elements, RecordValues $record): void
    {
        $paths = $this->termPaths('Periode::Production_period', 'production.period');
        $rows = $this->rows($record, $paths);
        if ($rows === []) {
            $rows = $this->rows($record, $this->termPaths('Periode::production.period', 'production.period'));
        }
        foreach ($rows as $row) {
            if ($row['term'] !== []) {
                $elements[] = $this->termElement('production.period', $row);
            }
        }
        foreach ($this->values($record, 'Periode::Production_period/production.period.notes') as $note) {
            $this->addText($elements, 'production.period.notes', $note);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addObjectCategory(array &$elements, RecordValues $record): void
    {
        $rows = $this->rows($record, [
            'term' => 'Term_objectcategorie::Object_category/object_category',
            'notes' => 'Term_objectcategorie::Object_category/object_category.notes',
        ]);
        foreach ($rows as $row) {
            $this->addNode($elements, 'object_category', [
                ...$this->texts('term', $row['term']),
                // A record note stays attached to its category, but is not a translation.
                ...$this->texts('object_category.notes', $row['notes']),
            ]);
        }
        if ($rows === []) {
            foreach (array_unique($this->values($record, 'Term_objectcategorie::object_category')) as $category) {
                $this->addNode($elements, 'object_category', [AxiellElement::text('term', $category)]);
            }
        }
        // An external URI is not a local Adlib authority record number.
        $this->addText($elements, 'object_category.uri', $this->first($record, 'Term_objectcategorie_uri::object_category.uri'));
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addObjectNames(array &$elements, RecordValues $record): void
    {
        foreach ($this->rows($record, $this->termPaths('Term_objectnaam::Object_name', 'object_name') + [
            'notes' => 'Term_objectnaam::Object_name/object_name.notes',
            'type' => 'Term_objectnaam::Object_name/object_name.type',
        ]) as $row) {
            $this->addNode($elements, 'Object_name', [
                $this->termElement('object_name', $row),
                ...$this->texts('object_name.notes', $row['notes']),
                ...$this->texts('object_name.type', $row['type']),
            ]);
        }
    }

    private function addInscriptions(array &$elements, RecordValues $record): void
    {
        $group = 'Opschrift::Inscription';
        $paths = [];
        foreach (['content', 'method', 'position', 'notes', 'description', 'interpretation', 'language', 'creator',
            'creator.role', 'translation', 'date', 'script', 'transliteration'] as $suffix) {
            $field = 'inscription.'.$suffix;
            $paths[$field] = $group.'/'.$field;
        }
        foreach ($this->rows($record, $paths + $this->termPaths($group, 'inscription.type')) as $row) {
            $children = [$this->termElement('inscription.type', $row)];
            foreach (array_keys($paths) as $field) {
                array_push($children, ...$this->texts($field, $row[$field]));
            }
            $this->addNode($elements, 'Inscription', $children);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addTitles(array &$elements, RecordValues $record, array &$warnings, AxiellProfile $profile, ?AxiellProfile $museum): void
    {
        // Both Mu.ZEE fixes use Title for the original and Titel_translation
        // for its alternatives. A Dutch translation is still a translation.
        $muzee = ($profile === AxiellProfile::Vkc ? $museum : $profile) === AxiellProfile::Muzee;
        // Only these museum fixes keep unlabelled titles as alternatives
        // without assigning a language based on their position.
        $allowUnlabelled = in_array($profile, [AxiellProfile::Msk, AxiellProfile::Muzee], true);
        $rows = $this->titleRows($record, 'Vertaalde_titel::Titel_translation', 'title.translation');
        if ($rows === []) $rows = $this->titleRows($record, 'Vertaalde_titel::Title');
        $translations = [];
        foreach ($rows as $row) {
            if ($row['title'] === []) continue;
            if ($allowUnlabelled && $row['title.language'] === []) {
                $translations[] = $row;
                continue;
            }
            $language = $this->labelNormalizer->explicitTitleLanguage($row['title.language']);
            if ($language === null) {
                $warnings[] = ['field' => 'Vertaalde_titel', 'message' => 'Translation omitted: missing, ambiguous or unsupported language label.'];
                continue;
            }
            $row['title.language'] = [$language];
            $translations[] = $row;
        }

        $titles = $this->titleRows($record, 'Titel_nl::Title');
        $notes = $this->values($record, 'Titel_opmerkingen::title.notes');
        $hasTitle = false;
        foreach ($titles as $title) {
            if (count($titles) === 1) $title['title.notes'] = array_values(array_unique([...$title['title.notes'], ...$notes]));
            $language = $this->labelNormalizer->explicitTitleLanguage($title['title.language']);
            $alternative = $muzee
                ? in_array('alternatieve titel', array_map('strtolower', $title['title.type']), true)
                : $language !== 'Nederlands';
            if ($title['title'] !== [] && $language !== null && $alternative) {
                $title['title.language'] = [$language];
                if (!in_array($title, $translations, true)) $translations[] = $title;
                continue;
            }
            if ($title['title'] !== []) $hasTitle = true;
            $children = [];
            foreach ($title as $name => $values) $children = [...$children, ...$this->texts($name, $values)];
            $this->addNode($elements, 'Title', $children);
        }
        // Unscoped notes must not be assigned to an arbitrary repeated title.
        if (count($titles) !== 1 && $notes !== []) $this->addNode($elements, 'Title', $this->texts('title.notes', $notes));

        $dutchTitles = [];
        foreach ($translations as $row) {
            $asTitle = !$muzee && ($row['title.language'][0] ?? null) === 'Nederlands';
            $children = [
                ...$this->texts($asTitle ? 'title' : 'title.translation', $row['title']),
                ...$this->texts('title.language', $row['title.language']),
                ...$this->texts('title.type', $row['title.type']),
                ...$this->texts('title.notes', $row['title.notes']),
            ];
            if ($asTitle) $this->addNode($dutchTitles, 'Title', $children);
            else $this->addNode($elements, 'Titel_translation', $children);
        }
        // Brugge prefers the explicit Dutch translation. Elsewhere it comes
        // first only when the remaining Title rows contain no actual title.
        $elements = $profile === AxiellProfile::Brugge || !$hasTitle
            ? [...$dutchTitles, ...$elements] : [...$elements, ...$dutchTitles];
    }

    /** @return list<array<string, list<string>>> */
    private function titleRows(RecordValues $record, string $group, string $textField = 'title'): array
    {
        return $this->rows($record, [
            'title' => $group.'/'.$textField,
            'title.type' => $group.'/title.type',
            'title.language' => $group.'/title.language',
            'title.notes' => $group.'/title.notes',
        ]);
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addDescriptions(array &$elements, RecordValues $record, AxiellProfile $profile): void
    {
        $isMsk = $profile === AxiellProfile::Msk || ($profile === AxiellProfile::Vkc && $this->isMsk($record));
        $rows = $this->rows($record, [
            'description' => 'Beschrijving::Description/description',
            'description.name' => 'Beschrijving::Description/description.name',
            'description.date' => 'Beschrijving::Description/description.date',
            'description.language' => 'Beschrijving::Description/description.language',
        ], keepDuplicates: $isMsk);

        // The Mu.ZEE VKC fix labels its first row as Dutch, even without a source language.
        if ($rows !== [] && $profile === AxiellProfile::Vkc && $this->museumGroups->profile($record) === AxiellProfile::Muzee) {
            $dutch = array_find_key($rows, fn (array $row): bool => count($row['description.language']) === 1
                && $this->labelNormalizer->titleLanguage($row['description.language'][0]) === 'Nederlands');
            if ($dutch === null) {
                $elements[] = new AxiellElement('Description', null, [new AxiellElement('description', '')]);
            } else {
                $first = $rows[$dutch];
                unset($rows[$dutch]);
                array_unshift($rows, $first);
            }
        }

        $position = 0;
        $fallback = ['nl', 'fr', 'en', 'de'];
        foreach ($rows as $row) {
            if ($isMsk && $row['description'] !== []) {
                if ($row['description.language'] !== []) {
                    $row['description.language'] = [$this->labelNormalizer->descriptionLanguageCode($row['description.language'])];
                } elseif (isset($fallback[$position])) {
                    $row['description.language'] = [$fallback[$position]];
                }
                ++$position;
            }
            $children = [];
            foreach ($row as $name => $values) array_push($children, ...$this->texts($name, $values));
            $this->addNode($elements, 'Description', $children);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addDigitalReferences(array &$elements, RecordValues $record, array &$warnings): array
    {
        $workPids = [];
        foreach ($this->rows($record, [
            'url' => 'Persistente_uri::Digital_reference/digital_reference',
            'description' => 'Persistente_uri::Digital_reference/digital_reference.description',
        ]) as $row) {
            $description = $row['description'][0] ?? '';
            if (count($row['description']) > 1) {
                $warnings[] = ['field' => 'Persistente_uri', 'message' => 'Multiple identifier types in one reference; omitted pending review.'];
                continue;
            }
            foreach ($row['url'] as $url) {
                $problem = $this->digitalReferenceValidator->problem($url, $description, $this->values($record, 'Objectnummer::object_number'));
                if ($problem !== null) {
                    $warnings[] = ['field' => 'Persistente_uri', 'message' => $description.': '.$problem];
                    continue;
                }
                $this->addNode($elements, 'Digital_reference', [
                    AxiellElement::text('digital_reference', $url),
                    AxiellElement::text('digital_reference.description', $description),
                ]);
                if ($description === 'workpid') {
                    $workPids[] = $url;
                }
            }
        }

        return array_values(array_unique($workPids));
    }

    /** @param list<string> $workPids */
    private function addAlternativeNumbers(array &$elements, RecordValues $record, array $workPids, array &$warnings): void
    {
        $existingWorkPids = [];
        foreach ($this->rows($record, [
            'alternative_number' => 'Alternatief_nummer::Alternative_number/alternative_number',
            'alternative_number.type' => 'Alternatief_nummer::Alternative_number/alternative_number.type',
            'alternative_number.date' => 'Alternatief_nummer::Alternative_number/alternative_number.date',
            'alternative_number.institution' => 'Alternatief_nummer::Alternative_number/alternative_number.institution',
        ]) as $row) {
            $pidTypes = array_intersect($row['alternative_number.type'], ['workpid', 'datapid', 'representationpid']);
            if ($pidTypes !== []) {
                if (count($row['alternative_number.type']) !== 1) {
                    $warnings[] = ['field' => 'Alternatief_nummer', 'message' => 'Ambiguous identifier type; reference omitted pending review.'];
                    continue;
                }
                $type = $row['alternative_number.type'][0];
                $valid = [];
                foreach ($row['alternative_number'] as $url) {
                    $problem = $this->digitalReferenceValidator->problem($url, $type, $this->values($record, 'Objectnummer::object_number'));
                    if ($problem !== null) {
                        $warnings[] = ['field' => 'Alternatief_nummer', 'message' => $type.': '.$problem];
                    } else {
                        $valid[] = $url;
                    }
                }
                if ($valid === []) {
                    continue;
                }
                $row['alternative_number'] = $valid;
                if ($type === 'workpid') {
                    $existingWorkPids = [...$existingWorkPids, ...$valid];
                }
            }
            $children = [];
            foreach ($row as $field => $values) {
                $children = [...$children, ...$this->texts($field, $values)];
            }
            $this->addNode($elements, 'Alternative_number', $children);
        }
        // Both MSK DataHub fixes read workPIDs here, not from Digital_reference.
        if ($this->isMsk($record)) {
            foreach (array_diff($workPids, $existingWorkPids) as $url) {
                $this->addNode($elements, 'Alternative_number', [
                    AxiellElement::text('alternative_number', $url),
                    AxiellElement::text('alternative_number.type', 'workpid'),
                ]);
            }
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addCurrentLocations(array &$elements, RecordValues $record, array &$warnings): void
    {
        $rows = $this->rows($record, [
            'value' => 'Huidige_standplaats::Current_location/current_location',
            'context' => 'Huidige_standplaats::Current_location/current_location.context',
            'lref' => 'Huidige_standplaats::Current_location/current_location.lref',
            'type' => 'Huidige_standplaats::Current_location/current_location.type',
            'date' => 'Huidige_standplaats::Current_location/current_location.date',
            'notes' => 'Huidige_standplaats::Current_location/current_location.notes',
            'op' => 'Huidige_standplaats::Current_location/op',
        ]);

        foreach ($rows as $row) {
            $public = [];
            foreach (array_merge(...array_map(static fn (string $value): array => explode(';', $value), $row['op'])) as $value) {
                $value = trim($value);
                if ($value === '') continue;
                $label = $this->labelNormalizer->publicLocation($value);
                if ($label === null) {
                    $warnings[] = ['field' => 'Huidige_standplaats', 'message' => 'Unrecognised public location omitted: '.$value];
                } else {
                    $public[] = $label;
                }
            }
            $this->addNode($elements, 'Current_location', [
                AxiellElement::node('current_location', [
                    ...$this->texts('name', $row['value']),
                    ...$this->texts('op', $public),
                ]),
                ...$this->texts('current_location.context', $row['context']),
                ...$this->texts('current_location.lref', $row['lref']),
                ...$this->texts('current_location.type', $row['type']),
                ...$this->texts('current_location.date', $row['date']),
                ...$this->texts('current_location.notes', $row['notes']),
            ]);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addDimensions(array &$elements, RecordValues $record): void
    {
        $rows = $this->rows($record, [
            'value' => 'Afmeting::Dimension/dimension.value',
            'unit' => 'Afmeting::Dimension/dimension.unit',
            'part' => 'Afmeting::Dimension/dimension.part',
            'type' => 'Afmeting::Dimension/dimension.type',
            'precision' => 'Afmeting::Dimension/dimension.precision',
            'notes' => 'Afmeting::Dimension/dimension.notes',
        ]);
        $free = $this->first($record, 'Afmeting::dimension.free');
        $recovered = $this->dimensionNormalizer->fromExplicitFreeText($free);
        if (count($rows) === 1 && $recovered !== [] && count($rows[0]['value']) === 1
            && in_array($rows[0]['type'][0] ?? '', ['', 'afmetingen object', 'hoogte'], true)
            && str_replace(',', '.', $rows[0]['value'][0]) === $recovered[0]['value']
            && ($rows[0]['unit'] === [] || $rows[0]['unit'] === [$recovered[0]['unit']])) {
            foreach ($recovered as $index => $dimension) {
                $this->addNode($elements, 'Dimension', [
                    AxiellElement::text('dimension.type', $dimension['type']),
                    AxiellElement::text('dimension.unit', $dimension['unit']),
                    AxiellElement::text('dimension.value', $dimension['value']),
                    ...$this->texts('dimension.part', $rows[0]['part']),
                    ...$this->texts('dimension.notes', $index === 0 ? $rows[0]['notes'] : []),
                    ...$this->texts('dimension.precision', $index === 0 ? $rows[0]['precision'] : []),
                ]);
            }
            $rows = [];
        }
        foreach ($rows as $row) {
            $type = $row['type'][0] ?? null;
            // Some duration rows have an empty type, but explicitly start their notes with "duur".
            // Keep the value, unit and notes unchanged; do not infer a type from an arbitrary number.
            if ($type === null && array_any($row['notes'], static fn (string $note): bool => preg_match('/^\h*duur\h*(?:\R|$)/iu', $note) === 1)) {
                $type = 'duur';
            }
            foreach ($row['value'] as $value) {
                foreach ($this->dimensionNormalizer->normalize([$value], $row['unit'], $row['part'], $type) as $dimension) {
                    $this->addNode($elements, 'Dimension', [
                        AxiellElement::text('dimension.type', $dimension['type']),
                        AxiellElement::text('dimension.unit', $dimension['unit']),
                        AxiellElement::text('dimension.value', $dimension['value']),
                        AxiellElement::text('dimension.part', $dimension['part']),
                        ...$this->texts('dimension.precision', array_values(array_unique([...$row['precision'], ...($dimension['precision'] ?? [])]))),
                        ...$this->texts('dimension.notes', array_values(array_unique([...$row['notes'], ...($dimension['notes'] ?? [])]))),
                    ]);
                }
            }
        }

        $display = array_values(array_unique($this->values($record, 'Afmeting::dimension.free')));
        $this->addText($elements, 'dimension.free', $display === [] ? null : implode('; ', $display));
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addProduction(array &$elements, RecordValues $record, array &$warnings, AxiellProfile $profile): void
    {
        $group = 'Naam_vervaardiger::Production';
        $paths = $this->termPaths($group, 'creator.role') + ['name' => $group.'/creator'];
        foreach (['lref', 'fr', 'en', 'url', 'source', 'source.number', 'place', 'qualifier', 'history', 'role.notes'] as $field) {
            $paths['creator.'.$field] = $group.'/creator.'.$field;
        }
        foreach (['birth', 'death'] as $event) {
            $place = $event.'.place';
            foreach ($this->termPaths($group, $place) as $field => $path) {
                $paths[$place.'.'.$field] = $path;
            }
            $paths[$place.'.lref'] = $group.'/'.$place.'.lref';
            foreach (['start', 'end', 'precision'] as $part) {
                $paths[$event.'.date.'.$part] = $group.'/'.$event.'.date.'.$part;
            }
        }
        $rows = $this->rows($record, $paths);
        $places = [];
        foreach ($this->rows($record, $this->termPaths('Naam_plaats_vervaardiging::production.place', 'production.place')) as $place) {
            if ($place['term'] !== []) {
                $label = $this->labelNormalizer->productionPlace($place['term'][0]);
                if (count($place['source']) === 1 && self::vocabularySource($place['source'][0]) === self::TGN
                    && preg_match('/^(.+), (\d{7})$/D', $label, $parts) === 1
                    && ($place['term.number'] === [] || $place['term.number'] === [$parts[2]])) {
                    // Some report labels include the TGN number after the place name.
                    $label = $parts[1];
                    $place['term'] = [$label];
                    $place['term.number'] = [$parts[2]];
                }
                $places[$label][] = $this->termElement('production.place', $place);
            }
        }
        $attached = [];
        $isMsk = $profile === AxiellProfile::Msk || $this->isMsk($record);
        foreach ($rows as $row) {
            $creator = [
                ...$this->texts('name', $row['name']),
                ...$this->languageSlots('language_script', $row['creator.fr'], $row['creator.en']),
                ...$this->creatorSources($row, $isMsk),
            ];
            $dates = [];
            foreach (['birth', 'death'] as $event) {
                $place = $event.'.place';
                $placeValues = [];
                foreach (['term', 'fr', 'en', 'source', 'term.number'] as $field) {
                    $placeValues[$field] = $row[$place.'.'.$field];
                }
                $creator[] = $this->termElement($place, $placeValues);
                array_push($creator, ...$this->texts($place.'.lref', $row[$place.'.lref']));
                foreach (['start', 'end'] as $part) {
                    $field = $event.'.date.'.$part;
                    $source = $row[$field] === [] ? null : implode(';', $row[$field]);
                    $dates[$field] = $this->creatorNormalizer->lifeDate($source);
                    if ($source !== null && $dates[$field] === null) {
                        $warnings[] = ['field' => 'Naam_vervaardiger', 'message' => 'Ambiguous or invalid '.$field.' omitted for '.implode(', ', $row['name']).': '.$source];
                    }
                    $this->addText($creator, $field, $dates[$field]);
                }
                $creator = [...$creator, ...$this->texts($event.'.date.precision', $row[$event.'.date.precision'])];
            }
            $creatorPlaces = [];
            if ($profile === AxiellProfile::Msk && count($row['name']) === 1) {
                $labels = $row['creator.place'];
                if ($labels === [] && count($rows) === 1 && count($places) === 1) {
                    $labels = array_keys($places);
                }
                foreach ($labels as $label) {
                    if (isset($places[$label])) {
                        array_push($creatorPlaces, ...$places[$label]);
                        $attached[$label] = true;
                    } else {
                        $creatorPlaces[] = AxiellElement::node('production.place', [AxiellElement::text('term', $label)]);
                    }
                }
            }
            $this->addNode($elements, 'Production', [
                AxiellElement::node('creator', $creator),
                // Keep the source MuseumPlus link; it is not a legacy Adlib ID.
                ...$this->texts('creator.lref', $row['creator.lref']),
                AxiellElement::text('creator.date_of_birth', $dates['birth.date.start']),
                AxiellElement::text('creator.date_of_death', $dates['death.date.start']),
                $this->termElement('creator.role', $row),
                ...$this->texts('creator.qualifier', $row['creator.qualifier']),
                ...$this->texts('creator.history', $row['creator.history']),
                ...$this->texts('creator.role.notes', $row['creator.role.notes']),
                ...$this->texts('creator.place', $row['creator.place']),
                ...$creatorPlaces,
            ]);
        }
        $unattached = array_diff_key($places, $attached);
        foreach ($unattached as $matches) {
            foreach ($matches as $place) {
                $this->addNode($elements, 'Production', AxiellProfile::flattenTerm($place));
            }
        }
        if ($profile === AxiellProfile::Msk && $unattached !== []) {
            $warnings[] = ['field' => 'Naam_plaats_vervaardiging', 'message' => 'Object-level production place retained without an explicit or unambiguous creator association.'];
        }
        $this->addSimpleRows($elements, 'Production', $record, [
            'production.notes' => 'ProductionNotesTxt::Production/production.notes',
        ]);
    }

    /**
     * @param array<string, list<string>> $row
     * @return list<AxiellElement>
     */
    private function creatorSources(array $row, bool $msk): array
    {
        $elements = [];
        $urls = $row['creator.url'];
        $websites = [];
        $pairs = [];
        foreach ($row['creator.source'] as $index => $source) {
            $pairs[] = [$source, $row['creator.source.number'][$index] ?? ''];
        }
        foreach ($urls as $url) {
            $pairs[] = [$url, ''];
        }

        foreach ($pairs as [$source, $number]) {
            if ($source === '') {
                $this->addText($elements, 'source.number', $number);
                continue;
            }
            $authority = $this->creatorNormalizer->authority($source, $number);
            $website = $number === '' ? $this->creatorNormalizer->website($source) : null;
            if ($authority !== null && $authority['number'] !== '') {
                $elements[$authority['base'].$authority['number']] = AxiellElement::node('Source', [
                    AxiellElement::text('source', $msk ? $authority['name'] : $authority['base']),
                    AxiellElement::text('source.number', $authority['number']),
                ]);
                if ($website !== null) {
                    $urls[] = $source;
                }
            } elseif ($number !== '') {
                // Other references must not be interpreted as website URLs by the fixes.
                $this->addNode($elements, 'source.reference', [
                    AxiellElement::text('source', $source),
                    AxiellElement::text('source.number', $number),
                ]);
            } elseif ($authority === null && $website !== null) {
                $urls[] = $source;
                if (!$msk) {
                    $websites[$website] = AxiellElement::node('Source', [AxiellElement::text('source', $website)]);
                }
            } elseif (!in_array($source, $row['creator.url'], true)) {
                $this->addText($elements, 'source', $source);
            }
        }

        return [...array_values($elements), ...$this->texts('url', array_unique($urls)), ...array_values($websites)];
    }

    private function addDepictedContent(array &$elements, RecordValues $record): void
    {
        foreach (['person' => 'ContentPersonTxt', 'subject' => 'ContentSubjectTxt'] as $kind => $source) {
            $root = 'Content_'.$kind;
            $fields = $kind === 'person'
                ? ['content.person.name', 'content.person.name.lref', 'content.person.name.type', 'content.person.note', 'content.person.position']
                : ['content.subject', 'content.subject.lref', 'content.subject.type', 'content.subject.name', 'content.subject.note', 'content.subject.position', 'content.subject.source', 'content.subject.term.number'];
            $paths = [];
            foreach ($fields as $field) $paths[$field] = $source.'::'.$root.'/'.$field;
            $this->addSimpleRows($elements, $root, $record, $paths);
        }
    }

    private function addObjectRelations(array &$elements, RecordValues $record): void
    {
        foreach ([
            'Parts' => ['parts_reference', 'parts_reference.lref', 'parts.title', 'parts.notes'],
            'Part_of' => ['part_of_reference', 'part_of_reference.lref', 'part_of.title', 'part_of.notes'],
            'Related_object' => ['related_object.reference', 'related_object.reference.lref', 'related_object.title', 'related_object.association', 'related_object.association.fr', 'related_object.association.en', 'related_object.notes'],
        ] as $root => $fields) {
            $paths = [];
            foreach ($fields as $field) $paths[$field] = 'RelationsTxt::'.$root.'/'.$field;
            foreach ($this->rows($record, $paths) as $row) {
                // Do not invent links, reverse links or record identifiers from titles alone.
                if ($row[$fields[0]] === []) continue;
                $children = [];
                foreach ($row as $field => $values) array_push($children, ...$this->texts($field, $values));
                $this->addNode($elements, $root, $children);
            }
        }
    }

    private function addAdditionalGroups(array &$elements, RecordValues $record): void
    {
        $groups = [
            'Owner_history' => ['OwnerHistoryTxt', ['owner_hist.owner','owner_hist.owner.lref','owner_hist.acquired_from','owner_hist.acquisition.method','owner_hist.date.start','owner_hist.date.end','owner_hist.price','owner_hist.place','owner_hist.notes']],
            'Associated_person' => ['Associatie_persoon', ['association.person','association.person.lref','association.person.type','association.person.association','association.person.association.lref','association.person.date.start','association.person.date.end','association.person.note']],
            'Associated_period' => ['AssociationPeriodTxt', ['association.period','association.period.lref','association.period.date.start','association.period.date.end']],
            'Associated_subject' => ['AssociationSubjectTxt', ['association.subject','association.subject.lref','association.subject.type','association.subject.name','association.subject.association','association.subject.note','association.subject.date.start']],
        ];
        foreach ($groups as $root => [$source, $fields]) {
            $sourceRoot = $root;
            if ($root === 'Associated_person' && !isset($record->groupsByPath[$source.'::'.$root])) $sourceRoot = 'Association_person';
            $paths = [];
            foreach ($fields as $field) $paths[$field] = $source.'::'.$sourceRoot.'/'.$field;
            $this->addSimpleRows($elements, $root, $record, $paths);
        }
    }

    private function addContentDates(array &$elements, RecordValues $record): void
    {
        foreach (['period', 'start', 'end', 'note', 'position'] as $field) {
            foreach ($this->values($record, 'ContentDateTxt::content.date.'.$field) as $value) $this->addText($elements, 'content.date.'.$field, $value);
        }
    }

    /** Structural enum slots required by the fixes, not historical translations. */
    private function enumeration(string $name, string $value): AxiellElement
    {
        $label = match ($value) {
            'eigen afgebeelde locatie', 'afgebeelde locatie (eigen term)' => 'geografie',
            'eigen afgebeelde gebeurtenis' => 'activiteit',
            'afgebeelde gebeurtenis' => 'gebeurtenis',
            default => $value,
        };
        // The MSK fix reads the Dutch value at index 2. Never fill the English
        // or neutral-code positions from a former Axiell export.
        return new AxiellElement($name, null, [
            new AxiellElement('value', '', [], ['lang' => 'neutral']),
            new AxiellElement('value', '', [], ['lang' => '0']),
            new AxiellElement('value', $label, [], ['lang' => '1']),
        ]);
    }

    private function enumerations(array $elements, array &$warnings): array
    {
        $types = ['Content_person' => 'content.person.name.type', 'Content_subject' => 'content.subject.type',
            'Associated_person' => 'association.person.type', 'Associated_subject' => 'association.subject.type',
            'Rights' => 'rights.consent_status', 'Reproduction' => 'reproduction.webpublication'];
        foreach ($elements as $index => $element) {
            $type = $types[$element->name] ?? '';
            $children = [];
            foreach ($element->children as $child) {
                if ($child->name === $type && $child->value !== null) {
                    if (in_array($child->value, ['institution', 'eigen afgebeeld object'], true)) {
                        $warnings[] = ['field' => $type, 'message' => 'Ambiguous source type retained without guessing: '.$child->value];
                        $child = new AxiellElement($type, null, [new AxiellElement('value', $child->value, [], ['lang' => 'source'])]);
                    } else {
                        $child = $this->enumeration($type, $child->value);
                    }
                }
                $children[] = $child;
            }
            $elements[$index] = new AxiellElement($element->name, $element->value, $children, $element->attributes);
        }
        return $elements;
    }

    private function addDocumentation(array &$elements, RecordValues $record): void
    {
        $fields = ['documentation.title', 'documentation.title.lref', 'documentation.title.lead_word', 'author.name', 'publisher', 'place_of_publication', 'year_of_publication', 'documentation.page_reference', 'documentation.notes'];
        $paths = [];
        foreach ($fields as $field) $paths[$field] = 'DocumentationTxt::Documentation/'.$field;
        foreach ($this->rows($record, $paths) as $row) {
            $this->addNode($elements, 'Documentation', [
                AxiellElement::node('documentation.title', [
                    ...$this->texts('title', $row['documentation.title']),
                    ...array_map(static fn (string $name) => AxiellElement::node('Author', [AxiellElement::text('author.name', $name)]), $row['author.name']),
                    // The fix formats scalar lists. The report supplies these as
                    // independent fields of the publication, without publisher/place pairs.
                    AxiellElement::node('Publisher', [
                        AxiellElement::text('publisher', implode('; ', $row['publisher'])),
                        AxiellElement::text('place_of_publication', implode('; ', $row['place_of_publication'])),
                        AxiellElement::text('year_of_publication', implode('; ', $row['year_of_publication'])),
                    ]),
                ]),
                ...$this->texts('documentation.title.lref', $row['documentation.title.lref']),
                ...$this->texts('documentation.title.lead_word', $row['documentation.title.lead_word']),
                ...$this->texts('documentation.page_reference', $row['documentation.page_reference']),
                ...$this->texts('documentation.notes', $row['documentation.notes']),
            ]);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addMaterials(array &$elements, RecordValues $record): void
    {
        $rows = $this->rows($record, $this->termPaths('Term_materiaal::Material', 'material') + [
            'term.code' => 'Term_materiaal::Material/material.term.code',
            'part' => 'Term_materiaal::Material/material.part',
            'notes' => 'Term_materiaal::Material/material.notes',
        ]);

        foreach ($rows as $row) {
            $this->addNode($elements, 'Material', [
                $this->termElement('material', $row, $this->texts('term.code', $row['term.code'])),
                ...$this->texts('material.part', $row['part']),
                ...$this->texts('material.notes', $row['notes']),
            ]);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addTechniques(array &$elements, RecordValues $record): void
    {
        foreach ($this->rows($record, $this->termPaths('Term_techniek::Technique', 'technique') + [
            'technique.part' => 'Term_techniek::Technique/technique.part',
            'technique.notes' => 'Term_techniek::Technique/technique.notes',
        ]) as $row) {
            $this->addNode($elements, 'Technique', [
                $this->termElement('technique', $row),
                ...$this->texts('technique.part', $row['technique.part']),
                ...$this->texts('technique.notes', $row['technique.notes']),
            ]);
        }
    }

    private function addAcquisitions(array &$elements, RecordValues $record): void
    {
        $paths = [
            'acquisition.source' => 'Verwerving::Acquisition_source/acquisition.source',
            'acquisition.date' => 'Verwerving::Acquisition_source/acquisition.date',
            'acquisition.place' => 'Verwerving::Acquisition_source/acquisition.place',
        ];
        foreach ($this->rows($record, $paths + $this->termPaths('Verwerving::Acquisition_source', 'acquisition.method')) as $row) {
            $method = $row['term'] === [] ? null : $this->termElement('acquisition.method', $row);
            $children = [$method];
            // Existing DataHub mappings consume acquisition methods at record level.
            if ($method !== null) {
                $elements[] = $method;
            }
            foreach (array_keys($paths) as $field) {
                foreach ($row[$field] as $value) {
                    if ($field === 'acquisition.source') {
                        $children[] = $this->authorityValue($record, $field, $value, 'name');
                    } else {
                        $this->addText($children, $field, $value);
                        // Existing DataHub mappings consume these at record level.
                        $elements[] = $field === 'acquisition.date'
                            ? AxiellElement::text($field, $value)
                            : $this->authorityValue($record, $field, $value);
                    }
                }
            }
            $this->addNode($elements, 'Acquisition_source', $children);
        }
    }

    /** MSK's local DataHub mapping expects authority nodes for these fields. */
    private function authorityValue(RecordValues $record, string $name, string $value, string $child = 'term'): ?AxiellElement
    {
        return $this->isMsk($record)
            ? AxiellElement::node($name, [AxiellElement::text($child, $value)])
            : AxiellElement::text($name, $value);
    }

    private function isMsk(RecordValues $record): bool
    {
        return $this->museumGroups->profile($record) === AxiellProfile::Msk;
    }

    private function addSpecificMotifs(array &$elements, RecordValues $record, array $fallback): void
    {
        $group = 'Term_motief_specifiek::Content_motif_specific';
        $rows = $this->rows($record, [
            'source' => $group.'/source',
            'term.number' => $group.'/term.number',
            'broader_term' => $group.'/broader_term',
        ] + $this->termPaths($group, 'content.motif.specific'));
        if ($rows === []) {
            $rows = $this->rows($record, $this->termPaths('Term_motief_specifiek::content.motif.specific', 'content.motif.specific'));
        }
        foreach ($this->withIconclassFallback($rows, $fallback) as $row) {
            if ($row['term'] !== []) {
                $elements[] = $this->termElement('content.motif.specific', $row, $this->texts('broader_term', $row['broader_term'] ?? []));
            }
        }
    }

    private function addGeneralMotifs(array &$elements, RecordValues $record, array $fallback): void
    {
        $field = 'content.motif.general';
        $rows = $this->rows($record, $this->termPaths('Term_motief_algemeen::'.$field, $field));
        foreach ($this->withIconclassFallback($rows, $fallback) as $row) {
            if ($row['term'] !== []) {
                $codes = array_any($row['source'], static fn (string $source): bool => self::vocabularySource($source) === self::ICONCLASS)
                    ? $this->texts('term.code', $row['term.code'] ?? $row['term.number'])
                    : [];
                $elements[] = $this->termElement($field, $row, $codes);
            }
        }
    }

    /** Only fill a unique motif with no identifiers other than explicitly attributed AAT numbers. */
    private function withIconclassFallback(array $rows, array $fallback): array
    {
        if ($fallback === []) return $rows;

        $matches = [];
        foreach ($rows as $index => $row) {
            foreach ($row['term'] as $label) {
                $term = AxiellElement::clean($label);
                if (isset($fallback[$term])) $matches[$term][] = $index;
            }
        }
        foreach ($matches as $term => $indices) {
            if (count($indices) !== 1) continue;
            $index = $indices[0];
            $row = $rows[$index];
            if (count($row['term']) !== 1) continue;

            $sources = array_map(self::vocabularySource(...), $row['source']);
            if (array_diff($sources, [self::ICONCLASS, self::AAT]) !== []) continue;
            if ($row['term.number'] !== [] && (!in_array(self::AAT, $sources, true)
                || !array_all($row['term.number'], static fn (string $id): bool => preg_match('/^300\d{6}$/D', $id) === 1))) {
                continue;
            }
            if (!in_array(self::ICONCLASS, $sources, true)) $rows[$index]['source'][] = self::ICONCLASS;
            $rows[$index]['term.number'][] = $fallback[$term];
            $rows[$index]['term.code'] = [$fallback[$term]];
        }

        return $rows;
    }

    /** @return array<string, string> */
    private function termPaths(string $group, string $field): array
    {
        $base = $group.'/'.$field;

        return ['term' => $base, 'fr' => $base.'.fr', 'en' => $base.'.en', 'source' => $base.'.source', 'term.number' => $base.'.term.number'];
    }

    private function termElement(string $name, array $row, array $extra = []): ?AxiellElement
    {
        return AxiellElement::node($name, [
            ...$this->texts('term', $row['term']),
            ...$this->languageSlots('notes', $row['fr'], $row['en']),
            ...$this->vocabularyReferences($row['source'], $row['term.number'], $row['term.code'] ?? []),
            ...$extra,
        ]);
    }

    private function languageSlots(string $name, array $french, array $english): array
    {
        if ($french === [] && $english === []) {
            return [];
        }

        // Existing fixes read French at index 0 and English at index 1.
        return [
            AxiellElement::text($name, $french[0] ?? null) ?? new AxiellElement($name, ''),
            AxiellElement::text($name, $english[0] ?? null) ?? new AxiellElement($name, ''),
        ];
    }

    private static function vocabularySource(string $source): string
    {
        return match (true) {
            preg_match('~^(?:aat(?:\s*-?\s*(?:ned|getty))?|https?://vocab\.getty\.edu/(?:page/)?aat/?)$~iD', $source) === 1 => self::AAT,
            preg_match('~^(?:tgn|https?://vocab\.getty\.edu/(?:page/)?tgn/?)$~iD', $source) === 1 => self::TGN,
            preg_match('~^(?:iconclass|https?://iconclass\.org/?)$~iD', $source) === 1 => self::ICONCLASS,
            preg_match('~^https?://(?:www\.)?wikidata\.org/wiki/?$~iD', $source) === 1 => 'https://www.wikidata.org/wiki/',
            default => $source,
        };
    }

    private function vocabularyReferences(array $sources, array $numbers, array $codes): array
    {
        if (count($sources) === 1 && count($numbers) === 1 && str_contains($sources[0], ';')) {
            $sourceParts = array_map(trim(...), explode(';', $sources[0]));
            $numberParts = array_map(trim(...), explode(';', $numbers[0]));
            if (count($sourceParts) === count($numberParts) && !in_array('', [...$sourceParts, ...$numberParts], true)) {
                $sources = $sourceParts;
                $numbers = $numberParts;
            }
        }
        if (count($sources) === 1 && preg_match('~^(https?://vocab\.getty\.edu/(?:page/)?(?:aat|tgn)/)(\d+)$~iD', $sources[0], $uri) === 1
            && ($numbers === [] || $numbers === [$uri[2]])) {
            $sources = [$uri[1]];
            $numbers = [$uri[2]];
        }
        $sources = array_map(self::vocabularySource(...), $sources);
        if ($sources === []) {
            return $this->texts('term.number', $numbers);
        }
        $hasTermNumbers = $numbers !== [];
        $ids = $hasTermNumbers ? $numbers : $codes;

        $references = [];
        $usedSources = [];
        foreach ($ids as $index => $id) {
            if (count($sources) === 1) {
                $source = $sources[0];
            } elseif (in_array(self::ICONCLASS, $sources, true) && in_array(self::AAT, $sources, true)) {
                // The report can order AAT and Iconclass independently of their IDs.
                $source = preg_match('/^300\d{6}$/D', $id) === 1 ? self::AAT : self::ICONCLASS;
            } elseif (count($sources) === count($ids)) {
                $source = $sources[$index];
            } elseif (preg_match('/^300\d{6}$/D', $id) === 1 && in_array(self::AAT, $sources, true)) {
                $source = self::AAT;
            } else {
                $source = null;
            }
            if ($source === null) {
                $this->addText($references, $hasTermNumbers ? 'term.number.unlinked' : 'term.code.unlinked', $id);
                continue;
            }
            $this->addText($references, 'source', $source);
            if ($hasTermNumbers) {
                $this->addText($references, 'term.number', $id);
            }
            $usedSources[] = $source;
        }
        // Passing a base URL without its identifier would create a false concept ID.
        array_push($references, ...$this->texts('source.unlinked', array_diff($sources, $usedSources)));

        return $references;
    }

    /**
     * @param list<AxiellElement> $elements
     * @param array<string, string> $pathsByElementName
     */
    private function addSimpleRows(array &$elements, string $rootName, RecordValues $record, array $pathsByElementName): void
    {
        foreach ($this->rows($record, $pathsByElementName) as $row) {
            $children = [];

            foreach ($row as $elementName => $values) {
                $children = [...$children, ...$this->texts($elementName, $values)];
            }

            $this->addNode($elements, $rootName, $children);
        }
    }

    /**
     * @param list<AxiellElement> $elements
     * @param list<AxiellElement|null> $children
     */
    private function addNode(array &$elements, string $name, array $children): void
    {
        $element = AxiellElement::node($name, $children);

        if ($element !== null) {
            $elements[] = $element;
        }
    }

    /**
     * @param list<AxiellElement> $elements
     */
    private function addText(array &$elements, string $name, ?string $value): void
    {
        $element = AxiellElement::text($name, $value);

        if ($element !== null) {
            $elements[] = $element;
        }
    }

    private function first(RecordValues $record, string $path): ?string
    {
        return $this->values($record, $path)[0] ?? null;
    }

    /** @param list<string> $values
     *  @return list<AxiellElement>
     */
    private function texts(string $name, array $values): array
    {
        return array_values(array_filter(array_map(static fn (string $value): ?AxiellElement => AxiellElement::text($name, $value), $values)));
    }

    /**
     * @return list<string>
     */
    private function values(RecordValues $record, string $path): array
    {
        return array_values(array_filter(
            array_map(static fn (string $value): string => trim($value), $record->valuesByPath[$path] ?? []),
            static fn (string $value): bool => $value !== '',
        ));
    }

    /**
     * @param array<string, string> $pathsByName
     *
     * @return list<array<string, list<string>>>
     */
    private function rows(RecordValues $record, array $pathsByName, bool $keepDuplicates = false): array
    {
        $firstPath = reset($pathsByName);
        $group = substr($firstPath, 0, (int) strrpos($firstPath, '/'));
        $rows = [];
        $seen = [];
        foreach ($record->groupsByPath[$group] ?? [] as $sourceRow) {
            $row = [];
            foreach ($pathsByName as $name => $path) {
                $row[$name] = $sourceRow[$path] ?? [];
            }
            if (array_filter($row) === []) {
                continue;
            }

            if (!$keepDuplicates) {
                $key = serialize($row);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $rows[] = $row;
        }

        return $rows;
    }
}

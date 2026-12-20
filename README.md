# MuseumPlus OAI-adapter

De adapter haalt MuseumPlus op en bewaart de ongewijzigde responses. Per herkend
object maakt hij alleen de XML-versies die de publicatievlaggen toelaten.
De OAI-API leest deze opgeslagen versies. De afzonderlijke setformaten blijven
gericht op de bestaande Catmandu-fixes; `vkc.fix` wordt niet gebruikt.

## Importeren

Voer de beheercommando’s zelf uit op de bedoelde omgeving, vanuit deze projectmap.

```bash
php bin/console app:import-museumplus-records
```

Dit hervat een onvoltooide import met dezelfde instellingen en mappingversie,
of begint een nieuwe volledige ronde. Bij gewijzigde instellingen of mapping
begint het automatisch opnieuw vanaf nul. De reden verschijnt in het log.
De huidige OAI-dataset blijft beschikbaar totdat de nieuwe import klaar is.

- `--resume`: alleen hervatten; ontbrekende of onbruikbare voortgang geeft een fout. Na voltooiing gebeurt niets meer.
- `--restart`: tijdelijke import wissen en bij nul beginnen. Bestaande OAI-records en hun raw bronnen blijven beschikbaar tot de nieuwe import klaar is.
- `--batch-size=1000`: aantal bronobjecten per aanvraag; standaard 1000.

Bij een storing blijft de voortgang bewaard. Bij een lege HTTP 200-respons of
alleen witruimte halveert de import de batchgrootte maximaal drie keer op
dezelfde positie. Blijft de respons leeg of is de batch al één object groot,
dan stopt de import zonder die positie over te slaan. Je kan de import met
een kleinere batch hervatten via `--resume --batch-size=100`.

Ongeldige XML wordt waar mogelijk tot één object geïsoleerd. Overgeslagen
objecten staan in `museumplus_import_errors`.
Een lege import wordt niet gepubliceerd. De volgende standaardrun probeert
opnieuw vanaf nul. Dat gebeurt ook na een onderbroken reset, bij ontbrekende
voortgang of wanneer de tijdelijke records niet meer bij de voortgang passen.
Alleen de tijdelijke import wordt gewist; er worden nooit verschillende
mappingversies samengevoegd.

Voor een dagelijkse cronjob gebruik je het commando zonder `--resume`:

```cron
0 8 * * * cd /opt/museumplus-oai-adapter && php bin/console app:import-museumplus-records --no-interaction >> /opt/.repos/museumplus-oai-adapter/shared/log/import.log 2>&1
```

Een bestaande cronjob met `bin/resume-import.sh` blijft bruikbaar. Dit script
hervat met `--resume` en schrijft naar `~/museumplus-import.log`. Het is bedoeld
om één bestaande import af te werken, niet voor dagelijkse verversing of
automatisch herstarten na een mappingwijziging.

## Heropbouwen na een mappingwijziging

```bash
php bin/console app:rebuild-museumplus-records --replace
```

Berekent de publicatievlaggen en toegestane XML-versies uit de opgeslagen bron
voor alle huidige records, zonder MuseumPlus te benaderen. Vult een verse
`records_rebuild` in batches, met dezelfde kolommen en indexen als `records`.
Na controle van het aantal bronrecords vervangt één atomische tabelwissel de
actieve dataset. Tot dan blijft de API de huidige dataset lezen. Daarna wordt
de oude tabel `records_rebuild_old` verwijderd.

Raw bestanden, bron-XML, `records_import` en de
importvoortgang blijven behouden. Ingetrokken vlaggen verdwijnen uit de
OAI-uitvoer, ook als geen enkel bronrecord nog gepubliceerd mag worden.
Een volledig lege brontabel wordt geweigerd.

Bij een onderbreking: voer hetzelfde commando opnieuw uit. Het bouwt opnieuw
een lege `records_rebuild` op en draait een uitgevoerde tabelwissel nooit terug.
Een fout vóór de wissel laat de actieve tabel intact; na de wissel is de nieuwe
dataset actief. Voor crashbestendige tabelwissels op MariaDB is InnoDB met
[MariaDB 10.6.1 of nieuwer](https://mariadb.com/docs/server/reference/sql-statements/data-definition/rename-table) nodig.

Alleen voor herstel van een afgebroken oude import: voeg
`--source-table=records_import` toe. Dit vervangt de OAI-dataset door de aanwezige
stagingrecords, die onvolledig kunnen zijn.

## OAI-API

Gebruik `/oai` via HTTPS met HTTP Basic Auth en `metadataPrefix=oai_adlib`.
Dit geldt ook voor `/oai/`, localhost en iedere vervolgpagina. Een ontbrekende
of foutieve aanmelding geeft HTTP 401. De lege realm sluit aan bij de
EIZ-importer, die zijn inloggegevens zonder realm aan Catmandu doorgeeft.
Een aanvraag voor een andere bestaande set geeft HTTP 403. Zonder setfilter
zie je enkel de sets die aan het account zijn toegekend.

De `priref` is in alle sets het MuseumPlus-ID van het object. Een wijziging
van het inventarisnummer of de bewaarinstelling verandert dit nummer niet.
In de Adlib-XML staat alleen het eerste niet-lege `object_number` uit MuseumPlus.
De volgorde in de bron bepaalt de keuze, ook als de PID nog een oud nummer bevat.
De adapter controleert de URL en het type van de verwijzing. Alleen bij
een gedeelde dataPID kan het inventarisnummer de doorslag geven.

| Set | Identifier |
| --- | --- |
| `mskObj` | `mskobj:<priref>` |
| `musea_brugge` | `musea_brugge:<priref>` |
| `muzee` | `muzee:<priref>` |
| `vkc` | `vkc:<priref>` |

Voorbeeld: `/oai?verb=ListRecords&metadataPrefix=oai_adlib&set=mskObj`.
Volg daarna de `resumptionToken` met alleen dezelfde `verb` en de token.
`GetRecord` gebruikt de volledige identifier uit de header.
Ook `Identify`, `ListSets`, `ListMetadataFormats` en `ListIdentifiers` zijn beschikbaar.
GET, POST en datumfilters worden ondersteund.

### Eenmalige overstap van Axiell-identifiers

Herbouw de opgeslagen records met `php bin/console app:rebuild-museumplus-records --replace`
of laat de volgende volledige import afronden. Bij de tabelwissel krijgen de
OAI-headers en de XML tegelijk de nieuwe identifiers. De bestaande kolom
`axiell_priref` indexeert het nummer in de gepubliceerde XML. Er is geen
nieuwe databasemigratie nodig.

Start daarna per set een volledige ophaling. De adapter biedt geen aliassen
voor oude nummers en meldt de vervallen identifiers niet als verwijderd.
Controleer afnemers die de adapter-ID zelf bewaren. De Datahub-fixes blijven
de publieke LIDO-identifiers uit de dataPID afleiden.

### Gedeelde dataPID's

De adapter kiest vóór de tabelwissel één werk per dataPID voor de musea en
VKC samen. Dezelfde dataPID mag in beide Datahubs voorkomen als hij bij
hetzelfde MuseumPlus-ID hoort. HTTP en HTTPS leveren dezelfde sleutel op.
De publicatievlaggen blijven bepalen waar het werk mag verschijnen.

1. Gebruikt nog maar één gepubliceerd werk de dataPID, dan krijgt dat werk
   de verwijzing. Een correctie in MuseumPlus werkt zo bij de volgende import.
2. Bij meerdere werken behoudt de enige eerdere eigenaar de dataPID zolang
   hij die nog gebruikt en bij het museum of VKC gepubliceerd wordt.
3. Anders vergelijkt de adapter het deel na `/collection/work/data/` met
   het eerste niet-lege inventarisnummer van elke kandidaat. Hij decodeert
   de URL en accepteert ook de schrijfwijze met underscores voor schuine
   strepen en in Brugge ook voor punten en spaties. Hoofdletters en
   voorloopnullen tellen mee. Bij precies één match krijgt dat werk de PID.
4. Bij nul of meerdere matches laat de adapter de gedeelde verwijzing bij
   alle kandidaten weg.

Als A de dataPID enkel bij VKC gebruikt, kan B diezelfde dataPID dus ook
bij het museum niet gebruiken. Verdwijnt A uit beide publicaties, dan kan
B de dataPID overnemen. Komt A later terug terwijl B de PID nog gebruikt,
dan behoudt B de voorrang.

De adapter baseert deze keuze op de nieuwe en de vorige export. Hij doet
geen extra MuseumPlus-aanvragen. Een overgeslagen bronrecord kan daardoor
hetzelfde effect hebben als een volledig gedepubliceerd werk. Deze keuze
staat los van de afzonderlijke wiscontrole van de Datahub.

De bron-XML, het MuseumPlus-ID en de publicatievlaggen blijven behouden.
Zonder dataPID kan de Datahub-fix voor dat werk geen publieke sleutel afleiden.

Het importlog vermeldt bij `Shared dataPID` de PID, de betrokken ID's
en de beslissing. Controleer de koppelingen in MuseumPlus. Zodra de PID
uniek is, gaat hij bij de volgende import automatisch mee. De adapter
raadpleegt hiervoor geen Datahub.

### Mapping

De objectgegevens komen uit MuseumPlus.
De afzonderlijk ingestelde FR/EN-namen van MSK Gent blijven behouden.
De adapter koppelt de geleverde FR/EN-termen en bronverwijzingen aan de juiste
termen en vervaardigers. Bibliografische gegevens blijven bij hun publicatie.
Inscripties kunnen alleen een type bevatten. Tentoonstellingsorganisatoren en
-plaatsen blijven bij hun tentoonstelling.

**Tijdelijke aanvulling van Iconclass-codes.** Voor de migratie uit EiZ bevat
[`config/iconclass-fallback.csv`](config/iconclass-fallback.csv) 8.083 gecontroleerde
koppelingen uit de oude Axiell- en LIDO-exports. De adapter vult alleen een ontbrekende
code aan als museum, MuseumPlus-ID, inventarisnummer, motieftype en trefwoord
overeenkomen. Het trefwoord moet binnen dat motieftype eenduidig zijn. De vergelijking
gebruikt dezelfde witruimte als de XML-uitvoer. De publicatieselectie blijft bij MuseumPlus.

Een bestaande Iconclass-code uit MuseumPlus heeft voorrang, ook `0`. Bij een
gecombineerde verwijzing blijft het AAT-nummer gekoppeld aan AAT. De 30
tegenstrijdige koppelingen voor *kat* zijn uitgesloten. De tabel voegt geen
vertalingen toe. De Datahub-fixes bepalen welke codes en vertalingen in LIDO komen.
Verhoog bij een wijziging van de tabel de mappingversie en
[herbouw de opgeslagen records](#heropbouwen-na-een-mappingwijziging).

De ongewijzigde Brugge- en Mu.ZEE-fixes gebruiken bij sommige termen een parallelle
lijst met ID's voor groepering. Alleen daarvoor maakt de adapter korte, ondoorzichtige
codes van 16 hexadecimale tekens, zonder prefix. Ze zijn stabiel per museum, veld en
term, zodat een rebuild geen willekeurig wisselende ID's oplevert. Het zijn lokale
koppelsleutels, geen MuseumPlus- of thesaurusnummers.

| Uitvoer | Velden met gegenereerde koppelsleutels |
|---|---|
| Mu.ZEE | Objectcategorie, periode, algemeen en specifiek motief, verwervingsmethode |
| Musea Brugge | Objectcategorie, periode, algemeen motief |
| VKC, voor Mu.ZEE en Brugge | Alleen algemeen motief, als minstens één motief buiten de Iconclass-verwerking valt |
| MSK | Geen |

Een zuivere Iconclass-lijst in VKC krijgt geen lokale sleutels. Gemengde lijsten
houden één sleutel per motief om de parallelle lijsten uitgelijnd te houden.
Overbodige lokale ID's voor objectcategorie en periode in VKC worden niet meer
toegevoegd. Bestaande bronverwijzingen en termen blijven behouden. De bestaande
fixes zetten bij gebruikte lokale ID's nog hun vaste bronlabel `Adlib`.

De adapter bewaart `physical_description` en `material_description` apart.
Voor Mu.ZEE krijgen de eigen set en VKC de materiaalomschrijving uit
`MaterialDescriptionTxt`. Alleen als een expliciete materiaalomschrijving
ontbreekt, gebruikt de adapter voor Mu.ZEE `physical_description` als terugval.
Materiaaltermen en `material.notes` blijven bij hun materiaal staan.

Bij afgebeelde locaties krijgen zowel `afgebeelde locatie (eigen term)` als
`eigen afgebeelde locatie` het type `geografie` dat de Datahub-fixes verwachten.
De plaatsnaam en de verwijzing blijven bij dezelfde rij.

Vondstnummers uit `AlternativeNumberTxt` blijven in `Field_coll/field_coll.number`,
apart van de alternatieve nummers. De adapter bewaart `association.subject.date.start`
binnen `Associated_subject`, ook als de rij enkel een jaartal bevat. De huidige
Datahub-fixes lezen het vondstnummer en die begindatum nog niet.

Bij vervaardigers hoort `creator.source.number` bij de `creator.source` die er
onmiddellijk voor staat binnen dezelfde `Production`. Een website zonder nummer
verschuift de andere koppelingen dus niet. Bij een volledige Wikidata-, VIAF- of
RKD-link kan het nummer ook in de URL zelf staan. Bij tegenstrijdige nummers
bewaart de adapter beide waarden als `source.reference`.

Losse websites mogen in `creator.source` of in het oudere `creator.url` staan.
De uitvoer behoudt de bestaande veldnamen per museum, ook in de VKC-set.

In `TranslatedTitleTxt` herkent de adapter Nederlandse, Franse, Engelse en
Duitse taallabels. Hij bewaart het titeltype en de opmerkingen bij de titel.
Tegenstrijdige of niet-ondersteunde labels worden gemeld en de bijbehorende
vertaling wordt overgeslagen.

Ontbreekt het taallabel of is het leeg, dan krijgen de eigen Datahubs van
Mu.ZEE en MSK Gent de vertaling zonder `title.language`. Hun bestaande fixes
nemen deze titel op als `alternate` zonder eigen taalcode. Voor Musea Brugge
en VKC slaat de adapter zulke vertalingen over en meldt hij ze, omdat hun
fixes de taal anders uit de volgorde kunnen afleiden.

Bij **Mu.ZEE** blijft de oorspronkelijke titel in `Title`, ongeacht de taal.
Ook een Nederlandse vertaling blijft in `Titel_translation`. Titels uit
`TitleTxt_nl` met het expliciete type `Alternatieve titel` en een herkenbare
taal komen na de bestaande vertalingen. Dit geldt ook voor Mu.ZEE in VKC.
De bestaande museumfix geeft die vermeldingen als alternatieven door. De
VKC-fix gebruikt voor Franse, Engelse en Duitse vertalingen een voorkeurstitel
per taal.

Bij **MSK Gent en Musea Brugge** gaan expliciet Franse, Engelse en Duitse
titels uit `TitleTxt_nl` mee bij de vertalingen. De overige titels blijven in
`Title`. Een Nederlandse vertaling komt eveneens in `Title`. Voor de eigen
Datahub van Musea Brugge komt die vooraan omdat de museumfix maar één
Nederlandse titel verwerkt.

Voor beschrijvingen van MSK Gent gebruiken de eigen datahub en VKC de taal van
elke beschrijving. Zonder taalcode krijgen de eerste vier teksten in MuseumPlus
achtereenvolgens Nederlands, Frans, Engels en Duits. Vanaf de vijfde tekst is een
expliciete taal nodig. Een ingevulde taal heeft altijd voorrang en verschuift
de andere beschrijvingen niet. Tegenstrijdige taalvermeldingen krijgen `und`.
De twee MSK-fixes lezen hiervoor `description.language` uit de adapter.

Geboorte- en sterfteplaatsen blijven bij hun vervaardiger,
objectrelaties bij hun bronverwijzing. Samengestelde afmetingen worden alleen
opgesplitst wanneer types en waarden overeenkomen. Meerdere afmetingsteksten
worden samengevoegd tot één displayveld, zonder de volgende tekst te verliezen.
Een enkelvoudige duur wordt gesplitst in getal en eenheid; de volledige tekst en
eventuele benadering blijven bewaard. Expliciete tentoonstellingsdatumbereiken
leveren begin en einde op, zonder bestaande datums te overschrijven.
Vervaardigingsplaatsen blijven volledig, inclusief land. De MSK-museumfix
krijgt de plaats bij de vervaardiger via `creator.place` of via de unieke
combinatie van één vervaardiger en één objectplaats. Objectplaatsen zonder
eenduidige koppeling gaan naar het productie-evenement.

Nieuwe bronvelden vereisen een nieuwe import. Heropbouwen verwerkt alleen wat
al in de opgeslagen raw XML aanwezig is.

De paginering selecteert eerst de pagina-ID's via de database-index en haalt in
dezelfde query alleen de benodigde XML-versie voor die pagina op. `ListIdentifiers`
leest alleen de headers.

Voor herkende instellingen bepaalt `WebPublicationTxt/webpublication` in
welke sets het object verschijnt.

| Vlag | OAI-set |
| --- | --- |
| `Extranet` | Eigen museumset: `mskObj`, `musea_brugge` of `muzee` |
| `VKC datahub` | `vkc` |
| Beide | Eigen museumset én `vkc` |
| Geen van beide | Geen OAI-records en geen gemapte XML |

Hoofdletters en omringende spaties maken geen verschil; andere waarden geven
geen publicatierecht. Alle opgehaalde bronrecords blijven bewaard. Onbekende
instellingen worden niet ontsloten, ook niet met een publicatievlag.
De MuseumPlus-aanvraag selecteert de ingestelde webpublicatie-ID's met OF;
deze controle bepaalt vervolgens welke OAI-versies elk opgehaald object krijgt.

Na uitrol van deze regel: herbouw met `app:rebuild-museumplus-records --replace`.
Tot die heropbouw voltooid is, blijft de eerder opgeslagen settoewijzing actief.
Heropbouwen gebruikt de opgeslagen vlaggen; wijzigingen in MuseumPlus vereisen
een nieuwe import. De OAI-API meldt ingetrokken records niet als verwijderd:
eerder doorgestuurde records verdwijnen hierdoor niet automatisch uit de Datahub.

## Publicatiecontrole voor de Datahub

`POST /api/v1/publication-status` gebruikt dezelfde HTTPS-aanmelding en
setrechten als OAI. Stuur per set maximaal 100 unieke MuseumPlus-ID's met
hun museumcode. Een fictieve aanvraag ziet er zo uit.

```json
{
  "set": "vkc",
  "records": [
    {"id": "123", "museum": "muzee"}
  ]
}
```

Het antwoord bevat enkel de set en per ID de status `published`,
`unpublished` of `unknown`. Een actuele OAI-publicatie blokkeert wissen.
Voor de overige ID's vraagt de adapter de objecten rechtstreeks op via
`__id`, zonder publicatiefilter. Hij controleert het museum en de volledige
keuzelijst in `WebPublicationTxt`. Een gewijzigd of ontbrekend inventarisnummer
of een gedeelde dataPID heeft geen invloed op deze beslissing.
Voor `vkc` telt `VKC datahub`. Voor een museum telt `Extranet`.

Een aanwezig, leeg veld `<WebPublicationTxt/>` bij het juiste museum betekent
dat alle publicatievinkjes uitstaan. De adapter geeft dan `unpublished` voor
zowel VKC als het museum. Ontbreekt het object of het veld, of is een keuze
onbekend of onleesbaar, dan blijft de status `unknown`.
Een ongeldige batch of een fout bij EDB geeft HTTP 502.
De adapter wijzigt geen records bij deze controle.

## Configuratie en bewaren

PHP 8.4+, Composer-afhankelijkheden en MySQL/MariaDB zijn nodig.
De webserver gebruikt `public/` als documentroot. Beheer de omgevingsinstellingen
via Ansible of pas ze zelf aan op de bedoelde omgeving.

| Instelling | Doel |
| --- | --- |
| `DATABASE_URL` | Databaseverbinding |
| `MUSEUMPLUS_EXPORT_URL`, `MUSEUMPLUS_USERNAME`, `MUSEUMPLUS_PASSWORD` | Export en aanmelding |
| `MUSEUMPLUS_WEBPUBLICATION_IDS` | Positieve numerieke webpublicatie-ID's, gescheiden door komma's of witruimte |
| `MUSEUMPLUS_ORG_UNITS` | MuseumPlus-organisatiecodes, gescheiden door komma's of witruimte |
| `MUSEUMPLUS_TIMEOUT_SECONDS` | Timeout per aanvraag |
| `MUSEUMPLUS_OAI_USERS` | JSON per gebruikersnaam met `password_hash` (bcrypt) en `sets` (lijst met OAI-sets) |
| `MUSEUMPLUS_OAI_IDENTIFIER_PREFIX`, `MUSEUMPLUS_DEFAULT_SET_SPEC` | Interne opslagwaarden; bepalen de publieke identifiers niet |

Een ingevulde `MUSEUMPLUS_WEBPUBLICATION_IDS` selecteert op
`ObjWebPublicationGrp.WebPublicationVoc`. Bij een ontbrekende of lege waarde
gebruikt de import `MUSEUMPLUS_ORG_UNITS` en zoekt op `__orgUnit`.
De export selecteert records die minstens één waarde uit de actieve lijst matchen.
De import vereist een geldige actieve lijst. De publicatievlaggen op de
opgehaalde records bepalen de OAI-sets.

Beheer de leesaccounts in Ansible onder `museumplus_oai_adapter.oai.users`.
De aanmeldgegevens voor de import uit MuseumPlus blijven afzonderlijk beheerd.
De adapter controleert zelf de toegang. Laat `nginx.auth_basic` leeg.

Stel in Ansible `webpublication_ids` of `org_units` in onder
`museumplus_oai_adapter.museumplus`. Ansible schrijft enkel de actieve lijst.
De volgorde en dubbele waarden veranderen de selectie niet. Na een filterwijziging begint de
volgende standaardimport automatisch opnieuw. Voor een onmiddellijke import
voer je zelf `php bin/console app:import-museumplus-records --env=prod` uit.
Heropbouwen haalt ontbrekende bronrecords niet alsnog op.

Instellingsgroepen staan in `config/museum-groups.php`.

De MSK-configuratie bevat vaste Franse en Engelse instellingsnamen. Beide
verschijnen in `mskObj` en de VKC-versie als `institution.name/language_script`,
eerst Frans en dan Engels, zoals de bestaande Catmandu-fixes verwachten.
De adapter neemt periodevertalingen over als MuseumPlus ze aanlevert.
Herbouw na uitrol de opgeslagen records en laat de pipeline opnieuw ophalen.

Samengestelde afmetingen worden in alle vier de sets opgesplitst: bijvoorbeeld
`Hoogte x Breedte` met `12 x 15` wordt `hoogte = 12` en `breedte = 15`.
Eenheid, onderdeel, precisie en notities blijven bij de afmetingen. Als de types
en waarden niet overeenkomen, blijft de oorspronkelijke combinatie behouden.
Een ontbrekend afmetingstype wordt alleen aangevuld als `duur` wanneer de
bronnotitie dit uitdrukkelijk vermeldt op de eerste regel. Waarde en eenheid
blijven behouden.

Materiaalvertalingen komen uitsluitend uit `material.fr` en `material.en`.
MSK en VKC ontvangen ze als `material/notes`: eerst Frans,
dan Engels. Een ontbrekende taal houdt een lege plaats; vrije `material.notes`
blijven apart. Brugge en Mu.ZEE behouden hun platte materiaalveld. Techniek heeft
in de huidige MuseumPlus-export nog geen Franse of Engelse bronvelden.

Raw responses staan in `var/museumplus-raw/`: één ongewijzigde `.xml` per poging,
met `.json` voor positie, status en checksum. Foutantwoorden blijven beschikbaar
tot de volgende importpoging; overgeslagen ongeldige objecten blijven ook in
`museumplus_import_errors` bewaard.
De database verwijst naar deze bestanden via `raw_response_id`. Maak de map
blijvend en schrijfbaar, en neem XML én JSON mee in de databaseback-up.
De locatie staat in `config/services.yaml` bij `museumplus.raw_directory`.
Bij het starten of hervatten en na publicatie verwijdert de import automatisch
raw bestanden waarnaar noch `records` noch `records_import` verwijst. Na een
geslaagde import blijven dus alleen de responses voor de nieuwe dataset over.
Tijdens het ophalen is ruimte nodig voor de actieve én de nieuwe dataset.
Ook oude `offset-*.xml`-dumps en hun `manifest.jsonl` worden opgeruimd; andere
bestanden, submappen en symbolische links blijven staan. Een opruimfout geeft een
waarschuwing; een geslaagde publicatie wordt niet teruggedraaid. Met `--resume`
kan je de opruiming ook na een voltooide import opnieuw laten proberen.
Oude records zonder raw koppeling gebruiken bij heropbouwen hun opgeslagen
`museumplus_xml`; die is niet byte-exact.

Bij uitrol voert de operator ontbrekende migraties uit:
`php bin/console doctrine:migrations:migrate --no-interaction`.
De eerdere migraties voor setprofielen, de priref-index en raw koppelingen
blijven nodig. Een herstelmigratie maakt ontbrekende importtabellen opnieuw aan,
ook als de eerdere migraties al geregistreerd zijn. Bestaande gegevens blijven behouden.

## Lokaal testen

`php -n -d allow_url_fopen=0 tests/run.php` draait de tests met lokale fixtures
en mocks, zonder applicatiekernel, echte database of API-aanvragen.

De losse dump/exportcommando’s, gedeeltelijke importopties en ongebruikte
MSK-inventarislijst zijn verwijderd. De OAI-API gebruikt alleen bovenstaand
contract; extra `oai_adlib_*`-prefixen, `msk_gent` en interne adapter-ID-aliases
zijn vervallen.

## Licentie

[Zero-Clause BSD (0BSD)](LICENSE)

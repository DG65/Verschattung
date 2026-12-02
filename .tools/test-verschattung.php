<?php
/**
 * test-verschattung.php — Prüfstand für die Verschattung OHNE laufendes Symcon.
 *
 * A Sonnenstand   B Geodaten/Fassaden   C Horizont   D Entscheidungen   E Wetter
 * F Grafik        G Modul gegen nachgebildetes Symcon   H Übersetzung und Formularregeln
 *
 * Aufruf:   php .tools/test-verschattung.php
 * Rückgabe: 0 = alles bestanden, 1 = mindestens ein Fehlschlag
 */

date_default_timezone_set('Europe/Berlin');
error_reporting(E_ALL);
$GLOBALS['WARN'] = [];
set_error_handler(function ($no, $str, $file, $line) {
    if ($no === E_DEPRECATED || !(error_reporting() & $no)) { // mit @ unterdrückt, wie in Symcon
        return true;
    }
    $GLOBALS['WARN'][] = basename($file) . ':' . $line . ' ' . $str;
    return true;
});

const VM_UPDATE = 10603;
const VARIABLETYPE_BOOLEAN = 0;
const VARIABLETYPE_INTEGER = 1;
const VARIABLETYPE_FLOAT = 2;
const VARIABLETYPE_STRING = 3;
const KL_MESSAGE = 10201; const KL_WARNING = 10204; const KL_ERROR = 10205;

$fails = 0;
$checks = 0;
function PVF_GetGenerators(int $id): array { return ['contractVersion' => '1.0', 'pr' => 0.85, 'totalKwp' => 9.18, 'generators' => [['name' => 'Süd', 'kwp' => 9.18, 'tilt' => 30, 'azimuth' => 0, 'factor' => 1.0, 'area' => 0]]]; }
function PVF_GetForecast(int $id, int $off): array
{
    $p = $GLOBALS['PVF']; $jetzt = $GLOBALS['CLOCK'];
    $tag = strtotime('today', $jetzt) + $off * 86400; $mean = [];
    for ($i = 0; $i < 24; $i++) { $s = VSCHSonne::stand(48.0, 8.0, $tag + $i * 3600 + 1800); $mean[] = $s['alt'] > 0 ? $p['faktor'] * VSCHLogik::pvKlar(PVF_GetGenerators($id)['generators'], 0.85, $s['alt'], $s['az']) : 0.0; }
    return ['contractType' => 'forecast', 'contractVersion' => '1.5', 'kind' => 'pv', 'date' => date('Y-m-d', $tag), 'resolution' => '60min', 'slots' => 24, 'unit' => 'W',
        'mean' => $mean, 'generated' => $jetzt - $p['alter'], 'moduleCover' => ['applied' => $p['schnee']]];
}
function HEISHA_GetSolarAssist(int $id): array { return ['contractVersion' => '1.0', 'available' => true, 'enabled' => (bool)GetValue(995), 'switchIdent' => 'RoomShift_SolarAssist', 'switchID' => 995]; }
function AUTOMAT_GetShutters(int $id): array { return [['positionID' => 601, 'uid' => 'r1', 'name' => 'Rollläden Büro', 'enabled' => true, 'open' => 'Sonnenaufgang', 'close' => 'Sonnenuntergang'] + (isset($GLOBALS['AUTOMAT_CMD']) ? ['lastCommand' => $GLOBALS['AUTOMAT_CMD']] : [])]; }
function check(string $what, bool $ok, string $detail = ''): void
{
    global $fails, $checks;
    $checks++;
    if (!$ok) {
        $fails++;
        echo "  ✗ $what" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}
function heading(string $t): void { echo "[$t]\n"; }
function ts(string $s): int { return (new DateTimeImmutable($s, new DateTimeZone('Europe/Berlin')))->getTimestamp(); }

$root = dirname(__DIR__);
require $root . '/Verschattung/VSCHText.php';
require $root . '/Verschattung/VSCHSonne.php';
require $root . '/Verschattung/VSCHGeo.php';
require $root . '/Verschattung/VSCHHorizont.php';
require $root . '/Verschattung/VSCHGebaeude.php';
require $root . '/Verschattung/VSCHLogik.php';
require $root . '/Verschattung/VSCHGrafik.php';
require $root . '/Verschattung/VSCHErkennung.php';
$GLOBALS['DE'] = json_decode((string)@file_get_contents($root . '/Verschattung/locale.json'), true)['translations']['de'] ?? [];
VSCHText::setzen(function (string $t): string { return $GLOBALS['DE'][$t] ?? $t; });

[$LAT, $LON] = [48.4729, 7.9447]; // öffentliches Beispielgebäude Offenburg (Fixture)

// ---------------------------------------------------------------------------
heading('A Sonnenstand');
foreach (['2026-06-21' => 90 - $LAT + 23.44, '2026-12-21' => 90 - $LAT - 23.44, '2026-03-20' => 90 - $LAT] as $tag => $soll) {
    $bahn = VSCHSonne::bahn($LAT, $LON, $tag, 'Europe/Berlin', 2);
    $max = max(array_column($bahn, 2));
    check("A1 Mittagshöhe $tag ≈ " . round($soll, 1) . '°', abs($max - $soll) < 0.35, "ist $max");
    $mittag = array_values(array_filter($bahn, fn($b) => $b[2] === $max))[0];
    check("A2 Azimut zur Mittagszeit $tag ≈ 180°", abs($mittag[1] - 180) < 1.5, (string)$mittag[1]);
}
$s = VSCHSonne::stand($LAT, $LON, ts('2026-06-21 06:30'));
check('A3 Sommermorgen: Sonne im Nordosten', $s['az'] > 50 && $s['az'] < 80 && $s['alt'] > 5, json_encode($s));
$s = VSCHSonne::stand($LAT, $LON, ts('2026-12-21 23:00'));
check('A4 Winternacht: Sonne unter dem Horizont', $s['alt'] < -40, json_encode($s));
check('A5 Zeitumstellung: Bahn am 29.03. ohne Lücke', count(VSCHSonne::bahn($LAT, $LON, '2026-03-29', 'Europe/Berlin', 10)) > 70);
check('A6 Winkelabstand über Nord', VSCHSonne::winkelAbstand(350, 10) == 20.0);
check('A7 Profilwinkel frontal = Sonnenhöhe', abs(VSCHSonne::profilwinkel(30, 180, 180) - 30) < 0.01);
check('A8 Profilwinkel schräg > Sonnenhöhe', VSCHSonne::profilwinkel(30, 240, 180) > 45);

// ---------------------------------------------------------------------------
heading('B Geodaten');
[$la, $lo] = VSCHGeo::vonUtm(422000, 5369400, 32);
[$e, $n] = VSCHGeo::nachUtm($la, $lo, 32);
check('B1 UTM hin und zurück < 1 cm', abs($e - 422000) < 0.01 && abs($n - 5369400) < 0.01);
[$e33, $n33] = VSCHGeo::nachUtm(52.5186, 13.4083, 33);
check('B2 UTM 33 Berlin plausibel', abs($e33 - 391999) < 400 && abs($n33 - 5820000) < 800, "$e33 $n33");
$poly = VSCHGeo::gmlPolygone((string)file_get_contents(__DIR__ . '/fixtures/bw-offenburg.xml'), 25832);
check('B3 GML: 39 Umrisse gelesen', count($poly) === 39, (string)count($poly));
$r = VSCHGeo::ausUmrissen($la, $lo, $poly, 'BW', 'Lizenz');
check('B4 eigenes Gebäude gefunden', $r['ok'] && count($r['eigen']) === 21);
$az = array_map(fn($f) => (int)round($f['az']), $r['fassaden']);
check('B5 vier Fassaden N/O/S/W (gegen Meridiankonvergenz korrigiert)', $az === [2, 92, 168, 271], json_encode($az));
check('B6 Nachbarn im Umkreis', count($r['nachbarn']) > 15 && count($r['nachbarn']) < 39);
// Rechteck im und gegen den Uhrzeigersinn: gleiche Außennormalen
$recht = [[0, 0], [10, 0], [10, 6], [0, 6], [0, 0]];
$a1 = array_column(VSCHGeo::fassaden($recht), 'az');
$a2 = array_column(VSCHGeo::fassaden(array_reverse($recht)), 'az');
check('B7 Rechteck: Außennormalen 0/90/180/270', $a1 == [0.0, 90.0, 180.0, 270.0], json_encode($a1));
check('B8 Umlaufrichtung egal', $a1 == $a2);
$gedreht = array_map(fn($p) => [$p[0] * cos(deg2rad(30)) - $p[1] * sin(deg2rad(30)), $p[0] * sin(deg2rad(30)) + $p[1] * cos(deg2rad(30))], $recht);
check('B9 gedrehtes Haus: Südseite bei 150°', in_array(150.0, array_column(VSCHGeo::fassaden($gedreht), 'az'), true), json_encode(array_column(VSCHGeo::fassaden($gedreht), 'az')));
$erker = [[0, 0], [10, 0], [10, 3], [11, 3], [11, 4], [10, 4], [10, 6], [0, 6], [0, 0]];
check('B10 Erker (1 m) zählt nicht als eigene Fassade', count(VSCHGeo::fassaden($erker)) === 4, json_encode(array_column(VSCHGeo::fassaden($erker), 'az')));
$gj = json_encode(['features' => [['geometry' => ['type' => 'Polygon', 'coordinates' => [[[7.0, 49.0], [7.0001, 49.0], [7.0001, 49.0001], [7.0, 49.0]]]]]]]);
check('B11 GeoJSON lon,lat → lat,lon', VSCHGeo::geojsonPolygone($gj, 4326)[0]['p'][0] === [49.0, 7.0]);
$leer = VSCHGeo::ausUmrissen($la, $lo, [], 'X', '');
check('B12 keine Umrisse: verständliche Meldung', !$leer['ok'] && $leer['meldung'] !== '');
foreach (VSCHGeo::QUELLEN as $k => $q) {
    $u = VSCHGeo::alkisUrl(51.0, 10.0, $q);
    check("B13 Abfrage $k mit fester KBS", strpos($u, (string)$q['epsg']) !== false && strpos($u, 'https://') === 0);
}
check('B14 Saarland fragt in 4326 (lat,lon)', strpos(VSCHGeo::alkisUrl(49.23, 6.99, VSCHGeo::QUELLEN['DE-SL']), 'BBOX=49.') !== false);
check('B15 MV/SN/BE/BB in Zone 33', VSCHGeo::QUELLEN['DE-MV']['epsg'] === 25833 && VSCHGeo::QUELLEN['DE-SN']['epsg'] === 25833 && VSCHGeo::QUELLEN['DE-BE']['epsg'] === 25833 && VSCHGeo::QUELLEN['DE-BB']['epsg'] === 25833);
// Hauswahl: Garage unter dem Punkt, Flurstück, Gebäudeart (Prognose-Anfrage 29.11.: Standort lag auf der Garage)
$wgs = fn(array $pts) => array_map(fn($p) => [$la + $p[1] / 111320.0, $lo + $p[0] / (111320.0 * cos(deg2rad($la)))], $pts);
$rechteck = fn(float $x0, float $y0, float $x1, float $y1) => [[$x0, $y0], [$x1, $y0], [$x1, $y1], [$x0, $y1], [$x0, $y0]];
check('B16 Gebäudeart: Wohnhaus, Garage, NAS-Schlüssel, OSM, Adresse, unbekannt',
    VSCHGeo::klasse(['art' => 'Wohnhaus', 'artId' => '1010']) === 'wohn' && VSCHGeo::klasse(['art' => 'Garage', 'artId' => '2463']) === 'neben'
    && VSCHGeo::klasse(['art' => '2463']) === 'neben' && VSCHGeo::klasse(['art' => '31001_1010']) === '' && VSCHGeo::klasse(['artId' => '31001_1010']) === 'wohn'
    && VSCHGeo::klasse(['art' => 'garages']) === 'neben' && VSCHGeo::klasse(['art' => 'detached']) === 'wohn' && VSCHGeo::klasse(['art' => 'Wohn- und Lagergebäude']) === 'wohn'
    && VSCHGeo::klasse(['art' => 'Betriebsgebäude', 'adresse' => true]) === 'wohn' && VSCHGeo::klasse(['art' => 'Gartenhaus', 'artId' => '1313']) === 'neben'
    && VSCHGeo::klasse(['art' => 'Betriebsgebäude']) === '' && VSCHGeo::klasse([]) === '');
$garage = ['p' => $wgs($rechteck(-3, -3, 3, 3)), 'art' => 'Garage', 'artId' => '2463'];
$wohnhaus = ['p' => $wgs($rechteck(6, -5, 16, 5)), 'art' => 'Wohnhaus', 'artId' => '1010', 'adresse' => true];
$r = VSCHGeo::ausUmrissen($la, $lo, [$garage, $wohnhaus], 'T', '');
check('B17 Punkt auf der Garage → Wohnhaus daneben', $r['ok'] && ($r['eigenInfo']['wahl'] ?? '') === 'wohnhaus' && ($r['eigenInfo']['artId'] ?? '') === '1010' && count($r['nachbarn']) === 1);
$unbekannt = ['p' => $wgs($rechteck(6, -5, 16, 5))];
$r = VSCHGeo::ausUmrissen($la, $lo, [$garage, $unbekannt], 'T', '');
check('B18 ohne Flurstück: Garage bleibt, wenn daneben kein sicheres Wohnhaus steht', ($r['eigenInfo']['wahl'] ?? '') === 'punkt' && ($r['eigenInfo']['klasse'] ?? '') === 'neben');
$grund = ['kz' => '08471000000813000000', 'nr' => '813', 'p' => $wgs($rechteck(-5, -8, 18, 8))];
$r = VSCHGeo::ausUmrissen($la, $lo, [$garage, $unbekannt], 'T', '', [$grund]);
check('B19 mit Flurstück: Gebäude auf dem Grundstück statt Garage, Flurstück gemerkt', ($r['eigenInfo']['wahl'] ?? '') === 'wohnhaus'
    && ($r['flurstueck']['kz'] ?? '') === '08471000000813000000' && ($r['flurstueck']['nr'] ?? '') === '813' && count($r['flurstueck']['p']) === 5);
// Punkt im Garten: Nachbarhaus näher, eigenes Haus auf dem Grundstück
$nachbar = ['p' => $wgs($rechteck(-9, -4, -2, 4)), 'art' => 'Wohnhaus', 'adresse' => true];
$eigenesHaus = ['p' => $wgs($rechteck(5, -4, 14, 4)), 'art' => 'Wohnhaus', 'adresse' => true];
$garten = ['kz' => 'X1', 'nr' => '12/3', 'p' => $wgs($rechteck(-1, -10, 20, 10))];
$ohne = VSCHGeo::ausUmrissen($la, $lo, [$nachbar, $eigenesHaus], 'T', '');
$mit = VSCHGeo::ausUmrissen($la, $lo, [$nachbar, $eigenesHaus], 'T', '', [$garten]);
check('B20 Punkt im Garten: ohne Flurstück das nächste, mit Flurstück das Haus auf dem Grundstück',
    ($ohne['eigenInfo']['wahl'] ?? '') === 'naechstes' && min(array_column($ohne['eigen'], 0)) < -8
    && ($mit['eigenInfo']['wahl'] ?? '') === 'flurstueck' && min(array_column($mit['eigen'], 0)) > 4, json_encode([$ohne['eigenInfo'] ?? null, $mit['eigenInfo'] ?? null]));
$r = VSCHGeo::ausUmrissen($la, $lo, $poly, 'BW', '');
check('B21 BW-Probe: Funktion und Schlüssel des eigenen Hauses gemerkt', ($r['eigenInfo']['art'] ?? '') !== '' && ctype_digit((string)($r['eigenInfo']['artId'] ?? '')) && ($r['eigenInfo']['wahl'] ?? '') === 'punkt', json_encode($r['eigenInfo'] ?? null, JSON_UNESCAPED_UNICODE));
$flBw = '<wfs:FeatureCollection xmlns:wfs="w" xmlns:gml="g" xmlns:nora="n"><wfs:member><nora:v_al_flurstueck><nora:flurstueckskennzeichen>08471000000813000000</nora:flurstueckskennzeichen><nora:zaehler>813</nora:zaehler><nora:flurstueckstext>813</nora:flurstueckstext>'
    . '<nora:geom><gml:Polygon><gml:exterior><gml:LinearRing><gml:posList>422000 5369400 422010 5369400 422010 5369410 422000 5369410 422000 5369400</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></nora:geom></nora:v_al_flurstueck></wfs:member>'
    . '<wfs:member><Flurstueck><flstkennz>060589107000030004__</flstkennz><flstnrzae>3</flstnrzae><flstnrnen>4</flstnrnen><geometrie><gml:Polygon><gml:exterior><gml:LinearRing><gml:posList>422000 5369400 422010 5369400 422010 5369410 422000 5369400</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></geometrie></Flurstueck></wfs:member></wfs:FeatureCollection>';
$fl = VSCHGeo::gmlFlurstuecke($flBw, 25832);
check('B22 Flurstücke lesen: BW (nora) und vereinfachtes ALKIS (ohne Präfix)', count($fl) === 2 && $fl[0]['kz'] === '08471000000813000000' && $fl[0]['nr'] === '813'
    && $fl[1]['kz'] === '060589107000030004' && $fl[1]['nr'] === '3/4' && abs($fl[0]['p'][0][0] - $la) < 1e-5, json_encode($fl));
$gebNi = '<wfs:FeatureCollection xmlns:wfs="w" xmlns:gml="g" xmlns:adv="a"><wfs:member><adv:AX_Gebaeude><adv:gebaeudefunktion>2463</adv:gebaeudefunktion><adv:position><gml:Polygon><gml:exterior><gml:LinearRing><gml:posList>422000 5369400 422010 5369400 422010 5369410 422000 5369400</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></adv:position></adv:AX_Gebaeude></wfs:member>'
    . '<wfs:member><GebaeudeBauwerk><funktion>Wohnhaus</funktion><gfkzshh>31001_1010</gfkzshh><anzahlgs>2</anzahlgs><lagebeztxt>Hauptstraße 1</lagebeztxt><geometrie><gml:Polygon><gml:exterior><gml:LinearRing><gml:posList>422000 5369400 422010 5369400 422010 5369410 422000 5369400</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></geometrie></GebaeudeBauwerk></wfs:member></wfs:FeatureCollection>';
$gp = VSCHGeo::gmlPolygone($gebNi, 25832);
check('B23 Gebäude: NAS-Schlüssel, vereinfachtes ALKIS mit Schlüssel, Geschossen und Adresse', count($gp) === 2 && VSCHGeo::klasse($gp[0]) === 'neben'
    && $gp[1]['artId'] === '31001_1010' && $gp[1]['stockwerke'] === 2 && $gp[1]['adresse'] === true && VSCHGeo::klasse($gp[1]) === 'wohn', json_encode($gp[1] ?? null, JSON_UNESCAPED_UNICODE));
$flz = 0;
foreach (VSCHGeo::QUELLEN as $k => $q) {
    if (isset($q['flurstueck'])) {
        $flz++;
        $u = VSCHGeo::alkisUrl(51.0, 10.0, ['typ' => $q['flurstueck']] + $q, 40.0, 40.0);
        check("B24 Flurstücksabfrage $k", strpos($u, rawurlencode($q['flurstueck'])) !== false);
    }
}
check('B25 Flurstücke in zehn Ländern hinterlegt', $flz === 10, (string)$flz);
check('B16 kein Eintrag für Bayern (kein WFS → OSM)', !isset(VSCHGeo::QUELLEN['DE-BY']));
// Ablauf mit gespielten Abrufen: Land → ALKIS
$gespielt = function (string $url, array $kopf = [], ?string $post = null) {
    if (strpos($url, 'nominatim') !== false) {
        return [200, json_encode(['address' => ['country_code' => 'de', 'ISO3166-2-lvl4' => 'DE-BW']])];
    }
    if (strpos($url, 'lgl-bw') !== false) {
        return [200, (string)file_get_contents(__DIR__ . '/fixtures/bw-offenburg.xml')];
    }
    return [500, ''];
};
$r = VSCHGeo::erkennen($la, $lo, $gespielt);
check('B17 erkennen(): BW über ALKIS', $r['ok'] && $r['land'] === 'DE-BW' && strpos($r['quelle'], 'Baden') !== false);
$r = VSCHGeo::erkennen($la, $lo, function ($u, $k = [], $p = null) {
    return strpos($u, 'nominatim') !== false ? [200, json_encode(['address' => ['country_code' => 'de', 'ISO3166-2-lvl4' => 'DE-BW']])] : [503, ''];
});
check('B18 Dienst aus: Meldung nennt Landesdienst und OSM', !$r['ok'] && strpos($r['meldung'], 'Baden') !== false, $r['meldung']);

// ---------------------------------------------------------------------------
heading('C Horizont');
$hor = VSCHHorizont::pvgis($LAT, $LON, fn($u) => [200, (string)file_get_contents(__DIR__ . '/fixtures/pvgis-offenburg.json')]);
check('C1 PVGIS gelesen, Kompass aufsteigend', $hor['ok'] && $hor['punkte'][0][0] == 0.0 && count($hor['punkte']) === 48, (string)count($hor['punkte']));
check('C2 Osten (Schwarzwald) 4,6°', abs(VSCHHorizont::hoehe($hor['punkte'], 90) - 4.6) < 0.01);
check('C3 Interpolation zwischen Stützpunkten', abs(VSCHHorizont::hoehe($hor['punkte'], 33.75) - (1.9 + 4.6) / 2) < 0.6);
check('C4 über Nord hinweg stetig', abs(VSCHHorizont::hoehe($hor['punkte'], 359) - VSCHHorizont::hoehe($hor['punkte'], 1)) < 0.5);
check('C5 leere Liste = 0°', VSCHHorizont::hoehe([], 123) === 0.0);
check('C6 Fehler: ok=false', !VSCHHorizont::pvgis(1, 1, fn($u) => [500, ''])['ok']);
$H = $hor['punkte'];

// ---------------------------------------------------------------------------
heading('D Entscheidungen');
check('D1 Sonne frontal: an', VSCHLogik::sonneAufFassade(180, 30, 180, 2, false));
check('D2 Sonne hinter dem Haus: aus', !VSCHLogik::sonneAufFassade(0, 30, 180, 0, false));
check('D3 Sonne unter Horizont: aus', !VSCHLogik::sonneAufFassade(90, 3, 90, 4.6, false));
check('D4 Hysterese seitlich: bleibt an bis Öffnung + 2°', VSCHLogik::sonneAufFassade(261, 20, 180, 0, true) && !VSCHLogik::sonneAufFassade(261, 20, 180, 0, false));
check('D5 Lamellen: flache Sonne → steiler', VSCHLogik::lamellenWinkel(10) > VSCHLogik::lamellenWinkel(40));
check('D6 Lamellen: hohe Sonne → waagerecht', VSCHLogik::lamellenWinkel(60) == 0.0);
check('D7 Lamellen: 0°..90°', VSCHLogik::lamellenWinkel(0) > 0 && VSCHLogik::lamellenWinkel(0) <= 90);

$T = ['an' => 180, 'aus' => 900];
$U = ['hell' => null, 'warm' => null, 'wetter' => ['art' => '', 'grund' => ''], 'wetterQuelle' => true, 'ohneWetterBestaetigt' => false, 'fensterOffen' => false, 'automatik' => true, 'tag' => true];
$G = ['typ' => 'raffstore', 'az' => 180, 'sonneAn' => true, 'lamellen' => true, 'profil' => 30];
$t0 = ts('2026-07-01 11:00');
$r = VSCHLogik::entscheide($G, $U, [], $T, $t0);
check('D8 Sonne kommt: erst warten', $r['ziel'] === null && $r['z']['kandidat'] === true);
$r = VSCHLogik::entscheide($G, $U, $r['z'], $T, $t0 + 200);
check('D9 nach Verzögerung: beschatten mit Lamelle', $r['ziel'] === 'beschatten' && $r['lamelle'] !== null && $r['z']['wir'] === true);
$z = $r['z'];
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, $z, $T, $t0 + 400);
check('D10 kurze Wolke/Sonne weg: bleibt (Verzögerung aus)', $r['ziel'] === null && $r['z']['soll'] === true);
$r = VSCHLogik::entscheide(['sonneAn' => true] + $G, $U, $r['z'], $T, $t0 + 500);
check('D11 Sonne wieder da: Kandidat verworfen, beschattet weiter', $r['ziel'] === 'beschatten' && $r['z']['kandidat'] === null);
$z = $r['z'];
$r1 = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, $z, $T, $t0 + 600);
$r2 = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, $r1['z'], $T, $t0 + 1600);
check('D12 Sonne weg nach 15 min: hochfahren (eigene Fahrt)', $r2['ziel'] === 'offen' && $r2['z']['wir'] === false);
$r3 = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, $r2['z'], $T, $t0 + 1700);
// Einstrahlung, Sommer/Winter, Raumhelligkeit (0.4.0)
$rw = VSCHLogik::entscheide($G, ['hell' => false, 'hellGrund' => 'zu wenig'] + $U, [], $T, $t0);
check('D30 Sonne auf der Fassade, Einstrahlung zu gering: nicht beschatten, Grund mit Wert', $rw['z']['kandidat'] === null && $rw['grund'] === 'zu wenig', $rw['grund']);
$rw = VSCHLogik::entscheide($G, ['klima' => 'heizen', 'klimaGrund' => 'Winter'] + $U, [], $T, $t0);
check('D31 Winter: Sonnenwärme nutzen, Behang bleibt oben', $rw['z']['kandidat'] === null && $rw['grund'] === 'Winter');
$rw = VSCHLogik::entscheide($G, ['klima' => 'kuehlen', 'klimaGrund' => 'Raum warm'] + $U, [], $T, $t0);
check('D32 Raum warm: beschatten, Grund nennt die Wärme', $rw['z']['kandidat'] === true && strpos($rw['grund'], 'Raum warm') === 0, $rw['grund']);
$rw = VSCHLogik::entscheide($G, ['raumHell' => false, 'raumHellGrund' => 'Raum dunkel'] + $U, [], $T, $t0);
check('D33 Raumhelligkeit unter Schwelle: nicht herunterfahren', $rw['z']['kandidat'] === null && $rw['grund'] === 'Raum dunkel');
$rw = VSCHLogik::entscheide($G, ['raumHell' => false] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D34 Behang unten, Raum dunkel: bleibt unten (Hochfahren nie nach Raumhelligkeit)', $rw['ziel'] === 'beschatten' && $rw['z']['soll'] === true, json_encode($rw));
$kl = fn(?float $i, ?float $a, ?int $wp, ?string $v = null) => VSCHLogik::klima($i, $a, $wp, 21, 24, 18, $v);
check('D35 Heizen/Kühlen/neutral: Raum warm vor allem, dann Wärmepumpe, Raum kalt, Sommer, Winter, behaglich',
    $kl(25.0, 5.0, 1) === ['kuehlen', 'raum'] && $kl(22.0, 5.0, 2) === ['kuehlen', 'wpkuehlt'] && $kl(22.0, 25.0, 4) === ['heizen', 'wpheizt']
    && $kl(20.0, 25.0, null) === ['heizen', 'raumkalt'] && $kl(22.0, 20.0, null) === ['kuehlen', 'sommer'] && $kl(null, 5.0, null) === ['heizen', 'winter']
    && $kl(22.0, 5.0, null) === ['neutral', 'behaglich'] && $kl(22.0, 5.0, 0) === ['neutral', 'behaglich'] && $kl(null, null, null) === [null, '']);
check('D35b Hysterese 0,5 K', $kl(23.6, null, null, 'kuehlen') === ['kuehlen', 'raum'] && $kl(23.6, null, null) === ['neutral', 'behaglich']
    && $kl(21.3, null, null, 'heizen') === ['heizen', 'raumkalt'] && $kl(21.3, null, null) === ['neutral', 'behaglich']);
$rw = VSCHLogik::entscheide($G, ['klima' => 'neutral', 'klimaGrund' => 'behaglich'] + $U, [], $T, $t0);
check('D38 neutral ohne Blendschutz: nicht beschatten', $rw['z']['kandidat'] === null && $rw['grund'] === 'behaglich');
$rw = VSCHLogik::entscheide(['tiefe' => [0.4, 'Blendschutz 40']] + $G, ['klima' => 'neutral', 'klimaGrund' => 'behaglich'] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D39 neutral mit Blendschutz: Teilposition 40 %', $rw['ziel'] === 'beschatten' && abs((float)$rw['anteil'] - 0.4) < 0.001 && str_contains($rw['grund'], 'Blendschutz 40'), json_encode($rw));
$rw = VSCHLogik::entscheide(['tiefe' => [0.4, 'Blendschutz 40']] + $G, ['klima' => 'kuehlen', 'klimaGrund' => 'warm'] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D40 Kühlbedarf schlägt Blendschutz: volle Beschattung', $rw['ziel'] === 'beschatten' && $rw['anteil'] === null);
$rw = VSCHLogik::entscheide(['tiefe' => [0.0, 'nur 30 cm']] + $G, $U, [], $T, $t0);
check('D41 Sonne kommt nicht weit genug herein: nicht beschatten', $rw['z']['kandidat'] === null && $rw['grund'] === 'nur 30 cm');
$rw = VSCHLogik::entscheide($G, ['fenster' => 'lueften', 'lueftung' => 0.7] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D42 Fenster offen/gekippt: höchstens Lüftungsposition', $rw['ziel'] === 'beschatten' && abs((float)$rw['anteil'] - 0.7) < 0.001 && str_contains($rw['grund'], '70'), $rw['grund']);
$rw = VSCHLogik::entscheide($G, ['fenster' => 'sperre'] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D43 Tür offen: nicht herunter (Aussperrschutz)', $rw['ziel'] === null);
$rw = VSCHLogik::entscheide(['typ' => 'rollladen'] + $G, ['notfall' => 'Rauchmelder Küche', 'automatik' => false, 'tag' => false] + $U, ['soll' => true, 'wir' => true, 'hand' => true], $T, $t0);
check('D44 Notfall: hoch, auch nachts, bei Handbedienung und ausgeschalteter Automatik', $rw['ziel'] === 'offen' && $rw['z']['hand'] === null && str_contains($rw['grund'], 'Rauchmelder Küche'));
$rw = VSCHLogik::entscheide($G, ['weg' => ['Sonne 180°']] + $U, [], $T, $t0);
check('D45 Entscheidungsweg: Messwerte vorn, Ergebnis mit Pfeil am Ende', $rw['weg'][0] === 'Sonne 180°' && str_starts_with(end($rw['weg']), '→ '), json_encode($rw['weg']));
// Raumhelligkeit als Regelgröße (0.7.0)
$GR = ['typ' => 'rollladen', 'lamellen' => false] + $G;
$UN = ['klima' => 'neutral', 'klimaGrund' => 'behaglich'] + $U;
$rw = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 150]] + $GR, $UN, [], $T, $t0);
check('D50 Regelung: Raum dunkler als Ziel → Sonne darf herein', $rw['z']['kandidat'] === null && str_contains($rw['grund'], '150 lx'), $rw['grund']);
$rw = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 400]] + $GR, $UN, [], $T, $t0);
check('D51 Regelung: Raum zu hell → beschatten (nach Verzögerung)', $rw['z']['kandidat'] === true);
$rw = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 400]] + $GR, $UN, ['soll' => true, 'wir' => true], $T, $t0);
check('D52 Regelung Rollladen: Start Mitte, zu hell → ein Schritt weiter zu (60 %)', $rw['ziel'] === 'beschatten' && abs((float)$rw['anteil'] - 0.6) < 0.001, json_encode([$rw['anteil'], $rw['z']['regel'] ?? null]));
$rw2 = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 400]] + $GR, $UN, $rw['z'], $T, $t0 + 60);
check('D53 Regelung: höchstens alle 2 min ein Schritt', abs((float)$rw2['anteil'] - 0.6) < 0.001);
$rw3 = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 100]] + $GR, $UN, $rw['z'], $T, $t0 + 130);
check('D54 Regelung: zu dunkel → ein Schritt weiter auf (50 %)', abs((float)$rw3['anteil'] - 0.5) < 0.001);
$rwL = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 400]] + $G, $UN, ['soll' => true, 'wir' => true], $T, $t0);
check('D55 Regelung Raffstore: Behang unten, Lamellen 45° → 60°', $rwL['ziel'] === 'beschatten' && $rwL['anteil'] === null && $rwL['lamelle'] == 60.0, json_encode([$rwL['anteil'], $rwL['lamelle']]));
$rwO = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 100]] + $GR, $UN, ['soll' => true, 'wir' => true, 'regel' => ['a' => 0.0, 'l' => 0.0, 'ts' => 0]], $T, $t0);
check('D56 Regelung ganz offen und noch zu dunkel → Beschatten endet', $rwO['z']['kandidat'] === false);
$rwK = VSCHLogik::entscheide(['regel' => ['ziel' => 200, 'ist' => 400]] + $GR, ['klima' => 'kuehlen', 'klimaGrund' => 'warm'] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D57 Kühlbedarf: volle Beschattung, keine Helligkeitsregelung', $rwK['ziel'] === 'beschatten' && $rwK['anteil'] === null);
// Schalter je Behang und „Was zu ist, bleibt zu“ (0.8.0)
$rw = VSCHLogik::entscheide($G, ['geraetAktiv' => false] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D58 Automatik je Behang aus: nichts fahren', $rw['ziel'] === null && str_contains($rw['grund'], 'Automatik für diesen Behang aus'), $rw['grund']);
$rw = VSCHLogik::entscheide($G, ['geraetAktiv' => false, 'notfall' => 'Rauchmelder'] + $U, [], $T, $t0);
check('D59 … aber Notfall fährt ihn trotzdem hoch', $rw['ziel'] === 'offen');
$GZ = ['beschattung' => 1.0, 'ist' => ['zu' => 1.0, 'lamelle' => 90.0]] + $G;
$rw = VSCHLogik::entscheide($GZ, $U, ['soll' => true], $T, $t0);
check('D60 Behang schon ganz zu (Lamellen zu): bleibt so, nicht als eigen gemerkt', $rw['ziel'] === null && $rw['z']['wir'] === false && str_contains($rw['grund'], 'bleibt so'), $rw['grund']);
$rw2 = VSCHLogik::entscheide(['sonneAn' => false] + $GZ, $U, $rw['z'], $T, $t0 + 2000);
$rw2 = VSCHLogik::entscheide(['sonneAn' => false] + $GZ, $U, $rw2['z'], $T, $t0 + 4000);
check('D61 … und wird nach der Sonne nicht hochgefahren (Kinderzimmer)', $rw2['ziel'] === null, json_encode([$rw2['ziel'], $rw2['grund']]));
$rw = VSCHLogik::entscheide(['beschattung' => 1.0, 'ist' => ['zu' => 0.3, 'lamelle' => 0.0]] + $G, $U, ['soll' => true], $T, $t0);
check('D62 Behang halb offen: wird beschattet', $rw['ziel'] === 'beschatten' && $rw['z']['wir'] === true);
$rw = VSCHLogik::entscheide(['typ' => 'rollladen', 'lamellen' => false, 'beschattung' => 0.75, 'ist' => ['zu' => 1.0, 'lamelle' => null]] + $G, $U, ['soll' => true], $T, $t0);
check('D63 Rollladen ganz zu, Beschattung 75 %: wird nicht auf 75 % hochgefahren', $rw['ziel'] === null);
// Sonnenwärme (0.10.0)
$sued = VSCHLogik::fassadeEinstrahlung(VSCHLogik::klarHimmel(15), 15, 180, 180, true);
check('D64 Wintersonne 15° auf Südfassade: senkrecht mehr als waagrecht gemessen (500–800 W/m²)', $sued > 500 && $sued < 800, (string)round($sued));
$nord = VSCHLogik::fassadeEinstrahlung(400, 15, 0, 180, false);
check('D65 Sonne verdeckt/hinter der Fassade: nur diffus, deutlich weniger', $nord > 0 && $nord < 0.3 * $sued, (string)round($nord));
check('D66 Zu hohe Messung bei tiefer Sonne wird auf klaren Himmel begrenzt', VSCHLogik::fassadeEinstrahlung(2000, 15, 180, 180, true) < 1000 && VSCHLogik::fassadeEinstrahlung(0, 30, 180, 180, true) == 0.0);
check('D67 Abminderung nach Norm: offen 1, Rollladen zu 0,1, Raffstore waagrecht 0,5 / 45° 0,25 / zu 0,1, Markise 0,5', VSCHLogik::abminderung('rollladen', 0.0, null) == 1.0
    && abs(VSCHLogik::abminderung('rollladen', 1.0, null) - 0.1) < 1e-9 && abs(VSCHLogik::abminderung('raffstore', 1.0, 0.0) - 0.5) < 1e-9
    && abs(VSCHLogik::abminderung('raffstore', 1.0, 45.0) - 0.25) < 1e-9 && abs(VSCHLogik::abminderung('raffstore', 1.0, null) - 0.25) < 1e-9
    && abs(VSCHLogik::abminderung('raffstore', 1.0, 90.0) - 0.1) < 1e-9 && abs(VSCHLogik::abminderung('markise', 1.0, null) - 0.5) < 1e-9);
check('D69 Markise zählt nur mit eingetragener Fläche (hängt vor einem Fenster mit eigenem Behang)', !VSCHLogik::zaehltFlaeche('markise', 0) && VSCHLogik::zaehltFlaeche('markise', 3.5) && VSCHLogik::zaehltFlaeche('raffstore', 0));
$sw = VSCHLogik::sonnenwaerme(500, 0, 0.5, 0.05);
check('D68 Sonnenwärme: 500 W/m², Fläche leer = 2 m², Glasanteil 0,7, g 0,5 → 350 W offen, 17,5 W durch den geschlossenen Behang', abs($sw['offen'] - 350) < 0.01 && abs($sw['rein'] - 17.5) < 0.01, json_encode($sw));
check('D70 Waagrechte Fläche bekommt die Globalstrahlung; PV-Klarheit: Prognose ÷ Klarhimmel, gedeckelt; tiefe Sonne nur ja/nein', abs(VSCHLogik::ebeneEinstrahlung(600, 50, 180, 180, 0) - 600) < 1
    && VSCHLogik::klarheit(500, 1000) == 0.5 && VSCHLogik::klarheit(2000, 1000) == 1.15 && VSCHLogik::klarheit(10, 20) == 1.0 && VSCHLogik::klarheit(0, 20) == 0.0
    && VSCHLogik::pvKlar([['kwp' => 10, 'tilt' => 30, 'azimuth' => 0, 'factor' => 1]], 0.85, 60, 180) > 7000);
// Nachtfunktion (Idee 2, 0.12.0)
$NG = ['typ' => 'rollladen', 'az' => 180, 'sonneAn' => false, 'lamellen' => false, 'profil' => 0, 'beschattung' => 0.75, 'nachts' => 1, 'ist' => ['zu' => 0.0, 'lamelle' => null]];
$NU = ['nacht' => true, 'tag' => false, 'klima' => 'heizen', 'fenster' => 'zu'] + $U;
$n1 = VSCHLogik::entscheide($NG, $NU, [], $T, ts('2026-12-10 18:00'));
check('D71 Winternacht, Einstellung „Winter zu“: ganz zu (nicht nur Beschattungsposition), als eigen gemerkt', $n1['ziel'] === 'zu' && $n1['anteil'] == 1.0 && $n1['z']['wir'] === true && ($n1['z']['nacht'] ?? '') === 'daemmen', json_encode($n1));
$n2 = VSCHLogik::entscheide($NG, ['nacht' => false, 'tag' => true] + $NU, $n1['z'], $T, ts('2026-12-11 08:30'));
check('D72 Morgen: was das Modul nachts geschlossen hat, fährt wieder hoch', $n2['ziel'] === 'offen' && $n2['z']['wir'] === false && !isset($n2['z']['nacht']), json_encode($n2));
$zh = $n1['z']; $zh['handTs'] = ts('2026-12-10 22:00');
$n3 = VSCHLogik::entscheide($NG, $NU, $zh, $T, ts('2026-12-10 22:05'));
$n4 = VSCHLogik::entscheide($NG, ['nacht' => false, 'tag' => true] + $NU, $n3['z'], $T, ts('2026-12-11 08:30'));
check('D73 Nachts von Hand bewegt: Nachtfunktion ruht, morgens kein Hochfahren', $n3['ziel'] === null && $n4['ziel'] !== 'offen', json_encode([$n3['grund'], $n4['grund']]));
$n5 = VSCHLogik::entscheide(['nachts' => 0] + $NG, $NU, [], $T, ts('2026-12-10 18:00'));
$n6 = VSCHLogik::entscheide($NG, ['fenster' => 'sperre'] + $NU, [], $T, ts('2026-12-10 18:00'));
$n7 = VSCHLogik::entscheide(['typ' => 'markise'] + $NG, $NU, [], $T, ts('2026-12-10 18:00'));
check('D74 Ab Werk aus; offene Tür wird nicht zugefahren; Markise nie', $n5['ziel'] === null && $n6['ziel'] === null && $n7['ziel'] === null);
$n8 = VSCHLogik::entscheide(['ist' => ['zu' => 1.0, 'lamelle' => null]] + $NG, $NU, [], $T, ts('2026-12-10 18:00'));
$n9 = VSCHLogik::entscheide($NG, ['nacht' => false, 'tag' => true] + $NU, $n8['z'], $T, ts('2026-12-11 08:30'));
check('D75 Vom Nutzer schon geschlossen: bleibt so, morgens nicht hochgefahren', $n8['ziel'] === null && $n9['ziel'] === null, json_encode([$n8['grund'], $n9['grund']]));
$S = ['nacht' => true, 'tag' => false, 'klima' => 'kuehlen', 'aussen' => 16.0, 'innen' => 25.0] + $NU;
$s1 = VSCHLogik::entscheide(['nachts' => 2, 'ist' => ['zu' => 1.0, 'lamelle' => null]] + $NG, $S, [], $T, ts('2026-07-10 23:00'));
$s2 = VSCHLogik::entscheide(['nachts' => 1, 'ist' => ['zu' => 1.0, 'lamelle' => null]] + $NG, $S, [], $T, ts('2026-07-10 23:00'));
$s3 = VSCHLogik::entscheide(['nachts' => 2, 'ist' => ['zu' => 1.0, 'lamelle' => null]] + $NG, ['aussen' => 24.0] + $S, [], $T, ts('2026-07-10 23:00'));
check('D76 Sommernacht nur mit Einstellung 2 und nur wenn draußen ≥ 2 K kühler: auf', $s1['ziel'] === 'offen' && $s2['ziel'] === null && $s3['ziel'] === null, json_encode([$s1['grund'], $s2['grund'], $s3['grund']]));
$r1 = VSCHLogik::entscheide(['typ' => 'raffstore', 'lamellen' => true] + $NG, $NU, [], $T, ts('2026-12-10 18:00'));
check('D77 Raffstore nachts: Lamellen ganz zu (90°)', $r1['ziel'] === 'zu' && $r1['lamelle'] == 90.0);
// Gerätewächter (Idee 4)
$B = ['ziel' => 'beschatten', 'ts' => 1000, 'wdh' => 0, 'anteil' => 1.0];
check('D78 Gerätewächter: am Ziel ok; fährt noch → warten; nach Wiederholung und 5 min nicht am Ziel → Störung; von Hand bewegt → kein Alarm; kein Befehl → ok',
    VSCHLogik::waechter($B, 100, 99, 5, 0, 1100, 300) === 'ok' && VSCHLogik::waechter($B, 100, 40, 5, 0, 1100, 300) === 'warten'
    && VSCHLogik::waechter($B, 100, 40, 5, 0, 2000, 300) === 'warten' && VSCHLogik::waechter(['wdh' => 1] + $B, 100, 40, 5, 0, 1400, 300) === 'stoerung'
    && VSCHLogik::waechter(['wdh' => 1] + $B, 100, 40, 5, 1200, 1400, 300) === 'hand' && VSCHLogik::waechter([], 100, 40, 5, 0, 1400, 300) === 'ok');
$ta = VSCHLogik::tiefeAnteil(45.0, 150, 150, 80);
check('D46 Tiefe: 45° Sonne, 150 cm Fenster, 80 cm Brüstung, 150 cm erlaubt → 53 % verdecken; offen 230 cm; 50 cm erlaubt → ganz (Brüstung allein 80 cm)', abs($ta[0] - 0.5333) < 0.001 && abs($ta[1] - 230) < 0.5
    && VSCHLogik::tiefeAnteil(45.0, 50, 150, 80)[0] == 1.0, json_encode($ta));
check('D47 Tiefe: steile Sonne kommt kaum herein → 0; nicht eingerichtet → null', VSCHLogik::tiefeAnteil(80.0, 50, 150, 80)[0] == 0.0 && VSCHLogik::tiefeAnteil(45.0, 0, 150, 80) === null);
$RM = VSCHErkennung::rauchmelder([
    1 => ['name' => 'Rauchmelder Küche', 'ort' => '', 'vars' => [[11, 'Batterie', 'LOWBAT', 0, '~Battery', false], [12, 'Test', 'TEST', 0, '', false], [13, 'Alarm', 'SMOKE_DETECTOR_ALARM_STATUS', 0, '~Alert', false]]],
    2 => ['name' => 'Rauchmelder Flur', 'ort' => '', 'vars' => [[21, 'Zustand', 'State', 0, '~Alert', false]]],
    3 => ['name' => 'Wassermelder Keller', 'ort' => '', 'vars' => [[31, 'Alarm', '', 0, '~Alert', false]]],
    4 => ['name' => 'Kaminofen', 'ort' => 'Wohnzimmer', 'vars' => [[41, 'Feuer', '', 0, '', false]]],
    5 => ['name' => 'Messung Hausverbrauch', 'ort' => 'Verbrauch', 'vars' => [[51, 'Status', '', 0, '', false]]]]);
check('D49 Rauchmelder: Alarmvariable, nicht Batterie/Test; Wassermelder, Kaminofen und „Verbrauch“ nie', $RM === [13, 21], json_encode($RM));
check('D36 Klarer Himmel 48° N: Juni ≈ 930, Dezember ≈ 280 W/m²', abs(VSCHLogik::klarHimmel(90 - 48.34 + 23.44) - 930) < 30 && abs(VSCHLogik::klarHimmel(90 - 48.34 - 23.44) - 280) < 40,
    round(VSCHLogik::klarHimmel(65.1)) . '/' . round(VSCHLogik::klarHimmel(18.2)));
check('D37 Lux → W/m²: 120 lx ≈ 1 W/m²', VSCHLogik::luxZuWm2(30000) == 250.0);
check('D13 danach Ruhe', $r3['ziel'] === null);
// Handbedienung
$zh = ['hand' => true] + $z;
$r = VSCHLogik::entscheide($G, $U, $zh, $T, $t0 + 700);
check('D14 Hand: Ruhe, solange Lage gleich', $r['ziel'] === null && $r['z']['hand'] === true);
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, $r['z'], $T, $t0 + 800);
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, $r['z'], $T, $t0 + 1800);
check('D15 Hand endet, wenn die Sonne geht', $r['z']['hand'] === null && $r['ziel'] === 'offen');
// Wetter vor Hand
$r = VSCHLogik::entscheide(['typ' => 'markise'] + $G, ['wetter' => ['art' => 'einfahren', 'grund' => 'Wind']] + $U, ['hand' => true, 'soll' => true], $T, $t0);
check('D16 Wind schlägt Handbedienung (Markise fährt ein)', $r['ziel'] === 'offen' && $r['z']['hand'] === null);
$r = VSCHLogik::entscheide(['typ' => 'rollladen'] + $G, ['wetter' => ['art' => 'einfahren', 'grund' => 'Wind']] + $U, ['soll' => true], $T, $t0);
check('D17 Rollladen ignoriert Wind', $r['ziel'] === 'beschatten');
$r = VSCHLogik::entscheide($G, ['wetter' => ['art' => 'festhalten', 'grund' => 'Frost']] + $U, ['soll' => true, 'wir' => true], $T, $t0);
check('D18 Frost: Raffstore bewegt sich nicht', $r['ziel'] === null);
// Markise ohne Wetterquelle
$r = VSCHLogik::entscheide(['typ' => 'markise'] + $G, ['wetterQuelle' => false] + $U, ['soll' => false], ['an' => 0, 'aus' => 0], $t0);
check('D19 Markise ohne Wetterquelle fährt nicht aus', $r['ziel'] === null);
$r = VSCHLogik::entscheide(['typ' => 'markise'] + $G, ['wetterQuelle' => false, 'ohneWetterBestaetigt' => true] + $U, ['soll' => false], ['an' => 0, 'aus' => 0], $t0);
check('D20 … außer ausdrücklich bestätigt', $r['ziel'] === 'beschatten');
// Rückfahrt nur bei Tag und nur eigene Fahrt
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, ['tag' => false] + $U, ['soll' => true, 'wir' => true], ['an' => 0, 'aus' => 0], $t0);
check('D21 Abends: keine Rückfahrt (Abendautomatik bleibt unberührt)', $r['ziel'] === null);
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, ['soll' => true, 'wir' => false], ['an' => 0, 'aus' => 0], $t0);
check('D22 Fremd gefahren: keine Rückfahrt', $r['ziel'] === null);
$r = VSCHLogik::entscheide($G, ['fensterOffen' => true] + $U, ['soll' => true], ['an' => 0, 'aus' => 0], $t0);
check('D23 Terrassentür offen: nicht runter', $r['ziel'] === null);
$r = VSCHLogik::entscheide($G, ['hell' => false] + $U, ['soll' => false], ['an' => 0, 'aus' => 0], $t0);
check('D24 zu dunkel: keine Beschattung', $r['ziel'] === null && strpos($r['grund'], '') !== false);
$r = VSCHLogik::entscheide($G, ['automatik' => false] + $U, ['soll' => false], ['an' => 0, 'aus' => 0], $t0);
check('D25 Automatik aus: nichts', $r['ziel'] === null && $r['z']['soll'] === true);
// Nachts ein ehrlicher Grund statt „keine direkte Sonne“
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, ['tag' => false] + $U, [], $T, $t0);
check('D26 nachts: Grund „Nacht“', $r['grund'] === 'Nacht', $r['grund']);
$r = VSCHLogik::entscheide(['sonneAn' => false] + $G, $U, [], $T, $t0);
check('D27 tagsüber ohne Sonne: Grund bleibt', $r['grund'] === 'Keine direkte Sonne auf der Fassade', $r['grund']);
// Gerätevorschläge: Fälle aus dem Live-Test 21.11. (Z-Wave-Jalousien, Markise, Klimaanlage)
$fall = [
    ['Jalousie Kind I', 'Position', '', '~Shutter.Reversed', 'raffstore'],
    ['Jalousie Wohnen Rechts', 'Position', '', '~Shutter', 'raffstore'],
    ['Markise', 'Position', '', '~Shutter', 'markise'],
    ['Rollladen Küche', 'Höhe', '', '~Shutter', 'rollladen'],
    ['Wohnzimmer', 'Position', 'POSITION', '~Shutter', 'rollladen'],
    ['KNX Kanal 3', 'Rollladen Bad Position', '', '', 'rollladen'],
    ['Jalousie Kind I', 'Status', '', '~ShutterMoveStop', null],
    ['Jalousie Kind I', 'Lamellenposition', '', '~Lamella.Reversed', null],
    ['Jalousie Wohnen Rechts', 'Drehwinkel', '', '~Lamella', null],
    ['Jalousie Wohnen Rechts', 'Sicherung (RF)', '', '~ProtectionRF.ZWave', null],
    ['Markise', 'Sicherung (lokal)', '', '~Protection.ZWave', null],
    ['Klimaanlage', 'Vertikale Lamellen', '', '', null],
    ['Lamellensteuerung', 'Hilfswinkel', '', '~Lamella', null],
    ['Shelly 2PM', 'Slat position', 'slat_pos', '', null],
    ['Heizung', 'Ventil', '', '~Intensity.100', null],
    ['Jalousien Position Wohnzimmer', 'Position', 'Status', '~Shutter', 'raffstore'],
];
foreach ($fall as $i => $f) {
    $ist = VSCHLogik::kandidat($f[0], $f[1], $f[2], $f[3]);
    check(sprintf('D%d Vorschlag %s / %s → %s', 28 + $i, $f[0], $f[1], $f[4] ?? 'nein'), $ist === $f[4], var_export($ist, true));
}

// ---------------------------------------------------------------------------
heading('E Wetter');
$now = ts('2026-07-01 15:00');
$Q = ['wind' => 20.0, 'windSchwelle' => 35.0, 'windSeit' => 0, 'regen' => false, 'regenSeit' => 0, 'warnungen' => [], 'sperre' => null, 'netzBoe' => null, 'halte' => 1200];
check('E1 ruhig: nichts', VSCHLogik::wetter('markise', $Q, $now)['art'] === '');
check('E2 Böe über Schwelle: einfahren', VSCHLogik::wetter('markise', ['wind' => 40.0] + $Q, $now)['art'] === 'einfahren');
check('E3 Haltezeit nach Böe', VSCHLogik::wetter('markise', ['windSeit' => $now - 600] + $Q, $now)['art'] === 'einfahren');
check('E4 nach Haltezeit frei', VSCHLogik::wetter('markise', ['windSeit' => $now - 1300] + $Q, $now)['art'] === '');
check('E5 Regen: nur Markise', VSCHLogik::wetter('markise', ['regen' => true] + $Q, $now)['art'] === 'einfahren' && VSCHLogik::wetter('raffstore', ['regen' => true, 'windSchwelle' => 50.0] + $Q, $now)['art'] === '');
check('E6 externe Sperre', VSCHLogik::wetter('raffstore', ['sperre' => true] + $Q, $now)['art'] === 'einfahren');
check('E7 Netz-Böe vorsichtiger (Schwelle − 10)', VSCHLogik::wetter('markise', ['wind' => null, 'netzBoe' => 26.0] + $Q, $now)['art'] === 'einfahren');
check('E8 Rollladen: Windschwelle 0 = nie', VSCHLogik::wetter('rollladen', ['wind' => 120.0, 'windSchwelle' => 0.0] + $Q, $now)['art'] === '');
$sturm = ['category' => 'sturm', 'hazard' => 'wind', 'event' => 'STURMBÖEN', 'von' => $now + 600, 'bis' => $now + 7200];
check('E9 Warnung erst ab Beginn minus Vorlauf', VSCHLogik::wetter('raffstore', ['warnungen' => [$sturm]] + $Q, $now)['art'] === '');
check('E10 Warnung im Vorlauf: einfahren', VSCHLogik::wetter('raffstore', ['warnungen' => [['von' => $now - 1] + $sturm]] + $Q, $now)['art'] === 'einfahren');
check('E11 Warnung vorbei, Haltezeit läuft', VSCHLogik::wetter('raffstore', ['warnungen' => [['von' => $now - 9000, 'bis' => $now - 600] + $sturm]] + $Q, $now)['art'] === 'einfahren');
check('E12 Warnung + Haltezeit vorbei: frei', VSCHLogik::wetter('raffstore', ['warnungen' => [['von' => $now - 9000, 'bis' => $now - 1300] + $sturm]] + $Q, $now)['art'] === '');
$frost = ['category' => 'sonstige', 'hazard' => 'frost', 'event' => 'FROST', 'von' => $now - 1, 'bis' => $now + 3600];
check('E13 Frost: festhalten', VSCHLogik::wetter('raffstore', ['warnungen' => [$frost]] + $Q, $now)['art'] === 'festhalten');
$regenW = ['category' => 'starkregen', 'hazard' => 'heavy_rain', 'event' => 'STARKREGEN', 'von' => $now - 1, 'bis' => $now + 3600];
check('E14 Starkregen-Warnung nur für Markise', VSCHLogik::wetter('markise', ['warnungen' => [$regenW]] + $Q, $now)['art'] === 'einfahren' && VSCHLogik::wetter('raffstore', ['warnungen' => [$regenW], 'windSchwelle' => 50.0] + $Q, $now)['art'] === '');

heading('E2 WarnHub-Schutzaktionen (Vertrag protection 1.0)');
$akt = ['index' => 0, 'name' => 'Markise rein', 'enabled' => true, 'targetVariableID' => 701, 'targetInstanceID' => 700, 'active' => true,
    'activeEpisodes' => [['event' => 'STURMBÖEN', 'expiresTs' => $now + 3600]], 'neverFired' => false, 'autoRestore' => null];
$merk = [];
check('E15 aktive Aktion auf dieses Gerät: gesperrt', VSCHLogik::schutz([$akt], [701], 700, $merk, $now, 1200) !== null && isset($merk['0']));
$merk2 = [];
check('E16 Aktion auf anderes Gerät: frei', VSCHLogik::schutz([$akt], [601], 600, $merk2, $now, 1200) === null);
check('E17 Treffer über die Instanz (Zielvariable ist eine andere Variable desselben Geräts)', VSCHLogik::schutz([['targetVariableID' => 999] + $akt], [701], 700, $merk2, $now, 1200) !== null);
$vorbei = ['active' => false, 'activeEpisodes' => [], 'lastTrigger' => ['event' => 'STURMBÖEN']] + $akt;
check('E18 nach Ende: Haltezeit läuft', VSCHLogik::schutz([$vorbei], [701], 700, $merk, $now + 600, 1200) !== null);
check('E19 nach Haltezeit: frei, Merker gelöscht', VSCHLogik::schutz([$vorbei], [701], 700, $merk, $now + 1300, 1200) === null && $merk === []);
$merk3 = [];
check('E20 Rückstellung durch WarnHub ausstehend: gesperrt', VSCHLogik::schutz([['autoRestore' => ['restoreValue' => 0, 'calmSinceTs' => $now, 'dueAt' => null]] + $vorbei], [701], 700, $merk3, $now, 1200) !== null);
check('E21 nie ausgelöst und nicht aktiv: frei', VSCHLogik::schutz([['neverFired' => true] + $vorbei], [701], 700, $merk3, $now, 1200) === null);
check('E22 abgeschaltete Aktion zählt nicht', VSCHLogik::schutz([['enabled' => false] + $akt], [701], 700, $merk3, $now, 1200) === null);
$r = VSCHLogik::entscheide(['typ' => 'rollladen'] + $G, ['schutz' => 'HAGEL'] + $U, ['soll' => false], ['an' => 0, 'aus' => 0], $t0);
check('E23 gesicherter Rollladen bleibt unten (keine Beschattungsfahrt)', $r['ziel'] === null && strpos($r['grund'], 'HAGEL') !== false);
$r = VSCHLogik::entscheide(['typ' => 'markise'] + $G, ['schutz' => 'X', 'wetter' => ['art' => 'einfahren', 'grund' => 'Wind']] + $U, ['soll' => true], ['an' => 0, 'aus' => 0], $t0);
check('E24 Wetterschutz-Einfahren geht der Sperre vor', $r['ziel'] === 'offen');

// ---------------------------------------------------------------------------
heading('F Grafik');
$haus = VSCHGeo::ausUmrissen($la, $lo, $poly, 'BW', '');
$bahn = VSCHSonne::bahn($LAT, $LON, '2026-06-21', 'Europe/Berlin', 10);
$uri = VSCHGrafik::grundriss($haus, $haus['fassaden'], $bahn, 2, 'Europe/Berlin');
$svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')));
check('F1 Grundriss ist gültiges SVG', strpos($uri, 'data:image/svg+xml;base64,') === 0 && @simplexml_load_string($svg) !== false);
check('F2 Grundriss nennt Fassade D', strpos($svg, '>D</text>') !== false);
$uri = VSCHGrafik::himmel(['heute' => $bahn, 'Dez' => VSCHSonne::bahn($LAT, $LON, '2026-12-21', 'Europe/Berlin', 10)], $H, 180.0, '#c0592b', 'Europe/Berlin', 'Horizont <3×>');
$svg = base64_decode(substr($uri, 26));
check('F3 Himmel ist gültiges SVG (auch mit < > im Text)', @simplexml_load_string($svg) !== false);
check('F4 Grafik ohne Haus (manuelle Fassaden) geht', @simplexml_load_string(base64_decode(substr(VSCHGrafik::grundriss([], [['az' => 135.0]], [], 0, 'Europe/Berlin'), 26))) !== false);
check('F8 Grundriss: Fassade ohne Gerät blass (opacity 0.3)', strpos(base64_decode(substr(VSCHGrafik::grundriss([], [['az' => 166.0, 'aktiv' => true], ['az' => 76.0, 'aktiv' => false]], [], 0, 'Europe/Berlin'), 26)), '<g opacity="0.3">') !== false);
$fenster = VSCHGrafik::sonnenfenster(VSCHSonne::bahn($LAT, $LON, '2026-06-21', 'Europe/Berlin', 5), $H, 2.0);
check('F5 Nordfassade 21.06.: Sonne morgens und abends', count($fenster) === 2, json_encode(array_map(fn($w) => [date('H:i', $w[0]), date('H:i', $w[1])], $fenster)));
check('F6 Nordfassade 21.12.: keine Sonne', VSCHGrafik::sonnenfenster(VSCHSonne::bahn($LAT, $LON, '2026-12-21', 'Europe/Berlin', 5), $H, 2.0) === []);
// Horizont maßstabsgetreu: 10° Gelände liegt auf der 10°-Höhe, nicht auf 30°
$svg = base64_decode(substr(VSCHGrafik::himmel(['heute' => $bahn], [[0, 10], [90, 10], [180, 10], [270, 10]], 180.0, '#c0592b', 'Europe/Berlin', 'Horizont'), 26));
preg_match('/<path d="M[^"]*"/', $svg, $pf);
$ys = array_map(fn($p) => (float)explode(',', $p)[1], array_slice(explode(' L', $pf[0] ?? ''), 1, 10));
check('F7 Horizont maßstabsgetreu (10° ≈ y 199)', $ys !== [] && abs(max($ys) - min($ys)) < 0.2 && abs($ys[0] - 199.2) < 1.5, json_encode(array_slice($ys, 0, 3)));

// Nachbargebäude (0.6.0): 2 Geschosse + 45°-Dach, First parallel zur längeren Seite
$hausS = [[-5, -10], [5, -10], [5, -18], [-5, -18]];
$md = VSCHGebaeude::modell($hausS);
check('F20 Gebäude ohne Angaben: Traufe 6 m (2 Geschosse), First 10 m (halbe Breite 4 m bei 45°)', $md['traufe'] == 6.0 && $md['first'] == 10.0, json_encode([$md['traufe'], $md['first']]));
$gh = VSCHGebaeude::horizont([$hausS], [], [0, 0]);
check('F21 Haus 10 m südlich: Höhenwinkel nach Süden vom First (atan(8/14) ≈ 29,7°)', abs(($gh[180] ?? 0) - 29.7) < 0.3, json_encode($gh[180] ?? null));
check('F22 kein Gebäude im Norden', !isset($gh[0]) && !isset($gh[90]));
$gf = VSCHGebaeude::horizont([$hausS], [['dach' => 'flat']], [0, 0]);
check('F23 Flachdach: Traufkante vorn (atan(4/10) ≈ 21,8°)', abs(($gf[180] ?? 0) - 21.8) < 0.3, json_encode($gf[180] ?? null));
$gq = VSCHGebaeude::horizont([$hausS], [['first' => 'across']], [0, 0]);
check('F24 First quer (OSM roof:orientation=across): First 11 m, atan(9/10) ≈ 42°', abs(($gq[180] ?? 0) - 42.0) < 0.3, json_encode($gq[180] ?? null));
$g3 = VSCHGebaeude::horizont([$hausS], [['stockwerke' => 3]], [0, 0]);
check('F25 OSM 3 Geschosse: höher als 2', ($g3[180] ?? 0) > ($gh[180] ?? 0) + 5);
check('F25b Haus hinter der Fassade (Nordfassade sieht das Südhaus nicht)', VSCHGebaeude::horizont([$hausS], [], [0, 0], 0.0) === [] && isset(VSCHGebaeude::horizont([$hausS], [], [0, 0], 180.0)[180]));
$zs = VSCHGebaeude::zusammen([[0, 3], [90, 3], [180, 3], [270, 3]], $gh);
check('F26 Gelände und Gebäude: je Grad das Höhere', VSCHHorizont::hoehe($zs, 90) == 3.0 && abs(VSCHHorizont::hoehe($zs, 180) - 29.7) < 0.3 && count($zs) === 360);
$au = VSCHGebaeude::auge(['fassaden' => [['az' => 180, 'seg' => [[[-4, -2], [4, -2]]]]]], 175);
check('F27 Fenster-Standort: Mitte der Südfassade, 0,5 m davor', abs($au[0]) < 0.01 && abs($au[1] + 2.5) < 0.01, json_encode($au));
$gar = VSCHGebaeude::modell([[0, 0], [6, 0], [6, 3], [0, 3]], ['art' => 'Garage']);
check('F29 Garage (ALKIS-Funktion): eingeschossig, Flachdach, 3 m', $gar['traufe'] == 3.0 && $gar['first'] == 3.0 && $gar['neben'] === true, json_encode([$gar['traufe'], $gar['first']]));
$kl = VSCHGebaeude::modell([[0, 0], [6, 0], [6, 5], [0, 5]]);
check('F30 unter 40 m² ohne Angabe: Nebengebäude (3 m)', $kl['first'] == 3.0 && $kl['neben'] === true);
$wh = VSCHGebaeude::modell([[0, 0], [12, 0], [12, 9], [0, 9]], ['art' => 'Wohnhaus']);
check('F31 Wohnhaus bleibt 2 Geschosse + 45°-Dach', $wh['traufe'] == 6.0 && $wh['first'] == 10.5 && $wh['neben'] === false);
check('F32 OSM building=garage zählt als Nebengebäude, Angabe Geschosse geht vor', VSCHGebaeude::modell([[0, 0], [12, 0], [12, 9], [0, 9]], ['art' => 'garages'])['neben'] === true
    && VSCHGebaeude::modell([[0, 0], [6, 0], [6, 3], [0, 3]], ['art' => 'Garage', 'stockwerke' => 2])['traufe'] == 6.0);
$gml = '<wfs:FeatureCollection><wfs:member><nora:v_al_gebaeude><nora:gebaeudefunktion_name>Garage</nora:gebaeudefunktion_name><nora:geom><gml:Polygon><gml:exterior><gml:LinearRing><gml:posList>420000 5355000 420006 5355000 420006 5355003 420000 5355003 420000 5355000</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></nora:geom></nora:v_al_gebaeude></wfs:member>'
    . '<wfs:member><nora:v_al_gebaeude><nora:gebaeudefunktion_name>Wohnhaus</nora:gebaeudefunktion_name><nora:geom><gml:Polygon><gml:exterior><gml:LinearRing><gml:posList>420010 5355000 420022 5355000 420022 5355009 420010 5355009 420010 5355000</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></nora:geom></nora:v_al_gebaeude></wfs:member></wfs:FeatureCollection>';
$gp = VSCHGeo::gmlPolygone($gml, 25832);
check('F33 ALKIS-GML: Gebäudefunktion je Objekt gelesen', count($gp) === 2 && $gp[0]['art'] === 'Garage' && $gp[1]['art'] === 'Wohnhaus', json_encode(array_column($gp, 'art')));
$hausB = ['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4]], 'nachbarn' => [[[-50, -3], [-40, -3], [-40, 6], [-50, 6]]]];
$p420 = base64_decode(substr(VSCHGrafik::grundriss($hausB, [], [], -1, 'Europe/Berlin'), 26));
$p1050 = base64_decode(substr(VSCHGrafik::grundriss($hausB, [], [], -1, 'Europe/Berlin', 1050), 26));
check('F34 Lageplan breiter: gleiche Höhe und Maßstab, mehr Umgebung links/rechts', str_contains($p1050, 'viewBox="0 0 1050 420"') && substr_count($p1050, '<polygon') > substr_count($p420, '<polygon'));
$abrufOsm = fn($url, $kopf = [], $post = null) => [200, json_encode(['elements' => [
    ['tags' => ['highway' => 'residential', 'name' => 'Lindenweg'], 'geometry' => [['lat' => 48.3, 'lon' => 7.999], ['lat' => 48.3, 'lon' => 8.001]]],
    ['tags' => ['highway' => 'construction'], 'geometry' => [['lat' => 48.3, 'lon' => 8.0], ['lat' => 48.301, 'lon' => 8.0]]]]])];
$st = VSCHGeo::strassen(48.3001, 8.0, $abrufOsm);
check('F35 Straßen aus OSM: Typ, Name, Breite, lokale Linie; Baustellen weg', count($st) === 1 && $st[0]['name'] === 'Lindenweg' && $st[0]['b'] == 5.5 && count($st[0]['p']) === 2 && abs($st[0]['p'][0][1] + 11.1) < 0.2, json_encode($st));
check('F36 Straßen-Abruf gescheitert → null (später erneut), kein Fehler; leere Antwort → []', VSCHGeo::strassen(48.3, 8.0, fn() => [504, '']) === null && VSCHGeo::strassen(48.3, 8.0, fn() => [200, '{"elements":[]}']) === []);
$pS = base64_decode(substr(VSCHGrafik::grundriss(['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4]], 'strassen' => [['typ' => 'residential', 'name' => 'Lindenweg', 'b' => 5.5, 'p' => [[-40, -12], [40, -12]]]]], [], [], -1, 'Europe/Berlin', 1050), 26));
check('F37 Lageplan zeichnet Straße mit Namen', substr_count($pS, '<polyline') >= 2 && str_contains($pS, 'Lindenweg'));
check('F28 Himmelsbild zeichnet Nachbargebäude', str_contains(base64_decode(substr(VSCHGrafik::himmel(['heute' => $bahn], [[0, 2], [180, 2]], 180.0, '#c0592b', 'Europe/Berlin', 'Horizont', $gh, 'Nachbarhaus'), 26)), 'Nachbarhaus'));

// ---------------------------------------------------------------------------
heading('G Modul');
require __DIR__ . '/symcon-nachbau.inc.php';
require $root . '/Verschattung/module.php';
class VerschattungTest extends Verschattung
{
    protected function now(): int { return $GLOBALS['CLOCK']; }
    public array $abrufe = [];
    protected function abruf(string $url, array $kopf = [], ?string $post = null): array { $this->abrufe[] = $url; return $GLOBALS['ABRUF'] ?? [0, '']; }
}
$GLOBALS['CLOCK'] = ts('2026-07-01 13:30');
mkinst(500, 'Standort', 0, '{45E97A63-F870-408A-B259-2933F7EABF74}');
$GLOBALS['CONF_PROP'][500]['Location'] = json_encode(['latitude' => $LAT, 'longitude' => $LON]);
mkinst(600, 'Raffstore Süd', 0);
mkvar(601, VARIABLETYPE_INTEGER, 0, 'Position', 600, true, '~Shutter');
mkvar(602, VARIABLETYPE_INTEGER, 0, 'Lamelle', 600, true, '~Intensity.100');
mkinst(700, 'Markise', 0);
mkvar(701, VARIABLETYPE_INTEGER, 0, 'Position', 700, true, '~Shutter');
mkvar(800, VARIABLETYPE_FLOAT, 10.0, 'Windböe', 0, false, 'Wind.ms'); // m/s!
$m = new VerschattungTest(12345);
$m->Create();
$m->props['Fassaden'] = json_encode([['Kennung' => 'A', 'Name' => 'Süd', 'Azimut' => 180, 'Aktiv' => true], ['Kennung' => 'B', 'Name' => 'Nord', 'Azimut' => 0, 'Aktiv' => true]]);
$m->props['Geraete'] = json_encode([
    ['Name' => 'Raffstore Büro', 'Fassade' => 'A', 'Typ' => 'raffstore', 'Position' => 601, 'Richtung' => 0, 'Lamelle' => 602, 'LamelleUmgekehrt' => false, 'Kontakt' => 0, 'Beschattung' => 0],
    ['Name' => 'Markise', 'Fassade' => 'A', 'Typ' => 'markise', 'Position' => 701, 'Richtung' => 0, 'Lamelle' => 0, 'LamelleUmgekehrt' => false, 'Kontakt' => 0, 'Beschattung' => 0],
]);
$m->props['WindID'] = 800;
$m->props['VerzoegerungAn'] = 0;
$m->ApplyChanges();
check('G1 Timer läuft, Status aktiv', $m->timers['Tick'] === 60000 && $m->status === 102);
check('G2 Automatik beim Anlegen an', $m->GetValue('Automatik') === true);
check('G3 Positionen und Wind abonniert', isset($m->messages[601]) && isset($m->messages[701]) && isset($m->messages[800]));
$m->Tick();
check('G4 Mittag Süd: Raffstore fährt runter (~Shutter: 100 = zu)', GetValue(601) === 100, (string)GetValue(601));
check('G5 Lamelle: Mittagssonne steil → waagerecht (0)', in_array([602, 0], $GLOBALS['BEFEHLE'] ?? [], true), json_encode($GLOBALS['BEFEHLE'] ?? []));
check('G6 Wind 10 m/s = 36 km/h ≥ 35: Markise bleibt drin', GetValue(701) === 0);
check('G7 Status nennt Gerät', strpos((string)$m->GetValue('Status'), 'Raffstore Büro') !== false);
// Echo des eigenen Befehls ist keine Handbedienung
fire($m, 601, 100);
check('G8 Echo zählt nicht als Hand', (json_decode($m->attrs['Zustand'], true)['g601']['hand'] ?? null) === null);
// Hand
$GLOBALS['CLOCK'] += 600;
fire($m, 601, 30);
check('G9 fremde Änderung = Handbedienung', (json_decode($m->attrs['Zustand'], true)['g601']['hand'] ?? null) === true);
$m->Tick();
check('G10 nach Hand: kein neuer Befehl', GetValue(601) === 30);
// Wind fällt, Haltezeit
SetValue(800, 3.0);
$GLOBALS['CLOCK'] += 60;
$m->MessageSink($GLOBALS['CLOCK'], 800, VM_UPDATE, [3.0, true, 10.0, $GLOBALS['CLOCK']]);
check('G11 Wind weg: Markise wartet Haltezeit', GetValue(701) === 0);
$GLOBALS['CLOCK'] += 21 * 60;
$m->Tick();
check('G12 nach Haltezeit: Markise fährt aus', GetValue(701) === 100, (string)GetValue(701));
// Wind kommt: sofort über MessageSink
SetValue(800, 12.0);
$m->MessageSink($GLOBALS['CLOCK'], 800, VM_UPDATE, [12.0, true, 3.0, $GLOBALS['CLOCK']]);
check('G13 Böe: Markise fährt sofort ein (ohne Minutentakt)', GetValue(701) === 0, (string)GetValue(701));
// Formular
$form = json_decode($m->GetConfigurationForm(), true);
check('G14 Formular ist JSON mit Elementen', is_array($form) && count($form['elements']) >= 6);
$namen = [];
$walk = function ($x) use (&$walk, &$namen) {
    if (is_array($x)) {
        if (isset($x['name'], $x['type'])) {
            $namen[] = $x['name'];
        }
        foreach ($x as $v) {
            $walk($v);
        }
    }
};
$walk($form['elements']);
$walk($form['actions']);
foreach (['Standort', 'Fassaden', 'Geraete', 'WindID', 'RegenID', 'SperreID', 'WarnHubNutzen', 'NetzWetter', 'MarkiseOhneWetter', 'HelligkeitID', 'SonneAn', 'SonneAus', 'TemperaturID', 'AussenSommer', 'InnenGrenze', 'RaumHellLux', 'VerzoegerungAn', 'VerzoegerungAus', 'WindMarkise', 'WindRaffstore', 'Haltezeit'] as $p) {
    check("G15 Eigenschaft $p im Formular", in_array($p, $namen, true));
}
check('G16 Grafiken im Formular', in_array('Grundriss', $namen, true) && in_array('Himmel', $namen, true));
// Vorschau-Knopf
$m->fieldUpdates = [];
$m->UIVorschau($m->props['Fassaden'], 0, 'juni');
$f = array_column($m->fieldUpdates, 2, 0);
check('G17 Vorschau aktualisiert Bilder und Text', isset($f['Grundriss'], $f['Himmel'], $f['Vorschau']) && strpos($f['Vorschau'], 'A ') !== false);
// Automatisch erkennen: schreibt nur ins offene Formular, ergänzt Geräte und leere Sensorfelder
mkinst(950, 'Jalousie Kind I', 949);
mkinst(949, 'Jalousien', 0);
$GLOBALS['OBJ'][949]['kind'] = 0;
mkvar(951, 1, 0, 'Position', 950, true, '~Shutter.Reversed', 'CoverPosition');
mkvar(952, 1, 0, 'Lamellenposition', 950, true, '~Lamella.Reversed', 'SlatPosition');
mkvar(953, 1, 4, 'Status', 950, true, '~ShutterMoveStop', 'State');
mkinst(955, 'Kind 1 Balkontüre', 0);
mkvar(956, 0, true, 'Status', 955, true, '', 'E1_BooleanState_State');
mkvar(957, 0, false, 'Ersatz erforderlich', 955, false, '', 'E0_PowerSource_BatReplacementNeeded');
$m->fieldUpdates = [];
$msg = $m->UIAutomatik($m->props['Geraete'], 0, 0, 0, 0);
$f = array_column($m->fieldUpdates, 2, 0);
$liste = json_decode($f['Geraete'] ?? '[]', true);
$neu = array_values(array_filter($liste, fn($g) => $g['Position'] === 951));
check('G18 Erkennen: UpdateFormField statt Eigenschaft, bestehende Geräte bleiben', count(json_decode($m->props['Geraete'], true)) === 2 && count($liste) >= 3);
check('G20 Erkennen: Kind I als Raffstore mit umgekehrter Lamelle und Kontakt', count($neu) === 1 && $neu[0]['Typ'] === 'raffstore' && $neu[0]['Lamelle'] === 952
    && $neu[0]['LamelleUmgekehrt'] === true && $neu[0]['Kontakt'] === 956 && $neu[0]['Fassade'] === '', json_encode($neu));
check('G21 Erkennen: Meldung nennt Anzahl und Fassadenwahl', strpos($msg, 'Fassade wählen') !== false, $msg);
// Laufrichtung aus Rollladen-Darstellung (offen bei / geschlossen bei), ohne Profil
mkvar(960, 1, 0, 'Höhe', 950, true, '');
$GLOBALS['OBJ'][960]['pres'] = ['PRESENTATION' => VSCHErkennung::SHUTTER_DARSTELLUNG, 'USAGE_TYPE' => 0, 'OPEN_OUTSIDE_VALUE' => 100, 'CLOSE_INSIDE_VALUE' => 0];
$GLOBALS['OBJ'][961] = $GLOBALS['OBJ'][960]; $GLOBALS['OBJ'][961]['pres'] = ['PRESENTATION' => VSCHErkennung::SHUTTER_DARSTELLUNG, 'USAGE_TYPE' => 0, 'OPEN_OUTSIDE_VALUE' => 0, 'CLOSE_INSIDE_VALUE' => 255];
$ref = new ReflectionMethod($m, 'nullIstOffen'); $ref->setAccessible(true);
$mx = new ReflectionMethod($m, 'maxWert'); $mx->setAccessible(true);
check('G23 Darstellung „offen bei 100, geschlossen bei 0“: 0 % heißt zu', $ref->invoke($m, ['Richtung' => 0, 'Position' => 960]) === false);
check('G24 Darstellung „offen bei 0, geschlossen bei 255“: 0 = offen, Höchstwert 255', $ref->invoke($m, ['Richtung' => 0, 'Position' => 961]) === true && $mx->invoke($m, 961) == 255.0);
check('G25 Spalte „0 % bedeutet“ des Nutzers geht vor', $ref->invoke($m, ['Richtung' => 1, 'Position' => 960]) === true);
// sichtbare Verbindung unter den Sensorfeldern
$vt = new ReflectionMethod($m, 'verbindungsText'); $vt->setAccessible(true);
mkvar(970, 2, 3.1, 'Außentemperatur', 0, false, '~Temperature');
$GLOBALS['OBJ'][970]['updated'] = $GLOBALS['CLOCK'] - 120;
check('G26 verbunden: Name, aktueller Wert und Alter sichtbar', strpos($vt->invoke($m, 'TemperaturID', 970, []), '✓ Außentemperatur: 3,1 · vor 2 min') === 0, $vt->invoke($m, 'TemperaturID', 970, []));
check('G27 leer, Kandidat gefunden: „🔍 Gefunden“ mit Wert', strpos($vt->invoke($m, 'TemperaturID', 0, ['TemperaturID' => 970, 'hinweise' => []]), '🔍 Gefunden: Außentemperatur (3,1') === 0);
check('G28 gelöschte Variable wird gemeldet', strpos($vt->invoke($m, 'WindID', 999999, []), '⚠️') === 0);
check('G29 WarnHub-Hinweis statt „nicht verbunden“', strpos($vt->invoke($m, 'WindID', 0, ['WindID' => 0, 'hinweise' => ['WindID' => 'warnhub']]), 'WarnHub') !== false);
$fo = new ReflectionMethod($m, 'fensterOffen'); $fo->setAccessible(true);
mkvar(980, 0, false, 'Fenster Links', 0, false, '~Window');
mkvar(981, 0, true, 'Fenster Rechts', 0, false, '~Window');
check('G30 zweiter Kontakt offen → Fenster gilt als offen', $fo->invoke($m, ['Kontakt' => 980, 'Kontakt2' => 981]) === true);
check('G30b vierter Kontakt offen → Fenster gilt als offen', $fo->invoke($m, ['Kontakt' => 980, 'Kontakt2' => 0, 'Kontakt3' => 0, 'Kontakt4' => 981]) === true);
check('G31 beide zu → nicht offen', (function () use ($fo, $m) { SetValue(981, false); return $fo->invoke($m, ['Kontakt' => 980, 'Kontakt2' => 981]) === false; })());
$w2 = new ReflectionMethod($m, 'wm2'); $w2->setAccessible(true);
mkvar(985, 2, 30000.0, 'Helligkeit', 0, false, ''); $GLOBALS['OBJ'][985]['suffix'] = ' lx';
mkvar(986, 2, 21617.0, 'Solar Einstrahlung', 0, false, '', 'solarradiation'); $GLOBALS['OBJ'][986]['suffix'] = ' lx';
mkvar(987, 2, 412.0, 'Strahlung', 0, false, ''); $GLOBALS['OBJ'][987]['suffix'] = ' W/m²';
mkvar(988, 2, 30.0, 'Helligkeit', 0, false, ''); $GLOBALS['OBJ'][988]['suffix'] = ' klx';
check('G32 W/m²: die Einheit entscheidet – Lux umgerechnet (auch Froggit „Solar Einstrahlung“ in lx, Live-Befund 24.11.), W/m² direkt, klx', $w2->invoke($m, 985) == 250.0 && abs($w2->invoke($m, 986) - 180.1) < 0.1 && $w2->invoke($m, 987) == 412.0
    && $w2->invoke($m, 988) == 250.0 && $w2->invoke($m, 0) === null);
check('G33 Verbindung zeigt den umgerechneten Wert', strpos($vt->invoke($m, 'HelligkeitID', 985, []), '≈ 250 W/m²') !== false && strpos($vt->invoke($m, 'HelligkeitID', 987, []), '≈') === false);
$lu = new ReflectionMethod($m, 'lux'); $lu->setAccessible(true);
check('G34 Raumhelligkeit in Lux: lx direkt, klx × 1000, W/m² × 120', $lu->invoke($m, 985) == 30000.0 && $lu->invoke($m, 988) == 30000.0 && $lu->invoke($m, 987) == 412.0 * 120 && $lu->invoke($m, 0) === null);
check('G22 Probefahrt-Text Einzahl', strpos(VSCHText::t('1 device of facade %s is moving. If it moves the wrong way, change its "0 %% means" column.', 'A'), '1 Gerät der Fassade A fährt') === 0);
// 0.5.0: Warum-Probelauf, Tür/Fenster, Notfall, Wärmepumpe
$fl = new ReflectionMethod($m, 'fensterLage'); $fl->setAccessible(true);
mkinst(990100, 'Terrassentür Links', 0); mkvar(990101, 0, true, 'Zustand', 990100, false, '~Window');
mkinst(990110, 'Fenster Bad', 0); mkvar(990111, 0, true, 'Zustand', 990110, false, '~Window');
mkinst(990120, 'Griff Küche', 0); mkvar(990121, 1, 1, 'Griff', 990120, false, ''); $GLOBALS['GVF'][990121] = 'gekippt';
check('G40 Tür offen → Aussperrschutz', $fl->invoke($m, ['Kontakt' => 990101, 'BeiOffen' => 0])[0] === 'sperre');
check('G41 auch „Fenster“ offen → Aussperrschutz (Name sagt nicht, ob man hinausgeht; Dietmar 24.11.)', $fl->invoke($m, ['Kontakt' => 990111, 'BeiOffen' => 0])[0] === 'sperre');
check('G42 Spalte „Kontakt offen: Lüftungsposition (Fenster)“ erlaubt Lüften', $fl->invoke($m, ['Kontakt' => 990111, 'BeiOffen' => 2])[0] === 'lueften');
check('G43 Griff meldet „gekippt“ → Lüften', $fl->invoke($m, ['Kontakt' => 990121, 'BeiOffen' => 0])[0] === 'lueften');
SetValue(990111, false);
check('G44 alles zu', $fl->invoke($m, ['Kontakt' => 990111, 'Kontakt2' => 0, 'BeiOffen' => 0])[0] === 'zu');
$vorher = [$m->attrs['Zustand'] ?? '', count($GLOBALS['BEFEHLE'] ?? [])];
$txt = $m->UIWarum();
check('G45 „Warum?“: Probelauf ohne Fahrt und ohne Zustandsänderung, mit Messwerten je Gerät', $vorher === [$m->attrs['Zustand'] ?? '', count($GLOBALS['BEFEHLE'] ?? [])]
    && str_contains($txt, 'Raffstore Büro') && str_contains($txt, 'Fassade A') && str_contains($txt, '→ '), $txt);
// Notfall
mkinst(990200, 'Rauchmelder Flur', 0); mkvar(990201, 0, false, 'Alarm', 990200, false, '~Alert');
$m->props['Notfall'] = json_encode([['Melder' => 990201]]);
SetValue(990201, true);
$GLOBALS['BEFEHLE'] = [];
$m->Tick();
$offen601 = array_values(array_filter($GLOBALS['BEFEHLE'], fn($b) => $b[0] === 601));
check('G46 Notfall: Rauchmelder-Alarm fährt die Behänge hoch', $offen601 !== [] && (float)end($offen601)[1] === 0.0 && str_contains((string)$m->GetValue('Status'), 'Notfall'), json_encode($GLOBALS['BEFEHLE']) . ' ' . $m->GetValue('Status'));
SetValue(990201, false);
$m->props['Notfall'] = '[]';
// Wärmepumpe über den Verbundvertrag
$GLOBALS['MODULINFO']['{WPTEST}'] = ['ModuleType' => 3, 'Prefix' => 'WPTEST'];
$GLOBALS['MODULES']['{WPTEST}'] = [990300];
mkinst(990300, 'Wärmepumpe', 0); mkvar(990301, 1, 1, 'Betriebsart', 990300, false, '');
function WPTEST_GetFunctions(int $id): array { return [['contractType' => 'heatpump', 'contractVersion' => '1.19', 'operatingModeNormID' => 990301]]; }
$we = new ReflectionMethod($m, 'wpErkennen'); $we->setAccessible(true);
check('G47 Wärmepumpe: Betriebsart aus dem heatpump-Vertrag gefunden', $we->invoke($m) === 990301);
unset($GLOBALS['MODULINFO']['{WPTEST}']);
// Vorschau: Nachbargebäude ein- und ausblenden
$m->attrs['Haus'] = json_encode(['eigen' => [], 'nachbarn' => [[[-5, -10], [5, -10], [5, -18], [-5, -18]]], 'fassaden' => []]);
$m->fieldUpdates = [];
$m->UIVorschau(json_encode([['Kennung' => 'A', 'Name' => 'Süd', 'Azimut' => 180, 'Aktiv' => true]]), 0, 'heute', true);
$mit = base64_decode(substr(array_column($m->fieldUpdates, 2, 0)['Himmel'] ?? '', 26));
$m->fieldUpdates = [];
$m->UIVorschau(json_encode([['Kennung' => 'A', 'Name' => 'Süd', 'Azimut' => 180, 'Aktiv' => true]]), 0, 'heute', false);
$ohne = base64_decode(substr(array_column($m->fieldUpdates, 2, 0)['Himmel'] ?? '', 26));
check('G48 Vorschau: Nachbargebäude ein- und ausblendbar', str_contains($mit, 'Nachbargebäude') && !str_contains($ohne, 'Nachbargebäude'));
$m->attrs['Haus'] = '{}';
// Kachel (0.7.0)
check('G49 Himmel aus Einstrahlung: klar, heiter, wolkig, bedeckt, Regen, Nacht', VSCHLogik::himmel(800, 50, null)['art'] === 'sonnig' && VSCHLogik::himmel(500, 50, null)['art'] === 'heiter'
    && VSCHLogik::himmel(300, 50, null)['art'] === 'wolkig' && VSCHLogik::himmel(100, 50, null)['art'] === 'bedeckt' && VSCHLogik::himmel(800, 50, true)['art'] === 'regen'
    && VSCHLogik::himmel(800, -5, null)['art'] === 'nacht' && VSCHLogik::himmel(null, 30, null)['art'] === 'unbekannt');
$html = $m->GetVisualizationTile();
preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $html, $km);
$kd = json_decode($km[1] ?? 'null', true);
check('G50 Kachel: Seite mit Daten (Sonne, Bahn, Geräte mit Stellung und Weg, Texte)', is_array($kd) && isset($kd['sonne'], $kd['tag']['klar'], $kd['texte']['Automatic']) && count($kd['geraete']) >= 1
    && array_key_exists('zu', $kd['geraete'][0]) && $kd['geraete'][0]['weg'] !== [] && $kd['bedienbar'] === true, json_encode(array_keys((array)$kd)));
$z0 = $m->attrs['Zustand'];
$m->attrs['Zustand'] = '{}'; // frisch angelegt: noch kein Grund im Zustand (Live-Befund 0.7.1: end() auf Ausdruck → Abbruch)
$frisch = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $fm) ? $fm[1] : 'null', true);
check('G54 Kachel ohne bisherigen Regeltakt: Grund aus dem Probelauf, kein Abbruch', is_array($frisch) && ($frisch['geraete'][0]['grund'] ?? '') !== '', json_encode($frisch['geraete'][0] ?? null));
$m->attrs['Zustand'] = $z0;
$m->kachel = [];
$m->Tick();
$vor = count($m->kachel);
$m->Tick();
check('G51 Kachel wird im Regeltakt aktualisiert, ohne Änderung nicht erneut', $vor === 1 && count($m->kachel) === 1, (string)$vor);
$_GET = ['json' => 1, 'bg' => '1c1c1e'];
ob_start(); $m->ProcessHookData(); $hj = json_decode((string)ob_get_clean(), true);
check('G52 IPSView-Seite: nur Anzeige, Hintergrund übernommen', ($hj['bedienbar'] ?? true) === false && ($hj['bg'] ?? '') === '#1c1c1e');
$_GET = [];
ob_start(); $m->ProcessHookData(); $hh = (string)ob_get_clean();
check('G53 IPSView-Seite lädt sich jede Minute neu', str_contains($hh, 'setInterval') && str_contains($hh, 'verschattung12345?json=1'));
// Schalter je Behang als Variable
$m->ApplyChanges();
$sid = @IPS_GetObjectIDByIdent('Aktiv601', 12345);
check('G55 Schalter „Automatik <Name>“ je Behang, neu eingeschaltet', $sid !== false && GetValue($sid) === true && $GLOBALS['OBJ'][$sid]['action'] === true);
$m->RequestAction('Aktiv601', false);
$kd2 = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $mm) ? $mm[1] : 'null', true);
$g601 = array_values(array_filter($kd2['geraete'], fn($g) => $g['schalter'] === 'Aktiv601'))[0] ?? null;
check('G56 Schalter per RequestAction; Kachel zeigt ihn mit Regeln', GetValue($sid) === false && ($g601['aktiv'] ?? null) === false && str_contains($kd2['regeln'] ?? '', 'Was') === false && ($kd2['regeln'] ?? '') !== '');
$m->UISchalter(601, true);
check('G58 Formular-Liste „Automatik je Behang“ schaltet die Variable sofort', GetValue($sid) === true);
$fm = json_decode($m->GetConfigurationForm(), true);
$liste = null;
array_walk_recursive($fm, function () {});
foreach ($fm['actions'] as $act) { foreach ((array)($act['items'] ?? []) as $it) { if (($it['name'] ?? '') === 'Schalter') { $liste = $it; } } }
check('G59 Liste „Automatik je Behang“ im Aktionsbereich mit Häkchen je Behang', $liste !== null && in_array(601, array_column($liste['values'], 'Position'), true) && str_contains($liste['onEdit'], 'VSCH_UISchalter'));
$w0 = json_decode($m->attrs['Zustand'], true)['_waerme'] ?? null;
check('G60 Sonnenwärme: Tageszähler im Zustand, Variablen „Sonnenwärme heute“ und „Hitze abgehalten heute“', is_array($w0) && isset($w0['tag'], $w0['rein'], $w0['ab'])
    && @IPS_GetObjectIDByIdent('WaermeHeute', 12345) !== false && @IPS_GetObjectIDByIdent('AbgehaltenHeute', 12345) !== false, json_encode($w0));
check('G61 Kachel: Wärmekarte mit klarem-Himmel-Vergleich, Wärme je Behang', array_key_exists('waerme', $kd2) && ($kd2['waerme'] === null || isset($kd2['waerme']['klar'])) && array_key_exists('waerme', $kd2['geraete'][0]), json_encode($kd2['waerme']));
$fz = json_decode($m->GetConfigurationForm(), true);
$fl = false; array_walk_recursive($fz, function ($v, $k) use (&$fl) { if ($k === 'name' && $v === 'Flaeche') { $fl = true; } });
$gw = false; array_walk_recursive($fz, function ($v, $k) use (&$gw) { if ($k === 'name' && $v === 'GWert') { $gw = true; } });
check('G62 Formular: Spalte Fensterfläche und Verglasung', $fl && $gw);
$m->RequestAction('Aktiv601', true);
$alt = $m->props['Geraete'];
$m->props['Geraete'] = json_encode(array_values(array_filter(json_decode($alt, true), fn($g) => $g['Position'] !== 601)));
$m->ApplyChanges();
check('G57 Behang aus der Liste entfernt → Schalter entfernt', @IPS_GetObjectIDByIdent('Aktiv601', 12345) === false);
$m->props['Geraete'] = $alt;
$m->ApplyChanges();
// Sonnenwärme mit Sensor: zählt im Regeltakt, Tageswechsel merkt gestern
$sicher = [$m->props['HelligkeitID'] ?? 0, $m->attrs['Zustand'], $GLOBALS['CLOCK']];
$m->props['HelligkeitID'] = 987; // 412 W/m²
$m->Tick(); $GLOBALS['CLOCK'] += 120; $m->Tick();
$wz = json_decode($m->attrs['Zustand'], true)['_waerme'] ?? [];
$kw = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $wm) ? $wm[1] : 'null', true);
check('G65 Markise ohne Fläche zählt nicht mit', !isset($wz['je']['g701']) && isset($wz['je']['g601']), json_encode($wz['je'] ?? null));
check('G63 Sonnenwärme mit Sensor: Leistung jetzt und Wh zählen, Kachel mit klarem Himmel', ($wz['jetzt'] ?? 0) > 0 && ($wz['rein'] ?? 0) + ($wz['ab'] ?? 0) > 0
    && ($kw['waerme']['klar'] ?? 0) > 0 && abs((float)GetValue(IPS_GetObjectIDByIdent('WaermeHeute', 12345)) - round($wz['rein'] / 1000, 2)) < 0.011, json_encode([$wz, $kw['waerme'] ?? null]));
$GLOBALS['CLOCK'] = strtotime('tomorrow 08:00', $GLOBALS['CLOCK']); $m->Tick();
$wz2 = json_decode($m->attrs['Zustand'], true)['_waerme'] ?? [];
check('G64 Mitternacht: gestern gemerkt, heute beginnt bei 0', ($wz2['gestern']['rein'] ?? -1) == $wz['rein'] && ($wz2['rein'] ?? -1) == 0 && $wz2['tag'] !== $wz['tag'], json_encode($wz2));
[$m->props['HelligkeitID'], $m->attrs['Zustand'], $GLOBALS['CLOCK']] = $sicher;
// Vertrag shading 1.1: Erwartung der nächsten 6 Stunden (HeishaMon-Raumführung)
$st = json_decode($m->GetState(), true);
check('G66 GetState 1.1: Vertrag, Modus, Sonnenwärme, 6 Stundenwerte, ohne PV-Prognose basis clearSky', ($st['contractType'] ?? '') === 'shading' && ($st['contractVersion'] ?? '') === '1.1'
    && in_array($st['mode'], ['heat', 'cool', 'neutral'], true) && count($st['gainNextHoursWh']) === 6 && $st['basis'] === 'clearSky' && array_sum($st['gainNextHoursWh']) > 0
    && count($st['devices']) >= 1 && array_key_exists('gainTodayWh', $st['devices'][0]) && array_key_exists('ts', $st), json_encode($st));
$GLOBALS['MODULES']['{257DD4E8-9705-462E-89FC-56D0A1038353}'] = [900];
$GLOBALS['PVF'] = ['faktor' => 1.0, 'alter' => 600, 'schnee' => false];
$klar = json_decode($m->GetState(), true);
$GLOBALS['PVF']['faktor'] = 0.0;
$trueb = json_decode($m->GetState(), true);
check('G67 Mit PV-Prognose: basis forecast; klare Prognose ≈ Klarhimmel, bedeckte Prognose → keine Sonnenwärme', $klar['basis'] === 'forecast' && $trueb['basis'] === 'forecast'
    && abs(array_sum($klar['gainNextHoursWh']) - array_sum($st['gainNextHoursWh'])) <= 0.05 * array_sum($st['gainNextHoursWh']) + 2 && array_sum($trueb['gainNextHoursWh']) === 0,
    json_encode([$st['gainNextHoursWh'], $klar['gainNextHoursWh'], $trueb['gainNextHoursWh']]));
$GLOBALS['PVF'] = ['faktor' => 1.0, 'alter' => 7 * 3600, 'schnee' => false];
$alt = json_decode($m->GetState(), true);
$GLOBALS['PVF'] = ['faktor' => 1.0, 'alter' => 600, 'schnee' => true];
$sch = json_decode($m->GetState(), true);
check('G68 Veraltete PV-Prognose (> 6 h) oder Schnee auf den Modulen → basis clearSky', $alt['basis'] === 'clearSky' && $sch['basis'] === 'clearSky');
unset($GLOBALS['MODULES']['{257DD4E8-9705-462E-89FC-56D0A1038353}']);
$h0 = json_decode($m->GetState(), true)['heating'] ?? null;
$m->props['Heizung'] = 2;
$h2 = json_decode($m->GetState(), true)['heating'] ?? null;
$m->props['Heizung'] = 0;
$fh = json_decode($m->GetConfigurationForm(), true);
$hz = []; array_walk_recursive($fh, function ($v, $k) use (&$hz) { if ($k === 'name' && in_array($v, ['Heizung', 'WHeizung'], true)) { $hz[$v] = true; } });
check('G69 Heizungsart: Abfrage in Feinheiten und Assistent, im Vertrag als heating (unknown/floor …)', $h0 === 'unknown' && $h2 === 'floor' && isset($hz['Heizung'], $hz['WHeizung']), json_encode([$h0, $h2, $hz]));
// Nachtfunktion im Regeltakt: Winternacht schließt, Morgen öffnet wieder
$sicherN = [$m->props['Geraete'], $m->props['TemperaturID'] ?? 0, $m->attrs['Zustand'], $GLOBALS['CLOCK'], GetValue(601), GetValue(602)];
mkvar(990, VARIABLETYPE_FLOAT, 2.0, 'Außentemperatur', 0, false, '~Temperature');
$gN = json_decode($m->props['Geraete'], true); $gN[0]['Nachts'] = 1; $m->props['Geraete'] = json_encode($gN);
$m->props['TemperaturID'] = 990;
SetValue(601, 0); SetValue(602, 0); $m->attrs['Zustand'] = '{}';
$GLOBALS['CLOCK'] = ts('2026-12-10 20:00'); $m->Tick();
$zuN = GetValue(601); $lamN = GetValue(602);
$GLOBALS['CLOCK'] = ts('2026-12-11 10:00'); $m->Tick();
check('G70 Regeltakt: Winternacht → Raffstore ganz zu mit Lamellen zu; Morgen → wieder auf', $zuN === 100 && $lamN === 100 && GetValue(601) === 0, json_encode([$zuN, $lamN, GetValue(601)]));
$GLOBALS['CLOCK'] = ts('2026-12-10 20:00'); $m->Tick(); $m->props['NachtMorgen'] = 660; // 11:00
$GLOBALS['CLOCK'] = ts('2026-12-11 10:00'); $m->Tick(); $frueh = GetValue(601);
$GLOBALS['CLOCK'] = ts('2026-12-11 11:05'); $m->Tick(); $spaet = GetValue(601); $m->props['NachtMorgen'] = 420;
check('G70b „Morgens frühestens 11:00“: um 10:00 noch zu, nach 11:00 auf', $frueh === 100 && $spaet === 0, json_encode([$frueh, $spaet]));
$GLOBALS['MODULES']['{A92CA7FD-B746-45C4-902B-3CBAE1F3FA27}'] = [995001];
SetValue(601, 0); $m->attrs['Zustand'] = '{}';
$GLOBALS['CLOCK'] = ts('2026-12-10 20:00'); $m->Tick(); $zuA = GetValue(601);
$fA = json_encode(json_decode($m->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
unset($GLOBALS['MODULES']['{A92CA7FD-B746-45C4-902B-3CBAE1F3FA27}']);
check('G70c Automat fährt den Behang (shutters 1.0): Nachtfunktion ruht dort, Formular weist darauf hin', $zuA === 0 && str_contains($fA, 'Automat öffnet und schließt'), json_encode([$zuA]));
// Stellung unsicher (Live-Befund 25.11.): Automat hat geöffnet, das Gerät meldet nichts – Variable steht noch auf „zu“
$GLOBALS['MODULES']['{A92CA7FD-B746-45C4-902B-3CBAE1F3FA27}'] = [995001];
$GLOBALS['CLOCK'] = ts('2026-12-11 10:00'); SetValue(601, 100); $GLOBALS['OBJ'][601]['updated'] = ts('2026-12-10 17:00');
$GLOBALS['AUTOMAT_CMD'] = ['value' => 0, 'ts' => ts('2026-12-11 08:00')];
$sw = $m->attrs['Gesendet']; $m->attrs['Gesendet'] = '{}';
$kU = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $um) ? $um[1] : 'null', true);
$gU = array_values(array_filter($kU['geraete'], fn($g) => $g['schalter'] === 'Aktiv601'))[0] ?? [];
$m->Tick();
check('G70d Automat-Befehl „auf“ (08:00) jünger als letzte Meldung (gestern 17:00): Stellung vermutet offen, Hinweis auf Kachel und im Gerätewächter', ($gU['zu'] ?? 1) == 0 && str_contains((string)($gU['unsicher'] ?? ''), 'keine Rückmeldung seit 10.12. 17:00')
    && str_contains((string)$m->GetValue('Geraetewaechter'), 'meldet keine Stellung'), json_encode([$gU['zu'] ?? null, $gU['unsicher'] ?? null, $m->GetValue('Geraetewaechter')]));
$GLOBALS['OBJ'][601]['updated'] = ts('2026-12-11 08:01');
$m->attrs['Gesendet'] = '{}';
$kU2 = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $um) ? $um[1] : 'null', true);
$gU2 = array_values(array_filter($kU2['geraete'], fn($g) => $g['schalter'] === 'Aktiv601'))[0] ?? [];
check('G70e Gerät hat sich nach dem Befehl gemeldet → keine Vermutung, gemeldeter Wert gilt', array_key_exists('unsicher', $gU2) && $gU2['unsicher'] === null && $gU2['zu'] == 1, json_encode($gU2));
unset($GLOBALS['AUTOMAT_CMD'], $GLOBALS['MODULES']['{A92CA7FD-B746-45C4-902B-3CBAE1F3FA27}']); $GLOBALS['OBJ'][601]['updated'] = 0; $m->attrs['Gesendet'] = $sw;
[$m->props['Geraete'], $m->props['TemperaturID'], $m->attrs['Zustand'], $GLOBALS['CLOCK']] = array_slice($sicherN, 0, 4);
SetValue(601, $sicherN[4]); SetValue(602, $sicherN[5]);
// HeishaMon-Abfrage (1.46.0): Hinweis + Schalter nur, wenn dort verfügbar und aus; Einschalten nur über dessen Schaltvariable
mkinst(994, 'Wärmepumpe', 0); mkvar(995, VARIABLETYPE_BOOLEAN, false, 'Sonnenwärme der Verschattung nutzen', 994, true, '~Switch', 'RoomShift_SolarAssist');
$GLOBALS['MODULES']['{1919151A-3C0F-4C09-B906-291638EC1469}'] = [994];
$fH = json_encode(json_decode($m->GetConfigurationForm(), true));
$GLOBALS['BEFEHLE'] = [];
$tH = $m->UIHeishaSonne();
$fH2 = json_encode(json_decode($m->GetConfigurationForm(), true));
check('G71 HeishaMon: Hinweis und Knopf, Klick schaltet dessen Variable (RequestAction), danach kein Hinweis mehr', str_contains($fH, 'VSCH_UIHeishaSonne') && in_array([995, true], $GLOBALS['BEFEHLE'], true)
    && GetValue(995) === true && !str_contains($fH2, 'VSCH_UIHeishaSonne') && $m->UIHeishaSonne() !== $tH, $tH);
unset($GLOBALS['MODULES']['{1919151A-3C0F-4C09-B906-291638EC1469}']);
// Gerätewächter im Regeltakt: Behang bleibt stecken → nach Wiederholung + 5 min Störung in Variable, Kachel, GetState; Fahrten gezählt
$sicherW = [$m->attrs['Zustand'], $GLOBALS['CLOCK'], GetValue(601)];
$m->attrs['Zustand'] = '{}'; SetValue(601, 0); SetValue(602, 0); $GLOBALS['CLOCK'] = ts('2026-07-01 13:30');
$GLOBALS['STECKT'] = 601; // Nachbau: Befehle an 601 kommen nicht an
$m->Tick(); $GLOBALS['CLOCK'] += 360; $m->Tick(); $GLOBALS['CLOCK'] += 360; $m->Tick();
unset($GLOBALS['STECKT']);
$stW = json_decode($m->GetState(), true);
$d601 = array_values(array_filter($stW['devices'], fn($d) => $d['positionID'] === 601))[0] ?? [];
check('G73 Gerätewächter: Raffstore kommt nicht an → Störung in Variable „Gerätewächter“ und GetState, Fahrten gezählt', str_contains((string)$m->GetValue('Geraetewaechter'), 'Raffstore Büro')
    && is_string($d601['fault'] ?? null) && ($d601['movesToday'] ?? 0) >= 2, json_encode([$m->GetValue('Geraetewaechter'), $d601]));
SetValue(601, 100); $m->Tick();
check('G74 … am Ziel angekommen → Störung weg', $m->GetValue('Geraetewaechter') === '', (string)$m->GetValue('Geraetewaechter'));
[$m->attrs['Zustand'], $GLOBALS['CLOCK']] = array_slice($sicherW, 0, 2); SetValue(601, $sicherW[2]);
// Abwesenheit (Idee 5): Anwesenheitssimulation aktiv → niemand zu Hause; eigene Variable mit Art
$a0 = array_key_exists('absent', $sA = json_decode($m->GetState(), true)) ? $sA['absent'] : 'x';
mkinst(996, 'Anwesenheitssimulation', 0, '{00F44496-648D-4AE0-9AC8-A6002EFCEF54}'); mkvar(997, VARIABLETYPE_BOOLEAN, true, 'Simulation aktiv', 996, true, '~Switch', 'Active');
$a1 = json_decode($m->GetState(), true)['absent'] ?? 'x';
mkvar(998, VARIABLETYPE_BOOLEAN, true, 'Anwesend', 0, false, '~Presence');
$m->props['AnwesenheitID'] = 998; $a2 = json_decode($m->GetState(), true)['absent'] ?? 'x';
$m->props['AnwesenheitArt'] = 1; $a3 = json_decode($m->GetState(), true)['absent'] ?? 'x';
$m->props['AnwesenheitID'] = 0; $m->props['AnwesenheitArt'] = 0;
check('G75 Abwesenheit: ohne Quelle unbekannt; Simulation aktiv → niemand da; eigene Variable „wahr = anwesend“ → jemand da, „wahr = abwesend“ → niemand da', $a0 === null && $a1 === true && $a2 === false && $a3 === true, json_encode([$a0, $a1, $a2, $a3]));
$gA = $m->props['Geraete']; $tA = $m->props['TemperaturID'] ?? 0;
mkvar(999, VARIABLETYPE_FLOAT, 22.0, 'Raumtemperatur', 0, false, '~Temperature'); mkvar(1000, VARIABLETYPE_FLOAT, 15.0, 'Außen', 0, false, '~Temperature');
$gx = json_decode($gA, true); $gx[0]['RaumTemp'] = 999; $m->props['Geraete'] = json_encode($gx); $m->props['TemperaturID'] = 1000;
$w = new ReflectionMethod($m, 'regeln'); $w->setAccessible(true);
$wegAb = implode("\n", (array)($w->invoke($m, true)['Raffstore Büro'] ?? []));
SetValue(997, false);
$wegDa = implode("\n", (array)($w->invoke($m, true)['Raffstore Büro'] ?? []));
[$m->props['Geraete'], $m->props['TemperaturID']] = [$gA, $tA];
check('G76 Raum behaglich (22 °C): niemand zu Hause → voll beschatten mit Grund, jemand da → behaglich', str_contains($wegAb, 'Niemand zu Hause') && !str_contains($wegDa, 'Niemand zu Hause'), $wegAb);
// Szenen (Idee 6): „Alle auf“ wirkt wie Handbedienung bis zum Sonnenwechsel, „Automatik“ gibt sofort zurück; Markise fährt bei „Alle zu“ nicht aus
$sicherS = [$m->attrs['Zustand'], $GLOBALS['CLOCK'], GetValue(601), GetValue(701)];
$m->attrs['Zustand'] = '{}'; $GLOBALS['CLOCK'] = ts('2026-07-01 13:30'); SetValue(601, 0); SetValue(701, 0);
$m->Tick(); $s0 = GetValue(601);
$tS = $m->Szene('auf'); $s1 = GetValue(601);
$GLOBALS['CLOCK'] += 60; $m->Tick(); $s2 = GetValue(601);
$m->Szene('automatik'); $s3 = GetValue(601);
check('G77 Szene „Alle auf“: Behang hoch und bleibt oben (wie Handbedienung); „Automatik“ → sofort wieder beschattet', $s0 === 100 && $s1 === 0 && $s2 === 0 && $s3 === 100 && str_contains($tS, 'Alle auf'), json_encode([$s0, $s1, $s2, $s3, $tS]));
SetValue(701, 0); $m->Szene('zu');
check('G78 Szene „Alle zu“: Markise fährt nicht aus; über RequestAction von der Kachel erreichbar', GetValue(701) === 0 && (function () use ($m) { $m->RequestAction('Szene', 'auf'); return GetValue(601) === 0; })());
[$m->attrs['Zustand'], $GLOBALS['CLOCK']] = array_slice($sicherS, 0, 2); SetValue(601, $sicherS[2]); SetValue(701, $sicherS[3]);
// Vorschau (Idee 3): kräftige Sonne heute noch auf welche Fassade
$kv = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $vm) ? $vm[1] : 'null', true);
$vz = $kv['vorschau']['zeiten'] ?? [];
$GLOBALS['MODULES']['{257DD4E8-9705-462E-89FC-56D0A1038353}'] = [900];
$GLOBALS['PVF'] = ['faktor' => 0.0, 'alter' => 600, 'schnee' => false];
$kv2 = json_decode(preg_match('/handleMessage\((\{.*\})\);<\/script>$/s', $m->GetVisualizationTile(), $vm) ? $vm[1] : 'null', true);
unset($GLOBALS['MODULES']['{257DD4E8-9705-462E-89FC-56D0A1038353}']);
check('G72 Vorschau: Mittag im Juli, Süd → Zeitraum ab jetzt (ohne PV-Prognose „klarer Himmel“); bedeckte Prognose → nichts', ($kv['vorschau']['basis'] ?? '') === 'clearSky' && $vz !== []
    && $vz[0][0] === 'A' && $vz[0][2] >= $GLOBALS['CLOCK'] && $vz[0][3] > $vz[0][2] && ($kv2['vorschau']['basis'] ?? '') === 'forecast' && ($kv2['vorschau']['zeiten'] ?? null) === [], json_encode([$kv['vorschau'] ?? null, $kv2['vorschau'] ?? null]));
// Status 201 ohne Standort
$GLOBALS['CONF_PROP'][500]['Location'] = json_encode(['latitude' => 0, 'longitude' => 0]);
$m2 = new VerschattungTest(22222);
$m2->Create();
$m2->ApplyChanges();
check('G19 ohne Standort: Status 201, Timer aus, Instanz trotzdem angelegt', $m2->status === 201 && $m2->timers['Tick'] === 0);
check('G20 Formular auch ohne Standort', is_array(json_decode($m2->GetConfigurationForm(), true)));
$GLOBALS['CONF_PROP'][500]['Location'] = json_encode(['latitude' => $LAT, 'longitude' => $LON]);
// WarnHub-Vertrag: nur feste Standorte
$GLOBALS['MODULES']['{97621F9C-C61B-4A7F-9B03-C34BC58B04A6}'] = [900];
$GLOBALS['CONF_PROP'][900]['SchutzaktionVorlaufMinuten'] = 30;
$GLOBALS['WHUB'] = ['contractVersion' => '1.0', 'standorte' => [
    ['standortKey' => 'h', 'name' => 'Zuhause', 'active' => true, 'mobile' => false, 'isSystemLocation' => true],
    ['standortKey' => 'auto', 'name' => 'Auto', 'active' => true, 'mobile' => true, 'isSystemLocation' => false]],
    'warnings' => [['standortKey' => 'auto', 'category' => 'sturm', 'hazard' => 'wind', 'event' => 'ORKAN', 'onsetTs' => $GLOBALS['CLOCK'] - 60, 'expiresTs' => $GLOBALS['CLOCK'] + 3600]]];
function WHUB_GetActiveWarnings(int $id): string { return json_encode($GLOBALS['WHUB']); }
SetValue(800, 1.0);
$m->props['WindID'] = 0;
$m->attrs['WindSeit'] = '{}';
$GLOBALS['CLOCK'] += 3600;
$m->Tick();
check('G21 Sturm am Auto-Standort: Markise darf ausfahren', GetValue(701) === 100, (string)GetValue(701));
$GLOBALS['WHUB']['warnings'][] = ['standortKey' => 'h', 'category' => 'sturm', 'hazard' => 'wind', 'event' => 'STURMBÖEN', 'onsetTs' => $GLOBALS['CLOCK'] + 20 * 60, 'expiresTs' => $GLOBALS['CLOCK'] + 7200];
$m->Tick();
check('G22 Sturm zuhause in 20 min (Vorlauf 30): Markise fährt jetzt ein', GetValue(701) === 0, (string)GetValue(701));
// Schutzaktion von WarnHub auf den Raffstore: bleibt stehen, auch wenn die Sonne ihn sonst fahren würde
$GLOBALS['WHUB']['warnings'] = [];
$GLOBALS['WHUB_P'] = ['contractVersion' => '1.0', 'actions' => [['index' => 3, 'name' => 'Raffstore hoch', 'enabled' => true, 'targetVariableID' => 601, 'targetInstanceID' => 600,
    'active' => true, 'activeEpisodes' => [['event' => 'HAGEL']], 'autoRestore' => null]]];
function WHUB_GetProtectionState(int $id): string { return json_encode($GLOBALS["WHUB_P"] ?? ["contractVersion" => "1.0", "actions" => []]); }
SetValue(601, 0);
$z = json_decode($m->attrs['Zustand'], true);
$z['g601'] = ['soll' => false, 'wir' => false];
$m->attrs['Zustand'] = json_encode($z);
$GLOBALS['CLOCK'] += 7200;
$GLOBALS['BEFEHLE'] = [];
$m->Tick();
check('G24 von WarnHub gesicherter Raffstore fährt nicht', GetValue(601) === 0 && !in_array(601, array_column($GLOBALS['BEFEHLE'], 0), true), json_encode($GLOBALS['BEFEHLE']));
check('G25 Status nennt WarnHub', strpos((string)$m->GetValue('Status'), 'HAGEL') !== false, (string)$m->GetValue('Status'));
$GLOBALS['WHUB_P']['contractVersion'] = '2.0';
$m->Tick();
check('G26 fremde Hauptversion: Vertrag wird ignoriert', GetValue(601) === 100, (string)GetValue(601));
check('G23 GetState liefert Geräte', count(json_decode($m->GetState(), true)['devices']) === 2);

// ---------------------------------------------------------------------------
heading('I Automatische Erkennung (Nachbildung eines echten Bestands)');
$zw = '{101352E1-88C7-4F16-998B-E20D50779AF6}';
$sh = '{362656D9-579E-F416-7C0B-CD01C08A3800}';
$mt = '{MATTER}';
$zwave = fn(int $b, string $n) => ['name' => $n, 'ort' => 'Jalousien', 'modul' => $zw, 'vars' => [
    [$b + 1, 'Position', 'IntensityVariable', 1, '~Shutter', true], [$b + 2, 'Drehwinkel', '', 1, '~Lamella', true],
    [$b + 3, 'Status', 'StatusVariable', 0, '~Switch', true], [$b + 4, 'Sicherung (RF)', 'ProtectionRFVariable', 1, '~ProtectionRF.ZWave', true],
    [$b + 5, 'Meter (2), Elektro, W', 'Meter2Variable', 2, '~Watt.3680', false]]];
$shelly = fn(int $b, string $n) => ['name' => $n, 'ort' => 'Jalousien', 'modul' => $sh, 'vars' => [
    [$b + 1, 'Position', 'CoverPosition', 1, '~Shutter.Reversed', true], [$b + 2, 'Status', 'State', 1, '~ShutterMoveStop', true],
    [$b + 3, 'Lamellenposition', 'SlatPosition', 1, '~Lamella.Reversed', true], [$b + 4, 'Eingang 1', 'Input0', 0, '~Switch', false]]];
$kontakt = fn(int $b, string $n) => ['name' => $n, 'ort' => 'Öffnungskontakte', 'modul' => $mt, 'vars' => [
    [$b + 1, 'Status', 'E1_BooleanState_State', 0, '', true], [$b + 2, 'Ersatz erforderlich', 'E0_PowerSource_BatReplacementNeeded', 0, '', false]]];
$IN = [
    100 => $zwave(100, 'Jalousie Wohnen Rechts'), 110 => $zwave(110, 'Jalousie Wohnen Links'), 120 => $zwave(120, 'Jalousie Esszimmer'),
    130 => $shelly(130, 'Jalousie Kind I'), 140 => $shelly(140, 'Jalousie Kind II'), 150 => $shelly(150, 'Jalousie Schlafzimmer'),
    160 => ['name' => 'Markise', 'ort' => 'Jalousien', 'modul' => $zw, 'vars' => [[161, 'Position', 'IntensityVariable', 1, '~Shutter', true], [162, 'Sicherung (lokal)', 'ProtectionVariable', 1, '~Protection.ZWave', true]]],
    170 => ['name' => 'Jalousien Position Wohnzimmer', 'ort' => 'Jalousien Wohnen', 'modul' => VSCHErkennung::GRUPPE_GUID, 'vars' => [[171, 'Position', 'Status', 1, '~Shutter', true]]],
    200 => $kontakt(200, 'Wohnen Terrassentür Links'), 210 => $kontakt(210, 'Wohnen Terrassentür Rechts'), 220 => $kontakt(220, 'Essen Terrassentür'),
    230 => $kontakt(230, 'Kind 1 Balkontüre'), 240 => $kontakt(240, 'Kind 2 Balkontüre'), 250 => $kontakt(250, 'Schlafzimmer Fenster Links'),
    260 => $kontakt(260, 'Schlafzimmer Fenster Rechts'), 270 => $kontakt(270, 'Küche Fenster'),
    280 => ['name' => 'Haustüre', 'ort' => 'Schlösser', 'modul' => $zw, 'vars' => [[281, 'Türschloß (Türstatus)', 'DoorLockDoorState', 0, '~Lock', true]]],
    300 => ['name' => 'Wetterstation', 'ort' => 'Geräte', 'modul' => '{FROGGIT}', 'vars' => [
        [301, 'Windböe', 'windgustmph', 2, '~WindSpeed.kmh', false], [302, 'Windböe (Max.) Tag', 'maxdailygust', 2, '~WindSpeed.kmh', false],
        [303, 'Windgeschwindigkeit', 'windspeedmph', 2, '~WindSpeed.kmh', false], [304, 'Windrichtung', 'winddir_int', 1, '~WindDirection', false],
        [305, 'Regenrate', 'rainratein', 2, '~Rainfall', false], [306, 'Regenmenge Tag', 'dailyrainin', 2, '~Rainfall', false],
        [307, 'Außentemperatur', 'tempf', 2, '~Temperature', false], [308, 'Innentemperatur', 'tempinf', 2, '~Temperature', false],
        [309, 'Gefühlte Temperatur', 'windchill', 2, '~Temperature', false], [310, 'Taupunkt', 'dewpoint', 2, '~Temperature', false],
        [311, 'Solar Einstrahlung', 'solarradiation', 1, '~Illumination', false]]],
    320 => ['name' => 'Wetter-Prognose', 'ort' => '', 'modul' => '{OWM}', 'vars' => [[321, 'Windgeschwindigkeit #1', '', 2, 'OpenWeatherMap.WindSpeed', false]]],
    330 => ['name' => 'Sensor Wohnzimmer', 'ort' => 'Sensoren', 'modul' => $zw, 'vars' => [[331, 'Helligkeit', '', 2, 'Illumination', false]]],
    350 => ['name' => 'Börsenpreis', 'ort' => '', 'modul' => '{SPOT}', 'vars' => [[351, 'Börsenpreis jetzt', 'Price', 2, 'SPOT.Price', false]]],
    360 => ['name' => 'Mähroboter', 'ort' => 'Garten', 'modul' => '{ROBO}', 'vars' => [[361, 'Regen erkannt', 'rain', 0, '', false]]],
    380 => ['name' => 'Hydraulik', 'ort' => '', 'modul' => '', 'vars' => [[381, 'Wasserfluss-Geschwindigkeit', 'speed', 1, '', false]]],
    370 => ['name' => 'Thermostat Windfang', 'ort' => 'EG', 'modul' => $zw, 'vars' => [[371, 'Windfang Isttemperatur', 'temp', 2, '~Temperature', false]]],
    340 => ['name' => 'Kohlekasten', 'ort' => '', 'modul' => '{TESSIE}', 'vars' => [[341, 'Außentemperatur (°C)', '', 2, '', false]]],
];
$G = array_column(VSCHErkennung::geraete($IN, []), null, 'Name');
check('I1 sieben Behänge, Gruppensteuerung ausgelassen', count($G) === 7 && !isset($G['Jalousien Position Wohnzimmer']), implode(', ', array_keys($G)));
check('I2 Z-Wave: Position + Drehwinkel → Raffstore', ($G['Jalousie Wohnen Rechts']['Position'] ?? 0) === 101 && $G['Jalousie Wohnen Rechts']['Lamelle'] === 102 && $G['Jalousie Wohnen Rechts']['Typ'] === 'raffstore' && $G['Jalousie Wohnen Rechts']['LamelleUmgekehrt'] === false);
check('I3 Shelly: ~Lamella.Reversed → umgekehrt', ($G['Jalousie Kind I']['Lamelle'] ?? 0) === 133 && $G['Jalousie Kind I']['LamelleUmgekehrt'] === true);
check('I4 Markise: Typ Markise, ohne Lamelle', ($G['Markise']['Typ'] ?? '') === 'markise' && $G['Markise']['Lamelle'] === 0 && $G['Markise']['Position'] === 161);
check('I5 Kontakt Wohnen Rechts → Terrassentür Rechts', ($G['Jalousie Wohnen Rechts']['Kontakt'] ?? 0) === 211);
check('I6 Kontakt Wohnen Links → Terrassentür Links', ($G['Jalousie Wohnen Links']['Kontakt'] ?? 0) === 201);
check('I7 Kontakt Esszimmer → Essen Terrassentür', ($G['Jalousie Esszimmer']['Kontakt'] ?? 0) === 221);
check('I8 Kontakt Kind I → Kind 1 (römisch = arabisch)', ($G['Jalousie Kind I']['Kontakt'] ?? 0) === 231);
check('I9 Kontakt Kind II → Kind 2, nicht Kind 1', ($G['Jalousie Kind II']['Kontakt'] ?? 0) === 241);
check('I10 Schlafzimmer: zwei Kontakte an einem Fenster → beide (Live-Befund 24.11.)', ($G['Jalousie Schlafzimmer']['Kontakt'] ?? -1) === 251 && ($G['Jalousie Schlafzimmer']['Kontakt2'] ?? -1) === 261, json_encode($G['Jalousie Schlafzimmer'] ?? null));
check('I10b Seite trennt weiterhin: Wohnen Rechts nur Terrassentür Rechts', ($G['Jalousie Wohnen Rechts']['Kontakt2'] ?? -1) === 0);
check('I10c Fensterfront mit vier Kontakten: alle vier', VSCHErkennung::kontakteFuer('Rollladen Wintergarten', [[1, 'Wintergarten Flügel 1'], [2, 'Wintergarten Flügel 2'], [3, 'Wintergarten Flügel 3'], [4, 'Wintergarten Tür']]) === [1, 2, 3, 4]);
check('I10d mehr als vier passende Kontakte: nicht raten', VSCHErkennung::kontakteFuer('Rollladen Wintergarten', [[1, 'Wintergarten A'], [2, 'Wintergarten B'], [3, 'Wintergarten C'], [4, 'Wintergarten D'], [5, 'Wintergarten E']]) === []);
check('I11 Markise: kein Kontakt', ($G['Markise']['Kontakt'] ?? -1) === 0);
check('I12 Fassade bleibt leer (Angabe des Nutzers)', array_unique(array_column($G, 'Fassade')) === ['']);
check('I13 schon zugeordnete Geräte nicht doppelt', count(VSCHErkennung::geraete($IN, [101, 161])) === 5);
check('I14 Türschloss ist kein Fensterkontakt', !in_array(281, array_column(VSCHErkennung::kontakte($IN), 0), true));
$S = VSCHErkennung::sensoren($IN, []);
check('I15 Wind: aktuelle Böe, nicht Tagesmaximum/Prognose', $S['WindID'] === 301, (string)$S['WindID']);
check('I16 Regen: Wetterstation vor Mähroboter, nie Tagesmenge', $S['RegenID'] === 305, (string)$S['RegenID']);
check('I16c Regen ohne Station: Regenmelder des Geräts', VSCHErkennung::sensoren([360 => $IN[360]], [])['RegenID'] === 361);
check('I16d Wind: „Geschwindigkeit“ ist kein Wind', VSCHErkennung::sensoren([380 => $IN[380]], [])['WindID'] === 0);
check('I16b Wind: „Börse“ ist keine „Böe“', VSCHErkennung::sensoren([350 => $IN[350]], [])['WindID'] === 0);
check('I17 Temperatur: Außentemperatur, nicht gefühlt/innen/Auto', $S['TemperaturID'] === 307, (string)$S['TemperaturID']);
check('I18 Sonne: Einstrahlung der Wetterstation (W/m², auch mit Lux-Profil), nie Innensensor', $S['HelligkeitID'] === 311, (string)$S['HelligkeitID']);
check('I18g 15-Minuten-Mittelwert nicht neben dem Rohwert (Live-Befund 24.11.)', VSCHErkennung::sensoren([300 => ['name' => 'Wetterstation', 'ort' => '', 'modul' => '', 'vars' => [[1, 'Solar Einstrahlung (MW 15 Minuten)', '', 2, '~Illumination', false], [2, 'Solar Einstrahlung', 'solarradiation', 2, '~Illumination', false]]]], [])['HelligkeitID'] === 2);
check('I18h Z-Wave „Sensor Multilevel (Beleuchtung)“ ist Raumhelligkeit', VSCHErkennung::raumSensorFuer('Jalousie Kind I', VSCHErkennung::raumSensoren([5 => ['name' => 'Sensor Kind I', 'ort' => 'Sensoren', 'modul' => '', 'vars' => [[51, 'Sensor Multilevel (Beleuchtung)', 'SensorMultilevel03Variable', 2, 'Illumination', false]]]]), 'hell') === 51);
check('I18b Lux außen, wenn keine Einstrahlung da ist', VSCHErkennung::sensoren([390 => ['name' => 'Wetter', 'ort' => '', 'modul' => '', 'vars' => [[391, 'Helligkeit außen', '', 2, '~Illumination', false]]], 330 => $IN[330]], [])['HelligkeitID'] === 391);
$RS = VSCHErkennung::raumSensoren([
    1 => ['name' => 'Thermostat Kind I', 'ort' => '', 'modul' => '', 'vars' => [[11, 'Temperatur', 'temp', 2, '~Temperature.Room', false], [12, 'Solltemperatur', 'setpoint', 2, '~Temperature.Room', false]]],
    2 => ['name' => 'Sensor Kind II', 'ort' => '', 'modul' => '', 'vars' => [[21, 'Temperatur', '', 2, '~Temperature', false], [22, 'Helligkeit', '', 2, '~Illumination', false]]],
    3 => ['name' => 'Jalousie Kind I', 'ort' => '', 'modul' => '', 'vars' => [[31, 'Position', '', 1, '~Shutter', true], [32, 'Gerätetemperatur', '', 2, '~Temperature', false]]],
    4 => ['name' => 'Wetterstation', 'ort' => '', 'modul' => '', 'vars' => [[41, 'Außentemperatur', '', 2, '~Temperature', false]]],
    5 => ['name' => 'Sensor Küche', 'ort' => '', 'modul' => '', 'vars' => [[51, 'Temperatur', '', 2, '~Temperature', false], [52, 'Temperatur', '', 2, '', false, '', '', VSCHErkennung::V_RAUMTEMP[0]]]],
]);
check('I18c Raumtemperatur: Raum und Nummer passen, Sollwert/Gerätetemperatur/Station nie', VSCHErkennung::raumSensorFuer('Jalousie Kind I', $RS, 'temp') === 11
    && VSCHErkennung::raumSensorFuer('Jalousie Kind II', $RS, 'temp') === 21 && !in_array(12, array_column($RS, 0), true)
    && !in_array(32, array_column($RS, 0), true) && !in_array(41, array_column($RS, 0), true), json_encode($RS));
check('I18d Raumhelligkeit nur im selben Raum; Behang ohne Nummer nimmt keinen „Kind II“-Sensor', VSCHErkennung::raumSensorFuer('Jalousie Kind II', $RS, 'hell') === 22
    && VSCHErkennung::raumSensorFuer('Jalousie Kind I', $RS, 'hell') === 0 && VSCHErkennung::raumSensorFuer('Rollladen Kinderzimmer', $RS, 'hell') === 0);
check('I18e Vorlage Raumtemperatur geht vor', VSCHErkennung::raumSensorFuer('Rollladen Küche', $RS, 'temp') === 52);
check('I18f Gerätezeile bekommt Raumsensoren', ($G['Jalousie Wohnen Rechts']['RaumHell'] ?? -1) === 331, json_encode($G['Jalousie Wohnen Rechts'] ?? null));
$S = VSCHErkennung::sensoren($IN, ['instanz' => 300, 'vars' => []]);
check('I19 WarnHub wertet die Station aus: Wind/Regen gar nicht zuordnen, auch nicht aus anderen Geräten', $S['WindID'] === 0 && $S['RegenID'] === 0 && ($S['hinweise']['WindID'] ?? '') === 'warnhub' && ($S['hinweise']['RegenID'] ?? '') === 'warnhub' && $S['TemperaturID'] === 307);
$IN2 = $IN + [400 => ['name' => 'Zweite Station', 'ort' => 'Wetter', 'modul' => '', 'vars' => [[401, 'Außentemperatur', 'temp', 2, '~Temperature', false]]]];
$S = VSCHErkennung::sensoren($IN2, []);
check('I20 zwei gleich gute Kandidaten: leer lassen und Hinweis', $S['TemperaturID'] === 0 && ($S['hinweise']['TemperaturID'] ?? '') === 'mehrdeutig');
check('I21 Kontaktrichtung: Matter BooleanState = true heißt zu', VSCHErkennung::kontaktUmgekehrt('', 'Status E1_BooleanState_State'));
check('I22 Kontaktrichtung: ~Window true = offen', !VSCHErkennung::kontaktUmgekehrt('~Window', 'Status STATE'));
check('I23 Kontaktrichtung: ~Window.Reversed umgekehrt', VSCHErkennung::kontaktUmgekehrt('~Window.Reversed', 'x'));
check('I24 Kontaktrichtung: Zigbee2MQTT contact = true heißt zu', VSCHErkennung::kontaktUmgekehrt('', 'Kontakt contact'));
check('I25 Kontaktrichtung: Homematic STATE ohne Profil = offen', !VSCHErkennung::kontaktUmgekehrt('', 'STATE STATE'));

// Andere Systeme und Werkseinstellungen (nicht Dietmars Anlage): Erkennung darf nicht an Namen hängen
$X = [
    500 => ['name' => 'Wohnzimmer links', 'ort' => 'Wohnzimmer', 'modul' => $zw, 'modulName' => 'Z-Wave Module', 'vars' => [
        [501, 'Intensität', 'IntensityVariable', 1, '~Intensity.100', true], [502, 'Status', 'StatusVariable', 0, '~Switch', true], [503, 'Bewegung', 'ShutterMoveVariable', 1, '~ShutterMoveStop', true]]],
    510 => ['name' => 'Küche', 'ort' => 'EG', 'modul' => '{Z2M}', 'modulName' => 'Zigbee2MQTT Device', 'vars' => [
        [511, 'Position', 'position', 1, '', true, '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}'], [512, 'Neigung', 'tilt', 1, '', true], [513, 'Zustand', 'state', 3, '', true]]],
    520 => ['name' => 'Büro', 'ort' => 'OG', 'modul' => '{HMIP}', 'modulName' => 'HomeMatic Device', 'vars' => [
        [521, 'LEVEL', 'LEVEL', 2, '~Intensity.1', true], [522, 'SLATS_LEVEL', 'SLATS_LEVEL', 2, '~Intensity.1', true], [523, 'ACTIVITY_STATE', 'ACTIVITY_STATE', 1, '', false]]],
    530 => ['name' => 'Licht Flur', 'ort' => 'Flur', 'modul' => $zw, 'modulName' => 'Z-Wave Module', 'vars' => [
        [531, 'Intensität', 'IntensityVariable', 1, '~Intensity.100', true], [532, 'Status', 'StatusVariable', 0, '~Switch', true]]],
    540 => ['name' => 'Gaube', 'ort' => 'DG', 'modul' => '{NEU}', 'modulName' => 'Irgendein Modul', 'vars' => [
        [541, 'Höhe', 'height', 1, '', true, VSCHErkennung::SHUTTER_DARSTELLUNG]]],
    550 => ['name' => 'Beschattung Süd', 'ort' => '', 'modul' => '{BC}', 'modulName' => 'Blind Control', 'vars' => [
        [551, 'Behang', 'BlindLevel', 1, '~Shutter', true]]],
    560 => ['name' => 'Rollladen Bad', 'ort' => 'OG', 'modul' => '{KNX}', 'modulName' => 'EIS Value', 'vars' => [[561, 'Wert', 'Value', 1, '~Intensity.100', true]]],
];
$X += [
    600 => ['name' => 'Shelly ab Werk', 'ort' => 'OG', 'modul' => $sh, 'modulName' => 'Gen3Shelly2PM', 'vars' => [
        [601, 'Lamellenposition', 'SlatPosition', 1, '~Shutter', true], [602, 'Position', 'CoverPosition', 1, '~Shutter', true], [603, 'Status', 'State', 1, '~ShutterMoveStop', true]]],
    610 => ['name' => 'Neues Modul', 'ort' => 'EG', 'modul' => '{X}', 'modulName' => 'X', 'vars' => [
        [611, 'Winkel A', 'a', 1, '', true, VSCHErkennung::SHUTTER_DARSTELLUNG, '', '', ['usage' => 1, 'open' => 0, 'close' => 100]],
        [612, 'Höhe B', 'b', 1, '', true, VSCHErkennung::SHUTTER_DARSTELLUNG, '', '', ['usage' => 0, 'open' => 100, 'close' => 0]]]],
    620 => ['name' => 'Gerät 7', 'ort' => '', 'modul' => '{Y}', 'modulName' => 'Y', 'vars' => [
        [621, 'Wert', 'v', 1, '', true, VSCHErkennung::SHUTTER_DARSTELLUNG, '', VSCHErkennung::V_ROLLLADEN_INVERTIERT]]],
    630 => ['name' => 'Sensor 4', 'ort' => '', 'modul' => '{Z}', 'modulName' => 'Z', 'vars' => [[631, 'State', 'st', 0, '', false, '{3319437D-7CDE-699D-750A-3C6A3841FA75}', 'Geöffnet', VSCHErkennung::V_FENSTER]]],
];
$GX = array_column(VSCHErkennung::geraete($X, []), null, 'Position');
check('I26 Z-Wave ab Werk (~Intensity.100) mit Auf/Ab/Stopp: erkannt ohne Namenshinweis', isset($GX[501]) && $GX[501]['Typ'] === 'rollladen', json_encode(array_keys($GX)));
check('I27 Zigbee2MQTT-Cover (position + tilt, ohne Profil): Raffstore mit Neigung', isset($GX[511]) && $GX[511]['Typ'] === 'raffstore' && $GX[511]['Lamelle'] === 512);
check('I28 Homematic IP (LEVEL + SLATS_LEVEL): Raffstore', isset($GX[521]) && $GX[521]['Typ'] === 'raffstore' && $GX[521]['Lamelle'] === 522);
check('I29 Dimmer mit gleichem Aufbau wird NICHT erkannt', !isset($GX[531]));
check('I30 Darstellung „Shutter“ ohne Profil: erkannt', isset($GX[541]));
check('I31 Steuermodul (Blind Control) ist kein Gerät', !isset($GX[551]));
check('I32 KNX-Wert, Name sagt Rollladen: erkannt', isset($GX[561]) && $GX[561]['Typ'] === 'rollladen');
check('I35 Shelly ab Werk: Lamelle mit ~Shutter wird nicht zur Position', isset($GX[602]) && $GX[602]['Lamelle'] === 601 && !isset($GX[601]), json_encode($GX[602] ?? $GX[601] ?? null));
check('I36 Rollladen-Darstellung: Verwendungstyp Öffnung = Position, Rotation = Lamelle (ohne Namen)', isset($GX[612]) && $GX[612]['Lamelle'] === 611 && $GX[612]['Typ'] === 'raffstore');
check('I37 Vorlage „Rollladen (Invertiert)“ erkennt ohne jeden Namenshinweis', isset($GX[621]));
check('I38 Vorlage „Fenster“ macht Kontakt auch ohne Fenster im Namen', in_array(631, array_column(VSCHErkennung::kontakte($X), 0), true));
$SV = VSCHErkennung::sensoren([
    700 => ['name' => 'Garten', 'ort' => '', 'modul' => '', 'vars' => [
        [701, 'T1', 't1', 2, '', false, '', '', VSCHErkennung::V_AUSSENTEMP],
        [702, 'Außentemperatur', 't2', 2, '~Temperature', false, '', '', VSCHErkennung::V_RAUMTEMP[0]],
        [703, 'L', 'l', 2, '', false, '', '', VSCHErkennung::V_SOLAR],
        [704, 'R', 'r', 0, '', false, '', '', VSCHErkennung::V_REGEN],
        [705, 'W', 'w', 2, '', false, '', '', VSCHErkennung::V_WIND[1]]]]], []);
check('I39 Vorlagen: Außentemperatur/Regen/Wind/Solarstrahlung sicher, Raumtemperatur-Vorlage nie außen', $SV['TemperaturID'] === 701 && $SV['RegenID'] === 704 && $SV['WindID'] === 705 && $SV['HelligkeitID'] === 703, json_encode($SV));
$SS = VSCHErkennung::sensoren([
    800 => ['name' => 'KNX Wetterstation', 'ort' => 'Wetter', 'modul' => '{KNX}', 'vars' => [[801, 'Windalarm', 'Value', 0, '~Alert', false], [802, 'Regen', 'Value', 0, '~Raining', false]]],
    810 => ['name' => 'WarnHub', 'ort' => '', 'modul' => VSCHErkennung::WARNHUB_GUID, 'vars' => [[811, 'Sturmwarnung aktiv', 'storm', 0, '~Alert', false], [812, 'Wind', 'w', 2, '~WindSpeed.kmh', false]]]], []);
check('I40 Sperre: KNX-Windalarm wird als externe Sperre erkannt', $SS['SperreID'] === 801 && $SS['RegenID'] === 802, json_encode($SS));
check('I41 Variablen von WarnHub selbst werden nie als Sensor genommen', $SS['WindID'] === 0);
// Ausrichtung aus dem Objektbaum
check('I42 Richtung aus Ordnername („Südseite“, „Fassade West“, „Ostflügel“)', VSCHErkennung::richtungAusText('Südseite / EG / Zuhause') === 180.0
    && VSCHErkennung::richtungAusText('Fassade West') === 270.0 && VSCHErkennung::richtungAusText('Ostflügel') === 90.0 && VSCHErkennung::richtungAusText('Nordwest') === 315.0);
check('I43 Richtung aus Info-Feld, auch als Gradzahl', VSCHErkennung::richtungAusText('Ausrichtung: Süd') === 180.0 && VSCHErkennung::richtungAusText('Ausrichtung: 166°') === 166.0
    && VSCHErkennung::richtungAusText('Orientation 250') === 250.0);
check('I44 keine Richtung in „Kost“, „Wohnen“, „Jalousien“', VSCHErkennung::richtungAusText('Kostbar Wohnen Jalousien') === null);
check('I44b Gradzahl ohne „Ausrichtung“ zählt nicht („Anzeige um 180° drehen“), allein schon („166°“)', VSCHErkennung::richtungAusText('Anzeige um 180° drehen') === null && VSCHErkennung::richtungAusText('166°') === 166.0);
check('I45 Fassade zum Azimut, höchstens 45° daneben', VSCHErkennung::fassadeZuAzimut(180.0, [['Kennung' => 'A', 'Azimut' => 76], ['Kennung' => 'B', 'Azimut' => 166]]) === 'B'
    && VSCHErkennung::fassadeZuAzimut(0.0, [['Kennung' => 'B', 'Azimut' => 166]]) === '');
$K = ['name' => 'Jalousie Wohnen', 'ort' => 'Jalousien', 'modul' => $zw, 'kontext' => ['Südseite / Zuhause'], 'vars' => [[901, 'Position', 'IntensityVariable', 1, '~Shutter', true]]];
check('I46 Behang in Ordner „Südseite“: Hinweis 180°', (VSCHErkennung::geraete([900 => $K], [])[0]['AzHinweis'] ?? null) === 180.0);
check('I33 Kontaktrichtung aus Darstellung „Geschlossen“', VSCHErkennung::kontaktUmgekehrt('', 'Status STATE', 'Geschlossen'));
check('I34 Kontaktrichtung aus Darstellung „Open“', !VSCHErkennung::kontaktUmgekehrt('~Window.Reversed', 'x', 'Open'));

// ---------------------------------------------------------------------------
heading('J Einrichtungsassistent (Symcon 9.1, mehrseitiges PopupAlert)');
$form = json_decode($m->GetConfigurationForm(), true);
$wiz = null;
foreach ($form['actions'] as $a) {
    if (($a['name'] ?? '') === 'Assistent') {
        $wiz = $a;
    }
}
$seiten = $wiz['popup']['pages'] ?? [];
check('J1 PopupAlert „Assistent“ mit 6 Seiten in fester Reihenfolge (Haus zuerst, kein Standort-Schritt)', $wiz !== null && $wiz['type'] === 'PopupAlert'
    && array_column($seiten, 'name') === ['haus', 'geraete', 'probe', 'wetter', 'wann', 'fertig'], json_encode(array_column($seiten, 'name')));
check('J2 öffnet sich bei eingerichteter Instanz nicht von selbst', ($wiz['visible'] ?? true) === false);
$m3 = new VerschattungTest(33333);
$m3->Create();
$m3->ApplyChanges();
$w3 = null;
foreach (json_decode($m3->GetConfigurationForm(), true)['actions'] as $a) {
    if (($a['name'] ?? '') === 'Assistent') {
        $w3 = $a;
    }
}
check('J3 öffnet sich bei neuer Instanz von selbst', ($w3['visible'] ?? false) === true);
// Felder und Skripte
$felder = [];
$skripte = [];
$sammle = function ($x) use (&$sammle, &$felder, &$skripte) {
    if (!is_array($x)) {
        return;
    }
    if (isset($x['name'], $x['type'])) {
        $felder[] = $x['name'];
    }
    foreach (['onClick', 'validate', 'onConfirm', 'onUndo', 'nextPage', 'onChange'] as $k) {
        if (isset($x[$k]) && is_string($x[$k])) {
            $skripte[] = $x[$k];
        }
    }
    foreach ($x as $v) {
        $sammle($v);
    }
};
$sammle($seiten);
$wFelder = array_values(array_filter($felder, fn($n) => $n[0] === 'W'));
check('J4 Feldnamen über alle Seiten eindeutig', count($wFelder) === count(array_unique($wFelder)), json_encode(array_diff_assoc($wFelder, array_unique($wFelder))));
$fehler = [];
foreach ($skripte as $sk) {
    try {
        token_get_all('<?php ' . $sk, TOKEN_PARSE);
    } catch (ParseError $e) {
        $fehler[] = $e->getMessage() . ' in ' . substr($sk, 0, 60);
    }
}
check('J5 alle Seiten-Skripte sind gültiges PHP', $skripte !== [] && $fehler === [], implode(' | ', $fehler));
check('J6 kein Seiten-Skript nutzt $this', array_filter($skripte, fn($sk) => strpos($sk, '$this') !== false) === []);
preg_match_all('/\$(W[A-Za-z]+)(?![A-Za-z])/', implode("\n", $skripte), $mm);
$benutzt = array_unique(array_map(fn($v) => preg_replace('/A$/', '', $v), $mm[1]));
$unbekannt = array_values(array_diff($benutzt, $wFelder));
check('J7 jede $W…-Variable in Skripten ist ein Feld des Assistenten', $unbekannt === [], implode(', ', $unbekannt));
$echoVerbot = array_filter($seiten, fn($p) => strpos((string)($p['validate'] ?? '') . (is_string($p['nextPage'] ?? null) ? $p['nextPage'] : ''), 'echo') !== false);
check('J8 validate/nextPage ohne echo (Symcon wertet die Rückgabe sonst nicht aus)', $echoVerbot === []);
foreach ($seiten as $p) {
    if (isset($p['onConfirm']) && $p['name'] !== 'fertig') {
        check("J9 Seite {$p['name']}: onConfirm hat onUndo (sonst kein „Zurück“)", isset($p['onUndo']) && trim((string)$p['onUndo']) !== '');
    }
}
// Prüfen
$fx = [['Kennung' => 'A', 'Name' => 'Süd', 'Azimut' => 180, 'Aktiv' => true], ['Kennung' => 'B', 'Name' => 'West', 'Azimut' => 270, 'Aktiv' => true]];
check('J10 Geräte-Seite blockiert ohne Fassade und nennt das Gerät', strpos($m->UIAssistentPruefen('geraete', json_encode(['fassaden' => $fx, 'geraete' => [['Name' => 'Küche', 'Fassade' => '']]])), 'Küche') !== false);
check('J11 „nicht verschatten“ und gültige Fassade gehen durch', $m->UIAssistentPruefen('geraete', json_encode(['fassaden' => $fx, 'geraete' => [['Name' => 'X', 'Fassade' => '-'], ['Name' => 'Y', 'Fassade' => 'B']]])) === '');
check('J12 Fassade, die es nicht gibt, blockiert', $m->UIAssistentPruefen('geraete', json_encode(['fassaden' => $fx, 'geraete' => [['Name' => 'Z', 'Fassade' => 'F']]])) !== '');
check('J13 Haus-Seite ohne Fassade blockiert', $m->UIAssistentPruefen('haus', '[]') !== '' && $m->UIAssistentPruefen('haus', json_encode($fx)) === '');
check('J14 Schritt 7: Sensoren sind freiwillig, nichts blockiert', $m->UIAssistentPruefen('wann', json_encode(['hell' => 0, 'temp' => 0])) === '');
check('J16 nur Rollläden: Wetterschutz-Seite wird übersprungen', $m->UIAssistentWeiter(json_encode([['Typ' => 'rollladen', 'Fassade' => 'A']])) === 'wann'
    && $m->UIAssistentWeiter(json_encode([['Typ' => 'markise', 'Fassade' => 'A']])) === 'wetter'
    && $m->UIAssistentWeiter(json_encode([['Typ' => 'markise', 'Fassade' => '-']])) === 'wann');
check('J17 Fassade aus dem Gerätenamen („Rollladen Süd“)', Verschattung::fassadeAusName('Rollladen Süd', $fx) === 'A' && Verschattung::fassadeAusName('Jalousie Wohnen', $fx) === '');
// Geräte vorbefüllen; Ausrichtung aus Link-Ordner
mkinst(990, 'Südseite', 0); $GLOBALS['OBJ'][990]['kind'] = 0;
$GLOBALS['OBJ'][991] = ['kind' => 6, 'name' => 'Kind I', 'parent' => 990, 'ident' => '', 'target' => 950];
// Geräte vorbefüllen
$m->fieldUpdates = [];
$m->UIAssistentGeraete(json_encode($fx), '[]', 0, '');
$f = array_column($m->fieldUpdates, 2, 0);
$wg = json_decode($f['WGeraete'] ?? '[]', true);
check('J18 Seite 3 wird mit erkannten Geräten gefüllt', in_array(951, array_column($wg, 'Position'), true) && isset($f['WLegende']) && strpos($f['WLegende'], 'A = Süd') === 0, json_encode(array_column($wg, 'Position')));
$kind = array_values(array_filter($wg, fn($g) => $g['Position'] === 951));
check('J31 Link im Ordner „Südseite“ → Fassade A (Süd) vorbelegt', ($kind[0]['Fassade'] ?? '') === 'A', json_encode($kind));
// Übernehmen (Entwurf wie im echten Ablauf: Seite 2/3 haben ihn gemerkt)
$m->UIAssistentOeffnen();
$m->UIAssistentMerken('fassaden', json_encode($fx));
$m->UIAssistentMerken('geraete', json_encode([['Name' => 'X', 'Fassade' => 'A', 'Typ' => 'raffstore', 'Position' => 601], ['Name' => 'Y', 'Fassade' => '-', 'Position' => 602]]));
$m->fieldUpdates = [];
$m->UIAssistentZusammenfassung('', '', '{}');
$f = array_column($m->fieldUpdates, 2, 0);
check('J25 Zusammenfassung nennt die Geräte je Fassade (Live-Befund 23.11.)', strpos($f['WZusammenfassung'] ?? '', 'A Süd: X') !== false, $f['WZusammenfassung'] ?? '');
$m->fieldUpdates = [];
$msg = $m->UIAssistentUebernehmen(json_encode(['art' => 0, 'standort' => '', 'fassaden' => $fx, 'geraete' => [['Name' => 'X', 'Fassade' => 'A', 'Typ' => 'raffstore', 'Position' => 601], ['Name' => 'Y', 'Fassade' => '-', 'Position' => 602]],
    'warnhub' => true, 'wind' => 0, 'regen' => 0, 'netz' => false, 'ohne' => false, 'hell' => 123, 'sonneAn' => 300, 'temp' => 0, 'aussenSommer' => 20, 'innenGrenze' => 25, 'raumHellLux' => 300]));
$f = array_column($m->fieldUpdates, 2, 0);
check('J19 Übernehmen füllt nur das Formular (keine Eigenschaft geändert)', isset($f['Fassaden'], $f['Geraete']) && count(json_decode($m->props['Geraete'], true)) === 2);
check('J20 „nicht verschatten“ landet nicht in der Geräteliste', array_column(json_decode($f['Geraete'], true), 'Name') === ['X']);
check('J21 Schritt 7: Sensor und Schieberegler landen im Formular, Ende bei 60 %', ($f['HelligkeitID'] ?? -1) === 123 && ($f['TemperaturID'] ?? -1) === 0
    && ($f['SonneAn'] ?? 0) == 300 && ($f['SonneAus'] ?? 0) == 180 && ($f['AussenSommer'] ?? 0) == 20 && ($f['InnenGrenze'] ?? 0) == 25 && ($f['RaumHellLux'] ?? 0) == 300, json_encode($f));
check('J22 Standort-Instanz gewählt: eigener Standort wird geleert', json_decode($f['Standort'], true) === ['latitude' => 0, 'longitude' => 0]);
check('J23 Meldung sagt „Änderungen übernehmen“', strpos($msg, 'Änderungen übernehmen') !== false, $msg);
// Probefahrt mit Assistenten-Daten
$GLOBALS['BEFEHLE'] = [];
$m->UIAssistentMerken('geraete', json_encode([['Name' => 'Kind', 'Fassade' => 'B', 'Typ' => 'raffstore', 'Position' => 951, 'Lamelle' => 952]]));
$m->fieldUpdates = [];
$m->UIAssistentProbe(json_encode([['Name' => 'Kind', 'Fassade' => 'B', 'Typ' => 'raffstore', 'Position' => 951, 'Lamelle' => 952]]), 'B', true);
check('J24 Probefahrt fährt Gerät aus dem Assistenten (ungespeichert)', in_array(951, array_column($GLOBALS['BEFEHLE'], 0), true), json_encode($GLOBALS['BEFEHLE']));
$m->fieldUpdates = [];
$m->UIAssistentAlle(json_encode([['Name' => 'X', 'Fassade' => ''], ['Name' => 'Y', 'Fassade' => 'A']]), 'B');
$f = array_column($m->fieldUpdates, 2, 0);
check('J30 „Für alle übernehmen“ setzt alle Geräte auf die Fassade', array_column(json_decode($f['WGeraete'] ?? '[]', true), 'Fassade') === ['B', 'B']);
// Schritt 1: Haus sofort erkannt (Dietmar 25.11.: kein Standort-Schritt, kein Knopf), Fassaden aus dem Attribut vorbelegt
$hausAlt = $m->attrs['Haus'];
$m->attrs['Haus'] = json_encode(['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4]], 'fassaden' => [['az' => 76.0], ['az' => 166.0], ['az' => 256.0], ['az' => 346.0]]]);
$fassAlt = $m->props['Fassaden']; $m->props['Fassaden'] = '[]';
$fw = json_decode($m->GetConfigurationForm(), true);
$wf = null; array_walk_recursive($fw, function () {});
$fwj = json_encode($fw);
$sh = null; foreach ($fw['actions'] as $act) { if (($act['name'] ?? '') === 'Assistent') { $sh = $act['popup']['pages'][0]; } }
$liste = array_values(array_filter($sh['items'] ?? [], fn($it) => ($it['name'] ?? '') === 'WFassaden'))[0] ?? null;
check('J32 Seite 1 „Haus“: erkannte Fassaden stehen schon in der Liste, Standortwahl und Knopf nur ohne Standort-Instanz', ($sh['name'] ?? '') === 'haus' && count($liste['values'] ?? []) === 4
    && ($liste['values'][1]['Kennung'] ?? '') === 'B' && count(array_filter($sh['items'], fn($it) => ($it['type'] ?? '') === 'Button' && ($it['visible'] ?? true))) === 0, json_encode($liste['values'] ?? null));
$m->attrs['Haus'] = '{}';
$m->ApplyChanges();
$tAn = $m->timers['Erkennen'] ?? 0;
$m->props['Fassaden'] = $fassAlt;
$m->ApplyChanges();
check('J33 Ohne Fassaden startet das Modul die Hauserkennung im Hintergrund, mit Fassaden nicht', $tAn > 0 && ($m->timers['Erkennen'] ?? 0) === 0, json_encode([$tAn, $m->timers['Erkennen'] ?? null]));
// Assistent öffnet sich von selbst ohne Fassaden: Haus wird beim Formularaufbau erkannt (ohne Straßen), Hintergrund holt Straßen nach
$geraeteAlt = $m->props['Geraete']; $m->props['Geraete'] = '[]'; $fassAlt2 = $m->props['Fassaden']; $m->props['Fassaden'] = '[]';
$m->attrs['Haus'] = '{}'; $m->abrufe = [];
json_decode($m->GetConfigurationForm(), true);
check('J34 Assistent ohne Fassaden: erkennt das Haus beim Öffnen (Kartendienst abgefragt), ohne auf Straßen zu warten', $m->abrufe !== [] && count(array_filter($m->abrufe, fn($u) => str_contains($u, 'highway'))) === 0, json_encode($m->abrufe));
[$m->props['Geraete'], $m->props['Fassaden']] = [$geraeteAlt, $fassAlt2];
$m->attrs['Haus'] = json_encode(['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4]], 'fassaden' => [['az' => 166.0]], 'umkreis' => VSCHGeo::UMKREIS_M]); // schnell erkannt, ohne Straßen
$m->attrs['ErkennenVersucht'] = 0;
$m->ApplyChanges();
$tJ = $m->timers['Erkennen'] ?? 0;
$GLOBALS['ABRUF'] = [504, '']; $m->HausImHintergrund(); unset($GLOBALS['ABRUF']);
$hJ = json_decode($m->attrs['Haus'], true) ?: [];
check('J35 Straßen fehlen: Hintergrund startet; Dienst ausgelastet → nicht als „keine Straßen“ gespeichert, neuer Versuch in 15 min', $tJ > 0 && !array_key_exists('strassen', $hJ) && ($m->timers['Erkennen'] ?? 0) === 900000, json_encode([$tJ, $m->timers['Erkennen'] ?? null, array_keys($hJ)]));
$m->ApplyChanges();
check('J36 „Übernehmen“ bricht den ausstehenden Straßenabruf nicht ab', ($m->timers['Erkennen'] ?? 0) > 0, (string)($m->timers['Erkennen'] ?? 0));
$GLOBALS['ABRUF'] = [200, '{"elements":[{"type":"way","tags":{"highway":"residential","name":"Testweg"},"geometry":[{"lat":48.0,"lon":8.0},{"lat":48.0005,"lon":8.0}]}]}'];
$m->HausImHintergrund(); unset($GLOBALS['ABRUF']);
$hJ = json_decode($m->attrs['Haus'], true) ?: [];
check('J37b Dienst antwortet: Straßen gespeichert, kein weiterer Versuch', count($hJ['strassen'] ?? []) === 1 && ($m->timers['Erkennen'] ?? 0) === 0, json_encode([$hJ['strassen'] ?? null, $m->timers['Erkennen'] ?? null]));
$m->attrs['Haus'] = json_encode(['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4]], 'fassaden' => [['az' => 166.0]], 'strassen' => []]); // vor 0.13.3: ohne Umkreis
$m->ApplyChanges(); $tU = $m->timers['Erkennen'] ?? 0; $m->abrufe = [];
$m->HausImHintergrund();
check('J37c Vor 0.13.3 erkannt (kleiner Umkreis): Hintergrund lädt die Umgebung neu', $tU > 0 && $m->abrufe !== [], json_encode([$tU, count($m->abrufe)]));
$m->attrs['Haus'] = $hausAlt;
// Zeitbudget (Österreich/OSM ~45 s): reicht es nicht, übernimmt der Hintergrund, der Assistent hängt nicht
$hz = new ReflectionMethod($m, 'hausErkennen'); $hz->setAccessible(true);
$m->attrs['Haus'] = '{}'; $m->timers['Erkennen'] = 0;
$rz = $hz->invoke($m, false, 0.0);
check('J38 Hauserkennung über Zeitbudget: Hinweis „im Hintergrund“, Hintergrund startet', ($rz['hintergrund'] ?? false) === true && ($m->timers['Erkennen'] ?? 0) === 2000 && str_contains($rz['text'], 'Hintergrund'), json_encode($rz));
$m->attrs['Haus'] = json_encode(['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4]], 'fassaden' => [['az' => 166.0]], 'umkreis' => VSCHGeo::UMKREIS_M]);
$m->fieldUpdates = [];
$pz = $m->UIAssistentPruefen('haus', '[]');
check('J39 „Weiter“ ohne Fassaden, Hintergrund fertig: übernimmt dessen Fassaden', str_contains($pz, 'Haus erkannt') && count(json_decode(array_column($m->fieldUpdates, 2, 0)['WFassaden'] ?? '[]', true)) === 1, $pz);
// Zurück im Assistenten: gemerkte Eingaben kommen wieder (Dietmar 25.11.)
$m->UIAssistentOeffnen();
$m->UIAssistentMerken('fassaden', json_encode([['Kennung' => 'A', 'Name' => 'Ost', 'Azimut' => 80, 'Aktiv' => true], ['Kennung' => 'B', 'Name' => 'Süd', 'Azimut' => 170, 'Aktiv' => true]]));
$m->UIAssistentMerken('geraete', json_encode([['Name' => 'Raffstore Büro', 'Position' => 601, 'Fassade' => 'B', 'Typ' => 'raffstore'], ['Name' => 'Markise', 'Position' => 701, 'Fassade' => '-', 'Typ' => 'markise']]));
$m->UIAssistentWerte('wetter', json_encode(['WWarnHub' => false, 'WWind' => 800, 'WRegen' => 0, 'WNetzWetter' => true]));
$m->UIAssistentWerte('wann', json_encode(['WSonneAn' => 320.0, 'WHeizGrenze' => 20.5, 'WNotfall' => false]));
$m->fieldUpdates = [];
foreach (['haus', 'geraete', 'wetter', 'wann'] as $sz) { $m->UIAssistentZurueck($sz); }
$fz = []; foreach ($m->fieldUpdates as $u) { $fz[$u[0] . '.' . $u[1]] = $u[2]; }
check('J40 Zurück: Fassaden, Geräte (mit gewählter Fassade), Wetter- und Schwellenwerte werden wieder eingesetzt; leere Variablenwahl bleibt unberührt',
    count(json_decode($fz['WFassaden.values'] ?? '[]', true)) === 2 && (json_decode($fz['WGeraete.values'] ?? '[]', true)[0]['Fassade'] ?? '') === 'B'
    && ($fz['WWind.value'] ?? null) === 800 && ($fz['WNetzWetter.value'] ?? null) === true && !isset($fz['WRegen.value'])
    && ($fz['WSonneAn.value'] ?? null) == 320 && ($fz['WHeizGrenze.value'] ?? null) == 20.5 && ($fz['WNotfall.value'] ?? null) === false, json_encode(array_keys($fz)));
$m->fieldUpdates = [];
$m->UIAssistentGeraete(json_encode([['Kennung' => 'A', 'Name' => 'Ost', 'Azimut' => 80], ['Kennung' => 'B', 'Name' => 'Süd', 'Azimut' => 170]]), '[]', 0, '');
$gz = json_decode(array_column($m->fieldUpdates, 2, 0)['WGeraete'] ?? '[]', true);
check('J41 Zurück zu „Haus“ und wieder „Weiter“: die Fassadenwahl auf der Geräte-Seite bleibt erhalten', ($gz[0]['Fassade'] ?? '') === 'B' && ($gz[1]['Fassade'] ?? '') === '-', json_encode(array_column($gz, 'Fassade', 'Name')));
$m->UIAssistentOeffnen();
$m->attrs['Haus'] = $hausAlt;
$m->UIAssistentOeffnen();
$m->fieldUpdates = [];
$m->UIAssistentGeraete(json_encode([['Kennung' => 'A', 'Name' => 'Ost', 'Azimut' => 76], ['Kennung' => 'B', 'Name' => 'Süd', 'Azimut' => 166]]), '[]', 0, '');
$f = array_column($m->fieldUpdates, 2, 0);
check('J40 Probefahrt wählt die Fassade mit den meisten Geräten vor', ($f['WProbeFassade'] ?? '') === 'B');
check('J41 Probefahrt bietet nur Fassaden mit Geräten an, mit Namen', json_decode($f['WProbeFassade'] ?? 'null', true) !== null || (function () use ($m) {
    foreach ($m->fieldUpdates as $u) { if ($u[0] === 'WProbeFassade' && $u[1] === 'options') { return json_decode($u[2], true) === [['caption' => 'B · Süd', 'value' => 'B']]; } } return false; })());
// Fassaden ohne Gerät werden beim Übernehmen inaktiv (bleiben in der Liste)
$vier = [['Kennung' => 'A', 'Name' => 'Ost', 'Azimut' => 76, 'Aktiv' => true], ['Kennung' => 'B', 'Name' => 'Süd', 'Azimut' => 166, 'Aktiv' => true], ['Kennung' => 'C', 'Name' => 'West', 'Azimut' => 256, 'Aktiv' => true]];
check('J42 nur genutzte Fassaden aktiv', array_column(Verschattung::nurGenutzteAktiv($vier, [['Fassade' => 'B']]), 'Aktiv', 'Kennung') === ['A' => false, 'B' => true, 'C' => false]);
check('J43 ohne jede Zuordnung bleibt alles aktiv', array_column(Verschattung::nurGenutzteAktiv($vier, [['Fassade' => '']]), 'Aktiv') === [true, true, true]);
$m->UIAssistentMerken('fassaden', json_encode($vier));
$m->UIAssistentMerken('geraete', json_encode([['Name' => 'J1', 'Fassade' => 'B', 'Position' => 951]]));
$m->fieldUpdates = [];
$m->UIAssistentUebernehmen(json_encode(['art' => 0]));
$f = array_column($m->fieldUpdates, 2, 0);
check('J44 Übernehmen: Fassadenliste mit A/C inaktiv, B aktiv', array_column(json_decode($f['Fassaden'] ?? '[]', true), 'Aktiv', 'Kennung') === ['A' => false, 'B' => true, 'C' => false]);
$m->fieldUpdates = [];
$m->UIAssistentZusammenfassung('', '', '{}');
$f = array_column($m->fieldUpdates, 2, 0);
check('J45 Zusammenfassung nennt nur Sonnenzeiten genutzter Fassaden', strpos($f['WZusammenfassung'] ?? '', 'B Süd:') !== false && strpos($f['WZusammenfassung'] ?? '', 'A Ost:') === false, $f['WZusammenfassung'] ?? '');
// Info-Feld nur mit Häkchen
$GLOBALS['OBJ'][950]['info'] = 'Bitte nicht anfassen';
$m->UIAssistentUebernehmen(json_encode(['art' => 0, 'info' => false]));
check('J37 ohne Häkchen bleibt das Info-Feld unangetastet', $GLOBALS['OBJ'][950]['info'] === 'Bitte nicht anfassen');
$msg = $m->UIAssistentUebernehmen(json_encode(['art' => 0, 'info' => true]));
check('J38 mit Häkchen: „Ausrichtung: Süd“ angehängt, alter Text bleibt', $GLOBALS['OBJ'][950]['info'] === "Bitte nicht anfassen\nAusrichtung: Süd" && strpos($msg, 'Info-Feld von 1') !== false, $GLOBALS['OBJ'][950]['info'] . ' | ' . $msg);
$m->UIAssistentUebernehmen(json_encode(['art' => 0, 'info' => true]));
check('J39 zweimal übernehmen ersetzt die Zeile statt sie zu verdoppeln', substr_count($GLOBALS['OBJ'][950]['info'], 'Ausrichtung:') === 1);
$m->UIAssistentOeffnen();
check('J26 erneutes Öffnen verwirft den alten Entwurf', $m->UIAssistentWeiter(json_encode([['Typ' => 'rollladen', 'Fassade' => 'A']])) === 'wann');
$ff = json_decode($m->GetConfigurationForm(), true);
$optG = [];
$sm = function ($x) use (&$sm, &$optG) { if (!is_array($x)) { return; } if (($x['name'] ?? '') === 'Geraete') { foreach ($x['columns'] as $c) { if ($c['name'] === 'Fassade') { $optG = array_column($c['edit']['options'], 'value'); } } } foreach ($x as $v) { $sm($v); } };
$sm($ff['elements']);
check('J27 Formular-Geräteliste kennt immer A–L (Live-Befund: „B“ ging beim Speichern verloren)', in_array('B', $optG, true) && in_array('L', $optG, true), json_encode($optG));
$pg = array_column($seiten, null, 'name');
check('J28 Geräteseite merkt beim Weiter den Entwurf (aktuelle Seite = Listenänderungen sind da)', strpos((string)($pg['geraete']['onConfirm'] ?? ''), 'VSCH_UIAssistentMerken') !== false);
check('J29 spätere Seiten lesen nicht mehr $WGeraete', strpos(json_encode([$pg['probe'], $pg['wann'], $pg['fertig']]), 'WGeraete') === false);

// WarnHub wertet die Wetterstation aus: klar sagen, überflüssige Felder ausblenden, nicht doppelt auswerten (Dietmar 24.11.)
mkinst(905, 'Wetterstation', 0);
$GLOBALS['CONF_PROP'][900]['WetterstationInstanceID'] = 905;
$sicht = function (array $form, string $name) { $v = null; $w = function ($x) use (&$w, &$v, $name) { if (!is_array($x)) { return; } if (($x['name'] ?? null) === $name) { $v = $x; return; } foreach ($x as $y) { $w($y); } }; $w($form); return $v; };
$ff = json_decode($m->GetConfigurationForm(), true);
check('J46 WarnHub deckt die Station: Hinweis sichtbar, nennt die Wetterstation', ($sicht($ff, 'WarnHubDeckt')['visible'] ?? false) === true && strpos($sicht($ff, 'WarnHubDeckt')['caption'] ?? '', 'Wetterstation') !== false);
check('J47 Formular: Wind/Regen/Böenvorhersage/Markise-ohne ausgeblendet, Sperre und Haltezeit sichtbar',
    ($sicht($ff, 'WindID')['visible'] ?? true) === false && ($sicht($ff, 'RegenID')['visible'] ?? true) === false && ($sicht($ff, 'WindSchwellen')['visible'] ?? true) === false
    && ($sicht($ff, 'NetzWetter')['visible'] ?? true) === false && ($sicht($ff, 'SperreID')['visible'] ?? true) !== false && ($sicht($ff, 'Haltezeit')['visible'] ?? true) !== false);
check('J48 Assistent: Wetterseite blendet die Felder aus und sagt „kommt von WarnHub“', ($sicht($ff, 'WWind')['visible'] ?? true) === false && ($sicht($ff, 'WWarnHubDeckt')['visible'] ?? false) === true);
$m->fieldUpdates = [];
$m->UIWetterSicht(false, false);
$u = []; foreach ($m->fieldUpdates as $x) { if ($x[1] === 'visible') { $u[$x[0]] = $x[2]; } }
check('J49 „WarnHub nutzen“ aus: Felder wieder sichtbar, Hinweis weg', ($u['WindID'] ?? null) === true && ($u['WarnHubDeckt'] ?? null) === false);
unset($GLOBALS['CONF_PROP'][900]['WetterstationInstanceID']);
$ff = json_decode($m->GetConfigurationForm(), true);
check('J50 ohne Station in WarnHub: Felder sichtbar', ($sicht($ff, 'WindID')['visible'] ?? true) !== false && ($sicht($ff, 'WarnHubDeckt')['visible'] ?? true) === false);

// ---------------------------------------------------------------------------
heading('K Formular-Konvention (SUITE.md Formular-Optik)');
$cap = function (array $f, string $name) {
    foreach ($f['elements'] as $e) {
        if (($e['name'] ?? '') === $name) {
            return $e;
        }
    }
    return null;
};
$capsE = fn(array $f) => array_map(fn($e) => $e['caption'] ?? '', $f['elements']);
$m->attrs['SeenNews'] = '';
$m->attrs['ForumHintGone'] = false;
$m->props['FormLayout'] = '[]';
$fk = json_decode($m->GetConfigurationForm(), true);
$news = $cap($fk, 'NewsPanel');
check('K1 Neu-Panel sichtbar, aufgeklappt, neueste Version in der Überschrift', $news !== null && ($news['expanded'] ?? false) === true && strpos(VSCHText::t($news['caption']), '0.19.1') !== false, $news['caption'] ?? '-');
$ce = $capsE($fk);
$iNews = array_search('NewsPanel', array_map(fn($e) => $e['name'] ?? '', $fk['elements']), true);
$iDoku = array_search('📖  Documentation & help', $ce, true);
check('K2 Reihenfolge oben: Wozu, Neu, Doku', $iNews === 1 && $iDoku === 2, "$iNews/$iDoku");
$doku = $fk['elements'][$iDoku];
check('K3 Doku eingeklappt mit Versionsnummer und Forum-Link', empty($doku['expanded']) && strpos(json_encode($doku, JSON_UNESCAPED_UNICODE), '0.19.1') !== false && strpos(json_encode($doku), '145044') !== false);
$n = count($ce);
check('K4 unten: Aufbau, Rückmeldungen, Über dieses Modul', strpos($ce[$n - 3], 'Form: layout') !== false && $ce[$n - 2] === '💬  Feedback in the Symcon forum' && $ce[$n - 1] === '🧡  About this module', implode(' | ', array_slice($ce, -3)));
$lic = json_encode($fk['elements'][$n - 1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
check('K5 Über dieses Modul: eingeklappt, ohne Namen, Lizenz-, PayPal-Link, Kontakt', empty($fk['elements'][$n - 1]['expanded']) && !isset($fk['elements'][$n - 1]['name'])
    && strpos($lic, 'Verschattung/blob/beta/LICENSE') !== false && strpos($lic, 'paypal.me/DietmarGureth') !== false && strpos($lic, 'dietmar@gureth.eu') !== false);
check('K6 altes Lizenz-Panel entfernt', strpos(json_encode($fk, JSON_UNESCAPED_UNICODE), '⚖️') === false);
$m->AckNews();
check('K7 „Verstanden“ merkt die installierte Version und blendet aus', $m->attrs['SeenNews'] === '0.19.1' && $cap(json_decode($m->GetConfigurationForm(), true), 'NewsPanel') === null);
$m->attrs['SeenNews'] = '0.17.5';
$news = $cap(json_decode($m->GetConfigurationForm(), true), 'NewsPanel');
$nt = json_encode($news, JSON_UNESCAPED_UNICODE);
check('K8 nur die Lücke: ab 0.17.6, nicht 0.17.5', strpos($nt, 'Version 0.17.6:') !== false && strpos($nt, 'Version 0.18.0:') !== false && strpos($nt, 'Version 0.17.5:') === false);
$m->AckForumHint();
check('K9 Forum-Hinweis einmal wegklickbar', $m->attrs['ForumHintGone'] === true && !in_array('💬  Feedback', $capsE(json_decode($m->GetConfigurationForm(), true)), true));
// Aufbau: Wetter nach vorn, Haus zu, Notfall aus, Vorschau aufgeklappt, unbekannter Schlüssel egal
$m->props['FormLayout'] = json_encode([
    ['Key' => 'wetter', 'Pos' => 1], ['Key' => 'standort', 'Pos' => 2], ['Key' => 'haus', 'Closed' => true, 'Pos' => 3],
    ['Key' => 'notfall', 'Hidden' => true, 'Closed' => true, 'Pos' => 4], ['Key' => 'vorschau', 'Opened' => true, 'Pos' => 1], ['Key' => 'gibtsnicht', 'Hidden' => true],
]);
$fl = json_decode($m->GetConfigurationForm(), true);
$ce = $capsE($fl);
$iW = array_search('🌬️  Weather protection', $ce, true);
$iS = array_search('📍  Location & map data', $ce, true);
$iH = array_search('🏠  My house', $ce, true);
$iN = array_search('🔥  Emergency', $ce, true);
check('K10 Reihenfolge nach Position', $iW !== false && $iW < $iS && $iS < $iH && $iH < $iN, "$iW/$iS/$iH/$iN");
check('K11 zugeklappt wirkt', ($fl['elements'][$iH]['expanded'] ?? null) === false);
check('K12 ausgeblendet = visible:false, Felder bleiben, Ausgeblendet vor Zugeklappt', ($fl['elements'][$iN]['visible'] ?? true) === false && strpos(json_encode($fl['elements'][$iN]), 'Notfall') !== false);
$ca = array_map(fn($e) => $e['caption'] ?? '', $fl['actions']);
$iV = array_search('☀️  Preview', $ca, true);
$iSch = array_search('⏯️  Automatic per device', $ca, true);
check('K13 actions: Position innerhalb der Aktionen, aufgeklappt wirkt', $iV !== false && $iV < $iSch && ($fl['actions'][$iV]['expanded'] ?? false) === true, "$iV/$iSch");
$lay = $fl['elements'][count($fl['elements']) - 2];
check('K14 Aufbau-Panel zählt Ausgeblendete und nennt sie', strpos($lay['caption'], '1 ausgeblendet') !== false && strpos(json_encode($lay, JSON_UNESCAPED_UNICODE), 'Notfall') !== false, $lay['caption']);
$liste = null;
foreach ($lay['items'] as $x) { if (($x['name'] ?? '') === 'FormLayout') { $liste = $x; } }
check('K15 Liste: alle neun Fachpanels, Aktionen gekennzeichnet, Schlüssel gespeichert', $liste !== null && count($liste['values']) === 9 && strpos(json_encode($liste['values'], JSON_UNESCAPED_UNICODE), 'unten bei den Aktionen') !== false && $liste['columns'][1]['save'] === true);
$m->fieldUpdates = [];
$r = $m->ResetFormLayout();
$rows = null;
foreach ($m->fieldUpdates as $u) { if ($u[0] === 'FormLayout' && $u[1] === 'values') { $rows = json_decode($u[2], true); } }
check('K16 Zurücksetzen: Standardliste per UpdateFormField, Hinweis auf „Übernehmen“', is_array($rows) && count($rows) === 9 && $rows[0]['Key'] === 'standort' && $rows[8]['Pos'] === 9 && strpos($r, 'Übernehmen') !== false);
$m->props['FormLayout'] = '[]';
$m->attrs['ForumHintGone'] = false;

heading('H Übersetzung und Formularregeln');
$code = (string)file_get_contents($root . '/Verschattung/module.php');
check('H1 kein IPS_SetProperty/IPS_ApplyChanges', !preg_match('/IPS_SetProperty|IPS_ApplyChanges/', $code));
check('H2 kein IPS_LogMessage', strpos($code, 'IPS_LogMessage') === false);
check('H3 kein Dateizugriff im Modul', !preg_match('/file_get_contents|fopen|file_put_contents/', $code));
$texte = [];
foreach (glob($root . '/Verschattung/*.php') as $datei) {
    $c = (string)file_get_contents($datei);
    preg_match_all("/(?:->t|VSCHText::t|self::fest)\\('((?:[^'\\\\]|\\\\.)*)'/", $c, $mm);
    preg_match_all("/'(?:caption|label)' => '((?:[^'\\\\]|\\\\.)*)'/", $c, $mc);
    foreach (array_merge($mm[1], $mc[1]) as $t) {
        $t = stripslashes($t);
        if ($t !== '' && preg_match('/[a-z]/i', $t)) {
            $texte[$t] = true;
        }
    }
}
// Beschriftungen in doppelten Anführungszeichen (z. B. mit Apostroph: "Got it – don't show again")
foreach (glob($root . '/Verschattung/*.php') as $datei) {
    if (preg_match_all('/\'caption\' => "([^"$\\\\]+)"/u', (string)file_get_contents($datei), $mm)) {
        foreach ($mm[1] as $t) {
            $texte[$t] = true;
        }
    }
}
foreach ((new ReflectionClassConstant('Verschattung', 'NEWS_VERSIONS'))->getValue() as $zeilen) {
    foreach ($zeilen as $z) {
        $texte[$z] = true;
    }
}
$fehlt = array_values(array_filter(array_keys($texte), fn($t) => !isset($GLOBALS['DE'][$t])));
check('H4 jeder Text hat eine deutsche Übersetzung', $fehlt === [], count($fehlt) . ': ' . implode(' | ', array_slice($fehlt, 0, 60)));
// Modulname aus module.json: Übersetzung für die Spalte „Typ“ der Konsole (SUITE.md, Verbund-Regel 24.11.)
$texte[json_decode(file_get_contents($root . '/Verschattung/module.json'), true)['name']] = true;
check('H6 Typ-Spalte: Modulname lesbar übersetzt', ($GLOBALS['DE']['Verschattung'] ?? '') === 'NRG-Stack Verschattung');
$unbenutzt = array_values(array_filter(array_keys($GLOBALS['DE']), fn($t) => !isset($texte[$t])));
check('H5 keine unbenutzten Übersetzungen', $unbenutzt === [], implode(' | ', array_slice($unbenutzt, 0, 8)));
foreach ($GLOBALS['DE'] as $en => $de) {
    check("H6 Platzhalter gleich: $en", substr_count($en, '%') === substr_count($de, '%'));
}
// Beschriftungen von Eingabefeldern ≤ 40 Zeichen (SUITE.md Formular-Optik), deutsch und englisch
$eingabe = ['SelectVariable', 'NumberSpinner', 'CheckBox', 'Select', 'SelectLocation', 'ValidationTextBox'];
$lang = [];
$pruefe = function ($x) use (&$pruefe, &$lang, $eingabe) {
    if (!is_array($x)) {
        return;
    }
    if (in_array($x['type'] ?? '', $eingabe, true) && isset($x['caption'])) {
        foreach ([$x['caption'], $GLOBALS['DE'][$x['caption']] ?? $x['caption']] as $c) {
            if (mb_strlen($c) > 40) {
                $lang[] = $c;
            }
        }
    }
    foreach ($x as $v) {
        $pruefe($v);
    }
};
$pruefe($form['elements']);
check('H7 Beschriftungen ≤ 40 Zeichen', $lang === [], implode(' | ', $lang));
// Eingabefelder ohne Eigenschaft dürfen nicht in elements stehen (SUITE.md Formular-Optik 3a)
$ohne = [];
$suche = function ($x) use (&$suche, &$ohne, $m) {
    if (!is_array($x)) {
        return;
    }
    if (isset($x['type'], $x['name']) && in_array($x['type'], ['SelectVariable', 'NumberSpinner', 'CheckBox', 'Select', 'SelectLocation', 'ValidationTextBox', 'List'], true) && !array_key_exists($x['name'], $m->props)) {
        $ohne[] = $x['name'];
    }
    foreach ($x as $v) {
        $suche($v);
    }
};
$suche($form['elements']);
check('H9 elements: jedes Eingabefeld hat eine Eigenschaft', $ohne === [], implode(', ', $ohne));
$pruefe($form['actions']);
check('H10 Beschriftungen ≤ 40 Zeichen auch in actions', $lang === [], implode(' | ', $lang));
// ---------------------------------------------------------------------------
heading('L Lesevertrag house (VSCH_GetHouse)');
$hausAlt = $m->attrs['Haus'];
$m->attrs['Haus'] = '{}';
$gh = json_decode($m->GetHouse(), true);
check('L1 ohne erkanntes Haus: ok = false, Vertrag trotzdem benannt', ($gh['contractType'] ?? '') === 'house' && ($gh['contractVersion'] ?? '') === '1.0' && ($gh['ok'] ?? null) === false);
$m->attrs['Haus'] = json_encode(['eigen' => [[-6, -4], [6, -4], [6, 4], [-6, 4], [-6, -4]], 'ts' => 1764400000, 'lat' => 48.47, 'lon' => 7.94, 'land' => 'DE-BW',
    'quelle' => 'ALKIS Baden-Württemberg (LGL)', 'lizenz' => '© GeoBasis-DE / LGL BW, dl-de/by-2-0',
    'eigenInfo' => ['art' => 'Wohnhaus', 'artId' => '1010', 'adresse' => true, 'klasse' => 'wohn', 'wahl' => 'wohnhaus'],
    'flurstueck' => ['kz' => '08471000000813000000', 'nr' => '813', 'p' => [[-8, -6], [8, -6], [8, 6], [-8, 6], [-8, -6]]],
    'fassaden' => [['az' => 0.0, 'len' => 12.0], ['az' => 90.0, 'len' => 8.0], ['az' => 180.0, 'len' => 12.0], ['az' => 270.0, 'len' => 8.0], ['az' => 166.0, 'len' => 3.0]],
    'nachbarn' => [[[20, 0], [25, 0], [25, 5], [20, 0]]]]);
$gh = json_decode($m->GetHouse(), true);
check('L2 Umriss, Schwerpunkt, Fläche, Quelle', ($gh['ok'] ?? false) && count($gh['footprint']) === 5 && $gh['centroid'] === [0, 0] && $gh['areaM2'] == 96 && $gh['country'] === 'DE-BW' && $gh['license'] !== '', json_encode($gh['centroid'] ?? null));
check('L3 Gebäude: Funktion, Schlüssel, Adresse, Hauptgebäude, gewählt über Garage', ($gh['building']['function'] ?? '') === 'Wohnhaus' && $gh['building']['functionKey'] === '1010'
    && $gh['building']['hasAddress'] === true && $gh['building']['class'] === 'main' && $gh['building']['chosenBy'] === 'mainBuilding' && $gh['building']['roofShape'] === null);
check('L4 Flurstück mit Kennzeichen, Nummer und Umriss', ($gh['parcel']['id'] ?? '') === '08471000000813000000' && $gh['parcel']['number'] === '813' && count($gh['parcel']['polygon']) === 5);
$pvA = array_column($gh['facades'], 'pvAzimuth');
check('L5 Fassaden: 0 = Nord und PV-Zählweise 0 = Süd, Ost −90, West +90', array_column($gh['facades'], 'azimuth') == [0, 90, 180, 270, 166] && $pvA == [180, -90, 0, 90, -14], json_encode($pvA));
check('L6 Nachbarn nur gezählt, keine Straßen oder Horizont im Vertrag', $gh['neighbours'] === 1 && !isset($gh['streets']) && !isset($gh['horizon']));
$m->attrs['Haus'] = json_encode(['eigen' => [], 'fassaden' => [['az' => 180.0, 'len' => 10.0]], 'quelle' => 'geo.admin.ch']);
$gh = json_decode($m->GetHouse(), true);
check('L7 Haus vor 0.19.0 / Schweiz: building und parcel null, Fassaden da', $gh['ok'] && $gh['building'] === null && $gh['parcel'] === null && $gh['centroid'] === null && count($gh['facades']) === 1);
$m->attrs['Haus'] = $hausAlt;
$quellen = implode("\n", array_map('file_get_contents', glob($root . '/Verschattung/*.php')));
check('H11 keine PHP-Funktionen, die Symcon nicht kennt, ohne function_exists (set_time_limit brach den Hintergrund ab)',
    preg_match_all('/(?<!function_exists\(\')\b(set_time_limit|ignore_user_abort|ini_set)\s*\(/', $quellen, $tl) === 1 && strpos($quellen, "if (function_exists('set_time_limit'))") !== false, json_encode($tl[1] ?? []));
check('H8 keine PHP-Warnungen', $GLOBALS['WARN'] === [], implode(' | ', array_slice($GLOBALS['WARN'], 0, 5)));

echo "\n" . ($fails === 0 ? "✓ alle $checks Prüfungen bestanden\n" : "✗ $fails von $checks Prüfungen fehlgeschlagen\n");
exit($fails === 0 ? 0 : 1);

<?php

declare(strict_types=1);

// ===========================================================================
// Verschattung (NRG-Stack) — Rollläden, Raffstores und Markisen nach dem
// Sonnenstand, eingerichtet über eine Grafik statt über Winkelangaben.
//
//   1. Standort aus der Symcon-Standort-Instanz (oder eigene Kartenauswahl).
//   2. „Haus erkennen“: Umriss aus amtlichen Geodaten bzw. OpenStreetMap,
//      daraus die Fassaden; Horizont von PVGIS. Der Nutzer bestätigt mit
//      „Übernehmen“ (Store-Regel: Eigenschaften gehören dem Nutzer).
//   3. Geräte je Fassade zuordnen; Typ bringt passende Voreinstellungen mit.
//   4. Vorschau: Sonnenbahn und „Sonne auf der Fassade von … bis …“.
//
// Entscheidungen: VSCHLogik (ohne Symcon testbar). Sonne: VSCHSonne.
// Geodaten: VSCHGeo, VSCHHorizont. Grafik: VSCHGrafik. Texte: VSCHText.
// ===========================================================================

require_once __DIR__ . '/VSCHText.php';
require_once __DIR__ . '/VSCHSonne.php';
require_once __DIR__ . '/VSCHGeo.php';
require_once __DIR__ . '/VSCHHorizont.php';
require_once __DIR__ . '/VSCHGebaeude.php';
require_once __DIR__ . '/VSCHLogik.php';
require_once __DIR__ . '/VSCHGrafik.php';
require_once __DIR__ . '/VSCHErkennung.php';
require_once __DIR__ . '/VSCHAssistent.php';
require_once __DIR__ . '/VSCHKachel.php';

class Verschattung extends IPSModule
{
    use VSCHAssistent;
    use VSCHKachel;

    /** Standort, den der Assistent gerade prüft (überlagert Eigenschaft/Standort-Instanz). */
    /** Vertrag „shading“ (GetState). */
    public const VERTRAG = '1.1';
    /** Lesender Vertrag „house“ (VSCH_GetHouse): erkanntes eigenes Haus für andere Module (z. B. PV-Prognose, Dachrichtung). */
    public const HAUS_VERTRAG = '1.0';
    /** Wartezeit zwischen zwei Versuchen der Hintergrund-Erkennung (s). */
    private const ERKENNEN_PAUSE = 900;
    /** Modul PVPrognose (NRG-Stack Prognose): Wolken für die Erwartung. */
    private const PVF_MODUL = '{257DD4E8-9705-462E-89FC-56D0A1038353}';
    /** Modul HeishaMon (NRG-Stack): nutzt ab 1.46.0 die Sonnenwärme zum Absenken der Heizung (Schaltvariable RoomShift_SolarAssist). */
    /** Modul Anwesenheitssimulation (DG65-Toolkit): „Simulation aktiv“ heißt niemand zu Hause. */
    private const ANWSIM_MODUL = '{00F44496-648D-4AE0-9AC8-A6002EFCEF54}';
    /** Modul Automat (DG65-Toolkit): fährt Rollläden morgens/abends (Vertrag shutters 1.0, AUTOMAT_GetShutters). */
    private const AUTOMAT_MODUL = '{A92CA7FD-B746-45C4-902B-3CBAE1F3FA27}';
    /** Ohne Rückmeldung so lange nach einem Befehl gilt die Stellung als unsicher (s). */
    private const STILL_S = 180;
    private ?array $automatCache = null;
    /** Ende des Zeitbudgets für Kartenabrufe (microtime), null = ohne Budget. */
    private ?float $abrufBis = null;
    /** So lange darf die Hauserkennung beim Öffnen des Assistenten dauern (s); OpenStreetMap braucht oft 30–60 s. */
    private const ERKENNEN_SOFORT_S = 10;
    private const HEISHA_MODUL = '{1919151A-3C0F-4C09-B906-291638EC1469}';

    /** Lageplan: Breite in Einheiten bei gleichem Maßstab (Höhe 420); Formular 1:1, Assistent 900 px ≙ 1050. */
    private const PLAN_FORM = 1800; // volle Breite des Formulars bei gleichem Maßstab (Dietmar 25.11.)
    private const PLAN_ASSISTENT = 1050;
    private ?array $koordinatenAssistent = null;
    /** Hindernis-Horizont je Fassadenrichtung (Gelände + Nachbargebäude), nur für einen Aufruf gemerkt. */
    private array $hindernisMerk = [];

    private const LOCATION_CONTROL_GUID = '{45E97A63-F870-408A-B259-2933F7EABF74}';
    private const WARNHUB_GUID = '{97621F9C-C61B-4A7F-9B03-C34BC58B04A6}';
    private const DOC_URL = 'https://github.com/DG65/Verschattung/blob/beta/README.md';
    private const LICENSE_URL = 'https://github.com/DG65/Verschattung/blob/beta/LICENSE';
    private const FORUM_URL = 'https://community.symcon.de/t/beta-modul-nrg-stack-verschattung-der-rollladen-als-guenstigste-heizung-und-kuehlung-im-haus/145044';
    /** So lange (s) gilt eine Wertänderung nach einem eigenen Befehl als dessen Echo (Rollläden fahren bis ~2 min). */
    private const ECHO_S = 240;
    /** Lamellen erst nachführen, wenn sich der Winkel um so viel geändert hat (Grad). */
    private const LAMELLE_SCHRITT = 8.0;
    /** Ein Befehl gilt als verloren, wenn das Gerät so lange danach nicht in der Nähe des Ziels steht (s); dann einmal wiederholen. */
    private const NACHKONTROLLE_S = 300;

    // „Neu bis Version“ (SUITE.md Formular-Optik 1): Schlüssel = Version ohne Suffix, Zeilen englisch (Deutsch in locale.json).
    // Gepflegt ab der Veröffentlichung im Forum (0.17.5); davor steht die Geschichte im CHANGELOG.
    private const NEWS_VERSIONS = [
        '0.17.5' => [
            '🧭 Setup assistant: entries are kept when you go back a page.',
        ],
        '0.17.6' => [
            '💬 Forum thread for questions, wishes and bugs (link under "Documentation & help").',
        ],
        '0.18.0' => [
            '🆕 This panel: what is new since the last update. "Got it" hides it until the next version.',
            '🪟 New: choose the form layout yourself – which areas are expanded, collapsed or hidden and in which order ("Form: layout" at the bottom).',
            'ℹ️ The version number is now always shown under "Documentation & help".',
        ],
        '0.19.0' => [
            '🏠 Detect house: if the location point lies on a garage, a shed or in the garden, the main building on the same parcel is taken (official map data in ten federal states).',
            '🔗 New for scripts and other modules: VSCH_GetHouse returns the detected house (outline, facades, building type, parcel). Click "🏠 Detect house from map data" once to add building type and parcel.',
        ],
        '0.19.1' => [
            '🏠 Fixed: after creating the instance, the house is detected in the background again, and streets for the site plan are loaded later if the map service is busy.',
        ],
    ];
    private const LIBRARY_GUID = '{AC9C6695-857A-40BE-B770-13C510985906}';
    private const PAYPAL_URL = 'https://paypal.me/DietmarGureth';
    // Fachpanels für „Formular: Aufbau“ (SUITE.md 3a): stabiler Schlüssel → Bereich (elements/actions)
    private const LAYOUT_KEYS = ['standort' => 'e', 'haus' => 'e', 'wetter' => 'e', 'notfall' => 'e', 'feinheiten' => 'e', 'kachel' => 'e',
        'schalter' => 'a', 'probe' => 'a', 'vorschau' => 'a'];

    public function __construct($InstanceID)
    {
        parent::__construct($InstanceID);
        VSCHText::setzen(VSCHText::mitMerkliste(function (string $text): string {
            return $this->Translate($text);
        }));
    }

    public function Create()
    {
        parent::Create();
        $this->SetVisualizationType(1); // Kachel (module.html)
        $this->RegisterPropertyString('Standort', '{"latitude":0,"longitude":0}');
        $this->RegisterPropertyString('Fassaden', '[]');
        $this->RegisterPropertyString('Geraete', '[]');
        $this->RegisterPropertyString('FormLayout', '[]');
        $this->RegisterPropertyInteger('HelligkeitID', 0);
        $this->RegisterPropertyFloat('HellAn', 25000);
        $this->RegisterPropertyFloat('HellAus', 12000);
        $this->RegisterPropertyInteger('TemperaturID', 0);
        $this->RegisterPropertyFloat('TemperaturMin', 0); // bis 0.3.3, ungenutzt
        // ab 0.4.0: Sonne in W/m², Sommer/Winter über Außen- und Raumtemperatur, Raumhelligkeit nur zum Herunterfahren
        $this->RegisterPropertyFloat('SonneAn', 250);
        $this->RegisterPropertyFloat('SonneAus', 150);
        $this->RegisterPropertyFloat('AussenSommer', 18);
        $this->RegisterPropertyFloat('InnenGrenze', 24);
        $this->RegisterPropertyFloat('RaumHellAn', 1.5); // bis 0.6.0 in W/m², ungenutzt
        // ab 0.6.1 in Lux (Dietmar 24.11.: „eher in Lux, damit kann man mehr anfangen“); Archiv: Sonne im Raum 200–2100 lx, Wolken 30–100 lx
        $this->RegisterPropertyFloat('RaumHellLux', 150);
        // ab 0.7.0: Raumhelligkeit als Regelgröße (Ziel-Lux, 0 = aus; je Behang übersteuerbar)
        $this->RegisterPropertyFloat('ZielLux', 0);
        // ab 0.5.0: Heizbedarf, Wärmepumpe, Lüftungsposition, Notfall
        $this->RegisterPropertyFloat('HeizGrenze', 21);
        $this->RegisterPropertyInteger('Heizung', 0); // 0 unbekannt · 1 Heizkörper (schnell) · 2 Fußbodenheizung (träge) · 3 gemischt – für Abnehmer der Sonnenwärme (Vertrag shading)
        $this->RegisterPropertyFloat('GWert', 0.5);
        $this->RegisterPropertyInteger('NachtMorgen', 420); // Nachtfunktion: morgens frühestens (Minuten nach Mitternacht), 0 = mit der Sonne
        $this->RegisterPropertyInteger('AnwesenheitID', 0); // leer: „Simulation aktiv“ der Anwesenheitssimulation, falls installiert
        $this->RegisterPropertyInteger('AnwesenheitArt', 0); // 0: true = jemand zu Hause · 1: true = niemand zu Hause // Gesamtenergiedurchlass der Verglasung: 2-fach 0,6 · 3-fach 0,5 · Sonnenschutzglas 0,35
        $this->RegisterPropertyInteger('WPModusID', 0);
        $this->RegisterPropertyFloat('Lueftung', 70);
        $this->RegisterPropertyString('Notfall', '[]'); // Raumsensoren messen hinter Glas wenig: Sonne im Raum ≈ 2–18 W/m², Wolken < 1 (Archiv 24.11.)
        $this->RegisterPropertyInteger('VerzoegerungAn', 3);
        $this->RegisterPropertyInteger('VerzoegerungAus', 15);
        $this->RegisterPropertyInteger('WindID', 0);
        $this->RegisterPropertyFloat('WindMarkise', 35);
        $this->RegisterPropertyFloat('WindRaffstore', 50);
        $this->RegisterPropertyInteger('RegenID', 0);
        $this->RegisterPropertyInteger('SperreID', 0);
        $this->RegisterPropertyBoolean('WarnHubNutzen', true);
        $this->RegisterPropertyBoolean('NetzWetter', false);
        $this->RegisterPropertyBoolean('MarkiseOhneWetter', false);
        $this->RegisterPropertyInteger('Haltezeit', 20);

        $this->RegisterAttributeString('Haus', '{}');
        $this->RegisterAttributeString('Horizont', '{}');
        $this->RegisterAttributeString('Zustand', '{}');
        $this->RegisterAttributeString('Gesendet', '{}');
        $this->RegisterAttributeString('WindSeit', '{}');
        $this->RegisterAttributeInteger('RegenSeit', 0);
        $this->RegisterAttributeString('NetzBoe', '{}');
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean('ForumHintGone', false);
        $this->RegisterAttributeString('AssistentEntwurf', '{}');
        $this->RegisterAttributeString('Verlauf', '[]'); // heute je 10 min: [Zeit, W/m², beschattete Behänge] für das Tagesband der Kachel

        $this->RegisterTimer('Tick', 0, 'VSCH_Tick($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Erkennen', 0, 'VSCH_HausImHintergrund($_IPS[\'TARGET\']);');
        $this->RegisterAttributeInteger('ErkennenVersucht', 0);
        $this->RegisterAttributeInteger('ErkennenVersuche', 0);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $neu = @$this->GetIDForIdent('Automatik') === false;
        $this->MaintainVariable('Automatik', $this->t('Automatic'), VARIABLETYPE_BOOLEAN, '~Switch', 1, true);
        $this->EnableAction('Automatik');
        if ($neu) {
            $this->SetValue('Automatik', true); // nur beim Anlegen: danach entscheidet der Nutzer
        }
        $this->MaintainVariable('Status', $this->t('Status'), VARIABLETYPE_STRING, '', 2, true);
        $this->schalterJeBehang();
        $kwh = ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'SUFFIX' => ' kWh', 'DIGITS' => 1];
        $this->MaintainVariable('WaermeHeute', $this->t('Solar heat today'), VARIABLETYPE_FLOAT, $kwh, 3, true);
        $this->MaintainVariable('AbgehaltenHeute', $this->t('Heat kept out today'), VARIABLETYPE_FLOAT, $kwh, 4, true);
        $this->MaintainVariable('Geraetewaechter', $this->t('Device monitor'), VARIABLETYPE_STRING, '', 5, true); // leer = alles in Ordnung

        foreach ($this->GetMessageList() as $sender => $msgs) {
            foreach ($msgs as $m) {
                $this->UnregisterMessage($sender, $m);
            }
        }
        foreach ($this->geraete() as $g) {
            if ($g['Position'] > 0 && IPS_VariableExists($g['Position'])) {
                $this->RegisterMessage($g['Position'], VM_UPDATE);
            }
        }
        foreach (['WindID', 'RegenID', 'SperreID'] as $p) {
            $id = $this->ReadPropertyInteger($p);
            if ($id > 0 && IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
            }
        }
        foreach ($this->notfallMelder() as $id) {
            if (IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE); // Rauchmelder: sofort, nicht erst im Minutentakt
            }
        }
        $this->registriereHook(); // dieselbe Kachel als Seite für IPSView
        // Haus einmal von selbst erkennen, sobald ein Standort da ist (Dietmar 25.11.: der Assistent soll nicht erst auf einen Knopf warten)
        // noch offen (Haus oder Straßen): bald versuchen, frühestens 15 min nach dem letzten Versuch – ein „Übernehmen“ bricht das nicht ab
        $warte = max(2, self::ERKENNEN_PAUSE - ($this->now() - $this->ReadAttributeInteger('ErkennenVersucht')));
        $this->SetTimerInterval('Erkennen', $this->koordinaten() !== null && $this->erkennenOffen() ? $warte * 1000 : 0);
        $ok = $this->koordinaten() !== null && $this->geraete() !== [];
        $this->SetTimerInterval('Tick', $ok ? 60 * 1000 : 0);
        $this->SetStatus($this->koordinaten() === null ? 201 : 102);
    }

    public function RequestAction($Ident, $Value)
    {
        if (preg_match('/^Aktiv\d+$/', (string)$Ident)) {
            $this->SetValue($Ident, (bool)$Value); // Automatik je Behang (Variable, Kachel, IPSView-Skript)
            $this->Tick();
            return;
        }
        if ($Ident === 'Automatik') {
            $this->SetValue('Automatik', (bool)$Value);
            $this->Tick();
            return;
        }
        if ($Ident === 'Szene') {
            $this->Szene((string)$Value); // Szenen-Tasten der Kachel
            return;
        }
        throw new Exception('Invalid Ident');
    }

    /**
     * Szene (Idee 6) für alle Behänge: 'auf', 'zu', 'lueften' oder 'automatik'. Wirkt wie eine Handbedienung – die Automatik
     * lässt die Behänge in Ruhe, bis sich die Sonnenlage ändert; 'automatik' gibt sie sofort zurück. Offene Türen werden nicht
     * zugefahren (Aussperrschutz), Markisen nur eingefahren. Notfall und Wetterschutz gehen weiter vor. Rückgabe: Klartext.
     */
    public function Szene(string $szene): string
    {
        if (!in_array($szene, ['auf', 'zu', 'lueften', 'automatik'], true)) {
            return $this->t('Unknown scene: %s', $szene);
        }
        $z = $this->zustand();
        $now = $this->now();
        $n = 0;
        $aus = [];
        foreach ($this->geraete() as $g) {
            if ($g['Position'] <= 0 || !IPS_VariableExists($g['Position'])) {
                continue;
            }
            $k = $g['key'];
            $z[$k] = (array)($z[$k] ?? []);
            if ($szene === 'automatik') {
                unset($z[$k]['hand'], $z[$k]['szene']);
                $z[$k]['handTs'] = 0;
                $n++;
                continue;
            }
            $markise = $g['Typ'] === 'markise';
            if ($markise && $szene !== 'auf') {
                continue; // Markisen fahren mit „Alle zu“/„Lüften“ nicht aus
            }
            $anteil = $szene === 'auf' ? 0.0 : ($szene === 'zu' ? 1.0 : $this->ReadPropertyFloat('Lueftung') / 100);
            if ($anteil > 0 && $this->fensterLage($g)[0] === 'sperre') {
                $aus[] = $g['Name'];
                continue;
            }
            if ($this->schalten($g['Position'], $this->positionWert($g, $anteil))) {
                $n++;
                if ($g['Lamelle'] > 0 && IPS_VariableExists($g['Lamelle'])) {
                    $lam = $szene === 'zu' ? 90.0 : 0.0;
                    $max = $this->maxWert($g['Lamelle']);
                    $this->schalten($g['Lamelle'], $g['LamelleUmgekehrt'] ? $max * (1 - $lam / 90) : $max * $lam / 90);
                }
                $z[$k]['hand'] = (bool)($z[$k]['soll'] ?? false); // wie Handbedienung: Ruhe bis zum nächsten Sonnenwechsel
                $z[$k]['handTs'] = $now;
                $z[$k]['wir'] = false;
                // Gerätewächter prüft mit (ts eine Sekunde nach handTs: erst eine spätere Handbedienung gilt als „von Hand bewegt“)
                $z[$k]['befehl'] = ['ziel' => 'szene', 'ts' => $now + 1, 'wdh' => 1, 'anteil' => round($anteil, 3)];
                $z[$k]['szene'] = $szene;
            }
        }
        $this->WriteAttributeString('Zustand', json_encode($z));
        $name = ['auf' => $this->t('All up'), 'zu' => $this->t('All closed'), 'lueften' => $this->t('Ventilate'), 'automatik' => $this->t('Back to automatic')][$szene];
        $text = $this->t('%s: %d devices', $name, $n) . ($aus !== [] ? ' · ' . $this->t('left out (door open): %s', implode(', ', $aus)) : '');
        $this->LogMessage($text, KL_MESSAGE);
        if ($szene === 'automatik') {
            $this->Tick();
        } else {
            $this->kachelAktualisieren([]);
        }
        return $text;
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message !== VM_UPDATE) {
            return;
        }
        if (in_array($SenderID, $this->notfallMelder(), true)) {
            if ($Data[0] ?? false) {
                $this->Tick(); // Notfall: alle Behänge sofort hoch
            }
            return;
        }
        if (in_array($SenderID, [$this->ReadPropertyInteger('WindID'), $this->ReadPropertyInteger('RegenID'), $this->ReadPropertyInteger('SperreID')], true)) {
            // Wetter reagiert sofort, nicht erst beim nächsten Minutentakt
            $this->wetterMerken();
            if ($this->wetterGeaendert()) {
                $this->Tick();
            }
            return;
        }
        if (!($Data[1] ?? false)) {
            return; // keine Änderung
        }
        foreach ($this->geraete() as $g) {
            if ($g['Position'] === $SenderID && !$this->istEcho($SenderID, $Data[0])) {
                $z = $this->zustand();
                $k = $g['key'];
                $z[$k]['hand'] = (bool)($z[$k]['soll'] ?? false);
                $z[$k]['handTs'] = $this->now(); // Nachtfunktion ruht danach bis zum Morgen
                $z[$k]['grund'] = $this->t('Operated by hand — automatic resumes when the sun situation changes');
                $this->WriteAttributeString('Zustand', json_encode($z));
                $this->SendDebug('Hand', $g['Name'] . ' → ' . json_encode($Data[0]), 0);
            }
        }
    }

    // =====================================================================
    //  Regeltakt
    // =====================================================================

    public function Tick(): void
    {
        $this->regeln(false);
    }

    /**
     * „❓ Warum?“: Probelauf ohne Fahrt und ohne Zustandsänderung – der ganze Entscheidungsweg je Behang mit den Messwerten.
     */
    public function UIWarum(): string
    {
        if ($this->koordinaten() === null) {
            return $this->t('No location yet.');
        }
        $bloecke = [];
        foreach ($this->regeln(true) as $name => $weg) {
            $bloecke[] = '▶ ' . $name . "\n   " . implode("\n   ", $weg);
        }
        return $bloecke === [] ? $this->t('No device assigned') : $this->t('Test run – nothing moves:') . "\n\n" . implode("\n\n", $bloecke);
    }

    /**
     * Ein Regeldurchlauf. $probe = true: nichts fahren, nichts speichern (für „Warum?“).
     * Rückgabe: [Gerätename => Entscheidungsweg (Zeilen)].
     */
    private function regeln(bool $probe): array
    {
        $this->automatCache = null;
        $pos = $this->koordinaten();
        if ($pos === null) {
            return [];
        }
        $now = $this->now();
        $sonne = VSCHSonne::stand($pos[0], $pos[1], $now);
        $horizont = $this->horizontPunkte();
        $fassaden = $this->fassadenMap();
        $z = $this->zustand();
        $z['_f'] = (array)($z['_f'] ?? []);
        if (!$probe) {
            $this->wetterMerken();
        }
        $hell = $this->hell($z);
        // Nacht für die Nachtfunktion: unter −4° dunkel, morgens erst ab 2° wieder Tag (kein Flattern in der Dämmerung)
        $minute = (int)date('G', $now) * 60 + (int)date('i', $now);
        $nacht = $sonne['alt'] < -4 || ((bool)($z['_nacht'] ?? false) && ($sonne['alt'] < 2 || $minute < $this->ReadPropertyInteger('NachtMorgen')));
        if (!$probe) {
            $z['_nacht'] = $nacht;
        }
        $aussen = $this->messwert($this->ReadPropertyInteger('TemperaturID'));
        $wp = $this->wpModus();
        $abwesend = $this->abwesend();
        $automatRl = $this->automatRolllaeden();
        $notfall = $this->notfall();
        $z['_klima'] = (array)($z['_klima'] ?? []);
        $warnungen = $this->warnungen();
        $schutzAktionen = $this->schutzAktionen();
        $schutzMerk = (array)($z['_schutz'] ?? []);
        $wetterQuelle = $this->ReadPropertyInteger('WindID') > 0 || $warnungen !== null || $this->ReadPropertyBoolean('NetzWetter') || $this->ReadPropertyInteger('SperreID') > 0;
        $zeiten = ['an' => 60 * $this->ReadPropertyInteger('VerzoegerungAn'), 'aus' => 60 * $this->ReadPropertyInteger('VerzoegerungAus')];
        $kopf = [$this->t('Sun: azimuth %d°, elevation %d°', (int)round($sonne['az']), (int)round($sonne['alt']))];
        $hid = $this->ReadPropertyInteger('HelligkeitID');
        $kopf[] = $hid > 0 && IPS_VariableExists($hid)
            ? $this->t('Irradiance: %d W/m² (shade from %d, end below %d)', (int)round((float)$this->wm2($hid)), (int)$this->ReadPropertyFloat('SonneAn'), (int)$this->ReadPropertyFloat('SonneAus'))
            : $this->t('Irradiance: no sensor – the position of the sun decides');
        if ($wp !== null) {
            $kopf[] = $this->t('Heat pump: %s', $this->wpText($wp));
        }
        $statusZeilen = [];
        $wege = [];
        foreach ($this->geraete() as $g) {
            $k = $g['key'];
            if ($g['Position'] <= 0 || !IPS_VariableExists($g['Position'])) {
                continue;
            }
            $f = $fassaden[$g['Fassade']] ?? null;
            if ($notfall === '' && $f === null) {
                $statusZeilen[] = $g['Name'] . ': ' . $this->t('choose a facade');
                $wege[$g['Name']] = [$this->t('choose a facade')];
                continue;
            }
            if ($notfall === '' && !$f['Aktiv']) {
                $wege[$g['Name']] = [$this->t('Facade %s is not active', (string)$g['Fassade'])];
                continue;
            }
            $faz = (float)($f['Azimut'] ?? 180);
            $gel = VSCHHorizont::hoehe($horizont, $sonne['az']);
            $hz = $f !== null ? VSCHHorizont::hoehe($this->hindernisPunkte($faz), $sonne['az']) : $gel;
            $fk = $g['Fassade'];
            $an = $f !== null && VSCHLogik::sonneAufFassade($sonne['az'], $sonne['alt'], $faz, $hz, (bool)($z['_f'][$fk] ?? false));
            $z['_f'][$fk] = $an;
            $profil = VSCHSonne::profilwinkel($sonne['alt'], $sonne['az'], $faz);
            $wetter = VSCHLogik::wetter($g['Typ'], $this->wetterQuellen($g['Typ'], $warnungen), $now);
            $klima = $this->klima($g, $aussen, $wp, $z['_klima'][$k] ?? null);
            if ($abwesend === true && $klima[0] === 'neutral') {
                // Abwesenheit/Urlaub (Idee 5): niemand braucht das Tageslicht – statt Blendschutz oder Helligkeitsregelung voll beschatten
                $klima = ['kuehlen', $this->t('Nobody at home: shading fully, nobody needs the daylight')];
            }
            $z['_klima'][$k] = $klima[0];
            $raumHell = $this->raumHell($g);
            $fenster = $this->fensterLage($g);
            $weg = array_merge($kopf, [
                $this->t('Facade %s (%d°): %s · horizon %d°', (string)$g['Fassade'], (int)round($faz), $an ? $this->t('sun on the facade') : $this->t('no sun'), (int)round($hz))
                    . ($hz > $gel + 0.5 ? ' (' . $this->t('neighbouring building') . ')' : ''),
                $this->t('Room and climate: %s', $klima[1] !== '' ? $klima[1] : $this->t('no temperatures – shading whenever the sun shines')),
                $this->t('Window/door: %s', $fenster[1]),
            ]);
            if ($wetter['art'] !== '') {
                $weg[] = $this->t('Weather: %s', $wetter['grund']);
            }
            $tiefe = null;
            if ((int)$g['Tiefe'] > 0 && (int)$g['FensterHoehe'] > 0 && $g['Typ'] !== 'markise') {
                $t = VSCHLogik::tiefeAnteil($profil, (float)$g['Tiefe'], (float)$g['FensterHoehe'], (float)$g['Bruestung']);
                if ($t !== null) {
                    $tiefe = [$t[0], $t[0] <= 0.02
                        ? $this->t('glare protection: the sun reaches only %d cm into the room', (int)round(min(9999, $t[1])))
                        : $this->t('glare protection: sun at most %d cm into the room (%d %% down)', (int)$g['Tiefe'], (int)round($t[0] * 100))];
                }
            }
            $u = [
                'notfall' => $notfall, 'weg' => $weg, 'hell' => $hell[0], 'hellGrund' => $hell[1], 'klima' => $klima[0], 'klimaGrund' => $klima[1],
                'raumHell' => $raumHell[0], 'raumHellGrund' => $raumHell[1], 'wetter' => $wetter, 'wetterQuelle' => $wetterQuelle,
                'ohneWetterBestaetigt' => $this->ReadPropertyBoolean('MarkiseOhneWetter'),
                'fenster' => $fenster[0], 'lueftung' => $this->ReadPropertyFloat('Lueftung') / 100,
                'automatik' => (bool)$this->GetValue('Automatik'), 'tag' => $sonne['alt'] > 0,
                'nacht' => $nacht, 'aussen' => $aussen, 'innen' => $this->messwert((int)$g['RaumTemp']),
                'schutz' => $schutzAktionen === [] ? null : VSCHLogik::schutz($schutzAktionen, array_values(array_filter([$g['Position'], $g['Lamelle']])),
                    IPS_GetParent($g['Position']), $schutzMerk, $now, 60 * $this->ReadPropertyInteger('Haltezeit')),
            ];
            $zielLux = (int)$g['ZielLux'] > 0 ? (float)$g['ZielLux'] : $this->ReadPropertyFloat('ZielLux');
            $istLux = $zielLux > 0 ? $this->lux((int)$g['RaumHell']) : null;
            [$istZu, $istLam] = $this->istStellung($g);
            $u['geraetAktiv'] = $this->geraetAktiv($g);
            $nachts = $g['Nachts'];
            if ($nachts > 0 && isset($automatRl[$g['Position']])) {
                $nachts = 0; // Automat fährt diesen Behang morgens/abends – keine zweite Automatik (Abstimmung 25.11.)
                $u['weg'][] = $this->t('Night function off: moved by Automat ("%s")', $automatRl[$g['Position']]);
            }
            $ger = ['typ' => $g['Typ'], 'nachts' => $nachts, 'az' => $faz, 'sonneAn' => $an, 'lamellen' => $g['Lamelle'] > 0, 'profil' => $profil, 'tiefe' => $tiefe,
                'beschattung' => $g['Beschattung'] / 100, 'ist' => ['zu' => $istZu, 'lamelle' => $istLam],
                'regel' => $istLux !== null ? ['ziel' => $zielLux, 'ist' => $istLux] : null];
            $r = VSCHLogik::entscheide($ger, $u, (array)($z[$k] ?? []), $zeiten, $now);
            $wege[$g['Name']] = $r['weg'];
            if ($probe) {
                continue;
            }
            $neu = $r['z'];
            $neu['grund'] = $r['grund'];
            if ($r['ziel'] !== null) {
                $this->ausfuehren($g, $r['ziel'], $r['lamelle'], $neu, $now, $r['anteil'] ?? null);
            }
            $this->waechterPruefen($g, $neu, $now);
            $z[$k] = $neu;
            $statusZeilen[] = $g['Name'] . ': ' . $r['grund'];
        }
        if ($probe) {
            return $wege;
        }
        $z['_w'] = $this->wetterLage();
        $this->waermeZaehlen($now, $this->waerme($sonne, $hid > 0 && IPS_VariableExists($hid) ? $this->wm2($hid) : null, $z), $z);
        $this->verlaufMerken($now, $hid > 0 && IPS_VariableExists($hid) ? $this->wm2($hid) : null, $z);
        $z['_schutz'] = $schutzMerk;
        $this->WriteAttributeString('Zustand', json_encode($z));
        $status = $statusZeilen === [] ? $this->t('No device assigned') : implode(' · ', array_slice($statusZeilen, 0, 4))
            . (count($statusZeilen) > 4 ? ' · ' . $this->t('+%d more', count($statusZeilen) - 4) : '');
        if ($this->GetValue('Status') !== $status) {
            $this->SetValue('Status', $status);
        }
        $this->waechterMelden($z);
        $this->kachelAktualisieren($wege);
        return $wege;
    }

    /** Gerätewächter je Behang: Störung merken (einmal ins Log), aufheben, sobald der Behang am Ziel ist oder von Hand bewegt wurde. */
    private function waechterPruefen(array $g, array &$z, int $now): void
    {
        $b = (array)($z['befehl'] ?? []);
        $max = $this->maxWert($g['Position']);
        $soll = $b === [] ? 0.0 : $this->positionWert($g, (float)($b['anteil'] ?? 0));
        $ist = (float)GetValue($g['Position']);
        $lage = VSCHLogik::waechter($b, $soll, $ist, max(2.0, 0.05 * $max), (int)($z['handTs'] ?? 0), $now, self::NACHKONTROLLE_S);
        if ($lage === 'stoerung') {
            if (!isset($z['stoerung'])) {
                [$istZu] = $this->istStellung($g);
                $text = $this->t('%s does not reach its target (%d %% closed, stands at %d %%)', $g['Name'], (int)round((float)($b['anteil'] ?? 0) * 100), (int)round((float)$istZu * 100));
                $z['stoerung'] = ['ts' => $now, 'text' => $text];
                $this->LogMessage($text, KL_WARNING);
            }
        } elseif ($lage !== 'warten' && isset($z['stoerung'])) {
            unset($z['stoerung']);
        }
    }

    /**
     * Ist jemand zu Hause? Eigene Variable (Eigenschaft AnwesenheitID, Art: true = anwesend bzw. abwesend), sonst „Simulation aktiv“
     * der Anwesenheitssimulation (DG65-Toolkit), falls installiert. Rückgabe true = niemand zu Hause, false = jemand da, null = unbekannt.
     */
    private function abwesend(): ?bool
    {
        $id = $this->ReadPropertyInteger('AnwesenheitID');
        if ($id > 0 && IPS_VariableExists($id)) {
            $wert = (bool)GetValue($id);
            return $this->ReadPropertyInteger('AnwesenheitArt') === 1 ? $wert : !$wert;
        }
        foreach (IPS_GetInstanceListByModuleID(self::ANWSIM_MODUL) as $sim) {
            $v = @IPS_GetObjectIDByIdent('Active', $sim);
            if ($v !== false && GetValue($v)) {
                return true; // Simulation läuft: niemand zu Hause
            }
        }
        return null;
    }

    /**
     * Behänge, die ein aktiver Rollladen-Automatismus von Automat morgens/abends fährt (Vertrag shutters 1.0).
     * Rückgabe [positionID => 'Name des Automatismus']; leer ohne Automat. Für diese Behänge ruht die Nachtfunktion.
     */
    private function automatRolllaeden(): array
    {
        $out = [];
        foreach ($this->automatInfo() as $pid => $e) {
            if ($e['enabled']) {
                $out[$pid] = $e['name'];
            }
        }
        return $out;
    }

    /** Alle Einträge aus AUTOMAT_GetShutters: [positionID => ['name', 'enabled', 'befehl' => ?['value', 'ts']]] (ab shutters 1.1 mit lastCommand). */
    private function automatInfo(): array
    {
        // nur innerhalb eines Regeltakts bzw. Kachelaufbaus zwischenspeichern (dort viele Behänge); die Einstiege leeren ihn
        if ($this->automatCache !== null) {
            return $this->automatCache;
        }
        $out = [];
        if (function_exists('AUTOMAT_GetShutters')) {
            foreach (IPS_GetInstanceListByModuleID(self::AUTOMAT_MODUL) as $id) {
                try {
                    foreach ((array)AUTOMAT_GetShutters($id) as $e) {
                        $pid = (int)($e['positionID'] ?? 0);
                        if ($pid <= 0) {
                            continue;
                        }
                        $b = is_array($e['lastCommand'] ?? null) && isset($e['lastCommand']['ts']) ? ['value' => (float)$e['lastCommand']['value'], 'ts' => (int)$e['lastCommand']['ts']] : null;
                        $alt = $out[$pid]['befehl'] ?? null;
                        $out[$pid] = ['name' => (string)($e['name'] ?? ''), 'enabled' => (bool)($e['enabled'] ?? false) || ($out[$pid]['enabled'] ?? false),
                            'befehl' => $b !== null && ($alt === null || $b['ts'] > $alt['ts']) ? $b : $alt];
                    }
                } catch (\Throwable $e) {
                    continue;
                }
            }
        }
        return $this->automatCache = $out;
    }

    /**
     * Stellung unsicher? Ein Befehl (eigener oder von Automat) ist jünger als die letzte Meldung des Geräts und schon {@see STILL_S} s alt:
     * Das Gerät hat seine neue Stellung nicht gemeldet (Live-Befund 25.11.: Z-Wave-Jalousien offen, Variable seit gestern „zu“).
     * Rückgabe ['wert' (vermutete Stellung = Befehlswert), 'seit' (letzte Meldung), 'quelle', 'ts' (Befehl)] oder null.
     */
    private function stellungUnsicher(array $g): ?array
    {
        $pid = $g['Position'];
        if ($pid <= 0 || !IPS_VariableExists($pid)) {
            return null;
        }
        $meldung = (int)IPS_GetVariable($pid)['VariableUpdated'];
        $kand = [];
        $ges = (json_decode($this->ReadAttributeString('Gesendet'), true) ?: [])[$pid] ?? null;
        if (is_array($ges)) {
            $kand[] = ['wert' => (float)$ges[0], 'ts' => (int)$ges[1], 'quelle' => 'Verschattung'];
        }
        $am = $this->automatInfo()[$pid]['befehl'] ?? null;
        if ($am !== null) {
            $kand[] = ['wert' => $am['value'], 'ts' => $am['ts'], 'quelle' => 'Automat'];
        }
        usort($kand, fn($a, $b) => $b['ts'] <=> $a['ts']);
        $b = $kand[0] ?? null;
        if ($b === null || $b['ts'] <= $meldung || $this->now() - $b['ts'] < self::STILL_S
            || abs((float)GetValue($pid) - $b['wert']) <= max(2.0, 0.05 * $this->maxWert($pid))) {
            return null;
        }
        return $b + ['seit' => $meldung];
    }

    private function stellungUnsicherText(string $name, array $u): string
    {
        return $this->t('%s reports no position since %s (last command: %s, %s)', $name, date('d.m. H:i', $u['seit']), $u['quelle'], date('H:i', $u['ts']));
    }

    /** Formularhinweis: Behänge mit „Nachts“, die schon Automat fährt (dort ruht die Nachtfunktion). */
    private function automatKonflikte(): string
    {
        $rl = $this->automatRolllaeden();
        $namen = [];
        foreach ($this->geraete() as $g) {
            if ($g['Nachts'] > 0 && isset($rl[$g['Position']])) {
                $namen[] = $g['Name'];
            }
        }
        return $namen === [] ? '' : '⚠️ ' . $this->t('"At night" has no effect for %s: Automat already opens and closes them in the morning and evening.', implode(', ', $namen));
    }

    /** Variable „Gerätewächter“: alle Störungen in einer Zeile, leer = alles in Ordnung. */
    private function waechterMelden(array $z): void
    {
        $texte = [];
        foreach ($this->geraete() as $g) {
            if (isset($z[$g['key']]['stoerung']['text'])) {
                $texte[] = (string)$z[$g['key']]['stoerung']['text'];
            } elseif (($u = $this->stellungUnsicher($g)) !== null) {
                $texte[] = $this->stellungUnsicherText($g['Name'], $u);
            }
        }
        $text = implode(' · ', $texte);
        if (@$this->GetIDForIdent('Geraetewaechter') !== false && $this->GetValue('Geraetewaechter') !== $text) {
            $this->SetValue('Geraetewaechter', $text);
        }
    }

    /** Befehl an ein Gerät: Behang auf Ziel, Lamellen nachführen. Wiederholt einmal, wenn ein Befehl verloren ging. */
    private function ausfuehren(array $g, string $ziel, ?float $lamelle, array &$z, int $now, ?float $teil = null): void
    {
        // $teil: Blendschutz-Tiefe oder Lüftungsposition begrenzen die Beschattungsposition des Geräts
        $anteil = $ziel === 'zu' ? 1.0 : ($ziel === 'beschatten' ? ($teil === null ? $g['Beschattung'] / 100 : min($g['Beschattung'] / 100, $teil)) : 0.0);
        $wert = $this->positionWert($g, $anteil);
        $letzt = (array)($z['befehl'] ?? []);
        // gleiches Ziel, aber Position um mehr als 5 % gewandert (Sonne steigt, Fenster geöffnet) → neu fahren
        $gleich = ($letzt['ziel'] ?? '') === $ziel && abs((float)($letzt['anteil'] ?? $anteil) - $anteil) < 0.05;
        $ist = GetValue($g['Position']);
        $weit = abs((float)$ist - $wert) > max(2.0, 0.03 * $this->maxWert($g['Position']));
        if (!$gleich || ($weit && $now - (int)($letzt['ts'] ?? 0) > self::NACHKONTROLLE_S && (int)($letzt['wdh'] ?? 0) < 1)) {
            if ($this->schalten($g['Position'], $wert)) {
                $z['befehl'] = ['ziel' => $ziel, 'ts' => $now, 'wdh' => $gleich ? (int)($letzt['wdh'] ?? 0) + 1 : 0, 'anteil' => round($anteil, 3)];
                // Fahrtenzähler (Gerätewächter): heute und insgesamt
                $f = (array)($z['fahrten'] ?? []);
                $heute = date('Y-m-d', $now);
                $z['fahrten'] = ['tag' => $heute, 'heute' => (($f['tag'] ?? '') === $heute ? (int)($f['heute'] ?? 0) : 0) + 1, 'gesamt' => (int)($f['gesamt'] ?? 0) + 1];
            }
        }
        if ($lamelle !== null && $g['Lamelle'] > 0 && IPS_VariableExists($g['Lamelle'])) {
            if (abs($lamelle - (float)($z['lamelle'] ?? -99)) >= self::LAMELLE_SCHRITT || !$gleich) {
                $max = $this->maxWert($g['Lamelle']);
                $lw = $g['LamelleUmgekehrt'] ? $max * (1 - $lamelle / 90) : $max * $lamelle / 90;
                if ($this->schalten($g['Lamelle'], $lw)) {
                    $z['lamelle'] = round($lamelle, 1);
                }
            }
        }
    }

    // =====================================================================
    //  Eingänge
    // =====================================================================

    /**
     * Scheint die Sonne? Einstrahlung (W/m², Lux umgerechnet) gegen SonneAn/SonneAus mit Hysterese.
     * Rückgabe [?bool, Begründung wenn zu wenig]; ohne Sensor [null, ''] (dann zählt nur die Geometrie).
     */
    /** Automatik eines Behangs aus dem Formular schalten (Liste „Automatik je Behang“). */
    public function UISchalter(int $position, bool $aktiv): void
    {
        if (@$this->GetIDForIdent('Aktiv' . $position) !== false) {
            $this->RequestAction('Aktiv' . $position, $aktiv);
        }
    }

    /**
     * Sonnenwärme jetzt (W) je Behang: Einstrahlung auf die Fassade × Fensterfläche × g-Wert × Abminderung durch den Behang, wie er gerade steht.
     * Ohne Einstrahlungssensor null – geschätzt wird nur aus Messwerten, nicht aus dem klaren Himmel.
     */
    private function waerme(array $sonne, ?float $ghi, array $z): ?array
    {
        if ($ghi === null) {
            return null;
        }
        $fassaden = $this->fassadenMap();
        $horizont = $this->horizontPunkte();
        $hoehe = [];
        $rein = 0.0;
        $offen = 0.0;
        $je = [];
        foreach ($this->geraete() as $g) {
            $f = $fassaden[$g['Fassade']] ?? null;
            if ($f === null || $g['Position'] <= 0 || !IPS_VariableExists($g['Position']) || !VSCHLogik::zaehltFlaeche($g['Typ'], $g['Flaeche'])) {
                continue;
            }
            $faz = (float)($f['Azimut'] ?? 180);
            $fk = (string)$g['Fassade'];
            $hoehe[$fk] ??= max(VSCHHorizont::hoehe($horizont, $sonne['az']), VSCHHorizont::hoehe($this->hindernisPunkte($faz), $sonne['az']));
            $an = VSCHLogik::sonneAufFassade($sonne['az'], $sonne['alt'], $faz, $hoehe[$fk], (bool)($z['_f'][$fk] ?? false));
            $i = VSCHLogik::fassadeEinstrahlung($ghi, $sonne['alt'], $sonne['az'], $faz, $an);
            [$zu, $lam] = $this->istStellung($g);
            $w = VSCHLogik::sonnenwaerme($i, $g['Flaeche'], $this->ReadPropertyFloat('GWert'), VSCHLogik::abminderung($g['Typ'], $zu, $lam));
            $je[$g['key']] = [round($w['rein']), round($w['offen'])];
            $rein += $w['rein'];
            $offen += $w['offen'];
        }
        return ['rein' => $rein, 'offen' => $offen, 'je' => $je];
    }

    /** Tageszähler (Wh) im Zustand und als Variablen in kWh; um Mitternacht wird gestern gemerkt und neu begonnen. */
    private function waermeZaehlen(int $now, ?array $w, array &$z): void
    {
        $a = (array)($z['_waerme'] ?? []);
        $tag = date('Y-m-d', $now);
        if (($a['tag'] ?? '') !== $tag) {
            $a = ['tag' => $tag, 'ts' => $now, 'rein' => 0.0, 'ab' => 0.0, 'je' => [],
                'gestern' => isset($a['tag']) ? ['rein' => (float)($a['rein'] ?? 0), 'ab' => (float)($a['ab'] ?? 0)] : ($a['gestern'] ?? null)];
        }
        $dt = max(0, min(300, $now - (int)($a['ts'] ?? $now)));
        $a['ts'] = $now;
        if ($w !== null) {
            $a['rein'] = (float)$a['rein'] + $w['rein'] * $dt / 3600;
            $a['ab'] = (float)$a['ab'] + ($w['offen'] - $w['rein']) * $dt / 3600;
            foreach ($w['je'] as $k => $v) {
                $a['je'][$k] = round((float)($a['je'][$k] ?? 0) + $v[0] * $dt / 3600, 1);
            }
            $a['jetzt'] = (int)round($w['rein']);
            $a['jeJetzt'] = array_map(fn($v) => (int)$v[0], $w['je']);
            $a['jetztAb'] = (int)round($w['offen'] - $w['rein']);
        } else {
            unset($a['jetzt'], $a['jetztAb'], $a['jeJetzt']);
        }
        $a['rein'] = round((float)$a['rein'], 1);
        $a['ab'] = round((float)$a['ab'], 1);
        $z['_waerme'] = $a;
        foreach (['WaermeHeute' => $a['rein'], 'AbgehaltenHeute' => $a['ab']] as $ident => $wh) {
            $kwh = round($wh / 1000, 2);
            if (@$this->GetIDForIdent($ident) !== false && abs((float)$this->GetValue($ident) - $kwh) >= 0.01) {
                $this->SetValue($ident, $kwh);
            }
        }
    }

    /** Tagesverlauf für die Kachel: alle 10 Minuten Einstrahlung und Zahl der beschatteten Behänge; nur heute. */
    private function verlaufMerken(int $now, ?float $wm2, array $z): void
    {
        $v = json_decode($this->ReadAttributeString('Verlauf'), true) ?: [];
        $slot = intdiv($now, 600) * 600;
        if ($v !== [] && (int)end($v)[0] === $slot) {
            return;
        }
        $heute = strtotime('today', $now);
        $v = array_values(array_filter($v, fn($e) => (int)$e[0] >= $heute));
        $besch = 0;
        foreach ($this->geraete() as $g) {
            $besch += (bool)($z[$g['key']]['soll'] ?? false) && (bool)($z[$g['key']]['wir'] ?? false) ? 1 : 0;
        }
        $v[] = [$slot, $wm2 === null ? null : (int)round($wm2), $besch];
        $this->WriteAttributeString('Verlauf', json_encode($v));
    }

    /** „So arbeitet die Automatik“ – dieselben Regeln in Kachel und Formular, damit niemand etwas sucht, was es nicht gibt. */
    private function regelnText(): string
    {
        return implode("\n", [
            $this->t('1. Sun on the facade and irradiance above the threshold – otherwise nothing moves.'),
            $this->t('2. Room too warm, heat pump cooling or summer outside → shade fully. Heat pump heating, room cool or winter outside → the device stays up, the sun warms the house. In between: glare protection or the target brightness of the room, if set.'),
            $this->t('3. Already further down than shading needs (height and slats)? The device stays as it is and is not raised later either.'),
            $this->t('4. Moved by hand: the device is left alone until the sun situation changes.'),
            $this->t('5. Only what the module lowered itself is raised again, and only by day. Closing in the evening is up to you – unless "At night" is set for the device.'),
            $this->t('9. At night (column "At night", off by default): in winter the device closes after dusk to keep the heat in and opens again in the morning; in summer (second option) it opens at night when outside is at least 2 K cooler than the room. Moved by hand during the night → left alone until the morning. Doors that are open are not lowered.'),
            $this->t('6. Door open → not lowered. Window tilted → at most to the ventilation position.'),
            $this->t('7. Switch "Automatic" per device: off → the device is left alone. Only emergency and weather protection still move it.'),
            $this->t('8. Emergency (smoke detector) → all devices up. Wind, rain, storm → awnings and venetian blinds retract. Both always, also with the automatic off.'),
        ]);
    }

    /**
     * Je Behang ein Schalter „Automatik <Name>“ (Ident Aktiv<Positions-ID>), neu angelegt eingeschaltet.
     * Schalter von Behängen, die nicht mehr in der Liste stehen, werden entfernt (eigene Variablen der Instanz).
     */
    private function schalterJeBehang(): void
    {
        $soll = [];
        foreach ($this->geraete() as $i => $g) {
            if ($g['Position'] <= 0) {
                continue;
            }
            $ident = 'Aktiv' . $g['Position'];
            $soll[$ident] = true;
            $neu = @$this->GetIDForIdent($ident) === false;
            $this->MaintainVariable($ident, $this->t('Automatic %s', $g['Name']), VARIABLETYPE_BOOLEAN, '~Switch', 10 + $i, true);
            $this->EnableAction($ident);
            if ($neu) {
                $this->SetValue($ident, true);
            }
        }
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $c) {
            $ident = (string)(IPS_GetObject($c)['ObjectIdent'] ?? '');
            if (preg_match('/^Aktiv\d+$/', $ident) && !isset($soll[$ident])) {
                $this->MaintainVariable($ident, '', VARIABLETYPE_BOOLEAN, '', 0, false);
            }
        }
    }

    /** Ist die Automatik für diesen Behang eingeschaltet? (ohne Schalter: ja) */
    private function geraetAktiv(array $g): bool
    {
        $id = @$this->GetIDForIdent('Aktiv' . $g['Position']);
        return $id === false || (bool)GetValue($id);
    }

    /** Stellung jetzt: [Anteil zu 0..1 oder null, Lamellen 0..90° oder null]. */
    private function istStellung(array $g): array
    {
        $max = $this->maxWert($g['Position']);
        $v = (float)GetValue($g['Position']);
        $u = $this->stellungUnsicher($g);
        if ($u !== null) {
            $v = $u['wert']; // Gerät meldet nicht: die zuletzt befohlene Stellung ist die bessere Vermutung
        }
        $zu = $max > 0 ? max(0.0, min(1.0, $this->nullIstOffen($g) ? $v / $max : 1 - $v / $max)) : null;
        $lam = null;
        if ($g['Lamelle'] > 0 && IPS_VariableExists($g['Lamelle'])) {
            $lm = $this->maxWert($g['Lamelle']);
            $lv = (float)GetValue($g['Lamelle']);
            $lam = $lm > 0 ? ($g['LamelleUmgekehrt'] ? 90 * (1 - $lv / $lm) : 90 * $lv / $lm) : null;
        }
        return [$zu, $lam];
    }

    private function hell(array &$z): array
    {
        $w = $this->wm2($this->ReadPropertyInteger('HelligkeitID'));
        if ($w === null) {
            return [null, ''];
        }
        $vorher = (bool)($z['_hell'] ?? false);
        $an = $this->ReadPropertyFloat('SonneAn');
        $jetzt = $vorher ? $w > min($an, $this->ReadPropertyFloat('SonneAus')) : $w >= $an;
        $z['_hell'] = $jetzt;
        return [$jetzt, $this->t('Sun on the facade, but only %d W/m² (shade from %d W/m²)', (int)round($w), (int)round($an))];
    }

    /**
     * Heizen, Kühlen oder neutral für diesen Behang (VSCHLogik::klima) samt lesbarer Begründung mit den Messwerten.
     */
    private function klima(array $g, ?float $aussen, ?int $wp, ?string $vorher): array
    {
        $iI = (int)$g['RaumTemp'];
        $iA = $this->ReadPropertyInteger('TemperaturID');
        $innen = $this->messwert($iI);
        [$wert, $grund] = VSCHLogik::klima($innen, $aussen, $wp, $this->ReadPropertyFloat('HeizGrenze'), $this->ReadPropertyFloat('InnenGrenze'),
            $this->ReadPropertyFloat('AussenSommer'), $vorher);
        // Anzeige so, wie Symcon den Wert formatiert (Einheit, Dezimalzeichen der Sprache)
        $ft = fn(?float $v, int $id) => $v === null ? '–' : (string)@GetValueFormatted($id);
        switch ($grund) {
            case 'raum':
                return [$wert, $this->t('room warm (%s): cooling needed, shade', $ft($innen, $iI))];
            case 'wpkuehlt':
                return [$wert, $this->t('heat pump is cooling: shade')];
            case 'wpheizt':
                return [$wert, $innen === null ? $this->t('heat pump is heating: the sun may warm the house')
                    : $this->t('heat pump is heating: the sun may warm the room (room %s)', $ft($innen, $iI))];
            case 'raumkalt':
                return [$wert, $this->t('room %s below %s °C: the sun may warm it', $ft($innen, $iI), VSCHLogik::zahl($this->ReadPropertyFloat('HeizGrenze')))];
            case 'sommer':
                return [$wert, $this->t('summer (outside %s): shade', $ft($aussen, $iA))];
            case 'winter':
                return [$wert, $this->t('cool outside (%s): the sun may warm the house', $ft($aussen, $iA))];
            case 'behaglich':
                return [$wert, $this->t('room comfortable (%s): neither heating nor cooling needed', $ft($innen, $iI))];
        }
        return [null, ''];
    }

    /** Betriebsart der Wärmepumpe (Verbund-Enum 0–5) oder null. */
    private function wpModus(): ?int
    {
        $id = $this->ReadPropertyInteger('WPModusID');
        return $id > 0 && IPS_VariableExists($id) ? (int)GetValue($id) : null;
    }

    private function wpText(int $m): string
    {
        return [0 => $this->t('standby'), 1 => $this->t('heating'), 2 => $this->t('cooling'), 3 => $this->t('hot water'),
            4 => $this->t('heating + hot water'), 5 => $this->t('cooling + hot water')][$m] ?? (string)$m;
    }

    /** Aktiver Rauch-/Brandmelder („Rauchmelder Küche“) oder ''. */
    private function notfall(): string
    {
        foreach ($this->notfallMelder() as $id) {
            if (IPS_VariableExists($id) && (bool)GetValue($id)) {
                return $this->name($id);
            }
        }
        return '';
    }

    /** @return int[] Variablen der Rauch-/Brandmelder aus der Liste „Notfall“ */
    private function notfallMelder(): array
    {
        return array_values(array_filter(array_map(fn($x) => (int)($x['Melder'] ?? 0), $this->listeWerte($this->ReadPropertyString('Notfall')))));
    }

    /**
     * Fenster/Tür für diesen Behang: ['zu'|'lueften'|'sperre', Text].
     * Im Zweifel ist jeder offene Kontakt eine Tür → nicht herunter (Aussperrschutz, die sichere Richtung). Am Namen lässt sich
     * Fenster und Tür nicht verlässlich unterscheiden (bodentiefe „Fenster“ sind Türen; Dietmar 24.11.: „Wir haben nur Türen“).
     * Lüftungsposition nur, wenn ein Griff „gekippt“ meldet oder die Spalte „Kontakt offen“ sie für diesen Behang erlaubt.
     */
    private function fensterLage(array $g): array
    {
        $sperre = false;
        $lueften = false;
        $namen = [];
        foreach ([$g['Kontakt'], $g['Kontakt2'] ?? 0, $g['Kontakt3'] ?? 0, $g['Kontakt4'] ?? 0] as $k) {
            if ($k <= 0 || !IPS_VariableExists($k)) {
                continue;
            }
            $zust = $this->kontaktZustand($k);
            if ($zust === 'zu') {
                continue;
            }
            $namen[] = $this->name($k) . ' (' . ($zust === 'gekippt' ? $this->t('tilted') : $this->t('open')) . ')';
            if ($zust === 'offen') {
                $sperre = true;
            } else {
                $lueften = true;
            }
        }
        if (!$sperre && !$lueften) {
            return ['zu', $this->t('closed')];
        }
        $art = (int)$g['BeiOffen'];
        if ($art === 1) {
            $sperre = true;
        } elseif ($art === 2) {
            $sperre = false;
        }
        return [$sperre ? 'sperre' : 'lueften', implode(', ', $namen) . ' → '
            . ($sperre ? $this->t('not lowering (lockout protection)') : $this->t('at most ventilation position'))];
    }

    /** 'zu', 'gekippt' oder 'offen'. Mehrstufige Griffe über den angezeigten Text („gekippt“, „tilted“), sonst wie ein Kontakt. */
    private function kontaktZustand(int $id): string
    {
        $v = GetValue($id);
        if (!is_bool($v)) {
            $text = mb_strtolower((string)@GetValueFormatted($id));
            if (preg_match('/kipp|tilt/', $text)) {
                return 'gekippt';
            }
            if (is_string($v)) {
                return preg_match('/offen|open|geöffnet/', $text) ? 'offen' : 'zu';
            }
        }
        return $this->kontaktOffen($id) ? 'offen' : 'zu';
    }

    /** Raumhelligkeit (nur zum Herunterfahren): erreicht die Sonne den Raum? [?bool, Begründung] */
    private function raumHell(array $g): array
    {
        $lx = $this->lux((int)$g['RaumHell']);
        if ($lx === null) {
            return [null, ''];
        }
        return [$lx >= $this->ReadPropertyFloat('RaumHellLux'), $this->t('Sun on the facade, but it does not reach the room (%d lx)', (int)round($lx))];
    }

    /** Helligkeit in Lux. Die Einheit entscheidet: lx direkt, klx × 1000, W/m² × 120. */
    private function lux(int $id): ?float
    {
        $v = $this->messwert($id);
        if ($v === null) {
            return null;
        }
        $e = mb_strtolower($this->einheit($id));
        if (strpos($e, 'w/m') !== false) {
            return $v * 120;
        }
        return strpos($e, 'klx') !== false ? $v * 1000 : $v;
    }

    /** Zahlenwert einer Variable, null wenn nicht gesetzt oder nicht vorhanden. */
    private function messwert(int $id): ?float
    {
        return $id > 0 && IPS_VariableExists($id) ? (float)GetValue($id) : null;
    }

    /**
     * Helligkeit/Einstrahlung in W/m². Die Einheit entscheidet: W/m² direkt, Lux (lx/klx) ≈ /120.
     * Live-Befund 24.11.: Die Froggit-„Solar Einstrahlung“ liefert trotz des Namens Lux (21 617 lx ≈ 180 W/m²).
     */
    private function wm2(int $id): ?float
    {
        $v = $this->messwert($id);
        if ($v === null) {
            return null;
        }
        $e = mb_strtolower($this->einheit($id));
        if (strpos($e, 'w/m') !== false) {
            return $v;
        }
        if (strpos($e, 'klx') !== false) {
            return VSCHLogik::luxZuWm2($v * 1000);
        }
        if (strpos($e, 'lx') !== false || strpos($e, 'lux') !== false) {
            return VSCHLogik::luxZuWm2($v);
        }
        return $v;
    }

    /** Wind in km/h (Einheit aus Profil/Darstellung: m/s, mph, sonst km/h). */
    private function windKmh(): ?float
    {
        $id = $this->ReadPropertyInteger('WindID');
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return null;
        }
        $v = (float)GetValue($id);
        $einheit = mb_strtolower($this->einheit($id));
        if (strpos($einheit, 'm/s') !== false) {
            return $v * 3.6;
        }
        if (strpos($einheit, 'mph') !== false) {
            return $v * 1.609344;
        }
        if (strpos($einheit, 'kn') !== false) {
            return $v * 1.852;
        }
        return $v;
    }

    /** Merkt die letzte Überschreitung je Windschwelle und den letzten Regen (für die Haltezeit). */
    private function wetterMerken(): void
    {
        $wind = $this->windKmh();
        if ($wind !== null) {
            $seit = json_decode($this->ReadAttributeString('WindSeit'), true) ?: [];
            foreach (['markise' => 'WindMarkise', 'raffstore' => 'WindRaffstore'] as $typ => $p) {
                $s = $this->ReadPropertyFloat($p);
                if ($s > 0 && $wind >= $s) {
                    $seit[$typ] = $this->now();
                }
            }
            $this->WriteAttributeString('WindSeit', json_encode($seit));
        }
        if ($this->regen() === true) {
            $this->WriteAttributeInteger('RegenSeit', $this->now());
        }
    }

    /** Wetterlage je Typ nur aus Sensoren (für die Sofortreaktion; WarnHub kommt im Minutentakt). */
    private function wetterLage(): array
    {
        $neu = [];
        foreach (['markise', 'raffstore'] as $t) {
            $neu[$t] = VSCHLogik::wetter($t, $this->wetterQuellen($t, null), $this->now())['art'];
        }
        return $neu;
    }

    private function wetterGeaendert(): bool
    {
        $z = $this->zustand();
        $neu = $this->wetterLage();
        $alt = (array)($z['_w'] ?? []);
        if ($neu !== $alt) {
            $z['_w'] = $neu;
            $this->WriteAttributeString('Zustand', json_encode($z));
            return true;
        }
        return false;
    }

    private function regen(): ?bool
    {
        $id = $this->ReadPropertyInteger('RegenID');
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return null;
        }
        $v = GetValue($id);
        return is_bool($v) ? $v : (float)$v > 0;
    }

    private function wetterQuellen(string $typ, ?array $warnungen): array
    {
        $seit = json_decode($this->ReadAttributeString('WindSeit'), true) ?: [];
        $schwelle = $typ === 'markise' ? $this->ReadPropertyFloat('WindMarkise') : ($typ === 'raffstore' ? $this->ReadPropertyFloat('WindRaffstore') : 0.0);
        $sperre = $this->ReadPropertyInteger('SperreID');
        return [
            'wind' => $this->windKmh(), 'windSchwelle' => $schwelle, 'windSeit' => (int)($seit[$typ] ?? 0),
            'regen' => $this->regen(), 'regenSeit' => $this->ReadAttributeInteger('RegenSeit'),
            'sperre' => $sperre > 0 && IPS_VariableExists($sperre) ? (bool)GetValue($sperre) : null,
            'warnungen' => $warnungen ?? [], 'netzBoe' => $this->netzBoe(), 'halte' => 60 * $this->ReadPropertyInteger('Haltezeit'),
        ];
    }

    /**
     * Aktive Warnungen aus WarnHub (Vertrag GetActiveWarnings), nur feste Standorte (keine Autos).
     * Mit 'von' = Beginn minus Vorlauf der WarnHub-Schutzaktionen. null = kein WarnHub.
     */
    private function warnungen(): ?array
    {
        if (!$this->ReadPropertyBoolean('WarnHubNutzen') || !function_exists('WHUB_GetActiveWarnings')) {
            return null;
        }
        $ids = IPS_GetInstanceListByModuleID(self::WARNHUB_GUID);
        if ($ids === []) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            try {
                $j = json_decode((string)WHUB_GetActiveWarnings($id), true);
                $vorlauf = 60 * (int)@IPS_GetProperty($id, 'SchutzaktionVorlaufMinuten');
            } catch (Throwable $e) {
                continue;
            }
            if (!is_array($j)) {
                continue;
            }
            $fest = [];
            $system = [];
            foreach ((array)($j['standorte'] ?? []) as $s) {
                if (!($s['mobile'] ?? false) && ($s['active'] ?? true)) {
                    $fest[] = (string)$s['standortKey'];
                }
                if ($s['isSystemLocation'] ?? false) {
                    $system[] = (string)$s['standortKey'];
                }
            }
            $erlaubt = $system !== [] ? $system : $fest;
            foreach ((array)($j['warnings'] ?? []) as $w) {
                if (!in_array((string)($w['standortKey'] ?? ''), $erlaubt, true)) {
                    continue;
                }
                $w['von'] = isset($w['onsetTs']) && $w['onsetTs'] ? (int)$w['onsetTs'] - $vorlauf : 0;
                $w['bis'] = (int)($w['expiresTs'] ?? 0);
                $out[] = $w;
            }
        }
        return $out;
    }

    /**
     * Schutzaktionen aus WarnHub (WHUB_GetProtectionState, Vertrag protection 1.x, ab WarnHub 1.22.0).
     * Liefert die Aktionen aller WarnHub-Instanzen; leer, wenn es die Funktion nicht gibt oder die Hauptversion nicht passt.
     */
    private function schutzAktionen(): array
    {
        if (!$this->ReadPropertyBoolean('WarnHubNutzen') || !function_exists('WHUB_GetProtectionState')) {
            return [];
        }
        $out = [];
        foreach (IPS_GetInstanceListByModuleID(self::WARNHUB_GUID) as $id) {
            try {
                $j = json_decode((string)WHUB_GetProtectionState($id), true);
            } catch (Throwable $e) {
                continue;
            }
            if (!is_array($j) || (int)explode('.', (string)($j['contractVersion'] ?? '0'))[0] !== 1) {
                continue;
            }
            foreach ((array)($j['actions'] ?? []) as $a) {
                if (is_array($a)) {
                    $a['index'] = $id . ':' . ($a['index'] ?? count($out));
                    $out[] = $a;
                }
            }
        }
        return $out;
    }

    /** Böenvorhersage der nächsten Stunde (Open-Meteo), höchstens alle 15 min abgerufen. */
    private function netzBoe(): ?float
    {
        if (!$this->ReadPropertyBoolean('NetzWetter')) {
            return null;
        }
        $c = json_decode($this->ReadAttributeString('NetzBoe'), true) ?: [];
        if ($this->now() - (int)($c['ts'] ?? 0) < 900) {
            return isset($c['v']) ? (float)$c['v'] : null;
        }
        $pos = $this->koordinaten();
        $url = 'https://api.open-meteo.com/v1/forecast?latitude=' . VSCHGeo::zahl($pos[0]) . '&longitude=' . VSCHGeo::zahl($pos[1])
            . '&current=wind_gusts_10m&hourly=wind_gusts_10m&forecast_hours=2&wind_speed_unit=kmh';
        [$code, $body] = $this->abruf($url, []);
        $j = $code === 200 ? json_decode($body, true) : null;
        $werte = array_merge([(float)($j['current']['wind_gusts_10m'] ?? 0)], array_map('floatval', (array)($j['hourly']['wind_gusts_10m'] ?? [])));
        $v = is_array($j) ? max($werte) : null;
        $this->WriteAttributeString('NetzBoe', json_encode(['ts' => $this->now(), 'v' => $v]));
        if ($v === null) {
            $this->LogMessage($this->t('Weather data from the internet not available (HTTP %d)', $code), KL_WARNING);
        }
        return $v;
    }

    /** Ein Fenster gilt als offen, wenn einer seiner (bis zu vier) Kontakte offen meldet. */
    private function fensterOffen(array $g): bool
    {
        foreach ([$g['Kontakt'], $g['Kontakt2'] ?? 0, $g['Kontakt3'] ?? 0, $g['Kontakt4'] ?? 0] as $k) {
            if ($k > 0 && IPS_VariableExists($k) && $this->kontaktOffen($k)) {
                return true;
            }
        }
        return false;
    }

    private function kontaktOffen(int $id): bool
    {
        $v = GetValue($id);
        $offen = is_bool($v) ? $v : (float)$v > 0;
        return VSCHErkennung::kontaktUmgekehrt($this->profil($id), IPS_GetName($id) . ' ' . IPS_GetObject($id)['ObjectIdent'], $this->wahrText($id)) ? !$offen : $offen;
    }

    /**
     * Darstellung einer Variable (Symcon 8): [GUID, Beschriftung für true, Vorlagen-GUID, Rollladen-Werte].
     * Die gespeicherte Darstellung enthält den Vorlagen-Verweis (TEMPLATE); IPS_GetVariablePresentation()
     * löst die Vorlage in ihre Werte auf (OPTIONS, OPEN_OUTSIDE_VALUE …), lässt TEMPLATE aber weg – daher beides lesen.
     */
    private function darstellung(int $id): array
    {
        $v = IPS_GetVariable($id);
        $d = $v['VariableCustomPresentation'] ?? [];
        if (!is_array($d) || $d === []) {
            $d = $v['VariablePresentation'] ?? [];
        }
        $d = is_array($d) ? $d : [];
        $w = $this->aufgeloest($id) ?: $d;
        $wahr = '';
        $opt = isset($w['OPTIONS']) ? json_decode((string)$w['OPTIONS'], true) : null;
        foreach (is_array($opt) ? $opt : [] as $o) {
            if (($o['Value'] ?? null) === true) {
                $wahr = (string)($o['Caption'] ?? '');
            }
        }
        $roll = [];
        if (($w['PRESENTATION'] ?? '') === VSCHErkennung::SHUTTER_DARSTELLUNG && isset($w['OPEN_OUTSIDE_VALUE'], $w['CLOSE_INSIDE_VALUE'])) {
            $roll = ['usage' => (int)($w['USAGE_TYPE'] ?? 0), 'open' => (float)$w['OPEN_OUTSIDE_VALUE'], 'close' => (float)$w['CLOSE_INSIDE_VALUE']];
        }
        return [(string)($d['PRESENTATION'] ?? ''), $wahr, (string)($d['TEMPLATE'] ?? ''), $roll];
    }

    /** Aufgelöste Darstellung (Vorlagenwerte eingesetzt), leer wenn nicht verfügbar. */
    private function aufgeloest(int $id): array
    {
        if (!function_exists('IPS_GetVariablePresentation')) {
            return [];
        }
        try {
            $w = @IPS_GetVariablePresentation($id);
        } catch (Throwable $e) {
            return [];
        }
        return is_array($w) ? $w : [];
    }

    private function wahrText(int $id): string
    {
        return $this->darstellung($id)[1];
    }

    // =====================================================================
    //  Geräte schalten
    // =====================================================================

    /** Gerätewert für „Anteil zu“ (0 = offen/eingefahren, 1 = ganz zu/ausgefahren). */
    private function positionWert(array $g, float $anteil): float
    {
        $max = $this->maxWert($g['Position']);
        $nullIstOffen = $this->nullIstOffen($g);
        return round($nullIstOffen ? $max * $anteil : $max * (1 - $anteil), 2);
    }

    /** Richtung: Spalte im Formular, sonst Profil (~Shutter: 0 = offen; ~Shutter.Reversed: 0 = zu), sonst 0 = offen. */
    private function nullIstOffen(array $g): bool
    {
        if ($g['Richtung'] === 1) {
            return true;
        }
        if ($g['Richtung'] === 2) {
            return false;
        }
        // Rollladen-Darstellung/-Vorlage: „offen bei“ kleiner als „geschlossen bei“ → 0 % = offen
        $roll = $this->darstellung($g['Position'])[3];
        if ($roll !== [] && $roll['open'] !== $roll['close']) {
            return $roll['open'] < $roll['close'];
        }
        $p = mb_strtolower($this->profil($g['Position']));
        return strpos($p, 'reversed') === false;
    }

    private function schalten(int $vid, float $wert): bool
    {
        if (!IPS_VariableExists($vid)) {
            return false;
        }
        $v = IPS_GetVariable($vid);
        $wert = $v['VariableType'] === VARIABLETYPE_INTEGER ? (int)round($wert) : $wert;
        $g = json_decode($this->ReadAttributeString('Gesendet'), true) ?: [];
        $g[$vid] = [$wert, $this->now(), GetValue($vid)];
        $this->WriteAttributeString('Gesendet', json_encode($g));
        try {
            $ok = HasAction($vid) ? (bool)RequestAction($vid, $wert) : false;
        } catch (Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            $this->LogMessage($this->t('Command failed: %s → %s', $this->name($vid), (string)$wert), KL_WARNING);
        } else {
            $this->SendDebug('Befehl', $this->name($vid) . ' → ' . $wert, 0);
        }
        return $ok;
    }

    /** War die Wertänderung das Echo eines eigenen Befehls (Zielwert oder Zwischenwert auf dem Weg)? */
    private function istEcho(int $vid, $wert): bool
    {
        $g = json_decode($this->ReadAttributeString('Gesendet'), true) ?: [];
        $e = $g[$vid] ?? null;
        if (!is_array($e) || $this->now() - (int)$e[1] > self::ECHO_S) {
            return false;
        }
        $ziel = (float)$e[0];
        $von = (float)$e[2];
        return (float)$wert >= min($ziel, $von) - 0.6 && (float)$wert <= max($ziel, $von) + 0.6;
    }

    // =====================================================================
    //  Formular-Aktionen
    // =====================================================================

    /** „Haus erkennen“: Umriss, Fassaden, Horizont abrufen. Fassaden gehen nur in das offene Formular. */
    public function UIErkennen(): string
    {
        $r = $this->hausErkennen();
        if (!$r['ok']) {
            $this->UpdateFormField('GeoStatus', 'caption', '⛔ ' . $r['text']);
            return $r['text'];
        }
        $this->UpdateFormField('Fassaden', 'values', json_encode($r['werte']));
        $this->UpdateFormField('GeoStatus', 'caption', '🔗 ' . $this->geoStatus());
        $this->UpdateFormField('Grundriss', 'image', $this->grundrissBild($r['werte'], 0, 'heute', self::PLAN_FORM));
        $this->UpdateFormField('Himmel', 'image', $this->himmelBild($r['werte'], 0, 'heute'));
        $this->UpdateFormField('Vorschau', 'caption', $this->vorschauText($r['werte'], 0, 'heute'));
        return $r['text'];
    }

    /**
     * Umriss, Fassaden und Horizont am aktuellen Standort abrufen und die abgeleiteten Werte merken.
     * Rückgabe: ['ok' => bool, 'text' => Meldung, 'werte' => Zeilen für eine Fassadenliste]
     */
    /** Hintergrund (Timer nach dem Anlegen): Haus erkennen und merken; der Assistent zeigt die Fassaden dann sofort. */
    public function HausImHintergrund(): void
    {
        $this->SetTimerInterval('Erkennen', 0);
        $this->WriteAttributeInteger('ErkennenVersucht', $this->now());
        // Overpass braucht teils über eine Minute. Symcons PHP kennt set_time_limit nicht: ohne Prüfung bricht der Aufruf
        // mit „Call to undefined function“ ab (@ unterdrückt das nicht) – der Hintergrund lief seit 0.13.2 nie durch.
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
        $altUmkreis = (float)((json_decode($this->ReadAttributeString('Haus'), true) ?: [])['umkreis'] ?? 0) < VSCHGeo::UMKREIS_M;
        if ($this->fassadenAusHaus() === []) {
            if ($this->listeWerte($this->ReadPropertyString('Fassaden')) === []) {
                $this->hausErkennen();
            }
        } elseif ($altUmkreis) {
            $this->hausErkennen(); // vor 0.13.3 erkannt (kleinerer Umkreis): Umgebung für den breiten Lageplan nachladen; die Fassadenliste bleibt
        } else {
            // Haus schon da (schnell beim Öffnen des Assistenten erkannt): nur die Straßen für den Lageplan nachholen
            $haus = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
            $pos = $this->koordinaten();
            if ($pos !== null && !array_key_exists('strassen', $haus)) {
                $s = VSCHGeo::strassen($pos[0], $pos[1], function (string $url, array $kopf = [], ?string $post = null) {
                    return $this->abruf($url, $kopf, $post);
                });
                if ($s !== null) {
                    $haus['strassen'] = $s;
                    $this->WriteAttributeString('Haus', json_encode($haus));
                }
            }
        }
        // Dienst ausgelastet: in 15 Minuten noch einmal (höchstens einen Tag lang)
        $versuche = $this->erkennenOffen() ? $this->ReadAttributeInteger('ErkennenVersuche') + 1 : 0;
        $this->WriteAttributeInteger('ErkennenVersuche', $versuche);
        if ($versuche > 0 && $versuche < 96 && $this->koordinaten() !== null) {
            $this->SetTimerInterval('Erkennen', self::ERKENNEN_PAUSE * 1000);
        }
    }

    /** Noch etwas zu erkennen? Kein Haus (und keine Fassaden eingetragen) oder Straßen fehlen noch. */
    private function erkennenOffen(): bool
    {
        if ($this->fassadenAusHaus() === []) {
            return $this->listeWerte($this->ReadPropertyString('Fassaden')) === [];
        }
        $haus = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        return !array_key_exists('strassen', $haus) || (float)($haus['umkreis'] ?? 0) < VSCHGeo::UMKREIS_M;
    }

    /** Fassaden aus dem zuletzt erkannten Haus (Attribut), in der Form der Fassadenliste. */
    private function fassadenAusHaus(): array
    {
        $haus = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        $werte = [];
        foreach ((array)($haus['fassaden'] ?? []) as $i => $f) {
            $werte[] = ['Kennung' => VSCHGrafik::kennung($i), 'Name' => $this->richtungName((float)$f['az']), 'Azimut' => $f['az'], 'Aktiv' => true];
        }
        return $werte;
    }

    /**
     * $mitStrassen = false: schneller (der Assistent wartet), die Straßen holt danach der Hintergrund nach.
     * $budget (s): Zeitbudget für alle Abrufe; reicht es nicht (OpenStreetMap ist oft langsam), übernimmt der Hintergrund
     * – Rückgabe dann 'hintergrund' => true.
     */
    private function hausErkennen(bool $mitStrassen = true, ?float $budget = null): array
    {
        if ($budget !== null) {
            $this->abrufBis = microtime(true) + $budget;
            try {
                $r = $this->hausErkennen($mitStrassen);
            } finally {
                $zuKnapp = microtime(true) >= $this->abrufBis - 1;
                $this->abrufBis = null;
            }
            if (!$r['ok'] && $zuKnapp) {
                $this->SetTimerInterval('Erkennen', 2000);
                return ['ok' => false, 'werte' => [], 'hintergrund' => true,
                    'text' => $this->t('The map service is slow – the house is being detected in the background. Click "Next" in a minute.')];
            }
            return $r;
        }
        $pos = $this->koordinaten();
        if ($pos === null) {
            return ['ok' => false, 'werte' => [], 'text' => $this->t('No location: please set the location in the Location instance or choose one here.')];
        }
        $haus = VSCHGeo::erkennen($pos[0], $pos[1], function (string $url, array $kopf = [], ?string $post = null) {
            return $this->abruf($url, $kopf, $post);
        });
        $hor = VSCHHorizont::pvgis($pos[0], $pos[1], function (string $url, array $kopf = []) {
            return $this->abruf($url, $kopf);
        });
        if ($hor['ok']) {
            $this->WriteAttributeString('Horizont', json_encode(['punkte' => $hor['punkte'], 'quelle' => 'PVGIS © European Union', 'ts' => $this->now()]));
        }
        if (!$haus['ok']) {
            return ['ok' => false, 'werte' => [], 'text' => $this->t('No house found: %s', $haus['meldung']) . ' ' . $this->t('You can enter the facades by hand in the list.')];
        }
        // Straßen für den Lageplan (OpenStreetMap); fehlt der Dienst, bleibt der Plan ohne Straßen
        $strassen = $mitStrassen ? VSCHGeo::strassen($pos[0], $pos[1], function (string $url, array $kopf = [], ?string $post = null) {
            return $this->abruf($url, $kopf, $post);
        }) : null;
        $this->WriteAttributeString('Haus', json_encode(array_filter([
            'eigen' => $haus['eigen'], 'eigenInfo' => $haus['eigenInfo'] ?? null, 'flurstueck' => $haus['flurstueck'] ?? null,
            'nachbarn' => $haus['nachbarn'], 'nachbarInfo' => $haus['nachbarInfo'] ?? [], 'strassen' => $strassen,
            'quelle' => $haus['quelle'], 'lizenz' => $haus['lizenz'],
            'land' => $haus['land'], 'ts' => $this->now(), 'fassaden' => $haus['fassaden'], 'lat' => $pos[0], 'lon' => $pos[1], 'umkreis' => VSCHGeo::UMKREIS_M,
        ], fn($v) => $v !== null)));
        if ($strassen === null) {
            // Straßen fehlen noch (gar nicht abgefragt oder Dienst ausgelastet): der Hintergrund holt sie nach
            $this->SetTimerInterval('Erkennen', $mitStrassen ? self::ERKENNEN_PAUSE * 1000 : 2000);
        }
        $werte = $this->fassadenAusHaus();
        return ['ok' => true, 'werte' => $werte, 'text' => $this->t('%d facades found. Please check them in the list and confirm with "Apply changes".', count($werte))];
    }

    /** Vorschau neu zeichnen (Fassade/Tag gewählt oder Liste geändert). */
    public function UIVorschau(string $fassadenJson, int $auswahl, string $tag, bool $gebaeude = true): void
    {
        $werte = $this->listeWerte($fassadenJson);
        if ($werte === []) {
            $werte = $this->listeWerte($this->ReadPropertyString('Fassaden'));
        }
        $this->UpdateFormField('Grundriss', 'image', $this->grundrissBild($werte, $auswahl, $tag, self::PLAN_FORM));
        $this->UpdateFormField('Himmel', 'image', $this->himmelBild($werte, $auswahl, $tag, $gebaeude));
        $this->UpdateFormField('Vorschau', 'caption', $this->vorschauText($werte, $auswahl, $tag, $gebaeude));
    }

    /**
     * „Automatisch erkennen“: Behänge je Instanz (Typ, Position, Lamelle samt Richtung, Fensterkontakt) in die Geräteliste,
     * leere Sensorfelder (Wind, Regen, Helligkeit, Temperatur) füllen. Nur ins offene Formular, nichts wird überschrieben.
     * Die Fassade bleibt die einzige Angabe des Nutzers.
     */
    public function UIAutomatik(string $geraeteJson, int $wind, int $regen, int $hell, int $temp, int $sperre = 0, int $wp = 0, string $notfallJson = '[]'): string
    {
        $inst = $this->momentaufnahme();
        $geraete = $this->listeWerte($geraeteJson);
        $vergeben = array_map(fn($g) => (int)($g['Position'] ?? 0), $geraete);
        // bestehende Zeilen nur ergänzen, wo etwas fehlt
        $kontakte = VSCHErkennung::kontakte($inst);
        $raum = VSCHErkennung::raumSensoren($inst);
        $ergaenzt = 0;
        foreach ($geraete as &$g) {
            $p = (int)($g['Position'] ?? 0);
            if ($p > 0 && IPS_VariableExists($p)) {
                $text = ($inst[IPS_GetParent($p)]['name'] ?? (string)($g['Name'] ?? '')) . ' ' . ($inst[IPS_GetParent($p)]['ort'] ?? '');
                foreach (['RaumTemp' => 'temp', 'RaumHell' => 'hell'] as $sp => $art) {
                    if ((int)($g[$sp] ?? 0) === 0) {
                        $g[$sp] = VSCHErkennung::raumSensorFuer($text, $raum, $art);
                    }
                }
            }
            if ($p > 0 && IPS_VariableExists($p) && (int)($g['Kontakt'] ?? 0) === 0 && (int)($g['Kontakt2'] ?? 0) === 0
                && (int)($g['Kontakt3'] ?? 0) === 0 && (int)($g['Kontakt4'] ?? 0) === 0) {
                $i = IPS_GetParent($p);
                $k = VSCHErkennung::kontakteFuer(($inst[$i]['name'] ?? (string)($g['Name'] ?? '')) . ' ' . ($inst[$i]['ort'] ?? ''), $kontakte);
                if ($k !== []) {
                    $g['Kontakt'] = $k[0];
                    $g['Kontakt2'] = $k[1] ?? 0;
                    $g['Kontakt3'] = $k[2] ?? 0;
                    $g['Kontakt4'] = $k[3] ?? 0;
                    $ergaenzt++;
                }
            }
        }
        unset($g);
        $neu = VSCHErkennung::geraete($inst, $vergeben);
        $fassaden = $this->listeWerte($this->ReadPropertyString('Fassaden'));
        foreach ($neu as &$n) {
            $n['Fassade'] = VSCHErkennung::fassadeZuAzimut($n['AzHinweis'], $fassaden);
            unset($n['AzHinweis']);
        }
        unset($n);
        $mitKontakt = count(array_filter($neu, fn($g) => $g['Kontakt'] > 0));
        $this->UpdateFormField('Geraete', 'values', json_encode(array_merge($geraete, $neu)));

        $sens = VSCHErkennung::sensoren($inst, $this->warnHubWetterstation());
        $gesetzt = [];
        foreach (['WindID' => $wind, 'RegenID' => $regen, 'SperreID' => $sperre, 'HelligkeitID' => $hell, 'TemperaturID' => $temp] as $feld => $jetzt) {
            if ($jetzt === 0 && $sens[$feld] > 0) {
                $this->UpdateFormField($feld, 'value', $sens[$feld]);
                $this->UpdateFormField($feld . 'Verbindung', 'caption', $this->verbindungsText($feld, $sens[$feld], ['hinweise' => []]));
                $gesetzt[] = $this->sensorName($feld) . ': ' . $this->name($sens[$feld]);
            }
        }
        if ($wp === 0 && ($w = $this->wpErkennen()) > 0) {
            $this->UpdateFormField('WPModusID', 'value', $w);
            $gesetzt[] = $this->t('Heat pump') . ': ' . $this->name($w);
        }
        if ($this->listeWerte($notfallJson) === []) {
            $melder = VSCHErkennung::rauchmelder($inst);
            if ($melder !== []) {
                $this->UpdateFormField('Notfall', 'values', json_encode(array_map(fn($m) => ['Melder' => $m], $melder)));
                $gesetzt[] = $this->t('%d smoke detectors', count($melder));
            }
        }
        $zeilen = [$this->t('%d devices detected (%d with window contact).', count($neu), $mitKontakt + $ergaenzt)];
        if ($neu !== []) {
            $zeilen[] = $this->t('Please choose the facade for each device in the list.');
        }
        $zeilen[] = $gesetzt === [] ? $this->t('No further sensors assigned.') : $this->t('Sensors: %s', implode(' · ', $gesetzt));
        foreach ($sens['hinweise'] as $feld => $h) {
            $zeilen[] = $this->sensorName($feld) . ': ' . ($h === 'warnhub' ? $this->t('already evaluated by WarnHub') : $this->t('several candidates, please choose'));
        }
        $zeilen[] = $this->t('Confirm with "Apply changes".');
        return implode("\n", $zeilen);
    }

    /** Kandidaten für leere Sensorfelder (nur berechnet, wenn eines leer ist). */
    private function sensorVorschlag(): array
    {
        foreach (['WindID', 'RegenID', 'SperreID', 'HelligkeitID', 'TemperaturID'] as $f) {
            if ($this->ReadPropertyInteger($f) === 0) {
                return VSCHErkennung::sensoren($this->momentaufnahme(), $this->warnHubWetterstation());
            }
        }
        return ['hinweise' => []];
    }

    /**
     * Sichtbarer Nachweis der Verbindung unter einem Sensorfeld:
     * „✓ Wetterstation / Außentemperatur: 3,1 °C · vor 1 min“ oder „🔍 Gefunden: …“ oder „– nicht verbunden“.
     */
    private function verbindungsText(string $feld, int $id, array $vorschlag): string
    {
        if ($id > 0) {
            if (!IPS_VariableExists($id)) {
                return '⚠️ ' . $this->t('Variable #%d no longer exists.', $id);
            }
            $wm2 = '';
            if ($feld === 'HelligkeitID' && strpos(mb_strtolower($this->einheit($id)), 'w/m') === false) {
                $wm2 = ' ≈ ' . (int)round((float)$this->wm2($id)) . ' W/m²'; // was das Modul daraus macht
            }
            return '✓ ' . $this->name($id) . ': ' . $this->wertText($id) . $wm2;
        }
        $k = (int)($vorschlag[$feld] ?? 0);
        if ($k > 0 && IPS_VariableExists($k)) {
            return '🔍 ' . $this->t('Found: %s (%s) – "Detect devices and sensors" enters it.', $this->name($k), $this->wertText($k));
        }
        if (($vorschlag['hinweise'][$feld] ?? '') === 'warnhub') {
            return 'ℹ️ ' . $this->t('Evaluated by WarnHub (weather station).');
        }
        return '– ' . $this->t('not connected');
    }

    /** „3,1 °C · vor 2 min“ */
    private function wertText(int $id): string
    {
        $wert = @GetValueFormatted($id);
        $alter = max(0, $this->now() - (int)(IPS_GetVariable($id)['VariableUpdated'] ?? 0));
        $wann = $alter < 3600 ? $this->t('%d min ago', intdiv($alter, 60)) : ($alter < 172800 ? $this->t('%d h ago', intdiv($alter, 3600)) : $this->t('%d days ago', intdiv($alter, 86400)));
        return $wert . ' · ' . $wann;
    }

    private function sensorName(string $feld): string
    {
        switch ($feld) {
            case 'WindID':
                return $this->t('Wind');
            case 'RegenID':
                return $this->t('Rain');
            case 'HelligkeitID':
                return $this->t('Brightness');
            case 'SperreID':
                return $this->t('Lock');
            default:
                return $this->t('Temperature');
        }
    }

    /** Momentaufnahme aller Instanzen mit ihren Variablen (Grundlage der Erkennung). */
    private function momentaufnahme(): array
    {
        // Ordner, in denen Links auf ein Objekt liegen (für die Ausrichtung aus dem Objektbaum)
        $linkOrdner = [];
        foreach (IPS_GetLinkList() as $l) {
            $ziel = (int)(IPS_GetLink($l)['TargetID'] ?? 0);
            $linkOrdner[$ziel][] = $this->ordnerText(IPS_GetParent($l));
        }
        $out = [];
        foreach (IPS_GetInstanceList() as $i) {
            if ($i === $this->InstanceID) {
                continue;
            }
            $vars = [];
            foreach (IPS_GetChildrenIDs($i) as $c) {
                if (IPS_VariableExists($c)) {
                    $v = IPS_GetVariable($c);
                    $d = $this->darstellung($c);
                    $vars[] = [$c, IPS_GetName($c), IPS_GetObject($c)['ObjectIdent'], $v['VariableType'], $this->profil($c), HasAction($c), $d[0], $d[1], $d[2], $d[3]];
                }
            }
            if ($vars !== []) {
                $p = IPS_GetParent($i);
                $mi = IPS_GetInstance($i)['ModuleInfo'];
                $kontext = [(string)(IPS_GetObject($i)['ObjectInfo'] ?? ''), $this->ordnerText($p)];
                foreach ($vars as $v) {
                    $kontext[] = (string)(IPS_GetObject($v[0])['ObjectInfo'] ?? '');
                    foreach ($linkOrdner[$v[0]] ?? [] as $t) {
                        $kontext[] = $t;
                    }
                }
                foreach ($linkOrdner[$i] ?? [] as $t) {
                    $kontext[] = $t;
                }
                $out[$i] = ['name' => IPS_GetName($i), 'ort' => $p > 0 ? IPS_GetName($p) : '', 'modul' => $mi['ModuleID'], 'modulName' => (string)($mi['ModuleName'] ?? ''),
                    'vars' => $vars, 'kontext' => array_values(array_filter($kontext, fn($t) => $t !== ''))];
            }
        }
        return $out;
    }

    /** Namen eines Ordners und seiner zwei übergeordneten Ordner („Fassade Süd / EG / Zuhause“). */
    private function ordnerText(int $id): string
    {
        $teile = [];
        for ($n = 0; $id > 0 && $n < 3; $n++) {
            $teile[] = IPS_GetName($id);
            $id = IPS_GetParent($id);
        }
        return implode(' / ', $teile);
    }

    /** Felder, die überflüssig sind, wenn WarnHub die Wetterstation auswertet (Formular bzw. Assistent). */
    private const WETTER_FELDER = ['WindID', 'WindIDVerbindung', 'WindIDHint', 'WindSchwellen', 'WindMarkiseHint', 'RegenID', 'RegenIDVerbindung', 'RegenIDHint',
        'NetzWetter', 'NetzWetterHint', 'MarkiseOhneWetter', 'MarkiseOhneWetterHint'];
    private const WETTER_FELDER_ASSISTENT = ['WWind', 'WWindInfo', 'WRegen', 'WRegenInfo', 'WSperre', 'WSperreInfo', 'WNetzWetter', 'WMarkiseOhne'];

    /**
     * Wertet WarnHub eine Wetterstation aus und ist „WarnHub nutzen“ an? Dann kommt der Wetterschutz von dort –
     * keine Doppelauswertung (Dietmar 24.11.), die eigenen Wind-/Regenfelder werden ausgeblendet.
     */
    private function warnHubDecktStation(?bool $nutzen = null): bool
    {
        if (!($nutzen ?? $this->ReadPropertyBoolean('WarnHubNutzen')) || !function_exists('WHUB_GetActiveWarnings')) {
            return false;
        }
        $st = (int)($this->warnHubWetterstation()['instanz'] ?? 0);
        return $st > 0 && IPS_InstanceExists($st);
    }

    /** „🔗 Der Wetterschutz kommt von WarnHub: Wetterstation „…“ (Wind, Regen) und amtliche Warnungen. …“ */
    private function warnHubDecktText(): string
    {
        $st = (int)($this->warnHubWetterstation()['instanz'] ?? 0);
        $name = $st > 0 && IPS_InstanceExists($st) ? IPS_GetName($st) : '—';
        return '🔗 ' . $this->t('Weather protection comes from WarnHub: weather station "%s" (wind, rain) and official warnings. Nothing to enter here – the wind limits are set in WarnHub.', $name);
    }

    /** „WarnHub nutzen“ umgeschaltet: überflüssige Felder aus- bzw. wieder einblenden. */
    public function UIWetterSicht(bool $nutzen, bool $assistent): void
    {
        $deckt = $this->warnHubDecktStation($nutzen);
        foreach ($assistent ? self::WETTER_FELDER_ASSISTENT : self::WETTER_FELDER as $f) {
            $this->UpdateFormField($f, 'visible', !$deckt);
        }
        $this->UpdateFormField($assistent ? 'WWarnHubDeckt' : 'WarnHubDeckt', 'visible', $deckt);
    }

    /** Was WarnHub schon an Wetterstation auswertet (dann ordnet die Verschattung Wind/Regen nicht doppelt zu). */
    private function warnHubWetterstation(): array
    {
        $wh = IPS_GetInstanceListByModuleID(self::WARNHUB_GUID);
        if ($wh === []) {
            return [];
        }
        $lies = function (string $p) use ($wh) {
            try {
                return (int)@IPS_GetProperty($wh[0], $p);
            } catch (Throwable $e) {
                return 0;
            }
        };
        return ['instanz' => $lies('WetterstationInstanceID'), 'vars' => array_values(array_filter([$lies('WetterstationWindVariableID'), $lies('WetterstationRegenVariableID')]))];
    }

    /** Probefahrt: alle Geräte einer Fassade auf Beschattung bzw. zurück. Zeigt so, ob die Richtung stimmt. */
    public function UIProbefahrt(string $fassade, bool $beschatten): string
    {
        $n = 0;
        foreach ($this->geraete() as $g) {
            if ($g['Fassade'] !== $fassade) {
                continue;
            }
            $z = [];
            $this->ausfuehren($g, $beschatten ? 'beschatten' : 'offen', $beschatten && $g['Lamelle'] > 0 ? 45.0 : null, $z, $this->now());
            $n++;
        }
        if ($n === 1) {
            return $this->t('1 device of facade %s is moving. If it moves the wrong way, change its "0 %% means" column.', $fassade);
        }
        return $n === 0
            ? $this->t('Facade %s has no saved devices yet (apply changes first).', $fassade)
            : $this->t('%d devices of facade %s are moving. If one moves the wrong way, change its "0 %% means" column.', $n, $fassade);
    }

    public function AckPurposeIntro(): void
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
    }

    /** „Verstanden“ im Neu-Panel: merkt die installierte Version (ohne Suffix). */
    public function AckNews(): void
    {
        $lib = @IPS_GetLibrary(self::LIBRARY_GUID);
        $this->WriteAttributeString('SeenNews', (string)preg_replace('/-.*$/', '', is_array($lib) ? (string)($lib['Version'] ?? '') : ''));
        $this->UpdateFormField('NewsPanel', 'visible', false);
    }

    public function AckForumHint(): void
    {
        $this->WriteAttributeBoolean('ForumHintGone', true);
        $this->UpdateFormField('ForumHintPanel', 'visible', false);
    }

    /** VSCH_ResetFormLayout($id): string — Aufbau im offenen Formular auf Standard (gilt nach „Übernehmen“). */
    public function ResetFormLayout(): string
    {
        $rows = [];
        $i = 0;
        foreach (self::LAYOUT_KEYS as $k => $bereich) {
            $rows[] = ['Key' => $k, 'Panel' => $this->layoutName($k), 'Opened' => false, 'Closed' => false, 'Hidden' => false, 'Pos' => ++$i];
        }
        $this->UpdateFormField('FormLayout', 'values', json_encode($rows, JSON_UNESCAPED_UNICODE));
        return $this->t('ℹ️ All areas visible again and in default order. Click "Apply changes" below to save.');
    }

    /** Zustand aller Geräte als JSON (für Skripte, Kachel, Fehlersuche). */
    /**
     * Lesender Vertrag „shading“ (1.1, additiv zu 1.0 = nur devices): Lage, Sonnenwärme jetzt/heute und die Erwartung
     * der nächsten 6 Stunden. Konsument HeishaMon (Raumführung): reagiert nur bei mode = heat und basis = forecast,
     * ts älter als ~30 min gilt als veraltet. Nie schreibend.
     */
    public function GetState(): string
    {
        $z = $this->zustand();
        $w = (array)($z['_waerme'] ?? []);
        $heute = ($w['tag'] ?? '') === date('Y-m-d', $this->now());
        $out = [];
        foreach ($this->geraete() as $g) {
            $s = (array)($z[$g['key']] ?? []);
            $out[] = ['name' => $g['Name'], 'facade' => $g['Fassade'], 'type' => $g['Typ'], 'positionID' => $g['Position'],
                // shading: die Verschattung hält diesen Behang gerade wirklich gegen die Sonne – nur mit eingeschalteter Automatik
                // (gesamt und je Behang) und ohne Handbedienung; Abnehmer (Automat) überlassen ihr dann das Öffnen
                'shading' => (bool)($s['soll'] ?? false) && (bool)$this->GetValue('Automatik') && $this->geraetAktiv($g) && ($s['hand'] ?? null) === null,
                'manual' => ($s['hand'] ?? null) !== null, 'reason' => (string)($s['grund'] ?? ''),
                'gainNowW' => $heute && isset($w['jetzt']) ? (int)round((float)($w['jeJetzt'][$g['key']] ?? 0)) : null,
                'gainTodayWh' => $heute ? (int)round((float)($w['je'][$g['key']] ?? 0)) : null,
                'fault' => isset($s['stoerung']['text']) ? (string)$s['stoerung']['text'] : null,
                'movesToday' => ($s['fahrten']['tag'] ?? '') === date('Y-m-d', $this->now()) ? (int)$s['fahrten']['heute'] : 0, 'movesTotal' => (int)($s['fahrten']['gesamt'] ?? 0)];
        }
        $lagen = array_count_values(array_filter(array_map('strval', (array)($z['_klima'] ?? []))));
        arsort($lagen);
        $mode = ['heizen' => 'heat', 'kuehlen' => 'cool', 'neutral' => 'neutral'][(string)(array_key_first($lagen) ?? '')] ?? 'neutral';
        $erw = $this->erwartung($this->now());
        return json_encode([
            'contractType' => 'shading', 'contractVersion' => self::VERTRAG, 'version' => self::VERTRAG,
            'ts' => (int)($w['ts'] ?? 0), 'mode' => $mode,
            'gainNowW' => $heute && isset($w['jetzt']) ? (int)$w['jetzt'] : null,
            'gainTodayWh' => $heute ? (int)round((float)$w['rein']) : null,
            'blockedTodayWh' => $heute ? (int)round((float)$w['ab']) : null,
            'basis' => $erw['basis'], 'gainNextHoursWh' => $erw['stunden'],
            'heating' => [1 => 'radiator', 2 => 'floor', 3 => 'mixed'][$this->ReadPropertyInteger('Heizung')] ?? 'unknown',
            'absent' => $this->abwesend(),
            'devices' => $out,
        ]);
    }

    /**
     * Lesender Vertrag „house“ 1.0: das zuletzt erkannte eigene Haus. Nur Werte, die schon im Attribut stehen – kein Abruf,
     * nie schreibend. Koordinaten lokal in Metern um lat/lon (x = Ost, y = Nord). Fassaden: azimuth = Außennormale,
     * 0 = Nord im Uhrzeigersinn; pvAzimuth dieselbe Richtung in PV-Zählweise (0 = Süd, Ost negativ, West positiv).
     * building/parcel sind null, wenn die Quelle nichts liefert oder das Haus vor 0.19.0 erkannt wurde.
     */
    public function GetHouse(): string
    {
        $h = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        $kopf = ['contractType' => 'house', 'contractVersion' => self::HAUS_VERTRAG, 'version' => self::HAUS_VERTRAG];
        if (!isset($h['fassaden'])) {
            return json_encode($kopf + ['ok' => false, 'ts' => 0]);
        }
        $fp = array_map(fn($p) => [(float)$p[0], (float)$p[1]], (array)($h['eigen'] ?? []));
        $e = (array)($h['eigenInfo'] ?? []);
        $f = $h['flurstueck'] ?? null;
        $pv = function (float $az): float {
            $a = fmod($az - 180.0 + 540.0, 360.0) - 180.0; // −180…180, 0 = Süd
            return round($a <= -180.0 ? 180.0 : $a, 1);
        };
        return json_encode($kopf + [
            'ok' => true, 'ts' => (int)($h['ts'] ?? 0), 'lat' => (float)($h['lat'] ?? 0), 'lon' => (float)($h['lon'] ?? 0),
            'country' => (string)($h['land'] ?? ''), 'source' => (string)($h['quelle'] ?? ''), 'license' => (string)($h['lizenz'] ?? ''),
            'footprint' => $fp,
            'centroid' => count($fp) >= 3 ? array_map(fn($v) => round($v, 2), VSCHGeo::schwerpunkt($fp)) : null,
            'areaM2' => count($fp) >= 4 ? round(abs(VSCHGeo::flaeche($fp)), 1) : null,
            'building' => $e === [] ? null : [
                'function' => ($e['art'] ?? '') !== '' && !ctype_digit((string)$e['art']) ? (string)$e['art'] : null,
                'functionKey' => ($e['artId'] ?? '') !== '' ? (string)$e['artId'] : (ctype_digit((string)($e['art'] ?? '')) ? (string)$e['art'] : null),
                'hasAddress' => !empty($e['adresse']),
                'class' => ['wohn' => 'main', 'neben' => 'outbuilding'][$e['klasse'] ?? ''] ?? null,
                'storeys' => isset($e['stockwerke']) ? (int)$e['stockwerke'] : null,
                'heightM' => isset($e['hoehe']) ? (float)$e['hoehe'] : null,
                'roofShape' => ($e['dach'] ?? '') !== '' ? (string)$e['dach'] : null,
                'roofOrientation' => ($e['first'] ?? '') !== '' ? (string)$e['first'] : null,
                'chosenBy' => ['punkt' => 'point', 'flurstueck' => 'parcel', 'naechstes' => 'nearest', 'wohnhaus' => 'mainBuilding'][$e['wahl'] ?? ''] ?? null,
            ],
            'parcel' => is_array($f) ? ['id' => (string)($f['kz'] ?? ''), 'number' => (string)($f['nr'] ?? ''),
                'polygon' => array_map(fn($p) => [(float)$p[0], (float)$p[1]], (array)($f['p'] ?? []))] : null,
            'facades' => array_map(fn($x) => ['azimuth' => round((float)$x['az'], 1), 'pvAzimuth' => $pv((float)$x['az']), 'lengthM' => round((float)$x['len'], 1)],
                (array)$h['fassaden']),
            'neighbours' => count((array)($h['nachbarn'] ?? [])),
        ]);
    }

    /**
     * Erwartete Sonnenwärme der nächsten 6 Stunden (Wh je Stunde ab jetzt), mit den Behängen, wie sie gerade stehen.
     * basis „forecast“: Wolken aus der PV-Prognose (PVF_GetForecast ÷ PV bei klarem Himmel aus PVF_GetGenerators);
     * sonst „clearSky“: nur Sonnenstand. Viertelstündlich gerechnet.
     */
    private function erwartung(int $now): array
    {
        $pos = $this->koordinaten();
        if ($pos === null) {
            return ['basis' => 'clearSky', 'stunden' => array_fill(0, 6, 0)];
        }
        $pv = $this->pvPrognose($now);
        $fassaden = $this->fassadenMap();
        $horizont = $this->horizontPunkte();
        $gWert = $this->ReadPropertyFloat('GWert');
        $behaenge = [];
        foreach ($this->geraete() as $g) {
            $f = $fassaden[$g['Fassade']] ?? null;
            if ($f === null || $g['Position'] <= 0 || !IPS_VariableExists($g['Position']) || !VSCHLogik::zaehltFlaeche($g['Typ'], $g['Flaeche'])) {
                continue;
            }
            [$zu, $lam] = $this->istStellung($g);
            $faz = (float)($f['Azimut'] ?? 180);
            $behaenge[] = ['az' => $faz, 'hind' => $this->hindernisPunkte($faz), 'flaeche' => $g['Flaeche'], 'fc' => VSCHLogik::abminderung($g['Typ'], $zu, $lam)];
        }
        $stunden = [];
        for ($h = 0; $h < 6; $h++) {
            $wh = 0.0;
            for ($q = 0; $q < 4; $q++) {
                $t = $now + $h * 3600 + $q * 900 + 450;
                $sonne = VSCHSonne::stand($pos[0], $pos[1], $t);
                if ($sonne['alt'] <= 0 || $behaenge === []) {
                    continue;
                }
                $k = $pv === null ? 1.0 : VSCHLogik::klarheit($this->pvWert($pv, $t), VSCHLogik::pvKlar($pv['gen'], $pv['pr'], $sonne['alt'], $sonne['az']));
                $ghi = $k * VSCHLogik::klarHimmel($sonne['alt']);
                $gel = VSCHHorizont::hoehe($horizont, $sonne['az']);
                foreach ($behaenge as $b) {
                    $an = VSCHLogik::sonneAufFassade($sonne['az'], $sonne['alt'], $b['az'], max($gel, VSCHHorizont::hoehe($b['hind'], $sonne['az'])), false);
                    $i = VSCHLogik::fassadeEinstrahlung($ghi, $sonne['alt'], $sonne['az'], $b['az'], $an);
                    $wh += VSCHLogik::sonnenwaerme($i, $b['flaeche'], $gWert, $b['fc'])['rein'] * 0.25;
                }
            }
            $stunden[] = (int)round($wh);
        }
        return ['basis' => $pv !== null ? 'forecast' : 'clearSky', 'stunden' => $stunden];
    }

    /**
     * PV-Prognose des Verbunds (Modul PVPrognose), falls vorhanden, frisch (≤ 6 h) und ohne eingerechnete Modulbedeckung (Schnee
     * sähe aus wie Wolken). Rückgabe ['gen', 'pr', 'tage' => ['Y-m-d' => [Raster-min, mean[]]]] oder null.
     */
    private function pvPrognose(int $now): ?array
    {
        if (!function_exists('PVF_GetForecast') || !function_exists('PVF_GetGenerators')) {
            return null;
        }
        foreach (IPS_GetInstanceListByModuleID(self::PVF_MODUL) as $id) {
            try {
                $gen = PVF_GetGenerators($id);
                if ((float)($gen['totalKwp'] ?? 0) <= 0) {
                    continue;
                }
                $tage = [];
                foreach ([0, 1] as $off) {
                    $fc = PVF_GetForecast($id, $off);
                    if (!is_array($fc) || ($fc['contractType'] ?? 'forecast') !== 'forecast' || (int)($fc['slots'] ?? 0) <= 0
                        || $now - (int)($fc['generated'] ?? 0) > 6 * 3600 || (bool)($fc['moduleCover']['applied'] ?? false)) {
                        if ($off === 0) {
                            continue 2;
                        }
                        break;
                    }
                    $tage[(string)$fc['date']] = [intdiv(1440, (int)$fc['slots']), array_values((array)($fc['mean'] ?? $fc['p50'] ?? []))];
                }
                return ['gen' => (array)($gen['generators'] ?? []), 'pr' => (float)($gen['pr'] ?? 0.85), 'tage' => $tage];
            } catch (\Throwable $e) {
                continue;
            }
        }
        return null;
    }

    /**
     * HeishaMon-Instanz, die die Sonnenwärme nutzen könnte, aber nicht nutzt (HEISHA_GetSolarAssist: available, nicht enabled, Schaltvariable da).
     * Nur lesend; geschaltet wird erst nach Klick (UIHeishaSonne). Rückgabe ['id', 'switch', 'name'] oder null.
     */
    private function heishaSonne(): ?array
    {
        if (!function_exists('HEISHA_GetSolarAssist')) {
            return null;
        }
        foreach (IPS_GetInstanceListByModuleID(self::HEISHA_MODUL) as $id) {
            try {
                $s = HEISHA_GetSolarAssist($id);
            } catch (\Throwable $e) {
                continue;
            }
            $sw = (int)($s['switchID'] ?? 0);
            if (($s['available'] ?? false) && !($s['enabled'] ?? false) && $sw > 0 && IPS_VariableExists($sw)) {
                return ['id' => $id, 'switch' => $sw, 'name' => IPS_GetName($id)];
            }
        }
        return null;
    }

    /** Nach Klick: Sonnenwärme in HeishaMon einschalten – über dessen Schaltvariable, nie über eine Eigenschaft. */
    public function UIHeishaSonne(): string
    {
        $h = $this->heishaSonne();
        if ($h === null) {
            return $this->t('Nothing to switch on.');
        }
        RequestAction($h['switch'], true);
        return $this->t('HeishaMon "%s" now uses the solar heat of the shading.', $h['name']);
    }

    /** PV-Prognose (W) zum Zeitpunkt $t: Slot nach Wanduhr; fehlt der Tag, 0. */
    private function pvWert(array $pv, int $t): float
    {
        $tag = $pv['tage'][date('Y-m-d', $t)] ?? null;
        if ($tag === null) {
            return 0.0;
        }
        $slot = intdiv((int)date('G', $t) * 60 + (int)date('i', $t), max(1, $tag[0]));
        return (float)($tag[1][$slot] ?? 0);
    }

    // =====================================================================
    //  Formular
    // =====================================================================

    public function GetConfigurationForm()
    {
        return VSCHText::forForm(function () {
            return json_encode($this->formular());
        });
    }

    private function formular(): array
    {
        $this->automatCache = null;
        $fassaden = $this->listeWerte($this->ReadPropertyString('Fassaden'));
        $optFassade = array_map(function ($f) {
            return ['caption' => $f['Kennung'] . ' · ' . $f['Name'], 'value' => $f['Kennung']];
        }, $fassaden);
        if ($optFassade === []) {
            $optFassade = [['caption' => '—', 'value' => '']];
        }
        // immer A–L anbieten (der Assistent kann Fassaden eintragen, die beim Öffnen des Formulars noch nicht gespeichert waren)
        $bekannt = array_column($fassaden, 'Name', 'Kennung');
        $optGeraetFassade = [['caption' => '— choose —', 'value' => '']];
        foreach (self::assistentKennungen() as $k) {
            $optGeraetFassade[] = ['caption' => isset($bekannt[$k]) ? $k . ' · ' . $bekannt[$k] : $k, 'value' => $k];
        }
        $optTyp = [
            ['caption' => $this->t('Roller shutter'), 'value' => 'rollladen'],
            ['caption' => $this->t('Venetian blind'), 'value' => 'raffstore'],
            ['caption' => $this->t('Awning'), 'value' => 'markise'],
        ];
        $pos = $this->koordinaten();
        $standortText = $pos === null
            ? $this->t('No location set. Set it in the Location instance (core instances) or choose one below.')
            : $this->t('Location: %s° N, %s° E (%s)', number_format($pos[0], 4, ',', ''), number_format($pos[1], 4, ',', ''),
                $this->eigenerStandort() ? $this->t('chosen here') : $this->t('from the Location instance'));
        $tage = [['caption' => $this->t('Today'), 'value' => 'heute'], ['caption' => $this->t('21 June'), 'value' => 'juni'], ['caption' => $this->t('21 December'), 'value' => 'dezember']];
        // Listen kommen im Skript als Symcon-Listenobjekt an: erst in ein Array kopieren (Muster aus Automat, live bewährt)
        // Live-Befund 24.11.: $Fassaden fehlt im Aktionsbereich, solange die Fassadenliste nicht geladen ist → gespeicherte Fassaden nehmen
        $vorschauAufruf = '$f = []; foreach (($Fassaden ?? []) as $x) { $f[] = $x; } VSCH_UIVorschau($id, json_encode($f), (int)$VorschauFassade, (string)$VorschauTag, (bool)($VorschauGebaeude ?? true));';

        $elements = [];
        if (!$this->ReadAttributeBoolean('PurposeIntroGone')) {
            $elements[] = ['type' => 'ExpansionPanel', 'name' => 'PurposeIntroPanel', 'expanded' => true, 'caption' => '👋  What is this module for?', 'items' => [
                ['type' => 'Label', 'caption' => 'Lowers roller shutters, venetian blinds and awnings when the sun shines on their facade, and raises them again afterwards. Venetian blind slats follow the sun.'],
                ['type' => 'Label', 'caption' => 'You do not enter angles: the module finds your house in official map data, shows its facades, and you only assign the devices.'],
                ['type' => 'Button', 'caption' => 'Got it – do not show again', 'onClick' => 'VSCH_AckPurposeIntro($id);'],
            ]];
        }
        $news = $this->newsBanner();
        if ($news !== null) {
            $elements[] = $news;
        }
        $lib = @IPS_GetLibrary(self::LIBRARY_GUID);
        $elements[] = ['type' => 'ExpansionPanel', 'caption' => '📖  Documentation & help', 'items' => [
            ['type' => 'Label', 'caption' => is_array($lib) && isset($lib['Version'])
                ? $this->t('ℹ️ NRG-Stack Verschattung version %s (build %s)', (string)$lib['Version'], (string)($lib['Build'] ?? '?'))
                : 'ℹ️ NRG-Stack Verschattung'],
            ['type' => 'Label', 'caption' => 'ℹ️ ' . $this->t('How the automatic works')],
            ['type' => 'Label', 'caption' => $this->regelnText()],
            ['type' => 'Label', 'caption' => 'Easiest way: the setup assistant guides you through location, house, devices, test run, weather protection and when to shade. You only choose the facade for each device.'],
            ['type' => 'Label', 'caption' => 'Manual operation has priority: if you move a device by hand, the module leaves it alone until the sun situation changes.'],
            ['type' => 'Label', 'caption' => 'The module only moves back what it has moved itself, and only in daylight. Closing at dusk stays with you or another automation.'],
            ['type' => 'Button', 'caption' => 'Open documentation', 'onClick' => 'echo "' . self::DOC_URL . '";', 'link' => true],
            ['type' => 'Button', 'caption' => '💬 Forum thread: questions, wishes, bugs', 'onClick' => "echo '" . self::FORUM_URL . "';", 'link' => true],
        ]];
        $elements[] = ['type' => 'Button', 'caption' => '🧭 Start setup assistant', 'onClick' => 'VSCH_UIAssistentOeffnen($id);'];
        $fach = [];

        // 1. Standort & Geodaten
        $fach['standort'] = ['type' => 'ExpansionPanel', 'caption' => '📍  Location & map data', 'expanded' => $fassaden === [], 'items' => [
            ['type' => 'Label', 'name' => 'StandortText', 'caption' => $standortText],
            ['type' => 'SelectLocation', 'name' => 'Standort', 'caption' => 'Own location (optional)'],
            ['type' => 'Label', 'name' => 'StandortHint', 'caption' => 'Leave empty to use the Location instance. Set it here if the house is not exactly at that point.'],
            ['type' => 'Button', 'caption' => '🏠 Detect house from map data', 'onClick' => 'echo VSCH_UIErkennen($id);'],
            ['type' => 'Label', 'name' => 'GeoStatus', 'caption' => $this->geoStatus() !== '' ? '🔗 ' . $this->geoStatus() : $this->t('Not detected yet.')],
            ['type' => 'Label', 'caption' => 'Privacy: only when you click, the coordinate goes to the map service of your federal state or country, to OpenStreetMap and to PVGIS (EU). Only derived values are stored: facade directions, neighbouring buildings and the horizon line.'],
            ['type' => 'Label', 'name' => 'Quellen', 'caption' => $this->quellenText()],
        ]];

        // 2. Mein Haus
        $fach['haus'] = ['type' => 'ExpansionPanel', 'caption' => '🏠  My house', 'expanded' => true, 'items' => [
            ['type' => 'Image', 'name' => 'Grundriss', 'image' => $this->grundrissBild($fassaden, 0, 'heute', self::PLAN_FORM), 'center' => true, 'width' => '100%'],
            ['type' => 'List', 'name' => 'Fassaden', 'caption' => 'Facades', 'rowCount' => max(6, count($fassaden)), 'add' => true, 'delete' => true,
                'columns' => [
                    ['caption' => 'Letter', 'name' => 'Kennung', 'width' => '70px', 'add' => '?', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Name', 'name' => 'Name', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Direction (°)', 'name' => 'Azimut', 'width' => '120px', 'add' => 180, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 359, 'digits' => 1]],
                    ['caption' => 'Active', 'name' => 'Aktiv', 'width' => '80px', 'add' => true, 'edit' => ['type' => 'CheckBox']],
                ]],
            ['type' => 'Label', 'name' => 'FassadenHint', 'caption' => 'Direction = view out of the window: 0° north, 90° east, 180° south, 270° west. Correct it if the detection is wrong, or add facades by hand.'],
            ['type' => 'List', 'name' => 'Geraete', 'caption' => 'Devices', 'rowCount' => max(10, count($this->geraete()) + 1), 'add' => true, 'delete' => true, 'sort' => ['column' => 'Fassade', 'direction' => 'ascending'],
                'columns' => [
                    ['caption' => 'Name', 'name' => 'Name', 'width' => '180px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Facade', 'name' => 'Fassade', 'width' => '130px', 'add' => '', 'edit' => ['type' => 'Select', 'options' => $optGeraetFassade]],
                    ['caption' => 'Type', 'name' => 'Typ', 'width' => '150px', 'add' => 'rollladen', 'edit' => ['type' => 'Select', 'options' => $optTyp]],
                    ['caption' => 'Position', 'name' => 'Position', 'width' => '200px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => '0 % means', 'name' => 'Richtung', 'width' => '150px', 'add' => 0, 'edit' => ['type' => 'Select', 'options' => [
                        ['caption' => 'automatic (profile)', 'value' => 0], ['caption' => 'open / retracted', 'value' => 1], ['caption' => 'closed / extended', 'value' => 2]]]],
                    ['caption' => 'Slats (optional)', 'name' => 'Lamelle', 'width' => '200px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Slats 0 % = closed', 'name' => 'LamelleUmgekehrt', 'width' => '150px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                    ['caption' => 'Window/door contact', 'name' => 'Kontakt', 'width' => '200px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Contact 2', 'name' => 'Kontakt2', 'width' => '180px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Contact 3', 'name' => 'Kontakt3', 'width' => '180px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Contact 4', 'name' => 'Kontakt4', 'width' => '180px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Shading position (%)', 'name' => 'Beschattung', 'width' => '160px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 100]],
                    ['caption' => 'Room temperature', 'name' => 'RaumTemp', 'width' => '200px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Room brightness', 'name' => 'RaumHell', 'width' => '200px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'Contact open', 'name' => 'BeiOffen', 'width' => '200px', 'add' => 0, 'edit' => ['type' => 'Select', 'options' => [
                        ['caption' => 'do not lower (door)', 'value' => 0], ['caption' => 'ventilation position (window)', 'value' => 2]]]],
                    ['caption' => 'Target brightness (lx)', 'name' => 'ZielLux', 'width' => '170px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 5000]],
                    ['caption' => 'Sun max. into room (cm)', 'name' => 'Tiefe', 'width' => '190px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 1000]],
                    ['caption' => 'Window height (cm)', 'name' => 'FensterHoehe', 'width' => '170px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 600]],
                    ['caption' => 'Sill height (cm)', 'name' => 'Bruestung', 'width' => '160px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 300]],
                    ['caption' => 'At night', 'name' => 'Nachts', 'width' => '230px', 'add' => 0, 'edit' => ['type' => 'Select', 'options' => [
                        ['caption' => 'nothing', 'value' => 0], ['caption' => 'winter: closed (keeps heat in)', 'value' => 1],
                        ['caption' => 'winter closed, summer open (cools)', 'value' => 2]]]],
                    ['caption' => 'Window area (m²)', 'name' => 'Flaeche', 'width' => '160px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => 50, 'digits' => 1]],
                ]],
            ['type' => 'Button', 'caption' => '🔍 Detect devices and sensors', 'onClick' => '$g = []; foreach ($Geraete as $x) { $g[] = $x; } $n = []; foreach (($Notfall ?? []) as $x) { $n[] = $x; } echo VSCH_UIAutomatik($id, json_encode($g), (int)$WindID, (int)$RegenID, (int)$HelligkeitID, (int)$TemperaturID, (int)$SperreID, (int)($WPModusID ?? 0), json_encode($n));'],
            ['type' => 'Label', 'name' => 'AutomatNachtsHint', 'visible' => ($konflikt = $this->automatKonflikte()) !== '', 'caption' => $konflikt],
            ['type' => 'Label', 'name' => 'AutomatikJeBehangHint', 'caption' => 'Take a single device out of the automatic: below in "Automatic per device", on the tile or with the variable "Automatic <name>".'],
            ['type' => 'Label', 'name' => 'KontaktHint', 'caption' => 'Up to four window/door contacts per device. Open: the device is not lowered (lockout protection) – every open contact counts as a door, because the name does not tell whether one can walk through. Handles that report "tilted" lower at most to the ventilation position. For real windows set the column "Contact open" to "ventilation position (window)".'],
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' %', 'name' => 'Lueftung', 'caption' => 'Ventilation position: lower at most to (%)', 'minimum' => 0, 'maximum' => 100, 'stepSize' => 5, 'width' => '600px'],
            ['type' => 'Label', 'name' => 'TiefeHint', 'caption' => 'Optional glare protection: with "Sun max. into room", window height and sill height the device goes down only as far as needed, so that the sun reaches at most that far into the room. Used when neither heating nor cooling is needed; when cooling, the device shades fully.'],
            ['type' => 'Label', 'name' => 'GeraeteHint', 'caption' => 'Any device with a position variable works (e.g. Z-Wave, Shelly, KNX, Homematic, EnOcean, Zigbee). Shading position 0 = default of the type (roller shutter 75 %, venetian blind and awning 100 %). Use the test run to check the direction.'],
        ]];

        // 4. Wetterschutz
        $vorschlag = $this->sensorVorschlag();
        $warnHub = function_exists('WHUB_GetActiveWarnings') && IPS_GetInstanceListByModuleID(self::WARNHUB_GUID) !== [];
        $deckt = $this->warnHubDecktStation();
        $sicht = !$deckt; // Felder, die WarnHub mit der Wetterstation überflüssig macht
        $fach['wetter'] = ['type' => 'ExpansionPanel', 'caption' => '🌬️  Weather protection', 'items' => [
            ['type' => 'Label', 'caption' => $this->wetterStatus($warnHub)],
            ['type' => 'Label', 'name' => 'WarnHubDeckt', 'visible' => $deckt, 'caption' => $this->warnHubDecktText()],
            ['type' => 'Label', 'caption' => 'Awnings and venetian blinds retract on wind and severe weather — this has priority over everything, also over manual operation. Roller shutters are not moved by wind.'],
            ['type' => 'SelectVariable', 'name' => 'WindID', 'caption' => 'Wind gust (own sensor)', 'visible' => $sicht],
            ['type' => 'Label', 'name' => 'WindIDVerbindung', 'visible' => $sicht, 'caption' => $this->verbindungsText('WindID', $this->ReadPropertyInteger('WindID'), $vorschlag)],
            ['type' => 'Label', 'name' => 'WindIDHint', 'visible' => $sicht, 'caption' => 'Wind speed or gust of your weather station or wind sensor. The unit (km/h, m/s, mph) is read from the profile.'],
            ['type' => 'RowLayout', 'name' => 'WindSchwellen', 'visible' => $sicht, 'items' => [
                ['type' => 'NumberSpinner', 'name' => 'WindMarkise', 'caption' => 'Awning: retract from', 'suffix' => 'km/h', 'minimum' => 0, 'maximum' => 150],
                ['type' => 'NumberSpinner', 'name' => 'WindRaffstore', 'caption' => 'Venetian blind: retract from', 'suffix' => 'km/h', 'minimum' => 0, 'maximum' => 150],
            ]],
            ['type' => 'Label', 'name' => 'WindMarkiseHint', 'visible' => $sicht, 'caption' => 'Defaults: awning 35 km/h (just below wind resistance class 2), venetian blind 50 km/h. Check the data sheet of your product.'],
            ['type' => 'SelectVariable', 'name' => 'RegenID', 'caption' => 'Rain sensor (optional)', 'visible' => $sicht],
            ['type' => 'Label', 'name' => 'RegenIDVerbindung', 'visible' => $sicht, 'caption' => $this->verbindungsText('RegenID', $this->ReadPropertyInteger('RegenID'), $vorschlag)],
            ['type' => 'Label', 'name' => 'RegenIDHint', 'visible' => $sicht, 'caption' => 'Retracts awnings when it rains (true or a value above 0).'],
            ['type' => 'NumberSpinner', 'name' => 'Haltezeit', 'caption' => 'Wait after wind/rain', 'suffix' => 'min', 'minimum' => 1, 'maximum' => 240],
            ['type' => 'SelectVariable', 'name' => 'SperreID', 'caption' => 'External lock (optional)'],
            ['type' => 'Label', 'name' => 'SperreIDVerbindung', 'caption' => $this->verbindungsText('SperreID', $this->ReadPropertyInteger('SperreID'), $vorschlag)],
            ['type' => 'Label', 'name' => 'SperreIDHint', 'caption' => 'A variable that is "true" while another system reports danger, e.g. the wind alarm of a KNX weather station.'],
            ['type' => 'CheckBox', 'name' => 'WarnHubNutzen', 'caption' => 'Use WarnHub warnings', 'onChange' => 'VSCH_UIWetterSicht($id, (bool)$WarnHubNutzen, false);'],
            ['type' => 'Label', 'name' => 'WarnHubNutzenHint', 'caption' => $warnHub
                ? self::fest('WarnHub found. Storm, hail and thunderstorm warnings for your fixed locations retract awnings and venetian blinds, from the lead time of the WarnHub protective actions on. Frost and snow keep them still. Devices that a WarnHub protective action has moved stay still until it ends plus the waiting time. If WarnHub evaluates your weather station, do not select it here as well.')
                : self::fest('WarnHub is not installed. It is optional: official warnings (DWD, GeoSphere, MeteoSwiss) are an additional safety net.')],
            ['type' => 'CheckBox', 'name' => 'NetzWetter', 'caption' => 'Gust forecast from the internet', 'visible' => $sicht],
            ['type' => 'Label', 'name' => 'NetzWetterHint', 'visible' => $sicht, 'caption' => 'Open-Meteo, every 15 minutes. Slower than a sensor and does not replace one: the limit is 10 km/h lower than for the sensor.'],
            ['type' => 'CheckBox', 'name' => 'MarkiseOhneWetter', 'caption' => 'Extend awnings without weather source', 'visible' => $sicht],
            ['type' => 'Label', 'name' => 'MarkiseOhneWetterHint', 'visible' => $sicht, 'caption' => 'Without any weather source awnings never extend automatically. Tick this only if you accept the risk (e.g. a sheltered awning).'],
        ]];

        // 4b. Notfall
        $fach['notfall'] = ['type' => 'ExpansionPanel', 'caption' => '🔥  Emergency', 'items' => [
            ['type' => 'Label', 'caption' => 'If a smoke or fire detector reports an alarm, all devices go up immediately – also at night, after manual operation and with the automatic switched off – to keep escape routes free. Afterwards the automatic continues; nothing is lowered at night.'],
            ['type' => 'List', 'name' => 'Notfall', 'caption' => 'Smoke/fire detectors', 'rowCount' => 4, 'add' => true, 'delete' => true,
                'columns' => [['caption' => 'Alarm variable', 'name' => 'Melder', 'width' => 'auto', 'add' => 0, 'edit' => ['type' => 'SelectVariable']]]],
            ['type' => 'Label', 'caption' => '"Detect devices and sensors" enters the detectors. Empty list = no emergency opening.'],
        ]];

        // 5. Feinheiten
        $fach['feinheiten'] = ['type' => 'ExpansionPanel', 'caption' => '🌡️  Fine tuning', 'items' => [
            ...$this->sonnenFelder('', $vorschlag),
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'NumberSpinner', 'name' => 'VerzoegerungAn', 'caption' => 'Delay before shading', 'suffix' => 'min', 'minimum' => 0, 'maximum' => 60],
                ['type' => 'NumberSpinner', 'name' => 'VerzoegerungAus', 'caption' => 'Delay before ending', 'suffix' => 'min', 'minimum' => 0, 'maximum' => 120],
            ]],
            ['type' => 'Label', 'name' => 'VerzoegerungAnHint', 'caption' => 'Prevents moving back and forth with passing clouds.'],
        ]];

        $fach['kachel'] = ['type' => 'ExpansionPanel', 'caption' => '📱  Tile and IPSView', 'items' => [
            ['type' => 'Label', 'caption' => 'The tile shows the house from above with the sunlit facades, today\'s sky with sun, horizon and neighbouring buildings, clouds or blue sky from the measured irradiance, and every device with its position and the reason. Tap a device to see the whole decision path. The tile can switch the automatic on and off.'],
            ['type' => 'Label', 'caption' => $this->t('IPSView or browser: create a WebView element and enter http://<Symcon-IP>:3777%s as the address (optionally ?bg=1c1c1e for a background colour). The page refreshes itself every minute and only shows, it does not operate anything.', $this->hookPfad())],
        ]];


        $actions = [];
        $actions[] = $this->assistentFormular($fassaden, $optTyp);
        // Automatik je Behang: schaltet sofort die Variable „Automatik <Name>“ (dieselbe wie auf der Kachel), ohne „Übernehmen“
        $schalter = [];
        foreach ($this->geraete() as $g) {
            if ($g['Position'] > 0) {
                $schalter[] = ['Name' => $g['Name'], 'Fassade' => $g['Fassade'], 'Aktiv' => $this->geraetAktiv($g), 'Position' => $g['Position']];
            }
        }
        $fach['schalter'] = ['type' => 'ExpansionPanel', 'caption' => '⏯️  Automatic per device', 'items' => [
            ['type' => 'Label', 'caption' => 'Untick a device to take it out of the automatic shading. It is then left alone; only emergency and weather protection still move it. Takes effect immediately – the same switch as on the tile and the variable "Automatic <name>".'],
            ['type' => 'List', 'name' => 'Schalter', 'rowCount' => max(3, count($schalter)), 'add' => false, 'delete' => false, 'values' => $schalter,
                'onEdit' => 'VSCH_UISchalter($id, (int)$Schalter[\'Position\'], (bool)$Schalter[\'Aktiv\']);',
                'columns' => [
                    ['caption' => 'Device', 'name' => 'Name', 'width' => 'auto'],
                    ['caption' => 'Facade', 'name' => 'Fassade', 'width' => '100px'],
                    ['caption' => 'Automatic', 'name' => 'Aktiv', 'width' => '110px', 'edit' => ['type' => 'CheckBox']],
                    ['caption' => 'Position', 'name' => 'Position', 'visible' => false],
                ]],
        ]];
        $fach['probe'] = ['type' => 'ExpansionPanel', 'caption' => '🔧  Assign devices & test run', 'expanded' => $fassaden !== [] && $this->geraete() === [], 'items' => [
            ['type' => 'Label', 'caption' => 'Choose a facade and check the direction with the test run (only saved devices move).'],
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'Select', 'name' => 'ZuordnenFassade', 'caption' => 'Facade', 'options' => $optFassade],
                ['type' => 'Button', 'caption' => '⬇ Test run', 'onClick' => 'echo VSCH_UIProbefahrt($id, (string)$ZuordnenFassade, true);'],
                ['type' => 'Button', 'caption' => '⬆ Back', 'onClick' => 'echo VSCH_UIProbefahrt($id, (string)$ZuordnenFassade, false);'],
            ]],
        ]];
        // Vorschau (im Aktionsbereich: Auswahlfelder ohne Eigenschaft dürfen nicht in elements, SUITE.md Formular-Optik 3a)
        $fach['vorschau'] = ['type' => 'ExpansionPanel', 'caption' => '☀️  Preview', 'items' => [
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'Select', 'name' => 'VorschauFassade', 'caption' => 'Facade', 'value' => 0, 'options' => array_map(function ($o, $i) {
                    return ['caption' => $o['caption'], 'value' => $i];
                }, $optFassade, array_keys($optFassade)), 'onChange' => $vorschauAufruf],
                ['type' => 'Select', 'name' => 'VorschauTag', 'caption' => 'Day', 'value' => 'heute', 'options' => $tage, 'onChange' => $vorschauAufruf],
                ['type' => 'Button', 'caption' => 'Redraw', 'onClick' => $vorschauAufruf],
                ['type' => 'CheckBox', 'name' => 'VorschauGebaeude', 'caption' => 'Show neighbouring buildings', 'value' => true, 'onChange' => $vorschauAufruf],
            ]],
            ['type' => 'Image', 'name' => 'Himmel', 'image' => $this->himmelBild($fassaden, 0, 'heute'), 'center' => true, 'width' => '560px'],
            ['type' => 'Label', 'name' => 'Vorschau', 'caption' => $this->vorschauText($fassaden, 0, 'heute')],
            ['type' => 'Label', 'caption' => 'Light grey: terrain horizon (PVGIS, true to scale). Dark grey: neighbouring buildings (model: storeys × 3 m, without data 2 storeys, 45° gable roof). Coloured band: the part of the sky from which the chosen facade gets sun. Whether shading actually moves then depends on irradiance and temperature.'],
        ]];

        // Formular: Aufbau (SUITE.md 3a) — Reihenfolge je Bereich, Auf-/Zuklappen und Ausblenden für alle Fachpanels
        $layout = $this->formLayout();
        foreach ($layout as $k => $l) {
            $p = $fach[$k];
            if ($l['open'] === 'open') {
                $p['expanded'] = true;
            } elseif ($l['open'] === 'closed') {
                $p['expanded'] = false;
            } elseif ($l['open'] === 'hidden') {
                $p['visible'] = false; // unsichtbar statt weggelassen: Werte bleiben beim „Übernehmen“ erhalten
            }
            if (self::LAYOUT_KEYS[$k] === 'e') {
                $elements[] = $p;
            } else {
                $actions[] = $p;
            }
        }
        $elements[] = $this->layoutPanel($layout);
        $forum = $this->forumHint();
        if ($forum !== null) {
            $elements[] = $forum;
        }
        $elements[] = $this->licenseHint();

        $actions[] = ['type' => 'Label', 'caption' => $this->t('Current state: %s', (string)@$this->GetValue('Status'))];
        $actions[] = ['type' => 'Button', 'caption' => '❓ Why? (test run, nothing moves)', 'onClick' => 'echo VSCH_UIWarum($id);'];

        return [
            'elements' => $elements,
            'actions' => $actions,
            'status' => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Active'],
                ['code' => 201, 'icon' => 'error', 'caption' => 'No location: set it in the Location instance or here'],
            ],
        ];
    }

    /** 🆕 Neu bis Version: alle NEWS_VERSIONS-Einträge, die neuer sind als die zuletzt bestätigte Version. */
    private function newsBanner(): ?array
    {
        $seen = $this->ReadAttributeString('SeenNews') ?: '0';
        $offen = [];
        foreach (self::NEWS_VERSIONS as $version => $zeilen) {
            if (version_compare((string)$version, $seen, '>')) {
                $offen[(string)$version] = $zeilen;
            }
        }
        if ($offen === []) {
            return null;
        }
        uksort($offen, 'version_compare');
        $items = [];
        foreach ($offen as $version => $zeilen) {
            $items[] = ['type' => 'Label', 'caption' => $this->t('Version %s:', $version)];
            foreach ($zeilen as $z) {
                $items[] = ['type' => 'Label', 'caption' => $this->t($z)];
            }
        }
        $items[] = ['type' => 'Button', 'caption' => 'Got it – do not show again', 'onClick' => 'VSCH_AckNews($id);'];
        return ['type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'expanded' => true, 'caption' => $this->t('🆕  New up to version %s', (string)array_key_last($offen)), 'items' => $items];
    }

    /** Aufbau je Fachpanel: key => ['open' => std|open|closed|hidden, 'pos' => int], sortiert (stabil über den Ursprungsindex). */
    private function formLayout(): array
    {
        $by = [];
        foreach (json_decode($this->ReadPropertyString('FormLayout'), true) ?: [] as $r) {
            if (is_array($r) && isset($r['Key'])) {
                $by[(string)$r['Key']] = $r;
            }
        }
        $out = [];
        $i = 0;
        foreach (self::LAYOUT_KEYS as $k => $bereich) {
            $r = $by[$k] ?? [];
            // bei mehreren Haken gilt Ausgeblendet vor Zugeklappt vor Aufgeklappt
            $open = !empty($r['Hidden']) ? 'hidden' : (!empty($r['Closed']) ? 'closed' : (!empty($r['Opened']) ? 'open' : 'std'));
            $out[$k] = ['open' => $open, 'pos' => isset($r['Pos']) ? max(1, min(99, (int)$r['Pos'])) : $i + 1, 'idx' => $i];
            $i++;
        }
        uasort($out, function ($a, $b) {
            return [$a['pos'], $a['idx']] <=> [$b['pos'], $b['idx']];
        });
        return $out;
    }

    /** Name eines Fachpanels in der Aufbau-Liste (Panels unten bei den Aktionen gekennzeichnet). */
    private function layoutName(string $k): string
    {
        switch ($k) {
            case 'standort': return $this->t('📍  Location & map data');
            case 'haus': return $this->t('🏠  My house');
            case 'wetter': return $this->t('🌬️  Weather protection');
            case 'notfall': return $this->t('🔥  Emergency');
            case 'feinheiten': return $this->t('🌡️  Fine tuning');
            case 'kachel': return $this->t('📱  Tile and IPSView');
            case 'schalter': return $this->t('⏯️  Automatic per device') . $this->t(' (below, at the actions)');
            case 'probe': return $this->t('🔧  Assign devices & test run') . $this->t(' (below, at the actions)');
            case 'vorschau': return $this->t('☀️  Preview') . $this->t(' (below, at the actions)');
        }
        return $k;
    }

    private function layoutPanel(array $layout): array
    {
        $rows = [];
        $versteckt = [];
        foreach ($layout as $k => $l) {
            $name = $this->layoutName($k);
            $rows[] = ['Key' => $k, 'Panel' => $name, 'Opened' => $l['open'] === 'open', 'Closed' => $l['open'] === 'closed', 'Hidden' => $l['open'] === 'hidden', 'Pos' => $l['pos']];
            if ($l['open'] === 'hidden') {
                $versteckt[] = trim($name);
            }
        }
        return [
            'type' => 'ExpansionPanel', 'expanded' => false,
            'caption' => $versteckt === [] ? $this->t('🪟  Form: layout') : $this->t('🪟  Form: layout') . $this->t(' (%s hidden)', count($versteckt)),
            'items' => [
                ['type' => 'Label', 'caption' => 'Here you decide which areas are expanded on opening, in which order they appear and which you do not want to see at all — e.g. "Emergency" or "Tile and IPSView" once everything is set up. Symcon does not remember expanding and collapsing itself. Takes effect on next opening after "Apply changes".'],
                ['type' => 'Label', 'caption' => 'No tick means default (as the module intends). If several ticks are set, Hidden wins over Collapsed over Expanded. The position applies within the settings and within the actions below. At the top (What for, New, Documentation & help) and at the bottom (Layout, Feedback, About this module) everything stays where it is.'],
                ['type' => 'Label', 'caption' => $versteckt === []
                    ? $this->t('ℹ️ Nothing hidden.')
                    : $this->t('🙈 Hidden: %s — to show again, remove the tick at "Hidden". Hidden areas keep working, only the display is missing.', implode(', ', $versteckt))],
                ['type' => 'List', 'name' => 'FormLayout', 'caption' => 'Areas', 'rowCount' => count($rows), 'add' => false, 'delete' => false,
                    'loadValuesFromConfiguration' => false, 'values' => $rows,
                    'columns' => [
                        ['caption' => 'Area', 'name' => 'Panel', 'width' => 'auto', 'add' => '', 'save' => false],
                        ['caption' => 'Key', 'name' => 'Key', 'width' => '0px', 'visible' => false, 'add' => '', 'save' => true],
                        ['caption' => 'Expanded', 'name' => 'Opened', 'width' => '120px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Collapsed', 'name' => 'Closed', 'width' => '120px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => '🙈 Hidden', 'name' => 'Hidden', 'width' => '140px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Position', 'name' => 'Pos', 'width' => '100px', 'add' => 1, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 1, 'maximum' => 99]],
                    ]],
                ['type' => 'Button', 'caption' => '↩️ Reset to default', 'onClick' => 'echo VSCH_ResetFormLayout($id);'],
            ],
        ];
    }

    /** Forum-Hinweis (SUITE.md 4): einmal wegklickbar, nicht versionsscharf. */
    private function forumHint(): ?array
    {
        if ($this->ReadAttributeBoolean('ForumHintGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'ForumHintPanel', 'expanded' => true, 'caption' => '💬  Feedback in the Symcon forum',
            'items' => [
                // Wortlaut nach SUITE.md Formular-Optik 4 (02.12.2026): genau ein Satz, zwei Knöpfe ohne Emoji, kein Repository-Knopf
                ['type' => 'Label', 'caption' => 'NRG-Stack Verschattung is in beta — feedback, bugs and wishes are explicitly welcome in the forum thread.'],
                ['type' => 'Button', 'caption' => 'To the forum thread', 'onClick' => "echo '" . self::FORUM_URL . "';", 'link' => true],
                ['type' => 'Button', 'caption' => "Got it – don't show again", 'onClick' => 'VSCH_AckForumHint($id);'],
            ],
        ];
    }

    /** 🧡 Über dieses Modul (SUITE.md 5): verbundweit gleicher Wortlaut, nicht wegklickbar. */
    private function licenseHint(): array
    {
        return [
            'type' => 'ExpansionPanel', 'expanded' => false, 'caption' => '🧡  About this module',
            'items' => [
                ['type' => 'Label', 'caption' => 'Born out of genuine enthusiasm for my own installation — and a few evenings of typing. Still: hobby software or not, this is intellectual property and real work went into it.'],
                ['type' => 'Label', 'caption' => 'License: PolyForm Noncommercial 1.0.0 — free for private and non-commercial use; commercial use requires a separate license from the rights holder.'],
                ['type' => 'Button', 'caption' => 'View license text', 'onClick' => "echo '" . self::LICENSE_URL . "';", 'link' => true],
                ['type' => 'Label', 'caption' => 'Commercial use or questions about the license? Just get in touch: dietmar@gureth.eu'],
                ['type' => 'Label', 'caption' => 'Do you like the module and would like to leave something anyway? I am happy about a small donation — completely voluntary, nothing required in return.'],
                ['type' => 'Button', 'caption' => '☕  Donate via PayPal', 'onClick' => "echo '" . self::PAYPAL_URL . "';", 'link' => true],
            ],
        ];
    }

    // =====================================================================
    //  Grafik und Texte fürs Formular
    // =====================================================================

    private function grundrissBild(array $fassaden, int $auswahl, string $tag, int $breite = 420): string
    {
        $haus = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        $pos = $this->koordinaten();
        $bahn = $pos === null ? [] : VSCHSonne::bahn($pos[0], $pos[1], $this->tagDatum($tag), date_default_timezone_get(), 10);
        return VSCHGrafik::grundriss($haus, $this->fassadenMitKanten($fassaden, $haus), $bahn, $auswahl, date_default_timezone_get(), $breite);
    }

    private function himmelBild(array $fassaden, int $auswahl, string $tag, bool $gebaeude = true): string
    {
        $pos = $this->koordinaten();
        $bahnen = [];
        if ($pos !== null) {
            $tz = date_default_timezone_get();
            foreach (array_unique([$tag, 'heute', 'juni', 'dezember']) as $t) {
                $bahnen[$this->tagName($t)] = VSCHSonne::bahn($pos[0], $pos[1], $this->tagDatum($t), $tz, 10);
            }
        }
        $f = $fassaden[$auswahl] ?? null;
        return VSCHGrafik::himmel($bahnen, $this->horizontPunkte(), $f !== null ? (float)$f['Azimut'] : null,
            VSCHGrafik::FARBEN[$auswahl % count(VSCHGrafik::FARBEN)], date_default_timezone_get(), $this->t('Horizon'),
            $f !== null && $gebaeude ? $this->gebaeudeHorizont((float)$f['Azimut']) : [], $this->t('Neighbouring buildings'));
    }

    private function vorschauText(array $fassaden, int $auswahl, string $tag, bool $gebaeude = true): string
    {
        $pos = $this->koordinaten();
        if ($pos === null || $fassaden === []) {
            return $this->t('The preview appears once facades are known.');
        }
        $bahn = VSCHSonne::bahn($pos[0], $pos[1], $this->tagDatum($tag), date_default_timezone_get(), 5);
        $teile = [];
        foreach ($fassaden as $i => $f) {
            if (!(bool)($f['Aktiv'] ?? true)) {
                continue; // Fassade ohne Gerät: keine Sonnenzeiten
            }
            $fenster = VSCHGrafik::sonnenfenster($bahn, $gebaeude ? $this->hindernisPunkte((float)$f['Azimut']) : $this->horizontPunkte(), (float)$f['Azimut']);
            $zeit = $fenster === [] ? $this->t('no direct sun') : implode(' + ', array_map(function ($w) {
                return date('H:i', $w[0]) . '–' . date('H:i', $w[1]);
            }, $fenster));
            $teile[] = ($i === $auswahl ? '▶ ' : '') . $f['Kennung'] . ' ' . $f['Name'] . ': ' . $zeit;
        }
        return $this->t('Sun on the facade (%s): %s', $this->tagName($tag), implode(' · ', $teile));
    }

    /** Kanten aus der Erkennung den Listeneinträgen zuordnen (gleiche Kennung, sonst nächster Azimut). */
    private function fassadenMitKanten(array $fassaden, array $haus): array
    {
        $erkannt = (array)($haus['fassaden'] ?? []);
        $out = [];
        foreach ($fassaden as $f) {
            $seg = [];
            $best = 25.0;
            foreach ($erkannt as $e) {
                $d = VSCHSonne::winkelAbstand((float)$e['az'], (float)$f['Azimut']);
                if ($d < $best) {
                    $best = $d;
                    $seg = (array)($e['seg'] ?? []);
                }
            }
            $out[] = ['az' => (float)$f['Azimut'], 'seg' => $seg, 'aktiv' => (bool)($f['Aktiv'] ?? true)];
        }
        return $out;
    }

    private function geoStatus(): string
    {
        $h = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        if (($h['ts'] ?? 0) === 0) {
            return '';
        }
        $hor = json_decode($this->ReadAttributeString('Horizont'), true) ?: [];
        $max = 0.0;
        foreach ((array)($hor['punkte'] ?? []) as $p) {
            $max = max($max, (float)$p[1]);
        }
        return $this->t('%s · %d neighbouring buildings · horizon up to %s° · %s', (string)$h['quelle'], count((array)$h['nachbarn']),
            number_format($max, 1, ',', ''), date('d.m.Y H:i', (int)$h['ts']));
    }

    private function quellenText(): string
    {
        $h = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        $q = array_filter([(string)($h['lizenz'] ?? ''), ($this->horizontPunkte() !== [] ? 'PVGIS © European Union' : ''),
            ((array)($h['strassen'] ?? []) !== [] ? $this->t('Streets: © OpenStreetMap contributors (ODbL)') : '')]);
        return $q === [] ? $this->t('Sources are shown here after detection.') : $this->t('Sources: %s', implode(' · ', $q));
    }

    private function wetterStatus(bool $warnHub): string
    {
        $quellen = [];
        if ($this->ReadPropertyInteger('WindID') > 0) {
            $w = $this->windKmh();
            $quellen[] = $this->t('wind sensor (%s km/h)', $w === null ? '?' : VSCHLogik::zahl($w));
        }
        if ($this->ReadPropertyInteger('RegenID') > 0) {
            $quellen[] = $this->t('rain sensor');
        }
        if ($this->ReadPropertyInteger('SperreID') > 0) {
            $quellen[] = $this->t('external lock');
        }
        if ($warnHub && $this->ReadPropertyBoolean('WarnHubNutzen')) {
            $quellen[] = 'WarnHub';
        }
        if ($this->ReadPropertyBoolean('NetzWetter')) {
            $quellen[] = $this->t('gust forecast');
        }
        if ($quellen === []) {
            return '⚠️ ' . $this->t('No weather source: awnings do not extend automatically.');
        }
        return '🔗 ' . $this->t('Weather sources: %s', implode(', ', $quellen));
    }

    private function richtungName(float $az): string
    {
        $n = [self::fest('North'), self::fest('North-east'), self::fest('East'), self::fest('South-east'), self::fest('South'),
            self::fest('South-west'), self::fest('West'), self::fest('North-west')];
        return $this->t($n[(int)round($az / 45) % 8]);
    }

    private function tagDatum(string $tag): string
    {
        $jahr = date('Y');
        return $tag === 'juni' ? $jahr . '-06-21' : ($tag === 'dezember' ? $jahr . '-12-21' : date('Y-m-d'));
    }

    private function tagName(string $tag): string
    {
        return $tag === 'juni' ? $this->t('21 June') : ($tag === 'dezember' ? $this->t('21 December') : $this->t('today'));
    }

    // =====================================================================
    //  Hilfen
    // =====================================================================

    /** [lat, lon] aus eigener Auswahl oder Standort-Instanz; null = keiner. */
    /**
     * Betriebsart-Variable einer Wärmepumpe aus dem Verbundvertrag `heatpump` (<PRÄFIX>_GetFunctions, Feld operatingModeNormID,
     * Enum 0 standby/1 heizen/2 kühlen/3 WW/4 heizen+WW/5 kühlen+WW). Allgemeine Suche wie NRGDashboard/EMS, Zeitbudget 3 s.
     */
    private function wpErkennen(): int
    {
        $t0 = microtime(true);
        foreach (IPS_GetModuleList() as $guid) {
            if (microtime(true) - $t0 > 3.0) {
                break;
            }
            $mod = @IPS_GetModule($guid);
            $fn = (string)($mod['Prefix'] ?? '') . '_GetFunctions';
            if (!is_array($mod) || (int)($mod['ModuleType'] ?? 0) !== 3 || ($mod['Prefix'] ?? '') === '' || !function_exists($fn)) {
                continue;
            }
            foreach (IPS_GetInstanceListByModuleID($guid) as $id) {
                if ((int)(IPS_GetInstance($id)['InstanceStatus'] ?? 0) === 104) {
                    continue;
                }
                try {
                    $data = call_user_func($fn, $id);
                } catch (\Throwable $e) {
                    continue 2;
                }
                $data = is_string($data) ? json_decode($data, true) : $data;
                if (!is_array($data) || $data === []) {
                    continue;
                }
                foreach (array_is_list($data) ? $data : [$data] as $e) {
                    $typ = (string)($e['contractType'] ?? ($e['Type'] ?? ($e['type'] ?? ($e['function'] ?? ''))));
                    $vid = (int)($e['operatingModeNormID'] ?? 0);
                    if ($typ === 'heatpump' && $vid > 0 && IPS_VariableExists($vid)) {
                        return $vid;
                    }
                }
            }
        }
        return 0;
    }

    /**
     * Klarer Himmel an diesem Ort mittags: [Juni, Dezember] in W/m² (Haurwitz). Zeigt am Schieberegler,
     * welche Einstrahlung bei uns überhaupt möglich ist. Ohne Standort: 50° N.
     */
    private function einstrahlungBreite(): array
    {
        $lat = abs((float)($this->koordinaten()[0] ?? 50.0));
        return [(int)(round(VSCHLogik::klarHimmel(90 - $lat + 23.44) / 10) * 10), (int)(round(VSCHLogik::klarHimmel(max(1.0, 90 - $lat - 23.44)) / 10) * 10)];
    }

    /**
     * Felder „Wann beschatten“ (Formular und Assistent Schritt 7): Einstrahlung, Außen-/Raumtemperatur, Raumhelligkeit,
     * alles mit Schiebereglern. $p = Namenspräfix ('' im Formular, 'W' im Assistenten).
     */
    private function sonnenFelder(string $p, array $vorschlag): array
    {
        [$juni, $dez] = $this->einstrahlungBreite();
        $max = (int)(ceil(($juni + 50) / 100) * 100);
        $a = $p === 'W';
        $wert = fn(string $prop) => $a ? ['value' => $this->ReadPropertyFloat($prop)] : [];
        $sel = fn(string $prop) => $a ? $this->auswahlWert($prop) : [];
        $felder = [
            ['type' => 'Label', 'caption' => $this->t('The module decides with measured values, not only with the position of the sun.')],
            ['type' => 'Label', 'caption' => '☀️ ' . $this->t('Sun: irradiance')],
            ['type' => 'SelectVariable', 'name' => $p . ($a ? 'Hell' : 'HelligkeitID'), 'caption' => $this->t('Irradiance or outdoor brightness')] + $sel('HelligkeitID'),
            ['type' => 'Label', 'name' => $p . ($a ? 'HellInfo' : 'HelligkeitIDVerbindung'), 'caption' => $this->verbindungsText('HelligkeitID', $this->ReadPropertyInteger('HelligkeitID'), $vorschlag)],
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' W/m²', 'name' => $p . 'SonneAn', 'caption' => $this->t('Shade from (W/m²)'), 'minimum' => 0, 'maximum' => $max, 'stepSize' => 10, 'width' => '600px'] + $wert('SonneAn'),
        ];
        if (!$a) {
            $felder[] = ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' W/m²', 'name' => 'SonneAus', 'caption' => $this->t('End below (W/m²)'), 'minimum' => 0, 'maximum' => $max, 'stepSize' => 10, 'width' => '600px'];
        }
        $felder = array_merge($felder, [
            ['type' => 'Label', 'name' => $p . 'SonneHint', 'caption' => $this->t('Clear sky at your latitude at noon: about %d W/m² in June, about %d W/m² in December. Thin clouds roughly halve it, overcast sky gives below 150 W/m². Lux sensors are converted (1 W/m² ≈ 120 lx).', $juni, $dez)],
            ['type' => 'Label', 'caption' => '🌡️ ' . $this->t('Summer or winter: temperatures')],
            ['type' => 'SelectVariable', 'name' => $p . ($a ? 'Temp' : 'TemperaturID'), 'caption' => $this->t('Outdoor temperature')] + $sel('TemperaturID'),
            ['type' => 'Label', 'name' => $p . ($a ? 'TempInfo' : 'TemperaturIDVerbindung'), 'caption' => $this->verbindungsText('TemperaturID', $this->ReadPropertyInteger('TemperaturID'), $vorschlag)],
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' °C', 'name' => $p . 'AussenSommer', 'caption' => $this->t('Summer from outdoor temperature (°C)'), 'minimum' => 0, 'maximum' => 35, 'stepSize' => 1, 'width' => '600px'] + $wert('AussenSommer'),
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' °C', 'name' => $p . 'InnenGrenze', 'caption' => $this->t('Room too warm from (°C)'), 'minimum' => 18, 'maximum' => 30, 'stepSize' => 0.5, 'width' => '600px'] + $wert('InnenGrenze'),
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' °C', 'name' => $p . 'HeizGrenze', 'caption' => $this->t('Room needs heat below (°C)'), 'minimum' => 15, 'maximum' => 25, 'stepSize' => 0.5, 'width' => '600px'] + $wert('HeizGrenze'),
            ['type' => 'SelectVariable', 'name' => $p . ($a ? 'WP' : 'WPModusID'), 'caption' => $this->t('Heat pump: operating mode (optional)')] + $sel('WPModusID'),
            ['type' => 'Select', 'name' => $p . 'Heizung', 'caption' => $this->t('Heating in the rooms'), 'width' => '600px', 'options' => [
                ['caption' => $this->t('not specified'), 'value' => 0], ['caption' => $this->t('radiators (react quickly)'), 'value' => 1],
                ['caption' => $this->t('underfloor heating (slow)'), 'value' => 2], ['caption' => $this->t('both'), 'value' => 3]]] + ($a ? ['value' => $this->ReadPropertyInteger('Heizung')] : []),
            ['type' => 'Label', 'name' => $p . 'WPHint', 'caption' => $this->t('Found automatically from NRG-Stack heat pump modules. Heating → the sun may warm the house; cooling → shade.')],
            ['type' => 'Label', 'name' => $p . 'TempHint', 'caption' => $this->t('The device is the cheapest heating and cooling of the room: room too warm, heat pump cooling or summer outside → shade. Room below the heating limit, heat pump heating or cool outside → the sun warms the house. In between only glare protection (if set up). The room temperature comes from the device list (column "Room temperature"). Without temperatures the module shades whenever the sun shines.')],
            ['type' => 'Label', 'caption' => '💡 ' . $this->t('Room brightness: only for lowering')],
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' lx', 'name' => $p . 'RaumHellLux', 'caption' => $this->t('Sun reaches the room from (lx)'), 'minimum' => 0, 'maximum' => 2000, 'stepSize' => 10, 'width' => '600px'] + $wert('RaumHellLux'),
            ['type' => 'Label', 'name' => $p . 'RaumHellHint', 'caption' => $this->t('If the brightness sensor of the room (column "Room brightness") stays below, the sun does not reach that room and the device stays up. Raising never depends on it: with the device down the room is dark anyway. Indoor sensors measure much less than outside: sun in the room is about 200–2000 lx, clouds below 100 lx.')],
            ['type' => 'Label', 'caption' => '🎯 ' . $this->t('Target brightness in the room')],
            ['type' => 'HorizontalSlider', 'displayValue' => true, 'suffix' => ' lx', 'name' => $p . 'ZielLux', 'caption' => $this->t('Keep the room at (lx, 0 = off)'), 'minimum' => 0, 'maximum' => 1000, 'stepSize' => 10, 'width' => '600px'] + $wert('ZielLux'),
            ['type' => 'Label', 'name' => $p . 'ZielLuxHint', 'caption' => $this->t('When neither heating nor cooling is needed, the device follows the brightness sensor of the room: brighter than the target → a bit further down (venetian blinds: slats closed further), darker → a bit further open, one step every 2 minutes. When cooling, it shades fully; when heating, it stays up. Per device the column "Target brightness" overrides this value. Lights switched on in the room count as brightness too.')],
        ]);
        $heisha = $this->heishaSonne();
        if ($heisha !== null) {
            $felder[] = ['type' => 'Label', 'name' => $p . 'HeishaInfo', 'caption' => '♨️ ' . $this->t('HeishaMon "%s" can lower the heating while the sun heats the house. It is switched off there.', $heisha['name'])];
            $felder[] = $a
                ? ['type' => 'CheckBox', 'name' => 'WHeisha', 'caption' => $this->t('Switch it on in HeishaMon'), 'value' => false]
                : ['type' => 'Button', 'caption' => $this->t('Switch it on in HeishaMon'), 'onClick' => 'echo VSCH_UIHeishaSonne($id);'];
        }
        if ($heisha === null && $a) {
            $felder[] = ['type' => 'CheckBox', 'name' => 'WHeisha', 'caption' => '', 'value' => false, 'visible' => false]; // Feld immer da, onConfirm liest es
        }
        if (!$a) {
            $felder[] = ['type' => 'Label', 'caption' => '🌙 ' . $this->t('At night (column "At night")')];
            $felder[] = ['type' => 'Select', 'name' => 'NachtMorgen', 'caption' => $this->t('Open in the morning at the earliest'), 'width' => '600px', 'options' => array_merge(
                [['caption' => $this->t('with the sun'), 'value' => 0]],
                array_map(fn($m) => ['caption' => sprintf('%02d:%02d', intdiv($m, 60), $m % 60), 'value' => $m], range(300, 600, 30)))];
            $felder[] = ['type' => 'Label', 'caption' => $this->t('Devices closed by the night function open again in the morning when the sun is up and not before this time – so bedrooms stay dark.')];
            $felder[] = ['type' => 'Label', 'caption' => '🏖 ' . $this->t('Away / holiday')];
            $felder[] = ['type' => 'SelectVariable', 'name' => 'AnwesenheitID', 'caption' => $this->t('Presence (optional)'), 'width' => '600px'];
            $felder[] = ['type' => 'Select', 'name' => 'AnwesenheitArt', 'caption' => $this->t('The variable means'), 'width' => '600px', 'options' => [
                ['caption' => $this->t('true = somebody at home'), 'value' => 0], ['caption' => $this->t('true = nobody at home'), 'value' => 1]]];
            $felder[] = ['type' => 'Label', 'caption' => $this->t('Nobody at home: instead of glare protection or target brightness the devices shade fully whenever the sun shines – nobody needs the daylight, only the heat counts. In winter the sun still heats the house. Without a variable the module uses "Simulation active" of the presence simulation (DG65-Toolkit), if installed.')];
            $felder[] = ['type' => 'Label', 'caption' => '🔆 ' . $this->t('Solar heat through the windows')];
            $felder[] = ['type' => 'Select', 'name' => 'GWert', 'caption' => $this->t('Glazing'), 'width' => '600px', 'options' => [
                ['caption' => $this->t('double glazing (g 0.6)'), 'value' => 0.6], ['caption' => $this->t('triple glazing (g 0.5)'), 'value' => 0.5],
                ['caption' => $this->t('solar control glass (g 0.35)'), 'value' => 0.35]]];
            $felder[] = ['type' => 'Label', 'caption' => $this->t('The tile shows how much heat the sun brings into the house today and how much the devices keep out. Estimated from the irradiance sensor, the position of the sun, the window area (column "Window area", empty = 2 m²; awnings only with an area) and the glazing.')];
        }
        return $felder;
    }

    private function koordinaten(): ?array
    {
        if ($this->koordinatenAssistent !== null) {
            return $this->koordinatenAssistent;
        }
        $eigen = json_decode($this->ReadPropertyString('Standort'), true);
        if (is_array($eigen) && ((float)($eigen['latitude'] ?? 0) != 0.0 || (float)($eigen['longitude'] ?? 0) != 0.0)) {
            return [(float)$eigen['latitude'], (float)$eigen['longitude']];
        }
        return $this->standortInstanz();
    }

    /** [lat, lon] der Standort-Instanz (Kerninstanz „Location“) oder null. */
    private function standortInstanz(): ?array
    {
        foreach (IPS_GetInstanceListByModuleID(self::LOCATION_CONTROL_GUID) as $id) {
            $l = json_decode((string)@IPS_GetProperty($id, 'Location'), true);
            if (is_array($l) && ((float)($l['latitude'] ?? 0) != 0.0 || (float)($l['longitude'] ?? 0) != 0.0)) {
                return [(float)$l['latitude'], (float)$l['longitude']];
            }
        }
        return null;
    }

    private function eigenerStandort(): bool
    {
        $eigen = json_decode($this->ReadPropertyString('Standort'), true);
        return is_array($eigen) && ((float)($eigen['latitude'] ?? 0) != 0.0 || (float)($eigen['longitude'] ?? 0) != 0.0);
    }

    /** Nachbargebäude als Höhenwinkel je Grad [az => °], gesehen von der Fassade mit Richtung $fassadeAz. */
    private function gebaeudeHorizont(float $fassadeAz): array
    {
        $haus = json_decode($this->ReadAttributeString('Haus'), true) ?: [];
        $nachbarn = (array)($haus['nachbarn'] ?? []);
        if ($nachbarn === []) {
            return [];
        }
        return VSCHGebaeude::horizont($nachbarn, (array)($haus['nachbarInfo'] ?? []), VSCHGebaeude::auge($haus, $fassadeAz), $fassadeAz);
    }

    /** Hindernis-Horizont für eine Fassade: Gelände (PVGIS) und Nachbargebäude, je Grad das Höhere. */
    private function hindernisPunkte(?float $fassadeAz): array
    {
        if ($fassadeAz === null) {
            return $this->horizontPunkte();
        }
        $k = (string)round($fassadeAz, 1);
        return $this->hindernisMerk[$k] ??= VSCHGebaeude::zusammen($this->horizontPunkte(), $this->gebaeudeHorizont($fassadeAz));
    }

    private function horizontPunkte(): array
    {
        $h = json_decode($this->ReadAttributeString('Horizont'), true) ?: [];
        return (array)($h['punkte'] ?? []);
    }

    /** Fassaden nach Kennung. */
    private function fassadenMap(): array
    {
        $out = [];
        foreach ($this->listeWerte($this->ReadPropertyString('Fassaden')) as $f) {
            $out[(string)$f['Kennung']] = $f + ['Aktiv' => true, 'Azimut' => 180];
        }
        return $out;
    }

    /** Geräte mit vollständigen Feldern und Schlüssel (Positions-ID, bleibt beim Umsortieren gleich). */
    private function geraete(): array
    {
        return $this->normalisieren($this->listeWerte($this->ReadPropertyString('Geraete')));
    }

    /** Geräteliste (Eigenschaft oder Assistent) in vollständige Einträge mit Schlüssel umwandeln. */
    private function normalisieren(array $liste): array
    {
        $out = [];
        foreach ($liste as $g) {
            $typ = in_array($g['Typ'] ?? '', VSCHLogik::TYPEN, true) ? $g['Typ'] : 'rollladen';
            $besch = (float)($g['Beschattung'] ?? 0);
            $out[] = [
                'Name' => (string)($g['Name'] ?? '') !== '' ? (string)$g['Name'] : $this->name((int)($g['Position'] ?? 0)),
                'Fassade' => (string)($g['Fassade'] ?? ''), 'Typ' => $typ, 'Position' => (int)($g['Position'] ?? 0),
                'Richtung' => (int)($g['Richtung'] ?? 0), 'Lamelle' => (int)($g['Lamelle'] ?? 0),
                'LamelleUmgekehrt' => (bool)($g['LamelleUmgekehrt'] ?? false), 'Kontakt' => (int)($g['Kontakt'] ?? 0), 'Kontakt2' => (int)($g['Kontakt2'] ?? 0),
                'Kontakt3' => (int)($g['Kontakt3'] ?? 0), 'Kontakt4' => (int)($g['Kontakt4'] ?? 0),
                'RaumTemp' => (int)($g['RaumTemp'] ?? 0), 'RaumHell' => (int)($g['RaumHell'] ?? 0),
                'BeiOffen' => (int)($g['BeiOffen'] ?? 0), 'Tiefe' => (int)($g['Tiefe'] ?? 0), 'ZielLux' => (int)($g['ZielLux'] ?? 0),
                'FensterHoehe' => (int)($g['FensterHoehe'] ?? 0), 'Bruestung' => (int)($g['Bruestung'] ?? 0), 'Flaeche' => (float)($g['Flaeche'] ?? 0), 'Nachts' => (int)($g['Nachts'] ?? 0),
                'Beschattung' => $besch > 0 ? $besch : VSCHLogik::VORGABEN[$typ]['beschattung'],
                'key' => 'g' . (int)($g['Position'] ?? 0),
            ];
        }
        return $out;
    }

    private function zustand(): array
    {
        return json_decode($this->ReadAttributeString('Zustand'), true) ?: [];
    }

    /** Listenwerte aus Formular/Eigenschaft (auch als „Liste von Objekten“ mit Zusatzfeldern). */
    private function listeWerte(string $json): array
    {
        $j = json_decode($json, true);
        return is_array($j) ? array_values(array_filter($j, 'is_array')) : [];
    }

    private function profil(int $vid): string
    {
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return '';
        }
        $v = IPS_GetVariable($vid);
        $p = (string)($v['VariableCustomProfile'] ?: $v['VariableProfile']);
        if ($p === '') {
            // Symcon 8+: Profil steckt ggf. nur in der Darstellung „Legacy-Profil“
            foreach (['VariableCustomPresentation', 'VariablePresentation'] as $f) {
                if (is_array($v[$f] ?? null) && !empty($v[$f]['PROFILE'])) {
                    return (string)$v[$f]['PROFILE'];
                }
            }
        }
        return $p;
    }

    private function einheit(int $vid): string
    {
        $p = $this->profil($vid);
        if ($p !== '' && IPS_VariableProfileExists($p)) {
            return (string)IPS_GetVariableProfile($p)['Suffix'];
        }
        $v = IPS_GetVariable($vid);
        $pres = $v['VariableCustomPresentation'] ?? [];
        if (!is_array($pres) || $pres === []) {
            $pres = $v['VariablePresentation'] ?? [];
        }
        return (string)($pres['SUFFIX'] ?? '');
    }

    private function maxWert(int $vid): float
    {
        $p = $this->profil($vid);
        if ($p !== '' && IPS_VariableProfileExists($p)) {
            $m = (float)IPS_GetVariableProfile($p)['MaxValue'];
            if ($m > 0) {
                return $m;
            }
        }
        $roll = $this->darstellung($vid)[3];
        if ($roll !== [] && max($roll['open'], $roll['close']) > 0) {
            return max($roll['open'], $roll['close']);
        }
        $pres = $this->aufgeloest($vid);
        if ($pres === []) {
            $v = IPS_GetVariable($vid);
            $pres = $v['VariableCustomPresentation'] ?? [];
            if (!is_array($pres) || $pres === []) {
                $pres = $v['VariablePresentation'] ?? [];
            }
        }
        return isset($pres['MAX']) && (float)$pres['MAX'] > 0 ? (float)$pres['MAX'] : 100.0;
    }

    private function name(int $vid): string
    {
        if ($vid <= 0 || !IPS_ObjectExists($vid)) {
            return '#' . $vid;
        }
        $p = IPS_GetParent($vid);
        $n = IPS_GetName($vid);
        return $p > 0 && IPS_InstanceExists($p) ? IPS_GetName($p) . ' / ' . $n : $n;
    }



    /** HTTP-Abruf mit generischem User-Agent (keine Kontaktdaten des Nutzers). */
    protected function abruf(string $url, array $kopf = [], ?string $post = null): array
    {
        $timeout = strpos($url, 'overpass') !== false ? 75 : 25;
        if ($this->abrufBis !== null) {
            // Zeitbudget (Assistent wartet): was nicht mehr hineinpasst, holt der Hintergrund nach
            $rest = $this->abrufBis - microtime(true);
            if ($rest < 1) {
                return [0, ''];
            }
            $timeout = min($timeout, (int)ceil($rest));
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(8, $timeout), CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => VSCHGeo::USER_AGENT, CURLOPT_HTTPHEADER => $kopf, CURLOPT_ENCODING => '',
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($body === false) {
            $this->SendDebug('Abruf', $url . ' → ' . $err, 0);
            return [0, ''];
        }
        $this->SendDebug('Abruf', $url . ' → HTTP ' . $code . ', ' . strlen((string)$body) . ' B', 0);
        return [$code, (string)$body];
    }

    /** Kennzeichnet feste Texte, die nicht direkt hinter 'caption' stehen (für die Übersetzungsprüfung); übersetzt nichts. */
    private static function fest(string $text): string
    {
        return $text;
    }

    protected function now(): int
    {
        return time();
    }

    private function t(string $text, ...$args): string
    {
        return VSCHText::t($text, ...$args);
    }
}

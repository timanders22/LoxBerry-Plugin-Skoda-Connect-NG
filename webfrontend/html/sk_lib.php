<?php
/**
 * Skoda Connect - gemeinsame Bibliothek
 *
 * Liegt bewusst unter webfrontend/html/, weil der Miniserver-Endpunkt sie
 * ebenso braucht wie die Oberflaeche. Nur so gibt es EINE Datei statt zweier
 * Kopien, die auseinanderlaufen. Die Oberflaeche unter htmlauth/ laedt sie von
 * hier (drei Kandidatenpfade: installiert und im Archiv).
 *
 * Die Bibliothek spricht NIE mit der Skoda-Cloud. Sie liest den
 * Zwischenspeicher, den bin/skoda.py schreibt, und legt Schreibbefehle in
 * einer Warteschlange ab. Ein Plugin, das den Datenabruf in der Oberflaeche
 * oder im Endpunkt erledigt, ist falsch gebaut - auch wenn es funktioniert.
 *
 * Praefix 'sk_', weil LBWeb::lbheader() SDK-Globale setzt und gleichnamige
 * Plugin-Variablen ueberschreiben wuerde.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

if (!function_exists('sk_e')) {
    function sk_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}

/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php, Nr. 36 b, seit
 * 0.9.30; seit 0.9.34 Stamm 1.2.1 mit weiteren Ausgabezielen, sk_mit_zielen(), Welle Mehrfach-Ziele).
 * Liegt neben dieser Datei; sie schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.54)
/* 0.9.46: Das gemeinsame Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des
 * Hausherrn 12.11.2026): Einstellungen sichern und zurueckspielen nach denselben Regeln wie in den
 * anderen Linien. Die Beschreibung dieser Linie steht in sk_sicherung_beschreibung(). */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.54, Regeln/07)
require_once __DIR__ . '/uhrabgleich.php';   // gemeinsames Uhrmodul (Frage 95), Abschrift von Werkzeuge/gemeinsam/uhrabgleich.php


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, webfrontend UND config/system/general.json enthaelt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer ohnehin abfangen muss).
 *
 * DIE DRITTE BEDINGUNG SEIT 0.9.24. Ein Rest frueherer Pruefstaende traegt
 * config/plugins und webfrontend, eine LoxBerry-Wurzel traegt immer auch
 * general.json (Regeln/06, der Raumklima-Vorfall: auf dem Arbeitsrechner
 * traf die Suche das Laufwerk selbst). In WSL gemessen (24.09.2026,
 * Pruefung-Skoda-Connect-NG-0.9.24, messe_h2.sh, Faelle C1 bis C4): aus einem
 * Archiv unter einem solchen Rest las die Bibliothek dessen Konfiguration und
 * schrieb dort aus der Zweitschrift eine skoda.json.
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/webfrontend')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel der Oberflaeche - an EINER Stelle, wie sk_paths() und sk_t() sie
 * beide brauchen.
 *
 * Bis 0.9.23 stand in beiden Funktionen
 *     foreach (array(lb_wurzel_ermitteln(), '/home/loxberry/loxberry') as $k)
 * und ein gesetztes, aber unbrauchbares $LBHOMEDIR blieb stehen, solange es
 * nur ein Verzeichnis war. Unter /home/loxberry/loxberry liegt auf einem
 * LoxBerry keine Wurzel (Regeln/06, Wurzel und ihr Verweis) - der feste Pfad
 * traf also nie die eigene Anlage, nur nichts oder einen fremden Baum. In WSL
 * gemessen (24.09.2026, Pruefung-Skoda-Connect-NG-0.9.24, messe_h2.sh, Faelle
 * B1 bis B5): aus einem ausgepackten Archiv ohne LBHOMEDIR las die Bibliothek
 * die Konfiguration eines Baums unter /home/loxberry/loxberry, schrieb dort
 * aus dessen Zweitschrift eine skoda.json und lud dessen Sprachdatei.
 *
 * Findet auch die Suche nichts, gibt es KEINE Wurzel - der Aufrufer faellt in
 * den Archivmodus (sk_paths()) und legt nichts an. Geraten wird nicht.
 */
function sk_lbhome()
{
    $home = getenv('LBHOMEDIR');
    if ($home && is_dir($home . '/config/plugins') && is_dir($home . '/data/plugins')) {
        return $home;
    }
    return lb_wurzel_ermitteln();
}

function sk_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = sk_lbhome();
    // Der Pluginordner ergibt sich aus dem Ablageort dieser Datei. Der
    // MD5-Schluessel aus der plugindatabase.json wird bewusst NICHT benutzt -
    // er wird aus Autorenname, E-Mail und Plugin-Name gebildet und aendert
    // sich bei jedem Fork.
    $dir = basename(dirname(__FILE__));
    /* Frueher stand hier ein Rueckfall auf den festen Namen "skodaconnect",
     * sobald config/plugins/<ordner> noch fehlte - etwa im Augenblick der
     * Installation. Genau diesen Namen traegt aber AUCH das eingestellte
     * Vorgaengerplugin von M. Schlenstedt. Wer es noch installiert hat,
     * bekommt dieses hier von LoxBerry als "skodaconnect_01" - und der
     * Rueckfall haette dann in die Konfiguration des FREMDEN Plugins gezeigt,
     * also dort gelesen und geschrieben.
     *
     * LBPPLUGINDIR ist die Auskunft von LoxBerry selbst und bleibt deshalb.
     * Der feste Name greift nur noch dort, wo der ermittelte nachweislich
     * kein Plugin-Ordner sein kann: aus dem ausgepackten Archiv heraus heisst
     * er "html". */
    $lbp = getenv('LBPPLUGINDIR');
    if ($lbp) {
        $dir = $lbp;
    } elseif ($dir === '' || $dir === '.' || $dir === '/' || $dir === 'html') {
        $dir = 'skodaconnect';
    }
    if ($home) {
        $p = array(
            'home'      => $home,
            'plugin'    => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/skoda.json',
            'zugang'    => $home . '/config/plugins/' . $dir . '/zugang.json',
            'sicherung' => $home . '/config/plugins/' . $dir . '.backup.skoda.json',
            'zugang_sicherung' => $home . '/config/plugins/' . $dir . '.backup.zugang.json',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'bindir'    => $home . '/bin/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/skoda.log',
        );
    } else {
        // Nicht installiert (Entwicklung, Attrappe): neben dem Plugin arbeiten.
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home'      => '',
            'plugin'    => $dir,
            'configdir' => $basis . '/config',
            'config'    => $basis . '/config/skoda.json',
            'zugang'    => $basis . '/config/zugang.json',
            'sicherung' => $basis . '/config/skoda.backup.json',
            'zugang_sicherung' => $basis . '/config/zugang.backup.json',
            'datadir'   => $basis . '/data',
            'bindir'    => $basis . '/bin',
            'logdir'    => $basis . '/log',
            'log'       => $basis . '/log/skoda.log',
        );
    }
    return $p;
}

/** Voreinstellungen. Muessen zu VORGABEN in bin/skoda.py passen. */
function sk_vorgaben()
{
    return array(
        'intervall'      => 300,
        'vins'           => '',
        'takt_stamm'     => 12,
        'takt_wartung'   => 24,
        'mqtt_ein'       => 0,
        'mqtt_topic'     => 'skoda',
        /* Seit 0.9.21 ab Werk ein (Regeln/07). Welche Themen trotzdem
         * fluechtig bleiben, sagt sk_mqtt_ohne_retain(). */
        'mqtt_retain'    => 1,
        'steuerung_ein'  => 0,
        'temp_min'       => 16,
        'temp_max'       => 29,
        'verlauf_tage'   => 8,
        'sitzung_merken' => 1,
        'abstand_abruf'  => 60,
        'befehle_stunde' => 30,
        'entprellung'    => 20,
        'heim_breite'    => '',
        'heim_laenge'    => '',
        'heim_radius'    => 150,
        'empf_thema'     => '',
        'empf_grenze'    => '',
        'empf_kleiner'   => 1,
        // Hoechstalter des empfangenen Wertes in Sekunden, 0 = ohne Grenze.
        // Muss zu VORGABEN['empf_alter'] in bin/skoda.py passen.
        'empf_alter'     => 10800,
        'abfahrt_ein'    => 0,
        'abfahrt_thema'  => '',
        'abfahrt_vorlauf' => 20,
        'abfahrt_temp'   => 21,
        // Nr. 36 b (seit 0.9.30): Ansageanlaesse, je einzeln abwaehlbar. Gesprochen wird erst,
        // wenn unter tts eine Ausgabeart gewaehlt ist - ab Werk 'aus'.
        'ansage_laden_fertig'  => 1,
        'ansage_laden_abbruch' => 1,
        'ansage_offen'         => 1,
        'ansage_licht'         => 1,
        'ansage_klima'         => 1,
        'ansage_ausfall'       => 1,
        /* Gruppe 41 (0.9.34): Hausform - dieselben Werte wie VORGABEN in bin/skoda.py, alles ab Werk aus.
         * endpunkt_ein: neue Anlagen 0 (Gateway V2 und Befehlsbruecke); beim Update setzt postinstall.sh 1,
         * wenn der Schluessel fehlt (Bestand nutzt den HTTP-Weg). Seit 0.9.58 der zweite Haken
         * befehle_mqtt_steuern fuer die Standheizung. */
        'befehle_mqtt_ein'      => 0,
        'endpunkt_ein'          => 0,
        // B5: Fahrzeug fuer die Vorklimatisierung (bis 0.9.33 fest "1").
        'abfahrt_fahrzeug'      => 1,
        'haus_abfahrt_ein'      => 0,
        'vorklima_anwesend_ein' => 0,
        'vorklima_wetter_ein'   => 0,
        'vorklima_kalt_unter'   => 5,
        'vorklima_heiss_ueber'  => 25,
        'ankunft_ein'           => 0,
        'ankunft_quelle'        => '',
        'haus_strompreis_ein'   => 0,
        'ladeempf_quelle'       => 'thema',
        'signal_ein'            => 0,
        'signal_praefix'        => 'signalbot',
        'signal_laden_fertig'   => 1,
        'signal_laden_abbruch'  => 1,
        'signal_offen'          => 1,
        'signal_ausfall'        => 1,
        'signal_vorklima'       => 1,
        // Sammelthemen und Kabel-Warnung (0.9.36, Regeln/07): dieselben Werte wie VORGABEN im Dienst.
        'haus_fahrzeug_ein'      => 1,
        'kabel_soc'              => 30,
        'kabel_uhr'              => '20:00',
        'kabel_abfahrt_min'      => 60,
        'signal_kabel'           => 1,
        'vorklima_min_soc'       => 20,
        'vorklima_nur_kabel'     => 0,
        'ansage_kabel_vergessen' => 1,
        'spin_befehle_ein'       => 0,
        'befehle_mqtt_steuern'   => 0,
        'tts'            => ansage_werk_block(),     // Stamm 1.3.2: ab Werk an, nur fuer einen nie gespeicherten Block
        'ansage_regeln' => ansage_regeln_vorgaben(),
        'schaubild'      => schaubild_vorgaben(),
        'ansage_token_herkunft' => array(),
        'aktionstoken'   => '',
        'wartezeit'      => 8,
    );
}

/**
 * Die zulaessigen Werte je Einstellung - an EINER Stelle.
 *
 * Drei Verbraucher lesen daraus: das Formular beim Speichern, die
 * Sicherungsdatei beim Zurueckspielen und die Lesefunktion sk_config_lage().
 * Eine zweite Wahrheit ueber zulaessige Werte gibt es nicht; sonst laesst die
 * eine Stelle durch, was die andere abweist, und niemand merkt es.
 *
 * WARUM ES DIESE FUNKTION SEIT 0.9.13 GIBT. Bis 0.9.12 prueste
 * sk_sicherung_lesen() nur den SCHLUESSEL und uebernahm den Wert unbesehen.
 * Gemessen mit einer von Hand gebauten Datei ging alles davon durch:
 *
 *     intervall      "abc"             (das Formular verlangt 60 bis 3600)
 *     takt_stamm     -99
 *     temp_min 99 / temp_max -5        (das Formular weist die Vertauschung ab)
 *     verlauf_tage   [1,2]             ein Feld
 *     sitzung_merken {"x":1}           ein Objekt
 *     mqtt_topic     "a b;c/../../etc" (Leerzeichen zerlegt die Gateway-Zeile)
 *
 * Form: 'schluessel' => array(art, ...)
 *   ganz:   array('ganz', min, max)
 *   schalt: array('schalt')                 genau 0 oder 1
 *   text:   array('text', muster, maxlaenge)
 *   zahl:   array('zahl', min, max)         Kommazahl, '' erlaubt
 */
function sk_regeln()
{
    return array(
        'intervall'      => array('ganz', 300, 3600),
        'vins'           => array('text', '#^$|^[A-HJ-NPR-Z0-9]{17}(,[A-HJ-NPR-Z0-9]{17}){0,8}$#', 170),
        'takt_stamm'     => array('ganz', 1, 240),
        'takt_wartung'   => array('ganz', 1, 240),
        'mqtt_ein'       => array('schalt'),
        'mqtt_retain'    => array('schalt'),
        'mqtt_topic'     => array('text', '#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$#', 64),
        'steuerung_ein'  => array('schalt'),
        'temp_min'       => array('ganz', 10, 30),
        'temp_max'       => array('ganz', 10, 30),
        'verlauf_tage'   => array('ganz', 1, 90),
        'sitzung_merken' => array('schalt'),
        'abstand_abruf'  => array('ganz', 0, 3600),
        'befehle_stunde' => array('ganz', 1, 240),
        'entprellung'    => array('ganz', 0, 600),
        'heim_breite'    => array('zahl', -90, 90),
        'heim_laenge'    => array('zahl', -180, 180),
        'heim_radius'    => array('ganz', 10, 5000),
        /* Themen duerfen + und # tragen - das sind die MQTT-Platzhalter. Was
         * sie NICHT duerfen: Leerzeichen und Steuerzeichen. */
        'empf_thema'     => array('text', '#^[A-Za-z0-9_/+\#-]{0,128}$#', 128),
        'empf_grenze'    => array('zahl', -1000000, 1000000),
        'empf_kleiner'   => array('schalt'),
        'empf_alter'     => array('ganz', 0, 86400),
        'abfahrt_ein'    => array('schalt'),
        'abfahrt_thema'  => array('text', '#^[A-Za-z0-9_/+\#-]{0,128}$#', 128),
        'abfahrt_vorlauf' => array('ganz', 5, 180),
        'abfahrt_temp'   => array('ganz', 10, 30),
        'ansage_laden_fertig'  => array('schalt'),
        'ansage_laden_abbruch' => array('schalt'),
        'ansage_offen'         => array('schalt'),
        'ansage_licht'         => array('schalt'),
        'ansage_klima'         => array('schalt'),
        'ansage_ausfall'       => array('schalt'),
        /* 'tts' steht hier nicht: der Block wird mit den Regeln des gemeinsamen Moduls geprueft
         * (ansage_wert_pruefen(), sk_config_lage(), sk_sicherung_beschreibung()). */
        /* Das Aktionstoken: bewusst WEIT gefasst. sk_token_erzeugen() bildet
         * nur Kleinbuchstaben und Ziffern - aber ein Token kann von Hand
         * gesetzt, aus einer aelteren Fassung uebernommen oder von einem
         * Pruefstand vorgegeben sein. Ein zu enges Muster wiese es ab, die
         * Vorgabe (leer) traete an seine Stelle, und sk_token() erzeugte ein
         * neues - womit JEDE im Miniserver eingetragene Adresse ungueltig
         * waere. Stumm, denn ein virtueller Eingang wertet die 403 nicht aus.
         * Zugelassen ist, was ohne Kodierung in eine Adresse passt. */
        'aktionstoken'   => array('text', '#^[A-Za-z0-9_.\-]{0,64}$#', 64),
        'wartezeit'      => array('ganz', 0, 30),
        /* Gruppe 41 (0.9.34) */
        'befehle_mqtt_ein'      => array('schalt'),
        'endpunkt_ein'          => array('schalt'),
        'abfahrt_fahrzeug'      => array('ganz', 1, 99),
        'haus_abfahrt_ein'      => array('schalt'),
        'vorklima_anwesend_ein' => array('schalt'),
        'vorklima_wetter_ein'   => array('schalt'),
        'vorklima_kalt_unter'   => array('ganz', -30, 45),
        'vorklima_heiss_ueber'  => array('ganz', -30, 45),
        'ankunft_ein'           => array('schalt'),
        'ankunft_quelle'        => array('text', '#^$|^(tag|person):[A-Za-z0-9_-]{1,40}(,(tag|person):[A-Za-z0-9_-]{1,40}){0,3}$#', 200),
        'haus_strompreis_ein'   => array('schalt'),
        'ladeempf_quelle'       => array('text', '#^(thema|haus)$#', 8),
        'signal_ein'            => array('schalt'),
        'signal_praefix'        => array('text', '#^[A-Za-z0-9_-]{1,40}$#', 40),
        'signal_laden_fertig'   => array('schalt'),
        'signal_laden_abbruch'  => array('schalt'),
        'signal_offen'          => array('schalt'),
        'signal_ausfall'        => array('schalt'),
        'signal_vorklima'       => array('schalt'),
        /* 0.9.36: Sammelthemen, Kabel-Warnung, Mindest-Akku */
        'haus_fahrzeug_ein'      => array('schalt'),
        'kabel_soc'              => array('ganz', 1, 100),
        'kabel_uhr'              => array('text', '#^([01][0-9]|2[0-3]):[0-5][0-9]$#', 5),
        'kabel_abfahrt_min'      => array('ganz', 0, 720),
        'signal_kabel'           => array('schalt'),
        'vorklima_min_soc'       => array('ganz', 0, 100),
        'vorklima_nur_kabel'     => array('schalt'),
        'ansage_kabel_vergessen' => array('schalt'),
        'spin_befehle_ein'       => array('schalt'),
        'befehle_mqtt_steuern'   => array('schalt'),
    );
}

/**
 * Taugt der Wert ueberhaupt fuer eine Zeile dieser Konfiguration?
 *
 * Die erste von zwei Wachen. Sie fragt nicht, ob der Wert zur Einstellung
 * passt, sondern ob er ueberhaupt ein Wert ist: kein Feld, kein Objekt, kein
 * Steuerzeichen, nicht endlos lang.
 */
function sk_wert_taugt($v)
{
    if (is_array($v) || is_object($v) || is_null($v) || is_bool($v)) {
        return false;
    }
    $s = (string) $v;
    if (strlen($s) > 4096) {
        return false;
    }
    return preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $s) !== 1;
}

/**
 * Ist der Wert fuer DIESE Einstellung zulaessig?
 *
 * Rueckgabe: array(ok, bereinigter Wert). Bereinigt heisst ausschliesslich:
 * die Zahl als int oder float statt als Zeichenkette. Es wird nichts gekappt
 * und nichts zurechtgebogen. Beim Speichern ueber das Formular waere Kappen
 * vertretbar, denn der Bediener sieht das Ergebnis sofort - bei einer Datei
 * saehe niemand, dass aus 99999 eine 3600 wurde.
 */
function sk_wert_pruefen($schluessel, $wert)
{
    $regeln = sk_regeln();
    if (!isset($regeln[$schluessel]) || !sk_wert_taugt($wert)) {
        return array(false, null);
    }
    $r = $regeln[$schluessel];
    $s = trim((string) $wert);
    switch ($r[0]) {
        case 'ganz':
            if (!preg_match('/^-?[0-9]+$/', $s)) {
                return array(false, null);
            }
            $n = (int) $s;
            return ($n >= $r[1] && $n <= $r[2]) ? array(true, $n) : array(false, null);
        case 'schalt':
            /* Genau 0 oder 1, und das ist keine Kosmetik. Die Zeichenkette "0"
             * ist in PHP leer und in Python wahr:
             *   PHP    empty("0")         -> true    Oberflaeche: "gesperrt"
             *   Python not cfg.get(...)   -> False   Dienst: fuehrt aus
             * Eine Sicherungsdatei mit "steuerung_ein": "0" - ueber das
             * Formular nicht erzeugbar - liess die Oberflaeche "Schreibende
             * Befehle gesperrt" anzeigen, waehrend ein Knopf im Reiter Test
             * das Auto klimatisierte. Gemessen am 27.08.2026. */
            return ($s === '0' || $s === '1') ? array(true, (int) $s) : array(false, null);
        case 'text':
            if (strlen($s) > $r[2]) {
                return array(false, null);
            }
            return preg_match($r[1], $s) ? array(true, $s) : array(false, null);
        case 'zahl':
            /* OHNE EXPONENT (O13, Durchgang 01.10.2026). Bis 0.9.28 kam eine
             * Zahl als float zurueck, json_encode schrieb 0.00005 als 5.0e-5,
             * und beim naechsten Lesen wies das Muster unten "5.0E-5" ab: das
             * Feld zeigte leer, und ein unveraendertes Speichern loeschte die
             * Heimatkoordinate still (gemessen, Oberflaechenbericht F12).
             * Jetzt: ein float aus einer aelteren Datei wird ohne Exponent
             * geschrieben, und zurueck kommt die Zahl als Zeichenkette - so steht
             * sie auch in der Datei. bin/skoda.py liest beides (kommazahl()). */
            if (is_float($wert) || is_int($wert)) {
                $s = rtrim(rtrim(sprintf('%.8F', (float) $wert), '0'), '.');
                if ($s === '-0') {
                    $s = '0';
                }
            }
            if ($s === '') {
                return array(true, '');
            }
            if (!preg_match('/^-?[0-9]+([.,][0-9]+)?$/', $s)) {
                return array(false, null);
            }
            $f = (float) str_replace(',', '.', $s);
            return ($f >= $r[1] && $f <= $r[2]) ? array(true, str_replace(',', '.', $s))
                                                : array(false, null);
    }
    return array(false, null);
}

function sk_json_lesen($pfad)
{
    list($d, ) = sk_json_lage($pfad);
    return $d;
}

/* ==================================================================
 * Die Marke "Aktualisierung laeuft"
 *
 * preupgrade.sh legt data/plugins/<ordner>.upgrade_laeuft als Erstes an,
 * postupgrade.sh raeumt sie weg, uninstall ebenfalls. Sie liegt NEBEN dem
 * Datenordner, weil purge_installation den Ordner selbst loescht
 * (Regeln/06).
 *
 * WARUM DIE OBERFLAECHE SIE BEACHTET - gemessen, nicht angenommen.
 * Am 18.09.2026 in WSL (Pruefung-Skoda-Connect-NG-0.9.23/messe_luecke.sh,
 * Fall 5) den Ablauf des Installers nachgestellt und in der Luecke das
 * Formular des Reiters Einstellungen unveraendert abgesendet - so, wie die
 * Seite es dort ausliefert: mit leeren Feldern, denn
 * config/plugins/<ordner>/ ist gerade geloescht. Ergebnis:
 * zugang.json entstand neu mit {"email":"","passwort":""}. postinstall.sh
 * spielt die Zweitschrift nur zurueck, wenn die Datei fehlt, leer oder "{}"
 * ist - diese hier ist gefuellt. Das Passwort war nach der Aktualisierung
 * weg, der Dienst lief nicht mehr an, und im Protokoll stand nichts.
 *
 * Deshalb sperrt diese Linie, solange die Marke gilt (wie Intercom 2.2.11;
 * Sprachsteuerung 0.11.7 sperrt nicht, weil dort nichts verlorenging - es
 * ist je Linie eine Messung, keine Regel).
 *
 * Aelter als 3600 s, mehr als 300 s aus der Zukunft oder unlesbar: die
 * Marke gilt nicht. Eine abgebrochene Installation darf die Seite nicht fuer
 * immer stilllegen. Bis 300 s "Zukunft" sind eine zurueckgesprungene Uhr,
 * keine Luege: die Uhr kann ein Stueck zurueckspringen, nachdem preupgrade.sh
 * sie gesetzt hat, und die Seite gaebe das Formular dann mitten im Upgrade
 * wieder frei (Welle 1, 18.09.2026: "ein unveraendert abgesendetes Formular
 * schrieb das Passwort leer"). Hier gemessen
 * (Pruefung-Skoda-Connect-NG-0.9.24, Faelle P1/P2).
 * ================================================================== */

function sk_upgrade_marke()
{
    $p = sk_paths();
    return dirname($p['datadir']) . '/' . basename($p['datadir']) . '.upgrade_laeuft';
}

function sk_upgrade_laeuft()
{
    $f = sk_upgrade_marke();
    clearstatcache(true, $f);
    if (!is_file($f)) {
        return false;
    }
    $roh = @file_get_contents($f);
    if ($roh === false) {
        return false;
    }
    $roh = trim((string) $roh);
    if (!preg_match('/^[0-9]{1,12}$/', $roh)) {
        return false;
    }
    /* Dieselbe Rechnung wie in bin/dienst.sh, Funktion upgrade_laeuft():
     * mehr als 300 s aus der Zukunft gilt sie NICHT, aelter als eine Stunde
     * auch nicht. Zwei verschiedene Regeln fuer dieselbe Marke waeren ein
     * Befund - die Seite spraeche dann von einer Aktualisierung, waehrend der
     * Dienst anlaeuft. Gemessen: Fall P3 (400 s voraus -> gilt nicht); der
     * alte Fall K10g (120 s voraus -> Seite normal) gilt seit 0.9.24 nicht
     * mehr, die Seite bleibt dort gesperrt. */
    $alter = time() - (int) $roh;
    return $alter >= -300 && $alter < 3600;
}

/**
 * Wie sk_json_lesen(), sagt aber, WARUM nichts herauskam.
 *
 * ANGELEGT 31.08.2026. Bis 0.9.14 gab sk_json_lesen() bei ungueltigem JSON
 * stumm ein leeres Feld zurueck - eine abgeschnittene Datei (Stromausfall
 * mitten im Schreiben) war damit von einer fehlenden nicht zu unterscheiden.
 * Was daraus folgte, ist gemessen: die Werkseinstellung trat ein, das
 * Aktionstoken fehlte also, sk_token() wuerfelte ein neues und schrieb es
 * zurueck - und sk_config_speichern() kopierte die frisch erfundene Datei
 * ueber die INTAKTE Zweitschrift. Einstellungen weg, alle Loxone-Adressen
 * ungueltig, Sicherung vernichtet, kein Wort im Protokoll.
 *
 * Rueckgabe: array(daten, lage) mit lage aus
 *   'fehlt'  - die Datei gibt es nicht (der Normalfall vor der ersten Nutzung)
 *   'leer'   - da, aber leer oder "{}"
 *   'ok'     - gelesen
 *   'kaputt' - da, nicht leer, und kein gueltiges JSON-Objekt
 */
function sk_json_lage($pfad)
{
    clearstatcache(true, $pfad);
    if (!is_file($pfad)) {
        return array(array(), 'fehlt');
    }
    $roh = @file_get_contents($pfad);
    if ($roh === false) {
        // Da, aber nicht lesbar (Rechte). Das ist kein leerer Wert.
        return array(array(), 'kaputt');
    }
    $roh = trim((string) $roh);
    if ($roh === '' || $roh === '{}') {
        return array(array(), 'leer');
    }
    $d = json_decode($roh, true);
    if (!is_array($d)) {
        return array(array(), 'kaputt');
    }
    return array($d, 'ok');
}

/* Fragen 55-59 (Entscheidung des Hausherrn 18.11.2026): unbekannte Eintraege im Block tts verwerfen, den Block pruefen
 * und melden - mit dem Sprachmodul ab 1.4.4 (ansage_block_pruefen(), ansage_block_meldungen()). Bis dahin stand das
 * Verwerfen wortgleich in sieben Linien. Frage 81: nach der Modulregel nur mit function_exists(); ist in diesem Prozess
 * zuerst eine aeltere Abschrift geladen, wird nur der ganze Block geprueft (ohne Verwerfen, ohne die Saetze des Moduls). */

/** Den Block tts pruefen; Rueckgabe in der Form von ansage_block_pruefen(). $pruefen: Pruefung der Linie fuer einen Teilblock. */
function sk_tts_block_pruefen($tts, $pruefen = null)
{
    if (function_exists('ansage_block_pruefen')) {
        return ansage_block_pruefen($tts, sk_ansage_modi(), $pruefen);
    }
    $g = is_array($tts) ? '' : 'KEIN_FELD';
    $p = null;
    if (is_array($tts)) {
        if ($pruefen !== null) {
            $g = (string) call_user_func($pruefen, $tts);
            $p = $g === '' ? $tts : null;
        } else {
            $p = ansage_wert_pruefen($tts, $g, sk_ansage_modi());
        }
    }
    $b = null;
    if ($p !== null) { list($b) = ansage_vervollstaendigen($p, 'aus'); }
    return array('block' => $b, 'roh' => $p !== null ? $tts : null, 'verworfen' => array(),
                 'ungueltig' => $p !== null ? array() : array('tts' => $g), 'grund' => $p !== null ? '' : $g);
}

/** Die Saetze zur Lage (Frage 59), unmaskiert: aus dem Sprachmodul; mit einer aelteren Abschrift nur die Namen. */
function sk_tts_saetze(array $e, array $opt = array())
{
    if (function_exists('ansage_block_meldungen')) {
        return ansage_block_meldungen($e, array('t' => function ($s) { return sk_t($s); }), $opt);
    }
    $n = array_merge(isset($e['verworfen']) && is_array($e['verworfen']) ? $e['verworfen'] : array(),
                     isset($e['ungueltig']) && is_array($e['ungueltig']) ? array_keys($e['ungueltig']) : array());
    return $n ? array('tts: ' . implode(', ', $n)) : array();
}

/** Fragen 58, 59, 77: die Lage einmal je Aenderung ins Protokoll. Der Merker ansage_block_lage.txt im Datenordner traegt
 *  nur das Kennzeichen (keine Namen, keine Werte) und entsteht nur in einem schon vorhandenen Ordner. */
function sk_tts_melden(array $e)
{
    if (!function_exists('ansage_block_kennzeichen')) { return; }
    $d = sk_paths()['datadir'];
    if (!@is_dir($d)) { return; }
    $merk = $d . '/ansage_block_lage.txt';
    $kz = ansage_block_kennzeichen($e);
    $alt = is_file($merk) ? trim((string) @file_get_contents($merk)) : '';
    if ($alt === $kz) { return; }
    if ($kz !== '') { sk_log('Ansage: ' . implode(' ', sk_tts_saetze($e))); }
    @file_put_contents($merk, $kz);
}

function sk_config()
{
    $lage = sk_config_lage();
    return $lage['cfg'];
}

/**
 * Wie sk_config(), gibt aber den ganzen Befund zurueck.
 *
 *   array('cfg' => ..., 'fehlend' => array(schluessel),
 *         'fremd' => array(schluessel), 'abgewiesen' => array(schluessel))
 *
 * 'fehlend'    steht in den Vorgaben, nicht in der Datei  -> kommt aus der Vorgabe
 * 'fremd'      steht in der Datei, nicht in den Vorgaben  -> wirkt NICHT
 * 'tts_lage'   (Frage 59, Sprachmodul 1.4.4) die Lage des Blocks tts in der Form von ansage_block_pruefen(): verworfene
 *              unbekannte Eintraege und jeder ungueltige, gemeldet mit sk_tts_saetze()
 * 'abgewiesen' steht in der Datei, ist aber unzulaessig   -> Vorgabe tritt ein
 *
 * Der Reiter Test nennt alle drei. Ein fremder Schluessel wirkt nicht, und
 * genau das ueberrascht: man hat etwas eingestellt, es steht in der Datei, und
 * es tut nichts.
 */
function sk_config_lage()
{
    /* Der Zwischenspeicher liegt in einem Global, nicht in einer statischen
     * Variablen: er muss nach jedem Schreiben im selben Seitenaufbau
     * verworfen werden koennen, und eine Statik laesst sich von aussen nicht
     * zuruecksetzen. Bis 0.9.12 gab es ihn gar nicht - dafuer stand der
     * Handler fuer das Zurueckspielen HINTER dem Laden der Anzeigewerte, was
     * auf dasselbe hinauslief. */
    if (isset($GLOBALS['sk_cfg_speicher']) && is_array($GLOBALS['sk_cfg_speicher'])) {
        return $GLOBALS['sk_cfg_speicher'];
    }
    $p = sk_paths();
    list($datei, $lage) = sk_json_lage($p['config']);
    $vorgaben = sk_vorgaben();
    $cfg = $vorgaben;
    $fremd = array();
    $abgewiesen = array();
    $sk_tts_lage = array();     // Frage 59
    foreach ($datei as $k => $w) {
        if (!array_key_exists($k, $vorgaben)) {
            $fremd[] = (string) $k;
            continue;
        }
        /* Stamm 1.3.2: die Regeln nach dem Stamm, der Vermerk als Liste. */
        if ($k === 'ansage_regeln') {
            $s4_g = '';
            $s4_r = ansage_regeln_wert($w, $s4_g);
            if ($s4_r !== null) { $cfg['ansage_regeln'] = $s4_r; } else { $abgewiesen[] = 'ansage_regeln'; }
            continue;
        }
        if ($k === 'schaubild') {
            list($cfg['schaubild'], $sk_sbf) = schaubild_block($w);
            if ($sk_sbf) { $abgewiesen[] = 'schaubild'; }
            continue;
        }
        if ($k === 'ansage_token_herkunft') {
            $cfg['ansage_token_herkunft'] = is_array($w) ? $w : array();
            continue;
        }
        if ($k === 'tts') {
            /* Nr. 36 b (seit 0.9.30): der Block der Sprachausgabe nach den Regeln des Moduls
             * (Heimnetz, Token-Form, Ausgabearten ohne audioserver). Fehlende Eintraege bekommen
             * ihre Vorgabe; ein unzulaessiger Block steht unter 'abgewiesen' (nur der Name). */
            /* Frage 46 (Entscheidung des Hausherrn 18.11.2026): ein unbekannter Unterschluessel wird vorher verworfen
             * und genannt (nur der Name, er wirkt nicht); der Block bleibt samt Sprechtoken. Fragen 55/59: seit
             * Sprachmodul 1.4.4 in einem Aufruf (sk_tts_block_pruefen()); die Lage steht unter 'tts_lage'. Frage 76: ein
             * ungueltiger Block gilt als aus - bis 0.9.48 galt die Vorgabe, also ab Werk an. */
            $sk_tts_lage = sk_tts_block_pruefen($w);
            if ($sk_tts_lage['block'] !== null) {
                $cfg['tts'] = $sk_tts_lage['block'];
            } else {
                $abgewiesen[] = 'tts';
                $cfg['tts'] = ansage_block_oder_aus(null);
            }
            continue;
        }
        list($ok, $rein) = sk_wert_pruefen($k, $w);
        if ($ok) {
            $cfg[$k] = $rein;
        } else {
            /* Die Vorgabe steht schon drin. Gemeldet wird trotzdem: eine
             * Datei kann von Hand geschrieben, aus einer Sicherung
             * zurueckgespielt oder aus einer aelteren Fassung uebernommen
             * sein - geprueft wird an beiden Enden. */
            $abgewiesen[] = (string) $k;
        }
    }
    /* DIE VERTAUSCHUNG GILT AUCH BEIM LESEN (O2, Durchgang 01.10.2026).
     * bin/skoda.py setzt temp_min > temp_max seit 0.9.14 auf beide Vorgaben
     * zurueck; diese Seite zeigte bis 0.9.28 die vertauschten Werte an
     * (gemessen 28/17 gegen 16/29 im Dienst - zwei Wahrheiten ueber dieselbe
     * Datei). Jetzt dieselbe Regel, und beide stehen unter 'abgewiesen'. */
    if ((int) $cfg['temp_min'] > (int) $cfg['temp_max']) {
        $cfg['temp_min'] = $vorgaben['temp_min'];
        $cfg['temp_max'] = $vorgaben['temp_max'];
        $abgewiesen[] = 'temp_min';
        $abgewiesen[] = 'temp_max';
    }
    sk_tts_melden($sk_tts_lage);     // Frage 77: einmal je Aenderung ins Protokoll
    $GLOBALS['sk_cfg_speicher'] = array(
        'cfg'        => $cfg,
        'tts_lage'   => $sk_tts_lage,     // Frage 59
        'fehlend'    => array_values(array_diff(array_keys($vorgaben), array_keys($datei))),
        'fremd'      => $fremd,
        'abgewiesen' => $abgewiesen,
        /* Der vierte Topf, seit 0.9.15. 'kaputt' heisst: die Datei ist da und
         * unlesbar. Das ist etwas anderes als 'fehlend' - dort steht nichts,
         * hier steht etwas Falsches, und der Unterschied entscheidet, ob man
         * die Werkseinstellung darueberschreiben darf. */
        'lage'       => $lage,
    );
    return $GLOBALS['sk_cfg_speicher'];
}

/**
 * Den Zwischenspeicher von sk_config_lage() verwerfen.
 *
 * Noetig nach JEDEM Schreiben im selben Seitenaufbau. Gemessen am 27.08.2026
 * an 0.9.12: die Konfigurationsdatei trug nach dem Zurueckspielen die neuen
 * Werte, die Seite zeigte aber das alte Aktionstoken und jedes Feld auf altem
 * Stand - und wer daraufhin auf Speichern drueckte, schrieb sieben von zwoelf
 * Werten wieder zurueck.
 */
function sk_config_zwischenspeicher_leeren()
{
    unset($GLOBALS['sk_cfg_speicher']);
}

/**
 * Fehlende Schluessel EINMAL in die Datei schreiben.
 *
 * ANGELEGT 31.08.2026. Der Unterschied zu dem, was bis 0.9.14 geschah, ist
 * klein und der ganze Punkt:
 *
 *   ergaenzen      - beim LESEN tritt fuer einen fehlenden Schluessel seine
 *                    Vorgabe ein. Die Datei bleibt lueckenhaft, und "fehlt"
 *                    ist von "steht auf dem Vorgabewert" nicht zu
 *                    unterscheiden. Das tat sk_config_lage() schon immer.
 *   vervollstaendigen - fehlt ein Schluessel, wird er einmal MIT seiner
 *                    Vorgabe in die Datei geschrieben. Danach steht da, was
 *                    gilt.
 *
 * Gemessen am 31.08.2026: eine Konfiguration aus 0.9.13 mit zehn Schluesseln
 * blieb nach dem Update bei zehn - die sechzehn spaeter dazugekommenen
 * standen dauerhaft nirgends. Das ist der Zustand JEDER bestehenden Anlage
 * nach einem Update.
 *
 * Was ausdruecklich NICHT geschieht: fremde Schluessel werden nicht entfernt.
 * Sie wirken zwar nicht, aber sie sind die Spur einer Umbenennung oder eines
 * Tippfehlers, und der Reiter Test nennt sie. Ein stilles Wegraeumen waere
 * dieselbe Klasse Fehler wie das stille Ueberschreiben, gegen das der ganze
 * Abschnitt hier gebaut ist.
 *
 * Gerufen wird das nur, wo jemand angemeldet ist - aus der Oberflaeche.
 * Der Miniserver-Endpunkt schreibt nichts.
 *
 * Rueckgabe: die Zahl der nachgetragenen Schluessel.
 */
function sk_config_vervollstaendigen()
{
    $p = sk_paths();
    list($datei, $lage) = sk_json_lage($p['config']);
    if ($lage !== 'ok') {
        // 'fehlt', 'leer' und 'kaputt' gehoeren sk_config_heilen(); hier
        // wuerde ein Schreibvorgang die Heilung ueberholen.
        return 0;
    }
    $fehlend = array();
    foreach (sk_vorgaben() as $k => $v) {
        if (!array_key_exists($k, $datei)) {
            $datei[$k] = $v;
            $fehlend[] = $k;
        }
    }
    if (!$fehlend) {
        return 0;
    }
    if (!sk_json_schreiben($p['config'], $datei, 0600)) {
        return 0;
    }
    sk_config_zwischenspeicher_leeren();
    // Einmal, nicht bei jedem Lauf: nach dem Schreiben fehlt nichts mehr,
    // und die Bedingung oben trifft nicht wieder zu.
    sk_log_zeile('Konfiguration vervollstaendigt, ' . count($fehlend)
               . ' Schluessel nachgetragen: ' . implode(', ', $fehlend));
    return count($fehlend);
}

/**
 * Fehlende oder leere Konfiguration aus der Zweitschrift zurueckholen.
 *
 * AUSGELAGERT 31.08.2026 aus sk_config_lage(). Der Grund ist die AUFRUFSTELLE,
 * nicht die Sache: webfrontend/html/index.php ruft sk_config() als erstes,
 * noch vor der Tokenpruefung - anders geht es nicht, das Sollzeichen steht ja
 * in der Konfiguration. Damit loeste jeder Aufruf aus dem Netz ein mkdir und
 * ein copy im Konfigordner aus, auch ein abgewiesener.
 *
 * Gemessen: skoda.json auf 0 Byte gekuerzt, Zweitschrift mit altem Inhalt
 * daneben, Aufruf mit FALSCHEM Token -> HTTP 403, und danach stand die alte
 * Datei wieder da, samt dem alten Aktionstoken. Wer sein Token neu wuerfelt
 * und alle Adressen im Miniserver nachtraegt, haette das alte damit ohne sein
 * Zutun wieder gueltig gemacht.
 *
 * Gerufen wird die Heilung jetzt nur noch dort, wo jemand angemeldet ist oder
 * das System selbst arbeitet: aus der Oberflaeche und aus postinstall.sh.
 *
 * RUECKGABE SEIT DEM DURCHGANG 01.10.2026 (C8): eine Auskunft statt true/false.
 * Bis 0.9.28 verwarf die Oberflaeche den Rueckgabewert; eine abgeschnittene
 * skoda.json wurde still durch die Zweitschrift ersetzt oder - ohne
 * Zweitschrift - still auf Werkseinstellung mit NEUEM Token gesetzt, und der
 * Reiter Test zeigte gruen (gemessen, Oberflaechenbericht K1/K2).
 *   array('lage' => wie sk_json_lage(), 'aktion' => 'nichts' | 'zweitschrift'
 *         | 'werk' | 'fehlgeschlagen', 'zweitschrift' => Lage der Zweitschrift)
 * 'werk' heisst: die Datei war beschaedigt, eine brauchbare Zweitschrift gibt
 * es nicht - es gelten die Vorgaben, und sk_token() wuerfelt gleich ein neues
 * Token. Die Seite sagt beides (htmlauth/index.php).
 */
function sk_config_heilen()
{
    $p = sk_paths();
    list(, $lage) = sk_json_lage($p['config']);
    $erg = array('lage' => $lage, 'aktion' => 'nichts', 'zweitschrift' => '');
    if ($lage === 'ok') {
        return $erg;
    }

    /* EINE BESCHAEDIGTE DATEI WIRD ZUR SEITE GELEGT, NICHT UEBERSCHRIEBEN.
     *
     * Bis 0.9.14 heilte diese Funktion nur bei 'leer'. Eine abgeschnittene
     * Datei ging als Werkseinstellung durch, und der naechste Schreibvorgang
     * loeschte sie samt Zweitschrift. Jetzt bleibt sie als .kaputt liegen -
     * einmal, nicht bei jedem Aufruf: eine zweite kaputte Datei wuerde die
     * erste ueberschreiben, und die erste ist die interessante. */
    if ($lage === 'kaputt') {
        $ziel = $p['config'] . '.kaputt';
        if (!is_file($ziel)) {
            @copy($p['config'], $ziel);
            @chmod($ziel, 0600);
        }
        sk_log_zeile('Die Konfigurationsdatei war beschaedigt (kein gueltiges JSON). '
                   . 'Sie liegt als ' . basename($ziel) . ', '
                   . (is_file($p['sicherung'])
                      ? 'die Zweitschrift wird zurueckgeholt.'
                      : 'eine Zweitschrift gibt es nicht.'));
    }

    if (!is_file($p['sicherung'])) {
        $erg['aktion'] = $lage === 'kaputt' ? 'werk' : 'nichts';
        $erg['zweitschrift'] = 'fehlt';
        return $erg;
    }

    /* Die Zweitschrift wird GELESEN, nicht kopiert. Eine kaputte Sicherung
     * ueber eine kaputte Datei zu legen hilft niemandem, und ein 'copy'
     * kann nicht sagen, ob der Inhalt taugt. */
    list($gut, $slage) = sk_json_lage($p['sicherung']);
    $erg['zweitschrift'] = $slage;
    if ($slage !== 'ok' || !$gut) {
        sk_log_zeile('Die Zweitschrift ist selbst unbrauchbar (' . $slage . ') - '
                   . 'es wurde nichts zurueckgeholt.');
        $erg['aktion'] = $lage === 'kaputt' ? 'werk' : 'nichts';
        return $erg;
    }
    if (!is_dir($p['configdir'])) {
        @mkdir($p['configdir'], 0775, true);
    }
    if (!sk_json_schreiben($p['config'], $gut, 0600)) {
        $erg['aktion'] = 'fehlgeschlagen';
        return $erg;
    }
    sk_config_zwischenspeicher_leeren();
    sk_log_zeile('Die Konfiguration (' . $lage . ') wurde aus der Zweitschrift zurueckgeholt.');
    $erg['aktion'] = 'zweitschrift';
    return $erg;
}

/**
 * Das Aktionstoken der Zweitschrift - nur GELESEN (C8, Durchgang 01.10.2026).
 *
 * Fuer den unangemeldeten Endpunkt bei beschaedigter skoda.json: er schreibt
 * nichts, darf aber pruefen, ob der Aufrufer das Token kennt, mit dem der
 * Dienst gerade arbeitet (bin/skoda.py liest bei Schaden die Zweitschrift).
 * '' heisst: keine brauchbare Zweitschrift.
 */
function sk_zweitschrift_token()
{
    list($d, $lage) = sk_json_lage(sk_paths()['sicherung']);
    if ($lage !== 'ok' || !isset($d['aktionstoken'])) {
        return '';
    }
    list($ok, $t) = sk_wert_pruefen('aktionstoken', $d['aktionstoken']);
    return $ok ? (string) $t : '';
}

/**
 * Eine JSON-Datei schreiben - ueber eine Nebendatei mit rename().
 *
 * ANGELEGT 31.08.2026. Bis 0.9.14 schrieb sk_config_speichern() unmittelbar
 * mit file_put_contents(). Zwei Loecher, beide gemessen an der Vertragslage
 * der Funktion:
 *
 *   1. Ein Abbruch mitten im Schreiben hinterlaesst eine halbe Datei. Genau
 *      die ist der Ausgangspunkt des Vorfalls oben. Mit Nebendatei und
 *      rename() gibt es nur zwei Zustaende: alte Datei oder neue.
 *   2. file_put_contents() liefert die BYTEANZAHL, nicht true. Eine
 *      Kurzschreibung (volle Karte) ist nicht false und lief bis 0.9.14
 *      als Erfolg durch.
 *
 * Die Nebendatei traegt die Prozessnummer, sonst zerlegen zwei gleichzeitige
 * Schreiber einander. Und die Rechte stehen VOR dem Inhalt: in zugang.json
 * steht ein Passwort im Klartext.
 */
function sk_json_schreiben($ziel, $daten, $rechte = 0644)
{
    $json = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                              | JSON_UNESCAPED_SLASHES);
    // json_encode liefert bei ungueltigem UTF-8 false, und ein blindes
    // Schreiben legte dann eine leere Datei an - und meldete Erfolg.
    if ($json === false) {
        return false;
    }
    $tmp = $ziel . '.tmp.' . getmypid();
    $fh = @fopen($tmp, 'c');
    if ($fh === false) {
        return false;
    }
    @chmod($tmp, $rechte);
    $ok = @ftruncate($fh, 0) && @fwrite($fh, $json) === strlen($json);
    @fflush($fh);
    @fclose($fh);
    if (!$ok || !@rename($tmp, $ziel)) {
        @unlink($tmp);
        return false;
    }
    @chmod($ziel, $rechte);
    return true;
}

function sk_config_speichern($cfg)
{
    $p = sk_paths();
    if (!is_dir($p['configdir'])) {
        @mkdir($p['configdir'], 0775, true);
    }
    /* 0600 SEIT DEM DURCHGANG 01.10.2026 (C9; Regeln/05 "Wer das Aktionstoken
     * in der Konfiguration fuehrt, fuehrt eine 0600-Datei"). Bis 0.9.28
     * standen skoda.json und Zweitschrift mit 0644 da - beide tragen das
     * Aktionstoken, aus dem sich auch das Formularmerkmal ableitet. */
    if (!sk_json_schreiben($p['config'], $cfg, 0600)) {
        return false;
    }
    /* DIE ZWEITSCHRIFT WIRD ERST NACH GELUNGENEM ZURUECKLESEN ERNEUERT.
     *
     * Bis 0.9.14 stand hier ein blindes copy() der eben geschriebenen Datei.
     * War die neue Datei unbrauchbar, war es die Sicherung eine Zeile spaeter
     * auch - beide Staende weg, und das ist der Fall, fuer den es sie gibt. */
    list($zurueck, $lage) = sk_json_lage($p['config']);
    if ($lage === 'ok' && $zurueck) {
        sk_json_schreiben($p['sicherung'], $zurueck, 0600);
    }
    sk_config_zwischenspeicher_leeren();
    return true;
}

/** Die Fassung aus der plugin.cfg, oder ''. */
function sk_fassung()
{
    /* NEU: zuerst LoxBerry selbst fragen.
     *
     * Am Geraet gemessen (07.09.2026): plugininstall.pl liest die
     * plugin.cfg aus dem Auspackordner und loescht sie danach -
     * installiert wird sie NIRGENDWOHIN. Eine Fassungsfunktion, die nur
     * Dateien kennt, gibt auf jeder Installation eine leere Zeichenkette
     * zurueck; im Arbeitsordner faellt das nie auf, weil dort der
     * Archivfall der Kandidatenliste immer trifft.
     *
     * LBSystem::pluginversion() (loxberry_system.php:403) liest die
     * plugindatabase.json und ist die Auskunft von LoxBerry selbst.
     * Die Dateikandidaten darunter bleiben stehen - sie tragen den
     * Auspackordner, und der ist der Pruefstand. */
    if (class_exists('LBSystem', false)
        && method_exists('LBSystem', 'pluginversion')) {
        /* Ueber den Ordnernamen fragen (Regeln/03): ohne Argument haengt die
         * Antwort am ersten eingebundenen Skript - am Geraet gemessen
         * 17.09.2026: aus einem fremden Einstieg (php -r) NULL, mit dem
         * Ordnernamen die installierte Fassung. Installiert liegt diese Datei
         * unter webfrontend/html(auth)/plugins/<ordner>/. */
        $aus = @LBSystem::pluginversion(basename(__DIR__));
        if ($aus !== null && trim((string) $aus) !== '') {
            return trim((string) $aus);
        }
    }
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    $f = '';
    $p = sk_paths();
    foreach (array(dirname(dirname(dirname(__FILE__))) . '/plugin.cfg',
                   $p['home'] . '/config/plugins/' . $p['plugin'] . '/plugin.cfg') as $k) {
        if ($k === '' || !is_file($k)) {
            continue;
        }
        /* Zeilenweise, nicht parse_ini_file: die plugin.cfg traegt Kommentare
         * mit Sonderzeichen und unquotierte Werte. */
        foreach (file($k, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $z) {
            if (preg_match('/^\s*VERSION\s*=\s*([0-9][0-9.]*)/', $z, $m)) {
                $f = $m[1];
                return $f;
            }
        }
    }
    return $f;
}

/**
 * Eine Zeile in die Logdatei des Plugins - fuer Handgriffe der Oberflaeche.
 *
 * WARUM. Bis 0.9.12 schrieb die Oberflaeche NIE ins Protokoll: kein Eintrag,
 * wenn das Aktionstoken neu gewuerfelt, eine Sicherung eingespielt, der Zugang
 * geloescht oder ein Schaltbefehl aus dem Reiter Test abgesetzt wurde. Nach
 * einem fremden Formular (siehe sk_formtoken) oder einem versehentlichen
 * Zurueckspielen gab es damit keine Spur.
 */
function sk_log_zeile($text)
{
    $p = sk_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    $z = '[' . date('Y-m-d H:i:s') . '] OBERFLAECHE '
       . str_replace(array("\r", "\n"), ' ', (string) $text) . "\n";
    @file_put_contents($p['log'], $z, FILE_APPEND);

    /* KAPPUNG - und sie gehoert HIERHER.
     *
     * Bis 0.9.14 kappte nur der Dienst (bin/skoda.py, RotatingFileHandler,
     * 512000 Byte) - dieselbe Datei. Steht der Dienst, waechst skoda.log
     * durch die Oberflaeche unbegrenzt weiter, und log/plugins liegt auf
     * einer Ramdisk.
     *
     * clearstatcache VOR filesize: PHP merkt sich die Groesse aus dem ersten
     * stat() eines Seitenaufbaus. Ohne das Leeren misst die Kappung die
     * Groesse VOR dem eben angehaengten Text - bei einer Datei, die gerade
     * die Grenze reisst, faellt sie damit still aus. */
    clearstatcache(true, $p['log']);
    if ((int) @filesize($p['log']) <= 512000) {
        return;
    }
    $zeilen = @file($p['log']);
    if (!is_array($zeilen)) {
        return;
    }
    /* GEKAPPT WIRD IN DER DATEI, NICHT UEBER EINE NEBENDATEI.
     *
     * Berichtigt 01.09.2026, noch vor der Auslieferung. Der erste Entwurf
     * schrieb eine Nebendatei und benannte sie um - genau der Handgriff, der
     * den Dauerlaeufer sein Protokoll kostet: er haelt seinen Dateizeiger auf
     * die alte Inode und schreibt dort weiter, wo niemand mehr liest.
     *
     * In der Datei zu kuerzen behaelt die Inode. Der Dauerlaeufer hat sie im
     * Anhaengemodus offen (O_APPEND), setzt also vor jedem Schreiben ans
     * Ende - er haengt danach an den gekuerzten Inhalt an, ohne Luecke.
     *
     * Der Preis: waehrend des Kuerzens ist die Datei kurz halb geschrieben.
     * Das ist die kleinere Muenze - eine Protokollzeile, die einmal
     * verstuemmelt aussieht, gegen ein Protokoll, das ab dem Umlauf leer
     * bleibt. */
    $inhalt = implode('', array_slice($zeilen, -200));
    $fh = @fopen($p['log'], 'r+');
    if ($fh === false) {
        return;
    }
    if (@flock($fh, LOCK_EX)) {
        @ftruncate($fh, 0);
        @rewind($fh);
        @fwrite($fh, $inhalt);
        @fflush($fh);
        @flock($fh, LOCK_UN);
    }
    @fclose($fh);
}

/**
 * Zugangsdaten.
 *
 * Eigene Datei mit Rechten 0600, nicht in der Konfiguration, die die
 * Oberflaeche anzeigt. Passwort, Schluessel und S-PIN werden nie zurueckgegeben -
 * nur Laenge bzw. ob eine S-PIN eingetragen und gueltig ist.
 */
function sk_zugang()
{
    $z = sk_json_lesen(sk_paths()['zugang']);
    $spin = array_key_exists('spin', $z) ? $z['spin'] : '';
    return array(
        'email'       => isset($z['email']) ? (string) $z['email'] : '',
        'laenge'      => isset($z['passwort']) ? strlen((string) $z['passwort']) : 0,
        'schluessel'  => isset($z['api_schluessel']) && is_string($z['api_schluessel'])
                         ? strlen(trim($z['api_schluessel'])) : 0,
        'spin'        => $spin !== '' && $spin !== null,
        'spin_gueltig' => sk_spin_pruefen($spin),
    );
}

/** S-PIN der MySkoda-App: genau 4 Ziffern. */
function sk_spin_pruefen($w)
{
    return is_string($w) && preg_match('/^[0-9]{4}\z/', $w) === 1;
}

/** Entfernt nur die S-PIN, aus Datei und Zweitschrift. */
function sk_zugang_spin_loeschen()
{
    $p = sk_paths();
    $ok = true;
    foreach (array($p['zugang'], $p['zugang_sicherung']) as $f) {
        if (!is_file($f)) {
            continue;
        }
        $z = sk_json_lesen($f);
        if (!array_key_exists('spin', $z)) {
            continue;
        }
        unset($z['spin']);
        clearstatcache(true, $f);
        $laenge = (int) @filesize($f);
        if ($laenge > 0) {
            @file_put_contents($f, str_repeat('0', $laenge));
        }
        $ok = sk_json_schreiben($f, $z, 0600) && $ok;
    }
    return $ok;
}

/** API-Schluessel der MySkoda Public API: druckbare Zeichen ohne Leerzeichen. Das Format nennt Skoda nicht. */
function sk_schluessel_pruefen($w)
{
    return is_string($w) && preg_match('/^[\x21-\x7E]{8,512}$/', $w) === 1;
}

/** Entfernt nur Benutzername und Passwort der frueheren Anmeldung (bis 0.9.56), aus Datei und Zweitschrift. */
function sk_zugang_alt_loeschen()
{
    $p = sk_paths();
    $ok = true;
    foreach (array($p['zugang'], $p['zugang_sicherung']) as $f) {
        if (!is_file($f)) {
            continue;
        }
        $z = sk_json_lesen($f);
        if (!array_key_exists('email', $z) && !array_key_exists('passwort', $z)) {
            continue;
        }
        unset($z['email'], $z['passwort']);
        clearstatcache(true, $f);
        $laenge = (int) @filesize($f);
        if ($laenge > 0) {
            @file_put_contents($f, str_repeat('0', $laenge));
        }
        $ok = sk_json_schreiben($f, $z, 0600) && $ok;
    }
    return $ok;
}

/**
 * Speichert die Zugangsdaten.
 *
 * Ein leer zurueckgegebenes Passwortfeld loescht nichts: sonst stuende
 * irgendwann ein leeres Passwort in der Datei, ohne dass es jemand merkt.
 * Genau dieser Fehler hat im ACTi-Plugin 21 vergebliche Anmeldeversuche
 * verursacht.
 */
/* Seit 0.9.58 wieder mit S-PIN (Standheizung); wie der Schluessel: leer heisst behalten. */
function sk_zugang_speichern($email, $passwort, $schluessel = null, $spin = null)
{
    $p = sk_paths();
    if (!is_dir($p['configdir'])) {
        @mkdir($p['configdir'], 0775, true);
    }
    $alt = sk_json_lesen($p['zugang']);
    $neu = array(
        'email'    => $email !== null ? $email : (isset($alt['email']) ? $alt['email'] : ''),
        'passwort' => ($passwort !== null && $passwort !== '')
                      ? $passwort
                      : (isset($alt['passwort']) ? $alt['passwort'] : ''),
        'api_schluessel' => ($schluessel !== null && $schluessel !== '')
                      ? $schluessel
                      : (isset($alt['api_schluessel']) ? $alt['api_schluessel'] : ''),
        'spin'     => ($spin !== null && $spin !== '')
                      ? $spin
                      : (isset($alt['spin']) ? $alt['spin'] : ''),
    );
    if ($neu['email'] === '' && $neu['passwort'] === '') {
        unset($neu['email'], $neu['passwort']);
    }
    if ($neu['spin'] === '') {
        unset($neu['spin']);
    }
    // Rechte VOR dem Inhalt, und ueber eine Nebendatei: hier steht ein
    // Passwort im Klartext, und "schreiben, dann chmod" laesst die Datei fuer
    // die Dauer des Schreibens mit den Vorgaben der umask stehen.
    return sk_json_schreiben($p['zugang'], $neu, 0600);
}

/**
 * Loescht alle Zugangsdaten (Schluessel, S-PIN, fruehere Anmeldung) restlos.
 *
 * Warum das eine eigene Funktion und einen eigenen Schalter braucht:
 * sk_zugang_speichern() behaelt ein leeres Passwortfeld absichtlich bei -
 * sonst stuende irgendwann ein leeres Passwort in der Datei, ohne dass es
 * jemand merkt. Genau diese Vorsicht macht aber den umgekehrten Weg
 * unmoeglich: Wer sich vertippt hat oder das Konto aus der Hand gibt, kam
 * bis 0.9.1 ueber die Oberflaeche nicht mehr an die Daten heran. Loeschen
 * muss man ausdruecklich wollen - deshalb das Haekchen, nicht das leere Feld.
 *
 * Die Datei wird ueberschrieben und dann entfernt. Nur unlink() wuerde den
 * Inhalt auf der Karte stehen lassen, bis der Platz neu vergeben wird.
 *
 * MIT WEG MUSS DIE SICHERUNG. preupgrade.sh legt eine Kopie der
 * Zugangsdatei NEBEN dem Plugin-Konfigordner ab, und postinstall.sh spielt
 * sie zurueck, wenn die richtige Datei fehlt oder leer ist - genau dafuer
 * ist sie da. Wuerde hier nur zugang.json geloescht, stuende das Passwort
 * weiterhin auf der Karte und waere bei der naechsten Neuinstallation
 * wieder da. Ein Loeschen, das nicht loescht, ist schlimmer als keines.
 */
function sk_zugang_loeschen()
{
    $p = sk_paths();
    $ok = true;
    foreach (array($p['zugang'], $p['zugang_sicherung']) as $f) {
        if (!is_file($f)) {
            continue;
        }
        // Der Zwischenspeicher von stat() haelt die erste Antwort fest.
        // Wurde die Datei im selben Seitenaufbau geschrieben - Zugangsdaten
        // speichern und im selben Zug loeschen ist ueber das Formular
        // erreichbar -, ueberschriebe die Schleife sonst die ALTE Laenge und
        // liesse den Rest des Klartexts auf der Karte stehen. Der zweite
        // Parameter beschraenkt das Leeren auf diese Datei.
        clearstatcache(true, $f);
        $laenge = (int) @filesize($f);
        if ($laenge > 0) {
            @file_put_contents($f, str_repeat('0', $laenge));
        }
        $ok = @unlink($f) && $ok;
    }
    return $ok;
}

/**
 * Ist das ein brauchbarer MySkoda-Benutzername? (O4/O8, Durchgang 01.10.2026)
 *
 * EINE Regel fuer das Formular und das Zurueckspielen. Bis 0.9.28 entfernte
 * das Formular Anfuehrungszeichen und Steuerzeichen STILL (o'brien@... wurde
 * als obrien@... gespeichert), und das Zurueckspielen machte aus einer Liste
 * still '' (die gespeicherte Adresse war danach weg). Jetzt: nur Leerraum am
 * Rand wird abgeschnitten (Entscheidung 19), alles andere ist zulaessig oder
 * wird beanstandet. Rueckgabe array(ok, Wert).
 */
function sk_email_pruefen($w)
{
    if (!is_string($w)) {
        return array(false, '');
    }
    $s = trim($w);
    if ($s === '') {
        return array(true, '');
    }
    if (strlen($s) > 254 || preg_match('/[\x00-\x1F\x7F]/', $s)
        || !filter_var($s, FILTER_VALIDATE_EMAIL)) {
        return array(false, $s);
    }
    return array(true, $s);
}

/** Hoechstlaenge des Passworts - dieselbe Grenze fuer Formular und Zurueckspielen (O6). */
function sk_passwort_max()
{
    return 256;
}

/** Zufallstoken fuer den unangemeldeten Endpunkt. */
function sk_token_erzeugen($laenge = 24)
{
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/** Sorgt dafuer, dass ein Token vorhanden ist, und gibt es zurueck. */
function sk_token()
{
    $cfg = sk_config();
    if (trim((string) $cfg['aktionstoken']) === '') {
        $cfg['aktionstoken'] = sk_token_erzeugen();
        sk_config_speichern($cfg);
    }
    return (string) $cfg['aktionstoken'];
}

/* ==================================================================
 * Der Wachposten gegen fremde Formulare
 *
 * WARUM ES IHN BRAUCHT. htmlauth/ schuetzt gegen den unangemeldeten Aufruf -
 * NICHT dagegen, dass der Browser eines ANGEMELDETEN Bedieners ein Formular
 * abschickt, das auf einer fremden Seite steht. Die HTTP-Basic-Anmeldung
 * schickt er dabei automatisch mit; SameSite greift nicht.
 *
 * Bis 0.9.12 gab es hier nichts, und der Kopfkommentar der index.php
 * behauptete trotzdem einen Wachposten. Gemessen am 27.08.2026 an 0.9.12:
 *
 *   POST {token_neu:1}   -> Aktionstoken neu gewuerfelt
 *   POST {log_leeren:1}  -> Protokoll ueberschrieben
 *
 * Danach bekommen saemtliche virtuellen Eingaenge im Miniserver HTTP 403 -
 * die Ueberwachung ist tot, ohne jede Rueckmeldung -, und die Spur ist gleich
 * mit weg. Der Angreifer sieht die Antwort nicht; er braucht sie auch nicht.
 * Derselbe Befund stand 2026 in Docker NG ueber vier Fassungen.
 *
 * DAS MERKMAL wird ABGELEITET, nicht gespeichert. Es gibt damit keinen
 * zweiten Wert, der verlorengehen oder auseinanderlaufen kann, und es wechselt
 * automatisch mit, wenn das Aktionstoken neu gewuerfelt wird.
 * ================================================================== */

function sk_formtoken()
{
    $cfg = sk_config();
    $t = trim((string) $cfg['aktionstoken']);
    // Fail closed: ohne Aktionstoken gibt es kein Merkmal. Ein aus dem
    // Leerstring abgeleiteter Wert waere fuer jeden ausrechenbar und damit
    // kein Schutz, sondern die Behauptung eines Schutzes.
    if ($t === '') {
        return '';
    }
    return hash_hmac('sha256', 'formular-v1', $t);
}

/** Das versteckte Feld fuer jedes Formular. */
function sk_formfeld()
{
    return '<input data-role="none" type="hidden" name="fmt" value="'
         . sk_e(sk_formtoken()) . '">';
}

/**
 * Traegt dieser POST das richtige Merkmal?
 *
 * Der LEERE Fall wird eigens abgefangen: hash_equals('', '') ergibt in PHP
 * TRUE. Wer das Feld nicht vor dem Vergleich auf leer prueft, hat einen
 * Wachposten gebaut, den jeder passiert, der das Feld einfach leer laesst.
 */
function sk_formtoken_ok()
{
    $soll = sk_formtoken();
    if ($soll === '') {
        return false;
    }
    $ist = isset($_POST['fmt']) && is_string($_POST['fmt']) ? (string) $_POST['fmt'] : '';
    if ($ist === '') {
        return false;
    }
    return hash_equals($soll, $ist);
}

/* ---------------- Zwischenspeicher lesen ---------------- */

function sk_loxone()
{
    return sk_json_lesen(sk_paths()['datadir'] . '/loxone.json');
}

function sk_zustand()
{
    return sk_json_lesen(sk_paths()['datadir'] . '/zustand.json');
}

/** Fahrzeuge aus dem Abbild, 1-basiert. */
function sk_fahrzeuge()
{
    $l = sk_loxone();
    return isset($l['fahrzeuge']) && is_array($l['fahrzeuge']) ? $l['fahrzeuge'] : array();
}

/**
 * Alter des Abbilds in Sekunden. Negativ heisst: es gibt keins Brauchbares.
 *
 *   -1  es hat noch nie einen Abruf gegeben
 *   -2  der Zeitstempel liegt in der ZUKUNFT
 *
 * DER ZWEITE FALL IST SEIT 0.9.14 EIGENS BEHANDELT. Bis dahin stand hier
 * max(0, time() - ts), und ein Zeitstempel aus der Zukunft wurde damit zu
 * ALTER=0 - also zum frischestmoeglichen Wert. Zusammen mit OK=1 sah eine
 * Anlage, an der seit Stunden nichts mehr abgerufen wird, in Loxone aus wie
 * eine, die gerade geantwortet hat. Die Ausfallerkennung, auf die dieses
 * Plugin ausdruecklich baut, greift dann nie.
 *
 * Das ist kein erfundener Fall: bin/skoda.py beschreibt ihn selbst - "ein
 * Raspberry ohne Echtzeituhr springt beim ersten Zeitabgleich". Und
 * webfrontend/html/index.php hatte dieselbe Falle fuer den Wert -1 bereits
 * geschlossen ("minus eins ist kleiner als jede Schwelle, ein nie gelaufener
 * Dienst sah also aus wie ein besonders frischer Wert") - eine Ebene tiefer
 * war sie offen geblieben.
 *
 * Die 60 Sekunden Spielraum sind Absicht: eine Sekunde Unterschied zwischen
 * dem schreibenden und dem lesenden Prozess ist normal und kein Uhrensprung.
 */
function sk_alter()
{
    $l = sk_loxone();
    if (!isset($l['ts'])) {
        return -1;
    }
    $alter = time() - (int) $l['ts'];
    if ($alter < -60) {
        return -2;
    }
    return max(0, $alter);
}

/**
 * Die letzten $anzahl Zeilen einer Datei, neueste zuerst.
 *
 * Bis 0.9.1 las die Oberflaeche das ganze Protokoll mit file() ein und warf
 * 95 Prozent davon wieder weg. Nachgemessen an einem 512 kB grossen Protokoll
 * (7521 Zeilen, 400 gewuenscht), PHP 7.4 und 8.1 gleich:
 *
 *   file() + array_reverse   0,3 ms   Spitze 1503 kB
 *   exec("tail -n 400")      1,9 ms   Spitze   79 kB
 *   rueckwaerts mit fseek    0,1 ms   Spitze  167 kB
 *
 * Der Speicherhinweis war also berechtigt, der vorgeschlagene Weg ueber tail
 * aber der schlechteste von dreien: ein Prozessstart kostet mehr, als das
 * Einlesen je gespart hat. Rueckwaerts lesen ist in beidem besser - und
 * braucht keine Shell, die man wieder absichern muesste.
 */
function sk_log_ende($datei, $anzahl = 400, $block = 8192)
{
    $fp = @fopen($datei, 'rb');
    if ($fp === false) {
        return array();
    }
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    $puffer = '';
    $zeilen = array();
    // So lange blockweise nach vorn, bis genug Zeilen beisammen sind. Eine
    // Zeile mehr als noetig, damit die oberste nicht halbiert ausgeliefert wird.
    while ($pos > 0 && count($zeilen) <= $anzahl) {
        $lese = (int) min($block, $pos);
        $pos -= $lese;
        fseek($fp, $pos, SEEK_SET);
        $puffer = fread($fp, $lese) . $puffer;
        $zeilen = explode("\n", $puffer);
    }
    fclose($fp);
    $zeilen = array_values(array_filter(array_map('rtrim', $zeilen), 'strlen'));
    return array_slice(array_reverse($zeilen), 0, $anzahl);
}

/* ---------------- Dienst ---------------- */

function sk_dienst_pid()
{
    $f = sk_paths()['datadir'] . '/dienst.pid';
    if (!is_file($f)) {
        return 0;
    }
    $pid = (int) trim((string) @file_get_contents($f));
    if ($pid <= 0 || !is_dir('/proc/' . $pid)) {
        return 0;
    }
    /* Nummernrecycling ausschliessen: der Prozess muss unser Skript sein.
     *
     * Bis 0.9.10 stand hier strpos($cmd, 'skoda.py'). Der Rahmen war schon
     * richtig - geprueft wird nur die Nummer aus der eigenen PID-Datei, es
     * wird nichts gesucht -, aber die Pruefung selbst zu weich:
     * /proc/<pid>/cmdline enthaelt ALLE Argumente, durch Nullbytes getrennt.
     * Hat die wiederverwendete Nummer einen Editor mit geoeffneter skoda.py
     * erwischt, galt der als laufender Dienst. Die Oberflaeche reihte dann
     * Befehle ein, die niemand abarbeitet, und meldete "eingereiht" statt
     * "laeuft nicht".
     *
     * Verglichen wird jetzt argumentweise gegen den vollen Pfad. Das trifft
     * auch den Fall zweier Exemplare des Plugins: LoxBerry haengt bei
     * Namenskonflikt 01, 02 ... an den Ordnernamen an. */
    $cmd = (string) @file_get_contents('/proc/' . $pid . '/cmdline');
    $argv = explode("\0", $cmd);
    $skript = sk_paths()['bindir'] . '/skoda.py';
    /* Zwei Bedingungen, nicht eine:
     *   argv[1] ist genau unser Skript UND
     *   argv[0] ist ein Python.
     * Die zweite braucht es, weil "nano /pfad/skoda.py" ebenfalls den vollen
     * Pfad als zweites Argument fuehrt. Der Dienst wird immer als
     * "<venv>/bin/python3 <pfad>/skoda.py" gestartet. */
    /* Dritte Bedingung seit 0.9.23: GENAU ZWEI Argumente. Dieselbe Datei
     * laeuft auch als Einmallauf - "skoda.py --wachzeichen" aus
     * cron/cron.01min jede Minute, "skoda.py --selbsttest" aus dem Reiter
     * Test. Beide tragen dasselbe argv[0] und argv[1]; ein Einmallauf ist
     * kein Dienst. cmdline endet auf ein Nullbyte, die leere letzte Zeile
     * zaehlt nicht mit. */
    $echte = array_values(array_filter($argv, function ($a) { return $a !== ''; }));
    if (count($echte) === 2
        && $echte[1] === $skript
        && preg_match('#(^|/)python[0-9.]*$#', $echte[0])) {
        return $pid;
    }
    return 0;
}

function sk_dienst_soll()
{
    return is_file(sk_paths()['datadir'] . '/soll_laufen') ? 1 : 0;
}

/**
 * $befehl ist 'start', 'stop' oder 'restart'. Rueckgabe: array(ok, Ausgabe)
 *
 * Hier und an den drei anderen exec-Stellen stand bis 0.9.1
 * escapeshellcmd($pfad). Das ist nicht dasselbe wie escapeshellarg(): es
 * entschaerft Sonderzeichen, setzt aber KEINE Anfuehrungszeichen - ein
 * Leerzeichen im Pfad bleibt ein Trennzeichen. Nachgestellt mit
 * /tmp/sk/mit ordner/venv/bin/python3:
 *   escapeshellcmd -> Code 127, "sh: 1: /tmp/sk/mit: not found"
 *   escapeshellarg -> Code 0, das Programm lief
 * Im Regelfall ist der Pfad <LoxBerry-Wurzel>/bin/plugins/<name> und enthaelt
 * kein Leerzeichen, der Fehler war also nicht ausloesbar. Geaendert wurde
 * trotzdem: escapeshellarg ist das richtige Werkzeug und kostet nichts.
 */
function sk_dienst($befehl)
{
    if (!in_array($befehl, array('start', 'stop', 'restart'), true)) {
        return array(0, sk_t('MELD.BEFEHL_UNBEKANNT'));
    }
    $skript = sk_paths()['bindir'] . '/dienst.sh';
    if (!is_file($skript)) {
        return array(0, sprintf(sk_t('MELD.DIENSTSH_FEHLT'), $skript));
    }
    $ausgabe = array();
    $code = 0;
    @exec(escapeshellarg($skript) . ' ' . escapeshellarg($befehl) . ' 2>&1', $ausgabe, $code);
    return array($code === 0 ? 1 : 0, implode("\n", $ausgabe));
}

/* ---------------- G8-Zusatz: Testmeldung an SignalBot (Ruecktragen aus VW 0.9.33) ---------------- */

/**
 * Die Zeile des Dienstes "SIGNAL_TEST;ERGEBNIS=<e>;TEXT=<t>" lesen (Rein). Rueckgabe
 * array(Ergebnis, Text) mit Ergebnis angenommen|abgelehnt|keine_antwort|aus|nicht_moeglich.
 * Unbekanntes oder fehlendes Ergebnis zaehlt als nicht_moeglich - nie als angenommen.
 */
function sk_signal_test_lesen(array $zeilen)
{
    foreach ($zeilen as $z) {
        if (preg_match('/^SIGNAL_TEST;ERGEBNIS=([a-z_]+);TEXT=(.*)$/', trim((string) $z), $m)
            && in_array($m[1], array('angenommen', 'abgelehnt', 'keine_antwort', 'aus', 'nicht_moeglich'), true)) {
            return array($m[1], substr($m[2], 0, 200));
        }
    }
    return array('nicht_moeglich', '');
}

/**
 * Testmeldung an SignalBot: der Dienst (skoda.py --signal-test) sendet einen festen Satz an
 * <signal_praefix>/befehl/senden und wartet bis 5 s auf die Quittung der SignalBot-Bruecke.
 * Ab Werk wirkungslos: ist "Meldungen an SignalBot" aus, wird nichts gesendet.
 * Rueckgabe array(Ergebnis, Satz fuer die Oberflaeche).
 */
/** 0.9.54: der Block 'meldung' des gemeinsamen Moduls aus den gespeicherten Schluesseln signal_ein und signal_<anlass>
 *  (Entscheidung des Hausherrn 24.11.2026, F1: Einstellungen uebernehmen) - Sperre wie ab Werk. */
function sk_meld_aus_cfg($cfg)
{
    if (!is_array($cfg)) { return null; }
    $h = array();
    foreach (array('laden_fertig', 'laden_abbruch', 'offen', 'ausfall', 'vorklima', 'kabel') as $a) {
        $h[$a] = (isset($cfg['signal_' . $a]) && (string) $cfg['signal_' . $a] === '1') ? 1 : 0;
    }
    return array('ein' => !empty($cfg['signal_ein']) ? 1 : 0, 'haken' => $h,
                 'sperre_min' => defined('MELD_SPERRE_VORGABE') ? MELD_SPERRE_VORGABE : 60);
}

function sk_signal_test($cfg = null)
{
    if ($cfg === null) {
        $cfg = sk_config(false);
    }
    if (empty($cfg['signal_ein'])) {
        return array('aus', sk_t('SIGNAL.T_AUS'));
    }
    /* 0.9.54 (Entscheidung des Hausherrn 24.11.2026, F1): ueber das gemeinsame Modul (haus/meldung/<ordner>, Quittung). */
    list($ok, $satz) = sk_meld_test();
    return array($ok ? 'angenommen' : 'keine_antwort', $satz);
}

/** Fassung des Python in der virtuellen Umgebung, oder ''. */
function sk_python_fassung()
{
    $py = sk_paths()['bindir'] . '/venv/bin/python3';
    if (!is_file($py)) {
        return '';
    }
    $ausgabe = array();
    @exec(escapeshellarg($py) . ' -c ' . escapeshellarg(
        'import sys; print("%d.%d.%d" % sys.version_info[:3])'
    ) . ' 2>/dev/null', $ausgabe);
    return trim(implode('', $ausgabe));
}

/** Ausgabe von skoda.py --selbsttest. */
function sk_selbsttest()
{
    $p = sk_paths();
    $py = $p['bindir'] . '/venv/bin/python3';
    $skript = $p['bindir'] . '/skoda.py';
    if (!is_file($py) || !is_file($skript)) {
        return sprintf(sk_t('MELD.VENV_FEHLT'), $py, $skript);
    }
    $ausgabe = array();
    @exec(escapeshellarg($py) . ' ' . escapeshellarg($skript) . ' --selbsttest 2>&1', $ausgabe);
    return implode("\n", $ausgabe);
}

/**
 * Die schaltenden Aktionen - an EINER Stelle.
 *
 * Bis 0.9.12 standen sie an dreien, und die drei waren auseinander:
 *
 *   Endpunkt kannte                12
 *   Reiter Loxone nannte als Adresse  7
 *   Reiter Test bot als Knopf         9
 *
 * Undokumentiert waren damit zieltemperatur, scheibe_aus, lueftung_start,
 * lueftung_stop und wecken - fuenf Funktionen, die das Plugin beherrscht und
 * die niemand findet.
 *
 * Je Aktion: Knopfbeschriftung (Reiter Test), Erklaerung (Reiter Loxone und
 * Ausgangsvorlage), der Name des Zusatzwertes ('' = keiner) und ob der Reiter
 * Test einen Knopf dafuer zeigt.
 *
 * Die Knopfbeschriftungen sind die vorhandenen TEST.K_*: sie stehen seit
 * jeher in beiden Sprachdateien und sind dort schon abgestimmt. Eigene
 * Schluessel dafuer zu erfinden haette acht bestehende verwaisen lassen.
 */
function sk_befehle()
{
    return array(
        'klima_start'    => array('TEST.K_KLIMA_EIN',   'SK_BEF.KLIMA_EIN',   'temp',    1),
        'klima_stop'     => array('TEST.K_KLIMA_AUS',   'SK_BEF.KLIMA_AUS',   '',        1),
        'laden_start'    => array('TEST.K_LADEN_EIN',   'SK_BEF.LADEN_EIN',   '',        1),
        'laden_stop'     => array('TEST.K_LADEN_AUS',   'SK_BEF.LADEN_AUS',   '',        1),
        'ladegrenze'     => array('TEST.K_LADEGRENZE',  'SK_BEF.LADEGRENZE',  'prozent', 1),
        'lueftung_start' => array('TEST.K_LUEFT_EIN',   'SK_BEF.LUEFT_EIN',   '',        1),
        'lueftung_stop'  => array('TEST.K_LUEFT_AUS',   'SK_BEF.LUEFT_AUS',   '',        1),
        /* 0.9.58: ohne Knopf im Reiter Test (Eingriff, S-PIN) */
        'standheizung_start' => array('TEST.K_STANDHZ_EIN', 'SK_BEF.STANDHZ_EIN', '',    0),
        'standheizung_stop'  => array('TEST.K_STANDHZ_AUS', 'SK_BEF.STANDHZ_AUS', '',    0),
        'abruf'          => array('TEST.K_ABRUF',       'SK_BEF.ABRUF',       '',        1),
    );
}

/** Befehle bis 0.9.56, die die MySkoda Public API nicht anbietet: Aktion => (Knopf, Erklaerung, Grund). */
function sk_befehle_entfallen()
{
    return array(
        'zieltemperatur' => array('TEST.K_ZIELTEMP',    'SK_BEF.ZIELTEMP',    'LOX.ENTF_ZIELTEMP'),
        'scheibe_ein'    => array('TEST.K_SCHEIBE_EIN', 'SK_BEF.SCHEIBE_EIN', 'LOX.ENTF_SCHEIBE'),
        'scheibe_aus'    => array('TEST.K_SCHEIBE_AUS', 'SK_BEF.SCHEIBE_AUS', 'LOX.ENTF_SCHEIBE'),
        'wecken'         => array('TEST.K_WECKEN',      'SK_BEF.WECKEN',      'LOX.ENTF_WECKEN'),
    );
}

/** MQTT-Themen und Endpunktfelder bis 0.9.56, fuer die die MySkoda Public API keine Quelle hat. */
function sk_entfallen_themen()
{
    return array(
        'fahrzeugN/modell'            => 'SK_MQTT.MODELL',
        'fahrzeugN/aussentemperatur'  => 'SK_MQTT.AUSSEN',
        'fahrzeugN/warnleuchten'      => 'SK_MQTT.WARN',
        'fahrzeugN/warnleuchten_text' => 'SK_MQTT.WARNTEXT',
        'fahrzeugN/inspektion_tage'   => 'SK_MQTT.INSP_TAGE',
        'fahrzeugN/inspektion_km'     => 'SK_MQTT.INSP_KM',
        'fahrzeugN/oelservice_tage'   => 'SK_MQTT.OEL_TAGE',
        'fahrzeugN/oelservice_km'     => 'SK_MQTT.OEL_KM',
        'fahrzeugN/erreichbar'        => 'SK_MQTT.ERREICHBAR',
        'fahrzeugN/zuendung_an'       => 'SK_MQTT.ZUENDUNG',
    );
}

function sk_entfallen_felder()
{
    return array(
        'status'  => array('AUSSEN' => 'SK_FELD.AUSSEN', 'WARN' => 'SK_FELD.WARN',
                           'ERREICH' => 'SK_FELD.ERREICH', 'ZUEND' => 'SK_FELD.ZUEND'),
        'wartung' => array('INSPTAGE' => 'SK_WFELD.INSPTAGE', 'INSPKM' => 'SK_WFELD.INSPKM',
                           'OELTAGE' => 'SK_WFELD.OELTAGE', 'OELKM' => 'SK_WFELD.OELKM',
                           'WARN' => 'SK_WFELD.WARN'),
    );
}

/** Die lesenden Aktionen des Endpunkts. */
function sk_lesende()
{
    return array('status', 'laden', 'wartung', 'position', 'fahrzeuge', 'ladungen', 'roh');
}

/* ---------------- Befehlswarteschlange ----------------
 *
 * Sowohl der Miniserver-Endpunkt als auch der Reiter Test setzen Befehle ueber
 * diese eine Funktion ab. Zwei Kopien derselben Logik laufen zwangslaeufig
 * auseinander.
 *
 * Rueckgabe: array(ok, meldung). ok = 1 erledigt, 0 abgelehnt,
 * 2 eingereiht, aber ohne Antwort in der Wartezeit - also Ergebnis unbekannt.
 * Es wird bewusst kein Erfolg gemeldet, den niemand geprueft hat.
 */
function sk_befehl_absetzen($befehl, $wartezeit = null)
{
    $p = sk_paths();
    $cfg = sk_config();
    if ($wartezeit === null) {
        $wartezeit = (int) $cfg['wartezeit'];
    }
    /* Die Grenzen stehen in sk_regeln() - eine zweite Wahrheit ueber einen
     * zulaessigen Wert ist genau das, was diese Funktion dort ausschliesst. */
    $sk_r = sk_regeln();
    $wartezeit = max($sk_r['wartezeit'][1], min($sk_r['wartezeit'][2], (int) $wartezeit));

    /* Die PID-Pruefung steht HIER und nicht beim Aufrufer.
     *
     * Bis 0.9.12 stand sie nur im Miniserver-Endpunkt; sk_test_aktion() im
     * Reiter Test reihte ohne jede Pruefung ein - obwohl die Pruefzeile
     * darueber im selben Bild zeigte, dass der Dienst nicht laeuft. Die
     * Oberflaeche wartete dann acht Sekunden, meldete "Eingereiht, aber der
     * Dienst hat nicht geantwortet", und die Datei blieb bis zum naechsten
     * Start liegen. Ein klima_start vom Vortag heizte das Auto in der Nacht.
     *
     * Der Kommentar ueber dieser Funktion verspricht seit jeher, dass beide
     * Wege dieselbe Logik benutzen, damit sie nicht auseinanderlaufen -
     * eingeloest ist das erst jetzt. */
    if (sk_dienst_pid() === 0) {
        return array(0, sk_t('ALLG.DIENST_LAEUFT_NICHT'));
    }

    /* UND DIE SPERRE STEHT AUCH HIER - seit 0.9.15.
     *
     * Bis 0.9.14 pruefte nur der Miniserver-Endpunkt 'steuerung_ein'. Die
     * Knoepfe des Reiters Test gingen an ihm vorbei: elf davon wies der
     * Dienst ab, der zwoelfte nicht - 'abruf' wird in bin/skoda.py VOR der
     * Sperre abgearbeitet. Wer den Haken ausgeschaltet hatte, loeste mit
     * "Sofortabruf" weiter vollstaendige Cloud-Durchgaenge aus, waehrend im
     * selben Bild stand: "Die Knoepfe geben deshalb eine Ablehnung zurueck."
     *
     * Drei Stellen, zwei Wahrheiten - jetzt eine. Der Endpunkt fuehrt
     * 'abruf' seit 0.9.13 ausdruecklich unter den schaltenden Aktionen; der
     * Dienst zieht mit derselben Fassung nach. */
    if (empty($cfg['steuerung_ein'])) {
        return array(0, sk_t('ALLG.STEUERUNG_AUS'));
    }

    $ordner = $p['datadir'] . '/befehle';
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return array(0, sprintf(sk_t('MELD.WARTESCHLANGE'), $ordner));
    }
    /* Der Kennung geht die ZEIT voran.
     *
     * Der Dienst arbeitet die Warteschlange mit sorted() ueber die Dateinamen
     * ab. Bis 0.9.12 hiess die Datei nur nach bin2hex(random_bytes(8)) -
     * reiner Zufall. Zwei Befehle aus demselben Zyklus liefen mit halber
     * Wahrscheinlichkeit verkehrt herum: Loxone sendet laden_start, zwei
     * Sekunden spaeter laden_stop, ausgefuehrt wurde stop und dann start -
     * das Auto lud. %014.3f haelt die Stellenzahl bis zum Jahr 2286 gleich,
     * damit die Namensfolge die Zeitfolge bleibt. */
    $kennung = sprintf('%014.3f', microtime(true)) . '-' . bin2hex(random_bytes(8));
    /* Ein Befehl verfaellt. Bis 0.9.12 gab es weder Altersgrenze noch
     * Aufraeumen; eine Befehlsdatei konnte Tage liegen und wurde beim
     * naechsten Start des Dienstes ausgefuehrt. Die Frist ist die Wartezeit
     * plus fuenf Minuten - lange genug fuer einen laufenden Abruf, kurz genug,
     * dass niemand ueberrascht wird. */
    $befehl['ts'] = time();
    $befehl['gueltig_bis'] = time() + $wartezeit + 300;
    $datei = $ordner . '/' . $kennung . '.json';
    $tmp = $datei . '.tmp';
    if (@file_put_contents($tmp, json_encode($befehl)) === false || !@rename($tmp, $datei)) {
        @unlink($tmp);
        return array(0, sprintf(sk_t('MELD.BEFEHL_ABLEGEN'), $datei));
    }
    $antwort = $p['datadir'] . '/antworten/' . $kennung . '.json';
    for ($i = 0; $i < $wartezeit * 10; $i++) {
        if (is_file($antwort)) {
            $a = sk_json_lesen($antwort);
            /* Die Antwort ist verbraucht. Sie wegzuraeumen ist Sache dessen,
             * der sie gelesen hat - der Dienst raeumt nur nach Alter auf, und
             * das erst beim naechsten Befehl. */
            @unlink($antwort);
            return array((int) (isset($a['ok']) ? $a['ok'] : 0),
                         (string) (isset($a['meldung']) ? $a['meldung'] : ''));
        }
        usleep(100000);
    }
    return array(2, sprintf(sk_t('MELD.KEINE_ANTWORT'), (int) $wartezeit));
}

/* ---------------- Verlauf ---------------- */

/**
 * Messpunkte eines Tages.
 *
 * Rueckgabe: array(punkte, art). 'punkte' ist ein Array von
 * array(ts, fuellstand, reichweite), 'art' ist 'soc', 'tank' oder ''.
 *
 * WARUM DIE ART DAZUGEHOERT. Bis 0.9.12 schrieb der Dienst den Ladezustand
 * und ERSATZWEISE den Tankfuellstand in dieselbe Spalte. Bei einem Hybrid,
 * dessen Ladeabruf gelegentlich ausfaellt, standen damit zwei verschiedene
 * Groessen in einer Spalte, und das Diagramm zeichnete sie als eine Linie.
 * Seit 0.9.13 hat die Datei vier Spalten (ts;soc;reichweite;tank); hier wird
 * EINE Reihe fuer den ganzen Tag gewaehlt und mitgesagt, welche.
 *
 * Aeltere Dateien mit drei Spalten bleiben lesbar: dort gilt Spalte 2 als
 * Ladezustand, so wie sie bisher gedeutet wurde.
 */
function sk_verlauf_lesen($nummer, $tag = '')
{
    if ($tag === '') {
        $tag = date('Ymd');
    }
    $f = sk_paths()['datadir'] . '/verlauf/fahrzeug' . (int) $nummer . '_' . $tag . '.csv';
    $soc = array();
    $tank = array();
    if (is_file($f)) {
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $zeile) {
            $c = explode(';', $zeile);
            if (count($c) < 2) {
                continue;
            }
            $ts = (int) $c[0];
            $rw = isset($c[2]) && $c[2] !== '' ? (float) $c[2] : 0;
            if ($c[1] !== '') {
                $soc[] = array($ts, (float) $c[1], $rw);
            }
            if (isset($c[3]) && $c[3] !== '') {
                $tank[] = array($ts, (float) $c[3], $rw);
            }
        }
    }
    if ($soc) {
        return array($soc, 'soc');
    }
    if ($tank) {
        return array($tank, 'tank');
    }
    return array(array(), '');
}

/**
 * Das Ladeprotokoll, neueste Ladung zuerst.
 *
 * $nummer = 0 heisst: alle Fahrzeuge. Geschrieben wird die Datei vom Dienst
 * (ladung_buchen in bin/skoda.py), je abgeschlossenem Ladevorgang eine Zeile.
 */
function sk_ladungen_lesen($nummer = 0, $hoechstens = 200)
{
    $f = sk_paths()['datadir'] . '/ladungen.csv';
    if (!is_file($f)) {
        return array();
    }
    $aus = array();
    $erste = true;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $z) {
        if ($erste) {           // Kopfzeile
            $erste = false;
            continue;
        }
        $c = explode(';', $z);
        if (count($c) < 9) {
            continue;
        }
        if ((int) $nummer > 0 && (int) $c[2] !== (int) $nummer) {
            continue;
        }
        $aus[] = array(
            'beginn' => (int) $c[0], 'ende' => (int) $c[1], 'fahrzeug' => (int) $c[2],
            'vin' => $c[3], 'soc_von' => $c[4], 'soc_bis' => $c[5],
            'dauer_min' => (int) $c[6], 'kw_max' => $c[7], 'ort' => $c[8],
            /* Gruppe 41 (0.9.34): Kosten und Preis hinten - fehlt die Spalte oder ist sie leer: unbekannt. */
            'kosten' => isset($c[9]) ? $c[9] : '', 'preis' => isset($c[10]) ? $c[10] : '',
        );
    }
    $aus = array_reverse($aus);
    return array_slice($aus, 0, max(1, (int) $hoechstens));
}

/**
 * Welche Tage hat dieses Fahrzeug im Verlauf, neueste zuerst?
 *
 * Bis 0.9.12 las die Oberflaeche ausschliesslich date('Ymd') - die
 * Tagesdateien der Vortage lagen da und wurden nie angesehen. Der Aufraeumlauf
 * im Dienst behaelt sie so lange, wie 'verlauf_tage' sagt.
 */
function sk_verlauf_tage($nummer, $hoechstens = 14)
{
    $ordner = sk_paths()['datadir'] . '/verlauf';
    $tage = array();
    foreach (glob($ordner . '/fahrzeug' . (int) $nummer . '_*.csv') ?: array() as $f) {
        if (preg_match('/_([0-9]{8})\.csv$/', $f, $m)) {
            $tage[] = $m[1];
        }
    }
    rsort($tage);
    return array_slice($tage, 0, max(1, (int) $hoechstens));
}

/* ---------------- MQTT-Gateway ----------------
 *
 * Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
 * Es wird nicht nachinstalliert, sondern unter System -> MQTT Gateway
 * eingeschaltet.
 *
 * Mqtt.Brokerhost ist ab Werk auf 'localhost' gesetzt. Eine Pruefung darauf
 * beantwortet also NICHT die Frage, ob Nachrichten ankommen koennen.
 * Massgeblich ist Gatewayautostart.
 */
function sk_mqtt_zustand()
{
    $p = sk_paths();
    $leer = array('gefunden' => 0, 'autostart' => 0, 'fassung' => 0, 'udpport' => 0,
                  'broker' => '', 'brokerport' => '', 'websocket' => '');
    if ($p['home'] === '') {
        return $leer;
    }
    $gen = sk_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) {
        $m = $gen['Mqtt'];
    } elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) {
        $m = $gen['mqtt'];
    }
    if (!$m) {
        return $leer;
    }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) {
            return $m[$gross];
        }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    $auto = $hol('Gatewayautostart', 'gatewayautostart');
    return array(
        'gefunden'   => 1,
        'autostart'  => in_array((string) $auto, array('1', 'true'), true) ? 1 : 0,
        /* Die FASSUNG des MQTT-Gateways, ab Werk 1. Sie entscheidet, was der
         * Anwender eintragen muss: unter V1 jedes Thema von Hand, ab V2
         * erscheint die Themengruppe von selbst in den Subscriptions.
         * 0 heisst "nicht feststellbar" - dann wird nichts behauptet,
         * sondern es werden beide Faelle genannt. */
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'websocket'  => (string) $hol('Websocketport', 'websocketport'),
    );
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an den Ausgabestellen unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1, wo jedes Thema
 * von Hand einzutragen ist. Ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions - der Satz schickte jeden V2-Anwender zu einem
 * Eingabeplatz, den es nicht gibt.
 *
 * Drei Ausgaenge, nicht zwei: ist die Fassung nicht feststellbar, werden
 * BEIDE Faelle genannt statt einer behauptet.
 */
function sk_abo_text()
{
    $m = sk_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    if ($f <= 0) {
        return sk_t('MQTT.ABO_UNBEKANNT');
    }
    $gemessen = ' <span class="sm-mono">'
              . sprintf(sk_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
    return sk_t($f >= 2 ? 'MQTT.ABO_V2' : 'MQTT.ABO_WARNUNG') . $gemessen;
}

/**
 * Der Abo-Hinweis SAMT Kasten - die Farbe gehoert zur Aussage.
 *
 * Bis 0.9.13 stand an beiden Ausgabestellen ein festes
 * <div class="sm-warnung">, auch um den V2-Satz. Eine Warnung, die sagt "hier
 * ist nichts einzutragen", widerspricht sich selbst; die Vorlage
 * (VORLAGE_hausstandard.css.html) sieht dafuer sm-hinweis vor und laesst
 * sm-warnung nur fuer V1 und den unbekannten Fall.
 */
function sk_abo_kasten()
{
    $m = sk_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    $klasse = $f >= 2 ? 'sm-hinweis' : 'sm-warnung';
    return '<div class="' . $klasse . '">' . sk_abo_text() . '</div>';
}


/**
 * Themen, die NIE behalten werden - der Teil hinter dem letzten
 * Schraegstrich. Muss zu MQTT_OHNE_RETAIN in bin/skoda.py passen; der Reiter
 * Test vergleicht beide. Hausstandard seit 03.09.2026 (Regeln/07): Zustaende
 * behalten, Messwerte mit Zeitbezug nicht, das Lebenszeichen nie.
 */
function sk_mqtt_ohne_retain()
{
    return array(
        'ok', 'ts', 'zaehler', 'dienst',                                   // Lebenszeichen
        'ladeleistung_kw', 'ladetempo_kmh', 'restzeit_min', 'aussentemperatur', // Zeitbezug
        'kontingent',
        'empfehlung',                                                      // aus fremdem Messwert
        /* Aussagen des Dienstes ueber sich selbst - nie (Regeln/07 Abschnitt
         * 3, Entscheidungen 18./19.09.2026; seit 0.9.24, messe_retain.sh R9) */
        'fehler_folge', 'fehlertext',
        /* Gruppe 41 (0.9.34): Zustand der Vorklimatisierung - eine Dienstaussage (G5). */
        'vorklima',
        /* Nachtrag 4 (29.10.2026): Restminuten der Klimatisierung - eine Restzeit. */
        'klima_restzeit_min',
        'standheizung_restzeit_min',
    );
}

/** Wird dieses Thema bei eingeschaltetem Haken behalten? */
function sk_mqtt_behalten($thema)
{
    $teile = explode('/', (string) $thema);
    return !in_array(end($teile), sk_mqtt_ohne_retain(), true);
}

/** Alle Themen, die der Dienst veroeffentlicht, mit ihrer Bedeutung. */
function sk_mqtt_themen()
{
    return array(
        /* Das Lebenszeichen. Es geht bei JEDEM Durchgang hinaus, auch bei
         * einer Stoerung - und deshalb steht es oben.
         *
         * Ein virtueller Eingang behaelt seinen letzten Wert, mit Retain sogar
         * ueber jeden Neustart des Miniservers hinweg. Bis 0.9.12 gab es ueber
         * MQTT weder Zeitstempel noch Alter: ein reiner MQTT-Anwender konnte
         * einen Ausfall grundsaetzlich nicht erkennen, waehrend der HTTP-Weg
         * dafuer ALTER fuehrt. Ueber MQTT gibt es kein Alter, nur einen
         * Zeitstempel - der Miniserver rechnet selbst:
         *     Alter = (Loxone-Zeit + 1230768000) - ts
         *
         * status/dienst kommt nicht vom Dienst, sondern vom Minutencron
         * (skoda.py --wachzeichen): ein Dienst, der seinen eigenen Tod melden
         * soll, ist der falsche Zeuge. */
        'status/ok'                   => 'SK_MQTT.S_OK',
        'status/ts'                   => 'SK_MQTT.S_TS',
        'status/zaehler'              => 'SK_MQTT.S_ZAEHLER',
        'status/dienst'               => 'SK_MQTT.S_DIENST',
        'status/fehler_folge'         => 'SK_MQTT.S_FOLGE',
        'status/fehlertext'           => 'SK_MQTT.S_TEXT',
        'status/schluessel_ablauf'    => 'SK_MQTT.S_SCHL_ABLAUF',
        'status/schluessel_tage'      => 'SK_MQTT.S_SCHL_TAGE',
        'empfehlung'                  => 'SK_MQTT.EMPFEHLUNG',
        /* Die beiden alten Themen bleiben: in bestehenden Anlagen liegen
         * virtuelle Eingaenge darauf. Sie wegzunehmen waere eine stille
         * Aenderung an einer fremden Loxone-Konfiguration. */
        'ok'                          => 'SK_MQTT.OK',
        'fahrzeuge'                   => 'SK_MQTT.FAHRZEUGE',
        /* Das Signal JE FAHRZEUG (M3, Durchgang 01.10.2026): fluechtig, in jedem
         * Durchgang - gleichwertig mit OK und ALTER am Endpunkt. */
        'fahrzeugN/ok'                => 'SK_MQTT.FZ_OK',
        'fahrzeugN/ts'                => 'SK_MQTT.FZ_TS',
        'fahrzeugN/soc'               => 'SK_MQTT.SOC',
        'fahrzeugN/reichweite_km'     => 'SK_MQTT.REICHWEITE',
        'fahrzeugN/tank_prozent'      => 'SK_MQTT.TANK',
        'fahrzeugN/kilometerstand'    => 'SK_MQTT.KM',
        'fahrzeugN/verriegelt'        => 'SK_MQTT.VERRIEGELT',
        'fahrzeugN/tueren_offen'      => 'SK_MQTT.TUEREN',
        'fahrzeugN/fenster_offen'     => 'SK_MQTT.FENSTER',
        'fahrzeugN/licht_an'          => 'SK_MQTT.LICHT',
        'fahrzeugN/kofferraum_offen'  => 'SK_MQTT.KOFFER',
        'fahrzeugN/motorhaube_offen'  => 'SK_MQTT.HAUBE',
        'fahrzeugN/klima_an'          => 'SK_MQTT.KLIMA',
        'fahrzeugN/zieltemperatur'    => 'SK_MQTT.ZIELTEMP',
        'fahrzeugN/scheibe_vorn'      => 'SK_MQTT.SCHEIBE_V',
        'fahrzeugN/scheibe_hinten'    => 'SK_MQTT.SCHEIBE_H',
        'fahrzeugN/laedt'             => 'SK_MQTT.LAEDT',
        'fahrzeugN/ladeleistung_kw'   => 'SK_MQTT.LADEKW',
        'fahrzeugN/restzeit_min'      => 'SK_MQTT.RESTZEIT',
        'fahrzeugN/ladegrenze'        => 'SK_MQTT.LADEGRENZE',
        'fahrzeugN/kabel_verbunden'   => 'SK_MQTT.KABEL',
        'fahrzeugN/breite'            => 'SK_MQTT.BREITE',
        'fahrzeugN/laenge'            => 'SK_MQTT.LAENGE',
        'fahrzeugN/in_bewegung'       => 'SK_MQTT.BEWEGUNG',
        /* Ergaenzt mit 0.9.13. Die ersten beiden gibt der Lade-Endpunkt als
         * TEMPO und REICHWBAT aus; ueber MQTT waren sie nicht zu bekommen. */
        'fahrzeugN/ladetempo_kmh'     => 'SK_MQTT.LADETEMPO',
        'fahrzeugN/reichweite_batterie_km' => 'SK_MQTT.REICHWBAT',
        'fahrzeugN/zuhause'           => 'SK_MQTT.ZUHAUSE',
        'fahrzeugN/heim_entfernung_m' => 'SK_MQTT.HEIMENTF',
        /* Gruppe 41 (0.9.34): Vorklimatisierung (fluechtig) und Ladekosten der letzten Ladung zu
         * Hause (behalten, -1 ohne Aussage). */
        'fahrzeugN/vorklima'          => 'SK_MQTT.VORKLIMA',
        'fahrzeugN/ladung_kosten'     => 'SK_MQTT.LADUNG_KOSTEN',
        'fahrzeugN/ladung_preis'      => 'SK_MQTT.LADUNG_PREIS',
        /* Nachtrag 4 (29.10.2026): Restminuten bis die Klimatisierung die Zieltemperatur erreicht
         * (fluechtig; -1 ohne Aussage, 0 erreicht). */
        'fahrzeugN/klima_restzeit_min' => 'SK_MQTT.KLIMA_RESTZEIT',
        'fahrzeugN/kontingent'        => 'SK_MQTT.KONTINGENT',
        /* 0.9.58: Standheizung (Zustaende behalten, Restminuten fluechtig) */
        'fahrzeugN/standheizung_an'   => 'SK_MQTT.STANDHZ_AN',
        'fahrzeugN/standheizung_dauer_s' => 'SK_MQTT.STANDHZ_DAUER',
        'fahrzeugN/standheizung_zieltemperatur' => 'SK_MQTT.STANDHZ_ZIEL',
        'fahrzeugN/standheizung_restzeit_min' => 'SK_MQTT.STANDHZ_REST',
        /* Das Lebenszeichen der Befehlsbruecke (nur mit "Befehle ueber MQTT annehmen"). */
        'status/befehle'              => 'SK_MQTT.STATUS_BEFEHLE',
        /* Texte. Sie werden nur gesendet, wenn sie etwas enthalten: eine
         * leere Nutzlast loescht mit Retain ein behaltenes Thema. */
        'fahrzeugN/kennzeichen'       => 'SK_MQTT.KENNZEICHEN',
        'fahrzeugN/ladezustand'       => 'SK_MQTT.LADEZUSTAND',
        'fahrzeugN/klima_zustand'     => 'SK_MQTT.KLIMAZUSTAND',
        'fahrzeugN/adresse'           => 'SK_MQTT.ADRESSE',
        'fahrzeugN/standheizung_zustand' => 'SK_MQTT.STANDHZ_ZUSTAND',
        'fahrzeugN/standheizung_modus' => 'SK_MQTT.STANDHZ_MODUS',
    );
}

/* ==================================================================
 * Loxone-Vorlagen
 *
 * Nachbau der Bausteine aus LoxBerry::LoxoneTemplateBuilder; das Modul gibt es
 * nur in Perl. Attributreihenfolge, CRLF als Zeilenende und der Tabulator vor
 * den Kindelementen entsprechen dem Original.
 *
 * BERICHTIGT 31.08.2026. Hier stand, der Bau sei "wortgleich uebernommen aus
 * LoxBerry-Plugin-APC-UPS-1.0.0 - nicht neu geschrieben, weil die Fassung
 * dort geprueft ist". Das war er nicht mehr: gegenueber APC-UPS 1.2.4 fehlten
 * am Wurzelelement HintText, als erstes Kindelement <Info templateType>, je
 * Befehlserkennung Unit und HintText, und die Grenzen standen pauschal auf
 * +-2147483647. Der Ausgang trug zusaetzlich ein CmdErrorValue, das in
 * KEINER Ausfuhr und in keinem anderen Plugin des Bestands vorkommt, und ihm
 * fehlte das CmdSep, das 35 Linien fuehren.
 *
 * Die beiden Formen sind jetzt gegen ZWEI unabhaengige Quellen geeicht:
 *   Eingang  ap_xml_virtual_in_http() aus LoxBerry-Plugin-APC-UPS-1.2.4
 *            und die Ausfuhr "VI_Rasenmaeher (LoxBerry-Plugin)_Test.xml"
 *   Ausgang  mower_lib.php aus LoxBerry-Plugin-Robonect-1.1.2 und die
 *            Ausfuhr "VO_Rasenmaeher steuern (LoxBerry-Plugin)_Test.xml"
 * Beide Ausfuhren kommen unveraendert aus Loxone Config und liegen im
 * Arbeitsordner. Attribut fuer Attribut verglichen, vier von vier deckungs-
 * gleich. skoda_pruefen.py haelt das seit demselben Tag nach - es trug bis
 * dahin die ALTE Reihenfolge als Sollwert und meldete sie als "wie im
 * Original".
 * ================================================================== */

function sk_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function sk_xml_virtual_in_http($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp ';
    $o .= 'HintText="' . sk_x(isset($kopf['hint']) ? $kopf['hint'] : '') . '" ';
    $o .= 'Title="' . sk_x($kopf['title']) . '" ';
    $o .= 'Comment="' . sk_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . sk_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . sk_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $min = isset($c['min']) && $c['min'] !== null ? (int) $c['min'] : 0;
        $max = isset($c['max']) && $c['max'] !== null ? (int) $c['max'] : 100;
        $einheit = isset($c['einheit']) ? trim((string) $c['einheit']) : '';
        $unit = $einheit === '' ? '<v.1>' : '<v.1> ' . $einheit;
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . sk_x($c['title']) . '" ';
        $o .= 'Comment="' . sk_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . sk_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        $o .= 'Signed="true" ';
        $o .= 'Analog="true" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="100" ';
        $o .= 'DestValHigh="100" ';
        $o .= 'DefVal="0" ';
        $o .= 'MinVal="' . sk_x($min) . '" ';
        $o .= 'MaxVal="' . sk_x($max) . '" ';
        $o .= 'Unit="' . sk_x($unit) . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * Die Werte des Status-Endpunkts mit Einheit und Bedeutung.
 *
 * Reihenfolge und Namen sind zugleich die Reihenfolge der Befehlserkennungen
 * in der Loxone-Vorlage. Wer hier etwas einfuegt, aendert die Vorlage mit.
 *
 * Je Feld: array(Einheit, Sprachschluessel, Kleinstwert, Groesstwert).
 *
 * DIE BEIDEN GRENZEN SIND SEIT 0.9.14 PFLICHT. Bis dahin schrieb die Vorlage
 * fuer jeden Eingang MinVal="-2147483647" MaxVal="2147483647". Die Hausregel
 * verbietet genau das: "Loxone zieht daraus die Reglergrenzen und die
 * Plausibilitaetspruefung; wer alles offen laesst, verschenkt beides." Ein
 * Ladezustand von 4000 % faellt mit 0..100 auf, mit dem Pauschalwert nicht.
 *
 * Die Zahlen sind physikalisch begruendet, nicht geraten: Prozent 0..100,
 * Schaltwerte 0..1, HEIMENTF bis zum halben Erdumfang, ALTER bis 999999 -
 * das ist der Sentinelwert, den der Endpunkt fuer "noch nie abgerufen"
 * schickt (webfrontend/html/index.php, sk_alter). Eine Grenze, die den
 * eigenen Sentinelwert abschneidet, waere schlimmer als keine.
 */
function sk_status_felder()
{
    return array(
        'SOC'       => array('%',   'SK_FELD.SOC',        0, 100),
        'TANK'      => array('%',   'SK_FELD.TANK',       0, 100),
        'REICHW'    => array('km',  'SK_FELD.REICHW',     0, 2000),
        'KM'        => array('km',  'SK_FELD.KM',         0, 2000000),
        'VERR'      => array('',    'SK_FELD.VERR',       0, 1),
        'TUEREN'    => array('',    'SK_FELD.TUEREN',     0, 10),
        'FENSTER'   => array('',    'SK_FELD.FENSTER',    0, 10),
        'KOFFER'    => array('',    'SK_FELD.KOFFER',     0, 1),
        'HAUBE'     => array('',    'SK_FELD.HAUBE',      0, 1),
        'LICHT'     => array('',    'SK_FELD.LICHT',      0, 1),
        'KLIMA'     => array('',    'SK_FELD.KLIMA',      0, 1),
        'ZIELTEMP'  => array('&deg;C', 'SK_FELD.ZIELTEMP', 10, 30),
        'BEWEG'     => array('',    'SK_FELD.BEWEG',      0, 1),
        /* Angehaengt mit 0.9.13. Neue Felder duerfen ans ENDE: jeder Suchtext
         * traegt seinen eigenen Feldnamen (\i;NAME=\i\v), die Reihenfolge
         * spielt fuer bestehende virtuelle Eingaenge also keine Rolle. Wer
         * mitten in der Liste einfuegt oder umbenennt, zwingt dagegen jeden
         * zum Neuimport - siehe den Kilometerstand in 0.9.11. */
        'ZUHAUSE'   => array('',    'SK_FELD.ZUHAUSE',    0, 1),
        'HEIMENTF'  => array('m',   'SK_FELD.HEIMENTF',   0, 20000000),
        'EMPFEHLUNG'=> array('',    'SK_FELD.EMPFEHLUNG', 0, 1),
        'AUSFAELLE' => array('',    'SK_FELD.AUSFAELLE',  0, 50),
        'ZAEHLER'   => array('',    'SK_FELD.ZAEHLER',    0, 999),
        'ALTER'     => array('s',   'SK_FELD.ALTER',      0, 999999),
        'OK'        => array('',    'SK_FELD.OK',         0, 1),
        /* 0.9.58: hinter ALTER angehaengt */
        'STANDHZ'      => array('',       'SK_FELD.STANDHZ',      0, 1),
        'STANDHZMODUS' => array('',       'SK_FELD.STANDHZMODUS', 0, 2),
        'STANDHZDAUER' => array('s',      'SK_FELD.STANDHZDAUER', 0, 86400),
        'STANDHZZIEL'  => array('&deg;C', 'SK_FELD.STANDHZZIEL',  10, 30),
    );
}

/** Die Werte des Positions-Endpunkts. */
function sk_position_felder()
{
    return array(
        'BREITE'    => array('&deg;', 'SK_PFELD.BREITE',   -90, 90),
        'LAENGE'    => array('&deg;', 'SK_PFELD.LAENGE',   -180, 180),
        'ZUHAUSE'   => array('',      'SK_PFELD.ZUHAUSE',  0, 1),
        'HEIMENTF'  => array('m',     'SK_PFELD.HEIMENTF', 0, 20000000),
        'ALTER'     => array('s',     'SK_PFELD.ALTER',    0, 999999),
        'OK'        => array('',      'SK_PFELD.OK',       0, 1),
    );
}

/** Die Werte des Lade-Endpunkts. */
function sk_laden_felder()
{
    return array(
        'SOC'       => array('%',   'SK_LFELD.SOC',        0, 100),
        'LAEDT'     => array('',    'SK_LFELD.LAEDT',      0, 1),
        'LADEKW'    => array('kW',  'SK_LFELD.LADEKW',     0, 400),
        'TEMPO'     => array('km/h','SK_LFELD.TEMPO',      0, 1000),
        'RESTMIN'   => array('min', 'SK_LFELD.RESTMIN',    0, 10000),
        'LADEGR'    => array('%',   'SK_LFELD.LADEGR',     0, 100),
        'KABEL'     => array('',    'SK_LFELD.KABEL',      0, 1),
        'REICHWBAT' => array('km',  'SK_LFELD.REICHWBAT',  0, 2000),
        'ALTER'     => array('s',   'SK_LFELD.ALTER',      0, 999999),
        'OK'        => array('',    'SK_LFELD.OK',         0, 1),
    );
}

/** Die Werte des Wartungs-Endpunkts. */
function sk_wartung_felder()
{
    return array(
        'KM'        => array('km',  'SK_WFELD.KM',        0, 2000000),
        'ALTER'     => array('s',   'SK_WFELD.ALTER',     0, 999999),
        'OK'        => array('',    'SK_WFELD.OK',        0, 1),
    );
}

/**
 * Der Suchtext eines Feldes fuer den virtuellen Eingang in Loxone.
 *
 * Das Semikolon gehoert DAZU. Ohne es nimmt Loxone die erste Fundstelle,
 * und die kann zu einem anderen Feld gehoeren, dessen Name auf diesen
 * endet. Gemessen an der Antwort des Wartungs-Endpunkts: das Muster
 * \iKM= trifft dort INSPKM=15000, nicht KM=48210. Beide Zahlen sehen aus
 * wie ein Kilometerstand - der Fehler faellt an keiner Stelle auf.
 *
 * Und es gibt diese Funktion, damit der Suchtext an EINER Stelle
 * entsteht. Vorher stand er fuenfmal woertlich da: einmal in der Vorlage
 * und viermal in der Oberflaeche. Vier Kopien einer Regel sind vier
 * Gelegenheiten, sie an einer Stelle zu vergessen.
 */
function sk_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/**
 * Der Rechnername fuer die Adressen - an einer Stelle.
 */
function sk_host()
{
    return isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
}

/**
 * Ein Virtueller AUSGANG samt Befehlen.
 *
 * Nachbau aus LoxBerry::LoxoneTemplateBuilder wie sk_xml_virtual_in_http();
 * dasselbe CRLF, derselbe Tabulator, dieselbe Attributreihenfolge.
 *
 * Bis 0.9.12 gab es nur eine Eingangsvorlage. Die zwoelf Befehle musste jeder
 * von Hand abtippen - und fuenf davon nannte die Oberflaeche gar nicht.
 */
function sk_xml_virtual_out($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . sk_x($kopf['title']) . '" ';
    $o .= 'Comment="' . sk_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . sk_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'CmdInit="" ';
    $o .= 'CloseAfterSend="true" ';
    $o .= 'CmdSep=""';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . sk_x($c['title']) . '" ';
        $o .= 'Comment="' . sk_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'CmdOnMethod="GET" ';
        $o .= 'CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . sk_x($c['cmd']) . '" ';
        $o .= 'CmdOnHTTP="" ';
        $o .= 'CmdOnPost="" ';
        $o .= 'CmdOff="" ';
        $o .= 'CmdOffHTTP="" ';
        $o .= 'CmdOffPost="" ';
        $o .= 'CmdAnswer="" ';
        $o .= 'Analog="' . (empty($c['analog']) ? 'false' : 'true') . '" ';
        $o .= 'Repeat="0" ';
        $o .= 'RepeatRate="0" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

/** Welche Feldliste gehoert zu welcher Vorlagenart? */
function sk_felder_zu_art($art)
{
    switch ($art) {
        case 'laden':    return sk_laden_felder();
        case 'wartung':  return sk_wartung_felder();
        case 'position': return sk_position_felder();
        default:         return sk_status_felder();
    }
}

/**
 * Die anbietbaren Vorlagen. Bis 0.9.12 gab es genau eine - fuer 'status' -,
 * obwohl es fuer laden, wartung und position ebenso Felder und Suchtexte
 * gibt. Und der Knopf stand fest auf Fahrzeug 1: wer zwei Autos hat, sah die
 * Adresse fuer das zweite in der Tabelle und bekam die Datei dafuer nicht.
 */
function sk_vorlagenarten()
{
    return array(
        'status'   => 'LOX.ART_STATUS',
        'laden'    => 'LOX.ART_LADEN',
        'wartung'  => 'LOX.ART_WARTUNG',
        'position' => 'LOX.ART_POSITION',
        'aus'      => 'LOX.ART_AUS',
    );
}

/**
 * Der Name eines virtuellen Eingangs - aus DERSELBEN Rechnung wie in
 * sk_vorlage().
 *
 * ANGELEGT 31.08.2026 aus einem Befund: die Baustein-Liste im Reiter
 * "Einbindung in Loxone" fuehrte ihre zwoelf Namen als Sprachschluessel, die
 * Vorlage baut sie aus der Feldliste. Bei elf stimmten beide ueberein, beim
 * zwoelften nicht - INSPTAGE gehoert zur Wartungsvorlage, und die haengt ihre
 * Art in den Namen. Wer die Tabelle nachbaute, legte einen Baustein an, der
 * nie etwas empfaengt.
 *
 * Zwei Stellen, die dieselbe Zeichenkette zusammensetzen, laufen auseinander.
 * Hier ist es eine.
 */
function sk_eingangsname($feld, $art = 'status', $nummer = 1)
{
    $nummer = max(1, min(99, (int) $nummer));
    return 'SKODA_' . $nummer . ($art === 'status' ? '' : '_' . strtoupper($art))
         . '_' . $feld;
}

/** Vorlage fuer den Import in Loxone Config. Rueckgabe: array(name, inhalt) */
function sk_vorlage($nummer = 1, $art = 'status')
{
    $nummer = max(1, min(99, (int) $nummer));
    if (!array_key_exists($art, sk_vorlagenarten())) {
        $art = 'status';
    }
    if ($art === 'aus') {
        return sk_vorlage_vo($nummer);
    }
    $p = sk_paths();
    $host = sk_host();
    $token = sk_token();
    $cmds = array();
    foreach (sk_felder_zu_art($art) as $feld => $info) {
        // Der Text laeuft gleich durch sk_x() und wuerde dort ein zweites Mal
        // maskiert. Deshalb erst Auszeichnung entfernen und Entitaeten
        // aufloesen - sonst stuende in Loxone Config wortwoertlich
        // 'l&auml;dt' statt 'laedt'.
        $bedeutung = trim(strip_tags(html_entity_decode(sk_t($info[1]), ENT_QUOTES, 'UTF-8')));
        $einheit = trim(strip_tags(html_entity_decode($info[0], ENT_QUOTES, 'UTF-8')));
        /* Der Titel ist der NAME des virtuellen Eingangs in Loxone. Fuer die
         * Statusvorlage bleibt er woertlich, wie er seit 0.9.0 lautet -
         * SKODA_1_SOC und nicht SKODA_1_STATUS_SOC. Ihn zu erweitern haette
         * jede bestehende Anlage zum Neuimport und zum Umbenennen in jedem
         * Baustein gezwungen, und zwar fuer nichts.
         *
         * Die drei NEUEN Arten tragen ihn dagegen mit, und sie muessen es:
         * SOC steht sowohl im Status- als auch im Lade-Endpunkt, ALTER und OK
         * in allen vieren. Ohne die Art im Namen kollidierten sie. */
        /* Einheit und Grenzen wandern seit 0.9.14 MIT in die Vorlage. Die
         * Einheit stand bis dahin nur im Kommentar; in Loxone zeigte der
         * virtuelle Eingang deshalb eine nackte Zahl, und die Einheit fand
         * nur, wer den Kommentar aufklappte. Sie kommt aus derselben Zeile
         * der Feldliste wie der Klammerzusatz im Kommentar - zwei
         * Darstellungen, eine Quelle. */
        $cmds[] = array(
            'title'   => sk_eingangsname($feld, $art, $nummer),
            'comment' => $bedeutung . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            'check'   => sk_check($feld),
            'einheit' => $einheit,
            'min'     => isset($info[2]) ? $info[2] : null,
            'max'     => isset($info[3]) ? $info[3] : null,
        );
    }
    $adresse = 'http://' . $host . '/plugins/' . $p['plugin']
             . '/index.php?token=' . $token . '&aktion=' . $art . '&fahrzeug=' . $nummer;
    /* Wartung traegt seit 0.9.57 nur Kilometerstand, Alter und OK; 3600 s genuegen. */
    $abfrage = $art === 'wartung' ? '3600' : '300';
    return array(
        'skoda_fahrzeug' . $nummer . ($art === 'status' ? '' : '_' . $art) . '.xml',
        sk_xml_virtual_in_http(array(
            'title'   => 'Skoda ' . $nummer . ($art === 'status' ? '' : ' ' . $art),
            'address' => $adresse,
            'polling' => $abfrage,
            'comment' => 'Erzeugt vom LoxBerry-Plugin Skoda Connect (' . date('d.m.Y') . ')',
        ), $cmds),
    );
}

/**
 * Welle Bild 17 (0.9.33, Entwurf Welle 17 sk E9): der Formatplatzhalter des Werts in einem analogen
 * Ausgangsbefehl. Der Endpunkt nimmt temp nur als ganze oder halbe Grad (^[0-9]{1,2}([.,][05])?$) und
 * prozent nur ganzzahlig (^[0-9]{1,3}$). Bis 0.9.32 stand dort das blanke <v>; wie Loxone es formatiert,
 * ist nicht gemessen - mit "80.0" haette der Endpunkt jede Ladegrenze mit 400 abgewiesen. <v.1> traegt
 * eine Nachkommastelle (21.0, 21.5), <v.0> keine - so schreiben es die Hausvorlagen (Dashboard,
 * Fensterbilanz, Marstek) und das LoxBerry-Plugins Musterprojekt. Eine Stelle fuer Vorlage und Reiter.
 */
function sk_befehl_platzhalter($zusatz)
{
    return $zusatz === 'temp' ? '<v.1>' : '<v.0>';
}

/** Der Virtuelle Ausgang mit allen schaltenden Befehlen. */
function sk_vorlage_vo($nummer = 1)
{
    $nummer = max(1, min(99, (int) $nummer));
    $p = sk_paths();
    $token = sk_token();
    $cmds = array();
    foreach (sk_befehle() as $aktion => $b) {
        $pfad = '/plugins/' . $p['plugin'] . '/index.php?token=' . $token
              . '&aktion=' . $aktion;
        if ($aktion !== 'abruf') {
            $pfad .= '&fahrzeug=' . $nummer;
        }
        /* Der Zusatzwert wird als Formatplatzhalter eingesetzt - so traegt
         * Loxone den Wert des Ausgangs ein. Er steht ZULETZT, damit die Adresse
         * auch dann lesbar bleibt, wenn jemand sie von Hand nacharbeitet.
         * Seit 0.9.33 <v.1> bzw. <v.0> statt <v> (sk_befehl_platzhalter()). */
        if ($b[2] !== '') {
            $pfad .= '&' . $b[2] . '=' . sk_befehl_platzhalter($b[2]);
        }
        $cmds[] = array(
            'title'   => 'SKODA_' . $nummer . '_' . strtoupper($aktion),
            'comment' => trim(strip_tags(html_entity_decode(sk_t($b[1]), ENT_QUOTES, 'UTF-8'))),
            'cmd'     => $pfad,
            'analog'  => $b[2] !== '' ? 1 : 0,
        );
    }
    return array(
        'skoda_fahrzeug' . $nummer . '_befehle.xml',
        sk_xml_virtual_out(array(
            'title'   => 'Skoda ' . $nummer . ' Befehle',
            'address' => 'http://' . sk_host(),
            'comment' => 'Erzeugt vom LoxBerry-Plugin Skoda Connect (' . date('d.m.Y') . ')',
        ), $cmds),
    );
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini immer
 * vollstaendig sein.
 *
 * Die Funktion setzt kein sk_paths() voraus, damit derselbe Block in jedes
 * Plugin passt. Der Pfad wird zweistufig gesucht:
 *   installiert: <home>/templates/plugins/<ordner>/lang
 *   Archiv:      <pluginwurzel>/templates/lang
 * ================================================================== */

function sk_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

/**
 * Text zu einem Schluessel 'ABSCHNITT.SCHLUESSEL'.
 *
 * Ist der Schluessel unbekannt, wird er selbst zurueckgegeben - so faellt beim
 * Durchsehen sofort auf, was fehlt, statt dass die Seite leer bleibt.
 */
function sk_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        // Wie in sk_paths() (siehe sk_lbhome(); Faelle B4 und C4).
        $home = sk_lbhome();
        $ordner = basename(dirname(__FILE__));
        $pfad = $home . '/templates/plugins/' . $ordner . '/lang';
        if (!is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . sk_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) {
            $texte = array_replace_recursive($rueck, $texte);
        }
        // INI_SCANNER_RAW liefert die Werte samt der Anfuehrungszeichen
        // zurueck, in die sie in der Datei stehen muessen. Die gehoeren nicht
        // in die Ausgabe.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    $a = $teile[0];
    $s = $teile[1];
    return isset($texte[$a][$s]) ? $texte[$a][$s] : $schluessel;
}


/* ==================================================================
 * Sprachausgabe (Nr. 36 b, Stufe 2, seit 0.9.30)
 *
 * Der Dienst bin/skoda.py erkennt die Anlaesse und ruft bin/sk_ansage.php;
 * dort entsteht der Satz aus der Sprachdatei, gesprochen wird mit der
 * gemeinsamen Sprachausgabe (sprachausgabe.php). Ab Werk ist die Ausgabe aus.
 * ================================================================== */

/** Erlaubte Ausgabearten: alle des Moduls ausser 'audioserver' (die Linie gibt keinen Text an Loxone). Weitere
 *  Ausgabeziele (Tabelle, 'ziele') seit 0.9.34 mit Stamm 1.2.1 - sk_mit_zielen() unten; ohne Tabelle wie bisher. */
function sk_ansage_modi()
{
    /* Gruppe 41 (0.9.34, Sprachmodul 1.2.1, E10): aus ansage_modi() abgeleitet statt abgeschrieben -
     * damit kommen sonos4lox und (ab Modul 1.1.4) sonox dazu. Bis 0.9.33 stand hier eine feste
     * Liste, und Sonos4Lox liess sich nicht waehlen. audioserver bleibt draussen (wie bisher). */
    $m = function_exists('ansage_modi') ? ansage_modi()
        : array('aus', 'musicserver', 'ms4h', 'custom', 'alexang', 'cc4lox');
    $aus = array();
    foreach ($m as $x) {
        if ($x === 'audioserver') {
            continue;
        }
        if ($x === 'sonox' && (!defined('ANSAGE_FASSUNG') || version_compare(ANSAGE_FASSUNG, '1.1.4', '<'))) {
            continue;
        }
        $aus[] = $x;
    }
    return $aus;
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function sk_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1), X-2 mit flachen Schluesseln (name.N): die Felder der Tabelle heissen im
 *  Formular name[N] (N = 2..6, ansage_ziel_feldnamen()). sk_ziele_x2_name() macht daraus name.N (Beanstandung und
 *  Markierung), sk_ziele_x2_post() aus den gesammelten Eingaben wieder das POST der Tabelle (ziele_post). */
function sk_ziele_x2_name($n) {
    return is_string($n) ? (string) preg_replace('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', '$1.$2', $n) : $n;
}
function sk_ziele_x2_post(array $werte) {
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\.([2-9])\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/** Welle Mehrfach-Ziele (0.9.34): die Felder der Tabelle in der Einmalmeldung (X-2), flach name.N fuer N = 2..6 -
 *  nur, wenn die geladene Abschrift die Tabelle kann. */
function sk_ziele_x2_felder()
{
    $f = array();
    if (sk_mit_zielen()) {
        for ($i = 2; $i <= 6; $i++) {
            foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein',
                           'tts_ziel_loeschen') as $n) {
                $f[] = $n . '.' . $i;
            }
        }
    }
    return $f;
}

/** Welle Mehrfach-Ziele (0.9.34): das gemeinsame Stueck e2 protokolliert die Testansage ueber sk_log() - eine Zeile
 *  der Oberflaeche (sk_log_zeile(), Kurzform ohne Text und Token). */
function sk_log($text)
{
    sk_log_zeile($text);
}

/** Optionen fuer Formular-Baustein und Formular-Lesen. */
function sk_ansage_opt()
{
    return array('modi' => sk_ansage_modi());
}

/**
 * Die Anlaesse: Name => array(Konfigschluessel, Beschriftung, Satz). Dieselbe
 * Liste wie ANSAGE_ANLAESSE in bin/skoda.py; die Bruecke nimmt nur diese Namen an.
 */
function sk_ansage_anlaesse()
{
    return array(
        'laden_fertig'  => array('ansage_laden_fertig', 'EINST.L_ANSAGE_LADEN_FERTIG', 'SK_ANSAGE.S_LADEN_FERTIG'),
        'laden_abbruch' => array('ansage_laden_abbruch', 'EINST.L_ANSAGE_LADEN_ABBRUCH', 'SK_ANSAGE.S_LADEN_ABBRUCH'),
        'offen'         => array('ansage_offen', 'EINST.L_ANSAGE_OFFEN', 'SK_ANSAGE.S_OFFEN'),
        'licht'         => array('ansage_licht', 'EINST.L_ANSAGE_LICHT', 'SK_ANSAGE.S_LICHT'),
        'klima'         => array('ansage_klima', 'EINST.L_ANSAGE_KLIMA', 'SK_ANSAGE.S_KLIMA'),
        'ausfall'       => array('ansage_ausfall', 'EINST.L_ANSAGE_AUSFALL', 'SK_ANSAGE.S_AUSFALL'),
        'kabel_vergessen' => array('ansage_kabel_vergessen', 'EINST.L_ANSAGE_KABEL', 'SK_ANSAGE.S_KABEL'),
    );
}

/** Die Schluessel, die mit 0.9.30 dazukamen - eine aeltere Sicherung kennt sie nicht. */
function sk_ansage_neue_schluessel()
{
    $s = array('tts', 'ansage_regeln', 'ansage_token_herkunft');
    foreach (sk_ansage_anlaesse() as $a) {
        $s[] = $a[0];
    }
    return $s;
}

/** Der Block tts, vervollstaendigt (ab Werk 'aus'). Liest nur, schreibt nichts. */
function sk_tts()
{
    $c = sk_config();
    list($t) = ansage_vervollstaendigen(isset($c['tts']) && is_array($c['tts']) ? $c['tts'] : array(), 'aus');
    return $t;
}

/** Der Kontext des Moduls: Webport, Kopfzeile, Ordner fuer <art>_letzte.json, Texte. */
/** Der Block tts aus einer schon gelesenen Konfiguration (Stamm 1.3.2): Ein gespeicherter bleibt, auch 'aus'; ein nie gespeicherter kommt aus den Vorgaben, also ab Werk an. */
function sk_tts_von($cfg)
{
    list($t) = ansage_vervollstaendigen(isset($cfg['tts']) && is_array($cfg['tts']) ? $cfg['tts'] : ansage_werk_block(), 'aus');
    return $t;
}

/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.9.36, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('SK_ANSAGE_HOECHSTALTER')) { define('SK_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function sk_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    $g = '';
    if (isset($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function sk_ansage_warte($fn)
{
    $d = sk_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $f = $d . '/ansage_warte.json';
    $h = @fopen($f, 'c+');
    if ($h === false) { return null; }
    if (!flock($h, LOCK_EX)) { fclose($h); return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    rewind($h);
    ftruncate($h, 0);
    fwrite($h, (string) json_encode($neu));
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
    @chmod($f, 0600);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function sk_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    sk_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; sk_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function sk_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    list($neu, $her2, $g) = ansage_token_abgleich(sk_tts_von($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), sk_ansage_k());
    if (!$g) { return false; }
    $cfg = sk_config();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!sk_config_speichern($cfg)) { return false; }
    sk_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function sk_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(sk_tts_von($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), sk_ansage_k()), sk_ansage_regeln($cfg), sk_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function sk_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    $t = sk_tts_von($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(sk_ansage_vor_ort($cfg), sk_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function sk_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    $k = sk_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(sk_tts_von($cfg), sk_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function sk_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function sk_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = sk_config();
    $k = sk_ansage_k();
    $t = $tts === null ? sk_tts_von($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, sk_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function sk_ansage_senden($jetzt = null)
{
    $d = sk_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen($d . '/ansage_senden.lock', 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = sk_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= SK_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    if ($frisch) {
        $conf = sk_config();
        sk_ansage_token_pflegen($conf);
        $conf = sk_config();
        $a = ansage_regel_sprechen($frisch, sk_tts_von($conf), sk_ansage_regeln($conf), sk_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { sk_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif ($a['regel'] !== 'AUS' && $a['regel'] !== 'KEIN_ZIEL') {
            sk_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg;
}

/** Der Kontext des Moduls. */
function sk_ansage_k()
{
    $p = sk_paths();
    return array(
        'werk' => ansage_werk_modus(),
        'port'   => ansage_webport(($p['home'] !== '' ? $p['home'] : dirname(dirname(__DIR__)))
                                   . '/config/system/general.json'),
        'kopf'   => array('User-Agent: LoxBerry SkodaConnect'),
        'ordner' => @is_dir($p['datadir']) ? $p['datadir'] : '',
        't'      => function ($s) { return sk_t($s); },
        /* B7 (Gruppe 41): Sprechfrist an das Modul 20 s = Frist des Dienstes (ANSAGE_FRIST_S 25 s in
         * bin/skoda.py) minus 5 s. Das Modul wendet sie seit 1.2.1 in jedem Weg an (ansage_frist()). */
        'frist'  => 20,
        /* K_TTS_EINTRAG: den Satz bringt das Modul seit 1.1.2 selbst mit; die Umlenkung auf
         * EINST.SICH_TTS_EINTRAG ist seit 0.9.32 gestrichen (X-10). Ab Werk aus - kein 'werk'. */
    );
}

/**
 * Der Satz zu einem Anlass, aus der Sprachdatei. $name ist der Fahrzeugname
 * aus dem Konto; fehlt er, heisst es "Fahrzeug <nr>". Ladestand und
 * Ladegrenze nur, wenn sie bekannt sind.
 */
function sk_ansage_satz($anlass, $nr, $name, $soc = null, $grenze = null)
{
    $a = sk_ansage_anlaesse();
    if (!isset($a[$anlass])) {
        return '';
    }
    $wer = ($name !== '') ? $name : sprintf(sk_t('SK_ANSAGE.FAHRZEUG_NR'), (int) $nr);
    if ($anlass === 'ausfall') {
        return sk_t('SK_ANSAGE.S_AUSFALL');
    }
    if ($anlass === 'kabel_vergessen') {
        return sprintf(sk_t('SK_ANSAGE.S_KABEL'), $wer, (int) $soc);
    }
    if ($anlass === 'laden_fertig') {
        $s = sprintf(sk_t('SK_ANSAGE.S_LADEN_FERTIG'), $wer);
        return $soc === null ? $s : $s . ' ' . sprintf(sk_t('SK_ANSAGE.S_LADESTAND'), (int) $soc);
    }
    if ($anlass === 'laden_abbruch') {
        if ($soc === null || $grenze === null) {
            return sprintf(sk_t('SK_ANSAGE.S_LADEN_STOERUNG'), $wer);
        }
        return sprintf(sk_t('SK_ANSAGE.S_LADEN_ABBRUCH'), $wer, (int) $soc, (int) $grenze);
    }
    return sprintf(sk_t($a[$anlass][2]), $wer);
}

/**
 * 0.9.46: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul
 * (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des Hausherrn
 * 12.11.2026). Bis 0.9.45 las sk_sicherung_lesen() die Datei selbst; was sie
 * tat, steht jetzt hier als Beschreibung, und die Regeln des Moduls kommen
 * dazu:
 *   - Kennzeichen 'skodaconnect', wie seit 0.9.13 in jeder Sicherung dieser
 *     Linie (gemessen an allen Fassungen 0.9.13 bis 0.9.45 im Arbeitsordner).
 *     Ein Uebersetzer fuer aeltere Sicherungen ist deshalb nicht noetig; eine
 *     Datei ohne oder mit fremdem Kennzeichen wird als Ganzes abgewiesen (bis
 *     0.9.45 nur an ihren unbekannten Schluesseln erkannt).
 *   - Unbekannte Schluessel oben, in tts, in ansage_regeln und im Teil zugang
 *     werden verworfen und mit Namen gemeldet. Bis 0.9.45 wies einer oben, in
 *     tts oder in ansage_regeln die ganze Datei ab, und einer im Teil zugang
 *     fiel still weg.
 *   - Ein leerer Wert ueberschreibt keinen bestehenden (bis 0.9.45 nur das
 *     Aktionstoken; eine leere E-Mail im Teil zugang loeschte die geltende).
 * Wie bisher: jeder Wert durch sk_wert_pruefen() und in dessen Normalform
 * gespeichert, tts durch ansage_wert_pruefen() (eine Datei mit Sprechtoken
 * wird abgewiesen), ansage_regeln durch ansage_regeln_wert(), temp_min <=
 * temp_max; die Schluessel seit 0.9.30 (Sprachausgabe) und 0.9.34/0.9.36
 * (Hausform) duerfen fehlen und behalten den Wert dieser Anlage, alle uebrigen
 * muessen da sein; eine halb gueltige Datei aendert gar nichts. Der Vermerk
 * ansage_token_herkunft kommt nie aus einer Datei.
 *
 * $mit_zugang bestimmt nur den Kopf _hinweis beim Sichern.
 */
function sk_sicherung_beschreibung($mit_zugang = false)
{
    $roh = array('token' => null);     // das Aktionstoken wie in der DATEI (vor Regel 3) - fuer den Hinweis O7
    $tts = array_merge(array_keys(ansage_vorgaben()), ansage_geheim());
    if (sk_mit_zielen()) { $tts[] = 'ziele'; }
    $tts_knoten = in_array('ziele', $tts, true)
        ? array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))) : array();
    $schluessel = array(
        'tts' => sicherung_block($tts, $tts_knoten) + array(
            'sichern' => 'ansage_sicherung_bereinigen',
            'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
                /* Nr. 36 b (seit 0.9.30): eine Sicherung dieses Plugins traegt nie ein Sprechtoken - traegt die
                 * Datei eines (auch als Liste, Zahl oder null), stammt sie nicht aus "Einstellungen sichern" und
                 * wird abgewiesen; die geltenden Sprechtoken bleiben. Gemessen am Block der DATEI, denn Regel 3
                 * setzt ein leeres Feld vorher auf den geltenden Wert. Ausgabeart, Adresse und Vorlage werden
                 * wie im Formular geprueft (Heimnetz). */
                $tm = ansage_sicherung_mangel($roh);
                if ($tm) {
                    return sprintf(sk_t('EINST.SICH_TTS_TOKEN'), htmlspecialchars(implode(', ', $tm), ENT_QUOTES, 'UTF-8'));
                }
                $g = '';
                if (ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, sk_ansage_modi()) === null) {
                    return sprintf(sk_t('EINST.SICH_TTS'),
                        htmlspecialchars(ansage_kennung_text($g, sk_ansage_k()), ENT_QUOTES, 'UTF-8'));
                }
                return '';
            },
            'wandeln' => function ($w) {
                $g = '';
                return ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, sk_ansage_modi());
            }),
        /* S2: ungueltig = abgewiesen, gueltig = in der Form von ansage_regeln_wert() uebernommen. */
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())) + array(
            'pruefen' => function ($w) { $g = ''; return ansage_regeln_wert($w, $g) === null ? sk_t('EINST.SICH_REGELN') : ''; },
            'wandeln' => function ($w) { $g = ''; return ansage_regeln_wert($w, $g); }),
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'sk_t')),
        'zugang' => sicherung_block(array('email', 'passwort', 'api_schluessel', 'spin')),
    );
    /* Jeder einfache Wert wird in der Normalform von sk_wert_pruefen() gespeichert (Zahl als Zahl, Text
     * ohne Rand), wie bis 0.9.45. */
    foreach (array_keys(sk_regeln()) as $s) {
        $schluessel[$s] = array('wandeln' => function ($w) use ($s) { list(, $r) = sk_wert_pruefen($s, $w); return $r; });
    }
    /* Nr. 36 b und Gruppe 41: eine Sicherung von 0.9.29 bzw. 0.9.33/0.9.35 oder frueher kennt diese Schluessel
     * nicht; sie behalten den Wert dieser Anlage, und die Meldung nennt sie. Seit 0.9.46 ebenso empf_alter (seit
     * 0.9.15): eine Sicherung von 0.9.13 oder 0.9.14 wurde bis 0.9.45 deshalb als unvollstaendig abgewiesen
     * (gemessen 12.11.2026 mit Werkzeuge/sicherung_pruefstand.py an 0.9.45). */
    foreach (array_merge(sk_ansage_neue_schluessel(), sk_neue_schluessel_0934(), array('empf_alter', 'vins', 'spin_befehle_ein', 'befehle_mqtt_steuern')) as $s) {
        if (!isset($schluessel[$s])) { $schluessel[$s] = array(); }
        $schluessel[$s]['fehlt'] = 'behalten';
    }
    return array(
        'kennzeichen' => 'skodaconnect',
        'hinweis' => 'Einstellungen des LoxBerry-Plugins Skoda Connect. Enthaelt das '
                   . 'Aktionstoken dieser Anlage'
                   . ($mit_zugang ? ' UND den API-Schluessel der MySkoda Public API samt S-PIN, falls eingetragen' : '')
                   . ' - wie ein Passwort behandeln. Die Sprechtoken der Sprachausgabe sind nie enthalten.',
        /* Die Fassung im Kopf kommt wie bis 0.9.45 aus sk_fassung(): LoxBerry selbst (Plugin-Datenbank ueber
         * LBSystem::pluginversion()), sonst plugin.cfg - keine fuenfte Stelle neben den vier, die
         * Werkzeuge/fassung_setzen.py pflegt. */
        'fassung' => 'sk_fassung',
        'vorgaben' => sk_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft'),
        'teile' => array('zugang' => 'sk_sicherung_zugang_lesen'),
        'teile_jetzt' => array('zugang' => 'sk_sicherung_zugang_jetzt'),
        'pruefen' => function ($k, $w) {
            list($ok) = sk_wert_pruefen($k, $w);
            /* 0.9.54: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($ok && $k === 'mqtt_topic' && is_string($w) && hb_bereich(trim($w)) !== '') {
                return sprintf(sk_t('EINST.SICH_WERT'), htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8')) . ' '
                    . htmlspecialchars(sprintf(sk_t('HAUSBEREICH.SICH_W'), hb_bereich(trim($w))), ENT_QUOTES, 'UTF-8');
            }
            return $ok ? '' : sprintf(sk_t('EINST.SICH_WERT'), htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'));
        },
        /* Die Grenzen, die kein einzelner Wert kennt. */
        'quer' => function ($neu) {
            if (isset($neu['temp_min'], $neu['temp_max']) && (int) $neu['temp_min'] > (int) $neu['temp_max']) {
                return array(array('temp_min', sk_t('EINST.FEHLER_TEMP_TAUSCH')));
            }
            return array();
        },
        'vorbehandeln' => function ($bereit, $jetzt, $daten) use (&$roh) {
            $roh['token'] = (is_array($daten) && array_key_exists('aktionstoken', $daten)) ? $daten['aktionstoken'] : null;
            /* O7 (Durchgang 01.10.2026), wie bisher: ein Token aus lauter Leerraum heisst ebenfalls "keins
             * gesichert" - das geltende bleibt (die leere Zeichenkette faengt Regel 3 des Moduls ab). */
            if (is_string($roh['token']) && $roh['token'] !== '' && trim($roh['token']) === ''
                && isset($jetzt['aktionstoken']) && is_string($jetzt['aktionstoken'])) {
                $bereit['aktionstoken'] = $jetzt['aktionstoken'];
            }
            return $bereit;
        },
        'roh' => function () use (&$roh) { return $roh; },
        /* Modul 1.2.9 (Bauform des Hausherrn 15.11.2026): die geltende Konfiguration samt der Schluessel aus der Datei,
         * die diese Fassung nicht kennt - oben und im Block tts. sk_config() sortiert sie aus; das Modul sah sie nie, und
         * sie fielen beim Zurueckspielen still weg. Jetzt fallen sie weiter weg und werden mit Namen genannt. */
        'jetzt' => function () use ($tts) {
            $c = sk_config();
            list($d) = sk_json_lage(sk_paths()['config']);
            if (isset($c['tts'], $d['tts']) && is_array($c['tts']) && is_array($d['tts'])) {
                $c['tts'] += array_diff_key($d['tts'], array_flip($tts));
            }
            return $c + $d;
        },
        't' => 'sk_t',
    );
}

/** 0.9.46: Die Zugangsdaten fuer Sicherung und Regel 3, ungekuerzt aus zugang.json. */
function sk_sicherung_zugang_jetzt()
{
    $z = sk_json_lesen(sk_paths()['zugang']);
    return array(
        'email'    => isset($z['email']) ? (string) $z['email'] : '',
        'passwort' => isset($z['passwort']) ? (string) $z['passwort'] : '',
        'api_schluessel' => isset($z['api_schluessel']) ? (string) $z['api_schluessel'] : '',
        'spin'     => isset($z['spin']) ? (string) $z['spin'] : '',
    );
}

/**
 * Der Teil "zugang" einer Sicherung (nur mit dem Haken beim Sichern). Er
 * gehoert NICHT in die Konfiguration, sondern in zugang.json (0600).
 * Rueckgabe fuer das Sicherungsmodul: array(Zugangsdaten|null,
 * Beanstandungen[]). Unbekannte Felder hat das Modul schon verworfen und
 * genannt; ein leeres Feld traegt den geltenden Wert (Regel 3).
 *
 * JEDES FELD TYPGEPRUEFT (O8, Durchgang 01.10.2026), wie bisher: bis 0.9.28
 * wurde eine Liste in zugang.email oder zugang.passwort still zu '' - mit
 * 0 Beanstandungen, und die gespeicherte Adresse war danach geloescht. Jeder
 * Wert, der kein Text ist, ist eine Beanstandung, und es gilt nichts aus der
 * Datei. Dieselbe Regel wie im Formular (sk_email_pruefen, sk_passwort_max).
 * Ein fehlendes Feld heisst seit 0.9.46 "unveraendert" (null an
 * sk_zugang_speichern()); bis 0.9.45 wurde eine fehlende E-Mail zu ''.
 */
function sk_sicherung_zugang_lesen($w)
{
    if (!is_array($w)) {
        return array(null, array(sprintf(sk_t('EINST.SICH_WERT'), 'zugang')));
    }
    $mangel = array();
    $email = null;
    $pw = null;
    $schl = null;
    $spin = null;
    if (array_key_exists('spin', $w)) {
        if (!is_string($w['spin']) || ($w['spin'] !== '' && !sk_spin_pruefen($w['spin']))) {
            $mangel[] = sprintf(sk_t('EINST.SICH_WERT'), 'zugang.spin');
        } else {
            $spin = $w['spin'];
        }
    }
    if (array_key_exists('api_schluessel', $w)) {
        if (!is_string($w['api_schluessel']) || ($w['api_schluessel'] !== '' && !sk_schluessel_pruefen($w['api_schluessel']))) {
            $mangel[] = sprintf(sk_t('EINST.SICH_WERT'), 'zugang.api_schluessel');
        } else {
            $schl = $w['api_schluessel'];
        }
    }
    if (array_key_exists('email', $w)) {
        list($ok_e, $email) = sk_email_pruefen($w['email']);
        if (!$ok_e) {
            $mangel[] = sprintf(sk_t('EINST.SICH_WERT'), 'zugang.email');
        }
    }
    if (array_key_exists('passwort', $w)) {
        if (!is_string($w['passwort']) || strlen($w['passwort']) > sk_passwort_max()) {
            $mangel[] = sprintf(sk_t('EINST.SICH_WERT'), 'zugang.passwort');
        } else {
            $pw = $w['passwort'];
        }
    }
    return $mangel ? array(null, $mangel)
        : array(array('email' => $email, 'passwort' => $pw, 'api_schluessel' => $schl, 'spin' => $spin), array());
}

/**
 * 0.9.46: Vor dem Speichern (Rueckruf 'vorbereiten' des Moduls). Das Modul
 * beginnt bei den Vorgaben; der Vermerk ansage_token_herkunft nimmt hier den
 * Wert dieser Anlage an. Der Block tts wird wie bis 0.9.45 vervollstaendigt:
 * fehlt die Liste der weiteren Ziele (Datei einer aelteren Fassung), gelten
 * die jetzigen (Spaetliste, genannt); fehlende Felder nehmen den geltenden
 * Wert; die geltenden Sprechtoken bleiben. Rueckgabe: array(Konfiguration,
 * Spaetliste).
 */
function sk_sicherung_vorbereiten(array $neu, array $jetzt, array $r)
{
    if (array_key_exists('ansage_token_herkunft', $jetzt)) {
        $neu['ansage_token_herkunft'] = $jetzt['ansage_token_herkunft'];
    }
    $spaet = array();
    $tj = sk_tts();
    if (!in_array('tts', $r['fehlt_behalten'], true) && is_array($neu['tts'])) {
        $t = $neu['tts'];
        if (function_exists('ansage_sicherung_spaet')) {
            list($t, $spaet) = ansage_sicherung_spaet($t, is_array($tj) ? $tj : null);
        }
        list($t) = ansage_vervollstaendigen($t + (is_array($tj) ? $tj : array()), 'aus');
        $neu['tts'] = ansage_sicherung_tokens_behalten($t, $tj);
    }
    return array($neu, $spaet);
}

/**
 * Die Sicherungsdatei bauen.
 *
 * Drei Dinge, die bis 0.9.12 fehlten:
 *
 * 1. EIN LESBARER KOPF MIT DATUM. Wer die Datei in einem Jahr findet, muss
 *    erkennen koennen, was sie ist.
 * 2. GESIEBT AUS DEN VORGABEN, nicht die gelesene Konfiguration ausgegeben.
 *    Sonst kann ein Schluessel in die Datei geraten, den die Leseseite
 *    danach ablehnt - das Plugin verweigerte seine eigene Sicherung.
 * 3. DIE ZUGANGSDATEN, wenn der Bediener es will. sk_config() kennt weder
 *    E-Mail noch Passwort, die wohnen in zugang.json. Ohne sie waere der
 *    erklaerte Zweck, der Umzug auf einen zweiten LoxBerry, nicht erfuellbar.
 *    Der Bediener entscheidet, und der Dateiname sagt es mit.
 *
 * 0.9.46: Kopf und Inhalt baut das gemeinsame Sicherungsmodul
 * (sicherung_bauen()) nach sk_sicherung_beschreibung(): _hinweis, _plugin =
 * 'skodaconnect' (wie seit 0.9.13), _fassung, _stand; dahinter alle
 * Einstellungen in der Reihenfolge der Vorgaben samt Aktionstoken, mit dem
 * Haken der Teil "zugang". Der Vermerk ansage_token_herkunft und die
 * Sprechtoken bleiben draussen. X-3 wie bisher: wuerde das eigene
 * Zurueckspielen die Datei abweisen, sagt es der Kopf (_warnung, nur Namen);
 * geliefert wird sie trotzdem. $pruefen bleibt der Form halber; das Modul
 * prueft immer. json_encode kann scheitern - dann '' und der Aufrufer meldet
 * einen Fehler, statt eine 0-Byte-Datei zu liefern.
 */
function sk_sicherung_schreiben($mit_zugang = false, $pruefen = true)
{
    return sicherung_json(sk_sicherung_daten($mit_zugang));
}

/** 0.9.46: Die Sicherung als Feld (Kopf und Inhalt, mit dem Haken samt Zugangsdaten). */
function sk_sicherung_daten($mit_zugang = false)
{
    $teile = $mit_zugang ? array('zugang' => sk_sicherung_zugang_jetzt()) : array();
    return sicherung_bauen(sk_sicherung_beschreibung($mit_zugang), sk_config(), $teile);
}

/**
 * Welche Werte der Sicherung wuerde das Zurueckspielen beanstanden? (X-3)
 * Leer heisst: keiner. Gerechnet seit 0.9.46 mit der Pruefung des
 * Sicherungsmoduls (sicherung_selbstpruefung()) an genau der Datei, die
 * "Einstellungen sichern" liefert. Nur Namen, nie Werte.
 */
function sk_sicherung_maengel($mit_zugang = false)
{
    $b = sk_sicherung_beschreibung($mit_zugang);
    $cfg = sk_config();
    $daten = sk_sicherung_daten($mit_zugang);
    unset($daten['_warnung']);
    $namen = array();
    foreach (sicherung_selbstpruefung($b, $daten, $cfg) as $n) {
        $namen[] = ($n === '-') ? 'json' : $n;
    }
    return array_values(array_unique($namen));
}

/* ==================================================================
 * Die Einmalmeldung fuer PRG (O1, Durchgang 01.10.2026)
 *
 * Jeder POST-Handler der Oberflaeche endet mit einer Umleitung (303,
 * Regeln/04; Entscheidung 19). Was er zu sagen hat, reist in dieser Datei:
 * 0600 im Datenordner, hoechstens 120 s gueltig, gelesen und geloescht nur
 * beim folgenden GET. Bis 0.9.28 wurde nach jedem POST unmittelbar gerendert:
 * F5 nach einem Schaltknopf im Reiter Test legte einen zweiten Befehl an
 * (gemessen: zwei Befehlsdateien laden_start), und F5 nach "Token neu" zeigte
 * eine Angriffswarnung.
 * ================================================================== */
function sk_flash_datei()
{
    return sk_paths()['datadir'] . '/einmalmeldung.json';
}

function sk_flash_schreiben($inhalt)
{
    $inhalt['zeit'] = time();
    $d = dirname(sk_flash_datei());
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    return sk_json_schreiben(sk_flash_datei(), $inhalt, 0600);
}

function sk_flash_lesen()
{
    $f = sk_flash_datei();
    clearstatcache(true, $f);
    if (!is_file($f)) {
        return array();
    }
    list($d, $lage) = sk_json_lage($f);
    @unlink($f);
    if ($lage !== 'ok' || !isset($d['zeit']) || abs(time() - (int) $d['zeit']) > 120) {
        return array();
    }
    return $d;
}

/* ==================================================================
 * Gruppe 41 (0.9.34): Hausform - Gateway V2, Befehlsbruecke 1.0.2,
 * endpunkt_ein, Haus-Themen. Bauvorschrift
 * Pruefung-Durchgang-2026-09-29/wz_bild/GRUPPE41_BAUVORSCHRIFT.md (G1-G3, 2.2),
 * Vorlage AudiConnect 0.9.30 (au_v2_*, au_befehl_annehmen(), au_bruecke_*),
 * MGiSmart 1.1.28 und Renault NG 2.1.20.
 * ================================================================== */

/** Die Schluessel, die mit 0.9.34 dazukamen - eine aeltere Sicherung kennt sie nicht; die Anlage behaelt ihren Wert. */
/* ---------------- Sammelthemen haus/fahrzeug (Regeln/07, Vorbild MGiSmart 1.1.31) ---------------- */

/** Die Zeile im Reiter Test: array(Stand 1|0|-1, Text). Liest nur die Merker des Dienstes, nennt keinen Wert. 0: fremder Zaehler unter einem eigenen Stamm. */
function sk_sammel_lage($cfg)
{
    if (empty($cfg['haus_fahrzeug_ein'])) {
        return array(-1, sk_t('EINST.A_HAUS_FAHRZEUG_AUS'));
    }
    $fr = array();
    foreach (array_keys(sk_json_lesen(sk_paths()['datadir'] . '/haus_fahrzeug_fremd.json')) as $s) {
        if (is_string($s) && strpos($s, 'haus/fahrzeug/') === 0) { $fr[] = substr($s, strlen('haus/fahrzeug/')); }
    }
    if ($fr) {
        return array(0, sprintf(sk_t('EINST.A_HAUS_FAHRZEUG_FREMD'), implode(', ', $fr)));
    }
    $m = sk_json_lesen(sk_paths()['datadir'] . '/haus_fahrzeug.json');
    $namen = array();
    if (isset($m['fahrzeuge']) && is_array($m['fahrzeuge'])) {
        foreach ($m['fahrzeuge'] as $e) {
            if (is_array($e) && isset($e['stamm']) && is_string($e['stamm'])) { $namen[] = substr($e['stamm'], strlen('haus/fahrzeug/')); }
        }
    }
    return $namen ? array(1, sprintf(sk_t('EINST.A_HAUS_FAHRZEUG'), implode(', ', $namen))) : array(-1, sk_t('EINST.A_HAUS_FAHRZEUG_NOCH'));
}

function sk_neue_schluessel_0934()
{
    return array('befehle_mqtt_ein', 'endpunkt_ein', 'abfahrt_fahrzeug', 'haus_abfahrt_ein',
                 'vorklima_anwesend_ein', 'vorklima_wetter_ein', 'vorklima_kalt_unter', 'vorklima_heiss_ueber',
                 'ankunft_ein', 'ankunft_quelle', 'haus_strompreis_ein', 'ladeempf_quelle', 'signal_ein',
                 'signal_praefix', 'signal_laden_fertig', 'signal_laden_abbruch', 'signal_offen',
                 'signal_ausfall', 'signal_vorklima',
                 /* 0.9.36 */ 'haus_fahrzeug_ein', 'kabel_soc', 'kabel_uhr', 'kabel_abfahrt_min', 'signal_kabel',
                 'vorklima_min_soc', 'vorklima_nur_kabel');
}

/** Kontingent und Schluesselablauf, wie Dienst und Schluesseltest sie in data/.../kontingent.json fuehren. */
function sk_kontingent_lesen()
{
    $d = sk_json_lesen(sk_paths()['datadir'] . '/kontingent.json');
    return is_array($d) ? $d : array();
}

function sk_schluessel_ablauf()
{
    $d = sk_kontingent_lesen();
    $t = isset($d['schluessel_ablauf']) && is_numeric($d['schluessel_ablauf']) ? (int) $d['schluessel_ablauf'] : 0;
    return $t > 0 ? $t : 0;
}

function sk_schluessel_tage($ablauf)
{
    return (int) floor(($ablauf - time()) / 86400);
}

function sk_schluessel_warntage()
{
    return 14;
}

/** Die VINs der bisherigen Zuordnung (zustand.json, Fassung bis 0.9.56), nach Fahrzeugnummer, als Vorschlag. */
function sk_vins_vorschlag()
{
    $z = sk_zustand();
    if (!isset($z['vin_nummern']) || !is_array($z['vin_nummern'])) {
        return '';
    }
    $karte = array();
    foreach ($z['vin_nummern'] as $vin => $nr) {
        if (preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', (string) $vin) && is_numeric($nr)) {
            $karte[(string) $vin] = (int) $nr;
        }
    }
    asort($karte);
    return implode(',', array_slice(array_keys($karte), 0, 9));
}

/** Eine echte Abfrage je VIN ueber skoda.py --schluessel-test. Rueckgabe: array(Rueckgabewert, Zeilen). */
function sk_schluessel_test()
{
    $p = sk_paths();
    $py = $p['bindir'] . '/venv/bin/python3';
    $skript = $p['bindir'] . '/skoda.py';
    if (!is_file($py) || !is_file($skript)) {
        return array(-1, array(array('ERGEBNIS' => 'nicht_moeglich',
            'TEXT' => sprintf(sk_t('MELD.VENV_FEHLT'), $py, $skript))));
    }
    $aus = array();
    $rc = 0;
    @exec(escapeshellarg($py) . ' ' . escapeshellarg($skript) . ' --schluessel-test 2>/dev/null', $aus, $rc);
    $zeilen = array();
    foreach ($aus as $z) {
        if (strpos($z, 'SCHLUESSELTEST;') !== 0) {
            continue;
        }
        $felder = array();
        foreach (explode(';', substr($z, 15)) as $teil) {
            $kv = explode('=', $teil, 2);
            if (count($kv) === 2) {
                $felder[$kv[0]] = $kv[1];
            }
        }
        $zeilen[] = $felder;
    }
    if (!$zeilen) {
        $zeilen[] = array('ERGEBNIS' => 'keine_antwort', 'TEXT' => sk_t('TEST.A_SCHLTEST_LEER'));
        $rc = $rc ? $rc : 1;
    }
    return array((int) $rc, $zeilen);
}

/** Ist ein API-Schluessel eingetragen? */
function sk_zugang_da()
{
    $z = sk_zugang();
    return $z['schluessel'] > 0;
}

/**
 * Die Zeichenketten eines Tupels NAME = ( ... ) aus bin/skoda.py, oder null.
 * Seit 0.9.34 hier (vorher in sk_test.php): die Hakenliste (G1) liest dieselben
 * Tupel, nach denen der Dienst sendet. Kommentare zeilenweise weg, dann bis zur
 * Klammer am ZEILENANFANG (Berichtigung 0.9.21: ein "(TEMPO, REICHWBAT)" im
 * Kommentar brach den Ausdruck ab). Seit 0.9.34 mit '/' (MQTT_OBEN: status/ok).
 */
function sk_py_tupel($quelle, $name)
{
    if (!preg_match('/^' . preg_quote($name, '/') . '\s*=\s*(?:frozenset\()?\((.*?)^\)/ms', $quelle, $m)) {
        return null;
    }
    $rumpf = preg_replace('/#[^\n]*/', '', $m[1]);
    if (!preg_match_all('#"([a-z0-9_/]+)"#', $rumpf, $t)) {
        return array();
    }
    return $t[1];
}

/** bin/skoda.py - installiert oder neben der Oberflaeche (Proben, Linienpruefer). '' = nicht gefunden. */
function sk_dienst_quelle()
{
    foreach (array(sk_paths()['bindir'] . '/skoda.py', dirname(dirname(__DIR__)) . '/bin/skoda.py') as $f) {
        if (is_file($f)) {
            return $f;
        }
    }
    return '';
}

/* ---------------- G1: MQTT-Gateway V2 ---------------- */

/** Der Name, den das MQTT-Gateway vergibt: '/', '%' und Leerzeichen werden '_' (Regeln/07 :69). Rein. */
function sk_gateway_name($thema)
{
    return str_replace(array('/', '%', ' '), '_', (string) $thema);
}

/**
 * Die Themen des Dienstes aus bin/skoda.py: array('dienst' => [...], 'fahrzeug' => [...], 'text' => [...])
 * oder array() (nicht lesbar). EINE Quelle (Bauvorschrift 2.2): die Tupel MQTT_OBEN, MQTT_FELDER,
 * MQTT_SIGNALFELDER und MQTT_TEXTFELDER, nach denen der Dienst sendet - keine zweite Liste.
 */
function sk_themen_dienst()
{
    $f = sk_dienst_quelle();
    $q = $f !== '' ? @file_get_contents($f) : false;
    if (!is_string($q) || $q === '') {
        return array();
    }
    $oben = sk_py_tupel($q, 'MQTT_OBEN');
    $zahl = sk_py_tupel($q, 'MQTT_FELDER');
    $sig = sk_py_tupel($q, 'MQTT_SIGNALFELDER');
    $text = sk_py_tupel($q, 'MQTT_TEXTFELDER');
    if (!$oben || !$zahl || $sig === null || $text === null) {
        return array();
    }
    return array('dienst' => $oben, 'fahrzeug' => array_merge($sig, $zahl), 'text' => $text);
}

/** Die Fahrzeugnummern fuer die Hakenliste: aus dem Abbild, ohne Abbild Fahrzeug 1. */
function sk_v2_fahrzeugnummern()
{
    $n = array();
    foreach (array_keys(sk_fahrzeuge()) as $k) {
        if (preg_match('/^[0-9]{1,2}$/', (string) $k) && (int) $k >= 1) {
            $n[] = (int) $k;
        }
    }
    sort($n);
    return $n ? array_values(array_unique($n)) : array(1);
}

/**
 * Namenstabelle und V2-Hakenliste - EINE Quelle fuer Reiter MQTT, Reiter Test,
 * Linienpruefer und Messskript (G1). Aus den Tupeln in bin/skoda.py, nach denen
 * der Dienst sendet (sk_themen_dienst()): keine Textthemen (MQTT_TEXTFELDER und
 * status/fehlertext - das Musterprojekt hat keinen Texteingang, nie kennzeichen/
 * adresse), nicht status/ts und fahrzeug<n>/ts (Zeitstempel, wechseln mit jedem
 * Durchgang; Regeln/07 :267), nicht das alte 'ok' (gleichlautend mit status/ok,
 * bleibt nur fuer Bestandsanlagen), dazu status/befehle der Bruecke. Noncached
 * genau: status/ok, status/zaehler, fahrzeug<n>/ok, status/befehle.
 * Rueckgabe Liste von array(thema, name, noncached, bez).
 */
function sk_v2_haken($cfg = null)
{
    if ($cfg === null) {
        $cfg = sk_config();
    }
    $pf = trim((string) (isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : ''), '/ ');
    if ($pf === '') {
        $pf = 'skoda';
    }
    $d = sk_themen_dienst();
    $aus = array();
    if (!$d || !$d['fahrzeug']) {
        return $aus;   // leer -> "nicht feststellbar", nie "0 von 0"
    }
    $bez = sk_mqtt_themen();
    foreach ($d['dienst'] as $th) {
        if (in_array($th, array('status/ts', 'status/fehlertext', 'ok'), true) || in_array($th, $d['text'], true)) {
            continue;
        }
        $t = $pf . '/' . $th;
        $aus[] = array('thema' => $t, 'name' => sk_gateway_name($t),
                       'noncached' => in_array($th, array('status/ok', 'status/zaehler'), true),
                       'bez' => isset($bez[$th]) ? $bez[$th] : '');
    }
    foreach (sk_v2_fahrzeugnummern() as $nr) {
        foreach ($d['fahrzeug'] as $feld) {
            if ($feld === 'ts' || in_array($feld, $d['text'], true)) {
                continue;
            }
            $t = $pf . '/fahrzeug' . $nr . '/' . $feld;
            $aus[] = array('thema' => $t, 'name' => sk_gateway_name($t), 'noncached' => $feld === 'ok',
                           'bez' => isset($bez['fahrzeugN/' . $feld]) ? $bez['fahrzeugN/' . $feld] : '');
        }
    }
    $t = $pf . '/status/befehle';
    $aus[] = array('thema' => $t, 'name' => sk_gateway_name($t), 'noncached' => true, 'bez' => 'SK_MQTT.STATUS_BEFEHLE');
    return $aus;
}

/** Die angehakten Datenpunkte aus subscriptions.json (Rein): Id => noncached. null = unlesbar. Abschrift mg_v2_abos(). */
function sk_v2_abos($daten)
{
    if (!is_array($daten)) {
        return null;
    }
    $liste = array();
    foreach (array('Subscriptions', 'subscriptions') as $s) {
        if (isset($daten[$s]) && is_array($daten[$s])) {
            $liste = $daten[$s];
            break;
        }
    }
    $abo = array();
    foreach ($liste as $e) {
        if (!is_array($e)) {
            continue;
        }
        $id = '';
        foreach (array('Id', 'id', 'Topic', 'topic') as $k) {
            if (isset($e[$k]) && is_string($e[$k])) {
                $id = $e[$k];
                break;
            }
        }
        if ($id === '') {
            continue;
        }
        $nc = false;
        foreach (array('Noncached', 'noncached') as $k) {
            if (isset($e[$k])) {
                $nc = ($e[$k] === true || in_array(strtolower(trim((string) $e[$k])), array('1', 'true', 'yes', 'on'), true));
            }
        }
        $abo[$id] = $nc;
    }
    return $abo;
}

/** Soll gegen Ist (Rein): array(1|0, fehlt[], noncached_falsch[], da, soll). Abschrift mg_v2_haken_abgleich(). */
function sk_v2_haken_abgleich(array $soll, array $abo)
{
    $fehlt = array();
    $nc = array();
    $da = 0;
    foreach ($soll as $e) {
        if (!array_key_exists($e['thema'], $abo)) {
            $fehlt[] = $e['name'];
            continue;
        }
        $da++;
        if ((bool) $abo[$e['thema']] !== (bool) $e['noncached']) {
            $nc[] = $e['name'] . ($e['noncached'] ? ' (Noncached fehlt)' : ' (Noncached zu viel)');
        }
    }
    return array(($fehlt || $nc) ? 0 : 1, $fehlt, $nc, $da, count($soll));
}

/**
 * Selbsttestzeile "Gateway V2: alle Datenpunkte angehakt?" (einheitliche Pruefzeile, Nachtwelle 29.10.):
 * array(1|0|2, Text) - 2 = grau (nicht feststellbar, Gateway V1, noch nicht eingerichtet). Liest nur.
 * Die Argumente nach $cfg nur fuer Proben; sonst aus Tupeln, general.json und subscriptions.json.
 */
function sk_v2_haken_lage($cfg = null, $soll = null, $abo = false, $fassung = null, $eingerichtet = null)
{
    if ($cfg === null) {
        $cfg = sk_config();
    }
    if ($fassung === null) {
        $m = sk_mqtt_zustand();
        $fassung = !empty($m['gefunden']) ? (int) $m['fassung'] : 0;
    }
    if ((int) $fassung <= 0) {
        return array(2, sk_t('PRUEF.V2_UNKLAR'));
    }
    if ((int) $fassung < 2) {
        return array(2, sk_t('PRUEF.V2_V1'));
    }
    if ($soll === null) {
        $soll = sk_v2_haken($cfg);
    }
    if (!$soll) {
        return array(2, sk_t('PRUEF.V2_LEER'));
    }
    if ($eingerichtet === null) {
        $eingerichtet = sk_zugang_da();
    }
    if (!$eingerichtet) {
        return array(2, sk_t('PRUEF.V2_NICHT_EINGERICHTET'));
    }
    if ($abo === false) {
        $p = sk_paths();
        $f = $p['home'] !== '' ? $p['home'] . '/config/system/subscriptions.json' : '';
        $abo = ($f !== '' && is_file($f)) ? sk_v2_abos(json_decode((string) @file_get_contents($f), true)) : null;
    }
    if ($abo === null) {
        return array(2, sk_t('PRUEF.V2_UNKLAR'));
    }
    list($ok, $fehlt, $nc, $da, $zahl) = sk_v2_haken_abgleich($soll, $abo);
    $txt = sprintf(sk_t('PRUEF.V2_ZAHL'), $da, $zahl);
    if ($fehlt) {
        $txt .= ' ' . sprintf(sk_t('PRUEF.V2_FEHLT'), implode(', ', array_slice($fehlt, 0, 12))
            . (count($fehlt) > 12 ? ' ...' : ''));
    }
    if ($nc) {
        $txt .= ' ' . sprintf(sk_t('PRUEF.V2_NC'), implode(', ', $nc));
    }
    return array($ok, $txt);
}

/* ---------------- G2: eine Annahmefunktion fuer HTTP und MQTT ---------------- */

/** Fahrzeug zur Nummer oder VIN - dieselbe Suche wie sk_waehlen() im Endpunkt (auch "01"). null = unbekannt. */
function sk_fahrzeug_suchen(array $alle, $schluessel)
{
    if (isset($alle[$schluessel])) {
        return $alle[$schluessel];
    }
    if (preg_match('/^0[0-9]{1,2}$/', (string) $schluessel)) {
        $n = (string) (int) $schluessel;
        if (isset($alle[$n])) {
            return $alle[$n];
        }
    }
    foreach ($alle as $f) {
        if (isset($f['vin']) && strcasecmp((string) $f['vin'], (string) $schluessel) === 0) {
            return $f;
        }
    }
    return null;
}

/** Die Muster der Zusatzwerte - dieselben wie sk_param() im Endpunkt (abweisen, nie zurechtbiegen). */
function sk_befehl_muster()
{
    return array('fahrzeug' => '/^([0-9]{1,2}|[A-Za-z0-9]{17})$/', 'temp' => '/^[0-9]{1,2}([.,][05])?$/',
                 'prozent' => '/^[0-9]{1,3}$/', 'dauer' => '/^[0-9]{1,3}$/', 'modus' => '/^(HEATING|VENTILATION)$/');
}

/**
 * Einen schaltenden Befehl annehmen - DIESELBE Funktion fuer den HTTP-Endpunkt und
 * die Befehlsbruecke (Bauvorschrift G41 G2, Regeln/07 Abschnitt 3a). Pruefreihenfolge
 * wie der Endpunkt bis 0.9.33 (dort inline): Aktion bekannt -> Muster -> Fahrzeug im
 * Abbild (ausser abruf) -> Zusatzwert vorhanden (TEMP_FEHLT/PROZENT_FEHLT, C5: die
 * Anfrage vor dem Dienst) -> Steuerung -> Dienst laeuft -> Einreihen. Den zweiten Haken
 * der Standheizung prueft die Bruecke, die S-PIN der Dienst; keine Gleichwert-Bremse in PHP:
 * die Entprellung des Dienstes (gleicher Befehl, gleicher Wert binnen 'entprellung' s)
 * und die Stundenbremse gelten danach fuer alle Wege gemeinsam (eine Warteschlange).
 * HTTP wartet auf den Dienst wie bisher; MQTT wartet nie (Quittung "uebergeben", E3).
 *
 * Rueckgabe array('ok' => 0|1|2, 'grund', 'http' => Code, 'zeilen' => Antwortzeilen des
 * Endpunkts bei einer Abweisung, 'text' => Satz, 'art' => abgewiesen|gesetzt).
 */
function sk_befehl_annehmen($aktion, array $param, $fahrzeug, $quelle)
{
    $mqtt = ($quelle === 'mqtt');
    $aktion = is_string($aktion) ? $aktion : '';
    $raus = function ($grund, $http, array $zeilen) {
        return array('ok' => 0, 'grund' => $grund, 'http' => $http, 'zeilen' => $zeilen,
                     'text' => isset($zeilen[1]) ? $zeilen[1] : '', 'art' => 'abgewiesen');
    };
    $entfallen = sk_befehle_entfallen();
    if (isset($entfallen[$aktion])) {
        return $raus('ENTFALLEN', 410, array('SET;OK=0;GRUND=ENTFALLEN',
            html_entity_decode(strip_tags(sk_t($entfallen[$aktion][2])), ENT_QUOTES, 'UTF-8')));
    }
    $alle_befehle = sk_befehle();
    if (!isset($alle_befehle[$aktion])) {
        return $raus('UNBEKANNTE_AKTION', 400, array('FEHLER;OK=0;GRUND=UNBEKANNTE_AKTION',
            'Erlaubt sind: ' . implode(', ', array_merge(sk_lesende(), array_keys($alle_befehle)))));
    }
    $muster = sk_befehl_muster();
    $fahrzeug = is_scalar($fahrzeug) ? (string) $fahrzeug : '';
    if ($fahrzeug === '') {
        $fahrzeug = '1';
    }
    $w = function ($k) use ($param) {
        return (isset($param[$k]) && is_scalar($param[$k])) ? (string) $param[$k] : '';
    };
    foreach (array('fahrzeug' => $fahrzeug, 'temp' => $w('temp'), 'prozent' => $w('prozent'),
                   'dauer' => $w('dauer'), 'modus' => $w('modus')) as $k => $v) {
        if ($v !== '' && !preg_match($muster[$k], $v)) {
            return $raus('PARAMETER', 400, array('FEHLER;OK=0;GRUND=PARAMETER',
                'Der Wert von ' . $k . ' passt nicht ins erlaubte Muster.'));
        }
    }
    $alle = sk_fahrzeuge();
    if ($aktion !== 'abruf' && sk_fahrzeug_suchen($alle, $fahrzeug) === null) {
        // Nie auf Fahrzeug 1 zurueckfallen (0.9.12: eine fremde VIN klimatisierte das erste Auto).
        $alter = sk_alter();
        $alter = $alter < 0 ? 999999 : min(999999, $alter);
        return $raus('FAHRZEUG_UNBEKANNT', 404, array(sprintf('SET;OK=0;GRUND=FAHRZEUG_UNBEKANNT;N=%d;ALTER=%d',
            count($alle), $alter)));
    }
    $befehl = array('aktion' => $aktion, 'fahrzeug' => $fahrzeug);
    if ($aktion === 'klima_start') {
        if ($w('temp') === '') {
            return $raus('TEMP_FEHLT', 400, array('SET;OK=0;GRUND=TEMP_FEHLT',
                'Der Parameter temp fehlt (Zieltemperatur in Grad Celsius).'));
        }
        $befehl['temp'] = str_replace(',', '.', $w('temp'));
    } elseif ($aktion === 'ladegrenze') {
        if ($w('prozent') === '') {
            return $raus('PROZENT_FEHLT', 400, array('SET;OK=0;GRUND=PROZENT_FEHLT'));
        }
        $sk_pz = (int) $w('prozent');
        if ($sk_pz < 50 || $sk_pz > 100 || $sk_pz % 10 !== 0) {
            return $raus('PROZENT_UNZULAESSIG', 400, array('SET;OK=0;GRUND=PROZENT_UNZULAESSIG',
                'Skoda nimmt die Ladegrenze nur von 50 bis 100 in Zehnerschritten an.'));
        }
        $befehl['prozent'] = (int) $w('prozent');
    } elseif ($aktion === 'standheizung_start') {
        if ($w('dauer') !== '') {
            if ((int) $w('dauer') < 1 || (int) $w('dauer') > 60) {
                return $raus('DAUER_UNZULAESSIG', 400, array('SET;OK=0;GRUND=DAUER_UNZULAESSIG',
                    'Die Dauer der Standheizung ist in ganzen Minuten von 1 bis 60 anzugeben.'));
            }
            $befehl['dauer'] = (int) $w('dauer');
        }
        if ($w('modus') !== '') {
            $befehl['modus'] = $w('modus');
        }
        if ($w('temp') !== '') {
            $befehl['temp'] = str_replace(',', '.', $w('temp'));
        }
    }
    $cfg = sk_config();
    if (empty($cfg['steuerung_ein'])) {
        return $raus('STEUERUNG_AUS', 403, array('SET;OK=0;GRUND=STEUERUNG_AUS',
            "Schreibende Befehle sind gesperrt. Reiter Einstellungen, Haken 'Schreibende Befehle zulassen'."));
    }
    if (sk_dienst_pid() === 0) {
        // Nicht stillschweigend einreihen: ohne laufenden Dienst passiert nichts.
        return $raus('DIENST_LAEUFT_NICHT', 503, array('SET;OK=0;GRUND=DIENST_LAEUFT_NICHT',
            "Der Abrufdienst laeuft nicht. Reiter Einstellungen, Knopf 'Dienst starten'."));
    }
    // MQTT wartet nie (E3, Quittung "uebergeben"); HTTP wie bisher (Einstellung 'wartezeit').
    list($erg, $meldung) = sk_befehl_absetzen($befehl, $mqtt ? 0 : null);
    if ($mqtt && (int) $erg === 2) {
        $meldung = 'Eingereiht - der Dienst arbeitet den Befehl ab; das Ergebnis steht im Protokoll und im Reiter Test.';
    }
    return array('ok' => (int) $erg, 'grund' => (int) $erg === 0 ? 'ABGELEHNT' : '', 'http' => (int) $erg === 0 ? 409 : 200,
                 'zeilen' => array(), 'text' => (string) $meldung, 'art' => 'gesetzt');
}

/** Quittung der Bruecke: array(true, '') bei ok >= 1 (eingereiht), sonst array(false, Grund). */
function sk_befehl_quittung($erg)
{
    if (is_array($erg) && isset($erg['ok']) && (int) $erg['ok'] >= 1) {
        return array(true, '');
    }
    return array(false, (is_array($erg) && isset($erg['grund']) && $erg['grund'] !== '') ? (string) $erg['grund'] : 'FEHLER');
}

/** G5/E-E4: die Aussentemperatur aus Loxone merken (Bruecke <p>/befehl/aussentemp). Datei 0600, atomar. */
function sk_aussentemp_merken($wert)
{
    $p = sk_paths();
    if (!is_numeric($wert) || (float) $wert < -40 || (float) $wert > 60) {
        return array('ok' => 0, 'grund' => 'WERT', 'http' => 400, 'text' => '', 'art' => 'abgewiesen');
    }
    if (!is_dir($p['datadir'])) {
        return array('ok' => 0, 'grund' => 'DATENORDNER_FEHLT', 'http' => 503, 'text' => '', 'art' => 'abgewiesen');
    }
    if (!sk_json_schreiben($p['datadir'] . '/aussentemp.json', array('wert' => round((float) $wert, 1), 't' => time()), 0600)) {
        return array('ok' => 0, 'grund' => 'MERKER', 'http' => 503, 'text' => '', 'art' => 'abgewiesen');
    }
    return array('ok' => 1, 'grund' => '', 'http' => 200, 'text' => 'gemerkt', 'art' => 'gesetzt');
}

/* ---------------- G2: Befehlsbruecke fuer die Oberflaeche (Abschrift au_bruecke_*) ---------------- */

/** Die Bruecke als Bibliothek laden (BB_NUR_LADEN). Rueckgabe true, wenn bb_waechter() danach da ist. */
function sk_bruecke_laden()
{
    if (function_exists('bb_waechter')) {
        return true;
    }
    $p = sk_paths();
    $kand = array();
    if ($p['home'] !== '') {
        $kand[] = $p['home'] . '/bin/plugins/' . $p['plugin'] . '/befehlsbruecke.php';
    }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) {
            if (!defined('BB_NUR_LADEN')) {
                define('BB_NUR_LADEN', true);
            }
            require_once $k;
            return function_exists('bb_waechter');
        }
    }
    return false;
}

/** Die Befehlsliste der Bruecke (bb_liste()). array(Liste oder null, Fehlertext). */
function sk_bruecke_liste()
{
    if (!sk_bruecke_laden()) {
        return array(null, sk_t('BEFEHL.T_NICHT_DA'));
    }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) {
        return array(null, $fehler);
    }
    $GLOBALS['bb_zuordnung'] = $z;
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) {
        return array(null, $fehl[0]);
    }
    return array(bb_liste($z, bb_einstellungen($z)), '');
}

/** Nach dem Speichern im Reiter MQTT: start (Haken an) bzw. stop. array(rc|null, start|stop|'', Ausgabe). */
function sk_bruecke_schalten($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = sk_config();
    }
    if (!sk_bruecke_laden()) {
        return array(1, '', sk_t('BEFEHL.T_NICHT_DA'));
    }
    $p = bb_pfade();
    if (!$p) {
        return array(1, '', 'keine LoxBerry-Installation erkannt');
    }
    if (!empty($cfg['befehle_mqtt_ein'])) {
        list($rc, $aus) = bb_sh($p, 'start');
        return array($rc, 'start', $aus);
    }
    if (!bb_dienste()) {
        return array(null, '', '');
    }
    list($rc, $aus) = bb_sh($p, 'stop');
    return array($rc, 'stop', $aus);
}

/** Lage der Bruecke (Reiter Test, Reiter MQTT): array(true|false|null, Text); null = aus (Haken). */
function sk_bruecke_lage()
{
    if (!sk_bruecke_laden()) {
        return array(false, sk_t('BEFEHL.T_NICHT_DA'));
    }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) {
        return array(null, sk_t('BEFEHL.T_AUS'));
    }
    if ($soll !== 0) {
        return array(false, sprintf(sk_t('BEFEHL.T_DEFEKT'), $grund));
    }
    $zu = bb_zustand_lesen();
    $pids = bb_dienste();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if ($pids && $alter !== null && $alter <= BB_WACHE_GRENZE && !empty($zu['abo'])) {
        $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
        $txt = sprintf(sk_t('BEFEHL.T_LAEUFT'), count($pids),
            isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0);
        $lz = isset($zu['letzter']) && is_array($zu['letzter']) ? $zu['letzter'] : null;
        if ($lz !== null && isset($lz['name'])) {
            $txt .= ' ' . sprintf(sk_t('BEFEHL.T_LETZTER'), (string) $lz['name'],
                isset($lz['ergebnis']) ? (string) $lz['ergebnis'] : '-',
                isset($lz['zeit']) ? max(0, time() - (int) $lz['zeit']) : 0);
        } else {
            $txt .= ' ' . sk_t('BEFEHL.T_KEINER');
        }
        return array(true, $txt);
    }
    $wie = !$pids ? 'kein Dienst' : ($alter === null ? 'kein Zustand' : ($alter > BB_WACHE_GRENZE
        ? 'Zustand ' . $alter . ' s alt' : 'ohne Abo'));
    return array(false, sprintf(sk_t('BEFEHL.T_STEHT'), $wie));
}

/** befehlsbruecke.php --pruefen: array(rc, Zeilen). */
function sk_bruecke_pruefen()
{
    if (!sk_bruecke_laden()) {
        return array(1, array(sk_t('BEFEHL.T_NICHT_DA')));
    }
    $p = bb_pfade();
    $skript = $p ? $p['bin'] . '/befehlsbruecke.php' : dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $aus = array();
    $rc = 1;
    @exec(escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --pruefen 2>&1', $aus, $rc);
    return array((int) $rc, $aus);
}

/** Der Rechnername fuer UDP-Adressen: nie die Rueckschleife (Regeln/07). */
function sk_rechnername()
{
    $h = sk_host();
    if (substr_count($h, ':') === 1) {
        $h = substr($h, 0, strpos($h, ':'));
    }
    if (in_array(strtolower($h), array('', '127.0.0.1', 'localhost', '::1', '[::1]'), true)) {
        $g = gethostname();
        $h = ($g !== false && $g !== '') ? $g : 'loxberry';
    }
    return $h;
}

/** Die Vorlage "Skoda MQTT-Befehle" aus bb_vorlage() (CRLF, /dev/udp/<rechner>/<Udpinport>). array(Name, Inhalt|''). */
function sk_vorlage_befehle()
{
    list($l) = sk_bruecke_liste();
    if ($l === null) {
        return array('VQ_skodaconnect_mqtt.xml', '');
    }
    $bp = bb_pfade();
    $port = $bp ? bb_broker($bp)['udpin'] : 11884;
    $xml = bb_vorlage($l, sk_rechnername(), $port);
    /* 0.9.43: fuer jedes bekannte Fahrzeug ab Nummer 2 (sk_v2_fahrzeugnummern(), aus dem Abbild) die Befehle als echte
     * Zeilen statt der Kommentare "Muster {nr}/...: je Wert selbst anlegen" (Hinweis eines Pruefers; Bauart Saugroboter
     * 1.1.33). Gebaut wie bb_vorlage() fuer Fahrzeug 1, mit eingesetzter Nummer; mit nur einem Fahrzeug bleibt die
     * Vorlage wie bisher. bb_vorlage() ist Stammcode der Befehlsbruecke und bleibt unveraendert. */
    $nrn = array();
    foreach (sk_v2_fahrzeugnummern() as $n) { if ((int) $n >= 2) { $nrn[] = (int) $n; } }
    if ($nrn) {
        $zeilen = array();
        foreach ($nrn as $n) {
            foreach ($l['befehle'] as $b) {
                if (empty($b['muster']) || !isset($b['loxone']['ein'])) { continue; }
                $titel = str_replace('Fahrzeug N ', 'Fahrzeug ' . $n . ' ', $b['titel']);
                $kom = $b['art'] . ($b['eingreifend'] ? ', eingreifend' : '') . ', nie retain';
                if ($b['art'] === 'ganz' || $b['art'] === 'zahl') { $kom = $b['min'] . ' bis ' . $b['max'] . ', ' . $kom; }
                $ers = function ($s) use ($n) { return str_replace('{nr}', (string) $n, (string) $s); };
                $zeilen[] = bb_vorlage_befehl($titel, $kom, $ers($b['loxone']['ein']), $ers($b['loxone']['aus']), $b['loxone']['analog']);
            }
        }
        if ($zeilen) {
            $xml = preg_replace('/\t<!-- Muster [^\r\n]*-->\r\n/', '', $xml);
            $xml = str_replace('</VirtualOut>', implode("\r\n", $zeilen) . "\r\n" . '</VirtualOut>', $xml);
        }
    }
    return array('VQ_skodaconnect_mqtt.xml', $xml);
}

/* ---------------- G4/G5: Haus-Quellen fuer den Reiter Test ---------------- */

/** Welche Haus-Quellen liest der Dienst bei dieser Konfiguration? Name => Satz des Rueckfalls. Dieselbe Bedingung wie haus_themen() in bin/skoda.py. */
function sk_haus_quellen($cfg = null)
{
    if ($cfg === null) {
        $cfg = sk_config();
    }
    $q = array();
    if (!empty($cfg['abfahrt_ein']) && !empty($cfg['haus_abfahrt_ein'])) {
        $q['abfahrt'] = 'HAUS.RUECK_ABFAHRT';
    }
    if ((!empty($cfg['abfahrt_ein']) && !empty($cfg['vorklima_anwesend_ein']))
        || (!empty($cfg['ankunft_ein']) && trim((string) $cfg['ankunft_quelle']) !== '')) {
        $q['anwesenheit'] = 'HAUS.RUECK_ANWESENHEIT';
    }
    if (!empty($cfg['haus_strompreis_ein'])
        || ($cfg['ladeempf_quelle'] === 'haus' && (string) $cfg['empf_grenze'] !== '')) {
        $q['strompreis'] = 'HAUS.RUECK_STROMPREIS';
    }
    return $q;
}

/**
 * Die Zeilen der Haus-Quellen aus dem Zustand des Dienstes (zustand.json 'haus'):
 * Liste von array(Bezeichnung, 1|0, Text). Die Oberflaeche liest nur, was der Dienst
 * gesehen hat (dieselbe Regel wie beim Horcher).
 */
function sk_haus_pruefzeilen($cfg = null)
{
    $z = sk_zustand();
    $h = isset($z['haus']) && is_array($z['haus']) ? $z['haus'] : array();
    $aus = array();
    foreach (sk_haus_quellen($cfg) as $q => $rueck) {
        $e = isset($h[$q]) && is_array($h[$q]) ? $h[$q] : array();
        $bez = sprintf(sk_t('HAUS.ZEILE'), 'haus/' . $q);
        if (!empty($e['frisch'])) {
            $aus[] = array($bez, 1, sprintf(sk_t('HAUS.FRISCH'), isset($e['alter']) ? (int) $e['alter'] : 0));
        } elseif (isset($e['seit']) && (int) $e['seit'] > 0) {
            $aus[] = array($bez, 0, sprintf(sk_t('HAUS.SCHWEIGT'), max(0, (int) round((time() - (int) $e['seit']) / 60)))
                . ' ' . sk_t($rueck));
        } else {
            $aus[] = array($bez, 0, sk_t('HAUS.NIE') . ' ' . sk_t($rueck));
        }
    }
    return $aus;
}

/** G5: Zeile Vorklimatisierung im Reiter Test aus vorklima.json des Dienstes: array(1|0|2, Text) oder null (aus). */
function sk_vorklima_pruefzeile($cfg = null)
{
    if ($cfg === null) {
        $cfg = sk_config();
    }
    if (empty($cfg['abfahrt_ein'])) {
        return null;
    }
    $nr = (string) max(1, (int) $cfg['abfahrt_fahrzeug']);
    $d = sk_json_lesen(sk_paths()['datadir'] . '/vorklima.json');
    $m = (isset($d['vorklima'][$nr]) && is_array($d['vorklima'][$nr])) ? $d['vorklima'][$nr] : array();
    if (!sk_fahrzeug_suchen(sk_fahrzeuge(), $nr) && sk_fahrzeuge()) {
        return array(0, sprintf(sk_t('HAUS.VK_FZ_FEHLT'), $nr));
    }
    if (!isset($m['kennung'])) {
        return array(2, sprintf(sk_t('HAUS.VK_NICHTS'), $nr));
    }
    $st = !empty($m['aufgegeben']) ? 0 : 1;
    return array($st, sprintf(sk_t('HAUS.VK_STAND'), $nr, date('H:i', (int) $m['kennung']),
        isset($m['versuche']) ? (int) $m['versuche'] : 0,
        !empty($m['erfolg']) ? sk_t('HAUS.VK_ERFOLG') : (!empty($m['mild']) ? sk_t('HAUS.VK_MILD')
            : (!empty($m['aufgegeben']) ? sk_t('HAUS.VK_AUFGEGEBEN') : sk_t('HAUS.VK_OFFEN')))));
}


/* ---------------- Healthcheck (Nachtrag 29.10.2026, bin/healthcheck) ---------------- */

/**
 * Das Urteil des LoxBerry-Healthchecks (bin/healthcheck), rein - Form von Renault NG 2.1.20
 * (rn_gesund_urteil/rn_gesund_fakten). Regeln/03 :73 (Skala 3 Fehler, 4 Warnung, 5 in Ordnung, 6 Hinweis),
 * Regeln/04 :809 (nie auf einen einzelnen Abruf: geurteilt wird ueber das ALTER von Lebenszeichen und letztem
 * gelungenem Abruf), Regeln/04 :826 (ein Text nennt nur Zustaende, die in derselben Verzweigung gemessen sind).
 * $f: eingerichtet (bool), soll (bool, Sollmerker), pid (int; 0 = kein Prozess des Plugins - gefunden ueber
 * /proc/<pid>/cmdline, die PID-Datei allein genuegt nicht), start_alter_s (int, -1 = unbekannt),
 * leben_alter_s (int, -1 = keins), takt_s (int), erfolg_alter_s (int, -1 = noch nie), fehler_folge (int),
 * fahrzeuge (int), mqtt_ein (bool), gateway (array gefunden/autostart/udpport), broker_fehler (bool|null,
 * null = keine Aussage), v2 (array(lage, Text)), bruecke_soll (bool), bruecke_laeuft (bool|null).
 * Rueckgabe array(status, Text); der Text traegt keine Zugangsdaten, VIN, Kennzeichen oder Fahrzeugnamen.
 */
function sk_gesund_urteil(array $f)
{
    $f += array('eingerichtet' => false, 'soll' => false, 'pid' => 0, 'start_alter_s' => -1, 'leben_alter_s' => -1,
                'takt_s' => 300, 'erfolg_alter_s' => -1, 'fehler_folge' => 0, 'fahrzeuge' => 0, 'mqtt_ein' => false,
                'gateway' => array(), 'broker_fehler' => null, 'v2' => array(null, ''), 'bruecke_soll' => false,
                'vin_fehlt' => false,
                'bruecke_laeuft' => null);
    if (!$f['eingerichtet']) {
        return array(6, 'nicht eingerichtet - Zugangsdaten im Reiter Einstellungen eintragen');
    }
    $pid = (int) $f['pid'];
    if (!$f['soll'] && $pid <= 0) {
        return array(6, 'Abrufdienst angehalten (so eingestellt, kein Fehler) - Start im Reiter Einstellungen');
    }
    $befunde = array();
    $status = 5;
    $setze = function ($s, $t) use (&$status, &$befunde) {
        if ($s < $status) {
            $status = $s;
        }
        $befunde[] = $t;
    };
    $takt = max(60, (int) $f['takt_s']);
    if ($pid <= 0) {
        $setze(3, 'Abrufdienst soll laufen, es laeuft aber keiner');
    } else {
        $a = (int) $f['leben_alter_s'];
        $g = max(600, 3 * $takt);
        if ($a < 0) {
            $setze(4, 'Abrufdienst laeuft, hat aber noch kein Lebenszeichen geschrieben');
        } elseif ($a > $g) {
            $setze(3, sprintf('Abrufdienst laeuft, meldet sich aber seit %d min nicht mehr (erwartet hoechstens %d min)',
                (int) round($a / 60), (int) round($g / 60)));
        }
    }
    /* Nach einem Neustart (auch cron.reboot) zaehlt die Zeit SEIT DEM START: ein Erfolg von vor dem Herunterfahren
     * ist kein Befund ueber den laufenden Dienst. */
    $e = (int) $f['erfolg_alter_s'];
    $s0 = (int) $f['start_alter_s'];
    $seit_start = $pid > 0 && $s0 >= 0 && ($e < 0 || $e > $s0);
    $e_eff = $seit_start ? $s0 : $e;
    $folge = (int) $f['fehler_folge'] > 0 ? sprintf(' (%d Fehlversuche in Folge)', (int) $f['fehler_folge']) : '';
    $satz = $seit_start ? 'seit dem Start vor %d min kein gelungener Abruf' : 'letzter gelungener Abruf vor %d min';
    $ohne_vin = $f['vin_fehlt'] && $pid > 0;
    if ($ohne_vin) {
        $setze(4, 'keine VIN eingetragen - im Reiter Einstellungen eintragen, die MySkoda Public API nennt die Fahrzeuge nicht');
    } elseif ($e_eff < 0) {
        $setze(4, 'noch kein gelungener Abruf' . $folge);
    } elseif ($e_eff > max(3600, 6 * $takt)) {
        $setze(3, sprintf($satz, (int) round($e_eff / 60)) . $folge);
    } elseif ($e_eff > max(900, 3 * $takt)) {
        $setze(4, sprintf($satz, (int) round($e_eff / 60)) . $folge);
    }
    if ($f['mqtt_ein']) {
        $gw = is_array($f['gateway']) ? $f['gateway'] : array();
        if (empty($gw['gefunden']) || empty($gw['udpport'])) {
            $setze(4, 'MQTT eingeschaltet, aber kein MQTT-Gateway mit UDP-Eingang eingerichtet - es wird nichts gesendet');
        } elseif (empty($gw['autostart'])) {
            $setze(4, 'MQTT eingeschaltet, aber das MQTT-Gateway steht nicht auf Autostart');
        }
    }
    if ($f['broker_fehler'] === true) {
        $setze(4, 'keine Verbindung zum MQTT-Broker - Haus-Themen (Abfahrt, Anwesenheit, Strompreis) kommen nicht an');
    }
    if (!$ohne_vin && is_array($f['v2']) && isset($f['v2'][0]) && $f['v2'][0] === 0) {
        $setze(4, 'Gateway V2: ' . (isset($f['v2'][1]) ? (string) $f['v2'][1] : ''));
    }
    if ($f['bruecke_soll'] && $f['bruecke_laeuft'] === false) {
        $setze(4, 'Befehle ueber MQTT eingeschaltet, aber die Befehlsbruecke steht');
    }
    if (!$befunde) {
        if ($seit_start) {
            return array(5, sprintf('in Ordnung - Abrufdienst laeuft seit %d min, %d Fahrzeug(e), seit dem Start noch '
                . 'kein gelungener Abruf', (int) round($s0 / 60), (int) $f['fahrzeuge']));
        }
        return array(5, sprintf('in Ordnung - Abrufdienst laeuft, %d Fahrzeug(e), letzter gelungener Abruf vor %d min',
            (int) $f['fahrzeuge'], (int) round($e / 60)));
    }
    return array($status, implode('; ', $befunde));
}

/** Die Fakten des Healthchecks - nur lesend: kein Netz, kein Broker, keine Anmeldung, keine Datei, kein Protokoll. */
function sk_gesund_fakten(array $cfg)
{
    clearstatcache();
    $p = sk_paths();
    $jetzt = time();
    $f = array();
    $f['eingerichtet'] = (bool) sk_zugang_da();
    $f['soll'] = (int) sk_dienst_soll() === 1;
    $f['pid'] = (int) sk_dienst_pid();
    /* Der Start des laufenden Dienstes: die PID-Datei, wenn sie genau diesen Prozess nennt. */
    $start = 0;
    $pf = $p['datadir'] . '/dienst.pid';
    if ($f['pid'] > 0 && is_file($pf) && (int) trim((string) @file_get_contents($pf)) === $f['pid']) {
        $start = (int) @filemtime($pf);
    }
    $f['start_alter_s'] = $start > 0 ? max(0, $jetzt - $start) : -1;
    $zu = json_decode((string) @file_get_contents($p['datadir'] . '/zustand.json'), true);
    $zu = is_array($zu) ? $zu : array();
    $zts = isset($zu['ts']) && is_numeric($zu['ts']) ? (int) $zu['ts'] : 0;
    $zu_frisch = $zts > 0 && $zts >= $start;          // vom laufenden Dienst geschrieben, nicht von einem frueheren
    $lox = json_decode((string) @file_get_contents($p['datadir'] . '/loxone.json'), true);
    $lox = is_array($lox) ? $lox : array();
    $f['takt_s'] = isset($cfg['intervall']) && is_numeric($cfg['intervall']) ? (int) $cfg['intervall'] : 300;
    if ($zu_frisch && isset($zu['intervall']) && is_numeric($zu['intervall'])) {
        $f['takt_s'] = (int) $zu['intervall'];
    }
    $lts = max($zts, $start);
    $f['leben_alter_s'] = $lts > 0 ? max(0, $jetzt - $lts) : -1;
    $ts = isset($lox['ts']) && is_numeric($lox['ts']) ? (int) $lox['ts'] : 0;
    $f['erfolg_alter_s'] = $ts > 0 ? max(0, $jetzt - $ts) : -1;
    $f['fahrzeuge'] = isset($lox['fahrzeuge']) && is_array($lox['fahrzeuge']) ? count($lox['fahrzeuge']) : 0;
    $f['fehler_folge'] = ($zu_frisch && isset($zu['fehler_folge']) && is_numeric($zu['fehler_folge']))
        ? (int) $zu['fehler_folge'] : 0;
    $f['vin_fehlt'] = trim(isset($cfg['vins']) ? (string) $cfg['vins'] : '') === '' && !sk_vins_vorschlag();
    $f['mqtt_ein'] = !empty($cfg['mqtt_ein']);
    $f['gateway'] = sk_mqtt_zustand();
    $f['broker_fehler'] = null;
    if ($f['pid'] > 0 && $zu_frisch) {
        $gr = (isset($zu['horcher']) && is_string($zu['horcher'])) ? trim($zu['horcher']) : '';
        if (array_key_exists('horcher_verbunden', $zu)) {
            $f['broker_fehler'] = $gr !== '' && empty($zu['horcher_verbunden']);
        }
    }
    $f['v2'] = sk_v2_haken_lage($cfg);
    $f['bruecke_soll'] = !empty($cfg['befehle_mqtt_ein']);
    $f['bruecke_laeuft'] = null;
    if ($f['bruecke_soll'] && sk_bruecke_laden()) {
        $l = sk_bruecke_lage();
        $f['bruecke_laeuft'] = $l[0] === true;
    }
    return $f;
}

/**
 * 0.9.54 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Dazu der Vergleich der Liste mit der, die der Dienst in seinen Zustand schreibt (haus_bereiche).
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function sk_pruef_praefix_haus($cfg)
{
    $p = (trim((string) $cfg['mqtt_topic'], '/') !== '' ? trim((string) $cfg['mqtt_topic'], '/') : 'skoda');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(sk_t('HAUSBEREICH.A_AUS'), sk_e($p), sk_e($b)));
        }
        return array(0, sprintf(sk_t('HAUSBEREICH.A_NEIN'), sk_e($p), sk_e($b)));
    }
    $z = (is_array(sk_zustand()) && isset(sk_zustand()['haus_bereiche'])) ? sk_zustand()['haus_bereiche'] : null;
    if (!is_array($z)) {
        return array(-1, sprintf(sk_t('HAUSBEREICH.A_UNBEKANNT'), sk_e($p)));
    }
    if ($z !== hb_bereiche()) {
        return array(0, sprintf(sk_t('HAUSBEREICH.A_LISTE'), sk_e(implode(', ', hb_bereiche())),
            sk_e(implode(', ', array_map('strval', $z)))));
    }
    return array(1, sprintf(sk_t('HAUSBEREICH.A_JA'), sk_e($p)));
}

if (!function_exists('sk_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.9.54, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (sk_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (sk_meld_will()); der Sender trennt die Wege wieder (sk_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function sk_meld_anlaesse()
{
    return array('laden_fertig' => sk_t('EINST.L_SIGNAL_LADEN_FERTIG'), 'laden_abbruch' => sk_t('EINST.L_SIGNAL_LADEN_ABBRUCH'), 'offen' => sk_t('EINST.L_SIGNAL_OFFEN'), 'ausfall' => sk_t('EINST.L_SIGNAL_AUSFALL'), 'vorklima' => sk_t('EINST.L_SIGNAL_VORKLIMA'), 'kabel' => sk_t('EINST.L_SIGNAL_KABEL'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function sk_meld_haken_vorgabe()
{
    return array('laden_fertig' => 1, 'laden_abbruch' => 1, 'offen' => 1, 'ausfall' => 1, 'vorklima' => 1, 'kabel' => 1);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function sk_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    return false;     // die Ansage hat eigene Anlaesse; dieser Block meldet nur
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function sk_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    list($b) = meld_block(sk_meld_aus_cfg($cfg), sk_meld_anlaesse(), sk_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function sk_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    list(, $f) = meld_block(sk_meld_aus_cfg($cfg), sk_meld_anlaesse(), sk_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function sk_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(sk_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function sk_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    return sk_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(sk_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function sk_meld_k()
{
    return sk_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function sk_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    $anl = sk_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !sk_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function sk_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    $b = sk_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, sk_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        sk_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function sk_meld_test()
{
    $r = meld_testmeldung(sk_meld_k());
    sk_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function sk_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = sk_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = sk_meld_k();
    $o = array();
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(sk_meld_block($cfg), sk_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(sk_meld_block($cfg), sk_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}

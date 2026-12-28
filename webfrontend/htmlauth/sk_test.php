<?php
/**
 * Skoda Connect - die Aktionen des Reiters Test
 *
 * Die Selbstpruefung beantwortet OHNE Loxone und ohne Skoda-Konto, ob die
 * Einrichtung traegt. Was sich nur mit Fahrzeug pruefen liesse, wird als
 * solches benannt statt geraten.
 */

/** Eine Zeile der Selbstpruefung. $stand: 1 = ja, 0 = nein, -1 = Hinweis. */
function sk_pruefzeile($stand, $frage, $antwort)
{
    return array('stand' => $stand, 'frage' => $frage, 'antwort' => $antwort);
}

/* $netz (O11, Durchgang 01.10.2026): nur wenn der Reiter Test serverseitig
 * offen ist, ruft die Pruefung den eigenen Endpunkt wirklich auf. Bis 0.9.28
 * lief die Probe bei JEDEM Seitenaufbau, auch mit offenem Reiter
 * Einstellungen (gemessen F11; die Kette meldete "rendern wollte ins Netz"). */
function sk_pruefungen($netz = true)
{
    $p = sk_paths();
    $cfg = sk_config();
    $z = sk_zugang();
    $zeilen = array();

    /* ---- Liegt eine Upgrade-Marke, und wie alt ist sie? ----
     *
     * ERGAENZT 0.9.23. Zu jeder Regel gehoert das Werkzeug, das sie findet
     * (Hausregeln, Abschnitt 6). Die Marke sperrt Dienststart und
     * Oberflaeche; wer sie nicht sehen kann, sucht die Ursache woanders.
     * Im Regelfall liegt sie nicht - das ist deshalb die gruene Antwort.
     * Eine liegengebliebene Marke aus einer abgebrochenen Installation
     * faellt hier auf, bevor jemand eine Stunde lang raet. */
    $sk_marke = sk_upgrade_marke();
    if (!is_file($sk_marke)) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_UPGRADE_MARKE'),
            sk_t('TEST.A_MARKE_KEINE'));
    } else {
        $sk_roh = trim((string) @file_get_contents($sk_marke));
        if (!preg_match('/^[0-9]{1,12}$/', $sk_roh)) {
            $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_UPGRADE_MARKE'),
                sprintf(sk_t('TEST.A_MARKE_UNLESBAR'), sk_e($sk_marke)));
        } else {
            $sk_alter = time() - (int) $sk_roh;
            $zeilen[] = sk_pruefzeile(sk_upgrade_laeuft() ? 0 : -1,
                sk_t('TEST.F_UPGRADE_MARKE'),
                sprintf(sk_upgrade_laeuft()
                        ? sk_t('TEST.A_MARKE_GILT') : sk_t('TEST.A_MARKE_ALT'),
                        $sk_alter, sk_e($sk_marke)));
        }
    }

    $venv = $p['bindir'] . '/venv/bin/python3';
    $zeilen[] = sk_pruefzeile(is_file($venv) ? 1 : 0, sk_t('TEST.F_VENV'),
        is_file($venv) ? $venv : sk_t('TEST.A_VENV_FEHLT'));

    $pyv = sk_python_fassung();
    $pyok = 0;
    if ($pyv !== '') {
        $teile = explode('.', $pyv);
        $pyok = ((int) $teile[0] > 3 || ((int) $teile[0] === 3 && (int) $teile[1] >= 9)) ? 1 : 0;
    }
    $zeilen[] = sk_pruefzeile($pyv === '' ? 0 : $pyok, sk_t('TEST.F_PYTHON'),
        $pyv !== '' ? sk_e($pyv) . ($pyok ? '' : ' &mdash; ' . sk_t('TEST.A_PYTHON_ZU_ALT'))
                    : sk_t('TEST.A_PYTHON_UNBEKANNT'));


    $pid = sk_dienst_pid();
    /* Ein BEWUSST angehaltener Dienst ist eine gewollte Lage: grauer Punkt,
     * kein Kreuz (O12, Durchgang 01.10.2026; Regeln/04 "Ein rotes Kreuz, das
     * nichts bedeutet"). Kreuz nur, wenn er laufen soll und es nicht tut. */
    $zeilen[] = sk_pruefzeile($pid > 0 ? 1 : (sk_dienst_soll() ? 0 : -1), sk_t('TEST.F_DIENST'),
        $pid > 0 ? sk_t('TEST.A_DIENST_LAEUFT') . ' ' . $pid
                 : (sk_dienst_soll() ? sk_t('TEST.A_DIENST_SOLL_TOT') : sk_t('TEST.A_DIENST_GESTOPPT')));

    $zeilen[] = sk_pruefzeile($z['schluessel'] > 0 ? 1 : 0, sk_t('TEST.F_SCHLUESSEL'),
        $z['schluessel'] > 0 ? sprintf(sk_t('TEST.A_SCHLUESSEL_DA'), $z['schluessel']) : sk_t('TEST.A_SCHLUESSEL_FEHLT'));
    if ($z['email'] !== '' || $z['laenge'] > 0) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_ALTZUGANG'), sk_t('TEST.A_ALTZUGANG'));
    }
    $sk_spin_ein = !empty($cfg['spin_befehle_ein']);
    if ($z['spin'] && !$z['spin_gueltig']) {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_SPIN'), sk_t('TEST.A_SPIN_UNGUELTIG'));
    } elseif ($sk_spin_ein) {
        $zeilen[] = sk_pruefzeile($z['spin'] ? 1 : 0, sk_t('TEST.F_SPIN'),
            sk_t($z['spin'] ? 'TEST.A_SPIN_AN' : 'TEST.A_SPIN_AN_OHNE'));
    } else {
        $zeilen[] = sk_pruefzeile($z['spin'] ? -1 : 1, sk_t('TEST.F_SPIN'),
            sk_t($z['spin'] ? 'TEST.A_SPIN_AUS_MIT' : 'TEST.A_SPIN_AUS'));
    }
    $ablauf = sk_schluessel_ablauf();
    if ($ablauf > 0) {
        $tage = sk_schluessel_tage($ablauf);
        $zeilen[] = sk_pruefzeile($tage > sk_schluessel_warntage() ? 1 : 0, sk_t('TEST.F_SCHL_ABLAUF'),
            sprintf(sk_t($tage < 0 ? 'TEST.A_SCHL_ABGELAUFEN' : 'TEST.A_SCHL_ABLAUF'),
                    sk_e(date('d.m.Y H:i', $ablauf)), $tage));
    } else {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_SCHL_ABLAUF'), sk_t('TEST.A_SCHL_UNBEKANNT'));
    }
    $vins = trim((string) $cfg['vins']);
    $vorschlag = $vins === '' ? sk_vins_vorschlag() : '';
    $zeilen[] = sk_pruefzeile($vins !== '' ? 1 : ($vorschlag !== '' ? -1 : 0), sk_t('TEST.F_VINS'),
        $vins !== '' ? sprintf(sk_t('TEST.A_VINS'), count(explode(',', $vins)))
                     : sk_t($vorschlag !== '' ? 'TEST.A_VINS_VORSCHLAG' : 'TEST.A_VINS_FEHLT'));
    $kont = sk_kontingent_lesen();
    $kz = array();
    if (isset($kont['sperre_bis']) && is_int($kont['sperre_bis']) && $kont['sperre_bis'] > time()) {
        $kz[] = sprintf(sk_t('TEST.A_KONTINGENT_UNKLAR'), sk_e(date('H:i:s', $kont['sperre_bis'])));
    }
    if (isset($kont['fahrzeuge']) && is_array($kont['fahrzeuge'])) {
        foreach ($kont['fahrzeuge'] as $vin => $k) {
            if (!is_array($k) || !isset($k['anfragen']) || !is_array($k['anfragen'])) {
                continue;
            }
            $n = 0;
            foreach ($k['anfragen'] as $t) {
                if (is_numeric($t) && (int) $t > time() - 3600) {
                    $n++;
                }
            }
            $grenze = isset($k['grenze']) && is_numeric($k['grenze']) ? (int) $k['grenze'] : 20;
            $sperre = isset($k['sperre_bis']) && is_numeric($k['sperre_bis']) && (int) $k['sperre_bis'] > time()
                ? (int) $k['sperre_bis'] : 0;
            $kz[] = sprintf(sk_t('TEST.A_KONTINGENT'), sk_e('...' . substr((string) $vin, -6)), $n, $grenze)
                . ($sperre ? ' ' . sprintf(sk_t('TEST.A_KONTINGENT_SPERRE'), sk_e(date('H:i:s', $sperre))) : '');
        }
    }
    $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_KONTINGENT'), $kz ? implode('<br>', $kz) : sk_t('TEST.A_KONTINGENT_KEINS'));

    $rechte = is_file($p['zugang']) ? (fileperms($p['zugang']) & 0777) : -1;
    $zeilen[] = sk_pruefzeile(($rechte >= 0 && ($rechte & 0077) === 0) ? 1 : 0,
        sk_t('TEST.F_RECHTE'),
        $rechte >= 0 ? '0' . decoct($rechte) : sk_t('TEST.A_ZUGANGSDATEI_FEHLT'));

    $fahrzeuge = sk_fahrzeuge();
    $zeilen[] = sk_pruefzeile(count($fahrzeuge) > 0 ? 1 : 0, sk_t('TEST.F_FAHRZEUGE'),
        count($fahrzeuge) > 0 ? sprintf(sk_t('TEST.A_FAHRZEUGE'), count($fahrzeuge))
                              : sk_t('TEST.A_KEINE_FAHRZEUGE'));

    // Ausgefallene Einzelabrufe benennen, statt sie zu verschweigen. Ein
    // Fahrzeug, das die Klimasteuerung nicht kennt, ist kein Fehler - ein
    // stillschweigend leeres Feld dagegen schon.
    $aus = array();
    foreach ($fahrzeuge as $nr => $f) {
        if (!empty($f['ausfaelle']) && is_array($f['ausfaelle'])) {
            foreach (array_keys($f['ausfaelle']) as $name) {
                $aus[] = $nr . ':' . $name;
            }
        }
    }
    if ($aus) {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_AUSFAELLE'), sk_e(implode(', ', $aus)));
    } elseif ($fahrzeuge) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_AUSFAELLE'), sk_t('TEST.A_KEINE_AUSFAELLE'));
    }

    $alter = sk_alter();
    if ($pid <= 0) {
        /* Die Frische wird nur beurteilt, wenn der Dienst laeuft (O12): ueber
         * einen angehaltenen Dienst einen Herzschlag zu beurteilen, ergab bis
         * 0.9.28 ein zweites Kreuz neben dem ersten. */
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_ABRUF'),
            ($alter < 0 ? sk_t('TEST.A_NIE_ABGERUFEN') : sprintf(sk_t('TEST.A_ABRUF_ALTER'), $alter))
            . ' &mdash; ' . sk_t('TEST.A_ABRUF_DIENST_AUS'));
    } elseif ($alter < 0) {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_ABRUF'), sk_t('TEST.A_NIE_ABGERUFEN'));
    } else {
        $frisch = $alter <= max(600, 3 * (int) $cfg['intervall']);
        $zeilen[] = sk_pruefzeile($frisch ? 1 : 0, sk_t('TEST.F_ABRUF'),
            sprintf(sk_t('TEST.A_ABRUF_ALTER'), $alter));
    }

    $zu = sk_zustand();
    if (!empty($zu['fehler'])) {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_LETZTER_FEHLER'), sk_e($zu['fehler']));
    }

    /* ZUERST der eigene Haken. Bis 0.9.12 prueste diese Stelle ausschliesslich
     * das LoxBerry-Gateway; $cfg['mqtt_ein'] - der Schalter, der bestimmt, ob
     * DIESES Plugin ueberhaupt sendet - wurde nirgends abgefragt. Bei
     * ausgeschaltetem Haken stand hier eine gruene MQTT-Zeile mit Broker und
     * UDP-Port, obwohl kein einziges Thema veroeffentlicht wurde. */
    $zeilen[] = sk_pruefzeile(!empty($cfg['mqtt_ein']) ? 1 : -1, sk_t('TEST.F_MQTT_EIN'),
        !empty($cfg['mqtt_ein'])
            ? sprintf(sk_t('TEST.A_MQTT_EIN'), sk_e($cfg['mqtt_topic']),
                      sk_t(!empty($cfg['mqtt_retain']) ? 'TEST.A_RETAIN_EIN' : 'TEST.A_RETAIN_AUS'))
            : sk_t('TEST.A_MQTT_PLUGIN_AUS'));

    /* EIN KREUZ NUR, WENN ES EINEN BETRIFFT. Berichtigt 31.08.2026.
     *
     * Bis 0.9.14 urteilte diese Zeile hart mit 0, sobald das Gateway fehlte
     * oder nicht auf Autostart stand - unabhaengig davon, ob dieses Plugin
     * ueberhaupt ueber MQTT sendet. Eine Anlage, die es bewusst nur ueber
     * HTTP anbindet, hatte damit ein dauerhaftes rotes Kreuz im Reiter Test.
     * Wer sich daran gewoehnt, uebersieht das naechste. Die Zeile darueber
     * macht es fuer denselben Sachverhalt seit 0.9.13 richtig und nimmt -1. */
    // 0.9.54: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $sk_hb = sk_pruef_praefix_haus($cfg);
    $zeilen[] = sk_pruefzeile($sk_hb[0], sk_e(sk_t('HAUSBEREICH.F_TEST')), $sk_hb[1]);
    $m = sk_mqtt_zustand();
    $mqtt_noetig = !empty($cfg['mqtt_ein']);
    if (!$m['gefunden']) {
        $zeilen[] = sk_pruefzeile($mqtt_noetig ? 0 : -1, sk_t('TEST.F_MQTT'),
            sk_t('TEST.A_MQTT_NICHT_GEFUNDEN'));
    } elseif ($m['autostart']) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_MQTT'),
            sk_e($m['broker']) . ':' . sk_e($m['brokerport']) . ' (UDP ' . (int) $m['udpport'] . ')');
    } else {
        $zeilen[] = sk_pruefzeile($mqtt_noetig ? 0 : -1, sk_t('TEST.F_MQTT'),
            sk_t('TEST.A_MQTT_AUS'));
    }

    /* ---- Der eigene Cron-Eintrag ----
     *
     * ERGAENZT 31.08.2026. Das Plugin sah bis dahin nie nach, ob sein
     * Cron-Eintrag ueberhaupt da ist - und an ihm haengt alles: der Waechter,
     * der den Dienst zurueckholt, und das vierte Lebenszeichen. Ein Plugin
     * kann vollstaendig installiert dastehen, alle Pruefungen gruen, und tut
     * nichts, weil sein Eintrag an der falschen Stelle liegt.
     *
     * is_dir() ist der Befund, nicht der Erfolg: LoxBerry fuehrt in diesen
     * Ordnern nur DATEIEN aus. Und die anderen Takte werden mitgesucht, weil
     * eine frueherer Fassung ihren Rest dort gelassen haben kann. */
    $cron_takt = 'cron.01min';
    $cron_datei = $p['home'] . '/system/cron/' . $cron_takt . '/' . $p['plugin'];
    $cron_reste = array();
    foreach (array('cron.reboot', 'cron.03min', 'cron.05min', 'cron.10min',
                   'cron.15min', 'cron.30min', 'cron.hourly', 'cron.daily') as $takt) {
        if (file_exists($p['home'] . '/system/cron/' . $takt . '/' . $p['plugin'])) {
            $cron_reste[] = $takt;
        }
    }
    if (is_file($cron_datei)) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_CRON'),
            sk_e($cron_takt . '/' . $p['plugin'])
            . ($cron_reste ? ' &mdash; ' . sprintf(sk_t('TEST.A_CRON_RESTE'),
                                                   sk_e(implode(', ', $cron_reste))) : ''));
    } elseif (is_dir($cron_datei)) {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_CRON'), sk_t('TEST.A_CRON_VERZEICHNIS'));
    } elseif (!is_dir($p['home'] . '/system/cron')) {
        // Kein Cron-Baum: hier ist nichts zu messen, und das ist kein Haken.
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_CRON'), sk_t('TEST.A_CRON_UNKLAR'));
    } else {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_CRON'),
            sprintf(sk_t('TEST.A_CRON_FEHLT'), sk_e($cron_takt))
            . ($cron_reste ? ' ' . sprintf(sk_t('TEST.A_CRON_RESTE'),
                                           sk_e(implode(', ', $cron_reste))) : ''));
    }

    /* ---- Reiter: Liste, Beschriftungen und Bereiche ----
     * Der Fall, den kein Werkzeug dieses Hauses hier gesehen hat: die Leiste
     * entsteht in einer Schleife, und hausstandard_pruefen.py sucht
     * woertliche Namen im Quelltext - es meldete einen Strich, also "nichts
     * gemessen", was sich wie "nichts zu beanstanden" liest. */
    $r = sk_reiter_lesen();
    if ($r === null || !$r['liste'] || !$r['bereiche']) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_REITER'),
            sk_t('TEST.A_REITER_UNKLAR'));
    } else {
        $abw = array();
        $ohne_bereich = array_values(array_diff($r['liste'], $r['bereiche']));
        if ($ohne_bereich) {
            $abw[] = sprintf(sk_t('TEST.A_REITER_OHNE_BEREICH'),
                sk_e(implode(', ', $ohne_bereich)));
        }
        $ohne_liste = array_values(array_diff($r['bereiche'], $r['liste']));
        if ($ohne_liste) {
            $abw[] = sprintf(sk_t('TEST.A_REITER_OHNE_LISTE'),
                sk_e(implode(', ', $ohne_liste)));
        }
        $ohne_text = array_values(array_diff($r['liste'], $r['text']));
        if ($ohne_text) {
            $abw[] = sprintf(sk_t('TEST.A_REITER_OHNE_TEXT'),
                sk_e(implode(', ', $ohne_text)));
        }
        // Ein woertlicher Eintrag in der Leiste, den die Liste nicht kennt.
        // Heute gibt es keinen - aber wer die Schleife spaeter aufloest,
        // soll es hier erfahren und nicht am Bildschirm.
        $leiste_fremd = array_values(array_diff($r['leiste_fest'], $r['liste']));
        if ($leiste_fremd) {
            $abw[] = sprintf(sk_t('TEST.A_REITER_LEISTE_FEST'),
                sk_e(implode(', ', $leiste_fremd)));
        }
        $zeilen[] = sk_pruefzeile($abw ? 0 : 1, sk_t('TEST.F_REITER'),
            $abw ? sprintf(sk_t('TEST.A_REITER_FEHL'), implode(' ', $abw))
                 : sprintf(sk_t('TEST.A_REITER_OK'), count($r['liste'])));
    }

    $zeilen[] = sk_pruefzeile(!empty($cfg['steuerung_ein']) ? 1 : -1, sk_t('TEST.F_STEUERUNG'),
        !empty($cfg['steuerung_ein']) ? sk_t('TEST.A_STEUERUNG_EIN') : sk_t('TEST.A_STEUERUNG_AUS'));

    /* Die Konfigurationslage.
     *
     * Ein fremder Schluessel WIRKT NICHT, und genau das ueberrascht: man hat
     * etwas eingestellt, es steht in der Datei, und es tut nichts. Reste einer
     * aelteren Fassung, ein Tippfehler von Hand, oder - der teuerste Fall -
     * ein umbenannter Schluessel, dessen Uebernahme vergessen wurde. Ein
     * ABGEWIESENER Wert ist dasselbe eine Stufe weiter: der Schluessel ist
     * richtig, der Wert unbrauchbar, und es gilt die Vorgabe.
     *
     * Bis 0.9.12 nannte der Reiter Test nichts davon. */
    $lage = sk_config_lage();
    /* Frage 59 (18.11.2026): verworfene und ungueltige Eintraege im Block tts mit den Saetzen des Sprachmoduls. */
    $sk_tm = sk_tts_saetze(isset($lage['tts_lage']) && is_array($lage['tts_lage']) ? $lage['tts_lage'] : array());
    if (!$lage['fremd'] && !$lage['abgewiesen'] && !$lage['fehlend'] && !$sk_tm) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_CFG_LAGE'), sk_t('TEST.A_CFG_SAUBER'));
    } else {
        $teile = array();
        if ($lage['fremd']) {
            $teile[] = sprintf(sk_t('TEST.A_CFG_FREMD'), sk_e(implode(', ', $lage['fremd'])));
        }
        $sk_ab = $sk_tm ? array_values(array_diff($lage['abgewiesen'], array('tts'))) : $lage['abgewiesen'];     // Frage 76
        if ($sk_ab) {
            $teile[] = sprintf(sk_t('TEST.A_CFG_ABGEWIESEN'),
                               sk_e(implode(', ', $sk_ab)));
        }
        if ($lage['fehlend']) {
            $teile[] = sprintf(sk_t('TEST.A_CFG_FEHLEND'), count($lage['fehlend']));
        }
        if ($sk_tm) {
            $teile[] = sk_e(implode(' ', $sk_tm));
        }
        $zeilen[] = sk_pruefzeile($lage['fremd'] || $lage['abgewiesen'] || $sk_tm ? 0 : -1,
                                  sk_t('TEST.F_CFG_LAGE'), implode(' ', $teile));
    }

    /* ---- Ist die Konfiguration heil? (C8, Durchgang 01.10.2026) ----
     * Pflichtzeile nach Regeln/04: ok / leer / frueher beschaedigt / kaputt.
     * Bis 0.9.28 stand hier nur die Zeile darueber, und sie zeigte gruen
     * "jeder Schluessel ist bekannt", waehrend eine beschaedigte Datei eben
     * still ersetzt worden war (gemessen K1/K2). Die beiseitegelegte Fassung
     * (.kaputt) ist der Beleg, dass es geschah. */
    $kaputt_datei = $p['config'] . '.kaputt';
    if ($lage['lage'] === 'kaputt') {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_CFG_HEIL'), sk_t('TEST.A_CFG_HEIL_KAPUTT'));
    } elseif ($lage['lage'] !== 'ok') {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_CFG_HEIL'), sk_t('TEST.A_CFG_HEIL_LEER'));
    } elseif (is_file($kaputt_datei)) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_CFG_HEIL'),
            sprintf(sk_t('TEST.A_CFG_HEIL_ALT'), sk_e(date('d.m.Y H:i', (int) @filemtime($kaputt_datei))),
                    sk_e(basename($kaputt_datei))));
    } else {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_CFG_HEIL'), sk_t('TEST.A_CFG_HEIL_OK'));
    }

    /* Der Wachposten. Er ist ohne Aktionstoken wirkungslos - fail closed -,
     * und dann laesst sich in dieser Oberflaeche gar nichts mehr absenden.
     * Das ist ein Zustand, den man sehen muss, nicht einen, den man erraet. */
    /* ---- Antwortet der eigene Endpunkt? ---- */
    $ep = $netz ? sk_endpunkt_probe() : sk_endpunkt_probe_gespeichert();
    if ($ep['stand'] === -1 && !empty($ep['nicht_geprueft'])) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_ENDPUNKT'), sk_t('TEST.A_ENDPUNKT_NICHT_GEPRUEFT'));
    } elseif ($ep['stand'] === 1) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_ENDPUNKT'), sk_t('TEST.A_ENDPUNKT_OK'));
    } elseif ($ep['stand'] === 0) {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_ENDPUNKT'),
            sprintf(sk_t('TEST.A_ENDPUNKT_FALSCH'), sk_e($ep['text'])));
    } else {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_ENDPUNKT'),
            sprintf(sk_t('TEST.A_ENDPUNKT_UNKLAR'), sk_e($ep['text'])));
    }

    /* GEZAEHLT, NICHT BEHAUPTET. Berichtigt 31.08.2026.
     *
     * Diese Zeile setzte den Haken allein daran, dass ein Merkmal gebildet
     * werden KANN - und ihr Antworttext lautet "jedes Formular dieser Seite
     * fuehrt ein Merkmal". Ueber die Formulare wurde nichts gezaehlt. Sie
     * stuende also auch dann gruen da, wenn morgen ein Formular ohne Merkmal
     * dazukaeme. Ein Formular vergisst man; das ist der ganze Grund, warum
     * der Hausstandard hier eine ZAEHLUNG verlangt.
     *
     * Gelesen wird der Quelltext der Oberflaeche, wie in sk_reiter_lesen().
     * Und die Zahl der angesehenen Stellen steht in der Antwort: eine Null
     * ist dann kein "in Ordnung", sondern der Hinweis, dass nichts gemessen
     * wurde. */
    $f = sk_formulare_lesen();
    if ($f === null || $f['formulare'] === 0) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_WACHPOSTEN'),
            sk_t('TEST.A_WACHPOSTEN_UNKLAR'));
    } elseif (sk_formtoken() === '') {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_WACHPOSTEN'), sk_t('TEST.A_WACHPOSTEN_LEER'));
    } elseif ($f['merkmal'] === $f['formulare'] && $f['activetab'] >= $f['formulare']) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_WACHPOSTEN'),
            sprintf(sk_t('TEST.A_WACHPOSTEN_OK'), $f['formulare']));
    } else {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_WACHPOSTEN'),
            sprintf(sk_t('TEST.A_WACHPOSTEN_LUECKE'),
                    $f['merkmal'], $f['formulare'], $f['activetab']));
    }

    /* ---- Die Themenliste gegen den Sendecode ----
     *
     * ERGAENZT 31.08.2026. Die Tabelle im Reiter MQTT ist die ANLEITUNG: wer
     * einen virtuellen Eingang anlegt, benennt ihn danach. Laeuft sie gegen
     * den Sendecode aus, legt der Anwender Eingaenge an, die dauerhaft auf 0
     * stehen - ohne Fehlermeldung. Gelesen wird der Quelltext des Dienstes
     * statisch, und verglichen wird deshalb auch statisch: gegen die
     * VEREINIGUNG aller Zweige, nicht gegen den, der gerade laeuft. */
    $t = sk_themen_vergleich();
    if ($t === null) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_THEMEN'), sk_t('TEST.A_THEMEN_UNKLAR'));
    } elseif (!$t['fehlend'] && !$t['ueberzaehlig']) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_THEMEN'),
            sprintf(sk_t('TEST.A_THEMEN_OK'), $t['gezaehlt']));
    } else {
        $teile = array();
        if ($t['fehlend']) {
            $teile[] = sprintf(sk_t('TEST.A_THEMEN_FEHLEND'),
                               sk_e(implode(', ', $t['fehlend'])));
        }
        if ($t['ueberzaehlig']) {
            $teile[] = sprintf(sk_t('TEST.A_THEMEN_UEBERZAEHLIG'),
                               sk_e(implode(', ', $t['ueberzaehlig'])));
        }
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_THEMEN'), implode(' ', $teile));
    }

    /* ---- Welche Themen fluechtig bleiben: Oberflaeche gegen Dienst ----
     *
     * ERGAENZT 0.9.21. Die Spalte Retain im Reiter MQTT kommt aus
     * sk_mqtt_ohne_retain(), gesendet wird nach MQTT_OHNE_RETAIN im Dienst.
     * Laufen beide auseinander, steht in der Anleitung "behalten" fuer ein
     * Thema, das fluechtig hinausgeht - oder umgekehrt. */
    $r = sk_retain_vergleich();
    if ($r === null) {
        $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_RETAIN_LISTE'), sk_t('TEST.A_RETAIN_LISTE_UNKLAR'));
    } elseif (!$r['nur_php'] && !$r['nur_py']) {
        $zeilen[] = sk_pruefzeile(1, sk_t('TEST.F_RETAIN_LISTE'),
            sprintf(sk_t('TEST.A_RETAIN_LISTE_OK'), $r['gezaehlt']));
    } else {
        $zeilen[] = sk_pruefzeile(0, sk_t('TEST.F_RETAIN_LISTE'),
            sprintf(sk_t('TEST.A_RETAIN_LISTE_ABWEICHUNG'),
                    sk_e(implode(', ', $r['nur_php']) ?: '-'),
                    sk_e(implode(', ', $r['nur_py']) ?: '-')));
    }

    /* ---- Sind die Vorlagen wohlgeformt? ----
     *
     * ERGAENZT 31.08.2026. Eine kaputte Importdatei merkt der Anwender sonst
     * erst in Loxone Config - und dort sucht er den Fehler bei sich. Geprueft
     * wird JEDE der fuenf erzeugbaren Arten, mit dem Parser, nicht mit einem
     * Suchmuster. */
    $arten = array_keys(sk_vorlagenarten());
    $kaputt = array();
    $libxml_vorher = libxml_use_internal_errors(true);
    foreach ($arten as $art) {
        $v = sk_vorlage(1, $art);
        if (!is_array($v) || count($v) < 2 || simplexml_load_string($v[1]) === false) {
            $kaputt[] = $art;
        }
    }
    libxml_clear_errors();
    libxml_use_internal_errors($libxml_vorher);
    $zeilen[] = sk_pruefzeile($kaputt ? 0 : 1, sk_t('TEST.F_VORLAGEN'),
        $kaputt ? sprintf(sk_t('TEST.A_VORLAGEN_KAPUTT'), sk_e(implode(', ', $kaputt)))
                : sprintf(sk_t('TEST.A_VORLAGEN_OK'), count($arten)));

    // Nr. 36 b (seit 0.9.30): die Sprachausgabe. Alexa-NG/Chromecast werden nur bei offenem
    // Reiter Test gefragt (selftest=1, spricht nicht); der Music Server nie.
    $zeilen[] = sk_ansage_zeile($netz);

    /* Gruppe 41 (0.9.34): Gateway V2 (einheitliche Pruefzeile), Befehlsbruecke, HTTP-Endpunkt,
     * Haus-Quellen und Vorklimatisierung. Grau (-1) heisst: nicht feststellbar oder bewusst aus. */
    list($sk_v2ok, $sk_v2txt) = sk_v2_haken_lage($cfg);
    $zeilen[] = sk_pruefzeile($sk_v2ok === 2 ? -1 : (int) $sk_v2ok, sk_t('PRUEF.V2_FRAGE'), sk_e($sk_v2txt));
    list($sk_bbok, $sk_bbtxt) = sk_bruecke_lage();
    $zeilen[] = sk_pruefzeile($sk_bbok === true ? 1 : ($sk_bbok === null ? -1 : 0), sk_t('BEFEHL.F_BRUECKE'), sk_e($sk_bbtxt));
    if (!empty($cfg['befehle_mqtt_ein'])) {
        list($sk_prc, $sk_paus) = sk_bruecke_pruefen();
        $sk_pf = array_values(array_filter($sk_paus, function ($z) { return strpos($z, '[FEHL]') !== false; }));
        $zeilen[] = sk_pruefzeile($sk_prc === 0 ? 1 : 0, sk_t('BEFEHL.F_PRUEFEN'),
            $sk_prc === 0 ? sk_t('BEFEHL.T_PRUEFEN_OK') : sk_e(implode(' ', array_slice($sk_pf ? $sk_pf : $sk_paus, 0, 3))));
    }
    $zeilen[] = sk_pruefzeile(-1, sk_t('TEST.F_HTTP_ENDPUNKT'),
        !empty($cfg['endpunkt_ein']) ? sk_t('TEST.A_HTTP_ENDPUNKT_EIN') : sk_t('TEST.A_HTTP_ENDPUNKT_AUS'));
    foreach (sk_haus_pruefzeilen($cfg) as $sk_hz) {
        $zeilen[] = sk_pruefzeile((int) $sk_hz[1], sk_e($sk_hz[0]), sk_e($sk_hz[2]));
    }
    list($sk_sfs, $sk_sft) = sk_sammel_lage($cfg);
    $zeilen[] = sk_pruefzeile($sk_sfs, sk_t('EINST.F_HAUS_FAHRZEUG'), sk_e($sk_sft));
    list($sk_sb_ok, $sk_sb_satz) = schaubild_pruefzeile(require __DIR__ . '/schaubild_linie.php');
    $zeilen[] = sk_pruefzeile($sk_sb_ok ? 1 : 0, sk_t('SCHAUBILD.PRUEFUNG'), sk_e($sk_sb_satz));
    $sk_vz = sk_vorklima_pruefzeile($cfg);
    if ($sk_vz !== null) {
        $zeilen[] = sk_pruefzeile($sk_vz[0] === 2 ? -1 : (int) $sk_vz[0], sk_t('HAUS.VK_FRAGE'), sk_e($sk_vz[1]));
    }

    /* Gemeinsames Uhrmodul (Frage 95): Systemuhr gegen die Kopfzeile Date der Cloud - nur melden. */
    list($uhr_s, $uhr_t) = uhr_pruefzeile(array('ordner' => $p['datadir'], 'dienst' => 'Skoda', 't' => 'sk_t'));
    $uhr_z = sk_pruefzeile($uhr_s === 1 ? 1 : -1, htmlspecialchars(uhr_frage(array('t' => 'sk_t')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($uhr_t, ENT_QUOTES, 'UTF-8'));
    $uhr_z['uhr'] = $uhr_s;
    $zeilen[] = $uhr_z;

    return $zeilen;
}

/**
 * Welche Reiternamen kennen die Liste und die Bereiche?
 *
 * Gelesen wird der QUELLTEXT der Oberflaeche, nicht der Zustand zur Laufzeit.
 * Nur so faellt ein Bereich auf, den es in der Datei gibt und den zur Laufzeit
 * niemand oeffnet.
 *
 * Die Reiterleiste wird NICHT verglichen, und das ist keine Luecke: sie
 * entsteht in einer Schleife ueber dieselbe Liste und kann deshalb nicht
 * abweichen. Woertliche Eintraege in der Leiste - die es hier nicht gibt -
 * wuerden trotzdem auffallen; sie werden mitgelesen.
 */
function sk_reiter_lesen()
{
    $f = __DIR__ . '/index.php';
    if (!is_file($f)) {
        return null;
    }
    $t = (string) @file_get_contents($f);
    $aus = array('liste' => array(), 'text' => array(),
                 'bereiche' => array(), 'leiste_fest' => array());
    if (preg_match('/\$sk_reiter\s*=\s*array\((.*?)\);/s', $t, $m)) {
        preg_match_all("/'([a-z0-9]+)'\s*=>/", $m[1], $x);
        $aus['liste'] = $x[1];
        // Liste und Beschriftung stehen hier in EINER Tabelle - es gibt
        // nichts, was auseinanderlaufen koennte.
        $aus['text'] = $x[1];
    }
    preg_match_all('/id="tab-([a-z0-9]+)"/', $t, $z);
    $aus['bereiche'] = $z[1];
    preg_match_all('/data-ziel="tab-([a-z0-9]+)"/', $t, $y);
    $aus['leiste_fest'] = $y[1];
    return $aus;
}

/**
 * Ruft den EIGENEN Endpunkt wirklich auf - ueber 127.0.0.1, als HTTP.
 *
 * ERGAENZT 31.08.2026. Das ist die Fehlerklasse, die keine Leseprüfung sieht:
 * auf dem installierten LoxBerry liegen webfrontend/html und
 * webfrontend/htmlauth in GETRENNTEN Baeumen. Ein 'require' oder ein Pfad,
 * der im ausgepackten Archiv aufgeht, geht dort nicht auf - und der Endpunkt
 * antwortet mit HTTP 500 und leerem Rumpf. Gemerkt hat das in anderen Linien
 * niemand, weil ihn nur der Miniserver aufruft und der kein Protokoll liest.
 *
 * Gefragt wird mit ?selftest=1: das beantwortet genau die Frage, ob der
 * Endpunkt erreichbar ist und das Token stimmt, und loest keine Wirkung aus.
 *
 * DREI AUSGAENGE, nicht zwei. "Ich kann es nicht messen" darf nicht wie "in
 * Ordnung" aussehen: fehlt allow_url_fopen oder antwortet niemand auf 127.0.0.1
 * (eigener Port, Reverse Proxy), ist das ein Strich und kein Haken.
 *
 * ZWISCHENGESPEICHERT, 300 s. Ohne das ruft sich der Webserver bei jedem
 * Klick selbst auf - und weil die Oberflaeche alle Reiter mitrendert, waere
 * das JEDER Seitenaufbau.
 */
function sk_endpunkt_probe()
{
    $p = sk_paths();
    $marke = $p['datadir'] . '/endpunktprobe.json';
    $alt = sk_json_lesen($marke);
    if (isset($alt['ts']) && (time() - (int) $alt['ts']) < 300 && isset($alt['stand'])) {
        return $alt;
    }
    $token = sk_token();
    $erg = array('ts' => time(), 'stand' => -1, 'text' => '');
    if ($token === '') {
        $erg['text'] = 'kein Token';
        return $erg;
    }
    if (!function_exists('curl_init')
            && (!function_exists('file_get_contents') || !ini_get('allow_url_fopen'))) {
        $erg['text'] = 'weder curl noch allow_url_fopen';
        return $erg;
    }
    /* Der Port ist der, unter dem diese Seite gerade ausgeliefert wird -
     * geraten wird er nicht. Auf 127.0.0.1, nicht auf HTTP_HOST: die Adresse,
     * die ein Programm benutzt, und die, die ein Mensch anklickt, sind zwei
     * verschiedene Dinge. */
    $port = isset($_SERVER['SERVER_PORT']) ? (int) $_SERVER['SERVER_PORT'] : 80;
    $schema = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $url = $schema . '://127.0.0.1' . ($port && $port !== 80 && $port !== 443 ? ':' . $port : '')
         . '/plugins/' . $p['plugin'] . '/index.php?selftest=1&token=' . rawurlencode($token);
    if (function_exists('curl_init')) {
        /* curl meldet ueber seinen Rueckgabewert und schreibt nichts in den
         * Fehlerkanal - deshalb steht es vorn. */
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // 3 s (O11, Regeln/04: Netzpruefungen mit 3 s Zeitgrenze; bis 0.9.28 5 s).
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        $antwort = curl_exec($ch);
        $curlfehler = curl_error($ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
        if ($antwort === false) {
            $erg['text'] = $curlfehler !== '' ? $curlfehler : sk_t('TEST.E_KEINE_ANTWORT');
            sk_json_schreiben($marke, $erg);
            return $erg;
        }
    } else {
        $ctx = stream_context_create(array(
            'http' => array('timeout' => 3, 'ignore_errors' => true,
                            'header' => "Connection: close\r\n"),
            'ssl'  => array('verify_peer' => false, 'verify_peer_name' => false),
        ));
        /* Ein eigener Aufnehmer um genau diesen Aufruf. Das '@' allein
         * genuegt nicht: es unterdrueckt die Anzeige, ruft aber weiterhin
         * einen mit set_error_handler() eingehaengten Aufnehmer - und dann
         * steht eine WARNUNG im Protokoll, wo in Wahrheit nur die erwartete
         * Antwort ausblieb. */
        set_error_handler(function () { return true; });
        $antwort = file_get_contents($url, false, $ctx);
        restore_error_handler();
        if ($antwort === false) {
            $erg['text'] = sk_t('TEST.E_KEINE_ANTWORT');
            sk_json_schreiben($marke, $erg);
            return $erg;
        }
    }
    $erste = trim(strtok((string) $antwort, "\n"));
    if (strpos($erste, 'SELFTEST;OK=1') === 0) {
        $erg['stand'] = 1;
    } else {
        $erg['stand'] = 0;
    }
    $erg['text'] = substr($erste, 0, 120);
    sk_json_schreiben($marke, $erg);
    return $erg;
}

/**
 * Das letzte Ergebnis der Endpunktprobe, ohne Netz (O11). Fehlt es, heisst
 * das "nicht geprueft" - kein Haken und kein Kreuz.
 */
function sk_endpunkt_probe_gespeichert()
{
    $alt = sk_json_lesen(sk_paths()['datadir'] . '/endpunktprobe.json');
    if (isset($alt['ts'], $alt['stand']) && in_array($alt['stand'], array(-1, 0, 1), true)) {
        $alt['text'] = (isset($alt['text']) ? (string) $alt['text'] : '')
                     . ' (' . sprintf(sk_t('TEST.A_ENDPUNKT_ALT'), max(0, time() - (int) $alt['ts'])) . ')';
        return $alt;
    }
    return array('ts' => 0, 'stand' => -1, 'text' => '', 'nicht_geprueft' => 1);
}

/**
 * Zaehlt die Formulare der Oberflaeche und ihre Merkmale.
 *
 * Gelesen wird der QUELLTEXT, nicht der Zustand zur Laufzeit - wie in
 * sk_reiter_lesen() und aus demselben Grund: ein Formular, das nur unter
 * einer Bedingung gerendert wird, faellt sonst durch.
 *
 * Gezaehlt werden drei Dinge, und alle drei stehen in der Antwort: die
 * oeffnenden Formularmarken mit POST-Methode, die Aufrufe des
 * Merkmalbausteins und die versteckten Reiterfelder. Die Suchmuster
 * stehen unten im Code und ABSICHTLICH nicht hier im Wortlaut: ein
 * Kommentar, der die gesuchte Form selbst traegt, wird vom Pruefwerkzeug
 * mitgezaehlt - das ist in diesem Haus schon dreimal passiert, und beim
 * Einbau dieser Funktion zum vierten Mal.
 *
 * activetab wird mit >= verglichen: der Reiterwaehler im JavaScript traegt
 * denselben Namen und zaehlt mit, ohne ein Formular zu sein.
 *
 * Rueckgabe: array oder null, wenn die Datei nicht lesbar ist.
 */
function sk_formulare_lesen()
{
    $f = __DIR__ . '/index.php';
    if (!is_file($f)) {
        return null;
    }
    $q = @file_get_contents($f);
    if ($q === false) {
        return null;
    }
    preg_match_all('/<' . 'form\b.*?<\/form>/s', $q, $je);
    return array(
        'formulare' => preg_match_all('/<' . 'form\b[^>]*method\s*=\s*"post"/i', $q),
        'merkmal'   => count(preg_grep('/sk_formfeld\s*\(/', $je[0])),
        'activetab' => preg_match_all('/name\s*=\s*"activetab"/', $q),
    );
}

/**
 * Deckt sich die Themenliste des Reiters MQTT mit dem Sendecode?
 *
 * Die Liste ist die Anleitung. Laeuft sie gegen den Dienst aus, legt der
 * Anwender virtuelle Eingaenge an, die nie etwas empfangen - und niemand
 * bekommt eine Meldung.
 *
 * Gelesen wird bin/skoda.py statisch. Deshalb wird auch statisch verglichen:
 * gegen die VEREINIGUNG dessen, was der Code veroeffentlichen kann, nicht
 * gegen den Zweig, der bei dieser Konfiguration gerade laeuft. Eine Pruefung,
 * die statisch liest und dynamisch vergleicht, steht auf jeder normalen
 * Anlage rot.
 *
 * Rueckgabe: array('gezaehlt','fehlend','ueberzaehlig') oder null, wenn der
 * Dienst nicht lesbar ist - "nicht messbar" ist kein Haken.
 */
/* sk_py_tupel() steht seit 0.9.34 in sk_lib.php (Gruppe 41: die Hakenliste liest dieselben Tupel). */

/**
 * Die Liste der fluechtigen Themen in PHP gegen die in bin/skoda.py.
 * Rueckgabe: array('nur_php', 'nur_py', 'gezaehlt') oder null.
 */
function sk_retain_vergleich()
{
    $quelle = sk_paths()['bindir'] . '/skoda.py';
    $q = is_file($quelle) ? @file_get_contents($quelle) : false;
    if ($q === false) {
        return null;
    }
    $py = sk_py_tupel($q, 'MQTT_OHNE_RETAIN');
    if (!$py) {
        return null;
    }
    $php = sk_mqtt_ohne_retain();
    return array(
        'gezaehlt' => count(array_unique($py)),
        'nur_php'  => array_values(array_diff($php, $py)),
        'nur_py'   => array_values(array_diff($py, $php)),
    );
}

function sk_themen_vergleich()
{
    $p = sk_paths();
    $quelle = $p['bindir'] . '/skoda.py';
    if (!is_file($quelle)) {
        return null;
    }
    $q = @file_get_contents($quelle);
    if ($q === false || strpos($q, 'MQTT_FELDER') === false) {
        return null;
    }
    /* Die drei Listen des Dienstes: MQTT_FELDER traegt Zahlen- und
     * Schaltwerte, MQTT_TEXTFELDER die Texte, MQTT_SIGNALFELDER (seit dem
     * Durchgang 01.10.2026, M3) fahrzeugN/ok und fahrzeugN/ts. */
    $dienst = array();
    foreach (array('MQTT_FELDER', 'MQTT_TEXTFELDER', 'MQTT_SIGNALFELDER') as $name) {
        $t = sk_py_tupel($q, $name);
        if ($t === null) {
            return null;
        }
        $dienst = array_merge($dienst, $t);
    }
    if (!$dienst) {
        return null;
    }
    /* Und die Anleitung: aus sk_mqtt_themen() die Themen unterhalb von
     * fahrzeugN/ - nur die stammen aus den beiden Listen oben. Die
     * Zustandsthemen (status/...) entstehen an anderer Stelle im Dienst und
     * werden hier nicht verglichen; das steht auch in der Antwort. */
    $liste = array();
    foreach (sk_mqtt_themen() as $thema => $bedeutung) {
        if (preg_match('#^fahrzeug\{?N?\}?[0-9]*/(.+)$#', $thema, $m)) {
            $liste[] = $m[1];
        }
    }
    $liste = array_values(array_unique($liste));
    $dienst = array_values(array_unique($dienst));
    sort($liste);
    sort($dienst);
    return array(
        'gezaehlt'     => count($liste),
        'fehlend'      => array_values(array_diff($dienst, $liste)),
        'ueberzaehlig' => array_values(array_diff($liste, $dienst)),
    );
}

/** Die Zeile der Sprachausgabe: Ausgabeart, letzte Ansage und die eingeschalteten Anlaesse. */
function sk_ansage_zeile($netz)
{
    $cfg = sk_config();
    list($st, $html) = ansage_pruefzeile(sk_ansage_pruefblock(), (bool) $netz, sk_ansage_k());
    $an = array();
    foreach (sk_ansage_anlaesse() as $a) {
        if (!empty($cfg[$a[0]])) {
            $an[] = sk_e(sk_t($a[1]));
        }
    }
    $html .= ' ' . sprintf(sk_t('TEST.A_ANSAGE_ANLAESSE'), count($an),
                           $an ? implode('; ', $an) : sk_e(sk_t('TEST.A_ANSAGE_KEINE')));
    // -2 (aus, nicht gefragt) ist hier ein Hinweis, kein Haken.
    return sk_pruefzeile($st === -2 ? -1 : $st, sk_t('TEST.F_ANSAGE'), $html);
}

/**
 * Fuehrt eine Aktion des Reiters Test aus.
 * Rueckgabe: array(stand, Meldung) - stand wie bei sk_befehl_absetzen.
 */
function sk_test_aktion($aktion)
{
    $nr = isset($_POST['test_fahrzeug']) && is_string($_POST['test_fahrzeug'])
        ? (string) $_POST['test_fahrzeug'] : '1';
    if (!preg_match('/^[0-9]{1,2}$/', $nr)) {
        return array(0, sk_t('TEST.M_FAHRZEUG_UNGUELTIG'));
    }

    switch ($aktion) {
        case 'abruf':
            return sk_befehl_absetzen(array('aktion' => 'abruf'), 10);

        case 'klima_start':
            $temp = isset($_POST['test_temp']) && is_string($_POST['test_temp'])
                ? str_replace(',', '.', (string) $_POST['test_temp']) : '';
            if (!preg_match('/^[0-9]{1,2}(\.[05])?$/', $temp)) {
                return array(0, sk_t('TEST.M_TEMP_UNGUELTIG'));
            }
            return sk_befehl_absetzen(array('aktion' => 'klima_start', 'fahrzeug' => $nr, 'temp' => $temp));

        case 'klima_stop':
            return sk_befehl_absetzen(array('aktion' => 'klima_stop', 'fahrzeug' => $nr));

        /* Bis 0.9.12 fehlten diese drei. Der Endpunkt nahm sie an, der Dienst
         * fuehrte sie aus, und der Reiter Test bot sie nicht an - die
         * Standlueftung liess sich damit ueberhaupt nicht erproben, ohne
         * vorher die ganze Loxone-Anbindung zu bauen. */
        case 'lueftung_start':
            return sk_befehl_absetzen(array('aktion' => 'lueftung_start', 'fahrzeug' => $nr));

        case 'lueftung_stop':
            return sk_befehl_absetzen(array('aktion' => 'lueftung_stop', 'fahrzeug' => $nr));

        case 'laden_start':
            return sk_befehl_absetzen(array('aktion' => 'laden_start', 'fahrzeug' => $nr));

        case 'laden_stop':
            return sk_befehl_absetzen(array('aktion' => 'laden_stop', 'fahrzeug' => $nr));

        case 'ladegrenze':
            $p = isset($_POST['test_prozent']) && is_string($_POST['test_prozent'])
                ? (string) $_POST['test_prozent'] : '';
            if (!preg_match('/^[0-9]{1,3}$/', $p)) {
                return array(0, sk_t('TEST.M_PROZENT_UNGUELTIG'));
            }
            return sk_befehl_absetzen(array('aktion' => 'ladegrenze', 'fahrzeug' => $nr, 'prozent' => (int) $p));

        default:
            return array(0, sk_t('TEST.M_UNBEKANNT'));
    }
}

/**
 * Mini-SVG: Fuellstand ueber EINEN Tag (0 bis 24 h, 0 bis 100 %).
 *
 * $tag ist 'YYYYMMDD'; leer heisst heute. Bis 0.9.12 war der Tag fest auf
 * heute verdrahtet - die Tagesdateien der Vortage lagen da und wurden nie
 * angesehen, obwohl der Dienst sie so lange behaelt, wie 'verlauf_tage' sagt.
 */
function sk_soc_svg($punkte, $tag = '')
{
    $w = 720; $h = 120; $x0 = 34; $y0 = 8; $pw = $w - $x0 - 8; $ph = $h - $y0 - 20;
    $tag0 = ($tag !== '' && preg_match('/^[0-9]{8}$/', $tag))
        ? (int) strtotime(substr($tag, 0, 4) . '-' . substr($tag, 4, 2) . '-'
                          . substr($tag, 6, 2) . ' 00:00')
        : (int) strtotime('today 00:00');
    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" style="width:100%;max-width:' . $w
         . 'px;height:auto;background:#fafafa;border:1px solid #e0e0e0;border-radius:8px;"'
         . ' xmlns="http://www.w3.org/2000/svg">';
    foreach (array(0, 25, 50, 75, 100) as $pct) {
        $y = $y0 + $ph - $ph * $pct / 100;
        $svg .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . ($x0 + $pw) . '" y2="' . $y
              . '" stroke="#e5e5e5" stroke-width="1"/>';
        $svg .= '<text x="' . ($x0 - 5) . '" y="' . ($y + 3)
              . '" font-size="9" fill="#999" text-anchor="end">' . $pct . '</text>';
    }
    foreach (array(0, 6, 12, 18, 24) as $hh) {
        $x = $x0 + $pw * $hh / 24;
        $svg .= '<line x1="' . $x . '" y1="' . $y0 . '" x2="' . $x . '" y2="' . ($y0 + $ph)
              . '" stroke="#eeeeee" stroke-width="1"/>';
        $svg .= '<text x="' . $x . '" y="' . ($h - 6)
              . '" font-size="9" fill="#999" text-anchor="middle">' . $hh . ':00</text>';
    }
    $poly = array();
    foreach ($punkte as $pt) {
        $anteil = ($pt[0] - $tag0) / 86400;
        if ($anteil < 0 || $anteil > 1) {
            continue;
        }
        $poly[] = round($x0 + $pw * $anteil, 1) . ','
                . round($y0 + $ph - $ph * max(0, min(100, $pt[1])) / 100, 1);
    }
    if (count($poly) >= 2) {
        $erst = explode(',', $poly[0]);
        $letzt = explode(',', $poly[count($poly) - 1]);
        $svg .= '<polygon points="' . $erst[0] . ',' . ($y0 + $ph) . ' ' . implode(' ', $poly) . ' '
              . $letzt[0] . ',' . ($y0 + $ph) . '" fill="#6dac20" opacity="0.15"/>';
        $svg .= '<polyline points="' . implode(' ', $poly) . '" fill="none" stroke="#6dac20" stroke-width="2"/>';
        $svg .= '<circle cx="' . $letzt[0] . '" cy="' . $letzt[1] . '" r="3" fill="#6dac20"/>';
    } else {
        $svg .= '<text x="' . ($x0 + $pw / 2) . '" y="' . ($y0 + $ph / 2)
              . '" font-size="11" fill="#aaa" text-anchor="middle">'
              . sk_e(sk_t('TEST.KEINE_MESSPUNKTE')) . '</text>';
    }
    return $svg . '</svg>';
}

<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('sk_config')) {
    $sk_sb = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $sk_sb . '/sk_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('sk_schaubild')) {

/** Eine gespeicherte Zahl oder null. */
function sk_schaubild_zahl(array $f, $k)
{
    return isset($f[$k]) && is_numeric($f[$k]) && is_finite((float) $f[$k]) ? $f[$k] + 0 : null;
}

/** 1, 0 oder null (keine Angabe). */
function sk_schaubild_ja(array $f, $k)
{
    $w = sk_schaubild_zahl($f, $k);
    return $w === null || ($w != 0 && $w != 1) ? null : (int) $w;
}

function sk_schaubild_mit($wert, $einheit, $stellen = 0)
{
    return schaubild_mit($wert, array('einheit' => $einheit, 'stellen' => $stellen), array('t' => 'sk_t'));
}

function sk_schaubild_uhr($ts)
{
    return date(date('Ymd', $ts) === date('Ymd') ? 'H:i' : 'd.m. H:i', $ts);
}
function sk_schaubild_stand() { $l = sk_loxone(); return isset($l['ts']) && is_numeric($l['ts']) && $l['ts'] > 0 ? (int) $l['ts'] : null; }

function sk_schaubild_takt(array $c) { return (int) $c['intervall']; }

/** Die Fahrzeuge des Abbilds in einheitlicher Form, Schluessel = feste Nummer. */
function sk_schaubild_fahrzeuge(array $c)
{
    $aus = array();
    foreach (sk_fahrzeuge() as $nr => $f) {
        if (!is_array($f)) { continue; }
        $z = function ($k) use ($f) { return sk_schaubild_zahl($f, $k); };
        $j = function ($k) use ($f) { return sk_schaubild_ja($f, $k); };
        $alle = function ($w) { return array('vl' => $w, 'vr' => $w, 'hl' => $w, 'hr' => $w); };
        $name = isset($f['name']) ? trim((string) $f['name']) : '';
        $soc = $z('soc') !== null ? $z('soc') : $z('soc_sekundaer');
        $tank = $z('tank_prozent') !== null ? $z('tank_prozent') : $z('tank_sekundaer_prozent');
        $elektro = $z('reichweite_batterie_km') !== null || $tank !== null ? $z('reichweite_batterie_km') : $z('reichweite_km');
        $aus[(int) $nr] = array(
            'name' => $name !== '' ? $name : sprintf(sk_t('BILD.FAHRZEUG'), (int) $nr), 'modell' => '',
            'ok' => !isset($f['ok']) || (int) $f['ok'] === 1, 'erreichbar' => null,
            'soc' => $soc, 'tank' => $tank, 'grenze' => $z('ladegrenze'), 'reichweite' => $elektro, 'reichweite_gesamt' => $z('reichweite_km'),
            'laedt' => $j('laedt'), 'leistung' => $z('ladeleistung_kw'), 'fertig' => $z('voll_um'),
            'klima' => $j('klima_an'), 'zieltemp' => $z('zieltemperatur'), 'aussen' => null, 'km' => $z('kilometerstand'),
            'fahrzeug' => sk_schaubild_oben($alle($j('tueren_offen')) + array('haube' => $j('motorhaube_offen'), 'klappe' => $j('kofferraum_offen')), $alle($j('fenster_offen')),
                $j('verriegelt'), $j('kabel_verbunden'), $j('laedt')),
            'sammel' => array('T' => $j('tueren_offen') === 1, 'F' => $j('fenster_offen') === 1),
            'weitere' => $j('schiebedach_offen') === 1 ? sk_t('BILD.DACH') : '', 'mehr' => array(), 'heizung' => $j('standheizung_an'),
            'kann' => isset($f['operationen']) && is_array($f['operationen']) && $f['operationen'] ? $f['operationen'] : null, 'vin' => isset($f['vin']) ? (string) $f['vin'] : '');
    }
    ksort($aus);
    return $aus;
}

function sk_schaubild_verlauf($nr)
{
    $p = array();
    for ($i = 6; $i >= 0; $i--) {
        list($w, $was) = sk_verlauf_lesen($nr, date('Ymd', strtotime('today -' . $i . ' days')));
        foreach ($w as $x) { $p[$was][] = array($x[0], $x[1]); }
    }
    return isset($p['soc']) ? $p['soc'] : (isset($p['tank']) ? $p['tank'] : array());
}

function sk_schaubild_hinweis(array $c) { return ''; }

/** Der Zugang zu Skoda: Ablauf des API-Schluessels und die Anfragen der letzten Stunde je Fahrzeug. */
function sk_schaubild_weitere(array $alle, array $c)
{
    $k = array();
    $ab = sk_schluessel_ablauf();
    if ($ab) {
        $tage = sk_schluessel_tage($ab);
        $k[] = array('name' => sk_t('BILD.SCHLUESSEL'), 'text' => $tage < 0 ? sk_t('BILD.SCHL_ALT') : sprintf(sk_t('BILD.SCHL_TAGE'), $tage), 'lage' => $tage < 0 ? 'fehler' : ($tage <= sk_schluessel_warntage() ? 'warn' : 'an'),
            'anteil' => max(0, min(100, $tage / 90 * 100)), 'anteil_text' => sk_t('BILD.SCHL_BALKEN'), 'werte' => array(array(sk_t('BILD.SCHL_BIS'), date('d.m.Y H:i', $ab))));
    }
    $d = sk_kontingent_lesen();
    foreach ($alle as $x) {
        if ($x['vin'] === '' || !isset($d['fahrzeuge'][$x['vin']]['anfragen']) || !is_array($d['fahrzeuge'][$x['vin']]['anfragen'])) { continue; }
        $f = $d['fahrzeuge'][$x['vin']];
        $n = count(array_filter($f['anfragen'], function ($t) { return is_numeric($t) && $t > time() - 3600; }));
        $g = sk_schaubild_zahl($f, 'grenze');
        $g = $g === null || $g < 1 ? 20 : (int) $g;
        $zu = sk_schaubild_zahl($f, 'sperre_bis');
        $zu = $zu !== null && $zu > time();
        $k[] = array('name' => sprintf(sk_t('BILD.ANFRAGEN'), $x['name']), 'text' => sprintf(sk_t('BILD.VON'), $n, $g), 'lage' => $zu ? 'fehler' : ($n >= $g - 4 ? 'warn' : 'an'),
            'anteil' => $n / $g * 100, 'anteil_text' => $zu ? sprintf(sk_t('BILD.GESPERRT'), date('H:i', (int) $f['sperre_bis'])) : sprintf(sk_t('BILD.BREMSE'), (int) $c['befehle_stunde']));
    }
    return $k ? array(array('art' => 'karten', 'id' => 'zugang', 'titel' => sk_t('BILD.T_ZUGANG'), 'karten' => $k, 'leer' => '')) : array();
}

/** Die Operation der Schnittstelle zu einer Aktion; das Fahrzeug nennt, welche davon es anbietet. */
function sk_schaubild_kann(array $x, $operation) { return $x['kann'] === null || in_array($operation, $x['kann'], true); }

function sk_schaubild_regler($nr, array $x, array $c)
{
    if ($nr < 1 || $nr > 9) { return array(); }
    $r = array();
    $still = array('rueckmeldung' => false);
    if ($x['soc'] !== null && sk_schaubild_kann($x, 'setChargingLimit')) {
        $r[] = sk_schaubild_ein_regler($nr, 'ladegrenze', sk_t('BILD.GRENZE'), 'ladegrenze&prozent={w}', $c, array('wert' => $x['grenze'], 'einheit' => '%', 'schritt' => 10));
    }
    if ($x['soc'] !== null && sk_schaubild_kann($x, $x['laedt'] === 1 ? 'stopCharging' : 'startCharging')) {
        $r[] = sk_schaubild_ein_regler($nr, 'laden', sk_t('BILD.R_LADEN'), $x['laedt'] === 1 ? 'laden_stop' : 'laden_start', $c, array('wert' => $x['laedt']));
    }
    if (sk_schaubild_kann($x, 'startAirConditioning')) {
        $r[] = sk_schaubild_ein_regler($nr, 'klima_an', sk_t('BILD.R_KLIMA_AN'), 'klima_start&temp={w}', $c, $still + array('einheit' => '°C', 'stellen' => 1, 'schritt' => 0.5,
            'min' => (float) $c['temp_min'], 'max' => (float) $c['temp_max'], 'anfang' => max((float) $c['temp_min'], min((float) $c['temp_max'], $x['zieltemp'] === null ? 21 : $x['zieltemp']))));
    }
    if (sk_schaubild_kann($x, 'stopAirConditioning')) { $r[] = sk_schaubild_ein_regler($nr, 'klima_aus', sk_t('BILD.R_KLIMA_AUS'), 'klima_stop', $c, $still); }
    if ($x['kann'] !== null && sk_schaubild_kann($x, 'startActiveVentilation')) { $r[] = sk_schaubild_ein_regler($nr, 'lueftung', sk_t('BILD.R_LUEFTUNG'), 'lueftung_start', $c, $still); }
    if ($x['heizung'] !== null && sk_schaubild_kann($x, $x['heizung'] === 1 ? 'stopAuxiliaryHeating' : 'startAuxiliaryHeating')) {
        $r[] = sk_schaubild_ein_regler($nr, 'standheizung', sk_t('BILD.R_STANDHZ'), $x['heizung'] === 1 ? 'standheizung_stop' : 'standheizung_start', $c,
            array('wert' => $x['heizung'], 'gefahr' => true, 'frage' => sprintf(sk_t('BILD.F_STANDHZ'), $x['name'])));
    }
    return $r;
}

/** Was den Befehl jetzt aufhielte, in der Reihenfolge von sk_befehl_annehmen() und des Dienstes. */
function sk_schaubild_sperre($befehl, $wert)
{
    $c = sk_config();
    $b = preg_replace('#^.*/#', '', $befehl);
    $g = array();
    if ($b === 'ladegrenze' && is_numeric($wert) && ($wert < 50 || $wert > 100 || fmod($wert, 10) != 0)) { $g[] = sk_t('BILD.S_ZEHNER'); }
    if (empty($c['steuerung_ein'])) { $g[] = sprintf(sk_t('BILD.S_HAKEN'), sk_t('EINST.L_STEUERUNG_EIN')); }
    if ($b === 'standheizung') {
        if (empty($c['spin_befehle_ein'])) { $g[] = sprintf(sk_t('BILD.S_HAKEN'), sk_t('EINST.L_SPIN_BEFEHLE')); }
        if (!sk_zugang()['spin_gueltig']) { $g[] = sk_t('BILD.S_SPIN'); }
    }
    if (!sk_zugang_da()) { $g[] = sk_t('BILD.S_SCHLUESSEL'); }
    if (sk_dienst_pid() === 0) { $g[] = sk_t('BILD.S_DIENST'); }
    return implode(' ', $g);
}


/** Das Feld 'fahrzeug' der Karte, oder null, wenn das Fahrzeug nichts davon meldet. */
function sk_schaubild_oben(array $t, array $f, $verriegelt, $kabel, $laedt)
{
    $o = array('tueren' => array($t['vl'], $t['vr'], $t['hl'], $t['hr']), 'fenster' => array($f['vl'], $f['vr'], $f['hl'], $f['hr']),
               'haube' => $t['haube'], 'klappe' => $t['klappe'], 'stecker' => $laedt === 1 ? 2 : $kabel, 'verriegelt' => $verriegelt);
    $da = array_filter(array_merge($o['tueren'], $o['fenster'], array($o['haube'], $o['klappe'], $o['stecker'], $o['verriegelt'])), function ($x) { return $x !== null; });
    return $da ? $o : null;
}

function sk_schaubild_offen(array $x)
{
    $o = $x['fahrzeug'];
    return $x['weitere'] !== '' || ($o !== null && in_array(1, array_merge($o['tueren'], $o['fenster'], array($o['haube'], $o['klappe'])), true));
}

function sk_schaubild_karte(array $x, array $regler)
{
    $w = array();
    if ($x['laedt'] === 1 && $x['leistung'] !== null) { $w[] = array(sk_t('BILD.W_LEISTUNG'), sk_schaubild_mit($x['leistung'], 'kW', 1)); }
    if ($x['laedt'] === 1 && $x['fertig'] !== null && $x['fertig'] > time()) { $w[] = array(sk_t('BILD.W_FERTIG'), sk_schaubild_uhr($x['fertig'])); }
    if ($x['klima'] !== null) { $w[] = array(sk_t('BILD.W_KLIMA'), sk_t($x['klima'] === 1 ? 'SCHAUBILD.AN' : 'SCHAUBILD.AUS')); }
    if ($x['zieltemp'] !== null) { $w[] = array(sk_t('BILD.W_ZIELTEMP'), sk_schaubild_mit($x['zieltemp'], '°C', 1)); }
    if ($x['aussen'] !== null) { $w[] = array(sk_t('BILD.W_AUSSEN'), sk_schaubild_mit($x['aussen'], '°C', 1)); }
    if ($x['km'] !== null) { $w[] = array(sk_t('BILD.W_KM'), sk_schaubild_mit($x['km'], 'km')); }
    if (!empty($x['sammel']['T'])) { $w[] = array(sk_t('BILD.W_TUEREN'), sk_t('BILD.EINE_TUER')); }
    if (!empty($x['sammel']['F'])) { $w[] = array(sk_t('BILD.W_FENSTER'), sk_t('BILD.EIN_FENSTER')); }
    if ($x['weitere'] !== '') { $w[] = array(sk_t('BILD.W_WEITERE'), $x['weitere']); }
    foreach ($x['mehr'] as $m) { $w[] = $m; }
    $lage = !$x['ok'] ? 'fehler' : ($x['erreichbar'] === 0 ? 'weg' : (sk_schaubild_offen($x) ? 'warn' : ($x['laedt'] === 1 ? 'an' : 'aus')));
    $text = !$x['ok'] ? sk_t('BILD.Z_AUSFALL') : ($x['erreichbar'] === 0 ? sk_t('BILD.Z_WEG') : ($x['modell'] === $x['name'] ? '' : $x['modell']));
    $k = array('name' => $x['name'], 'text' => $text, 'lage' => $lage, 'werte' => $w, 'regler' => $regler);
    if ($x['fahrzeug'] !== null) { $k['fahrzeug'] = $x['fahrzeug']; }
    return $k;
}

function sk_schaubild_ringe(array $x)
{
    $aus = array();
    if ($x['soc'] !== null) {
        $aus[] = array('name' => $x['name'], 'wert' => $x['soc'], 'einheit' => '%',
            'unter' => $x['reichweite'] === null ? '' : sprintf(sk_t('BILD.REICHWEITE'), sk_schaubild_mit($x['reichweite'], 'km')),
            'art' => $x['soc'] < 10 ? 'schlecht' : ($x['soc'] < 20 ? 'warn' : 'gut'),
            'marken' => $x['grenze'] === null ? array() : array(array('name' => sk_t('BILD.GRENZE'), 'wert' => $x['grenze'])));
    }
    if ($x['tank'] !== null) {
        $aus[] = array('name' => sprintf(sk_t('BILD.TANK'), $x['name']), 'wert' => $x['tank'], 'einheit' => '%',
            'unter' => $x['reichweite_gesamt'] === null ? '' : sprintf(sk_t('BILD.REICHWEITE'), sk_schaubild_mit($x['reichweite_gesamt'], 'km')),
            'art' => $x['tank'] < 10 ? 'warn' : 'gut');
    }
    return $aus;
}

function sk_schaubild()
{
    $c = sk_config(false);
    $L = array('karten' => array(), 'ringe' => array(), 'reihen' => array(), 'linien' => array(), 'regler' => array());
    $alle = sk_schaubild_fahrzeuge($c);
    foreach ($alle as $nr => $x) {
        $r = sk_schaubild_regler($nr, $x, $c);
        $ids = array_column($r, 'id');
        $L['karten'][] = sk_schaubild_karte($x, $ids);
        $L['ringe'] = array_merge($L['ringe'], sk_schaubild_ringe($x));
        $L['regler'] = array_merge($L['regler'], $r);
        $p = sk_schaubild_verlauf($nr);
        if ($p) { $L['reihen'][] = array('name' => $x['soc'] === null && $x['tank'] !== null ? sprintf(sk_t('BILD.TANK'), $x['name']) : $x['name'], 'punkte' => $p); }
        if ($p && $x['grenze'] !== null) {
            $g = array('name' => sk_t('BILD.GRENZE') . (count($alle) > 1 ? ' ' . $x['name'] : ''), 'wert' => $x['grenze'], 'art' => 'plan');
            if (in_array('f' . $nr . '_ladegrenze', $ids, true)) { $g['regler'] = 'f' . $nr . '_ladegrenze'; }
            $L['linien'][] = $g;
        }
    }
    $teile = array(
        array('art' => 'karten', 'id' => 'fahrzeuge', 'titel' => sk_t('BILD.T_KARTEN'), 'text' => $alle ? sk_t('BILD.X_KARTEN') : '', 'karten' => $L['karten'], 'leer' => sk_t('BILD.L_KARTEN')),
        array('art' => 'ring', 'id' => 'ladestand', 'titel' => sk_t('BILD.T_RING'), 'ringe' => $L['ringe'], 'leer' => sk_t('BILD.L_RING')),
        array('art' => 'verlauf', 'id' => 'verlauf', 'titel' => sk_t('BILD.T_VERLAUF'), 'einheit' => '%', 'min' => 0, 'max' => 100, 'von' => strtotime('today -6 days'), 'bis' => time(),
              'luecke' => max(3600, 3 * sk_schaubild_takt($c)), 'reihen' => $L['reihen'], 'linien' => $L['linien'], 'leer' => sk_t('BILD.L_VERLAUF')),
    );
    if ($alle) {
        $L['regler'][] = array('id' => 'auffrischen', 'name' => sk_t('BILD.R_ABRUF'), 'befehl' => 'auffrischen', 'rueckmeldung' => false, 'http' => sk_schaubild_adresse('abruf', 0, $c));
    }
    return array('stand' => sk_schaubild_stand(), 'alt_ab' => 3 * max(180, sk_schaubild_takt($c)), 'hinweis' => sk_schaubild_hinweis($c),
                 'teile' => array_merge($teile, sk_schaubild_weitere($alle, $c)), 'regler' => $L['regler']);
}

/** Der offene Aufruf desselben Befehls; '' ohne Aktionstoken oder bei abgeschaltetem Endpunkt. */
function sk_schaubild_adresse($aktion, $nr, array $c)
{
    if ($aktion === '' || empty($c['endpunkt_ein']) || (string) $c['aktionstoken'] === '') { return ''; }
    return 'http://' . sk_host() . '/plugins/' . sk_paths()['plugin'] . '/index.php?token=' . rawurlencode((string) $c['aktionstoken']) . '&aktion=' . $aktion . ($nr > 0 ? '&fahrzeug=' . $nr : '');
}

/** Ein Regler je Fahrzeug: Fahrzeug 1 unter <name>, die weiteren unter {nr}/<name>. */
function sk_schaubild_ein_regler($nr, $befehl, $name, $aktion, array $c, array $mehr = array())
{
    return $mehr + array('id' => 'f' . $nr . '_' . $befehl, 'name' => $name, 'befehl' => ($nr === 1 ? '' : '{nr}/') . $befehl,
                         'teile' => $nr === 1 ? array() : array('nr' => $nr), 'http' => sk_schaubild_adresse($aktion, $nr, $c));
}

function sk_schaubild_speichern($block)
{
    $c = sk_config(false);
    $c['schaubild'] = $block;
    return sk_config_speichern($c) ? true : sk_t('BILD.F_SPEICHERN');
}

/** Die Befehlstabelle der Bruecke, mit der Oberflaeche als Quelle: der Dienst antwortet, statt nur zu uebernehmen. */
function sk_schaubild_befehle()
{
    foreach (array(sk_paths()['bindir'] . '/befehle_zuordnung.php', dirname(__DIR__, 2) . '/bin/befehle_zuordnung.php') as $f) {
        if (!is_file($f)) { continue; }
        $z = require $f;
        foreach ($sk_def as $n => $d) {
            $wie = end($d);
            foreach (array($n, '{nr}/' . $n) as $k) {
                if (!isset($z['befehle'][$k])) { continue; }
                $z['befehle'][$k]['tun'] = function ($w, $t) use ($wie) {
                    list($aktion, $param) = $wie((string) $w);
                    $e = sk_befehl_annehmen($aktion, $param, isset($t['nr']) ? $t['nr'] : '1', 'web');
                    return (int) $e['ok'] >= 1 ? array(true, '') : array(false, isset($e['text']) && $e['text'] !== '' ? $e['text'] : $e['grund']);
                };
            }
        }
        return $z;
    }
    return array();
}

function sk_schaubild_linie()
{
    return array('t' => 'sk_t', 'titel' => 'Skoda Connect NG', 'bild' => 'sk_schaubild', 'cfg' => function () { return sk_config(false); },
                 'speichern' => 'sk_schaubild_speichern', 'befehle' => 'sk_schaubild_befehle', 'sperre' => 'sk_schaubild_sperre');
}
}
return sk_schaubild_linie();

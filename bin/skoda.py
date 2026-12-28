#!REPLACELBPBINDIR/venv/bin/python3
"""Skoda Connect - Abrufdienst fuer LoxBerry.

Holt die Werte ueber die offizielle MySkoda Public API
(https://public.api.connect.skoda-auto.cz, Kopf X-API-Key), legt sie als
JSON-Zwischenspeicher ab, gibt sie auf Wunsch ueber das LoxBerry-MQTT-
Gateway weiter und arbeitet Schreibbefehle aus einer Warteschlange ab, die der
Loxone-Endpunkt fuellt. Die Anmeldung mit Benutzername und Passwort (Bibliothek
myskoda) hat Skoda im November 2026 abgeschaltet; seit 0.9.57 gibt es sie hier
nicht mehr.

Aufrufe:
    skoda.py                    Dienst (Dauerbetrieb)
    skoda.py --einmal           ein einzelner Abruf, dann Ende
    skoda.py --selbsttest       Pruefungen ohne Netz, Ausgabe als Klartext
    skoda.py --wachzeichen      ein MQTT-Thema: laeuft der Dienst? (Minutencron)
    skoda.py --schluessel-test  eine echte Abfrage je VIN (Reiter Test)
"""

from __future__ import annotations

import asyncio
import datetime
import email.utils
import functools
import hashlib
import json
import meld_merker
import uhrabgleich  # gemeinsames Uhrmodul (Frage 95), Abschrift bin/uhrabgleich.py
import logging
import math
import os
import re
import signal
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request
from logging.handlers import RotatingFileHandler
from pathlib import Path


def lb_wurzel_ermitteln():
    """Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.

    Vom eigenen (aufgeloesten) Ablageort aufwaerts, bis ein Verzeichnis
    gefunden ist, das config/plugins, data/plugins UND
    config/system/general.json enthaelt - dieselbe Suche wie in bin/dienst.sh.
    Bis 0.9.23 genuegten config/plugins und webfrontend; das trifft auf einem
    Pruefrechner auch Reste frueherer Pruefstaende (Regeln/06, der
    Raumklima-Vorfall: dort traf die Suche das Laufwerk selbst). Ein LoxBerry
    hat immer config/system/general.json.
    """
    d = os.path.dirname(os.path.realpath(__file__))
    for _ in range(8):
        if os.path.isdir(os.path.join(d, "config", "plugins")) \
                and os.path.isdir(os.path.join(d, "data", "plugins")) \
                and os.path.isfile(os.path.join(d, "config", "system", "general.json")):
            return d
        eltern = os.path.dirname(d)
        if eltern == d:
            break
        d = eltern
    return ""


def mqtt_wert_saeubern(wert):
    """Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.

    Das Gateway liest zeilenweise. Ein Zeilenumbruch im Wert zerlegt die
    Uebertragung, und aus den Bruchstuecken bildet das Gateway erfundene
    Themen. Ein Tabulator schadet ebenso, weil Leerzeichen Thema und Wert
    trennt.
    """
    text = str(wert)
    for zeichen in ("\r\n", "\r", "\n", "\t"):
        text = text.replace(zeichen, " ")
    while "  " in text:
        text = text.replace("  ", " ")
    return text.strip()


# ---------------------------------------------------------------------------
# Pfade aus dem EIGENEN Ablageort ableiten.
#
# Nicht ueber LoxBerry::System: das leitet den Pluginordner aus dem Aufrufort
# ab und liefert bei einem Start aus postinstall.sh oder aus dem Cron ueberall
# Leerstring. Sichtbare Folge waere ein Dienst, der gegen /-Pfade werkelt und
# trotzdem Erfolg meldet.
# ---------------------------------------------------------------------------
SELF = Path(__file__).resolve().parent            # <home>/bin/plugins/<ordner>


def _pname_ermitteln() -> str:
    """Der Ordnername: $LBPPLUGINDIR, sonst der Ablageort.

    Bis 0.9.23 stand hier "PNAME = SELF.name" - aus einem Pruefarchiv unter
    <Wurzel>/pruefung/skodaconnect/bin heraus hiess der Ordner damit "bin",
    und PDATA zeigte auf data/plugins/bin der laufenden Anlage (in WSL
    gemessen, Pruefung-Skoda-Connect-NG-0.9.24, Fall Y3).
    Am Geraet steht $LBPPLUGINDIR in keiner Cron-Schale (Regeln/03); dann
    traegt der Ablageort, und bei einer regulaeren Installation ist das
    richtig. Dieselbe Abstufung wie in bin/dienst.sh.
    """
    p = (os.environ.get("LBPPLUGINDIR") or "").rstrip("/").rsplit("/", 1)[-1]
    return p or SELF.name


PNAME = _pname_ermitteln()


def _lb_wurzel():
    """Den LoxBerry-Wurzelordner bestimmen - und zwar nachgesehen.

    GEPRUEFT WIRD DIE PLAUSIBILITAET, NICHT DIE TIEFE. Berichtigt 31.08.2026.

    Bis 0.9.14 stand hier "if len(SELF.parents) >= 3: LBHOME = SELF.parents[2]".
    Das ist keine Wache, sondern eine Zaehlung: drei Ebenen ueber sich hat fast
    jeder Pfad. Nachgerechnet:

      <home>/bin/plugins/skodaconnect/         ->  <home>            richtig
      /home/x/LoxBerry-Plugin-Skoda-.../bin/   ->  /home             falsch
      /srv/repo/bin/                           ->  /                 falsch

    In den beiden unteren Faellen wurde PNAME zu "bin" und PDATA zu
    "/home/data/plugins/bin" - also genau der Dienst, der "gegen /-Pfade
    werkelt und trotzdem Erfolg meldet", vor dem der Kommentar darueber warnt.
    Und lb_wurzel_ermitteln(), die Funktion, die wirklich nachsieht, wurde
    dabei nie erreicht.

    GELESEN, NICHT GERATEN - berichtigt 24.09.2026 (0.9.24).

    Bis 0.9.23 stand der Ablageort (SELF.parents[2]) VOR der Umgebung: sah
    das Verzeichnis drei Ebenen hoeher wie eine Wurzel aus, wurde ein
    gesetztes $LBHOMEDIR uebergangen. Aus einem Pruefarchiv unter
    <Wurzel>/pruefung/skodaconnect/bin traf das die LAUFENDE Installation,
    zusammen mit PNAME = "bin"; "skoda.py --selbsttest" legte dort
    log/plugins/bin an (in WSL gemessen, Pruefung-Skoda-Connect-NG-0.9.24,
    Faelle Y1 und Y3; Bauart H1 aus Bestand-2026-09-18/klasse-H).

    Zwei Stufen, wie in bin/dienst.sh (Regeln/03, Stufe 1 ist die Umgebung):
      1. $LBHOMEDIR, wenn es config/plugins und data/plugins traegt,
      2. aufwaerts suchen (lb_wurzel_ermitteln(), drei Bedingungen).
    EINE DRITTE STUFE GIBT ES NICHT: der alte Rueckfall auf drei Ebenen ueber
    dem Ablageort machte in einem fremden Baum wieder eine Wurzel aus dem, was
    die Suche eben abgelehnt hatte (Stand-Protokolle/2026-09-18_Welle1, "Neue
    Lehre fuer alle H1-Linien"). Ohne Wurzel wird gemeldet und abgebrochen.
    """
    umgebung = os.environ.get("LBHOMEDIR") or ""
    # 0.9.43: auch general.json, wie lb_wurzel_ermitteln() und bin/dienst.sh (Regeln/06).
    if umgebung and os.path.isdir(os.path.join(umgebung, "config", "plugins")) \
            and os.path.isdir(os.path.join(umgebung, "data", "plugins")) \
            and os.path.isfile(os.path.join(umgebung, "config", "system", "general.json")):
        # aufgeloest wie SELF, sonst stuenden fuer dieselbe Datei zwei
        # Schreibweisen nebeneinander (Wurzel als Verweis)
        return Path(umgebung).resolve()
    gesucht = lb_wurzel_ermitteln()
    if gesucht:
        return Path(gesucht)
    sys.stderr.write(
        "FEHLER: Es wurde kein LoxBerry-Wurzelverzeichnis gefunden. "
        "LBHOMEDIR bezeichnet keines, und oberhalb von %s traegt kein "
        "Verzeichnis config/plugins, data/plugins und "
        "config/system/general.json. Es wurde nichts angelegt.\n" % SELF)
    raise SystemExit(1)


LBHOME = _lb_wurzel()
# Liegt diese Datei im bin-Ordner der Anlage - oder ist <PNAME> dort
# wenigstens ein eingerichtetes Plugin? Sonst ist es ein Pruefaufruf aus einem
# ausgepackten Archiv oder einem Pruefordner, und angelegt wird nichts
# (log_einrichten()). Dieselbe Gegenprobe wie in bin/dienst.sh.
#
# Bis 0.9.23 stand hier LBHOME_ECHT - eine Groesse, die KEINE Zeile dieser
# Datei je gelesen hat, obwohl der Kommentar darueber versprach, main() breche
# damit ab. Gelesen 24.09.2026.
INSTALLIERT = (SELF == (LBHOME / "bin" / "plugins" / PNAME).resolve()
               or (LBHOME / "config" / "plugins" / PNAME).is_dir())
PDATA = LBHOME / "data" / "plugins" / PNAME
PLOG = LBHOME / "log" / "plugins" / PNAME
PCONFIG = LBHOME / "config" / "plugins" / PNAME

DATEI_CONFIG = PCONFIG / "skoda.json"
DATEI_ZUGANG = PCONFIG / "zugang.json"
# Die Zweitschriften liegen NEBEN dem Konfigordner, nicht darin - der
# Installateur raeumt config/plugins/<ordner>/ bei jedem Upgrade ab. Sie
# werden hier nur GELESEN; geschrieben werden sie von der Oberflaeche.
DATEI_CONFIG_ZWEIT = LBHOME / "config" / "plugins" / (PNAME + ".backup.skoda.json")
DATEI_ZUGANG_ZWEIT = LBHOME / "config" / "plugins" / (PNAME + ".backup.zugang.json")
DATEI_CACHE = PDATA / "cache.json"
DATEI_LOXONE = PDATA / "loxone.json"
DATEI_ZUSTAND = PDATA / "zustand.json"
# Legt der Dauerlaeufer an, sobald die Bibliotheken geladen sind. bin/dienst.sh
# wartet beim Start darauf - siehe dort, starten().
DATEI_BEREIT = PDATA / "dienst.bereit"
ORDNER_BEFEHLE = PDATA / "befehle"
ORDNER_ANTWORTEN = PDATA / "antworten"
DATEI_LOG = PLOG / "skoda.log"

# ---------------------------------------------------------------------------
# Zeitgrenzen und Schnittstelle
# ---------------------------------------------------------------------------
GRENZE_ABRUF = 30
GRENZE_BEFEHL = 60
GRENZE_BEFEHLE_JE_LAUF = 12
VERFALL_BEFEHL = 300

API_BASIS = "https://public.api.connect.skoda-auto.cz"
API_PROBLEM = "https://public.api.connect.skoda-auto.cz/problems/"
KONTINGENT_GRENZE = 20
KONTINGENT_RESERVE = 4
SCHLUESSEL_WARNTAGE = 14
DATEI_KONTINGENT = PDATA / "kontingent.json"
DATEI_SITZUNG_ALT = PDATA / "sitzung.json"


def api_basis() -> str:
    b = os.environ.get("SK_API_BASIS", "")
    if re.fullmatch(r"http://(127\.0\.0\.1|localhost)(:[0-9]{1,5})?", b):
        return b
    return API_BASIS

# Muessen zu sk_vorgaben() in webfrontend/html/sk_lib.php passen.
VORGABEN = {
    "intervall": 300,
    "vins": "",
    "takt_stamm": 12,
    "takt_wartung": 24,
    "mqtt_ein": 0,
    "mqtt_topic": "skoda",
    # Seit 0.9.21 ab Werk EIN - Hausstandard (Regeln/07): Zustaende werden
    # behalten. Welche Themen trotzdem fluechtig bleiben, entscheidet
    # MQTT_OHNE_RETAIN je Thema, nicht dieser Schalter.
    "mqtt_retain": 1,
    "steuerung_ein": 0,
    "temp_min": 16,
    "temp_max": 29,
    "verlauf_tage": 8,
    "sitzung_merken": 1,
    "abstand_abruf": 60,
    "befehle_stunde": 30,
    "entprellung": 20,
    "heim_breite": "",
    "heim_laenge": "",
    "heim_radius": 150,
    "empf_thema": "",
    "empf_grenze": "",
    "empf_kleiner": 1,
    # Hoechstalter des empfangenen Wertes in Sekunden, 0 = ohne Grenze.
    #
    # Das ist eine EINSTELLUNG und keine Messung: 10800 s (drei Stunden) ist
    # eine gewaehlte Schranke, kein Wert, den jemand ermittelt haette. Sie
    # steht deshalb im Formular und nicht als Zahl im Code. Der Gedanke
    # dahinter: ein Thema, das einen Strompreis oder einen PV-Ueberschuss
    # fuehrt, meldet sich weit oefter als alle drei Stunden; schweigt es
    # laenger, sagt sein letzter Wert nichts mehr ueber jetzt.
    "empf_alter": 10800,
    "abfahrt_ein": 0,
    "abfahrt_thema": "",
    "abfahrt_vorlauf": 20,
    "abfahrt_temp": 21,
    # Nr. 36 b (seit 0.9.30): Ansageanlaesse - dieselben Schluessel und Werte wie in
    # sk_vorgaben(). Der Block tts gehoert der Bruecke (bin/sk_ansage.php).
    "ansage_laden_fertig": 1,
    "ansage_laden_abbruch": 1,
    "ansage_offen": 1,
    "ansage_licht": 1,
    "ansage_klima": 1,
    "ansage_ausfall": 1,
    # --- Gruppe 41 (0.9.34): Hausform - dieselben Werte wie in sk_vorgaben(), alles ab Werk aus ---
    "befehle_mqtt_ein": 0,
    "endpunkt_ein": 0,
    # B5: Fahrzeug fuer die Vorklimatisierung (bis 0.9.33 fest "1").
    "abfahrt_fahrzeug": 1,
    # Haus-Themen (Regeln/07 Nr. 15) ueber die Dauerverbindung des Horchers.
    "haus_abfahrt_ein": 0,
    "vorklima_anwesend_ein": 0,
    "vorklima_wetter_ein": 0,
    "vorklima_kalt_unter": 5,
    "vorklima_heiss_ueber": 25,
    "ankunft_ein": 0,
    "ankunft_quelle": "",
    "haus_strompreis_ein": 0,
    # Zweite Quelle der Ladeempfehlung: "thema" (wie bisher) oder "haus" (haus/strompreis/aktuell).
    "ladeempf_quelle": "thema",
    # Meldungen an SignalBot (E9): Hauptschalter aus, je Ereignis abwaehlbar.
    "signal_ein": 0,
    "signal_praefix": "signalbot",
    "signal_laden_fertig": 1,
    "signal_laden_abbruch": 1,
    "signal_offen": 1,
    "signal_ausfall": 1,
    "signal_vorklima": 1,
    # Sammelthemen und Kabel-Warnung (0.9.36, Regeln/07): dieselben Werte wie die PHP-Vorgaben.
    "haus_fahrzeug_ein": 1,
    "kabel_soc": 30,
    "kabel_uhr": "20:00",
    "kabel_abfahrt_min": 60,
    "signal_kabel": 1,
    "vorklima_min_soc": 20,
    "vorklima_nur_kabel": 0,
    "ansage_kabel_vergessen": 1,
    "spin_befehle_ein": 0,
    "befehle_mqtt_steuern": 0,
}

# Die Ja/Nein-Einstellungen. Sie werden in config() auf 0 oder 1 GEZWUNGEN,
# und das ist keine Kosmetik:
#
#   PHP    empty("0")            -> true     Oberflaeche zeigt "gesperrt"
#   Python not cfg.get("...")    -> False    Dienst fuehrt den Befehl aus
#
# Die Zeichenkette "0" ist in PHP leer und in Python wahr. Eine Konfiguration
# mit "steuerung_ein": "0" - ueber das Formular nicht erzeugbar, ueber eine
# zurueckgespielte Sicherungsdatei bis 0.9.12 sehr wohl - zeigte in der
# Oberflaeche "Schreibende Befehle gesperrt", und ein Knopf im Reiter Test
# klimatisierte das Auto trotzdem. Gemessen am 27.08.2026.
SCHALTER = ("mqtt_ein", "mqtt_retain", "steuerung_ein", "sitzung_merken",
            "empf_kleiner", "abfahrt_ein",
            "ansage_laden_fertig", "ansage_laden_abbruch", "ansage_offen",
            "ansage_licht", "ansage_klima", "ansage_ausfall",
            # Gruppe 41 (0.9.34)
            "befehle_mqtt_ein", "endpunkt_ein", "haus_abfahrt_ein", "vorklima_anwesend_ein",
            "vorklima_wetter_ein", "ankunft_ein", "haus_strompreis_ein", "signal_ein",
            "signal_laden_fertig", "signal_laden_abbruch", "signal_offen", "signal_ausfall",
            "signal_vorklima",
            # 0.9.36
            "haus_fahrzeug_ein", "signal_kabel", "vorklima_nur_kabel", "ansage_kabel_vergessen",
            "spin_befehle_ein", "befehle_mqtt_steuern")

# Zustaende, die Loxone als Zahl braucht. Ein unbekannter Zustand wird zu None
# (am Endpunkt ein Strich), NICHT zu 0.
OFFEN_ZU = {"CLOSED": 0, "OPEN": 1}
AN_AUS = {"OFF": 0, "ON": 1}
VERRIEGELT = {"YES": 1, "NO": 0}
KLIMA_AN = {"COOLING": 1, "HEATING": 1, "HEATING_AUXILIARY": 1,
            "VENTILATION": 1, "OFF": 0, "COMPLETED": 0}
LADEN_AN = {"CHARGING": 1, "CONSERVING": 0, "READY_FOR_CHARGING": 0, "DISCHARGING": 0,
            "CONNECT_CABLE": 0, "CHARGING_INTERRUPTED": 0, "CHARGING_ERROR": 0}
STANDHEIZUNG_AN = {"PREHEATING": 1, "HEATING_AUXILIARY": 1, "VENTILATION": 1, "OFF": 0}
KABEL = {"CONNECTED": 1, "DISCONNECTED": 0}
BEWEGUNG = {"IN_MOTION": 1, "PARKED": 0}

_LAUF = True
_LOG = logging.getLogger("skoda")


class WachsameRotation(RotatingFileHandler):
    """Umlaufender Protokollhandler, der eine geloeschte Datei neu oeffnet.

    `log/plugins` liegt auf einer Ramdisk (zram). Wird sie geleert, raeumt
    LoxBerrys `log_maint` auf, oder loescht jemand die Datei von Hand, dann
    schreibt ein einmal geoeffneter Handler bis zum Prozessende in einen
    Inode, den es nicht mehr gibt - ohne Fehlermeldung, ohne Datei, ohne
    Hinweis. Am Geraet gemessen (06.09.2026, Python 3.13.5): FileHandler und
    RotatingFileHandler verlieren die Zeile, WatchedFileHandler nicht.

    Die Standardbibliothek hat den WatchedFileHandler, aber nicht zusammen
    mit dem Umlauf. Deshalb hier beides: vor jeder Zeile Geraetenummer und
    Inode vergleichen, bei Abweichung neu oeffnen, nach jedem Umlauf die
    Kennung nachfuehren.
    """

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self._kennung = self._kennung_lesen()

    def _kennung_lesen(self):
        """(Geraetenummer, Inode) der Datei - None, wenn es sie nicht gibt."""
        try:
            s = os.stat(self.baseFilename)
        except OSError:
            return None
        return (s.st_dev, s.st_ino)

    def _nachfassen(self):
        """Neu oeffnen, wenn unter dem offenen Deskriptor eine andere (oder
        gar keine) Datei mehr liegt."""
        if self._kennung_lesen() == self._kennung:
            return
        if self.stream is not None:
            try:
                self.stream.flush()
            finally:
                self.stream.close()
                self.stream = None
        self.stream = self._open()
        self._kennung = self._kennung_lesen()

    def emit(self, record):
        try:
            self._nachfassen()
        except Exception:
            # Ein Fehlschlag beim Nachfassen darf die Zeile nicht kosten:
            # lieber in den alten Deskriptor schreiben als gar nicht.
            pass
        super().emit(record)

    def doRollover(self):
        super().doRollover()
        self._kennung = self._kennung_lesen()


# ---------------------------------------------------------------------------
# Protokollierung
#
# Ausschliesslich in die Datei. Das Startskript leitet die Ausgabe des Dienstes
# ohnehin in dieselbe Datei um - ein zweiter Kanal nach stdout schriebe jede
# Zeile doppelt hinein.
# ---------------------------------------------------------------------------
def log_einrichten(dauerlaeufer: bool = False) -> None:
    """Den Protokollkanal einrichten.

    NUR DER DAUERLAEUFER LAESST DIE DATEI UMLAUFEN. Berichtigt 01.09.2026.

    Bis dahin bekam JEDER Lauf einen RotatingFileHandler - auch der
    Minutencron ("--wachzeichen") und der Selbsttest. Gemessen in der
    installierten Lage: eine 600 023 Byte grosse skoda.log, ein einziger
    Cron-Lauf, und danach lag skoda.log.1 mit 600 023 Byte daneben.

    Der Umlauf benennt um. Linux laesst das an einer Datei zu, die ein
    anderer Vorgang offen haelt - und der Dauerlaeufer schreibt danach in
    die verwaiste Inode weiter. Seine Zeilen erscheinen in skoda.log nie
    wieder und sind beim naechsten Umlauf fort. Ein Cron, der jede Minute
    laeuft, kann das jederzeit ausloesen; der Dauerlaeufer bemerkt es nicht.

    (Die Folge selbst ist hier nicht messbar - Windows verweigert das
    Umbenennen einer offenen Datei. Gemessen ist der Ausloeser.)

    Wer nur anhaengt, kann nichts verlieren. Die Oberflaeche haelt es
    genauso: sk_log_zeile() kappt seit 0.9.15 IN DER DATEI statt umzubenennen.

    Angelegt wird der Protokollordner nur in der Anlage (INSTALLIERT). Aus
    einem Pruefarchiv heraus fehlt er dann, der FileHandler scheitert, und
    geschrieben wird nach stderr (Faelle Y1, Y2, Y4a).
    """
    if INSTALLIERT:
        PLOG.mkdir(parents=True, exist_ok=True)
    _LOG.setLevel(logging.INFO)
    try:
        h = (WachsameRotation(DATEI_LOG, maxBytes=512000, backupCount=1,
                                 encoding="utf-8")
             if dauerlaeufer
             else logging.FileHandler(DATEI_LOG, encoding="utf-8"))
    except OSError as err:
        # Scheitert die Datei, nach stderr - nicht nach stdout.
        h = logging.StreamHandler(sys.stderr)
        print(f"Logdatei nicht beschreibbar ({err}) - schreibe nach stderr.", file=sys.stderr)
    h.setFormatter(logging.Formatter("[%(asctime)s] %(levelname)s %(message)s", "%Y-%m-%d %H:%M:%S"))
    _LOG.handlers = [h]
    _LOG.propagate = False
    for fremd in ("asyncio", "urllib3"):
        logging.getLogger(fremd).setLevel(logging.WARNING)


DATEI_BREMSE = PDATA / "meldebremse.json"


def melde_gebremst(schluessel: str, text: str, sekunden: int = 3600) -> None:
    """Dieselbe Meldung hoechstens einmal je Zeitfenster. Die Bremse ueberlebt den Prozess: cron.01min startet jede
    Minute einen neuen ("dienst.sh wachzeichen"), und ohne sie stuende dieselbe Warnung rund 1440-mal am Tag im
    Protokoll. Laesst sie sich nicht lesen oder schreiben, wird gemeldet statt geschwiegen."""
    jetzt = time.time()
    # Aeltere Marken bremsen nichts mehr und fallen heraus.
    marken = {k: v for k, v in merker_json(DATEI_BREMSE).items()
              if isinstance(v, (int, float)) and jetzt - v < 86400}
    if 0 <= jetzt - marken.get(schluessel, 0) < sekunden:
        return
    marken[schluessel] = jetzt
    _LOG.warning(text)
    merker_json_schreiben(DATEI_BREMSE, marken)


# ---------------------------------------------------------------------------
# Konfiguration
# ---------------------------------------------------------------------------
def json_lage(pfad: Path):
    """Wie json_lesen(), sagt aber, WARUM nichts herauskam.

    ANGELEGT 31.08.2026, aus demselben Anlass wie sk_json_lage() in
    webfrontend/html/sk_lib.php. Bis 0.9.14 gab json_lesen() bei kaputtem
    JSON stumm {} zurueck - eine beschaedigte skoda.json war damit von einer
    fehlenden nicht zu unterscheiden, und der Dienst fuhr lautlos auf
    Werkseinstellung: steuerung_ein 0, mqtt_ein 0, Takt 300. In Loxone sieht
    das aus wie ein Haus, an dem alles in Ordnung ist.

    Rueckgabe: (daten, lage) mit lage aus 'fehlt', 'leer', 'ok', 'kaputt'.
    """
    try:
        roh = pfad.read_text(encoding="utf-8")
    except FileNotFoundError:
        return ({}, "fehlt")
    except OSError:
        return ({}, "kaputt")
    if roh.strip() in ("", "{}"):
        return ({}, "leer")
    try:
        d = json.loads(roh)
    except ValueError:
        return ({}, "kaputt")
    return (d, "ok") if isinstance(d, dict) else ({}, "kaputt")


def json_lesen(pfad: Path) -> dict:
    daten, _ = json_lage(pfad)
    return daten


def json_schreiben(pfad: Path, daten, rechte: int | None = None) -> bool:
    """Erst in eine Nebendatei, dann umbenennen. So liest die Oberflaeche nie
    eine halb geschriebene Datei."""
    try:
        pfad.parent.mkdir(parents=True, exist_ok=True)
        # Die Nebendatei traegt die PROZESSNUMMER. Berichtigt 01.09.2026.
        #
        # Sie hiess "<ziel>.tmp" - fuer alle Schreiber derselbe Name. Der
        # Dauerlaeufer und der Minutencron schreiben beide meldebremse.json;
        # treffen sie zusammen, truncatet der eine die Nebendatei, waehrend
        # der andere hineinschreibt, und das rename veroeffentlicht einen
        # halben Inhalt. Die Hausregel sagt es woertlich: "<ziel>.tmp.<pid>,
        # nicht <ziel>.tmp - sonst zerlegen zwei gleichzeitige Schreiber
        # einander."
        tmp = pfad.with_suffix(pfad.suffix + ".tmp." + str(os.getpid()))
        if rechte is None:
            with tmp.open("w", encoding="utf-8") as f:
                json.dump(daten, f, ensure_ascii=False, indent=1, default=str)
        else:
            # Die Rechte gelten AB DEM ERSTEN BYTE.
            #
            # Bis 0.9.12 wurde die Nebendatei mit den Vorgaberechten angelegt
            # (ueblich 0644), der Inhalt hineingeschrieben und erst danach
            # chmod gerufen. Fuer die Dauer des Schreibens lag der
            # Sitzungsschluessel damit fuer jeden lesbar da. Das Fenster ist
            # winzig, und der Selbsttest prueft die ZIELdatei und meldete
            # nichts - eine Luecke, die keine Messung sieht, ist die
            # unangenehmste Sorte.
            fd = os.open(str(tmp), os.O_WRONLY | os.O_CREAT | os.O_TRUNC, rechte)
            with os.fdopen(fd, "w", encoding="utf-8") as f:
                json.dump(daten, f, ensure_ascii=False, indent=1, default=str)
            os.chmod(tmp, rechte)
        os.replace(tmp, pfad)
        return True
    except (OSError, TypeError, ValueError) as err:
        _LOG.error("Datei %s konnte nicht geschrieben werden: %s", pfad, err)
        return False


def merker_json(datei: Path) -> dict:
    """Ein Merker ueber meld_merker.py: Nimmt der Datenordner nichts an, fuehrt der Ersatz in /tmp."""
    try:
        d = json.loads(meld_merker.merker_lesen(datei))
    except ValueError:
        return {}
    return d if isinstance(d, dict) else {}


def merker_json_schreiben(datei: Path, daten: dict) -> None:
    meld_merker.merker_schreiben(datei, json.dumps(daten), 0o600)


def in_grenzen(wert, unten: int, oben: int, vorgabe: int) -> int:
    """Eine ganze Zahl in Grenzen - oder die VORGABE. Nichts wird gekappt.

    EINGEFUEHRT 31.08.2026, und das ist eine Verhaltensaenderung mit Grund.
    Bis 0.9.13 stand hier ueberall max(unten, min(oben, ganz(...))), also
    Kappen. Die Oberflaeche liest DIESELBE Datei und macht seit 0.9.13 etwas
    anderes: sk_wert_pruefen() in webfrontend/html/sk_lib.php weist einen
    unzulaessigen Wert AB und nimmt die Vorgabe, mit ausgeschriebener
    Begruendung:

        "Es wird nichts gekappt und nichts zurechtgebogen. Beim Speichern
         ueber das Formular waere Kappen vertretbar, denn der Bediener sieht
         das Ergebnis sofort - bei einer Datei saehe niemand, dass aus 99999
         eine 3600 wurde."

    Gemessen an einer von Hand geschriebenen skoda.json mit "intervall": 5
    zeigte die Oberflaeche deshalb 300 und der Dienst fuhr 60. Zwei Wahrheiten
    ueber dieselbe Datei, und kein Prueflauf verglich die beiden Seiten -
    skoda_funktionstest.py forderte das Kappen sogar als Soll ein. Beides ist
    am 31.08.2026 berichtigt worden; massgeblich ist die Fassung mit der
    Begruendung.
    """
    try:
        n = int(str(wert).strip())
    except (TypeError, ValueError):
        return vorgabe
    return n if unten <= n <= oben else vorgabe


def _mit_zweitschrift(datei: Path, zweit: Path, was: str) -> dict:
    """Eine Konfigurationsdatei lesen - und bei Schaden die Zweitschrift.

    ANGELEGT 31.08.2026. Der Dienst kannte die Zweitschriften bis 0.9.14
    NICHT (null Treffer im ganzen Modul), obwohl die Oberflaeche sie bei
    jedem Speichern schreibt. Nach einem Schaden an skoda.json lief er also
    stumm auf Werkseinstellung weiter, waehrend eine gute Fassung danebenlag.

    GELESEN, NICHT KOPIERT: der Dienst laeuft als Dauerlaeufer und schreibt
    hier nichts zurueck. Das Wiederherstellen ist Sache der Oberflaeche
    (sk_config_heilen), die dabei auch die kaputte Datei als .kaputt
    beiseitelegt. Ein Dienst, der viermal die Minute liest, wuerde sonst
    viermal die Minute heilen und protokollieren.
    """
    daten, lage = json_lage(datei)
    if lage != "kaputt":
        return daten
    gut, zlage = json_lage(zweit)
    if zlage == "ok" and gut:
        melde_gebremst(
            "kaputt_" + was,
            f"{datei.name} ist beschaedigt (kein gueltiges JSON) - es gilt die "
            f"Zweitschrift {zweit.name}. Die Oberflaeche einmal oeffnen, dann "
            f"wird sie zurueckgeschrieben.", 3600)
        return gut
    melde_gebremst(
        "kaputt_" + was,
        f"{datei.name} ist beschaedigt (kein gueltiges JSON), und eine "
        f"brauchbare Zweitschrift gibt es nicht. Es gelten die "
        f"Voreinstellungen.", 3600)
    return {}


def config() -> dict:
    c = dict(VORGABEN)
    c.update(_mit_zweitschrift(DATEI_CONFIG, DATEI_CONFIG_ZWEIT, "config"))
    c["intervall"] = in_grenzen(c.get("intervall"), 300, 3600, 300)
    c["vins"] = str(c.get("vins") if c.get("vins") is not None else "")
    c["takt_stamm"] = in_grenzen(c.get("takt_stamm"), 1, 240, 12)
    c["takt_wartung"] = in_grenzen(c.get("takt_wartung"), 1, 240, 24)
    c["empf_alter"] = in_grenzen(c.get("empf_alter"), 0, 86400, VORGABEN["empf_alter"])
    c["temp_min"] = in_grenzen(c.get("temp_min"), 10, 30, 16)
    c["temp_max"] = in_grenzen(c.get("temp_max"), 10, 30, 29)
    if c["temp_min"] > c["temp_max"]:
        # Getauscht wurde hier bis 0.9.13 stillschweigend. Auch das ist
        # Zurechtbiegen: eine Datei mit temp_min 28 / temp_max 17 ist nicht
        # "verdreht gemeint", sie ist unzulaessig. Beide fallen auf ihre
        # Vorgabe zurueck, und der Reiter Test nennt sie unter 'abgewiesen'.
        c["temp_min"], c["temp_max"] = VORGABEN["temp_min"], VORGABEN["temp_max"]
    c["verlauf_tage"] = in_grenzen(c.get("verlauf_tage"), 1, 90, 8)
    c["abstand_abruf"] = in_grenzen(c.get("abstand_abruf"), 0, 3600, 60)
    c["befehle_stunde"] = in_grenzen(c.get("befehle_stunde"), 1, 240, 30)
    c["entprellung"] = in_grenzen(c.get("entprellung"), 0, 600, 20)
    c["heim_radius"] = in_grenzen(c.get("heim_radius"), 10, 5000, 150)
    c["heim_breite"] = kommazahl(c.get("heim_breite"), -90, 90)
    c["heim_laenge"] = kommazahl(c.get("heim_laenge"), -180, 180)
    c["empf_grenze"] = kommazahl(c.get("empf_grenze"), -1000000, 1000000)
    c["abfahrt_vorlauf"] = in_grenzen(c.get("abfahrt_vorlauf"), 5, 180, 20)
    c["abfahrt_temp"] = in_grenzen(c.get("abfahrt_temp"), 10, 30, 21)
    for feld in ("empf_thema", "abfahrt_thema"):
        # Dieselbe Baendigung wie beim eigenen Praefix: ein Thema mit
        # Leerzeichen oder Zeilenumbruch hat in keiner MQTT-Zeile etwas
        # verloren. Leer heisst "nicht benutzt".
        s = str(c.get(feld) or "").strip().strip("/")
        c[feld] = s if re.match(r"^[A-Za-z0-9_/+#-]{0,128}$", s) else ""
    for s in SCHALTER:
        # Genau "0" oder "1", sonst die Vorgabe - dieselbe Regel wie im Zweig
        # 'schalt' von sk_wert_pruefen(). Bis 0.9.13 wurde hier auf 0 gezwungen,
        # was fuer sitzung_merken (Vorgabe 1) eine dritte Bedeutung ergab: die
        # Oberflaeche zeigte 1, der Dienst fuhr 0.
        roh = c.get(s)
        c[s] = int(roh) if str(roh).strip() in ("0", "1") else VORGABEN[s]
    # Der Themenpraefix wird hier gebaendigt, nicht erst beim Senden.
    # mqtt_wert_saeubern() nahm bis 0.9.12 nur den WERT vor - der Praefix lief
    # ungeprueft in dieselbe Zeile. Bei mqtt_topic = "meine autos" entstand
    #     publish meine autos/fahrzeug1/soc 55
    # und das Gateway trennt Thema und Wert am ersten Leerzeichen: alle
    # Felder landeten unter dem Thema "meine" und ueberschrieben sich
    # gegenseitig. Ein Zeilenumbruch erlaubte darueber hinaus das Einschleusen
    # beliebiger publish-Zeilen. Die Oberflaeche prueft das Muster; ein von
    # Hand bearbeitetes skoda.json oder eine aeltere Fassung tut es nicht.
    c["mqtt_topic"] = thema_saeubern(c.get("mqtt_topic"))
    # Gruppe 41 (0.9.34): dieselben Grenzen wie sk_regeln(); unzulaessig -> Vorgabe, nie gekappt.
    c["abfahrt_fahrzeug"] = in_grenzen(c.get("abfahrt_fahrzeug"), 1, 99, 1)
    c["vorklima_kalt_unter"] = in_grenzen(c.get("vorklima_kalt_unter"), -30, 45, 5)
    c["vorklima_heiss_ueber"] = in_grenzen(c.get("vorklima_heiss_ueber"), -30, 45, 25)
    # 0.9.43: dieselbe Regel wie das Formular (index.php: kalt muss unter heiss liegen) - bis 0.9.42 rechnete der Dienst
    # mit einer von Hand vertauschten Datei weiter. Wie bei temp_min/temp_max: beide auf ihre Vorgabe, nie getauscht.
    if c["vorklima_kalt_unter"] >= c["vorklima_heiss_ueber"]:
        c["vorklima_kalt_unter"] = VORGABEN["vorklima_kalt_unter"]
        c["vorklima_heiss_ueber"] = VORGABEN["vorklima_heiss_ueber"]
    # 0.9.43: kabel_uhr mit dem Muster der Oberflaeche (sk_regeln: HH:MM) - kabel_entscheiden() pruefte nur Laenge und
    # Doppelpunkt, "99:99" oder "ab:cd" liefen durch, und die Abendwarnung kam nie.
    if not re.fullmatch(r"([01][0-9]|2[0-3]):[0-5][0-9]", str(c.get("kabel_uhr") or "")):
        c["kabel_uhr"] = VORGABEN["kabel_uhr"]
    # 0.9.36: Kabel-Warnung, Mindest-Akku
    c["kabel_soc"] = in_grenzen(c.get("kabel_soc"), 1, 100, 30)
    c["kabel_abfahrt_min"] = in_grenzen(c.get("kabel_abfahrt_min"), 0, 720, 60)
    c["vorklima_min_soc"] = in_grenzen(c.get("vorklima_min_soc"), 0, 100, 20)
    if c.get("ladeempf_quelle") not in ("thema", "haus"):
        c["ladeempf_quelle"] = "thema"
    if not re.match(r"^[A-Za-z0-9_-]{1,40}$", str(c.get("signal_praefix") or "")):
        c["signal_praefix"] = "signalbot"
    return c


def kommazahl(wert, min_wert, max_wert):
    """Kommazahl in Grenzen, oder Leerstring - kein Zurechtbiegen."""
    s = str(wert if wert is not None else "").strip().replace(",", ".")
    if s == "":
        return ""
    try:
        f = float(s)
    except (TypeError, ValueError):
        return ""
    return f if min_wert <= f <= max_wert else ""


def thema_saeubern(wert) -> str:
    """Ein MQTT-Themenpraefix, der eine Gateway-Zeile nicht zerlegen kann."""
    t = str(wert if wert is not None else "").strip().strip("/")
    if not re.match(r"^[A-Za-z0-9_/-]{1,64}$", t):
        return "skoda"
    return t


def ganz(wert, ersatz: int) -> int:
    try:
        return int(wert)
    except (TypeError, ValueError):
        return ersatz


def zugang() -> dict:
    z = _mit_zweitschrift(DATEI_ZUGANG, DATEI_ZUGANG_ZWEIT, "zugang")
    spin = z.get("spin")
    spin_ok = isinstance(spin, str) and re.fullmatch(r"[0-9]{4}", spin) is not None
    return {
        "email": str(z.get("email") or "").strip(),
        "passwort": str(z.get("passwort") or ""),
        "api_schluessel": str(z.get("api_schluessel") or "").strip(),
        "spin": spin if spin_ok else "",
        "spin_ungueltig": spin not in (None, "") and not spin_ok,
    }


# ---------------------------------------------------------------------------
# MQTT ueber das LoxBerry-Gateway
#
# Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
# Es wird nicht nachinstalliert, sondern unter System -> MQTT Gateway
# eingeschaltet.
#
# Achtung: Mqtt.Brokerhost ist ab Werk gesetzt ("localhost"). Eine Pruefung
# darauf beantwortet also NICHT die Frage, ob Nachrichten ankommen koennen.
# Massgeblich ist Gatewayautostart.
# ---------------------------------------------------------------------------
def sk_autostart(w):
    return w is None or str(w).strip().lower() in ("", "1", "true", "yes", "on", "enabled", "enable", "check",
                                                   "checked", "select", "selected")


def mqtt_zustand() -> dict:
    gen = json_lesen(LBHOME / "config" / "system" / "general.json")
    m = gen.get("Mqtt") or gen.get("mqtt") or {}
    autostart = m.get("Gatewayautostart", m.get("gatewayautostart"))
    udp = m.get("Udpinport", m.get("udpinport"))
    try:
        udp = int(udp)
    except (TypeError, ValueError):
        udp = 0
    return {
        "gefunden": bool(m),
        "autostart": 1 if m and sk_autostart(autostart) else 0,
        "udpport": udp,
        "broker": str(m.get("Brokerhost", m.get("brokerhost", ""))),
        "brokerport": str(m.get("Brokerport", m.get("brokerport", ""))),
        # Die Zugangsdaten des Brokers. Sie standen hier nie, und deshalb
        # konnte der Horcher sie auch nicht setzen.
        "brokeruser": str(m.get("Brokeruser", m.get("brokeruser", ""))),
        "brokerpass": str(m.get("Brokerpass", m.get("brokerpass", ""))),
    }


# Themen, die NIE behalten werden - entschieden ueber den Teil hinter dem
# letzten Schraegstrich, damit dieselbe Liste fuer status/..., die alten
# Themen oben und fahrzeugN/... gilt. Alles andere ist ein Zustand und geht
# bei eingeschaltetem Haken mit 'retain' hinaus. Muss zu sk_mqtt_ohne_retain()
# in webfrontend/html/sk_lib.php passen; der Reiter Test vergleicht beide.
#
# Hausstandard seit 03.09.2026 (Regeln/07), Einteilung wie VolkswagenID 0.9.20:
MQTT_OHNE_RETAIN = frozenset((
    # Lebenszeichen - nie. status/ok und das alte Thema ok sagen "der letzte
    # Durchgang hat gemessen", status/ts und status/zaehler wann und dass es
    # weitergeht, status/dienst kommt vom Minutencron.
    "ok", "ts", "zaehler", "dienst",
    # Messwerte mit Zeitbezug: Leistung, Tempo, Restzeit, Temperatur
    "ladeleistung_kw", "ladetempo_kmh", "restzeit_min", "aussentemperatur",
    # 0.9.57: freie Anfragen des Abfragekontingents je Fahrzeug.
    "kontingent",
    # Aus einem mitgehoerten Preis oder Ueberschuss gerechnet - ein
    # behaltenes "1" empfaehle nach einem Ausfall mit dem Preis von gestern.
    "empfehlung",
    # Aussagen des Dienstes ueber sich selbst - nie (Regeln/07 Abschnitt 3,
    # Entscheidungen des Hausherrn 18./19.09.2026). Bis 0.9.23 gingen
    # status/fehler_folge und status/fehlertext bei "Werte behalten" retained
    # hinaus, auch im Stoerungszweig: stirbt der Dienst nach der Erholung,
    # stehen "0" und "-" fuer immer im Broker. Gemessen 24.09.2026,
    # Pruefung-Skoda-Connect-NG-0.9.24, messe_retain.sh, R1a/R1b/R4b. Der
    # Altwert wird einmal abgeraeumt - mqtt_altlast_abraeumen().
    "fehler_folge", "fehlertext",
    # Gruppe 41 (0.9.34): Zustand der Vorklimatisierung - eine Dienstaussage.
    "vorklima",
    # Nachtrag 4 (29.10.2026): Restminuten der Klimatisierung - eine Restzeit, nie behalten.
    "klima_restzeit_min",
    "standheizung_restzeit_min",
))

# Die Themen OBERHALB von fahrzeugN/, die dieser Dienst sendet: der Block
# 'lebenszeichen' in abbild_schreiben(), 'empfehlung' dort, 'status/dienst'
# aus wachzeichen(). Zusammen mit fahrzeugN/<MQTT_FELDER, MQTT_TEXTFELDER>
# ist das alles, was mqtt_eigenes_thema() als eigen erkennt - und nur das
# raeumen der Dienst und die Deinstallation ab. Wer oben ein Thema dazunimmt,
# traegt es hier ein; sonst bleibt es nach der Deinstallation im Broker
# stehen (Pruefung-Skoda-Connect-NG-0.9.25, messe_nachlese.sh, Fall U1a).
MQTT_OBEN = (
    "status/ok", "status/ts", "status/zaehler", "status/fehler_folge",
    "status/fehlertext", "status/dienst", "ok", "fahrzeuge", "empfehlung",
    "status/schluessel_ablauf", "status/schluessel_tage",
)

# Die ALTLAST: jedes eigene Thema, das mqtt_ohne_retain() heute fluechtig
# nennt, das aber frueher behalten hinausging. Zwei Herkuenfte, beide gelesen:
#   - bis 0.9.20 galt der Haken "Werte behalten" fuer JEDES Thema
#     (LoxBerry-Plugin-Skoda-Connect-NG-0.9.20/bin/skoda.py:701,
#     befehl = "retain" if retain else "publish"): status/ok, ok, status/ts,
#     status/zaehler, status/dienst, empfehlung und die Messwerte mit
#     Zeitbezug. 0.9.21 stellte sie auf fluechtig und raeumte nie ab.
#   - bis 0.9.23 status/fehler_folge und status/fehlertext.
# Ein fluechtiges publish ersetzt einen behaltenen Wert nicht; fort ist er
# erst, wenn eine LEERE Nutzlast mit retain auf dasselbe Thema faellt.
# Abgeraeumt wird am Broker, nicht ueber den UDP-Eingang - siehe
# mqtt_altlast_abraeumen(). Der Merker 'retain_altlast' in zustand.json traegt
# diese Kennung, das Praefix und die Liste der fluechtigen Namen; den Merker
# 'retain_geraeumt' einer Vorfassung liest niemand mehr.
RETAIN_ALTLAST_KENNUNG = "am-broker-nachgelesen"


# Rueckgabecodes einer abgewiesenen MQTT-Verbindung. 1-5 aus MQTT 3.1.1,
# 132-136 die gleichbedeutenden Reason Codes aus MQTT 5.
CONNACK_KLARTEXT = {
    1: "der Broker kennt diese Protokollfassung nicht",
    2: "die Client-Kennung wurde abgelehnt",
    3: "der Broker steht gerade nicht zur Verfuegung",
    4: "Benutzername oder Passwort sind falsch - sie stehen unter System -> MQTT Gateway",
    5: "nicht berechtigt - Benutzer und Passwort unter System -> MQTT Gateway pruefen",
    132: "der Broker kennt diese Protokollfassung nicht",
    133: "die Client-Kennung wurde abgelehnt",
    134: "Benutzername oder Passwort sind falsch - sie stehen unter System -> MQTT Gateway",
    135: "nicht berechtigt - Benutzer und Passwort unter System -> MQTT Gateway pruefen",
    136: "der Broker steht gerade nicht zur Verfuegung",
}


def mqtt_ohne_retain(schluessel: str) -> bool:
    """Gehoert dieses Thema zu denen, die NICHT behalten werden?"""
    return str(schluessel).rsplit("/", 1)[-1] in MQTT_OHNE_RETAIN


def mqtt_senden(paare: dict, praefix: str, retain: int = 0) -> tuple[int, int]:
    """Veroeffentlicht die Paare ueber den UDP-Eingang des Gateways.

    Rueckgabe: (versucht, misslungen). Bis 0.9.12 gab die Funktion nichts
    zurueck und meldete nur gebremst ins Protokoll - eine Zahl in der
    Oberflaeche beantwortet dagegen die Frage, ob ueberhaupt etwas hinausgeht,
    auch dann, wenn das Gateway gar nicht eingerichtet ist.

    'retain' laesst das Gateway die Werte behalten. BERICHTIGT IN 0.9.21.
    Bis 0.9.20 stand hier, das Befehlswort sei an einem laufenden Gateway nie
    nachgemessen, und der Schalter galt fuer JEDES Thema - das Lebenszeichen
    eingeschlossen. Beides stimmt nicht mehr: der UDP-Eingang des Gateways V1
    nimmt 'retain' an (am Geraet dieses Hauses gemessen 13./14.09.2026,
    Regeln/07), und der Hausstandard verlangt die Entscheidung JE THEMA:
    Zustaende behalten, Messwerte mit Zeitbezug nicht, das Lebenszeichen nie.
    Ein behaltenes status/ts zeigte nach einem Ausfall "lebt", und eine
    behaltene Ladeleistung einen Ladevorgang, der laengst vorbei ist. Welche
    Themen fluechtig bleiben, steht in MQTT_OHNE_RETAIN.
    """
    z = mqtt_zustand()
    if not z["udpport"]:
        melde_gebremst("mqtt_kein_port",
                       "MQTT: kein UDP-Eingangsport in general.json gefunden - nichts gesendet.")
        return (0, 0)
    if not z["autostart"]:
        melde_gebremst(
            "mqtt_aus",
            "MQTT: das Gateway ist nicht auf Autostart gestellt (System -> MQTT Gateway). "
            "Es wird gesendet, aber vermutlich hoert niemand zu.",
        )
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    except OSError as err:
        melde_gebremst("mqtt_socket", f"MQTT: Socket nicht moeglich ({err}).")
        return (0, 0)
    praefix = thema_saeubern(praefix)
    versucht = 0
    schlecht = 0
    try:
        for k, v in paare.items():
            if v is None:
                continue
            text = mqtt_wert_saeubern(v)
            # Eine LEERE Nutzlast loescht mit 'retain' ein behaltenes Thema.
            # Ein Wert, der nach dem Saeubern nichts uebrig laesst, ist kein
            # Wert - er wird uebersprungen wie None.
            if text == "":
                continue
            versucht += 1
            # Bis 0.9.24 ging hier fuer die Altwerte ein leeres "retain"
            # voraus, und der Aufrufer setzte seinen Merker, sobald sendto()
            # nicht scheiterte. Der UDP-Eingang verwirft aber in Stoessen
            # 17-70 % der Datagramme (Regeln/07, Nachtrag 19.09.2026, am
            # Geraet gemessen) - der Altwert blieb dann trotz Merker stehen
            # (in WSL gemessen 24.09.2026, Pruefung-Skoda-Connect-NG-0.9.25,
            # Fall A3). Abgeraeumt wird jetzt am Broker:
            # mqtt_altlast_abraeumen().
            # Je Thema entschieden, nicht je Aufruf: derselbe Aufruf traegt
            # Lebenszeichen und Zustand. Ist der Haken aus, geht alles ohne.
            befehl = "retain" if (retain and not mqtt_ohne_retain(k)) else "publish"
            try:
                s.sendto(f"{befehl} {praefix}/{k} {text}".encode("utf-8"),
                         ("127.0.0.1", z["udpport"]))
            except OSError:
                schlecht += 1
            # 5 ms ABSTAND (M7, Durchgang 01.10.2026). Der UDP-Eingang des
            # Gateways verwarf am Geraet ohne Pause bis zu 6 von 90 Datagrammen,
            # mit 5 ms keines (Regeln/07, Fensterbilanz 16.09.2026); gemessen
            # waren hier 87 Datagramme in 5,3 ms.
            time.sleep(0.005)
    except OSError as err:
        melde_gebremst("mqtt_senden", f"MQTT: Senden fehlgeschlagen ({err}).")
    finally:
        s.close()
    if schlecht:
        melde_gebremst("mqtt_teil",
                       f"MQTT: {schlecht} von {versucht} Meldungen sind nicht hinausgegangen.")
    return (versucht, schlecht)


def mqtt_eigenes_thema(praefix: str, thema: str) -> str:
    """Der Schluessel hinter dem Praefix, wenn DIESER Dienst das Thema sendet.

    Eigen sind MQTT_OBEN und fahrzeugN/<feld> mit <feld> aus MQTT_FELDER oder
    MQTT_TEXTFELDER (N ein- oder zweistellig, wie nummern_zuordnen() sie
    vergibt). Sonst "" - ein fremdes Thema unter demselben Praefix, etwa von
    einem zweiten Plugin, bleibt unberuehrt.
    """
    if not thema.startswith(praefix + "/"):
        return ""
    rest = thema[len(praefix) + 1:]
    if rest in MQTT_OBEN:
        return rest
    teile = rest.split("/")
    if (len(teile) == 2 and re.match(r"^fahrzeug[0-9]{1,2}$", teile[0])
            and teile[1] in MQTT_FELDER + MQTT_TEXTFELDER + MQTT_SIGNALFELDER + MQTT_ENTFALLEN):
        return rest
    return ""


def _broker_leeren(praefix: str, auswahl, warten: float = 3.0) -> dict:
    """Behaltene Themen unter <praefix>/ am Broker loeschen und NACHLESEN.

    Der Weg des Horchers (Klasse Horcher): paho mit Brokerhost, Brokerport,
    Brokeruser und Brokerpass aus general.json (mqtt_zustand()); am Broker
    dieser Anlage am 17.09.2026 mit paho-mqtt 2.1.0 gemessen. Bauart
    VolkswagenID 0.9.24 mqtt_altlast_abraeumen():
      1. geloescht wird nur, was WIRKLICH behalten im Broker liegt - gefunden
         ueber ein Abonnement - und was auswahl(thema) freigibt;
      2. danach ein zweites Abonnement: was dann noch behalten ankommt, ist
         stehengeblieben.
    Rueckgabe {"rc", "geleert", "rest", "grund", "ohne_paho"}: rc 0 = nichts
    (mehr) behalten, 1 = nach dem Loeschen stand noch etwas, 2 = nicht
    moeglich (keine Bibliothek, Broker fort, Anmeldung abgewiesen).
    """
    erg = {"rc": 2, "geleert": [], "rest": [], "grund": "", "ohne_paho": False}
    if not praefix or "#" in praefix or "+" in praefix:
        erg["grund"] = f"das Themenpraefix '{praefix}' taugt nicht fuer ein Abonnement"
        return erg
    try:
        import paho.mqtt.client as mqtt
    except ImportError:
        erg["grund"] = "die Bibliothek paho-mqtt fehlt in der virtuellen Umgebung"
        erg["ohne_paho"] = True
        return erg
    import threading
    z = mqtt_zustand()
    broker = z.get("broker") or "127.0.0.1"
    try:
        port = int(z.get("brokerport") or 1883)
    except (TypeError, ValueError):
        port = 1883
    gesehen: set = set()
    angemeldet = threading.Event()
    code = {"wert": None}

    def bei_verbindung(_k, _d, _f, *rest):
        # paho 1.x und CallbackAPIVersion.VERSION1: rc als Zahl; VERSION2:
        # ein ReasonCode mit .value.
        try:
            code["wert"] = int(getattr(rest[0], "value", rest[0]) or 0) if rest else 0
        except (TypeError, ValueError):
            code["wert"] = 0
        angemeldet.set()

    def bei_nachricht(_k, _d, n):
        # Nur BEHALTENES mit Inhalt. Ein live gesendeter Wert (retain=0) ist
        # keine Altlast, und ein leeres Thema ist schon geloescht.
        if n.retain and n.payload and auswahl(n.topic):
            gesehen.add(n.topic)

    try:
        k = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2)
    except (AttributeError, TypeError):
        k = mqtt.Client()
    k.on_connect = bei_verbindung
    k.on_message = bei_nachricht
    benutzer = z.get("brokeruser") or ""
    if benutzer:
        k.username_pw_set(benutzer, z.get("brokerpass") or None)
    try:
        k.connect(broker, port, 30)
    except Exception as err:  # noqa: BLE001
        erg["grund"] = f"der Broker {broker}:{port} ist nicht erreichbar ({fehlertext(err)})"
        return erg
    k.loop_start()
    try:
        if not angemeldet.wait(10):
            erg["grund"] = f"der Broker {broker}:{port} hat auf die Verbindung nicht geantwortet"
            return erg
        if code["wert"]:
            erg["grund"] = (f"der Broker {broker}:{port} hat die Anmeldung abgewiesen: "
                            f"{CONNACK_KLARTEXT.get(code['wert'], 'unbekannter Grund')} "
                            f"(CONNACK {code['wert']})")
            return erg
        k.subscribe(praefix + "/#")
        time.sleep(warten)
        k.unsubscribe(praefix + "/#")
        zu_leeren = sorted(gesehen)
        for thema in zu_leeren:
            info = k.publish(thema, b"", qos=1, retain=True)
            try:
                info.wait_for_publish(5)
            except TypeError:           # paho 1.x vor 1.6 kennt kein timeout
                info.wait_for_publish()
        # NACHLESEN: ein neues Abonnement bekommt alles, was noch behalten ist.
        gesehen.clear()
        k.subscribe(praefix + "/#")
        time.sleep(warten)
        erg["geleert"] = zu_leeren
        erg["rest"] = sorted(gesehen)
        erg["rc"] = 1 if erg["rest"] else 0
    except Exception as err:  # noqa: BLE001
        erg["rc"] = 2
        erg["grund"] = f"das Loeschen am Broker {broker}:{port} scheiterte ({fehlertext(err)})"
    finally:
        k.loop_stop()
        try:
            k.disconnect()
        except Exception:  # noqa: BLE001
            pass
    return erg


def mqtt_altlast_abraeumen(praefix: str, warten: float = 3.0) -> int:
    """Einmal je Praefix die zurueckbehaltenen Altwerte frueherer Fassungen
    am Broker loeschen (RETAIN_ALTLAST_KENNUNG) - Merker ERST nach dem
    Nachlesen.

    Solange es nicht nachweislich durch ist, laeuft es beim naechsten
    Durchgang wieder; die Meldung dazu ist gedrosselt (melde_gebremst, fehlt
    paho: einmal am Tag). Rueckgabe 0 erledigt oder nichts zu tun, 1 es blieb
    etwas stehen, 2 nicht moeglich. Ein Fehlschlag haelt den Durchgang nicht
    an: der gueltige Wert geht in jedem Fall hinterher (lebenszeichen_senden()).
    """
    kennung = "|".join((RETAIN_ALTLAST_KENNUNG, praefix,
                        ",".join(sorted(MQTT_OHNE_RETAIN))))
    if json_lesen(DATEI_ZUSTAND).get("retain_altlast") == kennung:
        return 0

    def altlast(thema: str) -> bool:
        s = mqtt_eigenes_thema(praefix, thema)
        return bool(s) and mqtt_ohne_retain(s)

    erg = _broker_leeren(praefix, altlast, warten)
    if erg["rc"] == 2:
        melde_gebremst("retain_altlast",
                       f"MQTT: zurueckbehaltene Altwerte frueherer Fassungen liessen sich "
                       f"nicht abraeumen - {erg['grund']}. Es wird bei jedem Durchgang "
                       f"erneut versucht.", 86400 if erg["ohne_paho"] else 3600)
        return 2
    if erg["rc"] == 1:
        melde_gebremst("retain_altlast",
                       f"MQTT: {len(erg['rest'])} von {len(erg['geleert'])} "
                       f"zurueckbehaltenen Altwerten stehen noch im Broker (zum Beispiel "
                       f"{erg['rest'][0]}) - es wird beim naechsten Durchgang erneut versucht.")
        return 1
    zustand_schreiben(retain_altlast=kennung)
    if erg["geleert"]:
        _LOG.info("MQTT: %d zurueckbehaltene Altwerte frueherer Fassungen geloescht und "
                  "nachgelesen (%s).", len(erg["geleert"]), ", ".join(erg["geleert"]))
    return 0


def _udp_leeren(praefix: str) -> int:
    """Rueckfall der Deinstallation, wenn der Broker nicht erreichbar ist
    oder paho fehlt: je eigenem Thema ein leeres 'retain' an den UDP-Eingang.
    Das ist der Weg bis 0.9.24 - UDP bestaetigt nichts, und die Ausgabe sagt
    es. Fahrzeugnummern aus dem letzten Abbild, sonst 1 bis 4 (ein
    Loeschbefehl fuer ein Thema, das es nie gab, ist folgenlos)."""
    z = mqtt_zustand()
    if not z["udpport"]:
        print("<INFO> MQTT: auch kein UDP-Eingang des Gateways in general.json - die "
              "behaltenen Themen bleiben stehen und sind im Broker von Hand zu loeschen.")
        return 2
    nummern = []
    lox = json_lesen(DATEI_LOXONE)
    for q in (lox.get("fahrzeuge"), json_lesen(DATEI_CACHE).get("fahrzeuge")):
        if isinstance(q, dict):
            for n in q:
                if re.match(r"^[0-9]{1,2}$", str(n)) and str(n) not in nummern:
                    nummern.append(str(n))
    if not nummern:
        nummern = [str(i) for i in range(1, max(ganz(lox.get("anzahl_fahrzeuge"), 0), 4) + 1)]
    themen = list(MQTT_OBEN)
    for n in nummern:
        themen += [f"fahrzeug{n}/{feld}" for feld in MQTT_FELDER + MQTT_TEXTFELDER + MQTT_ENTFALLEN]
    geschickt = 0
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    except OSError as err:
        print(f"<INFO> MQTT: kein Socket ({err}) - die behaltenen Themen bleiben stehen.")
        return 2
    try:
        for th in themen:
            try:
                s.sendto(f"retain {praefix}/{th} ".encode("utf-8"), ("127.0.0.1", z["udpport"]))
                geschickt += 1
            except OSError:
                pass
    finally:
        s.close()
    print(f"<INFO> MQTT: Rueckfall ueber den UDP-Eingang {z['udpport']} des Gateways: "
          f"{geschickt} Loeschbefehle unter '{praefix}/' geschickt (leere Nutzlast, 'retain').")
    print("<INFO> MQTT: UDP bestaetigt nichts. Stehen die Themen danach noch, sind sie im "
          "Broker von Hand zu loeschen.")
    return 2


def mqtt_leeren(warten: float = 3.0) -> int:
    """Fuer die Deinstallation (uninstall/uninstall, Abschnitt 1b): alle
    behaltenen EIGENEN Themen am Broker loeschen und nachmessen.

    Unabhaengig vom Haken "Werte behalten": der Altwert kann aus der Zeit
    stammen, als er gesetzt war, und geloescht wird ohnehin nur, was
    wirklich behalten liegt. Ausgabe im Format des Installers (<OK>,
    <INFO>, <WARNING>). Rueckgabe 0 geleert/nichts zu leeren, 1 es blieb
    etwas stehen, 2 nicht am Broker moeglich (dann der UDP-Rueckfall).
    """
    # ALLE PRAEFIXE, NICHT NUR DAS AKTUELLE (M5, Durchgang 01.10.2026): dazu
    # die vorgemerkten und das, unter dem zuletzt retained gesendet wurde
    # (mqtt_praefix_pflegen()). Gemessen bis 0.9.28: nach einem Praefixwechsel
    # 0 Loeschbefehle unter dem alten Praefix.
    z = json_lesen(DATEI_ZUSTAND)
    praefixe = [config()["mqtt_topic"]]
    for p in list(z.get("mqtt_vorgemerkt") or []) + [z.get("mqtt_retain_praefix")]:
        if isinstance(p, str) and p and thema_saeubern(p) == p and p not in praefixe:
            praefixe.append(p)
    rc_gesamt = 0
    for praefix in praefixe:
        rc_gesamt = max(rc_gesamt, _mqtt_leeren_eines(praefix, warten))
    return max(rc_gesamt, haus_fz_leeren(warten))     # 0.9.36: auch haus/fahrzeug/<name>/


def _mqtt_leeren_eines(praefix: str, warten: float) -> int:
    """mqtt_leeren() fuer EIN Praefix (Form bis 0.9.28)."""
    erg = _broker_leeren(praefix, lambda t: bool(mqtt_eigenes_thema(praefix, t)), warten)
    if erg["rc"] == 0:
        if erg["geleert"]:
            print(f"<OK> MQTT: {len(erg['geleert'])} behaltene Themen unter '{praefix}/' am "
                  f"Broker geloescht und nachgemessen.")
        else:
            print(f"<INFO> MQTT: unter '{praefix}/' war am Broker nichts von diesem Plugin "
                  f"behalten - nachgemessen, nichts zu loeschen.")
        return 0
    if erg["rc"] == 1:
        print(f"<WARNING> MQTT: {len(erg['rest'])} von {len(erg['geleert'])} behaltenen "
              f"Themen unter '{praefix}/' stehen nach dem Loeschen noch im Broker, zum "
              f"Beispiel {erg['rest'][0]} - bitte von Hand loeschen.")
        return 1
    print(f"<INFO> MQTT: am Broker nicht moeglich - {erg['grund']}.")
    return _udp_leeren(praefix)


# ---------------------------------------------------------------------------
# Hilfsfunktionen zum Auslesen der Antworten
#
# Jedes Feld wird ueber getattr() geholt und ein fehlender Wert bleibt None
# statt 0 zu werden: eine 0 waere eine stille Falschaussage - in Loxone sieht
# ein ausgefallener Wert dann aus wie ein echter Nullwert.
# ---------------------------------------------------------------------------
def zahl(wert, nachkomma: int = 0):
    if wert is None or wert == "":
        return None
    try:
        f = float(str(wert).replace(",", "."))
    except (TypeError, ValueError):
        return None
    # BEHOBEN 31.08.2026. int(round(f)) stand AUSSERHALB des try, und float()
    # nimmt drei Zeichenketten an, die int() nicht annimmt:
    #
    #     zahl("nan")   -> ValueError: cannot convert float NaN to integer
    #     zahl("inf")   -> OverflowError: cannot convert float infinity
    #     zahl("1e400") -> OverflowError
    #
    # Erreicht wurde das mit der ROHEN Nutzlast eines fremden MQTT-Themas
    # ueber Horcher.abfahrt_faellig(). Die Ausnahme verliess die Hauptschleife,
    # main() beendete den Dienst mit 1, soll_laufen blieb liegen, und
    # cron.01min holte ihn binnen 60 Sekunden in denselben Absturz zurueck -
    # mit einer neuen Anmeldung an der Skoda-Cloud je Runde. ESPHome
    # veroeffentlicht "nan" fuer einen Sensor ohne Wert; das ist kein Randfall.
    #
    # nan faellt auch mit nachkomma durch: round(nan, 3) ist nan, und
    # "nan > grenze" ist False - die Ladeempfehlung haette daraus ein
    # stilles "nicht empfohlen" gemacht statt "unbekannt".
    if not math.isfinite(f):
        return None
    return round(f, nachkomma) if nachkomma else int(round(f))


def text(wert) -> str:
    """Ein Enum-Wert als Zeichenkette, ohne den Klassennamen davor."""
    if wert is None:
        return ""
    return str(getattr(wert, "value", wert))


def kennzahl(wert, tabelle: dict):
    """Zustand in eine Zahl fuer Loxone. Unbekannt bleibt None, nicht 0."""
    t = text(wert).upper()
    return tabelle.get(t)


def feld(obj, *pfad):
    """Folgt einer Schluesselkette in der JSON-Antwort; None, sobald ein Glied fehlt."""
    for name in pfad:
        if not isinstance(obj, dict):
            return None
        obj = obj.get(name)
    return obj


def iso_zeit(wert):
    """ISO 8601 der Schnittstelle (2026-06-12T07:30Z, mit Sekunden, Bruchteilen oder Versatz) -> Unix-Sekunden.
    Ohne Zeitzone gilt UTC. Unlesbar -> None."""
    if not isinstance(wert, str) or not wert.strip():
        return None
    s = wert.strip()
    if s[-1:] in ("Z", "z"):
        s = s[:-1] + "+00:00"
    s = re.sub(r"\.(\d+)", lambda m: "." + (m.group(1) + "000000")[:6], s)
    try:
        d = datetime.datetime.fromisoformat(s)
    except ValueError:
        return None
    if d.tzinfo is None:
        d = d.replace(tzinfo=datetime.timezone.utc)
    try:
        return int(d.timestamp())
    except (OverflowError, OSError, ValueError):
        return None


# ---------------------------------------------------------------------------
# Fehler der Schnittstelle
# ---------------------------------------------------------------------------
class ApiFehler(Exception):
    def __init__(self, status: int, art: str = "", detail: str = "", warten=None, netz: str = ""):
        self.status = int(status)
        self.art = art
        self.detail = detail
        self.warten = warten
        self.netz = netz
        super().__init__("HTTP %s %s" % (status, art) if status else (netz or "Netzfehler"))


def problem_art(daten) -> str:
    t = str(daten.get("type") or "") if isinstance(daten, dict) else ""
    if t.startswith(API_PROBLEM):
        return t[len(API_PROBLEM):]
    return "" if t in ("", "about:blank") else t[:80]


def geheim_schwaerzen(wert: str, geheim) -> str:
    t = str(wert or "")
    for g in geheim or ():
        if g:
            t = re.sub(r"(?<![0-9A-Za-z])" + re.escape(g) + r"(?![0-9A-Za-z])", "****", t)
    return t


def kurztext(wert, laenge: int = 200) -> str:
    t = " ".join(str(wert or "").split())
    t = re.sub(r"[\w.+-]+@[\w-]+(?:\.[\w-]+)+", "x@x", t)
    return t[:laenge]


def api_fehlertext(e: ApiFehler) -> str:
    s, a = e.status, e.art
    zusatz = (" Skoda: %s" % kurztext(e.detail)) if e.detail else ""
    warten = (" Erneut nach %s s." % e.warten) if e.warten else ""
    if not s:
        return "Keine Verbindung zur Skoda-Schnittstelle: %s" % (e.netz or "unbekannter Netzfehler")
    if a == "kontingent":
        return e.detail
    if s == 401 and a == "api-key-expired":
        return ("Der API-Schluessel ist abgelaufen (api-key-expired). In der MySkoda-App einen neuen Schluessel "
                "fuer das Fahrzeug anlegen und im Reiter Einstellungen eintragen. Bis dahin fragt der Dienst "
                "nicht mehr ab." + zusatz)
    if s == 401:
        return ("Der API-Schluessel wird nicht angenommen (HTTP 401). Den Schluessel im Reiter Einstellungen "
                "pruefen; einen neuen legt die MySkoda-App an. Bis dahin fragt der Dienst nicht mehr ab." + zusatz)
    if a == "api-key-not-authorized":
        return ("Der API-Schluessel ist fuer dieses Fahrzeug nicht freigegeben (api-key-not-authorized). In der "
                "MySkoda-App beim Schluessel das Fahrzeug auswaehlen oder die VIN im Reiter Einstellungen "
                "pruefen." + zusatz)
    if a == "operation-not-authorized":
        return "Das Fahrzeug lehnt den Vorgang fuer den Benutzer des Schluessels ab (operation-not-authorized)." + zusatz
    if a == "operation-disabled":
        return "Die Funktion ist am Fahrzeug derzeit abgeschaltet (operation-disabled)." + zusatz
    if a == "operation-not-supported":
        return "Das Fahrzeug beherrscht diese Funktion nicht (operation-not-supported)." + zusatz
    if a == "rate-limit-exceeded":
        return "Das Abfragekontingent des Schluessels ist erschoepft (rate-limit-exceeded)." + warten
    if a == "vehicle-not-accepting-requests":
        return ("Das Fahrzeug nimmt gerade keine Anfragen an (vehicle-not-accepting-requests), etwa wegen "
                "niedriger Batterie." + warten)
    if s == 429:
        return "Zu viele Anfragen (HTTP 429)." + warten
    if s == 404:
        return "Skoda kennt kein Fahrzeug mit dieser VIN (HTTP 404). Die VIN im Reiter Einstellungen pruefen." + zusatz
    if s in (400, 422):
        return "Skoda hat die Anfrage abgewiesen (HTTP %d%s).%s" % (s, ", " + a if a else "", zusatz)
    if s >= 500:
        return "Die Skoda-Schnittstelle meldet einen eigenen Fehler (HTTP %d). Das liegt nicht am LoxBerry.%s" % (s, warten)
    return "Skoda antwortet mit HTTP %d%s.%s" % (s, " (" + a + ")" if a else "", zusatz)


def fehlertext(err: Exception) -> str:
    if isinstance(err, ApiFehler):
        return api_fehlertext(err)
    name = type(err).__name__
    inhalt = str(err) or name
    if isinstance(err, asyncio.TimeoutError) or name in ("TimeoutError", "timeout"):
        return ("Zeitueberlauf: die Skoda-Schnittstelle hat nicht geantwortet. Meist eine gestoerte "
                "Internetverbindung oder eine Stoerung beim Anbieter.")
    errno = getattr(err, "errno", None)
    if errno == 111:
        return ("Verbindung abgewiesen (ECONNREFUSED): der Gegenstelle ist der Port bekannt, "
                "aber es lauscht nichts.")
    if errno == 113:
        return "Kein Weg zum Ziel (EHOSTUNREACH): Netzwerk und Standardroute des LoxBerry pruefen."
    if errno in (-2, -3):
        return "Namensaufloesung fehlgeschlagen: der DNS-Server des LoxBerry antwortet nicht."
    return f"{name}: {kurztext(inhalt)}"


# ---------------------------------------------------------------------------
# Abbilden der Antwort auf flache Felder
#
# Ein Teil, der in der Antwort fehlt, laesst seine Felder leer (None); ein
# fehlendes Feld heisst "unbekannt", nie ein bestimmter Wert.
# ---------------------------------------------------------------------------
def ja_nein(wert):
    """Wahrheitswert als 1/0 - ein fehlendes Feld als None."""
    if wert is None:
        return None
    return 1 if wert else 0


def grad_celsius(t):
    w = zahl(feld(t, "value"), 1)
    if w is None:
        return None
    einheit = str(feld(t, "unit") or "").upper()
    if einheit == "CELSIUS":
        return w
    if einheit == "FAHRENHEIT":
        return round((w - 32) * 5 / 9, 1)
    return None


def abbild_info(v: dict) -> dict:
    return {
        "name": str(feld(v, "name") or ""),
        "kennzeichen": str(feld(v, "licensePlate") or ""),
    }


def abbild_reichweite(fs) -> dict:
    prim = feld(fs, "primaryEngineRange")
    sek = feld(fs, "secondaryEngineRange")
    return {
        "reichweite_km": zahl(feld(fs, "totalRangeInKm")),
        "antrieb": text(feld(fs, "carType")),
        "motorart_primaer": text(feld(prim, "engineType")),
        "soc": zahl(feld(prim, "currentSoCInPercent")),
        "tank_prozent": zahl(feld(prim, "currentFuelLevelInPercent")),
        "reichweite_primaer_km": zahl(feld(prim, "remainingRangeInKm")),
        "motorart_sekundaer": text(feld(sek, "engineType")),
        "soc_sekundaer": zahl(feld(sek, "currentSoCInPercent")),
        "tank_sekundaer_prozent": zahl(feld(sek, "currentFuelLevelInPercent")),
        "reichweite_sekundaer_km": zahl(feld(sek, "remainingRangeInKm")),
        "adblue_km": zahl(feld(fs, "adBlueRange")),
    }


def abbild_laden(ch) -> dict:
    st = feld(ch, "status")
    se = feld(ch, "settings")
    meter = zahl(feld(st, "battery", "remainingCruisingRangeInMeters"))
    return {
        "soc": zahl(feld(st, "battery", "stateOfChargeInPercent")),
        "reichweite_batterie_km": None if meter is None else zahl(meter / 1000),
        "ladezustand": text(feld(st, "state")),
        "laedt": kennzahl(feld(st, "state"), LADEN_AN),
        "ladeleistung_kw": zahl(feld(st, "chargePowerInKw"), 1),
        "ladetempo_kmh": zahl(feld(st, "chargingRateInKilometersPerHour"), 1),
        "ladeart": text(feld(st, "chargeType")),
        "restzeit_min": zahl(feld(st, "remainingTimeToFullyChargedInMinutes")),
        "voll_um": iso_zeit(feld(st, "fullyChargedAt")),
        "ladefehler": text(feld(st, "chargingErrorReason")),
        "kabel_verbunden": kennzahl(feld(st, "plugConnectionState"), KABEL),
        "stecker_verriegelt": text(feld(st, "plugLockState")),
        "ladegrenze": zahl(feld(se, "targetStateOfChargeInPercent")),
        "lademodus": text(feld(se, "preferredChargeMode")),
        "strom_ac": text(feld(se, "maxChargeCurrentAc")),
        "schonladen": text(feld(se, "chargingCareMode")),
        "stecker_entriegeln": text(feld(se, "autoUnlockPlugWhenCharged")),
        "am_gespeicherten_ort": ja_nein(feld(ch, "isVehicleInSavedLocation")),
    }


def abbild_status(st) -> dict:
    ue = feld(st, "overall")
    de = feld(st, "detail")
    return {
        "verriegelt": kennzahl(feld(ue, "locked"), VERRIEGELT),
        "tueren_verriegelt": kennzahl(feld(ue, "doorsLocked"), VERRIEGELT),
        "tueren_offen": kennzahl(feld(ue, "doors"), OFFEN_ZU),
        "fenster_offen": kennzahl(feld(ue, "windows"), OFFEN_ZU),
        "licht_an": kennzahl(feld(ue, "lights"), AN_AUS),
        "motorhaube_offen": kennzahl(feld(de, "bonnet"), OFFEN_ZU),
        "kofferraum_offen": kennzahl(feld(de, "trunk"), OFFEN_ZU),
        "schiebedach_offen": kennzahl(feld(de, "sunroof"), OFFEN_ZU),
        "verriegelung_text": text(feld(ue, "locked")),
        "tueren_text": text(feld(ue, "doors")),
        "fenster_text": text(feld(ue, "windows")),
    }


def abbild_klima(ac) -> dict:
    return {
        "klima_zustand": text(feld(ac, "state")),
        "klima_an": kennzahl(feld(ac, "state"), KLIMA_AN),
        "zieltemperatur": grad_celsius(feld(ac, "targetTemperature")),
        "scheibe_vorn": kennzahl(feld(ac, "windowHeating", "front"), AN_AUS),
        "scheibe_hinten": kennzahl(feld(ac, "windowHeating", "rear"), AN_AUS),
        "ziel_erreicht_um": iso_zeit(feld(ac, "estimatedReachOfTargetTemperatureAt")),
        "klima_ohne_strom": ja_nein(feld(ac, "airConditioningWithoutExternalPower")),
    }


def abbild_standheizung(ah) -> dict:
    return {
        "standheizung_zustand": text(feld(ah, "state")),
        "standheizung_an": kennzahl(feld(ah, "state"), STANDHEIZUNG_AN),
        "standheizung_modus": text(feld(ah, "startMode")),
        "standheizung_dauer_s": zahl(feld(ah, "durationInSeconds")),
        "standheizung_zieltemperatur": grad_celsius(feld(ah, "targetTemperature")),
        "standheizung_ziel_um": iso_zeit(feld(ah, "estimatedReachOfTargetTemperatureAt")),
    }


def abbild_position(pos) -> dict:
    return {
        "in_bewegung": kennzahl(feld(pos, "state"), BEWEGUNG),
        "breite": zahl(feld(pos, "gpsCoordinates", "latitude"), 6),
        "laenge": zahl(feld(pos, "gpsCoordinates", "longitude"), 6),
        "adresse": kurztext(feld(pos, "formattedAddress"), 300),
    }


def abbild_operationen(liste) -> dict:
    aus = {}
    for o in liste if isinstance(liste, list) else []:
        name = str(feld(o, "name") or "")
        if not name:
            continue
        aus[name] = {"spin": 1 if feld(o, "requiresSpin") else 0,
                     "parameter": [str(feld(p, "name") or "") for p in (feld(o, "vehicleDependentParameters") or [])
                                   if isinstance(p, dict)]}
    return aus


def verlauf_anhaengen(nummer: int, soc, reichweite, tage: int, tank=None) -> None:
    """Eine Zeile je Messpunkt: ts;soc;reichweite;tank

    Die VIERTE Spalte ist mit 0.9.13 dazugekommen, und sie behebt einen
    Befund: bis dahin schrieb der Aufrufer 'soc, ersatzweise tank_prozent' in
    DIESELBE Spalte. Bei einem Hybrid, dessen Ladeabruf gelegentlich ausfaellt,
    standen Batterie- und Tankfuellstand damit in einer Spalte derselben Datei,
    und das Diagramm zeichnete beides als eine Linie.

    Aeltere Dateien mit drei Spalten bleiben lesbar; sk_verlauf_lesen() faengt
    die fehlende vierte ab.
    """
    if soc is None and tank is None:
        return
    ordner = PDATA / "verlauf"
    ordner.mkdir(parents=True, exist_ok=True)
    datei = ordner / f"fahrzeug{nummer}_{time.strftime('%Y%m%d')}.csv"
    marke = PDATA / f".verlauf_ts_{nummer}"
    letzte = 0
    try:
        letzte = int(marke.read_text())
    except (OSError, ValueError):
        pass
    if time.time() - letzte < 240:
        return
    try:
        with datei.open("a", encoding="utf-8") as f:
            f.write("%d;%s;%s;%s\n" % (
                int(time.time()),
                "" if soc is None else soc,
                "" if reichweite is None else reichweite,
                "" if tank is None else tank))
        marke.write_text(str(int(time.time())))
    except OSError:
        return
    verlauf_aufraeumen(tage)


def verlauf_aufraeumen(tage: int) -> None:
    """Alte Tagesdateien entfernen.

    Eigene Funktion, weil der Aufraeumlauf bis 0.9.12 am ENDE von
    verlauf_anhaengen() stand - hinter dem return fuer einen fehlenden
    Messwert. Ein Fahrzeug, das weder Ladezustand noch Tankfuellstand liefert,
    hinterliess damit Altdateien, die nie verschwanden.
    """
    ordner = PDATA / "verlauf"
    grenze = time.time() - tage * 86400
    for alt in ordner.glob("fahrzeug*_*.csv"):
        try:
            if alt.stat().st_mtime < grenze:
                alt.unlink()
        except OSError:
            pass
    # Die Markendateien der 240-Sekunden-Sperre wurden nie aufgeraeumt. Sie
    # sind winzig, aber sie bleiben fuer jede Fahrzeugnummer liegen, die es
    # einmal gab.
    for alt in PDATA.glob(".verlauf_ts_*"):
        try:
            if alt.stat().st_mtime < grenze:
                alt.unlink()
        except OSError:
            pass


# ---------------------------------------------------------------------------
# Horcher auf fremde MQTT-Themen
#
# Zwei Verwendungen, beide freiwillig und ab Werk aus:
#
#   Ladeempfehlung   Ein Thema mit einem Zahlenwert - Strompreis oder
#                    PV-Ueberschuss - wird gegen eine Grenze gehalten. Das
#                    Ergebnis ist ein 1/0-Feld EMPFEHLUNG. Das Plugin
#                    entscheidet NICHT, es empfiehlt: wer daraus eine
#                    Ladefreigabe macht, tut das in Loxone und sieht es dort.
#                    Ein Plugin, das von sich aus zu laden beginnt, weil ein
#                    fremdes Thema einen Wert getragen hat, waere eine
#                    Ueberraschung mit Stromrechnung.
#
#   Abfahrtszeit     Das Thema eines Abfahrts-Assistenten, Inhalt: Restminuten
#                    bis zur Abfahrt. Faellt der Wert unter den Vorlauf, wird
#                    die Klimatisierung EINMAL je Abfahrt angefordert. Das ist
#                    der einzige Weg, auf dem dieses Plugin von sich aus etwas
#                    schaltet - deshalb haengt er an einem eigenen Haken UND
#                    an 'steuerung_ein', und der Kasten in der Oberflaeche
#                    sagt es.
#
# NICHT AM GERAET ERPROBT. Hier gibt es weder Broker noch Fahrzeug; gemessen
# ist nur, dass ohne paho alles uebrige weiterlaeuft und der Selbsttest es
# sagt. Das steht auch in der Oberflaeche.
#
# paho-mqtt ist eine zusaetzliche Abhaengigkeit. Fehlt sie, laeuft alles
# uebrige unveraendert und der Selbsttest SAGT es - ein Bedienelement, dessen
# Wert nirgends ankommt, ist schlimmer als ein fehlendes.
# ---------------------------------------------------------------------------
class Horcher:
    """Haelt eine MQTT-Verbindung und merkt sich die letzten Werte."""

    def __init__(self):
        self.werte: dict[str, str] = {}
        self.klient = None
        self.themen: tuple = ()
        self.grund = ""
        self.verbunden = False
        # Gruppe 41 (B2): abfahrt_erledigt (nur im Speicher) ist fort - der Merker der Vorklimatisierung
        # liegt in data/.../vorklima.json und uebersteht Neustart und Update.
        # Gruppe 41: haus/<quelle>/... mit Retain-Bit; Frische nur ueber den live gesehenen Zaehler.
        self.haus: dict = {}
        # Wann kam der Wert? ERGAENZT 31.08.2026.
        #
        # self.werte kannte bis dahin kein Alter. Ein einmal empfangener Wert
        # blieb fuer immer stehen und ging in jedem Takt als frische
        # EMPFEHLUNG nach Loxone - genau die Falle, gegen die
        # abbild_schreiben() beim Abruf ausdruecklich verteidigt ("Wuerde man
        # den Zeitstempel auffrischen, bliebe ALTER klein"). Und ohne Alter
        # laesst sich eine Flanke nicht von einem Pegel unterscheiden.
        self.empfangen: dict[str, float] = {}

    def moeglich(self) -> tuple[bool, str]:
        try:
            import paho.mqtt.client  # noqa: F401
            return (True, "")
        except ImportError:
            return (False, "Die Bibliothek paho-mqtt fehlt in der virtuellen Umgebung. "
                           "Ohne sie gibt es weder Ladeempfehlung noch Vorklimatisierung "
                           "zur Abfahrtszeit; alles uebrige arbeitet unveraendert.")

    def gewuenscht(self, cfg: dict) -> tuple:
        t = []
        if cfg.get("empf_thema") and cfg.get("ladeempf_quelle") != "haus":
            t.append(str(cfg["empf_thema"]))
        if cfg.get("abfahrt_ein") and cfg.get("abfahrt_thema"):
            t.append(str(cfg["abfahrt_thema"]))
        # Gruppe 41: Haus-Themen - dieselbe Bedingung wie sk_haus_quellen() in sk_lib.php.
        t += haus_themen(cfg)
        return tuple(sorted(set(t)))

    def schliessen(self) -> None:
        if self.klient is not None:
            try:
                self.klient.loop_stop()
                self.klient.disconnect()
            except Exception:  # noqa: BLE001
                pass
        self.klient = None
        self.themen = ()
        self.verbunden = False
        self.haus = {}

    def pflegen(self, cfg: dict) -> None:
        """Verbindung auf- oder abbauen, je nach Konfiguration.

        Wird bei jedem Takt gerufen. Aendern sich die Themen, wird neu
        abonniert - Einstellungen sollen ohne Neustart wirken.
        """
        soll = self.gewuenscht(cfg)
        if not soll:
            self.schliessen()
            self.grund = ""
            return
        # Nicht nur "sind es dieselben Themen?", sondern auch "steht die
        # Verbindung noch?". Ohne die zweite Frage blieb ein Klient, der die
        # Verbindung verloren hatte, bis zum Dienstneustart liegen.
        if self.klient is not None and soll == self.themen and self.verbunden:
            return
        self.schliessen()
        ok, grund = self.moeglich()
        if not ok:
            self.grund = grund
            melde_gebremst("horcher_paho", grund, 86400)
            return
        import paho.mqtt.client as mq
        z = mqtt_zustand()
        broker = z.get("broker") or "127.0.0.1"
        try:
            port = int(z.get("brokerport") or 1883)
        except (TypeError, ValueError):
            port = 1883
        try:
            k = mq.Client()
            # ANMELDEN, nicht nur verbinden.
            #
            # Am Broker dieser Anlage am 06.09.2026 gemessen: eine anonyme
            # Verbindung wird mit CONNACK 5 ("nicht autorisiert") abgewiesen.
            # Der Rueckruf unten wertet diesen Code seit 0.9.14 richtig aus
            # und meldete also zuverlaessig, dass der Horcher nicht
            # hereinkam - nur meldete ihn niemand an. Ladeempfehlung und
            # Vorklimatisierung waren damit tot, und die Meldung im Protokoll
            # sah nach einem Fehler des Brokers aus.
            #
            # Ist kein Benutzer hinterlegt, bleibt es beim anonymen Versuch:
            # ein Broker ohne Anmeldung nimmt ihn an, und ein leerer Benutzer
            # waere dort eine Abweisung, wo es vorher ging.
            benutzer = z.get("brokeruser") or ""
            if benutzer:
                k.username_pw_set(benutzer, z.get("brokerpass") or None)

            def merken(_c, _u, m):
                wert = m.payload.decode("utf-8", "replace").strip()
                retained = bool(getattr(m, "retain", False))
                # Gruppe 41 (B3): Haus-Themen (Regeln/07 Nr. 15) werden auch retained angenommen - sie
                # gelten aber erst mit einem LIVE gesehenen Zaehlerwechsel ihrer Quelle.
                if str(m.topic).startswith("haus/"):
                    haus_merken(self.haus, m.topic, wert, retained, time.time())
                    return
                self.werte[m.topic] = wert
                # B3 (Gruppe 41, belegter Fehler, Regeln/07 :221): eine retained Nachricht kommt beim
                # Abonnieren mit beliebigem Alter an. Bis 0.9.33 galt sie als frisch zum Empfangszeitpunkt
                # - nach einem Neustart bis zu empf_alter (10 800 s) lang. Seit 0.9.34 hat sie kein Alter
                # (0 = nie frisch); erst eine live empfangene Nachricht zaehlt.
                self.empfangen[m.topic] = 0.0 if retained else time.time()

            def verbunden(_c, _u, _f, _rc, *_a):
                # DER RUECKGABECODE WIRD GELESEN. Ergaenzt 31.08.2026.
                #
                # Bis 0.9.14 nahm dieser Rueckruf _rc entgegen und sah ihn nie
                # an: self.verbunden ging auf True, auch wenn der Broker die
                # Anmeldung gerade abgewiesen hatte (CONNACK 5, "nicht
                # autorisiert"). pflegen() benutzt genau dieses Merkmal als
                # Gesundheitspruefung - der Horcher galt also als gesund und
                # war auf nichts abonniert.
                #
                # "Laeuft" ist nicht "erreichbar", und "erreichbar" ist nicht
                # "angemeldet". NACHGEMESSEN am 17.09.2026 am Broker dieser
                # Anlage mit paho-mqtt 2.1.0 aus der Umgebung des Plugins: mit
                # erfundenem Benutzer kommt hier _rc = 5 an, mit den
                # Zugangsdaten des Gateways 0 - danach abonniert, einen
                # gesendeten Wert empfangen, Empfehlung gerechnet.
                #
                # SEIT 0.9.21 MIT KLARTEXT. Bis 0.9.20 stand in der Meldung nur
                # die Zahl. Regeln/07 verlangt den Grund in Worten, fuer die
                # Codes von MQTT 3.1.1 (1-5) wie fuer MQTT 5 (132-136).
                if _rc:
                    self.verbunden = False
                    try:
                        code = int(getattr(_rc, "value", _rc))
                    except (TypeError, ValueError):
                        code = -1
                    self.grund = (f"Der Broker {broker}:{port} hat die Anmeldung "
                                  f"abgewiesen: {CONNACK_KLARTEXT.get(code, 'unbekannter Grund')} "
                                  f"(CONNACK {_rc}).")
                    melde_gebremst("horcher_connack", self.grund, 1800)
                    return
                # ABONNIERT WIRD HIER, NICHT NACH connect(). Behoben
                # 31.08.2026: paho baut die Verbindung ueber loop_start()
                # selbst wieder auf, fuehrt aber KEINEN Abonnementspeicher
                # (nachgelesen in paho-mqtt 2.1.0, Client.reconnect leert
                # _out_packet und sendet nur CONNECT). Nach einem
                # Broker-Neustart war der Klient deshalb verbunden und auf
                # nichts abonniert - schweigend, denn pflegen() prueft nur die
                # Themenliste, nie den Zustand. Ladeempfehlung und
                # Vorklimatisierung waren bis zum naechsten Dienstneustart tot.
                self.verbunden = True
                for th in self.themen or soll:
                    k.subscribe(th)

            k.on_message = merken
            k.on_connect = verbunden
            k.on_disconnect = lambda *_a, **_k: setattr(self, "verbunden", False)
            k.connect(broker, port, 30)
            k.loop_start()
        except Exception as err:  # noqa: BLE001
            self.grund = (f"Der Broker {broker}:{port} liess sich nicht erreichen "
                          f"({fehlertext(err)}).")
            melde_gebremst("horcher_verbindung", self.grund, 1800)
            self.klient = None
            return
        self.klient = k
        self.themen = soll
        self.grund = ""
        _LOG.info("Horcher: %s abonniert (%s:%d).", ", ".join(soll), broker, port)

    def empfehlung(self, cfg: dict):
        """1, 0 oder None - None heisst: es gibt hier keine Aussage.

        DAS ALTER ZAEHLT MIT. Ergaenzt 31.08.2026, und es ist die zweite
        Haelfte einer Korrektur, die halb liegengeblieben war: self.empfangen
        wurde am selben Tag eingefuehrt, ausdruecklich weil "ein einmal
        empfangener Wert fuer immer stehen blieb und in jedem Takt als frische
        EMPFEHLUNG nach Loxone ging" - benutzt hat ihn dann nur
        abfahrt_faellig(). Die EMPFEHLUNG, die im Kommentar als Opfer steht,
        rechnete weiter mit einem Wert von vorgestern.

        UND SIE VERSTUMMT NICHT, SIE SAGT 0. Ein virtueller Eingang behaelt
        seinen letzten Wert: bliebe die Empfehlung bei veraltetem Preis leer,
        stuende in Loxone weiter die 1, und die Anlage lade weiter, weil
        niemand mehr widersprochen hat. Nur wenn die Funktion gar nicht
        eingerichtet ist, gibt es keine Aussage (None).
        """
        if cfg.get("ladeempf_quelle") == "haus":
            # Gruppe 41 (E8b): Endpreis jetzt aus haus/strompreis/aktuell - nur bei frischer Quelle
            # (Zaehler live binnen 120 s). Schweigt sie oder kommt '-', geht wie beim eigenen Thema
            # eine 0 hinaus, nicht der alte Stand (M6 - in Loxone bliebe sonst die letzte 1 stehen).
            if cfg.get("empf_grenze") == "":
                return None
            if not haus_frisch(self.haus, "strompreis", time.time()):
                melde_gebremst("empf_haus_still", "Ladeempfehlung: haus/strompreis schweigt (kein "
                               "Zaehlerwechsel binnen 120 s). Sie geht als 0 hinaus.", 3600)
                return 0
            wert = zahl(haus_wert(self.haus, "strompreis", "haus/strompreis/aktuell"), 3)
            if wert is None:
                melde_gebremst("empf_haus_keine_zahl", "Ladeempfehlung: haus/strompreis/aktuell traegt "
                               "keine Zahl. Sie geht als 0 hinaus.", 3600)
                return 0
            grenze = float(cfg["empf_grenze"])
            return 1 if ((wert < grenze) if cfg.get("empf_kleiner") else (wert > grenze)) else 0
        thema = str(cfg.get("empf_thema") or "")
        if not thema or cfg.get("empf_grenze") == "":
            return None
        roh = self.werte.get(thema)
        if roh is None:
            return None
        grenze_alter = ganz(cfg.get("empf_alter"), VORGABEN["empf_alter"])
        if grenze_alter > 0:
            if not self.empfangen.get(thema):
                melde_gebremst("empf_retained", f"Auf '{thema}' liegt nur ein behaltener (retained) Wert - "
                               f"er gilt seit 0.9.34 nicht als frisch (B3). Die Ladeempfehlung geht als 0 "
                               f"hinaus, bis ein Wert live kommt.", 3600)
                return 0
            seit = time.time() - self.empfangen.get(thema, 0.0)
            if seit > grenze_alter:
                melde_gebremst(
                    "empf_alt",
                    f"Der letzte Wert auf '{thema}' ist {int(seit)} s alt "
                    f"(Grenze {grenze_alter} s). Die Ladeempfehlung geht als 0 "
                    f"hinaus, nicht als der alte Stand.", 3600)
                return 0
        wert = zahl(roh, 3)
        if wert is None:
            # VERSTUMMT HEISST 0, NICHT NICHTS (M6, Durchgang 01.10.2026).
            # Bis 0.9.28 lieferte eine Quelle, die nach Entscheidung 5 "keine
            # Aussage" als "-" meldet (oder leer), hier None - gesendet wurde
            # nichts, und in Loxone blieb die letzte 1 stehen (gemessen,
            # skoda_agenten/mqtt/_agent/messung_2.txt). Der Kopf dieser
            # Funktion verspricht es seit 31.08.2026.
            melde_gebremst("empf_keine_zahl",
                           f"Auf '{thema}' kam keine Zahl ('{str(roh)[:20]}'). Die "
                           f"Ladeempfehlung geht als 0 hinaus, nicht als der alte Stand.", 3600)
            return 0
        grenze = float(cfg["empf_grenze"])
        return 1 if ((wert < grenze) if cfg.get("empf_kleiner") else (wert > grenze)) else 0


_HORCHER = Horcher()


# ---------------------------------------------------------------------------
# Gruppe 41 (0.9.34): Hausform im Dienst - Haus-Themen (Regeln/07 Nr. 15),
# Vorklimatisierung nach MG-Regeln, Ankunft, Ladekosten, Ladeempfehlung aus
# haus/strompreis, Meldungen an SignalBot. Bauvorschrift
# Pruefung-Durchgang-2026-09-29/wz_bild/GRUPPE41_BAUVORSCHRIFT.md, G4-G8 und 2.2.
# Die Entscheidungslogik steht in reinen Funktionen (Uhr als Argument); der
# Wartetakt des Dienstes ruft sie (g41_takt()). Vorlage: AudiConnect 0.9.30
# (dort aus MGiSmart 1.1.28 und Renault NG 2.1.20 abgeschrieben).
# ---------------------------------------------------------------------------
HAUS_FRIST = 120                 # Nr. 15: ein Wert gilt, solange der Zaehler der Quelle binnen 120 s live wechselt
VORKLIMA_VERSUCHE = 3            # 1 senden, 2 Abruf statt senden, 3 senden - hoechstens zwei "Klima ein"
VORKLIMA_ABSTAND = 120           # Sekunden zwischen zwei Versuchen
VORKLIMA_FAHRZEUG_FRISCH = 3600  # Aussentemperatur des Fahrzeugs gilt aus einem Abbild bis 60 min
AUSSEN_LOXONE_FRISCH = 1800      # G39 E-E4: Aussentemperatur aus Loxone gilt 30 min
ANKUNFT_ABSTAND = 1800           # hoechstens ein Abruf je 30 min wegen einer Ankunft
ANKUNFT_STAND_ALT = 300          # nur, wenn der Fahrzeugstand aelter als 5 min ist
ABFAHRT_THEMA_FRISCH = 300       # B4: das bisherige Thema gilt nur, wenn es binnen 300 s LIVE kam (wie Audi)
DATEI_AUSSEN = PDATA / "aussentemp.json"      # schreibt die Bruecke (sk_aussentemp_merken())
DATEI_VORKLIMA = PDATA / "vorklima.json"      # B2: Merker der Vorklimatisierung und der Ankunft
DATEI_LADEKOSTEN = PDATA / "ladekosten.json"  # Kosten und Preis der letzten Ladung je Fahrzeug
_BROKER_SENDEN = None            # Nahtstelle fuer Proben: Funktion (thema, nutzlast) -> bool
# Die drei neuen Fahrzeugthemen kommen nicht aus dem Abbild (loxone.json), sondern von hier.
_G41 = {"vorklima": {}, "ladung": {}}


def g41_wert(nummer, feld: str, f: dict):
    """Wert eines Fahrzeugthemas fuer MQTT: vorklima, ladung_kosten, ladung_preis aus _G41, sonst aus dem Abbild."""
    nr = str(nummer)
    if feld == "vorklima":
        return _G41["vorklima"].get(nr, 0)
    if feld in ("ladung_kosten", "ladung_preis"):
        e = _G41["ladung"].get(nr) or {}
        w = e.get(feld[len("ladung_"):])
        return -1 if w is None else w
    return f.get(feld)


def haus_quelle(thema: str) -> str:
    """'haus/abfahrt/in_min' -> 'abfahrt'; haus/tag/<n>/da gehoert zum Anbieter der Anwesenheit (BLE-Scanner)."""
    teile = str(thema).split("/")
    if len(teile) < 3 or teile[0] != "haus":
        return ""
    return "anwesenheit" if teile[1] == "tag" else teile[1]


def haus_merken(stand: dict, thema: str, wert: str, retained: bool, jetzt: float) -> None:
    """Eine Nachricht unter haus/ einarbeiten (rein bis auf stand).

    B3 (Gruppe 41): ein Wert wird angenommen, auch retained - er gilt aber erst, wenn
    der Zaehler seiner Quelle LIVE wechselt. Ein retained Zaehler zaehlt nie; ein live
    gesehener Zaehler mit neuem Wert setzt 'seit' (Form mg_haus_merken())."""
    q = haus_quelle(thema)
    if not q:
        return
    e = stand.setdefault(q, {"werte": {}, "zaehler": None, "seit": 0})
    if str(thema).endswith("/zaehler"):
        if not retained and str(wert) != str(e.get("zaehler")):
            e["zaehler"] = str(wert)
            e["seit"] = int(jetzt)
    else:
        e.setdefault("werte", {})[thema] = str(wert)


def haus_frisch(stand: dict, q: str, jetzt: float) -> bool:
    """Frisch: 0 <= jetzt - seit <= HAUS_FRIST, seit gesetzt und nicht in der Zukunft (Uhr zurueck -> nicht frisch)."""
    seit = int((stand.get(q) or {}).get("seit") or 0)
    return 0 < seit <= int(jetzt) and int(jetzt) - seit <= HAUS_FRIST


def haus_wert(stand: dict, q: str, thema: str):
    return ((stand.get(q) or {}).get("werte") or {}).get(thema)


def ankunft_themen(quelle) -> list:
    """'tag:<name>,person:<name>' -> Themen; dieselbe Pruefung wie die Oberflaeche (reserviert jemand, zaehler)."""
    q = str(quelle or "").strip()
    if not re.fullmatch(r"(tag|person):[A-Za-z0-9_-]{1,40}(,(tag|person):[A-Za-z0-9_-]{1,40}){0,3}", q):
        return []
    if re.search(r"(^|,)person:(jemand|zaehler)(,|$)", q):
        return []
    aus = []
    for teil in q.split(","):
        art, name = teil.split(":", 1)
        aus.append("haus/tag/%s/da" % name if art == "tag" else "haus/anwesenheit/%s" % name)
    return aus


def haus_themen(cfg: dict) -> list:
    """Die Haus-Themen, die der Dienst abonniert - dieselbe Bedingung wie sk_haus_quellen() in sk_lib.php."""
    t = []
    if cfg.get("abfahrt_ein") and cfg.get("haus_abfahrt_ein"):
        t += ["haus/abfahrt/in_min", "haus/abfahrt/zaehler"]
    anw = False
    if cfg.get("abfahrt_ein") and cfg.get("vorklima_anwesend_ein"):
        t.append("haus/anwesenheit/jemand")
        anw = True
    if cfg.get("ankunft_ein"):
        for x in ankunft_themen(cfg.get("ankunft_quelle")):
            t.append(x)
            anw = True
    if anw:
        t.append("haus/anwesenheit/zaehler")
    if cfg.get("haus_strompreis_ein") or (cfg.get("ladeempf_quelle") == "haus" and cfg.get("empf_grenze") != ""):
        t += ["haus/strompreis/" + x for x in ("vorschau", "ab", "raster", "aktuell", "zaehler")]
    return t


def haus_zustand(stand: dict, jetzt: float) -> dict:
    """Fuer zustand.json (Reiter Test): je Quelle frisch, Alter, seit - nie Werte."""
    aus = {}
    for q, e in (stand or {}).items():
        seit = int((e or {}).get("seit") or 0)
        aus[q] = {"frisch": 1 if haus_frisch(stand, q, jetzt) else 0, "seit": seit,
                  "alter": int(jetzt) - seit if seit else -1}
    return aus


# ---- G5: Vorklimatisierung nach MG-Regeln (B1, B2, B4, B5) ----
def vorklima_kennung(jetzt: float, in_min: int) -> int:
    """Kennung einer Abfahrt: Abfahrtszeit auf 5 min gerundet (wie PHP round, halbe nach oben)."""
    return int(math.floor((int(jetzt) + int(in_min) * 60) / 300.0 + 0.5) * 300)


def vorklima_neu(k: int) -> dict:
    return {"kennung": int(k), "versuche": 0, "letzter": 0, "erfolg": 0, "abgerufen": 0,
            "aufgegeben": 0, "mild": 0}


def vorklima_schritt(m: dict, in_min, jetzt: float, vorlauf: int, letztes_ok=None):
    """Ein Schritt (rein; Abschrift mg_vorklima_schritt()). Rueckgabe (aktion, neuer_merker),
    aktion nichts | senden | abruf | aufgeben | erledigt.
    - Ausloesen nur bei 1 <= in_min <= vorlauf (0 = ueberfaellig und -1 nie).
    - Eine Kennung, die hoechstens 5 min von der gemerkten abweicht, ist dieselbe Abfahrt.
    - Hoechstens VORKLIMA_VERSUCHE Versuche, Abstand >= VORKLIMA_ABSTAND: 1 senden, 2 Abruf
      (gesendet wird in diesem Schritt nicht), 3 senden; danach aufgeben. Hoechstens zwei "Klima ein".
    - B1: erledigt erst nach einem Erfolg (letztes_ok is True), nie vorher."""
    m = dict(m or {})
    jetzt = int(jetzt)
    if letztes_ok is True and "kennung" in m:
        m["erfolg"] = 1
    try:
        n = int(str(in_min).strip())
    except (TypeError, ValueError):
        return ("nichts", m)
    if n < 1 or n > max(1, int(vorlauf)):
        return ("nichts", m)
    k = vorklima_kennung(jetzt, n)
    if "kennung" not in m or abs(k - int(m["kennung"])) > 300:
        m = vorklima_neu(k)
    for x, v in vorklima_neu(k).items():
        m.setdefault(x, v)
    if m["erfolg"] or m["mild"]:
        return ("erledigt", m)
    if m["aufgegeben"]:
        return ("nichts", m)
    if int(m["versuche"]) >= VORKLIMA_VERSUCHE:
        m["aufgegeben"] = 1
        return ("aufgeben", m)
    if int(m["versuche"]) >= 1:
        if jetzt < int(m["letzter"]):
            m["letzter"] = jetzt          # Uhr zurueck: neu zaehlen, nicht senden
            return ("nichts", m)
        if jetzt - int(m["letzter"]) < VORKLIMA_ABSTAND:
            return ("nichts", m)
    m["versuche"] = int(m["versuche"]) + 1
    m["letzter"] = jetzt
    if m["versuche"] == 2 and not m["abgerufen"]:
        m["abgerufen"] = 1
        return ("abruf", m)
    return ("senden", m)


def vorklima_wert(m, jetzt: float) -> int:
    """Thema fahrzeug<n>/vorklima: 0 nichts/aus, 1 gesendet, 2 mild, 3 wartet auf Wiederholung,
    4 wartet auf Anwesenheit, -1 gescheitert (rein, wie mg_vorklima_wert())."""
    if not isinstance(m, dict) or "kennung" not in m:
        return 0
    if int(m["kennung"]) + 1800 < int(jetzt):
        return 0
    if m.get("aufgegeben"):
        return -1
    if m.get("erfolg"):
        return 1
    if m.get("mild"):
        return 2
    if m.get("warten_anwesend"):
        return 4
    if m.get("sperre"):
        return 5 if m.get("sperre") == "akku" else 6
    if m.get("versuche"):
        return 3
    return 0


def vorklima_wetter(cfg: dict, aussen_lox, alter_lox, aussen_fz, alter_fz) -> str:
    """klimatisieren | mild | ohne_aussage (rein). Zuerst Loxone (<= AUSSEN_LOXONE_FRISCH s), sonst das
    Fahrzeug (Abbild <= VORKLIMA_FAHRZEUG_FRISCH s), sonst ohne_aussage - dann wird klimatisiert
    (nie "nicht klimatisiert" ohne Aussage). Haken aus -> klimatisieren."""
    if not cfg.get("vorklima_wetter_ein"):
        return "klimatisieren"
    wert = None
    for w, a, grenze in ((aussen_lox, alter_lox, AUSSEN_LOXONE_FRISCH),
                         (aussen_fz, alter_fz, VORKLIMA_FAHRZEUG_FRISCH)):
        z, al = zahl(w, 1), zahl(a)
        if z is not None and z > -99 and al is not None and 0 <= al <= grenze:
            wert = z
            break
    if wert is None:
        return "ohne_aussage"
    kalt = zahl(cfg.get("vorklima_kalt_unter"), 1)
    heiss = zahl(cfg.get("vorklima_heiss_ueber"), 1)
    kalt = 5.0 if kalt is None else kalt
    heiss = 25.0 if heiss is None else heiss
    return "mild" if kalt <= wert <= heiss else "klimatisieren"


def aussentemp_lesen(jetzt: float):
    """Die Aussentemperatur aus Loxone (Bruecke): (wert, alter_s) oder (None, -1)."""
    d = json_lesen(DATEI_AUSSEN)
    w, t = zahl(d.get("wert"), 1), zahl(d.get("t"))
    if w is None or t is None or t > jetzt:
        return (None, -1)
    return (w, int(jetzt - t))


def vorklima_minuten(horcher, cfg: dict, jetzt: float):
    """(in_min oder None, Herkunft). Haus-Thema bei frischer Quelle; sonst das bisherige freie Thema als
    Rueckfall (E6, entfaellt mit der naechsten Fassung) - B3/B4: nur ein LIVE empfangener Wert, hoechstens
    ABFAHRT_THEMA_FRISCH s alt (ein retained Wert gilt nie als frisch)."""
    if cfg.get("haus_abfahrt_ein") and haus_frisch(horcher.haus, "abfahrt", jetzt):
        v = str(haus_wert(horcher.haus, "abfahrt", "haus/abfahrt/in_min") or "").strip()
        try:
            return (int(float(v)), "haus")
        except ValueError:
            return (-1, "haus")            # '-' oder leer: keine Abfahrt bekannt
    thema = str(cfg.get("abfahrt_thema") or "")
    if not thema:
        return (None, "aus")
    roh = horcher.werte.get(thema)
    seit = jetzt - float(horcher.empfangen.get(thema, 0.0) or 0.0)
    if roh is None or seit < 0 or seit > ABFAHRT_THEMA_FRISCH:
        return (None, "still")
    z = zahl(roh)
    return (None, "thema") if z is None else (int(z), "thema")


def vorklima_takt(horcher, cfg: dict, merker: dict, stand: dict, jetzt: float):
    """Ein Schritt im Wartetakt. Rueckgabe: Auftrag fuer befehl_ausfuehren() oder None."""
    if not cfg.get("abfahrt_ein"):
        return None
    nr = str(max(1, ganz(cfg.get("abfahrt_fahrzeug"), 1)))
    vk = merker.setdefault("vorklima", {})
    m = dict(vk.get(nr) or {})
    in_min, herkunft = vorklima_minuten(horcher, cfg, jetzt)
    if in_min is None:
        if herkunft == "still" and cfg.get("haus_abfahrt_ein"):
            melde_gebremst("abfahrt_still",
                           "Vorklimatisierung: es kommt keine frische Abfahrtszeit an (haus/abfahrt schweigt "
                           "und das bisherige Thema ist still).", 3600)
        return None
    vorlauf = ganz(cfg.get("abfahrt_vorlauf"), 20)
    if not 1 <= in_min <= vorlauf:
        aktion, m = vorklima_schritt(m, in_min, jetzt, vorlauf, None)
        vk[nr] = m
        return None
    if not cfg.get("steuerung_ein"):
        melde_gebremst("vorklima_steuerung", "Vorklimatisierung: die Abfahrt liegt im Vorlauf, aber "
                       "'Schreibende Befehle zulassen' ist aus - es wird nichts gesendet.", 3600)
        return None
    # B5: das eingestellte Fahrzeug, nie still ein anderes. Fehlt es im Konto, kein Befehl.
    fz = stand.get("fahrzeuge") or {}
    if fz and nr not in fz:
        melde_gebremst("vorklima_fz_%s" % nr, "Vorklimatisierung: Fahrzeug %s gibt es im Konto nicht "
                       "(Reiter MQTT, 'Fahrzeug fuer die Vorklimatisierung') - es wird nichts gesendet." % nr, 3600)
        return None
    k = vorklima_kennung(jetzt, in_min)
    if "kennung" not in m or abs(k - int(m["kennung"])) > 300:
        m = vorklima_neu(k)
    # E7a: live 0 an haus/anwesenheit/jemand -> warten (kein Versuch verbraucht).
    if (cfg.get("vorklima_anwesend_ein") and haus_frisch(horcher.haus, "anwesenheit", jetzt)
            and str(haus_wert(horcher.haus, "anwesenheit", "haus/anwesenheit/jemand")).strip() == "0"
            and not m.get("erfolg") and not m.get("mild") and not m.get("aufgegeben")):
        if not m.get("warten_anwesend"):
            _LOG.info("Vorklimatisierung Fahrzeug %s: niemand zu Hause - sie wartet.", nr)
        m["warten_anwesend"] = 1
        vk[nr] = m
        return None
    m.pop("warten_anwesend", None)
    # 0.9.36 (Form MGiSmart 1.1.31): Mindest-Akku und "nur mit Kabel". Kein Versuch wird verbraucht, unbekannt sperrt nie.
    sperre = "" if (m.get("versuche") or m.get("erfolg") or m.get("mild")) else vorklima_sperre(cfg, fz.get(nr) or {})
    if sperre:
        if m.get("sperre") != sperre:
            _LOG.info("Vorklimatisierung Fahrzeug %s: ausgesetzt (%s).", nr,
                      "Akku unter der Grenze" if sperre == "akku" else "Kabel steckt nicht")
        m["sperre"] = sperre
        vk[nr] = m
        return None
    m.pop("sperre", None)
    aktion, m = vorklima_schritt(m, in_min, jetzt, vorlauf, None)
    if aktion in ("senden", "abruf") and int(m.get("versuche", 0)) == 1 and not m.get("wetter"):
        m["wetter"] = 1
        aw, al = aussentemp_lesen(jetzt)
        f = fz.get(nr) or {}
        fz_alter = int(jetzt - ganz(f.get("ts"), 0)) if ganz(f.get("ts"), 0) > 0 else -1
        w = vorklima_wetter(cfg, aw, al, f.get("aussentemperatur"), fz_alter)
        if w == "mild":
            lox = aw is not None and 0 <= al <= AUSSEN_LOXONE_FRISCH
            m.update({"mild": 1, "versuche": 0, "letzter": 0})
            vk[nr] = m
            _LOG.info("Vorklimatisierung Fahrzeug %s: mild (%s Grad, Quelle %s) - keine Klimatisierung.",
                      nr, aw if lox else f.get("aussentemperatur"), "Loxone" if lox else "Fahrzeug")
            return None
    vk[nr] = m
    if aktion == "senden":
        _LOG.info("Vorklimatisierung Fahrzeug %s: Abfahrt in %s min (Quelle %s), Versuch %s, Zieltemperatur %s Grad.",
                  nr, in_min, herkunft, m["versuche"], cfg.get("abfahrt_temp"))
        return {"aktion": "klima_start", "fahrzeug": nr, "temp": cfg.get("abfahrt_temp"), "anlass": "vorklima"}
    if aktion == "abruf":
        _LOG.info("Vorklimatisierung Fahrzeug %s: Versuch 2 ist ein Abruf (laeuft die Klimatisierung schon?).", nr)
        return {"aktion": "abruf", "anlass": "vorklima"}
    if aktion == "aufgeben":
        text = "Skoda Connect: die Vorklimatisierung fuer Fahrzeug %s ist gescheitert (zwei Versuche)." % nr
        melde_gebremst("vorklima_%s" % m.get("kennung"), text, 86400)
        ansage_vormerken("vorklima", nr, {"text": text})
        ansage_melden("vorklima", nr, True, cfg, {})
    return None


def vorklima_ergebnis(merker: dict, auftrag: dict, ok) -> None:
    """B1: der Merker gilt als erledigt erst nach ok 1 von befehl_ausfuehren()."""
    if auftrag.get("aktion") != "klima_start":
        return
    m = (merker.get("vorklima") or {}).get(str(auftrag.get("fahrzeug")))
    if isinstance(m, dict) and ok == 1:
        m["erfolg"] = 1


def vorklima_nach_abruf(merker: dict, cfg: dict, fahrzeuge: dict) -> None:
    """Ein Abruf, der 'Klimatisierung laeuft' zeigt, erledigt die laufende Abfahrt."""
    nr = str(max(1, ganz(cfg.get("abfahrt_fahrzeug"), 1)))
    m = (merker.get("vorklima") or {}).get(nr)
    f = fahrzeuge.get(nr) or {}
    if isinstance(m, dict) and m.get("versuche") and not m.get("erfolg") and f.get("klima_an") == 1:
        m["erfolg"] = 1
        _LOG.info("Vorklimatisierung Fahrzeug %s: der Abruf zeigt, die Klimatisierung laeuft.", nr)


def vorklima_melden(cfg: dict, merker: dict, jetzt: float) -> None:
    """fahrzeug<n>/vorklima bei jedem Wechsel sofort senden (nicht erst mit dem naechsten Abruf)."""
    nr = str(max(1, ganz(cfg.get("abfahrt_fahrzeug"), 1)))
    w = vorklima_wert((merker.get("vorklima") or {}).get(nr), jetzt) if cfg.get("abfahrt_ein") else 0
    alt = dict(_G41["vorklima"])
    _G41["vorklima"] = {nr: w}
    if cfg.get("mqtt_ein") and alt.get(nr, 0) != w:
        mqtt_senden({"fahrzeug%s/vorklima" % nr: w}, thema_saeubern(cfg.get("mqtt_topic")), 0)


def vorklima_merker_lesen() -> dict:
    """B2: der Merker liegt in einer Datei und uebersteht Neustart und Update (preupgrade.sh rettet data/)."""
    d = json_lesen(DATEI_VORKLIMA)
    return d if isinstance(d, dict) else {}


# ---- G4/E7b: Abruf bei Ankunft ----
def ankunft_flanke(alt, wert, frisch: bool) -> dict:
    """Live-Flanke 0 -> 1 zaehlen (rein, wie mg_ankunft_flanke())."""
    wert = "" if wert is None else str(wert).strip()
    if not isinstance(alt, dict) or "wert" not in alt:
        return {"wert": wert, "frisch": bool(frisch), "nr": 0}
    nr = int(alt.get("nr") or 0)
    if alt.get("frisch") and frisch and str(alt.get("wert")) == "0" and wert == "1":
        nr += 1
    return {"wert": wert, "frisch": bool(frisch), "nr": nr}


def ankunft_entscheiden(flanke_nr, ausgefuehrt, letzte_abfrage, jetzt, stand_alter):
    """(aktion, neue_ausgefuehrt) mit aktion nichts | abfragen | gedrosselt | frisch (rein, wie
    mg_ankunft_entscheiden(); Alter in Sekunden). Jede Flanke genau einmal."""
    if int(flanke_nr) <= int(ausgefuehrt):
        return ("nichts", int(ausgefuehrt))
    neu = int(flanke_nr)
    if int(letzte_abfrage) > 0 and int(jetzt) >= int(letzte_abfrage) \
            and int(jetzt) - int(letzte_abfrage) < ANKUNFT_ABSTAND:
        return ("gedrosselt", neu)
    if stand_alter is not None and 0 <= int(stand_alter) <= ANKUNFT_STAND_ALT:
        return ("frisch", neu)
    return ("abfragen", neu)


def ankunft_takt(horcher, cfg: dict, merker: dict, stand: dict, jetzt: float) -> bool:
    """True, wenn wegen einer Ankunft abgefragt werden soll. Der Sofortabruf ist kontoweit (ein Durchgang
    fuer alle Fahrzeuge) - deshalb eine Quelle je Konto, wie bei Audi."""
    if not cfg.get("ankunft_ein"):
        return False
    a = merker.setdefault("ankunft", {})
    fl = a.setdefault("flanken", {})
    frisch = haus_frisch(horcher.haus, "anwesenheit", jetzt)
    soll = False
    stand_alter = int(jetzt - ganz(stand.get("ts"), 0)) if ganz(stand.get("ts"), 0) > 0 else None
    for t in ankunft_themen(cfg.get("ankunft_quelle")):
        fl[t] = ankunft_flanke(fl.get(t), haus_wert(horcher.haus, "anwesenheit", t), frisch)
        aktion, neu = ankunft_entscheiden(fl[t]["nr"], int((a.get("ausgefuehrt") or {}).get(t, 0)),
                                          int(a.get("letzte") or 0), jetzt, stand_alter)
        if aktion != "nichts":
            a.setdefault("ausgefuehrt", {})[t] = neu
            _LOG.info("Ankunft (%s): %s.", t, {"abfragen": "Abruf", "gedrosselt": "kein Abruf - der letzte "
                      "liegt keine 30 Minuten zurueck", "frisch": "kein Abruf - der Stand ist juenger als "
                      "5 Minuten"}[aktion])
        if aktion == "abfragen":
            soll = True
    if soll:
        a["letzte"] = int(jetzt)
    return soll


# --- LADEKOSTEN-KERN G41 (wortgleich in audi.py, skoda.py, vw.py) ---
LADUNG_TAKT_S = 60          # eine Probe je Minute; die erste steht fuer 60 s
LADUNG_LUECKE_S = 120       # ein groesserer Abstand ist eine Luecke ohne Energie
LADUNG_ABDECKUNG = 0.9      # fehlt der Preis fuer mehr als 10 % der Energie: Kosten -1, nie geschaetzt


def _ladung_zahl(w):
    if w is None or isinstance(w, bool):
        return None
    try:
        return float(str(w).strip().replace(",", "."))
    except (TypeError, ValueError):
        return None


def preis_zum_zeitpunkt(vorschau, ab, raster, aktuell, frisch, t):
    """Endpreis in ct/kWh zum Zeitpunkt t (rein, wie mg_preis_zum_zeitpunkt()): vorschau[(t - ab) // raster]
    bei Raster 900/3600 und ab im Raster; sonst aktuell, aber nur bei frischer Quelle; sonst None."""
    import re
    v = vorschau.strip() if isinstance(vorschau, str) else ""
    if v and len(v) <= 4096 and re.fullmatch(r"-?\d{1,4}(\.\d{1,3})?(;-?\d{1,4}(\.\d{1,3})?)*", v):
        a, r = _ladung_zahl(ab), _ladung_zahl(raster)
        if a is not None and r is not None and int(r) in (900, 3600) and int(a) > 0 \
                and int(a) % int(r) == 0 and int(t) >= int(a):
            liste = v.split(";")
            i = (int(t) - int(a)) // int(r)
            if i < len(liste):
                return float(liste[i])
    if frisch:
        return _ladung_zahl(aktuell)
    return None


def ladung_kosten(proben, kwh_gemeldet=None):
    """Kosten einer Ladung aus Minutenproben [t, kw, preis] (rein).

    Jede Probe steht fuer die Zeit seit der vorigen (die erste fuer LADUNG_TAKT_S); ein Abstand ueber
    LADUNG_LUECKE_S ist eine Luecke. Gewicht = gemeldete Ladeleistung x Dauer; meldet keine Probe eine
    Leistung, wird nach Dauer verteilt (Renault 2.1.20, Abweichung 4b). Energie = kwh_gemeldet (Akkustand-
    Differenz x Kapazitaet), sonst die Summe der Leistungsgewichte. Abdeckung = Anteil des Gewichts mit
    Preis; unter LADUNG_ABDECKUNG Kosten und Preis -1 (nie geschaetzt).
    Rueckgabe (kwh, kosten_eur, preis_ct, abdeckung, grund)."""
    p = {}
    for x in proben or []:
        try:
            t = int(x[0])
        except (TypeError, ValueError, IndexError):
            continue
        p.setdefault(t, x)
    mit_kw = any((_ladung_zahl(x[1]) or 0) > 0 for x in p.values() if len(x) > 1)
    gesamt = mit = cent = 0.0
    vorher = None
    for t in sorted(p):
        x = p[t]
        dt = LADUNG_TAKT_S if vorher is None else t - vorher
        vorher = t
        if dt <= 0 or dt > LADUNG_LUECKE_S:
            continue
        kw = _ladung_zahl(x[1]) if len(x) > 1 else None
        if mit_kw and (kw is None or kw <= 0):
            continue
        g = (kw if mit_kw else 1.0) * dt / 3600.0
        gesamt += g
        pr = _ladung_zahl(x[2]) if len(x) > 2 else None
        if pr is not None:
            mit += g
            cent += pr * g
    kwh = _ladung_zahl(kwh_gemeldet)
    if kwh is None or kwh <= 0:
        kwh = gesamt if mit_kw else None
    if gesamt <= 0 or kwh is None or kwh <= 0:
        return (-1, -1, -1, 0, "leistung_fehlt")
    abd = mit / gesamt
    if abd < LADUNG_ABDECKUNG:
        return (round(kwh, 3), -1, -1, round(abd, 3), "preis_fehlt")
    preis = cent / mit
    return (round(kwh, 3), round(kwh * preis / 100.0, 2), round(preis, 1), round(abd, 3), "ok")


# Offene Mitschrift ueber einen Neustart retten (Zusatz VW 0.9.33, Hausherr 29.10.; danach wortgleich in
# audi.py und skoda.py zurueckzutragen). Datei je Linie, Inhalt {"fassung": 1, "t": <unix>, "offen":
# {<schluessel>: {..., "start": <unix>, "proben": [[t, kw, preis], ...]}}} - der Schluessel ist die
# Fahrzeugnummer der Linie, der Eintrag gehoert der Linie (nur start und proben prueft der Kern).
LADUNG_MITSCHRIFT_ALTER = 43200   # eine Mitschrift, deren letzte Probe aelter als 12 h ist, wird verworfen


def ladung_mitschrift_speichern(pfad, offen, jetzt) -> bool:
    """Die offenen Mitschriften atomar schreiben (Nebendatei, 0600, os.replace). False bei Fehler."""
    import json as _json
    import os as _os
    tmp = "%s.tmp.%d" % (pfad, _os.getpid())
    try:
        text = _json.dumps({"fassung": 1, "t": int(jetzt), "offen": offen}, ensure_ascii=False, sort_keys=True)
        fd = _os.open(tmp, _os.O_WRONLY | _os.O_CREAT | _os.O_TRUNC, 0o600)
        with _os.fdopen(fd, "w", encoding="utf-8") as h:
            h.write(text)
            h.flush()
            _os.fsync(h.fileno())
        _os.replace(tmp, str(pfad))
        return True
    except (OSError, TypeError, ValueError):
        try:
            _os.unlink(tmp)     # nur die eigene Nebendatei
        except OSError:
            pass
        return False


def ladung_mitschrift_laden(pfad, jetzt):
    """(offen, lage) mit lage keine | ok | teils_verworfen | beschaedigt. Verworfen wird ein Eintrag ohne
    gueltigen Beginn, mit Proben in der Zukunft (> 300 s, Uhr zurueck) oder dessen letzte Zeit aelter als
    LADUNG_MITSCHRIFT_ALTER ist; eine unlesbare Datei gilt als leer (beschaedigt - der Aufrufer meldet es)."""
    import json as _json
    import os as _os
    if not _os.path.exists(str(pfad)):
        return ({}, "keine")
    try:
        with open(str(pfad), encoding="utf-8") as h:
            d = _json.loads(h.read())
        roh = d["offen"]
        if not isinstance(roh, dict) or d.get("fassung") != 1:
            raise ValueError
    except (OSError, ValueError, KeyError, TypeError):
        return ({}, "beschaedigt")
    offen, weg = {}, 0
    for k, e in roh.items():
        try:
            start = int(e["start"])
            proben = [p for p in e.get("proben") or [] if isinstance(p, list) and len(p) >= 3]
            zuletzt = max([start] + [int(p[0]) for p in proben])
        except (TypeError, ValueError, KeyError, AttributeError):
            weg += 1
            continue
        if start <= 0 or zuletzt > int(jetzt) + 300 or int(jetzt) - zuletzt > LADUNG_MITSCHRIFT_ALTER:
            weg += 1
            continue
        e = dict(e)
        e["proben"] = proben[-2000:]
        offen[str(k)] = e
    return (offen, "teils_verworfen" if weg else "ok")
# --- ENDE LADEKOSTEN-KERN ---


# ---- G6-Zusatz (Ruecktragen aus VolkswagenID 0.9.33, 29.10.2026): die offene Ladung (_LADEN_OFFEN, mit
# Beginn, Ladestand, hoechster Leistung, Ort und den Minutenproben) steht in einer eigenen Datei und uebersteht
# einen Neustart des Dienstes. Bis dahin lag sie nur im Speicher: ein Neustart mitten in der Ladung verlor die
# ganze Zeile des Ladeprotokolls. Aufrufe: ladung_mitschrift_holen() beim Dienststart, ladung_buchen() bei Beginn
# und Aenderung, ladung_probe() je Minute, ladung_buchen() beim Ende (Eintrag entnommen). Schreiben und Lesen macht
# der Kern (ladung_mitschrift_speichern/_laden); er prueft "start" und "proben", der Rest gehoert der Linie.
DATEI_MITSCHRIFT = PDATA / "ladung_mitschrift.json"   # offene Ladungen - ueberstehen einen Neustart


def ladung_mitschrift_sichern(jetzt: float) -> None:
    """Die offenen Ladungen in DATEI_MITSCHRIFT (Kern: atomar, 0600)."""
    if not ladung_mitschrift_speichern(DATEI_MITSCHRIFT, _LADEN_OFFEN, jetzt):
        melde_gebremst("mitschrift_schreiben", "Ladekosten: die offene Mitschrift liess sich nicht speichern - "
                       "ein Neustart waehrend der Ladung verliert sie.", 3600)


def ladung_mitschrift_holen(jetzt: float) -> None:
    """Beim Dienststart: offene Ladungen zurueckholen (Kern); beschaedigt oder zu alt -> verworfen, gemeldet."""
    offen, lage = ladung_mitschrift_laden(DATEI_MITSCHRIFT, jetzt)
    _LADEN_OFFEN.clear()
    _LADEN_OFFEN.update(offen)
    if lage == "beschaedigt":
        melde_gebremst("mitschrift_kaputt", "Ladekosten: die gespeicherte Mitschrift ist beschaedigt und wird "
                       "verworfen - eine laufende Ladung bekommt keine Kosten (-1).", 3600)
    elif lage == "teils_verworfen":
        _LOG.info("Ladekosten: eine gespeicherte Mitschrift war aelter als 12 h oder ungueltig und wurde verworfen.")
    elif offen:
        _LOG.info("Ladekosten: %d offene Ladung(en) nach dem Neustart uebernommen.", len(offen))


def ladung_probe(horcher, cfg: dict, jetzt: float) -> None:
    """Je Minute einer Ladung zu Hause eine Probe [t, kW, Preis] in die offene Ladung (und in die Datei)."""
    if not cfg.get("haus_strompreis_ein"):
        return
    h = horcher.haus
    frisch = haus_frisch(h, "strompreis", jetzt)
    neu = False
    for offen in _LADEN_OFFEN.values():
        if offen.get("haus") != 1:
            continue
        l = offen.setdefault("proben", [])
        if l and int(jetzt) - int(l[-1][0]) < LADUNG_TAKT_S - 5:
            continue
        preis = preis_zum_zeitpunkt(haus_wert(h, "strompreis", "haus/strompreis/vorschau"),
                                    haus_wert(h, "strompreis", "haus/strompreis/ab"),
                                    haus_wert(h, "strompreis", "haus/strompreis/raster"),
                                    haus_wert(h, "strompreis", "haus/strompreis/aktuell"), frisch, jetzt)
        l.append([int(jetzt), offen.get("kw_jetzt"), preis])
        del l[:-2000]
        neu = True
    if neu:
        ladung_mitschrift_sichern(jetzt)


def ladung_kosten_abschliessen(nummer: str, offen: dict):
    """Beim Ladeende (ladung_buchen()): (kosten, preis) fuer CSV und Themen; -1 ohne Aussage, nie geschaetzt.
    Skoda meldet keine Akkukapazitaet - die Energie ist die Summe aus gemeldeter Ladeleistung x Zeit."""
    lh = offen.get("haus", -2)
    if lh == 1:
        kwh, kosten, preis, _abd, grund = ladung_kosten(offen.get("proben") or [], None)
    else:
        kwh, kosten, preis = -1, -1, -1
        grund = {0: "unterwegs", -1: "heimzone_fehlt"}.get(lh, "aus")
    _G41["ladung"][str(nummer)] = {"kosten": kosten, "preis": preis}
    json_schreiben(DATEI_LADEKOSTEN, _G41["ladung"], rechte=0o600)
    if lh in (0, 1, -1):
        _LOG.info("Fahrzeug %s: Ladekosten %s EUR, Preis %s ct/kWh, %s kWh (%s).", nummer, kosten, preis, kwh, grund)
    return (kosten, preis)


# ---- G8: Meldungen an SignalBot (E9, wie Renault X4) ----
def signal_nutzlast(text: str, dringend: int = 0) -> str:
    """JSON {"text", "dringend"} fuer signalbot/befehl/plugin/<ordner> (rein), hoechstens 4000 Byte."""
    t = str(text or "").replace("\r", " ")
    while True:
        s = json.dumps({"text": t, "dringend": 1 if dringend else 0}, ensure_ascii=False)
        if len(s.encode("utf-8")) <= 4000 or len(t) <= 1:
            return s
        t = t[:max(1, len(t) - max(1, len(s.encode("utf-8")) - 4000) - 2)] + "…"


def signal_thema(praefix, ordner) -> str:
    """'<praefix>/befehl/plugin/<ordner>' oder '' (ungueltig)."""
    p, o = str(praefix or ""), str(ordner or "")
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,40}", p) or not re.fullmatch(r"[a-z0-9_]{1,40}", o):
        return ""
    return "%s/befehl/plugin/%s" % (p, o)


def broker_senden(thema: str, nutzlast: str) -> bool:
    """Kurze Sitzung direkt am Broker (Regeln/07 Nr. 15 Technik), qos 0, NIE retained."""
    if _BROKER_SENDEN is not None:
        return bool(_BROKER_SENDEN(thema, nutzlast))
    try:
        import paho.mqtt.publish as pub
    except ImportError:
        melde_gebremst("signal_paho", "SignalBot-Meldung nicht gesendet: paho-mqtt fehlt.", 86400)
        return False
    z = mqtt_zustand()
    auth = {"username": z["brokeruser"], "password": z["brokerpass"] or None} if z["brokeruser"] else None
    try:
        pub.single(thema, nutzlast, qos=0, retain=False, hostname=z["broker"] or "127.0.0.1",
                   port=ganz(z["brokerport"], 1883) or 1883, auth=auth,
                   client_id="skodaconnect-signal-%d" % os.getpid())
        return True
    except Exception as err:  # noqa: BLE001
        melde_gebremst("signal_senden", "SignalBot-Meldung nicht gesendet: %s" % type(err).__name__, 3600)
        return False


SIGNAL_TEXTE = {
    "laden_fertig": "%s: Die Ladung ist beendet.",
    "laden_abbruch": "%s: Die Ladung wurde unter der Ladegrenze oder mit einer Stoerung beendet.",
    "offen": "%s steht offen oder unverriegelt.",
    "ausfall": "Skoda Connect: seit drei Abrufen keine Daten mehr.",
}


def signal_an(anlass: str, cfg: dict) -> bool:
    return bool(cfg.get("signal_ein")) and str(cfg.get("signal_" + anlass)).strip() == "1"


def signal_senden(cfg: dict, anlass: str, nr, text: str, seit: int = 0):
    """Ein Ereignis an SignalBot (ab Werk aus, je Ereignis abwaehlbar). Seit 0.9.54 (Entscheidung des Hausherrn 24.11.2026,
    F1 "Abloesen") ueber das gemeinsame Modul meldung.php in der Bruecke sk_ansage.php: Thema haus/meldung/<ordner>,
    Sperre 60 min je Anlass und Fahrzeug, Bremse 10 je Stunde, Quittung - alles im Modul.
    Rueckgabe: angenommen oder nicht, None ohne Antwort der Bruecke."""
    if not signal_an(anlass, cfg):
        return False
    auftrag = {"meldung": str(text or ""), "anlass": anlass, "nr": ganz(nr, 0)}
    if seit:
        auftrag["seit"] = seit
    try:
        e = subprocess.run(["php", str(SKRIPT_ANSAGE), PNAME],
                           input=json.dumps(auftrag, ensure_ascii=False).encode("utf-8"),
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=ANSAGE_FRIST_S, check=False)
    except (OSError, subprocess.SubprocessError) as err:
        melde_gebremst("signal_ruf", "SignalBot-Meldung %s (Fahrzeug %s): die Bruecke sk_ansage.php war nicht aufrufbar (%s)."
                       % (anlass, nr, type(err).__name__), 3600)
        return None
    zeilen = e.stdout.decode("ascii", "replace").strip().splitlines()
    roh = zeilen[-1] if zeilen else ""
    _LOG.info("SignalBot-Meldung %s (Fahrzeug %s): rc=%d %s", anlass, nr, e.returncode,
              "".join(c if (c.isascii() and c.isalnum()) or c in "_.:,|/-=; " else " " for c in roh)[:120])
    return "LAGE=angenommen" in roh if e.returncode in (0, 2) else None


# ---- G8-Zusatz (Ruecktragen aus VolkswagenID 0.9.33): Testmeldung an SignalBot (Reiter MQTT unter "Meldungen
# an SignalBot", skoda.py --signal-test). signal_test_thema(), signal_test_auswerten() und signal_test() wie VW;
# brauchen nur config(), broker_anmeldung() bzw. die Nahtstelle _SIGNAL_TEST_SITZUNG.
SIGNAL_TEST_TEXT = "Testmeldung von Skoda Connect (LoxBerry): der Meldeweg an SignalBot funktioniert."
SIGNAL_TEST_WARTEN = 5           # Sekunden, die --signal-test auf die Quittung der SignalBot-Bruecke wartet
_SIGNAL_TEST_SITZUNG = None      # Nahtstelle fuer Proben: Funktion (thema, text, warten) -> Quittungstext oder None


# ---------------------------------------------------------------------------
# Sammelthemen haus/fahrzeug/<name>/... (0.9.36; Regeln/07, Vorbild MGiSmart 1.1.31)
#
# soc, reichweite_km, kabel, laedt, zuhause: retained, ohne Aussage "-" (nie 0, nie leer; Entscheidung Nr. 5).
# zaehler: 0...999 je Minute, NIE retained. Eine kurze Sitzung direkt am Broker mit qos 1, nicht ueber den
# UDP-Eingang (Regeln/07 "Technik"); unabhaengig vom Haken mqtt_ein und vom eigenen Praefix. Zustaende bei einer
# Aenderung und alle 30 Minuten voll, der Zaehler aus dem Wartetakt, also auch zwischen zwei Abrufen.
# Kein Standort, keine VIN. Ein Stand, der aelter als HAUS_FZ_ALT_S ist, ist keine Aussage mehr: "-".
# Abraeumen mit Nachlesen: Haken aus, geaenderter Name, Fahrzeug nicht mehr im Konto, Deinstallation.
# ---------------------------------------------------------------------------
DATEI_HAUS_FZ = PDATA / "haus_fahrzeug.json"
DATEI_KABEL = PDATA / "kabel.json"
HAUS_FZ_FELDER = ("soc", "reichweite_km", "kabel", "laedt", "zuhause")
HAUS_FZ_TAKT_S = 55            # der Wartetakt ruft alle 10 s; so entsteht ein Minutentakt
HAUS_FZ_VOLL_S = 1800
HAUS_FZ_ALT_S = 21600          # 6 h ohne gelungenen Abruf: keine Aussage mehr
KABEL_FRISCH_S = 43200         # die Warnung braucht einen Fahrzeugstand bis 12 h (wie MGiSmart)
DATEI_HAUS_FZ_FREMD = PDATA / "haus_fahrzeug_fremd.json"
HAUS_FZ_LAUSCH_S = 62          # so lange hoert die Pruefung auf fremde Zaehler: jede Linie sendet ihn einmal je Minute
HAUS_FZ_LAUSCH_ABSTAND_S = 3600
_HAUS_FZ_SITZUNG = None        # Nahtstelle fuer Proben: Funktion (nachrichten, lesen, warten, gesehen) -> (ok, behalten)
_HAUS_FZ = {"zaehler": -1, "letzt": 0.0, "lausch": 0.0, "eigene": {}}


def haus_fz_name(name, nr) -> str:
    """<name> nach der gemeinsamen Namensregel (Regeln/07 Nr. 15, Entscheidung des Hausherrn 22.11.2026), wie
    ew_haus_name() (Ecowitt-Weiche), hausName() (Zigbee2MqttNG) und klima_name() (BLE-Scanner NG): klein, ae/oe/ue/ss,
    jede Folge anderer Zeichen ausser a-z, 0-9, _ und - wird ein _, _ am Rand faellt weg, hoechstens 40 Zeichen
    (danach rechts kein _);
    reserviert: zaehler, anbieter. Sonst sk<n>. Rein. Bis 0.9.51: haus_fz_name_alt()."""
    s = str(name or "")
    for a, b in (("\u00c4", "ae"), ("\u00d6", "oe"), ("\u00dc", "ue"), ("\u00e4", "ae"), ("\u00f6", "oe"),
                 ("\u00fc", "ue"), ("\u00df", "ss")):
        s = s.replace(a, b)
    s = re.sub(r"[^a-z0-9_-]+", "_", s.lower()).strip("_")[:40].rstrip("_")
    if s == "" or s in ("zaehler", "anbieter"):
        return "sk%s" % nr
    return s


def haus_fz_name_alt(name, nr) -> str:
    """Der <name> nach der Regel bis 0.9.51 (jedes Zeichen einzeln zu _, am Rand nichts entfernt) - nur fuer
    haus_fz_altstaemme(), um nach dem Update die Themen unter dem alten Namen einmal abzuraeumen. Rein."""
    s = str(name or "")
    for a, b in (("\u00c4", "ae"), ("\u00d6", "oe"), ("\u00dc", "ue"), ("\u00e4", "ae"), ("\u00f6", "oe"),
                 ("\u00fc", "ue"), ("\u00df", "ss")):
        s = s.replace(a, b)
    s = "".join(c if ("a" <= c <= "z" or "0" <= c <= "9" or c in "_-") else "_" for c in s.lower())[:40]
    if s.strip("_") == "" or s in ("zaehler", "anbieter"):
        return "sk%s" % nr
    return s


def haus_fz_altstaemme(fahrzeuge: dict, alt: dict, aktuell: list, fremd) -> list:
    """22.11.2026 (gemeinsame Namensregel): die Staemme, unter denen dieses Plugin bis 0.9.51 ein Fahrzeug gemeldet
    haben kann, das noch keinen Merkereintrag hat (der Merker liegt im Datenordner und faellt beim Update weg) -
    nur, wenn der alte Name anders lautet, kein aktueller Stamm und nicht fremd ist. Rein."""
    namen: dict = {}
    for nr in sorted(fahrzeuge, key=lambda n: ganz(n, 0)):
        f = fahrzeuge.get(nr) if isinstance(fahrzeuge.get(nr), dict) else {}
        n = haus_fz_name_alt(f.get("name") or f.get("modell"), nr)
        namen[str(nr)] = "%s_%s" % (n[:36], nr) if n in namen.values() else n
    aus: list = []
    for nr, n in namen.items():
        s = "haus/fahrzeug/" + n
        if nr not in (alt or {}) and s not in aktuell and s not in fremd and s not in aus:
            aus.append(s)
    return aus


def haus_fz_namen(fahrzeuge: dict) -> dict:
    """Nummer -> <name>, je Fahrzeug eindeutig (ein doppelter Name bekommt _<n>). Rein."""
    aus: dict = {}
    for nr in sorted(fahrzeuge, key=lambda n: ganz(n, 0)):
        f = fahrzeuge.get(nr) if isinstance(fahrzeuge.get(nr), dict) else {}
        n = haus_fz_name(f.get("name") or f.get("modell"), nr)
        aus[str(nr)] = "%s_%s" % (n[:36].rstrip("_"), nr) if n in aus.values() else n
    return aus


def haus_fz_zahl(w) -> str:
    """Zahl >= 0 mit hoechstens einer Nachkommastelle, sonst "-". Rein."""
    if isinstance(w, bool):
        return "-"
    try:
        v = float(w)
    except (TypeError, ValueError):
        return "-"
    if v != v or v < 0 or v == float("inf"):
        return "-"
    return ("%.1f" % v).rstrip("0").rstrip(".")


def haus_fz_ja(w) -> str:
    """Nur 1 oder 0 ist eine Aussage. Rein."""
    return str(int(w)) if isinstance(w, (int, float)) and w in (0, 1) else "-"


def haus_fz_alter(f: dict, stand: dict, jetzt: float):
    """Sekunden seit dem letzten gelungenen Abruf dieses Fahrzeugs, None = unbekannt. Rein."""
    ts = ganz(f.get("ts"), 0) or ganz((stand or {}).get("ts"), 0)
    return None if ts <= 0 else jetzt - ts


def haus_fz_werte(f: dict, stand: dict, jetzt: float) -> dict:
    """Die retained Zustaende eines Fahrzeugs. Ein zu alter oder unbekannter Stand ist ohne Aussage. Rein."""
    alter = haus_fz_alter(f, stand, jetzt)
    if alter is None or alter > HAUS_FZ_ALT_S:
        return {n: "-" for n in HAUS_FZ_FELDER}
    soc = haus_fz_zahl(f.get("soc"))
    if soc != "-" and float(soc) > 100:
        soc = "-"
    return {"soc": soc, "reichweite_km": haus_fz_zahl(f.get("reichweite_km")),
            "kabel": haus_fz_ja(f.get("kabel_verbunden")), "laedt": haus_fz_ja(f.get("laedt")),
            "zuhause": haus_fz_ja(f.get("zuhause"))}


def haus_fz_sitzung(nachrichten: list, lesen=None, warten: float = 0.0, gesehen=None) -> tuple:
    """Eine kurze Sitzung am Broker (Anmeldung aus general.json, nie in einer Befehlszeile).
    nachrichten: [(thema, nutzlast, retain)], qos 1, gewartet wird auf die Bestaetigung (hoechstens 8 s).
    lesen: Themen, deren retained Werte danach gefragt werden. gesehen: Liste, die die fluechtigen Nachrichten dieser
    Themen aufnimmt (thema, wert). Rueckgabe (ok, {thema: wert})."""
    if _HAUS_FZ_SITZUNG is not None:
        return _HAUS_FZ_SITZUNG(nachrichten, lesen, warten, gesehen)
    try:
        import threading  # noqa: PLC0415
        import paho.mqtt.client as mqtt  # noqa: PLC0415
    except ImportError:
        melde_gebremst("haus_fz_paho", "haus/fahrzeug nicht gesendet: paho-mqtt fehlt.", 86400)
        return (False, {})
    b = broker_anmeldung()
    # Jede Sitzung ihre eigene Kennung: die Pruefung auf fremde Zaehler laeuft neben dem Minutentakt, und eine doppelte Kennung wirft der Broker hinaus.
    kennung = "skoda-hausfz-%d-%d" % (os.getpid(), int(time.time() * 1000) % 1000000)
    try:
        k = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=kennung)     # paho 2.x
    except (AttributeError, TypeError):
        k = mqtt.Client(client_id=kennung)                                       # paho 1.x
    if b["auth"]:
        k.username_pw_set(b["auth"]["username"], b["auth"]["password"])
    da, abo = threading.Event(), threading.Event()
    antwort: dict = {"rc": None}
    behalten: dict = {}

    def bei_verbindung(_k, _u, _f, rc, *_r):
        antwort["rc"] = getattr(rc, "value", rc)
        da.set()

    def bei_nachricht(_k, _u, n):
        if getattr(n, "retain", False):
            if n.payload:
                behalten[n.topic] = n.payload.decode("utf-8", "replace")
        elif gesehen is not None:
            gesehen.append((n.topic, n.payload.decode("utf-8", "replace")))

    def bei_abo(*_a):
        abo.set()

    k.on_connect, k.on_message, k.on_subscribe = bei_verbindung, bei_nachricht, bei_abo
    laeuft = False
    try:
        k.connect(b["host"], b["port"], 30)
        k.loop_start()
        laeuft = True
        if not da.wait(5) or antwort["rc"] != 0:
            raise ConnectionError("Broker antwortet nicht oder weist ab")
        marken = [k.publish(t, w if w != "" else None, qos=1, retain=bool(r)) for t, w, r in nachrichten]
        ende = time.time() + 8
        for m in marken:
            while not m.is_published():
                if time.time() > ende:
                    raise TimeoutError("keine Bestaetigung")
                time.sleep(0.02)
        if lesen:
            k.subscribe([(t, 0) for t in lesen])
            abo.wait(3)
            time.sleep(max(0.0, warten))
        return (True, behalten)
    except Exception as err:  # noqa: BLE001
        melde_gebremst("haus_fz_senden", "haus/fahrzeug: Sitzung am Broker gescheitert (%s)." % type(err).__name__, 3600)
        return (False, {})
    finally:
        try:
            k.disconnect()
            if laeuft:
                k.loop_stop()
        except Exception:  # noqa: BLE001
            pass


def haus_fz_staemme(merker: dict) -> list:
    """Die Staemme aus dem Merker, nur unterhalb von haus/fahrzeug/. Rein."""
    aus: list = []
    fz = merker.get("fahrzeuge") if isinstance(merker, dict) else None
    for e in (fz.values() if isinstance(fz, dict) else ()):
        s = e.get("stamm") if isinstance(e, dict) else None
        if isinstance(s, str) and s.startswith("haus/fahrzeug/") and s not in aus:
            aus.append(s)
    return aus


def haus_fz_abraeumen(staemme: list, warten: float = 3.0) -> tuple:
    """Die retained Themen dieser Staemme loeschen und nachlesen. Rueckgabe (rc, Zahl, Rest): 0 bestaetigt, 1 Rest, 2 Broker."""
    themen = [s + "/" + n for s in staemme for n in HAUS_FZ_FELDER]
    if not themen:
        return (0, 0, [])
    ok, _b = haus_fz_sitzung([(t, "", True) for t in themen])
    if not ok:
        return (2, len(themen), themen)
    ok, b = haus_fz_sitzung([], themen, warten)
    if not ok:
        return (2, len(themen), themen)
    rest = sorted(t for t in b if t in themen)
    return (1 if rest else 0, len(themen), rest)


def haus_fz_fremde(staemme: list, warten: float, eigene=None) -> tuple:
    """Hoert warten Sekunden auf <stamm>/zaehler. Ein Wert, den diese Linie nicht gesendet hat, ist ein fremder Zaehler: Unter
    diesem Stamm sendet noch eine andere Linie. Rueckgabe (ok, Liste der Staemme mit fremdem Zaehler)."""
    gesehen: list = []
    ok, _b = haus_fz_sitzung([], [s + "/zaehler" for s in staemme], warten, gesehen)
    if not ok:
        return (False, [])
    eigene = eigene or {}
    aus: list = []
    for t, w in gesehen:
        s = t.rsplit("/", 1)[0]
        if s in staemme and s not in aus and w not in eigene.get(s, ()):
            aus.append(s)
    return (True, aus)


def haus_fz_fremd_lesen() -> dict:
    """Die zuletzt gefundenen Staemme mit fremdem Zaehler: {stamm: Zeit}."""
    d = json_lesen(DATEI_HAUS_FZ_FREMD)
    return {k: v for k, v in d.items() if isinstance(k, str) and k.startswith("haus/fahrzeug/")}


def haus_fz_lausch_lauf(staemme: list) -> None:
    """Einmal je Stunde neben dem Minutentakt. Das Ergebnis liest der Reiter Test; ein sauberer Lauf nimmt den Vermerk zurueck."""
    ok, fremd = haus_fz_fremde(staemme, HAUS_FZ_LAUSCH_S, _HAUS_FZ["eigene"])
    if not ok:
        return
    alt = haus_fz_fremd_lesen()
    neu = {s: int(time.time()) for s in fremd}
    if neu or alt:
        json_schreiben(DATEI_HAUS_FZ_FREMD, neu, 0o600)
    for s in fremd:
        if s not in alt:
            _LOG.warning("%s: hier sendet auch eine andere Linie (fremder Zaehler). Bitte einem Fahrzeug einen anderen Namen geben.", s)


def haus_fz_leeren(warten: float = 3.0, lausch=None) -> int:
    """Deinstallation: die Staemme aus dem Merker und aus dem letzten Stand. Der eigene Dienst ist angehalten: Laeuft unter einem
    Stamm noch ein Zaehler, gehoert er einer anderen Linie, und ihre Themen bleiben stehen. Ausgabe im Format des Installers."""
    staemme = haus_fz_staemme(json_lesen(DATEI_HAUS_FZ))
    fz = json_lesen(DATEI_LOXONE).get("fahrzeuge")
    if isinstance(fz, dict):
        for n in haus_fz_namen(fz).values():
            if "haus/fahrzeug/" + n not in staemme:
                staemme.append("haus/fahrzeug/" + n)
    if not staemme:
        print("<INFO> MQTT: kein Fahrzeug bekannt - unter haus/fahrzeug ist nichts abzuraeumen.")
        return 0
    ok, behalten = haus_fz_sitzung([], [s + "/" + n for s in staemme for n in HAUS_FZ_FELDER], warten)
    if not ok:
        print("<WARNING> MQTT: der Broker war nicht zu erreichen - unter haus/fahrzeug kann noch etwas stehen.")
        return 1
    staemme = [s for s in staemme if any(t.startswith(s + "/") for t in behalten)]
    if not staemme:
        print("<INFO> MQTT: unter haus/fahrzeug steht nichts von diesem Plugin - nachgemessen.")
        return 0
    ok, fremd = haus_fz_fremde(staemme, HAUS_FZ_LAUSCH_S if lausch is None else lausch)
    for s in fremd:
        print("<WARNING> MQTT: unter %s/ sendet noch eine andere Linie (fremder Zaehler) - diese Themen bleiben stehen." % s)
    staemme = [s for s in staemme if s not in fremd]
    if not staemme:
        return 0
    rc, n, rest = haus_fz_abraeumen(staemme, warten)
    if rc == 0:
        print("<OK> MQTT: %d Themen unter haus/fahrzeug geleert (vom Broker bestaetigt)." % n)
        return 0
    if rc == 1:
        print("<WARNING> MQTT: %d Themen unter haus/fahrzeug stehen weiter im Broker." % len(rest))
        return 1
    print("<WARNING> MQTT: der Broker war nicht zu erreichen - unter haus/fahrzeug kann noch etwas stehen.")
    return 1


def haus_fz_takt(cfg: dict, stand: dict, jetzt: float) -> int:
    """Je Minute: Zustaende bei einer Aenderung und alle 30 min voll, der Zaehler immer. Rueckgabe 1 = gesendet."""
    merker = json_lesen(DATEI_HAUS_FZ)
    fremd = haus_fz_fremd_lesen()
    if not cfg.get("haus_fahrzeug_ein"):
        if DATEI_HAUS_FZ.exists():
            # Ein Stamm mit fremdem Zaehler gehoert auch einer anderen Linie: Er bleibt stehen.
            rc, n, _rest = haus_fz_abraeumen([s for s in haus_fz_staemme(merker) if s not in fremd], 1.5)
            if rc == 0:
                _LOG.info("haus/fahrzeug: Haken aus, %d Themen abgeraeumt.", n)
                try:
                    DATEI_HAUS_FZ.unlink()
                except OSError:
                    pass
            else:
                melde_gebremst("haus_fz_aus", "haus/fahrzeug: Haken aus, das Abraeumen gelang noch nicht.", 3600)
        return 0
    fahrzeuge = (stand or {}).get("fahrzeuge") or {}
    if not fahrzeuge:
        return 0                     # kein Fahrzeug: der Zaehler schweigt, das ist die Aussage
    namen = haus_fz_namen(fahrzeuge)
    alt = merker.get("fahrzeuge") if isinstance(merker.get("fahrzeuge"), dict) else {}
    aktuell = ["haus/fahrzeug/" + n for n in namen.values()]
    weg = [s for s in haus_fz_staemme(merker) if s not in aktuell and s not in fremd]
    # 22.11.2026 (gemeinsame Namensregel): ohne Merkereintrag einmal die Themen unter dem Namen bis 0.9.51 leeren.
    weg += [s for s in haus_fz_altstaemme(fahrzeuge, alt, aktuell, fremd) if s not in weg]
    nachrichten = [(s + "/" + n, "", True) for s in weg for n in HAUS_FZ_FELDER]
    _HAUS_FZ["zaehler"] = (_HAUS_FZ["zaehler"] + 1) % 1000
    neu: dict = {}
    for nr, name in namen.items():
        stamm = "haus/fahrzeug/" + name
        e = alt.get(nr) if isinstance(alt.get(nr), dict) else {}
        werte = haus_fz_werte(fahrzeuge.get(nr) or fahrzeuge.get(int(nr)) or {}, stand, jetzt)
        vorher = e.get("werte") if isinstance(e.get("werte"), dict) else None
        voll = e.get("stamm") != stamm or vorher is None or jetzt - ganz(e.get("zeit"), 0) > HAUS_FZ_VOLL_S
        for n, w in werte.items():
            if voll or str(vorher.get(n)) != w:
                nachrichten.append((stamm + "/" + n, w, True))
        nachrichten.append((stamm + "/zaehler", str(_HAUS_FZ["zaehler"]), False))
        _HAUS_FZ["eigene"][stamm] = (_HAUS_FZ["eigene"].get(stamm, []) + [str(_HAUS_FZ["zaehler"])])[-5:]
        neu[nr] = {"stamm": stamm, "zeit": int(jetzt) if voll else ganz(e.get("zeit"), 0), "werte": werte}
    ok, _b = haus_fz_sitzung(nachrichten)
    if not ok:
        return 0                     # nichts gemerkt: der naechste Lauf sendet es noch einmal
    if neu != alt:
        json_schreiben(DATEI_HAUS_FZ, {"fahrzeuge": neu}, 0o600)
    return 1


def kabel_regeln(cfg: dict) -> tuple:
    """Die Nachtruhe aus den Regeln des Stamms (Block ansage_regeln der Konfiguration): (an, von, bis). Fehlt er oder ist er verbogen: 22 bis 7 Uhr."""
    r = cfg.get("ansage_regeln")
    if isinstance(r, dict):
        v, b = str(r.get("von") or ""), str(r.get("bis") or "")
        if len(v) == 5 and len(b) == 5 and v[2] == ":" and b[2] == ":":
            return (bool(r.get("nachtruhe")), v, b)
    return (True, "22:00", "07:00")


def kabel_nacht(cfg: dict, hm: str) -> bool:
    """Wie ansage_nachtruhe() im Stamm."""
    an, v, b = kabel_regeln(cfg)
    if not an:
        return False
    return (v <= hm < b) if v < b else (hm >= v or hm < b)


def kabel_regeln_heute():
    """0.9.53 (Entscheidung des Hausherrn 22.11.2026, Sprachmodul 1.5.0): die Nachtruhe fuer heute aus der Bruecke sk_ansage.php
    (Frage regeln_heute; an Nicht-Schultagen mit dem spaeteren Ende) - der gemeinsame Weg ueber das Sprachmodul, kein
    Nachbau hier. Rueckgabe (an, von, bis, nacht) oder None (dann gelten die Regeln, wie sie sind)."""
    try:
        e = subprocess.run(["php", str(SKRIPT_ANSAGE), PNAME], input=b'{"frage": "regeln_heute"}',
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=ANSAGE_FRIST_S, check=False)
    except (OSError, subprocess.SubprocessError) as err:
        melde_gebremst("kabel_regeln", "Kabel vergessen: die Bruecke sk_ansage.php war nicht aufrufbar (%s)." % type(err).__name__, 3600)
        return None
    for z in e.stdout.decode("ascii", "replace").splitlines():
        if z.startswith("REGELN;"):
            f = dict(t.split("=", 1) for t in z.strip().split(";")[1:] if "=" in t)
            v, b = f.get("VON", ""), f.get("BIS", "")
            if f.get("AN") in ("0", "1") and f.get("NACHT") in ("0", "1") and len(v) == 5 and v[2] == ":" and len(b) == 5 and b[2] == ":":
                return (f["AN"] == "1", v, b, f["NACHT"] == "1")
    return None


def kabel_entscheiden(f: dict, m: dict, cfg: dict, abfahrt_in, jetzt: float, alter, heute=None) -> tuple:
    """Die Warnung "Kabel vergessen" (Form mg_kabel_entscheiden()): zu Hause, Kabel nicht gesteckt, Akku unter der
    Schwelle, Stand bis 12 h; abends (ab kabel_uhr), am Morgen nach der Nachtruhe oder wenn die Abfahrt naht.
    Unbekannt heisst nie warnen. Hoechstens einmal je Standzeit und Tag. In der Nachtruhe wird nichts verbraucht.
    Rein bis auf die Uhr im Argument. Rueckgabe (faellig, neuer Merker)."""
    m = dict(m or {})
    zu, ka = f.get("zuhause"), f.get("kabel_verbunden")
    if zu == 0 or ka == 1 or _ansage_in_fahrt(f):
        m["seit"], m["gesagt"] = 0, 0
        return (False, m)
    if zu != 1 or ka != 0:
        return (False, m)
    if not m.get("seit"):
        m["seit"] = int(jetzt)
    soc = haus_fz_zahl(f.get("soc"))
    if soc == "-" or float(soc) >= float(ganz(cfg.get("kabel_soc"), 30)) or alter is None or alter > KABEL_FRISCH_S:
        return (False, m)
    z = time.localtime(jetzt)
    hm, tag = time.strftime("%H:%M", z), time.strftime("%Y%m%d", z)
    if m.get("gesagt") or kabel_nacht(cfg, hm) or str(m.get("tag")) == tag:
        return (False, m)
    an, _v, bis = kabel_regeln(cfg)
    # 0.9.53: an Nicht-Schultagen endet die Nachtruhe spaeter. Am Vormittag fragt der Takt die Bruecke nach den Regeln
    # fuer heute (heute(), hoechstens einmal je Takt); ohne Antwort gelten die Regeln, wie sie sind.
    r = heute() if (heute is not None and an and hm < "12:00") else None
    if r is not None:
        if r[3]:
            return (False, m)        # Nachtruhe nach den Regeln fuer heute: nichts verbraucht
        bis = r[2]
    uhr = str(cfg.get("kabel_uhr") or "")
    if len(uhr) != 5 or uhr[2] != ":":
        uhr = "20:00"
    abends = hm >= uhr
    morgen = an and hm < "12:00" and int(m["seit"]) < time.mktime(time.strptime(tag + " " + bis, "%Y%m%d %H:%M"))
    grenze = ganz(cfg.get("kabel_abfahrt_min"), 0)
    abfahrt = grenze > 0 and abfahrt_in is not None and 1 <= int(abfahrt_in) <= grenze
    if not abends and not morgen and not abfahrt:
        return (False, m)
    m["gesagt"], m["tag"] = 1, tag
    return (True, m)


def kabel_takt(horcher, cfg: dict, stand: dict, jetzt: float) -> list:
    """Je Minute je Fahrzeug die Warnung pruefen. Ohne Haken ruht sie, und die Standzeit beginnt
    danach neu. Rueckgabe: die gewarnten Nummern."""
    alt = merker_json(DATEI_KABEL)
    if not ansage_an("kabel_vergessen", cfg) and not signal_an("kabel", cfg):
        neu = {nr: dict(m, seit=0, gesagt=0) for nr, m in alt.items() if isinstance(m, dict)}
        if neu != alt:
            merker_json_schreiben(DATEI_KABEL, neu)
        return []
    fahrzeuge = (stand or {}).get("fahrzeuge") or {}
    neu = dict(alt)
    in_min = None
    if ganz(cfg.get("kabel_abfahrt_min"), 0) > 0 and cfg.get("abfahrt_ein") and horcher is not None:
        in_min, _h = vorklima_minuten(horcher, cfg, jetzt)
    gewarnt = []
    merk: dict = {}
    # Was nicht hinausging, alle fuenf Minuten noch einmal, in der Nachtruhe nicht.
    nachsehen = not 0 <= jetzt - _ANSAGE_DIENST.get("kabel", 0) < 300 and not kabel_nacht(cfg, time.strftime("%H:%M", time.localtime(jetzt)))
    if nachsehen:
        _ANSAGE_DIENST["kabel"] = jetzt

    def heute():
        # 0.9.53: die Regeln fuer heute hoechstens einmal je Takt, erst wenn ein Fahrzeug sie braucht
        if "r" not in merk:
            merk["r"] = kabel_regeln_heute()
        return merk["r"]
    for nr in sorted(fahrzeuge, key=lambda n: ganz(n, 0)):
        f = fahrzeuge[nr]
        if not isinstance(f, dict):
            continue
        faellig, m = kabel_entscheiden(f, alt.get(str(nr)) or {}, cfg, in_min, jetzt, haus_fz_alter(f, stand, jetzt), heute)
        neu[str(nr)] = m
        if not faellig and not nachsehen:
            continue
        soc = haus_fz_zahl(f.get("soc"))
        da = bool(m.get("gesagt"))
        if da and soc == "-":
            continue
        name = str(f.get("name") or f.get("modell") or "")[:60]
        soc = int(round(float(soc))) if da else 0
        daten = {"name": name, "soc": soc, "text": "%s steht ohne Ladekabel zu Hause, der Akku steht bei %d Prozent." % (
            name or ("Fahrzeug %s" % nr), soc)}
        if faellig:
            gewarnt.append(str(nr))
            _LOG.info("Kabel vergessen: Fahrzeug %s steht zu Hause ohne Kabel (Akku %s Prozent).", nr, soc)
            ansage_vormerken("kabel", str(nr), daten)
        ansage_melden("kabel", str(nr), da, cfg, daten)
    if neu != alt:
        merker_json_schreiben(DATEI_KABEL, neu)
    return gewarnt


def sammel_takt(horcher, cfg: dict, stand: dict) -> None:
    """Aus dem Wartetakt des Dienstes. Eine Stoerung hier haelt nie den Dienst an."""
    jetzt = time.time()
    if jetzt - _HAUS_FZ["letzt"] < HAUS_FZ_TAKT_S:
        return
    _HAUS_FZ["letzt"] = jetzt
    try:
        haus_fz_takt(cfg, stand, jetzt)
    except Exception as err:  # noqa: BLE001
        melde_gebremst("haus_fz", "haus/fahrzeug: %s" % type(err).__name__, 3600)
    try:
        kabel_takt(horcher, cfg, stand, jetzt)
    except Exception as err:  # noqa: BLE001
        melde_gebremst("kabel", "Kabel vergessen: %s" % type(err).__name__, 3600)
    # Einmal je Stunde (und nach dem Start) auf fremde Zaehler hoeren, im eigenen Faden: Der Takt wartet nicht.
    staemme = haus_fz_staemme(json_lesen(DATEI_HAUS_FZ))
    if cfg.get("haus_fahrzeug_ein") and staemme and jetzt - _HAUS_FZ["lausch"] >= HAUS_FZ_LAUSCH_ABSTAND_S:
        import threading  # noqa: PLC0415
        _HAUS_FZ["lausch"] = jetzt
        threading.Thread(target=haus_fz_lausch_lauf, args=(staemme,), daemon=True).start()


def vorklima_sperre(cfg: dict, f: dict) -> str:
    """Warum diese Abfahrt nicht klimatisiert wird: "" (doch), "akku", "kabel". Unbekannt sperrt nie. Rein."""
    grenze = ganz(cfg.get("vorklima_min_soc"), 0)
    soc = haus_fz_zahl(f.get("soc"))
    if grenze > 0 and soc != "-" and float(soc) < grenze:
        return "akku"
    if cfg.get("vorklima_nur_kabel") and f.get("kabel_verbunden") == 0:
        return "kabel"
    return ""


def broker_anmeldung() -> dict:
    """Broker und Anmeldung aus general.json (mqtt_zustand()) - nie in einer Befehlszeile."""
    z = mqtt_zustand()
    return {"host": z.get("broker") or "127.0.0.1", "port": ganz(z.get("brokerport"), 1883) or 1883,
            "auth": ({"username": z["brokeruser"], "password": z.get("brokerpass") or None}
                     if z.get("brokeruser") else None)}


def signal_test_thema(praefix) -> str:
    """'<praefix>/befehl/senden' (Befehl 'senden' der SignalBot-Bruecke, Text als Nutzlast) oder '' (rein)."""
    p = str(praefix or "")
    return "%s/befehl/senden" % p if re.fullmatch(r"[A-Za-z0-9_-]{1,40}", p) else ""


def signal_test_auswerten(quittung) -> str:
    """Quittung der Bruecke -> angenommen | abgelehnt | keine_antwort (rein). Die Bruecke 1.0.2 quittiert
    'angenommen' oder 'abgelehnt: <grund>'; alles andere ist keine verwertbare Antwort."""
    if quittung is None or str(quittung).strip() == "":
        return "keine_antwort"
    q = str(quittung).strip().lower()
    if q.startswith("angenommen"):
        return "angenommen"
    if q.startswith("abgelehnt"):
        return "abgelehnt"
    return "keine_antwort"


def _signal_test_sitzung(thema: str, text: str, warten: float):
    """Eine kurze Sitzung: <thema>/quittung abonnieren, Text senden (retain 0), bis 'warten' s auf die Quittung."""
    import threading
    import paho.mqtt.client as mqtt
    b = broker_anmeldung()
    ergebnis = {"q": None}
    fertig = threading.Event()
    try:
        k = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id="skodaconnect-signaltest-%d" % os.getpid())
    except (AttributeError, TypeError):
        k = mqtt.Client(client_id="skodaconnect-signaltest-%d" % os.getpid())
    if b["auth"]:
        k.username_pw_set(b["auth"]["username"], b["auth"]["password"])

    def bei_nachricht(_k, _u, m):
        if not getattr(m, "retain", False):
            ergebnis["q"] = m.payload.decode("utf-8", "replace")
            fertig.set()
    k.on_message = bei_nachricht
    k.connect(b["host"], b["port"], 30)
    k.loop_start()
    try:
        k.subscribe(thema + "/quittung", qos=0)
        time.sleep(0.3)
        k.publish(thema, text, qos=0, retain=False)
        fertig.wait(warten)
    finally:
        k.loop_stop()
        k.disconnect()
    return ergebnis["q"]


def signal_test() -> tuple:
    """(ergebnis, text): aus | nicht_moeglich | angenommen | abgelehnt | keine_antwort. Ab Werk wirkungslos:
    ist 'Meldungen an SignalBot' aus, wird nichts gesendet."""
    cfg = config()
    if not cfg.get("signal_ein"):
        return ("aus", "Meldungen an SignalBot sind aus - es wurde nichts gesendet.")
    thema = signal_test_thema(cfg.get("signal_praefix"))
    if not thema:
        return ("nicht_moeglich", "Das Praefix des SignalBot-Plugins ist ungueltig.")
    try:
        if _SIGNAL_TEST_SITZUNG is not None:
            q = _SIGNAL_TEST_SITZUNG(thema, SIGNAL_TEST_TEXT, SIGNAL_TEST_WARTEN)
        else:
            q = _signal_test_sitzung(thema, SIGNAL_TEST_TEXT, SIGNAL_TEST_WARTEN)
    except ImportError:
        return ("nicht_moeglich", "paho-mqtt fehlt in der virtuellen Umgebung.")
    except Exception as err:  # noqa: BLE001
        return ("nicht_moeglich", "Broker nicht erreichbar (%s)." % type(err).__name__)
    e = signal_test_auswerten(q)
    return (e, mqtt_wert_saeubern(str(q or ""))[:120].replace(";", " "))


# ---- Der Wartetakt (alle 10 s) ----
async def auftrag_ausfuehren(ms, vins: list, cfg: dict, b: dict) -> tuple:
    """Ein Auftrag des Dienstes selbst (Vorklima, Ankunft) - derselbe Weg wie die Warteschlange:
    befehl_ausfuehren() mit Grenze, Sperre bei 401, Buchung in der Stundenbremse bei Erfolg."""
    try:
        ok, meldung, zusatz = await asyncio.wait_for(befehl_ausfuehren(ms, vins, cfg, b), timeout=GRENZE_BEFEHL)
    except Exception as err:  # noqa: BLE001
        befehl_fehler_vermerken(err, vin_waehlen(vins, b.get("fahrzeug")) if vins else None)
        ok, meldung, zusatz = 0, fehlertext(err), {}
    if ok == 1 and zusatz.get("vin"):
        _BREMSE.befehl_buchen(f"{b.get('aktion')}@{zusatz['vin']}", befehl_wert_text(b))
    return (ok, meldung)


async def g41_takt(ms, vins: list, cfg: dict, merker: dict, stand: dict) -> bool:
    """Vorklimatisierung, Ankunft, Preisprobe, Vorklima-Thema. True = Sofortabruf (Wartetakt verlassen)."""
    jetzt = time.time()
    vorher = json.dumps(merker, sort_keys=True)
    sofort = False
    sammel_takt(_HORCHER, cfg, stand)     # 0.9.36: Sammelthemen und Kabel-Warnung, je Minute
    auftrag = vorklima_takt(_HORCHER, cfg, merker, stand, jetzt)
    if auftrag is not None:
        e_ok, e_meldung = await auftrag_ausfuehren(ms, vins, cfg, auftrag)
        _LOG.info("Vorklimatisierung: ok=%s %s", e_ok, e_meldung)
        vorklima_ergebnis(merker, auftrag, e_ok)
        sofort = auftrag.get("aktion") == "abruf" and e_ok == 1
    if not sofort and ankunft_takt(_HORCHER, cfg, merker, stand, jetzt):
        e_ok, e_meldung = await auftrag_ausfuehren(ms, vins, cfg, {"aktion": "abruf", "anlass": "ankunft"})
        _LOG.info("Ankunft: ok=%s %s", e_ok, e_meldung)
        sofort = e_ok == 1
    ladung_probe(_HORCHER, cfg, jetzt)
    vorklima_melden(cfg, merker, jetzt)
    # Nachtrag 4: Restminuten der Klimatisierung je Minute nachfuehren (nur Geaendertes).
    restminuten_nachfuehren(cfg, jetzt)
    if json.dumps(merker, sort_keys=True) != vorher:
        json_schreiben(DATEI_VORKLIMA, merker, rechte=0o600)
    return sofort


# ---------------------------------------------------------------------------
# Ladeprotokoll
#
# Je abgeschlossenem Ladevorgang eine Zeile. Der Dienst sieht 'laedt' und den
# Ladezustand ohnehin in jedem Takt; was fehlte, war das Buchfuehren. Ohne das
# beantwortet weder die Oberflaeche noch Loxone die einfachste Frage
# ueberhaupt: wann und wie lange hat das Auto zuletzt geladen.
#
# ERFASST WIRD NUR, WAS GEMESSEN IST. Die Energie wird NICHT aus SOC und
# Batteriekapazitaet hochgerechnet - eine solche Zahl saehe aus wie ein
# Messwert und waere geraten (Ladeverluste, Temperatur, tatsaechlich nutzbarer
# Anteil). Notiert werden Beginn, Ende, SOC von und bis, die hoechste
# beobachtete Ladeleistung und der Ort. Wer kWh braucht, rechnet selbst und
# weiss dann, dass er rechnet.
# ---------------------------------------------------------------------------
DATEI_LADUNGEN = PDATA / "ladungen.csv"
_LADEN_OFFEN: dict[str, dict] = {}


def ladung_buchen(nummer: str, f: dict, cfg: dict | None = None) -> None:
    """Bei jedem Durchgang je Fahrzeug aufgerufen."""
    cfg = cfg or {}
    laedt = f.get("laedt")
    soc = f.get("soc")
    offen = _LADEN_OFFEN.get(nummer)

    if laedt == 1:
        # G6-Zusatz: jede Aenderung der offenen Ladung geht sofort in DATEI_MITSCHRIFT (Vergleich vorher/nachher).
        vorher = None if offen is None else json.dumps(offen, sort_keys=True, default=str)
        if offen is None:
            t0 = int(time.time())
            _LADEN_OFFEN[nummer] = {
                "beginn": t0, "start": t0, "soc_von": soc, "kw_max": 0.0,
                "ort": f.get("adresse") or "", "vin": f.get("vin") or "",
                # Gruppe 41 (G6): Ladekosten nur fuer eine Ladung, die ZU HAUSE beginnt, und nur mit
                # "Strompreis vom Spotpreis-Plugin". 1 mitschreiben, 0 unterwegs, -1 ohne Heimzone, -2 aus.
                "haus": ((1 if f.get("zuhause") == 1 else (0 if f.get("zuhause") == 0 else -1))
                         if cfg.get("haus_strompreis_ein") else -2),
                "proben": [],
            }
            offen = _LADEN_OFFEN[nummer]
        kw = f.get("ladeleistung_kw")
        if isinstance(kw, (int, float)) and kw > offen["kw_max"]:
            offen["kw_max"] = float(kw)
        # Gruppe 41 (G6): die zuletzt gemeldete Leistung traegt jede Minutenprobe bis zum naechsten Abruf.
        offen["kw_jetzt"] = float(kw) if isinstance(kw, (int, float)) and not isinstance(kw, bool) else None
        if offen.get("soc_von") is None:
            offen["soc_von"] = soc
        if json.dumps(offen, sort_keys=True, default=str) != vorher:
            ladung_mitschrift_sichern(time.time())
        return

    # laedt ist 0 oder None. None heisst UNBEKANNT - dann wird nichts
    # abgeschlossen: ein ausgefallener Ladeabruf ist kein Ladeende.
    if laedt != 0 or offen is None:
        return
    del _LADEN_OFFEN[nummer]
    ladung_mitschrift_sichern(time.time())      # G6-Zusatz: Eintrag beim Ende aus der Datei
    dauer = int(time.time()) - offen["beginn"]
    if dauer < 120:
        # Zu kurz, um ein Ladevorgang zu sein. Meist ein Flackern im
        # Zustandsfeld zwischen zwei Abrufen.
        return
    # Gruppe 41 (G6): Kosten und Durchschnittspreis aus den Minutenproben (-1 ohne Aussage, nie geschaetzt).
    kosten, preis = ladung_kosten_abschliessen(nummer, offen)
    try:
        DATEI_LADUNGEN.parent.mkdir(parents=True, exist_ok=True)
        neu = not DATEI_LADUNGEN.exists()
        with DATEI_LADUNGEN.open("a", encoding="utf-8") as h:
            if neu:
                h.write("beginn;ende;fahrzeug;vin;soc_von;soc_bis;dauer_min;kw_max;ort;kosten_eur;preis_ct\n")
            # Gruppe 41: kosten_eur;preis_ct hinten angehaengt - alte Zeilen bleiben, leer = unbekannt.
            h.write("%d;%d;%s;%s;%s;%s;%d;%s;%s;%s;%s\n" % (
                offen["beginn"], int(time.time()), nummer, offen["vin"],
                "" if offen["soc_von"] is None else offen["soc_von"],
                "" if soc is None else soc,
                dauer // 60,
                ("%.1f" % offen["kw_max"]) if offen["kw_max"] else "",
                str(offen["ort"]).replace(";", " ").replace("\n", " ")[:120],
                "" if kosten == -1 else kosten, "" if preis == -1 else preis))
    except OSError as err:
        melde_gebremst("ladungen", f"Ladeprotokoll nicht schreibbar: {err}", 3600)


# ---------------------------------------------------------------------------
# Schreibbefehle aus der Warteschlange
#
# Der Loxone-Endpunkt legt hier eine JSON-Datei ab, der Dienst arbeitet sie ab
# und legt die Antwort daneben. Der Endpunkt selbst spricht NIE mit der Cloud.
# ---------------------------------------------------------------------------
def nebendateien_abraeumen(ordner: Path, mindestalter: int = 60) -> int:
    """Nebendateien <ziel>.json.tmp.<pid> eines FREMDEN, TOTEN Schreibers
    abraeumen, die mindestens 'mindestalter' Sekunden alt sind (C7).

    Die Nebendatei eines lebenden Vorgangs gehoert ihm - er benennt sie gleich
    um. Die eigene ebenso. Rueckgabe: Zahl der entfernten Dateien.
    """
    n = 0
    jetzt = time.time()
    for p in ordner.glob("*.json.tmp.*"):
        m = re.match(r"^.+\.json\.tmp\.([0-9]+)$", p.name)
        if not m:
            continue
        pid = int(m.group(1))
        if pid == os.getpid() or Path("/proc", str(pid)).exists():
            continue
        try:
            if jetzt - p.stat().st_mtime < mindestalter:
                continue
            p.unlink()
            n += 1
        except OSError:
            pass
    return n


def antwort_schreiben(kennung: str, ok: int, meldung: str, zusatz: dict | None = None) -> None:
    ORDNER_ANTWORTEN.mkdir(parents=True, exist_ok=True)
    d = {"ok": ok, "meldung": meldung, "ts": int(time.time())}
    if zusatz:
        d.update(zusatz)
    json_schreiben(ORDNER_ANTWORTEN / f"{kennung}.json", d)
    grenze = time.time() - 900
    # *.json UND *.json.tmp: json_schreiben() legt die Nebendatei unter
    # <kennung>.json.tmp an. Bricht der Dienst mitten im Schreiben ab, faengt
    # ein Muster auf "*.json" sie NIE ein, und sie bleibt fuer immer liegen.
    for alt in list(ORDNER_ANTWORTEN.glob("*.json")) + \
               list(ORDNER_ANTWORTEN.glob("*.json.tmp")):
        try:
            if alt.stat().st_mtime < grenze:
                alt.unlink()
        except OSError:
            pass
    # UND DIE NEBENDATEIEN HEUTIGER BAUART (C7, Durchgang 01.10.2026).
    # json_schreiben() haengt seit 01.09.2026 die Prozessnummer an
    # (<kennung>.json.tmp.<pid>); die beiden Muster oben fingen sie nie ein -
    # gemessen: c.json.tmp.4711, zwei Stunden alt, blieb liegen
    # (skoda_agenten/code/_agent/m8_nebendatei.py).
    nebendateien_abraeumen(ORDNER_ANTWORTEN)
    # Und die Befehlsdateien, die niemand abgeholt hat. Der Endpunkt weigert
    # sich zwar einzureihen, wenn der Dienst nicht laeuft - aber zwischen
    # seiner PID-Pruefung und dem Ablegen liegt ein Augenblick, in dem der
    # Dienst anhalten kann.
    for alt in ORDNER_BEFEHLE.glob("*.json*"):
        try:
            if alt.stat().st_mtime < time.time() - 86400:
                alt.unlink()
        except OSError:
            pass


# ---------------------------------------------------------------------------
# Abfragekontingent je VIN (MySkoda Public API: derzeit 20 Anfragen je Stunde
# und VIN, Fehlantworten zaehlen mit). Massgeblich sind die Koepfe
# RateLimit-Limit/-Remaining/-Reset und bei 429 Retry-After; daneben zaehlt
# der Dienst jede eigene Anfrage der letzten Stunde. Es gilt der kleinere Rest.
# Die Datei teilen Dienst und Reiter Test (--schluessel-test).
# ---------------------------------------------------------------------------
def kopf_zahl(koepfe: dict, name: str):
    w = str(koepfe.get(name.lower(), "")).strip()
    m = re.match(r"^-?[0-9]+", w)
    return int(m.group(0)) if m else None


def zeitpunkt_lesen(roh: str):
    """ISO 8601, Unix-Sekunden oder -Millisekunden, HTTP-Datum -> Unix-Sekunden, sonst None."""
    ts = iso_zeit(roh)
    if ts is None and re.fullmatch(r"[0-9]{9,13}", roh or ""):
        ts = int(roh) // (1000 if len(roh) > 11 else 1)
    if ts is None and roh:
        try:
            d = email.utils.parsedate_to_datetime(roh)
            ts = int(d.replace(tzinfo=d.tzinfo or datetime.timezone.utc).timestamp())
        except (TypeError, ValueError, IndexError):
            ts = None
    return ts


def warten_lesen(wert, jetzt: float):
    """Retry-After: Sekunden oder HTTP-Datum -> Sekunden (>= 1), sonst None."""
    s = str(wert or "").strip()
    if not s:
        return None
    if re.fullmatch(r"[0-9]{1,7}", s):
        return max(1, int(s))
    try:
        d = email.utils.parsedate_to_datetime(s)
    except (TypeError, ValueError, IndexError):
        return None
    if d is None:
        return None
    if d.tzinfo is None:
        d = d.replace(tzinfo=datetime.timezone.utc)
    return max(1, int(d.timestamp() - jetzt))


class Kontingent:
    def __init__(self, datei: Path = None):
        self.datei = datei or DATEI_KONTINGENT
        self.stand: dict = {}

    def laden(self) -> None:
        self.stand = merker_json(self.datei)
        grenze = int(time.time()) + 3600
        if ganz(self.stand.get("sperre_bis"), 0) > grenze:     # Uhr zurueckgestellt
            self.stand["sperre_bis"] = grenze
            self.speichern()
        if not isinstance(self.stand.get("fahrzeuge"), dict):
            self.stand["fahrzeuge"] = {}
            if os.path.lexists(meld_merker.merker_ort(self.datei)):     # leer oder unlesbar: der Verbrauch ist unbekannt, die Stunde gilt als aufgebraucht
                self.stand["sperre_bis"] = grenze
                self.speichern()
        verstellt = False
        for f in self.stand["fahrzeuge"].values():
            if not isinstance(f, dict) or not isinstance(f.get("anfragen"), list):
                continue
            t_alt = [t for t in f["anfragen"] if isinstance(t, (int, float))]
            versatz = int(max(t_alt, default=0) - time.time())
            if versatz > 60:     # Uhr zurueckgestellt: Zaehlung und Sperre gehen mit
                verstellt = True
                f["anfragen"] = [int(t - versatz) for t in t_alt]
                for k in ("sperre_bis", "reset_bis"):
                    if isinstance(f.get(k), (int, float)):
                        f[k] = int(f[k] - versatz)
        if verstellt:
            self.speichern()

    def speichern(self) -> None:
        merker_json_schreiben(self.datei, self.stand)

    def _fz(self, vin: str) -> dict:
        f = self.stand.setdefault("fahrzeuge", {}).setdefault(vin, {})
        if not isinstance(f.get("anfragen"), list):
            f["anfragen"] = []
        return f

    def lage(self, vin: str, jetzt: float = None) -> dict:
        jetzt = time.time() if jetzt is None else jetzt
        f = self._fz(vin)
        f["anfragen"] = [t for t in f["anfragen"] if isinstance(t, (int, float)) and jetzt - 3600 < t <= jetzt + 60]
        grenze = f.get("grenze") if isinstance(f.get("grenze"), int) and f.get("grenze") > 0 else KONTINGENT_GRENZE
        rest = grenze - len(f["anfragen"])
        reset_bis = f.get("reset_bis") if isinstance(f.get("reset_bis"), (int, float)) else 0
        if isinstance(f.get("rest"), int) and reset_bis > jetzt:
            rest = min(rest, f["rest"])
        sperre = f.get("sperre_bis") if isinstance(f.get("sperre_bis"), (int, float)) else 0
        if rest <= 0:
            frei_ab = reset_bis if reset_bis > jetzt else (min(f["anfragen"]) + 3600 if f["anfragen"] else 0)
            sperre = max(sperre, frei_ab)
        sperre = max(sperre, ganz(self.stand.get("sperre_bis"), 0))
        return {"grenze": grenze, "rest": max(0, rest), "sperre_bis": int(sperre) if sperre > jetzt else 0,
                "eigen": len(f["anfragen"]), "grund": str(f.get("grund") or "")}

    def erlaubt(self, vin: str, zweck: str, jetzt: float = None) -> tuple:
        jetzt = time.time() if jetzt is None else jetzt
        self.laden()
        lg = self.lage(vin, jetzt)
        if lg["sperre_bis"]:
            return (False, "Fuer %s ist bis %s keine Anfrage erlaubt (noch %d s%s)." % (
                vin_kurz(vin), time.strftime("%H:%M:%S", time.localtime(lg["sperre_bis"])),
                lg["sperre_bis"] - int(jetzt), ", " + lg["grund"] if lg["grund"] else ""))
        noetig = KONTINGENT_RESERVE + 1 if zweck == "abruf" else 1
        if lg["rest"] < noetig:
            if zweck == "abruf":
                return (False, "Abruf fuer %s ausgelassen: vom Kontingent (%d je Stunde) sind %d Anfragen frei, "
                               "%d bleiben fuer Befehle zurueck." % (vin_kurz(vin), lg["grenze"], lg["rest"],
                                                                     KONTINGENT_RESERVE))
            return (False, "Das Kontingent fuer %s ist erschoepft (%d je Stunde)." % (vin_kurz(vin), lg["grenze"]))
        return (True, "")

    def buchen(self, vin: str, status: int, koepfe: dict, jetzt: float = None) -> None:
        jetzt = time.time() if jetzt is None else jetzt
        self.laden()
        f = self._fz(vin)
        f["anfragen"].append(int(jetzt))
        grenze = kopf_zahl(koepfe, "RateLimit-Limit")
        rest = kopf_zahl(koepfe, "RateLimit-Remaining")
        reset = kopf_zahl(koepfe, "RateLimit-Reset")
        if grenze is not None and grenze > 0:
            f["grenze"] = grenze
        if rest is not None:
            f["rest"] = max(0, rest)
            f["rest_ts"] = int(jetzt)
        if reset is not None and reset >= 0:
            f["reset_bis"] = int(reset if reset > 1000000000 else jetzt + reset)
        if status == 429:
            w = warten_lesen(koepfe.get("retry-after"), jetzt)
            f["sperre_bis"] = int(jetzt + (w if w is not None else 3600))
            f["grund"] = "HTTP 429" + ("" if w is not None else ", ohne Retry-After: eine Stunde angenommen")
        elif status and status < 400:
            f["grund"] = ""
        f["letzter_status"] = int(status)
        f["letzte_anfrage"] = int(jetzt)
        self.speichern()

    def schluessel_merken(self, koepfe: dict, jetzt: float = None) -> None:
        roh = str(koepfe.get("x-api-key-expires-at", "")).strip()
        ts = zeitpunkt_lesen(roh)
        if ts is None:
            return
        self.laden()
        self.stand["schluessel_ablauf"] = ts
        self.stand["schluessel_ablauf_text"] = roh[:40]
        self.stand["schluessel_stand"] = int(time.time() if jetzt is None else jetzt)
        self.speichern()

    def schluessel_ablauf(self):
        self.laden()
        ts = self.stand.get("schluessel_ablauf")
        return int(ts) if isinstance(ts, (int, float)) and ts > 0 else None


def schluessel_tage(ablauf, jetzt: float = None):
    if ablauf is None:
        return None
    jetzt = time.time() if jetzt is None else jetzt
    return int(math.floor((ablauf - jetzt) / 86400))


def vin_kurz(vin: str) -> str:
    return "VIN ..." + str(vin)[-6:]


_KONTINGENT = Kontingent()
_KONTINGENT_GEMELDET: dict = {}


def kontingent_melden(vin: str, lage: str, text_: str) -> None:
    """Je VIN eine Protokollzeile je Wechsel der Lage (frei, knapp, gesperrt)."""
    if _KONTINGENT_GEMELDET.get(vin) == lage:
        return
    alt = _KONTINGENT_GEMELDET.get(vin)
    _KONTINGENT_GEMELDET[vin] = lage
    if lage == "frei":
        if alt is not None:
            _LOG.info("Kontingent fuer %s wieder frei.", vin_kurz(vin))
        return
    _LOG.warning("%s", text_)


class Schnittstelle:
    """Die REST-Aufrufe der MySkoda Public API mit der Standardbibliothek."""

    def __init__(self, schluessel: str, kontingent: Kontingent, basis: str = None):
        self._schluessel = schluessel
        self.kontingent = kontingent
        self.basis = basis or api_basis()

    def anfrage(self, methode: str, pfad: str, vin: str, koerper=None, grenze: int = GRENZE_ABRUF) -> tuple:
        daten_roh = None if koerper is None else json.dumps(koerper).encode("utf-8")
        kopf = {"X-API-Key": self._schluessel, "Accept": "application/json",
                "User-Agent": "LoxBerry-Plugin-SkodaConnect"}
        if daten_roh is not None:
            kopf["Content-Type"] = "application/json"
        req = urllib.request.Request(self.basis + pfad, data=daten_roh, method=methode, headers=kopf)
        beginn = time.time()
        status, koepfe, roh = 0, {}, b""
        try:
            with urllib.request.urlopen(req, timeout=grenze) as r:
                status = int(r.status)
                koepfe = {k.lower(): v for k, v in r.headers.items()}
                roh = r.read(4000000)
        except urllib.error.HTTPError as e:
            status = int(e.code)
            koepfe = {k.lower(): v for k, v in (e.headers.items() if e.headers else [])}
            try:
                roh = e.read(1000000)
            except OSError:
                roh = b""
        except (urllib.error.URLError, OSError, ValueError) as e:
            self.kontingent.buchen(vin, 0, {})
            grund = getattr(e, "reason", e)
            raise ApiFehler(0, netz=fehlertext(grund) if isinstance(grund, BaseException) else kurztext(grund))
        try:
            uhrabgleich.uhr_merken(str(PDATA), uhrabgleich.uhr_datum_lesen(koepfe.get("date")),
                                   int((time.time() - beginn) * 1000), "skoda")
        except Exception:  # noqa: BLE001
            pass
        self.kontingent.buchen(vin, status, koepfe)
        daten = None
        if roh:
            try:
                daten = json.loads(roh.decode("utf-8"))
            except (UnicodeDecodeError, ValueError):
                daten = None
        if 200 <= status < 300:
            self.kontingent.schluessel_merken(koepfe)
            return status, daten, koepfe
        w = warten_lesen(koepfe.get("retry-after"), time.time())
        geheim = [self._schluessel] + ([koerper["spin"]] if isinstance(koerper, dict) and koerper.get("spin") else [])
        raise ApiFehler(status, geheim_schwaerzen(problem_art(daten), geheim),
                        geheim_schwaerzen(daten.get("detail") or daten.get("title") or "", geheim)
                        if isinstance(daten, dict) else "", w)

    def fahrzeug(self, vin: str) -> tuple:
        status, daten, koepfe = self.anfrage("GET", "/api/v1/vehicles/" + vin, vin)
        if not isinstance(daten, dict) or not isinstance(daten.get("vehicle"), dict):
            raise ApiFehler(status or 0, "antwort", "Die Antwort traegt keinen Teil 'vehicle'.")
        return daten

    def befehl(self, methode: str, vin: str, teil: str, koerper=None) -> int:
        status, _d, _k = self.anfrage(methode, "/api/v1/vehicles/%s/%s" % (vin, teil), vin, koerper, GRENZE_BEFEHL)
        return status


async def im_faden(fn, *args):
    return await asyncio.get_running_loop().run_in_executor(None, functools.partial(fn, *args))


def schluessel_kennung(s: str) -> str:
    return hashlib.sha256(s.encode("utf-8")).hexdigest()[:16] if s else ""


def alte_sitzung_entfernen() -> None:
    """Der Refresh-Token einer Fassung bis 0.9.56 (myskoda) wird nicht mehr gebraucht."""
    try:
        if DATEI_SITZUNG_ALT.is_file():
            n = DATEI_SITZUNG_ALT.stat().st_size
            with open(DATEI_SITZUNG_ALT, "r+b") as h:
                h.write(b"0" * n)
            DATEI_SITZUNG_ALT.unlink()
            _LOG.info("Die gemerkte Sitzung der Anmeldung mit Benutzername und Passwort (sitzung.json) "
                      "wird nicht mehr gebraucht und wurde entfernt.")
    except OSError as err:
        melde_gebremst("sitzung_alt", "sitzung.json liess sich nicht entfernen: %s" % err, 86400)


# ---------------------------------------------------------------------------
# Drei Bremsen gegen die Sperre der Skoda-Cloud
#
# Skoda weist zu haeufige Anfragen mit HTTP 429 ab, und wer im gleichen Takt
# weiter anklopft, verlaengert die Sperre. Bis 0.9.12 gab es keine einzige
# Bremse:
#
#   - 'abruf' umgeht die Steuerungssperre absichtlich und unterbricht die
#     Wartezeit. Eine Loxone-Logik mit einem Impuls je Sekunde erzeugte damit
#     3600 vollstaendige Cloud-Durchgaenge in der Stunde.
#   - 'wecken' sagt in der eigenen Antwort "Skoda erlaubt hoechstens dreimal
#     am Tag" - und zaehlte nicht mit.
#   - Beim Ueberschussladen liefert Loxone denselben Sollwert im Sekundentakt.
#
# Ein gebremster Befehl wird ABGEWIESEN und gemeldet, nicht stillschweigend
# verschluckt: ein Knopf, der wortlos nichts tut, schickt den Anwender auf die
# Suche nach einem Fehler, den es nicht gibt.
# ---------------------------------------------------------------------------
class Bremse:
    """Fuehrt Buch ueber abgesetzte Befehle. Lebt im Dienstprozess."""

    def __init__(self):
        self.letzte: dict[str, tuple[float, str]] = {}
        self.stunde: list[float] = []
        self.letzter_abruf = 0.0

    def _aufraeumen(self, jetzt: float) -> None:
        self.stunde = [t for t in self.stunde if t >= jetzt - 3600]

    def abruf_erlaubt(self, cfg: dict) -> tuple[bool, str]:
        abstand = ganz(cfg.get("abstand_abruf"), 60)
        if abstand <= 0:
            return (True, "")
        jetzt = time.time()
        rest = int(self.letzter_abruf + abstand - jetzt)
        if rest > 0:
            return (False, f"Der letzte Sofortabruf ist keine {abstand} s her - noch {rest} s. "
                           f"Die Wartezeit steht im Reiter Einstellungen; zu haeufige "
                           f"Anfragen weist Skoda mit HTTP 429 ab.")
        self.letzter_abruf = jetzt
        return (True, "")

    def befehl_erlaubt(self, cfg: dict, schluessel: str, wert_text: str) -> tuple[bool, str]:
        """Nur fragen, nichts buchen."""
        jetzt = time.time()
        self._aufraeumen(jetzt)
        entprellung = ganz(cfg.get("entprellung"), 20)
        if entprellung > 0 and schluessel in self.letzte:
            zeit, alt = self.letzte[schluessel]
            if alt == wert_text and jetzt - zeit < entprellung:
                return (False, f"Derselbe Befehl mit demselben Wert liegt weniger als "
                               f"{entprellung} s zurueck. Er wird nicht noch einmal gesendet.")
        hoechst = ganz(cfg.get("befehle_stunde"), 30)
        if hoechst > 0 and len(self.stunde) >= hoechst:
            return (False, f"In der letzten Stunde sind bereits {len(self.stunde)} Befehle "
                           f"abgesetzt worden - das ist die eingestellte Obergrenze. "
                           f"Skoda sperrt ein Konto, das zu oft schreibt.")
        return (True, "")

    def befehl_buchen(self, schluessel: str, wert_text: str) -> None:
        """Erst buchen, wenn der Befehl WIRKLICH hinausgegangen ist.

        Getrennt von befehl_erlaubt(), weil ein Befehl zwischen Frage und
        Absetzen noch an der Wertpruefung scheitern kann - "Zieltemperatur 35
        Grad liegt ausserhalb der Grenzen" darf kein Kontingent verbrauchen.
        """
        jetzt = time.time()
        self._aufraeumen(jetzt)
        self.stunde.append(jetzt)
        self.letzte[schluessel] = (jetzt, wert_text)


_BREMSE = Bremse()


def vin_waehlen(vins: list[str], nummer_oder_vin, karte: dict | None = None) -> str | None:
    """Nimmt entweder die FESTE Fahrzeugnummer oder die VIN selbst.

    DIE NUMMER IST DIE AUS nummern_zuordnen(), NICHT DIE STELLE IN DER LISTE
    (C1, Durchgang 01.10.2026). Bis 0.9.28 stand hier "vins[n - 1]": gelesen
    wurde ueber die feste Nummer aus zustand.json, geschaltet ueber die Stelle
    in der sortierten VIN-Liste. Gemessen (skoda_agenten/code/_agent/
    m1_fahrzeugnummer.py): kam ein zweites Auto mit kleinerer VIN dazu, las
    fahrzeug=1 die Werte des einen und klimatisierte das andere; verliess
    Auto 1 das Konto, schaltete fahrzeug=1 das verbliebene Auto 2 - beides mit
    OK=1. Gilt fuer den Endpunkt, die Knoepfe im Reiter Test und die
    Vorklimatisierung zur Abfahrtszeit gleichermassen.

    Gehoert die Nummer zu einer VIN, die das Konto gerade nicht fuehrt, gibt
    es kein Ziel (None) - geraten wird nicht.
    """
    s = str(nummer_oder_vin or "").strip()
    if s.upper() in [v.upper() for v in vins]:
        for v in vins:
            if v.upper() == s.upper():
                return v
    try:
        n = int(s)
    except (TypeError, ValueError):
        # KEIN Rueckfall auf 1. Bis 0.9.12 stand hier n = 1, und damit landete
        # jede Eingabe, die weder Nummer noch bekannte VIN ist, bei Fahrzeug 1.
        # Gemessen an einem Konto mit zwei Fahrzeugen: eine fremde, aber
        # formal gueltige VIN passiert das Muster des Endpunkts und startete
        # dann die Klimatisierung im ERSTEN Auto. Der Endpunkt verbietet das
        # stille Zurechtbiegen drei Zeilen ueber seiner eigenen Musterpruefung
        # ausdruecklich; hier stand das Gegenteil.
        n = 0
    if n < 1:
        return None
    if karte is None:
        karte = nummern_zuordnen(vins)
    for vin, nr in karte.items():
        if nr == n:
            for v in vins:
                if v.upper() == str(vin).upper():
                    return v
            return None
    return None


BEFEHL_ENTFALLEN = {
    "zieltemperatur": "Die MySkoda Public API kennt keinen eigenen Befehl fuer die Zieltemperatur; sie wird mit "
                      "'Klimatisierung ein' (temp) uebergeben.",
    "scheibe_ein": "Die MySkoda Public API bietet die Scheibenheizung nicht als Befehl an.",
    "scheibe_aus": "Die MySkoda Public API bietet die Scheibenheizung nicht als Befehl an.",
    "wecken": "Die MySkoda Public API bietet keinen Weckruf an.",
}

# Aktion -> (Methode, Pfad unter /api/v1/vehicles/{vin}/, Operation in der Liste 'operations', Satz)
BEFEHL_WEG = {
    "klima_start": ("POST", "air-conditioning/start", "startAirConditioning", "Klimatisierung mit %s Grad angefordert."),
    "klima_stop": ("POST", "air-conditioning/stop", "stopAirConditioning", "Klimatisierung aus angefordert."),
    "laden_start": ("POST", "charging/start", "startCharging", "Laden starten angefordert."),
    "laden_stop": ("POST", "charging/stop", "stopCharging", "Laden anhalten angefordert."),
    "ladegrenze": ("PUT", "charging/limit", "setChargingLimit", "Ladegrenze %s %% angefordert."),
    "lueftung_start": ("POST", "active-ventilation/start", "startActiveVentilation", "Standlueftung ein angefordert."),
    "lueftung_stop": ("POST", "active-ventilation/stop", "stopActiveVentilation", "Standlueftung aus angefordert."),
    "standheizung_start": ("POST", "auxiliary-heating/start", "startAuxiliaryHeating", "Standheizung ein angefordert."),
    "standheizung_stop": ("POST", "auxiliary-heating/stop", "stopAuxiliaryHeating", "Standheizung aus angefordert."),
}
STANDHEIZUNG_DAUER_MIN = (1, 60)
STANDHEIZUNG_MODI = ("HEATING", "VENTILATION")


def befehl_wert_text(b: dict) -> str:
    return "|".join(str(b.get(k, "")) for k in ("temp", "prozent", "dauer", "modus"))


def standheizung_koerper(b: dict, cfg: dict, angeboten) -> tuple:
    """(Koerper, Grund). Grund nicht leer: abweisen. Fahrzeugabhaengige Felder nur, wenn das Fahrzeug sie nennt."""
    k = {}
    roh = b.get("dauer")
    if roh not in (None, ""):
        d = str(roh).strip()
        lo, hi = STANDHEIZUNG_DAUER_MIN
        if not re.fullmatch(r"[0-9]{1,3}", d) or not lo <= int(d) <= hi:
            return None, "Die Dauer '%s' ist unzulaessig: ganze Minuten von %d bis %d." % (kurztext(d, 20), lo, hi)
        k["durationInSeconds"] = int(d) * 60
    roh = b.get("modus")
    if roh not in (None, ""):
        if str(roh) not in STANDHEIZUNG_MODI:
            return None, "Der Modus '%s' ist unzulaessig: HEATING oder VENTILATION." % kurztext(roh, 20)
        if "startMode" not in angeboten:
            return None, "Das Fahrzeug bietet bei der Standheizung keine Wahl des Modus an (startMode); der Befehl wird nicht gesendet."
        k["startMode"] = str(roh)
    roh = b.get("temp")
    if roh not in (None, ""):
        t = zahl(roh, 1)
        if t is None:
            return None, "Die Zieltemperatur der Standheizung ist keine Zahl."
        if t < cfg["temp_min"] or t > cfg["temp_max"]:
            return None, ("Zieltemperatur %s Grad liegt ausserhalb der eingestellten Grenzen (%s bis %s Grad)."
                          % (t, cfg["temp_min"], cfg["temp_max"]))
        if "targetTemperature" not in angeboten:
            return None, "Das Fahrzeug bietet bei der Standheizung keine Zieltemperatur an (targetTemperature); der Befehl wird nicht gesendet."
        k["targetTemperature"] = {"value": float(t), "unit": "CELSIUS"}
    return k, ""


async def befehl_ausfuehren(api, vins: list[str], cfg: dict, b: dict) -> tuple[int, str, dict]:
    """Rueckgabe: (ok, Meldung, Zusatzfelder). ok = 1 von Skoda angenommen (HTTP 202), 0 abgelehnt.

    "Angenommen" heisst: die Schnittstelle hat den Auftrag entgegengenommen - ob das Fahrzeug ihn
    ausfuehrt, zeigt erst der naechste Abruf."""
    aktion = str(b.get("aktion") or "")
    if not cfg.get("steuerung_ein"):
        return (0, "Die Steuerung ist ausgeschaltet. Reiter Einstellungen, "
                   "Haken 'Schreibende Befehle zulassen'.", {})
    if aktion in BEFEHL_ENTFALLEN:
        return (0, "Befehl '%s' entfaellt seit 0.9.57: %s" % (aktion, BEFEHL_ENTFALLEN[aktion]), {})
    if aktion == "abruf":
        erlaubt, grund = _BREMSE.abruf_erlaubt(cfg)
        if not erlaubt:
            return (0, grund, {})
        return (1, "Sofortabruf eingeplant.", {})
    if aktion not in BEFEHL_WEG:
        return (0, f"Unbekannte Aktion '{aktion}'.", {})
    if api is None:
        return (0, "Es ist kein gueltiger API-Schluessel eingetragen. Reiter Einstellungen.", {})
    if not vins:
        return (0, "Es ist keine VIN eingetragen. Reiter Einstellungen.", {})
    vin = vin_waehlen(vins, b.get("fahrzeug"))
    if vin is None:
        return (0, f"Fahrzeug '{b.get('fahrzeug')}' gibt es nicht. Eingetragen sind {len(vins)} Fahrzeuge.", {})
    if vin in _VIN_GESPERRT:
        return (0, _VIN_GESPERRT[vin][1], {"vin": vin})

    koerper = None
    wert = ""
    if aktion == "klima_start":
        temp = zahl(b.get("temp"), 1)
        if temp is None:
            return (0, "Die Zieltemperatur fehlt oder ist keine Zahl.", {})
        lo, hi = cfg["temp_min"], cfg["temp_max"]
        if temp < lo or temp > hi:
            return (0, f"Zieltemperatur {temp} Grad liegt ausserhalb der eingestellten Grenzen "
                       f"({lo} bis {hi} Grad). Grenzen im Reiter Einstellungen anpassen.", {})
        koerper = {"targetTemperature": {"value": float(temp), "unit": "CELSIUS"}}
        wert = temp
    elif aktion == "ladegrenze":
        p = zahl(b.get("prozent"))
        if p is None:
            return (0, "Der Prozentwert fuer die Ladegrenze fehlt oder ist keine Zahl.", {})
        if p < 50 or p > 100 or p % 10:
            return (0, f"{p} % ist keine zulaessige Ladegrenze. Skoda nimmt 50 bis 100 % in Zehnerschritten an.", {})
        koerper = {"targetStateOfChargeInPercent": int(p)}
        wert = p

    methode, teil, operation, satz = BEFEHL_WEG[aktion]
    ops = (_STAMM.get(vin) or {}).get("operationen")
    if aktion == "standheizung_start" and not (isinstance(ops, dict) and ops):
        return (0, "Die Liste 'operations' des Fahrzeugs ist noch nicht bekannt; ohne sie ist offen, ob die "
                   "Standheizung die S-PIN verlangt. Erst nach einem gelungenen Abruf erneut senden.", {"vin": vin})
    if isinstance(ops, dict) and ops:
        if operation not in ops:
            return (0, "Das Fahrzeug bietet '%s' laut Skoda nicht an (Liste 'operations')." % operation, {"vin": vin})
    if aktion == "standheizung_start":
        koerper, grund = standheizung_koerper(b, cfg, ops[operation].get("parameter") or [])
        if grund:
            return (0, grund, {"vin": vin})
    if isinstance(ops, dict) and ops and ops[operation].get("spin"):
        if not cfg.get("spin_befehle_ein"):
            return (0, "'%s' verlangt bei diesem Fahrzeug die S-PIN. Reiter Einstellungen, Haken "
                       "'Befehle mit S-PIN erlauben'." % operation, {"vin": vin})
        z = zugang()
        if not z["spin"]:
            return (0, "'%s' verlangt bei diesem Fahrzeug die S-PIN, %s. Reiter Einstellungen, Abschnitt Zugang."
                    % (operation, "die gespeicherte ist ungueltig (nicht 4 Ziffern)" if z["spin_ungueltig"]
                       else "es ist keine eingetragen"), {"vin": vin})
        koerper = dict(koerper or {})
        koerper["spin"] = z["spin"]

    wert_text = befehl_wert_text(b)
    erlaubt, grund = _BREMSE.befehl_erlaubt(cfg, f"{aktion}@{vin}", wert_text)
    if not erlaubt:
        return (0, grund, {"vin": vin})
    erlaubt, grund = _KONTINGENT.erlaubt(vin, "befehl")
    if not erlaubt:
        return (0, grund, {"vin": vin})

    await im_faden(api.befehl, methode, vin, teil, koerper)
    zusatz = {"vin": vin}
    if aktion == "klima_start":
        zusatz["temp"] = wert
    elif aktion == "ladegrenze":
        zusatz["prozent"] = wert
    elif aktion == "standheizung_start":
        zusatz.update({k: b[k] for k in ("dauer", "modus", "temp") if b.get(k) not in (None, "")})
    nachsatz = " Skoda hat den Auftrag angenommen; ob das Fahrzeug ihn ausfuehrt, zeigt der naechste Abruf."
    return (1, (satz % wert if "%s" in satz else satz) + nachsatz, zusatz)


def befehl_fehler_vermerken(err: Exception, vin) -> None:
    if isinstance(err, ApiFehler):
        api_sperre_vermerken(err, vin)


async def warteschlange(api, vins: list[str], cfg: dict) -> bool:
    """Arbeitet alle vorliegenden Befehle ab. True, wenn ein Sofortabruf angefordert wurde."""
    ORDNER_BEFEHLE.mkdir(parents=True, exist_ok=True)
    sofort = False
    offen = sorted(ORDNER_BEFEHLE.glob("*.json"))
    if len(offen) > GRENZE_BEFEHLE_JE_LAUF:
        melde_gebremst("befehlsstau",
                       f"{len(offen)} Befehle liegen in der Warteschlange. Es werden "
                       f"{GRENZE_BEFEHLE_JE_LAUF} je Sekunde abgearbeitet, der Rest "
                       f"in den naechsten Laeufen.", 600)
    for datei in offen[:GRENZE_BEFEHLE_JE_LAUF]:
        b = json_lesen(datei)
        kennung = datei.stem
        try:
            datei.unlink()
        except OSError as err:
            melde_gebremst(f"unlink_{kennung}",
                           f"Befehlsdatei {datei.name} liess sich nicht entfernen ({err}) - "
                           f"der Befehl wird NICHT ausgefuehrt. Rechte auf "
                           f"{ORDNER_BEFEHLE} pruefen.", 300)
            continue
        if not b:
            antwort_schreiben(kennung, 0, "Befehlsdatei war leer oder unlesbar.")
            continue
        gueltig = b.get("gueltig_bis")
        if gueltig is None:
            gueltig = ganz(b.get("ts"), 0) + VERFALL_BEFEHL
        if time.time() > ganz(gueltig, 0):
            alter = int(time.time() - ganz(b.get("ts"), 0))
            antwort_schreiben(kennung, 0,
                              f"Der Befehl ist verfallen - er lag {alter} s in der "
                              f"Warteschlange und wird nicht mehr ausgefuehrt.")
            _LOG.info("Befehl %s (%s) verfallen, Alter %s s.", kennung, b.get("aktion"), alter)
            continue
        try:
            ok, meldung, zusatz = await asyncio.wait_for(
                befehl_ausfuehren(api, vins, cfg, b), timeout=GRENZE_BEFEHL + 5)
        except Exception as err:  # noqa: BLE001
            befehl_fehler_vermerken(err, vin_waehlen(vins, b.get("fahrzeug")) if vins else None)
            ok, meldung, zusatz = 0, fehlertext(err), {}
        if ok == 1 and zusatz.get("vin"):
            _BREMSE.befehl_buchen(f"{b.get('aktion')}@{zusatz['vin']}", befehl_wert_text(b))
        antwort_schreiben(kennung, ok, meldung, zusatz)
        _LOG.info("Befehl %s (%s): ok=%s %s", kennung, b.get("aktion"), ok, meldung)
        if b.get("aktion") == "abruf" and ok:
            sofort = True
    return sofort


# ---------------------------------------------------------------------------
# Abruf eines Fahrzeugs: EINE Anfrage GET /api/v1/vehicles/{vin}. Teile, die
# Skoda nicht liefern konnte, stehen in 'errors' und kommen nach 'ausfaelle';
# ihre Felder bleiben unbekannt.
# ---------------------------------------------------------------------------
_STAMM: dict = {}
_SCHLUESSEL_GESPERRT: dict = {}
_VIN_GESPERRT: dict = {}
TEIL_ALS = {"charging": "laden", "airConditioning": "klima", "parkingPosition": "position",
            "status": "status", "fuelStatus": "reichweite", "odometer": "kilometerstand"}


def api_sperre_vermerken(err: ApiFehler, vin=None) -> None:
    """401: kein Abruf mehr mit diesem Schluessel; 403 api-key-not-authorized: nicht mehr fuer diese VIN."""
    z = zugang()
    kennung = schluessel_kennung(z["api_schluessel"])
    if err.status == 401:
        if _SCHLUESSEL_GESPERRT.get("kennung") != kennung:
            _LOG.error("%s", api_fehlertext(err))
        _SCHLUESSEL_GESPERRT.update({"kennung": kennung, "text": api_fehlertext(err), "art": err.art or "401"})
    elif err.status == 403 and err.art == "api-key-not-authorized" and vin:
        if _VIN_GESPERRT.get(vin, ("", ""))[0] != kennung:
            _LOG.error("%s: %s", vin_kurz(vin), api_fehlertext(err))
        _VIN_GESPERRT[vin] = (kennung, api_fehlertext(err))


def sperren_pruefen(kennung: str) -> None:
    """Ein neu eingetragener Schluessel hebt die Sperren auf."""
    if _SCHLUESSEL_GESPERRT and _SCHLUESSEL_GESPERRT.get("kennung") != kennung:
        _LOG.info("Ein anderer API-Schluessel ist eingetragen - der Dienst fragt wieder ab.")
        _SCHLUESSEL_GESPERRT.clear()
    for vin in [v for v, (k, _t) in _VIN_GESPERRT.items() if k != kennung]:
        _VIN_GESPERRT.pop(vin, None)


async def fahrzeug_abrufen(api, vin: str, cfg: dict) -> dict:
    antwort = await asyncio.wait_for(im_faden(api.fahrzeug, vin), timeout=GRENZE_ABRUF + 5)
    v = antwort.get("vehicle") or {}
    d: dict = {"vin": vin}
    ausfaelle: dict[str, str] = {}
    for e in antwort.get("errors") or []:
        if isinstance(e, dict) and e.get("type"):
            ausfaelle[kurztext(e.get("type"), 60)] = kurztext(e.get("description") or e.get("type"))
    geliefert: list[str] = []
    d.update(abbild_info(v))
    if isinstance(v.get("fuelStatus"), dict):
        geliefert.append("reichweite")
        d.update(abbild_reichweite(v["fuelStatus"]))
    if isinstance(v.get("status"), dict):
        geliefert.append("status")
        d.update(abbild_status(v["status"]))
    if isinstance(v.get("charging"), dict):
        geliefert.append("laden")
        d.update({k: w for k, w in abbild_laden(v["charging"]).items() if w is not None and w != ""})
    if isinstance(v.get("airConditioning"), dict):
        geliefert.append("klima")
        d.update(abbild_klima(v["airConditioning"]))
    if isinstance(v.get("parkingPosition"), dict):
        geliefert.append("position")
        d.update(abbild_position(v["parkingPosition"]))
    if isinstance(v.get("odometer"), dict):
        d["kilometerstand"] = zahl(feld(v, "odometer", "mileageInKm"))
    if isinstance(v.get("auxiliaryHeating"), dict):
        geliefert.append("standheizung")
        d.update(abbild_standheizung(v["auxiliaryHeating"]))
    if isinstance(v.get("activeVentilation"), dict):
        d["lueftung_zustand"] = text(feld(v, "activeVentilation", "state"))
    if isinstance(v.get("operations"), list):
        _STAMM.setdefault(vin, {})["operationen"] = abbild_operationen(v["operations"])
        d["operationen"] = sorted(_STAMM[vin]["operationen"])

    d["heim_entfernung_m"] = entfernung_m(
        d.get("breite"), d.get("laenge"), cfg.get("heim_breite"), cfg.get("heim_laenge"))
    d["zuhause"] = (None if d["heim_entfernung_m"] is None
                    else (1 if d["heim_entfernung_m"] <= ganz(cfg.get("heim_radius"), 150) else 0))
    lg = _KONTINGENT.lage(vin)
    d["kontingent"] = lg["rest"]
    d["ausfaelle"] = ausfaelle
    d["geliefert"] = geliefert
    d["ok"] = 1 if ("status" in geliefert or "reichweite" in geliefert or "laden" in geliefert) else 0
    if not d["ok"]:
        ausfaelle.setdefault("antwort", "Die Antwort traegt weder Status noch Reichweite noch Laden.")
    d["ausfaelle_n"] = len(ausfaelle)
    return d


# ---------------------------------------------------------------------------
# Abbild schreiben
# ---------------------------------------------------------------------------
MQTT_FELDER = (
    "soc", "reichweite_km", "tank_prozent", "kilometerstand", "verriegelt",
    "tueren_offen", "fenster_offen", "licht_an", "kofferraum_offen",
    "motorhaube_offen", "klima_an", "zieltemperatur",
    "scheibe_vorn", "scheibe_hinten", "laedt", "ladeleistung_kw", "restzeit_min",
    "ladegrenze", "kabel_verbunden", "breite", "laenge", "in_bewegung",
    # Ergaenzt 0.9.13. Beide gibt der Lade-Endpunkt aus (TEMPO, REICHWBAT);
    # ueber MQTT waren sie bis dahin nicht zu bekommen - wer den MQTT-Weg
    # statt des Endpunkts nutzt, bekam sie also gar nicht.
    "ladetempo_kmh", "reichweite_batterie_km",
    # Und der Geofence, sofern eingerichtet.
    "zuhause", "heim_entfernung_m",
    # Gruppe 41 (0.9.34): Vorklimatisierung (0 nichts, 1 gesendet, 2 mild, 3 Wiederholung,
    # 4 wartet auf Anwesenheit, -1 gescheitert) und Kosten/Preis der letzten Ladung zu Hause
    # (-1 ohne Aussage). Sie stehen nicht im Abbild; g41_wert() liefert sie.
    "vorklima", "ladung_kosten", "ladung_preis",
    # Nachtrag 4 (29.10.2026): Restminuten bis die Klimatisierung die Zieltemperatur erreicht
    # (aus ziel_erreicht_um; -1 ohne Aussage, 0 nach dem Ende). Nicht im Abbild.
    "klima_restzeit_min",
    "kontingent",
    "standheizung_an", "standheizung_dauer_s", "standheizung_zieltemperatur", "standheizung_restzeit_min",
)

# Textthemen. Sie stehen getrennt, weil eine LEERE Nutzlast mit 'retain' ein
# behaltenes Thema loescht - ein leerer Text wird deshalb gar nicht gesendet.
MQTT_TEXTFELDER = (
    "kennzeichen", "ladezustand", "klima_zustand", "adresse",
    "standheizung_zustand", "standheizung_modus",
)

# Seit 0.9.57 ohne Quelle (die MySkoda Public API liefert sie nicht). Sie bleiben eigene Themen fuer das
# Abraeumen; die behaltenen gehen einmal je Dienststart als "-" hinaus.
MQTT_ENTFALLEN = (
    "modell", "aussentemperatur", "warnleuchten", "warnleuchten_text", "inspektion_tage", "inspektion_km",
    "oelservice_tage", "oelservice_km", "erreichbar", "zuendung_an",
)
_ENTFALLEN_GERAEUMT: dict = {}


# Die Signalthemen JE FAHRZEUG (M3, Durchgang 01.10.2026; Nr. 26, Nr. 4):
# fahrzeugN/ok (1 = der letzte Abruf dieses Fahrzeugs ist gelungen) und
# fahrzeugN/ts (Zeitstempel seines letzten Erfolgs). Beide fluechtig - "ok" und
# "ts" stehen in MQTT_OHNE_RETAIN - und beide in JEDEM Durchgang. Damit ist der
# MQTT-Weg dem Endpunkt gleichwertig, der OK und ALTER je Fahrzeug fuehrt. Neue
# Namen, keine umgedeutete alte (Hausregeln, Abschnitt 4).
MQTT_SIGNALFELDER = (
    "ok", "ts",
)

# Zustaende ohne Aussage (M1/M2, Entscheidung 5 und Nr. 8): liefert ein
# GELUNGENER Abruf des zugehoerigen Endpunkts das Feld nicht, geht einmal "-"
# retained hinaus - nie eine leere Nutzlast und nie der stehenbleibende Altwert.
# Gemessen bis 0.9.28: warnleuchten_text blieb nach dem Erloeschen der Leuchte
# auf "ENGINE", zuhause bei einer Position ohne Fahrzeugeintrag auf 1
# (skoda_agenten/mqtt/_agent/messung_1.txt, W2 und Z2).
OHNE_AUSSAGE = {
    "ladezustand": "laden",
    "klima_zustand": "klima",
    "adresse": "position",
    "breite": "position",
    "laenge": "position",
    "zuhause": "position",
    "heim_entfernung_m": "position",
    "standheizung_zustand": "standheizung",
    "standheizung_an": "standheizung",
    "standheizung_modus": "standheizung",
    "standheizung_dauer_s": "standheizung",
    "standheizung_zieltemperatur": "standheizung",
}
# Nur Aenderungen, der volle Satz alle 30 Minuten (M7, Nr. 26). Lebenszeichen
# und fahrzeugN/ok, fahrzeugN/ts gehen in jedem Durchgang hinaus.
VOLLSATZ_SEKUNDEN = 1800
_MQTT_GESENDET: dict[str, tuple] = {}
_MQTT_VOLL = {"ts": 0.0}


# ---------------------------------------------------------------------------
# Gruppe 41, Nachtrag 4 (29.10.2026) - Restminuten und die -1-Regel
#
# RESTMINUTEN: Skoda liefert fuer das Laden die Minuten selbst (restzeit_min, seit jeher). Fuer die
# Klimatisierung fuehrt das Abbild eine Endzeit (ziel_erreicht_um, Unix-Zeit); die Minuten bis dahin gehen jetzt
# als klima_restzeit_min hinaus - gleich benannt wie bei Audi und VW. Ganze Minuten (aufgerundet), >= 0; ohne
# Aussage -1; liegt das Ende in der Vergangenheit 0. Beim Abruf gerechnet und je Minute aus g41_takt()
# nachgefuehrt (restminuten_nachfuehren()); bei einer Stoerung nicht.
#
# -1-REGEL (wie BYD 0.9.29; Regeln/07 "MinVal=-1 fuer Felder, die -1 als nicht bekannt senden"): ein MESSWERT
# (fluechtig nach MQTT_OHNE_RETAIN, Zahl), fuer den ein gelieferter Endpunkt keine Aussage hat, geht als -1 hinaus.
# Bis hier ging er gar nicht, und in Loxone stand der letzte Wert und sah gemessen aus. aussentemperatur -999 (-1
# Grad ist eine echte Temperatur). Hat der Endpunkt nicht geliefert, bleibt der Altwert stehen wie bisher.
# Zustaende ohne Aussage bleiben "-" (OHNE_AUSSAGE) bzw. ungesendet, Texte unveraendert. Nur MQTT.
# ---------------------------------------------------------------------------
MQTT_FEHLWERT = {"aussentemperatur": -999}
MQTT_MESSWERT_ENDPUNKT = {
    "ladeleistung_kw": "laden", "ladetempo_kmh": "laden", "restzeit_min": "laden",
    "klima_restzeit_min": "klima",
    "standheizung_restzeit_min": "standheizung",
}
# Aussagen des Dienstes - die Regel laesst sie in Ruhe. vorklima traegt -1 schon als "gescheitert".
MQTT_OHNE_FEHLWERT = ("ok", "ts", "vorklima")
RESTMIN_QUELLE = {"klima_restzeit_min": "ziel_erreicht_um", "standheizung_restzeit_min": "standheizung_ziel_um"}
_RESTMIN = {"quelle": {}, "gesendet": {}}


def restminuten(ende, jetzt: float) -> int:
    """Ganze Minuten bis 'ende' (Unix-Zeit), aufgerundet; 0 nach dem Ende, -1 ohne Aussage (rein)."""
    if isinstance(ende, bool):
        return -1
    try:
        e = int(ende)
    except (TypeError, ValueError, OverflowError):
        return -1
    if e <= 0:
        return -1
    if e <= jetzt:
        return 0
    return int(math.ceil((e - jetzt) / 60.0))


def mqtt_messwert(feld: str, wert, geliefert=None):
    """Der Wert eines Fahrzeugthemas fuer MQTT nach der -1-Regel (rein). None heisst: nicht senden."""
    if wert is not None and not (isinstance(wert, str) and wert.strip() == ""):
        return wert
    if feld not in MQTT_FELDER or not mqtt_ohne_retain(feld) or feld in MQTT_OHNE_FEHLWERT:
        return None
    ep = MQTT_MESSWERT_ENDPUNKT.get(feld, "")
    if ep and ep not in (geliefert or []):
        return None             # Endpunkt hat nicht geliefert: der Altwert bleibt stehen
    return MQTT_FEHLWERT.get(feld, -1)


def restminuten_nachfuehren(cfg: dict, jetzt=None) -> tuple:
    """Je Minute aus g41_takt(): klima_restzeit_min aus der zuletzt gemeldeten Endzeit neu rechnen und nur
    Geaendertes senden; der Aenderungsfilter (_MQTT_GESENDET) erfaehrt es. Bei einer Stoerung leer."""
    if not cfg.get("mqtt_ein") or not _RESTMIN["quelle"]:
        return (0, 0)
    jetzt = time.time() if jetzt is None else jetzt
    p = {}
    for nummer, q in _RESTMIN["quelle"].items():
        for thema, ende in q.items():
            k = "fahrzeug%s/%s" % (nummer, thema)
            w = restminuten(ende, jetzt)
            if _RESTMIN["gesendet"].get(k) != w:
                p[k] = w
    if not p:
        return (0, 0)
    _RESTMIN["gesendet"].update(p)
    praefix = thema_saeubern(cfg.get("mqtt_topic"))
    retain = 1 if cfg.get("mqtt_retain") else 0
    versucht, schlecht = mqtt_senden(p, praefix, retain)
    mqtt_gesendet_merken(p, praefix, retain, False, versucht, schlecht)
    return (versucht, schlecht)


def mqtt_fahrzeugpaare(nummer, f: dict, cfg: dict) -> dict:
    """Die Themen EINES Fahrzeugs (M1-M3).

    Ein Fahrzeug mit ok = 0 bekommt nur sein Signal: die Zustaende bleiben
    retained stehen, Messwerte mit Zeitbezug gehen nicht neu hinaus (bis 0.9.28
    gingen seine Altwerte in jedem Lauf frisch aussehend hinaus - gemessen
    "ladeleistung_kw 11.0" eines seit 24 h ausgefallenen Wagens).
    """
    p = {f"fahrzeug{nummer}/ok": 1 if f.get("ok") else 0,
         f"fahrzeug{nummer}/ts": ganz(f.get("ts"), 0)}
    if not f.get("ok"):
        return p
    geliefert = f.get("geliefert") or []
    heim = cfg.get("heim_breite") not in ("", None) and cfg.get("heim_laenge") not in ("", None)
    for feld in MQTT_FELDER + MQTT_TEXTFELDER:
        if feld in RESTMIN_QUELLE:
            # Nachtrag 4: aus der Endzeit der Klimatisierung bzw. Standheizung (nicht im Abbild).
            ende = f.get(RESTMIN_QUELLE[feld])
            w = None if ende is None else restminuten(ende, time.time())
        else:
            w = g41_wert(nummer, feld, f)
        if w is None or str(w).strip() == "":
            m = mqtt_messwert(feld, None, geliefert)
            if m is not None:
                # Nachtrag 4: Messwert ohne Aussage -> -1 (Temperatur -999).
                p[f"fahrzeug{nummer}/{feld}"] = m
                continue
            ep = OHNE_AUSSAGE.get(feld)
            if not ep or ep not in geliefert:
                continue
            if feld in ("zuhause", "heim_entfernung_m") and not heim:
                # Ohne Heimatort gibt es diese beiden Aussagen gar nicht.
                continue
            w = "-"
        p[f"fahrzeug{nummer}/{feld}"] = w
    return p


def mqtt_entfernt_paare(entfernt) -> dict:
    """M4: die retained Themen eines entfernten Fahrzeugs einmal auf "-"."""
    p = {}
    for nr in entfernt or []:
        for feld in MQTT_FELDER + MQTT_TEXTFELDER:
            if not mqtt_ohne_retain(feld):
                p[f"fahrzeug{nr}/{feld}"] = "-"
    return p


def mqtt_entfallen_paare(nummern, praefix: str) -> dict:
    """Die behaltenen Themen ohne Quelle (MQTT_ENTFALLEN) einmal je Dienststart und Fahrzeug auf "-"."""
    p = {}
    for nr in nummern or []:
        if _ENTFALLEN_GERAEUMT.get(praefix + "/" + str(nr)):
            continue
        _ENTFALLEN_GERAEUMT[praefix + "/" + str(nr)] = 1
        for feld in MQTT_ENTFALLEN:
            if not mqtt_ohne_retain(feld):
                p[f"fahrzeug{nr}/{feld}"] = "-"
    return p


def mqtt_aenderungen(immer: dict, fahrzeug: dict, praefix: str, retain: int) -> tuple:
    """Was in diesem Durchgang hinausgeht (M7): 'immer' ganz, aus 'fahrzeug'
    nur, was sich gegenueber dem zuletzt Gesendeten geaendert hat - es sei
    denn, der Vollsatz ist faellig. Rueckgabe (paare, vollsatz)."""
    voll = time.time() - _MQTT_VOLL["ts"] >= VOLLSATZ_SEKUNDEN
    aus = dict(immer)
    for k, v in fahrzeug.items():
        if v is None:
            continue
        signal = k.rsplit("/", 1)[-1] in MQTT_SIGNALFELDER
        stand = (mqtt_wert_saeubern(v), 1 if (retain and not mqtt_ohne_retain(k)) else 0)
        if voll or signal or _MQTT_GESENDET.get(f"{praefix}/{k}") != stand:
            aus[k] = v
    return aus, voll


def mqtt_gesendet_merken(paare: dict, praefix: str, retain: int, voll: bool,
                         versucht: int, schlecht: int) -> None:
    """Erst merken, wenn wirklich etwas hinausging - sonst ginge nach einem
    fehlenden UDP-Port eine Aenderung erst mit dem naechsten Vollsatz hinaus."""
    if versucht <= 0 or schlecht:
        return
    for k, v in paare.items():
        if v is None:
            continue
        _MQTT_GESENDET[f"{praefix}/{k}"] = (mqtt_wert_saeubern(v),
                                            1 if (retain and not mqtt_ohne_retain(k)) else 0)
    if voll:
        _MQTT_VOLL["ts"] = time.time()


def mqtt_praefix_pflegen(cfg: dict, warten: float = 3.0) -> list:
    """Altes Praefix vormerken und am Broker abraeumen (M5, Nr. 26).

    Bis 0.9.28 raeumte der Reiter MQTT beim Praefixwechsel, bei "MQTT aus" und
    bei "Werte behalten aus" nichts ab und merkte sich kein altes Praefix;
    mqtt_leeren() leerte bei der Deinstallation nur das aktuelle (gemessen:
    89 Loeschbefehle unter auto/skoda/, 0 unter skoda/). Jetzt fuehrt
    zustand.json, unter welchem Praefix zuletzt retained gesendet wurde
    ('mqtt_retain_praefix'), und die noch abzuraeumenden ('mqtt_vorgemerkt').
    zustand.json uebersteht jedes Upgrade (preupgrade.sh rettet sie), und die
    Deinstallation leert alle vorgemerkten. Abgeraeumt wird am Broker mit
    Nachlesen (_broker_leeren); ein Fehlschlag bleibt vorgemerkt und wird
    stuendlich erneut versucht. Rueckgabe: die noch vorgemerkten Praefixe.
    """
    z = json_lesen(DATEI_ZUSTAND)
    aktiv = cfg.get("mqtt_ein") and cfg.get("mqtt_retain")
    jetzt_p = thema_saeubern(cfg.get("mqtt_topic")) if aktiv else ""
    vorher = z.get("mqtt_retain_praefix")
    if not isinstance(vorher, str):
        # Erster Lauf nach dem Update: was frueher galt, weiss niemand.
        vorher = jetzt_p
    liste = [p for p in (z.get("mqtt_vorgemerkt") or []) if isinstance(p, str) and p]
    neu_dazu = False
    if vorher and vorher != jetzt_p and vorher not in liste:
        liste.append(vorher)
        neu_dazu = True
        _LOG.info("MQTT: retained Werte unter '%s/' zum Abraeumen vorgemerkt (%s).", vorher,
                  "Praefix gewechselt" if jetzt_p else
                  ("MQTT aus" if not cfg.get("mqtt_ein") else "Werte behalten aus"))
    liste = [p for p in liste if p != jetzt_p]
    versuch = ganz(z.get("mqtt_vormerk_versuch"), 0)
    if liste and (neu_dazu or time.time() - versuch >= 3600):
        rest = []
        for p in liste:
            erg = _broker_leeren(p, lambda t, p=p: bool(mqtt_eigenes_thema(p, t)), warten)
            if erg["rc"] == 0:
                _LOG.info("MQTT: unter '%s/' %d retained Themen am Broker geloescht und "
                          "nachgelesen.", p, len(erg["geleert"]))
            else:
                rest.append(p)
                melde_gebremst("mqtt_vorgemerkt_" + p,
                               f"MQTT: retained Werte unter '{p}/' liessen sich noch nicht "
                               f"abraeumen - {erg['grund'] or 'es blieb etwas stehen'}. Sie "
                               f"bleiben vorgemerkt (auch fuer die Deinstallation).",
                               86400 if erg.get("ohne_paho") else 3600)
        liste = rest
        versuch = int(time.time()) if rest else 0
    if (z.get("mqtt_retain_praefix") != jetzt_p or z.get("mqtt_vorgemerkt") != liste
            or ganz(z.get("mqtt_vormerk_versuch"), 0) != versuch):
        zustand_schreiben(mqtt_retain_praefix=jetzt_p, mqtt_vorgemerkt=liste,
                          mqtt_vormerk_versuch=versuch)
    return liste


def zaehler_naechster() -> int:
    """Eine Zahl, die bei jedem Durchgang um eins waechst und bei 1000 umlaeuft.

    Sie ueberlebt einen Neustart, weil sie in der Zustandsdatei steht - sonst
    saehe der Miniserver nach jedem Neustart des Dienstes eine 0 und koennte
    Stillstand nicht von Neubeginn unterscheiden.
    """
    z = ganz(json_lesen(DATEI_ZUSTAND).get("zaehler"), -1)
    return (z + 1) % 1000


def entfernung_m(b1, l1, b2, l2):
    """Luftlinie zwischen zwei Koordinaten in Metern, oder None.

    Haversine auf der Kugel mit 6371 km. Fuer die Frage "steht das Auto zu
    Hause" ist der Unterschied zum Ellipsoid bedeutungslos - er liegt bei
    wenigen Metern auf hundert Kilometern.
    """
    for w in (b1, l1, b2, l2):
        if w is None or w == "":
            return None
    try:
        # math steht im Kopf dieser Datei; der zweite Import hier war ein
        # Rest und hat nichts bewirkt.
        p1, p2 = math.radians(float(b1)), math.radians(float(b2))
        dp = p2 - p1
        dl = math.radians(float(l2) - float(l1))
        a = (math.sin(dp / 2) ** 2
             + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2)
        return int(round(2 * 6371000 * math.asin(min(1.0, math.sqrt(a)))))
    except (TypeError, ValueError, OverflowError):
        return None


def lebenszeichen_senden(paare: dict, praefix: str, retain: int) -> tuple[int, int]:
    """mqtt_senden() mit dem einmaligen Abraeumen der Altwerte.

    ERST abraeumen, DANN senden: der Broker reicht die Loeschung an das
    Gateway weiter, das Gateway als leeren Wert an den Miniserver (Regeln/07,
    am Geraet gemessen 06.09.2026) - der gueltige Wert muss unmittelbar
    hinterher. Das leistet der mqtt_senden()-Aufruf im selben Durchgang.

    Abgeraeumt wird AUCH bei "Werte behalten" aus: der Altwert stammt aus der
    Zeit, als der Schalter an war, und ein fluechtiges publish ersetzt ihn
    nicht. Der Merker 'retain_altlast' steht in zustand.json (preupgrade.sh
    rettet die Datei ueber jedes Upgrade) und faellt erst, wenn das Nachlesen
    am Broker nichts mehr findet. Bis 0.9.24 hing der Merker
    'retain_geraeumt' am blossen sendto() eines UDP-Datagramms; verwarf das
    Gateway es, stand der Altwert trotz Merker (in WSL gemessen 24.09.2026,
    Pruefung-Skoda-Connect-NG-0.9.25, Faelle A3 und A4). Jener Merker
    wird nicht gelesen (Fall A8).
    """
    try:
        mqtt_altlast_abraeumen(praefix)
    except Exception as err:  # noqa: BLE001
        melde_gebremst("retain_altlast",
                       f"MQTT: Abraeumen der Altwerte uebersprungen ({fehlertext(err)}).")
    return mqtt_senden(paare, praefix, retain)


def abbild_schreiben(stand: dict, cfg: dict, ok: int, fehler: str = "",
                     fehler_folge: int = 0, zaehler: int = 0, empfehlung=None,
                     entfernt=None, schluessel_ablauf=None) -> dict:
    """Schreibt den Zwischenspeicher.

    Wichtig: bei einem fehlgeschlagenen Abruf bleiben die zuletzt gueltigen
    Werte stehen, und der Zeitstempel wird NICHT aufgefrischt. Beides mit
    Absicht.

    Wuerde man die Werte loeschen, meldete der Endpunkt ploetzlich
    FAHRZEUG_UNBEKANNT, obwohl nur eine Anfrage schiefgegangen ist. Wuerde man
    den Zeitstempel auffrischen, bliebe ALTER klein - und genau daran haengt
    die Ausfallerkennung in Loxone. So waechst ALTER bei einer Stoerung
    weiter, und der Miniserver merkt sie.
    """
    fahrzeuge = stand.get("fahrzeuge") or {}
    lox = {
        "ok": ok,
        "fehler": fehler,
        "fehler_folge": int(fehler_folge),
        "zaehler": int(zaehler),
        "empfehlung": empfehlung,
        "letzter_versuch": int(time.time()),
        "anzahl_fahrzeuge": len(fahrzeuge),
        "fahrzeuge": fahrzeuge,
        "schluessel_ablauf": int(schluessel_ablauf or 0),
    }
    if stand.get("ts"):
        lox["ts"] = int(stand["ts"])
    json_schreiben(DATEI_LOXONE, lox, rechte=0o600)

    # Vollstaendiges Abbild fuer die Fehlersuche. Zugangsdaten stehen hier
    # nicht drin - die fuehrt die Bibliothek getrennt.
    # DER ZEITSTEMPEL IST DER DES STANDES, nicht der der Schreibung.
    # Bis 0.9.14 bekam cache.json in JEDEM Lauf ein frisches "ts" - auch bei
    # ok=0 und mit den ALTEN Fahrzeugwerten daneben. Drei Zeilen weiter oben
    # steht die Begruendung, warum genau das nicht sein darf. Wer die Datei
    # zur Fehlersuche aufschlaegt, liest sonst ein Alter, das es nicht gibt.
    # 0600 seit dem Durchgang 01.10.2026 (C4): beide Dateien tragen Standort
    # und Anschrift des Wagens.
    json_schreiben(DATEI_CACHE, {"ts": int(stand.get("ts") or 0), "ok": ok,
                                 "geschrieben": int(time.time()),
                                 "fehler": fehler, "fahrzeuge": fahrzeuge}, rechte=0o600)

    praefix = thema_saeubern(cfg.get("mqtt_topic"))
    retain = 1 if cfg.get("mqtt_retain") else 0

    # DAS LEBENSZEICHEN - immer, auch bei einer Stoerung.
    #
    # Ein virtueller Eingang behaelt seinen letzten Wert, mit Retain sogar
    # ueber jeden Neustart des Miniservers hinweg. Bis 0.9.12 ging bei einer
    # Stoerung nur "ok" hinaus, und ueber MQTT gab es weder Zeitstempel noch
    # Alter: ein reiner MQTT-Anwender konnte einen Ausfall grundsaetzlich
    # nicht erkennen. Auf dem HTTP-Weg leistet das ALTER; hier braucht es ts.
    #
    # Der ZAEHLER beantwortet, was der Zeitstempel nicht kann: ein Raspberry
    # ohne Echtzeituhr springt beim ersten Zeitabgleich, ein Alter kann danach
    # negativ oder stundenlang sein, obwohl alles laeuft. Eine umlaufende Zahl
    # nicht.
    #
    # status/dienst steht bewusst NICHT hier: ob der Dauerlaeufer laeuft, misst
    # der Cron-Lauf (skoda.py --wachzeichen). Ein Dienst, der seinen eigenen
    # Tod melden soll, ist der falsche Zeuge.
    lebenszeichen = {
        "status/ok": ok,
        "status/ts": int(stand.get("ts") or 0),
        "status/zaehler": int(zaehler),
        "status/fehler_folge": int(fehler_folge),
        "status/fehlertext": fehler if fehler else "-",
        # Die beiden alten Themen bleiben stehen: auf ihnen liegen in
        # bestehenden Anlagen virtuelle Eingaenge. Sie wegzunehmen waere eine
        # stille Aenderung an einer fremden Loxone-Konfiguration.
        "ok": ok,
        "fahrzeuge": len(fahrzeuge),
    }
    if empfehlung is not None:
        lebenszeichen["empfehlung"] = empfehlung
    if schluessel_ablauf:
        lebenszeichen["status/schluessel_ablauf"] = int(schluessel_ablauf)
        lebenszeichen["status/schluessel_tage"] = schluessel_tage(schluessel_ablauf)
    if cfg.get("mqtt_ein"):
        lebenszeichen.update(mqtt_entfallen_paare(sorted(fahrzeuge), praefix))
    if not ok:
        _RESTMIN["quelle"] = {}     # Nachtrag 4: bei einer Stoerung nichts nachfuehren
        # Bei einer Stoerung nur das Lebenszeichen senden. Die alten Messwerte
        # erneut zu veroeffentlichen liesse sie frisch aussehen. Dazu das Signal
        # je Fahrzeug (M3) und das "-" fuer ein entferntes Fahrzeug (M4) - die
        # Fahrzeugliste kann in einem sonst gescheiterten Lauf gekommen sein.
        if cfg.get("mqtt_ein"):
            paare = dict(lebenszeichen)
            for nummer, f in fahrzeuge.items():
                paare[f"fahrzeug{nummer}/ok"] = 0
                paare[f"fahrzeug{nummer}/ts"] = ganz(f.get("ts"), 0)
            paare.update(mqtt_entfernt_paare(entfernt))
            versucht, schlecht = lebenszeichen_senden(paare, praefix, retain)
            lox["mqtt_versucht"], lox["mqtt_schlecht"] = versucht, schlecht
            json_schreiben(DATEI_LOXONE, lox, rechte=0o600)
        return lox

    try:
        verlauf_aufraeumen(cfg["verlauf_tage"])
    except (OSError, TypeError, ValueError):
        pass

    for nummer, f in fahrzeuge.items():
        try:
            ladung_buchen(str(nummer), f, cfg)
        except (TypeError, ValueError, KeyError) as err:
            melde_gebremst("ladung_buchen", f"Ladeprotokoll: {err}", 3600)
        try:
            verlauf_anhaengen(int(nummer), f.get("soc"), f.get("reichweite_km"),
                              cfg["verlauf_tage"], f.get("tank_prozent"))
        except (TypeError, ValueError):
            pass

    if cfg.get("mqtt_ein"):
        # M1-M4 und M7 (Durchgang 01.10.2026): je Fahrzeug mqtt_fahrzeugpaare(),
        # gesendet wird nur, was sich geaendert hat, der volle Satz alle 30 min.
        immer = dict(lebenszeichen)
        immer.update(mqtt_entfernt_paare(entfernt))
        fz_paare: dict = {}
        for nummer, f in fahrzeuge.items():
            fz_paare.update(mqtt_fahrzeugpaare(nummer, f, cfg))
        # Nachtrag 4: Endzeiten fuer das Nachfuehren je Minute (nur Fahrzeuge mit ok 1).
        _RESTMIN["quelle"] = {str(nr): {th: f.get(q) for th, q in RESTMIN_QUELLE.items() if f.get(q) is not None}
                              for nr, f in fahrzeuge.items()
                              if f.get("ok") and any(f.get(q) is not None for q in RESTMIN_QUELLE.values())}
        _RESTMIN["gesendet"] = {k: v for k, v in fz_paare.items()
                                if k.rsplit("/", 1)[-1] in RESTMIN_QUELLE}
        paare, voll = mqtt_aenderungen(immer, fz_paare, praefix, retain)
        versucht, schlecht = lebenszeichen_senden(paare, praefix, retain)
        mqtt_gesendet_merken(paare, praefix, retain, voll, versucht, schlecht)
        lox["mqtt_versucht"], lox["mqtt_schlecht"] = versucht, schlecht
        json_schreiben(DATEI_LOXONE, lox, rechte=0o600)

    return lox


def nummern_zuordnen(vins: list) -> dict:
    """Welche Fahrzeugnummer gehoert zu welcher VIN?

    ANGELEGT 01.09.2026. Bis dahin entstand die Nummer aus der POSITION in
    sorted(vins) - "fuer i, vin in enumerate(vins, start=1)". Das ist keine
    Adresse, sondern eine Reihenfolge: laesst die Skoda-Cloud voruebergehend
    die erste VIN weg (Wartung, Teilausfall, ein Wagen kurz aus dem Konto),
    rutscht das zweite Auto auf fahrzeug1. Es bekommt dann dieselben
    MQTT-Themen und dieselben virtuellen Eingaenge wie vorher der erste -
    und in Loxone steht der Ladezustand des einen Wagens unter dem Namen des
    anderen. Nichts daran meldet sich; die Zahlen sehen plausibel aus.

    Die Zuordnung liegt deshalb in zustand.json und ueberlebt einen Neustart
    wie ein Upgrade (preupgrade.sh rettet die Datei seit 0.9.15 neben den
    Ordner). Sie waechst nur: eine einmal vergebene Nummer wird nie neu
    vergeben, ein verschwundenes Fahrzeug behaelt seine.

    KEIN BRUCH FUER BESTEHENDE ANLAGEN: ist noch keine Zuordnung da, entsteht
    sie aus derselben sortierten Reihenfolge, die bisher galt. Der erste Lauf
    nach dem Update vergibt also genau die Nummern, die schon im Miniserver
    stehen.
    """
    z = json_lesen(DATEI_ZUSTAND)
    karte = z.get("vin_nummern")
    karte = {str(k): int(v) for k, v in karte.items()
             if isinstance(v, int) or (isinstance(v, str) and str(v).isdigit())} \
        if isinstance(karte, dict) else {}
    vergeben = set(karte.values())
    neu = False
    for vin in sorted(vins):
        if str(vin) in karte:
            continue
        n = 1
        while n in vergeben:
            n += 1
        karte[str(vin)] = n
        vergeben.add(n)
        neu = True
    if neu:
        zustand_schreiben(vin_nummern=karte)
    return karte


# ---------------------------------------------------------------------------
# Sprachausgabe (Nr. 36 b, Stufe 2, seit 0.9.30)
#
# Der Dienst sagt einzelne Ereignisse an - ueber die gemeinsame Sprachausgabe
# der Plugins dieses Hauses (webfrontend/html/sprachausgabe.php). Die gibt es
# nur in PHP; gesprochen wird deshalb ueber die Bruecke bin/sk_ansage.php. Der
# Auftrag geht ueber die STANDARDEINGABE, nie ueber die Kommandozeile (die
# sieht jeder in der Prozessliste), und er traegt keinen Text: den Satz baut
# die Bruecke aus der Sprachdatei. Ob und wohin gesprochen wird, entscheidet
# die Bruecke aus dem Block tts der Konfiguration (ab Werk aus). Der Dienst
# sieht dort nur nach, ob die Ausgabe aus ist - dann ruft er gar nicht erst.
#
# Angesagt wird nur ein WECHSEL, nie ein Wert im Takt (Bauform wie
# VolkswagenID 0.9.29):
#   laden_fertig   laedt 1 -> 0, Ladestand nicht nachweislich unter der Ladegrenze
#   laden_abbruch  laedt 1 -> 0 und Ladestand mehr als 1 Punkt unter der Ladegrenze,
#                  oder Ladezustand ERROR bzw. CHARGING_INTERRUPTED
#   offen          nicht in Fahrt und unverriegelt, Tuer oder Fenster offen - im
#                  zweiten Abruf in Folge
#   licht          nicht in Fahrt und Licht an - im zweiten Abruf in Folge
#   klima          Klimatisierung 1 -> 0, nicht waehrend der Fahrt
#   ausfall        der dritte gescheiterte Abruf in Folge, erst nachdem wenigstens
#                  einer gelungen ist; ohne API-Schluessel oder VIN nie
# Fehlt ein Zustand in einer Antwort, bleibt der bekannte stehen; ein offener gilt nach
# ANSAGE_VERGESSEN Antworten ohne diese Angabe als unbekannt.
# "In Fahrt" heisst: in_bewegung = 1 oder zuendung_an = 1 (abbild_verbindung()); fehlt die
# Angabe, gilt die letzte noch ANSAGE_FAHRT_S lang.
# Die erste Beobachtung eines Fahrzeugs ueberhaupt setzt nur den Ausgangsstand;
# der Stand uebersteht einen Neustart (ansage_lage.json). Jeder Anlass hat einen eigenen Haken
# (ansage_<anlass>) und eine Wiederholsperre je Anlass und Fahrzeug
# (Ansage: sprachausgabe.php, SignalBot: meldung.php), die einen Neustart des
# Dienstes ueberlebt. Haelt ein Zustand laenger an, kommt er nach der Sperre. MQTT, Loxone
# und das Abbild laufen davor und unabhaengig davon.
# ---------------------------------------------------------------------------
SKRIPT_ANSAGE = SELF / "sk_ansage.php"
ANSAGE_ANLAESSE = ("laden_fertig", "laden_abbruch", "offen", "licht", "klima", "ausfall", "kabel_vergessen")
ANSAGE_FRIST_S = 25        # Bruecke: PHP-Start plus Sprechfrist 20 s (sk_ansage_k(); Modul 1.2.1: in jedem Weg, B1)
ANSAGE_FOLGE = 2           # offen, licht: so viele Abrufe in Folge
ANSAGE_VERGESSEN = 3
ANSAGE_FAHRT_S = 1800
ANSAGE_AUSFALL_FOLGE = 3   # dieselbe Grenze wie die Bremse nach Fehlversuchen
ANSAGE_LADEN_STOERUNG = ("ERROR", "CHARGING_INTERRUPTED", "CHARGING_ERROR")
_ANSAGE_STAND: dict = {}   # je Fahrzeugnummer der zuletzt gesehene Stand
_ANSAGE_DIENST = {"ok_gesehen": False, "fehler_folge": 0}
ANSAGE_DAUERND = ("offen", "licht", "ausfall")     # Zustaende, die anhalten koennen
_ANSAGE_NOCH: dict = {}       # (Anlass, Fahrzeugnummer) -> [Daten, Beginn, Schritte]: noch nicht hinaus oder ohne Antwort der Bruecke
ANSAGE_EREIGNIS_S = 3600      # so lange ist ein Ereignis (Ende einer Ladung) noch eine Nachricht
DATEI_ANSAGE_LAGE = PDATA / "ansage_lage.json"
DATEI_ANSAGE_HALT = PDATA / "ansage_halt"      # legt "dienst.sh stop" an


def _ansage_in_fahrt(f: dict) -> bool:
    return f.get("in_bewegung") == 1 or f.get("zuendung_an") == 1


def _ansage_folge(vorher: dict, neu: dict, f: dict, anlass: str, felder: dict) -> bool:
    """Zaehlt die Abrufe in Folge, in denen eines der Felder seinen gemeldeten Wert hat, und traegt Zaehler und Felder in neu ein.
    Die erste Beobachtung zaehlt als schon gemeldet: Ein Fahrzeug, das beim Start offen steht, wird nicht angesagt.
    Rueckgabe: Ist das der Abruf, der den Anlass ausloest?"""
    for k in felder:
        neu[k] = f.get(k) if f.get(k) is not None else vorher.get(k)
    n, ohne = vorher.get(anlass, 0), anlass + "_ohne"
    offen = [k for k, w in felder.items() if neu[k] == w]
    gesehen = [k for k in offen if f.get(k) is not None]
    neu[ohne] = 0
    if _ansage_in_fahrt(f) or not offen:
        neu[anlass] = 0
    elif not gesehen:
        neu[anlass] = n
        neu[ohne] = vorher.get(ohne, 0) + any(f.get(k) is not None for k in felder)
        if neu[ohne] >= ANSAGE_VERGESSEN:
            neu.update({k: None for k in offen}, **{anlass: 0, ohne: 0})
    elif all(vorher.get(k) is None for k in gesehen):
        neu[anlass] = ANSAGE_FOLGE
    else:
        neu[anlass] = n + 1
        return neu[anlass] == ANSAGE_FOLGE
    return False


def ansage_ereignisse(nr: str, f: dict) -> list:
    """Die Anlaesse eines Fahrzeugs aus dem Vergleich mit dem zuletzt gesehenen
    Stand. Nur ein frisches Abbild (ok=1) kommt hierher. Rueckgabe: Liste von
    (anlass, daten) - daten ohne Text, nur Name, Ladestand und Ladegrenze."""
    alt = _ANSAGE_STAND.get(nr)
    vorher = alt or {}
    neu = {
        # Ein unbekannter Zustand (None) laesst den bekannten stehen.
        "laedt": f.get("laedt") if f.get("laedt") is not None else vorher.get("laedt"),
        "klima": f.get("klima_an") if f.get("klima_an") is not None else vorher.get("klima"),
    }
    jetzt = time.time()
    for k in ("in_bewegung", "zuendung_an"):
        ts = vorher.get(k + "_ts", 0)
        if f.get(k) is not None:
            ts = jetzt if f[k] == 1 else 0
        elif 0 <= jetzt - ts < ANSAGE_FAHRT_S:
            f = dict(f, **{k: 1})
        neu[k + "_ts"] = ts
    offen_neu = _ansage_folge(vorher, neu, f, "offen", {"verriegelt": 0, "tueren_offen": 1, "fenster_offen": 1})
    licht_neu = _ansage_folge(vorher, neu, f, "licht", {"licht_an": 1})
    _ANSAGE_STAND[nr] = neu
    if alt is None:
        return []
    name = str(f.get("name") or f.get("modell") or "")[:60]
    aus = []
    if vorher.get("laedt") == 1 and neu["laedt"] == 0:
        soc, grenze = f.get("soc"), f.get("ladegrenze")
        try:
            unter = soc is not None and grenze is not None and float(soc) < float(grenze) - 1
        except (TypeError, ValueError):
            unter = False
        stoerung = str(f.get("ladezustand") or "").upper() in ANSAGE_LADEN_STOERUNG
        if unter or stoerung:
            aus.append(("laden_abbruch", {"name": name,
                                          "soc": soc if unter else None,
                                          "grenze": grenze if unter else None}))
        else:
            aus.append(("laden_fertig", {"name": name, "soc": soc}))
    if offen_neu:
        aus.append(("offen", {"name": name}))
    if licht_neu:
        aus.append(("licht", {"name": name}))
    if vorher.get("klima") == 1 and neu["klima"] == 0 and not _ansage_in_fahrt(f):
        aus.append(("klima", {"name": name}))
    return aus


def ansage_ausfall(ok: int, fehler_folge: int) -> bool:
    """Ist das der Abruf, mit dem die Daten als ausgefallen gelten?"""
    d = _ANSAGE_DIENST
    vorher = d["fehler_folge"]
    d["fehler_folge"] = 0 if ok else max(vorher, d.get("vorab", 0) + fehler_folge)
    if ok:
        d.update(ok_gesehen=True, vorab=0)
        return False
    return bool(d["ok_gesehen"]) and vorher < ANSAGE_AUSFALL_FOLGE <= d["fehler_folge"]


def _ansage_aus(cfg: dict) -> bool:
    """Ist die Ausgabe aus? Nur der Modus wird angesehen (config() reicht den Block
    tts unveraendert durch); geprueft wird er in der Bruecke. Fehlt er, gilt er als an
    (ab Werk, Stamm 1.3.2); ein Objekt ohne Modus und eine Liste gelten wie in der
    Bruecke als aus."""
    t = cfg.get("tts")
    # Stamm 1.3.2: nie gespeichert heisst ab Werk an; ein gespeichertes "aus" bleibt.
    # Eine leere Liste (so schrieb das Speichern ein leeres Objekt in AudiConnect bis 0.9.41 und BYD-Autos bis
    # 0.9.39) liest die Bruecke wie einen leeren Block, also als "aus"; eine nicht leere Liste weist sie ab
    # und nimmt den Werksblock (an) - gemessen 11.11.2026. Bis zu dieser Fassung (Skoda-Connect-NG 0.9.45) rief der
    # Dienst die Bruecke bei [] vergeblich auf; sie antwortete mit ART=aus.
    if isinstance(t, list) and not t:
        return True
    return isinstance(t, dict) and t.get("mode", "aus") == "aus"


_HOERBAR = {"fuer": None, "bis": 0.0, "an": True}


def ansage_hoerbar(cfg: dict) -> bool:
    """Gibt es ein eingerichtetes Sprechziel? Entscheidet das Sprachmodul in der Bruecke; gefragt wird nach einer Aenderung der
    Einstellungen und sonst alle zehn Minuten. Ohne Antwort gilt die vorige weiter, nach einer Minute wird erneut gefragt."""
    fuer = json.dumps(cfg, sort_keys=True, default=str)
    if fuer != _HOERBAR["fuer"] or time.monotonic() >= _HOERBAR["bis"]:
        an, frist = _HOERBAR["an"], 60
        try:
            e = subprocess.run(["php", str(SKRIPT_ANSAGE), PNAME], input=b'{"frage": "hoerbar"}',
                               stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=ANSAGE_FRIST_S, check=False)
            if b"HOERBAR;AN=" in e.stdout:
                an, frist = b"HOERBAR;AN=0" not in e.stdout, 600
        except (OSError, subprocess.SubprocessError):
            pass
        _HOERBAR.update(fuer=fuer, bis=time.monotonic() + frist, an=an)
    return _HOERBAR["an"]


def ansage_an(anlass: str, cfg: dict) -> bool:
    return anlass in ANSAGE_ANLAESSE and bool(cfg.get("ansage_" + anlass)) and not _ansage_aus(cfg) and ansage_hoerbar(cfg)


def ansage_gewollt(anlass: str, cfg: dict) -> bool:
    """Ist fuer diesen Anlass die Ansage oder SignalBot eingeschaltet?"""
    return ansage_an(anlass, cfg) or signal_an(anlass, cfg)


def ansage_senden(anlass: str, nr: str, daten: dict, cfg: dict, seit: int = 0) -> bool:
    """Einen Anlass ueber die Bruecke ansagen. Ins Protokoll kommen Anlass,
    Fahrzeugnummer und das Ergebnis (Stand, Art, HTTP, Zeichenzahl, Kennung) -
    nie der Text, nie ein Token. False, wenn die Bruecke nicht geantwortet hat."""
    if not ansage_an(anlass, cfg):
        return True
    # Stamm 1.3.2: Sperre, Nachtruhe und Schalter stehen im Stamm; die Bruecke legt nur hin.
    auftrag = {"anlass": anlass, "nr": ganz(nr, 0), "name": str(daten.get("name") or "")}
    if seit:
        auftrag["seit"] = seit
    for k in ("soc", "grenze"):
        v = daten.get(k)
        auftrag[k] = v if isinstance(v, (int, float)) and not isinstance(v, bool) else None
    try:
        e = subprocess.run(["php", str(SKRIPT_ANSAGE), PNAME],
                           input=json.dumps(auftrag, ensure_ascii=False).encode("utf-8"),
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                           timeout=ANSAGE_FRIST_S, check=False)
    except (OSError, subprocess.SubprocessError) as err:
        melde_gebremst("ansage_ruf", "Ansage %s (Fahrzeug %s): die Bruecke sk_ansage.php war "
                                     "nicht aufrufbar (%s)." % (anlass, nr, type(err).__name__), 3600)
        return False
    zeilen = e.stdout.decode("ascii", "replace").strip().splitlines()
    zeile = zeilen[-1] if zeilen else ""
    f = {}
    if zeile.startswith("ANSAGE;"):
        for teil in zeile.split(";")[1:]:
            if "=" in teil:
                k, v = teil.split("=", 1)
                f[k] = re.sub(r"[^A-Za-z0-9_.:,|/\-]", "?", v)[:120]
    _LOG.log(logging.INFO if e.returncode in (0, 3) else logging.WARNING,
             "Ansage %s (Fahrzeug %s): rc=%d stand=%s art=%s http=%s zeichen=%s kennung=%s",
             anlass, nr, e.returncode, f.get("STAND", "?"), f.get("ART", "?"),
             f.get("HTTP", "?"), f.get("ZEICHEN", "?"), f.get("KENNUNG", "?"))
    return e.returncode in (0, 2, 3)


def ansage_nachholen(anlass: str, nr: str, stand: int, seit: int = 0):
    """sk_meld_nachholen() ueber die Bruecke. WEG: die Wege, auf denen die Stoerung jetzt noch einmal zu legen ist;
    OFFEN=1: sie wartet auf das Ende einer Sperre oder auf den Broker. None ohne Antwort."""
    auftrag = {"nachholen": stand, "anlass": anlass, "nr": ganz(nr, 0)}
    if seit:
        auftrag["seit"] = seit
    try:
        e = subprocess.run(["php", str(SKRIPT_ANSAGE), PNAME], input=json.dumps(auftrag).encode("ascii"),
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=ANSAGE_FRIST_S, check=False)
    except (OSError, subprocess.SubprocessError):
        return None
    for z in e.stdout.decode("ascii", "replace").splitlines():
        if z.startswith("NACHHOLEN;"):
            return dict(t.split("=", 1) for t in z.strip().split(";")[1:] if "=" in t)
    return None


def ansage_lage_uebernehmen() -> None:
    """Ohne ansage_lage.json (Update von einer aelteren Fassung): War schon einmal ein Abruf gut, und ist der Ausfall schon gemeldet?"""
    ts = ganz(json_lesen(DATEI_LOXONE).get("ts"), 0)
    zuletzt = 0
    for name in ("ansage_regeln.json", "meldung_stand.json"):
        try:
            zuletzt = max(zuletzt, int(json.loads(meld_merker.merker_lesen(PDATA / name))["z"]["ausfall|0"]))
        except (ValueError, TypeError, KeyError, AttributeError):
            pass
    _ANSAGE_DIENST.update(ok_gesehen=ts > 0, fehler_folge=ANSAGE_AUSFALL_FOLGE if 0 < ts < zuletzt else 0)


def ansage_lage_lesen() -> None:
    """Einmal je Prozess: der Stand vor dem Neustart. Nach bewusstem Anhalten faellt er still auf "in Ordnung" zurueck."""
    if _ANSAGE_DIENST.get("geladen"):
        return
    _ANSAGE_DIENST["geladen"] = True
    stand, noch = {}, {}
    try:
        lage = json.loads(meld_merker.merker_lesen(DATEI_ANSAGE_LAGE))
        frisch = abs(time.time() - lage["ts"]) < ANSAGE_EREIGNIS_S
        stand = {str(n): dict(s) if frisch else dict(s, laedt=None, klima=None) for n, s in lage["stand"].items()}
        noch = {(a, n): [dict(d), int(seit), str(w)] for a, n, d, seit, w in lage["noch"]}
        _ANSAGE_DIENST.update(ok_gesehen=bool(lage["ok"]), fehler_folge=int(lage["folge"]), vorab=int(lage["folge"]),
                              halt=lage.get("halt", 0))      # vorab: Fehlversuche vor dem Neustart
    except (ValueError, TypeError, KeyError, AttributeError):
        ansage_lage_uebernehmen()
    try:
        halt = DATEI_ANSAGE_HALT.stat().st_mtime_ns
    except OSError:
        halt = 0
    if halt and halt != _ANSAGE_DIENST.get("halt"):
        _ANSAGE_DIENST["halt"] = halt
        _ANSAGE_DIENST["fehler_folge"], _ANSAGE_DIENST["vorab"], noch = 0, 0, {}
        for s in stand.values():
            s.update(offen=0, licht=0, laedt=None, klima=None)
        for k in meld_merker.merker_wartet(PDATA):
            anlass, _, nr = k.partition("|")
            ansage_nachholen(anlass, nr, 0)
        try:
            DATEI_ANSAGE_HALT.unlink()
        except OSError:
            pass
    _ANSAGE_STAND.update(stand)
    _ANSAGE_NOCH.update(noch)


def ansage_lage() -> None:
    """Was ueber Meldungen entscheidet, uebersteht Neustart, Update und Stromausfall. ts: nur solange ein Ende zu melden waere."""
    laeuft = any(s.get("laedt") == 1 or s.get("klima") == 1 for s in _ANSAGE_STAND.values())
    text = json.dumps({"ok": int(_ANSAGE_DIENST["ok_gesehen"]), "folge": min(ANSAGE_AUSFALL_FOLGE, _ANSAGE_DIENST["fehler_folge"]),
                       "halt": _ANSAGE_DIENST.get("halt", 0), "stand": _ANSAGE_STAND, "ts": int(time.time()) if laeuft else 0,
                       "noch": [[a, n] + e for (a, n), e in sorted(_ANSAGE_NOCH.items(), key=lambda x: x[0])]},
                      sort_keys=True, default=str)
    if text != meld_merker.merker_lesen(DATEI_ANSAGE_LAGE):
        meld_merker.merker_schreiben(DATEI_ANSAGE_LAGE, text, 0o600)


def ansage_vormerken(anlass: str, nr: str, daten: dict) -> None:
    """Eine neue Meldung; hinaus bringt sie ansage_melden(). Schritte: n fuer das Nachholen anmelden, a Ansage, m SignalBot."""
    ansage_lage_lesen()
    _ANSAGE_NOCH[(anlass, str(nr))] = [daten, int(time.time()), ("n" if anlass in ANSAGE_DAUERND else "") + "am"]


def ansage_schritt(schritt: str, anlass: str, nr: str, daten: dict, seit: int, cfg: dict) -> bool:
    """False, wenn die Antwort ausblieb."""
    if schritt == "n":
        return ansage_nachholen(anlass, nr, 2, seit) is not None
    if schritt == "a":
        return ansage_senden("kabel_vergessen" if anlass == "kabel" else anlass, nr, daten, cfg, seit)
    text = daten.get("text") or SIGNAL_TEXTE.get(anlass, "").replace("%s", daten.get("name") or "Fahrzeug %s" % nr)
    return not text or signal_senden(cfg, anlass, nr, text, seit) is not None


def ansage_melden(anlass: str, nr: str, da: bool, cfg: dict, daten: dict) -> None:
    """Hinausbringen, was vorgemerkt ist oder auf das Ende einer Sperre oder auf den Broker wartet; da=False: die Stoerung ist
    vorbei. Bleibt eine Antwort der Bruecke aus, kommt der Rest im naechsten Takt mit seinem Beginn noch einmal; was seither
    hinausging, laesst die Bruecke aus."""
    ansage_lage_lesen()
    nr = str(nr)
    s, schluessel = (anlass, nr), "%s|%s" % (anlass, nr)
    if not da:
        _ANSAGE_NOCH.pop(s, None)
    if s not in _ANSAGE_NOCH:
        wege, _, seit = str(meld_merker.merker_wartet(PDATA).get(schluessel, "")).partition("@")
        if not wege:
            return
        f = ansage_nachholen(anlass, nr, int(da))
        if f is None:      # hat sie das Wartende noch herausgenommen, fehlt es jetzt
            weg = set(wege).difference(str(meld_merker.merker_wartet(PDATA).get(schluessel, "")).partition("@")[0])
        else:
            weg = f.get("WEG", "")
        if not da or not weg:
            return
        _ANSAGE_NOCH[s] = [daten, ganz(seit, 0), "".join(sorted(weg))]
        if f is None:
            ansage_lage()
            return
    ansage_lage()
    daten, seit, schritte = _ANSAGE_NOCH.pop(s)
    while schritte and ansage_schritt(schritte[0], anlass, nr, daten, seit, cfg):
        schritte = schritte[1:]
    if schritte:
        _ANSAGE_NOCH[s] = [daten, seit, schritte]
    ansage_lage()


def ansagen(cfg: dict, fahrzeuge: dict, ok: int, fehler_folge: int, eingerichtet: bool = True) -> None:
    """Nach jedem Abruf: Anlaesse erkennen und ansagen. Ohne API-Schluessel oder VIN gibt es keinen Ausfall.
    Ein Zustand, fuer den kein Weg eingeschaltet ist, gilt nach dem Einschalten als neu."""
    ansage_lage_lesen()
    if not eingerichtet:
        _ANSAGE_DIENST.update(ok_gesehen=False, fehler_folge=0)
    stand = 2 if eingerichtet and ansage_ausfall(ok, fehler_folge) else int(eingerichtet and not ok)
    if not ansage_gewollt("ausfall", cfg):
        stand = _ANSAGE_DIENST["fehler_folge"] = 0
    if stand == 2:
        ansage_vormerken("ausfall", "0", {})
    lage = [("ausfall", "0", bool(stand), {})]
    for nr in sorted(fahrzeuge, key=lambda n: ganz(n, 0)):
        f = fahrzeuge[nr]
        # Ein ausgefallenes Fahrzeug liefert keinen frischen Stand - daraus entsteht
        # kein Wechsel.
        if not isinstance(f, dict) or not f.get("ok"):
            continue
        neu = dict(ansage_ereignisse(nr, f))
        for anlass in ("offen", "licht"):
            if not ansage_gewollt(anlass, cfg):
                _ANSAGE_STAND[nr][anlass] = 0
                neu.pop(anlass, None)
            _ANSAGE_STAND[nr][anlass] = min(ANSAGE_FOLGE, _ANSAGE_STAND[nr][anlass])
            lage.append((anlass, nr, _ANSAGE_STAND[nr][anlass] == ANSAGE_FOLGE, {"name": str(f.get("name") or f.get("modell") or "")[:60]}))
        for anlass, daten in neu.items():
            if ansage_gewollt(anlass, cfg):
                ansage_vormerken(anlass, nr, daten)
    for (anlass, nr), noch in _ANSAGE_NOCH.items():
        if anlass not in ANSAGE_DAUERND and anlass != "kabel":
            lage.append((anlass, nr, abs(time.time() - noch[1]) < ANSAGE_EREIGNIS_S, {}))
    for schluessel, wartet in meld_merker.merker_wartet(PDATA).items():      # ein Ereignis, das keinen Broker fand
        anlass, _, nr = schluessel.partition("|")
        if anlass in SIGNAL_TEXTE and anlass not in ANSAGE_DAUERND and anlass != "kabel" and (anlass, nr) not in _ANSAGE_NOCH:
            f = fahrzeuge.get(nr) if isinstance(fahrzeuge.get(nr), dict) else {}
            lage.append((anlass, nr, abs(time.time() - ganz(str(wartet).partition("@")[2], 0)) < ANSAGE_EREIGNIS_S,
                         {"name": str(f.get("name") or f.get("modell") or "")[:60]}))
    ansage_lage()
    for anlass, nr, da, daten in lage:
        ansage_melden(anlass, nr, da, cfg, daten)
    ansage_lage()


def stand_vorbelegen() -> dict:
    """Den letzten guten Stand aus loxone.json lesen (C4).

    loxone.json ist das Abbild, das der Endpunkt liest; es wird atomar und
    (seit diesem Durchgang) mit 0600 geschrieben, weil es Standort und
    Anschrift traegt. Jedes Fahrzeug kommt mit ok = 0 herein - gemessen ist in
    diesem Prozess noch nichts -, sein Zeitstempel bleibt der des letzten
    Erfolgs, damit ALTER weiterwaechst. Ist die Datei beschaedigt oder fehlt
    sie, beginnt der Stand leer wie bisher.
    """
    lox, lage = json_lage(DATEI_LOXONE)
    if lage != "ok" or not isinstance(lox.get("fahrzeuge"), dict):
        return {"ts": 0, "fahrzeuge": {}}
    aus: dict[str, dict] = {}
    for nr, f in lox["fahrzeuge"].items():
        if not re.match(r"^[0-9]{1,2}$", str(nr)) or not isinstance(f, dict):
            continue
        g = dict(f)
        g["ok"] = 0
        aus[str(nr)] = g
    ts = ganz(lox.get("ts"), 0)
    return {"ts": ts if ts > 0 else 0, "fahrzeuge": aus}


def _haus_bereiche():
    """0.9.54 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): das gemeinsame
    Modul haus_bereiche.py neben dem Dienst, beim ersten Aufruf geladen."""
    hier = os.path.dirname(os.path.abspath(__file__))
    if hier not in sys.path:
        sys.path.insert(0, hier)
    import haus_bereiche  # noqa: E402
    return haus_bereiche


def praefix_haus_melden(praefix):
    """0.9.54: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich unter
    haus/ faellt; der Versand bleibt, wie er ist. Rueckgabe der gemeldete Bereich oder ""."""
    hb = _haus_bereiche()
    bereich = hb.hb_melden_faellig(praefix)
    if bereich:
        _LOG.warning("%s", hb.hb_logtext(praefix, bereich))
    return bereich


def zustand_schreiben(**felder) -> None:
    z = json_lesen(DATEI_ZUSTAND)
    z.update(felder)
    z["ts"] = int(time.time())
    json_schreiben(DATEI_ZUSTAND, z)


# ---------------------------------------------------------------------------
# Sitzung merken
#
# Skoda drosselt wiederholte Anmeldungen mit Benutzername und Passwort. Der
# Refresh-Token wird deshalb - nur auf Wunsch - in einer eigenen Datei mit
# Rechten 0600 abgelegt und beim naechsten Start zuerst versucht. Scheitert
# er, wird der normale Weg gegangen UND das gemeldet, damit aus dem Ersatzweg
# nicht unbemerkt der Normalfall wird.
# ---------------------------------------------------------------------------
VIN_MUSTER = r"[A-HJ-NPR-Z0-9]{17}"


def vins_aus_text(wert):
    """'VIN1, VIN2' -> Liste; None, wenn unzulaessig (nicht zurechtgebogen). Leer -> []."""
    s = str(wert if wert is not None else "").strip()
    if s == "":
        return []
    teile = [t.strip() for t in s.split(",")]
    if len(teile) > 9 or any(not re.fullmatch(VIN_MUSTER, t) for t in teile) or len(set(teile)) != len(teile):
        return None
    return teile


def fahrzeug_vins(cfg: dict) -> tuple:
    """(Liste, Herkunft): 'einstellung', 'zuordnung' (bisherige vin_nummern, Fassung bis 0.9.56), 'abgewiesen'
    oder 'keine'."""
    v = vins_aus_text(cfg.get("vins"))
    if v is None:
        return ([], "abgewiesen")
    if v:
        return (v, "einstellung")
    karte = json_lesen(DATEI_ZUSTAND).get("vin_nummern")
    if isinstance(karte, dict):
        alt = [str(k).upper() for k in sorted(karte, key=lambda k: (ganz(karte[k], 99), str(k)))
               if re.fullmatch(VIN_MUSTER, str(k).upper())]
        if alt:
            return (alt, "zuordnung")
    return ([], "keine")


def abruf_hindernis(z: dict, vins: list, herkunft: str) -> str:
    """Warum nicht abgefragt werden darf - oder ''. Der Schutz faellt geschlossen aus."""
    if not z["api_schluessel"]:
        if z["email"] or z["passwort"]:
            return ("Skoda hat die Anmeldung mit Benutzername und Passwort abgeschaltet. In der MySkoda-App "
                    "einen API-Schluessel anlegen und im Reiter Einstellungen eintragen; Benutzername und "
                    "Passwort werden nicht mehr benutzt.")
        return "Es ist kein API-Schluessel eingetragen. Reiter Einstellungen der Plugin-Oberflaeche oeffnen."
    if herkunft == "abgewiesen":
        return ("Die eingetragene VIN-Liste ist unzulaessig (je VIN 17 Zeichen, A-Z ohne I, O, Q und 0-9, "
                "mit Komma getrennt, hoechstens neun). Reiter Einstellungen.")
    if not vins:
        return "Es ist keine VIN eingetragen. Die MySkoda Public API nennt die Fahrzeuge nicht; Reiter Einstellungen."
    if _SCHLUESSEL_GESPERRT:
        return _SCHLUESSEL_GESPERRT["text"]
    return ""


def signal_behandeln(*_):
    global _LAUF
    _LAUF = False
    _LOG.info("Beendigungssignal erhalten - Dienst haelt an.")


async def dienst(einmal: bool = False) -> int:
    cfg = config()
    if not _LAUF:
        _LOG.info("Beendigungssignal schon beim Laden erhalten - Dienst startet nicht.")
        return 0
    if not einmal:
        try:
            DATEI_BEREIT.write_text(str(os.getpid()), encoding="utf-8")
        except OSError as err:
            _LOG.warning("Startmerker %s liess sich nicht anlegen: %s", DATEI_BEREIT, err)

    _LOG.info("Dienst startet (Takt %s s, Steuerung %s, MySkoda Public API).",
              cfg["intervall"], "ein" if cfg.get("steuerung_ein") else "aus")
    alte_sitzung_entfernen()
    roh_takt = json_lesen(DATEI_CONFIG).get("intervall")
    if isinstance(roh_takt, (int, float)) and not isinstance(roh_takt, bool) and 0 < roh_takt < 300:
        _LOG.warning("Gespeichert ist ein Abruftakt von %s s. Seit 0.9.57 sind wegen des Kontingents (20 Anfragen je "
                     "Stunde und VIN) mindestens 300 s noetig; bis ein zulaessiger Takt gespeichert ist, gelten 300 s.",
                     roh_takt)

    stand: dict = stand_vorbelegen()
    g41 = vorklima_merker_lesen()
    lk = json_lesen(DATEI_LADEKOSTEN)
    _G41["ladung"] = {str(k): v for k, v in lk.items() if isinstance(v, dict)}
    ladung_mitschrift_holen(time.time())
    zyklus = 0
    fehler_folge = 0
    ok = 0
    api = None
    vins: list = []
    herkunft_gemeldet = ""

    while _LAUF:
        cfg = config()
        beginn = time.time()
        ok = 0
        fehler = ""
        fahrzeuge: dict[str, dict] = {}
        uebersprungen: set = set()
        z = zugang()
        kennung = schluessel_kennung(z["api_schluessel"])
        sperren_pruefen(kennung)
        vins, herkunft = fahrzeug_vins(cfg)
        if herkunft != herkunft_gemeldet:
            if herkunft == "zuordnung":
                _LOG.warning("Keine VIN eingetragen - es gelten die %d VIN(s) aus der bisherigen Zuordnung "
                             "(zustand.json). Bitte im Reiter Einstellungen bestaetigen und speichern.", len(vins))
            herkunft_gemeldet = herkunft
        api = Schnittstelle(z["api_schluessel"], _KONTINGENT) if z["api_schluessel"] else None
        hindernis = abruf_hindernis(z, vins, herkunft)
        nummern: dict = {}
        if hindernis:
            fehler = hindernis
            melde_gebremst("hindernis_" + schluessel_kennung(hindernis), hindernis, 3600)
        else:
            nummern = nummern_zuordnen(vins)
            for vin in vins:
                if not _LAUF:
                    break
                i = nummern.get(str(vin), 0)
                if not i:
                    melde_gebremst("nummer_fehlt", f"Fuer {vin_kurz(vin)} liess sich keine feste Fahrzeugnummer "
                                                   f"vergeben (zustand.json nicht beschreibbar?).", 3600)
                    continue
                if vin in _VIN_GESPERRT:
                    fehler = _VIN_GESPERRT[vin][1]
                    continue
                erlaubt, grund = _KONTINGENT.erlaubt(vin, "abruf")
                if not erlaubt:
                    kontingent_melden(vin, "gesperrt" if "keine Anfrage" in grund else "knapp", grund)
                    uebersprungen.add(str(i))
                    continue
                kontingent_melden(vin, "frei", "")
                try:
                    fahrzeuge[str(i)] = await fahrzeug_abrufen(api, vin, cfg)
                except Exception as err:  # noqa: BLE001
                    if isinstance(err, ApiFehler):
                        api_sperre_vermerken(err, vin)
                    fehler = fehlertext(err)
                    melde_gebremst("abruf_" + vin[-6:] + "_" + str(getattr(err, "status", "")),
                                   f"Abruf {vin_kurz(vin)} fehlgeschlagen: {fehler}", 900)
                    fahrzeuge[str(i)] = {"vin": vin, "ok": 0, "ausfaelle": {"abruf": fehler}, "ausfaelle_n": 1}
                    if _SCHLUESSEL_GESPERRT:
                        break
            ok = 1 if any(f.get("ok") for f in fahrzeuge.values()) else 0
            if not fahrzeuge and uebersprungen and not fehler:
                ok = 1 if any((stand.get("fahrzeuge") or {}).get(n, {}).get("ok") for n in uebersprungen) else 0
        if fahrzeuge or hindernis:
            fehler_folge = 0 if ok else fehler_folge + 1

        alt_f = dict(stand.get("fahrzeuge") or {})
        zusammen: dict[str, dict] = {}
        jetzt = int(time.time())
        for nr in sorted(set(list(alt_f.keys()) + list(fahrzeuge.keys())), key=lambda s: (len(s), s)):
            neu = fahrzeuge.get(nr)
            if neu is not None and neu.get("ok"):
                neu["ts"] = jetzt
                zusammen[nr] = neu
                continue
            behalten = dict(alt_f.get(nr) or {})
            if nr in uebersprungen and behalten:
                zusammen[nr] = behalten
                continue
            if not behalten:
                behalten = dict(neu or {})
            if neu is not None:
                for schluessel in ("ausfaelle", "ausfaelle_n", "vin"):
                    if schluessel in neu:
                        behalten[schluessel] = neu[schluessel]
            behalten["ok"] = 0
            zusammen[nr] = behalten
        if zusammen:
            stand = {"ts": jetzt if (ok and fahrzeuge) else stand.get("ts"), "fahrzeuge": zusammen}
            if stand["ts"] is None:
                stand.pop("ts")

        entfernt: list[str] = []
        if vins and not hindernis:
            eingetragen = {str(nummern.get(v)) for v in vins if nummern.get(v)}
            entfernt = [nr for nr in sorted(stand.get("fahrzeuge") or {}) if nr not in eingetragen]
            if entfernt:
                stand["fahrzeuge"] = {k: v for k, v in stand["fahrzeuge"].items() if k not in entfernt}
                _LOG.info("Fahrzeug(e) %s ist keine VIN mehr zugeordnet - aus dem Abbild genommen, "
                          "retained Themen einmal auf '-'.", ", ".join(entfernt))

        if not _LAUF:
            break
        if ok and fahrzeuge:
            vorklima_nach_abruf(g41, cfg, fahrzeuge)
        vorklima_melden(cfg, g41, time.time())
        _HORCHER.pflegen(cfg)
        empfehlung = _HORCHER.empfehlung(cfg)
        zaehler = zaehler_naechster()
        try:
            mqtt_praefix_pflegen(cfg)
        except Exception as err:  # noqa: BLE001
            melde_gebremst("mqtt_vormerken", f"MQTT: Vormerken/Abraeumen alter Praefixe "
                                             f"uebersprungen ({fehlertext(err)}).")
        ablauf = _KONTINGENT.schluessel_ablauf() if z["api_schluessel"] else None
        tage = schluessel_tage(ablauf)
        if tage is not None and tage <= SCHLUESSEL_WARNTAGE:
            melde_gebremst("schluessel_ablauf",
                           "Der API-Schluessel laeuft am %s ab (%s). In der MySkoda-App rechtzeitig einen neuen "
                           "Schluessel anlegen und im Reiter Einstellungen eintragen." % (
                               time.strftime("%d.%m.%Y %H:%M", time.localtime(ablauf)),
                               "abgelaufen" if tage < 0 else "noch %d Tage" % tage), 86400)
        abbild_schreiben(stand, cfg, ok, fehler, fehler_folge, zaehler, empfehlung,
                         entfernt=entfernt, schluessel_ablauf=ablauf)
        praefix_haus_melden(thema_saeubern(cfg.get("mqtt_topic")))
        kont = {}
        for vin in vins:
            lg = _KONTINGENT.lage(vin)
            kont[vin_kurz(vin)] = {"rest": lg["rest"], "grenze": lg["grenze"], "sperre_bis": lg["sperre_bis"]}
        zustand_schreiben(haus_bereiche=list(_haus_bereiche().HB_BEREICHE),
                          ok=ok, fehler=fehler, zyklus=zyklus, fehler_folge=fehler_folge,
                          zaehler=zaehler, empfehlung=empfehlung,
                          horcher=_HORCHER.grund if _HORCHER.grund else "",
                          horcher_verbunden=1 if _HORCHER.verbunden else 0,
                          pid=os.getpid(), intervall=cfg["intervall"],
                          anzahl_fahrzeuge=len(stand.get("fahrzeuge") or {}),
                          haus=haus_zustand(_HORCHER.haus, time.time()),
                          vin_herkunft=herkunft, schluessel_ablauf=ablauf or 0,
                          schluessel_gesperrt=_SCHLUESSEL_GESPERRT.get("art", ""), kontingent=kont)
        try:
            await asyncio.get_running_loop().run_in_executor(
                None, ansagen, cfg, fahrzeuge, ok, fehler_folge,
                bool(z["api_schluessel"]) and (bool(vins) or herkunft == "abgewiesen"))
        except Exception as err:  # noqa: BLE001
            melde_gebremst("ansage", f"Ansage: {fehlertext(err)}", 3600)

        zyklus += 1
        if einmal:
            break

        rest = max(1, int(cfg["intervall"] - (time.time() - beginn)))
        if fehler_folge >= 3:
            rest = min(3600, cfg["intervall"] * min(8, fehler_folge))
            melde_gebremst("bremse",
                           f"{fehler_folge} Fehlversuche - naechster Abruf erst in {rest} s.", 1800)
        while rest > 0 and _LAUF:
            try:
                if await warteschlange(api, vins, cfg):
                    break
            except Exception as err:  # noqa: BLE001
                _LOG.error("Warteschlange: %s", fehlertext(err))
            if rest % 10 == 0 and (hindernis or _SCHLUESSEL_GESPERRT) and (
                    schluessel_kennung(zugang()["api_schluessel"]) != kennung
                    or fahrzeug_vins(config())[0] != vins):
                break
            if rest % 10 == 0:
                try:
                    if rest % 30 == 0:
                        zustand_schreiben(haus=haus_zustand(_HORCHER.haus, time.time()))
                    if await g41_takt(api, vins, cfg, g41, stand):
                        break
                except Exception as err:  # noqa: BLE001
                    _LOG.error("Gruppe 41: %s", fehlertext(err))
            await asyncio.sleep(1)
            rest -= 1

    _HORCHER.schliessen()
    _LOG.info("Dienst beendet.")
    if einmal:
        return 0 if ok else 1
    return 0


def dienst_laeuft() -> int:
    """1, wenn der Abrufdienst laeuft. Argumentweise geprueft wie in dienst.sh."""
    try:
        pid = int((PDATA / "dienst.pid").read_text().strip())
    except (OSError, ValueError):
        return 0
    if pid <= 0:
        return 0
    try:
        argv = (Path("/proc") / str(pid) / "cmdline").read_bytes().decode(
            "utf-8", "replace").split("\0")
    except OSError:
        return 0
    # Drei Bedingungen, nicht eine: argv[1] ist genau unser Skript, argv[0]
    # ist ein Python, und es gibt kein drittes Argument. Sonst gilt auch ein
    # Editor mit geoeffneter skoda.py als laufender Dienst - und, seit 0.9.23
    # ausdruecklich, ein Einmallauf derselben Datei ("--wachzeichen" aus dem
    # Minutentakt, "--selbsttest" aus der Oberflaeche). cmdline endet auf ein
    # Nullbyte; die leere letzte Zeile zaehlt nicht mit.
    echte = [a for a in argv if a != ""]
    return 1 if (len(echte) == 2 and echte[1] == str(SELF / "skoda.py")
                 and re.search(r"(^|/)python[0-9.]*$", echte[0])) else 0


def wachzeichen() -> int:
    cfg = config()
    if not cfg.get("mqtt_ein"):
        return 0
    laeuft = dienst_laeuft()
    # status/dienst ist Lebenszeichen und steht in MQTT_OHNE_RETAIN - der
    # Schalter wird trotzdem durchgereicht, entschieden wird je Thema.
    mqtt_senden({"status/dienst": laeuft},
                thema_saeubern(cfg.get("mqtt_topic")),
                1 if cfg.get("mqtt_retain") else 0)
    return 0


# ---------------------------------------------------------------------------
# Selbsttest - beantwortet ohne Netz und ohne Loxone, ob die Einrichtung traegt
# ---------------------------------------------------------------------------
PYTHON_MINDEST = (3, 9)


def selbsttest() -> int:
    zeilen = []
    fehler = 0

    v = sys.version_info
    if v >= PYTHON_MINDEST:
        zeilen.append(f"[OK]   Python {v.major}.{v.minor}.{v.micro} (verlangt {PYTHON_MINDEST[0]}.{PYTHON_MINDEST[1]} "
                      f"oder neuer; die Abfragen laufen mit der Standardbibliothek)")
    else:
        fehler += 1
        zeilen.append(f"[FEHL] Python {v.major}.{v.minor}.{v.micro} ist zu alt - verlangt "
                      f"{PYTHON_MINDEST[0]}.{PYTHON_MINDEST[1]} oder neuer")

    venv = SELF / "venv" / "bin" / "python3"
    zeilen.append(f"[{'OK]  ' if venv.exists() else 'FEHL]'} Virtuelle Umgebung: {venv}")
    if not venv.exists():
        fehler += 1
    zeilen.append(f"[INFO] Schnittstelle: {api_basis()}")

    for name, pfad in (("Konfiguration", PCONFIG), ("Daten", PDATA), ("Log", PLOG)):
        schreibbar = os.access(pfad, os.W_OK) if pfad.exists() else False
        zeilen.append(f"[{'OK]  ' if schreibbar else 'FEHL]'} Ordner {name} beschreibbar: {pfad}")
        if not schreibbar:
            fehler += 1

    z = zugang()
    if z["api_schluessel"]:
        zeilen.append(f"[OK]   API-Schluessel hinterlegt ({len(z['api_schluessel'])} Zeichen, "
                      f"Inhalt wird nicht angezeigt)")
    else:
        fehler += 1
        zeilen.append("[FEHL] Kein API-Schluessel hinterlegt (in der MySkoda-App anlegen, Reiter Einstellungen)")
    if z["email"] or z["passwort"]:
        zeilen.append("[INFO] Benutzername/Passwort der frueheren Anmeldung sind noch gespeichert und werden "
                      "nicht mehr benutzt (Reiter Einstellungen: loeschen)")
    spin_ein = bool(config().get("spin_befehle_ein"))
    if z["spin_ungueltig"]:
        fehler += 1
        zeilen.append("[FEHL] Die gespeicherte S-PIN ist ungueltig (nicht 4 Ziffern) und wird nicht benutzt")
    elif spin_ein and not z["spin"]:
        fehler += 1
        zeilen.append("[FEHL] 'Befehle mit S-PIN erlauben' ist an, aber keine S-PIN eingetragen")
    else:
        zeilen.append("[OK]   S-PIN %s, Befehle mit S-PIN %s" % ("eingetragen" if z["spin"] else "nicht eingetragen",
                                                              "erlaubt" if spin_ein else "gesperrt"))
    try:
        rechte = oct(DATEI_ZUGANG.stat().st_mode & 0o777)
        passt = (DATEI_ZUGANG.stat().st_mode & 0o077) == 0
        zeilen.append(f"[{'OK]  ' if passt else 'FEHL]'} Rechte der Zugangsdatei: {rechte} "
                      f"(erwartet 0o600)")
        if not passt:
            fehler += 1
    except OSError:
        fehler += 1
        zeilen.append(f"[FEHL] Zugangsdatei fehlt: {DATEI_ZUGANG}")

    c = config()
    vins, herkunft = fahrzeug_vins(c)
    if herkunft == "einstellung":
        zeilen.append(f"[OK]   {len(vins)} VIN(s) eingetragen: " + ", ".join(vin_kurz(x) for x in vins))
    elif herkunft == "zuordnung":
        zeilen.append(f"[INFO] Keine VIN eingetragen - es gelten {len(vins)} VIN(s) der bisherigen Zuordnung; "
                      f"bitte im Reiter Einstellungen bestaetigen")
    elif herkunft == "abgewiesen":
        fehler += 1
        zeilen.append("[FEHL] Die eingetragene VIN-Liste ist unzulaessig")
    else:
        fehler += 1
        zeilen.append("[FEHL] Keine VIN eingetragen")
    ablauf = _KONTINGENT.schluessel_ablauf()
    if ablauf:
        tage = schluessel_tage(ablauf)
        zeilen.append(f"[{'OK]  ' if tage > SCHLUESSEL_WARNTAGE else 'FEHL]'} Schluessel gueltig bis "
                      f"{time.strftime('%d.%m.%Y %H:%M', time.localtime(ablauf))} (noch {tage} Tage, zuletzt "
                      f"von Skoda gemeldet)")
        if tage <= SCHLUESSEL_WARNTAGE:
            fehler += 1
    else:
        zeilen.append("[INFO] Ablauf des Schluessels noch nicht bekannt (kommt mit der ersten erfolgreichen Antwort)")
    for x in vins:
        lg = _KONTINGENT.lage(x)
        zeilen.append(f"[INFO] Kontingent {vin_kurz(x)}: {lg['rest']} von {lg['grenze']} Anfragen je Stunde frei"
                      + (f", gesperrt bis {time.strftime('%H:%M:%S', time.localtime(lg['sperre_bis']))}"
                         if lg["sperre_bis"] else ""))
    zeilen.append(f"[INFO] Takt {c['intervall']} s: {int(3600 / c['intervall'])} Abrufe je Stunde und VIN "
                  f"von {KONTINGENT_GRENZE}; {KONTINGENT_RESERVE} Anfragen bleiben fuer Befehle zurueck")
    zeilen.append(f"[INFO] Schreibende Befehle: "
                  f"{'zugelassen' if c.get('steuerung_ein') else 'gesperrt'}, "
                  f"Zieltemperatur erlaubt von {c['temp_min']} bis {c['temp_max']} Grad")
    zeilen.append(f"[INFO] Bremsen: Sofortabruf hoechstens alle {c['abstand_abruf']} s, "
                  f"{c['befehle_stunde']} schreibende Befehle je Stunde, "
                  f"Entprellung {c['entprellung']} s")
    if c.get("heim_breite") == "" or c.get("heim_laenge") == "":
        zeilen.append("[INFO] Kein Heimatort eingetragen - die Felder ZUHAUSE und "
                      "HEIMENTF bleiben leer")
    else:
        zeilen.append(f"[OK]   Heimatort {c['heim_breite']}, {c['heim_laenge']}, "
                      f"Radius {c['heim_radius']} m")

    if c.get("mqtt_ein"):
        zeilen.append(f"[OK]   Dieses Plugin sendet ueber MQTT, Themenpraefix "
                      f"'{c.get('mqtt_topic')}'"
                      + (", Zustaende werden behalten (retain), Lebenszeichen und "
                         "Messwerte mit Zeitbezug nicht" if c.get("mqtt_retain")
                         else ", ohne retain"))
    else:
        zeilen.append("[INFO] Dieses Plugin sendet NICHT ueber MQTT - der Haken im Reiter "
                      "MQTT ist aus. Die folgende Zeile beschreibt nur das Gateway.")

    m = mqtt_zustand()
    if not m["gefunden"]:
        zeilen.append("[FEHL] Im general.json des LoxBerry ist kein MQTT-Abschnitt zu finden")
        fehler += 1
    elif m["autostart"]:
        zeilen.append(f"[OK]   MQTT-Gateway auf Autostart, Broker {m['broker']}:{m['brokerport']}, "
                      f"UDP-Eingang {m['udpport']}")
    else:
        zeilen.append("[FEHL] Das MQTT-Gateway ist nicht auf Autostart gestellt "
                      "(System -> MQTT Gateway). Ohne das kommt am Miniserver nichts an.")
        fehler += 1

    # 0.9.43: dieselbe Quelle wie der Horcher selbst (_HORCHER.gewuenscht(), samt Haus-Themen seit Gruppe 41). Bis 0.9.42
    # stand hier noch die Bedingung aus 0.9.33 - mit nur Haus-Themen hiess es "Kein fremdes MQTT-Thema abonniert", und
    # paho-mqtt wurde nicht geprueft, obwohl der Dienst darauf wartete.
    sk_abo = _HORCHER.gewuenscht(c)
    if sk_abo:
        moeglich, grund = _HORCHER.moeglich()
        if moeglich:
            zeilen.append("[OK]   paho-mqtt ist vorhanden - der Horcher kann sich mit dem "
                          "Broker verbinden; abonniert: " + ", ".join(sk_abo))
        else:
            zeilen.append("[FEHL] " + grund)
            fehler += 1
        if c.get("empf_thema"):
            zeilen.append(f"[INFO] Ladeempfehlung: Thema '{c['empf_thema']}', empfohlen wenn "
                          f"der Wert {'kleiner' if c.get('empf_kleiner') else 'groesser'} "
                          f"{c.get('empf_grenze')} ist")
        if c.get("abfahrt_ein"):
            zeilen.append(f"[INFO] Abfahrtszeit: Thema '{c.get('abfahrt_thema')}', "
                          f"{c['abfahrt_vorlauf']} min Vorlauf, {c['abfahrt_temp']} Grad"
                          + ("" if c.get("steuerung_ein")
                             else " - WIRKUNGSLOS, solange schreibende Befehle gesperrt sind"))
    else:
        zeilen.append("[INFO] Kein fremdes MQTT-Thema abonniert (Ladeempfehlung, Abfahrtszeit und "
                      "Haus-Themen sind aus)")

    if DATEI_LADUNGEN.exists():
        try:
            n = max(0, sum(1 for _ in DATEI_LADUNGEN.open(encoding="utf-8")) - 1)
        except OSError:
            n = 0
        zeilen.append(f"[INFO] Ladeprotokoll: {n} abgeschlossene Ladevorgaenge in "
                      f"{DATEI_LADUNGEN}")
    else:
        zeilen.append("[INFO] Ladeprotokoll: noch kein abgeschlossener Ladevorgang")

    lox = json_lesen(DATEI_LOXONE)
    if lox:
        alter = int(time.time()) - ganz(lox.get("ts"), 0)
        zeilen.append(f"[INFO] Letzter Abruf vor {alter} s, ok={lox.get('ok')}, "
                      f"{lox.get('anzahl_fahrzeuge')} Fahrzeug(e)")
        for nummer, f in (lox.get("fahrzeuge") or {}).items():
            aus = f.get("ausfaelle") or {}
            zeilen.append(f"[INFO] Fahrzeug {nummer}: {f.get('name') or 'ohne Namen'}, "
                          f"{len(aus)} ausgefallene Abrufe"
                          + (": " + ", ".join(sorted(aus)) if aus else ""))
    else:
        zeilen.append("[INFO] Es hat noch kein Abruf stattgefunden")

    zeilen.append("")
    zeilen.append("Nicht geprueft, weil dafuer ein Netzabruf noetig ist (Reiter Test, 'Schluessel pruefen'):")
    zeilen.append("  - ob Skoda den API-Schluessel fuer die eingetragenen VINs annimmt")
    zeilen.append("  - welche Teile dieses Fahrzeug liefert (Liste 'errors' der Antwort)")
    zeilen.append("  - ob die schreibenden Befehle am Fahrzeug die erwartete Wirkung haben")
    zeilen.append("  - ob die Vorklimatisierung zur Abfahrtszeit am Fahrzeug wirkt")
    zeilen.append("Am Broker eines LoxBerry gemessen (17.09.2026, paho-mqtt 2.1.0): das Mithoeren")
    zeilen.append("  fremder Themen meldet sich an, abonniert und empfaengt Werte.")
    print("\n".join(zeilen))
    return 1 if fehler else 0


def schluessel_test() -> int:
    """Eine echte Abfrage je VIN (Reiter Test). Je VIN eine Zeile, Werte ohne Semikolon; der Schluessel erscheint nie."""
    z = zugang()
    cfg = config()
    vins, herkunft = fahrzeug_vins(cfg)
    zeilen = []
    hindernis = abruf_hindernis(z, vins, herkunft) if not z["api_schluessel"] or not vins else ""
    if hindernis:
        print("SCHLUESSELTEST;ERGEBNIS=nicht_moeglich;TEXT=%s" % hindernis.replace(";", ","))
        return 1
    api = Schnittstelle(z["api_schluessel"], _KONTINGENT)
    schlecht = 0
    for vin in vins:
        erlaubt, grund = _KONTINGENT.erlaubt(vin, "befehl")
        if not erlaubt:
            zeilen.append((vin, "kontingent", 0, grund))
            schlecht += 1
            continue
        try:
            antwort = api.fahrzeug(vin)
            fehlt = [str(e.get("type")) for e in (antwort.get("errors") or []) if isinstance(e, dict)]
            zeilen.append((vin, "ok", 200, ("Teile ohne Daten: " + ", ".join(fehlt)) if fehlt else "vollstaendig"))
        except ApiFehler as err:
            zeilen.append((vin, err.art or "fehler", err.status, api_fehlertext(err)))
            schlecht += 1
    ablauf = _KONTINGENT.schluessel_ablauf()
    for vin, art, status, text_ in zeilen:
        lg = _KONTINGENT.lage(vin)
        print("SCHLUESSELTEST;VIN=%s;ERGEBNIS=%s;HTTP=%s;REST=%d;GRENZE=%d;SPERRE=%d;ABLAUF=%d;TEXT=%s" % (
            vin_kurz(vin), art, status, lg["rest"], lg["grenze"], lg["sperre_bis"], ablauf or 0,
            str(text_).replace(";", ",").replace("\n", " ")))
    return 1 if schlecht else 0


# Die Schalter, die dieses Skript kennt. Alles andere beendet es mit Antwort.
ERLAUBTE_SCHALTER = ("--einmal", "--selbsttest", "--wachzeichen", "--mqtt-leeren", "--signal-test",
                     "--schluessel-test")


def main() -> int:
    # EIN UNBEKANNTER SCHALTER BEENDET DAS WERKZEUG (C6, Durchgang 01.10.2026).
    # Bis 0.9.28 lief "skoda.py --selftest" (Tippfehler) als Dauerlaeufer gegen
    # die Cloud an, legte dienst.bereit mit der fremden PID an und schrieb
    # "Dienst startet" ins Protokoll (gemessen: rc 124 nach timeout 8,
    # skoda_agenten/code/_agent/m7_schalter.sh). Regeln/03: ein unbekannter
    # Schalter wird gemeldet, nicht als Dienst gedeutet. Geschrieben wird
    # nichts - die Pruefung steht vor log_einrichten().
    fremd = [a for a in sys.argv[1:] if a not in ERLAUBTE_SCHALTER]
    if fremd:
        sys.stderr.write("FEHLER: unbekannter Schalter %s. Erlaubt sind: %s. "
                         "Es wurde nichts gestartet.\n"
                         % (", ".join(fremd), ", ".join(ERLAUBTE_SCHALTER)))
        return 2
    # VOR log_einrichten(): --mqtt-leeren laeuft aus der Deinstallation
    # (uninstall/uninstall, Abschnitt 1b), und dort soll kein Protokoll mehr
    # entstehen - LoxBerry raeumt log/plugins/<ordner> vor diesem Skript
    # nicht wieder auf (Fall U1f).
    if "--mqtt-leeren" in sys.argv:
        return mqtt_leeren()
    # Gruppe 41 (Ruecktragen aus VW 0.9.33): Testmeldung an SignalBot (Knopf unter "Meldungen an SignalBot"). Ohne
    # Protokoll, ohne Sperre - er laeuft neben dem Dienst; eine Zeile fuer die Oberflaeche (sk_signal_test_lesen()).
    if "--signal-test" in sys.argv:
        e, text = signal_test()
        print("SIGNAL_TEST;ERGEBNIS=%s;TEXT=%s" % (e, text))
        return 0 if e == "angenommen" else 1
    # Der Umlauf gehoert dem Dauerlaeufer allein - siehe log_einrichten().
    # Selbsttest und Minutencron haengen nur an.
    kurzlaeufer = "--selbsttest" in sys.argv or "--wachzeichen" in sys.argv or "--schluessel-test" in sys.argv
    log_einrichten(dauerlaeufer=not kurzlaeufer)
    if "--selbsttest" in sys.argv:
        return selbsttest()
    if "--schluessel-test" in sys.argv:
        return schluessel_test()
    if "--wachzeichen" in sys.argv:
        return wachzeichen()
    signal.signal(signal.SIGTERM, signal_behandeln)
    signal.signal(signal.SIGINT, signal_behandeln)
    try:
        return asyncio.run(dienst(einmal="--einmal" in sys.argv))
    except KeyboardInterrupt:
        return 0
    except Exception as err:  # noqa: BLE001
        _LOG.error("Dienst abgebrochen: %s", fehlertext(err))
        zustand_schreiben(ok=0, fehler=fehlertext(err))
        return 1


if __name__ == "__main__":
    sys.exit(main())

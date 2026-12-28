# LoxBerry-Plugin: Skoda Connect

Bindet **Skoda-Fahrzeuge** über die offizielle MySkoda Public API an Loxone an:
Ladezustand, Tankfüllstand, Reichweite, Kilometerstand, Verriegelung, Türen
und Fenster, Klimatisierung und Standort. Auf Wunsch lassen sich
Klimatisierung, Ladevorgang, Ladegrenze, Standlüftung und Standheizung
schalten.

> **Fassung 0.9.63 — ungeprüft.** Das Plugin wurde ohne Skoda-Schlüssel und ohne
> Fahrzeug gebaut. Aufbau, Oberfläche, Endpunkt, Absicherung und Sprachdateien
> sind geprüft, die Anbindung gegen eine Nachbildung der MySkoda Public API;
> ob Skoda den Schlüssel so annimmt, welche Teile ein Fahrzeug liefert und ob
> die schreibenden Befehle die erwartete Wirkung haben, ist es **nicht**. Am LoxBerry gemessen sind
> Installation, Oberfläche, Endpunkt, Dienststart und das Mithören fremder
> Themen am Broker. Deshalb 0.9.x und nicht 1.0.0,
> und deshalb sind schreibende Befehle ab Werk gesperrt. Die
> Selbstaktualisierung zeigt auf dieses Repository; bei gleicher Fassung wird
> niemandem ein Update angeboten.

## Neu in 0.9.63

- **Keine Störungsmeldung ohne Zugangsdaten:** Werden der API-Schlüssel oder die Fahrzeugnummer (VIN) gelöscht, meldete das Plugin nach drei Abruftakten „seit drei Abrufen keine Daten mehr“. Jetzt gilt es dann als nicht eingerichtet und meldet nichts, so wie es auch der Healthcheck sagt. Einen abgewiesenen oder abgelaufenen Schlüssel meldet es weiterhin.
- **„Steht offen oder unverriegelt“ und „Licht an“ nur einmal:** Fehlte in einer Antwort von Skoda der Zustand von Türen, Fenstern, Verriegelung oder Licht, galt das Fahrzeug kurz als geschlossen, und dieselbe Meldung konnte noch einmal kommen. Jetzt bleibt der zuletzt bekannte Zustand stehen. Fehlt nur die Angabe zu dem, was offen war, in drei Antworten hintereinander, gilt sie als unbekannt, damit die nächste Meldung nicht ausbleibt.
- **Keine Meldung für ein Fahrzeug, das schon offen stand:** Nannte Skoda nach dem Start des Dienstes die Verriegelung erst in der zweiten Antwort, wurde ein längst unverriegeltes Fahrzeug als neu offen gemeldet. Das geschieht nicht mehr.
- **Keine Meldung während der Fahrt:** Fehlte unterwegs die Angabe, ob das Fahrzeug fährt, galt es als geparkt, und „steht offen oder unverriegelt“ oder „Licht an“ konnte während der Fahrt kommen. Jetzt gilt die letzte Angabe bis zu 30 Minuten weiter.
- **Ansagen:** Liegt dieselbe Ansage mehrfach in der Warteliste, wird nur die letzte gesprochen. Was während einer laufenden Ansage dazukommt, folgt gleich danach und bleibt nicht liegen.
- **Ansagen und SignalBot:** Tritt dieselbe Störung nach einer Entwarnung bald wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wird eine Meldung eingeschaltet, während die Störung schon besteht, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus. Wer die Ansage ausschaltet, während eine Meldung noch auf das Ende der Sperre wartet, bekommt sie über SignalBot, sofern das eingeschaltet ist.
- **„Kabel vergessen“ nach dem Wiedereinschalten:** War die Warnung einige Zeit abgeschaltet und das Auto inzwischen unterwegs, blieb nach dem Einschalten die erste Warnung aus. Jetzt beginnt die Standzeit mit dem Einschalten neu.
- **„Kabel vergessen“ bei voller oder schreibgeschützter Speicherkarte:** Auch dann kommt die Warnung nur einmal und nicht jede Stunde.
- **Ein Neustart verschluckt keine Meldung mehr und wiederholt keine:** Startete der Dienst während einer Störung neu, etwa nach einem Update oder einem Stromausfall, blieb eine Meldung aus, die noch bevorstand oder auf das Ende der Sperre wartete. Jetzt kommt sie, und was schon gemeldet war, kommt nicht noch einmal. Das gilt für ausbleibende Daten, offene oder unverriegelte Fahrzeuge, eingeschaltetes Licht und das Ende einer Ladung. Wer den Dienst selbst anhält, setzt die Meldungen zurück.
- **Meldungen an SignalBot, wenn der MQTT-Broker gerade nicht erreichbar ist:** Bisher ging eine solche Meldung verloren. Jetzt kommt sie nach, sobald der Broker wieder da ist und die Störung noch besteht. Das gilt auch für „Kabel vergessen“. Ist der LoxBerry so ausgelastet, dass eine Ansage oder Meldung nicht rechtzeitig fertig wird, holt das Plugin sie ebenfalls nach.
- **Kontingent bei beschädigter Merkdatei:** Ist die Datei, in der das Plugin die Anfragen an Skoda zählt, leer oder nicht lesbar, fragt es eine Stunde lang nicht nach. Bisher begann die Zählung dann von vorn, und das Kontingent konnte überschritten werden.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.

## Neu in 0.9.62

- **Healthcheck in allen Plugins gleich:** Der Healthcheck läuft jetzt über ein gemeinsames Modul. Die Meldungen gibt es in Deutsch und Englisch, ein Fehler nennt den Namen des Plugins, und bricht die Selbstprüfung ab, steht das da statt eines Fragezeichens. Fehlende Haken im MQTT-Gateway V2 sind nur noch ein Hinweis, keine Warnung mehr.
- **Healthcheck erkennt mehr:** Beschädigte Einstellungen und ein abgelaufener oder abgewiesener API-Schlüssel sind ein Fehler. Eine Warnung gibt es 14 Tage vor dem Ablauf des Schlüssels, bei fehlender S-PIN, wenn Befehle eingeschaltet sind, die sie brauchen, und wenn eines von mehreren Fahrzeugen nicht mehr antwortet.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Lässt sich der Dienst nicht starten, meldet der Healthcheck das als Fehler und nicht als „angehalten“.
- Fehlende oder beschädigte Zugangsdaten holt die Seite des Plugins beim Öffnen aus der Zweitschrift zurück.
- Geänderte Zugangsdaten stehen sofort auch in der Zweitschrift, nicht erst nach dem nächsten Update.
- Ist die Datei mit den Einstellungen oder den Zugangsdaten beim Update leer oder beschädigt, bleibt die Zweitschrift erhalten und die Angaben kommen aus ihr zurück. Bisher überschrieb das Update die Zweitschrift mit der leeren oder beschädigten Datei.
- Während einer Aktualisierung fassen „Starten“ und „Neu starten“ den Dienst nicht an und sagen es. Die Installation startet ihn am Ende selbst, wenn er vorher lief; „Anhalten“ wirkt weiterhin und gilt auch danach.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 0.9.61

- **LoxBerry-Healthcheck:** Ist der API-Schlüssel hinterlegt, aber keine VIN eingetragen, meldet das Plugin eine Warnung mit genau diesem Grund. Bisher stand dort „kein gelungener Abruf“, und nach einer Stunde wurde daraus ein Fehler samt LoxBerry-Benachrichtigung. In diesem Fall verlangt der Healthcheck auch keine Haken im MQTT-Gateway V2.

## Neu in 0.9.60

- **Berichtigt:** Im Reiter *Test* war die Zeile zum Schutzmerkmal der Formulare rot, obwohl jedes Formular eines trägt. Gezählt wird jetzt je Formular statt über die ganze Seite.

## Neu in 0.9.59

- **Berichtigt – Entfernen eines anderen Plugins:** LoxBerry ruft beim Entfernen eines Plugins auch die Entfernungsskripte der Plugins auf, deren Name gleich beginnt. Dieses Plugin prüft jetzt, ob es selbst gemeint ist, und tut sonst nichts.
- **Neu – Reiter Schaubild:** Er zeigt jedes Fahrzeug von oben mit Türen, Fenstern und Ladekabel, den Ladestand mit Ladegrenze und Reichweite und den Verlauf der letzten sieben Tage; die Ladegrenze lässt sich im Verlauf ziehen. Dazu kommen der Ablauf des API-Schlüssels und die Anfragen der letzten Stunde. Schalten aus dem Schaubild ist ab Werk aus, die Haken für schreibende Befehle und Befehle mit S-PIN gelten weiter; der Probelauf zeigt, was gesendet würde. Darunter stehen die letzten 20 Befehle mit Quelle und Ergebnis.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 0.9.58

**Standheizung mit S-PIN – ab Werk aus.**

- **Neue Befehle** `standheizung_start` und `standheizung_stop`, über den Endpunkt (mit Token), über MQTT und im Dienst. `standheizung_start` nimmt drei frei wählbare Parameter: `dauer` (ganze Minuten, 1 bis 60), `modus` (`HEATING` oder `VENTILATION`) und `temp` (halbe Grad innerhalb der eingestellten Grenzen). Modus und Temperatur sendet das Plugin nur, wenn das Fahrzeug sie laut Skoda anbietet; bietet es sie nicht an, wird der Befehl mit Grund abgewiesen, statt dass Skoda ihn mit HTTP 422 zurückweist. Die Befehle zählen zum Kontingent von 20 Anfragen je Stunde und VIN.
- **S-PIN:** Im Reiter *Einstellungen*, Abschnitt *Zugang*, lässt sich die S-PIN eintragen – dieselbe wie in der MySkoda-App. Sie liegt mit dem API-Schlüssel in `zugang.json` (Rechte 0600), wird nie angezeigt (nur „eingetragen“ oder „nicht eingetragen“), nie protokolliert und geht nie über MQTT oder den Endpunkt hinaus. Ein leeres Feld behält die gespeicherte S-PIN, ein eigener Haken löscht sie. Angenommen werden genau vier Ziffern; alles andere wird abgewiesen. Mit „Einstellungen sichern“ geht sie nur mit, wenn „Zugangsdaten mitsichern“ angehakt ist.
- **Zwei neue Haken, beide ab Werk aus:** „Befehle mit S-PIN erlauben“ (Reiter *Einstellungen*) und „Eingreifende Befehle (Standheizung) auch über MQTT annehmen“ (Reiter *MQTT*). Solange der erste aus ist oder keine S-PIN eingetragen ist, wird jeder Befehl, für den Skoda die S-PIN verlangt, mit Grund abgewiesen. Über MQTT wirkt die Standheizung nur, wenn beide an sind.
- **Zustand:** neue MQTT-Themen `skoda/fahrzeugN/standheizung_zustand`, `standheizung_an`, `standheizung_modus`, `standheizung_dauer_s`, `standheizung_zieltemperatur` (behalten) und `standheizung_restzeit_min` (flüchtig). Am Endpunkt hinten angehängt: `STANDHZ`, `STANDHZMODUS` (1 Heizen, 2 Lüften), `STANDHZDAUER` (Sekunden), `STANDHZZIEL`. Bestehende Felder bleiben an ihrer Stelle.
- **Reiter *Test*:** eine Prüfzeile, ob S-PIN und Haken zusammenpassen. Einen Knopf, der die Standheizung startet, gibt es dort bewusst nicht: ein Test soll das Fahrzeug nicht heizen.
- **Ungeprüft:** gebaut und geprüft nur gegen eine Nachbildung der MySkoda Public API. Nicht gemessen: ein echtes Fahrzeug mit Standheizung, die Antwort von Skoda auf eine falsche S-PIN und ob die S-PIN bei Skoda immer vierstellig ist.

## Neu in 0.9.57

**Umbau auf die MySkoda Public API – nach dem Update ist ein API-Schlüssel nötig.**

- **Was sich ändert:** Skoda hat die Anmeldung mit Benutzername und Passwort, auf der die Bibliothek `myskoda` beruhte, im November 2026 abgeschaltet; seitdem kam kein Abruf mehr durch, und `myskoda` ist eingestellt. Das Plugin fragt jetzt über die offizielle **MySkoda Public API** ab (`public.api.connect.skoda-auto.cz`), mit einem API-Schlüssel und der Standardbibliothek von Python. `myskoda` wird nicht mehr installiert; verlangt ist nur noch **Python 3.9 oder neuer** statt 3.13.
- **Was Sie tun müssen:** 1. In der MySkoda-App einen API-Schlüssel für das Fahrzeug anlegen. 2. Im Reiter *Einstellungen*, Abschnitt *Zugang*, den Schlüssel eintragen und die VIN(s) prüfen – die Schnittstelle nennt die Fahrzeuge eines Schlüssels nicht, deshalb stehen sie dort; vorgeschlagen werden die Fahrzeuge der bisherigen Zuordnung, sodass `fahrzeug1`, `fahrzeug2` … ihre Bedeutung behalten. 3. Speichern und den Dienst starten. Bis dahin bleibt der Dienst angehalten; Oberfläche, `postinstall.sh` und Protokoll sagen das ausdrücklich.
- **Benutzername und Passwort** werden nicht mehr benutzt und nicht still gelöscht. Sie bleiben in `zugang.json`, bis Sie sie mit dem Haken „Benutzername und Passwort der früheren Anmeldung löschen“ entfernen; der Reiter *Test* zeigt, ob sie noch da sind. Die gemerkte Sitzung der alten Anmeldung (`sitzung.json`) entfernt der Dienst beim Start.
- **Der API-Schlüssel** liegt in `zugang.json` (Rechte 0600), wird nie angezeigt (nur seine Länge), nie protokolliert und geht mit „Einstellungen sichern“ nur mit, wenn „Zugangsdaten mitsichern“ angehakt ist. Skoda nennt mit jeder Antwort das Ablaufdatum; es steht oben auf der Seite, im Reiter *Test* und über MQTT unter `skoda/status/schluessel_ablauf` (Unix-Zeit) und `skoda/status/schluessel_tage` (beide behalten). Ab 14 Tagen vor Ablauf warnt die Oberfläche, und das Protokoll meldet es einmal am Tag. Bei HTTP 401 nennen Protokoll und Oberfläche die Ursache (Schlüssel abgelaufen oder nicht angenommen) und den Weg: in der MySkoda-App einen neuen Schlüssel anlegen und eintragen; der Dienst fragt dann nicht weiter, bis ein neuer Schlüssel gespeichert ist.
- **Kontingent:** Skoda erlaubt 20 Anfragen je Stunde und VIN, abgewiesene eingeschlossen. Ein Abruf ist jetzt **eine** Anfrage. Der Dienst zählt selbst mit, liest die Kopfzeilen `RateLimit-Remaining`/`RateLimit-Reset`, hält 4 Anfragen der Stunde für Befehle frei und wartet nach HTTP 429 die mit `Retry-After` genannte Zeit ab; gemeldet wird einmal je Wechsel. Der Abruftakt ist jetzt 300 bis 3600 Sekunden (ab Werk 300, also 12 Abrufe je Stunde); ein gespeicherter kürzerer Takt (bis 0.9.56 waren 60 Sekunden erlaubt) gilt als nicht gesetzt; Oberfläche und Dienst nehmen dann 300 Sekunden und sagen es – die Oberfläche beim ersten Öffnen nach dem Update, der Dienst beim Start im Protokoll. Die Felder „Stammdaten-Takt“ und „Wartungs-Takt“ entfallen, weil alles in einer Antwort kommt. Neu ist das flüchtige MQTT-Thema `skoda/fahrzeugN/kontingent` (freie Anfragen der Stunde).
- **Entfallene Werte** (die Public API liefert sie nicht): Modell, Außentemperatur, Warnleuchten (Zahl und Text), Inspektion und Ölservice (Tage und km), Erreichbarkeit, Zündung. Die MQTT-Themen `fahrzeugN/modell`, `aussentemperatur`, `warnleuchten`, `warnleuchten_text`, `inspektion_tage`, `inspektion_km`, `oelservice_tage`, `oelservice_km`, `erreichbar`, `zuendung_an` gehen einmal je Dienststart als „-“ hinaus und danach nicht mehr. Am Endpunkt bleiben die Felder `AUSSEN`, `WARN`, `ERREICH`, `ZUEND`, `INSPTAGE`, `INSPKM`, `OELTAGE`, `OELKM` an ihrer Stelle und tragen immer „-“, damit bestehende Suchtexte in Loxone weiter passen. Die Vorlagen und Baustein-Listen im Reiter *Einbindung in Loxone* führen sie nicht mehr bzw. als „entfällt seit 0.9.57“; dort steht auch eine Tabelle aller entfallenen Werte und Befehle. Statt des Modells zeigt die Oberfläche den Namen, den Skoda für das Fahrzeug liefert.
- **Befehle:** Klimatisierung ein (mit Temperatur) und aus, Laden starten und anhalten, Ladegrenze, Standlüftung ein und aus und der Sofortabruf gehen auf die entsprechenden Aufrufe der Public API. Die Ladegrenze nimmt Skoda nur von 50 bis 100 in Zehnerschritten an; andere Werte werden abgewiesen, nicht gerundet. **Entfallen** sind `zieltemperatur` (die Temperatur geht mit `klima_start`), `scheibe_ein`, `scheibe_aus` und `wecken`; sie werden mit `SET;OK=0;GRUND=ENTFALLEN` (HTTP 410) und einer Begründung abgewiesen. Ein Befehl, den das Fahrzeug laut Antwort nicht anbietet oder der eine S-PIN verlangt, wird ebenfalls mit Grund abgewiesen.
- **Reiter *Test*:** Neu ist der Knopf „API-Schlüssel prüfen (echte Abfrage)“: je VIN eine echte Abfrage, mit Ergebnis, freien Anfragen der Stunde und Ablaufdatum. Die Zeilen zu Konto, Passwort und Bibliothek sind ersetzt durch Schlüssel, Ablauf, VINs, frühere Zugangsdaten und Kontingent.
- **Ungeprüft:** Gebaut und geprüft gegen eine Nachbildung der Schnittstelle nach Skodas Beschreibung (OpenAPI), mit abgelaufenem Schlüssel, fehlender Berechtigung, 429 mit Wartezeit, Teilantworten und fehlenden Feldern. Nicht gemessen: ein echter Schlüssel, ein echtes Fahrzeug und das Gerät.

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- Interne Verweise in Kommentaren vereinheitlicht; am Verhalten ändert sich nichts.
- In der Oberfläche fehlte an einzelnen Stellen das Leerzeichen zwischen zwei Angaben, weil PHP den Zeilenumbruch hinter `?>` verschluckt (etwa „Zustandaus“ statt „Zustand aus“); berichtigt.

## Neu in 0.9.55

- **Neuanmeldung nach einem abgewiesenen Befehl:** Wurde ein Befehl aus der Warteschlange (oder die Vorklimatisierung) zwischen zwei Abrufen mit einem Anmeldefehler abgewiesen, merkte sich der Dienst die nötige Neuanmeldung zwar, löschte den Merker aber zu Beginn des nächsten Abrufs wieder. Die Anmeldung wurde deshalb nicht erneuert, und weitere Befehle konnten an derselben Stelle scheitern. Jetzt wird nach einem solchen Fehler beim nächsten Abruf neu angemeldet. Gemessen mit einem Prüfstand, in dem der Dienst gegen eine nachgebildete Skoda-Cloud läuft; an einem echten Konto nicht gemessen.

## Neu in 0.9.54

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php` bzw. `haus_bereiche.py` im Dienst.
- **Meldungen an SignalBot über das gemeinsame Modul (Entscheidung des Hausherrn 24.11.2026):** Die Haken unter *Meldungen an SignalBot* bleiben, wie sie gespeichert sind. Die Nachricht geht jetzt unter `haus/meldung/skodaconnect` an SignalBot (Dienst → Brücke `bin/sk_ansage.php` → `meldung.php`) und nicht mehr über `<präfix>/befehl/plugin/skodaconnect`. Nötig ist SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“; nach einem Update schaltet SignalBot das selbst ein, wenn dort schon ein Plugin freigegeben ist. Das Feld *MQTT-Thema von SignalBot* entfällt. Je Ereignis und Fahrzeug höchstens eine Meldung je Stunde, insgesamt höchstens 10 je Stunde, darüber eine Sammelzeile. Die Testmeldung läuft über das Modul.
- Gemeinsames Sicherungsmodul auf 1.3.0 nachgezogen (Einheitlichkeit, wie in der Welle Lade-Beanstandungen); am Verhalten von „Einstellungen sichern“ und „Einstellungen zurückspielen“ ändert sich nichts.

## Neu in 0.9.53

- **Berichtigt – irreführende Meldung bei einer nicht gelungenen Anmeldung (Issue #1):** Bis 0.9.52 hieß es „Anmeldung abgewiesen: Skoda-Benutzername oder Passwort stimmen nicht“, sobald die Bibliothek myskoda `AuthorizationFailedError` meldete. Das weiß das Plugin aber nicht: myskoda 2.16.1 wirft diesen Fehler für jeden Anmeldeablauf, der nicht wie erwartet zu Ende kommt – bei einem falschen Passwort ebenso wie bei einer Antwort des Anmeldedienstes ohne die erwartete Weiterleitung (nachgelesen im Quelltext von myskoda, `myskoda/auth/authorization.py`). Die Meldung sagt jetzt „Anmeldung bei Skoda nicht abgeschlossen“, nennt die Ursache, die myskoda mitgibt (Klasse und Text; E-Mail-Adressen als `x@x`, alles hinter `?` einer Adresse entfernt, höchstens 200 Zeichen), und führt ein falsches Passwort nur als einen möglichen Grund neben einer offenen Zustimmung in der MySkoda-App und einem geänderten Anmeldeablauf. Bei `NotAuthorizedError` heißt es „Nicht angemeldet“; auch dort behauptet die Meldung nichts mehr über die Zugangsdaten. Die Meldung steht im Protokoll, im Zustand und oben auf der Seite unter „Letzte Störung“; Kennungen, MQTT-Themen und das Verhalten des Dienstes (Neuanmeldung, Wartezeiten) bleiben unverändert.
- Gemessen auf dem Arbeitsrechner mit nachgebauten Ausnahmen (ohne myskoda, ohne Netz): neun Fälle, jede der sieben Stellen einzeln zurückgebaut, jede ergab mindestens einen roten Fall; der Vorzustand 0.9.52 ergibt sieben rote Fälle. **Nicht gemessen:** eine echte Anmeldung an der Skoda-Cloud – dafür fehlt ein Konto; am Gerät nicht gemessen.
- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).
- Die Warnung „Kabel vergessen“ am Morgen kommt an Nicht-Schultagen erst nach dem späteren Ende der Nachtruhe und wird bis dahin nicht verbraucht. Die Regeln für heute fragt das Plugin nur am Vormittag und nur, wenn es sonst warnen würde (über die Brücke bin/sk_ansage.php und das Sprachmodul).

## Neu in 0.9.52

- **Geändert – Fahrzeugname unter `haus/fahrzeug/` nach der gemeinsamen Namensregel (Entscheidung des Hausherrn 22.11.2026):** Der Name entsteht jetzt wie in allen Plugins: klein, Umlaute ausgeschrieben, jede Folge anderer Zeichen außer a–z, 0–9, `_` und `-` wird ein einziges `_`, ein `_` am Anfang und am Ende fällt weg, höchstens 40 Zeichen. Bisher wurde jedes Zeichen einzeln ersetzt. **Ein Fahrzeugname mit mehreren Leer- oder Sonderzeichen hintereinander oder mit solchen Zeichen am Anfang oder Ende ändert sich deshalb** (Beispiel: „Mein Auto (2)“ war `mein_auto__2_`, ist jetzt `mein_auto_2`); ein `-` bleibt wie bisher stehen. Nach dem Update leert das Plugin einmal die zurückbehaltenen Themen unter dem alten Namen (nicht, wenn dort der Zähler einer anderen Linie läuft). Wer den Namen in einem anderen Plugin (Abfahrts-Assistent, Marstek Venus, Dashboard) oder in Loxone eingetragen hat, trägt den neuen ein. Gemessen auf dem Arbeitsrechner; am Gerät nicht gemessen.

## Neu in 0.9.51

- **Behoben – eine Abweisung mit HTTP 403 an einem einzelnen Abruf verwirft nicht mehr die Anmeldung:** Bis 0.9.50 hielt der Dienst jede Antwort 401 oder 403 für eine abgewiesene Anmeldung, auch wenn sie nur an einem einzelnen Abruf kam (etwa der Reichweite) und alle anderen Abrufe desselben Laufs geantwortet hatten: Er löschte die gemerkte Anmeldung und meldete sich mit Benutzername und Passwort neu an – in jedem Lauf aufs Neue, und wiederholte Anmeldungen drosselt die Anmeldeschnittstelle. Belegt ist eine solche 403 bei abgelaufener Berechtigung einer Funktion im Skoda-Konto, während andere Abrufe weiter antworten (Bibliothek myskoda, Issue 627). Den Antworttext reicht myskoda 2.16.1 nicht weiter; feiner als nach dem Statuscode lässt sich deshalb nicht unterscheiden. Jetzt gilt: 401 und die Anmeldefehler der Bibliothek verwerfen die Anmeldung wie bisher, eine 403 nur dann, wenn in diesem Lauf kein Abruf geantwortet hat. Bleibt die Anmeldung, steht beim Eintritt eine WARNING-Zeile mit den betroffenen Abrufen und der wahrscheinlichen Ursache im Protokoll und beim Ende eine INFO-Zeile, dazwischen keine; der Ausfall erscheint wie bisher beim Fahrzeug in der Oberfläche (mit einem neuen Text) und im Reiter „Test“. Gemessen mit nachgebildeten Antworten, der Dienst läuft dabei wirklich über mehrere Läufe; an der echten Cloud und am Gerät nicht gemessen.
- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.

## Neu in 0.9.50

- **Neu – Prüfzeile „Ist die Systemuhr synchron?“ (gemeinsames Uhrmodul):** Der Reiter „Test“ vergleicht die Systemuhr des LoxBerry mit der Kopfzeile Date der Antworten von der Skoda-Cloud und meldet nur: Haken bis 30 s Abweichung, gelber Punkt darüber, ohne Messung „nicht feststellbar“. `timedatectl` steht nur als Hinweis dabei. Die letzte Abweichung liegt in `data/plugins/skodaconnect/uhr.json`; dafür liest das Plugin bei den Anfragen der Sitzung des Dienstes (aiohttp) die Kopfzeile Date mit, am Abruf selbst ändert sich nichts. Ob eine falsche Uhr die Anmeldung bricht, ist nicht gemessen. Gemessen auf dem Arbeitsrechner: Selbsttest des Moduls unter PHP 7.4, 8.4 und 8.5 und mit Python, Kreuzprobe PHP/Python, Syntax aller geänderten Dateien; der Weg über aiohttp gegen einen Gegenserver in WSL (aiohttp 3.14.5); die Messung gegen die echte Cloud und am Gerät ist nicht gemessen.

## Neu in 0.9.49

- **Behoben – Takt lief während des Updates:** Während einer Aktualisierung ruht jetzt der Minutentakt, bevor irgendetwas angelegt wird. Bis 0.9.48 lief er in der Lücke zwischen dem Löschen der alten Fassung und `postinstall.sh` und legte im Datenordner `befehle/` neu an. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Prüfung der Sprachausgabe über das gemeinsame Sprachmodul 1.4.4:** Die Einstellungen der Sprachausgabe in der Konfiguration prüft jetzt das gemeinsame Modul in einem Schritt. Unbekannte Einträge werden wie bisher verworfen und genannt. Ist die Einstellung der Sprachausgabe ungültig, wird sie wie bisher als abgewiesen genannt, die Sprachausgabe bleibt aber jetzt aus; bis 0.9.48 galt dann die Vorgabe (ab Werk an). Das Protokoll nennt die Lage einmal je Änderung; der Reiter „Test“ nennt sie mit den gemeinsamen Sätzen des Moduls und führt die Sprachausgabe dann nicht mehr unter den Einstellungen, für die die Voreinstellung gilt. Gemessen mit Handproben auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (gültiger Block, unbekannter Eintrag, ungültiger Wert, beides, ohne Block); am Gerät nicht gemessen.

## Neu in 0.9.48

- **Verhalten geändert – unbekannter Eintrag im Block der Sprachausgabe:** Steht in den gespeicherten Einstellungen im Block `tts` ein Eintrag, den diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), wird nur dieser Eintrag verworfen und mit seinem Namen gemeldet (im Reiter „Test“ unter den Einstellungen, die es nicht gibt), nie mit seinem Wert. Die übrigen Einstellungen der Sprachausgabe gelten weiter, und die hinterlegten Sprechtoken bleiben erhalten, auch beim Zurückspielen einer Sicherung. Bisher wurde in diesem Fall der ganze Block abgewiesen: Es galt die Vorgabe der Sprachausgabe, und nach dem Zurückspielen waren die Sprechtoken leer. Beim nächsten Speichern fällt der unbekannte Eintrag aus der Datei weg. Ein ungültiger Wert eines bekannten Eintrags weist den Block weiterhin als Ganzes ab. Steht ein solcher Wert in einer Sicherungsdatei, wird die ganze Datei abgewiesen, die Einstellungen bleiben unverändert, und die Meldung nennt den Eintrag und den Grund – wie bisher. Gemessen auf dem Arbeitsrechner unter PHP 7.4 und 8.4 an einer nachgestellten Konfiguration und Sicherung; am Gerät nicht gemessen.
- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 0.9.47

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 0.9.46 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 0.9.46 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 0.9.46

- **Verhalten geändert – Einstellungen sichern und zurückspielen nach der gemeinsamen Vorlage:** Die Knöpfe im Reiter *Einstellungen* arbeiten jetzt mit demselben Sicherungsmodul wie die übrigen Plugins dieser Reihe. Für den Anwender ändert sich:
  - Die Sicherungsdatei trägt im Kopf wie bisher das Kennzeichen des Plugins (`_plugin` = `skodaconnect`) und die Fassung (`_fassung`). Eine Datei eines anderen Plugins und eine Datei ohne Kennzeichen werden jetzt als Ganzes abgewiesen; es ändert sich dann nichts. Bisher wurde eine solche Datei nur an ihren unbekannten Einstellungen erkannt.
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei, in der Sprachausgabe, in den Regeln der Sprachausgabe und bei den Zugangsdaten. Die übrigen Einstellungen werden zurückgespielt. Bis 0.9.45 wies ein unbekannter Name oben, in der Sprachausgabe oder in deren Regeln die ganze Datei ab, und einer bei den Zugangsdaten fiel still weg.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Bisher galt das nur für das Aktionstoken; eine leere E-Mail bei den Zugangsdaten löschte die gespeicherte. Fehlt die E-Mail oder das Passwort in den Zugangsdaten ganz, bleibt der gespeicherte Wert.
  - Sicherungen von 0.9.13 und 0.9.14 kennen die Einstellung „Höchstalter des empfangenen Wertes“ (seit 0.9.15) noch nicht. Sie werden jetzt angenommen, und dieser Wert bleibt, wie er ist; bis 0.9.45 wurden sie als unvollständig abgewiesen.
- Unverändert: Eine Datei mit einem unzulässigen Wert ändert gar nichts, und alle Beanstandungen werden genannt. Das Aktionstoken gehört in die Datei, die Zugangsdaten des MySkoda-Kontos nur mit dem Haken, die Sprechtoken nie. Nach dem Zurückspielen zieht die Zweitschrift mit, und die Meldung sagt, ob der Abrufdienst läuft.
- **Verhalten geändert – Zurückspielen nur mit Haken:** Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es. Haken, Text und die Prüfung der hochgeladenen Datei (über das Formular gekommen, höchstens 256 KB) kommen aus dem gemeinsamen Sicherungsmodul 1.1.0 und sind in allen Plugins dieser Reihe gleich. Die Grenze für die Datei lag bis 0.9.45 bei 64 KB.
- **Gemeinsames Sicherungsmodul 1.2.0:** Das Modul kann jetzt, was einzelne Plugins dieser Reihe bisher selbst darum herum gebaut haben (Entscheidung „Einheitlichkeit“). Die Prüfung „die Datei trägt ein Sprechtoken“ liest den Block der Datei jetzt über das Modul statt über eine eigene Umgehung; am Verhalten ändert sich nichts.
- **Gemeinsames Sicherungsmodul 1.2.1:** Ein Vermerk, der nie aus einer Sicherungsdatei kommt (etwa, dass ein Sprechtoken aus einem Nachbar-Plugin übernommen wurde), behält beim Zurückspielen seinen geltenden Wert. An diesem Plugin ändert sich dadurch nichts; es setzte den Vermerk schon bisher selbst wieder ein.
- **Gemeinsames Sicherungsmodul 1.2.2:** Fehlt eine Einstellung in der Sicherung und setzt das Plugin ihren Wert nach einer eigenen Übergangsregel (etwa aus einer verwandten Einstellung derselben Sicherung), bleibt dieser Wert beim Zurückspielen, und die Meldung nennt ihn als nach einer Übergangsregel abgeleitet – nicht als Werkseinstellung und nicht als bisherigen Wert. An diesem Plugin ändert sich dadurch nichts.
- Gemessen mit einem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt, mit den Sicherungen aller 33 Vorfassungen von 0.9.13 bis 0.9.45; am Gerät nicht gemessen.

## Neu in 0.9.45

- **Vorprüfung der Sprachausgabe wie die Brücke:** Steht die Sprachausgabe in der Konfiguration als leere Liste (`"tts": []`), nimmt die Vorprüfung im Dienst sie jetzt wie die Brücke als „aus“. Bisher hielt der Dienst sie für „an“ und rief die Brücke auf, die dann mit „aus“ ablehnte. Gesprochen wurde in beiden Fassungen nichts; es entfallen nur der vergebliche Aufruf und seine Protokollzeile. Eine nicht leere Liste weist die Brücke ab und nimmt den Werksblock; dabei bleibt es. Gemessen im Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, am Gerät noch nicht.

## Neu in 0.9.44

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 0.9.43

- **Neuanmeldung mit dem aktuellen Passwort:** Läuft die Sitzung bei MySkoda im Betrieb ab, meldet sich der Dienst jetzt mit dem Zugang an, der gerade gespeichert ist. Bisher nahm er den Stand vom Start des Dienstes – ein inzwischen berichtigtes Passwort kam nicht an.
- **Reiter *Test*:** Ein Klick auf den Reiter lädt die Seite neu, damit die Prüfungen wirklich laufen. Bisher zeigte er nach einem Wechsel aus einem anderen Reiter nur die Platzhalter.
- **Selbsttest des Dienstes:** nennt jetzt auch die Haus-Themen (Abfahrt, Anwesenheit, Strompreis) als Abonnement und prüft dafür, ob paho-mqtt vorhanden ist. Bisher meldete er dann „Kein fremdes MQTT-Thema abonniert“.
- **Logdateien:** „Logdatei leeren“ verlangt ein Häkchen und leert auch `befehle_start.log` und `cron.err`, die der Reiter ebenfalls zeigt.
- **Vorlage MQTT-Befehle:** enthält für jedes bekannte Fahrzeug ab Nummer 2 die fertigen Befehle (bisher nur Hinweise zum Abtippen).
- **Nach einem Update** startet die Befehlsbrücke gleich wieder, nicht erst mit dem nächsten Minutentakt.
- Kleinigkeiten: Eine von Hand vertauschte Vorklima-Grenze (kalt nicht unter heiß) und eine ungültige Uhrzeit der Kabelwarnung fallen auch im Dienst auf ihre Vorgabe zurück, wie im Formular. Beanstandete Zahlenfelder im Reiter MQTT zeigen die Eingabe wieder an. Die Installationsskripte prüfen Wurzel und Ordnernamen überall gleich, die Sicherung wird unteilbar zurückgespielt, und eine beschädigte Zugangsdatei hinterlässt keinen Python-Fehler mehr. Die Reiterleiste ist ausgeschrieben.

## Neu in 0.9.42

- Sprachdateien: Die Texte stehen jetzt in der Reihenfolge, in der der Spracherzeuger sie schreibt. Schlüssel und Texte sind unverändert; an der Oberfläche ändert sich nichts. In `[TEST]` entfällt eine überzählige Leerzeile.

## Neu in 0.9.41

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 0.9.40

- Heimatort: Unter dem Feld „Breitengrad“ steht ein Link zu einer Karte (mapatlas.eu). Dort die Adresse eingeben und die Zahlen unter „Dezimalgrad“ kopieren. Beide Zahlen dürfen auch zusammen ins Feld „Breitengrad“ kopiert werden („50.123, 8.456“, getrennt durch Komma, Semikolon, Schrägstrich oder Leerzeichen, Dezimalpunkt); das Plugin teilt sie beim Speichern auf, wenn das Feld Längengrad leer ist oder schon die zweite Zahl trägt. Eine einzelne Zahl mit Komma („51,3“) wird nicht aufgeteilt.

## Neu in 0.9.39

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Formular:** Tafel- und HomePod-Felder gehören jetzt zu den Feldern, die eine Beanstandung im Formular mitführt und markiert. Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen.

## Neu in 0.9.38

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 0.9.37

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Berichtigt:** Auf einem englischen LoxBerry steht in den Testzeilen nicht mehr das deutsche „keine Antwort“.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 0.9.36

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt Sprachausgabe, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Ladung beendet, Ladung abgebrochen, offen, Licht, Klimatisierung beendet, keine Daten mehr und Kabel vergessen, jeder Anlass mit eigenem Haken. Bisher galt „höchstens eine je Stunde“, jetzt einstellbar, ab Werk 30 Minuten.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Reiter *Test* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; Dringendes spricht trotzdem), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt auch für Dringendes). Die Testansage im Reiter *Test* spricht immer.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.

Neu sind drei Dinge, keines davon braucht Loxone:

* **Sammelthemen, ab Werk an:** `haus/fahrzeug/<name>/soc`, `reichweite_km`, `kabel`, `laedt`, `zuhause` (retained, ohne Aussage `-`) und `zaehler` (je Minute, nie retained), damit andere Plugins und Loxone ein Fahrzeug lesen können, gleich welcher Marke. Kein Standort, keine Fahrgestellnummer. Ein Stand, der älter als 6 Stunden ist, gilt als „keine Aussage“. Ausschalten: Reiter *MQTT*; das räumt die Themen ab. Die Deinstallation räumt sie ebenfalls ab. Sendet unter demselben Namen noch eine andere Linie (fremder Zähler), warnt der Reiter *Test*, und die Themen dort bleiben stehen.
* **Kabel vergessen:** Steht das Auto zu Hause ohne Kabel und liegt der Akku unter 30 %, meldet es sich ab 20 Uhr, am Morgen nach der Nachtruhe oder vor einer Abfahrt über Ansage und (wenn eingeschaltet) SignalBot. In der Nachtruhe wartet es. Höchstens einmal je Standzeit und Tag. Unbekannte Werte warnen nie.
* **Vorklimatisierung mit Mindest-Akku:** Unter 20 % (einstellbar) unterbleibt sie, ohne einen Versuch zu verbrauchen; das Thema `vorklima` zeigt 5. Wahlweise nur mit gestecktem Kabel (ab Werk aus, Stand 6). Ist der Stand unbekannt, klimatisiert das Plugin wie bisher.

Geprüft ohne Fahrzeug und ohne Konto, mit einem Prüfbroker und der echten paho-Bibliothek; am Gerät nicht gemessen. Bei einem Verbrenner bleiben `kabel` und `laedt` ein Strich, wenn das Fahrzeug nichts dazu liefert.

## Neu in 0.9.35

Bilder der Einbindung erneuert: Die Seitenbilder zeigen jetzt die Musterprojekt-Seiten in der Hausform (MQTT-Gateway V2 und Befehlsbrücke statt der früheren HTTP-Vorlagen). Sonst keine Änderung gegen 0.9.34.

## Neu in 0.9.34

Hausform der LoxBerry-Plugins (Gruppe 41, wie AudiConnect 0.9.30 und MGiSmart 1.1.28). Alles Neue ist
**ab Werk aus**; herstellerseitig nur mit Attrappen geprüft – weiter BETA.

- **MQTT-Gateway V2:** der Reiter *MQTT* zeigt die Datenpunkte zum Anhaken (Thema, Name in Loxone,
  *Noncached*); der Reiter *Test* prüft, ob alles angehakt ist. Die Liste kommt aus den Themen, nach denen
  der Dienst sendet – Texte und Zeitstempel stehen absichtlich nicht darin.
- **Befehle aus Loxone über MQTT** (Befehlsbrücke 1.0.2): `skoda/befehl/laden`, `klima_an`, `klima_aus`,
  `zieltemperatur`, `ladegrenze`, `scheibe`, `lueftung`, `wecken`, `auffrischen`, `aussentemp`
  (Fahrzeug 2–9 unter `skoda/befehl/<n>/…`). Haken „Befehle über MQTT annehmen“, wirkt nur mit
  *Schreibende Befehle zulassen*. Vorlage zum Import im Reiter *MQTT*.
- **HTTP-Endpunkt abschaltbar** (`endpunkt_ein`): wer die HTTP-Vorlage nutzt, ändert nichts – beim Update
  bleibt der Endpunkt an; eine Neuinstallation hat ihn aus.
- **Vorklimatisierung nach Hausregeln:** Minuten bis zur Abfahrt aus `haus/abfahrt` (Abfahrts-Assistent),
  höchstens zwei „Klima ein“ je Abfahrt (Senden – Abruf – Senden), erledigt erst, wenn Skoda den Auftrag
  angenommen hat; der Merker übersteht einen Neustart. Wählbares Fahrzeug (bis 0.9.33 immer Fahrzeug 1).
  Wahlweise nur, wenn jemand zu Hause ist, und nur bei Kälte oder Hitze (Außentemperatur aus Loxone).
- **Behaltene (retained) Werte gelten nicht mehr als frisch** – nach einem Neustart rechnete die
  Ladeempfehlung bis 0.9.33 mit einem beliebig alten Wert.
- **Abruf bei Ankunft** (Person oder BLE-Tag), **Ladekosten je Ladung** aus `haus/strompreis` (nie
  geschätzt: fehlt der Preis für mehr als 10 % der Energie, bleibt es -1; eine laufende Ladung übersteht
  einen Neustart des Dienstes samt Zeile im Ladeprotokoll), **Ladeempfehlung aus `haus/strompreis`** als
  zweite Quelle, **Meldungen an SignalBot** mit Knopf „Testmeldung an SignalBot“ (Reiter MQTT).
- **LoxBerry-Healthcheck** (`bin/healthcheck`): läuft der Dienst, sind Lebenszeichen und letzter gelungener
  Abruf frisch, stehen MQTT-Gateway, Broker-Verbindung, Datenpunkte V2 und Befehlsbrücke; ohne Zugangsdaten
  „nicht eingerichtet“ (Hinweis, kein Fehler). Keine Zugangsdaten, VIN oder Kennzeichen in der Ausgabe.
- **Update mitten in einer Ladung:** die offene Mitschrift der Ladekosten, die Kosten der letzten
  Ladung, der Merker der Vorklimatisierung und die Wiederholsperre der Ansagen werden mitgerettet.
- Sprachausgabe: Modul 1.2.1, Sonos4Lox und SonoX wählbar, Sprechfrist 20 s.
* **Mehrere Lautsprecher gleichzeitig (Sprachmodul 1.2.1):** Unter der Ausgabeart (jetzt „Ziel 1“) nimmt die Tabelle
  *Weitere Ausgabeziele (gleichzeitig)* bis zu fünf weitere Ziele auf – etwa Google-Lautsprecher (Chromecast 4 Lox NG)
  in einem Raum und Amazon Echo (Alexa-NG) in einem anderen neben dem Loxone Music Server. Die Ansage geht an alle
  eingeschalteten Ziele zugleich (eine Ansage dauert so lange wie das langsamste Ziel, höchstens 20 s);
  scheitert eines, sprechen die anderen. Protokoll und Reiter Test nennen jedes Ziel, im Reiter Test gibt es je Ziel
  eine Testansage. Die bestehende Einstellung ist unverändert Ziel 1; ohne weitere Ziele verhält sich alles wie in
  0.9.33. Antwort an Loxone, MQTT-Themen und Brückenbefehl `ansage` bleiben, wie sie sind.
* **Vor einem Zurückgehen** auf 0.9.33 oder älter die weiteren Ziele entfernen: ältere Fassungen kennen die Liste nicht
  und fielen beim Laden auf die Werkseinstellung der Sprachausgabe zurück.
- Kopfkachel MQTT in Hausform: groß, ob dieses Plugin veröffentlicht; klein Autostart und Fassung des
  Gateways.
- **Restminuten der Klimatisierung über MQTT:** `fahrzeug<n>/klima_restzeit_min`, ganze Minuten bis die
  Zieltemperatur erreicht sein soll, je Minute nachgeführt; 0 erreicht, −1 ohne Aussage (gleich benannt wie
  bei AudiConnect und VolkswagenID). Die Restminuten fürs Laden kommen weiter als `restzeit_min`.
- **−1-Regel:** ein Messwert (nicht zurückbehalten) ohne Aussage geht über MQTT als −1 hinaus statt gar
  nicht (Außentemperatur −999). Die HTTP-Antworten bleiben unverändert.

## Neu in 0.9.33

Einbindung in Loxone in Vollausstattung: vier Seiten aus dem LoxBerry-Plugins Musterprojekt mit vier Bildern
und je einer Schritt-für-Schritt-Anleitung („So übernehmen Sie diese Seite“). Sie ersetzen die eine
Baustein-Liste mit 36 Zeilen.

* **Seite „Skoda-Connect-NG“** (31 Zeilen): Störung aus „keine frischen Daten“ ODER „Lebenszeichen fehlt“
  (Analogwertvalidierung am Laufzähler ZAEHLER, Tmc 900 s) mit 600 s Bestätigung; Ladestand niedrig oder
  Reichweite gering, nur ohne Ladekabel; Ladung beendet; zwei Status.
* **Seite „Skoda-Connect-NG Laden“** (25 Zeilen): Ladegrenze per Schieberegler, Laden nach Ladeempfehlung
  (Hauptschalter ab Werk aus, nur zu Hause, Empfehlung hält 10 Minuten an), Tasten Laden starten und anhalten,
  zwei Status.
* **Seite „Skoda-Connect-NG Klima und Befehle“** (26 Zeilen): Klima jetzt mit Zieltemperatur, Vorklimatisieren
  Mo–Fr 06:40–07:00 per Schaltuhr nur bei Anwesenheit, Klima aus, Scheibenheizung, Standlüftung, Fahrzeug
  wecken, Jetzt abrufen.
* **Seite „Skoda-Connect-NG Fahrzeug“** (36 Zeilen): Fahrzeug offen (nur abgestellt, mit Kofferraum, Motorhaube
  und Licht), Service fällig aus Warnleuchten, Inspektion und Ölservice, drei Status.
* **Berichtigt – wer nach der bisherigen Liste gebaut hat, bitte ansehen:**
  * Die Vorheizkette (#30–#35) konnte nie heizen: SKODA_1_KLIMA_START ist ein Analogbefehl mit der Temperatur,
    ein Impuls schickte „1 Grad“ (vom Plugin abgewiesen); „Wochenuhr“ gibt es in Config nicht (Schaltuhr), und
    der Impulsgeber taktet. Jetzt Formel IF(I1>0;I2;-1) mit der Zieltemperatur.
  * Benachrichtigungen hingen direkt hinter Schwellwertschaltern – die geben bei jeder Abfrage einen kurzen
    Impuls. Jetzt mit Einschaltverzögerung (600 s).
  * „Abruf ausgefallen“ las ALTER und meldete bei stehendem LoxBerry nie. Jetzt Analogwertvalidierung am
    Laufzähler; dort den Haken bei ‚En‘ im Eigenschaftsfenster entfernen.
  * Nie gelieferte Werte (0 vor dem ersten Abruf, Tank und Ölservice beim Elektroauto) lösen keine Meldung mehr
    aus (Formeln davor).
* **Befehlsvorlage:** Zieltemperatur und Klimatisierung senden `temp=<v.1>`, die Ladegrenze `prozent=<v.0>`
  statt des blanken `<v>` – der Endpunkt nimmt die Temperatur nur in halben Grad und die Ladegrenze nur
  ganzzahlig. Wirkt erst nach neuem Import der Vorlage „Befehle (Virtueller Ausgang)“ – oder am vorhandenen
  Befehl in Loxone Config `<v>` von Hand ersetzen.
* **Wartungsvorlage:** Abfragezyklus = Takt × „Wartungswerte alle … Takte“ (ab Werk 7200 s) statt fest 300 s –
  der Dienst holt die Wartungswerte nur jeden 24. Durchgang. Ein vorhandener Behälter bleibt gültig.
* Reiter Einbindung: Schritt 1 nennt den Weg des Musterprojekts (HTTP), Schritt 4 den Wartungstakt, Schritt 5
  `<v.1>`/`<v.0>`, Schritt 7 die Ausfallerkennung am Laufzähler. Reiter MQTT: die Vorklimatisierung zur
  Abfahrtszeit gilt für Fahrzeug 1.
* Englische Oberfläche: die Bausteinnamen stehen deutsch wie im Musterprojekt.
* Dienst und Endpunkt unverändert. Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.32

Baustein-Liste in der Schreibweise des Leitungswerkzeugs, gemeinsame Sprachausgabe 1.1.2.

* **Baustein-Liste (Reiter Einbindung in Loxone):** Die Spalte „Eingänge verbinden mit“ nennt die
  Quellen in fester Form: `#5` statt „I ← #5“, `I1 = #13, I2 = #6` statt „I1 ← #13, I2 ← #6“.
  Was aus der eigenen Anlage kommt (Anwesenheitsmelder, Szene), bleibt in Worten. Gleiche Bausteine,
  gleiche Verbindungen.
* **Sprachausgabe 1.1.2:** gemeinsames Modul und Abschnitt [ANSAGE] mit 157 Sätzen. Den Satz zu einem
  unbekannten Eintrag im Block der Sprachausgabe bringt jetzt das Modul mit; die eigene Umlenkung ist
  gestrichen (gleicher Wortlaut). Dazu aus dem Modul: Zeichenzahl bei kaputtem UTF-8 in Zeichen, die
  Meldung „Port abgewiesen“ nennt das Feld nicht mehr doppelt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.31

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Die Statuskacheln über den Reitern (Dienst, letzter Abruf, Fahrzeuge, MQTT) bleiben, wie sie sind.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Was 0.9.30 ändert

Ansagen über die gemeinsame Sprachausgabe der Plugins dieses Hauses (Nr. 36). Gemessen unter PHP 7.4 und 8.5
gegen Attrappen (Music Server, Alexa-NG); nicht am Gerät, nicht an einem echten Lautsprecher.

* **Neu: das Plugin sagt einzelne Ereignisse an (ab Werk aus).** Reiter Einstellungen, Abschnitt
  „Sprachausgabe“: Loxone Music Server, MusicServer4Home, eine eigene Adressvorlage, Alexa-NG oder
  Google-Lautsprecher (Chromecast 4 Lox NG). Anlässe, jeder einzeln abwählbar: Ladung beendet, Ladung unter
  der Ladegrenze oder mit Störung beendet, Fahrzeug steht offen oder unverriegelt, Licht an, Klimatisierung
  beendet, keine Daten mehr. Angesagt wird nur ein Wechsel, derselbe Anlass je Fahrzeug höchstens einmal je
  Stunde; nach einem Neustart des Dienstes spricht die erste Abfrage nie. MQTT und Loxone bleiben unverändert.
* Adresse des Music Servers und Adressvorlage müssen im Heimnetz liegen.
* Testansage per Knopf im Reiter Test; die Zeile „Sprachausgabe“ zeigt Ausgabeart, letzte Ansage und die
  eingeschalteten Anlässe.
* Die Sprechtoken für Alexa-NG und Chromecast 4 Lox NG stehen nie in der Seite, im Protokoll oder in einer
  Sicherung; eine Sicherungsdatei, die eines trägt, wird abgewiesen. Eine Sicherung von 0.9.29 lässt sich
  weiter zurückspielen.

## Was 0.9.26 ändert

Die Aufforderung am Ende der Installation, die Zugangsdaten des MySkoda-Kontos
einzutragen, erscheint nur noch, wenn `zugang.json` nach dem Zurückspielen keine
E-Mail oder kein Passwort trägt – also bei der Erstinstallation oder wenn die
Rückholung gescheitert ist; nach einem gelungenen Update steht stattdessen
`<OK> Aktualisierung abgeschlossen, Einstellungen uebernommen.` und, wenn der Dienst
vorher angehalten war, dass er angehalten bleibt (gemessen in WSL,
`Pruefung-Skoda-Connect-NG-0.9.26/postinstall_hinweis.md`). Eine Zweitschrift
ohne Einstellungen (`{}` oder ein leeres Konto) wird nicht mehr kopiert und als
„wiederhergestellt“ gemeldet, sondern mit „Sicherung ohne Einstellungen - nichts
zurueckgespielt“.

## Was 0.9.25 ändert

Ein Thema: **alte, behaltene MQTT-Werte werden am Broker abgeräumt und
nachgelesen, nicht mehr über den UDP-Eingang des Gateways.**

* **Das Abräumen im Dienst.** 0.9.24 schickte für `status/fehler_folge` und
  `status/fehlertext` einmal je Präfix ein leeres `retain` an den UDP-Eingang
  und merkte sich „erledigt", sobald das Datagramm hinausging. Der Eingang
  verwirft aber in Stößen 17–70 % der Datagramme; der alte Wert stand dann
  weiter im Broker, und der Dienst versuchte es nie wieder. Jetzt meldet sich
  der Dienst mit den Zugangsdaten aus den Gateway-Einstellungen am Broker an
  (derselbe Weg wie das Mithören fremder Themen, `paho-mqtt`), löscht nur,
  was wirklich behalten dort liegt, liest nach und merkt es sich **erst
  dann**. Gelingt das nicht — Broker nicht erreichbar, Anmeldung abgewiesen,
  `paho-mqtt` fehlt —, merkt er sich nichts und versucht es beim nächsten
  Durchgang wieder; das Protokoll sagt es höchstens einmal je Stunde (fehlt
  `paho-mqtt`: einmal am Tag). Der gültige Wert geht unmittelbar danach
  hinaus. Der Merker von 0.9.24 gilt nicht als erledigt.
* **Mehr Altlast als gedacht.** Bis 0.9.20 galt der Haken *Werte behalten*
  für jedes Thema — auch für `status/ok`, `ok`, `status/ts`,
  `status/zaehler`, `status/dienst`, `empfehlung` und die Messwerte mit
  Zeitbezug. 0.9.21 stellte sie auf flüchtig, räumte aber nie ab. Wer den
  Haken damals gesetzt hatte, hat dort möglicherweise noch ein behaltenes
  `ok=1` stehen, das nach einem Neustart von Broker oder Gateway einen toten
  Dienst als gesund meldet. Abgeräumt wird deshalb jedes eigene Thema, das
  heute flüchtig ist. Fremde Themen unter demselben Präfix bleiben stehen.
* **Die Deinstallation** räumt ebenfalls am Broker ab und misst nach
  (`skoda.py --mqtt-leeren`): alle behaltenen Themen dieses Plugins, auch
  wenn *Werte behalten* inzwischen aus ist — bis 0.9.24 brach sie in diesem
  Fall ab, obwohl Altwerte aus der Zeit mit gesetztem Haken stehen können.
  Bleibt etwas stehen, sagt sie es als `<WARNING>`. Nur wenn der Broker nicht
  erreichbar ist oder `paho-mqtt` fehlt, schickt sie wie bisher leere
  `retain`-Zeilen an den UDP-Eingang — und sagt dazu, dass das nichts
  bestätigt.

**Grenze:** ohne `paho-mqtt` in der Umgebung des Plugins (die Installation
holt es, ein Fehlschlag dort ist erlaubt) räumt der Dienst nichts ab.
Gemessen in WSL an einem eigenen kleinen Broker, der das Retain-Kennzeichen
jedes empfangenen Pakets aufschreibt (`Pruefung-Skoda-Connect-NG-0.9.25`,
54 Fälle, vorher 30 rot, nachher 0) — **nicht** am Gerät und nicht an
mosquitto.

## Was 0.9.24 ändert

Ein einziges Thema: **das Plugin liest, wo sein LoxBerry liegt, statt es zu
raten.** Bis 0.9.23 rechneten `bin/dienst.sh`, `bin/skoda.py`, die
Bedienoberfläche und alle vier Hakenskripte die Wurzel aus dem eigenen
Ablageort — feste Ebenen darüber, in der Oberfläche zusätzlich der feste Pfad
`/home/loxberry/loxberry`. Ein gesetztes `$LBHOMEDIR` wurde dabei übergangen.

Gemessen wurde das am 24.09.2026 in WSL (`Pruefung-Skoda-Connect-NG-0.9.24`,
drei Prüfstände, 93 Fälle; vorher 46 rot, nachher 0, jede der 17 Korrekturen
einzeln zurückgebaut und geeicht). Was vorher geschah:

* `dienst.sh start` in einem fremden Baum legte dort Daten- und
  Protokollordner an und startete einen Dienst; `stop` nahm demselben Baum
  sein `soll_laufen` weg; `status` meldete „gestoppt", statt abzusagen.
* `dienst.sh status` aus einem Prüfarchiv unter
  `<Wurzel>/pruefung/skodaconnect/bin` legte in der **laufenden** Installation
  `data/plugins/bin` und `log/plugins/bin` an — der Ordnername kam aus dem
  Ablageort und hieß deshalb „bin". Nach einem `purge_installation` legte
  schon eine bloße Auskunft den Datenordner wieder an.
* `skoda.py --selbsttest` aus demselben Prüfarchiv ebenso.
* Die Bibliothek der Oberfläche las aus einem ausgepackten Archiv heraus die
  Konfiguration eines fremden Baums, **schrieb** dort aus dessen Zweitschrift
  eine `skoda.json` und lud dessen Sprachdatei.
* `preupgrade.sh` legte in einem fremden Baum Marke und Sicherung ab,
  `postinstall.sh` richtete sich dort ein, `uninstall` löschte dort die
  Zweitschriften mit dem Aktionstoken, und `postupgrade.sh` räumte dort die
  Upgrade-Marke weg — es war das einzige der vier, das **überhaupt nicht**
  nachsah, und meldete mit leerer Wurzel trotzdem „`<OK>` postupgrade
  abgeschlossen".

So ist es jetzt, in allen sieben Dateien gleich:

1. `$LBHOMEDIR` (bzw. das fünfte Argument des Installers), wenn es
   `config/plugins` **und** `data/plugins` trägt;
2. sonst aufwärts suchen, bis ein Verzeichnis `config/plugins`,
   `data/plugins` **und** `config/system/general.json` trägt. Die dritte
   Bedingung ist die entscheidende: die beiden Ordner entstehen auf jedem
   Rechner, auf dem einmal ein Prüfstand ohne `$LBHOMEDIR` gelaufen ist — eine
   `general.json` hat nur eine Anlage;
3. **eine dritte Stufe gibt es nicht.** Ohne Wurzel wird gemeldet und
   abgebrochen: nichts angelegt, nichts gestartet, nichts angehalten, nichts
   gelöscht. `dienst.sh status` antwortet mit 4 („Zustand unbekannt"), alles
   andere mit 1; die Hakenskripte mit einer `<WARNING>`-Zeile und 1.

Dazu:

* **Der Ordnername kommt aus `$LBPPLUGINDIR`**, sonst aus dem Ablageort. Hängt
  LoxBerry bei einer Zweitinstallation einen Zähler an (`skodaconnect_01`),
  zeigten erschlossene Pfade sonst auf die erste Installation.
* **Angelegt wird nur beim Start.** Das `mkdir` stand auf oberster Ebene von
  `dienst.sh` und lief bei jedem Aufruf. Jetzt liegt es in `starten()` und im
  Wächter — dort vor dem Umlenken der Fehlerausgabe, weil `log/plugins` eine
  RAM-Scheibe ist und nach einem Neustart fehlen kann.
* **Eine Gegenprobe vor allem, was schreibt:** liegt `dienst.sh` nicht im
  `bin`-Ordner der Anlage und ist `<ordner>` dort auch kein eingerichtetes
  Plugin, sagt der Aufruf ab. Aus einem ausgepackten Archiv heraus wird nichts
  gestartet und nichts angehalten. Dasselbe in `bin/skoda.py`: der
  Protokollordner entsteht nur in der Anlage.
* **Der feste Pfad `/home/loxberry/loxberry` ist ersatzlos fort** (`sk_paths()`
  und `sk_t()` fragen jetzt beide `sk_lbhome()`).
* **Die Upgrade-Marke darf 300 s vorausgehen.** Bis 0.9.23 galt jede Sekunde
  „Zukunft" als ungültig. Springt die Uhr zurück, nachdem `preupgrade.sh` die
  Marke gesetzt hat, gab die Oberfläche das Formular mitten im Upgrade wieder
  frei — genau der Weg, auf dem ein unverändert abgesendetes Formular in
  0.9.23 das Passwort leer schrieb. `bin/dienst.sh` und `sk_upgrade_laeuft()`
  rechnen jetzt gleich; weiter als 300 s voraus gilt die Marke weiterhin nicht,
  und ohne lesbare Uhr fällt die Prüfung nach wie vor geschlossen aus.

Und ein zweites, kleines Thema: **Aussagen des Dienstes über sich selbst
gehen nie mehr behalten hinaus** (Regeln/07, Entscheidungen vom 18./19.09.2026).
`status/ok`, `status/ts`, `status/zaehler` und `ok` waren es schon;
`status/fehler_folge` und `status/fehlertext` gingen bei „Werte behalten“
(ab Werk an) bis 0.9.23 mit `retain` hinaus — auch im Störungszweig. Stirbt
der Dienst nach der Erholung, stünden „0“ und „-“ für immer im Broker und
sähen aus wie ein gesunder Dienst. Jetzt gehen beide flüchtig hinaus.

Der alte, behaltene Wert wird **einmal je Themenpräfix** abgeräumt: eine
leere Nutzlast mit `retain`, im nächsten Datagramm der gültige Wert. Das
geschieht auch bei ausgeschaltetem „Werte behalten“ — der Altwert stammt aus
der Zeit, als der Schalter an war, und ein flüchtiges `publish` ersetzt ihn
nicht. Ob es geschehen ist, merkt sich der Dienst in `zustand.json`
(Präfix und Themenliste); der Merker wird nur gesetzt, wenn jedes
Lösch-Datagramm ohne Fehler hinausging. UDP bestätigt nichts: verwirft das
Gateway ein Datagramm, bleibt der Altwert trotz Merker stehen und ist dann
im Broker von Hand zu löschen. `fahrzeugN/erreichbar` bleibt behalten — das
meldet die Skoda-Cloud über das Fahrzeug, nicht der Dienst über sich.
Gemessen am empfangenen Datagramm (22 Zeilen, vorher 13 rot, nachher 0,
9 Rückbauten geeicht).

## Was 0.9.23 ändert

Ein einziges Thema: **die Lücke, die jede Aktualisierung aufreißt.** Zwischen
dem Kopieren der neuen Dateien und `postinstall.sh` liegt auf einem Raspberry
Pi fast eine Minute (am Gerät gemessen, Regeln/06: Cron-Datei neu angelegt
03:31:32, `postinstall` erst 03:32:24). In dieser Zeit sind
`config/plugins/<ordner>/` und `data/plugins/<ordner>/` gelöscht — der
Minutentakt läuft trotzdem, und die Bedienoberfläche ist erreichbar.

Gemessen wurde das am 18.09.2026 in einer WSL-Nachbildung, nicht am Gerät: der
Ablauf `preupgrade.sh` → Abräumen → neue Dateien → Minutentakt →
`postinstall.sh` → `postupgrade.sh` mit den echten Skripten dieses Plugins und
einer Attrappe an der Stelle von `bin/skoda.py`. Zwei Befunde:

### Die Oberfläche, in der Lücke geöffnet, löschte das Passwort

Wer in dieser Minute den Reiter *Einstellungen* öffnet, sieht leere Felder —
`zugang.json` ist ja gerade weg. Ein Druck auf **Speichern** schrieb die Datei
dann neu, mit leerem Benutzernamen und leerem Passwort. `postinstall.sh` spielt
die Zweitschrift nur zurück, wenn die Datei fehlt, leer oder `{}` ist; diese
hier war gefüllt. Ergebnis: Das Passwort war nach der Aktualisierung weg, der
Dienst lief nicht mehr an, und im Protokoll stand darüber nichts.

### Der Minutentakt startete den Dienst mitten in der Installation

`postinstall.sh` legt Sollmerker und Zugangsdaten früh zurück und holt den
Dienst erst am Ende zurück — dazwischen lädt `pip` die Bibliothek `myskoda`,
auf einem Pi minutenlang. Der Wächter fand in dieser Zeit einen Sollmerker ohne
laufenden Dienst und startete ihn gegen die halb eingerichtete Umgebung.

### Die Abhilfe: eine Marke

`preupgrade.sh` legt als **Erstes** `data/plugins/<ordner>.upgrade_laeuft` mit
der Unixzeit an — **neben** dem Datenordner, denn den Ordner selbst räumt der
Installateur ab. Solange die Marke gilt, startet `bin/dienst.sh` nichts und die
Oberfläche zeigt nur einen Hinweis: sie heilt nichts, würfelt kein
Aktionstoken und nimmt kein Formular an. `postupgrade.sh` — das letzte
Hakenskript dieser Linie — entfernt die Marke, `uninstall` ebenfalls.

Vier Eigenschaften, jede einzeln gemessen:

* **Älter als 3600 Sekunden, aus der Zukunft oder unlesbar: die Marke gilt
  nicht.** Eine abgebrochene Installation darf Dienst und Oberfläche nicht für
  immer stilllegen.
* **Ohne lesbare Uhr fällt die Prüfung geschlossen aus.** Wer die Zeit nicht
  messen kann, kann das Alter nicht beurteilen und startet deshalb nicht.
* **`postinstall.sh` darf trotzdem starten** (`SK_START_TROTZ_MARKE=1`), denn
  es ist der Einzige, der einen vorher laufenden Dienst zurückholt. Die Marke
  fällt erst danach, in `postupgrade.sh`: fiele sie vorher, könnte der
  Minutentakt genau dazwischen einen zweiten Dienst anlegen.
* Der Reiter **Test** nennt die Marke mit ihrem Alter. Eine liegengebliebene
  Marke fällt damit auf, bevor jemand eine Stunde lang rät.

Ob eine Linie ihre Oberfläche sperrt, ist eine Messung und keine Regel: hier
ging in der Lücke etwas verloren, deshalb sperrt sie.

### Ein Einmallauf ist kein Dienst

`bin/skoda.py` läuft auch als Einmallauf — `--wachzeichen` aus
`cron/cron.01min` jede Minute und `--selbsttest` aus dem Reiter *Test*. Beide
tragen dasselbe erste Argument (ein Python) und dasselbe zweite (den
Dienstpfad) wie der Dauerläufer und waren damit von ihm nicht zu
unterscheiden. Gemessen: die **Deinstallation beendete einen laufenden
`--wachzeichen`-Lauf**, als wäre er der Dienst. Alle vier Stellen, die einen
eigenen Dienst erkennen (`bin/dienst.sh`, `preupgrade.sh`,
`uninstall/uninstall`, `sk_lib.php`) und `bin/skoda.py` selbst verlangen jetzt
zusätzlich, dass es **kein drittes Argument** gibt.

Dazu eine Kleinigkeit derselben Klasse: `uninstall/uninstall` schickte das
harte Signal nach bis zu zehn Sekunden Wartezeit, ohne die Befehlszeile noch
einmal anzusehen. Endet der Dienst in dieser Zeit und wird seine Nummer neu
vergeben, träfe `kill -9` einen Unbeteiligten. Geprüft wird jetzt vor **jedem**
Signal. Dieser Rennfall ist nicht nachstellbar und deshalb auch nicht gemessen.

## Was 0.9.21 ändert

Gemessen am LoxBerry dieses Hauses (17.09.2026) an der frisch installierten
0.9.20: über SSH, im Sandkasten neben dem installierten Plugin und in der
Oberfläche über den Browser. Ein Skoda-Konto und ein Fahrzeug gibt es weiterhin
nicht.

### Der Dienst ließ sich ohne Zugangsdaten starten — und kam danach jede Minute wieder

`postinstall.sh` legt `zugang.json` als `{}` an, und `dienst.sh start` fragte
nur, ob die Datei **da** ist. Am Gerät: Rückgabewert 0, Sollmerker gesetzt,
Dienst wartet mit „Zugangsdaten fehlen". Jetzt liest `dienst.sh` den **Inhalt**
mit dem Python der eigenen Umgebung (bei beschädigter Datei die Zweitschrift)
und setzt den Sollmerker erst, wenn Benutzername und Passwort dastehen
(`Regeln/03`).

Im Sandkasten mit einer Bibliothek, die erst nach dem Laden von `aiohttp` und
`cryptography` abbricht, dreimal gemessen: `dienst.sh` meldete „gestartet"
mit Rückgabewert 0, der Prozess war kurz danach tot, der Sollmerker blieb
liegen — und der Wächter startete ihn bei **jedem** Lauf neu, mit je einer
Zeile im Protokoll. Die drei Sekunden aus `Regeln/03` reichen bei Skoda nicht:
ein gesunder Start braucht auf dem Pi kalt 6 bis 12 Sekunden, bis die
Bibliotheken geladen sind. `skoda.py` legt deshalb nach dem Laden
`data/plugins/<ordner>/dienst.bereit` an, und `dienst.sh` wartet darauf —
mindestens drei, höchstens dreißig Sekunden. Stirbt der Dienst vorher, sind
Sollmerker und PID-Datei weg, und die Meldung zitiert die letzten Zeilen aus
Protokoll und Startausgabe.

Außerdem: der Wächter lenkt seine Fehlerausgabe in `skoda_start.log` (der
Cron-Eintrag verschluckt sie mit `>/dev/null 2>&1`), nimmt ohne Zugangsdaten
den Sollmerker zurück und schreibt einen gescheiterten Neustart ins Protokoll.
`dienst.sh stop` sieht nach, ob der Vorgang wirklich weg ist, statt es zu
behaupten. Und ein „Dienst anhalten" während des Ladens ergibt kein
„Dienst startet" mehr **nach** „Beendigungssignal erhalten".

### Die Themenliste im Reiter *Test* schlug falsch an

Am Gerät rot: „Die Tabelle nennt Themen, die der Dienst nicht sendet:
heim_entfernung_m, ladetempo_kmh, reichweite_batterie_km, zuhause". Der Dienst
sendet alle vier. Der reguläre Ausdruck las `MQTT_FELDER` nur bis zur ersten
schließenden Klammer — und die stand in einem Kommentar `(TEMPO, REICHWBAT)`.
Nachgestellt: der alte Ausdruck fand 30 Felder, der neue 34. Die lokale
Prüfkette blieb grün, weil `skoda_pruefen.py` die Liste mit einem eigenen
Ausdruck liest, der richtig bis zur Klammer am Zeilenanfang geht — die Zeile
im Reiter *Test* selbst hat erst der Blick auf das Gerät gelesen.

### `retain` je Thema, und ab Werk ein

Bis 0.9.20 galt der Haken für **jedes** Thema, das Lebenszeichen
eingeschlossen — ein behaltenes `status/ts` zeigte nach einem Ausfall „lebt".
Jetzt wie in VolkswagenID 0.9.20 und nach dem Hausstandard (`Regeln/07`):
Zustände werden behalten, das Lebenszeichen (`status/ok`, `status/ts`,
`status/zaehler`, `status/dienst`, `ok`) und Messwerte mit Zeitbezug
(`ladeleistung_kw`, `ladetempo_kmh`, `restzeit_min`, `aussentemperatur`,
`empfehlung`) nie. Die Themenliste im Reiter *MQTT* hat eine Spalte
*Behalten*, und eine neue Zeile im Reiter *Test* vergleicht die Liste der
Oberfläche mit der des Dienstes.

Der Haken ist **ab Werk ein**. Dass der UDP-Eingang des Gateways V1 `retain`
annimmt, ist an diesem LoxBerry mit anderen Plugins gemessen (13./14.09.2026).
Eine bestehende Konfiguration behält ihren Wert — wer schon gespeichert hat,
hat dort eine 0 stehen und setzt den Haken selbst.

### Das Mithören fremder Themen ist gemessen — und der Text dazu war falsch

Im Reiter *MQTT* stand: „Verbunden wird … ohne Anmeldung — verlangt Ihr Broker
Zugangsdaten, funktioniert das Mithören nicht." Der Code meldet sich seit 0.9.18
mit Benutzer und Passwort aus den Gateway-Einstellungen an. Am Broker dieses
LoxBerry gemessen, ohne die Zugangsdaten auszugeben: mit ihnen verbunden,
abonniert, einen gesendeten Wert empfangen, Empfehlung gerechnet; mit
erfundenem Benutzer kommt in paho-mqtt 2.1.0 `CONNACK 5` an. Diese Zahl stand
bisher allein in der Meldung — jetzt mit dem Grund in Worten, für die Codes
1–5 und 132–136 (`Regeln/07`).

### Kleineres

* **Gescheiterte Knöpfe** — Dienst starten, eine Aktion im Reiter *Test*, der
  Selbsttest, die Sicherung — stehen unter „Der Vorgang ist nicht gelungen",
  nicht mehr unter „Es wurde nichts gespeichert. Bitte diese Punkte
  berichtigen" (`Regeln/04`).
* **`preupgrade.sh`** fragt `dienst.sh status` und hält über `dienst.sh stop`
  an (`Regeln/06`). Bis 0.9.20 kam nach zwei Sekunden `kill -9` — der Dienst
  braucht bis zu 70. Der Sollmerker wird **vor** dem Anhalten gelesen, sonst
  hätte `stop` ihn weggenommen, bevor die Rettung ihn findet.
* **`postinstall.sh`** zitiert die letzten Zeilen, wenn `myskoda` sich nicht
  laden lässt, statt nur „lässt sich nicht laden" zu sagen.
* **`uninstall`** rechnet bei fehlendem Schlüssel mit der neuen Vorgabe.
* Der Hinweis „Was ungeprüft ist" im Reiter *Test* und am Kopf dieser Datei
  nennt, was inzwischen am Gerät gemessen ist.

## Neu in 0.9.29

Neuinstallation ohne Altlast schon vor dem ersten Öffnen, Baustein-Liste nach A4 (Nachzug B, Bestand 02.10.).
Gemessen im Installer-Prüfstand (WSL) und mit der gerenderten Oberfläche unter PHP 7.4 und 8.5; nicht am Gerät.

* **Neu: `preinstall.sh`.** Bei einer Neuinstallation ohne Upgrade-Marke legt es die Zweitschriften, die Rettung und den Startmerker einer früheren Installation schon vor dem Kopieren der Oberfläche nach `.alt`. Das meldet es einmal. Bisher geschah das erst in `postinstall.sh`. Wer die Oberfläche in der Zwischenzeit öffnete, bekam die Konfiguration samt Aktionstoken der früheren Installation zurück. Eine Aktualisierung bleibt unberührt.
* **Baustein-Liste:** Die Meldung „Fahrzeug ist offen“ läuft über drei ODER (#14 bis #16), jeder Eingang trägt genau eine Quelle. Alle späteren Zeilen rücken um zwei (#15 → #17 … #34 → #36).

**In Loxone:** Eine nach der alten Liste gebaute Logik arbeitet unverändert weiter.

## Neu in 0.9.28

Durchgang mit vier Prüfern (Befunde: `Pruefung-Durchgang-2026-09-29/Skoda_BEFUNDE_UND_VERBESSERUNGEN.md`, Entscheidungen 1, 4, 5, 8, 16, 19 und 26).
Gemessen mit Attrappen für die Škoda-Cloud (myskoda), Broker/Gateway und im Installer-Prüfstand unter PHP 7.4, 8.3 und 8.5; nicht am Gerät, nicht mit echtem Konto.

* **Falsches Fahrzeug:** Ein Schaltbefehl mit `fahrzeug=N` traf bisher die N-te VIN der
  sortierten Liste, gelesen wurde aber über die feste Nummer – kam ein zweites Auto dazu
  oder verließ eines das Konto, schaltete `fahrzeug=1` ein anderes Auto (mit `OK=1`).
  Jetzt schaltet jede Nummer das Auto, das sie liest; eine Nummer ohne Auto wird abgewiesen.
* **`OK` mit Alter:** `OK` geht nach dem Dreifachen des Abruftakts auf 0 (bisher blieb es
  auch bei totem Dienst auf 1); ein Zeitstempel aus der Zukunft gilt als ungültig. Der
  letzte Stand übersteht einen Dienstneustart während einer Cloud-Störung.
* **Dienst:** Startsperre gegen Doppelstart; jeder eigene Dienst wird gefunden und
  angehalten. Ein Tippfehler im Schalter startet keinen Dauerdienst mehr.
* **Beschädigte Konfiguration:** Endpunkt antwortet 503 `KONFIG_KAPUTT`, die Oberfläche
  meldet die Heilung, im Reiter Test eine Pflichtzeile. Konfiguration und Zweitschrift
  haben die Rechte 0600 (sie tragen das Aktionstoken).
* **Speichern:** PRG; bei einer Beanstandung wird nichts gespeichert (auch nicht die
  Zugangsdaten im selben Zug), die Eingaben kommen markiert zurück, nichts wird still
  entfernt. „Einstellungen sichern“ warnt; ein leeres Token in einer Sicherung behält das
  geltende.
* **Neuinstallation:** Alte Zugangsdaten, Token und Bestand einer früheren Installation
  werden nach `.alt` gelegt statt eingespielt; der Dienst startet nicht ungefragt.
  `preupgrade.sh` sichert nur gültige Konfigurationen.
* **MQTT:** `-` für Zustände ohne Aussage (Warnleuchte, Position) und für entfernte
  Fahrzeuge; neue flüchtige Themen `fahrzeugN/ok` und `fahrzeugN/ts`; ein ausgefallenes
  Fahrzeug sendet keine Altwerte mehr; Abräumen bei Präfixwechsel, „MQTT aus“ und
  „Werte behalten aus“; Ladeempfehlung geht auf 0 statt zu verstummen; nur Änderungen,
  voller Satz alle 30 Minuten, 5 ms Abstand.
* Fehlender Pflichtparameter am Endpunkt: 400 statt 503.

## Neu in 0.9.27

Sammelnachzug vom 30.09.2026, sonst keine Änderung: `curl_close()` wird nur
noch unter PHP 7 aufgerufen. Ab PHP 8.0 wirkt der Aufruf nicht mehr, und
PHP 8.5 meldet ihn zur Laufzeit als veraltet. Bei eingeschalteter
Fehleranzeige konnte diese Meldung vor einer Antwort an Loxone landen. Am
LoxBerry mit PHP 7.4 ändert sich nichts.

## Neu in 0.9.17

- **Das Auswahlfeld zeichnet seinen Pfeil selbst.** Bis 0.9.16 kam er von der
  Oberfläche des LoxBerry. Am 05.09.2026 am Gerät gemessen (LoxBerry 4.0.0.15,
  `system/css/components.css`): deren Regel `.lb-content select`
  gibt es erst seit der neuen Oberfläche, und jede eigene Feldregel mit der
  Kurzform `background:` löscht sie wieder. Darauf soll sich eine
  Plugin-Oberfläche nicht verlassen (`Regeln/04`). Sonst ist an dieser
  Fassung nichts geändert.

### Der Dienst konnte sein Protokoll verlieren, ohne dass es auffiel

`log/plugins` liegt auf einer Ramdisk (`/dev/zram0`). Wird sie geleert — beim
Neustart, durch LoxBerrys `log_maint`, oder von Hand —, ist die Datei fort. Ein
`RotatingFileHandler`, der sie beim Start **einmal** geöffnet hat, schreibt
danach bis zum nächsten Neustart in einen gelöschten Inode: keine
Fehlermeldung, keine Datei, kein Hinweis. Auch die Rotation greift dann nicht
mehr.

Diese Fassung benutzt deshalb `WachsameRotation` in `bin/skoda.py` — einen
umlaufenden Handler, der vor jeder Zeile Gerätenummer und Inode vergleicht und
nötigenfalls neu öffnet. Die Standardbibliothek hat für den einen Fall den
`WatchedFileHandler` und für den anderen den `RotatingFileHandler`, aber
nichts, was beides kann; deshalb die eigene Klasse. Der Einmallauf (`--wachzeichen`, Selbsttest) behält seinen einfachen `FileHandler`: ihn startet der Cron bei jedem Lauf neu, er hält keine Datei über Stunden offen.

Auf dem LoxBerry geeicht, vier Prüfungen und in beide Richtungen: schreiben,
nach dem Löschen weiterschreiben, Umlauf bei Überlänge, nach dem Umlauf erneut
löschen. Mit dem alten Handler ist die Zeile nach dem Löschen verloren und
bleibt es, mit dem neuen steht sie in der wieder angelegten Datei. Auf einem
Windows-Arbeitsplatz lässt sich das nicht messen — dort kann eine offene Datei
gar nicht gelöscht werden.

Aufgefallen ist die Bauart am Heimkino-Plugin, dessen Dienst sieben Stunden
ohne Protokolldatei lief, und am laufenden Gerät belegt: der
Midea2Lox-Dienst hielt `midea2lox.log (deleted)` offen, während unter
demselben Namen längst eine neue Datei fortgeschrieben wurde — von außen sah
das Plugin gesund aus. Elf Linien tragen dieselbe Bauart; alle elf sind am
06.09.2026 nachgezogen worden.

**Die zweite Hälfte gehört dem Startskript.** `bin/dienst.sh` hängte die
Ausgabe des Dienstes mit `nohup … >> "$LOGDATEI"` an **dieselbe** Datei, die
der Handler führt. Damit hält die Shell einen zweiten, anhängenden Deskriptor
darauf — und der bleibt auf der gelöschten Datei stehen, gleich wie gut das
Programm nachfasst. Am Gerät gemessen (06.09.2026): sieben laufende Dienste
hielten so eine gelöschte Protokolldatei offen. Die Ausgabe geht jetzt in
`skoda_start.log`, das bei jedem Start geleert wird; das Protokoll gehört
allein dem Handler. Übernommen von AnkerSolix, das es seit 0.9.6 so macht.

Im Sandkasten am Gerät geprüft, in beide Richtungen: mit dem alten Skript
steht die Dienstausgabe im Protokoll und es gibt keine Startdatei, mit dem
neuen ist es umgekehrt — Start, Startdatei, unberührtes Protokoll und Stopp
je sechs von sechs.


## Was 0.9.16 ändert

**Nur Text — und zwar fünf Zahlen, die nicht hielten.** Am Verhalten des
Plugins ändert diese Fassung nichts; kein Skript, keine Oberfläche, keine
Sprachdatei ist angefasst. Wer 0.9.15 laufen hat, gewinnt nichts als
Richtigkeit in den Kommentaren — und verliert nichts.

Der Abschnitt über `purge_installation` in `preupgrade.sh`, `postinstall.sh`
und in diesem README nannte die zweite Aufrufstelle **`:885`**. Gemessen ist
**`:886`**. Um eins daneben — und das ausgerechnet in dem Absatz, der einen
Satz zurücknimmt, *weil* er eine Zahl nannte, die nicht hielt.

Aufgefallen ist es erst **nach** der Veröffentlichung von 0.9.15, beim Lesen
der eigenen Release-Seite. Nachgemessen an derselben Datei, die am 31.08.2026
geholt wurde und am 01.09.2026 byte-gleich noch auf `master` lag (2054 Zeilen,
65 120 Byte):

```
grep -n purge_installation
  233:  &purge_installation("all");
  886:  &purge_installation;            <- die Zeile, um die es geht
  1542: sub purge_installation {

 858:  if ($isupgrade) {
1625:  # 7. Delete plugin folders
1626:  if ($pfolder) {                  <- ohne Prüfung auf $option eq "all"
1629-1632:  rm -rfv .../config/plugins/  bin/  data/  templates/
```

Die übrigen Zahlen (`:233`, `:858`, `:1626`) stimmten.

**Getauscht wurde nicht nur die Ziffer.** Jedes Zitat nennt jetzt den Stand,
für den es gilt, und die suchbare Zeile statt bloß der Nummer. Eine Zahl aus
einer *fremden* Datei ist nur mit ihrem Bezug überprüfbar — die Datei bewegt
sich, und dann bewegt sich die Zahl mit. Genau daran ist der Satz gescheitert,
den 0.9.15 zurückgenommen hat.

**Und der Vollständigkeit halber:** eine Fassung, deren einzige Änderung ein
Kommentar ist, wäre normalerweise keine. Sie entsteht hier, weil eine falsche
Zahl in einem Text steht, dessen ganzer Zweck es ist, eine falsche Zahl zu
berichtigen.

## Was 0.9.15 ändert

Eine dritte Durchsicht, diesmal mit vier unabhängigen Prüfagenten auf einer
Kopie und einer eigenen Prüfbank für die Konfigurationslagen. Der schwerste
Befund war ein Satz, der in diesem Plugin an zwei Stellen stand und **mit dem
Wort „gemessen" versehen war**.

### `data/` überlebt ein Upgrade NICHT — und der Satz, der das Gegenteil sagte

In `preupgrade.sh` und `postinstall.sh` stand seit 0.9.6, `purge_installation`
laufe „ausschließlich im Deinstallations-Zweig", der Sollmerker überlebe das
Upgrade und der Cron-Wächter hole den Dienst ohnehin binnen einer Minute
zurück. Nachgemessen am 31.08.2026 an der Primärquelle — `sbin/plugininstall.pl`
aus dem Zweig `master`, `grep -n purge_installation`:

    :233   &purge_installation("all")   Deinstallation
    :886   &purge_installation          IM UPGRADE-ZWEIG
    :1626  if ($pfolder) {              OHNE Prüfung auf $option eq "all"
    :1629ff  rm -rfv .../config/plugins/$pfolder/  bin/  data/  templates/

Die Zeilennummern gelten für den Stand mit **2054 Zeilen / 65 120 Byte**
(geholt am 31.08.2026, am 01.09.2026 byte-gleich nachgeprüft). Eine Zahl aus
einer fremden Datei ist nur mit ihrem Bezug überprüfbar — die Datei bewegt
sich, und dann bewegt sich die Zahl mit.

Es gibt **zwei** Aufrufstellen, und die zweite steht im Upgrade-Zweig.
`data/plugins/<ordner>/` wird also bei **jeder** Aktualisierung vollständig
abgeräumt: der Sollmerker, der Mehrtagesverlauf, das Ladeprotokoll und der
Zustandszähler. `preupgrade.sh` rettet sie jetzt **neben** den Ordner
(`data/plugins/<ordner>.rettung/`), `postinstall.sh` legt sie zurück und
`uninstall` räumt sie ab. Bewusst **nicht** gerettet wird `sitzung.json`: darin
steht der zwischengespeicherte Refresh-Token, und ein Geheimnis mehr außerhalb
des Konfigordners wäre teurer als eine zusätzliche Anmeldung.

**Die vorhandene Rettung wird erst gelöscht, wenn eine neue steht.**
`preupgrade.sh` läuft bei *jedem* Upgrade, und der Installateur räumt
`data/plugins/<ordner>/` dazwischen ab. Bricht ein Upgrade nach `preupgrade`
ab — kein Netz, Paketfehler, Neustart — und der Anwender spielt erneut ein,
dann ist der Datenordner bereits leer. Ein `rm -rf` gleich zu Beginn hätte in
diesem zweiten Lauf die Rettung des ersten gelöscht und nichts Neues gefunden;
Sollmerker, Mehrtagesverlauf und Ladeprotokoll wären endgültig weg — genau der
Verlust, den die Stelle verhindern soll, nur einen Lauf später. Die neue
Rettung entsteht deshalb daneben und wird erst dann an ihren Platz gerückt,
wenn sie wirklich etwas enthält. Nachgestellt in beiden Lagen: nach Abbruch
und zweitem Anlauf stehen die vier Einträge wieder da, und zwei gewöhnliche
Upgrades hintereinander lassen keinen Rest liegen.

### Eine beschädigte Konfiguration galt als leere

`sk_json_lesen()` gab bei ungültigem JSON stumm ein leeres Feld zurück, und die
Selbstheilung prüfte nur auf `""` und `{}`. Gemessen an einer abgeschnittenen
`skoda.json` mit **intakter Zweitschrift daneben**, ein Aufruf der Oberfläche:

    vorher    skodaconnect.backup.skoda.json  10 Schlüssel, Token AAAA…
              skoda.json                      nicht lesbar, 57 Byte
    nachher   skodaconnect.backup.skoda.json  26 Schlüssel, Token rjvmfg…
              skoda.json                      26 Schlüssel, Token rjvmfg…
              Protokoll                       nichts geschrieben

Einstellungen weg, Aktionstoken neu — also **jede Adresse im Miniserver tot** —,
die intakte Zweitschrift überschrieben, kein Wort im Protokoll. Jetzt wird die
beschädigte Datei als `skoda.json.kaputt` beiseitegelegt, die Zweitschrift
**gelesen** (nicht kopiert) und zurückgeschrieben, und eine Zeile geht ins
Protokoll. Dieselbe Messung nach der Korrektur: alle zehn Schlüssel und das
alte Token stehen wieder da. Der Dienst kennt die Zweitschriften jetzt
ebenfalls — er lief bis 0.9.14 in diesem Fall stumm auf Werkseinstellung, also
mit gesperrter Steuerung und ausgeschaltetem MQTT.

Dazu: geschrieben wird über eine Nebendatei mit `rename()` und mit Prüfung der
Byteanzahl (`file_put_contents` liefert die Länge, nicht `true` — eine
Kurzschreibung auf voller Karte lief bisher als Erfolg durch), die Zweitschrift
wird erst nach erfolgreichem Zurücklesen erneuert, und die Rechte stehen vor
dem Inhalt.

### Die Konfiguration wird jetzt vervollständigt

Eine Konfiguration aus 0.9.13 mit zehn Schlüsseln blieb nach dem Update bei
zehn; die sechzehn später dazugekommenen standen dauerhaft nirgends, und
„fehlt" war von „steht auf dem Vorgabewert" nicht zu unterscheiden. Die
Oberfläche trägt sie jetzt **einmal** nach und schreibt in die Logdatei,
welche. Fremde Schlüssel bleiben dabei stehen — sie sind die Spur einer
Umbenennung, und der Reiter *Test* nennt sie.

### `?selftest=1` am Endpunkt

Ein Token ließ sich nicht prüfen, ohne etwas auszulösen. Der Endpunkt
beantwortet jetzt `?selftest=1&token=…` mit `SELFTEST;OK=1;TOKEN=OK`, ein
falsches Token mit HTTP 403 und `SELFTEST;OK=0;ERR=TOKEN`, ein nicht
eingerichtetes mit `ERR=KEIN_TOKEN_EINGERICHTET`. Kein Gerätekontakt, kein
Schreibzugriff. Alle drei Antworten sind über die CGI-Schnittstelle unter
PHP 7.4 und 8.4 gemessen, und der Dateibaum war danach jedes Mal unverändert.

### Der Reiter *Test* misst fünf Dinge mehr

*Antwortet der eigene Endpunkt?* (echter Aufruf auf `127.0.0.1`, 300 Sekunden
zwischengespeichert, mit drittem Ausgang „nicht feststellbar"), *ist der eigene
Cron-Eintrag da und ist er eine Datei?* (an ihm hängen der Wächter und das
vierte Lebenszeichen), *tragen alle Formulare das Merkmal?* — jetzt **gezählt**
statt behauptet —, *stimmt die Themenliste mit dem Sendecode überein?* und
*sind die fünf Loxone-Vorlagen wohlgeformt?*

### Baustein #12 nannte einen Eingang, den es nicht gibt

Die Baustein-Liste verlangte `SKODA_1_INSPTAGE`. `sk_vorlage()` hängt bei jeder
Art außer `status` die Art in den Namen — der Wartungsabruf erzeugt
`SKODA_1_WARTUNG_INSPTAGE`. Wer die Tabelle von oben nach unten abgearbeitet
hat, saß vor einem Baustein, der nie etwas empfängt, und mit ihm schwiegen die
beiden Bausteine der Inspektionsmeldung. Das hauseigene Prüfwerkzeug hat es
nicht gefunden, weil es nur den Feldnamen verglich, nicht den erzeugten Titel;
es ist mitberichtigt und in beide Richtungen geeicht.

### Zwölf Knöpfe, elf Ablehnungen

Bei gesperrten schreibenden Befehlen sagte der Reiter *Test*: „Die Knöpfe geben
deshalb eine Ablehnung zurück." Für elf stimmte das. Der zwölfte —
*Sofort abrufen* — ging daran vorbei: `sk_befehl_absetzen()` prüfte den Haken
nicht, und der Dienst behandelte `abruf` **vor** der Sperre. Der
Miniserver-Endpunkt sperrt ihn seit 0.9.13 ausdrücklich; drei Stellen, zwei
Wahrheiten. Jetzt eine: gesperrt heißt gesperrt, an allen drei Stellen.

### Der Dienst

* **Zugangsdaten werden vor jedem Anmeldeversuch neu gelesen.** Sie wurden
  einmal beim Start gelesen; wer nach „Anmeldung abgewiesen" das Passwort
  berichtigte, änderte nichts — der Dienst klopfte mit ansteigender Wartezeit
  bis zu einer Stunde weiter mit dem alten an. Und ein **fehlender** Zugang
  beendete den Prozess, worauf der Minutencron ihn zurückholte: 1440 Starts am
  Tag. Er bleibt jetzt am Leben und wartet ansteigend, wie beim abgewiesenen.
* **Ein ausgefallenes Fahrzeug verschwindet nicht mehr.** Der Fahrzeugstand
  wurde als Ganzes ersetzt. Fiel eines mit einer Ausnahme aus und genügte ein
  anderes für `ok=1`, war es aus `loxone.json` fort — der Endpunkt antwortete
  `FAHRZEUG_UNBEKANNT` statt `OK=0`. Zusammengeführt wird jetzt je Fahrzeug,
  und **jedes trägt seinen eigenen Zeitstempel**: `OK` war seit 0.9.12 je
  Fahrzeug, `ALTER` nicht, und damit sah ein ausgefallener Wagen neben einem
  gesunden frisch aus.
* **Die Ladeempfehlung altert.** Ein einmal empfangener Wert ging in jedem Takt
  als frische `EMPFEHLUNG` nach Loxone, auch wenn der Broker längst schwieg.
  Der Zeitstempel dafür wurde in 0.9.14 eingeführt — benutzt hat ihn nur die
  Vorklimatisierung. Neu ist eine **Einstellung** „Höchstalter des empfangenen
  Wertes" (Vorgabe 10800 s, 0 schaltet sie ab); nach Ablauf geht eine **0**
  hinaus und nicht der alte Stand, denn ein virtueller Eingang behält seinen
  letzten Wert.
* **Der CONNACK-Code des Brokers wird gelesen.** Er wurde entgegengenommen und
  verworfen: ein Broker, der die Anmeldung abweist, galt als verbunden, und die
  Gesundheitsprüfung sah nichts. *Am Broker dieser Anlage ist das nicht
  nachgemessen — gemessen ist nur, dass der Wert bisher verworfen wurde.*
* **Der Wurzelordner wird nachgesehen, nicht gezählt.** `SELF.parents[2]` galt,
  sobald es drei Ebenen gab — bei einem Ablageort außerhalb der Installation
  ergab das `/home` oder `/` als LoxBerry-Wurzel. Geprüft wird jetzt, ob dort
  `config/plugins` und `webfrontend` liegen.
* Die Warteschlange arbeitet höchstens zwölf Befehle je Sekunde ab und sagt es,
  wenn mehr liegen; `cache.json` trägt den Zeitstempel des Standes statt bei
  jedem Lauf einen frischen.

### Nachgetragen: vier Punkte, die zuerst offen bleiben sollten

Sie standen als „bewusst nicht angefasst" in der Durchsicht. Nachgemessen
waren drei davon mehr als Schönheitsfehler.

**Den Umlauf der Logdatei besorgt nur noch der Dauerläufer.** Bis 0.9.14 bekam
*jeder* Lauf einen `RotatingFileHandler` — auch der Minutencron. Gemessen in
der installierten Lage: eine 600 023 Byte große `skoda.log`, ein einziger
Aufruf `skoda.py --wachzeichen`, und danach lag `skoda.log.1` mit 600 023 Byte
daneben. Der Umlauf benennt um; Linux lässt das an einer Datei zu, die der
Dauerläufer offen hält, und der schreibt danach in die verwaiste Inode weiter.
Seine Zeilen erscheinen dann nie wieder in `skoda.log` und sind beim nächsten
Umlauf fort — das Protokoll ist die einzige Stelle, an der sich dieses Plugin
erklärt. *(Die Folge selbst ist hier nicht messbar: Windows verweigert das
Umbenennen einer offenen Datei. Gemessen ist der Auslöser, und dass 0.9.15 ihn
nicht mehr auslöst.)* Cron und Selbsttest hängen jetzt nur an; die Kappung in
der Oberfläche kürzt **in** der Datei statt umzubenennen.

**Die Fahrzeugnummer hängt an der VIN, nicht an der Reihenfolge.** Sie entstand
aus der Position in `sorted(vins)`. Lässt die Skoda-Cloud vorübergehend die
erste VIN weg, rutscht das zweite Auto auf `fahrzeug1` — dieselben MQTT-Themen,
dieselben virtuellen Eingänge, anderer Wagen; in Loxone steht der Ladezustand
des einen unter dem Namen des anderen, und nichts daran meldet sich. Die
Zuordnung liegt jetzt in `zustand.json` und wächst nur. Gemessen: erster Lauf
mit zwei Wagen `{VIN1: 1, VIN2: 2}` — genau die bisherige sortierte Reihenfolge,
für bestehende Anlagen ändert sich also nichts; fehlt danach die erste VIN,
bleibt die Zuordnung stehen; ein dritter Wagen bekommt die 3.

**Die Namen der Baustein-Liste werden gebaut, nicht abgeschrieben.** Sie
standen als zwölf Schlüssel in beiden Sprachdateien und mussten von Hand
nachgezogen werden — genau das war bei `#12` unterblieben. Jetzt bildet sie
`sk_eingangsname()`, dieselbe Funktion, aus der auch `sk_vorlage()` ihre Titel
baut. Nebenwirkung: die Nummer ist nicht mehr fest die 1. Gemessen an der
gerenderten Seite — mit den Fahrzeugen 2 und 3 steht dort `SKODA_2_SOC` bis
`SKODA_2_WARTUNG_INSPTAGE` statt zwölfmal `SKODA_1_…`.

**Die Nebendatei trägt die Prozessnummer.** `json_schreiben()` benutzte für
alle Schreiber denselben Namen `<ziel>.tmp`. Dauerläufer und Minutencron
schreiben beide `meldebremse.json`; treffen sie zusammen, veröffentlicht das
`rename` einen halben Inhalt.

**Und einer bleibt bewusst, wie er ist: `LB_MINIMUM=3.0.0`.** Die Frage lag
nahe, weil `postinstall.sh` Python 3.13 verlangt und Debian 12 nur 3.11
liefert. `LB_MINIMUM` prüft aber die **LoxBerry**-Fassung, und es gibt keine,
die Python 3.13 mitbringt — eine höhere Zahl würde die Installation überall
verhindern, ohne irgendwo etwas zu erlauben. Die Prüfung gehört dorthin, wo
sie schon steht: `postinstall.sh` sucht `python3.15`, `3.14`, `3.13` und ein
`python3 >= 3.13`, und bricht sonst mit `exit 1` und einer benannten Meldung
ab. Das ist fail-closed und sagt dem Anwender, was zu tun ist.

### Installation und Deinstallation

`preupgrade.sh` tötete die Nummer aus der PID-Datei ohne zu prüfen, wem sie
gehört (`kill -0` sagt nur, *dass* es sie gibt) — bei einer wiederverwendeten
Nummer traf es einen Unbeteiligten. Es prüft jetzt argumentweise gegen den
vollen Pfad, wie `uninstall` und `dienst.sh` es längst tun. Die Meldung
„Laufender Dienst angehalten" stand außerhalb der Bedingung und erschien auch
bei einer verwaisten PID-Datei. `postinstall.sh` und `uninstall` sind jetzt
fail-closed wie `preupgrade.sh`: sieht die Lage nicht wie ein LoxBerry aus,
geschieht nichts. Das `chown -R … 2>/dev/null` griff nur als root und
verschluckte den Fehlschlag genau dort, wo es gebraucht wird — es läuft jetzt
nur als root und meldet einen Fehlschlag. Und die Zeile „Die Zugangsdaten sind
damit entfernt" stand unbedingt da, auch nach einem gescheiterten `rm`: es wird
nachgezählt, und der Rückgabewert 1 aus dem Dateikopf existiert jetzt wirklich.

### Kleineres

Das MQTT-Thema wurde beim Speichern nach einem weiteren Muster geprüft als
beim Lesen (`auto//skoda` ging durch und wurde beim nächsten Aufruf verworfen —
„Gespeichert" und dann doch der alte Wert). Die Statuskachel „MQTT" und der
grüne Kasten „Nachrichten dieses Plugins können also ankommen" hingen allein am
LoxBerry-Gateway und standen auch bei ausgeschaltetem Plugin-Haken auf Grün.
Die Zeile „MQTT-Gateway" im Reiter *Test* stand auf jeder Anlage ohne MQTT
dauerhaft rot. „Eingereiht, aber keine Antwort" — der dritte, unbekannte
Ausgang — erschien unter der roten Überschrift „Es wurde nichts gespeichert";
es gibt jetzt eine dritte Meldungsart. Ein Selbsttest ohne Ausgabe zeigte gar
nichts an. Die Grenzen der Eingabefelder, die Prüfung beim Speichern und die
`min`/`max`-Attribute kommen aus **einer** Quelle. Die Positionstabelle in
Schritt 4 zeigte zwei von sechs Befehlserkennungen — ausgerechnet `ALTER`
fehlte, auf dem Schritt 7 die Ausfallerkennung aufbaut. `MaxVal` des Zählers
stand auf 10 000 000, obwohl er bei 1000 umläuft. `ALTER` ist nach oben auf
999999 gedeckelt, den Wert, den die Vorlage als `MaxVal` trägt. Die Warnung am
Sicherungsknopf behauptete, die Datei enthalte die Zugangsdaten — sie tut es
nur mit gesetztem Haken, und die Zeile darunter sagte längst das Gegenteil. Der
Satz im Reiter *Test* nannte „die Nummer 0.9.0"; die Fassungsnummer steht nicht
mehr in der Sprachdatei.

## Was 0.9.14 ändert

Eine zweite, tiefere Durchsicht — und sie hat zuerst die **Prüfwerkzeuge**
berichtigt, nicht das Plugin. Vier davon meldeten grün, wo sie nichts oder das
Falsche maßen; einer davon hatte den Fehler, den er finden sollte, als
Sollwert eingetragen. Alle Zahlen unten sind an einem LoxBerry-Nachbau mit
echtem PHP 7.4 **und** 8.4 gemessen.

### Die Loxone-Vorlagen waren eine Bauform zu alt

Verglichen mit den echten Ausfuhren aus Loxone Config fehlten am
Wurzelelement `HintText`, als erstes Kindelement `<Info templateType=…>`, je
Befehlserkennung `Unit` und `HintText`. Ohne `Unit` steht am virtuellen
Eingang eine **nackte Zahl**. `MinVal`/`MaxVal` standen pauschal auf
±2147483647 — damit verschenkt Loxone Reglergrenzen und Plausibilitätsprüfung;
sie kommen jetzt je Feld aus der Feldliste (Prozent 0…100, Schaltwerte 0…1,
überfällige Inspektion darf negativ werden). Der Virtuelle Ausgang trug ein
`CmdErrorValue`, das in **keiner** Ausfuhr und in keinem anderen Plugin des
Hauses vorkommt, und ihm fehlte das `CmdSep`, das 35 Linien führen.

### Ein Absturz, den der Minutencron zur Endlosschleife machte

`zahl()` hatte `int(round(f))` außerhalb des `try`. `float("nan")` gelingt,
`int(nan)` nicht — und erreicht wurde das mit der **rohen Nutzlast eines
fremden MQTT-Themas**. Die Ausnahme verließ die Hauptschleife, der Dienst
endete, `cron.01min` holte ihn binnen 60 Sekunden in denselben Absturz
zurück, mit einer neuen Anmeldung an der Skoda-Cloud je Runde. ESPHome
veröffentlicht `nan` für einen Sensor ohne Wert.

### Die Vorklimatisierung war ein Pegel, keine Flanke

Blieb der Wert des Abfahrtsthemas im Fenster stehen — bei `retain` der
Normalfall —, löste die Klimatisierung **stündlich** aus, Tag und Nacht.
Nachgestellt an `Horcher.abfahrt_faellig()` mit vorgestellter Uhr, nicht an
einem Broker gemessen — den gibt es hier nicht: 0.9.13 fünf Auslösungen in
fünf Stunden, 0.9.14 und 0.9.15 eine. Jetzt zählt, ob seit der letzten
Auslösung ein neuer Wert eingetroffen ist.

### Der Endpunkt: acht Befunde

* Ein Aufruf mit **falschem Token** legte die Konfigurationsdatei an und
  spielte die Zweitschrift zurück — samt eines Aktionstokens, das gerade neu
  gewürfelt worden war. Die Selbstheilung läuft jetzt in der Oberfläche.
* `ladungen` mit einer VIN lieferte die Ladungen **aller** Fahrzeuge, samt
  Ort: `(int)` auf eine VIN ist 0, und 0 hieß „alle".
* Schaltende Aktionen prüften das Fahrzeug **nicht** und reihten Befehle für
  `fahrzeug=99` ein — mit `OK=2`, von einem echten Befehl nicht zu
  unterscheiden.
* `abruf` umging die Sperre *Schreibende Befehle zulassen*, obwohl der
  Dateikopf ihn ausdrücklich darunter führte.
* Ein Zeitstempel in der Zukunft ergab `ALTER=0;OK=1` — die Ausfallerkennung
  griff dann nie.
* Die Fahrzeugliste ging **unbereinigt** hinaus: ein Semikolon im Modellnamen
  machte aus fünf Feldern sechs, ein Zeilenumbruch aus `N=1` zwei Zeilen.
* `sk_w()` lieferte für denselben Wert unter 7.4 einen Strich und unter 8.4
  eine Zahl.
* Eine PHP-Warnung stand samt vollem Dateisystempfad mitten in einer
  Klartextantwort des **unangemeldeten** Endpunkts.

### Oberfläche

Sechs ungeschützte Feldzugriffe (sichtbar, sobald ein Fahrzeug ohne Stammdaten
im Abbild steht — der Regelfall nach HTTP 429). Ein einziger Tippfehler
verwarf bisher **alle** übrigen Änderungen desselben Formulars. Das
MQTT-Formular scheiterte lautlos. „Es wurde nichts gespeichert" war unwahr,
sobald im selben Absenden Zugangsdaten geschrieben oder gelöscht wurden.
Sieben POST-Werte wurden ohne `is_string` in Zeichenketten gezwungen —
`passwort[]=x` landete als `Array` in `zugang.json`. Dazu: der Pflichtsatz
zum Import („zweimal eingelesen heißt doppelte Bausteine") fehlte ganz, die
Legende stand unter statt über den Knopfreihen, und unter MQTT-Gateway V2
stand rundherum weiter viermal, man solle etwas eintragen.

### Installation

Die S-PIN-Abräumung stand hinter sechs `exit 1` — ohne Netz blieb die
Ziffernfolge liegen, während README und Hilfe das Gegenteil versprachen.
`postupgrade.sh` rief `postinstall.sh`, das der Installer ohnehin ausführt:
der ganze `pip`-Baum wurde bei jedem Upgrade zweimal geholt. Die
Prozesserkennung der Deinstallation traf jeden Editor, in dem `skoda.py`
geöffnet war. Die Zugangs-Zweitschriften wurden gelöscht, ohne überschrieben
zu werden. Und mit gesetztem `retain` blieben bis zu 49 Themen im Broker
stehen — 9 Zustandsthemen und 40 **je Fahrzeug**, darunter Standort und
Kennzeichen; sie werden jetzt beim Deinstallieren geleert. *(Die 49 galt bis
0.9.14 als Summe je Anlage. Sie stimmt für einen Wagen; bei zweien sind es 89.
Der Aufräumcode rechnete von Anfang an richtig.)*

### Was am Gerät weiterhin ungeprüft ist

Unverändert: es gibt kein Skoda-Konto und kein Fahrzeug. Zusätzlich ungeprüft
bleiben `retain` am laufenden Gateway und das Mithören fremder Themen.

## Was 0.9.13 ändert

Eine zeilenweise Durchsicht der ganzen Linie. Sieben Befunde sind an einem
LoxBerry-Nachbau mit echtem PHP 7.4 und 8.4 **gemessen** worden, nicht
gelesen; dazu kommen zehn Funktionen, die es vorher nicht gab. Alle Messungen
sind gegen die Fassung 0.9.12 gefahren und danach gegen diese wiederholt.

### Der Rückspielknopf zeigte danach den alten Stand — und ein Druck auf Speichern machte ihn wieder gültig

Der schwerste Befund. Die beiden Sicherungs-Handler standen **hinter** dem
Laden der Anzeigewerte, was der eigene Kopfkommentar der `index.php`
ausdrücklich verbietet. Gemessen unter PHP 8.4 an 0.9.12:

```
Meldung       "Einstellungen zurückgespielt: 12 Werte übernommen."
Feld Takt     300    (in der Datei stand 600)
Feld Thema    skoda  (in der Datei stand neuesthema)
Aktionstoken  altes  (in der Datei stand das neue)
Kasten        "Schreibende Befehle gesperrt", obwohl freigegeben
```

Zwei Folgen. Wer danach auf **Speichern** drückte, schrieb die angezeigten
alten Werte zurück — **sieben von zwölf Werten** waren wieder auf dem Stand
vor dem Zurückspielen. Und die Seite zeigte das alte Token, während die im
selben Zug heruntergeladene Loxone-Vorlage das neue trug; wer eine Adresse
von der Seite abschrieb, bekam dauerhaft HTTP 403, und ein virtueller Eingang
wertet den nicht aus.

### Das Zurückspielen prüfte den Schlüssel, nicht den Wert

Eine von Hand gebaute Datei ging vollständig durch: `intervall: "abc"`,
`takt_stamm: -99`, `temp_min 99` bei `temp_max -5`, ein **Feld** im
Verlaufsfeld, ein **Objekt** im Sitzungsfeld und ein Themenpräfix mit
Leerzeichen. Letzteres zerlegt die Zeile am UDP-Eingang des Gateways: aus
`publish a b;c/soc 55` wird das Thema `a` mit dem Wert `b;c/soc 55`.

Der schärfste Fall war `"steuerung_ein": "0"` — über das Formular nicht
erzeugbar, über eine Datei sehr wohl:

```
PHP    empty("0")           -> true    Oberfläche zeigt „gesperrt"
Python not cfg.get(...)     -> False   Dienst führt den Befehl aus
```

Die Oberfläche meldete also „Schreibende Befehle gesperrt", und ein Knopf im
Reiter *Test* klimatisierte das Auto trotzdem. Es gibt jetzt `sk_regeln()` mit
einer Zulässigkeitsregel je Einstellung; sie gilt für das Formular, für das
Zurückspielen **und** für das Lesen der Datei. Abgewiesen wird, nicht gekappt:
bei einer Datei sähe niemand, dass aus 99999 eine 3600 wurde.

### Es gab keinen Schutz gegen fremde Formulare — der Kommentar behauptete einen

`webfrontend/htmlauth/index.php` schrieb seit jeher, wer ohne gültiges
Formularmerkmal messe, werde „vom Wachposten abgewiesen". Im ganzen Plugin
stand kein `hash_equals`. Gemessen an 0.9.12, ein POST von einer beliebigen
fremden Seite:

```
token_neu=1    -> das Aktionstoken wurde neu gewürfelt
log_leeren=1   -> das Protokoll wurde überschrieben
```

Danach bekommen sämtliche virtuellen Eingänge im Miniserver HTTP 403 — die
Überwachung ist tot, ohne jede Rückmeldung —, und die Spur ist gleich mit weg.
`htmlauth/` schützt gegen den unangemeldeten Aufruf, nicht gegen ein Formular
auf einer fremden Seite: die Anmeldung schickt der Browser automatisch mit.
Es gibt jetzt **eine** Prüfung am Eingang, vor allen Handlern, und alle vier
Fälle sind unter beiden PHP-Fassungen gemessen — auch der vierte, den man
vergisst: ein **leeres** Merkmal, denn `hash_equals('', '')` ist in PHP `true`.

### Der Warntext versprach Zugangsdaten, die nicht in der Datei standen

„Die Datei enthält Ihre Zugangsdaten" stand am Sicherungsknopf — gemessen am
erzeugten Download stimmte es nicht: die Sicherung enthielt nur `skoda.json`,
und Benutzername und Passwort wohnen in `zugang.json`. Damit war der erklärte
Zweck, der Umzug auf einen zweiten LoxBerry, nicht erfüllbar. Es gibt jetzt
einen **Haken**, ab Werk aus, und der Dateiname sagt es mit
(`_mit_zugang`). Dazu ein lesbarer Kopf mit Datum und Fassung, und nach dem
Zurückspielen die Auskunft, was mit dem Dienst geschehen ist.

### Eine fremde VIN startete die Klimatisierung im falschen Auto

`vin_waehlen()` fiel still auf Fahrzeug 1 zurück, sobald die Eingabe weder
Nummer noch bekannte VIN war. Gemessen an einem Konto mit zwei Fahrzeugen:

```
fahrzeug=TMBBBBBBBBBBBBBB2   -> TMBBBBBBBBBBBBBB2   richtig
fahrzeug=TMBJJ7NE9J0123456   -> TMBAAAAAAAAAAAAA1   FALSCHES AUTO
```

Die Musterprüfung des Endpunkts lässt jede 17-stellige VIN durch. Der
Endpunkt verbietet das stille Zurechtbiegen drei Zeilen über seiner eigenen
Musterprüfung; hier stand das Gegenteil. Eine unbekannte VIN wird jetzt mit
**HTTP 404** abgewiesen.

### Die Neuanmeldung nach abgelaufenem Token lief praktisch nie an

Jeder Endpunktfehler wird in `endpunkt()` abgefangen und nur vermerkt — ein
abgelaufener Token äußert sich aber genau dort, an jedem einzelnen Endpunkt,
und erreichte das äußere `except` nie. Übrig blieb `list_vehicle_vins()`, und
das läuft bei gefüllter Liste nur alle `takt_stamm` Zyklen: **einmal pro
Stunde**. So lange scheiterte jeder Abruf. Die Neuanmeldung hängt jetzt an
einem Merker, den jede Stelle setzt, die einen Anmeldefehler sieht — auch die
Warteschlange.

### Ein falsches Passwort erzeugte 1440 Anmeldeversuche am Tag

Nach einer gescheiterten Anmeldung endete der Prozess. Der Sollmerker blieb
liegen, `cron.01min` holte den Dienst binnen 60 Sekunden zurück, und der
versuchte sofort wieder Benutzername und Passwort. Die vorhandene Bremse half
nicht — sie lebt nur innerhalb eines Prozesses. Der Dienst **bleibt** jetzt am
Leben und wartet ansteigend (1, 5, 15, 30, 60 Minuten).

### Weitere Berichtigungen

* **Die Warteschlange lief in Zufallsreihenfolge.** Der Dateiname war
  `bin2hex(random_bytes(8))`; zwei Befehle aus demselben Zyklus liefen mit
  halber Wahrscheinlichkeit verkehrt herum — `laden_start`, dann `laden_stop`
  wurde zu stop, dann start, und das Auto lud. Der Kennung geht jetzt die
  Zeit voran.
* **Befehle verfielen nie.** Ein `klima_start`, das bei gestopptem Dienst
  eingereiht wurde, heizte das Auto beim nächsten Start — auch am Folgetag.
  Sie tragen jetzt eine Frist, und `sk_befehl_absetzen()` prüft selbst, ob der
  Dienst läuft (der Reiter *Test* tat das vorher nicht).
* **Ein misslungenes `unlink` wurde verschluckt** und der Befehl trotzdem
  abgesetzt — die Datei blieb liegen, und die Schleife läuft im Sekundentakt.
  Aus einem `wecken` wurde damit Dauerbeschuss.
* **`ERREICH=1`, wenn niemand es wusste.** `0 if hole(vs,"unreachable") else 1`
  macht aus einem fehlenden Feld eine 1. Drei solche Stellen berichtigt.
* **Fachliche Ablehnungen kamen als HTTP 500.** „Zieltemperatur außerhalb der
  Grenzen" ist kein Serverfehler; jetzt 409.
* **`OK` und `ALTER` galten global.** Bei zwei Autos genügte eines, das
  antwortet: das ausgefallene meldete weiter `OK=1` mit kleinem `ALTER`. Jetzt
  je Fahrzeug, dazu `AUSFAELLE`.
* **`ALTER=-1`** für „noch nie abgerufen" unterlief jede Loxone-Regel der
  Bauart `ALTER > 900`. Jetzt 999999.
* **`kilometerstand_wartung`** wurde belegt und nirgends gelesen; fällt der
  Gesundheitsabruf aus, steht jetzt der Wert aus dem Wartungsabruf da.
* **Der Vorlagenknopf stand fest auf Fahrzeug 1**, obwohl die Tabelle darüber
  die Adressen aller Fahrzeuge zeigt.
* **Fünf von zwölf schaltenden Aktionen waren nirgends dokumentiert**
  (`zieltemperatur`, `scheibe_aus`, `lueftung_start`, `lueftung_stop`,
  `wecken`), drei davon im Reiter *Test* nicht auslösbar. Alle drei Stellen
  entstehen jetzt aus `sk_befehle()`.
* **Der Taktgeber driftete** um die Dauer des Abrufs: bei 300 s Vorgabe und
  20 s Abruf waren es 320 s, während die Oberfläche 300 nannte.
* **Die MQTT-Prüfzeile im Reiter *Test* war grün**, auch wenn der Haken aus
  war und das Plugin gar nichts sendete.
* **`--einmal` übersprang `ms.disconnect()`** — die Abmeldung unterblieb also
  genau in dem Aufruf, der zum Prüfen gedacht ist.
* **Das Stoppfenster in `dienst.sh` war zu klein.** Zehn Sekunden bei 30 s je
  hängendem Endpunkt: das harte Töten war der Normalfall, und ein `kill -9`
  mitten in der Warteschlange lässt einen Befehl spurlos verschwinden. Jetzt
  70 Sekunden.

### Neu

* **Lebenszeichen.** `status/ok`, `status/ts`, `status/zaehler` und
  `status/fehler_folge` gehen bei **jedem** Durchgang hinaus, auch bei einer
  Störung; `status/dienst` kommt vom Minutencron, nicht vom Dienst selbst.
  Über MQTT gab es bisher weder Zeitstempel noch Alter — ein reiner
  MQTT-Anwender konnte einen Ausfall grundsätzlich nicht erkennen.
* **`retain`** wahlweise statt `publish`, ab Werk aus. Das Befehlswort ist im
  Bestand dieses Hauses dreifach belegt, an einem laufenden Gateway aber nie
  nachgemessen — der Kasten am Haken sagt das.
* **Drei Bremsen** gegen HTTP 429: Mindestabstand zwischen Sofortabrufen,
  Höchstzahl schreibender Befehle je Stunde, Entprellung für denselben Befehl
  mit demselben Wert.
* **Heimatort und Geofence.** `ZUHAUSE` (1/0) und `HEIMENTF` (Meter) aus
  Position und eingetragenen Koordinaten. Ohne Eintrag bleiben beide leer.
* **Ladeprotokoll.** Je abgeschlossenem Ladevorgang eine Zeile — Beginn, Ende,
  Ladezustand von und bis, höchste Leistung, Ort. Sichtbar im Reiter
  *Einstellungen* und über `aktion=ladungen`. Die Energie in kWh wird bewusst
  **nicht** ausgewiesen: sie ließe sich nur hochrechnen und sähe dann aus wie
  ein Messwert.
* **Vorlagen für alle vier Endpunkte** und ein **Virtueller Ausgang** mit
  allen zwölf Befehlen. Die Statusvorlage heißt weiter `SKODA_1_SOC` und so
  fort — eine bestehende Einbindung bleibt gültig.
* **Mehrtagesverlauf.** Die Tagesdateien der Vortage lagen da und wurden nie
  angesehen.
* **Konfigurationslage im Reiter *Test*:** fremde Schlüssel, abgewiesene Werte,
  fehlende Schlüssel.
* **Protokollzeilen für Handgriffe.** Die Oberfläche schrieb bisher nie ins
  Protokoll; nach einem fremden Formular oder einem versehentlichen
  Zurückspielen gab es keine Spur.
* **Mithören fremder MQTT-Themen** — freiwillig, ab Werk aus, verlangt
  `paho-mqtt`: eine **Ladeempfehlung** aus Strompreis oder PV-Überschuss (das
  Plugin entscheidet nicht, es empfiehlt) und eine **Vorklimatisierung zur
  Abfahrtszeit**. Letztere ist der einzige Weg, auf dem dieses Plugin von sich
  aus etwas schaltet, und hängt deshalb an zwei Haken. **Beides ist hier nicht
  erprobt** — es gibt weder Broker noch Fahrzeug.

### Was an diesem Stand ungeprüft bleibt

Unverändert alles, wofür ein Konto und ein Fahrzeug nötig sind. Neu dazu:
`retain` am laufenden Gateway, und das Mithören fremder Themen am Broker.

## Was 0.9.11 ändert

Fünf Korrekturen. Die erste verlangt **einen Handgriff in Loxone Config**, die
zweite entfernt ein Geheimnis von der Platte, und eine weitere schließt eine
Lücke, in der bisher gar nicht geprüft wurde.

### Der Suchtext des Kilometerstands war zweideutig — bitte nachtragen

Der virtuelle Eingang für `KM` trug bisher den Suchtext `\iKM=\i\v`. Die
Antwort des Wartungs-Abrufs führt aber `INSPKM=` und `OELKM=` **vor** `KM=`,
und Loxone nimmt die erste Fundstelle. Der Kilometerstand las damit die
Inspektionsvorgabe. Beide Zahlen sehen aus wie ein Kilometerstand — der Fehler
meldet sich nicht.

Alle Suchtexte tragen jetzt das Semikolon: `\i;KM=\i\v`, und sie entstehen an
**einer** Stelle im Quelltext statt an fünf.

> **Was Sie tun müssen:** Wer die Importdatei neu erzeugt, bekommt die
> berichtigten Suchtexte automatisch. Wer die Eingänge behalten will, ändert in
> Loxone Config bei den **drei Eingängen mit `KM` im Namen** den Suchtext von
> `\iNAME=` auf `\i;NAME=`.

### Die S-PIN ist fort — samt dem gespeicherten Wert

Das Formular nahm eine vierstellige S-PIN an und legte sie in `zugang.json`
ab. Benutzt wurde sie **nie**: MySkoda verlangt sie nur für Ver- und
Entriegeln, und das kann dieses Plugin nicht. Der Hilfetext sagte das
selbst — „das Feld ist für eine spätere Fassung vorbereitet".

Diese Vorbereitung kostete die Ziffernfolge, mit der sich das Fahrzeug
aufschließen lässt: dauerhaft auf der Platte, und bei jedem Upgrade in eine
Zweitschrift daneben kopiert. Ein Geheimnis, das nichts bewirkt, ist reines
Risiko.

Das Feld ist deshalb fort, und der Installateur **entfernt einen vorhandenen
Wert** aus `zugang.json` und aus der Zweitschrift — überschreibend, und er sagt
in der Installationsmeldung, dass er es getan hat. Ein Feld zu entfernen und
den Wert liegen zu lassen wäre die schlechteste der Möglichkeiten gewesen: ein
Geheimnis, das niemand mehr sieht und niemand mehr verwaltet. Kommt die
Fassung, die Ver- und Entriegeln anbietet, kehrt das Feld zurück.

### Nach einer Aktualisierung läuft der Dienst wieder

`preupgrade.sh` hält den Dienst an. Ein Merker **neben** dem
Konfigurationsordner sagt dem `postinstall.sh`, dass er lief, und der startet
ihn wieder — sofort und ohne Umweg. Der Merker wird nur gesetzt, wenn der
Vorgang wirklich lief, und in jedem Fall wieder entfernt.

> **Diese Berichtigung war selbst falsch — zurückgenommen am 31.08.2026.**
> Hier stand, `purge_installation` laufe „ausschließlich beim Deinstallieren
> (`:233`)", der Sollmerker überlebe das Upgrade und der Cron-Wächter hole den
> Dienst ohnehin zurück. Die Funktion hat **zwei** Aufrufstellen; die zweite
> (`:886`) steht im Upgrade-Zweig, und ihr Rumpf `rm -rf`t auch
> `data/plugins/<ordner>/`. Der Sollmerker überlebt also **nicht**, und der
> Wächter startet ohne ihn nichts. Damals wurde eine Aufrufstelle gefunden und
> daraus „es gibt nur eine" gemacht — schlimmer noch: mit dieser Begründung
> wurde eine frühere, richtige Aussage überschrieben. Was jetzt gilt und wie es
> gemessen wurde, steht oben unter *Was 0.9.15 ändert*. Der Merker
> `lief_vorher` bleibt richtig und ist seither das Einzige, was einen laufenden
> Dienst nach einem Upgrade sofort zurückholt.

### Die Prozessprüfung war zu weich

`sk_dienst_pid()` fragte `strpos($cmd, 'skoda.py')`. `/proc/<pid>/cmdline`
enthält alle Argumente, durch Nullbytes getrennt — hatte die wiederverwendete
Nummer aus der PID-Datei einen Editor mit geöffneter `skoda.py` erwischt, galt
der als laufender Dienst. Die Oberfläche reihte dann Befehle ein, die niemand
abarbeitet, und meldete „eingereiht" statt „läuft nicht". Verglichen wird jetzt
**argumentweise** gegen den vollen Pfad, wie in der Schwesterlinie Volkswagen
seit 0.9.0.

### Die Reiter werden jetzt geprüft — vorher tat es niemand

Die Reiterleiste entsteht in einer Schleife über `$sk_reiter`. Das ist die
richtige Lösung: die Namen stehen nur einmal da. Nur sucht
`hausstandard_pruefen.py` die Reiter als wörtliche Zeichenketten im Quelltext
und findet in einer erzeugten Leiste keine — die Spalte `tab` blieb ein
**Strich**. Ein Strich liest sich wie „nichts zu beanstanden", er heißt aber
„nichts gemessen". Einen eigenen Test dafür gab es nicht.

Der Reiter *Test* prüft es jetzt selbst, am Quelltext der Oberfläche: eine
Fläche ohne Eintrag in der Liste (der Reiter ist unerreichbar und die Seite
springt nach jedem Absenden zurück) und ein Eintrag ohne Fläche (der Reiter
bleibt leer). Die Leiste selbst wird **nicht** verglichen, und das ist keine
Lücke: sie entsteht aus derselben Liste. Geeicht mit
`Werkzeuge/reiterpruefung_eichung.py` — beide Fälle werden rot, und zwar mit
dem richtigen Grund.

### Baustein #14 hatte vier Eingänge

Bei `UND` und `ODER` ist die Zahl der Eingänge eine Baustein-Eigenschaft, die
Loxone Config selbst setzt; ein dritter Eingang kostet beim nächsten Öffnen
alle Verbindungen, die daran hingen. #14 nennt jetzt zwei Eingänge mit je zwei
Quellen — an einem ODER dasselbe Ergebnis. Bei #30 (ein UND) bleibt es bei
einer Quelle je Eingang: dort verwandelte dieselbe Form das UND still in ein
ODER.

## Was 0.9.4 ändert

Nur eine Richtigstellung, kein Code. In 0.9.3 stand als Begründung für die
mitgezogenen Adressen, `raw.githubusercontent.com` folge einer Umbenennung
nicht. Das ist **falsch** — es folgt ihr; nachgeprüft am alten Repo-Namen.
Der Irrtum stammt aus einem anderen Fall, in dem eine Datei schlicht noch
nicht im Repository lag. Die Adressen bleiben trotzdem auf dem heutigen Namen,
aber aus dem richtigen Grund (siehe unten).

## Was 0.9.3 ändert

**Das Repository heißt jetzt `LoxBerry-Plugin-Skoda-Connect-NG`.** Damit ist
schon am Namen zu sehen, dass dies nicht das alte Plugin ist. `RELEASECFG`,
`PRERELEASECFG`, `ARCHIVEURL` und `INFOURL` sind mitgezogen. GitHub leitet nach
einer Umbenennung zwar weiter — `raw.githubusercontent.com` ebenso,
nachgeprüft —, aber auf ein Weiterleitungsziel sollte sich ein Auto-Update
nicht stützen: Es verschwindet in dem Augenblick, in dem jemand den alten Namen
neu vergibt.

**Der Plugin-Ordner bleibt `skodaconnect`** und damit auch die Adresse, die
Loxone aufruft. Im Miniserver muss nichts angefasst werden.

**Ein Rückfall zeigte in ein fremdes Plugin.** `sk_paths()` fiel auf den festen
Namen `skodaconnect` zurück, sobald `config/plugins/<ordner>` noch fehlte —
etwa im Augenblick der Installation. Genau diesen Ordnernamen trägt aber auch
das eingestellte Vorgängerplugin. Wer es noch installiert hat, bekommt dieses
hier von LoxBerry als `skodaconnect_01`; der Rückfall hätte dann in die
Konfiguration des *fremden* Plugins gezeigt, dort gelesen und geschrieben.
Maßgeblich ist jetzt `LBPPLUGINDIR`, die Auskunft von LoxBerry selbst; der
feste Name greift nur noch, wo der ermittelte nachweislich kein Plugin-Ordner
sein kann (aus dem ausgepackten Archiv heraus heißt er `html`).

**`bin/__pycache__/` ist aus dem Archiv geflogen** und steht jetzt in einer
`.gitignore`. Eine mitgelieferte `.pyc` passt spätestens nach der nächsten
Änderung an `skoda.py` nicht mehr zur Quelle und trägt den Pfad des Rechners
mit sich, auf dem sie entstanden ist.

## Nachfolger eines eingestellten Plugins

Das frühere Plugin [SkodaConnect von M.
Schlenstedt](https://github.com/mschlenstedt/LoxBerry-Plugin-SkodaConnect) steht
auf Fassung 0.2.0 und ist im LoxBerry-Wiki als **EOL** gekennzeichnet. Skoda hat
die Schnittstelle umgestellt; die zugrunde liegende Bibliothek
[`skodaconnect`](https://github.com/skodaconnect/skodaconnect) trägt im eigenen
Repository den Vermerk *DEPRECATED*, ebenso die HomeAssistant-Einbindung
darauf.

Dieses Plugin ist **kein Update**, sondern ein Neubau – bis 0.9.56 auf der
freien Nachfolgebibliothek [`myskoda`](https://github.com/skodaconnect/myskoda),
seit 0.9.57 auf der offiziellen MySkoda Public API. Der Neubau war
genau die Umstellung, die in
[Issue #5](https://github.com/mschlenstedt/LoxBerry-Plugin-SkodaConnect/issues/5)
des alten Repositories gefordert war. Aus dem alten Plugin wurde **kein Code
übernommen**: er ist in Perl geschrieben und spricht eine Schnittstelle an, die
es nicht mehr gibt.

Der als Zwischenlösung empfohlene Umweg über eine HomeAssistant-Integration
plus MQTT-Gateway entfällt damit.

## Voraussetzung: Python 3.9 und ein API-Schlüssel

Seit 0.9.57 genügt **Python 3.9 oder neuer**; Debian 12 (3.11) und Debian 13
(3.13) reichen. Bis 0.9.56 verlangte `myskoda` Python 3.13. Auf einem zu alten
System bricht `postinstall.sh` mit einer benannten Meldung ab.

Den **API-Schlüssel** legt die MySkoda-App an. Skoda erlaubt die Public API
für den eigenen Gebrauch, mit 20 Anfragen je Stunde und VIN; der Schlüssel
läuft nach einer Frist ab und muss dann neu angelegt werden.

## Aufbau

    bin/skoda.py              Abrufdienst (Python, eigene venv)
    bin/dienst.sh             Start, Stopp, Wächter
    cron/cron.01min           minütlicher Wächter
    uninstall/uninstall       Deinstallation (Dienst beenden, Sicherungen löschen,
                              behaltene MQTT-Themen im Broker leeren)
    webfrontend/htmlauth/     Bedienoberfläche (fünf Reiter)
    webfrontend/html/         Endpunkt für den Miniserver + gemeinsame Bibliothek

Drei Aufgaben, drei Dateien: Die Oberfläche bedient, der Dienst ruft ab, der
Endpunkt bedient den Miniserver. Weder Oberfläche noch Endpunkt sprechen je
selbst mit der Skoda-Cloud — sie lesen den Zwischenspeicher und legen Befehle
in einer Warteschlange ab, die der Dienst im Sekundentakt abarbeitet.

## Weitere Voraussetzungen

* **`python3-venv`.** Systemweites `pip3 install` scheitert auf Debian 12/13 an
  PEP 668 (`externally-managed-environment`); deshalb eine eigene venv unter
  `bin/plugins/skodaconnect/venv`.
* MQTT-Gateway eingeschaltet, wenn die Werte per MQTT kommen sollen. Es ist seit
  LoxBerry 3 Bestandteil des Systems und wird unter *System → MQTT Gateway*
  aktiviert, nicht nachinstalliert.

## Zugangsdaten

Seit 0.9.57 ist es der **API-Schlüssel** der MySkoda Public API, angelegt in
der MySkoda-App. Er liegt in `config/plugins/skodaconnect/zugang.json` mit den
Rechten 0600, nicht in der Konfiguration, die die Oberfläche anzeigt, und nie
in der Loxone-Projektdatei; er wird nie angezeigt und nie protokolliert und
geht in der Kopfzeile `X-API-Key`, nie in der Adresse. Benutzername und
Passwort aus früheren Fassungen bleiben liegen, bis sie mit dem eigenen
Haken gelöscht werden; benutzt werden sie nicht mehr.

Ein S-PIN-Feld gab es von 0.9.11 bis 0.9.57 nicht: das Plugin benutzte die
S-PIN nicht. Seit 0.9.58 kehrt es für die Standheizung zurück (Abschnitt
„Neu in 0.9.58“); die S-PIN liegt dann in `zugang.json` neben dem Schlüssel.
Eine S-PIN aus einer Fassung bis 0.9.10 räumt `postinstall.sh` weiter ab.

*(Bis 0.9.12 stand hier weiter „Ein S-PIN-Feld gibt es" — im Widerspruch zum
Abschnitt über 0.9.11 dreißig Zeilen weiter oben. Berichtigt mit 0.9.13.)*

**Löschen** geht seit 0.9.2 über ein eigenes Häkchen im Reiter *Einstellungen*.
Ein leer gelassenes Schlüsselfeld löscht bewusst **nichts** — sonst stünde
irgendwann ein leerer Schlüssel in der Datei, ohne dass es jemand merkt. Genau
diese Vorsicht machte den umgekehrten Weg vorher unmöglich. Gelöscht wird
`zugang.json` **und** die Sicherung `config/plugins/skodaconnect.backup.zugang.json`
— sonst hätte `postinstall.sh` den Schlüssel bei der nächsten Neuinstallation
wieder eingespielt. Beide Dateien werden vor dem Entfernen überschrieben.

## Endpunkte für Loxone

Alle Aufrufe brauchen das Token aus dem Reiter *Einbindung in Loxone*.
Die Fahrzeugnummer ist fest je Fahrgestellnummer (lesend wie schaltend);
statt ihrer darf überall auch die Fahrgestellnummer stehen
(`fahrzeug=TMB…`).

| Aufruf | Zweck |
|---|---|
| `?token=T&aktion=status&fahrzeug=N` | `SKODA;OK=..;SOC=..;TANK=..;REICHW=..;KM=..;VERR=..;TUEREN=..;FENSTER=..;KOFFER=..;HAUBE=..;LICHT=..;KLIMA=..;ZIELTEMP=..;AUSSEN=..;WARN=..;ERREICH=..;BEWEG=..;ZUEND=..;ZUHAUSE=..;HEIMENTF=..;EMPFEHLUNG=..;AUSFAELLE=..;ZAEHLER=..;ALTER=..;STANDHZ=..;STANDHZMODUS=..;STANDHZDAUER=..;STANDHZZIEL=..` (seit 0.9.57 stehen `AUSSEN`, `WARN`, `ERREICH`, `ZUEND` immer auf „-“; die vier `STANDHZ`-Felder seit 0.9.58) |
| `?token=T&aktion=laden&fahrzeug=N` | `LADEN;OK=..;SOC=..;LAEDT=..;LADEKW=..;TEMPO=..;RESTMIN=..;LADEGR=..;KABEL=..;REICHWBAT=..;ALTER=..` |
| `?token=T&aktion=wartung&fahrzeug=N` | `WARTUNG;OK=..;INSPTAGE=..;INSPKM=..;OELTAGE=..;OELKM=..;KM=..;WARN=..;ALTER=..` (seit 0.9.57 tragen nur `KM`, `OK`, `ALTER` Werte, die übrigen „-“) |
| `?token=T&aktion=position&fahrzeug=N` | `POSITION;OK=..;BREITE=..;LAENGE=..;ZUHAUSE=..;HEIMENTF=..;ALTER=..`, dazu `ADRESSE;<Anschrift>` in einer zweiten Zeile |
| `?token=T&aktion=ladungen&fahrzeug=N` | das Ladeprotokoll, eine Zeile je abgeschlossenem Vorgang |
| `?token=T&selftest=1` | `SELFTEST;OK=1;TOKEN=OK` &mdash; prüft nur das Token, löst nichts aus |
| `?token=T&aktion=fahrzeuge` | Liste der erkannten Fahrzeuge |
| `?token=T&aktion=roh` | vollständiges Abbild als JSON |
| `?token=T&aktion=klima_start&temp=21` | Klimatisierung starten |
| `?token=T&aktion=klima_stop` | Klimatisierung anhalten |
| `?token=T&aktion=laden_start` / `laden_stop` | Ladevorgang starten/anhalten |
| `?token=T&aktion=ladegrenze&prozent=80` | Ladegrenze setzen (50–100 in Zehnerschritten) |
| `?token=T&aktion=lueftung_start` / `lueftung_stop` | Standlüftung |
| `?token=T&aktion=standheizung_start&fahrzeug=N&dauer=30&modus=HEATING&temp=21` / `standheizung_stop` | Standheizung (seit 0.9.58; `dauer` 1–60 Minuten, `modus` HEATING oder VENTILATION, `temp` – jeder Parameter darf fehlen; nur mit S-PIN und „Befehle mit S-PIN erlauben“, wenn das Fahrzeug die S-PIN verlangt) |
| `?token=T&aktion=zieltemperatur`, `scheibe_ein`, `scheibe_aus`, `wecken` | seit 0.9.57 entfallen: `SET;OK=0;GRUND=ENTFALLEN` (HTTP 410) |
| `?token=T&aktion=abruf` | sofort abrufen statt auf den Takt zu warten |

**Ein Strich als Wert** heißt: dieser Wert liegt nicht vor. Es wird bewusst
keine 0 gesendet — eine 0 wäre eine stille Falschaussage. Loxone behält dann
den letzten gültigen Wert; deshalb gehören `ALTER` und `OK` immer mit
ausgewertet. `OK` steht auf 0, sobald `ALTER` größer ist als das Dreifache
des Abruftakts.

**Fertig verbunden im Musterprojekt.** Die Bausteine der vier Baustein-Listen im Reiter
*Einbindung in Loxone* stehen fertig verbunden auf den Seiten „Skoda-Connect-NG“,
„Skoda-Connect-NG Laden“, „Skoda-Connect-NG Klima und Befehle“ und „Skoda-Connect-NG Fahrzeug“ im
[LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen. Das Musterprojekt nutzt die vier
HTTP-Vorlagen; analoge Befehle tragen `<v.1>` (Temperatur) bzw. `<v.0>` (Ladegrenze).

Schaltende Aufrufe antworten mit `SET;OK=…`: `1` angenommen, `0` abgelehnt (mit
Grund), `2` eingereiht, aber innerhalb der Wartezeit ohne Antwort — also
Ergebnis unbekannt.

**Was `OK=1` nicht heißt.** Der Dienst läuft ohne die Ereignisleitung der
Bibliothek (die verlangt eine Firebase-Anmeldung) und wartet deshalb nicht auf
die Bestätigung des Fahrzeugs. `OK=1` bedeutet: die Skoda-Cloud hat den Auftrag
angenommen. Ob das Fahrzeug ihn ausgeführt hat, zeigt erst der nächste Abruf.
Wer sicher sein will, wertet den zurückgelesenen Zustand aus und nicht die
Antwort auf den Befehl.

## Was das Plugin nicht kann

* **Ver- und Entriegeln.** Bewusst nicht eingebaut. Es lässt sich ohne
  Fahrzeug nicht verantwortungsvoll erproben.
* **Reifendruck.** Die Bibliothek liefert ihn nicht — es gibt nur die
  Warnleuchten-Kategorie `TIRE`, keinen Zahlenwert. Ein erfundener Wert wäre
  schlimmer als keiner.
* **Hupe und Lichthupe.** Aus demselben Grund weggelassen wie das Verriegeln.

## Deinstallation

`uninstall/uninstall` erledigt die zwei Dinge, die LoxBerry **nicht** selbst
wegräumt:

* **Die beiden Sicherungsdateien** `config/plugins/<ordner>.backup.skoda.json`
  und `.backup.zugang.json`. Sie liegen absichtlich *neben* dem
  Plugin-Konfigordner, damit Einstellungen und Zugangsdaten ein Update
  überstehen; eine Neuinstallation legt liegengebliebene Zweitschriften nach
  `.alt` und spielt sie nicht ein. Beim Deinstallieren ist genau das
  falsch: in `zugang.json` steht der API-Schlüssel (bei älteren
  Installationen auch Benutzername und Passwort des MySkoda-Kontos). Wer das Plugin entfernt, erwartet nicht, dass seine
  Zugangsdaten liegen bleiben.
* **Den laufenden Abrufdienst.** Er wurde mit `nohup` gestartet und hängt an
  keinem Elternprozess, den LoxBerry beenden würde — ohne dieses Skript liefe
  er nach der Deinstallation weiter und meldete sich weiter bei Škoda an.

Der Dienst wird dabei über die PID-Datei **und** über einen Vergleich der
Befehlszeile gefunden: `/proc/<pid>/cmdline`, zweites Argument, voller Pfad.
Nicht `pgrep -f` (findet die eigene Suche mit), nicht `ps -C`/`killall` (die
vergleichen den *comm*-Namen, der bei einem Skript mit Shebang `python3`
lautet — beide finden gar nichts) und keine Teilstringsuche (die träfe einen
Editor, in dem `skoda.py` offen ist, oder ein zweites Exemplar des Plugins).
`bin/dienst.sh` prüft seit 0.9.1 auf demselben Weg.

Im MQTT-Broker räumt `uninstall` die behaltenen Themen dieses Plugins ab —
am Broker, mit den Zugangsdaten aus den Gateway-Einstellungen, und misst
danach nach (`skoda.py --mqtt-leeren`), auch unter früheren Präfixen, die
zum Abräumen vorgemerkt sind; fremde Themen unter demselben Präfix bleiben
stehen. Die `.alt`-Ablage einer Neuinstallation räumt sie ebenfalls ab. Ohne das blieben bei gesetztem Haken *Werte behalten* (ab Werk
seit 0.9.21) bis zu 49 Themen dauerhaft im Broker stehen, darunter Standort
und Kennzeichen des Fahrzeugs. Ist der Broker nicht erreichbar oder fehlt
`paho-mqtt`, geht je Thema eine leere `retain`-Zeile an den UDP-Eingang des
Gateways; das bestätigt nichts, und die Ausgabe der Deinstallation sagt es.

## Was in 0.9.2 nachgemessen und geändert wurde

Acht Beanstandungen aus einer Durchsicht wurden am Code nachgestellt, bevor
etwas geändert wurde. Fünf trafen zu, zwei teilweise, eine nicht.

**Zugangsdaten ließen sich nicht löschen** — trifft zu, siehe oben. Beim
Umsetzen fiel auf, dass ein Löschen von `zugang.json` allein nichts nützt,
solange die Sicherung daneben liegen bleibt.

**Zieltemperatur mit Komma** — **trifft nicht zu.** Beanstandet war, der
Test-Reiter weise `21,5` mit einem strengeren Muster ab als der Endpunkt.
Das Muster in `sk_test.php` erlaubt tatsächlich nur den Punkt — die Zeile
**darüber** ersetzt das Komma aber vorher durch einen Punkt. Nachgemessen mit
der ganzen Funktion:

| Eingabe | `sk_test_aktion('klima_start')` |
|---|---|
| `21,5` | eingereiht |
| `21.5` | eingereiht |
| `21,3` | abgewiesen — richtig, es sind nur halbe Grad erlaubt |

Dieselbe Umwandlung steht an zwei weiteren Stellen: im Endpunkt
(`html/index.php`, vor dem Einreihen) und in `zahl()` in `skoda.py`. Drei
unabhängige Schichten, keine davon lückenhaft.

**`file()` beim Anzeigen des Protokolls** — Befund richtig, vorgeschlagene
Abhilfe falsch. An einem 512 kB großen Protokoll (7521 Zeilen, 400 gewünscht),
in PHP 7.4 und 8.1 gleich:

| Verfahren | Zeit | Speicherspitze |
|---|---|---|
| `file()` + `array_reverse` (bisher) | 0,3 ms | 1503 kB |
| `exec("tail -n 400")` (Vorschlag) | 1,9 ms | 79 kB |
| rückwärts mit `fseek` (jetzt) | **0,1 ms** | 167 kB |

Der Speicherhinweis war berechtigt, `tail` aber der schlechteste der drei
Wege: ein Prozessstart kostet mehr, als das Einlesen je gespart hat. 1,5 MB
Spitze sind bei einem `memory_limit` von 128 MB ohnehin kein Engpass — die
Änderung erfolgte, weil rückwärts lesen in *beidem* besser ist und keine
Shell braucht, die man wieder absichern müsste.

**Kein Zeitlimit in `skoda.py`** — Befund richtig, Begründung falsch.
`aiohttp` hängt **nicht** unbegrenzt; nachgemessen gegen ein Gegenstück, das
die Verbindung annimmt und dann schweigt, lautet die Vorgabe der Bibliothek
`ClientTimeout(total=300, sock_connect=30)`. Fünf Minuten sind hier trotzdem
unbrauchbar: ein Fahrzeug wird über **neun Endpunkte nacheinander** abgefragt
(gemessen: neun stumme Endpunkte mit 1 s Grenze brauchen 9,0 s). Hochgerechnet
sind das 2700 s je Fahrzeug bei einem Takt von 300 s — der Dienst wäre nicht
abgestürzt, sondern einfach weg, und die Befehlswarteschlange, die im selben
Ablauf hängt, nähme in dieser Zeit nichts mehr an. Jetzt: 30 s je Abruf, 60 s
je Schreibbefehl und je Anmeldung, dazu `ClientTimeout(total=90)` auf der
Sitzung als Auffanglinie. Worst case damit 270 s statt 2700 s je Fahrzeug.
Gegenprobe auf Verbindungslecks: 120 abgebrochene Abrufe hinterlassen
**0 belegte Verbindungen**, der Vorrat läuft nicht leer.

**Leere Zahlenfelder** — trifft zu. Ein leeres Feld lief in dieselbe harte
Fehlermeldung wie `abc`. Zurückgefallen wird jetzt aber auf den **bisher
gespeicherten** Wert, nicht auf den Werkswert wie vorgeschlagen: Wer den Takt
auf 600 gestellt hat und das Feld versehentlich leert, bekäme sonst
stillschweigend wieder 300 — eine Änderung, die er nie eingegeben hat. Und es
wird gesagt, statt still getan. Unsinnige Eingaben werden weiterhin hart
abgewiesen.

**`escapeshellcmd()`** — Mechanismus bestätigt, im Betrieb nicht auslösbar.
Nachgestellt mit dem Pfad `/tmp/sk/mit ordner/venv/bin/python3`:
`escapeshellcmd` liefert Code 127 (`sh: 1: /tmp/sk/mit: not found`), weil es
Sonderzeichen entschärft, aber **keine** Anführungszeichen setzt;
`escapeshellarg` liefert Code 0. Der Pfad lautet im Betrieb
`<LoxBerry-Wurzel>/bin/plugins/<name>` und enthält kein Leerzeichen. Alle vier
Stellen wurden trotzdem umgestellt — `escapeshellarg` ist das richtige
Werkzeug und kostet nichts.

**Verlorene Fehlerdetails beim Re-Login** — trifft zu. Nachgestellt mit der
Schleife aus `skoda.py`: schlägt die Neuanmeldung fehl, stand im Zustand
weiterhin *„Die gespeicherte Sitzung ist abgelaufen"*, obwohl in Wahrheit
*„Anmeldung abgewiesen: Benutzername oder Passwort stimmen nicht"* zutraf —
man sucht dann an der falschen Stelle. Der Grund der Neuanmeldung überschreibt
jetzt den alten.

**Nebenbefund: die Reiter brauchten JavaScript.** Der Kommentar über der
Reiterleiste versprach, die Seite sei „weiterhin bedienbar", wenn das Skript
ausfällt. Nachgemessen: `sm-active` wurde ausschließlich vom Skript vergeben,
ohne JavaScript war **keine** der fünf Flächen sichtbar. Reihenfolge,
Beschriftung und Positivliste kommen jetzt aus einem einzigen Feld, und der
Server setzt `sm-active` selbst; alle fünf Reiter sind über `?form=…` ohne
JavaScript erreichbar, unbekannte Werte fallen auf *Einstellungen* zurück.
Zwei PHP-8-Warnungen (`Undefined array key "mqtt_topic"` und `"email"`)
wurden dabei ebenfalls beseitigt.

## Datenschutz

Es sind keine persönlichen Daten im Plugin enthalten. Zugangsdaten und alle
Einstellungen liegen ausschließlich in der lokalen Konfiguration. Verbindungen
gibt es nur zur MySkoda Public API und, bei der Installation, zu den
Debian-Paketquellen.

## Lizenz

MIT — siehe [LICENSE](LICENSE). Seit 0.9.57 nutzt die Cloud-Anbindung die
offizielle MySkoda Public API; bis 0.9.56 die Bibliothek
[myskoda](https://github.com/skodaconnect/myskoda) (ebenfalls MIT). Umfang,
Kontingent und Nutzungsbedingungen der Schnittstelle legt Skoda fest. Das Projekt ist weder mit Škoda Auto
verbunden noch von dort unterstützt.

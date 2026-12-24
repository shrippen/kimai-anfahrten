# Fahrten & Fahrtkosten für Kimai (MileageBundle)

Open-Source-Plugin für [Kimai](https://www.kimai.org/): Fahrten erfassen, **automatisch aus der GPS-Historie von
[Dawarich](https://dawarich.app) erkennen** und am Jahresende eine Aufstellung für die Steuererklärung bekommen —
für **Selbstständige (EÜR)** und **Arbeitnehmer (Anlage N)**. Eigenes Auto, Mietwagen, Firmenwagen, Bahn oder Fahrrad
werden jeweils steuerlich passend behandelt.

**Voraussetzung: Kimai ≥ 2.64** (getestet mit 2.67). Berechnungshilfe ohne Gewähr, keine Steuerberatung.

| | |
|---|---|
| **Plugin-ID** | `MileageBundle` |
| **Lizenz** | [GPL-3.0-or-later](LICENSE) |
| **PHP** | ≥ 8.1 |
| **Entscheidungen** | [ENTSCHEIDUNGEN.md](ENTSCHEIDUNGEN.md) |

Das Plugin hat einen eigenen Bereich **Fahrten** in der Seitenleiste (direkt unter Zeiterfassung).

![Fahrten](docs/shots/trips-de-default.webp)

## Funktionen

**Erfassen**
- Fahrten mit Art (Arbeitsweg, Dienstreise, Familienheimfahrt und Rückfahrt, Privat), Fahrzeug, Kennzeichen, Start/Ziel, km, Hin- und Rückfahrt,
  Übernachtung, Kosten, Projekt, Anlass
- „Fahrt erfassen" direkt am Zeiteintrag, Arbeitswege aus Tagen mit Arbeitszeit erzeugen, Fahrten duplizieren
- CSV-Import (erkennt Trennzeichen, Zeichensatz, deutsche/englische Spalten — auch den eigenen Export), REST-API

**Dawarich**
- Nutzt die **Tracks von Dawarich** (`/api/v1/tracks`) mit ihren Abschnitten und dem von Dawarich erkannten
  **Transportmodus** — keine eigene Auswertung der GPS-Punkte. Voraussetzung ist eine Dawarich-Version mit Tracks;
  ohne Tracks (zu alte Version oder noch nicht berechnet) gibt es eine Meldung statt einer Schätzung.
- Strecke für ein Zeitfenster messen, Kartenvorschau der Strecke: Summe der Dawarich-Abschnittslängen im Fenster;
  angeschnittene Abschnitte zählen anteilig nach der Zeit, Standzeiten ab der Stopp-Dauer zählen nicht
- **Automatische Fahrterkennung**: aufeinanderfolgende gefahrene Abschnitte eines Tracks sind eine Fahrt.
  Fuß-, Lauf- und Radwege (abschaltbar) und Standzeiten ab der Stopp-Dauer beenden eine Fahrt — ein Fußweg
  zwischen zwei Autofahrten ergibt zwei Fahrten; bei Bahn, Bus oder Motorrad wird das passende Verkehrsmittel
  vorgeschlagen.
  Zuhause ↔ Büro wird als Arbeitsweg vorgeschlagen, Fahrten rund um einen Zeiteintrag beim Kunden als Dienstreise
  mit Projekt. Übernehmen, bearbeiten oder verwerfen.
- **Läuft von selbst**: einmal am Tag, beim ersten Seitenaufruf in Kimai, werden die vergangenen Tage erkannt
  (bis gestern; eine Fahrt von heute könnte noch laufen). Die Seite wartet nicht darauf: der Browser stößt die
  Erkennung danach im Hintergrund an. Ergebnis sind Vorschläge unter *Erkannte Fahrten*, nichts wird ohne
  Bestätigung gebucht. Abgeschlossene Monate werden übersprungen, schon erkannte Fahrten nicht doppelt angelegt.
  Ist Dawarich nicht erreichbar, steht der Fehler auf der Seite *Erkannte Fahrten*, neuer Versuch nach einer Stunde.
  Abschaltbar in den Systemeinstellungen und je Nutzer im Profil.
- **Orte statt Namen**: Start und Ziel einer erkannten Fahrt sind Orte mit Koordinaten — eigene Orte, aus Dawarich
  übernommene *Areas* und *Places*, oder **vorläufige Orte**, die automatisch dort angelegt werden, wo eine Fahrt
  außerhalb aller Orte endet (Radius einstellbar, Standard 200 m); die nächste Fahrt, die darin beginnt, startet an
  diesem Ort. Die Adresse kommt vom Geocoder der Dawarich-Instanz (`/api/v1/places/nearby`), sonst vom optional
  eingestellten Nominatim/Photon, und wird am Ort gespeichert. Im Ort-Dialog lässt sich eine **Adresse suchen**
  (oder die des gewählten Kimai-Kunden) statt Koordinaten einzutippen; der Text geht an dieselbe Quelle.

![Erkannte Fahrten](docs/shots/suggestions-de-default.webp)

**Fahrzeuge & Fahrtenbuch**
- Fahrzeuge mit Kennzeichen, Halter, Nutzungszeitraum, km-Stand, Betriebsvermögen, 1-%-Regel/Fahrtenbuchmethode
- **Mietvorgänge**: Miet- und Tankkosten werden auf alle Mietwagen-Fahrten im Zeitraum nach km verteilt —
  abziehbar ist nur der Anteil der Dienstreisen
- Fahrtenbuch pro Fahrzeug und Jahr mit Prüfung auf km-Stand-Lücken und fehlende Angaben, CSV und Druck/PDF
- **Monatsabschluss** (danach nur mit Sonderrecht änderbar) und **Änderungsprotokoll** für jede Fahrt. Was Beträge
  abgeschlossener Monate ändert, ist auch bei Fahrzeugen, Orten und Mietvorgängen gesperrt und wird protokolliert;
  Namen und Notizen bleiben frei (Name und Adresse von Zuhause, Arbeitsstätte und Sammelpunkt nur, solange
  sie keine von Hand erfasste Fahrt eines abgeschlossenen Monats als Ziel hat)
- Belege (PDF, Fotos) zu Fahrten und Mietvorgängen — in abgeschlossenen Monaten können Belege nachgereicht, aber
  nur mit `edit_locked_mileage` gelöscht werden; dasselbe Recht braucht, wer Kosten, Zeitraum oder Kennzeichen eines
  Mietvorgangs ändert, der einen abgeschlossenen Monat berührt, oder ihn löscht. Ein Fahrzeug aus abgeschlossenen Monaten lässt sich nicht löschen, nur
  inaktiv setzen

![Fahrtenbuch](docs/shots/logbook-de-default.webp)

**Steuer**
- Steuerprofil pro Nutzer: **Selbstständig** (Betriebsausgaben/EÜR) oder **Arbeitnehmer** (Werbungskosten/Anlage N)
- Entfernungspauschale mit den **Sätzen des jeweiligen Jahres** (2022–2025: 0,30 € bzw. 0,38 € ab km 21; ab 2026:
  0,38 € ab km 1), einmal pro Tag, 4.500-€-Deckel ohne PKW, höhere ÖPNV-Kosten.
  Nicht für „Sonstiges“ ohne eingetragenes Fahrzeug (z. B. Flüge) und nicht noch einmal für Fahrzeuge mit 1-%-Regel
- **Geändert seit Version 0.11.0**: Ergab ein Jahr damals zu viel oder zu wenig, zeigt der Bericht oben, wie viel und warum
- **Sammelpunkt** oder Zugang zu einem weiträumigen Einsatzgebiet (für Arbeitnehmer ohne erste Tätigkeitsstätte) als Art
  eines Orts: Erkannte Fahrten von zu Hause dorthin sind Arbeitswege, Fahrten von dort zum Einsatz Dienstreisen
  (§ 9 Abs. 1 Satz 3 Nr. 4a Satz 3 EStG)
- **Vergleich mit dem Vorjahr**: Kilometer, Kosten und Pauschalen beider Jahre nebeneinander, dazu ein Diagramm der
  gefahrenen km je Monat. Nur auf der Seite, nicht in Druck und PDF
- **Familienheimfahrten** bei doppelter Haushaltsführung (ab 2026) als eigener Fahrtzweck: Entfernungspauschale für
  höchstens eine je Kalenderwoche, ohne 4.500-€-Deckel, nicht mit dem Firmenwagen eines Arbeitgebers; bei betrieblichen
  Fahrzeugen steht keine Pauschale in der Summe (die Kosten sind in der Buchhaltung), mit 1-%-Regel zeigt der Bericht
  den nicht abziehbaren Teil (0,002 %). Die Pauschale der
  Heimfahrt gilt auch für den Rückweg; eine einzeln erkannte Rückfahrt übernimmt man als *Rückfahrt von der Familie*,
  sie zählt nur als Kilometer. Fahrten
  mit „Sonstiges“ ohne eingetragenes Fahrzeug, z. B. Flüge, rechnet der Bericht nicht. Höhere Kosten für Bahn und Bus rechnet der Bericht nicht
- Dienstreisen: eigener PKW 0,30 €/km, Motorrad 0,20 €/km, sonst tatsächliche Kosten; Firmenwagen bzw.
  Betriebsvermögen ohne km-Pauschale
- **Verpflegungsmehraufwand** (14 €/28 €) inkl. mehrtägiger Reisen und Dreimonatsfrist — nur aus Abfahrt und
  Ankunft der Dienstreisen (ohne Zeiten keine Pauschale; Fahrten, die dort beginnen, wo die vorige endete, bilden
  eine Reise — bei erkannten Fahrten über Ort bzw. Koordinaten, bei von Hand erfassten über den Namen; die
  Dreimonatsfrist zählt pro Ort). **Mehrtägige Reisen werden erkannt**: endet die letzte Fahrt eines Tages nicht
  zu Hause/an der ersten Tätigkeitsstätte/am Sammelpunkt (Orte vom Typ „Zuhause", „Arbeit", „Sammelpunkt" oder
  Profiladressen; Orte mit „Gilt ab/bis" nur in dieser Zeit, z. B. nach einem Umzug) und beginnt eine spätere dort, gilt das als Übernachtung; Dawarich-*Visits* über Mitternacht bestätigen das. Unklare Fälle
  (Zuhause unbekannt, Dawarich antwortet nicht, Lücke über 14 Tage — einstellbar, Umzug vor der nächsten Fahrt, Visit zu Hause) werden nicht gezählt, sondern als
  „zu prüfen" gezeigt; „Übernachtung" an der Fahrt erzwingt die Reise. Das Zeitfenster für die Dawarich-Messung („Von/Bis") ist davon getrennt.
  **Vom Arbeitgeber gestellte Mahlzeiten** kreuzt man im Steuerprofil „Arbeitnehmer" im Bericht je Tag an; sie kürzen
  die Pauschale um 20 % (Frühstück) und je 40 % (Mittag-, Abendessen) von 28 €, höchstens auf 0 € (§ 9 Abs. 4a Satz 8
  EStG). Zuzahlungen zählen nicht mit.
- Selbstständige: **Privatnutzung** betrieblicher Fahrzeuge (1-%-Regel inkl. E-Auto/Hybrid-Faktor,
  0,03-%-Zuschlag Wohnung–Betrieb, Privatanteil nach Fahrtenbuch)
- **Plausibilitätsprüfung**: Arbeitswege ohne Arbeitszeit, am Wochenende, an Urlaubs-/Krankheitstagen
  (mit dem [HolidayBundle](https://github.com/shrippen/kimai-holiday-bundle)), Rückfahrten von der Familie
  ohne Heimfahrt, fehlende Angaben, offene Monate …
- Jahresbericht im Browser und als **PDF**
- **Kundenübersicht**: Dienstreisen je Kunde mit km und Kosten, zum Übertragen in eine Rechnung (z. B. Invoice Ninja)

![Steuerbericht](docs/shots/tax-de-default.webp)

**Team**
- Optionale **Genehmigung durch die Teamleitung**: Monat einreichen → genehmigen oder mit Begründung ablehnen
- Teambericht pro Monat; Teamleitungen sehen nur ihre Teammitglieder

![Team-Genehmigung](docs/shots/team-de-default.webp)

## Installation

```bash
cd /pfad/zu/kimai/var/plugins
git clone https://github.com/shrippen/kimai-anfahrten.git MileageBundle
cd /pfad/zu/kimai
bin/console kimai:reload -n
bin/console kimai:bundle:mileage:install
```

`kimai:bundle:mileage:install` legt die Tabellen an und kopiert die Kartenbibliothek (Leaflet) nach
`public/bundles/mileage`. Bei Updates: `git pull` im Plugin-Ordner und dieselben zwei Befehle.

Docker (offizielles Image):

```bash
docker exec -it -u www-data CONTAINER /opt/kimai/bin/console kimai:reload -n
docker exec -it -u www-data CONTAINER /opt/kimai/bin/console kimai:bundle:mileage:install
```

Danach unter **System → Rollen** (Abschnitt *Fahrten*) die Rechte prüfen.

## Einrichtung

1. **Profil → Einstellungen**: Steuerprofil, Wohn- und Arbeitsadresse, Entfernung Wohnung–Arbeit,
   Standardfahrzeug, Kennzeichen, Dawarich-API-Key (in Dawarich unter *Account*) und — falls in den
   Systemeinstellungen erlaubt — eine eigene Dawarich-URL.
   Der API-Key wird nicht angezeigt (leer lassen = behalten, ein Leerzeichen = löschen) und liegt in einer eigenen
   Tabelle, nicht bei Kimais Benutzereinstellungen — `/api/users/me` und Rechnungsvorlagen enthalten ihn nicht.
2. **Fahrten → Fahrzeuge**: optional Fahrzeuge anlegen (für Fahrtenbuch, km-Stand, 1-%-Regel).
3. **Fahrten → Orte → Aus Dawarich übernehmen** (Areas und Places), oder Orte selbst anlegen.
4. Fertig: die Fahrten werden ab jetzt automatisch erkannt (siehe oben), ohne Cronjob. Für einen anderen Zeitraum
   **Fahrten → Erkannte Fahrten → Fahrten erkennen**. Optional ein Cronjob, damit die Vorschläge auch ohne
   Seitenaufruf bereitliegen (gleiche Logik und gleicher Stand wie beim Seitenaufruf, läuft also nicht doppelt):

   ```bash
   # jede Nacht für alle Nutzer mit Dawarich-Zugang, bei denen die Erkennung fällig ist
   30 3 * * * /pfad/zu/kimai/bin/console kimai:bundle:mileage:suggest --auto
   # im Docker-Container von Kimai (als www-data, sonst gehört der Cache root)
   30 3 * * * docker exec -u www-data kimai_app /opt/kimai/bin/console kimai:bundle:mileage:suggest --auto -q
   ```

**System → Einstellungen** (Abschnitte *Fahrten & Fahrtkosten* und *Fahrten automatisch erkennen*): abweichende
Sätze, Standard-Dawarich-URL, Adresssuche (Dawarich, eigener Server, aus), Geocoding-Server, Kartenkacheln (leer = keine Karten), Genehmigung durch Teamleitung,
automatische Erkennung an/aus, Empfindlichkeit der Fahrterkennung, Suche nach Updates.

**Nach Updates suchen** (Standard: an): Gibt es eine neuere Version, sehen Nutzer mit dem Recht `plugins` bei *Alle
Fahrten* einen Hinweis mit Link. Ihr Browser ruft dafür höchstens einmal am Tag `https://shrippen.github.io/versions.json`
ab, ohne Parameter und Cookies; der Kimai-Server fragt nichts ab. Geladen oder installiert wird nichts.

Eigene Dawarich-URLs pro Benutzer sind standardmäßig **aus** (*Eigene Dawarich-URL pro Benutzer erlauben*): Die URL
ruft der Kimai-Server auf, ein Benutzer könnte damit sonst interne Dienste im Netz des Servers ansprechen.
Installationen, in denen schon eigene URLs eingetragen sind, bekommen die Einstellung beim Update eingeschaltet.

## Rechte

| Recht | Zweck | Standard |
|---|---|---|
| `mileage` | Fahrten, Berichte, Einstellungen | alle |
| `edit_own_mileage` / `delete_own_mileage` | eigene Fahrten | alle |
| `lock_mileage` | eigene Monate abschließen bzw. einreichen | alle |
| `view_team_mileage` | Fahrten der eigenen Teammitglieder sehen | Teamleitung |
| `approve_mileage` | Monate der Teammitglieder genehmigen oder ablehnen | Teamleitung |
| `view_other_mileage` / `edit_other_mileage` / `delete_other_mileage` | alle Nutzer | Admin |
| `approve_other_mileage` | alle Monate genehmigen oder ablehnen | Admin |
| `unlock_mileage` / `edit_locked_mileage` | Monate wieder öffnen / in abgeschlossenen Monaten ändern | Admin |

## REST-API

Authentifizierung mit einem Kimai-API-Token (`Authorization: Bearer …`, *Profil → API-Zugang*).

| Methode | Pfad | |
|---|---|---|
| GET | `/api/mileage/ping` | Plugin installiert, Version, API-Versionen, Rechte, Profil und abgeschlossene Monate des Token-Inhabers (siehe unten) |
| GET | `/api/mileage/meta` | Arten, Fahrzeugtypen, Steuerprofile |
| GET | `/api/mileage/trips?year=2026&month=9` | Fahrten eines Monats bzw. Jahres |
| GET | `/api/mileage/trips?from=2026-09-01&to=2026-09-30` | Fahrten eines Zeitraums (beide Tage einschließlich, höchstens 366 Tage; hat Vorrang vor `year`/`month`) |
| POST | `/api/mileage/trips` | Fahrt anlegen, z. B. `{"distanceKm": 12.5, "destination": "Kunde"}` oder `{"purpose": "commute"}`; `"timesheet": 123` verknüpft einen eigenen Zeiteintrag |
| GET / PATCH / DELETE | `/api/mileage/trips/{id}` | einzelne Fahrt |
| GET | `/api/mileage/vehicles` | Fahrzeuge |
| GET | `/api/mileage/places` | Orte mit Typ, Kunde (`customerId`), Koordinaten, Radius, Adresse, Zeitraum (`validFrom`, `validTo`) und Herkunft aus Dawarich (`dawarichAreaId`, `dawarichPlaceId`) |
| POST | `/api/mileage/places` | Ort anlegen, z. B. `{"name": "Muster GmbH", "type": "customer", "customerId": 12, "latitude": 53.55, "longitude": 9.93, "dawarichAreaId": 7}` |
| PATCH | `/api/mileage/places/{id}` | Ort ändern (nur die angegebenen Felder; `null` leert Kunde, Zeitraum bzw. Dawarich-Bezug) |
| DELETE | `/api/mileage/places/{id}` | Ort löschen |
| GET | `/api/mileage/suggestions` | offene erkannte Fahrten, optional `?from=…&to=…` wie bei den Fahrten |
| POST | `/api/mileage/suggestions/{id}/accept` | übernehmen, optional `purpose`, `vehicle`, `project`, `distanceKm`, `comment`, `timesheet` |
| POST | `/api/mileage/suggestions/{id}/dismiss` | verwerfen |
| GET | `/api/mileage/tax/2026` | Jahreszusammenfassung (`meals.cut`: Kürzung für gestellte Mahlzeiten) |

Andere Benutzer mit `?user=<id>` (nur mit den passenden Rechten, sonst 403). Ungültige Eingaben ergeben 400 mit
`{"errors": {"feld": "Meldung"}}`, abgeschlossene Monate ohne `edit_locked_mileage` 403.

**`{"purpose": "commute"}`** übernimmt Entfernung und Adressen aus *Profil → Einstellungen*. Ist dort keine
Entfernung eingetragen (oder 0), gibt es ohne `distanceKm` einen Fehler 400 statt einer Fahrt mit 0 km.

**`ping`** braucht nur API-Zugang (nicht das Recht `mileage`), damit ein Client „nicht installiert" (404) von
„nicht erlaubt" (`permissions.view: false`) unterscheiden kann. Dawarich-URL und API-Key sind nie enthalten.

```json
{
  "installed": true, "pluginVersion": "0.11.0", "apiVersions": ["v1"],
  "permissions": {"view": true, "editOwn": true, "deleteOwn": true, "editLocked": false,
                  "viewTeam": false, "viewOther": false, "editOther": false},
  "features": ["tripTimesheet", "dateRange", "acceptFields", "commuteCheck", "places", "placesWrite", "mealCut", "familyTrips", "taxCorrections", "placePeriods"],
  "profile": {"commuteKm": 12.5, "defaultVehicle": "own_car", "defaultVehicleId": 6, "dawarichConfigured": true},
  "lockedMonths": ["2025-12", "2026-01"]
}
```

`lockedMonths` sind die abgeschlossenen, eingereichten oder genehmigten Monate des laufenden und des vorigen Jahres.
`defaultVehicleId` ist das einzige aktive Fahrzeug, das heute gilt (sonst `null`).

**Vorschlag übernehmen** mit Änderungen — `timesheet` muss ein Zeiteintrag des Benutzers des Vorschlags sein und
setzt dessen Projekt, wenn `project` fehlt; ohne `distanceKm` gilt die erkannte Strecke bzw. bei Arbeitswegen die
Entfernung aus dem Profil. Wird ein Arbeitsweg mit dem schon vorhandenen Arbeitsweg des Tages zusammengeführt, bleibt
diese Fahrt unverändert. Die Vorschläge (`GET /suggestions`) enthalten dafür auch `timesheet` (id oder `null`).

```bash
curl -X POST https://kimai.example.com/api/mileage/suggestions/15/accept \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"timesheet": 34, "distanceKm": 31.5, "comment": "Kundentermin"}'
```

Beispiel für einen Handy-Kurzbefehl „Arbeitsweg heute":

```bash
curl -X POST https://kimai.example.com/api/mileage/trips \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"purpose": "commute"}'
```

## Konsolenbefehle

```bash
bin/console kimai:bundle:mileage:suggest [--month=2026-09] [--days=2] [--user=name]
bin/console kimai:bundle:mileage:suggest --auto [--user=name]   # automatische Erkennung, wo sie fällig ist
bin/console kimai:bundle:mileage:import fahrten.csv --user=name [--dry-run] [--keep-duplicates]
```

## Entwicklung

Aufbau: [ARCHITECTURE.md](ARCHITECTURE.md).

```bash
composer install
git clone --depth 1 --branch 2.67.0 https://github.com/kimai/kimai.git .kimai   # für PHPStan
composer check          # CS-Fixer (Prüfmodus), PHPStan Level 6, PHPUnit
```

Browser-Tests gegen ein echtes Kimai mit simuliertem Dawarich: [tests/e2e/README.md](tests/e2e/README.md).

### Oberfläche

Die Seiten folgen dem gemeinsamen UI-Leitfaden der Kimai-Plugins,
[kimai-plugin-ui](https://github.com/shrippen/Kante/tree/main/kimai/kit) (`GUIDELINES.md`, `CHECKLIST.md`); das Kit liegt in
`Resources/views/_kit/` und `Resources/translations/kpu.*.xlf` und wird nur mit `kimai/kit/bin/sync.sh` aus dem Kante-Repo
aktualisiert, nie von Hand. Kurz:

- Kimai-Bausteine zuerst: Seitenkopf über `PageSetup` (Service `MileagePages`, Titel „Seite · Zeitraum“, Hilfe-Link),
  Seitenaktionen und „…“-Menüs über `PageActionsEvent` (`EventSubscriber/Actions/`), Listen als Kimai-DataTable,
  Formulare als FormTypes im Kimai-Modal (der Fahrt-Editor ist eine eigene Seite).
- Unterseiten sind die Einträge des Menüs „Fahrten“; es gibt keine eigene Tab-Navigation.
- Zeitraum über `kit.period_nav`, Kennzahlen über `kit.kpi_bar`, Status über `kit.status_badge`
  (Monat: Offen/Gesperrt/Beantragt/Genehmigt/Abgelehnt, Hinweise als Warnung), Leerzustände mit nächstem Schritt.
- Umkehrbares (Vorschläge übernehmen/verwerfen, Monat wieder öffnen, Genehmigen) läuft sofort mit „Rückgängig“
  (15 Minuten, gleicher Benutzer und gleiche Sitzung), Löschen und Monat abschließen/einreichen fragen mit Kimais Modal.
- Zahlen, Datum und Beträge nur über Kimai-Filter (`amount`, `date_short`, `money('EUR')` …), also im Format des
  Benutzers; alle Texte über Übersetzungen mit dem Präfix `mileage.`.
Alles läuft auch in GitHub Actions (PHP 8.1–8.4, PHPStan, E2E auf MariaDB).

## Lizenz

GPL-3.0-or-later — siehe [LICENSE](LICENSE). Enthält [Leaflet](https://leafletjs.com) (BSD-2-Clause,
`Resources/public/leaflet/LICENSE`).

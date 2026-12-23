# Changelog

All notable changes to this project are documented in this file. Each release section is also its
release note (GitHub and Gitea) and its entry under "Changes" on the landing page.

## [Unreleased]

### English

#### New
- System admins see a note on "All trips" when a new version is out. Their browser asks shrippen.github.io at most once a day, without any details of the installation; the setting "Check for updates" turns it off.
- The tax report compares the year with the one before: kilometres, costs and allowances side by side, and a chart of the km per month. Print and PDF stay as they were.
- Trip type "Trip home to the family" for a second household for work, from 2026 on: the distance allowance counts for at most one trip per calendar week, without the €4,500 cap, in a section of its own in the tax report (§ 9 (1) sentence 3 no. 5 EStG). Its allowance covers the way back; for a way back detected as a trip of its own, choose the type "Way back from the family"; it counts as kilometres only. Trips with "Other" and none of your vehicles, e.g. flights, get no allowance. API: new purposes `family` and `family_back`, `family` in the tax summary (feature `familyTrips`). Going back to an older version turns these trips into private ones.
- The check before the tax return points out ways back from the family without a trip home before them: only the trip home has the allowance.
- Place type "Assembly point / access to the area of work" for employees without a regular place of work: detected trips from home to it are commutes, trips from there business trips (§ 9 (1) sentence 3 no. 4a sentence 3 EStG). Trips you already have stay as they are. API: new place type `assembly`.
- Address search in the place dialog: type a street or name, or take the address of the chosen Kimai customer, and pick a hit. It asks your Dawarich, then the geocoding server of the settings. New setting "Search addresses with" (Dawarich, own server only, off); the default keeps what was asked before.
- Provided meals (tax profile "employee"): tick breakfast, lunch and dinner per day in the tax report. They cut the meal allowance by 20 % and 40 % each of the allowance for a full day (§ 9 (4a) sentence 8 EStG), at most down to €0. In closed months this needs `edit_locked_mileage`. API: `meals.cut` in the tax summary (feature `mealCut`).
- Places: "Valid from" and "Valid until" for the home, the workplace and the assembly point. After a move, old months count with the old home and new ones with the new. You enter the dates; without one the place counts for all years, as before. A new one that counts for closed months needs `edit_locked_mileage`, in the API, too; the import from Dawarich creates it as "Other" then and says so. The dialog points out when no home is known before "Valid from". If a move lies between two trips, the nights at the new home until the next trip are listed under "To review" and do not count, also those before the end of a closed month. API: `validFrom` and `validTo` (feature `placePeriods`).
- Places: the map stands beside the list and stays in view while you scroll; on small screens it stays above the list. Every place is shown as an area with its radius, a provisional one dashed, in the colour of its type.
- Places: pointing at a row highlights its area, pointing at an area highlights its row and scrolls it into view. A click on an area opens the place if you may edit it. On touch screens the first tap highlights, the second opens.

#### Improved
- Places: the type is an icon now, and the radius has no column of its own; the map shows it with the name.
- Profile: the tax profile and the addresses say that they count for all years and that a change can also alter amounts of closed months.

#### Note
- The meals are kept in a new table, and the change history and the places have two new columns each. Going back to an older version removes the entries on vehicles, places and rentals from the history, and the periods of the places: each home counts for all years again. After updating, run `bin/console kimai:reload -n` and then `bin/console kimai:bundle:mileage:install` (in Docker as `www-data`: `docker exec -u www-data …`). Without them the trips, team and tax pages fail with an error.

#### Fixed
- **Tax reports until version 0.11.0 can be too high.** Open the tax report of each year you have used: "Changed since version 0.11.0" names the amounts and the reasons: a minus means too much, a plus too little. If it is not there, the year was right in these points. Years with closed months are recalculated, too; saved PDFs stay as they are. Affected are:
  - Commutes with "Other" and none of your vehicles, e.g. flights: they get no distance allowance any more (§ 9 (1) sentence 3 no. 4 sentence 3 EStG).
  - Commutes of the self-employed with a business car under the 1% rule: the allowance counted in the total and once more in the non-deductible part (§ 4 (5) sentence 1 no. 6 sentence 3 EStG). While a year is running, the report compares with all twelve months, like the 1% value itself, so the allowance is too low until the year is complete; the list of a month compares with that month.
  - Meals when the home was not entered or no trip of the year had the place "Home": nights at home counted as a journey. If it is unknown, the night is now listed under "To review", and until then the amount can be too high or too low. Enter your home as a place or in the profile.
  - The other way round, too low: a journey did not count and was listed under "To review" when your home was saved as a place but no trip had it. It counts now.
  - Meals after a move, too low or too high: every home counted for all years. Once you enter the periods of the places, each counts for its time only. Nights that Dawarich checks are compared with these periods, so the section can leave out such a difference.
  - Trips entered by hand that have only the address of a home or workplace as destination: they did not count as arriving there, so the night could count as a journey.
  - Rental cars over New Year: both years had the full costs. They are shared by kilometres now, also between the months of the list, the team page and the overview. The check before the tax return names such rentals: for the tax, the year in which you paid usually counts (§ 11 (2) sentence 1 EStG).
- Tax report: when Dawarich does not answer, nights it should check are listed under "To review" and do not count; before, they counted without a note. For the three-month limit they still count, so that later days do not get too much. Load the report again later; only then it can also compare the meals with version 0.11.0. API: `corrections` in the tax summary (feature `taxCorrections`); the API does not ask Dawarich and takes such nights for journeys as before.
- Amounts of closed months no longer change through other records. Without the permission `edit_locked_mileage`, these are refused; with it, they are logged in the change history:
  - Vehicles with trips in a closed month: business asset, private use, list price, drive, and a period of use that adds or removes a closed month.
  - Places: type, position and radius of the home, the workplace and the assembly point, the position of other places that trips of closed months have, and deleting them; name and address of the first three only if a trip of a closed month that was entered by hand has them as destination. Those that start only after the last closed month stay free. The import from Dawarich leaves such places as they are and says so. If you have moved, enter "Valid until" at the old place and create a new one.
  - Rentals that touch a closed month: costs, period, plate and deleting. Provider and comment can be changed, receipts handed in.
  - Trips of an open month in a rental that also has trips of a closed month: adding, removing, another distance. A forgotten trip is saved without the rental; to link it, reopen the closed month.
- A vehicle that trips of closed months have can no longer be deleted: those trips lost it without a trace in the history. The dialog offers to retire it instead, which sets it to inactive.
- Deleting a vehicle is logged in the history of its trips. Before, they lost it without an entry.
- Saving a rental also links trips of closed months if you may change them (`edit_locked_mileage`).
- A detected flight, or a detected trip with another kind of vehicle, no longer gets the plate of your default vehicle.
- CSV: the plugin's own export can be imported again in full, in English and German. Before, all English trip types but "Commute" and "Private" and most vehicles were refused, in German "Motorrad / Roller" and "Bahn / ÖPNV"; the English comment was ignored.
- Import from Dawarich: newer Dawarich versions list every area as a place as well, so each area was imported twice. It is imported once now. Duplicates from earlier imports are merged at the next import: trips and suggestions move to the area's place, with an entry in the history of each trip. A pair stays, and is reported, when a month is closed in a year with trips to the duplicate, because its amounts could change, or when type, customer or period differ. Two homes, workplaces or assembly points stay as soon as any month is closed, unless they start only after it; merging them needs `edit_locked_mileage`. For open months the three-month rule of the meal allowance then counts both together, so its amount can change.
- Detected trips and team approval: after reloading, Firefox could tick other rows than the ones you had chosen. The selection now starts as the page says (UI kit 0.9.1).

### Deutsch

#### Neu
- System-Admins sehen bei „Alle Fahrten“ einen Hinweis, wenn es eine neue Version gibt. Dafür fragt ihr Browser höchstens einmal am Tag shrippen.github.io, ohne Angaben zur Installation; die Einstellung „Nach Updates suchen“ schaltet das ab.
- Der Steuerbericht vergleicht das Jahr mit dem Vorjahr: Kilometer, Kosten und Pauschalen nebeneinander, dazu ein Diagramm der km je Monat. Druck und PDF bleiben, wie sie waren.
- Fahrtzweck „Familienheimfahrt“ bei doppelter Haushaltsführung, ab 2026: Die Entfernungspauschale zählt für höchstens eine Fahrt je Kalenderwoche, ohne die 4.500-€-Grenze, in einem eigenen Abschnitt im Steuerbericht (§ 9 Abs. 1 Satz 3 Nr. 5 EStG). Ihre Pauschale gilt auch für den Rückweg; eine einzeln erkannte Rückfahrt übernimmst du mit dem Zweck „Rückfahrt von der Familie“, sie zählt nur als Kilometer. Fahrten mit „Sonstiges“ ohne eingetragenes Fahrzeug, z. B. Flüge, bekommen keine Pauschale. API: neue Fahrtzwecke `family` und `family_back`, `family` in der Steuerübersicht (Feature `familyTrips`). Zurück auf eine ältere Version werden diese Fahrten zu Privatfahrten.
- Die Prüfung vor der Steuererklärung nennt Rückfahrten von der Familie, vor denen die Heimfahrt fehlt: Nur sie bringt die Entfernungspauschale.
- Ortsart „Sammelpunkt / Zugang zum Einsatzgebiet“ für Arbeitnehmer ohne erste Tätigkeitsstätte: Erkannte Fahrten von zu Hause dorthin sind Arbeitswege, Fahrten von dort Dienstreisen (§ 9 Abs. 1 Satz 3 Nr. 4a Satz 3 EStG). Vorhandene Fahrten bleiben, wie sie sind. API: neue Ortsart `assembly`.
- Adresssuche im Ort-Dialog: Straße oder Namen eintippen oder die Adresse des gewählten Kimai-Kunden nehmen und einen Treffer wählen. Gefragt wird dein Dawarich, dann der Geocoding-Server der Einstellungen. Neue Einstellung „Adressen suchen mit“ (Dawarich, nur eigener Server, aus); der Standard fragt dieselben wie bisher.
- Gestellte Mahlzeiten (Steuerprofil „Arbeitnehmer“): Frühstück, Mittag- und Abendessen im Steuerbericht je Tag ankreuzen. Sie kürzen die Verpflegungspauschale um 20 % und je 40 % der Pauschale für einen vollen Tag (§ 9 Abs. 4a Satz 8 EStG), höchstens auf 0 €. In abgeschlossenen Monaten braucht das `edit_locked_mileage`. API: `meals.cut` in der Steuerübersicht (Feature `mealCut`).
- Orte: „Gilt ab“ und „Gilt bis“ für Zuhause, Arbeitsstätte und Sammelpunkt. Nach einem Umzug rechnen alte Monate mit dem alten Zuhause und neue mit dem neuen. Die Tage trägst du ein; ohne Datum gilt der Ort für alle Jahre, wie bisher. Ein neuer, der für abgeschlossene Monate gilt, braucht `edit_locked_mileage`, auch über die API; der Import aus Dawarich legt ihn dann als „Sonstiger Ort“ an und sagt es. Der Dialog sagt, wenn vor „Gilt ab“ kein Zuhause bekannt ist. Liegt ein Umzug zwischen zwei Fahrten, stehen die Nächte im neuen Zuhause bis zur nächsten Fahrt unter „Zu prüfen“ und zählen nicht, auch die vor dem Ende eines abgeschlossenen Monats. API: `validFrom` und `validTo` (Feature `placePeriods`).
- Orte: Die Karte steht neben der Liste und bleibt beim Scrollen im Blick, auf kleinen Bildschirmen über der Liste. Jeder Ort ist eine Fläche mit seinem Radius, ein vorläufiger gestrichelt, in der Farbe seiner Art.
- Orte: Die Maus auf einer Zeile hebt die Fläche hervor, die Maus auf einer Fläche die Zeile und holt sie in Sicht. Ein Klick auf die Fläche öffnet den Ort, wenn du ihn bearbeiten darfst. Beim Tippen hebt der erste Tipp hervor, der zweite öffnet.

#### Verbessert
- Orte: Die Art ist jetzt ein Symbol, und der Radius hat keine eigene Spalte mehr; die Karte zeigt ihn beim Namen.
- Profil: Steuerprofil und Adressen sagen, dass sie für alle Jahre gelten und eine Änderung auch Beträge abgeschlossener Monate ändern kann.

#### Hinweis
- Die Mahlzeiten liegen in einer neuen Tabelle, und Änderungsprotokoll und Orte haben je zwei neue Spalten. Zurück auf eine ältere Version entfallen im Protokoll die Einträge zu Fahrzeugen, Orten und Mietvorgängen und an den Orten der Zeitraum: Jedes Zuhause gilt dann wieder für alle Jahre. Nach dem Update `bin/console kimai:reload -n` und danach `bin/console kimai:bundle:mileage:install` ausführen (in Docker als `www-data`: `docker exec -u www-data …`). Ohne sie brechen Fahrten-, Team- und Steuerseite mit einem Fehler ab.

#### Behoben
- **Steuerberichte bis Version 0.11.0 können zu hoch sein.** Öffne den Steuerbericht jedes Jahres, das du verwendet hast: „Geändert seit Version 0.11.0“ nennt Beträge und Gründe: Minus heißt zu viel, Plus zu wenig. Fehlt der Abschnitt, stimmte das Jahr in diesen Punkten. Auch Jahre mit abgeschlossenen Monaten rechnen neu; gespeicherte PDFs bleiben, wie sie sind. Betroffen sind:
  - Arbeitswege mit „Sonstiges“ ohne eingetragenes Fahrzeug, z. B. Flüge: Sie bekommen keine Entfernungspauschale mehr (§ 9 Abs. 1 Satz 3 Nr. 4 Satz 3 EStG).
  - Arbeitswege Selbstständiger mit einem Firmenfahrzeug nach 1-%-Regel: Die Pauschale zählte in der Summe und noch einmal beim nicht abziehbaren Teil (§ 4 Abs. 5 Satz 1 Nr. 6 Satz 3 EStG). In einem laufenden Jahr vergleicht der Bericht mit allen zwölf Monaten, wie der 1-%-Wert selbst; die Pauschale ist deshalb zu niedrig, bis das Jahr vollständig ist. Die Liste eines Monats vergleicht mit diesem Monat.
  - Verpflegung, wenn das Zuhause nicht hinterlegt war oder keine Fahrt des Jahres den Ort „Zuhause“ hatte: Nächte daheim zählten als Reise. Ist es unbekannt, steht die Nacht jetzt unter „Zu prüfen“, und bis dahin kann der Betrag zu hoch oder zu niedrig sein. Hinterlege dein Zuhause als Ort oder im Profil.
  - Umgekehrt zu niedrig: Eine Reise fehlte und stand unter „Zu prüfen“, wenn dein Zuhause als Ort angelegt war, aber keine Fahrt ihn hatte. Sie zählt jetzt.
  - Verpflegung nach einem Umzug, zu niedrig oder zu hoch: Jedes Zuhause galt für alle Jahre. Trägst du die Zeiträume der Orte ein, gilt jedes nur für seine Zeit. Nächte, die Dawarich prüft, vergleicht der Abschnitt schon mit diesen Zeiträumen und kann einen solchen Unterschied auslassen.
  - Von Hand erfasste Fahrten, deren Ziel nur die Adresse von Zuhause oder Arbeitsstätte ist: Sie galten nicht als dort angekommen, die Nacht konnte als Reise zählen.
  - Mietwagen über Silvester: Beide Jahre hatten die vollen Kosten. Sie werden jetzt nach Kilometern verteilt, ebenso zwischen den Monaten in Liste, Teamseite und Kundenübersicht. Die Prüfung vor der Steuererklärung nennt solche Mieten: Steuerlich zählt meist das Jahr, in dem du gezahlt hast (§ 11 Abs. 2 Satz 1 EStG).
- Steuerbericht: Antwortet Dawarich nicht, stehen Nächte, die es prüfen sollte, unter „Zu prüfen“ und zählen nicht; bisher zählten sie ohne Hinweis. Für die Dreimonatsfrist zählen sie weiter, damit spätere Tage nicht zu viel bekommen. Lade den Bericht dann später neu; erst dann vergleicht er auch die Verpflegung mit Version 0.11.0. API: `corrections` in der Steuerübersicht (Feature `taxCorrections`); die API fragt Dawarich nicht und zählt solche Nächte wie bisher als Reise.
- Beträge abgeschlossener Monate ändern sich nicht mehr über andere Einträge. Ohne das Recht `edit_locked_mileage` wird Folgendes abgelehnt, mit dem Recht steht es im Änderungsprotokoll:
  - Fahrzeuge mit Fahrten in einem abgeschlossenen Monat: Betriebsvermögen, Privatnutzung, Listenpreis, Antrieb und ein Nutzungszeitraum, der einen abgeschlossenen Monat hinzufügt oder wegnimmt.
  - Orte: Art, Lage und Radius von Zuhause, Arbeitsstätte und Sammelpunkt, die Lage anderer Orte, die Fahrten abgeschlossener Monate haben, und das Löschen; Name und Adresse der ersten drei nur, wenn eine von Hand erfasste Fahrt eines abgeschlossenen Monats sie als Ziel hat. Beginnen sie erst nach dem letzten abgeschlossenen Monat, bleiben sie frei. Der Import aus Dawarich lässt solche Orte, wie sie sind, und sagt es. Nach einem Umzug trage am alten Ort „Gilt bis“ ein und lege einen neuen an.
  - Mietvorgänge, die einen abgeschlossenen Monat berühren: Kosten, Zeitraum, Kennzeichen und das Löschen. Anbieter und Kommentar kannst du ändern, Belege nachreichen.
  - Fahrten eines offenen Monats in einem Mietvorgang, der auch Fahrten eines abgeschlossenen Monats hat: hinzufügen, entfernen, andere Entfernung. Eine vergessene Fahrt wird ohne den Mietvorgang gespeichert; zum Zuordnen öffne den abgeschlossenen Monat wieder.
- Ein Fahrzeug, das Fahrten abgeschlossener Monate haben, lässt sich nicht mehr löschen: Die Fahrten verloren es ohne Eintrag im Protokoll. Der Dialog bietet stattdessen „Stilllegen“ an, das setzt es auf inaktiv.
- Das Löschen eines Fahrzeugs steht im Verlauf seiner Fahrten. Bisher verloren sie es ohne Eintrag.
- Beim Speichern eines Mietvorgangs werden auch Fahrten abgeschlossener Monate zugeordnet, wenn du sie ändern darfst (`edit_locked_mileage`).
- Ein erkannter Flug oder eine erkannte Fahrt mit einem anderen Verkehrsmittel bekommt nicht mehr das Kennzeichen deines Standardfahrzeugs.
- CSV: Der eigene Export lässt sich wieder vollständig einlesen, auf Deutsch und Englisch. Bisher wurden auf Deutsch „Motorrad / Roller“ und „Bahn / ÖPNV“ abgelehnt, auf Englisch alle Fahrtarten außer „Commute“ und „Private“ und die meisten Fahrzeuge; die englische Bemerkung fehlte.
- Übernehmen aus Dawarich: Neuere Dawarich-Versionen führen jeden Bereich auch als Ort, deshalb wurde jeder Bereich doppelt übernommen. Er kommt jetzt nur einmal. Doppelte aus früheren Übernahmen werden beim nächsten Übernehmen zusammengeführt: Fahrten und Vorschläge kommen an den Ort des Bereichs, mit Eintrag im Verlauf jeder Fahrt. Ein Paar bleibt und wird gemeldet, wenn in einem Jahr mit Fahrten zum doppelten Ort ein Monat abgeschlossen ist, denn dessen Beträge könnten sich ändern, oder wenn Typ, Kunde oder Zeitraum verschieden sind. Zwei gleiche Orte der Art Zuhause, Arbeitsstätte oder Sammelpunkt bleiben, sobald ein Monat abgeschlossen ist, außer sie beginnen erst danach; Zusammenführen braucht dann `edit_locked_mileage`. In offenen Monaten zählt die Dreimonatsfrist der Verpflegungspauschale dann beide gemeinsam, der Betrag kann sich also ändern.
- Erkannte Fahrten und Team-Freigabe: Nach dem Neuladen konnte Firefox andere Zeilen anhaken als gewählt. Die Auswahl beginnt jetzt so, wie die Seite sie vorgibt (UI-Kit 0.9.1).

## [0.11.0] — 2026-10-29

### English

Trips from Dawarich are now detected by themselves: no button to press and no cron job to set up. Once a day the plugin looks at the past days and puts the trips under Detected trips for you to confirm.

#### New
- Automatic trip detection: once a day, after the first Kimai page of a user with Dawarich access, the browser starts the detection of the past days in the background; the page does not wait for it. It covers the days up to yesterday, so a trip still under way is never cut in half.
- The detected trips are suggestions as before: nothing is booked until you accept it. Closed months are skipped, and a trip that was already suggested is not suggested again.
- When Dawarich cannot be reached, the error is shown on Detected trips and the detection tries again after an hour; no Kimai page fails because of it.
- On by default, switched off in System → Settings ("Detect trips from Dawarich automatically") or per user in the preferences ("Detect trips automatically").
- Optional cron job `kimai:bundle:mileage:suggest --auto`, so the suggestions are ready without a page load. It shares its state with the page load, so nothing is detected twice.
- API: `DELETE /api/mileage/places/{id}` deletes a place, so tools that create places through the API can remove them again.
#### Note
- The detection keeps its state in a new table. After updating, run `bin/console kimai:reload -n` and then `bin/console kimai:bundle:mileage:install` (in Docker as `www-data`: `docker exec -u www-data …`). Without the table the automatic detection does not run and the Detected trips page fails with an error.
- The nightly `kimai:bundle:mileage:suggest` cron job from the install guide is no longer needed. If you keep a cron job, use `--auto`.

All changes: https://github.com/shrippen/kimai-anfahrten/compare/v0.10.0...v0.11.0

### Deutsch

Fahrten aus Dawarich werden jetzt von selbst erkannt: kein Knopf, kein Cronjob. Einmal am Tag schaut das Plugin auf die vergangenen Tage und legt die Fahrten unter Erkannte Fahrten zur Bestätigung ab.

#### Neu
- Automatische Fahrterkennung: einmal am Tag, nach der ersten Kimai-Seite eines Nutzers mit Dawarich-Zugang, startet der Browser die Erkennung der vergangenen Tage im Hintergrund; die Seite wartet nicht darauf. Erkannt wird bis gestern, eine Fahrt, die noch läuft, wird also nie halbiert.
- Die erkannten Fahrten sind wie bisher Vorschläge: gebucht wird erst, wenn du sie übernimmst. Abgeschlossene Monate werden übersprungen, eine schon vorgeschlagene Fahrt wird nicht noch einmal vorgeschlagen.
- Ist Dawarich nicht erreichbar, steht der Fehler unter Erkannte Fahrten, und die Erkennung versucht es nach einer Stunde wieder; keine Kimai-Seite scheitert daran.
- Standardmäßig an, abschaltbar unter System → Einstellungen („Fahrten automatisch aus Dawarich erkennen“) oder je Nutzer in den Einstellungen („Fahrten automatisch erkennen“).
- Optionaler Cronjob `kimai:bundle:mileage:suggest --auto`, damit die Vorschläge auch ohne Seitenaufruf bereitliegen. Er teilt den Stand mit dem Seitenaufruf, es wird also nichts doppelt erkannt.
- API: `DELETE /api/mileage/places/{id}` löscht einen Ort, damit Werkzeuge, die Orte über die API anlegen, sie auch wieder entfernen können.
#### Hinweis
- Die Erkennung speichert ihren Stand in einer neuen Tabelle. Nach dem Update `bin/console kimai:reload -n` und danach `bin/console kimai:bundle:mileage:install` ausführen (in Docker als `www-data`: `docker exec -u www-data …`). Ohne die Tabelle läuft die automatische Erkennung nicht, und die Seite Erkannte Fahrten bricht mit einem Fehler ab.
- Der nächtliche Cronjob `kimai:bundle:mileage:suggest` aus der Installationsanleitung ist nicht mehr nötig. Wer einen Cronjob behält, nimmt `--auto`.

Alle Änderungen: https://github.com/shrippen/kimai-anfahrten/compare/v0.10.0...v0.11.0

## [0.10.0] — 2026-10-06

### English

The first published release: log trips, have them detected from your Dawarich GPS history, keep a logbook per vehicle and get the yearly summary for the German tax return, for the self-employed (EÜR) and for employees (Anlage N).

#### New
- Trips with type (commute, business, private), vehicle, plate, start and destination, km, return trip, overnight stay, costs, project and reason; log one right from a timesheet entry or create commutes from days with working time.
- Trip detection from Dawarich: the driven parts of Dawarich's tracks become suggestions you accept, edit or dismiss. Walks, runs and bike rides are left out by Dawarich's transport mode; for train, bus or motorcycle the matching vehicle is suggested. Home to office is suggested as a commute, trips around a customer's timesheet entry as a business trip with project.
- Places with coordinates: your own, taken over from Dawarich areas and places, or created on the fly where a trip ends outside all places, so the next trip starts at the same place. Addresses come from Dawarich or an optional Nominatim/Photon server.
- Measure the distance of a time window from Dawarich, with a map preview of the route.
- Vehicles with plate, owner, odometer and usage period; rentals whose rental and fuel costs are split over the rental trips by km; a logbook per vehicle and year that checks for odometer gaps, as CSV and print/PDF; receipts (PDF, photos) for trips and rentals.
- Yearly tax summary in the browser and as PDF: commuting allowance with the rates of each year, business trip costs, meal allowance (including multi-day journeys and the three-month rule) and, for the self-employed, private use of business vehicles; with a plausibility check (also against vacation and sick days from the Working Hours & Holidays plugin).
- Customer overview of business trips with km and costs, to put on an invoice.
- Month closing with a change log for every trip; optionally team leads approve a submitted month or reject it with a reason, and see a team report.
- CSV import (also of the own export), a REST API under `/api/mileage` and an own "Fahrten" section in the Kimai sidebar, in German and English.
#### Note
- Needs Kimai 2.64 or newer and PHP 8.1 or newer. Install with `bin/console kimai:reload -n` and `bin/console kimai:bundle:mileage:install`.
- The Dawarich connection needs a Dawarich version with tracks. It is tested against a simulated Dawarich.
- A calculation aid without guarantee, not tax advice.

All changes: https://github.com/shrippen/kimai-anfahrten/commits/v0.10.0

### Deutsch

Die erste veröffentlichte Version: Fahrten erfassen, aus der GPS-Historie von Dawarich erkennen lassen, ein Fahrtenbuch pro Fahrzeug führen und die Jahresaufstellung für die Steuererklärung bekommen, für Selbstständige (EÜR) und Arbeitnehmer (Anlage N).

#### Neu
- Fahrten mit Art (Arbeitsweg, Dienstreise, privat), Fahrzeug, Kennzeichen, Start und Ziel, km, Hin- und Rückfahrt, Übernachtung, Kosten, Projekt und Anlass; direkt am Zeiteintrag erfassen oder Arbeitswege aus Tagen mit Arbeitszeit erzeugen.
- Fahrterkennung aus Dawarich: die gefahrenen Abschnitte der Dawarich-Tracks werden zu Vorschlägen, die du übernimmst, bearbeitest oder verwirfst. Fuß-, Lauf- und Radwege fallen über den Transportmodus von Dawarich heraus; bei Bahn, Bus oder Motorrad wird das passende Verkehrsmittel vorgeschlagen. Zuhause ↔ Büro wird als Arbeitsweg vorgeschlagen, Fahrten rund um einen Zeiteintrag beim Kunden als Dienstreise mit Projekt.
- Orte mit Koordinaten: eigene, aus Dawarich-Areas und -Places übernommene oder automatisch dort angelegte, wo eine Fahrt außerhalb aller Orte endet, damit die nächste Fahrt am selben Ort beginnt. Adressen kommen von Dawarich oder einem optionalen Nominatim-/Photon-Server.
- Die Strecke eines Zeitfensters aus Dawarich messen, mit Kartenvorschau der Route.
- Fahrzeuge mit Kennzeichen, Halter, km-Stand und Nutzungszeitraum; Mietvorgänge, deren Miet- und Tankkosten nach km auf die Mietwagen-Fahrten verteilt werden; ein Fahrtenbuch pro Fahrzeug und Jahr mit Prüfung auf km-Stand-Lücken, als CSV und Druck/PDF; Belege (PDF, Fotos) zu Fahrten und Mietvorgängen.
- Jährliche Steueraufstellung im Browser und als PDF: Entfernungspauschale mit den Sätzen des jeweiligen Jahres, Dienstreisekosten, Verpflegungsmehraufwand (mit mehrtägigen Reisen und Dreimonatsfrist) und für Selbstständige die Privatnutzung betrieblicher Fahrzeuge; mit Plausibilitätsprüfung (auch gegen Urlaubs- und Krankheitstage aus dem Plugin Arbeitszeiten & Feiertage).
- Kundenübersicht der Dienstreisen mit km und Kosten, zum Übertragen in eine Rechnung.
- Monatsabschluss mit Änderungsprotokoll für jede Fahrt; optional genehmigen Teamleitungen einen eingereichten Monat oder lehnen ihn mit Begründung ab und sehen einen Teambericht.
- CSV-Import (auch des eigenen Exports), eine REST-API unter `/api/mileage` und ein eigener Bereich „Fahrten“ in der Kimai-Seitenleiste, auf Deutsch und Englisch.
#### Hinweis
- Braucht Kimai 2.64 oder neuer und PHP 8.1 oder neuer. Installation mit `bin/console kimai:reload -n` und `bin/console kimai:bundle:mileage:install`.
- Die Dawarich-Anbindung braucht eine Dawarich-Version mit Tracks. Sie ist gegen ein simuliertes Dawarich getestet.
- Eine Berechnungshilfe ohne Gewähr, keine Steuerberatung.

Alle Änderungen: https://github.com/shrippen/kimai-anfahrten/commits/v0.10.0

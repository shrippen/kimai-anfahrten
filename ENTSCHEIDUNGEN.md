# Entscheidungen

Was weder README noch `ARCHITECTURE.md` sagen. Offene Arbeit: Issues auf Gitea.

## Leitlinien

- Kimai ist die Quelle für Arbeit, Dawarich für Bewegung.
- Vorschlagen statt raten: Erkannte Fahrten bucht erst der Nutzer.
- Datensparsam: Strecke, Zeitfenster und Adressen speichern, keine GPS-Tracks.
- Steuersätze sind konfigurierbar und nach Jahr versioniert. Berechnungshilfe, keine Steuerberatung.

## Umfang

- Selbstständig und Arbeitnehmer über ein Steuerprofil je Nutzer; Selbstständig ist der primäre Fall.
- Keine Weiterberechnung an Kunden: Rechnungen schreibt Invoice Ninja, das Plugin liefert nur die Übersicht.

## Steuer: bewusst vereinfacht

- Reiseziele der Dreimonatsfrist werden bei Handeinträgen über den Namen verglichen.
- Am Sammelpunkt zählt die Abwesenheit ab dort, nicht ab der Wohnung.
- Eine Kalenderwoche über den Jahreswechsel zählt bei Familienheimfahrten in beiden Jahren.
- Arbeitsweg-Vorschlag ohne Entfernung im Profil: Die erkannte Strecke gilt.

## Oberfläche

- Keine eigene Tab-Leiste: Unterseiten sind Kinder des Menüs „Fahrten“, Querverweise sind Seitenaktionen.
- Der Fahrt-Editor bleibt eine Seite (Karte, Belege, Messung), ebenso „Arbeitswege erzeugen“ und „CSV-Import“; Fahrzeug, Ort, Mietwagen, „Fahrten erkennen“ und „Ablehnen“ öffnen im Modal.
- Zeitraum ohne „Woche“: Steuer und Fahrtenbuch rechnen jährlich, die Genehmigung monatlich.
- Monatsstatus: `open` Offen, `locked` Gesperrt, `requested` Beantragt, `approved` Genehmigt, `rejected` Abgelehnt.

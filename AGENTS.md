# Projektwissen: Nextcloud-App „SchoolManager“ (`schoolmanager`)

## Ziel
Portierung des `Notenmanager` (`D:\Coden\Notenmanager`) in eine vollwertige Nextcloud-App (`schoolmanager`).

### Meilenstein 1 (aktueller Fokus – Priorität 1)
Vollständiger Hausübungs- und Abgabe-Workflow:
1. **Rollen & Klassen über Nextcloud-Gruppen**:
   - Konfigurierbare Lehrergruppe (Standard: `lehrer`) + Nextcloud-Admins = Lehrkräfte.
   - Alle übrigen Benutzer = Schüler.
   - Klassen = Nextcloud-Gruppen (z. B. `3B`, `7A`).
2. **Kurse & Unterrichtsgruppen**: Lehrkräfte legen eigene Kurse (Bezeichnung + Fach + Schuljahr) an und wählen die teilnehmenden Schüler gezielt aus (ganze Klassen, Teilgruppen oder klassenübergreifend in `sm_course_students`). Nextcloud-Klassengruppen dienen als Filter/Vorlage.
3. **Aufgaben / HÜ-Runden**: Titel, Frist (Datum + optionale Uhrzeit, Standard `23:59`), Aufgabenbeschreibung, optionale Angabe-Datei.
4. **Schüleransicht**: Offene/abgegebene/bewertete Aufgaben, Angabe-Download, Datei-Upload (Drag & Drop + Mobil), erneutes Hochladen, Punkte (0–2) und Kommentar sichtbar. Fremde Abgaben sind strikt unsichtbar.
5. **Lehreransicht**: Vollständige Klassenliste pro Runde (`Abgegeben`, `Verspätet`, `Fehlt`), direkter Download der Abgaben, Inline-Bewertung (0–2 Punkte + Kommentar).
6. **Fachlogik**: Punkte 0–2 für Vollständigkeit; Verspätungsabzug (−1) erst bei Abgabe **streng mehr als 24 h** nach Frist.
7. **Nextcloud-Benachrichtigungen**: bei neuer HÜ-Runde (an Schüler), Abgabe (an Lehrkraft) und Bewertung (an Schüler).
8. **HÜ-KI-API** (`/api/hue/*`, Auth über `x-hue-api-key`-Header): kompatibel zur KI-Bewertungsschnittstelle des Notenmanagers.

### Roadmap (weitere Meilensteine)
- Mitarbeit (wöchentliche Bewertung `+/~/−`)
- Tests & Schularbeiten (Notenschlüssel, Rücklauf-Fristen)
- Beobachtungen, Stundeneinträge & Schülernotizen
- Notenvorschlag & Frühwarnungen (§ 19 Abs 4 SchUG)
- WebUntis-Stundenplan (ICS-Abo) & Exporte

## Technik
- App-ID: `schoolmanager`, Namespace: `OCA\SchoolManager`, Quellcode in `schoolmanager/`.
- Zielversion: Nextcloud Hub 26 Summer (Nextcloud 34), `min-version="30" max-version="35"`, PHP `>= 8.2`.
- Backend: PHP (Nextcloud OCP-API, `IRootFolder` für direkte Ablage im Lehrer-Ordner `SchoolManager/...` sowie `IAppData`-Fallback für Alt-Dateien).
- Frontend: Vue 3 + TypeScript + Vite (`schoolmanager/src/` → gebaut nach `schoolmanager/js/` und `schoolmanager/css/`).
- Der Betreiber ist selbst Admin der Schul-Nextcloud; die App wird dort installiert.

## Entwicklungsumgebung
- Lokale Test-Nextcloud per Docker (`docker-compose.yml`), erreichbar unter http://localhost:8080.
- Test-Zugangsdaten stehen in `docker-compose.yml` (nur lokal, keine echten Daten).
- Der Ordner `schoolmanager/` wird als `custom_apps/schoolmanager` in den Container eingehängt.
- Auf dem Entwicklungs-PC gibt es kein lokales PHP/Composer – PHP-Befehle im Container ausführen:
  `docker exec -u www-data nc-schoolmanager-dev php occ app:enable schoolmanager`
- Frontend-Befehle unter Windows (wegen PowerShell ExecutionPolicy `npm.cmd` nutzen):
  `npm.cmd run typecheck`, `npm.cmd run test`, `npm.cmd run build`
- **Deployment- & Versions-Regel**: Versionsnummern (`info.xml`, `package.json`) **nicht** eigenmächtig hochschreiben und **nicht** auf `10.10.0.4` deployen, bevor der Benutzer ausdrücklich sein OK gegeben hat.
- Entwickelt wird nie gegen die echte Schul-Nextcloud mit Schülerdaten.

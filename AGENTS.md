# Projektwissen: Nextcloud-App „SchoolManager“ (`schoolmanager`)

## Ziel
Portierung des `Notenmanager` (`D:\Coden\Notenmanager`) in eine vollwertige Nextcloud-App (`schoolmanager`).

### Meilenstein 1 (implementiert)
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

### Meilenstein 2 (implementiert 14.12.2026 – Migration `Version0012Date20261214190000`)
- **Mitarbeit**: wöchentliche `+/~/−`-Erfassung je ISO-Kalenderwoche (Toggle-Regel wie Notenmanager: gleicher Wert erneut → Eintrag entfällt; Kommentar-Änderung ohne Wertwechsel bleibt erhalten).
- **Tests & Schularbeiten**: Punkte eintragen → Note automatisch per Notenschlüssel (4 eingebaute Vorlagen + eigene Prozentgrenzen, je Arbeit gespeichert); Rücklauf-Verwaltung mit Frist (Einzel + „alle mit Frist zurückstellen", Standard Arbeitstitel + 7 Tage), Status „unterschrieben" und Überfälligkeits-Badges.
- **Überprüfungen**: punktuelle Mitarbeitsbeobachtungen (Titel, Datum, Maximalpunkte, Beschreibung) mit Punkten je Schüler.
- **Noten & Frühwarnung**: gewichteter Notenvorschlag (Schularbeiten/Tests/Mitarbeit/Beobachtungen/HÜ; Normalisierung auf die Bereiche mit Daten; Notenschlüssel-Threshold 88/75/60/50 %), Semester-Endnoten (manuell, pro Semester), Frühwarnungen gem. § 19 Abs 4 SchUG (Vorschlagsgründe, ausstellen, signieren, auflösbar, löschbar), CSV-Export im WebUntis-Format (UTF-8-BOM, Semikolon, Spalten SchKz/Familienname/Vorname/E-Mail/Notenvorschlag/Endnote/Bemerkung).
- **Schüleransicht**: Tab „Noten" – eigene bewertete Schularbeiten/Tests, bewertete Hausübungen (Punkte + Kommentar, **erst nach der Rückgabe**) + Endnote je Kurs (keine internen Notizen, Beobachtungen oder Frühwarnungen – wie Notenmanager `/meine-noten`).
- **Benachrichtigungen (nachgereicht 14.12.)**: Neue Test-/Schularbeitsnote → Hinweis an den Schüler (nur bei echter Notenänderung, erneutes Speichern mit gleichem Wert spammt nicht). Rücklauf-Frist erreicht/abgelaufen → Erinnerung an den Schüler (pro Rücklauf einmalig, gemerkt via `notified_at` aus Migration `Version0013Date20261214210000`) + aggregierte Übersicht an die Lehrkraft (je Arbeit, Anzahl offener Schüler). Prüfung beim Öffnen der App (kein Server-Cron); Fehler werden geschluckt, damit die Seite nie ausfällt.
- **Stand Live-Betrieb (14.12.2026)**: Version 0.3.1 (danach 0.4.0 bereitgestellt) läuft auf der Schul-Nextcloud (AIO), Migrationen `Version0012` + `Version0013` sind dort über `occ upgrade` gelaufen. Erledigt 14.12.: `php -l` über alle 66 App-Dateien mit PHP 8.2.12 (XAMPP) fehlerfrei + GitHub-Actions-Lauf für `fbbb8e9` grün. Frontend: `typecheck`, `test` (33), `build` grün. Deployment erst nach ausdrücklichem OK des Nutzers.
  - **Update 14.12. (Audit-Fixes + CI-Integration)**: Neuer GitHub-Actions-Job `integration` (`.github/workflows/ci.yml` + `.github/scripts/ci-smoke-test.sh`): fährt bei jedem Push/PR eine echte Nextcloud (`nextcloud:stable`, SQLite wie `docker-compose.yml`) hoch, aktiviert die App (= erste reale Ausführung der Migrationen 0012/0013) und führt ~25 Smoke-Tests über die von den `selectAlias`-/Entity-Marking-Fixes betroffenen Endpunkte aus (App-Seite, Kurse, Mitarbeit, Tests/Schularbeiten, Überprüfungen, Noten-Evaluation/-Export, HÜ-Runden, HÜ-API-Auth, Rollen-403-Negativtests). Lokal nicht ausführbar (kein Docker auf dem Entwicklungspc); der erste Lauf erfolgt mit dem Commit. Die Fixes selbst (Punkt 1–4 aus dem Audit-Bericht) liegen im Arbeitsstand: `ParticipationEntryMapper`, `EarlyWarningMapper`, `AssessmentReturnMapper` (`select()` → `selectAlias()`), `Assessment::setType()`/`ParticipationEntry::setValue()` (Force-Marking, weil `QBMapper::insert()` nur `getUpdatedFields()` speichert und `value`/`type` NOT NULL ohne DB-Default sind), `HueFileService::readCourseMaterial()` (`Folder::getFile()` → `Folder::get()` + `instanceof File`).

### Notenschlüssel (Prozent- oder Punktegrenzen)
- Schlüssel liegen als JSON an der Arbeit (`sm_assessments.grading_scale`). Haben die Einträge `minPoints`, zählen **nur die Punkte**; `minPercent` ist dann abgeleitet (Anzeige). Logik doppelt in `GradingService` (PHP, maßgeblich) und `src/utils/assessment-grade.ts` (Vorschau).
- Eigene Vorlagen je Lehrkraft: `GradingScaleService`, Benutzereinstellung `grading_scales` (keine Migration). Arbeiten kopieren den Schlüssel; gleicher Vorlagenname überschreibt.
- Ändern sich Schlüssel oder Maximalpunkte einer Arbeit, werden gespeicherte Noten neu berechnet und Schüler mit geänderter Note benachrichtigt.
- Vue liefert bei `type="number"` nach Eingabe Zahlen statt Texte → Werte nur über `parseThreshold()` lesen.

### KI-Entwürfe
- `ai_reviewed`-Ereignisse gehen nie an Schüler. `aiReviewSubmission` antwortet nach der Rückgabe mit 409 (Prüfung vor und nach der KI-Anfrage). Die externe HÜ-KI-API darf zurückgegebene Bewertungen weiterhin bewusst ändern (mit Benachrichtigung).

### Schülerverknüpfung (Sicherheitsregel)
- Die E-Mail-Adresse ist von Benutzern änderbar und **kein Identitätsnachweis**. `StudentService` überschreibt eine bestehende Verknüpfung (`sm_students.nc_uid`) nie und verknüpft automatisch nur, wenn genau ein aktives Schülerkonto die Adresse verwendet und dieses Konto noch keinem Schüler zugeordnet ist.
- Neues Nextcloud-Konto für einen bestehenden Schüler: Admin deaktiviert den Schüler (`DELETE /api/v1/students/{id}`, löst die Verknüpfung), danach CSV erneut importieren. Noten und Abgaben bleiben erhalten (sie hängen an `s:<id>`).
- **Schülerschlüssel**: Nach der Verknüpfung gilt nur noch `s:<id>` statt der Nextcloud-UID. `StudentKeyMigrationService` überträgt dabei alle Tabellen mit `student_uid` (beim CSV-Import, bei der ersten Anmeldung und als Repair-Step `MigrateStudentKeys` bei jedem App-Update). **Neue Tabellen mit `student_uid` müssen dort in `TABLES` ergänzt werden.** Bei Konflikten gewinnt der Eintrag unter `s:<id>`, der alte bleibt in der Datenbank (Warnung im Log).
- Restrisiko: Solange ein Schüler noch kein Nextcloud-Konto hat, könnte jemand seine Adresse eintragen und sich zuerst verknüpfen. Deshalb E-Mail-Änderungen durch Schüler in der Nextcloud sperren.

### Roadmap (weitere Meilensteine)
- Stundeneinträge & Schülernotizen
- WebUntis-Stundenplan (ICS-Abo)
- Frühwarnungs-Benachrichtigung als letzter Roadmap-Rest (Test-/Schularbeitsnoten und Rücklauf-Frist sind bereits abgedeckt – siehe Meilenstein 2)

## Technik
- App-ID: `schoolmanager`, Namespace: `OCA\SchoolManager`, Quellcode in `schoolmanager/`.
- Zielversion: Nextcloud Hub 26 Summer (Nextcloud 34), `min-version="30" max-version="35"`, PHP `>= 8.2`.
- Backend: PHP (Nextcloud OCP-API, `IRootFolder` für direkte Ablage im Lehrer-Ordner `SchoolManager/...` sowie `IAppData`-Fallback für Alt-Dateien).
- Frontend: Vue 3 + TypeScript + Vite (`schoolmanager/src/` → gebaut nach `schoolmanager/js/` und `schoolmanager/css/`). Zwei Build-Durchläufe (`npm run build`): `js/schoolmanager-main.js` (alle Rollen) und `js/schoolmanager-pdf.js` (PDF-Renderer mit `pdfjs-dist`, nur Lehrkräfte – eingebunden via `templates/main.php` + `PageController`, Frontend-Fallback `src/utils/pdf-loader.ts`).
- Komponentenstruktur: Fach-Module in `schoolmanager/src/components/modules/`, Dialoge in `schoolmanager/src/components/modals/` (inkl. gemeinsamem Schüler-Picker `StudentPicker.vue`), Haupt-Views in `schoolmanager/src/components/`.
- Der Betreiber ist selbst Admin der Schul-Nextcloud; die App wird dort installiert.

## Entwicklungsumgebung
- Alte manuelle Deployment-Zips (`schoolmanager-0.1.0.zip` … `0.2.7.zip`) liegen gebündelt in `archive/` (ungetrackt, per `*.zip`-Regel in `.gitignore`). Das aktuelle Deployment läuft über das GitHub-Tarball + `scripts/update-schoolmanager.sh`.
- Lokale Test-Nextcloud per Docker (`docker-compose.yml`), erreichbar unter http://localhost:8080.
- Test-Zugangsdaten stehen in `docker-compose.yml` (nur lokal, keine echten Daten).
- Der Ordner `schoolmanager/` wird als `custom_apps/schoolmanager` in den Container eingehängt.
- Auf dem Entwicklungs-PC gibt es kein lokales PHP/Composer – PHP-Befehle im Container ausführen:
  `docker exec -u www-data nc-schoolmanager-dev php occ app:enable schoolmanager`
- Frontend-Befehle unter Windows (wegen PowerShell ExecutionPolicy `npm.cmd` nutzen):
  `npm.cmd run typecheck`, `npm.cmd run test`, `npm.cmd run build`
- **Deployment- & Versions-Regel**: Versionsnummern (`info.xml`, `package.json`) **nicht** eigenmächtig hochschreiben und **nicht** auf `10.10.0.4` deployen, bevor der Benutzer ausdrücklich sein OK gegeben hat.
- Entwickelt wird nie gegen die echte Schul-Nextcloud mit Schülerdaten.

## Lokale Windows-Test-Instanz (XAMPP) – Stand 14.12.2026
- Da Docker auf dem Entwicklungspc nicht verfügbar ist, läuft eine lokale Nextcloud-Testinstanz unter XAMPP: **Nextcloud 34.0.7** in `C:\xampp\htdocs\nextcloud`, Apache 2.4.58 + PHP 8.2.12 (XAMPP), DB = SQLite (`data/owncloud.db`), App-Kopie unter `custom_apps/schoolmanager` (gespiegelt aus dem Workspace). URL: http://localhost/nextcloud/.
- **Wichtig – drei Windows-spezifische Bugs in Nextcloud 34.0.7, nur LOKAL gepatcht (niemals auf der Schul-NC ausrollen!):**
  1. `lib/private/DB/MigrationService.php` (~Zeile 223): Das Migrations-Regex verlangt `/Version` (Schrägstrich); Windows-Pfade liefern `\Version` → **alle Migrationen werden stillschweigend übersprungen**, die Installation scheitert erst später an fehlenden Tabellen (`no such table: oc_users`/`oc_appconfig`). Fix: Regex akzeptiert beide Separatoren (`[/\\]`). Empirisch verifiziert: vorher 0/93 Treffer, danach 93/93; CLI-Installation danach komplett fehlerfrei.
  2. `lib/private/legacy/OC_Util.php` `checkDataDirectoryValidity()` (~Zeile 489): Der Check `$dataDirectory[0] !== '/'` weist Windows-Pfade mit Laufwerksbuchstabe (`C:/...`) als „nicht absolut" zurück → Gäste-Fehlerseite (503). Fix: zusätzlich `preg_match('/^[A-Za-z]:[\\/]/', ...)` erlauben.
  3. `OC_Util.php` `checkDataDirectoryPermissions()` (~Zeile 455): erwartet Unix-Permission-Bits 0770; Windows meldet via `fileperms()` immer 0777 → Fehler tritt immer auf, und das Rendern der Gäste-Fehlerseite hängt sich unter Windows fest (im Trace: Circles-App „The loading of lazy AppConfig values have been triggered"). Fix: Check bei `PHP_OS_FAMILY === 'Windows'` überspringen.
  - Nach den Patches verifiziert: `status.php` HTTP 200 in ~1 s, `GET /` → 302 Login, CLI-Installation 8,7 s ohne Fehler (93 Kern-Migrationen + Shipped Apps, 132 Tabellen, 250 Migrationseinträge in `oc_migrations`).
- `C:\xampp\php\php.ini`: `sqlite3` aktiviert, `sodium` auskommentiert (Apache-Ladewarnung, laut `composer.json` nicht erforderlich); Backup `php.ini.backup-20261214`. Die „Host localhost … violates local access rules"-Warnungen (Level 2) sind harmlos (htaccess-Check wertet fehlgeschlagene localhost-Abfragen als „htaccess funktioniert").
- Diagnose-Skripte liegen in `C:\Users\Bernhard\AppData\Local\Temp\opencode\nextcloud-setup\` (`diag-install.php` – CLI-Installation mit `admindisable`, `diag-db.php` – SQLite-Inspektor, `diag-regex.php` – Regex-Verifikation).
- **Status 14.12. 21:11 Uhr:** Instanz für die Web-Installation durch den Nutzer zurückgesetzt (`config.php` + `data/` entfernt, `CAN_INSTALL` neu angelegt, Installer verifiziert). Ausstehend: Web-Installation mit eigenem Admin-Zugang des Nutzers → SchoolManager-App aktivieren → Migrationen 0001–0013 live prüfen (`sm_*`-Tabellen via `diag-db.php`) → Click-Through-Tests (Noten-Benachrichtigung, Rücklauf-Frist, Schüler-/Lehreransicht, PDF-Bundle nur für Lehrkräfte).

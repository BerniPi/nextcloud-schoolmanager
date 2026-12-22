#!/usr/bin/env bash
# Smoke tests for the SchoolManager Nextcloud app.
#
# Runs in CI (GitHub Actions, ubuntu-latest) against a freshly installed
# Nextcloud (SQLite backend) with the app enabled from the repository
# checkout. The point is to exercise the endpoints whose runtime behaviour
# was broken before the selectAlias()/entity-marking fixes, so regressions
# in lib/Db and lib/Service surface immediately:
#
#   - page#index           -> AssessmentReturnMapper::findPendingDueByTeacher (inkl.
#                             erzeugter Benachrichtigung) und ...ByStudent
#   - participation#index  -> ParticipationEntryMapper::countGroupedByStudent/countByCourse
#   - participation#set    -> ParticipationEntry insert with value = entity default
#   - assessment#create    -> Assessment insert with type = entity default
#   - grade#evaluation     -> EarlyWarningMapper::countActiveByCourseStudent
#   - grade#export         -> CSV export on top of the grade evaluation
#   - custom grade types + oral exam -> CustomGradeTypeService::save() (new-template
#     return was null -> 500) and CourseGradeTypeMapper::updateWeight() (nonexistent
#     IQueryBuilder::PARAM_FLOAT -> 500)
#   - hue_round#create     -> HueRound insert with default maxPoints/allowLate
#   - hue_round#matrix     -> HÜ-Tabelle inkl. echter Abgabe (isLate-Argumentreihenfolge),
#                             Einträge ohne Abgabe (grade-student + clear), manualEntry,
#                             „nicht gemacht“ (Migration 0019, not_done) vs. 0 Punkte
#   - participation#matrix -> aktuelle Woche im Modus „alle“
#   - assessment files     -> Upload/Download/Löschen (Migration 0020), Schüler 403
#   - Wiederholungen       -> repeat_of_id (Migration 0018), keine Wiederholung einer
#                             Wiederholung, bessere Note zählt
#   - HÜ-Kommapunkte       -> Migration 0023, Zurückgeben inkl. Benachrichtigung
#   - Änderungsprotokoll   -> Migration 0021 (assessment#audit, grade#audit)
#   - Teamteaching         -> Migration 0024, Co-Lehrkraft-Rechte + 403-Negativtests
#   - Excel/Import/Zwischennoten -> Migrationen 0026/0027: .xlsx-Export, Import (HÜ, Überprüfung,
#                             Arbeit, Punkte-Grenzen), Zwischennoten, Schüler-Sichtbarkeit
#   - BGBB_Admin/WebUntis  -> Migration 0029, Kürzel-Zuordnung, Unterrichte, Eltern-E-Mails, Kalender
#                             (gegen mock-bgbb-admin.py, wenn CI_BGBB_URL gesetzt ist)
#   - Rücklauf-Erinnerung  -> Migration 0030, Leitung/Co-Lehrkraft/Schüler getrennt
#   - Abgabesperre         -> erst ab der Rückgabe; Nachreichen nach „nicht gemacht“
#   - Löschen              -> Unterricht mit Abgabe, DSGVO-Export + endgültiges Löschen
#   - Hue API auth         -> x-hue-api-key handling (valid + invalid)
#   - student linking      -> no account takeover via changed e-mail address
#   - role checks          -> teacher/student/admin permissions (403 negatives)
#
# Not covered here (documented limitation): course material upload/download
# (fragile file seeding), AI endpoints (external service).
#
# Required environment (set by .github/workflows/ci.yml):
#   BASE_URL, CI_TEACHER_USER, CI_TEACHER_PASS, CI_STUDENT_USER,
#   CI_STUDENT_PASS, CI_ADMIN_USER, CI_ADMIN_PASS, CI_HUE_KEY
# Optional: CI_CLASS_NAME (default "CI-Klasse")

set -euo pipefail

BASE_URL="${BASE_URL:-http://localhost:8080}"
APP_URL="$BASE_URL/index.php/apps/schoolmanager"

TEACHER_USER="${CI_TEACHER_USER:?CI_TEACHER_USER ist nicht gesetzt}"
TEACHER_PASS="${CI_TEACHER_PASS:?CI_TEACHER_PASS ist nicht gesetzt}"
STUDENT_USER="${CI_STUDENT_USER:?CI_STUDENT_USER ist nicht gesetzt}"
STUDENT_PASS="${CI_STUDENT_PASS:?CI_STUDENT_PASS ist nicht gesetzt}"
ADMIN_USER="${CI_ADMIN_USER:?CI_ADMIN_USER ist nicht gesetzt}"
ADMIN_PASS="${CI_ADMIN_PASS:?CI_ADMIN_PASS ist nicht gesetzt}"
HUE_KEY="${CI_HUE_KEY:?CI_HUE_KEY ist nicht gesetzt}"
CLASS_NAME="${CI_CLASS_NAME:-CI-Klasse}"

TODAY="$(date +%F)"
DUE_FUTURE="$(date -u -d '+3 days' +%F)"
DUE_PAST="$(date -u -d '-2 days' +%F)"

WORKDIR="$(mktemp -d)"
trap 'rm -rf "$WORKDIR"' EXIT
BODY="$WORKDIR/last-response.txt"

# Current session state, set by login_as().
JAR=""
TOKEN=""
LAST_CODE=""
PASSED=0

fail() {
	echo "FEHLER: $1" >&2
	echo "--- Antwort-Body (erste 40 Zeilen) ---" >&2
	sed -n '1,40p' "$BODY" >&2 || true
	exit 1
}

ok() {
	PASSED=$((PASSED + 1))
	echo "OK: $1 (HTTP $2)"
}

# req <method> <url> [zusätzliche curl-Argumente]
# Sendet die Anfrage, legt den Body in $BODY und liefert den HTTP-Statuscode.
req() {
	local method="$1" url="$2"
	shift 2
	local code
	code=$(curl -sS -o "$BODY" -w '%{http_code}' -X "$method" "$@" "$url") || fail "curl-Fehler bei $method $url"
	printf '%s' "$code"
}

expect() {
	local expected="$1" code="$2" what="$3"
	# req() läuft in einer Subshell, daher wird LAST_CODE erst hier gesetzt.
	LAST_CODE="$code"
	[ "$code" = "$expected" ] || fail "$what: erwartet HTTP $expected, bekommen $code"
	ok "$what" "$code"
}

expect_json() {
	local expr="$1" what="$2"
	jq -e "$expr" "$BODY" >/dev/null 2>&1 || fail "$what: JSON-Prüfung fehlgeschlagen ($expr)"
	ok "$what" "$LAST_CODE"
}

# login_as <user> <pass> <cookiejar>
# Loggt sich ein, verifiziert den Login über die App-Seite und setzt
# JAR (Cookie-Jar) + TOKEN (Session-Requesttoken für API-POSTs).
login_as() {
	local user="$1" pass="$2" jar="$3"
	local page="$WORKDIR/login-$user.html"
	local token code location

	curl -sS -L -c "$jar" -o "$page" "$BASE_URL/index.php/login" >/dev/null || fail "Login-Seite nicht erreichbar ($user)"
	token="$(grep -o 'data-requesttoken="[^"]*"' "$page" | head -n 1 | cut -d '"' -f 2)"
	[ -n "$token" ] || fail "Kein data-requesttoken auf der Login-Seite gefunden ($user)"

	# Nextcloud lehnt UI-Logins ohne vertrauenswürdigen Origin-Header ab
	# (LoginController::tryLogin -> LOGIN_MSG_INVALID_ORIGIN).
	code=$(curl -sS -b "$jar" -c "$jar" -o "$BODY" -D "$WORKDIR/login-headers.txt" -w '%{http_code}' \
		-H "Origin: $BASE_URL" \
		--data-urlencode "user=$user" \
		--data-urlencode "password=$pass" \
		--data-urlencode "requesttoken=$token" \
		"$BASE_URL/index.php/login") || fail "Login-POST fehlgeschlagen ($user)"
	case "$code" in
		302|303|307|308) ;;
		*) fail "Login für $user fehlgeschlagen (HTTP $code)" ;;
	esac
	# Auch ein abgelehnter Login antwortet mit einem Redirect - dann aber
	# zurück auf die Login-Seite.
	location="$(tr -d '\r' < "$WORKDIR/login-headers.txt" | sed -n 's/^[Ll]ocation: //p' | tail -n 1)"
	case "$location" in
		*/login|*/login\?*) fail "Login für $user abgelehnt (Redirect auf $location)" ;;
	esac

	# Die App-Seite muss ohne Redirect erreichbar sein; sie liefert zugleich
	# den frischen Session-Requesttoken für die API-POSTs.
	code=$(curl -sS -b "$jar" -o "$page" -w '%{http_code}' "$APP_URL/") || fail "App-Seite nach Login nicht erreichbar ($user)"
	[ "$code" = "200" ] || fail "App-Seite nach Login für $user nicht erreichbar (HTTP $code)"
	token="$(grep -o 'data-requesttoken="[^"]*"' "$page" | head -n 1 | cut -d '"' -f 2)"
	[ -n "$token" ] || fail "Kein data-requesttoken auf der App-Seite gefunden ($user)"

	JAR="$jar"
	TOKEN="$token"
	ok "Login als $user" 200
}

echo "======================================================"
echo " SchoolManager-Smoke-Tests gegen $BASE_URL"
echo "======================================================"

# --------------------------------------------------------------- Lehrkraft
login_as "$TEACHER_USER" "$TEACHER_PASS" "$WORKDIR/teacher.cookies"

code=$(req GET "$APP_URL/" -b "$JAR")
expect 200 "$code" "Lehrkraft: App-Seite öffnen (page#index)"

code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Kursliste"
expect_json '.courses | type == "array"' "Lehrkraft: Kursliste liefert 'courses'"

code=$(req GET "$APP_URL/api/v1/groups" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: NC-Gruppenliste"
expect_json '.groups | type == "array"' "Lehrkraft: Gruppenliste liefert 'groups'"

code=$(req POST "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "className=$CLASS_NAME" \
	--data-urlencode "subject=Informatik" \
	--data-urlencode "schoolYear=2026/27" \
	--data-urlencode "studentUids[]=$STUDENT_USER")
expect 201 "$code" "Lehrkraft: Kurs anlegen"
COURSE_ID="$(jq -r '.course.id // empty' "$BODY")"
[ -n "$COURSE_ID" ] || fail "Kurs-ID nicht in der Antwort gefunden"
expect_json '(.course.gradeTypes | sort) == (["hausuebungen", "mitarbeit", "muendliche_pruefungen", "schularbeiten", "tests", "ueberpruefungen"] | sort)' "Lehrkraft: neuer Kurs ohne Angabe hat alle 6 Notenarten"

# Mitarbeit-Ansicht: countGroupedByStudent + countByCourse (selectAlias-Fix).
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/participation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Mitarbeit-Ansicht (leere Woche)"

# Mitarbeit 'plus' == ParticipationEntry-Entitäts-Default: ohne Force-Marking
# würde der INSERT die NOT-NULL-Spalte 'value' weglassen.
code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/participation" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "studentUid=$STUDENT_USER" \
	--data-urlencode "value=plus" \
	--data-urlencode "date=$TODAY")
expect 200 "$code" "Lehrkraft: Mitarbeit 'plus' setzen (Insert mit Entitäts-Default)"
expect_json '.students[0].totals.plus == 1' "Lehrkraft: Mitarbeit wurde gespeichert (Total plus = 1)"

# Automatisch gespeicherte Kommentare senden immer denselben Wert mit. Zweimal
# gleich gesendet darf das den Eintrag nicht wegschalten (Toggle-Regel).
for run in 1 2; do
	code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/participation" -b "$JAR" -H "requesttoken: $TOKEN" \
		-H "Content-Type: application/json" \
		--data "{\"studentUid\":\"$STUDENT_USER\",\"value\":\"plus\",\"date\":\"$TODAY\",\"comment\":\"CI\",\"commentOnly\":true}")
	expect 200 "$code" "Lehrkraft: Mitarbeits-Kommentar speichern (Durchlauf $run)"
	expect_json '.students[0].value == "plus" and .students[0].comment == "CI"' "Lehrkraft: Eintrag bleibt erhalten (Durchlauf $run)"
done

# Notenarten: ohne Angabe alle, danach einschränkbar; leere Auswahl ist ungültig.
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/grade-types" -b "$JAR" -H "requesttoken: $TOKEN" \
	-H "Content-Type: application/json" --data '{"gradeTypes":[]}')
expect 400 "$code" "Lehrkraft: leere Notenarten abgelehnt"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/grade-types" -b "$JAR" -H "requesttoken: $TOKEN" \
	-H "Content-Type: application/json" --data '{"gradeTypes":["tests"]}')
expect 200 "$code" "Lehrkraft: Notenarten ändern"
expect_json '.course.gradeTypes == ["tests"]' "Lehrkraft: Notenarten gespeichert"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Noten-Vorschlag ohne Mitarbeit"
expect_json '.evaluation.students[0].performance.participation.plus == 0' "Lehrkraft: abgewählte Mitarbeit zählt nicht"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/grade-types" -b "$JAR" -H "requesttoken: $TOKEN" \
	-H "Content-Type: application/json" --data '{"gradeTypes":["hausuebungen","mitarbeit","tests","schularbeiten","ueberpruefungen"]}')
expect 200 "$code" "Lehrkraft: alle Notenarten wieder aktiv"

# Schularbeit == Assessment-Entitäts-Default (gleiche Fehlerklasse wie oben).
code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "title=CI Schularbeit" \
	--data-urlencode "type=schularbeit" \
	--data-urlencode "date=$TODAY" \
	--data-urlencode "maxPoints=100" \
	--data-urlencode "gradingScaleTemplate=austrian-standard")
expect 201 "$code" "Lehrkraft: Schularbeit anlegen (type = Entitäts-Default)"
expect_json '.assessment.type == "schularbeit"' "Lehrkraft: Schularbeit-Typ korrekt gespeichert"
ASSESSMENT_ID="$(jq -r '.assessment.id // empty' "$BODY")"
[ -n "$ASSESSMENT_ID" ] || fail "Schularbeits-ID nicht in der Antwort gefunden"

# Rücklauf-Erinnerung der Lehrkraft: PageController schluckt Fehler dieser
# Abfrage, HTTP 200 allein beweist also nichts. Daher überfälligen Rücklauf
# anlegen, App öffnen und die erzeugte Benachrichtigung abfragen.
code=$(req POST "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/return" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "studentUid=$STUDENT_USER" \
	--data-urlencode "dueDate=$DUE_PAST")
expect 200 "$code" "Lehrkraft: überfälligen Rücklauf anlegen"
expect_json '.roster[0].isOverdue == true' "Lehrkraft: Rücklauf gilt als überfällig"

code=$(req GET "$APP_URL/" -b "$JAR")
expect 200 "$code" "Lehrkraft: App-Seite mit überfälligem Rücklauf öffnen"

code=$(req GET "$BASE_URL/ocs/v2.php/apps/notifications/api/v2/notifications?format=json" \
	-b "$JAR" -H "requesttoken: $TOKEN" -H "OCS-APIRequest: true")
expect 200 "$code" "Lehrkraft: Benachrichtigungen abrufen"
expect_json "[.ocs.data[] | select(.app == \"schoolmanager\" and .object_type == \"assessment\" and .object_id == \"$ASSESSMENT_ID\")] | length == 1" \
	"Lehrkraft: Rücklauf-Erinnerung wurde erzeugt"

# Kontrolle: Typ ungleich Entitäts-Default.
code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "title=CI Test" \
	--data-urlencode "type=test" \
	--data-urlencode "date=$TODAY" \
	--data-urlencode "maxPoints=50" \
	--data-urlencode "gradingScaleTemplate=austrian-standard")
expect 201 "$code" "Lehrkraft: Test anlegen (type ≠ Entitäts-Default)"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Tests-Übersicht"
expect_json '.assessments | length == 2' "Lehrkraft: beide Arbeiten gelistet"

# ------------------------------------------- Notenschlüssel mit Punktegrenzen
# post_json <url> <json> (als angemeldete Lehrkraft)
post_json() {
	req POST "$1" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" --data "$2"
}
point_scale() {
	printf '[{"grade":1,"minPoints":%s},{"grade":2,"minPoints":%s},{"grade":3,"minPoints":%s},{"grade":4,"minPoints":%s}]' "$@"
}

# ------------------------------------------------- Eigene Notenarten + Mündliche Prüfung
# Deckt die neuen Migrationen 0015/0016 ab: Neuanlage einer Notenart-Vorlage
# (CustomGradeTypeService::save lieferte bei Neuanlage null zurück -> 500) und
# das Ändern der Gewichtung je Kurs (CourseGradeTypeMapper::updateWeight nutzte
# ein nicht existierendes IQueryBuilder::PARAM_FLOAT -> 500).
code=$(post_json "$APP_URL/api/v1/custom-grade-types" "{\"label\":\"CI Projektarbeit\",\"weight\":15}")
expect 200 "$code" "Lehrkraft: eigene Notenart-Vorlage anlegen"
TEMPLATE_ID="$(jq -r '.template.id // empty' "$BODY")"
[ -n "$TEMPLATE_ID" ] || fail "Notenart-Vorlagen-ID nicht in der Antwort gefunden"
expect_json '.template.label == "CI Projektarbeit" and .template.weight == 15' "Lehrkraft: Vorlage mit Label und Default-Gewichtung gespeichert"

code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/grade-types" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "gradeTypes[]=hausuebungen" \
	--data-urlencode "gradeTypes[]=mitarbeit" \
	--data-urlencode "gradeTypes[]=tests" \
	--data-urlencode "gradeTypes[]=schularbeiten" \
	--data-urlencode "gradeTypes[]=ueberpruefungen" \
	--data-urlencode "gradeTypes[]=muendliche_pruefungen" \
	--data-urlencode "customGradeTypes[]=$TEMPLATE_ID")
expect 200 "$code" "Lehrkraft: Notenarten + eigene Notenart zuweisen"
expect_json '.course.gradeTypes | index("muendliche_pruefungen") != null' "Lehrkraft: Mündliche Prüfung im Kurs aktiv"
expect_json ".course.customGradeTypes | length == 1 and .[0].typeKey == \"$TEMPLATE_ID\" and .[0].label == \"CI Projektarbeit\" and .[0].weight == 15" "Lehrkraft: eigene Notenart als Snapshot zugewiesen"

code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "title=CI Mündliche Prüfung" \
	--data-urlencode "type=muendlich" \
	--data-urlencode "date=$TODAY" \
	--data-urlencode "maxPoints=20" \
	--data-urlencode "gradingScaleTemplate=austrian-standard")
expect 201 "$code" "Lehrkraft: Mündliche Prüfung anlegen"
MUENDLICH_ID="$(jq -r '.assessment.id // empty' "$BODY")"
[ -n "$MUENDLICH_ID" ] || fail "Mündliche-Prüfungs-ID nicht in der Antwort gefunden"
code=$(post_json "$APP_URL/api/v1/assessments/$MUENDLICH_ID/grade" "{\"studentUid\":\"$STUDENT_USER\",\"points\":18}")
expect 200 "$code" "Lehrkraft: Mündliche Prüfung bewerten (18/20)"
expect_json '.grade == 1' "Lehrkraft: Note 1 berechnet (90% >= 88%)"

code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "title=CI Projekt" \
	--data-urlencode "type=$TEMPLATE_ID" \
	--data-urlencode "date=$TODAY" \
	--data-urlencode "maxPoints=20" \
	--data-urlencode "gradingScaleTemplate=austrian-standard")
expect 201 "$code" "Lehrkraft: Arbeit mit eigener Notenart anlegen"
CUSTOM_ASSESS_ID="$(jq -r '.assessment.id // empty' "$BODY")"
code=$(post_json "$APP_URL/api/v1/assessments/$CUSTOM_ASSESS_ID/grade" "{\"studentUid\":\"$STUDENT_USER\",\"points\":14}")
expect 200 "$code" "Lehrkraft: Eigene Notenart bewerten (14/20)"
expect_json '.grade == 3' "Lehrkraft: Note 3 berechnet (70% >= 60%)"

code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "title=CI Unbekannt" \
	--data-urlencode "type=ct-ffffffffffffffff" \
	--data-urlencode "date=$TODAY" \
	--data-urlencode "maxPoints=20")
expect 400 "$code" "Lehrkraft: Unbekannte eigene Notenart abgelehnt"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Arbeitsliste mit aufgelösten Labels"
expect_json '[.assessments[] | select(.title == "CI Projekt")] | .[0].typeLabel == "CI Projektarbeit"' "Lehrkraft: typeLabel der eigenen Notenart aufgelöst"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Evaluation mit eigener Notenart"
expect_json ".evaluation.weights.customWeights.\"$TEMPLATE_ID\" == 15" "Lehrkraft: Gewichtung der eigenen Notenart (15%)"
expect_json '.evaluation.students[0].breakdown.muendlichePruefungenAverage != null' "Lehrkraft: Mündliche-Prüfungs-Durchschnitt berechnet"
expect_json ".evaluation.students[0].breakdown.customAverages.\"$TEMPLATE_ID\" != null" "Lehrkraft: Durchschnitt der eigenen Notenart berechnet"
expect_json '.evaluation.students[0].breakdown.suggestedGrade != null' "Lehrkraft: Notenvorschlag mit eigener Notenart"

code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/weights" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" --data "{\"customWeights\":{\"$TEMPLATE_ID\":30}}")
expect 200 "$code" "Lehrkraft: Gewichtung der eigenen Notenart ändern (30%)"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Evaluation nach Gewichtsänderung"
expect_json ".evaluation.weights.customWeights.\"$TEMPLATE_ID\" == 30" "Lehrkraft: geänderte Gewichtung gespeichert"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/weights" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" --data "{\"customWeights\":{\"ct-ffffffffffffffff\":5}}")
expect 400 "$code" "Lehrkraft: Unbekannte Notenart-Gewichtung abgelehnt"

# Gewichteter Median + 6er-Regel (Migration 0017: grade_method, five_best, five_floor_percent, six_below_percent).
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Evaluation mit Default-Berechnung"
expect_json '.evaluation.gradeOptions.gradeMethod == "mean" and .evaluation.gradeOptions.fiveBest == 4.5' "Lehrkraft: Default-Berechnung = gewichtetes Mittel"
expect_json '.evaluation.students[0].breakdown.medianAverage != null' "Lehrkraft: Median wird zum Vergleich mitberechnet"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/weights" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" \
	--data '{"gradeMethod":"median","fiveBest":4.8,"fiveFloorPercent":25,"sixBelowPercent":25}')
expect 200 "$code" "Lehrkraft: Berechnung auf Median umstellen"
expect_json '.course.gradeMethod == "median" and .course.fiveBest == 4.8 and .course.sixBelowPercent == 25' "Lehrkraft: Berechnungs-Einstellungen gespeichert"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Evaluation mit Median"
expect_json '.evaluation.students[0].breakdown.gradeMethod == "median" and .evaluation.students[0].breakdown.calculatedAverage == .evaluation.students[0].breakdown.medianAverage' "Lehrkraft: Vorschlag folgt dem Median"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/weights" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" --data '{"fiveBest":4.2}')
expect 400 "$code" "Lehrkraft: bester Fünfer unter 4,5 abgelehnt"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/weights" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" --data '{"gradeMethod":"modus"}')
expect 400 "$code" "Lehrkraft: unbekannte Berechnungsart abgelehnt"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/weights" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" \
	--data '{"gradeMethod":"mean","fiveBest":4.5,"fiveFloorPercent":0,"sixBelowPercent":0}')
expect 200 "$code" "Lehrkraft: Berechnung zurück auf Mittel"

# Arbeit bearbeiten (update() nutzte ein nie gesetztes $course -> 500 bei jeder Änderung).
code=$(post_json "$APP_URL/api/v1/assessments/$CUSTOM_ASSESS_ID/update" "{\"title\":\"CI Projekt (bearbeitet)\",\"type\":\"$TEMPLATE_ID\",\"date\":\"$TODAY\",\"maxPoints\":20}")
expect 200 "$code" "Lehrkraft: Arbeit mit eigener Notenart bearbeiten"

# Notenarten erneut speichern: zugewiesene Art behält ihre Kurs-Gewichtung, auch
# wenn die Vorlage inzwischen gelöscht wurde (vorher: Reset auf 15 % bzw. still entfernt).
code=$(req DELETE "$APP_URL/api/v1/custom-grade-types/$TEMPLATE_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Notenart-Vorlage löschen"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/grade-types" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "gradeTypes[]=hausuebungen" \
	--data-urlencode "gradeTypes[]=mitarbeit" \
	--data-urlencode "gradeTypes[]=tests" \
	--data-urlencode "gradeTypes[]=schularbeiten" \
	--data-urlencode "gradeTypes[]=ueberpruefungen" \
	--data-urlencode "gradeTypes[]=muendliche_pruefungen" \
	--data-urlencode "customGradeTypes[]=$TEMPLATE_ID")
expect 200 "$code" "Lehrkraft: Notenarten erneut speichern"
expect_json ".course.customGradeTypes | length == 1 and .[0].typeKey == \"$TEMPLATE_ID\" and .[0].weight == 30" "Lehrkraft: Zuweisung + Kurs-Gewichtung bleiben erhalten (Vorlage gelöscht)"

# Eigene Art abwählen: ihre Noten zählen nicht mehr (vorher: als Tests gezählt).
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
TESTS_AVG_BEFORE="$(jq -c '.evaluation.students[0].breakdown.testsAverage' "$BODY")"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/grade-types" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "gradeTypes[]=hausuebungen" \
	--data-urlencode "gradeTypes[]=mitarbeit" \
	--data-urlencode "gradeTypes[]=tests" \
	--data-urlencode "gradeTypes[]=schularbeiten" \
	--data-urlencode "gradeTypes[]=ueberpruefungen" \
	--data-urlencode "gradeTypes[]=muendliche_pruefungen" \
	--data-urlencode "customGradeTypes[]=")
expect 200 "$code" "Lehrkraft: eigene Notenart abwählen"
expect_json '.course.customGradeTypes | length == 0' "Lehrkraft: eigene Notenart entfernt"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Evaluation nach Entfernen der eigenen Notenart"
expect_json ".evaluation.students[0].breakdown.testsAverage == $TESTS_AVG_BEFORE" "Lehrkraft: Noten entfernter Notenart zählen nicht als Tests"
code=$(post_json "$APP_URL/api/v1/assessments/$CUSTOM_ASSESS_ID/update" "{\"title\":\"CI Projekt (alt)\",\"type\":\"$TEMPLATE_ID\",\"date\":\"$TODAY\",\"maxPoints\":20}")
expect 200 "$code" "Lehrkraft: Arbeit einer entfernten Notenart bleibt bearbeitbar"

code=$(post_json "$APP_URL/api/v1/grading-scales" "{\"name\":\"CI Punkte\",\"maxPoints\":24,\"gradingScale\":$(point_scale 21 17.5 14 12)}")
expect 200 "$code" "Lehrkraft: Punkte-Vorlage speichern"
SCALE_ID="$(jq -r '.template.id // empty' "$BODY")"
[ -n "$SCALE_ID" ] || fail "Vorlagen-ID nicht in der Antwort gefunden"

code=$(post_json "$APP_URL/api/v1/grading-scales" "{\"name\":\"CI falsch\",\"maxPoints\":24,\"gradingScale\":$(point_scale 25 17 14 12)}")
expect 400 "$code" "Lehrkraft: Punktegrenze über Maximalpunkten abgelehnt"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Vorlagen erneut laden"
expect_json "[.gradingScaleTemplates[] | select(.id == \"$SCALE_ID\" and .maxPoints == 24)] | length == 1" "Lehrkraft: eigene Vorlage bleibt gespeichert"

code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/assessments" "{\"title\":\"CI Punktetest\",\"type\":\"test\",\"date\":\"$TODAY\",\"maxPoints\":24,\"gradingScaleTemplate\":\"$SCALE_ID\"}")
expect 201 "$code" "Lehrkraft: Arbeit mit Punkteschlüssel anlegen"
expect_json '.assessment.gradingScale[1].minPoints == 17.5' "Lehrkraft: Punktegrenzen an der Arbeit gespeichert"
POINT_ID="$(jq -r '.assessment.id // empty' "$BODY")"

code=$(post_json "$APP_URL/api/v1/assessments/$POINT_ID/grade" "{\"studentUid\":\"$STUDENT_USER\",\"points\":17.5}")
expect 200 "$code" "Lehrkraft: Punkte eintragen"
expect_json '.grade == 2' "Lehrkraft: Note 2 genau an der Punktegrenze"

code=$(post_json "$APP_URL/api/v1/assessments/$POINT_ID/update" "{\"title\":\"CI Punktetest\",\"maxPoints\":24,\"gradingScale\":$(point_scale 22 18 14 12)}")
expect 200 "$code" "Lehrkraft: Punktegrenzen ändern"
code=$(req GET "$APP_URL/api/v1/assessments/$POINT_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Notenliste laden"
expect_json '.roster[0].grade == 3' "Lehrkraft: bestehende Note neu berechnet"

code=$(post_json "$APP_URL/api/v1/assessments/$POINT_ID/update" "{\"title\":\"CI Punktetest\",\"maxPoints\":17,\"gradingScale\":$(point_scale 16 14 12 10)}")
expect 400 "$code" "Lehrkraft: Maximalpunkte unter eingetragenen Punkten abgelehnt"

code=$(req DELETE "$APP_URL/api/v1/grading-scales/$SCALE_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Vorlage löschen"
expect_json "[.gradingScaleTemplates[] | select(.id == \"$SCALE_ID\")] | length == 0" "Lehrkraft: Vorlage ist entfernt"

code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/observations" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "title=CI Überprüfung" \
	--data-urlencode "date=$TODAY" \
	--data-urlencode "maxPoints=10")
expect 201 "$code" "Lehrkraft: Überprüfung anlegen"

# grade#evaluation ruft EarlyWarningMapper::countActiveByCourseStudent auf
# (selectAlias-Fix) und bewertet die Arbeit mit teils leeren Datenbereichen.
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Noten-Vorschlag (grade#evaluation)"
expect_json '.evaluation | type == "object"' "Lehrkraft: Evaluation liefert 'evaluation'"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-export" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: CSV-Export (grade#export)"
grep -q 'SchKz' "$BODY" || fail "CSV-Export enthält keine Kopfzeile (SchKz)"
ok "Lehrkraft: CSV-Export-Kopfzeile vorhanden" "$LAST_CODE"

# HÜ-Runde anlegen: Insert mit Default-maxPoints (2) und Default-allowLate (1);
# beide Spalten haben DB-Defaults, die Anfrage muss trotzdem funktionieren.
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$COURSE_ID" \
	--data-urlencode "title=CI HÜ-Runde" \
	--data-urlencode "dueDate=$DUE_FUTURE")
expect 201 "$code" "Lehrkraft: HÜ-Runde anlegen"
ROUND_ID="$(jq -r '.round.id // empty' "$BODY")"
[ -n "$ROUND_ID" ] || fail "Runden-ID nicht in der Antwort gefunden"

# KI-Vorkontrolle darf eine zurückgegebene Bewertung nicht überschreiben. Die
# Sperre greift vor dem KI-Aufruf, daher ohne KI-Dienst prüfbar.
code=$(post_json "$APP_URL/api/v1/rounds/$ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"grade\":2,\"comment\":\"Gut\"}")
expect 200 "$code" "Lehrkraft: HÜ bewerten"
SUBMISSION_ID="$(jq -r '.submission.submissionId // empty' "$BODY")"
code=$(post_json "$APP_URL/api/v1/submissions/$SUBMISSION_ID/return" "{}")
expect 200 "$code" "Lehrkraft: HÜ zurückgeben"
code=$(post_json "$APP_URL/api/v1/submissions/$SUBMISSION_ID/ai-review" "{}")
expect 409 "$code" "KI-Vorkontrolle nach der Rückgabe gesperrt"

# Zweite HÜ: bewertet, aber nicht zurückgegeben -> für Schüler unsichtbar.
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$COURSE_ID" \
	--data-urlencode "title=CI HÜ ohne Rückgabe" \
	--data-urlencode "dueDate=$DUE_FUTURE")
expect 201 "$code" "Lehrkraft: zweite HÜ-Runde anlegen"
code=$(post_json "$APP_URL/api/v1/rounds/$(jq -r '.round.id' "$BODY")/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"grade\":1}")
expect 200 "$code" "Lehrkraft: zweite HÜ bewerten"

code=$(req GET "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Runden-Liste"
expect_json '.rounds | length >= 1' "Lehrkraft: HÜ-Runde in der Liste"

# ------------------------------------- HÜ-Tabelle + Einträge ohne Abgabe
# Manuell geführte HÜ (z. B. im Heft kontrolliert): vergangene Frist nur mit manualEntry.
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$COURSE_ID" \
	--data-urlencode "title=CI HÜ vergangen" \
	--data-urlencode "dueDate=$DUE_PAST")
expect 400 "$code" "Lehrkraft: HÜ mit vergangener Frist ohne manualEntry abgelehnt"
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$COURSE_ID" \
	--data-urlencode "title=CI HÜ Papier" \
	--data-urlencode "dueDate=$DUE_PAST" \
	--data-urlencode "maxPoints=2" \
	--data-urlencode "allowLate=0" \
	--data-urlencode "manualEntry=1")
expect 201 "$code" "Lehrkraft: manuelle HÜ mit vergangener Frist anlegen"
MANUAL_ROUND_ID="$(jq -r '.round.id // empty' "$BODY")"
[ -n "$MANUAL_ROUND_ID" ] || fail "ID der manuellen HÜ nicht in der Antwort gefunden"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle laden"
expect_json ".students[0].cells[\"$MANUAL_ROUND_ID\"].status == \"overdue\" and .students[0].overdueCount >= 1 and .students[0].missingCount == 0" "Lehrkraft: leere HÜ nach Fristende ist „offen“, nicht „fehlt“"

code=$(post_json "$APP_URL/api/v1/rounds/$MANUAL_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"grade\":1,\"comment\":\"\"}")
expect 200 "$code" "Lehrkraft: Punkte ohne Abgabe eintragen"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach Eintrag"
expect_json ".students[0].cells[\"$MANUAL_ROUND_ID\"].status == \"graded\" and .students[0].cells[\"$MANUAL_ROUND_ID\"].grade == 1" "Lehrkraft: Eintrag ohne Abgabe gilt als bewertet"
expect_json "[.rounds[] | select(.id == $MANUAL_ROUND_ID) | .unreturnedCount] == [1]" "Lehrkraft: Eintrag ist noch nicht zurückgegeben"

code=$(post_json "$APP_URL/api/v1/rounds/$MANUAL_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"clear\":true}")
expect 200 "$code" "Lehrkraft: Eintrag ohne Abgabe wieder entfernen"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach dem Entfernen"
expect_json ".students[0].cells[\"$MANUAL_ROUND_ID\"].status == \"overdue\" and .students[0].cells[\"$MANUAL_ROUND_ID\"].grade == null" "Lehrkraft: entfernter Eintrag ist wieder „offen“"

# 0 Punkte = gemacht, aber schlecht (nicht „fehlt“); „nicht gemacht“ zählt wie 0 Punkte, aber als fehlend.
code=$(post_json "$APP_URL/api/v1/rounds/$MANUAL_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"grade\":0}")
expect 200 "$code" "Lehrkraft: 0 Punkte ohne Abgabe eintragen"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach 0 Punkten"
expect_json ".students[0].cells[\"$MANUAL_ROUND_ID\"].status == \"graded\" and .students[0].cells[\"$MANUAL_ROUND_ID\"].notDone == false" "Lehrkraft: 0 Punkte gelten als gemacht"
code=$(post_json "$APP_URL/api/v1/rounds/$MANUAL_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"notDone\":true}")
expect 200 "$code" "Lehrkraft: „nicht gemacht“ eintragen"
expect_json '.submission.notDone == true and .submission.grade == 0' "Lehrkraft: „nicht gemacht“ wird mit 0 Punkten gespeichert"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach „nicht gemacht“"
expect_json ".students[0].cells[\"$MANUAL_ROUND_ID\"].status == \"missing\" and .students[0].cells[\"$MANUAL_ROUND_ID\"].notDone == true and .students[0].missingCount >= 1" "Lehrkraft: „nicht gemacht“ zählt als fehlt (nicht als offen)"
expect_json ".students[0].pointsPossible >= 2" "Lehrkraft: „nicht gemacht“ zählt bei den Punkten mit"
code=$(post_json "$APP_URL/api/v1/rounds/$MANUAL_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_USER\",\"clear\":true}")
expect 200 "$code" "Lehrkraft: „nicht gemacht“ wieder entfernen"

code=$(post_json "$APP_URL/api/v1/rounds/$MANUAL_ROUND_ID/grade-student" "{\"studentUid\":\"ci-nicht-im-kurs\",\"grade\":1}")
expect 400 "$code" "Lehrkraft: Eintrag für kursfremden Schüler abgelehnt"

# Runde für eine echte Schülerabgabe (prüft danach die Tabelle mit hochgeladener Datei).
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$COURSE_ID" \
	--data-urlencode "title=CI HÜ mit Abgabe" \
	--data-urlencode "dueDate=$DUE_FUTURE")
expect 201 "$code" "Lehrkraft: HÜ für Schülerabgabe anlegen"
UPLOAD_ROUND_ID="$(jq -r '.round.id // empty' "$BODY")"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/participation/matrix?mode=all" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Mitarbeits-Tabelle (alle Wochen)"
expect_json '[.weeks[] | select(.isCurrentWeek)] | length == 1' "Lehrkraft: Mitarbeits-Tabelle enthält die aktuelle Woche"

# -------------------------------------------- Wiederholung von Arbeiten
# Eine Wiederholung wird nie noch einmal wiederholt; je Original höchstens eine.
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/assessments" "{\"title\":\"CI Wiederholung\",\"type\":\"wiederholung\",\"date\":\"$TODAY\",\"maxPoints\":100,\"gradingScaleTemplate\":\"austrian-standard\",\"repeatOfId\":$ASSESSMENT_ID}")
expect 201 "$code" "Lehrkraft: Wiederholung der Schularbeit anlegen"
expect_json ".assessment.repeatOfId == $ASSESSMENT_ID and .assessment.needsRepeat == false" "Lehrkraft: Wiederholung verknüpft, braucht selbst keine Wiederholung"
REPEAT_ID="$(jq -r '.assessment.id // empty' "$BODY")"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/assessments" "{\"title\":\"CI Wiederholung 2\",\"type\":\"wiederholung\",\"date\":\"$TODAY\",\"maxPoints\":100,\"gradingScaleTemplate\":\"austrian-standard\",\"repeatOfId\":$ASSESSMENT_ID}")
expect 400 "$code" "Lehrkraft: zweite Wiederholung desselben Originals abgelehnt"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/assessments" "{\"title\":\"CI Wiederholung der Wiederholung\",\"type\":\"wiederholung\",\"date\":\"$TODAY\",\"maxPoints\":100,\"gradingScaleTemplate\":\"austrian-standard\",\"repeatOfId\":$REPEAT_ID}")
expect 400 "$code" "Lehrkraft: Wiederholung einer Wiederholung abgelehnt"
# Wiederholung 5, Original 2 -> für den Notenvorschlag zählt nur die bessere Note.
code=$(post_json "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/grade" "{\"studentUid\":\"$STUDENT_USER\",\"points\":85}")
expect 200 "$code" "Lehrkraft: Original bewerten"
code=$(post_json "$APP_URL/api/v1/assessments/$REPEAT_ID/grade" "{\"studentUid\":\"$STUDENT_USER\",\"points\":10}")
expect 200 "$code" "Lehrkraft: Wiederholung bewerten"
expect_json '.grade == 5' "Lehrkraft: Wiederholung mit Note 5"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Noten-Vorschlag mit Wiederholung"
expect_json '.evaluation.students[0].performance.schularbeitGrades == [2]' "Lehrkraft: nur die bessere Note des Paares zählt"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Arbeiten mit Wiederholung laden"
expect_json "[.assessments[] | select(.id == $REPEAT_ID) | .needsRepeat] == [false]" "Lehrkraft: negative Wiederholung wird nicht erneut wiederholt"
code=$(req DELETE "$APP_URL/api/v1/assessments/$REPEAT_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Wiederholung wieder löschen"
code=$(post_json "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/grade" "{\"studentUid\":\"$STUDENT_USER\",\"points\":null}")
expect 200 "$code" "Lehrkraft: Testnote des Originals wieder entfernen"

# ---------------------------------------- Dateien zu Arbeiten (Migration 0020)
printf 'CI-Angabe\n' > "$WORKDIR/angabe.txt"
code=$(req POST "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/files" -b "$JAR" -H "requesttoken: $TOKEN" \
	-F "label=Angabe A" -F "files[]=@$WORKDIR/angabe.txt;type=text/plain")
expect 200 "$code" "Lehrkraft: Angabe zur Schularbeit hochladen"
expect_json '.files | length == 1 and .[0].label == "Angabe A"' "Lehrkraft: Datei mit Bezeichnung gespeichert"
ASSESS_FILE_ID="$(jq -r '.files[0].id // empty' "$BODY")"
code=$(req GET "$APP_URL/api/v1/assessment-files/$ASSESS_FILE_ID/file" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Angabe herunterladen"
grep -q 'CI-Angabe' "$BODY" || fail "Heruntergeladene Angabe hat nicht den erwarteten Inhalt"
ok "Lehrkraft: Angabe-Inhalt stimmt" "$LAST_CODE"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Arbeiten mit Dateien laden"
expect_json "[.assessments[] | select(.id == $ASSESSMENT_ID) | .files | length] == [1]" "Lehrkraft: Datei erscheint an der Arbeit"
code=$(req POST "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/files" -b "$JAR" -H "requesttoken: $TOKEN" \
	-F "files[]=@$WORKDIR/angabe.txt;filename=loesung.exe")
expect 400 "$code" "Lehrkraft: unerlaubter Dateityp abgelehnt"
code=$(req POST "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/files" -b "$JAR" -H "requesttoken: $TOKEN" \
	-F "label=Lösung" -F "files[]=@$WORKDIR/angabe.txt;type=text/plain")
expect 200 "$code" "Lehrkraft: zweite Datei (Lösung) hochladen"
code=$(req DELETE "$APP_URL/api/v1/assessment-files/$ASSESS_FILE_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Datei löschen"
expect_json '.files | length == 1 and .[0].label == "Lösung"' "Lehrkraft: nur die gelöschte Datei ist weg"
ASSESS_FILE_ID="$(jq -r '.files[0].id // empty' "$BODY")"

TEACHER_JAR="$JAR"
TEACHER_TOKEN="$TOKEN"

# Rollen-Negativtest: die CI-Lehrkraft ist Mitglied der Gruppe 'lehrer',
# aber kein Nextcloud-Admin -> Einstellungen dürfen nicht gelesen werden.
code=$(req GET "$APP_URL/api/v1/settings" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Lehrkraft: Einstellungen verweigert (403)"

# --------------------------------------------------------------- Schüler
login_as "$STUDENT_USER" "$STUDENT_PASS" "$WORKDIR/student.cookies"

# page#index löst die Schüler-Rücklauf-Abfrage aus (findPendingDueByStudent).
code=$(req GET "$APP_URL/" -b "$JAR")
expect 200 "$code" "Schüler: App-Seite öffnen (page#index)"

code=$(req GET "$APP_URL/api/v1/meine-noten" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: eigene Noten"
expect_json '.courses | type == "array"' "Schüler: eigene Noten liefern 'courses'"

code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: Kursliste (eigene Kurse)"

code=$(req POST "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "className=$CLASS_NAME" \
	--data-urlencode "subject=Informatik")
expect 403 "$code" "Schüler: Kurs-Anlegen verweigert (403)"

code=$(post_json "$APP_URL/api/v1/grading-scales" '{"name":"X"}')
expect 403 "$code" "Schüler: Notenschlüssel speichern verweigert (403)"

code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/participation" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "studentUid=$STUDENT_USER" \
	--data-urlencode "value=plus")
expect 403 "$code" "Schüler: Mitarbeit erfassen verweigert (403)"

code=$(req GET "$APP_URL/api/v1/settings" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Einstellungen verweigert (403)"

# Echte Abgabe: die HÜ-Tabelle berechnet dafür „verspätet“ (isLate) – das war der Absturzfall.
printf 'CI-Abgabe\n' > "$WORKDIR/abgabe.txt"
code=$(req POST "$APP_URL/api/v1/rounds/$UPLOAD_ROUND_ID/upload" -b "$JAR" -H "requesttoken: $TOKEN" \
	-F "files[]=@$WORKDIR/abgabe.txt;type=text/plain")
expect 200 "$code" "Schüler: HÜ-Abgabe hochladen"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: HÜ-Tabelle verweigert (403)"

code=$(req GET "$APP_URL/api/v1/assessment-files/$ASSESS_FILE_ID/file" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Datei einer Arbeit verweigert (403)"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle mit hochgeladener Abgabe"
expect_json ".students[0].cells[\"$UPLOAD_ROUND_ID\"].status == \"submitted\"" "Lehrkraft: Abgabe erscheint in der HÜ-Tabelle"

# ------------------------------------------------------- HÜ-API (ohne Session)
code=$(req GET "$APP_URL/api/hue/rounds" -H "x-hue-api-key: ci-falscher-schluessel")
expect 401 "$code" "HÜ-API: falscher API-Key abgelehnt (401)"

code=$(req GET "$APP_URL/api/hue/rounds" -H "x-hue-api-key: $HUE_KEY")
expect 200 "$code" "HÜ-API: gültiger API-Key akzeptiert"
expect_json '.rounds | type == "array"' "HÜ-API: liefert 'rounds'"

# --------------------------------------------------------------- Admin
login_as "$ADMIN_USER" "$ADMIN_PASS" "$WORKDIR/admin.cookies"
ADMIN_JAR="$JAR"
ADMIN_TOKEN="$TOKEN"

code=$(req GET "$APP_URL/api/v1/settings" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Admin: Einstellungen abrufbar"
expect_json '.hasHueApiKey == true' "Admin: HÜ-API-Key ist konfiguriert"

# Anzeigename der App (Menü/Seitentitel) ist einstellbar, Standard „Unterricht“.
expect_json '.appLabel == "Unterricht"' "Admin: Standard-Anzeigename ist „Unterricht“"
code=$(req POST "$APP_URL/api/v1/settings" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" \
	--data '{"appLabel":"   "}')
expect 400 "$code" "Admin: leerer Anzeigename abgelehnt"
code=$(req POST "$APP_URL/api/v1/settings" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" \
	--data '{"appLabel":"Kurse"}')
expect 200 "$code" "Admin: Anzeigename auf „Kurse“ ändern"
expect_json '.appLabel == "Kurse"' "Admin: Anzeigename gespeichert"
code=$(req GET "$APP_URL/" -b "$JAR")
expect 200 "$code" "Admin: App-Seite mit neuem Namen"
tr -d '\n\t' < "$BODY" | grep -q '<title>[^<]*Kurse' || fail "Seitentitel enthält den Anzeigenamen „Kurse“ nicht"
ok "Admin: Seitentitel zeigt den Anzeigenamen" "$LAST_CODE"
code=$(req POST "$APP_URL/api/v1/settings" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" \
	--data '{"appLabel":"Unterricht"}')
expect 200 "$code" "Admin: Anzeigename zurücksetzen"

# ------------------------------------- Schülerverknüpfung (Identitätsschutz)
# Die E-Mail ist von Benutzern änderbar und damit kein Identitätsnachweis: ein
# zweites Konto mit derselben Adresse darf keinen Schüler übernehmen.
OCS_USERS="$BASE_URL/ocs/v2.php/cloud/users"
VICTIM_MAIL="ci-opfer@example.com"
LATE_MAIL="ci-spaet@example.com"
LINK_PASS="$(openssl rand -hex 16)"

# create_user <uid> <email>
create_user() {
	local code
	code=$(req POST "$OCS_USERS?format=json" -u "$ADMIN_USER:$ADMIN_PASS" -H "OCS-APIRequest: true" \
		--data-urlencode "userid=$1" --data-urlencode "password=$LINK_PASS" --data-urlencode "email=$2")
	expect 200 "$code" "Admin: Benutzer $1 anlegen"
}

# expect_link <email> <erwartete nc_uid> <Beschreibung>
expect_link() {
	local code
	code=$(req GET "$APP_URL/api/v1/students" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN")
	expect 200 "$code" "Admin: Schülerliste abrufen"
	expect_json "[.students[] | select(.email == \"$1\" and .ncUid == \"$2\")] | length == 1" "$3"
}

create_user ci-opfer "$VICTIM_MAIL"
create_user ci-angreifer "ci-angreifer@example.com"

login_as "$TEACHER_USER" "$TEACHER_PASS" "$WORKDIR/teacher-link.cookies"
TEACHER_JAR="$JAR"
TEACHER_TOKEN="$TOKEN"

# Schülerliste und Import sind Admins vorbehalten.
code=$(req GET "$APP_URL/api/v1/students" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN")
expect 403 "$code" "Lehrkraft: Schülerliste verweigert (403)"
code=$(req POST "$APP_URL/api/v1/students/import" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN" \
	--data-urlencode "csv=Vorname;Nachname;Klasse;E-Mail
Nina;Nein;CI;ci-nein@example.com")
expect 403 "$code" "Lehrkraft: Schülerimport verweigert (403)"
code=$(req GET "$APP_URL/api/v1/groups" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN")
expect 200 "$code" "Lehrkraft: Schülerauswahl für Kurse bleibt verfügbar"

code=$(req POST "$APP_URL/api/v1/students/import" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN" \
	--data-urlencode "csv=Vorname;Nachname;Klasse;E-Mail
Olga;Opfer;CI;$VICTIM_MAIL
Sam;Spaet;CI;$LATE_MAIL")
expect 200 "$code" "Admin: Schülerliste importieren"
expect_json '.imported == 2 and .linked == 1' "Admin: Import verknüpft vorhandenes Konto"

code=$(req PUT "$OCS_USERS/ci-angreifer?format=json" -u "$ADMIN_USER:$ADMIN_PASS" -H "OCS-APIRequest: true" \
	--data-urlencode "key=email" --data-urlencode "value=$VICTIM_MAIL")
expect 200 "$code" "Angreifer erhält die E-Mail-Adresse des Opfers"
login_as ci-angreifer "$LINK_PASS" "$WORKDIR/attacker.cookies"
expect_link "$VICTIM_MAIL" ci-opfer "Bestehende Verknüpfung bleibt beim Opfer"

create_user ci-spaet "$LATE_MAIL"
login_as ci-spaet "$LINK_PASS" "$WORKDIR/late.cookies"
expect_link "$LATE_MAIL" ci-spaet "Erste Anmeldung verknüpft weiterhin automatisch"

# ------------------------- CSV-Import: bisherige Daten bleiben beim Schüler
# ci-student wurde oben über die Nextcloud-UID in den Kurs aufgenommen und hat
# dort Mitarbeit, eine Note, einen Rücklauf und eine bewertete Hausübung.
STUDENT_MAIL="ci-student@example.com"
code=$(req PUT "$OCS_USERS/$STUDENT_USER?format=json" -u "$ADMIN_USER:$ADMIN_PASS" -H "OCS-APIRequest: true" \
	--data-urlencode "key=email" --data-urlencode "value=$STUDENT_MAIL")
expect 200 "$code" "Admin: E-Mail des Schülers setzen"

JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req POST "$APP_URL/api/v1/students/import" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN" \
	--data-urlencode "csv=Vorname;Nachname;Klasse;E-Mail
Stefan;Student;CI;$STUDENT_MAIL")
expect 200 "$code" "Admin: bereits eingetragenen Schüler importieren"
expect_json '.linked == 1 and .migrated == 1' "Import übernimmt die bisherigen Daten"

# Erneuter Import mit SchKz ergänzt nur die Kennzahl, kein doppelter Schüler.
code=$(req POST "$APP_URL/api/v1/students/import" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN" \
	--data-urlencode "csv=Vorname;Nachname;Klasse;E-Mail;SchKz
Stefan;Student;CI;$STUDENT_MAIL;CI-4711")
expect 200 "$code" "Admin: denselben Schüler mit SchKz importieren"
expect_json '.imported == 0 and .updated == 1 and .skipped == 0' "SchKz wird beim vorhandenen Schüler ergänzt"

code=$(req GET "$APP_URL/api/v1/assessments/$POINT_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Notenliste nach dem Import"
expect_json '(.roster | length == 1) and (.roster[0].studentUid | startswith("s:")) and .roster[0].grade == 3' "Note bleibt nach dem Import erhalten"
code=$(req GET "$APP_URL/api/v1/assessments/$ASSESSMENT_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Rücklauf nach dem Import"
expect_json '.roster[0].isOverdue == true' "Rücklauf bleibt nach dem Import erhalten"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/participation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Mitarbeit nach dem Import"
expect_json '.students[0].totals.plus == 1' "Mitarbeit bleibt nach dem Import erhalten"

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Notenübersicht nach dem Import"
expect_json '.evaluation.students[0].homework | length == 2 and .[0].points == 2 and .[0].isReturned == true and .[1].isReturned == false' "Lehrkraft sieht die bewertete Hausübung in den Noten"

# Auswahl über die Nextcloud-UID darf den Schüler nicht erneut abspalten.
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/students" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "studentUids[]=$STUDENT_USER")
expect 200 "$code" "Lehrkraft: Schüler erneut über Nextcloud-UID wählen"
expect_json '(.course.studentUids | length == 1) and (.course.studentUids[0] | startswith("s:"))' "Verknüpfter Schüler behält seinen Schlüssel"

login_as "$STUDENT_USER" "$STUDENT_PASS" "$WORKDIR/student-import.cookies"
code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: Kurse nach dem Import"
expect_json '.courses | length == 1' "Schüler sieht seinen Kurs weiterhin"
code=$(req GET "$APP_URL/api/v1/meine-noten" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: Noten nach dem Import"
expect_json '.courses[0].homework | length == 1 and .[0].points == 2 and .[0].comment == "Gut"' "Schüler sieht in den Noten nur die zurückgegebene Hausübung"
expect_json "[.. | objects | select(.title? == \"CI Punktetest\" and .grade? == 3)] | length == 1" "Schüler sieht seine Note weiterhin"
code=$(req GET "$APP_URL/api/v1/rounds/$ROUND_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: Hausübung nach dem Import"
expect_json '.round.mySubmission.grade == 2' "Schüler sieht seine Hausübungsbewertung weiterhin"

# ------------------------------- HÜ-Dezimalpunkte (Migration 0023)
# Kommapunkte müssen bis in die Benachrichtigung durchgehen: notifySubmissionGraded()
# erwartete eine ganze Zahl -> Zurückgeben lieferte 500.
JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$COURSE_ID" \
	--data-urlencode "title=CI HÜ Kommapunkte" \
	--data-urlencode "dueDate=$DUE_FUTURE" \
	--data-urlencode "maxPoints=1,5")
expect 201 "$code" "Lehrkraft: HÜ mit 1,5 Maximalpunkten anlegen"
DEC_ROUND_ID="$(jq -r '.round.id // empty' "$BODY")"
[ -n "$DEC_ROUND_ID" ] || fail "ID der HÜ mit Kommapunkten nicht in der Antwort gefunden"
# Nach dem CSV-Import gilt der Schülerschlüssel s:<id>, nicht mehr die Nextcloud-UID.
code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Schülerschlüssel nach dem Import ermitteln"
STUDENT_KEY="$(jq -r ".courses[] | select(.id == $COURSE_ID) | .studentUids[0] // empty" "$BODY")"
[ -n "$STUDENT_KEY" ] || fail "Schülerschlüssel im Unterricht nicht gefunden"
code=$(post_json "$APP_URL/api/v1/rounds/$DEC_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\",\"grade\":2}")
expect 400 "$code" "Lehrkraft: mehr als 1,5 Punkte abgelehnt"
expect_json '.error | test("Punkte")' "Lehrkraft: Ablehnung wegen der Punkte"
code=$(post_json "$APP_URL/api/v1/rounds/$DEC_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\",\"grade\":\"1,5\"}")
expect 200 "$code" "Lehrkraft: 1,5 Punkte eintragen"
expect_json '.submission.grade == 1.5' "Lehrkraft: Kommapunkte gespeichert"
DEC_SUB_ID="$(jq -r '.submission.submissionId // empty' "$BODY")"
code=$(post_json "$APP_URL/api/v1/submissions/$DEC_SUB_ID/return" "{}")
expect 200 "$code" "Lehrkraft: HÜ mit Kommapunkten zurückgeben"
code=$(post_json "$APP_URL/api/v1/rounds/$DEC_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\",\"grade\":1}")
expect 200 "$code" "Lehrkraft: zurückgegebene Kommapunkte-HÜ neu bewerten (Benachrichtigung)"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle mit Kommapunkten"
expect_json "[.rounds[] | select(.id == $DEC_ROUND_ID) | .maxPoints] == [1.5]" "Lehrkraft: Maximalpunkte 1,5 in der Tabelle"

# ------------------------------------ Noten-Änderungsprotokoll (Migration 0021)
code=$(req GET "$APP_URL/api/v1/assessments/$POINT_ID/audit" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Protokoll einer Arbeit"
expect_json '.entries | length >= 1' "Lehrkraft: Bewertung wurde protokolliert"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-audit" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Protokoll des Unterrichts"
expect_json '.entries | length >= 1' "Lehrkraft: Unterrichtsprotokoll enthält Einträge"

# ------------------------- Excel-Export, Import, Zwischennoten, Schüler-Sichtbarkeit
# cf05294 kam mit ungültigem SQL (selectAlias('*', …)), nicht existierenden Entitätsfeldern
# im Import und isEnrolled() – nichts davon war hier abgedeckt.
put_json() {
	req PUT "$1" -b "$JAR" -H "requesttoken: $TOKEN" -H "Content-Type: application/json" --data "$2"
}

code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/export-xlsx" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Excel-Gesamtexport"
[ "$(head -c 2 "$BODY")" = "PK" ] || fail "Excel-Export ist keine .xlsx-Datei (ZIP)"
ok "Lehrkraft: Excel-Export ist eine .xlsx-Datei" 200
unzip -p "$BODY" xl/worksheets/sheet1.xml > "$WORKDIR/summary.xml" || fail "Excel-Blatt „Zusammenfassung“ nicht lesbar"
grep -qE '<c r="E2"[^>]*t="n"><v>[1-5]' "$WORKDIR/summary.xml" || fail "Excel-Export: Spalte „Tests Ø“ ist leer"
ok "Lehrkraft: Excel-Export enthält den Testschnitt" 200

code=$(req POST "$APP_URL/api/v1/courses/$COURSE_ID/import/preview" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "targetType=homework" \
	--data-urlencode "rawText=Name;CI Import HÜ
Niemand Unbekannt;1")
expect 200 "$code" "Lehrkraft: Import-Vorschau aus Text"
expect_json "[.roster[] | select(.uid == \"$STUDENT_KEY\" or .studentUid == \"$STUDENT_KEY\")] | length == 1" "Lehrkraft: Import-Vorschau kennt den Schüler"

import_json() {
	# import_json <targetType> <spalten-json> <wert> [returnImmediately]
	printf '{"targetType":"%s","returnImmediately":%s,"columns":[%s],"rows":[{"studentUid":"%s","values":{"1":"%s"}}]}' \
		"$1" "${4:-false}" "$2" "$STUDENT_KEY" "$3"
}
HUE_COL="{\"index\":1,\"include\":true,\"title\":\"CI Import HÜ\",\"date\":\"$TODAY\",\"maxPoints\":2}"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/import/execute" "$(import_json homework "$HUE_COL" "1,5")")
expect 200 "$code" "Lehrkraft: HÜ-Punkte importieren"
expect_json '.createdItems == 1 and .importedEntries == 1' "Lehrkraft: HÜ angelegt und Punkte eingetragen"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/import/execute" "$(import_json homework "$HUE_COL" "3")")
expect 200 "$code" "Lehrkraft: Import mit zu vielen Punkten"
expect_json '.updatedItems == 1 and .importedEntries == 0' "Lehrkraft: Punkte über dem Maximum werden übersprungen"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach dem Import"
IMPORT_ROUND_ID="$(jq -r '[.rounds[] | select(.title == "CI Import HÜ") | .id][0] // empty' "$BODY")"
[ -n "$IMPORT_ROUND_ID" ] || fail "Importierte HÜ nicht in der Tabelle"
expect_json "[.students[].cells[\"$IMPORT_ROUND_ID\"].grade] == [1.5]" "Lehrkraft: importierte Punkte in der Tabelle"

OBS_COL="{\"index\":1,\"include\":true,\"title\":\"CI Import Überprüfung\",\"date\":\"$TODAY\",\"maxPoints\":10}"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/import/execute" "$(import_json observations "$OBS_COL" "7")")
expect 200 "$code" "Lehrkraft: Überprüfung importieren"
expect_json '.createdItems == 1 and .importedEntries == 1' "Lehrkraft: Überprüfung angelegt und Punkte eingetragen"

ASSESS_COL="{\"index\":1,\"include\":true,\"title\":\"CI Import Test\",\"date\":\"$TODAY\",\"maxPoints\":20,\"assessmentType\":\"test\",\"valueMode\":\"points\"}"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/import/execute" "$(import_json assessments "$ASSESS_COL" "18")")
expect 200 "$code" "Lehrkraft: Test-Punkte importieren"
expect_json '.createdItems == 1 and .importedEntries == 1' "Lehrkraft: Test angelegt und Punkte eingetragen"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/import/execute" "$(import_json assessments "$ASSESS_COL" "a")")
expect 200 "$code" "Lehrkraft: „abwesend“ importieren"
expect_json '.updatedItems == 1 and .importedEntries == 1' "Lehrkraft: „abwesend“ eingetragen"

code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/snapshots" "{\"title\":\"CI Zwischennote\",\"cutoffDate\":\"$TODAY\",\"visibleToStudents\":true}")
expect 201 "$code" "Lehrkraft: Zwischennote anlegen"
SNAPSHOT_ID="$(jq -r '.snapshot.id // empty' "$BODY")"
[ -n "$SNAPSHOT_ID" ] || fail "ID der Zwischennote nicht in der Antwort gefunden"
expect_json "[.snapshot.entries[] | select(.studentUid == \"$STUDENT_KEY\")] | length == 1" "Lehrkraft: Zwischennote enthält den Schüler"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/snapshots" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Zwischennoten laden"
expect_json "[.snapshots[] | select(.id == $SNAPSHOT_ID)] | length == 1" "Lehrkraft: Zwischennote in der Liste"
code=$(put_json "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID/entry" "{\"studentUid\":\"$STUDENT_KEY\",\"grade\":2,\"note\":\"CI\"}")
expect 200 "$code" "Lehrkraft: Zwischennote eintragen"
expect_json '.entry.grade == 2 and .entry.note == "CI"' "Lehrkraft: Zwischennote gespeichert"
code=$(put_json "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID/entry" "{\"studentUid\":\"$STUDENT_KEY\",\"grade\":7}")
expect 400 "$code" "Lehrkraft: Zwischennote 7 abgelehnt"
code=$(put_json "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID/entry" '{"studentUid":"s:999999","grade":2}')
expect 400 "$code" "Lehrkraft: Zwischennote für kursfremden Schüler abgelehnt"
code=$(post_json "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID/recalculate" "{}")
expect 200 "$code" "Lehrkraft: Zwischennote neu berechnen"
expect_json "[.snapshot.entries[] | select(.studentUid == \"$STUDENT_KEY\") | .grade] == [2]" "Lehrkraft: Neuberechnung behält die eingetragene Note"
code=$(put_json "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID" '{"title":"CI Schulnachricht"}')
expect 200 "$code" "Lehrkraft: Zwischennote umbenennen"
code=$(req GET "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID/export" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Zwischennote als CSV"
grep -q "Zwischennote" "$BODY" || fail "CSV der Zwischennote ohne Spalte „Zwischennote“"
ok "Lehrkraft: CSV enthält die Zwischennote" 200

code=$(put_json "$APP_URL/api/v1/courses/$COURSE_ID/student-visibility" '{"studentVisibleParts":["arbeiten","teilnoten","notenvorschlag"]}')
expect 200 "$code" "Lehrkraft: Schüler-Sichtbarkeit ändern"
expect_json '.course.studentVisibleParts == ["arbeiten","teilnoten","notenvorschlag"]' "Lehrkraft: Sichtbarkeit gespeichert"
code=$(put_json "$APP_URL/api/v1/courses/$COURSE_ID/student-visibility" '{"studentVisibleParts":"alles"}')
expect 400 "$code" "Lehrkraft: ungültige Sichtbarkeit abgelehnt"

login_as "$STUDENT_USER" "$STUDENT_PASS" "$WORKDIR/student-snapshot.cookies"
code=$(req GET "$APP_URL/api/v1/meine-noten" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: eigene Noten mit Zwischennote"
expect_json "[.courses[] | select(.courseId == $COURSE_ID) | .snapshots[] | .grade] == [2]" "Schüler: sieht die freigegebene Zwischennote"
expect_json "[.courses[] | select(.courseId == $COURSE_ID) | .homework] == [[]]" "Schüler: Hausübungen ausgeblendet, wenn nicht freigegeben"
expect_json "[.courses[] | select(.courseId == $COURSE_ID) | .partAverages | type] == [\"object\"]" "Schüler: freigegebene Teilnoten"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/snapshots" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Zwischennoten der Lehrkraft verweigert (403)"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/export-xlsx" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Excel-Export verweigert (403)"

JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req DELETE "$APP_URL/api/v1/snapshots/$SNAPSHOT_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Zwischennote löschen"

# -------------------------------------------- Teamteaching (Migration 0024)
code=$(req POST "$OCS_USERS?format=json" -u "$ADMIN_USER:$ADMIN_PASS" -H "OCS-APIRequest: true" \
	--data-urlencode "userid=ci-colehrer" --data-urlencode "password=$LINK_PASS" --data-urlencode "groups[]=lehrer")
expect 200 "$code" "Admin: Co-Lehrkraft anlegen"
code=$(req GET "$APP_URL/api/v1/teachers" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Lehrkräfteliste"
expect_json '[.teachers[] | select(.uid == "ci-colehrer")] | length == 1' "Lehrkraft: Co-Lehrkraft in der Liste"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/teachers" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "coTeacherUids[]=ci-colehrer")
expect 200 "$code" "Lehrkraft: Co-Lehrkraft zuweisen"
expect_json '.course.coTeacherUids == ["ci-colehrer"]' "Lehrkraft: Co-Lehrkraft gespeichert"

login_as ci-colehrer "$LINK_PASS" "$WORKDIR/colehrer.cookies"
code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Co-Lehrkraft: Kursliste"
expect_json "[.courses[] | select(.id == $COURSE_ID)] | length == 1" "Co-Lehrkraft sieht den Unterricht"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Co-Lehrkraft: Noten des Unterrichts"
code=$(req PUT "$APP_URL/api/v1/courses/$COURSE_ID/teachers" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "coTeacherUids[]=ci-colehrer")
expect 403 "$code" "Co-Lehrkraft: Lehrkräfte zuweisen verweigert (403)"
code=$(req DELETE "$APP_URL/api/v1/courses/$COURSE_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Co-Lehrkraft: Unterricht löschen verweigert (403)"

# Notenschlüssel-Vorlagen gehören der Leitung; die Co-Lehrkraft muss sie beim Bearbeiten verwenden können.
COL_JAR="$JAR"
COL_TOKEN="$TOKEN"
JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(post_json "$APP_URL/api/v1/grading-scales" "{\"name\":\"CI Leitung\",\"maxPoints\":100,\"gradingScale\":$(point_scale 90 75 60 50)}")
expect 200 "$code" "Lehrkraft: Vorlage der Leitung speichern"
OWNER_SCALE_ID="$(jq -r '.template.id // empty' "$BODY")"
JAR="$COL_JAR"
TOKEN="$COL_TOKEN"
code=$(post_json "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/update" "{\"title\":\"CI Schularbeit\",\"maxPoints\":100,\"gradingScaleTemplate\":\"$OWNER_SCALE_ID\"}")
expect 200 "$code" "Co-Lehrkraft: Arbeit mit Vorlage der Leitung bearbeiten"
# Ebenso die eigenen Vorlagen der Co-Lehrkraft (galten früher als „Unbekannte Notenschlüssel-Vorlage“).
code=$(post_json "$APP_URL/api/v1/grading-scales" "{\"name\":\"CI Co\",\"maxPoints\":100,\"gradingScale\":$(point_scale 90 75 60 50)}")
expect 200 "$code" "Co-Lehrkraft: eigene Vorlage speichern"
CO_SCALE_ID="$(jq -r '.template.id // empty' "$BODY")"
code=$(post_json "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/update" "{\"title\":\"CI Schularbeit\",\"maxPoints\":100,\"gradingScaleTemplate\":\"$CO_SCALE_ID\"}")
expect 200 "$code" "Co-Lehrkraft: Arbeit mit eigener Vorlage bearbeiten"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/assessments" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Co-Lehrkraft: Vorlagen im Unterricht"
expect_json "[.gradingScaleTemplates[] | select(.id == \"$CO_SCALE_ID\" or .id == \"$OWNER_SCALE_ID\") | .isOwn] == [true, false]" "Co-Lehrkraft: eigene Vorlagen und die der Leitung"

# Rücklauf-Erinnerung (Migration 0030): Öffnet die Leitung die App zuerst, müssen Co-Lehrkraft
# und Schüler trotzdem erinnert werden.
NOTIFY_URL="$BASE_URL/ocs/v2.php/apps/notifications/api/v2/notifications?format=json"
RETURN_NOTES="[.ocs.data[] | select(.app == \"schoolmanager\" and .object_type == \"assessment\" and .object_id == \"$ASSESSMENT_ID\")] | length"
login_as "$STUDENT_USER" "$STUDENT_PASS" "$WORKDIR/student-return.cookies"
STU_JAR="$JAR"
STU_TOKEN="$TOKEN"
code=$(req DELETE "$NOTIFY_URL" -b "$JAR" -H "requesttoken: $TOKEN" -H "OCS-APIRequest: true")
expect 200 "$code" "Schüler: alte Benachrichtigungen löschen"
JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req POST "$APP_URL/api/v1/assessments/$ASSESSMENT_ID/return" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "studentUid=$STUDENT_KEY" \
	--data-urlencode "dueDate=$DUE_PAST")
expect 200 "$code" "Lehrkraft: Rücklauf-Frist neu setzen"
code=$(req GET "$APP_URL/" -b "$JAR")
expect 200 "$code" "Lehrkraft: App vor Co-Lehrkraft und Schüler öffnen"
code=$(req GET "$NOTIFY_URL" -b "$COL_JAR" -H "requesttoken: $COL_TOKEN" -H "OCS-APIRequest: true")
expect 200 "$code" "Co-Lehrkraft: Benachrichtigungen abrufen"
expect_json "$RETURN_NOTES == 1" "Co-Lehrkraft: Rücklauf-Erinnerung erhalten"
code=$(req GET "$APP_URL/" -b "$STU_JAR")
expect 200 "$code" "Schüler: App nach der Lehrkraft öffnen"
code=$(req GET "$NOTIFY_URL" -b "$STU_JAR" -H "requesttoken: $STU_TOKEN" -H "OCS-APIRequest: true")
expect 200 "$code" "Schüler: Benachrichtigungen abrufen"
expect_json "$RETURN_NOTES == 1" "Schüler: Rücklauf-Erinnerung trotz vorheriger Lehrkraft"

# ---------------------------------------- Abgabesperre erst ab der Rückgabe
new_round() {
	# new_round <titel> <maxPoints> -> setzt NEW_ROUND_ID
	code=$(req POST "$APP_URL/api/v1/rounds" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN" \
		--data-urlencode "courseId=$COURSE_ID" --data-urlencode "title=$1" \
		--data-urlencode "dueDate=$DUE_FUTURE" --data-urlencode "maxPoints=$2")
	expect 201 "$code" "Lehrkraft: $1 anlegen"
	NEW_ROUND_ID="$(jq -r '.round.id // empty' "$BODY")"
}
student_upload() {
	req POST "$APP_URL/api/v1/rounds/$1/upload" -b "$STU_JAR" -H "requesttoken: $STU_TOKEN" \
		-F "files[]=@$WORKDIR/abgabe.txt;type=text/plain"
}
JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"

new_round "CI HÜ Sperre" 2
code=$(post_json "$APP_URL/api/v1/rounds/$NEW_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\",\"grade\":1}")
expect 200 "$code" "Lehrkraft: HÜ vorab bewerten"
LOCK_SUB_ID="$(jq -r '.submission.submissionId // empty' "$BODY")"
code=$(student_upload "$NEW_ROUND_ID")
expect 200 "$code" "Schüler: Abgabe vor der Rückgabe weiter möglich"
expect_json '.submission.grade == null and .submission.gradedAt == null' "Schüler: Bewertung bleibt vor der Rückgabe verborgen"
LOCK_FILE_ID="$(jq -r '.submission.files[0].id // empty' "$BODY")"
code=$(post_json "$APP_URL/api/v1/submissions/$LOCK_SUB_ID/return" "{}")
expect 200 "$code" "Lehrkraft: HÜ zurückgeben"
code=$(student_upload "$NEW_ROUND_ID")
expect 403 "$code" "Schüler: Upload nach der Rückgabe gesperrt"
code=$(req DELETE "$APP_URL/api/v1/submission-files/$LOCK_FILE_ID" -b "$STU_JAR" -H "requesttoken: $STU_TOKEN")
expect 403 "$code" "Schüler: Löschen nach der Rückgabe gesperrt"
code=$(post_json "$APP_URL/api/v1/rounds/$NEW_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\",\"clear\":true}")
expect 200 "$code" "Lehrkraft: zurückgegebene Bewertung entfernen"
code=$(student_upload "$NEW_ROUND_ID")
expect 200 "$code" "Schüler: Abgabe nach entfernter Bewertung wieder möglich"
expect_json '.submission.returnedAt == null and ([.submission.events[] | select(.eventType == "returned")] | length == 0)' "Schüler: HÜ gilt nicht mehr als zurückgegeben"

new_round "CI HÜ nachreichen" 2
code=$(post_json "$APP_URL/api/v1/rounds/$NEW_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\",\"notDone\":true}")
expect 200 "$code" "Lehrkraft: „nicht gemacht“ eintragen"
code=$(post_json "$APP_URL/api/v1/submissions/$(jq -r '.submission.submissionId' "$BODY")/return" "{}")
expect 200 "$code" "Lehrkraft: „nicht gemacht“ zurückgeben"
code=$(req GET "$APP_URL/api/v1/rounds/$NEW_ROUND_ID" -b "$STU_JAR" -H "requesttoken: $STU_TOKEN")
expect 200 "$code" "Schüler: „nicht gemacht“ abrufen"
expect_json '.round.mySubmission.notDone == true' "Schüler: darf nachreichen"
code=$(student_upload "$NEW_ROUND_ID")
expect 200 "$code" "Schüler: nach „nicht gemacht“ nachreichen"
expect_json '.submission.returnedAt == null and .submission.notDone == false' "Schüler: Nachreichung wird neu bewertet"

# HÜ ohne Punkte: 0.0 === 0 ist in PHP falsch, das Häkchen verschwand nach dem Laden.
new_round "CI HÜ ohne Punkte" 0
code=$(post_json "$APP_URL/api/v1/rounds/$NEW_ROUND_ID/grade-student" "{\"studentUid\":\"$STUDENT_KEY\"}")
expect 200 "$code" "Lehrkraft: HÜ ohne Punkte abhaken"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach dem Abhaken"
expect_json ".students[0].cells[\"$NEW_ROUND_ID\"].status == \"checked\"" "Lehrkraft: Häkchen bleibt nach dem Laden"

# ------------------------------- Unterricht mit Abgabe löschen (purgeCourse)
# Rief eine nicht existierende Mapper-Methode auf -> Fatal Error nach den ersten
# gelöschten Dateien, sobald eine Runde eine Abgabe hatte.
JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req POST "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "className=$CLASS_NAME" \
	--data-urlencode "subject=Löschtest" \
	--data-urlencode "schoolYear=2026/27" \
	--data-urlencode "studentUids[]=ci-opfer")
expect 201 "$code" "Lehrkraft: Unterricht zum Löschen anlegen"
DEL_COURSE_ID="$(jq -r '.course.id // empty' "$BODY")"
code=$(req POST "$APP_URL/api/v1/rounds" -b "$JAR" -H "requesttoken: $TOKEN" \
	--data-urlencode "courseId=$DEL_COURSE_ID" \
	--data-urlencode "title=CI HÜ Löschtest" \
	--data-urlencode "dueDate=$DUE_FUTURE")
expect 201 "$code" "Lehrkraft: HÜ im Löschtest-Unterricht anlegen"
DEL_ROUND_ID="$(jq -r '.round.id // empty' "$BODY")"

login_as ci-opfer "$LINK_PASS" "$WORKDIR/opfer.cookies"
code=$(req POST "$APP_URL/api/v1/rounds/$DEL_ROUND_ID/upload" -b "$JAR" -H "requesttoken: $TOKEN" \
	-F "files[]=@$WORKDIR/abgabe.txt;type=text/plain")
expect 200 "$code" "Schüler: Abgabe im Löschtest-Unterricht"

JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req DELETE "$APP_URL/api/v1/courses/$DEL_COURSE_ID" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Unterricht mit Abgabe löschen"
code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Kursliste nach dem Löschen"
expect_json "[.courses[] | select(.id == $DEL_COURSE_ID)] | length == 0" "Gelöschter Unterricht ist weg"

# ----------------------------- Talk-Endpunkte & Schülerinfo (Migration 0028)
JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/talk-participants" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Talk-Teilnehmer abrufen"
expect_json '.talkRoomToken == null and (.participants | length >= 1)' "Lehrkraft: Talk-Teilnehmerliste enthält Schüler/Co-Lehrkraft"
code=$(put_json "$APP_URL/api/v1/courses/$COURSE_ID/talk-room" '{"talkRoomToken":"ci_talk_123"}')
expect 200 "$code" "Lehrkraft: Talk-Raum-Token speichern"
expect_json '.course.talkRoomToken == "ci_talk_123"' "Lehrkraft: Talk-Raum-Token am Kurs gespeichert"
code=$(put_json "$APP_URL/api/v1/courses/$COURSE_ID/talk-room" '{"talkRoomToken":"invalid token!"}')
expect 400 "$code" "Lehrkraft: ungültiges Talk-Raum-Token abgelehnt"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/student-info?studentUid=$STUDENT_KEY" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Schülerinfo abrufen"
expect_json ".student.studentUid == \"$STUDENT_KEY\" and .student.linked == true" "Lehrkraft: Schülerinfo enthält verknüpften Schüler"
# Endnote und Ø müssen mit der Noten-Auswertung übereinstimmen (früher immer null).
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/grade-evaluation" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Noten-Auswertung für Schülerinfo-Vergleich"
INFO_SEM="$(jq -r '.evaluation.suggestedSemester' "$BODY")"
INFO_AVG="$(jq -c --arg s "$STUDENT_KEY" '[.evaluation.students[] | select(.studentUid == $s) | .breakdown.calculatedAverage][0]' "$BODY")"
code=$(post_json "$APP_URL/api/v1/courses/$COURSE_ID/final-grades" "{\"studentUid\":\"$STUDENT_KEY\",\"semester\":$INFO_SEM,\"manualGrade\":2}")
expect 200 "$code" "Lehrkraft: Endnote für Schülerinfo speichern"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/student-info?studentUid=$STUDENT_KEY" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Schülerinfo nach Endnote"
expect_json ".student.finalGrade == 2 and .student.finalGradeSemester == $INFO_SEM" "Lehrkraft: Schülerinfo zeigt die Endnote"
expect_json ".student.weightedAverage == $INFO_AVG" "Lehrkraft: Schülerinfo-Ø entspricht der Noten-Auswertung"

login_as "$STUDENT_USER" "$STUDENT_PASS" "$WORKDIR/student-talk.cookies"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/talk-participants" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Talk-Teilnehmer verweigert (403)"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/student-info?studentUid=$STUDENT_KEY" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Schülerinfo verweigert (403)"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/student-contacts?studentUid=$STUDENT_KEY" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Kontaktdaten verweigert (403)"
code=$(req GET "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Schüler: Kursliste ohne talkRoomToken"
expect_json "[.courses[] | select(.id == $COURSE_ID) | has(\"talkRoomToken\")] == [false]" "Schüler sieht talkRoomToken nicht"

# ----------------------------- Kurs-E-Mails & WebUntis-ICS (Lehrkraft + 403-Schüler)
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/emails" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Kurs-E-Mails verweigert (403)"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/timetable" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: Stundenplan verweigert (403)"
code=$(req GET "$APP_URL/api/v1/teacher/webuntis-ics" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Schüler: WebUntis-ICS-Einstellung verweigert (403)"

JAR="$TEACHER_JAR"
TOKEN="$TEACHER_TOKEN"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/emails" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Kurs-E-Mails abrufen"
expect_json '.bgbbAdminEnabled == false and (.studentEmails | type == "array")' "Lehrkraft: Kurs-E-Mails-Format korrekt"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/timetable" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: Stundenplan unkonfiguriert abrufen"
expect_json '.configured == false and (.nextLessons | length == 0)' "Lehrkraft: Stundenplan ohne ICS liefert configured=false"
code=$(req GET "$APP_URL/api/v1/teacher/webuntis-ics" -b "$JAR" -H "requesttoken: $TOKEN")
expect 200 "$code" "Lehrkraft: WebUntis-ICS-Status abrufen"
expect_json '.configured == false' "Lehrkraft: WebUntis-ICS initial unkonfiguriert"

# ----------------------------- BGBB_Admin & WebUntis-Verknüpfung (Migration 0029)
code=$(put_json "$APP_URL/api/v1/courses/$COURSE_ID/untis-link" '{"untisSubject":" PH ","untisClasses":["cik"," "],"untisGroup":""}')
expect 200 "$code" "Lehrkraft: WebUntis-Verknüpfung speichern"
expect_json '.untisSubject == "PH" and .untisClasses == ["cik"] and .untisGroup == ""' "Lehrkraft: Verknüpfung bereinigt gespeichert"
code=$(put_json "$APP_URL/api/v1/courses/$COURSE_ID/untis-link" '{"untisSubject":"PH","untisClasses":"cik","untisGroup":""}')
expect 400 "$code" "Lehrkraft: ungültige Verknüpfung abgelehnt"
code=$(post_json "$APP_URL/api/v1/teacher/webuntis-ics" '{"icsUrl":"http://127.0.0.1/status.php"}')
expect 400 "$code" "Lehrkraft: Kalender-Adresse im internen Netz abgelehnt"
expect_json '.error | contains("internen Netz")' "Lehrkraft: Grund wird genannt"
code=$(req GET "$APP_URL/api/v1/settings/teacher-codes" -b "$JAR" -H "requesttoken: $TOKEN")
expect 403 "$code" "Lehrkraft: Lehrerkürzel verweigert (403)"
code=$(put_json "$APP_URL/api/v1/settings/teacher-codes" '{"codes":[]}')
expect 403 "$code" "Lehrkraft: Lehrerkürzel ändern verweigert (403)"

# Nur mit nachgebautem BGBB_Admin (mock-bgbb-admin.py, gestartet in ci.yml).
if [ -n "${CI_BGBB_URL:-}" ]; then
	code=$(req PUT "$OCS_USERS/$TEACHER_USER?format=json" -u "$ADMIN_USER:$ADMIN_PASS" -H "OCS-APIRequest: true" \
		--data-urlencode "key=email" --data-urlencode "value=ci-lehrkraft@example.com")
	expect 200 "$code" "Admin: E-Mail der Lehrkraft setzen"

	JAR="$ADMIN_JAR"
	TOKEN="$ADMIN_TOKEN"
	code=$(post_json "$APP_URL/api/v1/settings" "{\"bgbbAdminUrl\":\"$CI_BGBB_URL\",\"bgbbAdminApiKey\":\"ci-bgbb-key\"}")
	expect 200 "$code" "Admin: BGBB_Admin einrichten"
	code=$(post_json "$APP_URL/api/v1/settings/test-bgbb-admin" '{}')
	expect 200 "$code" "Admin: BGBB_Admin-Verbindung testen"
	expect_json '.hasContactsPermission == true' "Admin: Kontakt-Berechtigung wird erkannt"
	code=$(req GET "$APP_URL/api/v1/settings/teacher-codes" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Admin: Lehrerkürzel abrufen"
	expect_json "[.teachers[] | select(.uid == \"$TEACHER_USER\") | [.code, .suggestion]] == [[\"\", \"MUST\"]]" "Admin: Kürzel wird nur vorgeschlagen"
	code=$(put_json "$APP_URL/api/v1/settings/teacher-codes" "{\"codes\":[{\"uid\":\"$TEACHER_USER\",\"code\":\"MUST\"},{\"uid\":\"$ADMIN_USER\",\"code\":\"must\"}]}")
	expect 400 "$code" "Admin: doppeltes Kürzel abgelehnt"
	code=$(put_json "$APP_URL/api/v1/settings/teacher-codes" "{\"codes\":[{\"uid\":\"$TEACHER_USER\",\"code\":\"MUST\"}]}")
	expect 200 "$code" "Admin: Lehrerkürzel speichern"

	JAR="$TEACHER_JAR"
	TOKEN="$TEACHER_TOKEN"
	code=$(req GET "$APP_URL/api/v1/teacher/untis-lessons" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Unterrichte aus WebUntis"
	expect_json ".lessons[0].subjectName == \"Physik\" and .lessons[0].studentUids == [\"$STUDENT_KEY\"] and .lessons[0].unknownStudentCount == 2" "Lehrkraft: Schüler des Unterrichts zugeordnet"
	expect_json '[.lessons[] | [.subject, .studentsKnown]] == [["PH", true], ["INF", false]]' "Lehrkraft: ausgeblendete und beendete Unterrichte fehlen"

	code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/emails?includeParents=1" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Eltern-E-Mails abrufen"
	expect_json '.bgbbAdminError == null and [.parentEmails[].email] == ["mutter@example.com"]' "Lehrkraft: Eltern-E-Mails kommen aus BGBB_Admin"
	code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/student-contacts?studentUid=$STUDENT_KEY" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Kontaktdaten eines Schülers"
	expect_json '.error == null and .imported and (.contacts | length == 1) and (keys == ["contacts", "enabled", "error", "imported"])' "Kontaktdaten ohne Religion und Geburtsdatum"

	# Nicht importierter Schüler mit der Adresse eines anderen: darf keine fremden Kontakte liefern.
	create_user ci-nurkonto "$STUDENT_MAIL"
	code=$(req POST "$APP_URL/api/v1/courses" -b "$JAR" -H "requesttoken: $TOKEN" \
		--data-urlencode "className=$CLASS_NAME" --data-urlencode "subject=Kontakttest" \
		--data-urlencode "schoolYear=2026/27" --data-urlencode "studentUids[]=ci-nurkonto")
	expect 201 "$code" "Lehrkraft: Unterricht mit nicht importiertem Schüler"
	CONTACT_COURSE_ID="$(jq -r '.course.id // empty' "$BODY")"
	code=$(req GET "$APP_URL/api/v1/courses/$CONTACT_COURSE_ID/student-contacts?studentUid=ci-nurkonto" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Kontaktdaten ohne Import"
	expect_json '.enabled and .imported == false and .contacts == []' "Keine fremden Kontakte über die Konto-Adresse"
	code=$(req GET "$APP_URL/api/v1/courses/$CONTACT_COURSE_ID/emails?includeParents=1" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Eltern-E-Mails ohne Import"
	expect_json '.bgbbAdminError == null and .parentEmails == [] and (.missingParentEmails | length == 1)' "Keine fremden Eltern-E-Mails über die Konto-Adresse"
	code=$(req DELETE "$APP_URL/api/v1/courses/$CONTACT_COURSE_ID" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Kontakttest-Unterricht löschen"

	grep -q "contacts .*($TEACHER_USER)" "$CI_BGBB_LOG" && grep -q "parent-emails .*($TEACHER_USER)" "$CI_BGBB_LOG" \
		|| fail "BGBB_Admin erfährt die abrufende Lehrkraft nicht"
	ok "BGBB_Admin erfährt die abrufende Lehrkraft" 200

	# Der Kalender liegt hier auf dem CI-Rechner: lokale Adressen dafür ausnahmsweise erlauben.
	$CI_OCC config:system:set allow_local_remote_servers --value=true --type=boolean
	code=$(post_json "$APP_URL/api/v1/teacher/webuntis-ics" "{\"icsUrl\":\"$CI_BGBB_URL/cal.ics\"}")
	expect 200 "$code" "Lehrkraft: WebUntis-Kalender speichern"
	expect_json '.eventCount == 4 and .examCount == 1' "Lehrkraft: Termine und Test erkannt"
	code=$(req GET "$APP_URL/api/v1/teacher/webuntis-ics" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: WebUntis-ICS-Status nach dem Speichern"
	expect_json '. == {"configured": true}' "Lehrkraft: geheimer Kalender-Link wird nicht ausgegeben"
	code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/timetable" -b "$JAR" -H "requesttoken: $TOKEN")
	expect 200 "$code" "Lehrkraft: Stundenplan des Unterrichts"
	expect_json '[.nextLessons[].summary] == ["PH cik"]' "Stundenplan zeigt nur das verknüpfte Fach"
	$CI_OCC config:system:delete allow_local_remote_servers
fi

# ----------------------------- DSGVO: Auskunft + endgültiges Löschen (Admin)
code=$(req GET "$APP_URL/api/v1/students" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN")
expect 200 "$code" "Admin: Schülerliste für DSGVO-Tests"
MAIN_STUDENT_ID="$(jq -r ".students[] | select(.email == \"$STUDENT_MAIL\") | .id" "$BODY")"
[ -n "$MAIN_STUDENT_ID" ] || fail "Schüler-ID für $STUDENT_MAIL nicht gefunden"

code=$(req GET "$APP_URL/api/v1/students/$MAIN_STUDENT_ID/export" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN")
expect 403 "$code" "Lehrkraft: DSGVO-Export verweigert (403)"
code=$(req GET "$APP_URL/api/v1/students/$MAIN_STUDENT_ID/export" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN")
expect 200 "$code" "Admin: DSGVO-Auskunft exportieren"
expect_json '(.homeworkSubmissions | length >= 1) and (.assessmentResults | length >= 1)' "Admin: Auskunft enthält Abgaben und Noten"

# Endgültig löschen: Schüler mit Abgabe-Dateien (gleicher Absturzpfad wie oben).
code=$(req DELETE "$APP_URL/api/v1/students/$MAIN_STUDENT_ID/purge" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN")
expect 403 "$code" "Lehrkraft: Schüler endgültig löschen verweigert (403)"
code=$(req DELETE "$APP_URL/api/v1/students/$MAIN_STUDENT_ID/purge" -b "$ADMIN_JAR" -H "requesttoken: $ADMIN_TOKEN")
expect 200 "$code" "Admin: Schüler mit Abgaben endgültig löschen"
expect_json '.deletedFiles >= 1' "Admin: Abgabe-Dateien wurden mitgelöscht"
code=$(req GET "$APP_URL/api/v1/courses/$COURSE_ID/rounds/matrix" -b "$TEACHER_JAR" -H "requesttoken: $TEACHER_TOKEN")
expect 200 "$code" "Lehrkraft: HÜ-Tabelle nach dem Löschen des Schülers"
expect_json '.students | length == 0' "Gelöschter Schüler ist nicht mehr im Unterricht"

echo "======================================================"
echo " Alle $PASSED Prüfungen bestanden."
echo "======================================================"

#!/usr/bin/env python3
"""Nachgebaute Bot-API von BGBB_Admin und ein WebUntis-Kalender für die Smoke-Tests (nur erfundene Daten).

Aufruf: mock-bgbb-admin.py <port> <schüler-e-mail> <logdatei>
Die Antworten entsprechen server/routes/botApi.ts in BGBB_Admin (Stand main 2143302).
Ausnahme: parent-emails gibt es dort noch nicht; der Nachbau zeigt nur das Format, das die App erwartet.
"""
import datetime
import json
import sys
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT, STUDENT_EMAIL, LOG = int(sys.argv[1]), sys.argv[2], sys.argv[3]
KEY = 'ci-bgbb-key'
SCHKZ = 'CI-4711'  # wie im CSV-Import der Smoke-Tests


def calendar():
    lines = ['BEGIN:VCALENDAR']
    start = datetime.date.today() + datetime.timedelta(days=1)
    for offset, title in enumerate(['M cik', 'PH cik', 'M 4z', 'Physiktest cik']):
        day = (start + datetime.timedelta(days=offset)).strftime('%Y%m%d')
        lines += ['BEGIN:VEVENT', f'DTSTART:{day}T070000Z', f'DTEND:{day}T075000Z', f'SUMMARY:{title}', 'END:VEVENT']
    return '\r\n'.join(lines + ['END:VCALENDAR', ''])


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, status, body, ctype='application/json'):
        data = (body if isinstance(body, str) else json.dumps(body)).encode()
        self.send_response(status)
        self.send_header('Content-Type', ctype)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def authorized(self):
        if self.headers.get('Authorization') == f'Bearer {KEY}':
            return True
        self.reply(403, {'error': 'Ungültiger oder abgelaufener API-Key.'})
        return False

    def log_actor(self):
        with open(LOG, 'a', encoding='utf-8') as f:
            f.write(f"{self.path} {urllib.parse.unquote(self.headers.get('x-bot-user', ''))}\n")

    def do_GET(self):
        url = urllib.parse.urlparse(self.path)
        if url.path == '/cal.ics':
            return self.reply(200, calendar(), 'text/calendar')
        if not self.authorized():
            return
        if url.path == '/api/v1/bot/fields':
            return self.reply(200, {'has_contacts_permission': True, 'student_fields': []})
        if url.path == '/api/v1/bot/teachers':
            return self.reply(200, {'count': 1, 'teachers': [{'kuerzel': 'MUST', 'name': 'Max Muster', 'email': 'ci-lehrkraft@example.com'}]})
        if url.path == '/api/v1/bot/untis/lessons':
            query = urllib.parse.parse_qs(url.query)
            if query.get('teacher') != ['MUST'] or query.get('include_students') != ['true']:
                return self.reply(404, {'error': 'Lehrerkürzel nicht gefunden.'})
            base = {'ausgeblendet': False, 'klassen': ['cik'], 'gruppe': '', 'weitere_lehrkraefte': [], 'von': '2026-09-01',
                    'bis': '2099-07-01', 'schueler_quelle': 'klasse', 'schueler': [], 'nicht_zugeordnet': 0}
            students = [{'id': i, 'schkz': k, 'familienname': 'Test', 'vorname': 'Kind', 'klasse': 'cik'}
                        for i, k in enumerate([SCHKZ, 'CI2'], 7)]
            return self.reply(200, {
                'schuljahr': '2026/27', 'stand': {'unterricht': None, 'gruppen': None},
                'lehrkraft': {'kuerzel': 'MUST', 'name': 'Max Muster', 'email': 'ci-lehrkraft@example.com'},
                'count': 4, 'unterrichte': [
                    {**base, 'fach': 'PH', 'fachname': 'Physik', 'schueler': students, 'nicht_zugeordnet': 1},
                    {**base, 'fach': 'INF', 'fachname': 'Informatik', 'gruppe': 'cik_INF1', 'schueler_quelle': None},
                    {**base, 'fach': 'SPR', 'fachname': 'Sprechstunde', 'ausgeblendet': True},
                    {**base, 'fach': 'CH', 'fachname': 'Chemie', 'bis': '2026-09-30'},
                ]})
        if url.path == '/api/v1/bot/query':
            return self.reply(200, {'results': [{'id': 7, 'schkz': SCHKZ, 'email': STUDENT_EMAIL, 'religion': 'rk', 'geb_datum': '2010-01-01'}]})
        if url.path == '/api/v1/bot/students/7/contacts':
            self.log_actor()
            return self.reply(200, {'contacts': [{
                'adressart': 'Mutter', 'name': 'Eva Test', 'adresse': 'Testweg 1', 'emails': ['mutter@example.com'],
                'telefon': ['0000'], 'erziehungsberechtigt': '1', 'schueler_wohnt_hier': '1', 'hauptwohnsitz': '1',
            }]})
        return self.reply(404, {'error': 'Nicht gefunden'})

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers.get('Content-Length', 0))) or '{}')
        if not self.authorized():
            return
        if self.path != '/api/v1/bot/parent-emails':
            return self.reply(404, {'error': 'Nicht gefunden'})
        self.log_actor()
        students = []
        for s in body.get('students', []):
            hit = s.get('schkz') == SCHKZ or s.get('email', '').lower() == STUDENT_EMAIL.lower()
            students.append({'schkz': SCHKZ if hit else None, 'gefunden': hit, 'eigenberechtigt': False,
                             'emails': ['mutter@example.com'] if hit else []})
        return self.reply(200, {'count': len(students), 'students': students})


ThreadingHTTPServer(('0.0.0.0', PORT), Handler).serve_forever()

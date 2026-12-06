"""API real PHP + MySQL em banco descartável e independente. Dados sintéticos."""
import argparse
import base64
import datetime as dt
import http.cookiejar
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default=str(ROOT / '.tools/php/php.exe'))
PHP = Path(parser.parse_args().php).resolve()
PHP_CMD = [str(PHP), '-d', f'extension_dir={PHP.parent / "ext"}', '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring', '-d', 'extension=sodium', '-d', 'extension=openssl', '-d', 'extension=fileinfo', '-d', 'extension=gd', '-d', 'display_errors=0']
TODAY = dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date()
def day(delta=0): return (TODAY + dt.timedelta(days=delta)).isoformat()
PASSWORD = 'ContaSintetica!2026'


class Client:
    def __init__(self, origin):
        self.origin = origin
        self.csrf = ''
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.request('auth/session')

    def request(self, route, body=None, query=None, headers=None, raw=None):
        params = {'r': route, **(query or {})}
        extra = {'Origin': self.origin, 'X-CSRF-Token': self.csrf}
        if body is not None: extra['Content-Type'] = 'application/json'
        extra.update(headers or {})
        req = urllib.request.Request(self.origin + '/api/clinic.php?' + urllib.parse.urlencode(params), data=raw if raw is not None else (json.dumps(body).encode() if body is not None else None), headers=extra)
        try: response = self.opener.open(req, timeout=30)
        except urllib.error.HTTPError as error: response = error
        with response:
            content = response.read()
            if 'application/json' in response.headers.get('Content-Type', ''):
                data = json.loads(content)
                if data.get('ok') and isinstance(data.get('data'), dict) and data['data'].get('csrf'): self.csrf = data['data']['csrf']
                return response.status, data
            return response.status, content

    def ok(self, route, body=None, query=None):
        code, result = self.request(route, body, query)
        if code != 200: raise AssertionError((route, code, result))
        return result['data']


class ClinicAPI(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = ROOT / 'qa/test-runtime'; tmp.mkdir(parents=True, exist_ok=True)
        cls.fixture = Path(tempfile.mkdtemp(prefix='clinic-', dir=tmp))
        for name in ['config', 'public_html/api']: (cls.fixture / name).mkdir(parents=True)
        shutil.copy2(ROOT / 'public_html/api/clinic.php', cls.fixture / 'public_html/api/clinic.php')
        shutil.copytree(ROOT / 'server', cls.fixture / 'server')
        shutil.copytree(ROOT / 'migrations', cls.fixture / 'migrations')
        (cls.fixture / 'scripts').mkdir(); shutil.copy2(ROOT / 'scripts/migrate.php', cls.fixture / 'scripts/migrate.php')
        with socket.socket() as sock: sock.bind(('127.0.0.1', 0)); cls.port = sock.getsockname()[1]
        cls.db_name = 'vortexis_v2_test_' + uuid.uuid4().hex[:10]
        cls.helper('init', str(cls.fixture), str(cls.port))
        subprocess.run(PHP_CMD + [str(cls.fixture / 'scripts/migrate.php')], check=True, capture_output=True)
        cls.helper('admin')
        cls.log = (cls.fixture / 'php.log').open('wb')
        cls.process = subprocess.Popen(PHP_CMD + ['-d', 'upload_max_filesize=10M', '-d', 'post_max_size=12M', '-S', f'127.0.0.1:{cls.port}', '-t', str(cls.fixture / 'public_html')], stdout=cls.log, stderr=cls.log, creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
        cls.origin = f'http://127.0.0.1:{cls.port}'
        for _ in range(80):
            try:
                with socket.create_connection(('127.0.0.1', cls.port), timeout=.2): break
            except OSError: time.sleep(.05)
        cls.a = Client(cls.origin); cls.a.ok('auth/register', {'name': 'Terapeuta A fictício', 'workspace': 'Conta A de teste', 'email': 'a@example.test', 'password': PASSWORD}); cls.me = cls.a.ok('auth/me')
        cls.b = Client(cls.origin); cls.b.ok('auth/register', {'name': 'Terapeuta B fictício', 'workspace': 'Conta B de teste', 'email': 'b@example.test', 'password': PASSWORD}); cls.bme = cls.b.ok('auth/me')
        cls.a.ok('settings/members', {'name': 'Assistente fictício', 'email': 'assistant@example.test', 'password': PASSWORD, 'role': 'assistant', 'professional_ids': [cls.me['id']]})
        cls.assistant = Client(cls.origin); cls.assistant.ok('auth/login', {'email': 'assistant@example.test', 'password': PASSWORD})
        cls.assistant.ok('auth/password', {'current_password': PASSWORD, 'password': PASSWORD + 'Novo'})
        cls.admin = Client(cls.origin); cls.admin.ok('auth/login', {'email': 'admin@example.test', 'password': 'AdministradorTeste!2026'})
        cls.counter = 0

    @classmethod
    def helper(cls, command, *args):
        result = subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/fixture.php'), command, cls.db_name, *args], check=True, capture_output=True, text=True, encoding='utf-8')
        return result.stdout

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate(); cls.process.wait(timeout=10); cls.log.close()
        # Preserva banco e fixture sintéticos para diagnóstico; nunca remove banco existente.
        (ROOT / 'qa/clinic-test-result.json').write_text(json.dumps({'database': cls.db_name, 'fixture': str(cls.fixture), 'origin': cls.origin}, indent=2))

    def setUp(self):
        self.helper('clear-limits')
        ClinicAPI.counter += 1
        self.patient = self.a.ok('patients', {'name': f'Paciente sintético {self.counter}', 'start_date': day(-90), 'birth_date': '1990-04-12', 'phone': '(11) 99999-0000', 'email': 'patient@example.test', 'emergency_contact': 'Contato fictício', 'modality': 'online', 'session_price_cents': 15000, 'frequency': 'Semanal', 'status': 'active', 'administrative_notes': 'Dados exclusivamente de teste.'})['id']
        self.slot_date = day(20 + self.counter * 8)

    def appointment(self, **extra):
        return self.a.ok('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T09:00', 'duration_minutes': 50, 'modality': 'online', 'create_invoice': False, **extra})['ids'][0]

    def invoice(self, amount=15000, **extra):
        return self.a.ok('finance/invoices', {'patient_id': self.patient, 'description': 'Sessão sintética', 'amount_cents': amount, 'discount_cents': 0, 'due_date': day(-1), **extra})['id']

    def payment(self, amount=5000, invoice_id=None, **extra):
        return self.a.ok('finance/payments', {'patient_id': self.patient, 'amount_cents': amount, 'method': 'pix', 'paid_date': day(), 'invoice_id': invoice_id, 'idempotency_key': str(uuid.uuid4()), **extra})['id']

    def completed(self):
        appointment = self.appointment(start_local=day(-self.counter) + 'T09:00')
        self.a.ok(f'appointments/{appointment}/status', {'version': 1, 'status': 'completed', 'reason': 'Comparecimento fictício registrado'})
        return appointment

    def record(self, kind='clinical', final=False):
        appointment = self.completed()
        content = {'evolution': 'sigiloso-test evolução fictícia', 'objectives': 'Somente testes'} if kind == 'clinical' else {'notes': 'sigiloso-test anotação restrita fictícia'}
        result = self.a.ok('records', {'kind': kind, 'appointment_id': appointment, 'content': content, 'finalize': final})
        return result['id'], appointment, content

    def test_01_unauthenticated_access(self):
        client = Client(self.origin)
        for route in ['patients', 'dashboard', 'finance', 'reports', 'settings', 'platform']:
            self.assertEqual(client.request(route)[0], 401)

    def test_02_tenant_isolation_and_search(self):
        self.assertEqual(self.b.request(f'patients/{self.patient}')[0], 404)
        self.assertFalse(self.b.ok('search', query={'q': f'Paciente sintético {self.counter}'})['items'])
        self.assertEqual(self.b.request('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T09:00'})[0], 404)

    def test_03_assistant_cannot_access_clinical(self):
        record, _, _ = self.record()
        for route in ['records', f'records/{record}', f'records/{record}/export']:
            self.assertEqual(self.assistant.request(route, query={'patient_id': self.patient, 'kind': 'clinical'})[0], 403)
        self.assertEqual(self.assistant.request('reports')[0], 403)
        self.assertEqual(self.assistant.request('settings/members', {})[0], 403)

    def test_04_platform_admin_has_no_patient_access(self):
        self.assertGreaterEqual(self.admin.ok('platform')['metrics']['accounts'], 2)
        for route in ['patients', f'patients/{self.patient}', 'finance', 'records', 'dashboard']:
            self.assertEqual(self.admin.request(route)[0], 403)

    def test_05_csrf_and_origin(self):
        self.assertEqual(self.a.request('patients', {}, headers={'X-CSRF-Token': 'bad'})[0], 403)
        self.assertEqual(self.a.request('patients', {}, headers={'Origin': 'https://foreign.example.test'})[0], 403)

    def test_06_patient_version_conflict(self):
        data = self.a.ok(f'patients/{self.patient}')['patient']; data['name'] = 'Nome atualizado fictício'
        self.a.ok(f'patients/{self.patient}', data)
        self.assertEqual(self.a.request(f'patients/{self.patient}', data)[0], 409)
        self.assertEqual(self.a.ok(f'patients/{self.patient}')['patient']['name'], 'Nome atualizado fictício')

    def test_07_schedule_conflict_and_adjacent_slot(self):
        self.appointment()
        code, data = self.a.request('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T09:30', 'duration_minutes': 30})
        self.assertEqual((code, data['error']['code']), (409, 'schedule_conflict'))
        self.appointment(start_local=self.slot_date + 'T09:50', duration_minutes=30)

    def test_08_block_prevents_appointment(self):
        self.a.ok('appointments', {'kind': 'block', 'professional_id': self.me['id'], 'start_local': self.slot_date + 'T10:00', 'duration_minutes': 60})
        self.assertEqual(self.a.request('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T10:15', 'duration_minutes': 50})[0], 409)

    def test_09_recurring_atomicity(self):
        second = (dt.date.fromisoformat(self.slot_date) + dt.timedelta(days=7)).isoformat()
        self.appointment(start_local=second + 'T09:00')
        self.assertEqual(self.a.request('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T09:00', 'recurrence_count': 3, 'recurrence_weeks': 1})[0], 409)
        items = self.a.ok('appointments', query={'patient_id': self.patient, 'from': self.slot_date, 'to': second})['items']
        self.assertEqual(len(items), 1)

    def test_10_reschedule_preserves_history_and_invoice(self):
        appointment = self.appointment(create_invoice=True)
        moved = self.a.ok(f'appointments/{appointment}/reschedule', {'version': 1, 'start_local': self.slot_date + 'T11:00', 'duration_minutes': 50, 'reason': 'Mudança fictícia de horário'})['id']
        old = self.a.ok(f'appointments/{appointment}')
        self.assertEqual(old['appointment']['status'], 'rescheduled'); self.assertEqual(len(old['events']), 2)
        self.assertEqual(self.a.ok('finance', query={'patient_id': self.patient})['invoices'][0]['appointment_id'], moved)
        self.assertEqual(self.a.ok(f'appointments/{moved}')['appointment']['previous_id'], appointment)

    def test_11_cancellation_preserves_finance(self):
        appointment = self.appointment(create_invoice=True)
        self.a.ok(f'appointments/{appointment}/status', {'version': 1, 'status': 'canceled', 'reason': 'Cancelamento fictício'})
        self.assertEqual(self.a.ok(f'appointments/{appointment}')['appointment']['status'], 'canceled')
        self.assertEqual(len(self.a.ok('finance', query={'patient_id': self.patient})['invoices']), 1)

    def test_12_completed_is_not_received(self):
        self.completed()
        data = self.a.ok('finance', query={'patient_id': self.patient})
        self.assertEqual(data['summary']['received_cents'], 0)

    def test_13_partial_payment_and_overpayment(self):
        invoice = self.invoice(); self.payment(5000, invoice)
        item = self.a.ok('finance', query={'patient_id': self.patient})['invoices'][0]
        self.assertEqual((item['paid_cents'], item['balance_cents'], item['financial_status']), (5000, 10000, 'overdue'))
        code, _ = self.a.request('finance/payments', {'patient_id': self.patient, 'invoice_id': invoice, 'amount_cents': 10001, 'paid_date': day(), 'method': 'pix', 'idempotency_key': str(uuid.uuid4())})
        self.assertEqual(code, 409); self.assertEqual(len(self.a.ok('finance', query={'patient_id': self.patient})['payments']), 1)

    def test_14_advance_credit_does_not_double_count(self):
        pay = self.payment(20000); invoice = self.invoice()
        self.a.ok('finance/allocate', {'payment_id': pay, 'invoice_id': invoice, 'amount_cents': 15000})
        data = self.a.ok('finance', query={'patient_id': self.patient})
        self.assertEqual((data['summary']['received_cents'], data['summary']['credit_cents'], data['summary']['pending_cents']), (20000, 5000, 0))

    def test_15_payment_idempotency_and_payload_binding(self):
        payload = {'patient_id': self.patient, 'amount_cents': 5000, 'method': 'pix', 'paid_date': day(), 'idempotency_key': str(uuid.uuid4())}
        first = self.a.ok('finance/payments', payload); second = self.a.ok('finance/payments', payload)
        self.assertEqual(first['id'], second['id']); self.assertTrue(second['replayed'])
        payload['amount_cents'] = 6000; self.assertEqual(self.a.request('finance/payments', payload)[0], 409)

    def test_16_discounts_packages_and_capacity(self):
        package = self.a.ok('finance/packages', {'patient_id': self.patient, 'description': 'Pacote sintético', 'total_sessions': 2, 'amount_cents': 30000, 'discount_cents': 1000, 'due_date': day()})
        self.appointment(package_id=package['package_id'], recurrence_count=2)
        self.assertEqual(self.a.request('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T15:00', 'package_id': package['package_id']})[0], 409)
        item = self.a.ok('finance', query={'patient_id': self.patient})['invoices'][0]
        self.assertEqual(item['balance_cents'], 29000)

    def test_17_reversal_restores_balance(self):
        invoice = self.invoice(); pay = self.payment(5000, invoice)
        self.assertEqual(self.assistant.request(f'finance/payments/{pay}/reverse', {'reason': 'Correção fictícia de recebimento'})[0], 403)
        self.a.ok(f'finance/payments/{pay}/reverse', {'reason': 'Correção fictícia de recebimento'})
        data = self.a.ok('finance', query={'patient_id': self.patient}); self.assertEqual(data['summary']['received_cents'], 0); self.assertEqual(data['invoices'][0]['balance_cents'], 15000)

    def test_18_versions_finalization_and_addenda(self):
        record, appointment, content = self.record()
        content['evolution'] += ' versão dois'
        self.a.ok(f'records/{record}', {'kind': 'clinical', 'version': 1, 'content': content})
        self.assertEqual(self.a.request(f'records/{record}', {'kind': 'clinical', 'version': 1, 'content': content})[0], 409)
        self.a.ok(f'records/{record}', {'kind': 'clinical', 'version': 2, 'content': content, 'finalize': True})
        self.assertEqual(self.a.request(f'records/{record}', {'kind': 'clinical', 'version': 3, 'content': content})[0], 409)
        self.a.ok(f'records/{record}/addenda', {'kind': 'clinical', 'text': 'Adendo fictício preservando o original.'})
        data = self.a.ok(f'records/{record}', query={'kind': 'clinical'})
        self.assertEqual(len(data['versions']), 3); self.assertEqual(len(data['addenda']), 1); self.assertEqual(data['record']['version'], 3)
        self.assertEqual(self.b.request(f'records/{record}', query={'kind': 'clinical'})[0], 404)

    def test_19_restricted_is_separate_and_encrypted(self):
        record, appointment, _ = self.record('restricted', True)
        self.assertEqual(self.a.ok('records', query={'patient_id': self.patient, 'kind': 'clinical'})['items'], [])
        self.assertEqual(len(self.a.ok('records', query={'patient_id': self.patient, 'kind': 'restricted'})['items']), 1)
        result = json.loads(self.helper('inspect')); self.assertTrue(result['encrypted']); self.assertGreater(result['audit'], 0)

    def test_20_reports_csv_pdf_and_no_clinical_content(self):
        self.record(final=True); self.payment(12000)
        self.a.ok('auth/reauth', {'password': PASSWORD})
        for format in ['csv', 'pdf']:
            code, data = self.a.request('reports/export', query={'format': format, 'type': 'finance', 'from': day(-30), 'to': day()})
            self.assertEqual(code, 200)
            self.assertNotIn(b'sigiloso-test', data)
            self.assertTrue(data.startswith(b'%PDF') if format == 'pdf' else data.startswith(b'\xef\xbb\xbf'))
            (ROOT / f'qa/therapist-report-test.{format}').write_bytes(data)

    def test_21_controlled_clinical_export(self):
        record, _, _ = self.record(final=True)
        self.helper('expire-auth')
        self.assertEqual(self.a.request(f'records/{record}/export', query={'kind': 'clinical', 'purpose': 'continuidade'})[0], 428)
        self.a.ok('auth/reauth', {'password': PASSWORD})
        self.assertEqual(self.a.request(f'records/{record}/export', query={'kind': 'clinical'})[0], 422)
        code, data = self.a.request(f'records/{record}/export', query={'kind': 'clinical', 'purpose': 'continuidade'})
        self.assertEqual(code, 200); self.assertTrue(data.startswith(b'%PDF'))

    def test_22_document_upload_access_and_download(self):
        boundary = 'vc-test-' + uuid.uuid4().hex
        png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2H0sAAAAASUVORK5CYII=')
        parts = []
        for key, value in {'patient_id': str(self.patient), 'title': 'Documento sintético', 'visibility': 'clinical'}.items(): parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
        parts += [f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="teste.png"\r\nContent-Type: image/png\r\n\r\n'.encode(), png, f'\r\n--{boundary}--\r\n'.encode()]
        code, data = self.a.request('documents', raw=b''.join(parts), headers={'Content-Type': 'multipart/form-data; boundary=' + boundary})
        self.assertEqual(code, 200); doc = data['data']['id']
        self.assertEqual(self.assistant.ok('documents', query={'patient_id': self.patient})['items'], [])
        self.assertEqual(self.assistant.request(f'documents/{doc}/download', query={'purpose': 'administrativo'})[0], 403)
        self.assertEqual(self.b.request(f'documents/{doc}/download', query={'purpose': 'continuidade'})[0], 404)
        self.a.ok('auth/reauth', {'password': PASSWORD})
        code, content = self.a.request(f'documents/{doc}/download', query={'purpose': 'continuidade'})
        self.assertEqual((code, content), (200, png))

    def test_23_assistant_administrative_workflow(self):
        result = self.assistant.ok(f'patients/{self.patient}'); self.assertEqual(result['patient']['id'], self.patient)
        self.assistant.ok('appointments', {'patient_id': self.patient, 'start_local': self.slot_date + 'T14:00', 'duration_minutes': 50})
        self.assistant.ok('finance/payments', {'patient_id': self.patient, 'amount_cents': 100, 'method': 'dinheiro', 'paid_date': day(), 'idempotency_key': str(uuid.uuid4())})

    def test_24_database_foreign_keys(self):
        self.assertEqual(self.helper('foreign-key'), 'cross-tenant-fk-blocked')

    def test_25_login_rate_limit(self):
        client = Client(self.origin)
        for _ in range(8): self.assertEqual(client.request('auth/login', {'email': 'nonexistent@example.test', 'password': 'incorrect'})[0], 401)
        self.assertEqual(client.request('auth/login', {'email': 'nonexistent@example.test', 'password': 'incorrect'})[0], 429)

    def test_26_invalid_dates_and_future_receipts(self):
        self.assertEqual(self.a.request('appointments', {'patient_id': self.patient, 'start_local': '2026-02-31T09:00'})[0], 422)
        self.assertEqual(self.a.request('finance/payments', {'patient_id': self.patient, 'amount_cents': 100, 'method': 'pix', 'paid_date': day(1), 'idempotency_key': str(uuid.uuid4())})[0], 422)

    def test_27_scoped_dashboard(self):
        self.completed(); result = self.a.ok('dashboard')
        self.assertGreater(result['metrics']['active_patients'], 0)
        self.assertEqual(self.b.ok('dashboard')['metrics']['active_patients'], 0)
        self.assertNotIn('encrypted_payload', json.dumps(result))

    def test_28_logout_revokes_session(self):
        client = Client(self.origin); client.ok('auth/login', {'email': 'a@example.test', 'password': PASSWORD}); client.ok('auth/logout', {})
        self.assertEqual(client.request('patients')[0], 401)

    def test_29_same_tenant_professionals_are_isolated(self):
        self.a.ok('settings/members', {'name': 'Terapeuta C sintético', 'email': 'c@example.test', 'password': PASSWORD, 'role': 'therapist', 'professional_ids': []})
        client = Client(self.origin); client.ok('auth/login', {'email': 'c@example.test', 'password': PASSWORD})
        self.assertEqual(client.request('patients')[0], 428)
        client.ok('auth/password', {'current_password': PASSWORD, 'password': PASSWORD + 'Novo'})
        self.assertEqual(client.ok('patients')['items'], [])
        self.assertEqual(client.request(f'patients/{self.patient}')[0], 404)
        other = client.ok('patients', {'name': 'Paciente exclusivo C', 'start_date': day(), 'modality': 'online', 'status': 'active', 'session_price_cents': 100})['id']
        self.assertEqual(self.a.request(f'patients/{other}')[0], 404)
        self.assertEqual(self.assistant.request(f'patients/{other}')[0], 404)

    def test_30_save_synthetic_dom_fixtures(self):
        record, appointment, _ = self.record(final=True)
        fixtures = {}
        for route in ['dashboard', 'patients', f'patients/{self.patient}', 'appointments', f'appointments/{appointment}', 'finance', 'reports', 'settings', 'records', f'records/{record}', 'documents']:
            query = {'patient_id': self.patient, 'kind': 'clinical'} if route in ['records', 'documents'] or route.startswith('records/') else {}
            fixtures[route] = self.a.ok(route, query=query)
        fixtures['auth/me'] = self.a.ok('auth/me')
        fixtures['platform'] = self.admin.ok('platform')
        fixtures['_ids'] = {'patient': self.patient, 'appointment': appointment, 'record': record}
        (ROOT / 'qa/dom-fixtures.json').write_text(json.dumps(fixtures, ensure_ascii=False), encoding='utf-8')


if __name__ == '__main__': unittest.main(argv=['api_integration.py'], verbosity=2)

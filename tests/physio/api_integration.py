"""Vortexis Physio: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/physio/api_integration.py --php caminho/para/php
"""
import argparse
import concurrent.futures
import datetime as dt
import http.cookiejar
import io
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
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
args, rest = parser.parse_known_args()
sys.argv = [sys.argv[0], *rest]
PHP = Path(args.php).resolve()
PHP_CMD = [str(PHP), '-d', f'extension_dir={PHP.parent / "ext"}', '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring', '-d', 'extension=sodium', '-d', 'extension=openssl', '-d', 'extension=fileinfo', '-d', 'extension=gd', '-d', 'display_errors=0']
PASSWORD = 'ContaSintetica!2026'
ADMIN_PASSWORD = 'AdministradorTeste!2026'


class Client:
    def __init__(self, origin):
        self.origin = origin; self.csrf = ''
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.request('auth/session', central=True)

    def request(self, route, body=None, query=None, central=False, raw=None, headers=None, files=None):
        params = {'r': route, **(query or {})}
        extra = {'Origin': self.origin, 'X-CSRF-Token': self.csrf}
        data = None
        if files is not None:
            boundary = 'bnd' + uuid.uuid4().hex
            parts = []
            for k, v in (body or {}).items(): parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
            for k, (name, content, mime) in files.items(): parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"; filename="{name}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + content + b'\r\n')
            parts.append(f'--{boundary}--\r\n'.encode()); data = b''.join(parts); extra['Content-Type'] = f'multipart/form-data; boundary={boundary}'
        elif body is not None or raw is not None:
            extra['Content-Type'] = 'application/json'; data = raw if raw is not None else json.dumps(body).encode()
        extra.update(headers or {})
        url = self.origin + ('/api/clinic.php?' if central else '/api/physio.php?') + urllib.parse.urlencode(params)
        req = urllib.request.Request(url, data=data, headers=extra)
        try: response = self.opener.open(req, timeout=60)
        except urllib.error.HTTPError as error: response = error
        with response:
            content = response.read(); ctype = response.headers.get('Content-Type', '')
            if 'application/json' in ctype:
                result = json.loads(content)
                if result.get('ok') and isinstance(result.get('data'), dict) and result['data'].get('csrf'): self.csrf = result['data']['csrf']
                return response.status, result
            return response.status, (content, ctype)

    def ok(self, route, body=None, query=None, central=False, files=None):
        code, result = self.request(route, body, query, central, files=files)
        if code != 200: raise AssertionError((route, code, result))
        return result['data']

    def code(self, route, body=None, query=None, **kw):
        return self.request(route, body, query, **kw)[0]

    def login(self, email, password=PASSWORD):
        return self.ok('auth/login', {'email': email, 'password': password}, central=True)


class PhysioAPI(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = ROOT / 'qa/test-runtime'; tmp.mkdir(parents=True, exist_ok=True)
        cls.fixture = Path(tempfile.mkdtemp(prefix='physio-', dir=tmp))
        for name in ['config', 'public_html/api']: (cls.fixture / name).mkdir(parents=True)
        for f in ['clinic.php', 'aesthetics.php', 'physio.php', 'site.php']: shutil.copy2(ROOT / 'public_html/api' / f, cls.fixture / 'public_html/api' / f)
        shutil.copytree(ROOT / 'server', cls.fixture / 'server')
        shutil.copytree(ROOT / 'migrations', cls.fixture / 'migrations')
        (cls.fixture / 'scripts').mkdir(); shutil.copy2(ROOT / 'scripts/migrate.php', cls.fixture / 'scripts/migrate.php')
        with socket.socket() as sock: sock.bind(('127.0.0.1', 0)); cls.port = sock.getsockname()[1]
        cls.db = 'vortexis_v2_test_' + uuid.uuid4().hex[:10]
        cls.helper('init', str(cls.fixture), str(cls.port))
        subprocess.run(PHP_CMD + [str(cls.fixture / 'scripts/migrate.php')], check=True, capture_output=True)
        cls.helper('admin')
        cls.log = (cls.fixture / 'php.log').open('wb')
        env = {**os.environ, 'PHP_CLI_SERVER_WORKERS': '4'}
        cls.process = subprocess.Popen(PHP_CMD + ['-d', 'upload_max_filesize=14M', '-d', 'post_max_size=16M', '-S', f'127.0.0.1:{cls.port}', '-t', str(cls.fixture / 'public_html')], stdout=cls.log, stderr=cls.log, env=env, creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
        cls.origin = f'http://127.0.0.1:{cls.port}'
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', cls.port), timeout=.2): break
            except OSError: time.sleep(.05)
        time.sleep(.3)
        cls.admin = Client(cls.origin); cls.admin.login('admin@example.test', ADMIN_PASSWORD)
        cls.ph_token = cls.admin.ok('billing/admin/tokens', {'label': 'Cortesia sintética', 'duration': 'annual', 'max_uses': 10, 'product': 'physio'}, central=True)['token']
        cls.therapy_token = cls.admin.ok('billing/admin/tokens', {'label': 'Therapy sintético', 'duration': 'annual', 'max_uses': 10, 'product': 'therapy'}, central=True)['token']
        # Clínica A (gestora) e clínica B (outra conta), ambas com cortesia.
        cls.a = Client(cls.origin); cls.a.ok('account/register', {'name': 'Gestora A fictícia', 'email': 'a@example.test', 'workspace': 'Clínica A de teste', 'password': PASSWORD})
        cls.a_me = cls.a.ok('me')
        cls.b = Client(cls.origin); cls.b.ok('account/register', {'name': 'Gestora B fictícia', 'email': 'b@example.test', 'workspace': 'Clínica B de teste', 'password': PASSWORD})
        cls.b.ok('subscription/redeem', {'token': cls.ph_token})
        cls.tenant_a = cls.a_me['tenant']['id']
        cls.counter = 0

    @classmethod
    def helper(cls, command, *a):
        return subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/fixture.php'), command, cls.db, *a], check=True, capture_output=True, text=True, encoding='utf-8').stdout

    @classmethod
    def sql(cls, statement):
        out = subprocess.run(PHP_CMD + [str(ROOT / 'tests/physio/sql.php'), cls.db, statement], check=True, capture_output=True, text=True, encoding='utf-8').stdout
        return json.loads(out)

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate(); cls.process.wait(timeout=10); cls.log.close()
        (ROOT / 'qa/physio-test-result.json').write_text(json.dumps({'database': cls.db, 'fixture': str(cls.fixture), 'origin': cls.origin}, indent=2))

    def setUp(self):
        self.helper('clear-limits'); PhysioAPI.counter += 1

    # ---------- helpers ----------
    def local(self, days=0, hour=10, minute=0):
        d = dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)
        return f'{d.isoformat()}T{hour:02d}:{minute:02d}'

    def day(self, days=0):
        return (dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)).isoformat()

    def patient(self, c=None, name=None, **extra):
        c = c or self.a
        return c.ok('patients', {'name': name or f'Paciente fictício {self.counter}-{uuid.uuid4().hex[:4]}', 'phone': '(11) 97777-0000', 'email': 'paciente@example.test', 'contact_preference': 'whatsapp', 'notes': 'Dados exclusivamente de teste.', **extra})['id']

    def modality(self, c=None, **extra):
        c = c or self.a
        return c.ok('modalities', {'name': f'Modalidade fictícia {uuid.uuid4().hex[:5]}', 'category': 'Ortopedia', 'duration_minutes': 50, 'price': '120,00', **extra})['id']

    def appt(self, patient, modality, start, c=None, **extra):
        c = c or self.a
        return c.request('appointments', {'kind': 'appointment', 'patient_id': patient, 'modality_id': modality, 'professional_id': extra.pop('professional_id', self.a_me['id']), 'start_local': start, **extra})

    def version(self, appointment, c=None):
        return (c or self.a).ok(f'appointments/{appointment}')['version']

    def complete(self, aid, status='completed', c=None, **extra):
        return (c or self.a).ok(f'appointments/{aid}/status', {'status': status, 'version': self.version(aid, c), **extra})

    def member(self, role):
        email = f'{role}-{uuid.uuid4().hex[:6]}@example.test'
        self.a.ok('team', {'email': email, 'name': f'Pessoa {role} fictícia', 'password': PASSWORD, 'role': role, 'is_professional': role == 'professional', 'professional_registration': 'CREFITO-3/000000-F' if role == 'professional' else ''})
        c = Client(self.origin); c.login(email)
        self.assertEqual(c.code('patients'), 428)  # troca de senha obrigatória
        c.ok('account/password', {'current_password': PASSWORD, 'password': PASSWORD + 'X'})
        c.ok('workspaces/select', {'tenant_id': self.tenant_a}); c.me = c.ok('me')
        return c

    def template(self):
        return self.a.ok('assessments/templates', {'name': f'Ortopédica fictícia {uuid.uuid4().hex[:4]}', 'specialty': 'ortopedica',
            'fields': [{'key': 'mecanismo', 'label': 'Mecanismo de lesão', 'type': 'text'}],
            'measures': [{'key': 'dor', 'label': 'Dor (EVA)', 'type': 'pain', 'instrument': 'EVA'}, {'key': 'flex_joelho', 'label': 'Flexão de joelho', 'type': 'rom', 'instrument': 'Goniômetro', 'sided': True}, {'key': 'forca_quadriceps', 'label': 'Força de quadríceps', 'type': 'strength', 'instrument': 'Oxford'}]})['id']

    # ---------- testes ----------
    def test_01_subscription_pending_then_courtesy(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        code, err = self.a.request('patients')
        self.assertEqual(code, 402); self.assertEqual(err['error']['code'], 'subscription_required')
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)  # token de outro produto
        self.assertEqual(self.a.code('subscription/redeem', {'token': 'VP-INEXISTENTE'}), 422)
        self.assertTrue(self.ph_token.startswith('VP-'))
        self.a.ok('subscription/redeem', {'token': self.ph_token})
        self.assertTrue(self.a.ok('subscription/redeem', {'token': self.ph_token})['already_redeemed'])
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.assertEqual(self.a.code('patients'), 200)

    def test_02_unauthenticated_and_csrf(self):
        anon = Client(self.origin)
        for route in ['me', 'patients', 'dashboard', 'finance/summary', 'assessments/templates', 'reports/financial', 'exercises']:
            self.assertEqual(anon.code(route), 401, route)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'invalido'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem errada'}, headers={'Origin': 'https://ataque.example'})[0], 403)

    def test_03_patient_crud_search_isolation_xss_sqli(self):
        pid = self.patient(name='Joana Fictícia Busca', cpf='529.982.247-25')
        self.assertTrue(any(p['id'] == pid for p in self.a.ok('patients', query={'q': 'Busca'})['items']))
        self.assertTrue(any(p['id'] == pid for p in self.a.ok('patients', query={'q': '97777'})['items']))
        d = self.a.ok(f'patients/{pid}')
        self.a.ok(f'patients/{pid}', {'name': 'Joana Fictícia Editada', 'version': d['patient']['version']})
        self.assertEqual(self.a.code(f'patients/{pid}', {'name': 'Conflito', 'version': d['patient']['version']}), 409)
        self.assertEqual(self.a.code('patients', {'name': 'CPF ruim', 'cpf': '111.111.111-11'}), 422)
        self.assertEqual(self.b.code(f'patients/{pid}'), 404)
        self.assertFalse(self.b.ok('patients', query={'q': 'Editada'})['items'])
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 1=1 --"})['total'], 0)
        xid = self.patient(name='<img src=x onerror=alert(1)> Fictício')
        self.assertEqual(self.a.ok(f'patients/{xid}')['patient']['name'], '<img src=x onerror=alert(1)> Fictício')
        self.a.ok(f'patients/{pid}/archive', {}); self.a.ok(f'patients/{pid}/restore', {})

    def test_04_schedule_conflicts_rooms_equipment_capacity_maintenance(self):
        pid = self.patient(); unit = self.a.ok('units', {'name': f'Unidade fictícia {uuid.uuid4().hex[:4]}'})['id']
        room = self.a.ok('resources', {'kind': 'room', 'name': f'Ginásio fictício {uuid.uuid4().hex[:4]}', 'unit_id': unit, 'capacity': 2})['id']
        eq = self.a.ok('resources', {'kind': 'equipment', 'name': f'Ultrassom fictício {uuid.uuid4().hex[:4]}', 'capacity': 1})['id']
        mod = self.modality(requires_room=True)
        self.assertEqual(self.appt(pid, mod, self.local(30, 10))[0], 422)  # exige sala
        # Fisioterapeuta com capacidade 1: segundo paciente no mesmo horário é conflito.
        self.assertEqual(self.appt(pid, mod, self.local(30, 10), room_id=room)[0], 200)
        p2 = self.patient()
        code, r = self.appt(p2, mod, self.local(30, 10, 20), room_id=room); self.assertEqual(code, 409, r)
        # Capacidade 3 permite atendimento simultâneo até o limite da sala (2).
        me = [m for m in self.a.ok('team')['items'] if m['id'] == self.a_me['id']][0]
        self.a.ok(f'team/{self.a_me["id"]}', {'role': 'manager', 'is_professional': True, 'capacity': 3, 'version': me.get('version', 0), 'professional_registration': 'CREFITO-3/123456-F'})
        self.assertEqual(self.appt(p2, mod, self.local(30, 10, 20), room_id=room)[0], 200)
        p3 = self.patient()
        code, r = self.appt(p3, mod, self.local(30, 10, 30), room_id=room); self.assertEqual(code, 409, r)  # sala cheia
        # Equipamento: capacidade 1 e manutenção.
        mod2 = self.modality(equipment_id=eq)
        self.assertEqual(self.appt(p3, mod2, self.local(31, 9))[0], 200)
        self.assertEqual(self.appt(self.patient(), mod2, self.local(31, 9, 10))[0], 409)
        self.a.ok(f'resources/{eq}', {'name': 'Ultrassom fictício', 'capacity': 1, 'maintenance_until': self.day(40), 'maintenance_note': 'Calibração fictícia'})
        code, r = self.appt(p3, mod2, self.local(35, 9)); self.assertEqual(code, 409); self.assertEqual(r['error']['code'], 'resource_unavailable')
        self.assertTrue(any(a['type'] == 'maintenance' for a in self.a.ok('alerts')['items']))
        # Filtros de agenda.
        listing = self.a.ok('appointments', query={'from': self.day(30), 'to': self.day(30), 'unit_id': unit})['items']
        self.assertTrue(listing and all(i.get('room_id') == room for i in listing))
        self.a.ok(f'team/{self.a_me["id"]}', {'role': 'manager', 'is_professional': True, 'capacity': 1, 'professional_registration': 'CREFITO-3/123456-F'})

    def test_05_concurrent_booking_only_one_wins(self):
        pid = self.patient(); mod = self.modality(); start = self.local(40, 9)
        clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        with concurrent.futures.ThreadPoolExecutor(4) as pool:
            codes = list(pool.map(lambda c: self.appt(pid, mod, start, c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409], codes)

    def test_06_recurrence_all_or_nothing_and_series_cancel(self):
        pid = self.patient(); mod = self.modality()
        wd = [(dt.date.fromisoformat(self.day(60)).isoweekday() % 7), (dt.date.fromisoformat(self.day(62)).isoweekday() % 7)]
        # Ocupa um horário que cairá na série: nada deve ser criado.
        blocker = self.appt(self.patient(), mod, self.local(67, 8))[1]['data']['id']
        code, r = self.appt(pid, mod, self.local(60, 8), recurrence={'weekdays': wd, 'count': 6}); self.assertEqual(code, 409, r)
        self.assertIn('Nenhuma sessão da série foi criada', r['error']['message'])
        self.a.ok(f'appointments/{blocker}/status', {'status': 'canceled', 'reason': 'Liberação fictícia', 'version': self.version(blocker)})
        s = self.a.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'modality_id': mod, 'professional_id': self.a_me['id'], 'start_local': self.local(60, 8), 'recurrence': {'weekdays': wd, 'count': 6}})
        self.assertEqual(len(s['ids']), 6)
        first = s['ids'][0]
        res = self.a.ok(f'appointments/{first}/status', {'status': 'canceled', 'reason': 'Paciente viajou (fictício)', 'apply_to_series': True, 'version': self.version(first)})
        self.assertEqual(res['series_canceled'], 5)
        rem = self.a.ok(f'appointments/{self.appt(pid, mod, self.local(70, 9))[1]["data"]["id"]}/reminder')
        self.assertIn('wa.me/5511977770000', rem['whatsapp_url'])

    def test_07_package_consumption_no_show_policy_and_reversal(self):
        pid = self.patient(); mod = self.modality()
        pk = self.a.ok('packages', {'patient_id': pid, 'modality_id': mod, 'name': 'Pacote fictício 3x', 'sessions': 3, 'price': '300,00', 'validity_days': 90, 'consume_on_no_show': True, 'create_receivable': True, 'installments': 3, 'first_due': self.day()})
        self.assertEqual(len(pk['receivable_ids']), 3); k = pk['id']
        ids = [self.appt(pid, mod, self.local(-4 + i, 9), patient_package_id=k)[1]['data']['id'] for i in range(3)]
        self.assertEqual(self.appt(pid, mod, self.local(5, 9), patient_package_id=k)[0], 409)  # sem saldo para reservar
        self.complete(ids[0])
        self.assertEqual(self.a.code(f'appointments/{ids[0]}/status', {'status': 'completed', 'version': self.version(ids[0])}), 422)
        self.complete(ids[1], 'no_show', reason='Falta fictícia')  # política consome na falta
        self.assertEqual(self.a.ok(f'packages/{k}')['used_sessions'], 2)
        self.a.ok(f'appointments/{ids[1]}/reopen', {'reason': 'Falta justificada fictícia', 'version': self.version(ids[1])})
        self.assertEqual(self.a.ok(f'packages/{k}')['used_sessions'], 1)
        # Pacote sem política de falta não consome.
        k2 = self.a.ok('packages', {'patient_id': pid, 'modality_id': mod, 'name': 'Pacote fictício sem falta', 'sessions': 2, 'price': '200,00'})['id']
        a2 = self.appt(pid, mod, self.local(-1, 15), patient_package_id=k2)[1]['data']['id']
        self.complete(a2, 'no_show', reason='Falta fictícia'); self.assertEqual(self.a.ok(f'packages/{k2}')['used_sessions'], 0)
        hist = self.a.ok(f'packages/{k}')['history']; self.assertEqual(sum(h['quantity'] for h in hist), 1)
        self.assertEqual(self.appt(self.patient(), mod, self.local(80, 9), patient_package_id=k)[0], 422)  # pacote de outro paciente

    def test_08_insurance_authorization_manual(self):
        pid = self.patient(); mod = self.modality()
        ins = self.a.ok('insurance/insurers', {'name': f'Convênio fictício {uuid.uuid4().hex[:4]}', 'ans_code': '123456'})['id']
        self.assertEqual(self.a.code('insurance/insurers', {'name': 'ANS ruim', 'ans_code': 'ABC'}), 422)
        au = self.a.ok('insurance/authorizations', {'patient_id': pid, 'insurer_id': ins, 'authorization_number': 'AUT-FIC-1', 'authorized_sessions': 2, 'valid_from': self.day(-10), 'valid_until': self.day(30), 'session_value': '45,00'})['id']
        a1 = self.appt(pid, mod, self.local(-2, 10), authorization_id=au)[1]['data']['id']
        a2 = self.appt(pid, mod, self.local(-1, 10), authorization_id=au)[1]['data']['id']
        self.assertEqual(self.appt(pid, mod, self.local(3, 10), authorization_id=au)[0], 409)
        self.complete(a1, 'no_show', reason='Falta fictícia')  # convênio não consome falta
        self.complete(a2)
        a = self.a.ok(f'insurance/authorizations/{au}'); self.assertEqual(a['used_sessions'], 1)
        self.a.ok(f'insurance/authorizations/{au}/billing', {'billing_status': 'billed', 'billing_note': 'Lote fictício', 'version': a['version']})
        lst = self.a.ok('insurance/authorizations', query={'patient_id': pid}); self.assertIn('TISS', lst['note'])
        r = self.a.ok('reports/insurance', query={'from': self.day(-30), 'to': self.day(30)}); self.assertTrue(r['rows'])
        self.assertEqual(self.b.code(f'insurance/authorizations/{au}'), 404)

    def test_09_assessments_measures_plan_sessions_discharge(self):
        pid = self.patient(); tpl = self.template()
        a1 = self.a.ok('assessments', {'patient_id': pid, 'template_id': tpl, 'kind': 'initial', 'assessed_on': self.day(-20),
            'content': {'chief_complaint': 'sigiloso-ph dor no joelho fictícia', 'physio_diagnosis': 'Registro do profissional fictício'}, 'answers': {'mecanismo': 'Queda fictícia'},
            'measurements': [{'key': 'dor', 'value': '8'}, {'key': 'flex_joelho', 'value': '90', 'side': 'direito'}, {'key': 'forca_quadriceps', 'value': '3'}]})['id']
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'template_id': tpl, 'measurements': [{'key': 'dor', 'value': '11'}]}), 422)  # fora da faixa
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'kind': 'reassessment', 'content': {}}), 422)  # reavaliação exige plano
        v = self.a.ok(f'assessments/{a1}')['version']; self.a.ok(f'assessments/{a1}/finalize', {'version': v})
        self.assertEqual(self.a.code(f'assessments/{a1}', {'content': {'notes': 'x'}, 'version': v}), 422)
        plan = self.a.ok('plans', {'patient_id': pid, 'assessment_id': a1, 'title': 'Reabilitação de joelho fictícia', 'planned_sessions': 10,
            'content': {'objectives': [{'text': 'Reduzir dor fictícia', 'indicator': 'EVA', 'target': '≤ 3'}, {'text': 'Ganhar flexão', 'indicator': 'Goniometria', 'target': '120°'}], 'frequency': '2x/semana', 'interventions': 'Cinesioterapia fictícia'}})['id']
        p = self.a.ok(f'plans/{plan}'); self.assertEqual(p['status'], 'draft')
        self.a.ok(f'plans/{plan}/status', {'status': 'active', 'version': p['version']})
        p = self.a.ok(f'plans/{plan}')
        self.assertEqual(self.a.code(f'plans/{plan}', {'title': 'Sem motivo', 'content': {'objectives': [{'text': 'Objetivo x'}]}, 'version': p['version']}), 422)
        self.a.ok(f'plans/{plan}', {'title': p['title'], 'planned_sessions': 12, 'reason': 'Ajuste fictício de frequência', 'content': {'objectives': p['content']['objectives'], 'frequency': '3x/semana'}, 'version': p['version']})
        p = self.a.ok(f'plans/{plan}'); self.assertEqual(len(p['versions']), 3); self.assertEqual(p['content']['objectives'][0]['id'], p['versions'] and p['content']['objectives'][0]['id'])
        # Sessão ligada ao agendamento e ao plano, com dor antes/depois.
        mod = self.modality(); aid = self.appt(pid, mod, self.local(-1, 9), plan_id=plan)[1]['data']['id']
        self.complete(aid)
        s = self.a.ok('sessions', {'patient_id': pid, 'appointment_id': aid, 'content': {'techniques': 'sigiloso-ph técnica fictícia', 'pain_before': 6, 'pain_after': 4, 'exercises': [{'name': 'Agachamento fictício', 'sets': '3', 'reps': '10'}]}, 'finalize': True})['id']
        self.assertEqual(self.a.code('sessions', {'patient_id': pid, 'appointment_id': aid, 'content': {}}), 409)
        self.assertEqual(self.a.code('sessions', {'patient_id': pid, 'content': {'pain_before': 12}}), 422)
        self.a.ok(f'sessions/{s}/revise', {'content': {'techniques': 'retificada', 'pain_before': 6, 'pain_after': 3}, 'reason': 'Correção fictícia', 'version': 1})
        ss = self.a.ok(f'sessions/{s}'); self.assertEqual((ss['version'], ss['content']['pain_after'], len(ss['revisions'])), (2, 3, 2))
        self.assertEqual(self.a.ok(f'plans/{plan}')['done_sessions'], 1)
        # Reavaliação com revisão de metas e medidas comparáveis.
        goal = p['content']['objectives'][0]['id']
        a2 = self.a.ok('assessments', {'patient_id': pid, 'template_id': tpl, 'kind': 'reassessment', 'plan_id': plan, 'assessed_on': self.day(), 'finalize': True,
            'measurements': [{'key': 'dor', 'value': '3'}, {'key': 'flex_joelho', 'value': '115', 'side': 'direito'}, {'key': 'flex_joelho', 'value': '130', 'side': 'esquerdo'}],
            'goal_review': [{'goal_id': goal, 'status': 'achieved', 'note': 'Meta atingida (fictício)'}]})['id']
        series = self.a.ok(f'patients/{pid}/measures')['series']
        dor = [x for x in series if x['key'] == 'dor'][0]; self.assertEqual((dor['first'], dor['last'], dor['difference']), ('8', '3', '-5.00'))
        right = [x for x in series if x['key'] == 'flex_joelho' and x['side'] == 'direito'][0]; self.assertEqual(len(right['points']), 2)
        left = [x for x in series if x['key'] == 'flex_joelho' and x['side'] == 'esquerdo'][0]; self.assertIsNone(left['difference'])  # lado diferente não é comparado
        # Alta exige avaliação final e sem sessões futuras.
        p = self.a.ok(f'plans/{plan}')
        self.assertEqual(self.a.code(f'plans/{plan}/status', {'status': 'completed', 'reason': 'Alta fictícia', 'version': p['version']}), 422)
        fut = self.appt(pid, mod, self.local(20, 9), plan_id=plan)[1]['data']['id']
        self.assertEqual(self.a.code(f'plans/{plan}/status', {'status': 'completed', 'reason': 'Alta fictícia', 'discharge': {'final_assessment_id': a2}, 'version': p['version']}), 409)
        self.a.ok(f'appointments/{fut}/status', {'status': 'canceled', 'reason': 'Alta antecipada', 'version': self.version(fut)})
        self.a.ok(f'plans/{plan}/status', {'status': 'completed', 'reason': 'Objetivos atingidos (fictício)', 'discharge': {'final_assessment_id': a2, 'guidance': 'Manter exercícios', 'referral': ''}, 'version': p['version']})
        p = self.a.ok(f'plans/{plan}'); self.assertEqual(p['status'], 'completed'); self.assertEqual(p['content']['discharge']['type'], 'alta')
        self.assertEqual(self.a.code(f'plans/{plan}', {'title': 'x', 'content': {'objectives': [{'text': 'abc'}]}, 'version': p['version']}), 422)
        tl = self.a.ok('record', query={'patient_id': pid})['items']; self.assertTrue({'assessment', 'plan', 'session'} <= {i['type'] for i in tl})
        code, (pdf, ctype) = self.a.request('record/pdf', query={'patient_id': pid}); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        raw = json.dumps(self.sql('SELECT encrypted_payload FROM ph_assessments UNION ALL SELECT encrypted_payload FROM ph_sessions UNION ALL SELECT encrypted_payload FROM ph_plan_versions UNION ALL SELECT encrypted_payload FROM ph_session_revisions'))
        self.assertNotIn('sigiloso-ph', raw); self.assertNotIn('Reduzir dor', raw)
        r = self.a.ok('reports/discharges', query={'from': self.day(-1), 'to': self.day()}); self.assertTrue(r['rows'])

    def test_10_exercises_home_program_pdf_adherence(self):
        pid = self.patient()
        self.assertEqual(self.a.code('exercises', {'name': 'Mídia insegura', 'media_url': 'http://exemplo.test/v.mp4'}), 422)
        ex = self.a.ok('exercises', {'name': f'Ponte fictícia {uuid.uuid4().hex[:4]}', 'category': 'Fortalecimento', 'region': 'Quadril', 'instructions': 'Eleve o quadril (fictício).', 'precautions': 'Pare se sentir dor.', 'media_url': 'https://exemplo.test/ponte'})['id']
        prog = self.a.ok('programs', {'patient_id': pid, 'title': 'Programa domiciliar fictício', 'items': [{'exercise_id': ex, 'sets': '3', 'reps': '12', 'frequency': 'diário'}], 'general_instructions': 'Faça com calma.'})['id']
        self.assertEqual(self.a.request(f'programs/{prog}/pdf')[0], 422)  # não aprovado
        h = self.a.ok(f'programs/{prog}'); self.a.ok(f'programs/{prog}/approve', {'version': h['version']})
        code, (pdf, _) = self.a.request(f'programs/{prog}/pdf'); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        h = self.a.ok(f'programs/{prog}')
        self.assertEqual(self.a.code(f'programs/{prog}', {'title': 'Revisado', 'items': [{'exercise_id': ex, 'sets': '2'}], 'version': h['version']}), 422)  # motivo
        self.a.ok(f'programs/{prog}', {'title': 'Programa revisado', 'items': [{'exercise_id': ex, 'sets': '2'}], 'reason': 'Progressão fictícia', 'version': h['version']})
        h = self.a.ok(f'programs/{prog}'); self.assertEqual((h['status'], h['version']), ('draft', 2))
        self.assertEqual(self.a.request(f'programs/{prog}/pdf')[0], 422)
        self.a.ok(f'programs/{prog}/adherence', {'level': 'partial', 'note': 'sigiloso-ad nota fictícia'})
        self.assertEqual(self.a.ok(f'programs/{prog}')['adherence'][0]['note'], 'sigiloso-ad nota fictícia')
        self.assertNotIn('sigiloso-ad', json.dumps(self.sql('SELECT encrypted_note FROM ph_home_program_adherence')))

    def test_11_attachments_upload_validation(self):
        pid = self.patient()
        pdf = b'%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<<>>\n' + b' ' * 120 + b'\n%%EOF\n'
        code, r = self.a.request('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'Laudo fictício', 'taken_on': self.day()}, files={'file': ('laudo.pdf', pdf, 'application/pdf')}); self.assertEqual(code, 200, r)
        att = r['data']['id']
        bad = b'%PDF-1.4\n1 0 obj<</OpenAction<</S/JavaScript/JS(app.alert(1))>>>>endobj\n' + b' ' * 120 + b'\n%%EOF\n'
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'PDF ativo'}, files={'file': ('x.pdf', bad, 'application/pdf')})[0], 422)
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'image', 'title': 'Falso'}, files={'file': ('x.jpg', b'<?php echo 1; ?>' * 10, 'image/jpeg')})[0], 422)
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'other', 'title': 'HTML'}, files={'file': ('x.html', b'<html><script>alert(1)</script></html>' * 5, 'text/html')})[0], 422)
        code, (content, ctype) = self.a.request(f'attachments/{att}/file'); self.assertEqual((code, ctype), (200, 'application/pdf'))
        self.assertEqual(self.b.code(f'attachments/{att}/file'), 404)
        name = self.sql(f'SELECT storage_name FROM ph_attachments WHERE id={att}')[0]['storage_name']
        self.assertNotIn(b'%PDF', (self.fixture / 'var/ph-files' / f'{name}.vault').read_bytes())
        self.a.ok(f'attachments/{att}/delete', {'reason': 'Remoção fictícia'}); self.assertEqual(self.a.code(f'attachments/{att}/file'), 404)

    def test_12_documents_and_evolution_report_review(self):
        pid = self.patient()
        tpl = self.a.ok('documents/templates', {'name': 'Termo fictício', 'kind': 'consent', 'body': 'Eu, {{paciente.nome}}, autorizo o tratamento com {{profissional.nome}}. {{data}}', 'requires_acceptance': True})['id']
        doc = self.a.ok('documents', {'patient_id': pid, 'template_id': tpl})['id']
        d = self.a.ok(f'documents/{doc}'); self.assertNotIn('{{', d['body'])
        code, (pdf, ctype) = self.a.request(f'documents/{doc}/pdf'); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        self.a.ok(f'documents/{doc}/accept', {'method': 'assinatura_fisica'}); self.assertEqual(self.a.code(f'documents/{doc}/accept', {'method': 'presencial'}), 409)
        rep = self.a.ok('documents/report', {'patient_id': pid})['id']
        r = self.a.ok(f'documents/{rep}'); self.assertEqual(r['status'], 'draft'); self.assertIn('RASCUNHO', r['body'])
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 422)  # sem revisão não há PDF
        self.a.ok(f'documents/{rep}', {'body': r['body'] + '\nEvolução descrita pelo profissional (fictício).', 'version': r['version']})
        self.assertEqual(self.a.code(f'documents/{rep}/review', {'version': 2}), 422)  # exige confirmação
        self.a.ok(f'documents/{rep}/review', {'confirm': True, 'version': 2})
        code, (pdf, _) = self.a.request(f'documents/{rep}/pdf'); self.assertEqual(code, 200)
        self.assertNotIn('autorizo', json.dumps(self.sql('SELECT encrypted_body FROM ph_documents')))

    def test_13_roles_reception_and_unlinked_professional(self):
        pid = self.patient(); tpl = self.template()
        a1 = self.a.ok('assessments', {'patient_id': pid, 'template_id': tpl, 'content': {'chief_complaint': 'Queixa fictícia'}})['id']
        rec = self.member('reception')
        for route, q in [('assessments', {'patient_id': pid}), (f'assessments/{a1}', None), ('plans', {'patient_id': pid}), ('sessions', {'patient_id': pid}), ('record', {'patient_id': pid}),
                         (f'patients/{pid}/measures', None), ('attachments', {'patient_id': pid}), ('documents', {'patient_id': pid}), ('programs', {'patient_id': pid}), ('finance/summary', None), ('team', None), ('record/pdf', {'patient_id': pid})]:
            self.assertEqual(rec.code(route, query=q), 403, route)
        self.assertEqual(rec.code('patients'), 200)
        self.assertFalse(rec.ok(f'patients/{pid}')['clinical_access'])
        mod = self.modality()
        self.assertEqual(rec.request('appointments', {'kind': 'appointment', 'patient_id': pid, 'modality_id': mod, 'professional_id': self.a_me['id'], 'start_local': self.local(90, 9)})[0], 200)
        pro = self.member('professional')
        self.assertEqual(pro.code('assessments', query={'patient_id': pid}), 403)  # sem vínculo
        self.assertEqual(pro.code('assessments', {'patient_id': pid, 'content': {}}), 403)
        self.a.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'modality_id': mod, 'professional_id': pro.me['id'], 'start_local': self.local(91, 9)})
        self.assertEqual(pro.code('assessments', query={'patient_id': pid}), 200)  # vínculo por agendamento
        self.assertEqual(pro.code(f'assessments/{a1}', {'content': {}, 'version': 1}), 403)  # avaliação de outro profissional
        fin = self.member('finance'); self.assertEqual(fin.code('finance/summary'), 200); self.assertEqual(fin.code('assessments', query={'patient_id': pid}), 403)

    def test_14_finance_partial_payments_and_commissions(self):
        pid = self.patient(); mod = self.modality()
        rid = self.a.ok('finance/receivables', {'patient_id': pid, 'description': 'Sessão fictícia', 'amount': '200,00', 'installments': 1, 'first_due': self.day(-1)})['ids'][0]
        key = str(uuid.uuid4())
        p1 = self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '50,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})
        self.assertTrue(self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '50,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})['duplicate'])
        r = self.a.ok(f'finance/receivables/{rid}'); self.assertEqual((r['state'], r['balance']), ('partial_overdue', '150.00'))
        self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '150,00', 'method': 'convenio', 'paid_on': self.day(), 'idempotency_key': str(uuid.uuid4())})
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['state'], 'paid')
        self.a.ok(f'finance/payments/{p1["id"]}/reverse', {'reason': 'Estorno fictício'})
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['balance'], '50.00')
        self.a.ok('commissions/rules', {'professional_id': self.a_me['id'], 'modality_id': mod, 'kind': 'percent', 'value': '40', 'basis': 'completion'})
        aid = self.appt(pid, mod, self.local(-1, 17))[1]['data']['id']; self.complete(aid, create_receivable=True)
        items = [c for c in self.a.ok('commissions', query={'from': self.day(-2), 'to': self.day()})['items'] if c['appointment_id'] == aid]
        self.assertEqual(items[0]['amount'], '48.00')
        self.a.ok('finance/expenses', {'category': 'Manutenção', 'description': 'Manutenção fictícia', 'amount': '80,00', 'due_date': self.day(), 'paid_on': self.day(), 'method': 'pix'})

    def test_15_subscription_expiry_grace_readonly(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestor C fictício', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C', 'password': PASSWORD})
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal fictício', 'duration': 'monthly', 'max_uses': 1, 'product': 'physio'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']
        pid = self.patient(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'grace'); self.assertEqual(c.code('patients', {'name': 'Na carência'}), 200)
        self.sql(f"UPDATE billing_redemptions SET ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired')
        self.assertEqual(c.code(f'patients/{pid}'), 200)
        code, err = c.request('patients', {'name': 'Bloqueado'}); self.assertEqual((code, err['error']['code']), (402, 'subscription_readonly'))
        self.assertGreater(len(self.sql(f'SELECT id FROM ph_patients WHERE tenant_id={tid}')), 0)

    def test_16_reports_exports_dashboard(self):
        for t in ['financial', 'occupancy', 'no_shows', 'sessions', 'patients', 'discharges', 'receivables', 'packages', 'insurance']:
            r = self.a.ok(f'reports/{t}', query={'from': self.day(-30), 'to': self.day(30)}); self.assertIn('rows', r, t)
        code, (csv, ctype) = self.a.request('reports/sessions', query={'from': self.day(-30), 'to': self.day(), 'format': 'csv'}); self.assertEqual(code, 200); self.assertIn('text/csv', ctype)
        code, (pdf, _) = self.a.request('reports/occupancy', query={'from': self.day(-30), 'to': self.day(), 'format': 'pdf'}); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        rec = self.member('reception'); self.assertEqual(rec.code('reports/financial', query={'format': 'csv'}), 403)
        d = self.a.ok('dashboard'); self.assertIn('active_plans', d['metrics'])

    def test_17_products_isolation_and_admin(self):
        # Conta somente Physio não acessa o Therapy nem o Aesthetics.
        code, err = self.a.request('auth/me', central=True); self.assertEqual((code, err['error']['code']), (403, 'product_not_enabled'))
        code, _ = self.a.request('me', central=False); self.assertEqual(code, 200)
        try: code = self.a.opener.open(urllib.request.Request(self.origin + '/api/aesthetics.php?r=clients', headers={'Origin': self.origin})).status
        except urllib.error.HTTPError as e: code = e.code
        self.assertIn(code, (403, 409))  # sem ambiente Aesthetics: nenhum dado de outro produto
        acc = self.admin.ok('admin/accounts', query={'product': 'physio'}, central=True)
        self.assertTrue(acc['items']); self.assertTrue(all(i['product'] == 'physio' for i in acc['items']))
        self.assertEqual(self.admin.code('workspaces/select', {'tenant_id': self.tenant_a}), 403)
        site = json.loads(urllib.request.urlopen(self.origin + '/api/site.php').read()); self.assertIn('physio', site['data']['plans'])
        self.assertFalse(any(s['slug'] == 'physio' for s in site['data']['systems']))
        # Token Physio não serve no Therapy.
        t = Client(self.origin); t.ok('auth/register', {'name': 'Terapeuta fictícia 2', 'workspace': 'Consultório 2', 'email': f't-{uuid.uuid4().hex[:4]}@example.test', 'password': PASSWORD}, central=True)
        self.assertEqual(t.code('billing/redeem', {'token': self.ph_token}, central=True), 422)


if __name__ == '__main__':
    unittest.main(verbosity=2)

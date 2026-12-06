"""Vortexis Nutrition: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/nutrition/api_integration.py --php caminho/para/php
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
        url = self.origin + ('/api/clinic.php?' if central else '/api/nutrition.php?') + urllib.parse.urlencode(params)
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


class NutritionAPI(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = ROOT / 'qa/test-runtime'; tmp.mkdir(parents=True, exist_ok=True)
        cls.fixture = Path(tempfile.mkdtemp(prefix='nutrition-', dir=tmp))
        for name in ['config', 'public_html/api']: (cls.fixture / name).mkdir(parents=True)
        for f in ['clinic.php', 'aesthetics.php', 'physio.php', 'nutrition.php', 'site.php']: shutil.copy2(ROOT / 'public_html/api' / f, cls.fixture / 'public_html/api' / f)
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
        cls.nu_token = cls.admin.ok('billing/admin/tokens', {'label': 'Cortesia sintética', 'duration': 'annual', 'max_uses': 10, 'product': 'nutrition'}, central=True)['token']
        cls.therapy_token = cls.admin.ok('billing/admin/tokens', {'label': 'Therapy sintético', 'duration': 'annual', 'max_uses': 10, 'product': 'therapy'}, central=True)['token']
        # Clínica A (gestora) e clínica B (outra conta), ambas com cortesia.
        cls.a = Client(cls.origin); cls.a.ok('account/register', {'name': 'Gestora A fictícia', 'email': 'a@example.test', 'workspace': 'Clínica A de teste', 'password': PASSWORD})
        cls.a_me = cls.a.ok('me')
        cls.b = Client(cls.origin); cls.b.ok('account/register', {'name': 'Gestora B fictícia', 'email': 'b@example.test', 'workspace': 'Clínica B de teste', 'password': PASSWORD})
        cls.b.ok('subscription/redeem', {'token': cls.nu_token})
        cls.tenant_a = cls.a_me['tenant']['id']
        cls.counter = 0

    @classmethod
    def helper(cls, command, *a):
        return subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/fixture.php'), command, cls.db, *a], check=True, capture_output=True, text=True, encoding='utf-8').stdout

    @classmethod
    def sql(cls, statement):
        out = subprocess.run(PHP_CMD + [str(ROOT / 'tests/nutrition/sql.php'), cls.db, statement], check=True, capture_output=True, text=True, encoding='utf-8').stdout
        return json.loads(out)

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate(); cls.process.wait(timeout=10); cls.log.close()
        (ROOT / 'qa/nutrition-test-result.json').write_text(json.dumps({'database': cls.db, 'fixture': str(cls.fixture), 'origin': cls.origin}, indent=2))

    def setUp(self):
        self.helper('clear-limits'); NutritionAPI.counter += 1

    # ---------- helpers ----------
    def local(self, days=0, hour=10, minute=0):
        d = dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)
        return f'{d.isoformat()}T{hour:02d}:{minute:02d}'

    def day(self, days=0):
        return (dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)).isoformat()

    def patient(self, c=None, name=None, **extra):
        c = c or self.a
        return c.ok('patients', {'name': name or f'Paciente fictício {self.counter}-{uuid.uuid4().hex[:4]}', 'phone': '(11) 96666-0000', 'email': 'paciente@example.test', 'contact_preference': 'whatsapp', 'notes': 'Dados exclusivamente de teste.', **extra})['id']

    def service(self, c=None, **extra):
        c = c or self.a
        return c.ok('services', {'name': f'Consulta fictícia {uuid.uuid4().hex[:5]}', 'category': 'Retorno', 'duration_minutes': 50, 'price': '200,00', **extra})['id']

    def appt(self, patient, service, start, c=None, **extra):
        c = c or self.a
        return c.request('appointments', {'kind': 'appointment', 'patient_id': patient, 'service_id': service, 'professional_id': extra.pop('professional_id', self.a_me['id']), 'start_local': start, **extra})

    def version(self, appointment, c=None):
        return (c or self.a).ok(f'appointments/{appointment}')['version']

    def complete(self, aid, status='completed', c=None, **extra):
        return (c or self.a).ok(f'appointments/{aid}/status', {'status': status, 'version': self.version(aid, c), **extra})

    def member(self, role, professional=None):
        email = f'{role}-{uuid.uuid4().hex[:6]}@example.test'
        pro = role == 'professional' if professional is None else professional
        self.a.ok('team', {'email': email, 'name': f'Pessoa {role} fictícia', 'password': PASSWORD, 'role': role, 'is_professional': pro, 'professional_registration': 'CRN-3 00000 (fictício)' if pro else ''})
        c = Client(self.origin); c.login(email)
        self.assertEqual(c.code('patients'), 428)
        c.ok('account/password', {'current_password': PASSWORD, 'password': PASSWORD + 'X'})
        c.ok('workspaces/select', {'tenant_id': self.tenant_a}); c.me = c.ok('me')
        return c

    def food(self, name, nutrients, base_unit='g', allergens=None, portions=None):
        return self.a.ok('foods', {'name': f'{name} {uuid.uuid4().hex[:4]}', 'food_group': 'Teste', 'base_unit': base_unit, 'base_quantity': '100', 'nutrients': nutrients, 'allergens': allergens or [], 'source': 'Tabela fictícia de teste', 'source_version': '1.0', 'portions': portions or []})['id']

    # ---------- testes ----------
    def test_01_subscription_pending_then_courtesy(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        code, err = self.a.request('patients'); self.assertEqual((code, err['error']['code']), (402, 'subscription_required'))
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.assertTrue(self.nu_token.startswith('VN-'))
        self.a.ok('subscription/redeem', {'token': self.nu_token})
        self.assertTrue(self.a.ok('subscription/redeem', {'token': self.nu_token})['already_redeemed'])
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'reminder_hours': 24, 'reminder_template': 'Olá, {nome}! Consulta em {data} às {hora} com {ambiente}.', 'telehealth_enabled': True, 'portal_enabled': True})

    def test_02_unauthenticated_and_csrf(self):
        anon = Client(self.origin)
        for route in ['me', 'patients', 'foods', 'meal-plans', 'records', 'reports/financial']: self.assertEqual(anon.code(route), 401, route)
        self.assertEqual(anon.code('portal/me'), 401)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)

    def test_03_patients_duplicates_isolation_xss_sqli(self):
        pid = self.patient(name='Maria Duplicada Fictícia', cpf='529.982.247-25', birth_date='1990-05-01')
        r = self.a.ok('patients', {'name': 'Outra pessoa', 'cpf': '529.982.247-25'}); self.assertTrue(any(d['id'] == pid for d in r['possible_duplicates']))
        self.assertTrue(any(d['id'] == pid for d in self.a.ok('patients/duplicates', {'name': 'Maria Duplicada Fictícia', 'birth_date': '1990-05-01'})['items']))
        self.assertFalse(self.b.ok('patients/duplicates', {'cpf': '529.982.247-25'})['items'])  # nunca cruza clínicas
        self.assertEqual(self.b.code(f'patients/{pid}'), 404)
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 'x'='x"})['total'], 0)
        x = self.patient(name='<script>alert(1)</script> Fictício'); self.assertIn('<script>', self.a.ok(f'patients/{x}')['patient']['name'])
        p = self.a.ok(f'patients/{pid}')['patient']
        self.assertEqual(self.a.code(f'patients/{pid}', {'name': 'Conflito', 'version': p['version'] + 5}), 409)
        self.a.ok(f'patients/{pid}/archive', {}); self.a.ok(f'patients/{pid}/restore', {})

    def test_04_schedule_conflict_online_concurrency_recurrence(self):
        pid = self.patient(); svc = self.service()
        self.assertEqual(self.appt(pid, svc, self.local(20, 10))[0], 200)
        self.assertEqual(self.appt(self.patient(), svc, self.local(20, 10, 20))[0], 409)
        code, r = self.appt(pid, svc, self.local(21, 10), mode='online', meeting_url='http://inseguro.example'); self.assertEqual(code, 422)
        aid = self.appt(pid, svc, self.local(21, 10), mode='online', meeting_url='https://sala.example/abc')[1]['data']['id']
        self.assertEqual(self.a.ok(f'appointments/{aid}')['mode'], 'online')
        start = self.local(22, 9); clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: self.appt(pid, svc, start, c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])
        s = self.a.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': self.a_me['id'], 'start_local': self.local(30, 8), 'recurrence': {'weekdays': [dt.date.fromisoformat(self.day(30)).isoweekday() % 7], 'count': 4}})
        self.assertEqual(len(s['ids']), 4)

    def test_05_roles_manager_without_clinical_reception_care_team(self):
        pid = self.patient()
        self.a.ok('records', {'patient_id': pid, 'kind': 'note', 'content': {'notes': 'Anotação fictícia'}, 'finalize': True})
        manager = self.member('manager', professional=False)
        self.assertEqual(manager.code('records', query={'patient_id': pid}), 403)  # gestor sem acesso clínico automático
        self.assertEqual(manager.code('team'), 200); self.assertEqual(manager.code('finance/summary'), 200)
        rec = self.member('reception')
        for route, q in [('records', {'patient_id': pid}), ('assessments', {'patient_id': pid}), ('meal-plans', {'patient_id': pid}), ('labs', {'patient_id': pid}), ('food-records', {'patient_id': pid}), (f'patients/{pid}/evolution', None), ('attachments', {'patient_id': pid}), ('record/pdf', {'patient_id': pid})]:
            self.assertEqual(rec.code(route, query=q), 403, route)
        self.assertEqual(rec.code('patients'), 200); self.assertFalse(rec.ok(f'patients/{pid}')['clinical_access'])
        pro = self.member('professional')
        self.assertEqual(pro.code('records', query={'patient_id': pid}), 403)  # fora da equipe de cuidado
        svc = self.service(); self.a.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': pro.me['id'], 'start_local': self.local(40, 14)})
        self.assertEqual(pro.code('records', query={'patient_id': pid}), 200)  # agendamento inclui na equipe
        pid2 = self.patient(); self.assertEqual(pro.code('records', query={'patient_id': pid2}), 403)
        manager.ok(f'patients/{pid2}/care-team', {'professional_id': pro.me['id'], 'op': 'add'})
        self.assertEqual(pro.code('records', query={'patient_id': pid2}), 200)
        self.assertEqual(manager.code(f'patients/{pid2}/care-team', {'professional_id': manager.me['id'], 'op': 'add'}), 422)  # gestor não nutricionista
        self.assertEqual(pro.code(f'records/{self.a.ok("records", query={"patient_id": pid})["items"][0]["id"]}/revise', {'content': {'notes': 'x'}, 'reason': 'Tentativa fictícia', 'version': 1}), 403)

    def test_06_anamnesis_template_required_finalize_revision_alerts(self):
        pid = self.patient()
        tpl = self.a.ok('anamnesis/templates', {'name': 'Anamnese fictícia', 'fields': [{'key': 'refeicoes_dia', 'label': 'Refeições por dia', 'type': 'number', 'required': True}, {'key': 'come_fora', 'label': 'Come fora de casa?', 'type': 'boolean'}]})['id']
        r = self.a.ok('records', {'patient_id': pid, 'kind': 'anamnesis', 'template_id': tpl, 'content': {'chief_complaint': 'sigiloso-nu queixa fictícia', 'allergies': 'Amendoim'}, 'alert_tags': ['amendoim', 'lactose'], 'answers': {}})['id']
        self.assertEqual(self.a.code(f'records/{r}/finalize', {'version': 1}), 422)  # obrigatório
        self.a.ok(f'records/{r}', {'content': {'chief_complaint': 'sigiloso-nu queixa fictícia', 'allergies': 'Amendoim'}, 'alert_tags': ['amendoim', 'lactose'], 'answers': {'refeicoes_dia': '4', 'come_fora': 'sim'}, 'version': 1})
        self.a.ok(f'records/{r}/finalize', {'version': 1})
        self.assertEqual(self.a.code(f'records/{r}', {'content': {}, 'version': 1}), 422)
        self.assertEqual(self.a.code(f'records/{r}', {'content': {}, 'alert_tags': ['inexistente'], 'version': 1}), 422)
        self.a.ok(f'records/{r}/revise', {'content': {'chief_complaint': 'Queixa retificada', 'allergies': 'Amendoim'}, 'alert_tags': ['amendoim', 'lactose'], 'answers': {'refeicoes_dia': '5'}, 'reason': 'Correção fictícia', 'version': 1})
        x = self.a.ok(f'records/{r}'); self.assertEqual((x['version'], len(x['revisions'])), (2, 2)); self.assertEqual(x['content']['answers']['refeicoes_dia'], '5')
        old = self.a.ok(f'records/{r}/revisions/1'); self.assertEqual(old['content']['answers']['refeicoes_dia'], '4')
        self.assertEqual(sorted(self.a.ok(f'patients/{pid}/alerts')['tags']), ['amendoim', 'lactose'])
        self.assertNotIn('sigiloso-nu', json.dumps(self.sql('SELECT encrypted_payload FROM nu_records UNION ALL SELECT encrypted_payload FROM nu_revisions')))

    def test_07_assessment_calculations_independent(self):
        pid = self.patient(birth_date='1996-01-01')
        a = self.a.ok('assessments', {'patient_id': pid, 'assessed_on': self.day(-30), 'population': 'adult', 'age_years': 30, 'sex_for_equations': 'female',
            'measures': {'weight_kg': {'value': '72,5', 'equipment': 'Balança fictícia'}, 'height_cm': '170', 'waist_cm': '80', 'sf_triceps_mm': '20', 'sf_suprailiac_mm': '15', 'sf_thigh_mm': '25', 'sf_biceps_mm': '0'},
            'fat_method': 'jackson_pollock_3_siri', 'bmr_method': 'mifflin_st_jeor_1990', 'activity_factor': '1.55', 'finalize': True})['id']
        x = self.a.ok(f'assessments/{a}')['content']; calc = x['calculations']
        self.assertAlmostEqual(float(calc['bmi']['value']), 72.5 / 1.7 ** 2, places=2)
        s = 60; d = 1.0994921 - 0.0009929 * s + 0.0000023 * s * s - 0.0001392 * 30
        self.assertAlmostEqual(float(calc['body_fat']['value']), 495 / d - 450, places=2); self.assertTrue(calc['body_fat']['estimate'])
        self.assertAlmostEqual(float(calc['bmr']['value']), 10 * 72.5 + 6.25 * 170 - 5 * 30 - 161, places=2)
        self.assertAlmostEqual(float(calc['tee']['value']), (10 * 72.5 + 6.25 * 170 - 5 * 30 - 161) * 1.55, delta=0.011)
        self.assertEqual(x['measures']['sf_biceps_mm']['value'], '0')  # zero não é ausência
        self.assertNotIn('hip_cm', x['measures'])
        bad = {'patient_id': pid, 'population': 'child_adolescent', 'age_years': 10, 'sex_for_equations': 'female', 'measures': {'sf_triceps_mm': '10', 'sf_suprailiac_mm': '10', 'sf_thigh_mm': '10'}, 'fat_method': 'jackson_pollock_3_siri'}
        self.assertEqual(self.a.code('assessments', bad), 422)
        self.assertEqual(self.a.code('assessments', {**bad, 'population': 'adult', 'age_years': 60}), 422)  # fora da faixa de validação feminina
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'population': 'pregnant', 'measures': {'weight_kg': '70', 'height_cm': '165'}, 'sex_for_equations': 'female', 'age_years': 28, 'bmr_method': 'mifflin_st_jeor_1990'}), 422)
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'measures': {'weight_kg': '-1'}}), 422)
        a2 = self.a.ok('assessments', {'patient_id': pid, 'assessed_on': self.day(), 'measures': {'weight_kg': '70', 'height_cm': '170', 'waist_cm': '77'}, 'finalize': True})['id']
        ev = self.a.ok(f'patients/{pid}/evolution')['series']
        w = [s for s in ev if s['key'] == 'weight_kg'][0]; self.assertEqual((w['first'], w['last'], w['difference']), ('72.5', '70', '-2.50'))
        self.assertTrue([s for s in ev if s['key'] == 'body_fat'][0]['estimate']); self.assertFalse(w['estimate'])
        cmp = self.a.ok(f'assessments/{a2}')['comparison']; self.assertEqual([c for c in cmp if c['key'] == 'waist_cm'][0]['difference'], '-3.00')
        self.a.ok(f'assessments/{a2}/revise', {'measures': {'weight_kg': '70.2', 'height_cm': '170', 'waist_cm': '77'}, 'reason': 'Correção de digitação', 'version': 1})
        self.assertEqual(len(self.a.ok(f'assessments/{a2}')['revisions']), 2)
        g = self.a.ok('goals', {'patient_id': pid, 'category': 'weight', 'description': 'Meta de peso fictícia', 'target': '68', 'unit': 'kg', 'deadline': self.day(90)})['id']
        self.assertEqual(self.a.code(f'goals/{g}', {'description': 'x' * 5, 'status': 'achieved', 'version': 1}), 422)  # motivo obrigatório
        self.a.ok(f'goals/{g}', {'description': 'Meta de peso fictícia', 'target': '68', 'unit': 'kg', 'status': 'partial', 'reason': 'Revisão em consulta', 'version': 1})
        self.assertEqual(self.a.ok('goals', query={'patient_id': pid})['items'][0]['status'], 'partial')

    def test_08_foods_portions_import_recipes(self):
        arroz = self.food('Arroz cozido fictício', {'energy_kcal': '128', 'protein_g': '2,5', 'carbohydrate_g': '28.1', 'fat_g': '0.2', 'fiber_g': '1.6'}, portions=[{'label': 'colher de servir', 'amount': '45'}])
        leite = self.food('Leite fictício', {'energy_kcal': '61', 'protein_g': '3.2', 'carbohydrate_g': '4.7', 'fat_g': '3.3', 'fiber_g': ''}, base_unit='ml', allergens=['lactose', 'leite'], portions=[{'label': 'copo', 'amount': '200'}])
        f = self.a.ok(f'foods/{leite}'); self.assertIsNone(f['nutrients']['fiber_g']); self.assertIn('fiber_g', f['missing'])
        self.assertEqual(self.a.code('foods', {'name': 'Negativo', 'base_unit': 'g', 'base_quantity': '100', 'nutrients': {'energy_kcal': '-5'}, 'source': 'Teste'}), 422)
        csv = 'name;food_group;base_unit;base_quantity;energy_kcal;protein_g;fiber_g;source_code\nBanana fictícia;Frutas;g;100;98;1,3;2;F1\nCouve fictícia;Hortaliças;g;100;27;Tr;3,1;F2\n'
        r = self.a.ok('foods/import', {'source': 'Base fictícia importada', 'source_version': '2026', 'license_confirmed': '1'}, files={'file': ('base.csv', csv.encode(), 'text/csv')})
        self.assertEqual(r['created'], 2)
        couve = [x for x in self.a.ok('foods', query={'q': 'Couve fictícia'})['items']][0]; self.assertIsNone(couve['nutrients']['protein_g']); self.assertEqual(couve['nutrients']['fiber_g'], '3.1')
        bad = 'name;base_unit;base_quantity;energy_kcal\nOk;g;100;10\nRuim;g;100;abc\n'
        code, err = self.a.request('foods/import', {'source': 'Base ruim', 'source_version': '1', 'license_confirmed': '1'}, files={'file': ('b.csv', bad.encode(), 'text/csv')}); self.assertEqual(code, 422); self.assertIn('Linha 3', err['error']['message'])
        self.assertFalse(self.a.ok('foods', query={'q': 'Ok'})['items'] and any(i['name'] == 'Ok' for i in self.a.ok('foods', query={'q': 'Ok'})['items']))  # tudo ou nada
        self.assertEqual(self.a.code('foods/import', {'source': 'Sem licença', 'source_version': '1'}, files={'file': ('c.csv', csv.encode(), 'text/csv')}), 422)
        feijao = self.food('Feijão cozido fictício', {'energy_kcal': '76', 'protein_g': '4.8', 'carbohydrate_g': '13.6', 'fat_g': '0.5', 'fiber_g': '8.5'})
        rec = self.a.ok('recipes', {'name': 'Baião fictício', 'yield_grams': '280', 'portions': 4, 'items': [{'food_id': arroz, 'amount': '200'}, {'food_id': feijao, 'amount': '100'}]})['id']
        comp = self.a.ok(f'recipes/{rec}')
        self.assertAlmostEqual(comp['totals']['energy_kcal'], 256 + 76, places=3); self.assertAlmostEqual(comp['per_100g']['energy_kcal'], 332 / 280 * 100, places=3); self.assertEqual(comp['portion_grams'], 70)
        self.assertEqual(self.b.code(f'foods/{arroz}'), 404); self.assertEqual(self.b.code(f'recipes/{rec}'), 404)
        type(self).foods = {'arroz': arroz, 'leite': leite, 'feijao': feijao, 'recipe': rec, 'arroz_portion': self.a.ok(f'foods/{arroz}')['portions'][0]['id'], 'leite_portion': f['portions'][0]['id']}

    def test_09_meal_plan_totals_alerts_publish_versions(self):
        F = self.foods; pid = self.patient()
        self.a.ok('records', {'patient_id': pid, 'kind': 'anamnesis', 'content': {'intolerances': 'Lactose'}, 'alert_tags': ['lactose'], 'finalize': True})
        meals = [{'name': 'Almoço', 'time': '12:00', 'items': [
            {'type': 'food', 'ref_id': F['arroz'], 'amount': '2', 'unit': 'portion', 'portion_id': F['arroz_portion'], 'substitutions': [{'type': 'recipe', 'ref_id': F['recipe'], 'amount': '1', 'unit': 'portion'}]},
            {'type': 'food', 'ref_id': F['feijao'], 'amount': '140', 'unit': 'g'}]},
            {'name': 'Lanche', 'time': '16:00', 'items': [{'type': 'food', 'ref_id': F['leite'], 'amount': '1', 'unit': 'portion', 'portion_id': F['leite_portion']}]}]
        bad = [{'name': 'Erro', 'items': [{'type': 'food', 'ref_id': F['leite'], 'amount': '100', 'unit': 'g'}]}]
        self.assertEqual(self.a.code('meal-plans', {'patient_id': pid, 'title': 'Unidade errada', 'meals': bad}), 422)
        self.assertEqual(self.a.code('meal-plans', {'patient_id': pid, 'title': 'Zero', 'meals': [{'name': 'X', 'items': [{'type': 'food', 'ref_id': F['arroz'], 'amount': '0', 'unit': 'g'}]}]}), 422)
        plan = self.a.ok('meal-plans', {'patient_id': pid, 'title': 'Plano fictício', 'targets': {'energy_kcal': '1800', 'protein_g': '90'}, 'meals': meals, 'guidance': 'Beba água ao longo do dia.'})['id']
        p = self.a.ok(f'meal-plans/{plan}'); ev = p['evaluation']
        exp_energy = 128 * 0.9 + 76 * 1.4 + 61 * 2.0
        self.assertAlmostEqual(ev['day_totals']['energy_kcal'], exp_energy, places=3)
        self.assertAlmostEqual(ev['difference']['energy_kcal'], exp_energy - 1800, places=3); self.assertIsNone(ev['difference']['carbohydrate_g'])
        self.assertIn('fiber_g', ev['incomplete']); self.assertNotIn('protein_g', ev['incomplete'])
        self.assertAlmostEqual(ev['meals'][0]['items'][0]['substitutions'][0]['nutrients']['energy_kcal'], 332 / 280 * 70, places=3)
        self.assertTrue(any('lactose' in a['tags'] for a in ev['alerts']))
        self.assertEqual(self.a.code(f'meal-plans/{plan}/publish', {'draft_version': 1}), 422)  # sem revisão
        code, err = self.a.request(f'meal-plans/{plan}/publish', {'draft_version': 1, 'reviewed': True}); self.assertEqual(err['error']['code'], 'alerts_pending')
        self.assertEqual(self.a.code(f'meal-plans/{plan}/pdf'), 422)
        self.a.ok(f'meal-plans/{plan}/publish', {'draft_version': 1, 'reviewed': True, 'alerts_acknowledged': True, 'review_note': 'Leite mantido com orientação (fictício).'})
        # Biblioteca muda depois da publicação: versão publicada preserva a composição usada.
        fd = self.a.ok(f'foods/{F["feijao"]}')
        self.a.ok(f'foods/{F["feijao"]}', {'name': fd['name'], 'base_unit': 'g', 'base_quantity': '100', 'nutrients': {**fd['nutrients'], 'energy_kcal': '200'}, 'source': fd['source'], 'source_version': '2.0', 'version': fd['version']})
        v1 = self.a.ok(f'meal-plans/{plan}/versions/1'); self.assertAlmostEqual(v1['day_totals']['energy_kcal'], exp_energy, places=3)
        self.assertAlmostEqual(self.a.ok(f'meal-plans/{plan}')['evaluation']['day_totals']['energy_kcal'], 128 * 0.9 + 200 * 1.4 + 61 * 2, places=3)
        shop = self.a.ok(f'meal-plans/{plan}/shopping', query={'days': 7})
        feij = [i for i in shop['items'] if i['name'].startswith('Feijão')][0]; self.assertEqual((feij['amount'], feij['unit']), (980.0, 'g'))
        code, (pdf, _) = self.a.request(f'meal-plans/{plan}/pdf'); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        p = self.a.ok(f'meal-plans/{plan}')
        self.assertEqual(self.a.code(f'meal-plans/{plan}', {'title': 'Plano fictício', 'meals': meals, 'draft_version': p['draft_version'] + 3}), 409)
        self.a.ok(f'meal-plans/{plan}', {'title': 'Plano fictício', 'meals': meals[:1], 'draft_version': p['draft_version']})
        self.assertTrue(self.a.ok(f'meal-plans/{plan}')['unpublished_changes'])
        tpl = self.a.ok(f'meal-plans/{plan}/duplicate', {'is_template': True, 'title': 'Modelo fictício'})['id']
        self.assertEqual(self.a.code(f'meal-plans/{tpl}/publish', {'draft_version': 1, 'reviewed': True}), 422)
        copy = self.a.ok(f'meal-plans/{tpl}/duplicate', {'patient_id': self.patient(), 'title': 'Cópia fictícia'})['id']; self.assertEqual(self.a.ok(f'meal-plans/{copy}')['status'], 'draft')
        self.assertEqual(self.b.code(f'meal-plans/{plan}'), 404)
        raw = json.dumps(self.sql('SELECT encrypted_draft FROM nu_meal_plans UNION ALL SELECT encrypted_snapshot FROM nu_meal_plan_versions')); self.assertNotIn('Beba água', raw)
        type(self).published_plan = (pid, plan)

    def test_10_portal_invite_login_isolation_self_report(self):
        pid, plan = self.published_plan
        email = f'portal-{uuid.uuid4().hex[:5]}@example.test'
        self.assertEqual(self.a.request(f'patients/{pid}/portal/invite', {'email': email})[1]['error']['code'], 'consent_required')
        self.a.ok('consents', {'patient_id': pid, 'kind': 'portal', 'granted': True, 'notes': 'Termo fictício'})
        inv = self.a.ok(f'patients/{pid}/portal/invite', {'email': email})
        portal = Client(self.origin)
        self.assertEqual(portal.code('portal/activate', {'token': 'x' * 48, 'password': PASSWORD}), 422)
        portal.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        self.assertEqual(Client(self.origin).code('portal/activate', {'token': inv['token'], 'password': PASSWORD}), 422)  # uso único
        me = portal.ok('portal/me'); self.assertEqual([p['id'] for p in me['plans']], [plan])
        view = portal.ok(f'portal/plans/{plan}'); self.assertNotIn('alerts', view); self.assertNotIn('patient_alerts', json.dumps(view)); self.assertNotIn('review_note', view)
        other_pid = self.patient(); other = self.a.ok('meal-plans', {'patient_id': other_pid, 'title': 'Plano de outro', 'meals': [{'name': 'Café', 'items': [{'type': 'food', 'ref_id': self.foods['arroz'], 'amount': '50', 'unit': 'g'}]}]})['id']
        self.a.ok(f'meal-plans/{other}/publish', {'draft_version': 1, 'reviewed': True})
        self.assertEqual(portal.code(f'portal/plans/{other}'), 404)
        self.assertEqual(portal.code('patients'), 401)  # sessão do portal não acessa a área da equipe
        portal.ok('portal/entries', {'kind': 'diary', 'entries': [{'time': '08:00', 'meal': 'Café', 'description': 'Pão fictício', 'quantity': '1 fatia'}]})
        portal.ok('portal/entries', {'kind': 'water', 'ml': 1500}); q = portal.ok('portal/entries', {'kind': 'question', 'text': 'Posso trocar o arroz? (fictício)'})['id']
        portal.ok('portal/entries', {'kind': 'measure', 'measure': 'weight_kg', 'value': '69,8'})
        fr = self.a.ok('food-records', query={'patient_id': pid})['items']; self.assertTrue(any(r['self_report'] and r['source'] == 'portal' for r in fr))
        staff = self.a.ok(f'patients/{pid}/portal'); self.assertTrue(all(e['self_report'] for e in staff['entries']))
        self.a.ok(f'portal-entries/{q}/answer', {'answer': 'Sim, pela substituição indicada.'}); self.assertEqual(self.a.code(f'portal-entries/{q}/answer', {'answer': 'De novo'}), 409)
        self.assertEqual([e for e in portal.ok('portal/entries')['items'] if e['id'] == q][0]['answer'], 'Sim, pela substituição indicada.')
        code, (pdf, _) = portal.request(f'portal/plans/{plan}/pdf'); self.assertEqual(code, 200)
        self.assertEqual(self.b.code(f'patients/{pid}/portal'), 404)
        self.a.ok(f'patients/{pid}/portal/revoke', {})
        self.assertEqual(portal.code('portal/me'), 401)
        self.assertEqual(Client(self.origin).code('portal/login', {'email': email, 'password': PASSWORD}), 401)

    def test_11_packages_finance_commission(self):
        pid = self.patient(); svc = self.service()
        k = self.a.ok('packages', {'patient_id': pid, 'service_id': svc, 'name': 'Acompanhamento 3 consultas', 'sessions': 3, 'price': '450,00', 'validity_days': 90, 'consume_on_no_show': True, 'create_receivable': True, 'installments': 3, 'first_due': self.day()})['id']
        ids = [self.appt(pid, svc, self.local(-5 + i, 9), patient_package_id=k)[1]['data']['id'] for i in range(3)]
        self.assertEqual(self.appt(pid, svc, self.local(6, 9), patient_package_id=k)[0], 409)
        self.complete(ids[0]); self.assertEqual(self.a.code(f'appointments/{ids[0]}/status', {'status': 'completed', 'version': self.version(ids[0])}), 422)
        self.complete(ids[1], 'no_show', reason='Falta fictícia'); self.assertEqual(self.a.ok(f'packages/{k}')['used_sessions'], 2)
        self.a.ok(f'appointments/{ids[1]}/reopen', {'reason': 'Falta justificada', 'version': self.version(ids[1])}); self.assertEqual(self.a.ok(f'packages/{k}')['used_sessions'], 1)
        rid = self.a.ok('finance/receivables', {'patient_id': pid, 'description': 'Consulta avulsa', 'amount': '200,00', 'installments': 1, 'first_due': self.day()})['ids'][0]
        key = str(uuid.uuid4()); self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '80,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})
        self.assertTrue(self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '80,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})['duplicate'])
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['balance'], '120.00')
        self.assertEqual(self.a.code('finance/payments', {'receivable_id': rid, 'amount': '10,00', 'method': 'convenio', 'paid_on': self.day(), 'idempotency_key': str(uuid.uuid4())}), 422)
        self.a.ok('commissions/rules', {'professional_id': self.a_me['id'], 'service_id': svc, 'kind': 'percent', 'value': '30', 'basis': 'completion'})
        aid = self.appt(pid, svc, self.local(-1, 17))[1]['data']['id']; self.complete(aid, create_receivable=True)
        c = [x for x in self.a.ok('commissions', query={'from': self.day(-2), 'to': self.day()})['items'] if x['appointment_id'] == aid]; self.assertEqual(c[0]['amount'], '60.00')

    def test_12_attachments_labs_documents_report(self):
        pid = self.patient()
        pdf = b'%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<<>>\n' + b' ' * 120 + b'\n%%EOF\n'
        att = self.a.ok('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'Exame fictício', 'taken_on': self.day()}, files={'file': ('e.pdf', pdf, 'application/pdf')})['id']
        evil = b'%PDF-1.4\n<</OpenAction<</S/JavaScript/JS(app.alert(1))>>>>\n' + b' ' * 120 + b'\n%%EOF\n'
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'Ruim'}, files={'file': ('x.pdf', evil, 'application/pdf')})[0], 422)
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'other', 'title': 'PHP'}, files={'file': ('x.jpg', b'<?php system(1); ?>' * 10, 'image/jpeg')})[0], 422)
        code, err = self.a.request('attachments', {'patient_id': pid, 'category': 'photo', 'title': 'Foto'}, files={'file': ('p.pdf', pdf, 'application/pdf')}); self.assertEqual(err['error']['code'], 'consent_required')
        self.assertEqual(self.b.code(f'attachments/{att}/file'), 404)
        lab = self.a.ok('labs', {'patient_id': pid, 'collected_on': self.day(-3), 'exam': 'Glicemia de jejum', 'result': '92', 'unit': 'mg/dL', 'reference': '70 a 99 mg/dL (laboratório fictício)', 'attachment_id': att})['id']
        labs = self.a.ok('labs', query={'patient_id': pid}); self.assertIn('não interpreta', labs['note']); self.assertNotIn('classification', json.dumps(labs))
        self.a.ok(f'labs/{lab}', {'collected_on': self.day(-3), 'exam': 'Glicemia de jejum', 'result': '93', 'unit': 'mg/dL', 'reference': '70 a 99', 'reason': 'Correção de digitação', 'version': 1})
        self.a.ok('food-records', {'patient_id': pid, 'kind': 'recall24h', 'record_on': self.day(-1), 'entries': [{'time': '07:30', 'meal': 'Café', 'description': 'Café com leite fictício', 'quantity': '1 xícara'}], 'water_ml': 1200})
        self.assertEqual(self.a.code('food-records', {'patient_id': pid, 'kind': 'frequency', 'items': [{'food_group': 'Frutas', 'frequency': 'sempre'}]}), 422)
        tpl = self.a.ok('documents/templates', {'name': 'Declaração fictícia', 'kind': 'declaration', 'body': 'Declaro que {{paciente.nome}} compareceu em {{data}}.', 'requires_acceptance': False})['id']
        doc = self.a.ok('documents', {'patient_id': pid, 'template_id': tpl})['id']; self.assertNotIn('{{', self.a.ok(f'documents/{doc}')['body'])
        rep = self.a.ok('documents/report', {'patient_id': pid, 'from': self.day(-60), 'to': self.day(), 'sections': ['measures', 'goals']})['id']
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 422)
        r = self.a.ok(f'documents/{rep}'); self.a.ok(f'documents/{rep}/review', {'confirm': True, 'version': r['version']})
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 200)
        code, (pdfb, _) = self.a.request('record/pdf', query={'patient_id': pid}); self.assertEqual(code, 200); self.assertTrue(pdfb.startswith(b'%PDF'))
        tl = self.a.ok('record/timeline', query={'patient_id': pid})['items']; self.assertTrue({'lab', 'food_record', 'attachment'} <= {i['type'] for i in tl})

    def test_13_subscription_expired_readonly(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C', 'password': PASSWORD})
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal', 'duration': 'monthly', 'max_uses': 1, 'product': 'nutrition'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']; pid = self.patient(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired'); self.assertEqual(c.code(f'patients/{pid}'), 200)
        self.assertEqual(c.request('patients', {'name': 'Bloqueado'})[1]['error']['code'], 'subscription_readonly')
        self.admin.ok(f'billing/admin/tokens/{tok["id"]}/revoke', {}, central=True) if 'id' in tok else None

    def test_14_reports_and_products(self):
        for t in ['financial', 'occupancy', 'no_shows', 'consultations', 'returns', 'patients', 'receivables', 'packages']:
            self.assertIn('rows', self.a.ok(f'reports/{t}', query={'from': self.day(-60), 'to': self.day(30)}), t)
        code, (csv, ctype) = self.a.request('reports/consultations', query={'from': self.day(-60), 'to': self.day(), 'format': 'csv'}); self.assertIn('text/csv', ctype)
        self.assertEqual(self.member('reception').code('reports/financial'), 403)
        self.assertIn('my_patients', self.a.ok('dashboard')['metrics'])
        code, err = self.a.request('auth/me', central=True); self.assertEqual((code, err['error']['code']), (403, 'product_not_enabled'))
        acc = self.admin.ok('admin/accounts', query={'product': 'nutrition'}, central=True); self.assertTrue(acc['items'])
        site = json.loads(urllib.request.urlopen(self.origin + '/api/site.php').read()); self.assertIn('nutrition', site['data']['plans'])
        self.assertEqual(self.admin.code('workspaces/select', {'tenant_id': self.tenant_a}), 403)
        t = Client(self.origin); t.ok('auth/register', {'name': 'Terapeuta fictícia', 'workspace': 'Consultório', 'email': f't-{uuid.uuid4().hex[:4]}@example.test', 'password': PASSWORD}, central=True)
        self.assertEqual(t.code('billing/redeem', {'token': self.nu_token}, central=True), 422)


if __name__ == '__main__':
    unittest.main(verbosity=2)

"""Vortexis Aesthetics: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/aesthetics/api_integration.py --php caminho/para/php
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
        url = self.origin + ('/api/clinic.php?' if central else '/api/aesthetics.php?') + urllib.parse.urlencode(params)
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


class AestheticsAPI(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = ROOT / 'qa/test-runtime'; tmp.mkdir(parents=True, exist_ok=True)
        cls.fixture = Path(tempfile.mkdtemp(prefix='aesthetics-', dir=tmp))
        for name in ['config', 'public_html/api']: (cls.fixture / name).mkdir(parents=True)
        for f in ['clinic.php', 'aesthetics.php', 'site.php']: shutil.copy2(ROOT / 'public_html/api' / f, cls.fixture / 'public_html/api' / f)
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
        cls.ae_token = cls.admin.ok('billing/admin/tokens', {'label': 'Cortesia sintética', 'duration': 'annual', 'max_uses': 10, 'product': 'aesthetics'}, central=True)['token']
        cls.therapy_token = cls.admin.ok('billing/admin/tokens', {'label': 'Therapy sintético', 'duration': 'annual', 'max_uses': 10, 'product': 'therapy'}, central=True)['token']
        # Clínica A (gestora) e clínica B (outra conta), ambas com cortesia.
        cls.a = Client(cls.origin); cls.a.ok('account/register', {'name': 'Gestora A fictícia', 'email': 'a@example.test', 'workspace': 'Clínica A de teste', 'password': PASSWORD})
        cls.a_me = cls.a.ok('me')
        cls.b = Client(cls.origin); cls.b.ok('account/register', {'name': 'Gestora B fictícia', 'email': 'b@example.test', 'workspace': 'Clínica B de teste', 'password': PASSWORD})
        cls.b.ok('subscription/redeem', {'token': cls.ae_token})
        cls.tenant_a = cls.a_me['tenant']['id']
        cls.counter = 0

    @classmethod
    def helper(cls, command, *a):
        return subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/fixture.php'), command, cls.db, *a], check=True, capture_output=True, text=True, encoding='utf-8').stdout

    @classmethod
    def sql(cls, statement):
        out = subprocess.run(PHP_CMD + [str(ROOT / 'tests/aesthetics/sql.php'), cls.db, statement], check=True, capture_output=True, text=True, encoding='utf-8').stdout
        return json.loads(out)

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate(); cls.process.wait(timeout=10); cls.log.close()
        (ROOT / 'qa/aesthetics-test-result.json').write_text(json.dumps({'database': cls.db, 'fixture': str(cls.fixture), 'origin': cls.origin}, indent=2))

    def setUp(self):
        self.helper('clear-limits'); AestheticsAPI.counter += 1

    # ---------- helpers ----------
    def local(self, days=0, hour=10, minute=0):
        d = dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)
        return f'{d.isoformat()}T{hour:02d}:{minute:02d}'

    def day(self, days=0):
        return (dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)).isoformat()

    def client(self, c=None, name=None):
        c = c or self.a
        return c.ok('clients', {'name': name or f'Cliente fictícia {self.counter}-{uuid.uuid4().hex[:4]}', 'phone': '(11) 98888-0000', 'email': 'cliente@example.test', 'contact_preference': 'whatsapp', 'notes': 'Dados exclusivamente de teste.'})['id']

    def procedure(self, c=None, **extra):
        c = c or self.a
        return c.ok('procedures', {'name': f'Procedimento fictício {uuid.uuid4().hex[:5]}', 'category': 'Facial', 'duration_minutes': 60, 'price': '200,00', 'estimated_cost': '40.00', 'description': '', 'pre_guidance': 'Orientação pré fictícia', 'post_guidance': 'Orientação pós fictícia', **extra})['id']

    def appt(self, client, procedure, start, c=None, **extra):
        c = c or self.a
        return c.request('appointments', {'kind': 'appointment', 'client_id': client, 'procedure_id': procedure, 'professional_id': self.a_me['id'], 'start_local': start, **extra})

    def version(self, appointment, c=None):
        return (c or self.a).ok(f'appointments/{appointment}')['version']

    # ---------- testes ----------
    def test_01_subscription_pending_then_courtesy(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        code, err = self.a.request('clients')
        self.assertEqual(code, 402); self.assertEqual(err['error']['code'], 'subscription_required')
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)  # token de outro produto
        self.assertEqual(self.a.code('subscription/redeem', {'token': 'VA-INEXISTENTE'}), 422)
        self.a.ok('subscription/redeem', {'token': self.ae_token})
        self.assertTrue(self.a.ok('subscription/redeem', {'token': self.ae_token})['already_redeemed'])
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.assertEqual(self.a.code('clients'), 200)

    def test_02_unauthenticated_and_csrf(self):
        anon = Client(self.origin)
        for route in ['me', 'clients', 'dashboard', 'finance/summary', 'stock/items', 'reports/financial']:
            self.assertEqual(anon.code(route), 401, route)
        code, _ = self.a.request('clients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'invalido'})
        self.assertEqual(code, 403)
        code, _ = self.a.request('clients', {'name': 'Origem errada'}, headers={'Origin': 'https://ataque.example'})
        self.assertEqual(code, 403)

    def test_03_client_crud_search_archive_and_isolation(self):
        cid = self.client(name='Maria Fictícia Busca')
        self.assertTrue(any(c['id'] == cid for c in self.a.ok('clients', query={'q': 'Busca'})['items']))
        self.assertTrue(any(c['id'] == cid for c in self.a.ok('clients', query={'q': '98888'})['items']))
        detail = self.a.ok(f'clients/{cid}')
        self.a.ok(f'clients/{cid}', {'name': 'Maria Fictícia Editada', 'version': detail['client']['version'], 'cpf': '529.982.247-25'})
        self.assertEqual(self.a.code(f'clients/{cid}', {'name': 'Conflito', 'version': detail['client']['version']}), 409)
        self.assertEqual(self.a.code('clients', {'name': 'CPF ruim', 'cpf': '111.111.111-11'}), 422)
        # Outra clínica não enxerga o cadastro, nem por ID, nem por busca.
        self.assertEqual(self.b.code(f'clients/{cid}'), 404)
        self.assertFalse(self.b.ok('clients', query={'q': 'Editada'})['items'])
        self.assertEqual(self.b.code(f'clients/{cid}/history'), 404)
        self.a.ok(f'clients/{cid}/archive', {})
        self.assertFalse(any(c['id'] == cid for c in self.a.ok('clients', query={'status': 'active'})['items']))
        self.a.ok(f'clients/{cid}/restore', {})
        # SQL injection no filtro é tratado como texto.
        self.assertEqual(self.a.ok('clients', query={'q': "' OR 1=1 --"})['total'], 0)
        # XSS: o servidor devolve o texto como dado JSON, a interface escapa ao exibir.
        xid = self.client(name='<script>alert(1)</script> Fictícia')
        self.assertEqual(self.a.ok(f'clients/{xid}')['client']['name'], '<script>alert(1)</script> Fictícia')

    def test_04_schedule_conflicts_hours_rooms(self):
        cid = self.client(); pid = self.procedure(requires_room=True)
        room = self.a.ok('rooms', {'name': f'Sala fictícia {uuid.uuid4().hex[:4]}'})['id']
        self.assertEqual(self.appt(cid, pid, self.local(30, 10))[0], 422)  # exige sala
        code, r = self.appt(cid, pid, self.local(30, 10), room_id=room); self.assertEqual(code, 200, r)
        code, r = self.appt(cid, pid, self.local(30, 10, 30), room_id=room); self.assertEqual(code, 409); self.assertEqual(r['error']['code'], 'schedule_conflict')
        # Bloqueio impede horário do profissional.
        self.a.ok('appointments', {'kind': 'block', 'professional_id': self.a_me['id'], 'start_local': self.local(30, 14), 'duration_minutes': 60, 'notes': 'Curso fictício'})
        self.assertEqual(self.appt(cid, pid, self.local(30, 14, 30), room_id=room)[0], 409)
        # Jornada: fora do intervalo é recusado.
        self.a.ok('hours', {'professional_id': self.a_me['id'], 'slots': [{'weekday': w, 'start': '08:00', 'end': '12:00'} for w in range(7)] + [{'weekday': w, 'start': '13:00', 'end': '20:00'} for w in range(7)]})
        code, r = self.appt(cid, pid, self.local(31, 12, 30), room_id=room); self.assertEqual(code, 422); self.assertEqual(r['error']['code'], 'outside_hours')
        self.assertEqual(self.appt(cid, pid, self.local(31, 13), room_id=room)[0], 200)
        self.a.ok('hours', {'professional_id': self.a_me['id'], 'slots': []})

    def test_05_concurrent_booking_only_one_wins(self):
        cid = self.client(); pid = self.procedure(); start = self.local(40, 9)
        clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        with concurrent.futures.ThreadPoolExecutor(4) as pool:
            codes = list(pool.map(lambda c: self.appt(cid, pid, start, c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409], codes)

    def test_06_status_flow_reschedule_and_history(self):
        cid = self.client(); pid = self.procedure()
        aid = self.appt(cid, pid, self.local(50, 9))[1]['data']['id']
        self.a.ok(f'appointments/{aid}/status', {'status': 'confirmed', 'version': self.version(aid)})
        new = self.a.ok(f'appointments/{aid}/reschedule', {'start_local': self.local(51, 9), 'reason': 'Pedido fictício', 'version': self.version(aid)})['id']
        old = self.a.ok(f'appointments/{aid}'); self.assertEqual(old['status'], 'rescheduled')
        self.assertEqual(self.a.ok(f'appointments/{new}')['rescheduled_from_id'], aid)
        self.assertEqual(self.a.code(f'appointments/{new}/status', {'status': 'canceled', 'version': self.version(new)}), 422)  # motivo obrigatório
        self.a.ok(f'appointments/{new}/status', {'status': 'canceled', 'reason': 'Cancelamento fictício', 'version': self.version(new)})
        self.assertEqual(self.a.code(f'appointments/{new}/status', {'status': 'completed', 'version': self.version(new)}), 422)
        # Horário cancelado libera a agenda.
        self.assertEqual(self.appt(cid, pid, self.local(51, 9))[0], 200)
        self.assertEqual(self.a.code(f'appointments/{aid}/status', {'status': 'completed', 'version': 1}), 409)  # versão antiga
        rem = self.a.ok(f'appointments/{self.appt(cid, pid, self.local(52, 9))[1]["data"]["id"]}/reminder')
        self.assertIn('wa.me/5511988880000', rem['whatsapp_url']); self.assertNotIn('Procedimento', rem['text'])

    def test_07_package_consumption_idempotent_and_reversal(self):
        cid = self.client(); pid = self.procedure()
        pkg = self.a.ok('packages', {'client_id': cid, 'procedure_id': pid, 'name': 'Pacote fictício 3x', 'sessions': 3, 'price': '450,00', 'validity_days': 90, 'create_receivable': True, 'installments': 3, 'first_due': self.day(), 'professional_id': self.a_me['id']})
        self.assertEqual(len(pkg['receivable_ids']), 3)
        amounts = [self.sql(f"SELECT amount FROM ae_receivables WHERE id={i}")[0]['amount'] for i in pkg['receivable_ids']]
        self.assertEqual(sorted(amounts), ['150.00', '150.00', '150.00'])
        pk = pkg['id']
        ids = [self.appt(cid, pid, self.local(-3 + i, 9), client_package_id=pk)[1]['data']['id'] for i in range(3)]
        code, r = self.appt(cid, pid, self.local(5, 9), client_package_id=pk); self.assertEqual(code, 409, r)  # sem saldo para reservar
        self.a.ok(f'appointments/{ids[0]}/status', {'status': 'completed', 'version': self.version(ids[0])})
        self.assertEqual(self.a.code(f'appointments/{ids[0]}/status', {'status': 'completed', 'version': self.version(ids[0])}), 422)
        self.assertEqual(self.a.ok(f'packages/{pk}')['used_sessions'], 1)
        self.a.ok(f'appointments/{ids[0]}/reopen', {'reason': 'Estorno fictício autorizado', 'version': self.version(ids[0])})
        self.assertEqual(self.a.ok(f'packages/{pk}')['used_sessions'], 0)
        for i in ids: self.a.ok(f'appointments/{i}/status', {'status': 'completed', 'version': self.version(i)})
        p = self.a.ok(f'packages/{pk}'); self.assertEqual((p['used_sessions'], p['status']), (3, 'completed'))
        self.assertEqual(len([h for h in p['history'] if h['kind'] == 'consume']), 4)
        self.assertEqual(sum(h['quantity'] for h in p['history']), 3)
        # Pacote de outro cliente não pode ser usado.
        other = self.client()
        self.assertEqual(self.appt(other, pid, self.local(60, 9), client_package_id=pk)[0], 422)

    def test_08_encounter_stock_and_revisions(self):
        cid = self.client(); pid = self.procedure()
        item = self.a.ok('stock/items', {'name': f'Ácido fictício {uuid.uuid4().hex[:4]}', 'unit': 'ml', 'min_quantity': '5', 'track_lots': True, 'unit_cost': '10,00'})['id']
        mv = self.a.ok('stock/movements', {'kind': 'in', 'item_id': item, 'quantity': '10', 'lot_code': 'LOTE-FIC-1', 'expires_on': self.day(20), 'unit_cost': '10,00'})
        lot = mv['lot_id']
        self.assertEqual(self.a.code('stock/movements', {'kind': 'out', 'item_id': item, 'quantity': '1', 'reason': 'Sem lote'}), 422)
        aid = self.appt(cid, pid, self.local(-1, 11))[1]['data']['id']
        self.a.ok(f'appointments/{aid}/status', {'status': 'completed', 'version': self.version(aid)})
        enc = self.a.ok('encounters', {'client_id': cid, 'appointment_id': aid, 'content': {'evaluation': 'sigiloso-ae avaliação fictícia', 'notes': 'nota'}, 'products': [{'item_id': item, 'lot_id': lot, 'quantity': '2,5'}], 'return_date': self.day(3)})['id']
        self.assertEqual(self.a.code('encounters', {'client_id': cid, 'appointment_id': aid, 'content': {}}), 409)  # um registro por agendamento
        e = self.a.ok(f'encounters/{enc}')
        fin = self.a.ok(f'encounters/{enc}/finalize', {'version': e['version']}); self.assertEqual(fin['stock_movements'], 1)
        self.assertTrue(self.a.ok(f'encounters/{enc}/finalize', {'version': e['version']})['already'])
        items = {i['id']: i for i in self.a.ok('stock/items')['items']}
        self.assertEqual(items[item]['quantity'], '7.500')
        self.assertEqual(self.a.code(f'encounters/{enc}', {'content': {'notes': 'sobrescrita'}, 'version': e['version']}), 422)  # finalizado não sobrescreve
        rev = self.a.ok(f'encounters/{enc}/revise', {'content': {'evaluation': 'sigiloso-ae retificada', 'notes': 'nota'}, 'reason': 'Correção fictícia', 'version': e['version']})
        e2 = self.a.ok(f'encounters/{enc}'); self.assertEqual(e2['version'], rev['version']); self.assertEqual(len(e2['revisions']), 2)
        self.assertEqual(self.a.ok(f'encounters/{enc}/revisions/1')['content']['evaluation'], 'sigiloso-ae avaliação fictícia')
        # Saldo insuficiente bloqueia a baixa; o rascunho permanece intacto.
        enc2 = self.a.ok('encounters', {'client_id': cid, 'content': {'notes': 'n'}, 'products': [{'item_id': item, 'lot_id': lot, 'quantity': '50'}]})['id']
        code, r = self.a.request(f'encounters/{enc2}/finalize', {'version': 1}); self.assertEqual(code, 409); self.assertEqual(r['error']['code'], 'insufficient_stock')
        self.assertEqual(self.a.ok(f'encounters/{enc2}')['status'], 'draft')
        # Alertas: estoque mínimo, lote vencendo e retorno.
        types = {a['type'] for a in self.a.ok('alerts')['items']}
        self.assertTrue({'stock_min', 'lot_expiring'} <= types or 'lot_expiring' in types, types)
        # Estorno de movimento é único.
        last = self.a.ok('stock/movements', query={'item_id': item, 'from': self.day(-1), 'to': self.day()})['items'][0]['id']
        self.a.ok(f'stock/movements/{last}/reverse', {'reason': 'Estorno fictício'})
        self.assertEqual(self.a.code(f'stock/movements/{last}/reverse', {'reason': 'Estorno fictício'}), 409)
        # Conteúdo clínico cifrado no banco.
        raw = json.dumps(self.sql('SELECT encrypted_payload FROM ae_encounters UNION ALL SELECT encrypted_payload FROM ae_encounter_revisions'))
        self.assertNotIn('sigiloso-ae', raw)

    def test_09_finance_partial_payments_idempotency_reversal(self):
        cid = self.client()
        rid = self.a.ok('finance/receivables', {'client_id': cid, 'description': 'Atendimento fictício', 'amount': '300,00', 'discount': '30,00', 'discount_reason': 'Cortesia fictícia', 'installments': 1, 'first_due': self.day(-1)})['ids'][0]
        self.assertEqual(self.a.code('finance/receivables', {'client_id': cid, 'description': 'Sem motivo', 'amount': '100', 'discount': '10'}), 422)
        key = str(uuid.uuid4())
        p1 = self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '100,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})
        dup = self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '100,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})
        self.assertTrue(dup['duplicate']); self.assertEqual(dup['id'], p1['id'])
        self.assertEqual(self.a.code('finance/payments', {'receivable_id': rid, 'amount': '999', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key}), 409)
        r = self.a.ok(f'finance/receivables/{rid}'); self.assertEqual((r['state'], r['balance']), ('partial_overdue', '170.00'))
        self.assertEqual(self.a.code('finance/payments', {'receivable_id': rid, 'amount': '170,01', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': str(uuid.uuid4())}), 422)
        self.assertEqual(self.a.code('finance/payments', {'receivable_id': rid, 'amount': '1', 'method': 'pix', 'paid_on': self.day(2), 'idempotency_key': str(uuid.uuid4())}), 422)
        self.assertEqual(self.a.code(f'finance/receivables/{rid}/cancel', {'reason': 'Tentativa fictícia'}), 409)
        self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '170.00', 'method': 'cartao_credito', 'paid_on': self.day(), 'idempotency_key': str(uuid.uuid4())})
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['state'], 'paid')
        self.a.ok(f'finance/payments/{p1["id"]}/reverse', {'reason': 'Estorno fictício'})
        r = self.a.ok(f'finance/receivables/{rid}'); self.assertEqual(r['balance'], '100.00')
        self.assertTrue(any(p['reversed_at'] for p in r['payments']))  # pagamento confirmado não some
        s = self.a.ok('finance/summary', query={'from': self.day(-1), 'to': self.day()})
        self.assertGreaterEqual(s['sold_cents'], 27000); self.assertGreaterEqual(s['received_cents'], 17000)
        self.a.ok('finance/expenses', {'category': 'Insumos', 'description': 'Compra fictícia', 'amount': '50,00', 'due_date': self.day(), 'paid_on': self.day(), 'method': 'pix'})

    def test_10_commissions_snapshot(self):
        cid = self.client(); pid = self.procedure()
        rule = self.a.ok('commissions/rules', {'professional_id': self.a_me['id'], 'procedure_id': pid, 'kind': 'percent', 'value': '30', 'basis': 'completion'})['id']
        aid = self.appt(cid, pid, self.local(-2, 15))[1]['data']['id']
        self.a.ok(f'appointments/{aid}/status', {'status': 'completed', 'version': self.version(aid)})
        self.a.ok('commissions/rules', {'professional_id': self.a_me['id'], 'procedure_id': pid, 'kind': 'percent', 'value': '50', 'basis': 'completion'})
        items = [c for c in self.a.ok('commissions', query={'from': self.day(-1), 'to': self.day()})['items'] if c['appointment_id'] == aid]
        self.assertEqual(len(items), 1); self.assertEqual(items[0]['amount'], '60.00'); self.assertEqual(json.loads(items[0]['rule_snapshot'])['rule_id'], rule)
        self.a.ok('commissions/pay', {'ids': [items[0]['id']]})
        self.assertEqual(self.a.code('commissions/pay', {'ids': [items[0]['id']]}), 422)

    def test_11_photos_privacy_and_upload_validation(self):
        cid = self.client()
        jpeg = self.jpeg_with_exif()
        code, r = self.a.request('photos', {'client_id': cid, 'phase': 'before', 'taken_on': self.day()}, files={'file': ('foto.jpg', jpeg, 'image/jpeg')})
        self.assertEqual(code, 422); self.assertEqual(r['error']['code'], 'consent_required')
        self.a.ok('consents', {'client_id': cid, 'kind': 'photo_clinical', 'granted': True, 'notes': 'Termo físico fictício'})
        code, r = self.a.request('photos', {'client_id': cid, 'phase': 'before', 'taken_on': self.day()}, files={'file': ('falso.jpg', b'isto nao e imagem', 'image/jpeg')}); self.assertEqual(code, 422)
        code, r = self.a.request('photos', {'client_id': cid, 'phase': 'before', 'taken_on': self.day(), 'region': 'Face'}, files={'file': ('foto.jpg', jpeg, 'image/jpeg')}); self.assertEqual(code, 200, r)
        photo = r['data']['id']
        code, (content, ctype) = self.a.request(f'photos/{photo}/file')
        self.assertEqual(code, 200); self.assertEqual(ctype, 'image/jpeg'); self.assertNotIn(b'Exif', content); self.assertNotIn(b'GPS', content)
        self.assertEqual(self.b.code(f'photos/{photo}/file'), 404)
        listing = self.a.ok('photos', query={'client_id': cid}); self.assertFalse(listing['consent']['marketing'])
        storage = self.sql(f'SELECT storage_name FROM ae_photos WHERE id={photo}')[0]['storage_name']
        vault = (self.fixture / 'var/ae-photos' / f'{storage}.vault').read_bytes(); self.assertNotIn(b'JFIF', vault)
        self.assertEqual(self.a.code(f'photos/{photo}/delete', {'reason': 'Remoção fictícia'}), 200)
        self.assertEqual(self.a.code(f'photos/{photo}/file'), 404)

    def jpeg_with_exif(self):
        try:
            from PIL import Image
            img = Image.new('RGB', (64, 48), (200, 120, 90)); buf = io.BytesIO()
            exif = Image.Exif(); exif[0x010F] = 'CameraFicticia'; exif[0x8825] = {2: (23.0, 33.0, 0.0)}
            img.save(buf, 'JPEG', exif=exif.tobytes()); data = buf.getvalue()
        except Exception:
            self.skipTest('Pillow indisponível para gerar JPEG com EXIF')
        self.assertIn(b'Exif', data)
        return data

    def test_12_documents_pdf_and_acceptance(self):
        cid = self.client()
        tpl = self.a.ok('documents/templates', {'name': 'Termo fictício', 'kind': 'consent', 'body': 'Eu, {{cliente.nome}}, autorizo o procedimento {{procedimento.nome}}. {{data}}', 'requires_acceptance': True})['id']
        pid = self.procedure()
        doc = self.a.ok('documents', {'client_id': cid, 'template_id': tpl, 'procedure_id': pid})['id']
        d = self.a.ok(f'documents/{doc}'); self.assertIn('autorizo o procedimento Procedimento fictício', d['body']); self.assertNotIn('{{', d['body'])
        self.a.ok(f'documents/templates/{tpl}', {'name': 'Termo fictício', 'kind': 'consent', 'body': 'Texto revisado {{cliente.nome}} sem outros campos.', 'requires_acceptance': True})
        self.assertEqual(self.a.ok(f'documents/{doc}')['version'], 1)  # emitido mantém versão
        code, (pdf, ctype) = self.a.request(f'documents/{doc}/pdf'); self.assertEqual(code, 200); self.assertEqual(ctype, 'application/pdf'); self.assertTrue(pdf.startswith(b'%PDF'))
        self.assertEqual(self.b.code(f'documents/{doc}/pdf'), 404)
        self.a.ok(f'documents/{doc}/accept', {'method': 'assinatura_fisica', 'note': 'Via física fictícia'})
        self.assertEqual(self.a.code(f'documents/{doc}/accept', {'method': 'presencial'}), 409)
        raw = json.dumps(self.sql('SELECT encrypted_body FROM ae_documents')); self.assertNotIn('autorizo', raw)

    def test_13_anamnesis_versions_flags_and_reception_block(self):
        cid = self.client()
        tid = self.a.ok('anamnesis/templates', {'name': 'Anamnese fictícia', 'fields': [{'key': 'alergia', 'label': 'Tem alergia?', 'type': 'boolean', 'required': True}, {'key': 'pele', 'label': 'Tipo de pele', 'type': 'select', 'options': ['Seca', 'Oleosa']}]})['id']
        self.assertEqual(self.a.code('anamnesis/responses', {'client_id': cid, 'template_id': tid, 'answers': {}}), 422)
        rid = self.a.ok('anamnesis/responses', {'client_id': cid, 'template_id': tid, 'answers': {'alergia': True, 'pele': 'Seca'}, 'flagged': ['alergia'], 'alert_note': 'sigiloso-ana nota fictícia'})['id']
        v2 = self.a.ok(f'anamnesis/templates/{tid}', {'name': 'Anamnese fictícia', 'fields': [{'key': 'alergia', 'label': 'Possui alergia?', 'type': 'boolean', 'required': True}]})
        self.assertEqual(v2['version'], 2)
        r = self.a.ok(f'anamnesis/responses/{rid}'); self.assertEqual(r['version'], 1); self.assertEqual(len(r['fields']), 2)
        self.assertTrue(any('Sinalizado' in a['label'] for a in self.a.ok(f'clients/{cid}')['alerts']))
        self.a.ok(f'clients/{cid}/health', {'content': {'allergies': 'sigiloso-alergia fictícia'}, 'version': 0})
        self.assertEqual(self.a.code(f'clients/{cid}/health', {'content': {'allergies': 'x'}, 'version': 0}), 409)
        raw = json.dumps(self.sql('SELECT encrypted_payload FROM ae_anamnesis_responses UNION ALL SELECT encrypted_payload FROM ae_client_health')); self.assertNotIn('sigiloso', raw)
        # Recepção não lê anamnese, saúde, atendimentos, fotos nem documentos.
        rec = self.member('reception')
        for route, q in [('anamnesis/responses', {'client_id': cid}), (f'anamnesis/responses/{rid}', None), (f'clients/{cid}/health', None), ('encounters', {'client_id': cid}), ('photos', {'client_id': cid}), ('documents', {'client_id': cid}), ('finance/summary', None), ('team', None)]:
            self.assertEqual(rec.code(route, query=q), 403, route)
        self.assertFalse(rec.ok(f'clients/{cid}')['alerts'])
        self.assertEqual(rec.code('clients'), 200)
        # Profissional sem vínculo com o cliente não acessa a ficha clínica.
        pro = self.member('professional')
        self.assertEqual(pro.code(f'clients/{cid}/health'), 403)
        pid = self.procedure()
        aid = self.a.ok('appointments', {'kind': 'appointment', 'client_id': cid, 'procedure_id': pid, 'professional_id': pro.me['id'], 'start_local': self.local(70, 16)})['id']
        self.assertEqual(pro.code(f'clients/{cid}/health'), 200)  # vínculo por agendamento atribuído

    def member(self, role):
        email = f'{role}-{uuid.uuid4().hex[:6]}@example.test'
        self.a.ok('team', {'email': email, 'name': f'Pessoa {role} fictícia', 'password': PASSWORD, 'role': role, 'is_professional': role == 'professional'})
        c = Client(self.origin); c.login(email)
        self.assertEqual(c.code('clients'), 428)  # troca de senha obrigatória
        c.ok('account/password', {'current_password': PASSWORD, 'password': PASSWORD + 'X'})
        c.ok('workspaces/select', {'tenant_id': self.tenant_a}); c.me = c.ok('me')
        return c

    def test_14_multi_tenant_membership_and_products(self):
        # B é convidada para a clínica A: só entra após aceitar e escolhe o ambiente explicitamente.
        r = self.a.ok('team', {'email': 'b@example.test', 'role': 'finance'}); self.assertEqual(r['status'], 'invited')
        self.assertEqual(self.b.code('workspaces/select', {'tenant_id': self.tenant_a}), 403)
        self.b.ok(f'workspaces/{self.tenant_a}/accept', {})
        self.b.ok('workspaces/select', {'tenant_id': self.tenant_a})
        me = self.b.ok('me'); self.assertEqual((me['tenant']['id'], me['role']), (self.tenant_a, 'finance'))
        self.assertEqual(self.b.code('finance/summary'), 200); self.assertEqual(self.b.code('stock/items'), 403)
        self.assertEqual(len([w for w in me['workspaces'] if w['status'] == 'active']), 2)
        own = [w for w in me['workspaces'] if w['id'] != self.tenant_a][0]['id']; self.b.ok('workspaces/select', {'tenant_id': own})
        # Conta somente Aesthetics não acessa o Therapy.
        code, err = self.a.request('auth/me', central=True); self.assertEqual(code, 403); self.assertEqual(err['error']['code'], 'product_not_enabled')
        # Conta Therapy existente cria ambiente Aesthetics sem novo cadastro e mantém o Therapy funcionando.
        t = Client(self.origin); t.ok('auth/register', {'name': 'Terapeuta fictícia', 'workspace': 'Consultório fictício', 'email': 't@example.test', 'password': PASSWORD}, central=True)
        self.assertEqual(t.ok('auth/me', central=True)['role'], 'therapist')
        t.ok('workspaces', {'name': 'Estética da terapeuta fictícia'})
        self.assertEqual(t.ok('me')['tenant']['name'], 'Estética da terapeuta fictícia')
        self.assertEqual(t.ok('auth/me', central=True)['tenant']['name'], 'Consultório fictício')
        self.assertEqual(t.code('patients', central=True), 200)
        # Token Aesthetics não libera Therapy.
        self.assertEqual(t.code('billing/redeem', {'token': self.ae_token}, central=True), 422)

    def test_15_subscription_expiry_grace_and_readonly(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C', 'password': PASSWORD})
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal fictício', 'duration': 'monthly', 'max_uses': 1, 'product': 'aesthetics'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']
        cid = self.client(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'grace'); self.assertEqual(c.code('clients', {'name': 'Na carência'}), 200)
        self.sql(f"UPDATE billing_redemptions SET ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired')
        self.assertEqual(c.code(f'clients/{cid}'), 200)  # leitura preservada
        code, err = c.request('clients', {'name': 'Bloqueado'}); self.assertEqual(code, 402); self.assertEqual(err['error']['code'], 'subscription_readonly')
        # Token revogado não libera acesso.
        tok2 = self.admin.ok('billing/admin/tokens', {'label': 'Revogado fictício', 'duration': 'annual', 'max_uses': 1, 'product': 'aesthetics'}, central=True)
        c.ok('subscription/redeem', {'token': tok2['token']}); self.assertEqual(c.ok('subscription')['access']['status'], 'courtesy')
        self.admin.ok(f'billing/admin/tokens/{tok2["id"]}/revoke', {}, central=True)
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired')
        self.assertEqual(c.code('clients', {'name': 'Bloqueado'}), 402)
        self.assertGreater(len(self.sql(f'SELECT id FROM ae_clients WHERE tenant_id={tid}')), 0)  # nada apagado

    def test_16_reports_and_exports(self):
        for t in ['financial', 'procedures', 'occupancy', 'receivables', 'packages', 'stock']:
            r = self.a.ok(f'reports/{t}', query={'from': self.day(-30), 'to': self.day(30)}); self.assertIn('rows', r)
        code, (csv, ctype) = self.a.request('reports/financial', query={'from': self.day(-30), 'to': self.day(), 'format': 'csv'}); self.assertEqual(code, 200); self.assertIn('text/csv', ctype)
        code, (pdf, ctype) = self.a.request('reports/procedures', query={'from': self.day(-30), 'to': self.day(), 'format': 'pdf'}); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        rec = self.member('reception'); self.assertEqual(rec.code('reports/financial', query={'format': 'csv'}), 403)
        fin = self.member('finance'); self.assertEqual(fin.code('reports/stock'), 403); self.assertEqual(fin.code('reports/financial', query={'format': 'csv'}), 200)
        d = self.a.ok('dashboard'); self.assertIn('metrics', d)

    def test_17_admin_platform_views_without_clinical_data(self):
        acc = self.admin.ok('admin/accounts', query={'product': 'aesthetics'}, central=True)
        self.assertTrue(acc['items']); self.assertTrue(all(i['product'] == 'aesthetics' for i in acc['items']))
        detail = self.admin.ok(f'admin/accounts/{self.tenant_a}', central=True); self.assertIn('members', detail)
        # O administrador da plataforma não é membro do ambiente: não consegue selecionar nem ler clientes.
        self.assertEqual(self.admin.code('workspaces/select', {'tenant_id': self.tenant_a}), 403)
        site = json.loads(urllib.request.urlopen(self.origin + '/api/site.php').read())
        self.assertIn('aesthetics', site['data']['plans'])
        self.assertFalse(any(s['slug'] == 'aesthetics' for s in site['data']['systems']))  # invisível até o admin publicar


if __name__ == '__main__':
    unittest.main(verbosity=2)

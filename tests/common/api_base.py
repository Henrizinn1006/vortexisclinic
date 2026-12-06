"""Base comum dos testes de API dos produtos integrados (Aesthetics, Physio, Nutrition, Dental...).

Sobe uma cópia do projeto em qa/test-runtime com banco descartável vortexis_v2_test_*, servidor PHP embutido,
administrador sintético e duas clínicas (A e B). Somente dados fictícios. Os testes antigos mantêm a própria cópia
destas classes; produtos novos devem herdar daqui.
"""
import argparse
import datetime as dt
import http.cookiejar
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
BRT = dt.timezone(dt.timedelta(hours=-3))


class Client:
    """Cliente HTTP com cookies, CSRF e Origin. api: arquivo da API do produto (ex.: dental.php)."""
    api = 'clinic.php'

    def __init__(self, origin, api=None):
        self.origin = origin; self.csrf = ''; self.api = api or Client.api
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.request('auth/session', central=True)

    def request(self, route, body=None, query=None, central=False, raw=None, headers=None, files=None):
        params = {'r': route, **(query or {})}
        extra = {'Origin': self.origin, 'X-CSRF-Token': self.csrf}
        data = None
        if files is not None:
            boundary = 'bnd' + uuid.uuid4().hex; parts = []
            for k, v in (body or {}).items(): parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
            for k, (name, content, mime) in files.items(): parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"; filename="{name}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + content + b'\r\n')
            parts.append(f'--{boundary}--\r\n'.encode()); data = b''.join(parts); extra['Content-Type'] = f'multipart/form-data; boundary={boundary}'
        elif body is not None or raw is not None:
            extra['Content-Type'] = 'application/json'; data = raw if raw is not None else json.dumps(body).encode()
        extra.update(headers or {})
        url = self.origin + '/api/' + ('clinic.php' if central else self.api) + '?' + urllib.parse.urlencode(params)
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

    def err(self, route, body=None, query=None, **kw):
        code, r = self.request(route, body, query, **kw)
        return code, (r.get('error', {}).get('code') if isinstance(r, dict) else None)

    def login(self, email, password=PASSWORD):
        return self.ok('auth/login', {'email': email, 'password': password}, central=True)


class SuiteAPITest(unittest.TestCase):
    """Defina PRODUCT (ex.: 'dental') e API (ex.: 'dental.php') na subclasse."""
    PRODUCT = ''
    API = ''

    @classmethod
    def setUpClass(cls):
        Client.api = cls.API
        tmp = ROOT / 'qa/test-runtime'; tmp.mkdir(parents=True, exist_ok=True)
        cls.fixture = Path(tempfile.mkdtemp(prefix=cls.PRODUCT + '-', dir=tmp))
        (cls.fixture / 'config').mkdir(parents=True)
        shutil.copytree(ROOT / 'public_html/api', cls.fixture / 'public_html/api')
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
        cls.token = cls.admin.ok('billing/admin/tokens', {'label': 'Cortesia sintética', 'duration': 'annual', 'max_uses': 10, 'product': cls.PRODUCT}, central=True)['token']
        cls.therapy_token = cls.admin.ok('billing/admin/tokens', {'label': 'Therapy sintético', 'duration': 'annual', 'max_uses': 10, 'product': 'therapy'}, central=True)['token']
        cls.a = Client(cls.origin); cls.a.ok('account/register', {'name': 'Gestora A fictícia', 'email': 'a@example.test', 'workspace': 'Clínica A de teste', 'password': PASSWORD})
        cls.a_me = cls.a.ok('me')
        cls.b = Client(cls.origin); cls.b.ok('account/register', {'name': 'Gestora B fictícia', 'email': 'b@example.test', 'workspace': 'Clínica B de teste', 'password': PASSWORD})
        cls.b.ok('subscription/redeem', {'token': cls.token})
        cls.tenant_a = cls.a_me['tenant']['id']
        cls.counter = 0

    @classmethod
    def helper(cls, command, *a):
        return subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/fixture.php'), command, cls.db, *a], check=True, capture_output=True, text=True, encoding='utf-8').stdout

    @classmethod
    def sql(cls, statement):
        out = subprocess.run(PHP_CMD + [str(ROOT / 'tests/common/sql.php'), cls.db, statement], check=True, capture_output=True, text=True, encoding='utf-8').stdout
        return json.loads(out)

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate(); cls.process.wait(timeout=10); cls.log.close()
        # Mantém qa/test-runtime enxuto: a cópia temporária é removida, salvo VORTEXIS_KEEP_FIXTURE=1 (depuração).
        if not os.environ.get('VORTEXIS_KEEP_FIXTURE'): shutil.rmtree(cls.fixture, ignore_errors=True)
        (ROOT / f'qa/{cls.PRODUCT}-test-result.json').write_text(json.dumps({'database': cls.db, 'fixture': str(cls.fixture), 'origin': cls.origin}, indent=2))

    def setUp(self):
        self.helper('clear-limits'); type(self).counter += 1

    def local(self, days=0, hour=10, minute=0):
        d = dt.datetime.now(BRT).date() + dt.timedelta(days=days)
        return f'{d.isoformat()}T{hour:02d}:{minute:02d}'

    def day(self, days=0):
        return (dt.datetime.now(BRT).date() + dt.timedelta(days=days)).isoformat()

    def weekday_offset(self, start, weekday):
        """Primeiro deslocamento (dias) >= start que cai no dia da semana ISO informado (1=segunda)."""
        n = start
        while dt.date.fromisoformat(self.day(n)).isoweekday() != weekday: n += 1
        return n

    def member(self, role, professional=None, extra=None):
        email = f'{role}-{uuid.uuid4().hex[:6]}@example.test'
        pro = bool(professional)
        self.a.ok('team', {'email': email, 'name': f'Pessoa {role} fictícia', 'password': PASSWORD, 'role': role, 'is_professional': pro, **(extra or {})})
        c = Client(self.origin); c.login(email)
        self.assertEqual(c.code('patients'), 428)
        c.ok('account/password', {'current_password': PASSWORD, 'password': PASSWORD + 'X'})
        c.ok('workspaces/select', {'tenant_id': self.tenant_a}); c.me = c.ok('me'); c.email = email
        return c

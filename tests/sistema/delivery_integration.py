"""Entrega por token: preflight, configuração e persistência em MySQL isolado."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
import api_integration as api
from api_integration import Client, ROOT, PHP_CMD, PASSWORD, day


class Delivery(unittest.TestCase):
    helper = classmethod(api.ClinicAPI.helper.__func__)
    tearDownClass = classmethod(api.ClinicAPI.tearDownClass.__func__)

    @classmethod
    def setUpClass(cls):
        api.ClinicAPI.setUpClass.__func__(cls)
        shutil.copy2(ROOT / 'scripts/preflight.php', cls.fixture / 'scripts/preflight.php')
        (cls.fixture / 'config/billing.php').write_text("<?php return ['enforce_access'=>true,'payments_enabled'=>false];")

    def preflight(self, *args):
        return subprocess.run(PHP_CMD + [str(self.fixture / 'scripts/preflight.php'), *args], capture_output=True, text=True, encoding='utf-8')

    def test_01_schema_and_token_mode(self):
        result = self.preflight('--token-only')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('tabelas, migrations', result.stdout)
        self.assertNotEqual(self.preflight('--production').returncode, 0)
        migration = self.fixture / 'migrations/005_admin_console.sql'
        original = migration.read_bytes()
        try:
            migration.write_bytes(original + b'\n-- changed fixture\n')
            result = self.preflight()
            self.assertNotEqual(result.returncode, 0)
            self.assertIn('Migration divergente', result.stderr)
        finally:
            migration.write_bytes(original)

    def test_02_lifetime_survives_login_and_server_restart(self):
        self.assertEqual(self.a.request('patients')[0], 402)
        token = self.admin.ok('billing/admin/tokens', {'duration': 'lifetime', 'label': 'Entrega sintética', 'max_uses': 1})
        self.a.ok('billing/redeem', {'token': token['token']})
        patient = self.a.ok('patients', {'name': 'Paciente de entrega fictício', 'start_date': day(), 'modality': 'online', 'session_price_cents': 15000, 'status': 'active'})['id']
        self.a.ok('auth/logout', {})
        self.process.terminate(); self.process.wait(timeout=10)
        type(self).process = subprocess.Popen(PHP_CMD + ['-S', f'127.0.0.1:{self.port}', '-t', str(self.fixture / 'public_html')], stdout=self.log, stderr=self.log, creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
        import socket, time
        for _ in range(80):
            try:
                with socket.create_connection(('127.0.0.1', self.port), timeout=.2): break
            except OSError: time.sleep(.05)
        client = Client(self.origin)
        client.ok('auth/login', {'email': 'a@example.test', 'password': PASSWORD})
        status = client.ok('billing/status')
        self.assertTrue(status['access']['active'])
        self.assertIsNone(status['access']['until'])
        self.assertEqual(status['access']['duration'], 'lifetime')
        self.assertFalse(status['checkout_available'])
        self.assertEqual(client.ok(f'patients/{patient}')['patient']['name'], 'Paciente de entrega fictício')
        self.assertEqual(self.b.request('billing/redeem', {'token': token['token']})[0], 422)

    def test_03_production_configuration_without_gateway(self):
        target = Path(tempfile.mkdtemp(prefix='configure-', dir=ROOT / 'qa/test-runtime'))
        (target / 'scripts').mkdir(parents=True); (target / 'config').mkdir()
        shutil.copy2(ROOT / 'scripts/configure.php', target / 'scripts/configure.php')
        for name in ['clinic.example.php', 'billing.example.php']:
            shutil.copy2(ROOT / 'config' / name, target / 'config' / name)
        data = {'origin': 'https://fixture.example.test', 'registration_enabled': True, 'token_only': True,
                'db': {'host': 'localhost', 'name': 'fixture', 'user': 'fixture', 'password': 'FicticiaSomenteTeste!'}}
        result = subprocess.run(PHP_CMD + [str(target / 'scripts/configure.php')], input=json.dumps(data), capture_output=True, text=True, encoding='utf-8')
        self.assertEqual(result.returncode, 0, result.stderr)
        probe = target / 'scripts/inspect.php'
        probe.write_text("<?php $c=require __DIR__.'/../config/clinic.php';$b=require __DIR__.'/../config/billing.php';echo json_encode(['environment'=>$c['environment'],'registration'=>$c['registration_enabled'],'key_bytes'=>strlen(base64_decode($c['keys']['k1'])),'enforced'=>$b['enforce_access'],'payments'=>$b['payments_enabled']]);")
        result = subprocess.run(PHP_CMD + [str(probe)], capture_output=True, text=True, check=True)
        self.assertEqual(json.loads(result.stdout), {'environment': 'production', 'registration': True, 'key_bytes': 32, 'enforced': True, 'payments': False})
        original = (target / 'config/clinic.php').read_bytes()
        again = subprocess.run(PHP_CMD + [str(target / 'scripts/configure.php')], input=json.dumps(data), capture_output=True, text=True)
        self.assertNotEqual(again.returncode, 0)
        self.assertEqual(original, (target / 'config/clinic.php').read_bytes())


    def test_04_existing_clinical_account_defaults_to_admin_after_invite(self):
        invite = self.admin.ok('admin/team/invite', {'name': 'Administrador com consultório', 'email': 'b@example.test'})
        token = invite['url'].split('/convite/')[-1] if '/convite/' in invite['url'] else invite['url'].split('#convite/')[-1]
        self.assertTrue(self.b.ok('auth/admin-invite-info', {'token': token})['existing_account'])
        self.b.ok('auth/admin-invite-accept', {'token': token, 'name': 'Administrador com consultório', 'password': PASSWORD})
        self.b.ok('auth/logout', {})
        self.b.ok('auth/login', {'email': 'b@example.test', 'password': PASSWORD})
        self.assertEqual(self.b.ok('auth/me')['role'], 'platform_admin')
        self.assertIsNone(self.b.ok('auth/me')['tenant'])
        self.assertIn('metrics', self.b.ok('admin/overview'))
        self.b.ok('auth/logout', {})
        self.b.ok('auth/login', {'email': 'b@example.test', 'password': PASSWORD, 'area': 'clinic'})
        self.assertEqual(self.b.ok('auth/me')['role'], 'therapist')

    def test_05_admin_uses_own_clinic_without_changing_admin_tab(self):
        self.a.ok('auth/login', {'email': 'a@example.test', 'password': PASSWORD})
        clinic = {'X-Clinic-Area': 'clinic'}
        central = {'X-Clinic-Area': 'admin'}
        code, own = self.b.request('auth/me', headers=clinic)
        self.assertEqual(code, 200)
        self.assertTrue(own['data']['is_platform_admin'])
        self.assertEqual(own['data']['role'], 'therapist')
        self.assertEqual(own['data']['billing']['source'], 'administrator')
        self.assertTrue(own['data']['billing']['active'])
        for route in ['patients', 'dashboard', 'appointments', 'finance', 'reports', 'settings']:
            self.assertEqual(self.b.request(route, headers=clinic)[0], 200, route)
        code, result = self.b.request('patients', {'name': 'Paciente fictício do administrador', 'start_date': day(), 'modality': 'online', 'session_price_cents': 0, 'status': 'active'}, headers=clinic)
        self.assertEqual(code, 200)
        patient = result['data']['id']
        self.assertEqual(self.a.request(f'patients/{patient}')[0], 404)
        self.assertEqual(self.b.request('admin/overview', headers=central)[0], 200)
        self.assertEqual(self.b.request('patients', headers=central)[0], 403)
        self.assertEqual(self.b.request('admin/overview', headers=clinic)[0], 403)
        self.assertEqual(self.a.request('admin/overview', headers=central)[0], 403)
        self.assertEqual(self.a.request('auth/clinic-workspace', {}, headers=central)[0], 403)
        code, first = self.admin.request('auth/clinic-workspace', {}, headers=clinic)
        self.assertEqual(code, 200)
        code, second = self.admin.request('auth/clinic-workspace', {}, headers=clinic)
        self.assertEqual((code, first['data']['tenant_id']), (200, second['data']['tenant_id']))
        self.assertEqual(self.admin.request('auth/me', headers=clinic)[1]['data']['role'], 'therapist')
        self.assertEqual(self.admin.request('auth/me', headers=central)[1]['data']['role'], 'platform_admin')
        self.admin.ok('admin/team/'+str(own['data']['id'])+'/remove', {})
        self.assertEqual(self.b.request('patients', headers=clinic)[0], 402)

if __name__ == '__main__': unittest.main(argv=['delivery_integration.py'], verbosity=2)

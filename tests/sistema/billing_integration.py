"""API PHP/MySQL isolada. Provedor representado por respostas sintéticas; sem cobranças externas."""
import base64
import concurrent.futures
import datetime as dt
import hashlib
import hmac
import json
import shutil
import subprocess
import unittest
import urllib.error
import urllib.request
import uuid
from api_integration import ClinicAPI, Client, ROOT, PHP_CMD, PASSWORD


class BillingAPI(unittest.TestCase):
    helper = classmethod(ClinicAPI.helper.__func__)
    tearDownClass = classmethod(ClinicAPI.tearDownClass.__func__)

    @classmethod
    def setUpClass(cls):
        ClinicAPI.setUpClass.__func__(cls)
        shutil.copy2(ROOT / 'public_html/api/mercadopago-webhook.php', cls.fixture / 'public_html/api/mercadopago-webhook.php')
        cls.billing_config = {'enforce_access': True, 'payments_enabled': False, 'monthly_cents': 4500, 'annual_cents': 40000,
                              'collector_id': '42', 'live_mode': False, 'webhook_secret': 'fixture-secret'}
        cls.write_config()

    @classmethod
    def write_config(cls):
        encoded = base64.b64encode(json.dumps(cls.billing_config).encode()).decode()
        (cls.fixture / 'config/billing.php').write_text("<?php return json_decode(base64_decode('" + encoded + "'),true);")

    @classmethod
    def fixture_call(cls, action, data=None):
        encoded = base64.b64encode(json.dumps(data or {}).encode()).decode()
        output = subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/billing_fixture.php'), str(cls.fixture), action, encoded], capture_output=True, text=True, encoding='utf-8', check=True)
        return json.loads(output.stdout) if output.stdout else None

    def setUp(self):
        self.helper('clear-limits')

    def token(self, duration='monthly', uses=1):
        return self.admin.ok('billing/admin/tokens', {'duration': duration, 'label': 'Token sintético', 'max_uses': uses})

    def test_01_access_gate_and_no_credentials(self):
        status = self.a.ok('billing/status')
        self.assertEqual([p['amount_cents'] for p in status['plans']], [4500, 40000])
        self.assertFalse(status['checkout_available'])
        self.assertFalse(status['access']['active'])
        for route in ['dashboard', 'patients', 'finance', 'settings', 'records', 'documents', 'reports', 'appointments']:
            self.assertEqual(self.a.request(route)[0], 402, route)
        self.assertEqual(self.a.request('billing/checkout', {'plan': 'monthly', 'method': 'pix'})[0], 503)
        self.assertEqual(self.a.request('patients', {'name': 'Bloqueado'})[0], 402)
        self.assertEqual(self.a.request('billing/admin')[0], 403)
        self.assertEqual(self.assistant.request('billing/redeem', {'token': 'invalid'})[0], 403)
        self.assertEqual(self.assistant.request('billing/checkout', {})[0], 403)
        self.assertEqual(self.a.request('billing/redeem', {'token': 'invalid'}, headers={'X-CSRF-Token': 'wrong'})[0], 403)
        self.assertNotIn('fixture-secret', json.dumps(status))

    def test_02_token_durations_idempotency_and_revocation(self):
        for duration in ['monthly', 'annual', 'lifetime']:
            token = self.token(duration)
            redeemed = self.a.ok('billing/redeem', {'token': token['token'].lower()})
            access = self.a.ok('billing/status')['access']
            self.assertTrue(access['active'])
            if duration == 'lifetime': self.assertIsNone(access['until'])
            else:
                days = (dt.datetime.fromisoformat(access['until']) - dt.datetime.now(dt.timezone.utc).replace(tzinfo=None)).days
                self.assertIn(days, range(27, 32) if duration == 'monthly' else range(364, 367))
            self.assertTrue(self.a.ok('billing/redeem', {'token': token['token']})['already_redeemed'])
            self.assertEqual(self.b.request('billing/redeem', {'token': token['token']})[0], 422)
            self.assertEqual(self.a.request('dashboard')[0], 200)
            self.admin.ok(f"billing/admin/tokens/{token['id']}/revoke", {})
            self.assertEqual(self.a.request('dashboard')[0], 402)
            self.assertEqual(self.a.request('billing/redeem', {'token': token['token']})[0], 422)
            self.helper('clear-limits')
        stored = self.fixture_call('inspect')
        self.assertTrue(all(len(t['token_hash']) == 64 for t in stored['tokens']))
        self.assertNotIn(token['token'], json.dumps(stored))

    def test_03_expiration_and_usage_limit(self):
        token = self.token()
        self.a.ok('billing/redeem', {'token': token['token']})
        self.fixture_call('expire-token', {'id': token['id']})
        self.assertEqual(self.a.request('dashboard')[0], 402)
        second = self.token(uses=1)
        with concurrent.futures.ThreadPoolExecutor(2) as pool:
            results = list(pool.map(lambda client: client.request('billing/redeem', {'token': second['token']})[0], [self.a, self.b]))
        self.assertEqual(sorted(results), [200, 422])
        self.admin.ok(f"billing/admin/tokens/{second['id']}/revoke", {})
        for _ in range(8): self.a.request('billing/redeem', {'token': 'VC-invalid'})
        self.assertEqual(self.a.request('billing/redeem', {'token': 'VC-invalid'})[0], 429)

    def payment(self, order, payment_id, **updates):
        timestamp = dt.datetime.now(dt.timezone.utc).isoformat()
        return dict(id=payment_id, external_reference=order, collector_id=42, live_mode=False, currency_id='BRL', transaction_amount=45,
                    status='approved', payment_method_id='pix', date_created=timestamp, date_approved=timestamp, date_last_updated=timestamp, **updates)

    def test_04_payment_verification_replay_and_refund(self):
        order = uuid.uuid4().hex
        self.fixture_call('order', {'id': order, 'email': 'a@example.test'})
        p = self.payment(order, 'synthetic-pix')
        for field, value in [('collector_id', 9), ('currency_id', 'USD'), ('transaction_amount', 1), ('live_mode', True), ('payment_method_id', 'visa')]:
            bad = dict(p, **{field: value})
            self.assertFalse(self.fixture_call('payment', {'payment': bad})['ok'], field)
        self.assertFalse(self.a.ok('billing/status')['access']['active'])
        self.assertTrue(self.fixture_call('payment', {'payment': p})['ok'])
        until = self.a.ok('billing/status')['access']['until']
        self.fixture_call('payment', {'payment': p})
        self.assertEqual(self.a.ok('billing/status')['access']['until'], until)
        self.assertFalse(self.b.ok('billing/status')['access']['active'])
        refunded = dict(p, status='refunded', date_last_updated=(dt.datetime.now(dt.timezone.utc) + dt.timedelta(seconds=2)).isoformat())
        self.fixture_call('payment', {'payment': refunded})
        self.fixture_call('payment', {'payment': p})  # notificação anterior não reativa
        self.assertEqual(self.a.request('dashboard')[0], 402)

    def test_05_subscription_requires_paid_invoice_and_keeps_paid_period(self):
        order = uuid.uuid4().hex
        self.fixture_call('order', {'id': order, 'email': 'a@example.test', 'method': 'card', 'provider_id': 'sub-test'})
        stamp = dt.datetime.now(dt.timezone.utc).isoformat()
        subscription = dict(id='sub-test', external_reference=order, collector_id=42, status='authorized', last_modified=stamp,
                            auto_recurring=dict(frequency=1, frequency_type='months', currency_id='BRL', transaction_amount=45))
        self.fixture_call('subscription', subscription)
        self.assertFalse(self.a.ok('billing/status')['access']['active'])
        p = dict(self.payment(order, 'synthetic-card'), payment_method_id='visa')
        invoice = dict(preapproval_id='sub-test', debit_date=stamp, payment={'id': 'synthetic-card'})
        self.assertTrue(self.fixture_call('payment', {'payment': p, 'invoice': invoice})['ok'])
        until = self.a.ok('billing/status')['access']['until']
        self.fixture_call('subscription', dict(subscription, status='cancelled'))
        self.assertEqual(self.a.ok('billing/status')['access']['until'], until)
        self.fixture_call('payment', {'payment': dict(p, status='charged_back'), 'invoice': invoice})
        self.assertFalse(self.a.ok('billing/status')['access']['active'])

    def test_06_signature_dates_and_untrusted_webhooks(self):
        data = self.fixture_call('pure')
        self.assertEqual(data['jan31'], '2026-02-28 12:00:00')
        self.assertEqual(data['leap'], '2025-02-28 12:00:00')
        self.assertTrue(data['valid']); self.assertFalse(data['tampered']); self.assertFalse(data['expired'])
        self.assertIsNone(data['evil_url'])
        self.assertEqual(data['payload']['auto_recurring']['frequency'], 12)
        self.assertEqual(data['payload']['auto_recurring']['transaction_amount'], 400)
        request = urllib.request.Request(self.origin + '/api/mercadopago-webhook.php?data.id=123', data=json.dumps({'type': 'payment', 'data': {'id': '123'}, 'status': 'approved'}).encode(), headers={'Content-Type': 'application/json'})
        with self.assertRaises(urllib.error.HTTPError) as error: urllib.request.urlopen(request)
        self.assertEqual(error.exception.code, 401)

    def test_07_checkout_contract_reuse_and_uncertain_timeout(self):
        self.billing_config.update(payments_enabled=True, access_token='SYNTHETIC-ONLY', public_url='https://fixture.example.test')
        self.write_config()
        try:
            body = dict(plan='monthly', method='pix', payer_email='a@example.test', consent=True, amount_cents=1)
            created = self.fixture_call('checkout', {'email': 'a@example.test', 'body': body})
            self.assertTrue(created['ok'], created)
            sent = created['calls'][0]
            self.assertEqual(sent['path'], '/v1/payments')
            self.assertEqual(sent['payload']['transaction_amount'], 45)
            self.assertEqual(sent['payload']['notification_url'], 'https://fixture.example.test/api/mercadopago-webhook.php')
            self.assertEqual(sent['key'], created['result']['order_id'])
            repeated = self.fixture_call('checkout', {'email': 'a@example.test', 'body': body})
            self.assertTrue(repeated['ok']); self.assertEqual(repeated['calls'], [])
            self.assertEqual(repeated['result']['order_id'], created['result']['order_id'])
            card = dict(plan='annual', method='card', payer_email='b@example.test', consent=True)
            uncertain = self.fixture_call('checkout', {'email': 'b@example.test', 'body': card, 'timeout': True})
            self.assertFalse(uncertain['ok'])
            self.assertEqual(uncertain['calls'][0]['payload']['auto_recurring']['transaction_amount'], 400)
            self.assertEqual(uncertain['calls'][0]['payload']['auto_recurring']['frequency'], 12)
            retry = self.fixture_call('checkout', {'email': 'b@example.test', 'body': card})
            self.assertFalse(retry['ok']); self.assertEqual(retry['calls'], [])
            self.assertEqual(retry['code'], 'billing_in_progress')
        finally:
            self.billing_config['payments_enabled'] = False
            self.write_config()


if __name__ == '__main__': unittest.main(argv=['billing_integration'], defaultTest='BillingAPI', verbosity=2)

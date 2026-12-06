"""Planos personalizados: API real PHP + MySQL em banco descartável, provedor de testes (sandbox). Somente dados fictícios.

Uso: python tests/plans/api_integration.py --php caminho/para/php
"""
import hashlib
import hmac
import json
from pathlib import Path
import subprocess
import sys
import time
import unittest
import urllib.error
import urllib.request
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
from api_base import Client, SuiteAPITest, PASSWORD, PHP_CMD  # noqa: E402

SECRET = 'segredo-sandbox-de-teste-' + 'x' * 20
ALL = ['therapy', 'aesthetics', 'physio', 'nutrition', 'dental', 'speech', 'occupational', 'management', 'medical', 'vet']


class PlansAPI(SuiteAPITest):
    PRODUCT = 'vet'
    API = 'vet.php'

    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.write_billing('sandbox')

    @classmethod
    def write_billing(cls, provider):
        (cls.fixture / 'config/billing.php').write_text(f"<?php return ['plans_provider'=>'{provider}','plans_sandbox_secret'=>'{SECRET}','collector_id'=>'123456','live_mode'=>false];", encoding='utf-8')
        time.sleep(2.2)  # opcache revalida arquivos a cada 2 s no servidor embutido

    def central(self, c, route, body=None, query=None):
        return c.request(route, body, query, central=True)

    def cok(self, c, route, body=None, query=None):
        return c.ok(route, body, query, central=True)

    def cerr(self, c, route, body=None, query=None):
        return c.err(route, body, query, central=True)

    def user(self, prefix='u'):
        c = Client(self.origin); email = f'{prefix}-{uuid.uuid4().hex[:6]}@example.test'
        self.cok(c, 'plans/register', {'name': 'Titular fictícia', 'email': email, 'password': PASSWORD}); c.email = email
        return c

    def set_prices(self, cents=None, **extra):
        for p in ALL: self.cok(self.admin, 'plans/admin/prices', {'product': p, 'monthly_cents': (cents or {}).get(p, 10000), 'visible': True, 'eligible': True, **extra.get(p, {})})

    def buy(self, c, products, period='monthly'):
        q = self.cok(c, 'plans/quote', {'products': products, 'period': period})
        r = self.cok(c, 'plans/checkout', {'quote_id': q['id'], 'org_name': 'Clínica fictícia', 'accept_terms': True, 'expected_total_cents': q['total_cents']})
        return q, r

    def sandbox(self, c, checkout_url, action='approve'):
        ref = checkout_url.split('#')[1]; return self.cok(c, f'plans/sandbox/{ref}/{action}', {})

    def hook(self, body, secret=SECRET, ts=None):
        raw = json.dumps(body).encode(); ts = ts or int(time.time())
        sig = hmac.new(secret.encode(), f'{ts}.'.encode() + raw, hashlib.sha256).hexdigest()
        req = urllib.request.Request(f'{self.origin}/api/plans-webhook.php?provider=sandbox', data=raw, headers={'Content-Type': 'application/json', 'X-Vortexis-Signature': f't={ts},v1={sig}'})
        try: resp = urllib.request.urlopen(req, timeout=30)
        except urllib.error.HTTPError as e: resp = e
        with resp: return resp.status, json.loads(resp.read() or b'{}')

    def vet_client(self, c):
        v = Client(self.origin, api='vet.php'); v.opener = c.opener; v.csrf = c.csrf; return v

    # ---------- motor de preços ----------
    def test_01_catalog_without_prices_and_admin_validation(self):
        cat = self.cok(Client(self.origin), 'plans/catalog')
        self.assertEqual([i['product'] for i in cat['items']], ALL)
        self.assertTrue(all(i['monthly_cents'] is None and not i['available'] for i in cat['items']))  # nenhum preço ilustrativo entra sozinho
        self.assertEqual(cat['policy']['annual_bp'], 1000); self.assertEqual([t['discount_bp'] for t in cat['policy']['tiers']], [0, 1000, 1200, 1500])
        self.assertEqual(self.cerr(Client(self.origin), 'plans/estimate', {'products': ['vet'], 'period': 'monthly'})[1], 'product_unavailable')
        self.assertEqual(self.central(self.a, 'plans/admin')[0], 403)
        self.assertEqual(self.central(self.a, 'plans/admin/prices', {'product': 'vet', 'monthly_cents': 100})[0], 403)
        bad = [[{'min_qty': 1, 'max_qty': 1, 'discount_bp': 0}, {'min_qty': 2, 'max_qty': 3, 'discount_bp': 1000}, {'min_qty': 3, 'max_qty': 10, 'discount_bp': 1500}],
               [{'min_qty': 1, 'max_qty': 1, 'discount_bp': 0}, {'min_qty': 2, 'max_qty': 10, 'discount_bp': 900}],
               [{'min_qty': 1, 'max_qty': 1, 'discount_bp': 500}, {'min_qty': 2, 'max_qty': 10, 'discount_bp': 1000}],
               [{'min_qty': 1, 'max_qty': 1, 'discount_bp': 0}, {'min_qty': 2, 'max_qty': 9, 'discount_bp': 1000}]]
        for t in bad: self.assertEqual(self.cerr(self.admin, 'plans/admin/policy', {'annual_bp': 1000, 'tiers': t, 'renewal_text': 'Texto de renovação fictício e suficiente.'})[1], 'invalid_tiers')
        self.assertEqual(self.central(self.admin, 'plans/admin/prices', {'product': 'vet', 'monthly_cents': 0})[0], 422)
        self.assertEqual(self.central(self.admin, 'plans/admin/prices', {'product': 'inexistente', 'monthly_cents': 100})[0], 422)
        self.set_prices()
        self.assertTrue(all(i['available'] for i in self.cok(Client(self.origin), 'plans/catalog')['items']))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='plans.price_saved'"))

    def test_02_pricing_engine_quantities_and_example(self):
        e = lambda p, per='monthly': self.cok(Client(self.origin), 'plans/estimate', {'products': p, 'period': per})
        self.assertEqual(self.cerr(Client(self.origin), 'plans/estimate', {'products': [], 'period': 'monthly'})[1], 'empty_selection')
        one = e(['vet']); self.assertEqual((one['combo_bp'], one['total_cents']), (0, 10000))
        one_y = e(['vet'], 'annual'); self.assertEqual(one_y['total_cents'], 108000); self.assertEqual(one_y['annual_discount_cents'], 12000)  # anual também para 1 sistema
        self.assertEqual(e(['vet', 'dental'])['total_cents'], 18000)
        self.assertEqual(e(['vet', 'dental', 'speech'])['total_cents'], 26400)
        ex = e(['physio', 'nutrition', 'dental', 'medical']); self.assertEqual((ex['subtotal_cents'], ex['combo_discount_cents'], ex['total_cents']), (40000, 6000, 34000))
        ey = e(['physio', 'nutrition', 'dental', 'medical'], 'annual')
        self.assertEqual((ey['total_cents'], ey['annual_discount_cents'], ey['monthly_equivalent_cents'], ey['savings_cents']), (367200, 40800, 30600, 112800))
        self.assertEqual(ey['list_cents'] - ey['combo_discount_cents'], 408000)  # anual sem incentivo
        ten = e(ALL, 'annual'); self.assertEqual(ten['combo_bp'], 1500); self.assertEqual(ten['total_cents'], 918000)
        self.assertEqual(sum(i['amount_cents'] for i in ten['items']), ten['total_cents'])
        self.assertEqual(self.cerr(Client(self.origin), 'plans/estimate', {'products': ['vet', 'vet'], 'period': 'monthly'})[1], 'duplicate_items')
        self.assertEqual(self.cerr(Client(self.origin), 'plans/estimate', {'products': ['vet', 'xpto'], 'period': 'monthly'})[1], 'invalid_product')
        self.assertEqual(self.central(Client(self.origin), 'plans/estimate', {'products': ['vet'], 'period': 'weekly'})[0], 422)
        self.assertEqual(e(['dental', 'vet'])['total_cents'], e(['vet', 'dental'])['total_cents'])

    def test_03_rounding_distinct_prices_and_eligibility(self):
        self.set_prices({'vet': 3333, 'dental': 4999, 'speech': 12345})
        r = self.cok(Client(self.origin), 'plans/estimate', {'products': ['vet', 'dental', 'speech'], 'period': 'annual'})
        S = 3333 + 4999 + 12345; expect = (2 * (12 * S * 8800 * 9000) + 10 ** 8) // (2 * 10 ** 8)
        self.assertEqual(r['total_cents'], expect); self.assertEqual(sum(i['amount_cents'] for i in r['items']), expect)
        self.assertEqual(r['monthly_equivalent_cents'] * 12 - r['total_cents'] in range(-6, 7), True)
        m = self.cok(Client(self.origin), 'plans/estimate', {'products': ['vet', 'dental'], 'period': 'monthly'}); self.assertEqual(m['total_cents'], (2 * (3333 + 4999) * 9000 + 10000) // 20000)
        # Produto não elegível não conta para a faixa de desconto.
        self.cok(self.admin, 'plans/admin/prices', {'product': 'speech', 'monthly_cents': 12345, 'visible': True, 'eligible': False})
        r2 = self.cok(Client(self.origin), 'plans/estimate', {'products': ['vet', 'speech'], 'period': 'monthly'}); self.assertEqual(r2['combo_bp'], 0)
        self.cok(self.admin, 'plans/admin/prices', {'product': 'medical', 'monthly_cents': 10000, 'visible': False})
        self.assertEqual(self.cerr(Client(self.origin), 'plans/estimate', {'products': ['medical'], 'period': 'monthly'})[1], 'product_unavailable')
        self.set_prices()

    # ---------- checkout ----------
    def test_04_checkout_validation_tampering_price_change_expiry(self):
        anon = Client(self.origin)
        self.assertEqual(self.central(anon, 'plans/quote', {'products': ['vet'], 'period': 'monthly'})[0], 401)
        u = self.user()
        q = self.cok(u, 'plans/quote', {'products': ['vet', 'dental'], 'period': 'annual'})
        self.assertEqual(q['total_cents'], 194400); self.assertTrue(q['expires_at'])
        self.assertEqual(self.cerr(u, 'plans/checkout', {'quote_id': q['id'], 'org_name': 'Org', 'expected_total_cents': q['total_cents']})[1], 'terms_required')
        self.assertEqual(self.cerr(u, 'plans/checkout', {'quote_id': q['id'], 'org_name': 'Org', 'accept_terms': True, 'expected_total_cents': 100})[1], 'total_mismatch')
        other = self.user(); self.assertEqual(self.central(other, 'plans/checkout', {'quote_id': q['id'], 'org_name': 'Org', 'accept_terms': True, 'expected_total_cents': q['total_cents']})[0], 404)
        # Preço alterado durante o checkout invalida o orçamento.
        self.cok(self.admin, 'plans/admin/prices', {'product': 'dental', 'monthly_cents': 11000})
        self.assertEqual(self.cerr(u, 'plans/checkout', {'quote_id': q['id'], 'org_name': 'Org', 'accept_terms': True, 'expected_total_cents': q['total_cents']})[1], 'prices_changed')
        self.cok(self.admin, 'plans/admin/prices', {'product': 'dental', 'monthly_cents': 10000})
        q2 = self.cok(u, 'plans/quote', {'products': ['vet'], 'period': 'monthly'})
        self.sql(f"UPDATE plan_quotes SET expires_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id='{q2['id']}'")
        self.assertEqual(self.cerr(u, 'plans/checkout', {'quote_id': q2['id'], 'org_name': 'Org', 'accept_terms': True, 'expected_total_cents': q2['total_cents']})[1], 'quote_expired')
        q3, r = self.buy(u, ['vet'])
        self.assertTrue(r['checkout_url'].startswith('planos/teste-pagamento.html#sbx_'))
        self.assertEqual(self.cerr(u, 'plans/checkout', {'quote_id': q3['id'], 'org_name': 'Org', 'accept_terms': True, 'expected_total_cents': q3['total_cents']})[1], 'quote_used')
        self.assertEqual(self.cerr(u, 'plans/quote', {'products': ['dental'], 'period': 'monthly'})[1], 'subscription_exists')
        me = self.cok(u, 'plans/me'); self.assertEqual(me['subscriptions'][0]['status'], 'pending')
        self.assertFalse([a for a in me['access'] if a['plan_active']])  # nada liberado sem pagamento

    def test_05_payment_grants_only_purchased_products(self):
        q, r = self.buy(self.a, ['vet', 'nutrition'], 'annual')
        v = self.vet_client(self.a)
        self.assertEqual(v.err('animals')[1], 'subscription_required')  # pendente: sem acesso
        self.sandbox(self.a, r['checkout_url'], 'approve')
        self.assertEqual(v.code('animals'), 200)
        sub = self.cok(self.a, 'plans/me')['subscriptions'][0]
        self.assertEqual(sub['status'], 'active'); self.assertEqual(sub['amount_cents'], 194400)
        self.assertEqual(self.vet_client(self.a).ok('subscription')['access']['status'], 'active')
        # Management não contratado continua bloqueado, mesmo para a mesma titular.
        m = Client(self.origin, api='management.php'); m.opener = self.a.opener; m.csrf = self.a.csrf
        m.ok('workspaces', {'name': 'Gestão fictícia', 'timezone': 'America/Sao_Paulo'})
        self.assertEqual(m.err('dashboard')[1], 'subscription_required')
        # Outra organização não herda o acesso.
        self.assertEqual(self.central(self.b, f"plans/invoices/{sub['invoices'][0]['id']}/sync", {})[0], 404)
        self.assertEqual(self.central(self.b, f"plans/subscriptions/{sub['id']}/cancel", {})[0], 404)
        ent = self.sql("SELECT tenant_id FROM plan_entitlements WHERE product='vet' ORDER BY id DESC LIMIT 1")[0]['tenant_id']
        self.assertEqual(ent, self.tenant_a)
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='plans.payment_confirmed'"))

    def test_06_webhook_auth_duplicates_refund(self):
        u = self.user('w'); q, r = self.buy(u, ['vet'])
        ref = r['checkout_url'].split('#')[1]
        self.assertEqual(self.hook({'id': 'evt_1', 'type': 'payment.updated', 'data': {'id': ref}}, secret='errado' * 6)[0], 401)
        self.assertEqual(self.hook({'id': 'evt_1', 'type': 'payment.updated', 'data': {'id': ref}}, ts=int(time.time()) - 900)[0], 401)
        # Notificação autêntica com o pagamento ainda pendente no provedor não libera nada.
        code, b = self.hook({'id': 'evt_pend', 'type': 'payment.updated', 'data': {'id': ref}, 'status': 'approved'}); self.assertEqual(code, 200)
        self.assertEqual(self.cok(u, 'plans/me')['subscriptions'][0]['status'], 'pending')
        self.sql(f"UPDATE plan_sandbox_payments SET status='approved',updated_at=UTC_TIMESTAMP() WHERE id='{ref}'")
        self.assertTrue(self.hook({'id': 'evt_ok', 'type': 'payment.updated', 'data': {'id': ref}})[1]['processed'])
        self.assertTrue(self.hook({'id': 'evt_ok', 'type': 'payment.updated', 'data': {'id': ref}})[1]['duplicate'])
        self.assertEqual(self.cok(u, 'plans/me')['subscriptions'][0]['status'], 'active')
        # Evento antigo (pendente) fora de ordem não desfaz a aprovação.
        inv = self.sql(f"SELECT id FROM plan_invoices WHERE provider_ref='{ref}'")[0]['id']
        self.sql(f"UPDATE plan_sandbox_payments SET status='pending',updated_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id='{ref}'")
        self.hook({'id': 'evt_old', 'type': 'payment.updated', 'data': {'id': ref}})
        self.assertEqual(self.sql(f"SELECT status FROM plan_invoices WHERE id='{inv}'")[0]['status'], 'paid')
        self.sql(f"UPDATE plan_sandbox_payments SET status='approved',updated_at=UTC_TIMESTAMP() WHERE id='{ref}'")
        time.sleep(1.1); self.sandbox(u, r['checkout_url'], 'refund')
        me = self.cok(u, 'plans/me'); self.assertEqual(me['subscriptions'][0]['status'], 'refunded')
        self.assertFalse([a for a in me['access'] if a['plan_active']])
        self.assertEqual(self.sql(f"SELECT status FROM plan_invoices WHERE id='{inv}'")[0]['status'], 'refunded')

    def test_07_rejected_then_retry(self):
        u = self.user('r'); q, r = self.buy(u, ['dental', 'speech', 'vet', 'physio'])
        self.assertEqual(q['total_cents'], 34000)
        self.sandbox(u, r['checkout_url'], 'reject')
        sub = self.cok(u, 'plans/me')['subscriptions'][0]; self.assertEqual(sub['status'], 'pending'); self.assertEqual(sub['invoices'][0]['status'], 'failed')
        retry = self.cok(u, f"plans/invoices/{sub['invoices'][0]['id']}/pay", {}); self.assertNotEqual(retry['checkout_url'], r['checkout_url'])
        self.sandbox(u, retry['checkout_url'], 'approve')
        self.assertEqual(self.cok(u, 'plans/me')['subscriptions'][0]['status'], 'active')
        self.assertEqual(self.cerr(u, f"plans/invoices/{sub['invoices'][0]['id']}/pay", {})[1], 'invoice_closed')

    def test_08_cancel_resume_expiry_keeps_data(self):
        c = self.user('c'); q, r = self.buy(c, ['vet']); self.sandbox(c, r['checkout_url'])
        v = self.vet_client(c); v.ok('workspaces', {'name': 'Vet C fictícia', 'timezone': 'America/Sao_Paulo'})
        aid = v.ok('animals', {'name': 'Animal C', 'species_id': v.ok('species')['items'][0]['id'], 'tutor': {'name': 'Tutor C fictício'}})['id']
        sid = self.cok(c, 'plans/me')['subscriptions'][0]['id']
        self.assertEqual(self.cok(c, f'plans/subscriptions/{sid}/cancel', {})['status'], 'cancel_scheduled')
        self.assertEqual(v.code('animals'), 200)  # acesso até o fim do período pago
        self.assertEqual(self.cok(c, f'plans/subscriptions/{sid}/resume', {})['status'], 'active')
        self.cok(c, f'plans/subscriptions/{sid}/cancel', {})
        self.sql(f"UPDATE plan_subscriptions SET current_period_end=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY) WHERE id={sid}")
        self.sql(f"UPDATE plan_entitlements SET valid_until=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 DAY), valid_from=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 50 DAY) WHERE subscription_id={sid}")
        self.cok(self.admin, 'plans/admin/cron', {})
        self.assertEqual(self.cok(c, 'plans/me')['subscriptions'][0]['status'], 'expired')
        self.assertEqual(v.ok('subscription')['access']['status'], 'expired')
        self.assertEqual(v.code(f'animals/{aid}'), 200)  # dados preservados, leitura continua
        self.assertEqual(v.err('tutors', {'name': 'Bloqueado'})[1], 'subscription_readonly')

    def test_09_renewal_change_next_cycle_past_due(self):
        d = self.user('d'); q, r = self.buy(d, ['vet']); self.sandbox(d, r['checkout_url'])
        sid = self.cok(d, 'plans/me')['subscriptions'][0]['id']
        sim = self.cok(d, f'plans/subscriptions/{sid}/change/simulate', {'products': ['vet', 'dental'], 'period': 'annual'})
        self.assertEqual(sim['added'], ['dental']); self.assertEqual(sim['total_cents'], 194400)
        self.assertEqual(self.cerr(d, f'plans/subscriptions/{sid}/change', {'quote_id': sim['id'], 'expected_total_cents': sim['total_cents']})[1], 'terms_required')
        self.cok(d, f'plans/subscriptions/{sid}/change', {'quote_id': sim['id'], 'accept': True, 'expected_total_cents': sim['total_cents']})
        me = self.cok(d, 'plans/me')['subscriptions'][0]
        self.assertEqual(me['amount_cents'], 10000); self.assertTrue(me['scheduled_change'])  # nada muda nem é cobrado agora
        self.assertEqual(len(me['invoices']), 1)
        self.sql(f"UPDATE plan_subscriptions SET current_period_end=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE id={sid}")
        self.cok(self.admin, 'plans/admin/cron', {}); self.cok(self.admin, 'plans/admin/cron', {})
        me = self.cok(d, 'plans/me')['subscriptions'][0]
        ren = [i for i in me['invoices'] if i['kind'] == 'renewal']; self.assertEqual(len(ren), 1)  # idempotente
        self.assertEqual(ren[0]['amount_cents'], 194400); self.assertEqual(ren[0]['months'], 12)
        self.assertEqual(sorted(i['product'] for i in me['items']), ['dental', 'vet'])
        pay = self.cok(d, f"plans/invoices/{ren[0]['id']}/pay", {}); self.sandbox(d, pay['checkout_url'])
        me = self.cok(d, 'plans/me')['subscriptions'][0]
        self.assertEqual(me['status'], 'active'); self.assertGreater(me['current_period_end'][:10], self.day(360))
        # Inadimplência: renovação não paga depois do fim do período.
        e = self.user('e'); q, r = self.buy(e, ['vet']); self.sandbox(e, r['checkout_url'])
        sid2 = self.cok(e, 'plans/me')['subscriptions'][0]['id']
        self.sql(f"UPDATE plan_subscriptions SET current_period_end=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id={sid2}")
        self.cok(self.admin, 'plans/admin/cron', {})
        self.assertEqual(self.cok(e, 'plans/me')['subscriptions'][0]['status'], 'past_due')
        self.sql(f"UPDATE plan_subscriptions SET current_period_end=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY) WHERE id={sid2}")
        self.cok(self.admin, 'plans/admin/cron', {})
        s2 = self.cok(e, 'plans/me')['subscriptions'][0]; self.assertEqual(s2['status'], 'expired')
        self.assertTrue(all(i['status'] != 'pending' for i in s2['invoices']))

    def test_10_tokens_and_provider_unavailable(self):
        f = self.user('f')
        tok = self.cok(self.admin, 'billing/admin/tokens', {'label': 'Vitalício', 'duration': 'lifetime', 'max_uses': 1, 'product': 'vet'})['token']
        v = self.vet_client(f); v.ok('workspaces', {'name': 'Vet F', 'timezone': 'America/Sao_Paulo'}); v.ok('subscription/redeem', {'token': tok})
        self.assertEqual(self.cerr(f, 'plans/quote', {'products': ['vet', 'dental'], 'period': 'monthly'})[1], 'already_entitled')
        q = self.cok(f, 'plans/quote', {'products': ['dental'], 'period': 'monthly'}); self.assertEqual(q['combo_bp'], 0)  # token não conta para a faixa
        self.write_billing('none')
        try:
            self.assertFalse(self.cok(Client(self.origin), 'plans/catalog')['checkout_available'])
            self.assertEqual(self.cerr(f, 'plans/checkout', {'quote_id': q['id'], 'org_name': 'Org', 'accept_terms': True, 'expected_total_cents': q['total_cents']})[1], 'checkout_unavailable')
            self.assertEqual(self.hook({'id': 'evt_x', 'type': 'payment.updated', 'data': {'id': 'sbx_' + 'a' * 24}})[0], 404)
        finally: self.write_billing('sandbox')

    def test_12_plan_only_account_login_logout(self):
        u = self.user('login')
        self.cok(u, 'plans/logout', {})
        self.assertEqual(self.central(u, 'plans/me')[0], 401)
        x = Client(self.origin); x.login(u.email)  # conta criada no "Monte seu plano" entra no login central
        self.assertEqual(self.cok(x, 'plans/me')['user']['email'], u.email)
        self.assertEqual(self.central(x, 'patients')[0], 403)  # sem acesso a dados de nenhum sistema

    def test_11_csrf_admin_history_mp_mapping(self):
        self.assertEqual(Client(self.origin).request('plans/estimate', {'products': ['vet'], 'period': 'monthly'}, central=True, headers={'X-CSRF-Token': 'x'})[0], 403)
        ok = [{'min_qty': 1, 'max_qty': 1, 'discount_bp': 0}, {'min_qty': 2, 'max_qty': 2, 'discount_bp': 1000}, {'min_qty': 3, 'max_qty': 10, 'discount_bp': 1500}]
        self.cok(self.admin, 'plans/admin/policy', {'annual_bp': 1500, 'tiers': ok, 'renewal_text': 'Texto de renovação fictício e suficiente.', 'valid_from': '2099-01-01'})
        adm = self.cok(self.admin, 'plans/admin'); self.assertEqual(adm['policy']['annual_bp'], 1000)  # vigência futura não muda o atual
        self.assertEqual(len(adm['scheduled']['policies']), 1); self.assertTrue(adm['price_history'][0]['author'])
        # Conversão de pagamentos do Mercado Pago (valor, moeda, vendedor e modo conferidos).
        php = ("require 'server/app/Core.php'; require 'server/app/MercadoPago.php'; require 'server/app/Plans.php';"
               "$i=['id'=>'x','amount_cents'=>10000];"
               "$b=['currency_id'=>'BRL','collector_id'=>'123456','live_mode'=>false,'transaction_amount'=>100.0,'id'=>'99','date_last_updated'=>'2026-12-01T10:00:00.000-03:00'];"
               "echo json_encode([VC\\planMpMap($b+['status'=>'approved'],$i)['status'],VC\\planMpMap($b+['status'=>'rejected'],$i)['status'],VC\\planMpMap($b+['status'=>'approved','transaction_amount_refunded'=>100],$i)['status'],"
               "VC\\planMpMap(['transaction_amount'=>99.99]+$b+['status'=>'approved'],$i),VC\\planMpMap(['collector_id'=>'1']+$b+['status'=>'approved'],$i)]);")
        out = subprocess.run(PHP_CMD + ['-r', php], cwd=str(self.fixture), capture_output=True, text=True).stdout
        self.assertEqual(json.loads(out), ['paid', 'failed', 'refunded', None, None])


if __name__ == '__main__':
    unittest.main(verbosity=2)

"""Vortexis Management: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/management/api_integration.py --php caminho/para/php
"""
import concurrent.futures
import hashlib
import hmac
import json
from pathlib import Path
import sys
import time
import unittest
import urllib.request
import urllib.error
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
from api_base import Client, SuiteAPITest, PASSWORD  # noqa: E402


class ManagementAPI(SuiteAPITest):
    PRODUCT = 'management'
    API = 'management.php'

    # ---------- utilitários ----------
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.a.ok('subscription/redeem', {'token': cls.token})
        cls.a_me = cls.a.ok('me'); cls.unit1 = cls.a_me['units'][0]['id']
        cls.unit2 = cls.a.ok('units', {'name': 'Unidade Centro (fictícia)'})['id']
        cls.a.ok(f'team/{cls.a_me["id"]}', {'is_professional': True})   # a titular também atende
        import shutil; shutil.copy2(Path(__file__).resolve().parents[2] / 'scripts/management-cron.php', cls.fixture / 'scripts/management-cron.php')

    def invite(self, role, units=None, c=None, email=None, **extra):
        email = email or f'{role}-{uuid.uuid4().hex[:6]}@example.test'
        r = (c or self.a).ok('team/invites', {'email': email, 'role': role, 'units': units or [], **extra})
        return email, r

    def member(self, role, units=None, c=None):
        email, inv = self.invite(role, units, c)
        m = Client(self.origin); m.ok('account/register-invite', {'token': inv['token'], 'name': f'Pessoa {role} fictícia', 'password': PASSWORD})
        m.me = m.ok('me'); m.email = email
        return m

    def patient(self, c=None, **extra):
        return (c or self.a).ok('patients', {'name': f'Paciente fictício {uuid.uuid4().hex[:6]}', 'phone': '(11) 95555-0000', **extra})['id']

    def service(self, price='200,00', **extra):
        return self.a.ok('services', {'name': f'Consulta fictícia {uuid.uuid4().hex[:5]}', 'duration_minutes': 50, 'base_price': price, **extra})['id']

    def appt(self, pid, svc, start, pro=None, c=None, **extra):
        return (c or self.a).request('appointments', {'kind': 'appointment', 'unit_id': extra.pop('unit_id', self.unit1), 'patient_id': pid, 'service_id': svc, 'professional_id': pro or self.a_me['id'], 'start_local': start, **extra})

    def mk(self, *a, **k):
        code, r = self.appt(*a, **k)
        if code != 200: raise AssertionError(r)
        return r['data']['id']

    def act(self, aid, action, c=None, **extra):
        c = c or self.a
        return c.request(f'appointments/{aid}/{action}', {'version': self.a.ok(f'appointments/{aid}')['version'], **extra})

    def finish(self, aid):
        for s in ['confirm', 'check_in', 'start', 'complete']:
            code, r = self.act(aid, s)
            if code != 200: raise AssertionError((s, r))

    def pro(self, units=None):
        m = self.member('professional', units)
        return m, m.me['id']

    def entry_of(self, aid):
        return self.sql(f'SELECT id,amount,status FROM mg_billing_entries WHERE appointment_id={int(aid)}')[0]

    def pay(self, entry, amount, method='pix', key=None, c=None, **extra):
        return (c or self.a).request('finance/payments', {'idempotency_key': key or uuid.uuid4().hex, 'method': method, 'allocations': [{'entry_id': entry, 'amount': amount}], **extra})

    # ---------- testes ----------
    def test_01_subscription_and_settings(self):
        b = Client(self.origin); b.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C de teste', 'password': PASSWORD})
        self.assertEqual(b.ok('subscription')['access']['status'], 'pending')
        self.assertEqual(b.err('patients'), (402, 'subscription_required'))
        self.assertEqual(b.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.assertTrue(self.token.startswith('VM-'))
        b.ok('subscription/redeem', {'token': self.token}); self.assertEqual(b.ok('subscription')['access']['status'], 'courtesy')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo'})
        self.assertEqual(self.a.code('settings', {'reminder_template': 'Sem variáveis {desconhecida}'}), 422)
        self.assertEqual(self.sql("SELECT visible FROM managed_systems WHERE slug='management'")[0]['visible'], 0)

    def test_02_unauthenticated_csrf_origin(self):
        anon = Client(self.origin)
        for r in ['me', 'patients', 'appointments', 'finance/entries', 'payouts/batches', 'stock', 'dashboard', 'integrations']: self.assertEqual(anon.code(r), 401, r)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)

    def test_03_invites_single_use_expiry_revoke_email(self):
        email, inv = self.invite('reception')
        info = Client(self.origin).ok('account/invite-info', query={'token': inv['token']}); self.assertEqual(info['role_label'], 'Recepção'); self.assertNotIn(email, json.dumps(info))
        self.assertFalse(self.sql(f"SELECT 1 FROM mg_invites WHERE token_hash='{inv['token']}'"))   # só o hash vai para o banco
        m = Client(self.origin); m.ok('account/register-invite', {'token': inv['token'], 'name': 'Recepção fictícia', 'password': PASSWORD})
        self.assertEqual(Client(self.origin).err('account/register-invite', {'token': inv['token'], 'name': 'De novo', 'password': PASSWORD}), (410, 'invite_invalid'))
        _, inv2 = self.invite('finance'); rid = inv2['id']; self.a.ok(f'team/invites/{rid}/revoke', {})
        self.assertEqual(Client(self.origin).err('account/register-invite', {'token': inv2['token'], 'name': 'Revogado', 'password': PASSWORD}), (410, 'invite_invalid'))
        _, inv3 = self.invite('auditor'); self.sql(f"UPDATE mg_invites SET expires_at='2000-01-01 00:00:00' WHERE id={inv3['id']}")
        self.assertEqual(Client(self.origin).err('account/invite-info', query={'token': inv3['token']}), (410, 'invite_invalid'))
        # Conta existente com outro e-mail não aceita convite alheio.
        _, inv4 = self.invite('auditor', email=f'outra-{uuid.uuid4().hex[:5]}@example.test')
        self.assertEqual(self.b.err('workspaces/accept-invite', {'token': inv4['token']}), (403, 'invite_email'))
        # Só a titular convida gestores.
        mgr = self.member('manager'); self.assertEqual(mgr.code('team/invites', {'email': 'x-mgr@example.test', 'role': 'manager'}), 403)
        self.assertEqual(self.a.code('team/invites', {'email': 'x@example.test', 'role': 'owner'}), 422)

    def test_04_context_selector_two_clinics_shared_professional(self):
        # Mesmo profissional nas clínicas A e B: o contexto é explícito e validado no servidor.
        email = f'compartilhado-{uuid.uuid4().hex[:5]}@example.test'
        _, ia = self.invite('professional', email=email)
        p = Client(self.origin); p.ok('account/register-invite', {'token': ia['token'], 'name': 'Profissional compartilhada', 'password': PASSWORD})
        ib = self.b.ok('team/invites', {'email': email, 'role': 'professional'})
        p.ok('workspaces/accept-invite', {'token': ib['token']})
        ws = {w['id'] for w in p.ok('me')['workspaces']}; tb = self.b.ok('me')['tenant']['id']
        self.assertEqual(ws, {self.tenant_a, tb})
        self.assertEqual(p.ok('me')['tenant']['id'], tb)
        p.ok('workspaces/select', {'tenant_id': self.tenant_a}); self.assertEqual(p.ok('me')['tenant']['id'], self.tenant_a)
        other = Client(self.origin); other.ok('account/register', {'name': 'Estranha', 'email': f'est-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica D', 'password': PASSWORD})
        self.assertEqual(other.code('workspaces/select', {'tenant_id': self.tenant_a}), 403)
        # Agenda do profissional compartilhado bloqueia por clínica (cada clínica é um ambiente isolado).
        pid = self.patient(); svc = self.service()
        aid = self.mk(pid, svc, self.local(40, 9), pro=p.ok('me')['id'])
        self.assertEqual(self.b.code(f'appointments/{aid}'), 404)

    def test_05_reception_minimal_professional_own_agenda(self):
        rec = self.member('reception'); fin = self.member('finance'); pr, pid_pro = self.pro()
        pid = self.patient(document='529.982.247-25', insurer_card='123')
        for r in ['finance/entries', 'payouts/batches', 'stock/movements', 'team', 'audit', 'integrations']: self.assertIn(rec.code(r), (403, 404), r)
        self.assertEqual(rec.code('finance/entries'), 403)
        x = rec.ok(f'patients/{pid}'); self.assertNotIn('clinical', json.dumps(x).lower())
        doc = fin.ok('patients', query={'q': '52998224725'})['items'][0]['document']; self.assertNotIn('982247', doc); self.assertTrue(doc)   # financeiro vê CPF mascarado
        svc = self.service()
        mine = self.mk(pid, svc, self.local(41, 9), pro=pid_pro); other = self.mk(self.patient(), svc, self.local(41, 11))
        items = [i['id'] for i in pr.ok('appointments', query={'from': self.day(41), 'to': self.day(41)})['items']]
        self.assertIn(mine, items); self.assertNotIn(other, items)
        self.assertEqual(pr.code(f'appointments/{other}'), 404)
        self.assertEqual(pr.code('appointments', {'kind': 'appointment', 'unit_id': self.unit1, 'patient_id': pid, 'service_id': svc, 'professional_id': pid_pro, 'start_local': self.local(41, 14)}), 403)
        self.assertEqual(rec.code('finance/payments', {'idempotency_key': 'x' * 10}), 403)

    def test_06_unit_permissions(self):
        u2 = self.member('reception', units=[self.unit2]); pr, pid_pro = self.pro()
        pid = self.patient(); svc = self.service()
        a1 = self.mk(pid, svc, self.local(42, 9), pro=pid_pro)
        a2 = self.mk(pid, svc, self.local(42, 11), pro=pid_pro, unit_id=self.unit2)
        ids = [i['id'] for i in u2.ok('appointments', query={'from': self.day(42), 'to': self.day(42)})['items']]
        self.assertEqual(ids, [a2]); self.assertEqual(u2.code(f'appointments/{a1}'), 404)
        self.assertEqual(u2.err('reception', query={'unit_id': self.unit1}), (403, 'forbidden'))
        self.assertEqual([u['id'] for u in u2.ok('me')['units']], [self.unit2])
        self.assertEqual(self.appt(pid, svc, self.local(42, 15), pro=pid_pro, c=u2)[0], 403)   # agendar na unidade 1 é recusado
        # Profissional restrito à unidade 2 não pode ser agendado na unidade 1.
        p2, p2id = self.pro(units=[self.unit2])
        self.assertEqual(self.appt(pid, svc, self.local(42, 16), pro=p2id)[1]['error']['code'], 'professional_unit')

    def test_07_conflicts_rooms_equipment_hours_holiday_concurrency(self):
        pr, pro = self.pro(); pid = self.patient(); svc = self.service()
        room = self.a.ok('resources', {'unit_id': self.unit1, 'kind': 'room', 'name': f'Sala {uuid.uuid4().hex[:4]}', 'capacity': 1})['id']
        eq = self.a.ok('resources', {'unit_id': self.unit1, 'kind': 'equipment', 'name': f'Laser {uuid.uuid4().hex[:4]}'})['id']
        self.mk(pid, svc, self.local(43, 9), pro=pro, room_id=room, equipment_id=eq)
        self.assertEqual(self.appt(self.patient(), svc, self.local(43, 9, 30), pro=pro)[1]['error']['code'], 'schedule_conflict')
        p2, pro2 = self.pro()
        self.assertEqual(self.appt(self.patient(), svc, self.local(43, 9, 30), pro=pro2, room_id=room)[1]['error']['code'], 'resource_conflict')
        self.assertEqual(self.appt(self.patient(), svc, self.local(43, 9, 30), pro=pro2, equipment_id=eq)[1]['error']['code'], 'resource_conflict')
        # Encaixe: autorizado com motivo; nunca sobre bloqueio.
        self.assertEqual(self.appt(self.patient(), svc, self.local(43, 9, 20), pro=pro, is_fit_in=True)[0], 422)  # sem motivo
        fit = self.mk(self.patient(), svc, self.local(43, 9, 20), pro=pro, is_fit_in=True, fit_in_reason='Retorno rápido (fictício)')
        self.assertEqual(self.a.ok(f'appointments/{fit}')['history'][0]['reason'], 'Retorno rápido (fictício)')
        self.a.ok('appointments', {'kind': 'block', 'unit_id': self.unit1, 'professional_id': pro, 'start_local': self.local(43, 14), 'duration_minutes': 60})
        self.assertEqual(self.appt(self.patient(), svc, self.local(43, 14), pro=pro, is_fit_in=True, fit_in_reason='Encaixe sobre bloqueio')[1]['error']['code'], 'schedule_conflict')
        # Manutenção e horários do recurso.
        self.a.ok(f'resources/{room}/events', {'kind': 'maintenance', 'until': self.day(45), 'note': 'Ar-condicionado'})
        self.assertEqual(self.appt(self.patient(), svc, self.local(44, 9), pro=pro2, room_id=room)[1]['error']['code'], 'resource_unavailable')
        # Jornada do profissional e feriado da unidade.
        self.a.ok(f'professionals/{pro2}/hours', {'unit_id': self.unit1, 'hours': [{'weekday': w, 'start': '08:00', 'end': '12:00'} for w in range(7)]})
        self.assertEqual(self.appt(self.patient(), svc, self.local(46, 13), pro=pro2)[1]['error']['code'], 'outside_hours')
        h = self.a.ok('holidays', {'unit_id': self.unit1, 'holiday_on': self.day(47), 'name': 'Feriado municipal fictício'})['id']
        self.assertEqual(self.appt(self.patient(), svc, self.local(47, 9), pro=pro2)[1]['error']['code'], 'holiday')
        self.assertEqual(self.appt(self.patient(), svc, self.local(47, 9), pro=pro2, unit_id=self.unit2)[0], 200)   # feriado só da unidade 1
        self.a.ok(f'holidays/{h}/delete', {})
        # Concorrência: 4 requisições simultâneas para o mesmo horário → exatamente 1 vence.
        start = self.local(48, 10); clients = []
        for _ in range(4):
            c = Client(self.origin); c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a}); clients.append(c)
        pts = [self.patient() for _ in range(4)]
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda i: self.appt(pts[i], svc, start, pro=pro, c=clients[i])[0], range(4)))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])

    def test_08_states_history_recurrence_reschedule(self):
        pr, pro = self.pro(); pid = self.patient(); svc = self.service()
        aid = self.mk(pid, svc, self.local(-1, 9), pro=pro)
        self.assertEqual(self.act(aid, 'complete')[1]['error']['code'], 'invalid_transition')
        self.assertEqual(self.act(aid, 'start')[1]['error']['code'], 'invalid_transition')
        self.finish(aid)
        h = self.a.ok(f'appointments/{aid}')['history']; self.assertEqual([x['to_status'] for x in h], ['requested', 'confirmed', 'waiting', 'in_service', 'completed'])
        self.assertEqual(self.act(aid, 'cancel', reason='Tarde demais')[0], 422)
        fut = self.mk(pid, svc, self.local(49, 9), pro=pro)
        self.assertEqual(self.act(fut, 'no_show')[0], 422)   # falta só depois do horário
        self.assertEqual(self.act(fut, 'cancel')[0], 422)     # cancelamento exige motivo
        # Profissional pode iniciar/realizar o próprio atendimento, mas não cancelar.
        own = self.mk(pid, svc, self.local(-2, 9), pro=pro); self.act(own, 'check_in')
        self.assertEqual(self.act(own, 'start', c=pr)[0], 200); self.assertEqual(self.act(own, 'cancel', c=pr, reason='não pode')[0], 403)
        # Recorrência tudo-ou-nada: um conflito desfaz a série inteira.
        base = self.weekday_offset(50, 1)
        self.mk(self.patient(), svc, self.local(base + 7, 10), pro=pro)
        code, r = self.appt(pid, svc, self.local(base, 10), pro=pro, recurrence={'weekdays': [1], 'count': 3})
        self.assertEqual(code, 409); self.assertFalse(self.sql(f"SELECT 1 FROM mg_appointments WHERE patient_id={pid} AND series_key IS NOT NULL"))
        r = self.a.ok('appointments', {'kind': 'appointment', 'unit_id': self.unit1, 'patient_id': pid, 'service_id': svc, 'professional_id': pro, 'start_local': self.local(base, 14), 'recurrence': {'weekdays': [1, 3], 'count': 4}})
        self.assertEqual(len(r['ids']), 4)
        x = self.act(r['ids'][1], 'cancel', reason='Paciente viajou (fictício)', series=True)[1]['data']; self.assertEqual(x['series_canceled'], 2)
        st = [self.a.ok(f'appointments/{i}')['status'] for i in r['ids']]; self.assertEqual(st, ['requested', 'canceled', 'canceled', 'canceled'])
        # Remarcação: antigo cancelado com histórico, novo com vínculo.
        old = r['ids'][0]; v = self.a.ok(f'appointments/{old}')['version']
        new = self.a.ok(f'appointments/{old}/reschedule', {'version': v, 'start_local': self.local(base, 16), 'reason': 'Pedido do paciente'})['id']
        self.assertEqual(self.a.ok(f'appointments/{old}')['history'][-1]['action'], 'rescheduled')
        self.assertEqual(self.sql(f'SELECT rescheduled_from_id FROM mg_appointments WHERE id={new}')[0]['rescheduled_from_id'], old)
        self.assertEqual(self.a.request(f'appointments/{new}/confirm', {'version': 99})[1]['error']['code'], 'version_conflict')

    def test_09_reception_queue_waitlist_referrals_availability(self):
        rec = self.member('reception'); pr, pro = self.pro(); svc = self.service()
        p1, p2 = self.patient(), self.patient()
        a1 = self.mk(p1, svc, self.local(0, 7), pro=pro); a2 = self.mk(p2, svc, self.local(0, 8), pro=pro)
        self.act(a2, 'check_in', c=rec); time.sleep(1.1); self.act(a1, 'check_in', c=rec)
        q = rec.ok('reception', query={'unit_id': self.unit1, 'date': self.day(0)})
        self.assertEqual([x['id'] for x in q['queue']][:2], [a2, a1])   # ordem de chegada
        self.assertTrue(rec.ok('availability', query={'unit_id': self.unit1, 'professional_id': pro, 'service_id': svc, 'date': self.day(55)})['note'])
        self.a.ok(f'professionals/{pro}/hours', {'unit_id': self.unit1, 'hours': [{'weekday': w, 'start': '08:00', 'end': '12:00'} for w in range(7)]})
        slots = rec.ok('availability', query={'unit_id': self.unit1, 'professional_id': pro, 'service_id': svc, 'date': self.day(55)})['slots']
        self.assertTrue(slots)
        msg = rec.ok(f'appointments/{a1}/reminder', {})
        self.assertIn('wa.me', msg['whatsapp'])
        w = self.a.ok('waitlist', {'patient_id': p1, 'priority': 'high', 'preference': 'Manhãs'})['id']
        self.assertEqual(self.a.code('waitlist', {'patient_id': p1}), 409)
        self.a.ok(f'waitlist/{w}/schedule', {'appointment_id': a1}); self.assertNotIn(w, [x['id'] for x in self.a.ok('waitlist')['items']])
        spec = self.a.ok('specialties', {'name': f'Fonoaudiologia {uuid.uuid4().hex[:4]}', 'product': 'speech'})['id']
        ref = pr.ok('referrals', {'patient_id': p1, 'to_specialty_id': spec, 'priority': 'normal', 'note': 'Avaliar fala (administrativo)'})['id']
        self.assertIn(ref, [r['id'] for r in pr.ok('referrals')['items']])
        self.assertEqual(pr.code(f'referrals/{ref}/schedule', {'appointment_id': a1}), 403)
        self.a.ok(f'referrals/{ref}/schedule', {'appointment_id': a1})

    def test_10_finance_partial_methods_installments_refund_idempotency(self):
        pr, pro = self.pro(); pid = self.patient(); svc = self.service('300,00')
        aid = self.mk(pid, svc, self.local(-3, 9), pro=pro); self.finish(aid)
        e = self.entry_of(aid); self.assertEqual((e['amount'], e['status']), ('300.00', 'open'))
        self.assertEqual(self.sql(f'SELECT COUNT(*) n FROM mg_billing_entries WHERE appointment_id={aid}')[0]['n'], 1)
        self.assertEqual(self.pay(e['id'], '400,00')[1]['error']['code'], 'overpayment')
        key = uuid.uuid4().hex
        p1 = self.pay(e['id'], '100,00', 'pix', key)[1]['data']; self.assertFalse(p1['replayed'])
        self.assertTrue(self.pay(e['id'], '100,00', 'pix', key)[1]['data']['replayed'])          # repetição idempotente
        self.assertEqual(self.pay(e['id'], '90,00', 'pix', key)[1]['error']['code'], 'idempotency_conflict')
        self.assertEqual(self.entry_of(aid)['status'], 'partial')
        p2 = self.pay(e['id'], '200,00', 'credito', fee='6,00')[1]['data']
        self.assertEqual(self.entry_of(aid)['status'], 'paid')
        self.assertEqual(self.a.code(f'finance/entries/{e["id"]}/cancel', {'reason': 'Teste'}), 422)
        r = self.a.ok(f'finance/payments/{p2["id"]}/refund', {'reason': 'Desistência (fictício)'}); self.assertFalse(r['replayed'])
        self.assertTrue(self.a.ok(f'finance/payments/{p2["id"]}/refund', {'reason': 'De novo'})['replayed'])
        self.assertEqual(self.entry_of(aid)['status'], 'partial')
        self.assertEqual(self.sql(f'SELECT amount FROM mg_payments WHERE id={r["id"]}')[0]['amount'], '-200.00')   # compensatório, nada apagado
        self.assertEqual(self.a.code(f'finance/payments/{r["id"]}/refund', {'reason': 'Estorno do estorno'}), 422)
        # Parcelamento sem perder centavos, competência ≠ vencimento.
        ids = self.a.ok('finance/entries', {'unit_id': self.unit1, 'patient_id': pid, 'description': 'Tratamento fictício', 'gross': '100,00', 'discount': '0,01', 'installments': 3, 'competence_date': self.day(-30), 'due_date': self.day(5)})['ids']
        rows = self.sql(f'SELECT amount,due_date,competence_date FROM mg_billing_entries WHERE id IN ({",".join(map(str, ids))}) ORDER BY installment_no')
        self.assertEqual(sum(round(float(x['amount']) * 100) for x in rows), 9999)
        self.assertEqual(len({x['due_date'] for x in rows}), 3); self.assertEqual({x['competence_date'] for x in rows}, {self.day(-30)})
        # Um pagamento quitando duas parcelas (mesma unidade); outra unidade é recusada.
        self.a.ok('finance/payments', {'idempotency_key': uuid.uuid4().hex, 'method': 'dinheiro', 'allocations': [{'entry_id': ids[0], 'amount': rows[0]['amount'].replace('.', ',')}, {'entry_id': ids[1], 'amount': '10,00'}]})
        other = self.a.ok('finance/entries', {'unit_id': self.unit2, 'description': 'Outra unidade', 'gross': '50,00'})['ids'][0]
        self.assertEqual(self.a.code('finance/payments', {'idempotency_key': uuid.uuid4().hex, 'method': 'pix', 'allocations': [{'entry_id': ids[2], 'amount': '1,00'}, {'entry_id': other, 'amount': '1,00'}]}), 422)
        # Pagamentos concorrentes no mesmo lançamento não ultrapassam o saldo.
        e2 = self.a.ok('finance/entries', {'unit_id': self.unit1, 'description': 'Concorrência', 'gross': '100,00'})['ids'][0]
        clients = []
        for _ in range(3):
            c = Client(self.origin); c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a}); clients.append(c)
        with concurrent.futures.ThreadPoolExecutor(3) as pool: codes = list(pool.map(lambda c: self.pay(e2, '60,00', c=c)[0], clients))
        self.assertEqual(sorted(codes), [200, 422, 422])
        # Reconciliação e caixa.
        self.a.ok(f'finance/payments/{p1["id"]}/reconcile', {})
        cash = self.a.ok('finance/cash', query={'from': self.day(-1), 'to': self.day(0), 'unit_id': self.unit1})
        self.assertEqual(cash['totals']['refunded'], 20000); self.assertGreaterEqual(cash['totals']['fees'], 600)

    def test_11_webhook_hmac_idempotent_out_of_order(self):
        secret = self.a.ok('settings/webhook-secret', {})['secret']
        self.assertNotIn(secret, json.dumps(self.sql("SELECT settings_json FROM mg_settings")))
        entry = self.a.ok('finance/entries', {'unit_id': self.unit1, 'description': 'Cobrança via gateway', 'gross': '150,00'})['ids'][0]
        url = f'{self.origin}/api/management-webhook.php?tenant={self.tenant_a}'

        def send(ev, sig_secret=secret, ts=None):
            raw = json.dumps(ev).encode(); ts = ts or int(time.time())
            sig = hmac.new(sig_secret.encode(), f'{ts}.'.encode() + raw, hashlib.sha256).hexdigest()
            req = urllib.request.Request(url, data=raw, headers={'Content-Type': 'application/json', 'X-Vortexis-Signature': f't={ts},v1={sig}'})
            try: r = urllib.request.urlopen(req, timeout=30)
            except urllib.error.HTTPError as e: r = e
            with r: return r.status, json.loads(r.read() or b'{}')
        ok = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.confirmed', 'occurred_at': '2026-01-10T12:00:00Z', 'data': {'entry_id': entry, 'amount': '150.00', 'fee': '4.50', 'method': 'pix'}}
        refund = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.refunded', 'occurred_at': '2026-01-11T12:00:00Z', 'data': {'payment_event_id': ok['id']}}
        self.assertEqual(send(ok, 'segredo-errado')[0], 401)
        self.assertEqual(send(ok, ts=int(time.time()) - 900)[0], 401)
        self.assertEqual(send(refund)[0], 409)        # fora de ordem: nada registrado, gateway reenvia
        self.assertFalse(self.sql(f"SELECT 1 FROM mg_webhook_events WHERE event_id='{refund['id']}'"))
        c, r = send(ok); self.assertEqual((c, r['status']), (200, 'processed'))
        c, r = send(ok); self.assertEqual((c, r.get('duplicate')), (200, True))
        changed = dict(ok, data=dict(ok['data'], amount='1.00')); self.assertEqual(send(changed)[0], 409)
        self.assertEqual(self.sql(f'SELECT status FROM mg_billing_entries WHERE id={entry}')[0]['status'], 'paid')
        self.assertEqual(self.sql(f"SELECT COUNT(*) n FROM mg_payments WHERE idempotency_key LIKE 'wh:gatewayteste:{ok['id']}'")[0]['n'], 1)
        c, r = send(refund); self.assertEqual((c, r['status']), (200, 'processed'))
        self.assertEqual(self.sql(f'SELECT status FROM mg_billing_entries WHERE id={entry}')[0]['status'], 'open')
        big = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.confirmed', 'occurred_at': '2026-01-12T12:00:00Z', 'data': {'entry_id': entry, 'amount': '999.00'}}
        c, r = send(big); self.assertEqual(r['status'], 'rejected')     # valor conferido no servidor
        ghost = dict(big, id='evt_' + uuid.uuid4().hex, data={'entry_id': 999999, 'amount': '1.00'}); self.assertEqual(send(ghost)[1]['status'], 'rejected')

    def test_12_payouts_frozen_rules_batches_refund_adjustment(self):
        fin = self.member('finance'); pr, pro = self.pro(); pid = self.patient(); svc = self.service('200,00')
        self.assertEqual(fin.code('payouts/rules', {'professional_id': pro, 'kind': 'percent', 'value': '150', 'base': 'gross'}), 422)
        fin.ok('payouts/rules', {'professional_id': pro, 'kind': 'percent', 'value': '40', 'base': 'gross', 'valid_from': self.day(-30)})
        a1 = self.mk(pid, svc, self.local(-4, 9), pro=pro); self.finish(a1)
        item = self.sql(f"SELECT amount,rule_snapshot FROM mg_payout_items WHERE source_key='appt:{a1}'")[0]; self.assertEqual(item['amount'], '80.00')
        # Mudança futura da regra não altera o que já foi calculado.
        fin.ok('payouts/rules', {'professional_id': pro, 'kind': 'fixed', 'value': '50', 'base': 'gross', 'valid_from': self.day(-2)})
        self.assertEqual(self.sql(f"SELECT amount FROM mg_payout_items WHERE source_key='appt:{a1}'")[0]['amount'], '80.00')
        a2 = self.mk(pid, svc, self.local(-1, 9), pro=pro); self.finish(a2)
        self.assertEqual(self.sql(f"SELECT amount FROM mg_payout_items WHERE source_key='appt:{a2}'")[0]['amount'], '50.00')
        self.assertEqual(fin.code('payouts/rules', {'professional_id': pro, 'kind': 'fixed', 'value': '1', 'valid_from': self.day(-2)}), 409)
        # Lote: aberto → fechado (finance) → aprovado (titular) → pago; cada passo idempotente.
        b = fin.ok('payouts/batches', {'professional_id': pro, 'period_from': self.day(-10), 'period_to': self.day(0)})['id']
        self.assertEqual(fin.err('payouts/batches', {'professional_id': pro, 'period_from': self.day(-10), 'period_to': self.day(0)}), (409, 'batch_open'))
        c1 = fin.ok(f'payouts/batches/{b}/close', {}); self.assertEqual((c1['status'], c1['total']), ('closed', '130.00'))
        self.assertTrue(fin.ok(f'payouts/batches/{b}/close', {})['replayed'])
        self.assertEqual(fin.code(f'payouts/batches/{b}/approve', {}), 403)             # financeiro sem permissão de aprovar
        self.assertEqual(self.a.ok(f'payouts/batches/{b}/approve', {})['status'], 'approved')
        self.assertEqual(fin.code(f'payouts/batches/{b}/refresh', {}), 422)
        paid = fin.ok(f'payouts/batches/{b}/pay', {'method': 'pix'}); self.assertEqual(paid['status'], 'paid')
        self.assertTrue(fin.ok(f'payouts/batches/{b}/pay', {})['replayed'])
        self.assertEqual(self.sql(f'SELECT COUNT(*) n FROM mg_expenses WHERE description LIKE "Repasse lote #{b} %"')[0]['n'], 1)
        # Segregação: gestor com aprovação que fechou não aprova o próprio fechamento.
        mgr = self.member('manager'); self.a.ok(f'team/{mgr.me["id"]}', {'permissions': ['payouts.read', 'payouts.manage', 'payouts.approve', 'finance.read']})
        # Base recebida: estorno depois do fechamento vira item negativo no próximo lote.
        fin.ok('payouts/rules', {'professional_id': pro, 'kind': 'percent', 'value': '50', 'base': 'received', 'valid_from': self.day(0)})
        a3 = self.mk(pid, svc, self.local(0, 6), pro=pro); self.finish(a3); e = self.entry_of(a3)
        p = self.pay(e['id'], '200,00')[1]['data']
        b2 = mgr.ok('payouts/batches', {'professional_id': pro, 'period_from': self.day(0), 'period_to': self.day(0)})['id']
        self.assertEqual(mgr.ok(f'payouts/batches/{b2}/close', {})['total'], '100.00')
        self.assertEqual(mgr.err(f'payouts/batches/{b2}/approve', {}), (403, 'segregation'))
        self.a.ok(f'finance/payments/{p["id"]}/refund', {'reason': 'Estorno após fechamento'})
        self.assertEqual(self.sql(f'SELECT total FROM mg_payout_batches WHERE id={b2}')[0]['total'], '100.00')   # lote fechado não muda
        adj = self.sql(f"SELECT amount,batch_id FROM mg_payout_items WHERE professional_id={pro} AND source_key LIKE 'rev:%'")
        self.assertEqual((adj[0]['amount'], adj[0]['batch_id']), ('-100.00', None))
        mine = pr.ok('payouts/mine', query={'from': self.day(-10), 'to': self.day(0)}); self.assertTrue(mine['items'])
        self.assertEqual(pr.code('payouts/batches'), 403)

    def test_13_stock_lots_transfer_adjust_concurrency_alerts(self):
        sk = f'LUV-{uuid.uuid4().hex[:5]}'
        item = self.a.ok('stock/items', {'sku': sk, 'name': 'Luva fictícia', 'measure_unit': 'cx', 'min_qty': '5', 'tracks_lots': True})['id']
        self.assertEqual(self.a.code('stock/in', {'item_id': item, 'unit_id': self.unit1, 'qty': '10'}), 422)   # exige lote
        self.a.ok('stock/in', {'item_id': item, 'unit_id': self.unit1, 'qty': '10', 'lot': 'L1', 'expires_on': self.day(10), 'unit_cost': '12,50'})
        self.assertEqual(self.a.err('stock/out', {'item_id': item, 'unit_id': self.unit1, 'qty': '11', 'lot': 'L1'}), (409, 'insufficient_stock'))
        clients = []
        for _ in range(4):
            c = Client(self.origin); c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a}); clients.append(c)
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: c.code('stock/out', {'item_id': item, 'unit_id': self.unit1, 'qty': '3', 'lot': 'L1'}), clients))
        self.assertEqual(sorted(codes), [200, 200, 200, 409])
        key = uuid.uuid4().hex
        t = self.a.ok('stock/transfer', {'item_id': item, 'from_unit_id': self.unit1, 'to_unit_id': self.unit2, 'qty': '1', 'lot': 'L1', 'idempotency_key': key})
        self.assertTrue(self.a.ok('stock/transfer', {'item_id': item, 'from_unit_id': self.unit1, 'to_unit_id': self.unit2, 'qty': '1', 'lot': 'L1', 'idempotency_key': key})['replayed'])
        self.assertEqual(self.a.code('stock/transfer', {'item_id': item, 'from_unit_id': self.unit1, 'to_unit_id': self.unit2, 'qty': '5', 'lot': 'L1'}), 409)
        self.assertEqual(self.a.code('stock/adjust', {'item_id': item, 'unit_id': self.unit2, 'qty': '-1', 'lot': 'L1'}), 422)   # sem justificativa
        self.a.ok('stock/adjust', {'item_id': item, 'unit_id': self.unit2, 'qty': '-1', 'lot': 'L1', 'reason': 'Embalagem danificada'})
        bal = {(b['unit_id'], b['lot']): b['qty'] for b in self.sql(f'SELECT unit_id,lot,qty FROM mg_inventory_balances WHERE item_id={item}')}
        self.assertEqual((bal[(self.unit1, 'L1')], bal[(self.unit2, 'L1')]), ('0.000', '0.000'))
        self.assertEqual(self.sql(f"SELECT COUNT(*) n FROM mg_stock_movements WHERE transfer_key='{t['transfer_key']}'")[0]['n'], 2)
        self.a.ok('stock/in', {'item_id': item, 'unit_id': self.unit1, 'qty': '2', 'lot': 'L2', 'expires_on': self.day(-1)})
        al = self.a.ok('stock', query={'unit_id': self.unit1})['alerts']
        self.assertIn(item, [x['item_id'] for x in al['low']]); self.assertTrue([x for x in al['expiring'] if x['lot'] == 'L2' and x['expired']])
        # Política de saldo negativo (configurável pela gestão).
        self.a.ok('settings', {'allow_negative_stock': True}); self.a.ok('stock/out', {'item_id': item, 'unit_id': self.unit1, 'qty': '3', 'lot': 'L2'})
        self.assertTrue(self.a.ok('stock')['alerts']['negative']); self.a.ok('settings', {'allow_negative_stock': False})
        rec = self.member('reception'); self.assertEqual(rec.code('stock'), 403)

    def test_14_reports_dashboard_consistency_and_protected_export(self):
        pid = self.patient(); svc = self.service('120,00'); pr, pro = self.pro()
        for h in (9, 11): aid = self.mk(pid, svc, self.local(-5, h), pro=pro); self.finish(aid)
        ns = self.mk(pid, svc, self.local(-5, 14), pro=pro); self.act(ns, 'no_show')
        q = {'from': self.day(-5), 'to': self.day(-5), 'professional_id': pro}
        d = self.a.ok('dashboard', query=q); cards = {c['key']: c for c in d['cards']}
        self.assertEqual((cards['completed']['value'], cards['no_show_rate']['numerator'], cards['no_show_rate']['denominator']), (2, 1, 3))
        self.assertTrue(all(c['definition'] for c in d['cards'] + d['finance']['cards']))
        billed = {c['key']: c for c in d['finance']['cards']}['billed']['cents']; self.assertEqual(billed, 24000)
        rep = self.a.ok('reports/appointments', query=q); self.assertEqual(rep['summary']['Total'], 3)
        drill = cards['no_show_rate']['drill']['params']; self.assertEqual(drill['status'], 'no_show')
        # Exportação protegida: token de uso limitado, só para quem pediu, auditado, CSV sem fórmulas.
        self.patient(name='=HYPERLINK("http://x") fictício')
        ex = self.a.ok('reports/exports', {'type': 'appointments', 'format': 'csv', **q})
        for _ in range(3):
            code, (body, ctype) = self.a.request('reports/exports/download', query={'token': ex['token']}); self.assertEqual(code, 200); self.assertIn('text/csv', ctype)
        self.assertEqual(self.a.err('reports/exports/download', query={'token': ex['token']}), (410, 'export_expired'))
        ex2 = self.a.ok('reports/exports', {'type': 'payments', 'format': 'pdf'}); mgr = self.member('manager')
        self.assertEqual(mgr.code('reports/exports/download', query={'token': ex2['token']}), 404)
        code, (body, ctype) = self.a.request('reports/exports/download', query={'token': ex2['token']}); self.assertTrue(body.startswith(b'%PDF'))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='mg.export.downloaded'"))
        rec = self.member('reception'); self.assertEqual(rec.code('reports/exports', {'type': 'receivables'}), 403); self.assertEqual(rec.code('reports/payments'), 403)
        self.assertEqual(rec.ok('dashboard')['finance'], None)

    def test_15_product_events_read_only_adapter(self):
        # Ambiente Speech fictício do mesmo usuário (fixture direta no banco descartável), vinculado via API.
        uid = self.a_me['id']
        self.sql(f"INSERT INTO tenants(name,owner_user_id,timezone,product) VALUES ('Fono A fictícia',{uid},'America/Sao_Paulo','speech')")
        sp = self.sql("SELECT MAX(id) id FROM tenants WHERE product='speech'")[0]['id']
        self.sql(f"INSERT INTO sp_memberships(tenant_id,user_id,role,is_professional,status) VALUES ({sp},{uid},'manager',1,'active')")
        self.sql(f"INSERT INTO sp_patients(tenant_id,name,notes,created_by) VALUES ({sp},'Paciente da fono fictício','',{uid})")
        spp = self.sql(f'SELECT MAX(id) id FROM sp_patients WHERE tenant_id={sp}')[0]['id']
        start = self.day(60) + ' 13:00:00'; end = self.day(60) + ' 14:00:00'
        self.sql(f"INSERT INTO sp_appointments(tenant_id,kind,patient_id,professional_id,start_at,end_at,status,created_by,notes) VALUES ({sp},'appointment',{spp},{uid},'{start}','{end}','scheduled',{uid},'NOTA CLINICA SIGILOSA')")
        stranger = self.member('manager'); self.assertEqual(stranger.err('integrations', {'product': 'speech', 'product_tenant_id': sp, 'unit_id': self.unit1}), (403, 'link_forbidden'))
        self.assertIn(sp, [x['product_tenant_id'] for x in self.a.ok('integrations')['candidates']])
        link = self.a.ok('integrations', {'product': 'speech', 'product_tenant_id': sp, 'unit_id': self.unit1, 'include_finance': True})['id']
        ag = self.a.ok('appointments', query={'from': self.day(60), 'to': self.day(60)})
        ext = [e for e in ag['external'] if e['origin'] == 'speech']; self.assertEqual(len(ext), 1)
        self.assertTrue(ext[0]['read_only']); self.assertTrue(ext[0]['uid'].startswith(f'speech:{sp}:'))
        self.assertNotIn('SIGILOSA', json.dumps(ag))
        # O mesmo profissional fica ocupado também no Management (conflito com o produto vinculado).
        code, r = self.appt(self.patient(), self.service(), self.local(60, 10), pro=uid)   # 13h UTC = 10h BRT
        self.assertEqual((code, r['error']['code']), (409, 'schedule_conflict'))
        self.a.ok(f'integrations/{link}/revoke', {})
        self.assertFalse([e for e in self.a.ok('appointments', query={'from': self.day(60), 'to': self.day(60)})['external'] if e['origin'] == 'speech'])
        self.assertEqual(self.appt(self.patient(), self.service(), self.local(60, 10), pro=uid)[0], 200)

    def test_15b_medical_adapter_read_only(self):
        # Ambiente Medical fictício do mesmo usuário: consulta "aguardando" aparece somente leitura, sem motivo nem notas.
        uid = self.a_me['id']
        self.sql(f"INSERT INTO tenants(name,owner_user_id,timezone,product) VALUES ('Medical A fictícia',{uid},'America/Sao_Paulo','medical')")
        md = self.sql("SELECT MAX(id) id FROM tenants WHERE product='medical'")[0]['id']
        self.sql(f"INSERT INTO md_memberships(tenant_id,user_id,role,is_professional,status) VALUES ({md},{uid},'manager',1,'active')")
        self.sql(f"INSERT INTO md_patients(tenant_id,name,notes,created_by) VALUES ({md},'Paciente médico fictício','',{uid})")
        mp = self.sql(f'SELECT MAX(id) id FROM md_patients WHERE tenant_id={md}')[0]['id']
        start = self.day(61) + ' 13:00:00'; end = self.day(61) + ' 13:30:00'
        self.sql(f"INSERT INTO md_appointments(tenant_id,kind,patient_id,professional_id,start_at,end_at,status,created_by,notes) VALUES ({md},'appointment',{mp},{uid},'{start}','{end}','waiting',{uid},'MOTIVO CLINICO SIGILOSO')")
        link = self.a.ok('integrations', {'product': 'medical', 'product_tenant_id': md, 'unit_id': self.unit1})['id']
        ag = self.a.ok('appointments', query={'from': self.day(61), 'to': self.day(61)})
        ext = [e for e in ag['external'] if e['origin'] == 'medical']; self.assertEqual(len(ext), 1)
        self.assertTrue(ext[0]['read_only']); self.assertEqual(ext[0]['status'], 'waiting'); self.assertNotIn('SIGILOSO', json.dumps(ag))
        self.assertEqual(self.appt(self.patient(), self.service(), self.local(61, 10), pro=uid)[1]['error']['code'], 'schedule_conflict')
        self.a.ok(f'integrations/{link}/revoke', {})

    def test_15c_vet_adapter_read_only(self):
        # Ambiente Vet fictício do mesmo usuário: atendimento aparece somente leitura, sem motivo nem notas e sem nome do animal.
        uid = self.a_me['id']
        self.sql(f"INSERT INTO tenants(name,owner_user_id,timezone,product) VALUES ('Vet A fictícia',{uid},'America/Sao_Paulo','vet')")
        vt = self.sql("SELECT MAX(id) id FROM tenants WHERE product='vet'")[0]['id']
        self.sql(f"INSERT INTO vt_memberships(tenant_id,user_id,role,is_professional,status) VALUES ({vt},{uid},'manager',1,'active')")
        self.sql(f"INSERT INTO vt_species(tenant_id,name) VALUES ({vt},'Cão')")
        sp = self.sql(f'SELECT MAX(id) id FROM vt_species WHERE tenant_id={vt}')[0]['id']
        self.sql(f"INSERT INTO vt_animals(tenant_id,name,species_id,notes,created_by) VALUES ({vt},'Animal fictício',{sp},'',{uid})")
        an = self.sql(f'SELECT MAX(id) id FROM vt_animals WHERE tenant_id={vt}')[0]['id']
        start = self.day(62) + ' 13:00:00'; end = self.day(62) + ' 13:30:00'
        self.sql(f"INSERT INTO vt_appointments(tenant_id,kind,animal_id,professional_id,start_at,end_at,status,created_by,notes) VALUES ({vt},'appointment',{an},{uid},'{start}','{end}','confirmed',{uid},'MOTIVO CLINICO SIGILOSO')")
        link = self.a.ok('integrations', {'product': 'vet', 'product_tenant_id': vt, 'unit_id': self.unit1})['id']
        ag = self.a.ok('appointments', query={'from': self.day(62), 'to': self.day(62)})
        ext = [e for e in ag['external'] if e['origin'] == 'vet']; self.assertEqual(len(ext), 1)
        self.assertTrue(ext[0]['read_only']); self.assertNotIn('SIGILOSO', json.dumps(ag)); self.assertNotIn('Animal fictício', json.dumps(ag))
        self.assertEqual(self.appt(self.patient(), self.service(), self.local(62, 10), pro=uid)[1]['error']['code'], 'schedule_conflict')
        self.a.ok(f'integrations/{link}/revoke', {})

    def test_16_isolation_injection_xss_audit(self):
        pid = self.patient(name='<img src=x onerror=alert(1)> Fictício')
        d = self.a.ok(f'patients/{pid}'); self.assertIn('<img', (d.get('patient') or d)['name'])
        self.assertEqual(self.b.code(f'patients/{pid}'), 404)
        e = self.a.ok('finance/entries', {'unit_id': self.unit1, 'description': 'Isolamento', 'gross': '10,00'})['ids'][0]
        self.assertEqual(self.b.code(f'finance/entries/{e}'), 404)
        self.assertEqual(self.b.code('finance/payments', {'idempotency_key': uuid.uuid4().hex, 'method': 'pix', 'allocations': [{'entry_id': e, 'amount': '1,00'}]}), 404)
        self.assertFalse(self.sql(f'SELECT 1 FROM mg_payment_allocations WHERE entry_id={e}'))
        self.assertEqual(self.b.code(f'units/{self.unit1}', {'name': 'Invasão'}), 404)
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 'x'='x"})['total'], 0)
        self.assertEqual(self.a.code('appointments', query={'from': "2026-01-01' OR 1=1 --"}), 422)
        self.assertEqual(self.a.code('finance/entries', query={'status': 'paid; DROP TABLE x'}), 422)
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action LIKE 'mg.%' LIMIT 1"))

    def test_17_suspend_member_keeps_history(self):
        rec = self.member('reception'); pid = self.patient(c=rec)
        self.a.ok(f'team/{rec.me["id"]}', {'status': 'suspended', 'suspended_reason': 'Afastamento (fictício)'})
        self.assertEqual(rec.err('patients'), (403, 'tenant_required'))
        self.assertTrue(self.sql(f'SELECT 1 FROM mg_patients WHERE id={pid} AND created_by={rec.me["id"]}'))
        self.assertEqual(self.a.code(f'team/{self.a_me["id"]}', {'status': 'suspended', 'suspended_reason': 'eu mesma'}), 422)
        self.a.ok(f'team/{rec.me["id"]}', {'status': 'active'}); rec.ok('workspaces/select', {'tenant_id': self.tenant_a})
        self.assertEqual(rec.code('patients'), 200)

    def test_18_cron_reminders_retries(self):
        pid = self.patient(); svc = self.service()
        aid = self.mk(pid, svc, self.local(70, 9), pro=self.a_me['id'])
        self.sql(f"UPDATE mg_appointments SET start_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 3 HOUR),end_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 4 HOUR) WHERE id={aid}")
        self.sql(f"INSERT INTO mg_notification_jobs(tenant_id,kind,dedupe_key,payload_json) VALUES ({self.tenant_a},'fail_test','fail:{uuid.uuid4().hex}','{{}}')")
        out = json.loads(self.helper_cron())
        self.assertGreaterEqual(out['reminders'], 1); self.assertGreaterEqual(out['retry'], 1)
        out2 = json.loads(self.helper_cron()); self.assertEqual(out2['reminders'], 0)   # deduplicado
        self.assertTrue(self.a.ok('notifications/reminders')['items'])
        self.sql("UPDATE mg_notification_jobs SET attempts=4,next_attempt_at=UTC_TIMESTAMP() WHERE kind='fail_test'")
        self.helper_cron(); self.assertEqual(self.sql("SELECT status FROM mg_notification_jobs WHERE kind='fail_test'")[0]['status'], 'failed')
        self.assertTrue([a for a in self.a.ok('alerts')['items'] if a['key'].startswith('jobs_failed')])

    def test_19_admin_creates_account_and_prices(self):
        email = f'adm-{uuid.uuid4().hex[:5]}@example.test'
        self.admin.ok('platform/tenants', {'name': 'Gestor criado pelo admin', 'workspace': 'Clínica do admin', 'email': email, 'password': PASSWORD, 'product': 'management'}, central=True)
        t = self.sql(f"SELECT t.product,m.role FROM tenants t JOIN mg_memberships m ON m.tenant_id=t.id JOIN users u ON u.id=m.user_id WHERE u.email='{email}'")[0]
        self.assertEqual((t['product'], t['role']), ('management', 'owner'))
        s = self.admin.ok('admin/settings', central=True); self.assertIn('mg_monthly_cents', s)

    def helper_cron(self):
        import subprocess
        from api_base import PHP_CMD
        return subprocess.run(PHP_CMD + [str(self.fixture / 'scripts/management-cron.php')], check=True, capture_output=True, text=True, encoding='utf-8').stdout.strip().splitlines()[-1]


if __name__ == '__main__':
    unittest.main(verbosity=2)

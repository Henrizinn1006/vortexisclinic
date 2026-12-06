"""Vortexis Dental: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/dental/api_integration.py --php caminho/para/php
"""
import concurrent.futures
import json
from pathlib import Path
import sys
import unittest
import urllib.request
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
from api_base import Client, SuiteAPITest, PASSWORD  # noqa: E402

PDF = b'%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<<>>\n' + b' ' * 120 + b'\n%%EOF\n'


def proportional(discount, accepted, subtotal):
    """Desconto proporcional ao aceito, arredondado ao centavo (meio para cima): cálculo independente do servidor."""
    if subtotal == 0: return 0
    num = discount * accepted * 2 + subtotal
    return num // (2 * subtotal)


class DentalAPI(SuiteAPITest):
    PRODUCT = 'dental'
    API = 'dental.php'

    # ---------- helpers ----------
    def patient(self, c=None, name=None, **extra):
        c = c or self.a
        return c.ok('patients', {'name': name or f'Paciente fictício {self.counter}-{uuid.uuid4().hex[:4]}', 'phone': '(11) 95555-0000', 'email': 'paciente@example.test', 'contact_preference': 'whatsapp', **extra})['id']

    def procedure(self, c=None, **extra):
        c = c or self.a
        return c.ok('procedures', {'name': f'Procedimento fictício {uuid.uuid4().hex[:5]}', 'specialty': 'Dentística', 'duration_minutes': 40, 'price': '300,00', 'estimated_cost': '40,00', 'tooth_scope': 'none', 'requires_room': False, **extra})['id']

    def chair(self, name=None):
        return self.a.ok('resources', {'kind': 'room', 'name': name or f'Cadeira {uuid.uuid4().hex[:4]}', 'capacity': 1})['id']

    def appt(self, patient, start, c=None, **extra):
        c = c or self.a
        return c.request('appointments', {'kind': 'appointment', 'patient_id': patient, 'professional_id': extra.pop('professional_id', self.a_me['id']), 'start_local': start, **extra})

    def plan(self, pid, items, c=None):
        return (c or self.a).ok('plans', {'patient_id': pid, 'title': 'Plano fictício', 'objectives': 'Objetivo fictício', 'items': items})['id']

    # ---------- testes ----------
    def test_01_subscription_pending_then_courtesy(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        self.assertEqual(self.a.err('patients'), (402, 'subscription_required'))
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.assertTrue(self.token.startswith('VD-'))
        self.a.ok('subscription/redeem', {'token': self.token})
        self.assertTrue(self.a.ok('subscription/redeem', {'token': self.token})['already_redeemed'])
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'reminder_hours': 24, 'reminder_template': 'Olá, {nome}! Horário em {data} às {hora} na {ambiente}.', 'portal_enabled': True, 'max_discount_percent': 10, 'quote_validity_days': 30})
        self.assertTrue(self.a.ok('me')['settings']['portal_enabled'])

    def test_02_unauthenticated_and_csrf(self):
        anon = Client(self.origin)
        for route in ['me', 'patients', 'charts', 'plans', 'quotes', 'inventory/items', 'records', 'reports/financial']: self.assertEqual(anon.code(route), 401, route)
        self.assertEqual(anon.code('portal/me'), 401)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)

    def test_03_patients_insurer_duplicates_isolation_xss_sqli(self):
        ins = self.a.ok('insurers', {'name': f'Convênio fictício {uuid.uuid4().hex[:4]}', 'ans_code': '000000'})['id']
        pid = self.patient(name='Maria Duplicada Fictícia', cpf='529.982.247-25', birth_date='1990-05-01', insurer_id=ins, insurance_card='123')
        self.assertEqual(self.a.ok(f'patients/{pid}')['insurer']['id'], ins)
        r = self.a.ok('patients', {'name': 'Outra pessoa', 'cpf': '529.982.247-25'}); self.assertTrue(any(d['id'] == pid for d in r['possible_duplicates']))
        self.assertFalse(self.b.ok('patients/duplicates', {'cpf': '529.982.247-25'})['items'])
        self.assertEqual(self.b.code(f'patients/{pid}'), 404)
        self.assertEqual(self.b.code('patients', {'name': 'Convênio alheio', 'insurer_id': ins}), 404)
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 'x'='x"})['total'], 0)
        x = self.patient(name='<script>alert(1)</script> Fictício'); self.assertIn('<script>', self.a.ok(f'patients/{x}')['patient']['name'])

    def test_04_schedule_chair_conflict_concurrency_recurrence(self):
        pid = self.patient(); ch = self.chair(); proc = self.procedure(requires_room=True)
        self.assertEqual(self.appt(pid, self.local(20, 10), service_id=proc)[0], 422)  # exige cadeira
        self.assertEqual(self.appt(pid, self.local(20, 10), service_id=proc, room_id=ch)[0], 200)
        dentist = self.member('dentist')
        code, r = self.appt(self.patient(), self.local(20, 10, 20), service_id=proc, room_id=ch, professional_id=dentist.me['id'])
        self.assertEqual(code, 409); self.assertIn('cadeira', r['error']['message'].lower())
        self.assertEqual(self.appt(self.patient(), self.local(20, 10, 20), duration_minutes=30)[0], 409)  # mesmo dentista
        start = self.local(22, 9); clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: self.appt(pid, start, c, duration_minutes=30, room_id=ch)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])
        wd = self.weekday_offset(30, 2)
        s = self.a.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'purpose': 'manutencao', 'duration_minutes': 30, 'professional_id': self.a_me['id'], 'start_local': self.local(wd, 8), 'recurrence': {'weekdays': [2], 'count': 4}})
        self.assertEqual(len(s['ids']), 4)
        blocker = self.appt(self.patient(), self.local(wd + 14, 8), duration_minutes=30)
        self.assertEqual(blocker[0], 409)  # ocupado pela série
        before = len(self.a.ok('appointments', query={'from': self.day(wd + 40), 'to': self.day(wd + 70)})['items'])
        self.assertEqual(self.a.code('appointments', {'kind': 'appointment', 'patient_id': pid, 'duration_minutes': 30, 'professional_id': self.a_me['id'], 'start_local': self.local(wd + 42, 8), 'recurrence': {'weekdays': [2], 'count': 3}}), 200)
        self.assertEqual(self.a.code('appointments', {'kind': 'appointment', 'patient_id': self.patient(), 'duration_minutes': 30, 'professional_id': self.a_me['id'], 'start_local': self.local(wd + 35, 8), 'recurrence': {'weekdays': [2], 'count': 3}}), 409)  # conflita na 2a ocorrência
        after = len(self.a.ok('appointments', query={'from': self.day(wd + 30), 'to': self.day(wd + 70)})['items'])
        self.assertEqual(after - before, 3)  # série conflitante não criou nenhuma

    def test_05_roles_and_care_team(self):
        pid = self.patient()
        self.a.ok('records', {'patient_id': pid, 'kind': 'note', 'content': {'notes': 'Anotação fictícia'}, 'finalize': True})
        manager = self.member('manager', professional=False)
        for route in ['records', 'charts', 'record/timeline']: self.assertEqual(manager.code(route, query={'patient_id': pid}), 403, route)
        self.assertEqual(manager.code('team'), 200); self.assertEqual(manager.code('finance/summary'), 200)
        rec = self.member('reception')
        for route in ['records', 'charts', 'attachments', 'record/pdf', 'ortho-events']: self.assertEqual(rec.code(route, query={'patient_id': pid}), 403, route)
        self.assertEqual(rec.code('quotes'), 200); self.assertEqual(rec.code('patients'), 200); self.assertFalse(rec.ok(f'patients/{pid}')['clinical_access'])
        self.assertEqual(rec.code('plans', {'patient_id': pid, 'title': 'Tentativa', 'items': []}), 403)
        stock = self.member('stock')
        self.assertEqual(stock.code('patients'), 403); self.assertEqual(stock.code('inventory/items'), 200); self.assertEqual(stock.code('finance/summary'), 403)
        dentist = self.member('dentist')
        self.assertEqual(dentist.code('records', query={'patient_id': pid}), 403)  # fora da equipe de cuidado
        self.a.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'duration_minutes': 30, 'professional_id': dentist.me['id'], 'start_local': self.local(40, 14)})
        self.assertEqual(dentist.code('records', query={'patient_id': pid}), 200)
        assistant = self.member('assistant')
        self.assertEqual(assistant.code('records', query={'patient_id': pid}), 403)
        manager.ok(f'patients/{pid}/care-team', {'professional_id': assistant.me['id'], 'op': 'add'})
        self.assertEqual(manager.code(f'patients/{pid}/care-team', {'professional_id': manager.me['id'], 'op': 'add'}), 422)  # gestor não clínico
        draft = assistant.ok('records', {'patient_id': pid, 'kind': 'evolution', 'content': {'procedures_performed': 'Profilaxia fictícia'}})['id']
        self.assertEqual(assistant.code('records', {'patient_id': pid, 'kind': 'note', 'content': {'notes': 'x'}, 'finalize': True}), 403)
        self.assertEqual(assistant.code(f'records/{draft}/finalize', {'version': 1}), 403)  # auxiliar não valida
        dentist.ok(f'records/{draft}/finalize', {'version': 1})
        r = self.a.ok(f'records/{draft}'); self.assertEqual(r['status'], 'final'); self.assertEqual(r['finalized_by_name'], 'Pessoa dentist fictícia')
        # saída de membro: acesso revogado na hora
        self.a.ok(f'team/{dentist.me["id"]}', {'status': 'inactive'})
        self.assertIn(dentist.code('records', query={'patient_id': pid}), (401, 403))

    def test_06_anamnesis_template_alerts_revision(self):
        pid = self.patient()
        tpl = self.a.ok('anamnesis/templates', {'name': 'Anamnese fictícia', 'kind': 'anamnesis', 'fields': [{'key': 'ultima_visita', 'label': 'Última visita ao dentista (anos)', 'type': 'number', 'required': True}]})['id']
        r = self.a.ok('records', {'patient_id': pid, 'kind': 'anamnesis', 'template_id': tpl, 'content': {'chief_complaint': 'sigiloso-dt dor fictícia', 'allergies': 'Látex', 'medications': 'Anticoagulante fictício'}, 'alert_tags': ['alergia_latex', 'anticoagulante'], 'answers': {}})['id']
        self.assertEqual(self.a.code(f'records/{r}/finalize', {'version': 1}), 422)
        self.a.ok(f'records/{r}', {'content': {'chief_complaint': 'sigiloso-dt dor fictícia', 'allergies': 'Látex', 'medications': 'Anticoagulante fictício'}, 'alert_tags': ['alergia_latex', 'anticoagulante'], 'answers': {'ultima_visita': '2'}, 'version': 1})
        self.a.ok(f'records/{r}/finalize', {'version': 1})
        self.assertEqual(self.a.code(f'records/{r}', {'content': {}, 'version': 1}), 422)
        self.a.ok(f'records/{r}/revise', {'content': {'chief_complaint': 'Queixa retificada', 'allergies': 'Látex'}, 'alert_tags': ['alergia_latex'], 'answers': {'ultima_visita': '3'}, 'reason': 'Correção fictícia', 'version': 1})
        self.assertEqual(self.a.ok(f'records/{r}/revisions/1')['content']['answers']['ultima_visita'], '2')
        self.assertEqual(self.a.ok(f'patients/{pid}/alerts')['tags'], ['alergia_latex'])
        self.assertNotIn('sigiloso-dt', json.dumps(self.sql('SELECT encrypted_payload FROM dt_records UNION ALL SELECT encrypted_payload FROM dt_revisions')))

    def test_07_odontogram_fdi_surfaces_versions_addendum(self):
        pid = self.patient(); cat = self.a.ok('charts/catalog'); self.assertIn('caries', cat['states'])
        bad = [({'tooth': 19, 'state': 'missing'}, 'invalid_tooth'), ({'tooth': 55, 'state': 'missing'}, 'invalid_tooth'),
               ({'tooth': 36, 'state': 'caries', 'surfaces': ['I']}, 'invalid_surface'), ({'tooth': 11, 'state': 'restoration', 'surfaces': ['O']}, 'invalid_surface'),
               ({'tooth': 26, 'state': 'caries', 'surfaces': []}, 'invalid_surface')]
        for e, err in bad: self.assertEqual(self.a.err('charts', {'patient_id': pid, 'dentition': 'permanent', 'entries': [e]}), (422, err), e)
        ch = self.a.ok('charts', {'patient_id': pid, 'dentition': 'mixed', 'entries': [{'tooth': 36, 'state': 'caries', 'surfaces': ['O', 'M'], 'kind': 'existing'}, {'tooth': 55, 'state': 'missing'}, {'tooth': 11, 'state': 'restoration', 'surfaces': 'MI', 'kind': 'done'}]})['id']
        x = self.a.ok(f'charts/{ch}'); self.assertEqual([e['surfaces'] for e in x['entries']], ['MI', 'MO', ''])  # ordem canônica
        self.assertEqual(self.a.code(f'charts/{ch}', {'entries': [], 'revision': 9}), 409)
        self.a.ok(f'charts/{ch}', {'entries': x['entries'] + [{'tooth': 46, 'state': 'extraction', 'kind': 'planned'}], 'revision': 1})
        assistant = self.member('assistant'); self.a.ok(f'patients/{pid}/care-team', {'professional_id': assistant.me['id'], 'op': 'add'})
        self.assertEqual(assistant.code(f'charts/{ch}/finalize', {'revision': 2}), 403)
        self.a.ok(f'charts/{ch}/finalize', {'revision': 2})
        self.assertEqual(self.a.code(f'charts/{ch}', {'entries': [], 'revision': 2}), 422)  # finalizado não é reescrito
        self.assertEqual(self.a.code(f'charts/{ch}/addendum', {'reason': 'x', 'add': []}), 422)
        self.a.ok(f'charts/{ch}/addendum', {'reason': 'Correção de superfície fictícia', 'text': 'Registro corrigido.', 'remove': [{'tooth': 36, 'state': 'caries', 'surfaces': 'MO', 'kind': 'existing'}], 'add': [{'tooth': 36, 'state': 'caries', 'surfaces': 'O', 'kind': 'existing'}]})
        y = self.a.ok(f'charts/{ch}'); self.assertIn({'tooth': 36, 'surfaces': 'MO', 'state': 'caries', 'kind': 'existing', 'procedure_id': None, 'label': '', 'note': ''}, y['original'])
        self.assertTrue(any(e['tooth'] == 36 and e['surfaces'] == 'O' for e in y['entries'])); self.assertEqual(len(y['addenda']), 1)
        ch2 = self.a.ok('charts', {'patient_id': pid, 'dentition': 'mixed', 'based_on_id': ch})['id']
        self.a.ok(f'charts/{ch2}', {'entries': [e for e in self.a.ok(f'charts/{ch2}')['entries'] if e['tooth'] != 46] + [{'tooth': 46, 'state': 'implant', 'kind': 'done'}], 'revision': 1})
        diff = self.a.ok('charts/compare', query={'a': ch, 'b': ch2})['changes']
        self.assertEqual({(d['change'], d['state']) for d in diff if d['tooth'] == 46}, {('added', 'implant'), ('removed', 'extraction')})
        code, (pdf, ctype) = self.a.request(f'charts/{ch}/pdf'); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        self.assertEqual(self.b.code(f'charts/{ch}'), 404)

    def test_08_periodontal_orthodontic(self):
        pid = self.patient()
        self.assertEqual(self.a.code('records', {'patient_id': pid, 'kind': 'periodontal', 'probing': {'16': {'pd': [3, 2, 3]}}}), 422)
        self.assertEqual(self.a.code('records', {'patient_id': pid, 'kind': 'periodontal', 'probing': {'16': {'pd': [3, 2, 3, 2, 2, 99]}}}), 422)
        r = self.a.ok('records', {'patient_id': pid, 'kind': 'periodontal', 'probing': {'16': {'pd': [3, 2, 3, 4, '', 2], 'rec': [0, 0, 1, 0, 0, 0], 'bop': [1, 0, 0, 1, 0, 0], 'mobility': 1}}, 'content': {'notes': 'Sondagem fictícia'}, 'finalize': True})['id']
        x = self.a.ok(f'records/{r}')['content']['probing']['16']; self.assertEqual(x['pd'], [3, 2, 3, 4, None, 2]); self.assertNotIn('index', json.dumps(x))
        o = self.a.ok('records', {'patient_id': pid, 'kind': 'orthodontic', 'measures': {'overjet_mm': '3,5', 'overbite_mm': '-1', 'molar_right': 'II_1'}, 'finalize': True})['id']
        self.assertEqual(self.a.ok(f'records/{o}')['content']['measures']['overjet_mm'], '3.5')
        self.assertEqual(self.a.code('ortho-events', {'patient_id': pid, 'kind': 'installation', 'event_on': self.day(-10), 'appliance': 'Aparelho fixo fictício', 'next_return_on': self.day(-20)}), 422)
        self.a.ok('ortho-events', {'patient_id': pid, 'kind': 'installation', 'event_on': self.day(-30), 'appliance': 'Aparelho fixo fictício', 'next_return_on': self.day(2), 'notes': 'sigiloso-orto'})
        self.assertEqual(len(self.a.ok('ortho-events', query={'patient_id': pid})['items']), 1)
        self.assertTrue(any(a['type'] == 'ortho_return' for a in self.a.ok('alerts')['items']))
        self.assertNotIn('sigiloso-orto', json.dumps(self.sql('SELECT encrypted_notes FROM dt_ortho_events')))

    def test_09_plan_quote_partial_acceptance_execution_stock(self):
        pid = self.patient()
        p_res = self.procedure(name='Restauração fictícia', tooth_scope='surface', price='250,00')
        p_ext = self.procedure(name='Extração fictícia', tooth_scope='tooth', price='400,00')
        p_clean = self.procedure(name='Profilaxia fictícia', tooth_scope='none', price='150,00')
        self.assertEqual(self.a.err('plans', {'patient_id': pid, 'title': 'Sem dente', 'items': [{'procedure_id': p_ext}]}), (422, 'invalid_tooth'))
        plan = self.plan(pid, [{'procedure_id': p_res, 'tooth': 36, 'surfaces': ['O', 'D'], 'stage': 1, 'priority': 'high'}, {'procedure_id': p_ext, 'tooth': 48, 'stage': 2}, {'procedure_id': p_clean, 'quantity': 2, 'stage': 1}])
        pl = self.a.ok(f'plans/{plan}'); self.assertEqual(pl['totals']['all'], '950.00'); items = {i['procedure_id']: i for i in pl['items']}
        # execução antes do aceite é bloqueada
        self.assertEqual(self.a.code(f'plan-items/{items[p_res]["id"]}/execute', {}), 422)
        dentist = self.member('dentist')
        self.a.ok(f'patients/{pid}/care-team', {'professional_id': dentist.me['id'], 'op': 'add'})
        self.assertEqual(dentist.err('quotes', {'plan_id': plan, 'discount': '200,00', 'discount_reason': 'Fidelidade'}), (403, 'discount_authorization'))  # 21% > 10%
        q = self.a.ok('quotes', {'plan_id': plan, 'discount': '190,00', 'discount_reason': 'Campanha fictícia', 'installments': 3})['id']  # gestora autoriza
        quote = self.a.ok(f'quotes/{q}'); self.assertEqual(quote['discount_authorized_by_name'], 'Gestora A fictícia')
        self.assertEqual(self.a.code('quotes', {'plan_id': plan}), 422)  # itens já em orçamento aberto
        self.assertEqual(self.a.code(f'quotes/{q}/accept', {'version': quote['version'], 'accepted_by_name': 'Paciente', 'acceptance_method': 'presencial_assinado'}), 422)  # não apresentado
        self.a.ok(f'quotes/{q}/present', {'version': quote['version'], 'portal_visible': True})
        self.assertEqual(self.a.ok(f'plans/{plan}')['status'], 'presented')
        quote = self.a.ok(f'quotes/{q}'); qi = {i['procedure_id']: i for i in quote['items']}
        accepted = [qi[p_res]['id'], qi[p_clean]['id']]
        res = self.a.ok(f'quotes/{q}/accept', {'version': quote['version'], 'accepted_item_ids': accepted, 'accepted_by_name': 'Paciente fictício', 'acceptance_method': 'presencial_assinado', 'acceptance_note': 'Termo em papel nº 1', 'create_receivables': True, 'installments': 3, 'first_due': self.day(5)})
        sub, acc = 95000, 25000 + 30000; disc = proportional(19000, acc, sub)
        self.assertEqual(res['status'], 'partially_accepted'); self.assertEqual(res['accepted_total'], f'{(acc - disc) // 100}.{(acc - disc) % 100:02d}')
        recs = self.a.ok('finance/receivables', query={'patient_id': pid, 'from': self.day(-1), 'to': self.day(120)})['items']
        self.assertEqual(len(recs), 3); self.assertEqual(sum(round(float(r['amount']) * 100) for r in recs), acc - disc)
        pl = self.a.ok(f'plans/{plan}'); st = {i['procedure_id']: i['status'] for i in pl['items']}
        self.assertEqual((pl['status'], st[p_res], st[p_clean], st[p_ext]), ('accepted', 'accepted', 'accepted', 'planned'))
        # preço de item aceito é preservado na edição do plano
        upd = [{'id': i['id'], 'procedure_id': i['procedure_id'], 'tooth': i['tooth'], 'surfaces': i['surfaces'], 'unit_price': '1,00', 'quantity': i['quantity'], 'stage': 3} for i in pl['items']]
        self.a.ok(f'plans/{plan}', {'title': 'Plano fictício', 'version': pl['version'], 'items': upd, 'reason': 'Reordenação'})
        self.assertEqual({i['procedure_id']: i['unit_price'] for i in self.a.ok(f'plans/{plan}')['items']}[p_res], '250.00')
        # estoque e execução com baixa idempotente
        stock = self.a.ok('inventory/items', {'name': f'Resina fictícia {uuid.uuid4().hex[:4]}', 'unit': 'g', 'min_quantity': '2', 'unit_cost': '3,00'})['id']
        self.a.ok('inventory/movements', {'kind': 'in', 'item_id': stock, 'quantity': '5', 'lot_code': 'L1', 'expires_on': self.day(200)})
        mid = dentist.ok(f'plan-items/{items[p_res]["id"]}/execute', {'materials': [{'item_id': stock, 'quantity': '1,5'}]})
        self.assertEqual(len(mid['movements']), 1)
        again = dentist.ok(f'plan-items/{items[p_res]["id"]}/execute', {'materials': [{'item_id': stock, 'quantity': '1,5'}]}); self.assertTrue(again['already'])
        inv = [i for i in self.a.ok('inventory/items')['items'] if i['id'] == stock][0]; self.assertEqual(inv['quantity'], '3.500')
        self.assertEqual(self.a.ok(f'plans/{plan}')['status'], 'in_progress')
        self.assertEqual(self.a.code(f'plan-items/{items[p_ext]["id"]}/execute', {}), 422)
        self.a.ok(f'plan-items/{items[p_ext]["id"]}/cancel', {'reason': 'Paciente optou por não fazer (fictício)'})
        self.assertEqual(dentist.err(f'plan-items/{items[p_clean]["id"]}/execute', {'materials': [{'item_id': stock, 'quantity': '4'}]}), (409, 'insufficient_stock'))
        self.assertEqual({i['procedure_id']: i['status'] for i in self.a.ok(f'plans/{plan}')['items']}[p_clean], 'accepted')  # falha de estoque não executa
        dentist.ok(f'plan-items/{items[p_clean]["id"]}/execute', {})
        self.assertEqual(self.a.ok(f'plans/{plan}')['status'], 'completed')
        rep = self.a.ok('reports/production', query={'from': self.day(-1), 'to': self.day(1)})
        self.assertTrue(any(r[0] == 'Pessoa dentist fictícia' for r in rep['rows']))
        code, (pdf, _) = self.a.request(f'quotes/{q}/pdf'); self.assertEqual(code, 200)

    def test_10_quote_expiry_blocks_acceptance(self):
        pid = self.patient(); proc = self.procedure()
        plan = self.plan(pid, [{'procedure_id': proc}])
        q = self.a.ok('quotes', {'plan_id': plan})['id']; v = self.a.ok(f'quotes/{q}')['version']
        self.a.ok(f'quotes/{q}/present', {'version': v})
        self.sql(f"UPDATE dt_quotes SET valid_until=DATE_SUB(CURDATE(), INTERVAL 2 DAY) WHERE id={q}")
        quote = self.a.ok(f'quotes/{q}'); self.assertEqual(quote['status'], 'expired')
        self.assertEqual(self.a.err(f'quotes/{q}/accept', {'version': quote['version'], 'accepted_by_name': 'Paciente', 'acceptance_method': 'whatsapp'}), (422, 'quote_expired'))
        self.assertEqual(self.a.code('quotes', {'plan_id': plan, 'valid_until': self.day(-1)}), 422)
        q2 = self.a.ok('quotes', {'plan_id': plan})['id']  # novo orçamento após vencimento
        self.assertNotEqual(q, q2)

    def test_11_inventory_lots_negative_policy_expiry(self):
        item = self.a.ok('inventory/items', {'name': f'Anestésico fictício {uuid.uuid4().hex[:4]}', 'unit': 'tubete', 'min_quantity': '10', 'unit_cost': '2,50'})['id']
        self.a.ok('inventory/movements', {'kind': 'in', 'item_id': item, 'quantity': '4', 'lot_code': 'VENC', 'expires_on': self.day(10)})
        self.assertEqual(self.a.code('inventory/movements', {'kind': 'in', 'item_id': item, 'quantity': '1', 'lot_code': 'VENC', 'expires_on': self.day(90)}), 422)
        key = str(uuid.uuid4())
        self.a.ok('inventory/movements', {'kind': 'consume', 'item_id': item, 'quantity': '1', 'idempotency_key': key})
        self.assertTrue(self.a.ok('inventory/movements', {'kind': 'consume', 'item_id': item, 'quantity': '1', 'idempotency_key': key})['duplicate'])
        self.assertEqual(self.a.err('inventory/movements', {'kind': 'consume', 'item_id': item, 'quantity': '9'}), (409, 'insufficient_stock'))
        self.assertEqual(self.a.code('inventory/movements', {'kind': 'discard', 'item_id': item, 'quantity': '1'}), 422)  # motivo obrigatório
        self.assertEqual(self.a.err('inventory/movements', {'kind': 'consume', 'item_id': item, 'quantity': '9', 'authorize_negative': True}), (409, 'insufficient_stock'))  # sem política
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'allow_negative_stock': True})
        stock = self.member('stock')
        self.assertEqual(stock.code('settings', {'name': 'x', 'timezone': 'America/Sao_Paulo', 'allow_negative_stock': False}), 403)
        self.a.ok('inventory/movements', {'kind': 'consume', 'item_id': item, 'quantity': '1'})  # do lote
        self.sql(f"UPDATE dt_lots SET expires_on=DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE item_id={item}")
        lot = [i for i in self.a.ok('inventory/items')['items'] if i['id'] == item][0]['lots'][0]['id']
        self.assertEqual(self.a.err('inventory/movements', {'kind': 'consume', 'item_id': item, 'lot_id': lot, 'quantity': '1'}), (422, 'expired_lot'))
        self.a.ok('inventory/movements', {'kind': 'consume', 'item_id': item, 'quantity': '5', 'authorize_negative': True})
        row = [i for i in self.a.ok('inventory/items')['items'] if i['id'] == item][0]; self.assertEqual(row['quantity'], '-3.000'); self.assertTrue(row['below_min']); self.assertEqual(row['expired_lots'], 1)
        self.assertEqual(self.sql(f'SELECT COUNT(*) n FROM dt_stock_movements WHERE item_id={item} AND negative_authorized=1')[0]['n'], 1)
        self.assertEqual(self.sql(f"SELECT COUNT(*) n FROM audit_logs WHERE tenant_id={self.tenant_a} AND action='dt.inventory.negative_policy'")[0]['n'], 1)  # ligado pela gestora
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'allow_negative_stock': False})
        self.assertTrue(any(a['type'] == 'stock' for a in self.a.ok('alerts')['items']))
        self.assertEqual(self.b.code('inventory/movements', {'kind': 'in', 'item_id': item, 'quantity': '1'}), 404)

    def test_12_finance_payments_commission(self):
        pid = self.patient(); dentist = self.member('dentist')
        self.a.ok('commissions/rules', {'professional_id': dentist.me['id'], 'kind': 'percent', 'value': '30', 'basis': 'receipt'})
        rid = self.a.ok('finance/receivables', {'patient_id': pid, 'description': 'Atendimento fictício', 'amount': '200,00', 'due_date': self.day(), 'professional_id': dentist.me['id']})['ids'][0]
        key = str(uuid.uuid4())
        p1 = self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '80,00', 'method': 'convenio', 'paid_on': self.day(), 'idempotency_key': key})
        self.assertEqual(self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '80,00', 'method': 'convenio', 'paid_on': self.day(), 'idempotency_key': key})['id'], p1['id'])
        self.assertEqual(self.a.code('finance/payments', {'receivable_id': rid, 'amount': '130,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': str(uuid.uuid4())}), 422)
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['state'], 'partial')
        com = self.a.ok('commissions', query={'from': self.day(-1), 'to': self.day(1), 'professional_id': dentist.me['id']})
        self.assertEqual(com['totals_cents']['pending'], 2400)
        self.a.ok(f'finance/payments/{p1["id"]}/reverse', {'reason': 'Estorno fictício'})
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['state'], 'open')

    def test_13_insurance_authorizations(self):
        ins = self.a.ok('insurers', {'name': f'Operadora fictícia {uuid.uuid4().hex[:4]}'})['id']; pid = self.patient(insurer_id=ins)
        aid = self.a.ok('insurance/authorizations', {'patient_id': pid, 'authorization_number': 'AUT-1', 'guide_number': 'G-1', 'description': 'Procedimentos fictícios', 'amount': '500,00', 'valid_from': self.day(), 'valid_until': self.day(5)})['id']
        a = self.a.ok('insurance/authorizations', query={'patient_id': pid})['items'][0]
        self.assertEqual(self.a.code(f'insurance/authorizations/{aid}', {'billing_status': 'paid', 'paid_amount': '300,00', 'version': a['version']}), 422)
        self.assertEqual(self.a.code(f'insurance/authorizations/{aid}', {'billing_status': 'denied', 'version': a['version']}), 422)
        self.a.ok(f'insurance/authorizations/{aid}', {'billing_status': 'partial', 'paid_amount': '300,00', 'billing_note': 'Glosa parcial fictícia', 'version': a['version']})
        self.assertEqual(self.a.code(f'insurance/authorizations/{aid}', {'billing_status': 'billed', 'version': a['version']}), 409)
        self.assertTrue(any(x['type'] == 'authorization_expiring' for x in self.a.ok('alerts')['items']))
        self.assertEqual(self.b.code('insurance/authorizations', {'patient_id': pid, 'insurer_id': ins, 'description': 'x'}), 404)

    def test_14_attachments_documents_release(self):
        pid = self.patient()
        att = self.a.ok('attachments', {'patient_id': pid, 'category': 'radiograph', 'title': 'Radiografia periapical fictícia', 'tooth': '36', 'taken_on': self.day()}, files={'file': ('r.pdf', PDF, 'application/pdf')})['id']
        self.assertEqual(self.a.ok('attachments', query={'patient_id': pid})['items'][0]['tooth'], 36)
        self.assertEqual(self.a.err('attachments', {'patient_id': pid, 'category': 'intraoral', 'title': 'Foto'}, files={'file': ('p.pdf', PDF, 'application/pdf')}), (422, 'consent_required'))
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'other', 'title': 'PHP'}, files={'file': ('x.jpg', b'<?php system(1); ?>' * 10, 'image/jpeg')})[0], 422)
        self.assertEqual(self.b.code(f'attachments/{att}/file'), 404)
        tpl = self.a.ok('documents/templates', {'name': 'Orientações pós-operatórias fictícias', 'kind': 'guidance', 'body': 'Orientações para {{paciente.nome}} em {{data}}.', 'requires_acceptance': False})['id']
        doc = self.a.ok('documents', {'patient_id': pid, 'template_id': tpl})['id']
        rep = self.a.ok('documents/report', {'patient_id': pid, 'from': self.day(-60), 'to': self.day()})['id']
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 422)
        self.assertEqual(self.a.code(f'documents/{rep}/release', {}), 422)  # rascunho não vai ao portal
        r = self.a.ok(f'documents/{rep}'); self.a.ok(f'documents/{rep}/review', {'confirm': True, 'version': r['version']})
        self.a.ok(f'documents/{doc}/release', {})
        self.assertIsNotNone([d for d in self.a.ok('documents', query={'patient_id': pid})['items'] if d['id'] == doc][0]['portal_released_at'])
        code, (pdfb, _) = self.a.request('record/pdf', query={'patient_id': pid}); self.assertTrue(pdfb.startswith(b'%PDF'))
        self.assertIn('attachment', {i['type'] for i in self.a.ok('record/timeline', query={'patient_id': pid})['items']})

    def test_15_portal_representative_scope_revocation(self):
        minor = self.patient(birth_date=self.day(-365 * 10)); adult = self.patient()
        self.a.ok('consents', {'patient_id': minor, 'kind': 'portal', 'granted': True})
        self.assertEqual(self.a.err(f'patients/{minor}/portal/invite', {'email': 'crianca@example.test'}), (422, 'representative_required'))
        email = f'resp-{uuid.uuid4().hex[:5]}@example.test'
        inv = self.a.ok(f'patients/{minor}/portal/invite', {'email': email, 'holder': 'representative', 'representative_name': 'Responsável fictício', 'relation': 'Mãe'})
        self.assertTrue(inv['path'].startswith('dental/portal/#convite='))
        tpl = self.a.ok('documents/templates', {'name': 'Orientação fictícia', 'kind': 'guidance', 'body': 'Texto liberado para {{paciente.nome}}.'})['id']
        released = self.a.ok('documents', {'patient_id': minor, 'template_id': tpl})['id']; hidden = self.a.ok('documents', {'patient_id': minor, 'template_id': tpl})['id']
        self.a.ok(f'documents/{released}/release', {})
        proc = self.procedure(); plan = self.plan(minor, [{'procedure_id': proc}])
        q = self.a.ok('quotes', {'plan_id': plan})['id']; self.a.ok(f'quotes/{q}/present', {'version': self.a.ok(f'quotes/{q}')['version'], 'portal_visible': True})
        self.a.ok('charts', {'patient_id': minor, 'dentition': 'mixed', 'entries': [{'tooth': 55, 'state': 'caries', 'surfaces': 'O', 'note': 'sigiloso-portal'}]})
        portal = Client(self.origin)
        portal.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        self.assertEqual(Client(self.origin).code('portal/activate', {'token': inv['token'], 'password': PASSWORD}), 422)
        me = portal.ok('portal/me'); self.assertEqual((me['holder'], me['representative_name']), ('representative', 'Responsável fictício'))
        self.assertEqual([d['id'] for d in portal.ok('portal/documents')['items']], [released])
        self.assertEqual(portal.code(f'portal/documents/{hidden}/pdf'), 404)
        self.assertEqual(portal.request(f'portal/documents/{released}/pdf')[0], 200)
        quotes = portal.ok('portal/quotes')['items']; self.assertEqual([x['id'] for x in quotes], [q])
        everything = json.dumps([portal.ok('portal/me'), portal.ok('portal/documents'), quotes, portal.ok('portal/appointments')])
        self.assertNotIn('sigiloso-portal', everything); self.assertNotIn('discount_authorized_by', everything)
        self.assertEqual(portal.code('charts', query={'patient_id': minor}), 401)
        self.assertEqual(portal.code('patients'), 401)
        other = self.a.ok('documents', {'patient_id': adult, 'template_id': tpl})['id']; self.a.ok(f'documents/{other}/release', {})
        self.assertEqual(portal.code(f'portal/documents/{other}/pdf'), 404)  # escopo do paciente
        acc = self.a.ok(f'patients/{minor}/portal')['accounts'][0]
        self.a.ok(f'portal-accounts/{acc["id"]}/revoke', {})
        self.assertEqual(portal.code('portal/me'), 401)
        self.assertEqual(self.b.code(f'patients/{minor}/portal'), 404)

    def test_16_expired_readonly_reports_products_admin(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C', 'password': PASSWORD})
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal', 'duration': 'monthly', 'max_uses': 1, 'product': 'dental'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']; pid = self.patient(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired'); self.assertEqual(c.code(f'patients/{pid}'), 200)
        self.assertEqual(c.err('patients', {'name': 'Bloqueado'}), (402, 'subscription_readonly'))
        for t in ['financial', 'occupancy', 'no_shows', 'production', 'pending_treatments', 'quotes', 'returns', 'patients', 'receivables', 'inventory', 'insurance']:
            self.assertIn('rows', self.a.ok(f'reports/{t}', query={'from': self.day(-60), 'to': self.day(30)}), t)
        code, (csv, ctype) = self.a.request('reports/production', query={'from': self.day(-60), 'to': self.day(), 'format': 'csv'}); self.assertIn('text/csv', ctype)
        code, (pdf, ctype) = self.a.request('reports/quotes', query={'from': self.day(-60), 'to': self.day(), 'format': 'pdf'}); self.assertTrue(pdf.startswith(b'%PDF'))
        self.assertEqual(self.member('reception').code('reports/financial'), 403)
        self.assertIn('accepted_pending', self.a.ok('dashboard')['metrics'])
        self.assertEqual(self.a.err('auth/me', central=True), (403, 'product_not_enabled'))
        self.assertTrue(self.admin.ok('admin/accounts', query={'product': 'dental'}, central=True)['items'])
        before = self.admin.ok('admin/settings', central=True)
        self.admin.ok('admin/settings', {'version': before['version'], 'registration_enabled': before['registration_enabled'], 'monthly_cents': before['monthly_cents'], 'annual_cents': before['annual_cents'], 'enforce_access': before['enforce_access'], 'dt_monthly_cents': 19990, 'dt_grace_days': 9}, central=True)
        after = self.admin.ok('admin/settings', central=True)
        self.assertEqual((after['dt_monthly_cents'], after['dt_grace_days']), (19990, 9))
        self.assertEqual((after['ph_grace_days'], after['nu_monthly_cents'], after['ae_grace_days']), (before['ph_grace_days'], before['nu_monthly_cents'], before['ae_grace_days']))  # demais produtos preservados
        site = json.loads(urllib.request.urlopen(self.origin + '/api/site.php').read()); self.assertEqual(site['data']['plans']['dental']['monthly'], 19990)
        self.assertEqual(self.admin.code('workspaces/select', {'tenant_id': self.tenant_a}), 403)
        t = Client(self.origin); t.ok('auth/register', {'name': 'Terapeuta fictícia', 'workspace': 'Consultório', 'email': f't-{uuid.uuid4().hex[:4]}@example.test', 'password': PASSWORD}, central=True)
        self.assertEqual(t.code('billing/redeem', {'token': self.token}, central=True), 422)


if __name__ == '__main__':
    unittest.main(verbosity=2)

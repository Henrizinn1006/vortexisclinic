"""Vortexis Vet: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/vet/api_integration.py --php caminho/para/php
"""
import concurrent.futures
import datetime as dt
import hashlib
import hmac
import json
from pathlib import Path
import sys
import time
import unittest
import urllib.error
import urllib.request
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
from api_base import Client, SuiteAPITest, PASSWORD, BRT  # noqa: E402

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000010000000100802000000909168360000001649444154789c6338916244126218d530aa61f86a0000a8785e1036ce83180000000049454e44ae426082')


class VetAPI(SuiteAPITest):
    PRODUCT = 'vet'
    API = 'vet.php'

    def member(self, role, professional=None, extra=None):
        email = f'{role}-{uuid.uuid4().hex[:6]}@example.test'
        self.a.ok('team', {'email': email, 'name': f'Pessoa {role} fictícia', 'password': PASSWORD, 'role': role, 'is_professional': bool(professional), **(extra or {})})
        c = Client(self.origin); c.login(email)
        self.assertEqual(c.err('animals')[1], 'password_change_required')
        c.ok('account/password', {'current_password': PASSWORD, 'password': PASSWORD + 'X'})
        c.ok('workspaces/select', {'tenant_id': self.tenant_a}); c.me = c.ok('me'); c.email = email
        return c

    def vet(self, crmv=True):
        return self.member('vet', True, {'crmv': '12345', 'crmv_uf': 'SP', 'specialty': 'Clínica de pequenos animais'} if crmv else {})

    def species(self, name='Cão'):
        return [s for s in self.a.ok('species')['items'] if s['name'] == name][0]['id']

    def animal(self, c=None, name=None, tutor_id=None, **extra):
        c = c or self.a
        body = {'name': name or f'Rex fictício {uuid.uuid4().hex[:4]}', 'species_id': self.species(), 'sex': 'male', 'breed': 'SRD', **extra}
        if tutor_id: body['tutor_id'] = tutor_id
        else: body['tutor'] = {'name': f'Tutor fictício {uuid.uuid4().hex[:4]}', 'phone': '(11) 95555-0000', 'email': f't{uuid.uuid4().hex[:5]}@example.test'}
        r = c.ok('animals', body); return r['id'], r['tutor_id']

    def service(self, **extra):
        return self.a.ok('services', {'name': f'Consulta vet fictícia {uuid.uuid4().hex[:5]}', 'category': 'Consulta', 'duration_minutes': 30, 'price': '180,00', **extra})['id']

    def appt(self, pid, svc, start, pro, c=None, **extra):
        return (c or self.a).request('appointments', {'kind': 'appointment', 'animal_id': pid, 'service_id': svc, 'professional_id': pro, 'start_local': start, **extra})

    def setstatus(self, c, aid, status, **extra):
        return c.request(f'appointments/{aid}/status', {'status': status, 'version': self.a.ok(f'appointments/{aid}')['version'], **extra})

    def past(self, minutes=45):
        return (dt.datetime.now(BRT) - dt.timedelta(minutes=minutes)).strftime('%Y-%m-%dT%H:%M')

    def consent(self, pid, kind):
        self.a.ok('consents', {'animal_id': pid, 'kind': kind, 'granted': True, 'notes': 'Termo fictício'})

    def product(self, **extra):
        return self.a.ok('stock/products', {'sku': 'P' + uuid.uuid4().hex[:6].upper(), 'name': f'Produto fictício {uuid.uuid4().hex[:4]}', 'category': 'vaccine', 'measure_unit': 'dose', 'min_qty': '2', 'sale_price': '90,00', 'manufacturer': 'Fabricante fictício', **extra})['id']

    def stock_in(self, prod, qty='10', lot=None, expires=None):
        return self.a.ok('stock/in', {'product_id': prod, 'lot': lot or 'L' + uuid.uuid4().hex[:5].upper(), 'expires_on': expires or self.day(200), 'qty': qty, 'unit_cost': '40,00'})['lot_id']

    # ---------- testes ----------
    def test_01_subscription_species_owner_without_clinical(self):
        self.assertEqual(self.a.err('animals'), (402, 'subscription_required'))
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.a.ok('subscription/redeem', {'token': self.token})
        self.a.ok('settings', {'name': 'Clínica Vet A de teste', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True})
        names = [s['name'] for s in self.a.ok('species')['items']]; self.assertIn('Cão', names); self.assertIn('Gato', names)
        self.a.ok('species', {'name': 'Furão', 'vitals': ['temperature', 'heart_rate']})
        pid, _ = self.animal()
        self.assertFalse(self.a.ok(f'animals/{pid}')['clinical_access'])  # dona do ambiente não vira veterinária
        self.assertEqual(self.a.code('encounters', query={'animal_id': pid}), 403)
        self.assertFalse(self.a.ok('me')['mfa']['required'])  # segundo fator opcional

    def test_02_unauthenticated_csrf_isolation_injection(self):
        anon = Client(self.origin)
        for r in ['me', 'animals', 'tutors', 'encounters', 'stock', 'quotes', 'preventive', 'admissions']: self.assertEqual(anon.code(r), 401, r)
        self.assertEqual(anon.code('portal/me'), 401)
        self.assertEqual(self.a.request('tutors', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('tutors', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)
        pid, tid = self.animal(microchip='985112000000001')
        for r in [f'animals/{pid}', f'tutors/{tid}', f'tutors/{tid}/address']: self.assertEqual(self.b.code(r), 404, r)
        self.assertEqual(self.b.code('preventive', query={'animal_id': pid}), 404)
        self.assertEqual(self.b.code('quotes', {'animal_id': pid, 'title': 'X', 'items': [{'item_kind': 'other', 'description': 'x', 'qty': '1', 'unit_price': '1'}]}), 404)
        self.assertEqual(self.a.ok('animals', query={'q': "' OR 'x'='x"})['total'], 0)
        xss = '<img src=x onerror=alert(1)> Fictício'
        x, _ = self.animal(name=xss); self.assertEqual(self.a.ok(f'animals/{x}')['patient']['name'], xss)  # devolvido como texto; a tela escapa

    def test_03_roles_assistant_reception_finance(self):
        pid, _ = self.animal(); vet = self.vet(); svc = self.service()
        code, r = self.appt(pid, svc, self.past(), vet.me['id']); self.assertEqual(code, 200, r)
        enc = vet.ok('encounters', {'animal_id': pid, 'appointment_id': r['data']['id']})['id']
        rec = self.member('reception'); fin = self.member('finance'); aux = self.member('assistant')
        for c, n in [(rec, 'recepção'), (fin, 'financeiro'), (aux, 'auxiliar')]:
            for route in ['encounters', 'records', 'exams', 'documents', 'record/timeline', 'allergies']: self.assertEqual(c.code(route, query={'animal_id': pid}), 403, f'{n} {route}')
            self.assertEqual(c.code(f'encounters/{enc}'), 403, n)
        # Auxiliar: apoio registrado (peso, sinais vitais, carteira de vacinação) sem prontuário.
        aux.ok('weights', {'animal_id': pid, 'weight_kg': '12,4'}); aux.ok('vitals', {'animal_id': pid, 'values': {'temperature': '38,6', 'heart_rate': '110'}})
        self.assertEqual(aux.code('preventive', query={'animal_id': pid}), 200)
        self.assertEqual(aux.code('preventive', {'animal_id': pid, 'category': 'vaccine', 'name': 'V10', 'status': 'planned', 'planned_on': self.day(10)}), 403)
        self.assertEqual(rec.code('weights', {'animal_id': pid, 'weight_kg': '12'}), 403)
        q = rec.ok('reception'); self.assertNotIn('chief_complaint', json.dumps(q))
        # Recepção personalizada não ganha permissão clínica.
        self.a.ok(f'team/{rec.me["id"]}', {'permissions': ['clinical.read', 'clinical.write', 'clinical.assist', 'patients.read']})
        self.assertEqual(rec.code('encounters', query={'animal_id': pid}), 403); self.assertEqual(rec.code('weights', {'animal_id': pid, 'weight_kg': '1'}), 403)
        self.assertEqual(fin.code('finance/summary'), 200); self.assertEqual(rec.code('finance/summary'), 403)
        self.assertEqual(aux.code('quotes'), 403)
        tm = {m['id']: m for m in self.a.ok('team')['items']}; self.assertFalse(tm[vet.me['id']]['crmv_verified']); self.assertEqual(tm[vet.me['id']]['crmv_uf'], 'SP')

    def test_04_tutor_animal_links_duplicates_merge(self):
        self.assertEqual(self.a.code('animals', {'name': 'Sem tutor', 'species_id': self.species()}), 422)
        pid, tid = self.animal(name='Mel Fictícia')
        self.assertEqual(self.a.err('animals', {'name': 'Mel Fictícia', 'species_id': self.species(), 'tutor_id': tid})[1], 'possible_duplicate')
        dup = self.a.ok('animals', {'name': 'Mel Fictícia', 'species_id': self.species(), 'tutor_id': tid, 'confirm_duplicate': True})['id']
        chip = '98511200000' + uuid.uuid4().hex[:4].upper()
        self.a.ok(f'animals/{pid}', {'name': 'Mel Fictícia', 'species_id': self.species(), 'microchip': chip, 'version': self.a.ok(f'animals/{pid}')['patient']['version']})
        self.assertEqual(self.a.err('animals', {'name': 'Outro', 'species_id': self.species(), 'tutor_id': tid, 'microchip': chip})[1], 'duplicate_microchip')
        # Segundo tutor: só financeiro, sem informações. Escopo de agenda exige "autorizado a receber informações".
        self.assertEqual(self.a.code(f'animals/{pid}/tutors', {'name': 'Pagador fictício', 'is_financial': True, 'scope': ['schedule']}), 422)
        l2 = self.a.ok(f'animals/{pid}/tutors', {'name': 'Pagador fictício', 'is_financial': True})
        links = self.a.ok(f'animals/{pid}')['tutors']; self.assertEqual(len([l for l in links if l['active']]), 2)
        first = [l for l in links if l['tutor_id'] == tid][0]['id']
        self.a.ok(f'tutor-links/{first}/revoke', {'reason': 'Tutor mudou de cidade (fictício)'})
        self.assertEqual(self.a.code(f'tutor-links/{l2["id"]}/revoke', {'reason': 'Último vínculo'}), 422)  # o animal precisa de um tutor
        hist = self.a.ok(f'animals/{pid}')['tutors']; self.assertTrue([l for l in hist if l['revoked_at']])  # histórico preservado
        self.assertEqual(self.a.code(f'animals/{dup}/merge', {'target_id': self.animal(name='Gato X', species_id=self.species('Gato'))[0], 'reason': 'Espécie diferente'}), 422)
        rec = self.member('reception'); self.assertEqual(rec.code(f'animals/{dup}/merge', {'target_id': pid, 'reason': 'Cadastro duplicado'}), 403)
        self.a.ok(f'animals/{dup}/merge', {'target_id': pid, 'reason': 'Cadastro duplicado confirmado'})
        self.assertEqual(self.a.ok(f'animals/{dup}')['patient']['status'], 'merged')
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='vt.animal.merged'"))
        self.a.ok(f'animals/{pid}/status', {'status': 'deceased', 'note': 'Óbito informado pelo tutor (fictício)'})
        self.assertEqual(self.a.ok('animals', query={'status': 'deceased'})['total'] >= 1, True)

    def test_05_agenda_concurrency_flow_completion(self):
        pid, _ = self.animal(); vet = self.vet(); svc = self.service(); rec = self.member('reception')
        clients = [rec]
        for _ in range(3):
            c = Client(self.origin); c.login(rec.email, PASSWORD + 'X'); c.ok('workspaces/select', {'tenant_id': self.tenant_a}); clients.append(c)
        start = self.local(12, 9)
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: self.appt(pid, svc, start, vet.me['id'], c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])
        aid = self.appt(pid, svc, self.past(), vet.me['id'], c=rec)[1]['data']['id']
        self.assertEqual(self.setstatus(rec, aid, 'waiting')[0], 200)
        self.assertEqual(self.setstatus(rec, aid, 'in_progress')[0], 403)
        enc = vet.ok('encounters', {'animal_id': pid, 'appointment_id': aid})['id']
        self.assertEqual(self.setstatus(vet, aid, 'completed')[1]['error']['code'], 'encounter_required')
        v = vet.ok(f'encounters/{enc}')['version']
        vet.ok(f'encounters/{enc}/finalize', {'version': v, 'content': {'chief_complaint': 'Vômito há 1 dia (fictício)', 'conduct': 'Conduta fictícia', 'guidance': 'Orientação fictícia ao tutor'}})
        self.assertEqual(self.setstatus(vet, aid, 'completed')[0], 200)
        hol = self.a.ok('holidays', {'holiday_on': self.day(14), 'name': 'Feriado fictício'})
        self.assertEqual(self.a.err('appointments', {'kind': 'appointment', 'animal_id': pid, 'service_id': svc, 'professional_id': vet.me['id'], 'start_local': self.local(14, 9)}), (409, 'holiday'))
        r = rec.ok(f'appointments/{self.appt(pid, svc, self.local(3, 11), vet.me["id"])[1]["data"]["id"]}/reminder')
        self.assertNotIn('Vômito', r['text'])

    def test_06_encounter_finalize_addendum_author(self):
        pid, _ = self.animal(); vet = self.vet(); other = self.vet()
        enc = vet.ok('encounters', {'animal_id': pid})['id']; v = vet.ok(f'encounters/{enc}')['version']
        self.assertEqual(other.code(f'encounters/{enc}', {'version': v, 'content': {'chief_complaint': 'outro autor'}}), 403)
        self.assertEqual(other.code(f'encounters/{enc}'), 200)  # outro veterinário lê o prontuário do animal
        vet.ok(f'encounters/{enc}', {'version': v, 'content': {'chief_complaint': 'Coceira (fictício)', 'physical_exam': 'Exame fictício', 'assessment': 'Avaliação fictícia', 'hypotheses': [{'kind': 'hypothesis', 'description': 'Hipótese fictícia escrita pelo veterinário'}]}})
        fin = vet.ok(f'encounters/{enc}/finalize', {'version': v}); self.assertEqual(len(fin['content_hash']), 64)
        self.assertEqual(vet.code(f'encounters/{enc}', {'version': v, 'content': {'chief_complaint': 'mudado'}}), 422)
        vet.ok(f'encounters/{enc}/addendum', {'text': 'Tutor informou alergia alimentar (fictício).', 'reason': 'Informação complementar'})
        e = vet.ok(f'encounters/{enc}'); self.assertEqual(len(e['addenda']), 1); self.assertEqual(e['content']['chief_complaint'], 'Coceira (fictício)')
        self.assertNotIn('Coceira', json.dumps(self.sql('SELECT encrypted_payload FROM vt_encounters')))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='vt.encounter.viewed'"))

    def test_07_weights_vitals_species(self):
        pid, _ = self.animal(); vet = self.vet()
        self.assertEqual(vet.code('weights', {'animal_id': pid, 'weight_kg': '0'}), 422)
        w = vet.ok('weights', {'animal_id': pid, 'weight_kg': '8,250'})['id']; vet.ok('weights', {'animal_id': pid, 'weight_kg': '8,5'})
        self.assertEqual(vet.ok(f'animals/{pid}/weights')['items'][0]['weight_kg'], '8.500')
        vet.ok(f'weights/{w}/error', {'reason': 'Balança sem tara (fictício)'})
        self.assertEqual(len(vet.ok(f'animals/{pid}/weights')['items']), 1)
        self.assertEqual(vet.code('vitals', {'animal_id': pid, 'values': {'temperature': '60'}}), 422)
        self.assertEqual(vet.code('vitals', {'animal_id': pid, 'values': {'systolic': '120'}}), 422)
        d = vet.ok('vitals', query={'animal_id': pid})['definitions']; self.assertEqual(d['temperature']['unit'], '°C'); self.assertEqual(d['crt']['unit'], 's')

    def test_08_preventive_lots_reminders(self):
        pid, _ = self.animal(); vet = self.vet(); rec = self.member('reception')
        self.assertEqual(vet.code('preventive', {'animal_id': pid, 'category': 'vaccine', 'name': 'V10 fictícia', 'status': 'planned', 'planned_on': self.day(-2)}), 422)
        planned = vet.ok('preventive', {'animal_id': pid, 'category': 'vaccine', 'name': 'V10 fictícia', 'status': 'planned', 'planned_on': self.day(3)})['id']
        # Lote vencido (manual) recusado na aplicação.
        self.assertEqual(vet.err('preventive', {'animal_id': pid, 'category': 'vaccine', 'name': 'Antirrábica fictícia', 'status': 'applied', 'applied_on': self.day(), 'lot': 'VENC1', 'lot_expires_on': self.day(-1)})[1], 'lot_expired')
        prod = self.product(); lot = self.stock_in(prod, '3')
        v = vet.ok('preventive', query={'animal_id': pid})['items']; ver = [x for x in v if x['id'] == planned][0]['version']
        r = vet.ok(f'preventive/{planned}/apply', {'version': ver, 'applied_on': self.day(), 'lot_id': lot, 'next_due_on': self.day(365), 'schedule_next': True})
        self.assertTrue(r['next_id'])
        self.assertEqual(self.sql(f'SELECT qty FROM vt_lots WHERE id={lot}')[0]['qty'], '2.000')  # baixa de 1 dose
        items = vet.ok('preventive', query={'animal_id': pid})['items']
        self.assertEqual({x['status'] for x in items}, {'applied', 'planned'})
        applied = [x for x in items if x['status'] == 'applied'][0]; self.assertEqual(applied['manufacturer'], 'Fabricante fictício')
        # Lembretes: sem autorização ficam bloqueados; com autorização ficam pendentes, sem detalhe clínico; envio é manual.
        nxt = vet.ok('preventive', {'animal_id': pid, 'category': 'deworming', 'name': 'Vermífugo fictício', 'status': 'planned', 'planned_on': self.day(2)})['id']
        self.assertIn(nxt, [x['source_id'] for x in rec.ok('reminders', query={'status': 'blocked'})['items']])
        self.assertEqual(rec.code(f'reminders/{[x for x in rec.ok("reminders", query={"status": "blocked"})["items"] if x["source_id"] == nxt][0]["id"]}/sent', {}), 422)
        pid2, _ = self.animal(); self.consent(pid2, 'reminders')
        n2 = vet.ok('preventive', {'animal_id': pid2, 'category': 'vaccine', 'name': 'Vacina fictícia XYZ', 'status': 'planned', 'planned_on': self.day(1)})['id']
        rem = [x for x in rec.ok('reminders')['items'] if x['source_id'] == n2][0]
        self.assertNotIn('XYZ', rem['text']); self.assertTrue(rem['whatsapp_url'].startswith('https://wa.me/'))
        rec.ok(f'reminders/{rem["id"]}/sent', {})
        self.assertNotIn(rem['id'], [x['id'] for x in rec.ok('reminders')['items']])
        vet.ok(f'preventive/{nxt}/cancel', {'reason': 'Tutor fará em outra clínica (fictício)'})
        due = rec.ok('preventive/due'); self.assertNotIn('notes', json.dumps(due['items'][0]) if due['items'] else '')

    def test_09_stock_lots_concurrency_controlled(self):
        aux = self.member('assistant'); pid, _ = self.animal()
        prod = self.product(category='medicine', measure_unit='comprimido')
        lot = self.stock_in(prod, '4')
        self.assertEqual(aux.err('stock/out', {'lot_id': lot, 'qty': '5'})[1], 'insufficient_stock')
        with concurrent.futures.ThreadPoolExecutor(4) as pool:
            codes = list(pool.map(lambda i: aux.request('stock/consume', {'lot_id': lot, 'qty': '2', 'animal_id': pid})[0], range(4)))
        self.assertEqual(sorted(codes), [200, 200, 409, 409])
        self.assertEqual(self.sql(f'SELECT qty FROM vt_lots WHERE id={lot}')[0]['qty'], '0.000')
        old = self.stock_in(prod, '3', expires=self.day(30))
        self.sql(f"UPDATE vt_lots SET expires_on='{self.day(-3)}' WHERE id={old}")
        self.assertEqual(aux.err('stock/consume', {'lot_id': old, 'qty': '1', 'animal_id': pid})[1], 'lot_expired')
        self.assertEqual(aux.code('stock/loss', {'lot_id': old, 'qty': '1'}), 422)  # perda exige motivo
        aux.ok('stock/loss', {'lot_id': old, 'qty': '3', 'reason': 'Descarte de lote vencido (fictício)'})
        key = str(uuid.uuid4()); l2 = self.stock_in(prod, '5')
        a1 = aux.ok('stock/adjust', {'lot_id': l2, 'qty': '-1', 'reason': 'Inventário (fictício)', 'idempotency_key': key})
        self.assertTrue(aux.ok('stock/adjust', {'lot_id': l2, 'qty': '-1', 'reason': 'Inventário (fictício)', 'idempotency_key': key})['replayed'])
        self.assertEqual(self.sql(f'SELECT qty FROM vt_lots WHERE id={l2}')[0]['qty'], '4.000')
        ctl = self.product(category='medicine', controlled=True); cl = self.stock_in(ctl, '2')
        self.assertEqual(aux.err('stock/consume', {'lot_id': cl, 'qty': '1', 'animal_id': pid})[1], 'controlled_not_supported')
        low = self.product(min_qty='10'); self.stock_in(low, '1')
        st = aux.ok('stock'); self.assertIn(low, [x['id'] for x in st['alerts']['low']])
        self.assertEqual(self.member('reception').code('stock'), 403)
        mv = aux.ok('stock/movements', query={'animal_id': pid})['items']; self.assertTrue(all(m['kind'] == 'consume' for m in mv))

    def test_10_quotes_versions_acceptance_charge(self):
        pid, tid = self.animal(); svc = self.service(price='200,00'); prod = self.product(sale_price='50,00')
        unit = self.a.ok('units', {'name': f'Unidade fictícia {uuid.uuid4().hex[:4]}'})['id']
        self.a.ok('prices', {'unit_id': unit, 'item_kind': 'service', 'item_id': svc, 'price': '250,00'})
        rec = self.member('reception')
        items = [{'item_kind': 'service', 'item_id': svc, 'qty': '1'}, {'item_kind': 'product', 'item_id': prod, 'qty': '2'}]
        self.assertEqual(rec.code('quotes', {'animal_id': pid, 'unit_id': unit, 'title': 'Castração fictícia', 'items': items, 'discount': '10,00', 'discount_reason': 'Fidelidade'}), 403)
        self.assertEqual(rec.code('quotes', {'animal_id': pid, 'unit_id': unit, 'title': 'Adulterado', 'items': [{'item_kind': 'service', 'item_id': svc, 'qty': '1', 'unit_price': '1,00'}]}), 403)
        q = rec.ok('quotes', {'animal_id': pid, 'unit_id': unit, 'title': 'Castração fictícia', 'items': items}); self.assertEqual(q['total'], '350.00')
        fin = self.member('finance')
        d = fin.ok(f'quotes/{q["id"]}'); fin.ok(f'quotes/{q["id"]}', {'version': d['version'], 'title': 'Castração fictícia', 'items': items, 'discount': '20,00', 'discount_reason': 'Campanha fictícia'})
        fin.ok(f'quotes/{q["id"]}/send', {})
        self.assertEqual(fin.code(f'quotes/{q["id"]}', {'version': d['version'] + 1, 'title': 'x', 'items': items}), 422)  # enviado não é editado
        fin.ok(f'quotes/{q["id"]}/revise', {}); d = fin.ok(f'quotes/{q["id"]}'); self.assertEqual(d['revision'], 2)
        fin.ok(f'quotes/{q["id"]}', {'version': d['version'], 'title': 'Castração fictícia (rev.)', 'items': items[:1]})
        fin.ok(f'quotes/{q["id"]}/send', {}); d = fin.ok(f'quotes/{q["id"]}'); self.assertEqual(len(d['revisions']), 2); self.assertEqual(d['total'], '250.00')
        self.assertEqual(fin.code(f'quotes/{q["id"]}/charge', {}), 422)  # só aceito gera cobrança
        fin.ok(f'quotes/{q["id"]}/accept', {'method': 'presencial', 'note': 'Aceite no balcão'})
        ch = fin.ok(f'quotes/{q["id"]}/charge', {'installments': 2}); self.assertEqual(len(ch['receivable_ids']), 2)
        self.assertEqual(fin.code(f'quotes/{q["id"]}/charge', {}), 409)
        rs = fin.ok('finance/receivables', query={'animal_id': pid, 'from': self.day(-1), 'to': self.day(60)})['items']
        self.assertTrue(all(r['state'] in ('open', 'overdue') for r in rs if 'Orçamento' in r['description']))  # aceite não é pagamento
        q2 = rec.ok('quotes', {'animal_id': pid, 'title': 'Vencido', 'valid_until': self.day(1), 'items': items[:1]})['id']; rec.ok(f'quotes/{q2}/send', {})
        self.sql(f"UPDATE vt_quotes SET valid_until='{self.day(-1)}' WHERE id={q2}")
        self.assertEqual(rec.code(f'quotes/{q2}/accept', {'method': 'presencial'}), 422)
        self.assertEqual(rec.ok(f'quotes/{q2}')['status'], 'expired')

    def test_11_finance_partial_reversal_webhook(self):
        pid, _ = self.animal(); fin = self.member('finance')
        r = fin.ok('finance/receivables', {'animal_id': pid, 'description': 'Atendimento particular', 'amount': '300,00'}); rid = r['ids'][0]
        self.assertTrue(self.sql(f'SELECT tutor_id FROM vt_receivables WHERE id={rid}')[0]['tutor_id'])
        key = str(uuid.uuid4()); p1 = fin.ok('finance/payments', {'receivable_id': rid, 'amount': '100,00', 'method': 'pix', 'idempotency_key': key})
        self.assertTrue(fin.ok('finance/payments', {'receivable_id': rid, 'amount': '100,00', 'method': 'pix', 'idempotency_key': key})['duplicate'])
        self.assertEqual(fin.code('finance/payments', {'receivable_id': rid, 'amount': '250,00', 'method': 'pix', 'idempotency_key': str(uuid.uuid4())}), 422)
        fin.ok(f'finance/payments/{p1["id"]}/reverse', {'reason': 'Estorno fictício'})
        secret = self.a.ok('settings/webhook-secret', {})['secret']
        url = f'{self.origin}/api/vet-webhook.php?tenant={self.tenant_a}'
        def send(ev):
            raw = json.dumps(ev).encode(); ts = int(time.time()); sig = hmac.new(secret.encode(), f'{ts}.'.encode() + raw, hashlib.sha256).hexdigest()
            req = urllib.request.Request(url, data=raw, headers={'Content-Type': 'application/json', 'X-Vortexis-Signature': f't={ts},v1={sig}'})
            try: resp = urllib.request.urlopen(req, timeout=30)
            except urllib.error.HTTPError as e: resp = e
            with resp: return resp.status, json.loads(resp.read() or b'{}')
        ev = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.confirmed', 'occurred_at': '2026-01-10T12:00:00Z', 'data': {'receivable_id': rid, 'amount': '300.00'}}
        self.assertEqual(send(ev)[1]['status'], 'processed'); self.assertTrue(send(ev)[1]['duplicate'])
        self.assertEqual(send({**ev, 'id': 'evt_x' + uuid.uuid4().hex, 'type': 'payment.refunded', 'data': {'payment_event_id': 'inexistente'}})[0], 409)
        rep = fin.ok('reports/delinquency', query={'from': self.day(-60), 'to': self.day(60)}); self.assertIn('rows', rep)

    def test_12_documents_crmv_prescription_verify_attachments(self):
        pid, _ = self.animal(); nocrmv = self.vet(crmv=False)
        d0 = nocrmv.ok('documents', {'animal_id': pid, 'kind': 'attendance', 'title': 'Declaração', 'body': 'Declaração fictícia de comparecimento.'})['id']
        self.assertEqual(nocrmv.err(f'documents/{d0}/finalize', {'version': 1, 'confirm': True}), (422, 'professional_id_required'))
        vet = self.vet()
        self.assertEqual(vet.code('documents', {'animal_id': pid, 'kind': 'certificate', 'title': 'Atestado sanitário', 'body': 'Não suportado.'}), 422)
        rx = vet.ok('documents', {'animal_id': pid, 'kind': 'prescription', 'title': 'Receita', 'body': 'Item fictício de uso tópico.'})['id']
        self.assertEqual(vet.code(f'documents/{rx}/finalize', {'version': 1, 'confirm': True}), 422)
        vet.ok(f'documents/{rx}/finalize', {'version': 1, 'confirm': True, 'no_controlled': True})
        h = self.sql(f'SELECT content_hash FROM vt_documents WHERE id={rx}')[0]['content_hash']
        self.assertTrue(vet.ok('documents/verify', query={'code': h[:16]})['valid'])
        code, (pdf, _) = vet.request(f'documents/{rx}/pdf'); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        tpl = self.a.ok('documents/templates', {'name': 'Orientação fictícia', 'kind': 'guidance', 'body': 'Orientações para {{animal.nome}} ({{animal.especie}}), tutor {{tutor.nome}}. {{veterinario.nome}} {{veterinario.crmv}}'})['id']
        g = vet.ok('documents', {'animal_id': pid, 'template_id': tpl})['id']; body = vet.ok(f'documents/{g}')['body']
        self.assertIn('Cão', body); self.assertIn('CRMV 12345/SP', body); self.assertNotIn('{{', body)
        # Anexos: tipo inválido recusado, foto de identificação vira foto do perfil, outro ambiente e recepção não baixam.
        self.assertEqual(vet.code('attachments', {'animal_id': str(pid), 'category': 'exam', 'title': 'Script', 'purpose': 'Teste inválido'}, files={'file': ('x.html', b'<script>alert(1)</script>', 'text/html')}), 422)
        att = vet.ok('attachments', {'animal_id': str(pid), 'category': 'photo', 'title': 'Foto de identificação', 'purpose': 'Identificação do animal', 'set_profile': '1'}, files={'file': ('rex.png', PNG, 'image/png')})['id']
        self.assertEqual(self.sql(f'SELECT photo_attachment_id FROM vt_animals WHERE id={pid}')[0]['photo_attachment_id'], att)
        self.assertEqual(self.member('reception').code(f'attachments/{att}/file'), 403); self.assertEqual(self.b.code(f'attachments/{att}/file'), 404)

    def test_13_portal_tutor_scope_revocation(self):
        em = f'tutor-{uuid.uuid4().hex[:5]}@example.test'
        tid = self.a.ok('tutors', {'name': 'Tutora portal fictícia', 'email': em, 'phone': '(11) 94444-1111'})['id']
        p1, _ = self.animal(tutor_id=tid, name='Bidu fictício'); p2, _ = self.animal(tutor_id=tid, name='Mia fictícia', species_id=self.species('Gato'))
        p3, _ = self.animal(name='Animal de outro tutor')
        self.assertEqual(self.a.err(f'tutors/{tid}/portal/invite', {'email': em})[1], 'consent_required')
        for p in (p1, p2, p3): self.consent(p, 'portal')
        inv = self.a.ok(f'tutors/{tid}/portal/invite', {'email': em, 'valid_hours': 24})
        t = Client(self.origin); t.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        me = t.ok('portal/me'); self.assertEqual(sorted(a['id'] for a in me['animals']), sorted([p1, p2]))
        self.assertEqual(t.code('portal/vaccines', query={'animal_id': p3}), 403)  # animal de outro tutor
        vet = self.vet(); vet.ok('preventive', {'animal_id': p1, 'category': 'vaccine', 'name': 'V8 fictícia', 'status': 'planned', 'planned_on': self.day(20)})
        self.assertEqual(t.ok('portal/vaccines', query={'animal_id': p1})['items'][0]['status'], 'planned')
        d = vet.ok('documents', {'animal_id': p1, 'kind': 'guidance', 'title': 'Orientações', 'body': 'Orientações fictícias após atendimento.'})['id']
        vet.ok(f'documents/{d}/finalize', {'version': 1, 'confirm': True})
        self.assertEqual(t.ok('portal/documents', query={'animal_id': p1})['items'], [])
        vet.ok(f'documents/{d}/release', {}); self.assertEqual(len(t.ok('portal/documents', query={'animal_id': p1})['items']), 1)
        self.assertEqual(t.request(f'portal/documents/{d}/pdf')[0], 200)
        t.ok('portal/returns', {'animal_id': p2, 'preference': 'Sábado pela manhã (fictício)'})
        self.assertEqual(t.code('encounters', query={'animal_id': p1}), 401)
        # Revogar o vínculo tira o animal do portal na próxima requisição.
        link = [l for l in self.a.ok(f'animals/{p2}')['tutors'] if l['tutor_id'] == tid][0]['id']
        self.a.ok(f'animals/{p2}/tutors', {'name': 'Outro tutor fictício', 'is_primary': True, 'is_financial': True, 'can_receive_info': True})
        self.a.ok(f'tutor-links/{link}/revoke', {'reason': 'Animal adotado por outra família (fictício)'})
        self.assertEqual([a['id'] for a in t.ok('portal/me')['animals']], [p1])
        self.assertEqual(t.code('portal/returns', query={'animal_id': p2}), 403)
        acc = self.a.ok(f'tutors/{tid}/portal')['account']['id']; self.a.ok(f'portal-accounts/{acc}/revoke', {})
        self.assertEqual(t.code('portal/me'), 401)

    def test_14_hospitalization_orders_administration(self):
        pid, _ = self.animal(); vet = self.vet(); aux = self.member('assistant')
        self.assertEqual(vet.err('admissions', {'animal_id': pid, 'reason': 'Observação'})[1], 'module_disabled')
        self.a.ok('settings', {'hospitalization_enabled': True})
        bed = self.a.ok('resources', {'kind': 'bed', 'name': f'Leito {uuid.uuid4().hex[:3]}', 'capacity': 1})['id']
        adm = vet.ok('admissions', {'animal_id': pid, 'bed_id': bed, 'reason': 'Observação pós-procedimento (fictício)'})['id']
        p2, _ = self.animal(); self.assertEqual(vet.err('admissions', {'animal_id': p2, 'bed_id': bed, 'reason': 'Outro'})[1], 'bed_busy')
        self.assertEqual(aux.code(f'admissions/{adm}/entries', {'kind': 'evolution', 'text': 'Auxiliar não evolui'}), 403)
        self.assertEqual(aux.err(f'admissions/{adm}/entries', {'kind': 'administration', 'result': 'done'})[1], 'order_required')
        order = vet.ok(f'admissions/{adm}/entries', {'kind': 'order', 'item': 'Medicamento fictício', 'dose_text': '1 comprimido (escrito pelo vet)', 'route': 'oral', 'frequency': 'a cada 12 h'})['id']
        aux.ok(f'admissions/{adm}/entries', {'kind': 'administration', 'order_id': order, 'result': 'done', 'note': 'Administrado (fictício)'})
        self.assertEqual(aux.code(f'admissions/{adm}/entries', {'kind': 'administration', 'order_id': order, 'result': 'not_done'}), 422)  # justificativa
        vet.ok(f'admissions/{adm}/entries', {'kind': 'evolution', 'text': 'Evolução fictícia estável.'})
        view = aux.ok(f'admissions/{adm}'); self.assertFalse([e for e in view['entries'] if e['kind'] == 'evolution'])
        self.assertEqual(len([e for e in vet.ok(f'admissions/{adm}')['entries'] if e['kind'] == 'evolution']), 1)
        vet.ok(f'admission-entries/{order}/suspend', {'reason': 'Suspenso pelo veterinário'})
        self.assertEqual(aux.code(f'admissions/{adm}/entries', {'kind': 'administration', 'order_id': order, 'result': 'done'}), 422)
        vet.ok(f'admissions/{adm}/close', {'outcome': 'deceased', 'summary': 'Resumo fictício do encerramento.'})
        self.assertEqual(self.a.ok(f'animals/{pid}')['patient']['status'], 'deceased')
        self.assertEqual(vet.code(f'admissions/{adm}/entries', {'kind': 'evolution', 'text': 'Depois do encerramento'}), 422)
        self.assertNotIn('Medicamento fictício', json.dumps(self.sql('SELECT encrypted_payload FROM vt_admission_entries')))

    def test_15_subscription_expired_readonly_revoked_token(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica Vet C', 'password': PASSWORD})
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal', 'duration': 'monthly', 'max_uses': 1, 'product': 'vet'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']
        sp = c.ok('species')['items'][0]['id']; pid = c.ok('animals', {'name': 'Animal C', 'species_id': sp, 'tutor': {'name': 'Tutor C fictício'}})['id']
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired'); self.assertEqual(c.code(f'animals/{pid}'), 200)  # dados preservados, leitura continua
        self.assertEqual(c.request('tutors', {'name': 'Bloqueado'})[1]['error']['code'], 'subscription_readonly')
        t2 = self.admin.ok('billing/admin/tokens', {'label': 'Revogado', 'duration': 'monthly', 'max_uses': 1, 'product': 'vet'}, central=True)
        tid2 = t2.get('id') or self.sql("SELECT id FROM billing_tokens ORDER BY id DESC LIMIT 1")[0]['id']
        self.admin.ok(f'billing/admin/tokens/{tid2}/revoke', {}, central=True)
        d = Client(self.origin); d.ok('account/register', {'name': 'Gestora D fictícia', 'email': f'd-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica Vet D', 'password': PASSWORD})
        self.assertIn(d.code('subscription/redeem', {'token': t2['token']}), (410, 422))
        self.assertEqual(d.ok('subscription')['access']['status'], 'pending')

    def test_16_dashboard_reports_optional_mfa(self):
        vet = self.vet(); pid, _ = self.animal()
        dd = vet.ok('dashboard'); self.assertIn('vaccines_due', dd['metrics'])
        for t in ['financial', 'occupancy', 'no_shows', 'sessions', 'returns', 'patients', 'receivables', 'packages', 'delinquency', 'stock', 'preventive', 'commissions', 'expenses']:
            self.assertIn('rows', self.a.ok(f'reports/{t}', query={'from': self.day(-60), 'to': self.day(30)}), t)
        self.assertEqual(self.member('reception').code('reports/financial'), 403)
        # Segundo fator opcional: depois de ativado passa a ser exigido para a pessoa.
        import base64, struct
        s = vet.ok('account/mfa/setup', {})['secret']; key = base64.b32decode(s + '=' * (-len(s) % 8)); step = int(time.time()) // 30
        h = hmac.new(key, struct.pack('>Q', step), hashlib.sha1).digest(); o = h[19] & 15
        vet.ok('account/mfa/confirm', {'code': str((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000).zfill(6)})
        x = Client(self.origin); x.login(vet.email, PASSWORD + 'X'); x.ok('workspaces/select', {'tenant_id': self.tenant_a})
        self.assertEqual(x.err('animals'), (428, 'mfa_required'))


if __name__ == '__main__':
    unittest.main(verbosity=2)

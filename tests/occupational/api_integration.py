"""Vortexis Occupational: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/occupational/api_integration.py --php caminho/para/php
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


def mp4():
    return b'\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom' + b'\x00' * 200


class OccupationalAPI(SuiteAPITest):
    PRODUCT = 'occupational'
    API = 'occupational.php'

    def patient(self, c=None, name=None, **extra):
        c = c or self.a
        return c.ok('patients', {'name': name or f'Paciente fictício {self.counter}-{uuid.uuid4().hex[:4]}', 'phone': '(11) 94444-0000', 'email': 'paciente@example.test', 'contact_preference': 'whatsapp', **extra})['id']

    def service(self, **extra):
        return self.a.ok('services', {'name': f'Sessão fictícia {uuid.uuid4().hex[:5]}', 'category': 'Terapia', 'duration_minutes': 40, 'price': '150,00', **extra})['id']

    def appt(self, pid, svc, start, c=None, **extra):
        return (c or self.a).request('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': extra.pop('professional_id', self.a_me['id']), 'start_local': start, **extra})

    def version(self, aid):
        return self.a.ok(f'appointments/{aid}')['version']

    def complete(self, aid, status='completed', **extra):
        return self.a.ok(f'appointments/{aid}/status', {'status': status, 'version': self.version(aid), **extra})

    def guardian(self, pid, **extra):
        return self.a.ok(f'patients/{pid}/guardians', {'name': f'Responsável fictício {uuid.uuid4().hex[:4]}', 'email': f'resp-{uuid.uuid4().hex[:5]}@example.test', 'relation': 'Mãe', 'is_legal': True, 'scope': ['schedule', 'activities', 'documents'], 'valid_from': self.day(-1), **extra})

    SUPPORT_GOAL = {'kind': 'specific', 'domain': 'avd', 'context': 'domiciliar', 'priority': 1, 'parent_index': 0, 'description': 'Vestir camiseta (fictício)', 'target_activity': 'Vestir camiseta sem botões',
                    'indicator': 'Nível de apoio na tarefa', 'measure_type': 'support', 'baseline': 'auxilio_fisico_parcial', 'target': 'supervisao', 'success_criteria': 'Supervisão em 3 sessões seguidas (fictício)'}
    COUNT_GOAL = {'kind': 'specific', 'domain': 'educacao', 'context': 'escolar', 'priority': 2, 'description': 'Organizar o material escolar', 'measure_type': 'quantitative', 'unit': 'itens', 'method': 'Checklist fictício',
                  'baseline': '2', 'target': '6', 'success_criteria': '6 de 6 itens'}

    def plan(self, pid, goals=None):
        goals = goals or [{'kind': 'general', 'domain': 'avd', 'description': 'Ganhar autonomia no autocuidado (fictício)', 'measure_type': 'qualitative'}, self.SUPPORT_GOAL, self.COUNT_GOAL]
        pl = self.a.ok('care-plans', {'patient_id': pid, 'general_objectives': 'Objetivo fictício, acordado com a família', 'review_on': self.day(5), 'goals': goals})['id']
        self.a.ok(f'care-plans/{pl}/status', {'status': 'active'})
        return pl, self.a.ok(f'care-plans/{pl}')['goals']

    def goal(self, goals, mtype):
        return [g for g in goals if g['measure_type'] == mtype][0]

    # ---------- testes ----------
    def test_01_subscription_pending_then_courtesy(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        self.assertEqual(self.a.err('patients'), (402, 'subscription_required'))
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.assertTrue(self.token.startswith('VO-'))
        self.a.ok('subscription/redeem', {'token': self.token})
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True, 'telehealth_enabled': True})

    def test_02_unauthenticated_csrf(self):
        anon = Client(self.origin)
        for r in ['me', 'patients', 'sessions', 'care-plans', 'assessments', 'activities', 'evolution']: self.assertEqual(anon.code(r), 401, r)
        self.assertEqual(anon.code('portal/me'), 401)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)

    def test_03_patients_guardians_context_address_isolation(self):
        pid = self.patient(name='Lia Fictícia', birth_date=self.day(-365 * 6), context='escolar', accessibility_needs='Usa cadeira de rodas (fictício)', address='Rua Fictícia, 100 - sigiloso-end')
        self.assertEqual(self.a.code(f'patients/{pid}/guardians', {'name': 'Sem papel', 'scope': []}), 422)
        self.assertEqual(self.a.code(f'patients/{pid}/guardians', {'name': 'Escopo ruim', 'is_caregiver': True, 'scope': ['prontuario']}), 422)
        g1 = self.guardian(pid, is_financial=True)
        self.a.ok(f'patients/{pid}/guardians', {'name': 'Cuidadora fictícia', 'is_caregiver': True, 'scope': ['schedule'], 'valid_from': self.day(-10), 'valid_until': self.day(-1)})  # vencida
        self.assertEqual(self.a.code(f'patients/{pid}/guardians', {'guardian_id': g1['guardian_id'], 'is_legal': True, 'scope': []}), 409)
        gs = self.a.ok(f'patients/{pid}')['guardians']; self.assertEqual(sorted(g['active'] for g in gs), [False, True])
        d = self.a.ok(f'patients/{pid}'); self.assertEqual((d['patient']['context'], d['patient']['has_address']), ('escolar', True))
        self.assertNotIn('sigiloso-end', json.dumps(d)); self.assertNotIn('encrypted_address', d['patient'])  # endereço não vem no cadastro
        self.assertIn('sigiloso-end', self.a.ok(f'patients/{pid}/address')['address'])
        self.assertNotIn('sigiloso-end', json.dumps(self.sql('SELECT encrypted_address FROM oc_patients')))
        fin = self.member('finance'); self.assertEqual(fin.code(f'patients/{pid}/address'), 403)
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='oc.patient.address_viewed'"))
        self.assertEqual(self.a.code(f'patients/{pid}', {'name': 'X', 'context': 'lunar', 'version': d['patient']['version']}), 422)
        self.assertEqual(self.b.code(f'patients/{pid}'), 404); self.assertEqual(self.b.code(f'patients/{pid}/address'), 404)
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 'x'='x"})['total'], 0)
        x = self.patient(name='<img src=x onerror=alert(1)> Fictício'); self.assertIn('<img', self.a.ok(f'patients/{x}')['patient']['name'])

    def test_04_schedule_conflict_visits_holiday_waitlist_recurrence(self):
        pid = self.patient(); svc = self.service()
        self.assertEqual(self.appt(pid, svc, self.local(20, 10))[0], 200)
        self.assertEqual(self.appt(self.patient(), svc, self.local(20, 10, 20))[0], 409)
        hol = self.a.ok('holidays', {'holiday_on': self.day(25), 'name': 'Feriado fictício'})
        self.assertEqual(self.a.err('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': self.a_me['id'], 'start_local': self.local(25, 9)}), (409, 'holiday'))
        self.a.ok(f'holidays/{hol["id"]}/delete', {})
        # Visita domiciliar e escolar exigem autorização registrada; escola exige local; endereço não é copiado.
        self.assertEqual(self.appt(pid, svc, self.local(26, 9), mode='domiciliar')[1]['error']['code'], 'consent_required')
        self.a.ok('consents', {'patient_id': pid, 'kind': 'home_visit', 'granted': True})
        code, r = self.appt(pid, svc, self.local(26, 9), mode='domiciliar', location='Rua copiada'); self.assertEqual(code, 200)
        x = self.a.ok(f'appointments/{r["data"]["id"]}'); self.assertEqual((x['mode'], x['location']), ('domiciliar', ''))
        self.a.ok('consents', {'patient_id': pid, 'kind': 'school_visit', 'granted': True})
        self.assertEqual(self.appt(pid, svc, self.local(27, 14), mode='escolar')[0], 422)
        self.assertEqual(self.appt(pid, svc, self.local(27, 14), mode='escolar', location='Escola Municipal Fictícia')[0], 200)
        self.assertEqual(self.appt(pid, svc, self.local(25, 9), mode='online', meeting_url='https://sala.example/x')[0], 200)
        w = self.a.ok('waitlist', {'patient_id': pid, 'service_id': svc, 'priority': 'high', 'preference': 'Manhãs'})['id']
        self.assertEqual(self.a.code('waitlist', {'patient_id': pid}), 409)
        a2 = self.appt(pid, svc, self.local(27, 9))[1]['data']['id']
        self.a.ok(f'waitlist/{w}/schedule', {'appointment_id': a2}); self.assertFalse(self.a.ok('waitlist')['items'])
        rec = self.appt(pid, svc, self.local(29, 8), recurrence={'weekdays': [1, 3], 'count': 4}); self.assertEqual((rec[0], len(rec[1]['data']['ids'])), (200, 4))
        start = self.local(28, 9); clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: self.appt(pid, svc, start, c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])

    def test_05_roles_reception_finance_care_team_leave(self):
        pid = self.patient()
        manager = self.member('manager', professional=False)
        for r in ['records', 'assessments', 'sessions', 'care-plans', 'episodes', 'attachments', 'evolution', 'adaptations']: self.assertEqual(manager.code(r, query={'patient_id': pid}), 403, r)
        rec = self.member('reception')
        for r in ['records', 'sessions', 'assessments', 'record/pdf', 'adaptations', 'evolution']: self.assertEqual(rec.code(r, query={'patient_id': pid}), 403, r)
        self.assertEqual(rec.code('patients'), 200); self.assertEqual(rec.code(f'patients/{pid}/guardians', {'name': 'Pela recepção', 'is_caregiver': True}), 200)
        self.assertEqual(rec.code('finance/summary'), 403); self.assertEqual(rec.code('resources'), 200)
        self.assertNotIn('goals_to_review', rec.ok('dashboard')['metrics'])  # recepção sem indicador clínico
        fin = self.member('finance'); self.assertEqual(fin.code('finance/summary'), 200); self.assertEqual(fin.code('sessions', query={'patient_id': pid}), 403)
        self.assertEqual(fin.code('loans', {'resource_id': 1, 'patient_id': pid, 'due_on': self.day(3)}), 403)
        pro = self.member('professional', professional=True)
        self.assertEqual(pro.code('records', query={'patient_id': pid}), 403)
        self.a.ok(f'patients/{pid}/care-team', {'professional_id': pro.me['id'], 'op': 'add'})
        self.assertEqual(pro.code('records', query={'patient_id': pid}), 200)
        self.a.ok(f'team/{pro.me["id"]}', {'status': 'inactive'})
        self.assertIn(pro.code('records', query={'patient_id': pid}), (401, 403))

    def test_06_occupational_profile_context_states_addendum(self):
        pid = self.patient(birth_date=self.day(-365 * 4))
        tpl = self.a.ok('anamnesis/templates', {'name': 'Perfil infantil escolar fictício', 'context': 'escolar', 'age_band': '4-11', 'fields': [{'key': 'turno', 'label': 'Turno escolar', 'type': 'select', 'options': ['Manhã', 'Tarde'], 'required': True}, {'key': 'mediador', 'label': 'Tem mediador?', 'type': 'boolean', 'required': True}]})['id']
        self.assertEqual(self.a.ok('anamnesis/templates')['items'][0]['context'], 'escolar')
        r = self.a.ok('records', {'patient_id': pid, 'kind': 'anamnesis', 'template_id': tpl, 'informant': 'caregiver_report', 'content': {'chief_complaint': 'sigiloso-oc dificuldade para se vestir (fictício)', 'priorities_family': 'Ir ao banheiro sozinho', 'routine': 'Escola pela manhã', 'school_work': {'state': 'not_applicable'}, 'assistive_tech': 'Engrossador de lápis', 'barriers': 'Banheiro sem barra', 'facilitators': 'Avó presente'}, 'alert_tags': ['risco_queda'], 'answers': {}})['id']
        self.assertEqual(self.a.code(f'records/{r}/finalize', {'version': 1}), 422)  # campos obrigatórios do modelo
        self.a.ok(f'records/{r}', {'informant': 'caregiver_report', 'content': {'chief_complaint': 'sigiloso-oc dificuldade para se vestir (fictício)', 'interests': {'state': 'not_assessed'}, 'assistive_tech': 'Engrossador de lápis'}, 'alert_tags': ['risco_queda'], 'answers': {'turno': 'Manhã', 'mediador': {'state': 'not_applicable'}}, 'version': 1})
        self.a.ok(f'records/{r}/finalize', {'version': 1})
        x = self.a.ok(f'records/{r}'); self.assertEqual(x['content']['interests'], {'state': 'not_assessed', 'value': None}); self.assertEqual(x['content']['informant'], 'caregiver_report')
        self.assertEqual(x['content']['answers']['mediador']['state'], 'not_applicable')
        self.assertEqual(self.a.code(f'records/{r}', {'content': {}, 'version': 1}), 422)  # original preservado
        self.assertEqual(self.a.code(f'records/{r}/addendum', {'reason': 'x', 'text': 'y'}), 422)
        self.a.ok(f'records/{r}/addendum', {'reason': 'Informação recebida depois', 'text': 'Família informou uso de órtese noturna (fictício).'})
        x = self.a.ok(f'records/{r}'); self.assertEqual(len(x['addenda']), 1); self.assertIn('vestir', x['content']['chief_complaint'])
        al = self.a.ok(f'patients/{pid}/alerts'); self.assertEqual((al['tags'], al['assistive_tech']), (['risco_queda'], 'Engrossador de lápis'))
        self.assertNotIn('sigiloso-oc', json.dumps(self.sql('SELECT encrypted_payload FROM oc_records UNION ALL SELECT encrypted_payload FROM oc_addenda')))

    def test_07_avd_aivd_assessments_support_sources_series(self):
        pid = self.patient()
        self.assertEqual(self.a.err('instruments', {'name': 'Escala sem licença', 'domain': 'avd', 'fields': [{'key': 'total', 'label': 'Total', 'type': 'score'}]}), (422, 'rights_required'))
        ins = self.a.ok('instruments', {'name': 'Roteiro próprio de AVD fictício', 'domain': 'avd', 'version_label': '1.0', 'reference': 'Elaborado pela clínica (fictício)', 'rights_confirmed': True, 'fields': [{'key': 'itens', 'label': 'Itens observados', 'type': 'number', 'required': True}]})['id']
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'aivd', 'instrument_id': ins}), 422)  # instrumento de outro domínio
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'avd', 'context': 'marte'}), 422)
        a1 = self.a.ok('assessments', {'patient_id': pid, 'domain': 'avd', 'context': 'domiciliar', 'instrument_id': ins, 'assessed_on': self.day(-30), 'method': 'Observação na rotina', 'observations': 'Obs fictícia', 'caregiver_report': 'Mãe relata ajuda no banho (fictício)', 'scores': {'itens': '5'},
                                       'measures': [{'label': 'Vestir camiseta', 'support': 'auxilio_fisico_parcial', 'source': 'observation', 'frequency': '2 de 3 tentativas', 'adaptations': 'Camiseta larga'},
                                                    {'label': 'Banho', 'support': 'auxilio_fisico_total', 'source': 'caregiver_report'},
                                                    {'label': 'Tempo para vestir', 'value': '6,5', 'unit': 'min', 'method': 'cronômetro'}], 'finalize': True})['id']
        self.a.ok('assessments', {'patient_id': pid, 'domain': 'avd', 'context': 'domiciliar', 'assessed_on': self.day(-5), 'observations': 'Obs 2', 'measures': [{'label': 'Vestir camiseta', 'support': 'supervisao', 'source': 'observation'}, {'label': 'Tempo para vestir', 'value': '4', 'unit': 'min', 'method': 'cronômetro'}, {'label': 'Tempo para vestir', 'value': '300', 'unit': 's', 'method': 'vídeo'}], 'finalize': True})
        self.a.ok('assessments', {'patient_id': pid, 'domain': 'aivd', 'context': 'comunitario', 'patient_report': 'Relata dificuldade nas compras (fictício)', 'measures': [{'label': 'Compras no mercado', 'state': 'not_assessed'}], 'finalize': True})
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'avd', 'measures': [{'label': 'Sem nada'}]}), 422)
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'avd', 'measures': [{'label': 'Valor sem unidade', 'value': '3'}]}), 422)
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'avd', 'measures': [{'label': 'Nível inventado', 'support': 'super_ajuda'}]}), 422)
        self.assertEqual(self.a.code(f'assessments/{a1}', {'observations': 'x', 'version': 1}), 422)
        x = self.a.ok(f'assessments/{a1}'); self.assertEqual((x['context'], x['content']['caregiver_report'][:3]), ('domiciliar', 'Mãe'))
        self.assertTrue(any('Relato do cuidador' in t for t in x['measure_texts']))
        ev = self.a.ok('evolution', query={'patient_id': pid})['assessments']
        tempo = [g for g in ev if g['label'] == 'Tempo para vestir']; self.assertEqual(sorted(len(g['points']) for g in tempo), [1, 2])  # min e s não se misturam
        vest = [g for g in ev if g['label'] == 'Vestir camiseta'][0]; self.assertEqual((vest['type'], [p['rank'] for p in vest['points']]), ('support', [3, 1]))
        banho = [g for g in ev if g['label'] == 'Banho'][0]; self.assertEqual(banho['source'], 'Relato do cuidador / responsável')  # relato separado da observação
        self.assertFalse([g for g in ev if g['label'] == 'Compras no mercado'])  # não avaliado não vira zero

    def test_08_goals_support_levels_sessions_charts_scales_discharge(self):
        pid = self.patient(); svc = self.service()
        ep = self.a.ok('episodes', {'patient_id': pid, 'area': 'avd', 'started_on': self.day(-40), 'reason': 'Dependência no autocuidado (fictício)'})['id']
        self.assertEqual(self.a.code('care-plans', {'patient_id': pid, 'goals': [{'description': 'Sem unidade', 'measure_type': 'quantitative', 'success_criteria': 'x'}]}), 422)
        self.assertEqual(self.a.code('care-plans', {'patient_id': pid, 'goals': [{**self.SUPPORT_GOAL, 'parent_index': None, 'success_criteria': ''}]}), 422)  # critério de alcance
        self.assertEqual(self.a.code('care-plans', {'patient_id': pid, 'goals': [{**self.SUPPORT_GOAL, 'parent_index': None, 'baseline': 'nivel_x'}]}), 422)
        pl, goals = self.plan(pid); sup = self.goal(goals, 'support'); cnt = self.goal(goals, 'quantitative'); gen = self.goal(goals, 'qualitative')
        self.assertEqual((sup['parent_id'], sup['context'], sup['priority'], len(sup['scale'])), (gen['id'], 'domiciliar', 1, 5))
        aid = self.appt(pid, svc, self.local(-2, 9), episode_id=ep)[1]['data']['id']; self.complete(aid)
        s1 = self.a.ok('sessions', {'patient_id': pid, 'appointment_id': aid, 'plan_id': pl, 'attendance': 'present', 'duration_minutes': 45, 'activities': 'Treino de vestir (fictício)', 'materials': 'Camiseta, espelho', 'support_level': 'auxilio_verbal',
                                    'responses': 'Engajado', 'barriers': 'Cansaço', 'incidents': '', 'guidance': 'Treinar em casa', 'measures': [{'goal_id': sup['id'], 'value': 'auxilio_verbal', 'adaptations': 'Camiseta larga'}, {'goal_id': cnt['id'], 'value': '3'}], 'finalize': True})['id']
        self.assertEqual(self.a.err('sessions', {'patient_id': pid, 'appointment_id': aid, 'plan_id': pl, 'notes': 'dup'}), (409, 'session_exists'))
        self.assertEqual(self.a.err('sessions', {'patient_id': pid, 'plan_id': pl, 'measures': [{'goal_id': cnt['id'], 'value': '1', 'unit': 'min'}]}), (422, 'incompatible_unit'))
        self.assertEqual(self.a.err('sessions', {'patient_id': pid, 'plan_id': pl, 'measures': [{'goal_id': sup['id'], 'value': '4'}]}), (422, 'incompatible_scale'))  # ordinal não aceita número
        self.assertEqual(len(self.a.ok('finance/receivables', query={'patient_id': pid, 'from': self.day(-10), 'to': self.day(10)})['items']), 0)  # sessão não cobra
        s2 = self.a.ok('sessions', {'patient_id': pid, 'plan_id': pl, 'held_on': self.day(-1), 'activities': 'Atividade fictícia', 'goals_worked': [sup['id']]})['id']
        self.a.ok(f'sessions/{s2}/finalize', {'version': 1})
        self.a.ok('sessions', {'patient_id': pid, 'plan_id': pl, 'held_on': self.day(), 'measures': [{'goal_id': sup['id'], 'value': 'supervisao', 'context': 'escolar'}], 'finalize': True})
        evo = self.a.ok('evolution', query={'patient_id': pid})
        g = [x for x in evo['goals'] if x['goal_id'] == sup['id']][0]
        self.assertEqual((g['measure_type'], [p['rank'] for p in g['points']], g['baseline_rank'], g['target_rank']), ('support', [2, 1], 3, 1))
        self.assertEqual(g['gaps'], [self.day(-1)]); self.assertEqual([p['label'] for p in g['points']], ['Auxílio verbal / gestual', 'Supervisão'])
        self.assertEqual([p['context'] for p in g['points']], ['domiciliar', 'escolar'])
        self.assertEqual(len([x for x in self.a.ok('evolution', query={'patient_id': pid, 'context': 'escolar'})['goals']]), 1)  # filtro por ambiente (meta escolar)
        self.assertEqual(len(self.a.ok('evolution', query={'patient_id': pid, 'from': self.day(), 'to': self.day()})['goals'][0]['points']) + 0, 1)
        # Escala reconfigurada: registros antigos não são comparados com a nova escala.
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'support_levels': [{'label': 'Faz sozinho'}, {'label': 'Precisa de dica'}, {'label': 'Precisa de ajuda'}]})
        self.assertEqual(self.a.ok('settings')['settings']['support_levels'][1]['key'], 'precisa_de_dica')
        self.assertEqual(self.a.code('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'support_levels': [{'label': 'Só um'}]}), 422)
        p = self.a.ok(f'care-plans/{pl}')
        new_sup = {**{k: sup[k] for k in ['id', 'kind', 'domain', 'context', 'priority', 'description', 'target_activity', 'indicator', 'measure_type', 'success_criteria']}, 'baseline': 'precisa_de_ajuda', 'target': 'faz_sozinho'}
        self.a.ok(f'care-plans/{pl}', {'version': p['version'], 'general_objectives': 'Revisado', 'review_on': self.day(30), 'reason': 'Revisão com a família (fictício)', 'goals': [new_sup, {**{k: cnt[k] for k in ['id', 'kind', 'domain', 'context', 'priority', 'description', 'measure_type', 'unit', 'method', 'baseline', 'success_criteria']}, 'target': '8'}]})
        g = [x for x in self.a.ok('evolution', query={'patient_id': pid})['goals'] if x['goal_id'] == sup['id']][0]
        self.assertEqual((g['points'], g['incompatible'], g['scale']), ([], 2, ['Faz sozinho', 'Precisa de dica', 'Precisa de ajuda']))
        p2 = self.a.ok(f'care-plans/{pl}'); self.assertEqual(len(p2['revisions']), 1); self.assertEqual({x['id']: x['status'] for x in p2['goals']}[gen['id']], 'suspended')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'support_levels': [{'key': k, 'label': l} for k, l in [('independente', 'Independente'), ('supervisao', 'Supervisão'), ('auxilio_verbal', 'Auxílio verbal / gestual'), ('auxilio_fisico_parcial', 'Auxílio físico parcial'), ('auxilio_fisico_total', 'Auxílio físico total')]]})
        self.a.ok(f'goals/{cnt["id"]}/status', {'status': 'achieved', 'note': 'Atingido (fictício)'})
        self.assertEqual([x for x in self.a.ok('evolution', query={'patient_id': pid})['goals'] if x['goal_id'] == cnt['id']][0]['status'], 'achieved')
        self.a.ok(f'sessions/{s1}/addendum', {'reason': 'Complemento', 'text': 'Paciente chegou cansado (fictício).'})
        self.assertEqual(self.a.code(f'sessions/{s1}', {'activities': 'x', 'version': 1}), 422)
        self.assertEqual(self.a.code(f'episodes/{ep}/close', {'status': 'discharged', 'version': 1}), 422)  # justificativa
        self.a.ok(f'episodes/{ep}/close', {'status': 'referred', 'referral_to': 'Fisioterapia (fictício)', 'justification': 'Necessidade de reabilitação motora (fictício)', 'version': 1})
        e = self.a.ok('episodes', query={'patient_id': pid})['items'][0]; self.assertEqual(e['status'], 'referred')
        self.a.ok(f'episodes/{ep}/reopen', {'justification': 'Retorno combinado (fictício)', 'version': e['version']})
        e = self.a.ok('episodes', query={'patient_id': pid})['items'][0]; self.assertEqual((e['status'], len(e['history'])), ('active', 2))
        self.assertEqual(self.b.code(f'care-plans/{pl}'), 404)

    def test_09_activities_safety_assignments_adherence_portal_guardian(self):
        pid = self.patient(birth_date=self.day(-365 * 8)); self.a.ok('consents', {'patient_id': pid, 'kind': 'portal', 'granted': True})
        act = self.a.ok('activities', {'title': 'Circuito de vestir fictício', 'purpose': 'Autonomia no vestir', 'category': 'Autonomia', 'context': 'domiciliar', 'materials': 'Camisetas', 'instructions': 'Instruções escritas pela profissional (fictício).', 'adaptations': 'Usar roupa larga', 'supervision': 'Adulto por perto', 'safety': 'Superfície sem tapete', 'tags': 'vestir,casa'})['id']
        lib = self.a.ok('activities', query={'category': 'Autonomia'}); self.assertEqual([i['id'] for i in lib['items']], [act]); self.assertIn('Brincar', lib['categories'])
        mat = self.a.ok('attachments', {'activity_id': act, 'title': 'Sequência em PDF', 'taken_on': self.day()}, files={'file': ('c.pdf', PDF, 'application/pdf')})['id']
        hidden_act = self.a.ok('activities', {'title': 'Não liberada', 'instructions': 'Interna (fictício).'})['id']
        self.assertEqual(self.a.code('assignments', {'patient_id': pid, 'activity_id': act, 'frequency': '3x por semana', 'starts_on': self.day(-3)}), 422)  # exige condição de segurança
        a1 = self.a.ok('assignments', {'patient_id': pid, 'activity_id': act, 'frequency': '3x por semana', 'duration_minutes': 15, 'starts_on': self.day(-3), 'due_on': self.day(10), 'portal_visible': True, 'guidance': 'Faça com calma (fictício).', 'safety': 'Sempre com um adulto no quarto.'})['id']
        self.a.ok('assignments', {'patient_id': pid, 'activity_id': hidden_act, 'frequency': 'Diária', 'starts_on': self.day(-3)})
        self.assertEqual(self.a.err(f'patients/{pid}/portal/invite', {'email': 'crianca@example.test'}), (422, 'guardian_required'))
        g = self.guardian(pid, scope=['activities'])
        email = f'portal-{uuid.uuid4().hex[:5]}@example.test'
        inv = self.a.ok(f'patients/{pid}/portal/invite', {'email': email, 'holder': 'guardian', 'guardian_id': g['guardian_id']})
        self.assertTrue(inv['path'].startswith('occupational/portal/#convite='))
        portal = Client(self.origin); portal.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        me = portal.ok('portal/me'); self.assertEqual((me['holder'], me['scope']), ('guardian', ['activities']))
        self.assertEqual(portal.code('portal/appointments'), 403); self.assertEqual(portal.code('portal/documents'), 403)  # fora do escopo
        items = portal.ok('portal/assignments')['items']; self.assertEqual([i['id'] for i in items], [a1])
        self.assertNotIn('Não liberada', json.dumps(items)); self.assertEqual(items[0]['files'][0]['id'], mat)
        self.assertIn('adulto no quarto', items[0]['safety']); self.assertEqual(items[0]['duration_minutes'], 15)
        self.assertEqual(portal.request(f'portal/files/{mat}')[0], 200)
        portal.ok(f'portal/assignments/{a1}/adherence', {'entry_on': self.day(-1), 'done': 'partial', 'note': 'Fez metade (fictício)', 'difficulties': 'Botões difíceis'})
        self.assertEqual(portal.code(f'portal/assignments/{a1}/adherence', {'entry_on': self.day(1), 'done': 'full'}), 422)
        staff = self.a.ok('assignments', query={'patient_id': pid})['items']; adh = [s for s in staff if s['id'] == a1][0]['adherence']
        self.assertEqual((adh[0]['source'], adh[0]['done'], adh[0]['difficulties']), ('portal', 'partial', 'Botões difíceis'))
        self.assertEqual(portal.code('patients'), 401); self.assertEqual(portal.code('sessions', query={'patient_id': pid}), 401)
        link = [x for x in self.a.ok(f'patients/{pid}')['guardians'] if x['guardian_id'] == g['guardian_id']][0]
        self.a.ok(f'guardian-links/{link["id"]}/revoke', {'reason': 'Mudança de guarda (fictício)'})
        self.assertEqual(portal.code('portal/me'), 401)  # revogação imediata
        self.assertEqual(Client(self.origin).code('portal/login', {'email': email, 'password': PASSWORD}), 401)
        self.assertEqual(self.b.code(f'patients/{pid}/portal'), 404)

    def test_10_media_consent_minor_malicious_report_sharing(self):
        pid = self.patient(birth_date=self.day(-365 * 5))
        self.assertEqual(self.a.err('attachments', {'patient_id': pid, 'category': 'video', 'title': 'Vestir', 'purpose': 'Registro de linha de base'}, files={'file': ('v.mp4', mp4(), 'video/mp4')}), (422, 'consent_required'))
        self.a.ok('consents', {'patient_id': pid, 'kind': 'recording', 'granted': True, 'notes': 'Autorizado pela mãe (fictício)'})
        self.assertEqual(self.a.err('attachments', {'patient_id': pid, 'category': 'video', 'title': 'Vestir', 'purpose': 'Linha de base'}, files={'file': ('v.mp4', mp4(), 'video/mp4')}), (422, 'guardian_required'))
        self.guardian(pid)
        att = self.a.ok('attachments', {'patient_id': pid, 'category': 'video', 'title': 'Vestir camiseta fictício', 'purpose': 'Linha de base', 'origin': 'Gravado na sessão'}, files={'file': ('v.mp4', mp4(), 'video/mp4')})['id']
        code, (body, ctype) = self.a.request(f'attachments/{att}/file'); self.assertEqual((code, ctype.split(';')[0]), (200, 'video/mp4'))
        self.assertEqual(self.a.err('attachments', {'patient_id': pid, 'category': 'environment', 'title': 'Banheiro', 'purpose': 'Barreiras do domicílio'}, files={'file': ('b.pdf', PDF, 'application/pdf')}), (422, 'consent_required'))
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'video', 'title': 'Falso', 'purpose': 'Teste'}, files={'file': ('x.mp4', b'<?php system(1); ?>' * 20, 'video/mp4')})[0], 422)
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'other', 'title': 'Áudio', 'purpose': 'Teste'}, files={'file': ('a.mp3', b'ID3' + b'\x00' * 300, 'audio/mpeg')})[0], 422)
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'Sem finalidade', 'purpose': ''}, files={'file': ('x.pdf', PDF, 'application/pdf')})[0], 422)
        evil = b'%PDF-1.4\n<</OpenAction<</S/JavaScript/JS(app.alert(1))>>>>\n' + b' ' * 120 + b'\n%%EOF\n'
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'Ruim', 'purpose': 'Teste'}, files={'file': ('x.pdf', evil, 'application/pdf')})[0], 422)
        self.assertEqual(self.b.code(f'attachments/{att}/file'), 404)
        pl, goals = self.plan(pid); sup = self.goal(goals, 'support'); cnt = self.goal(goals, 'quantitative')
        self.a.ok('sessions', {'patient_id': pid, 'plan_id': pl, 'held_on': self.day(-1), 'measures': [{'goal_id': sup['id'], 'value': 'auxilio_verbal'}, {'goal_id': cnt['id'], 'value': '4'}], 'finalize': True})
        self.assertEqual(self.a.code('documents/report', {'patient_id': self.patient(), 'goal_ids': [sup['id']], 'from': self.day(-30), 'to': self.day()}), 422)  # meta de outro paciente
        rep = self.a.ok('documents/report', {'patient_id': pid, 'from': self.day(-30), 'to': self.day(), 'goal_ids': [sup['id']]})['id']
        r = self.a.ok(f'documents/{rep}'); self.assertIn('linha de base: Auxílio físico parcial', r['body']); self.assertIn('Auxílio verbal', r['body'])
        self.assertNotIn('Organizar o material', r['body'])  # só a meta escolhida
        self.assertEqual(self.a.code(f'documents/{rep}/release', {}), 422)
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 422)  # revisão humana antes de compartilhar
        self.a.ok(f'documents/{rep}/review', {'confirm': True, 'version': r['version']})
        self.a.ok(f'documents/{rep}/release', {})
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 200)
        share = {'patient_id': pid, 'recipient': 'Escola Fictícia', 'recipient_kind': 'school', 'purpose': 'Adaptações em sala combinadas com a família (fictício)', 'sections': ['plans', 'adaptations'], 'from': self.day(-30), 'to': self.day()}
        self.assertEqual(self.a.err('record/export', share), (422, 'consent_required'))
        self.a.ok('consents', {'patient_id': pid, 'kind': 'external_sharing', 'granted': True, 'notes': 'Autorizado para a escola (fictício)'})
        code, (pdf, _) = self.a.request('record/export', share); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        self.assertEqual(self.a.code('record/export', {**share, 'recipient': ''}), 422)
        ex = self.a.ok('record/exports', query={'patient_id': pid})['items']; self.assertEqual((ex[0]['recipient'], ex[0]['recipient_kind']), ('Escola Fictícia', 'school'))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='oc.record.exported'"))
        self.assertIn('session', {i['type'] for i in self.a.ok('record/timeline', query={'patient_id': pid})['items']})

    def test_11_packages_concurrent_no_show_rule_finance(self):
        pid = self.patient(); svc = self.service()
        k = self.a.ok('packages', {'patient_id': pid, 'service_id': svc, 'name': 'Pacote 1 sessão fictício', 'sessions': 1, 'price': '150,00', 'validity_days': 60})['id']
        clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        starts = [self.local(40 + i, 8) for i in range(4)]
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda z: self.appt(pid, svc, z[1], z[0], patient_package_id=k)[0], zip(clients, starts)))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])  # saldo de 1 sessão não é reservado duas vezes
        aid = self.appt(pid, svc, self.local(-1, 9))[1]['data']['id']
        r = self.complete(aid, 'no_show', reason='Falta fictícia', create_receivable=True); self.assertNotIn('receivable_ids', r)  # sem regra, falta não cobra
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'charge_no_show': True})
        aid2 = self.appt(pid, svc, self.local(-1, 11))[1]['data']['id']
        r = self.complete(aid2, 'no_show', reason='Falta sem aviso (fictício)', create_receivable=True); self.assertEqual(len(r['receivable_ids']), 1)
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'charge_no_show': False})
        rid = r['receivable_ids'][0]; key = str(uuid.uuid4())
        p = self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '50,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})
        self.assertTrue(self.a.ok('finance/payments', {'receivable_id': rid, 'amount': '50,00', 'method': 'pix', 'paid_on': self.day(), 'idempotency_key': key})['duplicate'])
        self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['balance'], '100.00')
        self.a.ok(f'finance/payments/{p["id"]}/reverse', {'reason': 'Estorno fictício'}); self.assertEqual(self.a.ok(f'finance/receivables/{rid}')['balance'], '150.00')

    def test_12_expired_readonly_reports_products_admin(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C', 'password': PASSWORD})
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal', 'duration': 'monthly', 'max_uses': 1, 'product': 'occupational'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']; pid = self.patient(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired'); self.assertEqual(c.code(f'patients/{pid}'), 200)
        self.assertEqual(c.err('patients', {'name': 'Bloqueado'}), (402, 'subscription_readonly'))
        for t in ['financial', 'occupancy', 'no_shows', 'sessions', 'waitlist', 'returns', 'patients', 'receivables', 'packages']:
            self.assertIn('rows', self.a.ok(f'reports/{t}', query={'from': self.day(-60), 'to': self.day(30)}), t)
        code, (csv, ctype) = self.a.request('reports/sessions', query={'from': self.day(-60), 'to': self.day(), 'format': 'csv'}); self.assertIn('text/csv', ctype)
        self.assertEqual(self.member('reception').code('reports/financial'), 403)
        m = self.a.ok('dashboard')['metrics']
        for k in ['package_sessions_left', 'waitlist', 'active_patients', 'goals_to_review', 'records_missing', 'loans_open']: self.assertIn(k, m)
        self.assertEqual(self.a.err('auth/me', central=True), (403, 'product_not_enabled'))
        self.assertTrue(self.admin.ok('admin/accounts', query={'product': 'occupational'}, central=True)['items'])
        before = self.admin.ok('admin/settings', central=True)
        self.admin.ok('admin/settings', {'version': before['version'], 'registration_enabled': before['registration_enabled'], 'monthly_cents': before['monthly_cents'], 'annual_cents': before['annual_cents'], 'enforce_access': before['enforce_access'], 'oc_monthly_cents': 12990, 'oc_grace_days': 6}, central=True)
        after = self.admin.ok('admin/settings', central=True); self.assertEqual((after['oc_monthly_cents'], after['oc_grace_days']), (12990, 6))
        self.assertEqual((after['dt_grace_days'], after['nu_monthly_cents']), (before['dt_grace_days'], before['nu_monthly_cents']))
        site = json.loads(urllib.request.urlopen(self.origin + '/api/site.php').read()); self.assertEqual(site['data']['plans']['occupational']['monthly'], 12990)
        self.admin.ok(f'billing/admin/tokens/{tok["id"]}/revoke', {}, central=True) if 'id' in tok else None
        t = Client(self.origin); t.ok('auth/register', {'name': 'Terapeuta fictícia', 'workspace': 'Consultório', 'email': f't-{uuid.uuid4().hex[:4]}@example.test', 'password': PASSWORD}, central=True)
        self.assertEqual(t.code('billing/redeem', {'token': self.token}, central=True), 422)


    def test_13_resources_reservations_loans_hygiene_conflicts(self):
        pid = self.patient(); svc = self.service()
        self.assertEqual(self.a.code('resources', {'kind': 'nave', 'name': 'X'}), 422)
        sw = self.a.ok('resources', {'kind': 'material', 'name': 'Balanço terapêutico fictício', 'capacity': 1, 'location': 'Sala de integração', 'hygiene_rule': 'Higienizar após uso'})['id']
        tab = self.a.ok('resources', {'kind': 'assistive', 'name': 'Prancha de comunicação fictícia', 'capacity': 2, 'loanable': True, 'location': 'Armário 2'})['id']
        self.assertEqual(self.a.code('resources', {'kind': 'material', 'name': 'Balanço terapêutico fictício'}), 409)
        other = self.member('professional', professional=True).me['id']
        a1 = self.appt(pid, svc, self.local(30, 9))[1]['data']['id']; a2 = self.appt(self.patient(), svc, self.local(30, 9, 20), professional_id=other)[1]['data']['id']
        self.a.ok('reservations', {'appointment_id': a1, 'resource_id': sw})
        self.assertEqual(self.a.code('reservations', {'appointment_id': a1, 'resource_id': sw}), 409)  # já reservado neste atendimento
        self.assertEqual(self.a.err('reservations', {'appointment_id': a2, 'resource_id': sw}), (409, 'resource_conflict'))  # outro horário sobreposto  # outro horário sobreposto
        a3 = self.appt(pid, svc, self.local(31, 9))[1]['data']['id']
        # Equipamento como recurso principal do horário respeita a reserva.
        third = self.member('professional', professional=True).me['id']
        self.assertEqual(self.appt(self.patient(), svc, self.local(30, 9, 30), equipment_id=sw, professional_id=third)[1]['error']['code'], 'resource_conflict')
        r3 = self.a.ok('reservations', {'appointment_id': a3, 'resource_id': sw})['id']
        res = self.a.ok('reservations', query={'appointment_id': a1})['items']; self.assertEqual(res[0]['name'], 'Balanço terapêutico fictício')
        self.a.ok(f'reservations/{r3}/return', {'condition': 'needs_hygiene'})
        self.assertEqual(self.a.ok(f'resources/{sw}')['availability'], 'hygiene')
        a4 = self.appt(pid, svc, self.local(32, 9))[1]['data']['id']
        self.assertEqual(self.a.err('reservations', {'appointment_id': a4, 'resource_id': sw}), (409, 'resource_unavailable'))  # aguardando higienização
        self.a.ok(f'resources/{sw}/events', {'kind': 'hygiene', 'note': 'Higienizado (fictício)'})
        self.assertIsNotNone(self.a.ok(f'resources/{sw}')['last_hygiene_at']); self.a.ok('reservations', {'appointment_id': a4, 'resource_id': sw})
        self.a.ok(f'resources/{sw}/events', {'kind': 'incident', 'note': 'Corda desgastada (fictício)', 'make_unavailable': True})
        self.assertEqual(self.a.ok(f'resources/{sw}')['availability'], 'unavailable')
        self.assertEqual(self.a.code(f'resources/{sw}/events', {'kind': 'incident', 'note': ''}), 422)
        # Remarcação leva a reserva junto, se o recurso estiver livre no novo horário.
        self.a.ok(f'resources/{sw}/events', {'kind': 'available'})
        new = self.a.ok(f'appointments/{a1}/reschedule', {'start_local': self.local(33, 9), 'version': self.version(a1)})['id']
        self.assertEqual(len(self.a.ok('reservations', query={'appointment_id': new})['items']), 1)
        # Empréstimos: só recurso emprestável, sem ultrapassar a quantidade, com devolução e atraso.
        self.assertEqual(self.a.code('loans', {'resource_id': sw, 'patient_id': pid, 'due_on': self.day(7)}), 422)
        l1 = self.a.ok('loans', {'resource_id': tab, 'patient_id': pid, 'quantity': 2, 'due_on': self.day(7), 'condition_out': 'Nova'})['id']
        self.assertEqual(self.a.err('loans', {'resource_id': tab, 'patient_id': pid, 'due_on': self.day(7)}), (409, 'resource_conflict'))
        self.assertEqual(self.a.code(f'resources/{tab}', {'kind': 'assistive', 'name': 'Prancha de comunicação fictícia', 'capacity': 1, 'loanable': True}), 422)
        self.assertEqual(self.a.ok('loans', query={'patient_id': pid})['items'][0]['id'], l1)
        self.sql(f"UPDATE oc_loans SET loaned_on='{self.day(-10)}', due_on='{self.day(-2)}' WHERE id={l1}")
        self.assertTrue(any(a['type'] == 'loan_overdue' for a in self.a.ok('alerts')['items']))
        self.a.ok(f'loans/{l1}/return', {'condition': 'damaged', 'condition_in': 'Tela riscada (fictício)'})
        self.assertEqual(self.a.ok(f'resources/{tab}')['availability'], 'unavailable')
        self.assertEqual(self.a.code(f'loans/{l1}/return', {}), 422)
        kinds = [e['kind'] for e in self.a.ok(f'resources/{tab}')['events']]; self.assertIn('loan', kinds); self.assertIn('incident', kinds)
        self.assertEqual(self.b.code(f'resources/{sw}'), 404); self.assertEqual(self.b.code('reservations', {'appointment_id': a4, 'resource_id': sw}), 404)
        self.assertEqual(self.member('finance').code('resources'), 403)

    def test_14_adaptations_history_portal_never_clinical(self):
        pid = self.patient(birth_date=self.day(-365 * 70)); tab = self.a.ok('resources', {'kind': 'assistive', 'name': f'Barra de apoio fictícia {uuid.uuid4().hex[:3]}'})['id']
        self.assertEqual(self.a.code('adaptations', {'patient_id': pid, 'context': 'domiciliar', 'responsible': 'Filha', 'barrier': 'x', 'proposal': 'y'}), 422)
        ad = self.a.ok('adaptations', {'patient_id': pid, 'context': 'domiciliar', 'responsible': 'Filha (fictício)', 'due_on': self.day(-1), 'barrier': 'sigiloso-ad Banheiro sem barra (fictício)', 'proposal': 'Instalar barra lateral ao vaso', 'source': 'observation', 'resource_id': tab})['id']
        self.assertEqual(self.a.code(f'adaptations/{ad}', {'context': 'domiciliar', 'responsible': 'Filha', 'barrier': 'Banheiro sem barra', 'proposal': 'Instalar barra', 'status': 'done', 'version': 1}), 422)  # resultado obrigatório
        self.a.ok(f'adaptations/{ad}', {'context': 'domiciliar', 'responsible': 'Filha (fictício)', 'barrier': 'Banheiro sem barra (fictício)', 'proposal': 'Instalar barra lateral ao vaso', 'status': 'done', 'result': 'Usa a barra com segurança (fictício)', 'assistive_use': 'Diário', 'reason': 'Visita de retorno', 'version': 1})
        x = self.a.ok('adaptations', query={'patient_id': pid})['items'][0]; self.assertEqual((x['status'], x['resource_name'][:5], x['version']), ('done', 'Barra', 2))
        self.assertEqual(len(self.a.ok(f'adaptations/{ad}/revisions')['items']), 1)
        self.assertEqual(self.a.code(f'adaptations/{ad}', {'context': 'domiciliar', 'responsible': 'X', 'barrier': 'abc', 'proposal': 'abc', 'version': 2}), 422)  # encerrada
        self.assertNotIn('sigiloso-ad', json.dumps(self.sql('SELECT encrypted_payload FROM oc_adaptations UNION ALL SELECT encrypted_payload FROM oc_revisions')))
        self.assertIn('adaptation', {i['type'] for i in self.a.ok('record/timeline', query={'patient_id': pid})['items']})
        self.assertEqual(self.b.code('adaptations', query={'patient_id': pid}), 404)
        # Portal do próprio paciente adulto: só o que foi liberado; nunca prontuário, avaliações, sessões ou adaptações.
        self.a.ok('consents', {'patient_id': pid, 'kind': 'portal', 'granted': True})
        inv = self.a.ok(f'patients/{pid}/portal/invite', {'email': f'idoso-{uuid.uuid4().hex[:4]}@example.test'})
        portal = Client(self.origin); portal.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        self.assertEqual(portal.ok('portal/me')['holder'], 'patient')
        dump = json.dumps([portal.ok('portal/appointments'), portal.ok('portal/documents'), portal.ok('portal/assignments')])
        self.assertNotIn('sigiloso', dump); self.assertNotIn('Banheiro', dump)
        for r in ['adaptations', 'records', 'evolution']: self.assertEqual(portal.code(r, query={'patient_id': pid}), 401)


if __name__ == '__main__':
    unittest.main(verbosity=2)

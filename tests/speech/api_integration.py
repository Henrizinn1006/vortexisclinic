"""Vortexis Speech: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/speech/api_integration.py --php caminho/para/php
"""
import concurrent.futures
import json
from pathlib import Path
import struct
import sys
import unittest
import urllib.request
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
from api_base import Client, SuiteAPITest, PASSWORD  # noqa: E402

PDF = b'%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<<>>\n' + b' ' * 120 + b'\n%%EOF\n'


def wav(seconds=0.2, rate=8000):
    data = b'\x00\x00' * int(seconds * rate)
    return b'RIFF' + struct.pack('<I', 36 + len(data)) + b'WAVEfmt ' + struct.pack('<IHHIIHH', 16, 1, 1, rate, rate * 2, 2, 16) + b'data' + struct.pack('<I', len(data)) + data


class SpeechAPI(SuiteAPITest):
    PRODUCT = 'speech'
    API = 'speech.php'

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

    def plan(self, pid, goals=None):
        goals = goals or [{'kind': 'general', 'domain': 'fala', 'description': 'Melhorar a inteligibilidade (fictício)', 'measure_type': 'qualitative'},
                          {'kind': 'specific', 'domain': 'articulacao_fonologia', 'parent_index': 0, 'description': 'Produzir /r/ em palavras', 'indicator': 'Acertos em 20 palavras', 'measure_type': 'quantitative', 'unit': '% acertos', 'method': 'Lista fictícia de 20 palavras', 'baseline': '20', 'target': '80'}]
        pl = self.a.ok('care-plans', {'patient_id': pid, 'general_objectives': 'Objetivo fictício', 'review_on': self.day(5), 'goals': goals})['id']
        self.a.ok(f'care-plans/{pl}/status', {'status': 'active'})
        return pl, self.a.ok(f'care-plans/{pl}')['goals']

    # ---------- testes ----------
    def test_01_subscription_pending_then_courtesy(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        self.assertEqual(self.a.err('patients'), (402, 'subscription_required'))
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.assertTrue(self.token.startswith('VS-'))
        self.a.ok('subscription/redeem', {'token': self.token})
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True, 'telehealth_enabled': True})

    def test_02_unauthenticated_csrf(self):
        anon = Client(self.origin)
        for r in ['me', 'patients', 'sessions', 'care-plans', 'assessments', 'activities', 'evolution']: self.assertEqual(anon.code(r), 401, r)
        self.assertEqual(anon.code('portal/me'), 401)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)

    def test_03_patients_guardians_roles_scope_isolation(self):
        pid = self.patient(name='Lia Fictícia', birth_date=self.day(-365 * 6), area='linguagem', emergency_contact='Avó fictícia (11) 90000-0000')
        self.assertEqual(self.a.code(f'patients/{pid}/guardians', {'name': 'Sem papel', 'scope': []}), 422)
        self.assertEqual(self.a.code(f'patients/{pid}/guardians', {'name': 'Escopo ruim', 'is_caregiver': True, 'scope': ['prontuario']}), 422)
        g1 = self.guardian(pid, is_financial=True)
        self.a.ok(f'patients/{pid}/guardians', {'name': 'Cuidadora fictícia', 'is_caregiver': True, 'scope': ['schedule'], 'valid_from': self.day(-10), 'valid_until': self.day(-1)})  # vencida
        self.assertEqual(self.a.code(f'patients/{pid}/guardians', {'guardian_id': g1['guardian_id'], 'is_legal': True, 'scope': []}), 409)
        sib = self.patient(name='Irmão fictício')
        self.a.ok(f'patients/{sib}/guardians', {'guardian_id': g1['guardian_id'], 'is_legal': True, 'scope': ['schedule']})  # mesmo responsável para irmãos
        gs = self.a.ok(f'patients/{pid}')['guardians']; self.assertEqual(sorted(g['active'] for g in gs), [False, True])
        self.assertEqual(self.b.code(f'patients/{pid}'), 404); self.assertEqual(self.b.code(f'patients/{pid}/guardians', {'guardian_id': g1['guardian_id'], 'is_legal': True}), 404)
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 'x'='x"})['total'], 0)
        x = self.patient(name='<img src=x onerror=alert(1)> Fictício'); self.assertIn('<img', self.a.ok(f'patients/{x}')['patient']['name'])
        r = self.a.ok('patients', {'name': 'Outra', 'email': 'paciente@example.test'}); self.assertTrue(r['possible_duplicates'])

    def test_04_schedule_conflict_holiday_waitlist_recurrence_remote(self):
        pid = self.patient(); svc = self.service()
        self.assertEqual(self.appt(pid, svc, self.local(20, 10))[0], 200)
        self.assertEqual(self.appt(self.patient(), svc, self.local(20, 10, 20))[0], 409)
        hol = self.a.ok('holidays', {'holiday_on': self.day(25), 'name': 'Feriado fictício'})
        self.assertEqual(self.a.err('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': self.a_me['id'], 'start_local': self.local(25, 9)}), (409, 'holiday'))
        self.a.ok(f'holidays/{hol["id"]}/delete', {})
        self.assertEqual(self.appt(pid, svc, self.local(25, 9))[0], 200)
        code, r = self.appt(pid, svc, self.local(26, 9), mode='online', meeting_url='https://sala.example/x'); self.assertEqual(code, 200)
        self.assertEqual(self.a.ok(f'appointments/{r["data"]["id"]}')['mode'], 'online')
        w = self.a.ok('waitlist', {'patient_id': pid, 'service_id': svc, 'priority': 'high', 'preference': 'Manhãs'})['id']
        self.assertEqual(self.a.code('waitlist', {'patient_id': pid}), 409)
        a2 = self.appt(pid, svc, self.local(27, 9))[1]['data']['id']
        self.a.ok(f'waitlist/{w}/schedule', {'appointment_id': a2}); self.assertFalse(self.a.ok('waitlist')['items'])
        start = self.local(28, 9); clients = [Client(self.origin) for _ in range(4)]
        for c in clients: c.login('a@example.test'); c.ok('workspaces/select', {'tenant_id': self.tenant_a})
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: self.appt(pid, svc, start, c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])

    def test_05_roles_reception_finance_care_team_leave(self):
        pid = self.patient()
        manager = self.member('manager', professional=False)
        for r in ['records', 'assessments', 'sessions', 'care-plans', 'episodes', 'attachments', 'evolution']: self.assertEqual(manager.code(r, query={'patient_id': pid}), 403, r)
        rec = self.member('reception')
        for r in ['records', 'sessions', 'assessments', 'record/pdf']: self.assertEqual(rec.code(r, query={'patient_id': pid}), 403, r)
        self.assertEqual(rec.code('patients'), 200); self.assertEqual(rec.code(f'patients/{pid}/guardians', {'name': 'Pela recepção', 'is_caregiver': True}), 200)
        self.assertEqual(rec.code('finance/summary'), 403)
        fin = self.member('finance'); self.assertEqual(fin.code('finance/summary'), 200); self.assertEqual(fin.code('sessions', query={'patient_id': pid}), 403)
        pro = self.member('professional', professional=True)
        self.assertEqual(pro.code('records', query={'patient_id': pid}), 403)
        self.a.ok(f'patients/{pid}/care-team', {'professional_id': pro.me['id'], 'op': 'add'})
        self.assertEqual(pro.code('records', query={'patient_id': pid}), 200)
        self.a.ok(f'team/{pro.me["id"]}', {'status': 'inactive'})
        self.assertIn(pro.code('records', query={'patient_id': pid}), (401, 403))

    def test_06_anamnesis_area_not_applicable_finalize_addendum(self):
        pid = self.patient(birth_date=self.day(-365 * 4))
        tpl = self.a.ok('anamnesis/templates', {'name': 'Anamnese infantil fictícia', 'area': 'linguagem', 'age_band': '0-3', 'fields': [{'key': 'primeiras_palavras', 'label': 'Idade das primeiras palavras (meses)', 'type': 'number', 'required': True}, {'key': 'escola', 'label': 'Frequenta escola?', 'type': 'boolean', 'required': True}]})['id']
        r = self.a.ok('records', {'patient_id': pid, 'kind': 'anamnesis', 'template_id': tpl, 'content': {'chief_complaint': 'sigiloso-sp fala pouco (fictício)', 'voice': {'state': 'not_assessed'}, 'schooling': {'state': 'not_applicable'}}, 'alert_tags': ['perda_auditiva'], 'answers': {}})['id']
        self.assertEqual(self.a.code(f'records/{r}/finalize', {'version': 1}), 422)
        self.a.ok(f'records/{r}', {'content': {'chief_complaint': 'sigiloso-sp fala pouco (fictício)', 'voice': {'state': 'not_assessed'}}, 'alert_tags': ['perda_auditiva'], 'answers': {'primeiras_palavras': '18', 'escola': {'state': 'not_applicable'}}, 'version': 1})
        self.a.ok(f'records/{r}/finalize', {'version': 1})
        x = self.a.ok(f'records/{r}'); self.assertEqual(x['content']['voice'], {'state': 'not_assessed', 'value': None}); self.assertEqual(x['content']['answers']['escola']['state'], 'not_applicable')
        self.assertEqual(self.a.code(f'records/{r}', {'content': {}, 'version': 1}), 422)  # original preservado
        self.assertEqual(self.a.code(f'records/{r}/addendum', {'reason': 'x', 'text': 'y'}), 422)
        self.a.ok(f'records/{r}/addendum', {'reason': 'Informação recebida depois', 'text': 'Responsável informou otite recorrente (fictício).'})
        x = self.a.ok(f'records/{r}'); self.assertEqual(len(x['addenda']), 1); self.assertIn('fala pouco', x['content']['chief_complaint'])
        self.assertEqual(self.a.ok(f'patients/{pid}/alerts')['tags'], ['perda_auditiva'])
        self.assertNotIn('sigiloso-sp', json.dumps(self.sql('SELECT encrypted_payload FROM sp_records UNION ALL SELECT encrypted_payload FROM sp_addenda')))

    def test_07_instruments_assessments_domains_hearing_series(self):
        pid = self.patient()
        self.assertEqual(self.a.err('instruments', {'name': 'Protocolo sem licença', 'domain': 'voz', 'fields': [{'key': 'tmf', 'label': 'TMF', 'type': 'score'}]}), (422, 'rights_required'))
        ins = self.a.ok('instruments', {'name': 'Protocolo próprio fictício', 'domain': 'voz', 'version_label': '1.0', 'reference': 'Elaborado pela clínica (fictício)', 'rights_confirmed': True, 'fields': [{'key': 'tmf', 'label': 'Tempo máximo de fonação', 'type': 'score', 'unit': 's', 'required': True}]})['id']
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'fluencia', 'instrument_id': ins}), 422)
        a1 = self.a.ok('assessments', {'patient_id': pid, 'domain': 'voz', 'instrument_id': ins, 'assessed_on': self.day(-30), 'method': 'Gravação em sala silenciosa', 'observations': 'Obs fictícia', 'scores': {'tmf': '8,5'}, 'measures': [{'label': 'TMF /a/', 'value': '8,5', 'unit': 's', 'method': 'cronômetro'}], 'finalize': True})['id']
        self.a.ok('assessments', {'patient_id': pid, 'domain': 'voz', 'assessed_on': self.day(-5), 'observations': 'Obs 2', 'measures': [{'label': 'TMF /a/', 'value': '11', 'unit': 's', 'method': 'cronômetro'}, {'label': 'TMF /a/', 'value': '9000', 'unit': 'ms', 'method': 'software'}], 'finalize': True})
        self.assertEqual(self.a.code('assessments', {'patient_id': pid, 'domain': 'voz', 'measures': [{'label': 'Sem valor', 'unit': 's'}]}), 422)
        self.a.ok('assessments', {'patient_id': pid, 'domain': 'audicao', 'observations': 'Exame informado (fictício)', 'measures': [{'label': 'Limiar', 'value': '25', 'unit': 'dB NA', 'method': 'Audiometria (laudo externo)', 'ear': 'right', 'frequency_hz': '1000'}, {'label': 'Limiar', 'state': 'not_assessed', 'ear': 'left', 'frequency_hz': '1000'}], 'finalize': True})
        self.assertEqual(self.a.code(f'assessments/{a1}', {'observations': 'x', 'version': 1}), 422)
        ev = self.a.ok('evolution', query={'patient_id': pid})['assessments']
        tmf = [g for g in ev if g['label'] == 'TMF /a/']; self.assertEqual(len(tmf), 2)  # unidades/métodos diferentes não se misturam
        self.assertEqual(sorted(len(g['points']) for g in tmf), [1, 2])
        self.assertTrue(any(g['ear'] == 'right' and g['frequency_hz'] == 1000 for g in ev))

    def test_08_episode_plan_goals_session_measures_charts_discharge(self):
        pid = self.patient(); svc = self.service()
        ep = self.a.ok('episodes', {'patient_id': pid, 'area': 'fala', 'started_on': self.day(-40), 'reason': 'Troca de fonemas (fictício)'})['id']
        self.assertEqual(self.a.code('care-plans', {'patient_id': pid, 'goals': [{'description': 'Sem unidade', 'measure_type': 'quantitative'}]}), 422)
        pl, goals = self.plan(pid); spec = [g for g in goals if g['kind'] == 'specific'][0]; gen = [g for g in goals if g['kind'] == 'general'][0]
        self.assertEqual(spec['parent_id'], gen['id'])
        aid = self.appt(pid, svc, self.local(-2, 9), episode_id=ep)[1]['data']['id']; self.complete(aid)
        s1 = self.a.ok('sessions', {'patient_id': pid, 'appointment_id': aid, 'plan_id': pl, 'attendance': 'present', 'duration_minutes': 40, 'activities': 'Jogo fictício', 'support_level': 'moderate', 'measures': [{'goal_id': spec['id'], 'value': '35'}], 'finalize': True})['id']
        self.assertEqual(self.a.err('sessions', {'patient_id': pid, 'appointment_id': aid, 'plan_id': pl, 'notes': 'dup'}), (409, 'session_exists'))
        self.assertEqual(self.a.err('sessions', {'patient_id': pid, 'plan_id': pl, 'measures': [{'goal_id': spec['id'], 'value': '1', 'unit': 'palavras'}]}), (422, 'incompatible_unit'))
        self.assertEqual(len(self.a.ok('finance/receivables', query={'patient_id': pid, 'from': self.day(-10), 'to': self.day(10)})['items']), 0)  # sessão não cobra
        s2 = self.a.ok('sessions', {'patient_id': pid, 'plan_id': pl, 'held_on': self.day(-1), 'activities': 'Atividade fictícia', 'goals_worked': [spec['id']]})['id']
        self.a.ok(f'sessions/{s2}/finalize', {'version': 1})
        s3 = self.a.ok('sessions', {'patient_id': pid, 'plan_id': pl, 'held_on': self.day(), 'measures': [{'goal_id': spec['id'], 'value': '55'}], 'finalize': True})['id']
        g = [x for x in self.a.ok('evolution', query={'patient_id': pid})['goals'] if x['goal_id'] == spec['id']][0]
        self.assertEqual([p['value'] for p in g['points']], ['35', '55']); self.assertEqual(g['gaps'], [self.day(-1)]); self.assertEqual((g['baseline'], g['target'], g['unit']), ('20', '80', '% acertos'))
        self.a.ok(f'sessions/{s1}/addendum', {'reason': 'Complemento', 'text': 'Paciente chegou resfriado (fictício).'})
        self.assertEqual(self.a.code(f'sessions/{s1}', {'activities': 'x', 'version': 1}), 422)
        p = self.a.ok(f'care-plans/{pl}')
        self.a.ok(f'care-plans/{pl}', {'version': p['version'], 'general_objectives': 'Revisado', 'review_on': self.day(30), 'reason': 'Revisão fictícia', 'goals': [{**{k: spec[k] for k in ['id', 'kind', 'domain', 'description', 'indicator', 'measure_type', 'unit', 'method', 'baseline', 'target']}, 'target': '90'}]})
        p2 = self.a.ok(f'care-plans/{pl}'); self.assertEqual(len(p2['revisions']), 1); self.assertEqual({x['id']: x['status'] for x in p2['goals']}[gen['id']], 'suspended')
        self.assertEqual(self.a.code(f'episodes/{ep}/close', {'status': 'discharged', 'version': 1}), 422)  # justificativa
        self.a.ok(f'episodes/{ep}/close', {'status': 'discharged', 'justification': 'Objetivos atingidos (fictício)', 'summary': 'Resumo fictício', 'version': 1})
        e = self.a.ok('episodes', query={'patient_id': pid})['items'][0]; self.assertEqual(e['status'], 'discharged')
        self.a.ok(f'episodes/{ep}/reopen', {'justification': 'Retorno da queixa (fictício)', 'version': e['version']})
        e = self.a.ok('episodes', query={'patient_id': pid})['items'][0]; self.assertEqual((e['status'], len(e['history'])), ('active', 2))
        self.assertEqual(self.b.code(f'care-plans/{pl}'), 404)

    def test_09_activities_assignments_adherence_portal_guardian(self):
        pid = self.patient(birth_date=self.day(-365 * 8)); self.a.ok('consents', {'patient_id': pid, 'kind': 'portal', 'granted': True})
        act = self.a.ok('activities', {'title': 'Jogo de rimas fictício', 'purpose': 'Consciência fonológica', 'domain': 'linguagem_escrita', 'materials': 'Cartas', 'instructions': 'Instruções escritas pela profissional (fictício).', 'tags': 'rimas,casa'})['id']
        mat = self.a.ok('attachments', {'activity_id': act, 'title': 'Cartas em PDF', 'taken_on': self.day()}, files={'file': ('c.pdf', PDF, 'application/pdf')})['id']
        hidden_act = self.a.ok('activities', {'title': 'Não liberada', 'instructions': 'Interna (fictício).'})['id']
        a1 = self.a.ok('assignments', {'patient_id': pid, 'activity_id': act, 'frequency': '3x por semana', 'starts_on': self.day(-3), 'due_on': self.day(10), 'portal_visible': True, 'guidance': 'Faça com calma (fictício).'})['id']
        self.a.ok('assignments', {'patient_id': pid, 'activity_id': hidden_act, 'frequency': 'Diária', 'starts_on': self.day(-3)})
        self.assertEqual(self.a.err(f'patients/{pid}/portal/invite', {'email': 'crianca@example.test'}), (422, 'guardian_required'))
        g = self.guardian(pid, scope=['activities'])
        email = f'portal-{uuid.uuid4().hex[:5]}@example.test'
        inv = self.a.ok(f'patients/{pid}/portal/invite', {'email': email, 'holder': 'guardian', 'guardian_id': g['guardian_id']})
        self.assertTrue(inv['path'].startswith('speech/portal/#convite='))
        portal = Client(self.origin); portal.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        me = portal.ok('portal/me'); self.assertEqual((me['holder'], me['scope']), ('guardian', ['activities']))
        self.assertEqual(portal.code('portal/appointments'), 403); self.assertEqual(portal.code('portal/documents'), 403)  # fora do escopo
        items = portal.ok('portal/assignments')['items']; self.assertEqual([i['id'] for i in items], [a1])
        self.assertNotIn('Não liberada', json.dumps(items)); self.assertEqual(items[0]['files'][0]['id'], mat)
        self.assertEqual(portal.request(f'portal/files/{mat}')[0], 200)
        portal.ok(f'portal/assignments/{a1}/adherence', {'entry_on': self.day(-1), 'done': 'partial', 'note': 'Cansou no fim (fictício)'})
        self.assertEqual(portal.code(f'portal/assignments/{a1}/adherence', {'entry_on': self.day(1), 'done': 'full'}), 422)
        staff = self.a.ok('assignments', query={'patient_id': pid})['items']; adh = [s for s in staff if s['id'] == a1][0]['adherence']
        self.assertEqual((adh[0]['source'], adh[0]['done']), ('portal', 'partial'))
        self.assertEqual(portal.code('patients'), 401); self.assertEqual(portal.code('sessions', query={'patient_id': pid}), 401)
        link = [x for x in self.a.ok(f'patients/{pid}')['guardians'] if x['guardian_id'] == g['guardian_id']][0]
        self.a.ok(f'guardian-links/{link["id"]}/revoke', {'reason': 'Mudança de guarda (fictício)'})
        self.assertEqual(portal.code('portal/me'), 401)  # revogação imediata
        self.assertEqual(Client(self.origin).code('portal/login', {'email': email, 'password': PASSWORD}), 401)
        self.assertEqual(self.b.code(f'patients/{pid}/portal'), 404)

    def test_10_media_consent_minor_malicious_documents_release(self):
        pid = self.patient(birth_date=self.day(-365 * 5))
        self.assertEqual(self.a.err('attachments', {'patient_id': pid, 'category': 'audio', 'title': 'Fala', 'purpose': 'Registro de linha de base'}, files={'file': ('a.wav', wav(), 'audio/wav')}), (422, 'consent_required'))
        self.a.ok('consents', {'patient_id': pid, 'kind': 'recording', 'granted': True, 'notes': 'Autorizado pela mãe (fictício)'})
        self.assertEqual(self.a.err('attachments', {'patient_id': pid, 'category': 'audio', 'title': 'Fala', 'purpose': 'Linha de base'}, files={'file': ('a.wav', wav(), 'audio/wav')}), (422, 'guardian_required'))
        self.guardian(pid)
        att = self.a.ok('attachments', {'patient_id': pid, 'category': 'audio', 'title': 'Amostra de fala fictícia', 'purpose': 'Linha de base', 'origin': 'Gravado na sessão'}, files={'file': ('a.wav', wav(), 'audio/wav')})['id']
        code, (body, ctype) = self.a.request(f'attachments/{att}/file'); self.assertEqual((code, ctype.split(';')[0]), (200, 'audio/wav')); self.assertTrue(body.startswith(b'RIFF'))
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'audio', 'title': 'Falso', 'purpose': 'Teste'}, files={'file': ('x.mp3', b'<?php system(1); ?>' * 20, 'audio/mpeg')})[0], 422)
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'video', 'title': 'Errado', 'purpose': 'Teste'}, files={'file': ('a.wav', wav(), 'audio/wav')})[0], 422)
        evil = b'%PDF-1.4\n<</OpenAction<</S/JavaScript/JS(app.alert(1))>>>>\n' + b' ' * 120 + b'\n%%EOF\n'
        self.assertEqual(self.a.request('attachments', {'patient_id': pid, 'category': 'exam', 'title': 'Ruim', 'purpose': 'Teste'}, files={'file': ('x.pdf', evil, 'application/pdf')})[0], 422)
        self.assertEqual(self.b.code(f'attachments/{att}/file'), 404)
        pl, goals = self.plan(pid)
        self.a.ok('sessions', {'patient_id': pid, 'plan_id': pl, 'held_on': self.day(-1), 'measures': [{'goal_id': [g for g in goals if g['kind'] == 'specific'][0]['id'], 'value': '40'}], 'finalize': True})
        rep = self.a.ok('documents/report', {'patient_id': pid, 'from': self.day(-30), 'to': self.day()})['id']
        r = self.a.ok(f'documents/{rep}'); self.assertIn('linha de base 20', r['body']); self.assertIn('40', r['body'])
        self.assertEqual(self.a.code(f'documents/{rep}/release', {}), 422)
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 422)
        self.a.ok(f'documents/{rep}/review', {'confirm': True, 'version': r['version']})
        self.a.ok(f'documents/{rep}/release', {})
        self.assertEqual(self.a.request(f'documents/{rep}/pdf')[0], 200)
        code, (pdf, _) = self.a.request('record/export', {'patient_id': pid, 'recipient': 'Escola fictícia', 'purpose': 'Acompanhamento escolar autorizado (fictício)', 'sections': ['plans', 'sessions'], 'from': self.day(-30), 'to': self.day()})
        self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        self.assertEqual(self.a.code('record/export', {'patient_id': pid, 'recipient': '', 'purpose': 'x', 'sections': ['plans']}), 422)
        ex = self.a.ok('record/exports', query={'patient_id': pid})['items']; self.assertEqual(ex[0]['recipient'], 'Escola fictícia')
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
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal', 'duration': 'monthly', 'max_uses': 1, 'product': 'speech'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']; pid = self.patient(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired'); self.assertEqual(c.code(f'patients/{pid}'), 200)
        self.assertEqual(c.err('patients', {'name': 'Bloqueado'}), (402, 'subscription_readonly'))
        for t in ['financial', 'occupancy', 'no_shows', 'sessions', 'waitlist', 'returns', 'patients', 'receivables', 'packages']:
            self.assertIn('rows', self.a.ok(f'reports/{t}', query={'from': self.day(-60), 'to': self.day(30)}), t)
        code, (csv, ctype) = self.a.request('reports/sessions', query={'from': self.day(-60), 'to': self.day(), 'format': 'csv'}); self.assertIn('text/csv', ctype)
        self.assertEqual(self.member('reception').code('reports/financial'), 403)
        m = self.a.ok('dashboard')['metrics']; self.assertIn('package_sessions_left', m); self.assertIn('waitlist', m)
        self.assertEqual(self.a.err('auth/me', central=True), (403, 'product_not_enabled'))
        self.assertTrue(self.admin.ok('admin/accounts', query={'product': 'speech'}, central=True)['items'])
        before = self.admin.ok('admin/settings', central=True)
        self.admin.ok('admin/settings', {'version': before['version'], 'registration_enabled': before['registration_enabled'], 'monthly_cents': before['monthly_cents'], 'annual_cents': before['annual_cents'], 'enforce_access': before['enforce_access'], 'sp_monthly_cents': 12990, 'sp_grace_days': 6}, central=True)
        after = self.admin.ok('admin/settings', central=True); self.assertEqual((after['sp_monthly_cents'], after['sp_grace_days']), (12990, 6))
        self.assertEqual((after['dt_grace_days'], after['nu_monthly_cents']), (before['dt_grace_days'], before['nu_monthly_cents']))
        site = json.loads(urllib.request.urlopen(self.origin + '/api/site.php').read()); self.assertEqual(site['data']['plans']['speech']['monthly'], 12990)
        self.admin.ok(f'billing/admin/tokens/{tok["id"]}/revoke', {}, central=True) if 'id' in tok else None
        t = Client(self.origin); t.ok('auth/register', {'name': 'Terapeuta fictícia', 'workspace': 'Consultório', 'email': f't-{uuid.uuid4().hex[:4]}@example.test', 'password': PASSWORD}, central=True)
        self.assertEqual(t.code('billing/redeem', {'token': self.token}, central=True), 422)


if __name__ == '__main__':
    unittest.main(verbosity=2)

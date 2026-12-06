"""Vortexis Medical: API real PHP + MySQL em banco descartável. Somente dados fictícios.

Uso: python tests/medical/api_integration.py --php caminho/para/php
"""
import base64
import datetime as dt
import concurrent.futures
import hashlib
import hmac
import json
from pathlib import Path
import struct
import sys
import time
import unittest
import urllib.error
import urllib.request
import uuid

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
from api_base import Client, SuiteAPITest, PASSWORD, BRT  # noqa: E402


def totp(secret, step=None):
    key = base64.b32decode(secret + '=' * (-len(secret) % 8))
    step = int(time.time()) // 30 if step is None else step
    h = hmac.new(key, struct.pack('>Q', step), hashlib.sha1).digest(); o = h[19] & 15
    return str((struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000).zfill(6)


def enroll(c):
    """Cadastra o segundo fator e confirma a sessão. Guarda segredo e códigos de recuperação no cliente."""
    s = c.ok('account/mfa/setup', {}); c.mfa_secret = s['secret']
    c.recovery = c.ok('account/mfa/confirm', {'code': totp(s['secret'])})['recovery_codes']
    return c


class MedicalAPI(SuiteAPITest):
    PRODUCT = 'medical'
    API = 'medical.php'

    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        enroll(cls.a); enroll(cls.b)

    def member(self, role, professional=None, extra=None):
        c = super().member(role, professional, extra)
        if role in ('manager', 'doctor', 'auditor'):
            self.assertEqual(c.err('patients'), (428, 'mfa_required')); enroll(c)
        return c

    def doctor(self, crm=True, **extra):
        d = self.member('doctor', True, {'crm': '123456', 'crm_uf': 'SP', 'specialty': 'Clínica médica'} if crm else {})
        return d

    def patient(self, c=None, name=None, **extra):
        c = c or self.a
        return c.ok('patients', {'name': name or f'Paciente fictício {self.counter}-{uuid.uuid4().hex[:4]}', 'phone': '(11) 94444-0000', 'email': 'paciente@example.test', 'contact_preference': 'whatsapp', **extra})['id']

    def care(self, pid, doc):
        self.a.ok(f'patients/{pid}/care-team', {'professional_id': doc.me['id'], 'op': 'add'})

    def service(self, **extra):
        return self.a.ok('services', {'name': f'Consulta fictícia {uuid.uuid4().hex[:5]}', 'category': 'Consulta', 'duration_minutes': 30, 'price': '250,00', **extra})['id']

    def appt(self, pid, svc, start, pro, c=None, **extra):
        return (c or self.a).request('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': pro, 'start_local': start, **extra})

    def version(self, aid, c=None):
        return (c or self.a).ok(f'appointments/{aid}')['version']

    def setstatus(self, c, aid, status, **extra):
        return c.request(f'appointments/{aid}/status', {'status': status, 'version': self.version(aid), **extra})

    def visit(self, doc, pid, days=0, hour=None):
        """Agendamento do médico hoje (ou no dia informado) já iniciado, com consulta aberta."""
        svc = self.service(); hour = hour if hour is not None else 6 + self.counter % 3
        code, r = self.appt(pid, svc, self.local(days, hour, (self.counter * 7) % 50), doc.me['id']); self.assertEqual(code, 200, r)
        aid = r['data']['id']; enc = doc.ok('encounters', {'patient_id': pid, 'appointment_id': aid})['id']
        return aid, enc

    # ---------- testes ----------
    def test_01_subscription_mfa_and_owner_without_clinical(self):
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'pending')
        self.assertEqual(self.a.err('patients'), (402, 'subscription_required'))
        self.assertEqual(self.a.code('subscription/redeem', {'token': self.therapy_token}), 422)
        self.a.ok('subscription/redeem', {'token': self.token})
        self.assertEqual(self.a.ok('subscription')['access']['status'], 'courtesy')
        self.a.ok('settings', {'name': 'Clínica A de teste', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True})
        self.assertFalse([m for m in self.a.ok('team')['items'] if m['id'] == self.a_me['id']][0]['is_professional'])  # dona do ambiente não vira médica
        # MFA: sessão nova sem confirmação é bloqueada; código reutilizado é recusado; código de recuperação é de uso único.
        x = Client(self.origin); x.login('a@example.test'); x.ok('workspaces/select', {'tenant_id': self.tenant_a})
        self.assertEqual(x.err('patients'), (428, 'mfa_required'))
        self.assertEqual(x.err('account/mfa/verify', {'code': '000000'}), (422, 'mfa_invalid'))
        code = self.a.recovery.pop(); x.ok('account/mfa/verify', {'code': code}); self.assertEqual(x.code('patients'), 200)
        y = Client(self.origin); y.login('a@example.test'); y.ok('workspaces/select', {'tenant_id': self.tenant_a})
        self.assertEqual(y.err('account/mfa/verify', {'code': code}), (422, 'mfa_invalid'))
        self.assertNotIn(self.a.mfa_secret, json.dumps(self.sql('SELECT encrypted_secret FROM md_mfa')))

    def test_02_unauthenticated_csrf_isolation(self):
        anon = Client(self.origin)
        for r in ['me', 'patients', 'encounters', 'exams', 'documents', 'reception']: self.assertEqual(anon.code(r), 401, r)
        self.assertEqual(anon.code('portal/me'), 401)
        self.assertEqual(self.a.request('patients', {'name': 'Sem CSRF'}, headers={'X-CSRF-Token': 'x'})[0], 403)
        self.assertEqual(self.a.request('patients', {'name': 'Origem'}, headers={'Origin': 'https://ataque.example'})[0], 403)
        pid = self.patient(cpf='529.982.247-25')
        self.assertEqual(self.b.code(f'patients/{pid}'), 404)
        self.assertEqual(self.b.code('encounters', query={'patient_id': pid}), 404)
        self.assertEqual(self.a.ok('patients', query={'q': "' OR 'x'='x"})['total'], 0)

    def test_03_roles_reception_finance_owner_auditor(self):
        pid = self.patient(); doc = self.doctor(); self.care(pid, doc)
        aid, enc = self.visit(doc, pid)
        # Gestora sem flag de médica: sem acesso clínico mesmo sendo dona.
        for r in ['encounters', 'allergies', 'exams', 'record/timeline']: self.assertEqual(self.a.code(r, query={'patient_id': pid}), 403, r)
        self.assertEqual(self.a.code(f'encounters/{enc}'), 403)
        rec = self.member('reception')
        for r in ['encounters', 'allergies', 'medications', 'vitals', 'exams', 'documents', 'record/timeline']: self.assertEqual(rec.code(r, query={'patient_id': pid}), 403, r)
        self.assertEqual(rec.code(f'encounters/{enc}'), 403); self.assertEqual(rec.code('finance/summary'), 403)
        q = rec.ok('reception'); self.assertNotIn('chief_complaint', json.dumps(q)); self.assertNotIn('reason', json.dumps(q.get('queue', [])))
        # Recepção não consegue se dar permissão clínica, mesmo personalizada.
        self.a.ok(f'team/{rec.me["id"]}', {'permissions': ['clinical.read', 'clinical.write', 'patients.read']})
        self.assertEqual(rec.code('encounters', query={'patient_id': pid}), 403)
        fin = self.member('finance'); self.assertEqual(fin.code('finance/summary'), 200); self.assertEqual(fin.code('encounters', query={'patient_id': pid}), 403)
        aud = self.member('auditor'); self.assertEqual(aud.code('encounters', query={'patient_id': pid}), 403)
        self.assertEqual(aud.code('patients', {'name': 'Auditor não grava'}), 403)
        # Médico fora da equipe de cuidado não lê; entra na equipe e passa a ler; ao ser desativado perde acesso.
        other = self.doctor(); self.assertEqual(other.code(f'encounters/{enc}'), 403)
        self.care(pid, other); self.assertEqual(other.code(f'encounters/{enc}'), 200)
        self.assertEqual(other.code(f'encounters/{enc}', {'version': 1, 'content': {'chief_complaint': 'Outro autor'}}), 403)
        self.a.ok(f'team/{other.me["id"]}', {'status': 'inactive'}); self.assertIn(other.code(f'encounters/{enc}'), (401, 403))
        tm = {m['id']: m for m in self.a.ok('team')['items']}; self.assertFalse(tm[doc.me['id']]['crm_verified']); self.assertEqual(tm[doc.me['id']]['crm_uf'], 'SP')

    def test_04_agenda_reception_flow_completion_requires_encounter(self):
        pid = self.patient(); doc = self.doctor(); self.care(pid, doc); svc = self.service(); rec = self.member('reception')
        past = (dt.datetime.now(BRT) - dt.timedelta(minutes=45)).strftime('%Y-%m-%dT%H:%M')
        code, r = self.appt(pid, svc, past, doc.me['id'], c=rec, reason='Motivo sigiloso fictício'); self.assertEqual(code, 200, r)
        aid = r['data']['id']
        self.assertEqual(self.setstatus(rec, aid, 'confirmed')[0], 200)
        self.assertEqual(self.setstatus(rec, aid, 'waiting')[0], 200)
        self.assertEqual(self.setstatus(rec, aid, 'in_progress')[1]['error']['code'], 'forbidden')
        q = rec.ok('reception'); self.assertIn(aid, [x['id'] for x in q['queue']]); self.assertNotIn('sigiloso', json.dumps(q))
        enc = doc.ok('encounters', {'patient_id': pid, 'appointment_id': aid})['id']
        self.assertEqual(self.a.ok(f'appointments/{aid}')['status'], 'in_progress')
        r0 = self.setstatus(doc, aid, 'completed'); self.assertEqual(r0[1]['error']['code'], 'encounter_required', r0)
        v = doc.ok(f'encounters/{enc}')['version']
        self.assertEqual(doc.code(f'encounters/{enc}/finalize', {'version': v, 'content': {'chief_complaint': ''}}), 422)
        doc.ok(f'encounters/{enc}/finalize', {'version': v, 'content': {'chief_complaint': 'Cefaleia (fictício)', 'conduct': 'Orientações gerais (fictício)'}})
        self.assertEqual(self.setstatus(doc, aid, 'completed')[0], 200)
        # Chegada só no dia; agenda com conflito e intervalo entre consultas.
        r2 = self.appt(pid, svc, self.local(3, 10), doc.me['id'])[1]['data']['id']
        self.assertEqual(self.setstatus(rec, r2, 'waiting')[0], 422)
        self.assertEqual(self.appt(self.patient(), svc, self.local(3, 10, 15), doc.me['id'])[0], 409)

    def test_05_agenda_concurrency_holiday_waitlist(self):
        pid = self.patient(); doc = self.doctor(); svc = self.service()
        rec = self.member('reception'); clients = [rec]
        for _ in range(3):
            c = Client(self.origin); c.login(rec.email, PASSWORD + 'X'); c.ok('workspaces/select', {'tenant_id': self.tenant_a}); clients.append(c)
        start = self.local(15, 9)
        with concurrent.futures.ThreadPoolExecutor(4) as pool: codes = list(pool.map(lambda c: self.appt(pid, svc, start, doc.me['id'], c)[0], clients))
        self.assertEqual(sorted(codes), [200, 409, 409, 409])
        hol = self.a.ok('holidays', {'holiday_on': self.day(16), 'name': 'Feriado fictício'})
        self.assertEqual(self.a.err('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': svc, 'professional_id': doc.me['id'], 'start_local': self.local(16, 9)}), (409, 'holiday'))
        self.a.ok(f'holidays/{hol["id"]}/delete', {})
        w = self.a.ok('waitlist', {'patient_id': pid, 'service_id': svc, 'priority': 'high', 'preference': 'Manhãs'})['id']
        a2 = self.appt(pid, svc, self.local(17, 9), doc.me['id'])[1]['data']['id']
        self.a.ok(f'waitlist/{w}/schedule', {'appointment_id': a2})
        rec2 = self.appt(pid, svc, self.local(20, 8), doc.me['id'], recurrence={'weekdays': [1, 3], 'count': 4}); self.assertEqual((rec2[0], len(rec2[1]['data']['ids'])), (200, 4))
        self.assertEqual(self.appt(pid, svc, self.local(18, 10), doc.me['id'], is_return=True)[0], 200)

    def test_06_encounter_draft_final_addendum_versions_codes(self):
        pid = self.patient(); doc = self.doctor(); self.care(pid, doc); aid, enc = self.visit(doc, pid)
        cat = self.a.ok('catalogs', {'name': 'Catálogo fictício', 'version': '2026.1', 'license_confirmed': True, 'license_note': 'Licença fictícia de teste interno', 'content': 'X01;Condição fictícia um\nX02;Condição fictícia dois'})['id']
        self.assertEqual(self.a.code('catalogs', {'name': 'Sem licença', 'version': '1', 'content': 'Z1;a'}), 422)
        self.assertEqual(doc.ok('codes', query={'q': 'X0', 'catalog_id': cat})['items'][0]['code'][:2], 'X0')
        v = doc.ok(f'encounters/{enc}')['version']
        bad = {'version': v, 'content': {'chief_complaint': 'Tosse', 'hypotheses': [{'code': 'Q99', 'catalog_id': cat}]}}
        self.assertEqual(doc.code(f'encounters/{enc}', bad), 422)  # código fora do catálogo: sem inferência
        doc.ok(f'encounters/{enc}', {'version': v, 'content': {'chief_complaint': 'Tosse há 3 dias (fictício)', 'assessment': 'Quadro fictício', 'hypotheses': [{'code': 'X01', 'catalog_id': cat}]}})
        self.assertEqual(doc.code(f'encounters/{enc}', {'version': v + 5, 'content': {'chief_complaint': 'x'}}), 409)
        fin = doc.ok(f'encounters/{enc}/finalize', {'version': v}); self.assertEqual(len(fin['content_hash']), 64)
        self.assertEqual(doc.code(f'encounters/{enc}', {'version': v, 'content': {'chief_complaint': 'Alterado'}}), 422)
        doc.ok(f'encounters/{enc}/addendum', {'text': 'Adendo fictício: paciente informou febre.', 'reason': 'Informação complementar'})
        e = doc.ok(f'encounters/{enc}'); self.assertEqual(e['content']['chief_complaint'], 'Tosse há 3 dias (fictício)')
        self.assertEqual(len(e['addenda']), 1); self.assertTrue(e['versions']); self.assertEqual(e['content']['hypotheses'][0]['code'], 'X01')
        self.assertNotIn('Tosse', json.dumps(self.sql('SELECT encrypted_payload FROM md_encounters')))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='md.encounter.viewed'"))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='md.encounter.finalized'"))

    def test_07_allergies_medications_vitals_units(self):
        pid = self.patient(); doc = self.doctor(); self.care(pid, doc); aid, enc = self.visit(doc, pid)
        al = doc.ok('allergies', {'patient_id': pid, 'substance': 'Dipirona (fictício)', 'reaction': 'Urticária', 'severity': 'moderada'})['id']
        self.assertIn('Dipirona', json.dumps(doc.ok(f'encounters/{enc}')['alerts']))
        self.assertEqual(doc.code('medications', {'patient_id': pid, 'name': 'Medicamento fictício', 'dose': '500'}), 422)  # dose sem unidade
        doc.ok('medications', {'patient_id': pid, 'name': 'Medicamento fictício', 'dose': '500', 'unit': 'mg', 'frequency': '8/8h'})
        self.assertEqual(doc.code('vitals', {'patient_id': pid, 'encounter_id': enc, 'values': {'systolic': '120'}}), 422)  # PA exige sistólica e diastólica
        self.assertEqual(doc.code('vitals', {'patient_id': pid, 'encounter_id': enc, 'values': {'heart_rate': '900'}}), 422)
        vid = doc.ok('vitals', {'patient_id': pid, 'encounter_id': enc, 'values': {'systolic': '120', 'diastolic': '80', 'heart_rate': '72', 'weight': '70,5'}})['id']
        vs = doc.ok('vitals', query={'patient_id': pid}); self.assertEqual(vs['definitions']['systolic']['unit'], 'mmHg'); self.assertEqual(vs['items'][0]['values']['heart_rate'], '72')
        doc.ok(f'vitals/{vid}/error', {'reason': 'Digitado no paciente errado'})
        doc.ok(f'allergies/{al}/inactivate', {'reason': 'Teste de alergia negativo (fictício)'})
        self.assertEqual(doc.ok('allergies', query={'patient_id': pid})['items'][0]['status'], 'inactive')
        self.assertNotIn('Dipirona', json.dumps(self.sql('SELECT encrypted_payload FROM md_allergies')))

    def test_08_exams_result_vs_interpretation(self):
        pid = self.patient(); doc = self.doctor(); self.care(pid, doc); aid, enc = self.visit(doc, pid)
        o = doc.ok('exams/orders', {'patient_id': pid, 'encounter_id': enc, 'description': 'Hemograma completo (fictício)'})['id']
        doc.ok(f'exams/orders/{o}/collected', {})
        self.assertEqual(doc.code('exams/results', {'patient_id': pid, 'order_id': o, 'lab': 'Lab Fictício', 'items': [{'analyte': 'Hemoglobina', 'value': '13,5'}]}), 422)  # numérico sem unidade
        rid = doc.ok('exams/results', {'patient_id': pid, 'order_id': o, 'lab': 'Lab Fictício', 'items': [{'analyte': 'Hemoglobina', 'value': '13,5', 'unit': 'g/dL', 'reference': '12-16'}], 'finalize': True})['id']
        doc.ok(f'exams/results/{rid}/interpretation', {'text': 'Interpretação médica fictícia 1'})
        doc.ok(f'exams/results/{rid}/interpretation', {'text': 'Interpretação médica fictícia 2'})
        self.assertEqual(doc.code(f'exams/results/{rid}', {'lab': 'Outro', 'items': []}), 422)
        doc.ok(f'exams/results/{rid}/addendum', {'text': 'Laboratório corrigiu a referência (fictício).', 'reason': 'Correção do laudo'})
        ex = doc.ok('exams', query={'patient_id': pid}); s = json.dumps(ex, ensure_ascii=False)
        self.assertIn('Interpretação médica fictícia 2', s); self.assertIn('g/dL', s)
        self.assertEqual(self.sql(f'SELECT status FROM md_exam_orders WHERE id={o}')[0]['status'], 'resulted')
        self.assertEqual(self.sql(f"SELECT COUNT(*) n FROM md_revisions WHERE entity='exam_result' AND entity_id={rid} AND version>=1000000")[0]['n'], 1)
        self.assertNotIn('fictícia 2', json.dumps(self.sql('SELECT encrypted_interpretation FROM md_exam_results')))

    def test_09_documents_draft_finalize_verify_prescription(self):
        pid = self.patient(); nocrm = self.doctor(crm=False); self.care(pid, nocrm)
        d0 = nocrm.ok('documents', {'patient_id': pid, 'kind': 'certificate', 'title': 'Atestado', 'body': 'Atesto para fins fictícios.'})['id']
        self.assertEqual(nocrm.err(f'documents/{d0}/finalize', {'version': 1, 'confirm': True}), (422, 'professional_id_required'))
        doc = self.doctor(); self.care(pid, doc)
        d1 = doc.ok('documents', {'patient_id': pid, 'kind': 'certificate', 'title': 'Atestado', 'body': 'Atesto comparecimento fictício.'})['id']
        self.assertEqual(self.sql(f'SELECT status FROM md_documents WHERE id={d1}')[0]['status'], 'draft')
        self.assertEqual(doc.code(f'documents/{d1}/release', {}), 422)  # rascunho não vai ao portal
        self.assertEqual(doc.code(f'documents/{d1}/finalize', {'version': 1}), 422)  # sem confirmação de revisão
        doc.ok(f'documents/{d1}/finalize', {'version': 1, 'confirm': True})
        h = self.sql(f'SELECT content_hash FROM md_documents WHERE id={d1}')[0]['content_hash']
        self.assertTrue(doc.ok('documents/verify', query={'code': h[:16]})['valid'])
        self.assertFalse(doc.ok('documents/verify', query={'code': '0' * 16})['valid'])
        code, (pdf, ctype) = doc.request(f'documents/{d1}/pdf'); self.assertEqual(code, 200); self.assertTrue(pdf.startswith(b'%PDF'))
        self.assertEqual(doc.code(f'documents/{d1}', {'version': 1, 'body': 'mudado'}), 422)
        p1 = doc.ok('documents', {'patient_id': pid, 'kind': 'prescription', 'title': 'Prescrição', 'body': 'Item fictício de uso contínuo.'})['id']
        self.assertEqual(doc.code(f'documents/{p1}/finalize', {'version': 1, 'confirm': True}), 422)  # precisa declarar que não há controlado
        doc.ok(f'documents/{p1}/finalize', {'version': 1, 'confirm': True, 'no_controlled': True})
        doc.ok(f'documents/{d1}/void', {'reason': 'Emitido com data errada'})
        self.assertEqual(doc.code(f'documents/{d1}/release', {}), 422)

    def test_10_portal_returns_documents(self):
        em = f'pac-{uuid.uuid4().hex[:5]}@example.test'; pid = self.patient(email=em); doc = self.doctor(); self.care(pid, doc)
        self.a.ok('consents', {'patient_id': pid, 'kind': 'portal', 'granted': True})
        inv = self.a.ok(f'patients/{pid}/portal/invite', {'email': em})
        p = Client(self.origin)
        p.ok('portal/activate', {'token': inv['token'], 'password': PASSWORD})
        d1 = doc.ok('documents', {'patient_id': pid, 'kind': 'attendance', 'title': 'Declaração', 'body': 'Declaração fictícia.'})['id']
        doc.ok(f'documents/{d1}/finalize', {'version': 1, 'confirm': True})
        self.assertEqual(p.ok('portal/documents')['items'], [])          # sem liberação explícita
        doc.ok(f'documents/{d1}/release', {}); self.assertEqual(len(p.ok('portal/documents')['items']), 1)
        code, (pdf, _) = p.request(f'portal/documents/{d1}/pdf'); self.assertEqual(code, 200)
        r = p.ok('portal/returns', {'preference': 'Prefiro manhãs (fictício)'})['id']
        self.assertEqual(p.code('portal/returns', {'preference': 'De novo'}), 409)
        self.assertIn(r, [x['id'] for x in self.a.ok('portal-returns')['items']])
        svc = self.service(); aid = self.appt(pid, svc, self.local(9, 11), doc.me['id'], is_return=True)[1]['data']['id']
        self.a.ok(f'portal-returns/{r}/schedule', {'appointment_id': aid})
        self.assertEqual(p.code('encounters', query={'patient_id': pid}), 401)

    def test_11_patients_duplicates_merge(self):
        a = self.patient(name='Maria Duplicada Fictícia', cpf='111.444.777-35', birth_date='1990-01-01')
        dup = self.a.ok('patients/duplicates', {'name': 'Maria Duplicada Fictícia', 'cpf': '111.444.777-35'})['items']; self.assertIn(a, [x['id'] for x in dup])
        b = self.patient(name='Maria D. Fictícia', birth_date='1990-01-01')
        doc = self.doctor(); self.care(b, doc); aid, enc = self.visit(doc, b)
        rec = self.member('reception'); self.assertEqual(rec.code(f'patients/{b}/merge', {'target_id': a, 'reason': 'Cadastro duplicado'}), 403)
        self.a.ok(f'patients/{b}/merge', {'target_id': a, 'reason': 'Cadastro duplicado confirmado'})
        self.assertEqual(self.sql(f'SELECT patient_id FROM md_encounters WHERE id={enc}')[0]['patient_id'], a)
        self.assertNotIn(b, [x['id'] for x in self.a.ok('patients')['items']])
        self.assertTrue(self.sql(f'SELECT 1 FROM md_patient_merges WHERE source_id={b} AND target_id={a}'))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='md.patient.merged'"))
        self.assertEqual(self.a.code(f'patients/{b}', {'name': 'Edita fundido', 'version': 2}), 422)
        self.assertEqual(doc.code(f'encounters/{enc}'), 200)  # equipe de cuidado copiada

    def test_12_finance_guides_insurers(self):
        fin = self.member('finance'); ins = self.a.ok('insurers', {'name': f'Convênio Fictício {uuid.uuid4().hex[:4]}', 'payment_days': 30})['id']
        pid = self.patient(insurer_id=ins, insurer_card='0000-FICT'); doc = self.doctor(); svc = self.service()
        aid = self.appt(pid, svc, self.local(4, 15), doc.me['id'])[1]['data']['id']
        g = fin.ok('guides', {'patient_id': pid, 'insurer_id': ins, 'appointment_id': aid, 'number': 'G-001'})['id']
        self.assertEqual(fin.code('guides', {'patient_id': pid, 'insurer_id': ins, 'appointment_id': aid}), 409)
        gl = fin.ok('guides'); self.assertIn('não transmite', gl['note'])
        v = [x for x in gl['items'] if x['id'] == g][0]['version']
        fin.ok(f'guides/{g}', {'version': v, 'status': 'sent'})
        self.assertEqual(fin.code(f'guides/{g}', {'version': v + 1, 'status': 'denied'}), 422)
        fin.ok(f'guides/{g}', {'version': v + 1, 'status': 'partial', 'paid_amount': '100,00'})
        fin.ok(f'guides/{g}', {'version': v + 2, 'status': 'paid', 'paid_amount': '250,00'})
        self.assertEqual(self.sql(f"SELECT SUM(amount) s FROM md_payments WHERE method='convenio' AND idempotency_key LIKE 'guide:{g}:%'")[0]['s'], '250.00')
        rep = fin.ok('reports/guides', query={'from': self.day(-1), 'to': self.day(1)}); self.assertTrue(rep['rows'])
        fsum = fin.ok('reports/financial', query={'from': self.day(-30), 'to': self.day(30)}); self.assertIn('Receita prevista (agenda sem cobrança)', fsum['summary'])
        # Pagamento parcial, estorno e duplicidade por chave.
        r = fin.ok('finance/receivables', {'patient_id': pid, 'description': 'Consulta particular', 'amount': '300,00'})
        rid = r['ids'][0] if 'ids' in r else r['id']; key = str(uuid.uuid4())
        p1 = fin.ok('finance/payments', {'receivable_id': rid, 'amount': '100,00', 'method': 'pix', 'idempotency_key': key})
        self.assertTrue(fin.ok('finance/payments', {'receivable_id': rid, 'amount': '100,00', 'method': 'pix', 'idempotency_key': key})['duplicate'])
        fin.ok(f'finance/payments/{p1["id"]}/reverse', {'reason': 'Estorno fictício'})

    def test_13_webhook_hmac_idempotent_out_of_order(self):
        secret = self.a.ok('settings/webhook-secret', {})['secret']
        self.assertNotIn(secret, json.dumps(self.sql('SELECT settings_json FROM md_settings')))
        st = self.a.ok('settings')['settings']; self.assertNotIn('webhook_secret', st); self.assertTrue(st['webhook_configured'])
        pid = self.patient(); r = self.a.ok('finance/receivables', {'patient_id': pid, 'description': 'Cobrança gateway', 'amount': '150,00'})
        rid = r['ids'][0] if 'ids' in r else r['id']
        url = f'{self.origin}/api/medical-webhook.php?tenant={self.tenant_a}'

        def send(ev, sig_secret=secret, ts=None):
            raw = json.dumps(ev).encode(); ts = ts or int(time.time())
            sig = hmac.new(sig_secret.encode(), f'{ts}.'.encode() + raw, hashlib.sha256).hexdigest()
            req = urllib.request.Request(url, data=raw, headers={'Content-Type': 'application/json', 'X-Vortexis-Signature': f't={ts},v1={sig}'})
            try: resp = urllib.request.urlopen(req, timeout=30)
            except urllib.error.HTTPError as e: resp = e
            with resp: return resp.status, json.loads(resp.read() or b'{}')
        ok = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.confirmed', 'occurred_at': '2026-01-10T12:00:00Z', 'data': {'receivable_id': rid, 'amount': '150.00'}}
        refund = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.refunded', 'occurred_at': '2026-01-11T12:00:00Z', 'data': {'payment_event_id': ok['id']}}
        self.assertEqual(send(ok, 'segredo-errado')[0], 401)
        self.assertEqual(send(ok, ts=int(time.time()) - 900)[0], 401)
        self.assertEqual(send(refund)[0], 409)
        c, res = send(ok); self.assertEqual((c, res['status']), (200, 'processed'))
        c, res = send(ok); self.assertEqual((c, res.get('duplicate')), (200, True))
        self.assertEqual(send(dict(ok, data=dict(ok['data'], amount='1.00')))[0], 409)
        self.assertEqual(self.sql(f"SELECT COUNT(*) n FROM md_payments WHERE receivable_id={rid} AND reversed_at IS NULL")[0]['n'], 1)
        c, res = send(refund); self.assertEqual(res['status'], 'processed')
        self.assertEqual(self.sql(f"SELECT COUNT(*) n FROM md_payments WHERE receivable_id={rid} AND reversed_at IS NULL")[0]['n'], 0)
        big = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.confirmed', 'occurred_at': '2026-01-12T12:00:00Z', 'data': {'receivable_id': rid, 'amount': '999.00'}}
        self.assertEqual(send(big)[1]['status'], 'rejected')
        other = {'id': 'evt_' + uuid.uuid4().hex, 'provider': 'gatewayteste', 'type': 'payment.confirmed', 'occurred_at': '2026-01-12T12:00:00Z', 'data': {'receivable_id': rid, 'amount': '1.00'}}
        req = urllib.request.Request(f'{self.origin}/api/medical-webhook.php?tenant=999999', data=json.dumps(other).encode(), headers={'X-Vortexis-Signature': 't=1,v1=x'})
        try: urllib.request.urlopen(req, timeout=30); self.fail('esperava erro')
        except urllib.error.HTTPError as e: self.assertEqual(e.code, 404)

    def test_14_dashboard_alerts_reports(self):
        doc = self.doctor(); pid = self.patient(); self.care(pid, doc); self.visit(doc, pid)
        d = self.a.ok('dashboard', query={'professional_id': doc.me['id']}); self.assertNotIn('encounter_drafts', d['metrics'])
        dd = doc.ok('dashboard'); self.assertIn('encounter_drafts', dd['metrics'])
        for t in ['financial', 'occupancy', 'no_shows', 'sessions', 'returns', 'patients', 'receivables', 'packages', 'guides', 'commissions', 'expenses']:
            self.assertIn('rows', self.a.ok(f'reports/{t}', query={'from': self.day(-60), 'to': self.day(30)}), t)
        code, (csv, ctype) = self.a.request('reports/sessions', query={'from': self.day(-60), 'to': self.day(), 'format': 'csv'}); self.assertIn('text/csv', ctype)
        self.assertEqual(self.member('reception').code('reports/financial'), 403)
        self.assertIn('items', self.a.ok('alerts'))

    def test_15_subscription_expired_readonly_revoked_token(self):
        c = Client(self.origin); c.ok('account/register', {'name': 'Gestora C fictícia', 'email': f'c-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica C', 'password': PASSWORD}); enroll(c)
        tok = self.admin.ok('billing/admin/tokens', {'label': 'Mensal', 'duration': 'monthly', 'max_uses': 1, 'product': 'medical'}, central=True)
        c.ok('subscription/redeem', {'token': tok['token']}); tid = c.ok('me')['tenant']['id']; pid = self.patient(c)
        self.sql(f"UPDATE billing_redemptions SET starts_at='2026-01-01 00:00:00', ends_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE tenant_id={tid}")
        self.assertEqual(c.ok('subscription')['access']['status'], 'expired'); self.assertEqual(c.code(f'patients/{pid}'), 200)
        self.assertEqual(c.request('patients', {'name': 'Bloqueado'})[1]['error']['code'], 'subscription_readonly')
        t2 = self.admin.ok('billing/admin/tokens', {'label': 'Revogado', 'duration': 'monthly', 'max_uses': 1, 'product': 'medical'}, central=True)
        tid2 = t2.get('id') or self.sql(f"SELECT id FROM billing_tokens ORDER BY id DESC LIMIT 1")[0]['id']
        self.admin.ok(f'billing/admin/tokens/{tid2}/revoke', {}, central=True)
        d = Client(self.origin); d.ok('account/register', {'name': 'Gestora D fictícia', 'email': f'd-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Clínica D', 'password': PASSWORD})
        self.assertIn(d.code('subscription/redeem', {'token': t2['token']}), (410, 422))
        self.assertEqual(d.ok('subscription')['access']['status'], 'pending')

    def test_16_invite_expiry_mfa_reset(self):
        doc = self.doctor()
        x = Client(self.origin); x.ok('account/register', {'name': 'Médica X fictícia', 'email': f'x-{uuid.uuid4().hex[:5]}@example.test', 'workspace': 'Consultório X', 'password': PASSWORD})
        email = x.ok('me')['email']
        self.a.ok('team', {'email': email, 'role': 'doctor', 'crm': '654321', 'crm_uf': 'RJ', 'valid_hours': 1})
        self.sql(f"UPDATE md_memberships SET invited_until='2000-01-01 00:00:00' WHERE tenant_id={self.tenant_a} AND user_id=(SELECT id FROM users WHERE email='{email}')")
        self.assertEqual(x.err(f'workspaces/{self.tenant_a}/accept', {})[1], 'invite_expired')
        self.assertEqual(self.a.err(f'team/{self.a_me["id"]}/mfa-reset', {})[0], 422)
        self.a.ok(f'team/{doc.me["id"]}/mfa-reset', {})
        self.assertFalse(self.sql(f'SELECT 1 FROM md_mfa WHERE user_id={doc.me["id"]}'))
        self.assertTrue(self.sql("SELECT 1 FROM audit_logs WHERE action='md.mfa.reset'"))


if __name__ == '__main__':
    unittest.main(verbosity=2)

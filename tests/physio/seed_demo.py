"""Popula um ambiente LOCAL de demonstração do Vortexis Physio com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/physio/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
"""
import argparse
import datetime as dt
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
parser = argparse.ArgumentParser()
parser.add_argument('--origin', default='http://127.0.0.1:4173')
parser.add_argument('--admin-email', required=True)
parser.add_argument('--admin-password', required=True)
parser.add_argument('--email', default='demo.fisio@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_integration import Client  # noqa: E402

TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Physio local', 'duration': 'annual', 'max_uses': 1, 'product': 'physio'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Gestora Demonstração', 'email': opts.email, 'workspace': 'Clínica de Fisioterapia Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me')
prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'capacity': 3, 'professional_registration': 'CREFITO-3/000000-F (fictício)'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('team', {'email': f'{prefix}.fisio@example.test', 'name': 'Fisioterapeuta Demonstração', 'password': opts.password, 'role': 'professional', 'is_professional': True, 'professional_registration': 'CREFITO-3/111111-F (fictício)'})
unit = c.ok('units', {'name': 'Unidade Centro'})['id']
gym = c.ok('resources', {'kind': 'room', 'name': 'Ginásio', 'unit_id': unit, 'capacity': 4})['id']
c.ok('resources', {'kind': 'room', 'name': 'Sala de avaliação', 'unit_id': unit, 'capacity': 1})
us = c.ok('resources', {'kind': 'equipment', 'name': 'Ultrassom terapêutico', 'unit_id': unit, 'capacity': 1, 'next_maintenance_on': day(5)})['id']
ins = c.ok('insurance/insurers', {'name': 'Convênio Fictício Saúde', 'ans_code': '000000'})['id']
aval = c.ok('modalities', {'name': 'Avaliação fisioterapêutica', 'category': 'Avaliação', 'duration_minutes': 60, 'price': '180,00'})['id']
orto = c.ok('modalities', {'name': 'Fisioterapia ortopédica', 'category': 'Ortopedia', 'duration_minutes': 50, 'price': '120,00', 'requires_room': True})['id']
c.ok('modalities', {'name': 'Eletroterapia', 'category': 'Recursos', 'duration_minutes': 30, 'price': '90,00', 'equipment_id': us})
c.ok('hours', {'professional_id': me['id'], 'slots': [{'weekday': w, 'start': '07:00', 'end': '19:00'} for w in range(1, 6)]})
tpl = c.ok('assessments/templates', {'name': 'Avaliação ortopédica', 'specialty': 'ortopedica', 'fields': [{'key': 'mecanismo', 'label': 'Mecanismo de lesão', 'type': 'text'}],
    'measures': [{'key': 'dor', 'label': 'Dor (EVA)', 'type': 'pain', 'instrument': 'EVA'}, {'key': 'flex_joelho', 'label': 'Flexão de joelho', 'type': 'rom', 'instrument': 'Goniômetro', 'sided': True}, {'key': 'forca_quad', 'label': 'Força de quadríceps', 'type': 'strength', 'instrument': 'Oxford', 'sided': True}]})['id']
c.ok('documents/templates', {'name': 'Declaração de comparecimento', 'kind': 'declaration', 'body': 'Declaro que {{paciente.nome}} compareceu a atendimento fisioterapêutico em {{ambiente.nome}} em {{data}}.\n\n{{profissional.nome}} · {{profissional.registro}}', 'requires_acceptance': False})
ex = [c.ok('exercises', {'name': n, 'category': cat, 'region': r, 'instructions': i})['id'] for n, cat, r, i in [
    ('Ponte de glúteo', 'Fortalecimento', 'Quadril', 'Deitado, eleve o quadril e mantenha 3 segundos.'),
    ('Extensão de joelho sentado', 'Fortalecimento', 'Joelho', 'Estenda o joelho devagar e retorne.'),
    ('Alongamento de isquiotibiais', 'Alongamento', 'Coxa', 'Mantenha 30 segundos sem dor.')]]
names = ['Ana Fictícia Souza', 'Bruno Fictício Lima', 'Carla Fictícia Rocha', 'Diego Fictício Alves', 'Elisa Fictícia Prado']
pats = [c.ok('patients', {'name': n, 'phone': f'(11) 9{i}000-000{i}', 'email': f'p{i}@example.test', 'contact_preference': 'whatsapp', 'referral': 'Indicação fictícia', 'insurer_id': ins if i == 2 else None}) ['id'] for i, n in enumerate(names)]
p = pats[0]
a1 = c.ok('assessments', {'patient_id': p, 'template_id': tpl, 'kind': 'initial', 'assessed_on': day(-21), 'finalize': True, 'content': {'chief_complaint': 'Dor no joelho direito ao subir escadas (fictício).', 'physio_diagnosis': 'Registro fictício do profissional.', 'patient_goals': 'Voltar a correr.'}, 'answers': {'mecanismo': 'Entorse em corrida'},
    'measurements': [{'key': 'dor', 'value': '7'}, {'key': 'flex_joelho', 'value': '95', 'side': 'direito'}, {'key': 'forca_quad', 'value': '3', 'side': 'direito'}]})['id']
plan = c.ok('plans', {'patient_id': p, 'assessment_id': a1, 'title': 'Reabilitação de joelho', 'planned_sessions': 12, 'reassessment_on': day(3),
    'content': {'objectives': [{'text': 'Reduzir dor ao subir escadas', 'indicator': 'EVA', 'target': '≤ 2'}, {'text': 'Recuperar flexão do joelho', 'indicator': 'Goniometria', 'target': '130°'}], 'frequency': '2x por semana', 'estimated_duration': '6 semanas', 'interventions': 'Cinesioterapia e fortalecimento progressivo (fictício).'}})['id']
pv = c.ok(f'plans/{plan}'); c.ok(f'plans/{plan}/status', {'status': 'active', 'version': pv['version']})
pk = c.ok('packages', {'patient_id': p, 'modality_id': orto, 'name': 'Pacote 10 sessões', 'sessions': 10, 'price': '1000,00', 'validity_days': 90, 'consume_on_no_show': True, 'create_receivable': True, 'installments': 2, 'first_due': day(-10)})['id']
for i, d in enumerate([-14, -10, -7, -3]):
    aid = c.ok('appointments', {'kind': 'appointment', 'patient_id': p, 'modality_id': orto, 'professional_id': me['id'], 'room_id': gym, 'start_local': local(d, 8), 'plan_id': plan, 'patient_package_id': pk})['id']
    v = c.ok(f'appointments/{aid}')['version']; c.ok(f'appointments/{aid}/status', {'status': 'completed', 'version': v})
    c.ok('sessions', {'patient_id': p, 'appointment_id': aid, 'finalize': True, 'content': {'techniques': 'Fortalecimento e mobilização (fictício).', 'pain_before': 6 - i, 'pain_after': 4 - min(i, 3), 'exercises': [{'exercise_id': ex[1], 'sets': '3', 'reps': '12'}]}})
c.ok('assessments', {'patient_id': p, 'template_id': tpl, 'kind': 'reassessment', 'plan_id': plan, 'assessed_on': day(-1), 'finalize': True, 'measurements': [{'key': 'dor', 'value': '3'}, {'key': 'flex_joelho', 'value': '118', 'side': 'direito'}, {'key': 'forca_quad', 'value': '4', 'side': 'direito'}]})
prog = c.ok('programs', {'patient_id': p, 'plan_id': plan, 'title': 'Exercícios em casa', 'items': [{'exercise_id': ex[0], 'sets': '3', 'reps': '12', 'frequency': 'diário'}, {'exercise_id': ex[2], 'sets': '2', 'reps': '30 s', 'frequency': 'diário'}]})['id']
c.ok(f'programs/{prog}/approve', {'version': 1}); c.ok(f'programs/{prog}/adherence', {'level': 'partial', 'note': 'Fez 4 de 7 dias (fictício).'})
nxt = next(n for n in range(1, 8) if dt.date.fromisoformat(day(n)).isoweekday() == 1)  # próxima segunda-feira
c.ok('appointments', {'kind': 'appointment', 'patient_id': p, 'modality_id': orto, 'professional_id': me['id'], 'room_id': gym, 'start_local': local(nxt, 8), 'plan_id': plan, 'patient_package_id': pk, 'recurrence': {'weekdays': [1, 3], 'count': 6}})
au = c.ok('insurance/authorizations', {'patient_id': pats[2], 'insurer_id': ins, 'authorization_number': 'AUT-0001', 'authorized_sessions': 10, 'valid_from': day(-5), 'valid_until': day(8), 'session_value': '45,00'})['id']
for i, pid in enumerate(pats[1:]):
    c.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'modality_id': aval if i % 2 else orto, 'professional_id': me['id'], 'room_id': gym, 'start_local': local(0, 9 + i), 'authorization_id': au if pid == pats[2] else None})
c.ok('finance/expenses', {'category': 'Aluguel', 'description': 'Aluguel fictício', 'amount': '3500,00', 'due_date': day(-2), 'competence_date': day(-2)})
print('Ambiente Physio de demonstração pronto:', opts.email, '/', opts.password)

"""Popula um ambiente LOCAL de demonstração do Vortexis Medical com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/medical/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ... [--secret-file caminho]

A conta de demonstração usa segundo fator (TOTP). A chave fictícia é gravada no arquivo indicado em --secret-file
(fora do repositório) para que testes de interface locais gerem o código; nunca use isso fora do ambiente local.
"""
import argparse
import datetime as dt
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
sys.path.insert(0, str(Path(__file__).resolve().parent))
parser = argparse.ArgumentParser()
parser.add_argument('--origin', default='http://127.0.0.1:4173')
parser.add_argument('--admin-email', required=True)
parser.add_argument('--admin-password', required=True)
parser.add_argument('--email', default='demo.medical@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
parser.add_argument('--secret-file', default='')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_base import Client  # noqa: E402
from api_integration import totp  # noqa: E402

Client.api = 'medical.php'
TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Medical local', 'duration': 'annual', 'max_uses': 1, 'product': 'medical'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Médica Demonstração', 'email': opts.email, 'workspace': 'Clínica Médica Fictícia', 'password': opts.password})
s = c.ok('account/mfa/setup', {}); c.ok('account/mfa/confirm', {'code': totp(s['secret'])})
if opts.secret_file: Path(opts.secret_file).write_text(s['secret'])
c.ok('subscription/redeem', {'token': token})
me = c.ok('me'); prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'crm': '123456', 'crm_uf': 'SP', 'specialty': 'Clínica médica (fictício)'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('team', {'email': f'{prefix}.medico@example.test', 'name': 'Dr. Paulo Fictício', 'password': opts.password, 'role': 'doctor', 'crm': '654321', 'crm_uf': 'SP', 'specialty': 'Cardiologia (fictício)'})
c.ok('settings', {'name': 'Clínica Médica Fictícia', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True, 'default_interval_minutes': 5})
c.ok('resources', {'kind': 'room', 'name': 'Consultório 1', 'capacity': 1, 'location': 'Térreo'})
c.ok('resources', {'kind': 'room', 'name': 'Consultório 2', 'capacity': 1, 'location': '1º andar'})
c.ok('resources', {'kind': 'equipment', 'name': 'Eletrocardiógrafo (fictício)', 'capacity': 1, 'location': 'Consultório 2', 'hygiene_rule': 'Higienizar eletrodos após cada uso'})
ins = c.ok('insurers', {'name': 'Convênio Fictício Saúde', 'payment_days': 30})['id']
svc = c.ok('services', {'name': 'Consulta clínica', 'category': 'Consulta', 'duration_minutes': 30, 'price': '300,00'})['id']
ret = c.ok('services', {'name': 'Retorno', 'category': 'Retorno', 'duration_minutes': 20, 'price': '0,00'})['id']
c.ok('catalogs', {'name': 'Catálogo fictício de demonstração', 'version': '2026.1', 'license_confirmed': True, 'license_note': 'Códigos inventados para demonstração local',
                  'content': 'D01;Condição fictícia de demonstração A\nD02;Condição fictícia de demonstração B\nD03;Condição fictícia de demonstração C'})
ana = c.ok('patients', {'name': 'Ana Clara Fictícia', 'social_name': '', 'birth_date': '1988-04-12', 'phone': '(11) 94444-0101', 'email': 'ana.ficticia@example.test', 'contact_preference': 'whatsapp', 'insurer_id': ins, 'insurer_card': '0001-FICT'})['id']
bento = c.ok('patients', {'name': 'Bento Fictício', 'birth_date': '1951-09-30', 'phone': '(11) 94444-0202', 'contact_preference': 'telefone'})['id']
for p in (ana, bento):
    for k in ('data_processing', 'whatsapp', 'portal'): c.ok('consents', {'patient_id': p, 'kind': k, 'granted': True, 'notes': 'Termo fictício'})
c.ok('allergies', {'patient_id': ana, 'substance': 'Dipirona (fictício)', 'reaction': 'Urticária', 'severity': 'moderada', 'source': 'patient_report'})
c.ok('medications', {'patient_id': bento, 'name': 'Medicamento fictício A', 'dose': '50', 'unit': 'mg', 'frequency': '1x ao dia', 'source': 'patient_report'})
# Consulta passada já finalizada, com exame e documento.
past = c.ok('appointments', {'kind': 'appointment', 'patient_id': bento, 'service_id': svc, 'professional_id': me['id'], 'start_local': local(-7, 9)})['id']
enc = c.ok('encounters', {'patient_id': bento, 'appointment_id': past})['id']
c.ok('vitals', {'patient_id': bento, 'encounter_id': enc, 'values': {'systolic': '132', 'diastolic': '84', 'heart_rate': '76', 'weight': '78,4', 'height': '172'}})
v = c.ok(f'encounters/{enc}')['version']
cat = [k for k in c.ok('catalogs')['items']][0]['id']
c.ok(f'encounters/{enc}/finalize', {'version': v, 'content': {'chief_complaint': 'Retorno de rotina (fictício)', 'anamnesis': 'Relato fictício para demonstração.', 'physical_exam': 'Exame fictício.', 'assessment': 'Avaliação fictícia.', 'conduct': 'Conduta fictícia.', 'hypotheses': [{'kind': 'hypothesis', 'code': 'D01', 'catalog_id': cat}]}})
c.ok(f'appointments/{past}/status', {'status': 'completed', 'version': c.ok(f'appointments/{past}')['version']})
o = c.ok('exams/orders', {'patient_id': bento, 'encounter_id': enc, 'description': 'Hemograma e glicemia de jejum (fictício)'})['id']
r = c.ok('exams/results', {'patient_id': bento, 'order_id': o, 'lab': 'Laboratório Fictício', 'items': [{'analyte': 'Glicemia de jejum', 'value': '98', 'unit': 'mg/dL', 'reference': '70-99'}], 'finalize': True})['id']
c.ok(f'exams/results/{r}/interpretation', {'text': 'Interpretação fictícia de demonstração.'})
c.ok('exams/orders', {'patient_id': ana, 'description': 'Exame fictício pendente'})
d = c.ok('documents', {'patient_id': bento, 'kind': 'attendance', 'title': 'Declaração de comparecimento', 'body': 'Declaro que Bento Fictício esteve em consulta nesta data (fictício).'})['id']
c.ok(f'documents/{d}/finalize', {'version': 1, 'confirm': True})
c.ok('documents', {'patient_id': ana, 'kind': 'certificate', 'title': 'Atestado', 'body': 'Rascunho de atestado fictício para revisão.'})
# Agenda de hoje e próximos dias.
for i, (p, h, m) in enumerate([(ana, 9, 0), (bento, 10, 0), (ana, 14, 30)]):
    c.ok('appointments', {'kind': 'appointment', 'patient_id': p, 'service_id': svc if i != 2 else ret, 'professional_id': me['id'], 'start_local': local(0 if i < 2 else 2, h, m), 'is_return': i == 2})
g = c.ok('guides', {'patient_id': ana, 'insurer_id': ins, 'kind': 'consulta', 'number': 'G-0001', 'amount': '180,00'})
rc = c.ok('finance/receivables', {'patient_id': bento, 'description': 'Consulta particular', 'amount': '300,00'})
rid = rc['ids'][0] if 'ids' in rc else rc['id']
c.ok('finance/payments', {'receivable_id': rid, 'amount': '150,00', 'method': 'pix', 'idempotency_key': '00000000-0000-4000-8000-00000000d001'})
c.ok('waitlist', {'patient_id': ana, 'service_id': svc, 'priority': 'normal', 'preference': 'Manhãs'})
print('Ambiente de demonstração criado:', opts.email, '(segundo fator configurado)')

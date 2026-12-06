"""Popula um ambiente LOCAL de demonstração do Vortexis Dental com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/dental/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
"""
import argparse
import datetime as dt
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
parser = argparse.ArgumentParser()
parser.add_argument('--origin', default='http://127.0.0.1:4173')
parser.add_argument('--admin-email', required=True)
parser.add_argument('--admin-password', required=True)
parser.add_argument('--email', default='demo.dental@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_base import Client  # noqa: E402

Client.api = 'dental.php'
TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Dental local', 'duration': 'annual', 'max_uses': 1, 'product': 'dental'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Dentista Demonstração', 'email': opts.email, 'workspace': 'Clínica Odontológica Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me'); prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'professional_registration': 'CRO-SP 00000 (fictício)', 'specialty': 'Clínica geral'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('team', {'email': f'{prefix}.asb@example.test', 'name': 'Auxiliar Demonstração', 'password': opts.password, 'role': 'assistant'})
c.ok('settings', {'name': 'Clínica Odontológica Fictícia', 'timezone': 'America/Sao_Paulo', 'reminder_hours': 24, 'reminder_template': 'Olá, {nome}! Lembrete do seu horário em {data} às {hora} na {ambiente}.', 'portal_enabled': True, 'default_return_months': 6, 'quote_validity_days': 30, 'max_discount_percent': 10})
ch1 = c.ok('resources', {'kind': 'room', 'name': 'Cadeira 1', 'capacity': 1})['id']
c.ok('resources', {'kind': 'room', 'name': 'Cadeira 2', 'capacity': 1})
c.ok('resources', {'kind': 'equipment', 'name': 'Raio X periapical', 'capacity': 1})
ins = c.ok('insurers', {'name': 'Odonto Fictícia Saúde', 'ans_code': '000000'})['id']
procs = {k: c.ok('procedures', v)['id'] for k, v in {
    'aval': {'code': 'AV01', 'name': 'Avaliação clínica', 'specialty': 'Clínica geral', 'duration_minutes': 30, 'price': '120,00', 'tooth_scope': 'none'},
    'prof': {'code': 'PR01', 'name': 'Profilaxia e polimento', 'specialty': 'Periodontia', 'duration_minutes': 40, 'price': '180,00', 'estimated_cost': '15,00', 'tooth_scope': 'none'},
    'rest': {'code': 'DT01', 'name': 'Restauração em resina', 'specialty': 'Dentística', 'duration_minutes': 50, 'price': '280,00', 'estimated_cost': '35,00', 'tooth_scope': 'surface'},
    'endo': {'code': 'EN01', 'name': 'Tratamento endodôntico (molar)', 'specialty': 'Endodontia', 'duration_minutes': 90, 'price': '950,00', 'estimated_cost': '120,00', 'tooth_scope': 'tooth'},
    'ext': {'code': 'CI01', 'name': 'Exodontia simples', 'specialty': 'Cirurgia', 'duration_minutes': 45, 'price': '350,00', 'estimated_cost': '30,00', 'tooth_scope': 'tooth'},
    'orto': {'code': 'OR01', 'name': 'Manutenção ortodôntica', 'specialty': 'Ortodontia', 'duration_minutes': 30, 'price': '200,00', 'tooth_scope': 'none'},
}.items()}
resin = c.ok('inventory/items', {'name': 'Resina composta A2 (fictícia)', 'category': 'Resinas', 'unit': 'g', 'min_quantity': '4', 'unit_cost': '9,50'})['id']
c.ok('inventory/movements', {'kind': 'in', 'item_id': resin, 'quantity': '12', 'lot_code': 'RA2-001', 'expires_on': day(240)})
anest = c.ok('inventory/items', {'name': 'Anestésico local (fictício)', 'category': 'Anestésicos', 'unit': 'tubete', 'min_quantity': '20', 'unit_cost': '2,80'})['id']
c.ok('inventory/movements', {'kind': 'in', 'item_id': anest, 'quantity': '15', 'lot_code': 'AN-77', 'expires_on': day(20)})

ana = c.ok('patients', {'name': 'Ana Sorriso Fictícia', 'phone': '(11) 95555-0101', 'email': 'ana.ficticia@example.test', 'birth_date': '1988-03-14', 'contact_preference': 'whatsapp', 'insurer_id': ins, 'insurance_card': '0001-FICT'})['id']
bruno = c.ok('patients', {'name': 'Bruno Mordida Fictício', 'phone': '(11) 95555-0202', 'birth_date': day(-365 * 12), 'guardian_name': 'Carla Responsável Fictícia', 'contact_preference': 'whatsapp'})['id']
for p in (ana, bruno):
    for k in ('whatsapp', 'data_processing', 'portal'): c.ok('consents', {'patient_id': p, 'kind': k, 'granted': True, 'notes': 'Termo fictício'})
c.ok('appointments', {'kind': 'appointment', 'patient_id': ana, 'purpose': 'consulta', 'service_id': procs['aval'], 'professional_id': me['id'], 'room_id': ch1, 'start_local': local(0, 9)})
c.ok('appointments', {'kind': 'appointment', 'patient_id': ana, 'purpose': 'procedimento', 'service_id': procs['rest'], 'professional_id': me['id'], 'room_id': ch1, 'start_local': local(3, 14)})
c.ok('appointments', {'kind': 'appointment', 'patient_id': bruno, 'purpose': 'manutencao', 'service_id': procs['orto'], 'professional_id': me['id'], 'room_id': ch1, 'start_local': local(1, 10)})
c.ok('records', {'patient_id': ana, 'kind': 'anamnesis', 'content': {'chief_complaint': 'Sensibilidade ao frio (fictício)', 'allergies': 'Látex (fictício)', 'medications': 'Nenhum'}, 'alert_tags': ['alergia_latex'], 'finalize': True})
c.ok('records', {'patient_id': ana, 'kind': 'periodontal', 'probing': {'16': {'pd': [3, 2, 3, 4, 3, 3], 'rec': [0, 0, 1, 0, 0, 0], 'bop': [1, 0, 0, 1, 0, 0], 'mobility': 0}, '36': {'pd': [2, 2, 3, 3, 2, 2], 'bop': [0, 0, 0, 0, 0, 0]}}, 'content': {'notes': 'Sondagem fictícia.'}, 'finalize': True})
chart = c.ok('charts', {'patient_id': ana, 'dentition': 'permanent', 'entries': [{'tooth': 36, 'state': 'caries', 'surfaces': 'OD', 'kind': 'existing'}, {'tooth': 46, 'state': 'endo', 'kind': 'planned'}, {'tooth': 18, 'state': 'missing', 'kind': 'existing'}, {'tooth': 11, 'state': 'restoration', 'surfaces': 'MI', 'kind': 'done'}]})['id']
c.ok(f'charts/{chart}/finalize', {'revision': 1})
plan = c.ok('plans', {'patient_id': ana, 'title': 'Plano de tratamento fictício', 'objectives': 'Restabelecer função (texto fictício).', 'items': [
    {'procedure_id': procs['prof'], 'stage': 1}, {'procedure_id': procs['rest'], 'tooth': 36, 'surfaces': ['O', 'D'], 'stage': 1, 'priority': 'high'},
    {'procedure_id': procs['endo'], 'tooth': 46, 'stage': 2}, {'procedure_id': procs['ext'], 'tooth': 38, 'stage': 3, 'priority': 'low'}]})['id']
q = c.ok('quotes', {'plan_id': plan, 'discount': '100,00', 'discount_reason': 'Condição fictícia', 'installments': 3})['id']
qd = c.ok(f'quotes/{q}'); c.ok(f'quotes/{q}/present', {'version': qd['version'], 'portal_visible': True})
qd = c.ok(f'quotes/{q}'); acc = [i['id'] for i in qd['items'] if i['procedure_id'] in (procs['prof'], procs['rest'], procs['endo'])]
c.ok(f'quotes/{q}/accept', {'version': qd['version'], 'accepted_item_ids': acc, 'accepted_by_name': 'Ana Sorriso Fictícia', 'acceptance_method': 'presencial_assinado', 'acceptance_note': 'Via fictícia nº 1', 'create_receivables': True, 'installments': 3, 'first_due': day(5)})
c.ok('records', {'patient_id': bruno, 'kind': 'orthodontic', 'measures': {'overjet_mm': '4', 'overbite_mm': '2', 'molar_right': 'II_1', 'molar_left': 'II_1'}, 'content': {'notes': 'Avaliação fictícia.'}, 'finalize': True})
c.ok('ortho-events', {'patient_id': bruno, 'kind': 'installation', 'event_on': day(-30), 'appliance': 'Aparelho fixo metálico (fictício)', 'next_return_on': day(2)})
c.ok('insurance/authorizations', {'patient_id': ana, 'authorization_number': 'AUT-0001', 'guide_number': 'G-0001', 'description': 'Profilaxia (fictício)', 'amount': '90,00', 'valid_from': day(), 'valid_until': day(5)})
print('Ambiente de demonstração criado:', opts.email, '/', opts.password)

"""Popula um ambiente LOCAL de demonstração do Vortexis Occupational com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/occupational/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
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
parser.add_argument('--email', default='demo.occupational@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_base import Client  # noqa: E402

Client.api = 'occupational.php'
TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Occupational local', 'duration': 'annual', 'max_uses': 1, 'product': 'occupational'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Terapeuta Ocupacional Demonstração', 'email': opts.email, 'workspace': 'Clínica de Terapia Ocupacional Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me'); prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'professional_registration': 'CREFITO 3-00000-TO (fictício)', 'specialty': 'Infância e desenvolvimento'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('settings', {'name': 'Clínica de Terapia Ocupacional Fictícia', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True, 'telehealth_enabled': True})
room = c.ok('resources', {'kind': 'room', 'name': 'Sala de integração', 'capacity': 1, 'location': 'Térreo'})['id']
c.ok('resources', {'kind': 'room', 'name': 'Sala de AVD', 'capacity': 1, 'location': 'Térreo (cozinha e banheiro adaptados)'})
swing = c.ok('resources', {'kind': 'material', 'name': 'Balanço terapêutico (fictício)', 'capacity': 1, 'location': 'Sala de integração', 'hygiene_rule': 'Higienizar após cada uso'})['id']
board = c.ok('resources', {'kind': 'assistive', 'name': 'Engrossadores de talher (fictício)', 'capacity': 4, 'loanable': True, 'location': 'Armário 2'})['id']
svc = c.ok('services', {'name': 'Terapia ocupacional', 'category': 'Terapia', 'duration_minutes': 45, 'price': '170,00'})['id']
ev = c.ok('services', {'name': 'Avaliação terapêutico-ocupacional', 'category': 'Avaliação', 'duration_minutes': 60, 'price': '260,00'})['id']
lia = c.ok('patients', {'name': 'Lia Autonomia Fictícia', 'birth_date': day(-365 * 6), 'phone': '(11) 94444-0101', 'context': 'escolar', 'contact_preference': 'whatsapp', 'emergency_contact': 'Avó fictícia (11) 90000-0000', 'accessibility_needs': 'Nenhuma informada', 'address': 'Rua Fictícia, 100 - São Paulo'})['id']
jose = c.ok('patients', {'name': 'José Rotina Fictício', 'birth_date': '1952-02-10', 'phone': '(11) 94444-0202', 'email': 'jose.ficticio@example.test', 'context': 'domiciliar', 'accessibility_needs': 'Usa andador (fictício)'})['id']
g = c.ok(f'patients/{lia}/guardians', {'name': 'Marta Responsável Fictícia', 'email': 'marta.ficticia@example.test', 'phone': '(11) 93333-0000', 'relation': 'Mãe', 'is_legal': True, 'is_financial': True, 'scope': ['schedule', 'activities', 'documents'], 'valid_from': day(-30)})
for p in (lia, jose):
    for k in ('whatsapp', 'data_processing', 'portal', 'recording', 'home_visit'): c.ok('consents', {'patient_id': p, 'kind': k, 'granted': True, 'notes': 'Termo fictício'})
c.ok('consents', {'patient_id': lia, 'kind': 'school_visit', 'granted': True, 'notes': 'Autorizado pela mãe (fictício)'})
ep = c.ok('episodes', {'patient_id': lia, 'area': 'avd', 'started_on': day(-60), 'reason': 'Dependência no autocuidado (fictício)'})['id']
c.ok('records', {'patient_id': lia, 'kind': 'anamnesis', 'informant': 'caregiver_report', 'content': {'chief_complaint': 'Dificuldade para se vestir sozinha (fictício)', 'priorities_family': 'Vestir-se para a escola', 'routine': 'Escola pela manhã, terapias à tarde', 'interests': 'Desenhar, brincar de casinha', 'environment': 'Apartamento, quarto próprio', 'support_network': 'Mãe e avó', 'school_work': '1º ano do ensino fundamental', 'assistive_tech': {'state': 'not_applicable'}, 'barriers': 'Roupas com botões pequenos', 'facilitators': 'Rotina visual em casa', 'medications': 'Nenhum'}, 'alert_tags': [], 'finalize': True})
c.ok('assessments', {'patient_id': lia, 'domain': 'avd', 'context': 'domiciliar', 'assessed_on': day(-55), 'method': 'Observação da rotina (roteiro próprio fictício)', 'observations': 'Observações fictícias.', 'caregiver_report': 'Mãe relata ajuda para vestir (fictício)', 'measures': [{'label': 'Vestir camiseta', 'support': 'auxilio_fisico_parcial', 'source': 'observation', 'frequency': '1 de 3 tentativas'}, {'label': 'Tempo para vestir', 'value': '9', 'unit': 'min', 'method': 'cronômetro'}], 'interpretation': 'Registrada pela profissional (fictício).', 'finalize': True})
plan = c.ok('care-plans', {'patient_id': lia, 'episode_id': ep, 'general_objectives': 'Autonomia no vestir para a rotina escolar, acordado com a mãe (fictício)', 'frequency': '2x por semana, 45 min', 'review_on': day(5), 'goals': [
    {'kind': 'general', 'domain': 'avd', 'context': 'domiciliar', 'description': 'Ganhar autonomia no autocuidado', 'measure_type': 'qualitative'},
    {'kind': 'specific', 'domain': 'avd', 'context': 'domiciliar', 'priority': 1, 'parent_index': 0, 'description': 'Vestir camiseta', 'target_activity': 'Vestir camiseta sem botões', 'indicator': 'Nível de apoio', 'measure_type': 'support', 'baseline': 'auxilio_fisico_parcial', 'target': 'supervisao', 'success_criteria': 'Supervisão em 3 sessões seguidas', 'agreed_with': 'Mãe', 'due_on': day(60)},
    {'kind': 'specific', 'domain': 'educacao', 'context': 'escolar', 'priority': 2, 'description': 'Organizar o material escolar', 'measure_type': 'quantitative', 'unit': 'itens', 'method': 'Checklist fictício', 'baseline': '2', 'target': '6', 'success_criteria': '6 de 6 itens'}]})['id']
c.ok(f'care-plans/{plan}/status', {'status': 'active'})
goals = c.ok(f'care-plans/{plan}')['goals']; sup = [x for x in goals if x['measure_type'] == 'support'][0]['id']; cnt = [x for x in goals if x['measure_type'] == 'quantitative'][0]['id']
for i, (lv, n) in enumerate([('auxilio_fisico_parcial', '3'), ('auxilio_verbal', '4'), ('supervisao', '5')]):
    a = c.ok('appointments', {'kind': 'appointment', 'patient_id': lia, 'service_id': svc, 'professional_id': me['id'], 'room_id': room, 'episode_id': ep, 'start_local': local(-21 + i * 7, 9)})['id']
    c.ok(f'appointments/{a}/status', {'status': 'completed', 'version': c.ok(f'appointments/{a}')['version']})
    c.ok('sessions', {'patient_id': lia, 'appointment_id': a, 'plan_id': plan, 'attendance': 'present', 'duration_minutes': 45, 'support_level': lv, 'activities': 'Circuito de vestir (fictício)', 'materials': 'Camisetas, espelho', 'measures': [{'goal_id': sup, 'value': lv}, {'goal_id': cnt, 'value': n}], 'finalize': True})
nxt = c.ok('appointments', {'kind': 'appointment', 'patient_id': lia, 'service_id': svc, 'professional_id': me['id'], 'room_id': room, 'episode_id': ep, 'start_local': local(0, 10)})['id']
c.ok('reservations', {'appointment_id': nxt, 'resource_id': swing})
c.ok('appointments', {'kind': 'appointment', 'patient_id': jose, 'service_id': ev, 'professional_id': me['id'], 'start_local': local(1, 15), 'mode': 'domiciliar'})
c.ok('loans', {'resource_id': board, 'patient_id': jose, 'quantity': 1, 'due_on': day(14), 'condition_out': 'Novo'})
c.ok('adaptations', {'patient_id': jose, 'context': 'domiciliar', 'responsible': 'Filha (fictício)', 'due_on': day(20), 'barrier': 'Tapete solto no corredor (fictício)', 'proposal': 'Retirar o tapete e liberar a passagem do andador', 'source': 'observation'})
act = c.ok('activities', {'title': 'Circuito de vestir (fictício)', 'purpose': 'Treino em casa', 'category': 'Autonomia', 'context': 'domiciliar', 'materials': 'Camisetas largas', 'instructions': 'Instruções escritas pela profissional (fictício).', 'supervision': 'Adulto por perto', 'tags': 'vestir,casa'})['id']
c.ok('assignments', {'patient_id': lia, 'activity_id': act, 'goal_id': sup, 'frequency': '3x por semana', 'duration_minutes': 10, 'starts_on': day(-7), 'due_on': day(14), 'portal_visible': True, 'guidance': 'Faça em momento tranquilo (fictício).', 'safety': 'Sempre com um adulto no quarto (fictício).'})
c.ok('waitlist', {'patient_id': jose, 'service_id': svc, 'priority': 'normal', 'preference': 'Terças à tarde'})
c.ok('packages', {'patient_id': lia, 'service_id': svc, 'name': 'Pacote 8 sessões (fictício)', 'sessions': 8, 'price': '1.280,00', 'validity_days': 90})
print('Ambiente de demonstração criado:', opts.email, '/', opts.password)

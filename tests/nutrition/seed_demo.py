"""Popula um ambiente LOCAL de demonstração do Vortexis Nutrition com dados fictícios.

Recusa servidores que não estejam em modo development. Os alimentos são fictícios (não reproduzem tabelas oficiais). Uso:
  python tests/nutrition/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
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
parser.add_argument('--email', default='demo.nutri@example.test')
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
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Nutrition local', 'duration': 'annual', 'max_uses': 1, 'product': 'nutrition'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Nutricionista Demonstração', 'email': opts.email, 'workspace': 'Consultório de Nutrição Fictício', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me')
prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'professional_registration': 'CRN-3 00000 (fictício)'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('settings', {'name': 'Consultório de Nutrição Fictício', 'timezone': 'America/Sao_Paulo', 'reminder_hours': 24, 'default_return_days': 30, 'alert_days_packages': 7, 'alert_days_maintenance': 7,
    'reminder_template': 'Olá, {nome}! Lembrete da sua consulta em {data} às {hora} no {ambiente}.', 'package_cancellation_policy': 'Desmarcações com menos de 24 h consomem a consulta.', 'telehealth_enabled': True, 'portal_enabled': True})
room = c.ok('resources', {'kind': 'room', 'name': 'Consultório 1', 'capacity': 1})['id']
c.ok('resources', {'kind': 'equipment', 'name': 'Bioimpedância fictícia', 'capacity': 1, 'next_maintenance_on': day(5)})
first = c.ok('services', {'name': 'Consulta inicial', 'category': 'Clínica', 'duration_minutes': 60, 'price': '250,00'})['id']
ret = c.ok('services', {'name': 'Retorno', 'category': 'Clínica', 'duration_minutes': 40, 'price': '180,00'})['id']
c.ok('hours', {'professional_id': me['id'], 'slots': [{'weekday': w, 'start': '07:00', 'end': '19:00'} for w in range(1, 6)]})
c.ok('anamnesis/templates', {'name': 'Rotina alimentar complementar', 'fields': [{'key': 'refeicoes_fora', 'label': 'Refeições fora de casa por semana', 'type': 'number', 'required': True},
    {'key': 'quem_cozinha', 'label': 'Quem prepara as refeições', 'type': 'select', 'options': ['O próprio paciente', 'Familiar', 'Compra pronta'], 'required': False}]})
c.ok('documents/templates', {'name': 'Declaração de comparecimento', 'kind': 'declaration', 'body': 'Declaro que {{paciente.nome}} compareceu a consulta nutricional em {{ambiente.nome}} em {{data}}.\n\n{{profissional.nome}} · {{profissional.registro}}', 'requires_acceptance': False})
SRC = {'source': 'Tabela fictícia de demonstração', 'source_version': '2026.1'}
def food(name, group, unit, n, allergens=(), portions=()):
    keys = ['energy_kcal', 'protein_g', 'carbohydrate_g', 'fat_g', 'fiber_g']
    return c.ok('foods', {'name': name, 'food_group': group, 'base_unit': unit, 'base_quantity': '100', 'nutrients': dict(zip(keys, n)), 'allergens': list(allergens), 'portions': [{'label': l, 'amount': a} for l, a in portions], **SRC})['id']
arroz = food('Arroz branco cozido (fictício)', 'Cereais', 'g', ['128', '2.5', '28.1', '0.2', '1.6'], portions=[('colher de servir', '45')])
feijao = food('Feijão cozido (fictício)', 'Leguminosas', 'g', ['76', '4.8', '13.6', '0.5', '8.5'], portions=[('concha média', '86')])
frango = food('Peito de frango grelhado (fictício)', 'Carnes', 'g', ['159', '32', '0', '2.5', '0'], portions=[('filé médio', '100')])
pao = food('Pão francês (fictício)', 'Cereais', 'g', ['300', '8', '58.6', '3.1', '2.3'], allergens=['gluten', 'trigo'], portions=[('unidade', '50')])
leite = food('Leite integral (fictício)', 'Leite e derivados', 'ml', ['61', '3.2', '4.7', '3.3', ''], allergens=['lactose', 'leite'], portions=[('copo americano', '190')])
banana = food('Banana prata (fictícia)', 'Frutas', 'g', ['98', '1.3', '26', '0.1', '2'], portions=[('unidade média', '55')])
ovo = food('Ovo cozido (fictício)', 'Ovos', 'g', ['146', '13.3', '0.6', '9.5', 'tr'], allergens=['ovo'], portions=[('unidade', '45')])
salada = food('Salada de folhas (fictícia)', 'Hortaliças', 'g', ['15', '1.2', '2.5', '0.2', '1.8'])
tapioca = food('Tapioca (fictícia)', 'Cereais', 'g', ['240', '0.2', '59', '0.1', ''], portions=[('unidade média', '70')])
rec = c.ok('recipes', {'name': 'Arroz com feijão (fictício)', 'yield_grams': '300', 'portions': 2, 'items': [{'food_id': arroz, 'amount': '200'}, {'food_id': feijao, 'amount': '100'}]})['id']
names = ['Ana Fictícia Souza', 'Bruno Fictício Lima', 'Carla Fictícia Rocha', 'Diego Fictício Alves']
pats = [c.ok('patients', {'name': n, 'phone': f'(11) 9{i}000-000{i}', 'email': f'n{i}@example.test', 'birth_date': f'19{85 + i}-0{i + 3}-1{i}', 'contact_preference': 'whatsapp', 'referral': 'Indicação fictícia'})['id'] for i, n in enumerate(names)]
p = pats[0]
for k in ['whatsapp', 'data_processing', 'portal', 'telehealth']: c.ok('consents', {'patient_id': p, 'kind': k, 'granted': True, 'notes': 'Registro fictício'})
c.ok('records', {'patient_id': p, 'kind': 'anamnesis', 'recorded_on': day(-30), 'finalize': True, 'alert_tags': ['lactose'],
    'content': {'chief_complaint': 'Deseja melhorar a alimentação e a disposição (fictício).', 'goals': 'Organizar horários de refeições.', 'intolerances': 'Relata desconforto com leite (fictício).', 'routine': 'Trabalha das 9h às 18h.', 'physical_activity': 'Caminhada 2x por semana.', 'water_intake': 'Cerca de 1 litro por dia.'}})
for d, w, wc in [(-30, '72.4', '86'), (-15, '71.6', '84.5'), (-1, '70.9', '83')]:
    c.ok('assessments', {'patient_id': p, 'assessed_on': day(d), 'population': 'adult', 'sex_for_equations': 'female', 'finalize': True, 'bmr_method': 'mifflin_st_jeor_1990', 'activity_factor': '1.4',
        'measures': {'weight_kg': {'value': w, 'equipment': 'Balança digital'}, 'height_cm': {'value': '165'}, 'waist_cm': {'value': wc, 'method': 'Ponto médio'}, 'sf_triceps_mm': {'value': '22'}, 'sf_suprailiac_mm': {'value': '18'}, 'sf_thigh_mm': {'value': '28'}}, 'fat_method': 'jackson_pollock_3_siri'})
c.ok('goals', {'patient_id': p, 'category': 'habit', 'description': 'Fazer 5 refeições por dia em horários regulares', 'deadline': day(30)})
c.ok('goals', {'patient_id': p, 'category': 'measure', 'description': 'Reduzir a circunferência da cintura', 'target': '80', 'unit': 'cm', 'deadline': day(90)})
c.ok('labs', {'patient_id': p, 'exam': 'Glicemia de jejum', 'collected_on': day(-35), 'result': '92', 'unit': 'mg/dL', 'reference': 'Conforme laudo do laboratório', 'laboratory': 'Laboratório fictício'})
c.ok('food-records', {'patient_id': p, 'kind': 'recall24h', 'record_on': day(-31), 'water_ml': 1000, 'entries': [{'time': '07:30', 'meal': 'Café da manhã', 'description': 'Pão francês com manteiga', 'quantity': '1 unidade'}, {'time': '13:00', 'meal': 'Almoço', 'description': 'Arroz, feijão e frango', 'quantity': 'prato raso'}]})
meals = [{'name': 'Café da manhã', 'time': '07:00', 'notes': '', 'items': [{'type': 'food', 'ref_id': tapioca, 'amount': '1', 'unit': 'portion', 'portion_id': c.ok(f'foods/{tapioca}')['portions'][0]['id'], 'substitutions': [{'type': 'food', 'ref_id': pao, 'amount': '1', 'unit': 'portion', 'portion_id': c.ok(f'foods/{pao}')['portions'][0]['id']}]}, {'type': 'food', 'ref_id': ovo, 'amount': '45', 'unit': 'g', 'substitutions': []}]},
         {'name': 'Almoço', 'time': '12:30', 'notes': 'Comece pela salada.', 'items': [{'type': 'food', 'ref_id': salada, 'amount': '80', 'unit': 'g', 'substitutions': []}, {'type': 'recipe', 'ref_id': rec, 'amount': '1', 'unit': 'portion', 'substitutions': []}, {'type': 'food', 'ref_id': frango, 'amount': '120', 'unit': 'g', 'substitutions': []}]},
         {'name': 'Lanche da tarde', 'time': '16:00', 'notes': '', 'items': [{'type': 'food', 'ref_id': banana, 'amount': '1', 'unit': 'portion', 'portion_id': c.ok(f'foods/{banana}')['portions'][0]['id'], 'substitutions': []}]}]
plan = c.ok('meal-plans', {'patient_id': p, 'title': 'Plano alimentar inicial', 'meals': meals, 'targets': {'energy_kcal': '1600', 'protein_g': '90'}, 'guidance': 'Beba água ao longo do dia. Orientações fictícias de demonstração.'})['id']
c.ok(f'meal-plans/{plan}/publish', {'draft_version': 1, 'reviewed': True, 'review_note': 'Revisado (demonstração).'})
c.ok('meal-plans', {'is_template': True, 'title': 'Modelo: rotina de 5 refeições', 'meals': meals, 'targets': {}, 'guidance': ''})
pk = c.ok('packages', {'patient_id': p, 'service_id': ret, 'name': 'Acompanhamento trimestral', 'sessions': 3, 'price': '480,00', 'validity_days': 100, 'create_receivable': True, 'installments': 3, 'first_due': day(-10)})['id']
for d in [-30, -15]:
    aid = c.ok('appointments', {'kind': 'appointment', 'patient_id': p, 'service_id': first if d == -30 else ret, 'professional_id': me['id'], 'room_id': room, 'start_local': local(d if dt.date.fromisoformat(day(d)).isoweekday() < 6 else d - 2, 9)})['id']
    v = c.ok(f'appointments/{aid}')['version']; c.ok(f'appointments/{aid}/status', {'status': 'completed', 'version': v})
nxt = next(n for n in range(1, 8) if dt.date.fromisoformat(day(n)).isoweekday() == 2)
c.ok('appointments', {'kind': 'appointment', 'patient_id': p, 'service_id': ret, 'professional_id': me['id'], 'mode': 'online', 'meeting_url': 'https://meet.example.test/sala-ficticia', 'start_local': local(nxt, 10), 'patient_package_id': pk})
today_ok = dt.date.fromisoformat(day(0)).isoweekday() < 6
for i, pid in enumerate(pats[1:]):
    c.ok('appointments', {'kind': 'appointment', 'patient_id': pid, 'service_id': first, 'professional_id': me['id'], 'room_id': room, 'start_local': local(0 if today_ok else nxt, 13 + i)})
c.ok('finance/expenses', {'category': 'Aluguel', 'description': 'Aluguel fictício', 'amount': '2500,00', 'due_date': day(-2), 'competence_date': day(-2)})
print('Ambiente Nutrition de demonstração pronto:', opts.email, '/', opts.password)

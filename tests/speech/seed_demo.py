"""Popula um ambiente LOCAL de demonstração do Vortexis Speech com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/speech/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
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
parser.add_argument('--email', default='demo.speech@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_base import Client  # noqa: E402

Client.api = 'speech.php'
TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Speech local', 'duration': 'annual', 'max_uses': 1, 'product': 'speech'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Fonoaudióloga Demonstração', 'email': opts.email, 'workspace': 'Clínica de Fonoaudiologia Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me'); prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'professional_registration': 'CRFa 2-00000 (fictício)', 'specialty': 'Linguagem'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('settings', {'name': 'Clínica de Fonoaudiologia Fictícia', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True, 'telehealth_enabled': True})
room = c.ok('resources', {'kind': 'room', 'name': 'Sala 1', 'capacity': 1})['id']
svc = c.ok('services', {'name': 'Terapia fonoaudiológica', 'category': 'Terapia', 'duration_minutes': 40, 'price': '160,00'})['id']
ev = c.ok('services', {'name': 'Avaliação fonoaudiológica', 'category': 'Avaliação', 'duration_minutes': 60, 'price': '250,00'})['id']
lia = c.ok('patients', {'name': 'Lia Palavra Fictícia', 'birth_date': day(-365 * 6), 'phone': '(11) 94444-0101', 'area': 'fala', 'contact_preference': 'whatsapp', 'emergency_contact': 'Avó fictícia (11) 90000-0000'})['id']
leo = c.ok('patients', {'name': 'Leo Voz Fictício', 'birth_date': '1985-02-10', 'phone': '(11) 94444-0202', 'email': 'leo.ficticio@example.test', 'area': 'voz'})['id']
g = c.ok(f'patients/{lia}/guardians', {'name': 'Marta Responsável Fictícia', 'email': 'marta.ficticia@example.test', 'phone': '(11) 93333-0000', 'relation': 'Mãe', 'is_legal': True, 'is_financial': True, 'scope': ['schedule', 'activities', 'documents'], 'valid_from': day(-30)})
for p in (lia, leo):
    for k in ('whatsapp', 'data_processing', 'portal', 'recording'): c.ok('consents', {'patient_id': p, 'kind': k, 'granted': True, 'notes': 'Termo fictício'})
ep = c.ok('episodes', {'patient_id': lia, 'area': 'fala', 'started_on': day(-60), 'reason': 'Trocas na fala (fictício)'})['id']
c.ok('records', {'patient_id': lia, 'kind': 'anamnesis', 'content': {'chief_complaint': 'Troca /r/ por /l/ (fictício)', 'development': 'Marcos dentro do esperado, segundo a mãe (fictício)', 'voice': {'state': 'not_assessed'}, 'medications': 'Nenhum'}, 'alert_tags': [], 'finalize': True})
c.ok('assessments', {'patient_id': lia, 'domain': 'articulacao_fonologia', 'assessed_on': day(-55), 'method': 'Nomeação de figuras (protocolo próprio fictício)', 'observations': 'Observações fictícias.', 'measures': [{'label': 'Acertos /r/', 'value': '20', 'unit': '% acertos', 'method': 'Lista fictícia de 20 palavras'}], 'interpretation': 'Registrada pela profissional (fictício).', 'finalize': True})
plan = c.ok('care-plans', {'patient_id': lia, 'episode_id': ep, 'general_objectives': 'Adequar a produção de fonemas (fictício)', 'frequency': '2x por semana, 40 min', 'review_on': day(5), 'goals': [
    {'kind': 'general', 'domain': 'fala', 'description': 'Melhorar a inteligibilidade de fala', 'measure_type': 'qualitative'},
    {'kind': 'specific', 'domain': 'articulacao_fonologia', 'parent_index': 0, 'description': 'Produzir /r/ em palavras', 'indicator': 'Acertos em 20 palavras', 'measure_type': 'quantitative', 'unit': '% acertos', 'method': 'Lista fictícia de 20 palavras', 'baseline': '20', 'target': '80'}]})['id']
c.ok(f'care-plans/{plan}/status', {'status': 'active'})
goal = [x for x in c.ok(f'care-plans/{plan}')['goals'] if x['kind'] == 'specific'][0]['id']
for i, v in enumerate(['30', '45', '55']):
    a = c.ok('appointments', {'kind': 'appointment', 'patient_id': lia, 'service_id': svc, 'professional_id': me['id'], 'room_id': room, 'episode_id': ep, 'start_local': local(-21 + i * 7, 9)})['id']
    c.ok(f'appointments/{a}/status', {'status': 'completed', 'version': c.ok(f'appointments/{a}')['version']})
    c.ok('sessions', {'patient_id': lia, 'appointment_id': a, 'plan_id': plan, 'attendance': 'present', 'duration_minutes': 40, 'support_level': 'moderate', 'activities': 'Jogo de figuras (fictício)', 'measures': [{'goal_id': goal, 'value': v}], 'finalize': True})
c.ok('appointments', {'kind': 'appointment', 'patient_id': lia, 'service_id': svc, 'professional_id': me['id'], 'room_id': room, 'episode_id': ep, 'start_local': local(0, 10)})
c.ok('appointments', {'kind': 'appointment', 'patient_id': leo, 'service_id': ev, 'professional_id': me['id'], 'start_local': local(1, 15), 'mode': 'online', 'meeting_url': 'https://sala.example/ficticia'})
act = c.ok('activities', {'title': 'Jogo da memória do /r/ (fictício)', 'purpose': 'Treino em casa', 'domain': 'articulacao_fonologia', 'materials': 'Cartas', 'instructions': 'Instruções escritas pela profissional (fictício).', 'tags': 'r,memoria'})['id']
c.ok('assignments', {'patient_id': lia, 'activity_id': act, 'goal_id': goal, 'frequency': '3x por semana, 10 minutos', 'starts_on': day(-7), 'due_on': day(14), 'portal_visible': True, 'guidance': 'Faça em momento tranquilo (fictício).'})
c.ok('waitlist', {'patient_id': leo, 'service_id': svc, 'priority': 'normal', 'preference': 'Terças à tarde'})
c.ok('packages', {'patient_id': lia, 'service_id': svc, 'name': 'Pacote 8 sessões (fictício)', 'sessions': 8, 'price': '1.120,00', 'validity_days': 90})
print('Ambiente de demonstração criado:', opts.email, '/', opts.password)

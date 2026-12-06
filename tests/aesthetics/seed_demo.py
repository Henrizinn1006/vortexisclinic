"""Popula um ambiente LOCAL de demonstração do Vortexis Aesthetics com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/aesthetics/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
"""
import argparse
import datetime as dt
import sys
import uuid
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
parser = argparse.ArgumentParser()
parser.add_argument('--origin', default='http://127.0.0.1:4173')
parser.add_argument('--admin-email', required=True)
parser.add_argument('--admin-password', required=True)
parser.add_argument('--email', default='demo.estetica@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_integration import Client  # noqa: E402

def local(days, hour, minute=0):
    d = dt.datetime.now(dt.timezone(dt.timedelta(hours=-3))).date() + dt.timedelta(days=days)
    return f'{d.isoformat()}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração local', 'duration': 'annual', 'max_uses': 1, 'product': 'aesthetics'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Gestora Demonstração', 'email': opts.email, 'workspace': 'Clínica Demonstração Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me')
prefix = opts.email.split('@')[0]
room = c.ok('rooms', {'name': 'Sala 1'})['id']; c.ok('rooms', {'name': 'Sala 2'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
pro = c.ok('team', {'email': f'{prefix}.profissional@example.test', 'name': 'Biomédica Demonstração', 'password': opts.password, 'role': 'professional', 'professional_registration': 'CRBM fictício 0000'})['id']
item = c.ok('stock/items', {'name': 'Ácido hialurônico (fictício)', 'unit': 'ml', 'min_quantity': '3', 'track_lots': True, 'unit_cost': '180,00'})['id']
c.ok('stock/movements', {'kind': 'in', 'item_id': item, 'quantity': '6', 'lot_code': 'DEMO-01', 'expires_on': (dt.date.today() + dt.timedelta(days=20)).isoformat(), 'unit_cost': '180,00'})
gaze = c.ok('stock/items', {'name': 'Gaze estéril (fictício)', 'unit': 'pacote', 'min_quantity': '10'})['id']
c.ok('stock/movements', {'kind': 'in', 'item_id': gaze, 'quantity': '8'})
procs = {}
for name, cat, dur, price, sala in [('Limpeza de pele', 'Facial', 60, '180,00', False), ('Peeling químico', 'Facial', 45, '250,00', True), ('Drenagem linfática', 'Corporal', 60, '150,00', False), ('Preenchimento labial', 'Injetáveis', 60, '1200,00', True)]:
    procs[name] = c.ok('procedures', {'name': name, 'category': cat, 'duration_minutes': dur, 'price': price, 'estimated_cost': '30,00', 'requires_room': sala, 'description': 'Procedimento cadastrado para demonstração.', 'pre_guidance': 'Orientação pré fictícia.', 'post_guidance': 'Evitar exposição solar (texto fictício).', 'supplies': [{'item_id': gaze, 'quantity': '1'}]})['id']
c.ok('packages/plans', {'name': 'Drenagem 10 sessões', 'procedure_id': procs['Drenagem linfática'], 'sessions': 10, 'price': '1200,00', 'validity_days': 120})
c.ok('anamnesis/templates', {'name': 'Anamnese facial', 'fields': [{'key': 'alergias', 'label': 'Possui alergias? Quais?', 'type': 'textarea'}, {'key': 'gestante', 'label': 'Está gestante ou amamentando?', 'type': 'boolean', 'required': True}, {'key': 'pele', 'label': 'Tipo de pele (autodeclarado)', 'type': 'select', 'options': ['Seca', 'Mista', 'Oleosa', 'Sensível']}, {'key': 'sol', 'label': 'Exposição solar frequente?', 'type': 'boolean'}]})
c.ok('documents/templates', {'name': 'Termo de consentimento (modelo fictício)', 'kind': 'consent', 'requires_acceptance': True, 'body': 'TERMO DE CONSENTIMENTO (MODELO DE DEMONSTRAÇÃO)\n\nEu, {{cliente.nome}}, CPF {{cliente.cpf}}, declaro que recebi informações sobre o procedimento {{procedimento.nome}}, realizado por {{profissional.nome}} {{profissional.registro}}, em {{ambiente.nome}}.\n\nTexto ilustrativo: revise com a responsável técnica antes de usar.\n\nData: {{data}}'})
c.ok('commissions/rules', {'professional_id': pro, 'kind': 'percent', 'value': '30', 'basis': 'completion'})
names = ['Ana Fictícia Souza', 'Beatriz Exemplo Lima', 'Carla Demonstração Reis', 'Daniela Teste Moura', 'Eduarda Modelo Alves', 'Fernanda Amostra Dias']
clients = [c.ok('clients', {'name': n, 'phone': f'(11) 9{i}000-00{i}{i}', 'email': f'cliente{i}@example.test', 'contact_preference': 'whatsapp', 'notes': 'Cadastro fictício de demonstração.'})['id'] for i, n in enumerate(names, 1)]
for cid in clients[:3]: c.ok('consents', {'client_id': cid, 'kind': 'whatsapp', 'granted': True, 'notes': 'Registro fictício'})
pkg = c.ok('packages', {'client_id': clients[2], 'plan_id': None, 'procedure_id': procs['Drenagem linfática'], 'name': 'Drenagem 5 sessões', 'sessions': 5, 'price': '650,00', 'validity_days': 60, 'create_receivable': True, 'installments': 2, 'first_due': dt.date.today().isoformat()})['id']
plan = [(0, 9, 'Limpeza de pele', clients[0], me['id'], None), (0, 11, 'Peeling químico', clients[1], pro, room), (0, 14, 'Drenagem linfática', clients[2], me['id'], None), (1, 10, 'Preenchimento labial', clients[3], pro, room), (2, 15, 'Limpeza de pele', clients[4], me['id'], None), (-1, 10, 'Drenagem linfática', clients[2], me['id'], None), (-2, 16, 'Limpeza de pele', clients[5], pro, None)]
ids = []
for days, hour, proc, cid, who, rm in plan:
    body = {'kind': 'appointment', 'client_id': cid, 'procedure_id': procs[proc], 'professional_id': who, 'start_local': local(days, hour), 'room_id': rm}
    if proc == 'Drenagem linfática' and cid == clients[2]: body['client_package_id'] = pkg
    ids.append((days, c.ok('appointments', body)['id']))
for days, aid in ids:
    if days < 0:
        v = c.ok(f'appointments/{aid}')['version']; c.ok(f'appointments/{aid}/status', {'status': 'completed', 'version': v, 'create_receivable': True})
rid = c.ok('finance/receivables', {'client_id': clients[0], 'description': 'Limpeza de pele (fictício)', 'amount': '180,00', 'first_due': (dt.date.today() - dt.timedelta(days=5)).isoformat()})['ids'][0]
c.ok('finance/payments', {'receivable_id': rid, 'amount': '80,00', 'method': 'pix', 'paid_on': dt.date.today().isoformat(), 'idempotency_key': str(uuid.uuid4())})
c.ok('finance/expenses', {'category': 'Aluguel', 'description': 'Aluguel da sala (fictício)', 'amount': '2500,00', 'due_date': dt.date.today().isoformat(), 'paid_on': dt.date.today().isoformat(), 'method': 'transferencia'})
c.ok('hours', {'professional_id': pro, 'slots': [{'weekday': w, 'start': '09:00', 'end': '12:00'} for w in range(1, 7)] + [{'weekday': w, 'start': '13:00', 'end': '19:00'} for w in range(1, 6)]})
print(f'Demonstração criada: {opts.origin}/aesthetics/  ·  login {opts.email}  ·  senha {opts.password}')

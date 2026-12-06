"""Popula um ambiente LOCAL de demonstração do Vortexis Vet com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/vet/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ... [--secret-file caminho]

O segundo fator é opcional no Vet e não é ativado na conta de demonstração.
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
parser.add_argument('--email', default='demo.vet@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
parser.add_argument('--secret-file', default='')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_base import Client  # noqa: E402

Client.api = 'vet.php'
TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Vet local', 'duration': 'annual', 'max_uses': 1, 'product': 'vet'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Veterinária Demonstração', 'email': opts.email, 'workspace': 'Clínica Veterinária Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me'); prefix = opts.email.split('@')[0]
c.ok(f'team/{me["id"]}', {'role': 'manager', 'is_professional': True, 'crmv': '12345', 'crmv_uf': 'SP', 'specialty': 'Clínica de pequenos animais (fictício)'})
c.ok('team', {'email': f'{prefix}.recepcao@example.test', 'name': 'Recepção Demonstração', 'password': opts.password, 'role': 'reception'})
c.ok('team', {'email': f'{prefix}.auxiliar@example.test', 'name': 'Auxiliar Demonstração', 'password': opts.password, 'role': 'assistant'})
c.ok('team', {'email': f'{prefix}.vet@example.test', 'name': 'Dr. Paulo Fictício', 'password': opts.password, 'role': 'vet', 'crmv': '54321', 'crmv_uf': 'SP', 'specialty': 'Felinos (fictício)'})
c.ok('settings', {'name': 'Clínica Veterinária Fictícia', 'timezone': 'America/Sao_Paulo', 'portal_enabled': True, 'hospitalization_enabled': True, 'default_interval_minutes': 5})
c.ok('resources', {'kind': 'room', 'name': 'Consultório 1', 'capacity': 1, 'location': 'Térreo'})
c.ok('resources', {'kind': 'room', 'name': 'Sala de procedimentos', 'capacity': 1, 'location': 'Térreo'})
c.ok('resources', {'kind': 'equipment', 'name': 'Ultrassom (fictício)', 'capacity': 1, 'location': 'Sala de procedimentos', 'hygiene_rule': 'Higienizar transdutor após cada uso'})
bed1 = c.ok('resources', {'kind': 'bed', 'name': 'Baia 1', 'capacity': 1, 'location': 'Internação'})['id']
c.ok('resources', {'kind': 'bed', 'name': 'Baia 2', 'capacity': 1, 'location': 'Internação'})
svc = c.ok('services', {'name': 'Consulta clínica', 'category': 'Consulta', 'duration_minutes': 30, 'price': '180,00'})['id']
ret = c.ok('services', {'name': 'Retorno', 'category': 'Retorno', 'duration_minutes': 20, 'price': '0,00'})['id']
cast = c.ok('services', {'name': 'Castração (fictício)', 'category': 'Cirurgia', 'duration_minutes': 90, 'price': '650,00'})['id']
sp = {x['name']: x['id'] for x in c.ok('species')['items']}
t1 = c.ok('tutors', {'name': 'Ana Clara Fictícia', 'phone': '(11) 94444-0101', 'email': 'ana.ficticia@example.test', 'contact_preference': 'whatsapp', 'address': 'Rua Fictícia, 100 - São Paulo/SP'})['id']
t2 = c.ok('tutors', {'name': 'Bento Fictício', 'phone': '(11) 94444-0202', 'contact_preference': 'telefone'})['id']
rex = c.ok('animals', {'name': 'Rex', 'species_id': sp['Cão'], 'breed': 'SRD', 'sex': 'male', 'reproductive_status': 'intact', 'birth_date': '2020-03-01', 'birth_estimated': True, 'coat': 'Caramelo', 'microchip': '985112000000101', 'tutor_id': t1})['id']
mia = c.ok('animals', {'name': 'Mia', 'species_id': sp['Gato'], 'breed': 'Siamês', 'sex': 'female', 'reproductive_status': 'neutered', 'birth_date': '2018-07-15', 'tutor_id': t1})['id']
tom = c.ok('animals', {'name': 'Tom', 'species_id': sp['Cão'], 'breed': 'Labrador', 'sex': 'male', 'birth_date': '2015-01-10', 'tutor_id': t2})['id']
c.ok(f'animals/{rex}/tutors', {'tutor_id': t2, 'is_financial': True, 'scope': ['financial'], 'relation': 'Pagador (fictício)'})
for p in (rex, mia, tom):
    for k in ('data_processing', 'whatsapp', 'portal', 'reminders'): c.ok('consents', {'animal_id': p, 'kind': k, 'granted': True, 'notes': 'Termo fictício'})
for p, w in ((rex, ['11,8', '12,1', '12,4']), (mia, ['4,2', '4,0']), (tom, ['31,5'])):
    for i, kg in enumerate(w): c.ok('weights', {'animal_id': p, 'weight_kg': kg, 'measured_at': local(-90 + i * 30, 10)})
c.ok('allergies', {'animal_id': rex, 'substance': 'Antibiótico fictício X', 'reaction': 'Prurido', 'severity': 'moderada', 'source': 'tutor_report'})
# Estoque: vacina com lote e medicamento abaixo do mínimo.
vac = c.ok('stock/products', {'sku': 'VAC-V10', 'name': 'Vacina V10 (fictícia)', 'category': 'vaccine', 'measure_unit': 'dose', 'min_qty': '5', 'sale_price': '95,00', 'manufacturer': 'Laboratório Fictício'})['id']
lot = c.ok('stock/in', {'product_id': vac, 'lot': 'V10-2026A', 'expires_on': day(240), 'qty': '12', 'unit_cost': '38,00'})['lot_id']
med = c.ok('stock/products', {'sku': 'MED-001', 'name': 'Antiparasitário fictício', 'category': 'medicine', 'measure_unit': 'comprimido', 'min_qty': '10', 'sale_price': '45,00'})['id']
c.ok('stock/in', {'product_id': med, 'lot': 'AP-77', 'expires_on': day(20), 'qty': '4'})
c.ok('stock/products', {'sku': 'SUP-GAZE', 'name': 'Gaze estéril (fictício)', 'category': 'supply', 'measure_unit': 'pacote', 'min_qty': '0'})
# Atendimento passado finalizado, com vacina aplicada, exame e documento.
past = c.ok('appointments', {'kind': 'appointment', 'animal_id': rex, 'service_id': svc, 'professional_id': me['id'], 'start_local': local(-7, 9)})['id']
enc = c.ok('encounters', {'animal_id': rex, 'appointment_id': past})['id']
c.ok('vitals', {'animal_id': rex, 'encounter_id': enc, 'values': {'temperature': '38,7', 'heart_rate': '104', 'resp_rate': '24', 'crt': '2'}})
v = c.ok(f'encounters/{enc}')['version']
c.ok(f'encounters/{enc}/finalize', {'version': v, 'content': {'chief_complaint': 'Revisão anual (fictício)', 'anamnesis': 'Relato fictício do tutor.', 'physical_exam': 'Exame físico fictício.', 'assessment': 'Avaliação fictícia escrita pelo veterinário.', 'guidance': 'Orientações fictícias ao tutor.'}})
c.ok(f'appointments/{past}/status', {'status': 'completed', 'version': c.ok(f'appointments/{past}')['version']})
c.ok('preventive', {'animal_id': rex, 'category': 'vaccine', 'name': 'V10', 'status': 'applied', 'applied_on': day(-7), 'lot_id': lot, 'next_due_on': day(358), 'encounter_id': enc})
c.ok('preventive', {'animal_id': rex, 'category': 'vaccine', 'name': 'V10 (reforço anual)', 'status': 'planned', 'planned_on': day(358)})
c.ok('preventive', {'animal_id': mia, 'category': 'vaccine', 'name': 'Antirrábica', 'status': 'planned', 'planned_on': day(3)})
c.ok('preventive', {'animal_id': tom, 'category': 'deworming', 'name': 'Vermífugo fictício', 'status': 'planned', 'planned_on': day(6)})
o = c.ok('exams/orders', {'animal_id': rex, 'encounter_id': enc, 'description': 'Hemograma completo (fictício)'})['id']
r = c.ok('exams/results', {'animal_id': rex, 'order_id': o, 'lab': 'Laboratório Fictício', 'items': [{'analyte': 'Hematócrito', 'value': '45', 'unit': '%', 'reference': '37-55'}], 'finalize': True})['id']
c.ok(f'exams/results/{r}/interpretation', {'text': 'Interpretação fictícia de demonstração.'})
d = c.ok('documents', {'animal_id': rex, 'kind': 'guidance', 'title': 'Orientações após a consulta', 'body': 'Orientações fictícias ao tutor após o atendimento de Rex.'})['id']
c.ok(f'documents/{d}/finalize', {'version': 1, 'confirm': True}); c.ok(f'documents/{d}/release', {})
# Agenda de hoje e próximos dias.
for i, (p, h, m) in enumerate([(mia, 9, 0), (tom, 10, 0), (rex, 14, 30)]):
    c.ok('appointments', {'kind': 'appointment', 'animal_id': p, 'service_id': svc if i != 2 else ret, 'professional_id': me['id'], 'start_local': local(0 if i < 2 else 2, h, m), 'is_return': i == 2})
# Orçamento enviado e internação ativa.
q = c.ok('quotes', {'animal_id': tom, 'title': 'Castração e exames pré-operatórios (fictício)', 'items': [{'item_kind': 'service', 'item_id': cast, 'qty': '1'}, {'item_kind': 'other', 'description': 'Exames pré-operatórios', 'qty': '1', 'unit_price': '220,00'}]})['id']
c.ok(f'quotes/{q}/send', {})
adm = c.ok('admissions', {'animal_id': tom, 'bed_id': bed1, 'reason': 'Observação pós-procedimento (fictício)', 'initial_state': 'Estável (fictício)', 'consent_note': 'Termo assinado na recepção (fictício)'})['id']
order = c.ok(f'admissions/{adm}/entries', {'kind': 'order', 'order_type': 'medication', 'item': 'Medicamento fictício', 'dose_text': '1 comprimido (escrito pelo vet)', 'route': 'oral', 'frequency': 'a cada 12 h'})['id']
c.ok(f'admissions/{adm}/entries', {'kind': 'administration', 'order_id': order, 'result': 'done', 'note': 'Administrado (fictício)'})
c.ok(f'admissions/{adm}/entries', {'kind': 'evolution', 'text': 'Evolução fictícia: estável, alimentando-se.'})
rc = c.ok('finance/receivables', {'animal_id': rex, 'description': 'Consulta e vacina', 'amount': '275,00'})
rid = rc['ids'][0] if 'ids' in rc else rc['id']
c.ok('finance/payments', {'receivable_id': rid, 'amount': '150,00', 'method': 'pix', 'idempotency_key': '00000000-0000-4000-8000-00000000d001'})
c.ok('waitlist', {'animal_id': mia, 'service_id': svc, 'priority': 'normal', 'preference': 'Manhãs'})
print('Ambiente de demonstração criado:', opts.email)

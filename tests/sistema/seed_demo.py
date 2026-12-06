"""Somente base LOCAL dedicada. Não integra o pacote Hostinger."""
import datetime as dt
import subprocess
import uuid
from api_integration import Client, ROOT, PHP_CMD, TODAY, day
subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/demo_guard.php')], check=True, capture_output=True)
client = Client('http://127.0.0.1:4173')
password = 'VortexisLocal!2026'
if client.request('auth/login', {'email': 'demo@vortexis.test', 'password': password})[0] == 200:
    print('Conta de demonstração já existe. Nenhum cadastro duplicado.'); raise SystemExit
client.ok('auth/register', {'name': 'Terapeuta · demonstração', 'workspace': 'Meu consultório · demonstração', 'email': 'demo@vortexis.test', 'password': password})
me = client.ok('auth/me'); patients = []
for i, name in enumerate(['Ana · fictícia', 'Bruno · fictício', 'Camila · fictícia', 'Diego · fictício', 'Elisa · fictícia', 'Felipe · fictício']):
    patients.append(client.ok('patients', {'name': name, 'birth_date': f'199{i}-05-12', 'phone': '', 'email': f'pessoa{i+1}@example.test', 'emergency_contact': 'Contato de demonstração', 'start_date': day(-180 + i*12), 'modality': 'online' if i % 2 else 'presencial', 'session_price_cents': 15000 + i*1000, 'frequency': 'Semanal', 'status': 'active', 'administrative_notes': 'DADOS FICTÍCIOS. Cadastro criado exclusivamente para explorar o sistema.'})['id'])
completed = []
for n in range(1, 19):
    date = day(-n * 8) if n > 3 else day(-n)
    patient = patients[n % len(patients)]; price = 15000 + (n % len(patients))*1000
    aid = client.ok('appointments', {'patient_id': patient, 'start_local': date + 'T10:00', 'duration_minutes': 50, 'modality': 'online' if n % 2 else 'presencial', 'create_invoice': True, 'amount_cents': price})['ids'][0]
    status = 'missed' if n == 5 else ('canceled' if n == 8 else 'completed')
    client.ok(f'appointments/{aid}/status', {'status': status, 'version': 1, 'reason': 'Movimentação fictícia da demonstração'})
    if status == 'completed': completed.append((patient, aid))
    invoice = next(i for i in client.ok('finance', query={'patient_id': patient})['invoices'] if i['appointment_id'] == aid)
    if n % 5:
        client.ok('finance/payments', {'patient_id': patient, 'invoice_id': invoice['id'], 'amount_cents': price if n % 4 else price//2, 'paid_date': date, 'method': ['pix', 'cartao', 'transferencia', 'dinheiro'][n%4], 'idempotency_key': str(uuid.uuid4())})
for index, time in enumerate(['09:00', '11:00', '14:00', '16:00']):
    client.ok('appointments', {'patient_id': patients[index], 'start_local': day() + 'T' + time, 'duration_minutes': 50, 'modality': 'online' if index%2 else 'presencial', 'create_invoice': True, 'amount_cents': 15000 + index*1000})
for i in range(1, 6):
    client.ok('appointments', {'patient_id': patients[i % 6], 'start_local': day(i) + 'T10:00', 'duration_minutes': 50, 'recurrence_count': 3, 'recurrence_weeks': 1, 'modality': 'online'})
client.ok('appointments', {'kind': 'block', 'professional_id': me['id'], 'start_local': day(1) + 'T12:00', 'duration_minutes': 60, 'administrative_note': 'Pausa da demonstração'})
client.ok('finance/packages', {'patient_id': patients[0], 'description': 'Pacote fictício · quatro encontros', 'total_sessions': 4, 'amount_cents': 60000, 'discount_cents': 4000, 'due_date': day(7)})
client.ok('finance/payments', {'patient_id': patients[0], 'amount_cents': 20000, 'method': 'pix', 'paid_date': day(), 'idempotency_key': str(uuid.uuid4()), 'note': 'Antecipação fictícia disponível para alocar'})
for patient, aid in completed[:2]:
    client.ok('records', {'kind': 'clinical', 'appointment_id': aid, 'finalize': True, 'content': {'objectives': 'Exemplo fictício para conhecer o formulário.', 'evolution': 'Texto de demonstração, sem dados ou avaliação de pessoa real.', 'procedures': 'Campo demonstrativo.', 'referrals': 'Nenhum encaminhamento real.', 'continuity': 'Exemplo de planejamento.'}})
client.ok('records', {'kind': 'restricted', 'appointment_id': completed[0][1], 'content': {'notes': 'Anotação fictícia em espaço separado. Não integra a exportação do prontuário.'}})
client.ok('settings/members', {'name': 'Assistente · demonstração', 'email': 'assistente@vortexis.test', 'role': 'assistant', 'password': password, 'professional_ids': [me['id']]})
assistant = Client(client.origin); assistant.ok('auth/login', {'email': 'assistente@vortexis.test', 'password': password}); assistant.ok('auth/password', {'current_password': password, 'password': 'AssistenteLocal!2026'})
subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/demo_guard.php'), 'admin'], check=True, capture_output=True)
print('Demonstração criada com 6 pacientes fictícios, agenda, recebimentos, prontuários e três perfis de acesso.')

"""Popula um ambiente LOCAL de demonstração do Vortexis Management com dados fictícios.

Recusa servidores que não estejam em modo development. Uso:
  python tests/management/seed_demo.py --origin http://127.0.0.1:4173 --admin-email admin@example.test --admin-password ...
"""
import argparse
import datetime as dt
import sys
import uuid
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'common'))
parser = argparse.ArgumentParser()
parser.add_argument('--origin', default='http://127.0.0.1:4173')
parser.add_argument('--admin-email', required=True)
parser.add_argument('--admin-password', required=True)
parser.add_argument('--email', default='demo.management@example.test')
parser.add_argument('--password', default='DemonstracaoFicticia!2026')
opts = parser.parse_args()
sys.argv = sys.argv[:1]
from api_base import Client  # noqa: E402

Client.api = 'management.php'
TZ = dt.timezone(dt.timedelta(hours=-3))
def day(n=0): return (dt.datetime.now(TZ).date() + dt.timedelta(days=n)).isoformat()
def local(n, hour, minute=0): return f'{day(n)}T{hour:02d}:{minute:02d}'

admin = Client(opts.origin)
code, info = admin.request('auth/session', central=True)
if info['data']['environment'] != 'development': sys.exit('Recusado: o servidor não está em modo development.')
admin.login(opts.admin_email, opts.admin_password)
token = admin.ok('billing/admin/tokens', {'label': 'Demonstração Management local', 'duration': 'annual', 'max_uses': 1, 'product': 'management'}, central=True)['token']
c = Client(opts.origin)
c.ok('account/register', {'name': 'Gestora Demonstração', 'email': opts.email, 'workspace': 'Clínica Integrada Fictícia', 'password': opts.password})
c.ok('subscription/redeem', {'token': token})
me = c.ok('me'); u1 = me['units'][0]['id']; prefix = opts.email.split('@')[0]
c.ok(f'units/{u1}', {'name': 'Unidade Paulista (fictícia)', 'address': 'Av. Fictícia, 1000', 'phone': '(11) 3000-0000', 'hours': [{'weekday': w, 'start': '07:00', 'end': '20:00'} for w in range(1, 6)] + [{'weekday': 6, 'start': '08:00', 'end': '13:00'}]})
u2 = c.ok('units', {'name': 'Unidade Moema (fictícia)', 'address': 'Rua Exemplo, 200', 'hours': [{'weekday': w, 'start': '08:00', 'end': '18:00'} for w in range(1, 6)]})['id']
c.ok('settings', {'name': 'Clínica Integrada Fictícia', 'timezone': 'America/Sao_Paulo'})
specs = {n: c.ok('specialties', {'name': n, 'product': p})['id'] for n, p in [('Fisioterapia', 'physio'), ('Nutrição', 'nutrition'), ('Fonoaudiologia', 'speech'), ('Psicologia', 'therapy')]}
svc = {n: c.ok('services', {'name': n, 'specialty_id': specs[s], 'duration_minutes': d, 'base_price': p, 'requires_room': r})['id'] for n, s, d, p, r in [
    ('Sessão de fisioterapia', 'Fisioterapia', 50, '180,00', True), ('Consulta de nutrição', 'Nutrição', 60, '250,00', False), ('Terapia fonoaudiológica', 'Fonoaudiologia', 45, '170,00', True), ('Psicoterapia', 'Psicologia', 50, '220,00', False)]}
ins = c.ok('insurers', {'name': 'Convênio Exemplo Saúde', 'payment_days': 30})['id']
c.ok('prices', {'service_id': svc['Sessão de fisioterapia'], 'insurer_id': ins, 'price': '120,00', 'valid_from': day(-60)})
c.ok('prices', {'service_id': svc['Consulta de nutrição'], 'unit_id': u2, 'price': '230,00', 'valid_from': day(-60)})
rooms = [c.ok('resources', {'unit_id': u, 'kind': 'room', 'name': n, 'capacity': 1})['id'] for u, n in [(u1, 'Sala 1'), (u1, 'Sala 2'), (u1, 'Ginásio'), (u2, 'Sala Moema')]]
eq = c.ok('resources', {'unit_id': u1, 'kind': 'equipment', 'name': 'Ultrassom terapêutico (fictício)'})['id']
c.ok(f'resources/{eq}/events', {'kind': 'note', 'note': 'Calibração anual em dia (fictício)'})


def invite(role, name, units=None, pro=False):
    email = f'{prefix}.{role}.{uuid.uuid4().hex[:4]}@example.test'
    r = c.ok('team/invites', {'email': email, 'role': role, 'units': units or [], 'is_professional': pro})
    m = Client(opts.origin); m.ok('account/register-invite', {'token': r['token'], 'name': name, 'password': opts.password}); return m, m.ok('me')['id'], email


fis, fis_id, _ = invite('professional', 'Dra. Fisioterapeuta Fictícia')
nut, nut_id, _ = invite('professional', 'Nutricionista Fictício', units=[u2])
fono, fono_id, _ = invite('professional', 'Fonoaudióloga Fictícia')
rec, rec_id, rec_email = invite('reception', 'Recepção Paulista', units=[u1])
fin, fin_id, fin_email = invite('finance', 'Financeiro Fictício')
for uid, sp, reg in [(fis_id, 'Fisioterapia', 'CREFITO 3/000000-F (fictício)'), (nut_id, 'Nutrição', 'CRN-3 00000 (fictício)'), (fono_id, 'Fonoaudiologia', 'CRFa 2-00000 (fictício)')]:
    c.ok(f'team/{uid}', {'specialties': [specs[sp]], 'council': reg.split()[0].split('-')[0].split('/')[0], 'professional_registration': reg, 'bond': 'autonomo'})
c.ok(f'professionals/{fis_id}/hours', {'unit_id': u1, 'hours': [{'weekday': w, 'start': '07:00', 'end': '13:00'} for w in range(1, 6)]})
c.ok(f'professionals/{fono_id}/hours', {'unit_id': u1, 'hours': [{'weekday': w, 'start': '13:00', 'end': '19:00'} for w in range(1, 6)]})
c.ok(f'professionals/{nut_id}/hours', {'unit_id': u2, 'hours': [{'weekday': w, 'start': '08:00', 'end': '17:00'} for w in range(1, 6)]})
c.ok('payouts/rules', {'professional_id': fis_id, 'kind': 'percent', 'value': '45', 'base': 'gross', 'valid_from': day(-90)})
c.ok('payouts/rules', {'professional_id': fono_id, 'kind': 'percent', 'value': '50', 'base': 'received', 'valid_from': day(-90)})
c.ok('payouts/rules', {'professional_id': nut_id, 'kind': 'fixed', 'value': '110', 'base': 'gross', 'valid_from': day(-90)})

names = ['Ana Movimento Fictícia', 'Bruno Equilíbrio Fictício', 'Carla Rotina Fictícia', 'Diego Fala Fictício', 'Elisa Prato Fictícia', 'Fábio Postura Fictício', 'Gabi Ritmo Fictícia', 'Hugo Passo Fictício']
pts = [c.ok('patients', {'name': n, 'phone': f'(11) 9{i}444-0{i}0{i}', 'email': f'paciente{i}@example.test', 'birth_date': f'19{70 + i}-0{1 + i % 9}-1{i}', **({'insurer_id': ins, 'insurer_card': f'000{i}'} if i % 3 == 0 else {})})['id'] for i, n in enumerate(names)]


def workday(n):
    d = dt.date.fromisoformat(day(n))
    while d.isoweekday() > 5: d += dt.timedelta(days=1); n += 1
    return n


def appt(pid, service, pro, n, hour, unit=u1, room=None, **extra):
    n = workday(n)
    code, r = c.request('appointments', {'kind': 'appointment', 'unit_id': unit, 'patient_id': pid, 'service_id': svc[service], 'professional_id': pro, 'start_local': local(n, hour), 'room_id': room, **extra})
    return r['data']['id'] if code == 200 else None


def step(aid, *acts, **extra):
    for a in acts:
        v = c.ok(f'appointments/{aid}')['version']; c.ok(f'appointments/{aid}/{a}', {'version': v, **extra})


done = []
for back in range(1, 16):
    for k, (svc_name, pro, hour, unit, room) in enumerate([('Sessão de fisioterapia', fis_id, 8, u1, rooms[0]), ('Terapia fonoaudiológica', fono_id, 14, u1, rooms[1]), ('Consulta de nutrição', nut_id, 10, u2, None)]):
        aid = appt(pts[(back + k) % len(pts)], svc_name, pro, -back, hour, unit, room)
        if not aid: continue
        if (back + k) % 7 == 0: step(aid, 'confirm'); step(aid, 'no_show', reason='')
        elif (back + k) % 9 == 0: step(aid, 'cancel', reason='Paciente pediu para cancelar (fictício)')
        else: step(aid, 'confirm', 'check_in', 'start', 'complete'); done.append(aid)
for aid in done[:int(len(done) * .7)]:
    e = c.ok('finance/entries', query={'status': 'open'})['items']
    break
for e in c.ok('finance/entries', query={'status': 'open'})['items'][:18]:
    c.ok('finance/payments', {'idempotency_key': uuid.uuid4().hex, 'method': ['pix', 'credito', 'dinheiro'][e['id'] % 3], 'fee': '3,50' if e['id'] % 3 == 1 else '0', 'allocations': [{'entry_id': e['id'], 'amount': e['amount'].replace('.', ',')}]})
part = c.ok('finance/entries', query={'status': 'open'})['items']
if part: c.ok('finance/payments', {'idempotency_key': uuid.uuid4().hex, 'method': 'pix', 'allocations': [{'entry_id': part[0]['id'], 'amount': '50,00'}]})
# Agenda de hoje e próximos dias (recepção).
for i, (svc_name, pro, hour, room) in enumerate([('Sessão de fisioterapia', fis_id, 8, rooms[0]), ('Sessão de fisioterapia', fis_id, 9, rooms[2]), ('Terapia fonoaudiológica', fono_id, 14, rooms[1]), ('Terapia fonoaudiológica', fono_id, 15, rooms[1])]):
    aid = appt(pts[i], svc_name, pro, 0, hour, room=room)
    if aid and i == 0: step(aid, 'confirm', 'check_in')
for n in range(1, 8):
    appt(pts[n % len(pts)], 'Sessão de fisioterapia', fis_id, n, 10, room=rooms[0])
    appt(pts[(n + 3) % len(pts)], 'Consulta de nutrição', nut_id, n, 11, unit=u2)
c.ok('appointments', {'kind': 'block', 'unit_id': u1, 'professional_id': fono_id, 'start_local': local(workday(2), 17), 'duration_minutes': 60, 'admin_note': 'Reunião de equipe (fictício)'})
c.ok('waitlist', {'patient_id': pts[5], 'specialty_id': specs['Fonoaudiologia'], 'priority': 'high', 'preference': 'Fim de tarde'})
c.ok('referrals', {'patient_id': pts[1], 'from_professional_id': fis_id, 'to_specialty_id': specs['Nutrição'], 'note': 'Avaliar rotina alimentar (administrativo)'})
# Financeiro: despesas, recorrência, pacote e estoque.
cats = {x['name']: x['id'] for x in c.ok('finance/categories')['items']}
cc = c.ok('finance/cost-centers', {'name': 'Administrativo'})['id']
c.ok('finance/recurring', {'unit_id': u1, 'description': 'Aluguel Paulista (fictício)', 'amount': '6500,00', 'day_of_month': 5, 'category_id': cats['Aluguel'], 'cost_center_id': cc, 'starts_on': day(-60)})
c.ok('finance/recurring/generate', {})
c.ok('finance/expenses', {'unit_id': u1, 'description': 'Material de escritório', 'amount': '320,00', 'category_id': cats['Materiais'], 'paid': True, 'method': 'pix', 'paid_on': day(-3), 'competence_date': day(-3)})
plan = c.ok('finance/package-plans', {'service_id': svc['Sessão de fisioterapia'], 'name': 'Pacote 10 sessões de fisioterapia', 'sessions': 10, 'price': '1500,00', 'validity_days': 120})['id']
c.ok('finance/packages', {'patient_id': pts[2], 'plan_id': plan, 'unit_id': u1, 'installments': 3})
it = c.ok('stock/items', {'sku': 'LUV-M', 'name': 'Luvas de procedimento M', 'measure_unit': 'cx', 'min_qty': '10', 'tracks_lots': True})['id']
c.ok('stock/in', {'item_id': it, 'unit_id': u1, 'qty': '8', 'lot': 'A23', 'expires_on': day(20), 'unit_cost': '32,90'})
c.ok('stock/in', {'item_id': it, 'unit_id': u1, 'qty': '12', 'lot': 'B11', 'expires_on': day(200), 'unit_cost': '33,50'})
c.ok('stock/transfer', {'item_id': it, 'from_unit_id': u1, 'to_unit_id': u2, 'qty': '4', 'lot': 'B11'})
gel = c.ok('stock/items', {'sku': 'GEL-US', 'name': 'Gel para ultrassom', 'measure_unit': 'frasco', 'min_qty': '3'})['id']
c.ok('stock/in', {'item_id': gel, 'unit_id': u1, 'qty': '5'}); c.ok('stock/out', {'item_id': gel, 'unit_id': u1, 'qty': '3', 'reason': 'Uso nas sessões'})
b = c.ok('payouts/batches', {'professional_id': fis_id, 'period_from': day(-30), 'period_to': day(-1)})['id']
c.ok(f'payouts/batches/{b}/close', {})
print(f'Pronto. Gestora: {opts.email} · Recepção: {rec_email} · Financeiro: {fin_email} · senha {opts.password}')

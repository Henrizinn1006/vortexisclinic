// DOM isolado com respostas sintéticas da API. Não abre nem automatiza navegador.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { JSDOM } from '../../.tools/ui-tests/node_modules/jsdom/lib/api.js';
const fixture = JSON.parse(await readFile(new URL('../../qa/dom-fixtures.json', import.meta.url), 'utf8'));
const dom = new JSDOM('<div id="app"><main id="view"></main></div><dialog id="modal"></dialog><div id="toast" hidden></div>', { url: 'https://fixture.example.test/sistema/' });
for (const name of ['window', 'document', 'location', 'Event', 'FormData', 'HTMLElement']) globalThis[name] = dom.window[name];
dom.window.HTMLDialogElement.prototype.showModal = function () { this.open = true; };
dom.window.HTMLDialogElement.prototype.close = function () { this.open = false; };
globalThis.confirm = () => true;
let calls = [], failure = null, loggedIn = true;
globalThis.fetch = async (url, init) => {
  const parsed = new URL(url), route = parsed.searchParams.get('r'); calls.push({ route, init, query: parsed.searchParams });
  if (failure) { if (failure instanceof Error) throw failure; return new Response(JSON.stringify({ ok: false, error: failure }), { status: failure.status || 409, headers: { 'content-type': 'application/json' } }); }
  if (route === 'auth/me' && !loggedIn) return new Response(JSON.stringify({ ok: false, error: { code: 'unauthenticated', message: 'Entre na sua conta.' } }), { status: 401, headers: { 'content-type': 'application/json' } });
  let data = structuredClone(fixture[route] || { id: 99 });
  if (route === 'auth/session') data = { csrf: 'synthetic-token', environment: 'development', registration_enabled: true };
  if (route === 'auth/login') { loggedIn = true; data = { csrf: 'new-token' }; }
  return new Response(JSON.stringify({ ok: true, data }), { headers: { 'content-type': 'application/json' } });
};
const core = await import('../../public_html/sistema/assets/core.js');
const { renderView } = await import('../../public_html/sistema/assets/views.js');
const actions = await import('../../public_html/sistema/assets/actions.js');
const { patient, appointment, record } = fixture._ids;
const reset = () => { failure = null; calls = []; core.state.user = structuredClone(fixture['auth/me']); core.state.csrf = 'test-csrf'; core.state.financeData = structuredClone(fixture.finance); document.querySelector('#modal').close(); };
const settle = () => new Promise(resolve => setTimeout(resolve, 20));
async function render(route) { location.hash = route; await renderView(); assert(!document.querySelector('#view .notice--error'), document.querySelector('#view')?.textContent); }
function fill(values) { const form = document.querySelector('#modal form'); for (const [name, value] of Object.entries(values)) form.elements.namedItem(name).value = value; return form; }
async function submit(form) { form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle(); }

test('conversão monetária exata e validação', () => { assert.equal(core.cents('150,25'), 15025); assert.equal(core.cents('0.01'), 1); assert.throws(() => core.cents('1.000,00')); assert.throws(() => core.cents('-1')); assert.throws(() => core.cents('1.001')); });
test('escape de HTML e datas no fuso do ambiente', () => { reset(); assert.equal(core.h('<img onerror="x">'), '&lt;img onerror=&quot;x&quot;&gt;'); assert.equal(core.localISO('2026-11-04 02:30:00'), '2026-11-03T23:30'); assert.equal(core.addDays('2026-12-31', 1), '2027-01-01'); });
for (const route of ['dashboard', 'pacientes', 'sessoes', 'financeiro', 'relatorios', 'configuracoes', 'platform']) test(`renderização de ${route} com contrato real da API`, async () => { reset(); await render(route); assert(document.querySelector('#view h1')); assert(!/NaN|undefined/.test(document.querySelector('#view').textContent)); });
for (const mode of ['day', 'week', 'month']) test(`agenda ${mode} com horários clicáveis`, async () => { reset(); core.state.agendaMode = mode; await render('agenda'); assert(document.querySelectorAll('[data-slot]').length > 0); assert(document.querySelector('[data-calendar-mode].active')); });
for (const tab of ['dados', 'sessoes', 'agenda', 'financeiro', 'prontuario', 'documentos']) test(`ficha do paciente: ${tab}`, async () => { reset(); await render(`paciente/${patient}/${tab}`); assert.equal(document.querySelectorAll('.tabs a').length, 7); assert(document.querySelector('.tabs [aria-current=page]')); });
test('assistente não recebe abas ou ações clínicas', async () => { reset(); core.state.user.permissions = ['patients', 'appointments', 'finance', 'documents']; await render(`paciente/${patient}/dados`); assert.equal(document.querySelectorAll('.tabs a').length, 5); assert(!document.querySelector('[data-action="record-new"]')); location.hash = `paciente/${patient}/prontuario`; await renderView(); assert(document.querySelector('.notice--error')); });
test('nome hostil é exibido como texto e não vira elemento', async () => { reset(); const original = fixture.patients.items[0].name; fixture.patients.items[0].name = '<img src=x onerror=alert(1)>'; await render('pacientes'); assert(!document.querySelector('#view img')); assert(document.querySelector('#view').textContent.includes('<img src=x')); fixture.patients.items[0].name = original; });

test('cartões móveis preservam dados, ações e semântica da tabela', async () => {
  reset(); await render('pacientes');
  const table = document.querySelector('.responsive-table');
  assert.equal(table.getAttribute('role'), 'table');
  const row = table.querySelector('tbody tr');
  assert.deepEqual([...row.querySelectorAll('.mobile-cell-label')].map(label => label.textContent), ['Paciente', 'Contato', 'Modalidade / frequência', 'Valor por sessão', 'Status', 'Ações']);
  assert([...row.querySelectorAll('.mobile-cell-label')].every(label => label.getAttribute('aria-hidden') === 'true'));
  assert.equal(row.querySelectorAll('[role=cell]').length, 6);
  assert(row.querySelector('[data-action=patient-open]'));
  assert(row.textContent.includes(fixture.patients.items[0].email));
});
test('cadastro envia valores em centavos e token CSRF', async () => { reset(); await actions.action('patient-new'); const form = fill({ name: 'Paciente fictício UI', price: '175,25' }); await submit(form); const call = calls.find(c => c.route === 'patients' && c.init.method === 'POST'); assert(call); assert.equal(JSON.parse(call.init.body).session_price_cents, 17525); assert.equal(call.init.headers['X-CSRF-Token'], 'test-csrf'); assert.equal(call.init.credentials, 'same-origin'); });
test('falha preserva formulário e permite tentar novamente', async () => { reset(); await actions.action('patient-new'); const form = fill({ name: 'Conteúdo preservado', price: '100' }); failure = { code: 'conflict', message: 'Conflito de teste' }; await submit(form); assert.equal(form.elements.name.value, 'Conteúdo preservado'); assert.equal(form.querySelector('.form-error').textContent, 'Conflito de teste'); assert.equal(form.querySelector('[type=submit]').disabled, false); assert(document.querySelector('#modal').open); failure = null; });
test('pagamento conserva idempotência na repetição após falha', async () => { reset(); await actions.action('payment-new', String(patient)); const form = fill({ amount: '50' }); failure = { code: 'retry', message: 'Falha sintética' }; await submit(form); await submit(form); const requests = calls.filter(c => c.route === 'finance/payments').map(c => JSON.parse(c.init.body)); assert.equal(requests.length, 2); assert.equal(requests[0].idempotency_key, requests[1].idempotency_key); assert.equal(requests[0].amount_cents, 5000); failure = null; });
test('agendamento envia recorrência e duração numéricas', async () => { reset(); await actions.action('appointment-new', String(patient)); const form = fill({ recurrence_count: '3', duration_minutes: '50', price: '150' }); await submit(form); const call = calls.find(c => c.route === 'appointments' && c.init.method === 'POST'); const data = JSON.parse(call.init.body); assert.equal(data.recurrence_count, 3); assert.equal(data.duration_minutes, 50); assert.equal(data.create_invoice, true); });
test('registro finalizado exibe adendo e versões sem editor', async () => { reset(); await actions.action('record-open', `${record}|clinical`); assert(!document.querySelector('#modal textarea')); assert(document.querySelector('[data-action="record-addendum"]')); assert(document.querySelector('#modal .history')); });
test('upload do assistente oferece somente arquivo administrativo', async () => { reset(); core.state.user.permissions = ['documents']; await actions.action('document-upload', String(patient)); assert.equal(document.querySelectorAll('[name=visibility] option').length, 1); assert.equal(document.querySelector('[name=visibility]').value, 'administrative'); });
test('exportação pede senha e finalidade', async () => { reset(); await actions.action('record-export', `${record}|clinical`); assert.equal(document.querySelector('[name=password]').type, 'password'); assert(document.querySelector('[name=purpose]')); assert(!calls.some(c => c.route.endsWith('/export'))); });
test('senha obrigatória bloqueia Escape, novo modal remove bloqueio', () => { reset(); actions.requirePasswordChange(); const dialog = document.querySelector('#modal'); const event = new Event('cancel', { cancelable: true }); dialog.dispatchEvent(event); assert(event.defaultPrevented); core.modal('Outra janela', '<p>Teste</p>'); assert.equal(dialog.oncancel, null); });
test('menu móvel contém foco, fecha por toque/Escape e libera a interface no desktop', async () => {
  reset(); loggedIn = false; location.hash = ''; let resize;
  const screen = { matches: true, addEventListener: (_event, callback) => { resize = callback; } };
  window.matchMedia = query => query.includes('max-width') ? screen : { matches: false, addEventListener() {} };
  await import('../../public_html/sistema/assets/app.js'); await settle(); assert(document.querySelector('.auth-layout'));
  const form = document.querySelector('#app form'); form.elements.email.value = 'a@example.test'; form.elements.password.value = 'ContaSintetica!2026'; await submit(form); await settle();
  assert.equal(core.state.agendaMode, 'day');
  const sidebar = document.querySelector('.sidebar'), toggle = document.querySelector('.mobile-toggle');
  assert.equal(sidebar.inert, true); toggle.click();
  assert.equal(toggle.getAttribute('aria-expanded'), 'true'); assert(document.body.classList.contains('menu-open')); assert.equal(document.querySelector('.shell').inert, true);
  assert.equal(document.activeElement, document.querySelector('.sidebar-close'));
  assert.equal(document.querySelector('#modal').open, false, 'o formulário antigo não deve manter um modal aberto');
  assert.equal(document.querySelector('dialog[open]'), null);
  const tabEvent = new dom.window.KeyboardEvent('keydown', {key:'Tab',shiftKey:true,bubbles:true,cancelable:true}); document.dispatchEvent(tabEvent);
  assert(tabEvent.defaultPrevented);
  assert.equal(document.activeElement, sidebar.querySelector('.sidebar-foot a:last-child'));
  document.dispatchEvent(new dom.window.KeyboardEvent('keydown', {key:'Escape',bubbles:true}));
  assert.equal(document.activeElement, toggle); assert.equal(toggle.getAttribute('aria-expanded'), 'false'); assert(!document.body.classList.contains('menu-open'));
  toggle.click(); document.querySelector('.screen-overlay').click(); assert.equal(toggle.getAttribute('aria-expanded'), 'false');
  toggle.click(); screen.matches = false; resize();
  assert.equal(sidebar.inert, false); assert.equal(document.querySelector('.shell').inert, false); assert(!sidebar.hasAttribute('aria-hidden'));
});
test.after(() => { clearTimeout(core.toast.timer); dom.window.close(); });

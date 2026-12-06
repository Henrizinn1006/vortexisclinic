import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from '../../.tools/ui-tests/node_modules/jsdom/lib/api.js';
const dom = new JSDOM('<main id="view"></main><dialog id="modal"></dialog><div id="toast"></div>', { url: 'https://fixture.example.test/sistema/#assinatura' });
for (const key of ['window','document','location','Event','FormData','HTMLElement']) globalThis[key] = dom.window[key];
dom.window.HTMLDialogElement.prototype.showModal = function () { this.open = true; };
dom.window.HTMLDialogElement.prototype.close = function () { this.open = false; };
let calls = []; let failure = false;
const data = { access: { active: false, enforced: true }, is_owner: true, checkout_available: false, plans: [{ id: 'monthly', label: 'Mensal', amount_cents: 4500, months: 1 }, { id: 'annual', label: 'Anual', amount_cents: 40000, months: 12 }], orders: [], payments: [] };
const user = { id: 1, name: 'Teste', email: 'fixture@example.test', tenant: { id: 1, is_owner: true }, permissions: [] };
globalThis.fetch = async (url, init) => {
  const route = new URL(url).searchParams.get('r'); calls.push({ route, init });
  const rejected = failure && route === 'billing/redeem';
  const result = route === 'auth/me' ? user : route === 'billing/admin' ? { tokens: [], accounts: [], payments_ready: false, enforced: false } : data;
  return new Response(JSON.stringify(rejected ? { ok: false, error: { message: 'Token inválido.', code: 'invalid_token' } } : { ok: true, data: result }), { status: rejected ? 422 : 200, headers: { 'content-type': 'application/json' } });
};
const { state } = await import('../../public_html/sistema/assets/core.js');
const { billingView, billingAdminView, bindBilling } = await import('../../public_html/sistema/assets/billing.js');
async function render() { calls = []; state.user = structuredClone(user); const view = document.querySelector('#view'); view.innerHTML = await billingView(); bindBilling(view, 'assinatura'); return view; }
test('entrega por token não exige nem exibe pagamento', async () => {
  const view = await render();
  assert(!view.querySelector('#billing-checkout'));
  assert.match(view.textContent, /Nenhum pagamento é necessário/);
  assert(!view.querySelector('#billing-redeem [type=submit]').disabled);
  assert(!/undefined|NaN/.test(view.textContent));
});
test('plano e método mudam as condições, sem enviar cobrança', async () => {
  data.checkout_available = true;
  const view = await render();
  view.querySelector('[value=annual]').checked = true;
  view.querySelector('[value=card]').checked = true;
  view.querySelector('#billing-checkout').dispatchEvent(new Event('change', { bubbles: true }));
  assert.match(view.querySelector('#billing-terms').textContent, /400,00 a cada 12 meses, com renovação automática/);
  assert.equal(calls.length, 1);
  data.checkout_available = false;
});

test('acesso vitalício não oferece uma assinatura paga', async () => {
  data.access = { active: true, enforced: true, source: 'token', duration: 'lifetime', until: null };
  data.checkout_available = true;
  const view = await render();
  assert.match(view.textContent, /Acesso vitalício por token, sem mensalidade/);
  assert(!view.querySelector('#billing-checkout'));
  assert(view.querySelector('a[href="#dashboard"]'));
  data.access = { active: false, enforced: true }; data.checkout_available = false;
});
test('token inválido preserva o campo; requisição inclui CSRF e origem', async () => {
  const view = await render(); state.csrf = 'csrf-fixture'; failure = true;
  const form = view.querySelector('#billing-redeem'); form.elements.token.value = 'VC-invalid';
  form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await new Promise(resolve => setTimeout(resolve, 20));
  assert.equal(form.elements.token.value, 'VC-invalid');
  assert.equal(form.querySelector('.form-error').textContent, 'Token inválido.');
  const request = calls.find(c => c.route === 'billing/redeem');
  assert.equal(request.init.headers['X-CSRF-Token'], 'csrf-fixture');
  assert.equal(request.init.credentials, 'same-origin'); failure = false;
});

test('ambiente do administrador tem acesso completo sem formulário de token', async () => {
  data.access = { active: true, enforced: true, source: 'administrator', duration: 'lifetime', until: null };
  const view = await render();
  assert.match(view.textContent, /acesso completo, sem token ou mensalidade/);
  assert.match(view.textContent, /Acesso do administrador/);
  assert(!view.querySelector('#billing-redeem'));
  assert(!view.querySelector('#billing-checkout'));
  assert.equal(calls[0].init.headers['X-Clinic-Area'], 'clinic');
  data.access = { active: false, enforced: true };
});
test('assistente só consulta o estado da assinatura', async () => {
  data.is_owner = false;
  const view = await render();
  assert(!view.querySelector('#billing-redeem')); assert(!view.querySelector('#billing-checkout'));
  assert.match(view.textContent, /responsável por esta conta/); data.is_owner = true;
});
test('admin pode escolher token mensal, anual ou vitalício', async () => {
  const view = document.querySelector('#view'); view.innerHTML = await billingAdminView(); bindBilling(view, 'assinaturas-admin');
  view.querySelector('[data-billing=create-token]').click();
  assert.deepEqual([...document.querySelectorAll('#modal select[name=duration] option')].map(o => o.value), ['monthly','annual','lifetime']);
  assert.equal(document.querySelector('#modal [name=max_uses]').value, '1');
});

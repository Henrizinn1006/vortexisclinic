import { state, api, h, money, dateLabel, datetime, button, field, select, formHandler, modal, closeModal, toast } from './core.js';

const names = { creating: 'Preparando', unknown: 'Em confirmação', pending: 'Aguardando pagamento', authorized: 'Renovação ativa', paused: 'Renovação pausada', approved: 'Pago', in_process: 'Em análise', in_mediation: 'Em contestação', rejected: 'Não aprovado', cancelled: 'Cancelado', refunded: 'Reembolsado', charged_back: 'Contestado' };
const productNames = { therapy: 'Vortexis Therapy', aesthetics: 'Vortexis Aesthetics', physio: 'Vortexis Physio', nutrition: 'Vortexis Nutrition', dental: 'Vortexis Dental', speech: 'Vortexis Speech', occupational: 'Vortexis Occupational', medical: 'Vortexis Medical', vet: 'Vortexis Vet', management: 'Vortexis Management' };
const durationNames = { monthly: 'Um mês', annual: 'Um ano', lifetime: 'Vitalício' };
const statusLabel = value => h(names[value] || value);
const section = (title, body) => `<section class="panel"><div class="panel__head"><h2>${h(title)}</h2></div><div class="panel__body">${body}</div></section>`;
const smallButton = (label, action, id = '') => `<button class="btn btn--small" type="button" data-billing="${action}" data-id="${h(id)}">${h(label)}</button>`;
const billingTable = (headers, rows) => `<div class="table-wrap"><table><thead><tr>${headers.map(x => `<th scope="col">${h(x)}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`;
export async function billingView() {
  const data = await api('billing/status'); state.user.billing = data.access; state.billingData = data;
  const a = data.access;
  const savings = data.plans.find(p => p.id === 'monthly').amount_cents * 12 - data.plans.find(p => p.id === 'annual').amount_cents;
  const title = a.active ? (a.source !== 'payment' ? 'Seu acesso está liberado.' : 'Sua assinatura está em dia.') : 'Seu espaço para cuidar, por inteiro.';
  const description = a.source === 'administrator' ? 'Seu ambiente de administrador tem acesso completo, sem token ou mensalidade.' : a.active ? (a.until ? `Acesso liberado até ${dateLabel(a.until)}.` : 'Acesso vitalício por token, sem mensalidade.') : 'Escolha como deseja continuar com o Vortexis Clinic.';
  const activeCard = data.orders.find(o => o.method === 'card' && ['pending', 'authorized', 'paused', 'creating', 'unknown'].includes(o.status));
  const preparing = !data.checkout_available && !a.active ? '<div class="notice">Use o token recebido da Vortexis para liberar seu acesso. Nenhum pagamento é necessário.</div>' : '';
  const mode = !a.enforced ? '<div class="notice notice--neutral">Fase de preparação: o acesso atual continua liberado enquanto a cobrança é configurada.</div>' : '';
  const plans = `<div class="billing-plans">${data.plans.map(p => `<article class="billing-plan ${p.id === 'annual' ? 'billing-plan--annual' : ''}"><div class="billing-plan__top"><span class="eyebrow">Plano ${h(p.label)}</span>${p.id === 'annual' && savings > 0 ? `<span class="billing-saving">Economize ${money(savings)} por ano</span>` : ''}</div><p class="billing-price">${money(p.amount_cents)}<small>/${p.id === 'monthly' ? 'mês' : 'ano'}</small></p><p class="muted">${p.id === 'monthly' ? 'Flexibilidade para acompanhar a sua rotina.' : 'Um ano completo para organizar o seu consultório.'}</p><ul class="billing-benefits"><li>Agenda, pacientes e sessões</li><li>Prontuários e documentos</li><li>Financeiro e relatórios</li></ul><label class="billing-plan-select"><input type="radio" name="plan" value="${p.id}" ${p.id === 'monthly' ? 'checked' : ''}> Escolher plano ${p.label.toLowerCase()}</label></article>`).join('')}</div>`;
  const checkout = data.is_owner ? `<form id="billing-checkout">${plans}${section('Como você prefere pagar?', `<div class="billing-methods"><label><input type="radio" name="method" value="pix" checked><span><strong>Pix</strong><small>QR Code e copia e cola. Você renova a cada período.</small></span></label><label><input type="radio" name="method" value="card"><span><strong>Cartão</strong><small>Renovação automática pelo Mercado Pago. Cancele quando quiser.</small></span></label></div>${field('E-mail do pagador', 'payer_email', state.user.email, 'email', 'autocomplete="email" maxlength="254"', true)}<p class="muted" id="billing-terms"></p><label class="check billing-consent"><input type="checkbox" name="consent" required> Concordo com o valor e a forma de renovação indicados acima.</label><p class="form-error" role="alert" hidden></p><button type="submit" class="btn btn--primary" ${data.checkout_available ? '' : 'disabled'}>Continuar com o pagamento ↗</button><p class="muted small billing-provider">Pagamento processado pelo Mercado Pago. Os dados do cartão são informados no ambiente do Mercado Pago.</p>`)}</form>` : '<div class="notice">A assinatura é gerenciada pelo responsável por esta conta. Peça a ele para escolher um plano ou resgatar um token.</div>';
  const token = data.is_owner && a.source !== 'administrator' ? section('Tem um token de acesso?', `<p class="muted">Resgate seu acesso de um mês, um ano ou vitalício. A validade começa no resgate. Tokens podem ser revogados pelo administrador.</p>${activeCard ? '<p class="notice">Um token não cancela a renovação do cartão. Cancele a renovação abaixo se quiser interromper as próximas cobranças.</p>' : ''}<form id="billing-redeem" class="billing-token-form">${field('Token de acesso', 'token', '', 'text', 'maxlength="120" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="VC-…"', true)}<p class="form-error" role="alert" hidden></p><button class="btn" type="submit">Resgatar token</button></form>`) : '';
  const pending = data.orders.filter(o => o.method === 'pix' && ['pending', 'in_process'].includes(o.status) && (!o.expires_at || new Date(o.expires_at.replace(' ', 'T') + 'Z') > new Date()));
  const pix = pending.map(o => section('Seu Pix está pronto', `<div class="billing-pix">${o.pix_image ? `<img src="data:image/png;base64,${h(o.pix_image)}" width="220" height="220" alt="QR Code Pix para pagamento da assinatura">` : ''}<div><strong>${money(o.amount_cents)} · plano ${o.plan === 'monthly' ? 'mensal' : 'anual'}</strong><p class="muted">Válido até ${h(datetime(o.expires_at))}. O acesso será liberado após a confirmação.</p><label class="field"><span>Pix copia e cola</span><textarea readonly rows="3" id="pix-${h(o.id)}">${h(o.pix_code || '')}</textarea></label>${smallButton('Copiar código Pix', 'copy-pix', o.id)} ${smallButton('Já paguei · atualizar', 'sync')}</div></div>`)).join('');
  const orders = data.orders.length ? section('Cobranças e renovação', billingTable(['Plano', 'Forma', 'Valor', 'Situação', ''], data.orders.map(o => `<tr><td>${o.plan === 'monthly' ? 'Mensal' : 'Anual'}<small>${h(dateLabel(o.created_at))}</small></td><td>${o.method === 'pix' ? 'Pix' : 'Cartão'}</td><td>${money(o.amount_cents)}</td><td>${statusLabel(o.status)}</td><td><div class="actions">${o.method === 'card' && o.status === 'pending' && o.checkout_url ? `<a class="btn btn--small" href="${h(o.checkout_url)}" rel="noreferrer">Concluir no Mercado Pago ↗</a>` : ''}${o.method === 'card' && ['pending', 'authorized', 'paused'].includes(o.status) ? smallButton('Cancelar renovação', 'cancel', o.id) : ''}</div></td></tr>`))) : '';
  const history = data.payments.length ? section('Histórico de pagamentos', billingTable(['Pagamento', 'Valor', 'Situação', 'Acesso até'], data.payments.map(p => `<tr><td>${p.method === 'pix' ? 'Pix' : 'Cartão'} · ${p.plan === 'monthly' ? 'mensal' : 'anual'}<small>${h(dateLabel(p.created_at))}</small></td><td>${money(p.amount_cents)}</td><td>${statusLabel(p.status)}</td><td>${h(dateLabel(p.period_end))}</td></tr>`))) : '';
  return `<div class="page-head"><div><span class="eyebrow">Sua assinatura</span><h1>${title}</h1><p>${h(description)}</p></div>${data.is_owner && data.checkout_available ? smallButton('Atualizar status', 'sync') : ''}</div>${mode}${preparing}${a.active ? `<div class="billing-access"><span class="badge badge--active">Acesso ativo</span><span>${a.source === 'administrator' ? 'Acesso do administrador' : a.source === 'token' ? `Token · ${h(durationNames[a.duration])}` : 'Pagamento confirmado'}</span>${a.enforced ? '<a class="btn btn--small" href="#dashboard">Ir para meu ambiente ↗</a>' : ''}</div>` : ''}${pix}${token}${data.checkout_available && !(a.active && a.duration === 'lifetime') ? checkout : (data.is_owner ? '' : '<div class="notice">O acesso é gerenciado pelo responsável por esta conta.</div>')}${orders}${history}`;
}
export async function billingAdminView() {
  const data = await api('billing/admin');
  return `<div class="page-head"><div><span class="eyebrow">Administração da plataforma</span><h1>Assinaturas e tokens</h1><p>Gerencie os acessos gratuitos e acompanhe a ativação da cobrança.</p></div>${smallButton('+ Gerar token', 'create-token')}</div><div class="notice">Pagamentos: ${data.payments_ready ? 'configurados' : 'aguardando configuração'} · Controle de acesso pago: ${data.enforced ? 'ativado' : 'em preparação'}</div>${section('Tokens de acesso', data.tokens.length ? billingTable(['Identificação', 'Produto', 'Duração', 'Usos', 'Resgatar até', 'Situação', ''], data.tokens.map(t => `<tr><td>${h(t.label)}<small>${h(t.prefix)}…</small></td><td>${h(productNames[t.product] || 'Vortexis Therapy')}</td><td>${h(durationNames[t.duration])}</td><td>${Number(t.uses)} / ${Number(t.max_uses)}</td><td>${h(dateLabel(t.redeem_until))}</td><td>${t.revoked_at ? 'Revogado' : Number(t.uses) >= Number(t.max_uses) ? 'Resgates esgotados' : t.redeem_until && new Date(t.redeem_until.replace(' ', 'T') + 'Z') < new Date() ? 'Resgate expirado' : 'Disponível'}</td><td>${!t.revoked_at ? smallButton('Revogar', 'revoke-token', t.id) : ''}</td></tr>`)) : '<p class="muted">Nenhum token criado. Gere um acesso de um mês, um ano ou vitalício.</p>')}${section('Contas', billingTable(['Ambiente', 'Produto', 'Último período pago até', 'Tokens ativos'], data.accounts.map(a => `<tr><td>${h(a.name)}</td><td>${h(productNames[a.product] || 'Vortexis Therapy')}</td><td>${h(dateLabel(a.paid_until))}</td><td>${Number(a.tokens_active)}</td></tr>`)))}`;
}
async function refreshBilling() { state.user = await api('auth/me'); window.dispatchEvent(new Event('refresh-view')); }
let pollTimer;
export function stopBillingPolling() { clearTimeout(pollTimer); }
export function bindBilling(view, route) {
  stopBillingPolling();
  if (!['assinatura', 'assinaturas-admin'].includes(route)) return;
  const data = state.billingData;
  if (route === 'assinatura' && data?.checkout_available && data.orders.some(o => ['creating', 'unknown', 'pending', 'in_process'].includes(o.status))) {
    const signature = d => JSON.stringify([d.access, d.orders.map(o => [o.id, o.status])]);
    const previous = signature(data); const started = Date.now();
    const poll = async () => {
      if (!view.isConnected || location.hash !== '#assinatura' || Date.now() - started > 600000) return;
      try {
        if (!document.hidden) {
          const updated = await api('billing/status');
          if (signature(updated) !== previous) { await refreshBilling(); return; }
        }
      } catch { return; }
      pollTimer = setTimeout(poll, 30000);
    };
    pollTimer = setTimeout(poll, 30000);
  }
  const checkout = view.querySelector('#billing-checkout');
  if (checkout) {
    const terms = () => {
      const plan = state.billingData.plans.find(p => p.id === new FormData(checkout).get('plan'));
      const card = new FormData(checkout).get('method') === 'card';
      checkout.querySelector('#billing-terms').textContent = card ? `${money(plan.amount_cents)} ${plan.months === 1 ? 'a cada mês' : 'a cada 12 meses'}, com renovação automática. O cancelamento interrompe as próximas cobranças e mantém o período já pago.` : `${money(plan.amount_cents)} por ${plan.months === 1 ? 'um mês' : 'um ano'} de acesso. Sem débito automático: gere um novo Pix para renovar.`;
    };
    checkout.addEventListener('change', terms); terms();
    formHandler({ querySelector: () => checkout }, async (d, form) => {
      const result = await api('billing/checkout', { body: { ...d, consent: form.elements.consent.checked } });
      if (result.checkout_url) location.assign(result.checkout_url);
    }, refreshBilling);
  }
  const redeem = view.querySelector('#billing-redeem');
  if (redeem) formHandler({ querySelector: () => redeem }, d => api('billing/redeem', { body: d }), async () => { toast('Token resgatado. Seu acesso foi atualizado.'); await refreshBilling(); });
  view.querySelectorAll('[data-billing]').forEach(btn => btn.addEventListener('click', async () => {
    if (btn.disabled) return; btn.disabled = true;
    try {
      const { billing: action, id } = btn.dataset;
      if (action === 'sync') { await api('billing/sync', { body: {} }); await refreshBilling(); toast('Status atualizado.'); }
      if (action === 'copy-pix') { const input = view.querySelector(`#pix-${id}`); try { await navigator.clipboard.writeText(input.value); toast('Código Pix copiado.'); } catch { input.focus(); input.select(); toast('Selecione e copie o código Pix.'); } }
      if (action === 'cancel' || action === 'revoke-token') {
        const revoke = action === 'revoke-token';
        const box = modal(revoke ? 'Revogar token' : 'Cancelar renovação', `<p>${revoke ? 'Este token deixará de liberar acesso para todas as contas que o resgataram. Assinaturas pagas continuam válidas.' : 'As próximas cobranças automáticas serão interrompidas. O acesso permanece até o fim do período já pago.'}</p><form><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">${revoke ? 'Revogar token' : 'Confirmar cancelamento'}</button><button class="btn" type="button" data-cancel>Voltar</button></div></form>`);
        formHandler(box, () => api(revoke ? `billing/admin/tokens/${id}/revoke` : `billing/orders/${id}/cancel`, { body: {} }), async () => { closeModal(); await refreshBilling(); });
      }
      if (action === 'create-token') {
        const box = modal('Gerar token de acesso', `<form>${field('Identificação do token', 'label', '', 'text', 'maxlength="100" placeholder="Ex.: Parceria — Ana"', true)}${select('Produto liberado pelo token', 'product', [['therapy', 'Vortexis Therapy'], ['aesthetics', 'Vortexis Aesthetics'], ['physio', 'Vortexis Physio'], ['nutrition', 'Vortexis Nutrition'], ['dental', 'Vortexis Dental'], ['speech', 'Vortexis Speech'], ['occupational', 'Vortexis Occupational'], ['medical', 'Vortexis Medical'], ['vet', 'Vortexis Vet'], ['management', 'Vortexis Management']])}${select('Tempo de acesso a partir do resgate', 'duration', Object.entries(durationNames))}${field('Limite de contas que podem resgatar', 'max_uses', 1, 'number', 'min="1" max="10000"', true)}${field('Última data para resgate (opcional, UTC)', 'redeem_until', '', 'date')}<p class="muted">O código completo será exibido uma única vez. Revogar o token encerra todos os acessos concedidos por ele.</p><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">Gerar token</button><button class="btn" type="button" data-cancel>Cancelar</button></div></form>`);
        let created;
        formHandler(box, async d => { created = await api('billing/admin/tokens', { body: { ...d, max_uses: Number(d.max_uses) } }); }, () => {
          const result = modal('Token criado', `<p>Copie e guarde este código. Ele não poderá ser consultado novamente.</p><label class="field"><span>Token de acesso</span><textarea readonly rows="3" id="created-token">${h(created.token)}</textarea></label><button class="btn btn--primary" type="button" id="copy-token">Copiar token</button>`);
          result.querySelector('#copy-token').onclick = async () => { const input = result.querySelector('#created-token'); try { await navigator.clipboard.writeText(input.value); toast('Token copiado.'); } catch { input.focus(); input.select(); toast('Selecione e copie o token.'); } };
          window.dispatchEvent(new Event('refresh-view'));
        });
      }
    } catch (e) { toast(e.message, true); } finally { btn.disabled = false; }
  }));
}

// Monte seu plano: seleção livre dos sistemas, mensal ou anual, resumo imediato, conta, aceite e checkout.
// O navegador só estima: o servidor recalcula tudo (catálogo vigente, política e validade) e emite o orçamento.
const API = new URL('../api/clinic.php', location.href);
const main = document.querySelector('#conteudo');
const S = { csrf: '', catalog: null, selected: new Set(), period: 'monthly', me: null, logged: false, server: null, mode: 'new', subId: null, rev: 0 };
const brl = c => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const pct = bp => `${(bp / 100).toLocaleString('pt-BR', { maximumFractionDigits: 2 })}%`;
const h = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const date = v => v ? new Date(v.replace(' ', 'T') + 'Z').toLocaleDateString('pt-BR') : '—';
const STATUS = { pending: 'Aguardando pagamento', active: 'Ativa', past_due: 'Pagamento em atraso', cancel_scheduled: 'Cancelamento agendado', expired: 'Expirada', refunded: 'Estornada', canceled: 'Cancelada' };
const INV = { pending: 'Aberta', paid: 'Paga', failed: 'Recusada', refunded: 'Estornada', canceled: 'Cancelada', expired: 'Expirada' };

class ApiError extends Error { constructor(m, code, status) { super(m); this.code = code; this.status = status; } }
async function api(route, body) {
  const url = new URL(API); url.searchParams.set('r', route);
  const res = await fetch(url, { method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': S.csrf, ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let data; try { data = await res.json(); } catch { throw new ApiError('O servidor não respondeu. Tente novamente.', 'server', res.status); }
  if (!res.ok || !data.ok) throw new ApiError(data.error?.message || 'Não foi possível concluir.', data.error?.code, res.status);
  if (data.data?.csrf) S.csrf = data.data.csrf;
  return data.data;
}
function toast(msg, error = false) { const t = document.querySelector('.pl-toast'); t.textContent = msg; t.hidden = false; t.classList.toggle('is-error', error); clearTimeout(toast.t); toast.t = setTimeout(() => { t.hidden = true; }, 4500); }

// ---------- Estimativa local (mesma fórmula do servidor, inteiros em centavos) ----------
const rdiv = (a, b) => Math.floor((2 * a + b) / (2 * b));
function estimate() {
  const items = S.catalog.items.filter(i => S.selected.has(i.product));
  if (!items.length) return null;
  const pol = S.catalog.policy; const months = S.period === 'annual' ? 12 : 1;
  const sum = items.reduce((a, i) => a + i.monthly_cents, 0); const qty = items.filter(i => i.eligible).length;
  const d = (pol.tiers.find(t => qty >= t.min_qty && qty <= t.max_qty) || { discount_bp: 0 }).discount_bp; const a = S.period === 'annual' ? pol.annual_bp : 0;
  const list = sum * months; const afterCombo = rdiv(list * (10000 - d), 10000);
  const total = S.period === 'annual' ? rdiv(list * (10000 - d) * (10000 - a), 100000000) : afterCombo;
  return { items_count: items.length, subtotal_cents: sum, list_cents: list, combo_bp: d, annual_bp: a, combo_discount_cents: list - afterCombo, annual_discount_cents: afterCombo - total, total_cents: total, savings_cents: list - total, monthly_equivalent_cents: rdiv(total, months), period: S.period, months };
}
let serverTimer;
function confirmServer() {
  clearTimeout(serverTimer); const rev = ++S.rev; S.server = null;
  if (!S.selected.size) return;
  serverTimer = setTimeout(async () => { try { const r = await api('plans/estimate', { products: [...S.selected], period: S.period }); if (rev === S.rev) { S.server = r; paintSummary(); } } catch (e) { if (rev === S.rev) toast(e.message, true); } }, 250);
}

function summaryRows(e) {
  const monthly = e.period === 'monthly';
  return `<dl class="pl-sum">
    <div><dt>${e.items_count} ${e.items_count === 1 ? 'sistema' : 'sistemas'} · ${monthly ? 'mensal' : '12 meses'}</dt><dd>${brl(e.list_cents)}</dd></div>
    <div class="${e.combo_bp ? '' : 'is-muted'}"><dt>Desconto por combinação${e.combo_bp ? ` (${pct(e.combo_bp)})` : ''}</dt><dd>${e.combo_bp ? '− ' + brl(e.combo_discount_cents) : '—'}</dd></div>
    ${monthly ? '' : `<div><dt>Desconto anual (${pct(e.annual_bp)})</dt><dd>− ${brl(e.annual_discount_cents)}</dd></div>`}
    <div class="pl-sum__total"><dt>Total ${monthly ? 'cobrado por mês' : 'cobrado a cada 12 meses'}</dt><dd>${brl(e.total_cents)}</dd></div>
  </dl>${monthly ? '' : `<p class="pl-equiv">Equivale a ${brl(e.monthly_equivalent_cents)}/mês — referência, não é cobrança mensal.</p>`}${e.savings_cents ? `<p class="pl-save">Economia de ${brl(e.savings_cents)} ${monthly ? 'por mês' : 'por ano'} frente aos preços individuais.</p>` : ''}`;
}

// ---------- Montar ----------
function paintSummary() {
  const box = main.querySelector('[data-summary]'); if (!box) return;
  const e = estimate(); const chosen = S.catalog.items.filter(i => S.selected.has(i.product));
  const srv = S.server && S.server.period === S.period && S.server.items.length === chosen.length ? S.server : null;
  box.innerHTML = `<h2>Resumo</h2><p class="pl-count" aria-live="polite"><strong>${chosen.length}</strong> ${chosen.length === 1 ? 'sistema selecionado' : 'sistemas selecionados'}</p>
    ${chosen.length ? `<ul class="pl-chosen">${chosen.map(i => `<li><span>${h(i.name)}</span><span>${brl(i.monthly_cents)}/mês</span><button type="button" class="pl-remove" data-remove="${h(i.product)}" aria-label="Remover ${h(i.name)}">×</button></li>`).join('')}</ul>${summaryRows(srv || e)}<p class="pl-note">${srv ? 'Valores conferidos no servidor.' : 'Estimativa; os valores são conferidos no servidor.'}</p>` : '<p class="pl-empty">Escolha um ou mais sistemas para ver o valor.</p>'}
    <button class="button button--full" type="button" data-continue ${chosen.length ? '' : 'disabled'}>${S.mode === 'change' ? 'Simular alteração' : 'Continuar'}</button>
    ${S.mode === 'change' ? '<button class="pl-link" type="button" data-cancel-change>Voltar à minha conta</button>' : `<p class="pl-small">Já contratou? <a href="#conta">Acesse sua conta</a>.</p>`}`;
  box.querySelectorAll('[data-remove]').forEach(b => b.onclick = () => { S.selected.delete(b.dataset.remove); syncCards(); paintSummary(); confirmServer(); });
  box.querySelector('[data-continue]').onclick = () => { location.hash = S.mode === 'change' ? 'alterar' : 'resumo'; };
  const cc = box.querySelector('[data-cancel-change]'); if (cc) cc.onclick = () => { S.mode = 'new'; location.hash = 'conta'; };
}
function syncCards() { main.querySelectorAll('[data-product]').forEach(c => { const on = S.selected.has(c.dataset.product); c.setAttribute('aria-pressed', String(on)); c.classList.toggle('is-on', on); }); }
function renderBuild() {
  const c = S.catalog; const pol = c.policy;
  const tiers = pol.tiers.filter(t => t.discount_bp).map(t => `${t.min_qty === t.max_qty ? t.min_qty : t.min_qty + (t.max_qty >= 10 ? ' ou mais' : '–' + t.max_qty)} sistemas: ${pct(t.discount_bp)}`).join(' · ');
  main.innerHTML = `<section class="pl-hero"><p class="eyebrow">${S.mode === 'change' ? 'Alterar plano' : 'Monte seu plano'}</p><h1>Escolha só os sistemas<br><span>que a sua clínica usa.</span></h1>
    <p class="pl-lead">Contrate um ou vários, no plano mensal ou anual. Cada sistema continua com o próprio aplicativo e o próprio login; a assinatura libera só o que for contratado.</p>
    <p class="pl-policy">${h(tiers)}${pol.annual_bp ? ` · Plano anual: mais ${pct(pol.annual_bp)} de desconto, inclusive para um sistema.` : ''}</p></section>
    <div class="pl-layout"><div><div class="pl-period" role="radiogroup" aria-label="Periodicidade"><button type="button" role="radio" data-period="monthly" aria-checked="${S.period === 'monthly'}">Mensal</button><button type="button" role="radio" data-period="annual" aria-checked="${S.period === 'annual'}">Anual${pol.annual_bp ? ` <small>−${pct(pol.annual_bp)}</small>` : ''}</button></div>
    ${c.checkout_available ? '' : '<p class="pl-notice">A contratação online está em preparação. Você já pode montar o plano e falar com a equipe.</p>'}
    <div class="pl-grid">${c.items.map(i => `<button type="button" class="pl-card" data-product="${h(i.product)}" aria-pressed="false" ${i.available ? '' : 'disabled'}><span class="pl-card__check" aria-hidden="true"></span><strong>${h(i.name)}</strong><span class="pl-card__aud">${h(i.audience)}</span><ul>${i.features.map(f => `<li>${h(f)}</li>`).join('')}</ul><span class="pl-card__price">${i.available ? `${brl(i.monthly_cents)}<small>/mês</small>` : 'Preço em definição'}</span></button>`).join('')}</div></div>
    <aside class="pl-summary" data-summary aria-label="Resumo do plano"></aside></div>`;
  main.querySelectorAll('[data-product]').forEach(b => b.onclick = () => { const p = b.dataset.product; S.selected.has(p) ? S.selected.delete(p) : S.selected.add(p); syncCards(); paintSummary(); confirmServer(); });
  main.querySelectorAll('[data-period]').forEach(b => b.onclick = () => { S.period = b.dataset.period; main.querySelectorAll('[data-period]').forEach(x => x.setAttribute('aria-checked', String(x === b))); paintSummary(); confirmServer(); });
  syncCards(); paintSummary(); confirmServer();
}

// ---------- Conta (entrar ou criar) ----------
function authForms(next) {
  return `<section class="pl-panel"><h2>Identifique-se</h2><p>Entre com a conta que você já usa nos sistemas Vortexis ou crie uma conta para a sua organização.</p>
    <div class="pl-tabs" role="tablist"><button type="button" role="tab" aria-selected="true" data-tab="login">Já tenho conta</button><button type="button" role="tab" aria-selected="false" data-tab="register">Criar conta</button></div>
    <form data-login class="pl-form"><label>E-mail<input name="email" type="email" required autocomplete="email"></label><label>Senha<input name="password" type="password" required autocomplete="current-password"></label><p class="pl-error" role="alert" hidden></p><button class="button" type="submit">Entrar e continuar</button></form>
    <form data-register class="pl-form" hidden><label>Seu nome<input name="name" required minlength="2" maxlength="100" autocomplete="name"></label><label>E-mail<input name="email" type="email" required autocomplete="email"></label><label>Senha (mínimo 12 caracteres)<input name="password" type="password" required minlength="12" autocomplete="new-password"></label><p class="pl-error" role="alert" hidden></p><button class="button" type="submit">Criar conta e continuar</button></form></section>`;
}
function bindAuth(next) {
  main.querySelectorAll('[data-tab]').forEach(t => t.onclick = () => { main.querySelectorAll('[data-tab]').forEach(x => x.setAttribute('aria-selected', String(x === t))); main.querySelector('[data-login]').hidden = t.dataset.tab !== 'login'; main.querySelector('[data-register]').hidden = t.dataset.tab !== 'register'; });
  const bind = (sel, route) => { const f = main.querySelector(sel); f.onsubmit = async e => { e.preventDefault(); const err = f.querySelector('.pl-error'); err.hidden = true; const btn = f.querySelector('button'); btn.disabled = true; try { await api(route, Object.fromEntries(new FormData(f))); await loadMe(); await next(); } catch (x) { err.textContent = x.message; err.hidden = false; } finally { btn.disabled = false; } }; };
  bind('[data-login]', 'auth/login'); bind('[data-register]', 'plans/register');
}
async function loadMe() { try { S.me = await api('plans/me'); S.logged = true; } catch (e) { if (e.status === 401) { S.me = null; S.logged = false; } else throw e; } return S.me; }

// ---------- Resumo, aceite e checkout ----------
async function renderReview() {
  if (!S.selected.size) { location.hash = 'montar'; return; }
  if (!S.logged) { main.innerHTML = `<p class="pl-back"><a href="#montar">← Voltar à seleção</a></p>` + authForms(); bindAuth(renderReview); return; }
  const open = S.me?.subscriptions.find(s => ['pending', 'active', 'past_due', 'cancel_scheduled'].includes(s.status));
  if (open) { main.innerHTML = `<section class="pl-panel"><h2>Você já tem uma assinatura</h2><p>${open.status === 'pending' ? 'Há uma contratação aguardando pagamento. Conclua ou cancele em Minha conta.' : 'Para incluir ou remover sistemas, use "Alterar plano" em Minha conta.'}</p><a class="button" href="#conta">Ir para minha conta</a></section>`; return; }
  main.innerHTML = '<p class="pl-loading">Conferindo valores…</p>';
  let q; try { q = await api('plans/quote', { products: [...S.selected], period: S.period }); } catch (e) { main.innerHTML = `<section class="pl-panel"><p class="pl-error">${h(e.message)}</p><a class="button" href="#montar">Revisar seleção</a></section>`; return; }
  const renew = new Date(); renew.setMonth(renew.getMonth() + q.months);
  const courtesy = Object.entries(q.courtesy || {}).filter(([, c]) => c.until);
  main.innerHTML = `<p class="pl-back"><a href="#montar">← Alterar seleção</a></p><div class="pl-layout"><section class="pl-panel"><h1 class="pl-h1">Confirme sua contratação</h1>
    <form data-checkout class="pl-form"><label>Nome da organização (clínica ou profissional)<input name="org_name" required minlength="2" maxlength="160" value="${h(S.me?.user?.name || '')}"></label>
    <label>CPF ou CNPJ (opcional, para a nota)<input name="org_document" inputmode="numeric" maxlength="18"></label><label>E-mail de cobrança<input name="billing_email" type="email" required value="${h(S.me?.user?.email || '')}"></label>
    <div class="pl-terms"><h2>Condições</h2><ul><li><strong>Valor:</strong> ${brl(q.total_cents)} ${q.period === 'annual' ? 'cobrado a cada 12 meses' : 'cobrado a cada mês'}.</li><li><strong>Primeira renovação:</strong> por volta de ${renew.toLocaleDateString('pt-BR')}, contada a partir da confirmação do pagamento.</li><li><strong>Renovação:</strong> ${h(S.catalog.policy.renewal_text)}</li><li><strong>Acesso:</strong> liberado somente depois da confirmação do pagamento, apenas para os sistemas contratados. Cada sistema usa o seu próprio aplicativo.</li><li>Este orçamento vale até ${new Date(q.expires_at.replace(' ', 'T') + 'Z').toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}. Se os preços mudarem antes do pagamento, você verá os valores atualizados.</li></ul>${courtesy.length ? `<p class="pl-notice">Você tem cortesia temporária em ${courtesy.map(([p]) => h(q.items.find(i => i.product === p)?.name || p)).join(', ')}. A cortesia não vira assinatura sozinha; a cobrança acima só acontece se você confirmar.</p>` : ''}
    <label class="pl-check"><input type="checkbox" name="accept" required> Li e aceito o valor, a frequência de cobrança, a renovação e os <a href="../termos-de-uso/" target="_blank" rel="noopener">Termos de Uso</a>.</label></div>
    <p class="pl-error" role="alert" hidden></p><button class="button button--full" type="submit" ${S.catalog.checkout_available ? '' : 'disabled'}>Ir para o pagamento</button>${S.catalog.checkout_available ? '' : '<p class="pl-small">A contratação online está em preparação.</p>'}</form></section>
    <aside class="pl-summary"><h2>Seu plano</h2><ul class="pl-chosen">${q.items.map(i => `<li><span>${h(i.name)}</span><span>${brl(i.monthly_cents)}/mês</span></li>`).join('')}</ul>${summaryRows(q)}<p class="pl-note">Valores calculados no servidor (política ${q.policy_id}).</p></aside></div>`;
  const f = main.querySelector('[data-checkout]');
  f.onsubmit = async e => {
    e.preventDefault(); const err = f.querySelector('.pl-error'); err.hidden = true; const btn = f.querySelector('button[type=submit]'); btn.disabled = true;
    const d = Object.fromEntries(new FormData(f));
    try {
      const r = await api('plans/checkout', { quote_id: q.id, org_name: d.org_name, org_document: d.org_document, billing_email: d.billing_email, accept_terms: f.elements.accept.checked, expected_total_cents: q.total_cents });
      S.selected.clear(); goCheckout(r.checkout_url);
    } catch (x) { err.textContent = x.message; err.hidden = false; btn.disabled = false; if (['prices_changed', 'quote_expired'].includes(x.code)) { S.catalog = await api('plans/catalog'); setTimeout(renderReview, 1500); } }
  };
}
function goCheckout(url) { location.href = /^https:\/\//.test(url) ? url : new URL('../' + url, location.href).href; }

// ---------- Minha conta ----------
async function renderAccount() {
  main.innerHTML = '<p class="pl-loading">Carregando…</p>';
  await loadMe();
  if (!S.logged) { main.innerHTML = authForms(); bindAuth(renderAccount); return; }
  const m = S.me; const sub = m.subscriptions[0];
  const access = m.access.filter(a => a.plan_active || a.environments.length || m.courtesy[a.product]);
  main.innerHTML = `<section class="pl-hero pl-hero--small"><p class="eyebrow">Minha conta</p><h1>${h(m.user.name)}</h1><p class="pl-lead">${h(m.user.email)} · <button type="button" class="pl-link" data-logout>Sair</button></p></section>
    ${sub ? `<section class="pl-panel"><div class="pl-panel__head"><h2>Assinatura</h2><span class="pl-badge pl-badge--${h(sub.status)}">${h(STATUS[sub.status] || sub.status)}</span></div>
      <p>${h(sub.org_name)} · ${sub.period === 'annual' ? 'Anual' : 'Mensal'} · <strong>${brl(sub.amount_cents)}</strong> ${sub.period === 'annual' ? 'a cada 12 meses' : 'por mês'}${sub.current_period_end ? ` · período pago até <strong>${date(sub.current_period_end)}</strong>` : ''}</p>
      ${sub.status === 'cancel_scheduled' ? `<p class="pl-notice">Cancelamento agendado. O acesso continua até ${date(sub.current_period_end)} e não haverá nova cobrança.</p>` : ''}
      ${sub.status === 'past_due' ? '<p class="pl-notice">A renovação ainda não foi paga. Pague a fatura aberta para manter o acesso; os dados não são apagados.</p>' : ''}
      <ul class="pl-chosen">${sub.items.map(i => `<li><span>${h(i.name)}</span><span>${brl(i.amount_cents)}${sub.period === 'annual' ? '/ano' : '/mês'}</span></li>`).join('')}</ul>
      ${sub.scheduled_change ? `<div class="pl-notice">A partir de ${date(sub.scheduled_change.effective_at)}: ${h(sub.scheduled_change.quote.items.map(i => i.name).join(', '))} · ${brl(sub.scheduled_change.quote.total_cents)} ${sub.scheduled_change.quote.period === 'annual' ? 'a cada 12 meses' : 'por mês'}. <button type="button" class="pl-link" data-change-cancel>Desfazer alteração</button></div>` : ''}
      <div class="pl-actions">${['active', 'past_due'].includes(sub.status) ? '<button class="button button--small" type="button" data-change>Alterar plano</button>' : ''}${['active', 'past_due', 'pending'].includes(sub.status) ? `<button class="button button--small pl-secondary" type="button" data-cancel>${sub.status === 'pending' ? 'Cancelar contratação' : 'Cancelar assinatura'}</button>` : ''}${sub.status === 'cancel_scheduled' ? '<button class="button button--small" type="button" data-resume>Manter assinatura</button>' : ''}${['expired', 'refunded', 'canceled'].includes(sub.status) ? '<a class="button button--small" href="#montar">Contratar novamente</a>' : ''}</div>
      <h3>Faturas</h3><div class="pl-table"><table><thead><tr><th>Tipo</th><th>Valor</th><th>Situação</th><th>Período coberto</th><th></th></tr></thead><tbody>${sub.invoices.map(i => `<tr><td>${i.kind === 'initial' ? 'Contratação' : 'Renovação'}</td><td>${brl(i.amount_cents)}</td><td>${h(INV[i.status] || i.status)}</td><td>${i.covered_start ? `${date(i.covered_start)} a ${date(i.covered_end)}` : i.kind === 'renewal' ? 'a partir de ' + date(i.due_at) : '—'}</td><td>${i.can_pay ? `<button class="button button--small" type="button" data-pay="${h(i.id)}">Pagar</button> ` : ''}${['pending', 'failed'].includes(i.status) ? `<button class="pl-link" type="button" data-sync="${h(i.id)}">Atualizar status</button>` : ''}</td></tr>`).join('')}</tbody></table></div></section>`
    : `<section class="pl-panel"><h2>Nenhuma assinatura</h2><p>Monte um plano com os sistemas que você usa.</p><a class="button" href="#montar">Monte seu plano</a></section>`}
    <section class="pl-panel"><h2>Sistemas liberados</h2><p class="pl-small">É o acesso que o servidor concede agora. Cada sistema abre no próprio aplicativo; ao abrir pela primeira vez, crie o ambiente da clínica.</p>
      ${access.length ? `<ul class="pl-access">${access.map(a => `<li><div><strong>${h(a.name)}</strong><small>${a.plan_active ? `Plano até ${date(a.plan_until)}` : m.courtesy[a.product] ? (m.courtesy[a.product].lifetime ? 'Cortesia vitalícia' : `Cortesia até ${date(m.courtesy[a.product].until)}`) : 'Sem acesso pelo plano'}${a.environments.length ? ' · ' + a.environments.map(e => h(e.name) + (e.bound ? ' (no plano)' : '')).join(', ') : ''}</small></div>${a.plan_active || m.courtesy[a.product] ? `<a class="button button--small" href="../${h(a.launch)}">Abrir</a>` : ''}</li>`).join('')}</ul>` : '<p>Nenhum sistema liberado ainda.</p>'}</section>`;
  const on = (sel, fn) => main.querySelectorAll(sel).forEach(b => b.onclick = async () => { b.disabled = true; try { await fn(b); } catch (e) { toast(e.message, true); } finally { b.disabled = false; } });
  on('[data-logout]', async () => { await api('plans/logout', {}); S.logged = false; S.me = null; renderAccount(); });
  on('[data-pay]', async b => { const r = await api(`plans/invoices/${b.dataset.pay}/pay`, {}); goCheckout(r.checkout_url); });
  on('[data-sync]', async b => { S.me = await api(`plans/invoices/${b.dataset.sync}/sync`, {}); toast('Status atualizado.'); renderAccount(); });
  on('[data-cancel]', async () => { if (!confirm(sub.status === 'pending' ? 'Cancelar esta contratação?' : `Cancelar a assinatura? O acesso continua até ${date(sub.current_period_end)} e não haverá nova cobrança.`)) return; await api(`plans/subscriptions/${sub.id}/cancel`, {}); toast('Cancelamento registrado.'); renderAccount(); });
  on('[data-resume]', async () => { await api(`plans/subscriptions/${sub.id}/resume`, {}); toast('Assinatura mantida.'); renderAccount(); });
  on('[data-change-cancel]', async () => { await api(`plans/subscriptions/${sub.id}/change/cancel`, {}); toast('Alteração desfeita.'); renderAccount(); });
  on('[data-change]', async () => { S.mode = 'change'; S.subId = sub.id; S.selected = new Set(sub.items.map(i => i.product)); S.period = sub.period; location.hash = 'montar'; });
}
async function renderChange() {
  if (S.mode !== 'change' || !S.subId) { location.hash = 'conta'; return; }
  main.innerHTML = '<p class="pl-loading">Simulando…</p>';
  let q; try { q = await api(`plans/subscriptions/${S.subId}/change/simulate`, { products: [...S.selected], period: S.period }); } catch (e) { main.innerHTML = `<section class="pl-panel"><p class="pl-error">${h(e.message)}</p><a class="button" href="#montar">Revisar seleção</a></section>`; return; }
  const names = slugs => slugs.map(p => q.items.find(i => i.product === p)?.name || S.catalog.items.find(i => i.product === p)?.name || p).join(', ');
  main.innerHTML = `<p class="pl-back"><a href="#montar">← Alterar seleção</a></p><div class="pl-layout"><section class="pl-panel"><h1 class="pl-h1">Simulação da alteração</h1>
    <ul class="pl-diff">${q.added.length ? `<li>Inclui: <strong>${h(names(q.added))}</strong></li>` : ''}${q.removed.length ? `<li>Remove: <strong>${h(names(q.removed))}</strong> (liberado até o fim do período pago)</li>` : ''}${q.period !== q.current_period ? `<li>Periodicidade: <strong>${q.period === 'annual' ? 'anual' : 'mensal'}</strong></li>` : ''}</ul>
    <p>Hoje: ${brl(q.current_amount_cents)} ${q.current_period === 'annual' ? 'a cada 12 meses' : 'por mês'}. A partir de <strong>${date(q.effective_at)}</strong>: <strong>${brl(q.total_cents)}</strong> ${q.period === 'annual' ? 'a cada 12 meses' : 'por mês'}.</p><p class="pl-notice">${h(q.note)}</p>
    <form data-change-form class="pl-form"><label class="pl-check"><input type="checkbox" name="accept" required> Confirmo a alteração e o novo valor a partir do próximo ciclo.</label><p class="pl-error" role="alert" hidden></p><button class="button" type="submit">Agendar alteração</button></form></section>
    <aside class="pl-summary"><h2>Novo plano</h2><ul class="pl-chosen">${q.items.map(i => `<li><span>${h(i.name)}</span><span>${brl(i.monthly_cents)}/mês</span></li>`).join('')}</ul>${summaryRows(q)}</aside></div>`;
  const f = main.querySelector('[data-change-form]');
  f.onsubmit = async e => { e.preventDefault(); const err = f.querySelector('.pl-error'); err.hidden = true; try { await api(`plans/subscriptions/${S.subId}/change`, { quote_id: q.id, accept: f.elements.accept.checked, expected_total_cents: q.total_cents }); S.mode = 'new'; toast('Alteração agendada para o próximo ciclo.'); location.hash = 'conta'; } catch (x) { err.textContent = x.message; err.hidden = false; } };
}

async function route() {
  const r = location.hash.slice(1) || 'montar';
  document.querySelectorAll('.pl-nav a').forEach(a => a.classList.toggle('is-active', a.hash === '#' + (r === 'resumo' || r === 'alterar' ? 'montar' : r)));
  try {
    if (r === 'conta') await renderAccount();
    else if (r === 'resumo') await renderReview();
    else if (r === 'alterar') await renderChange();
    else renderBuild();
  } catch (e) { main.innerHTML = `<section class="pl-panel"><p class="pl-error">${h(e.message)}</p><button class="button" type="button" onclick="location.reload()">Tentar novamente</button></section>`; }
  main.focus({ preventScroll: true });
}
async function boot() {
  document.querySelectorAll('[data-year]').forEach(n => { n.textContent = new Date().getFullYear(); });
  try { S.csrf = (await api('auth/session')).csrf; S.catalog = await api('plans/catalog'); await loadMe(); }
  catch (e) { main.innerHTML = `<section class="pl-panel"><p class="pl-error">${h(e.message)}</p></section>`; return; }
  const q = new URLSearchParams(location.search).get('sistemas'); if (q) q.split(',').forEach(p => { if (S.catalog.items.some(i => i.product === p && i.available)) S.selected.add(p); });
  window.addEventListener('hashchange', route); route();
}
boot();

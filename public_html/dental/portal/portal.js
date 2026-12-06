// Portal do paciente do Vortexis Dental (paciente ou responsável legal).
// Mostra apenas horários, orçamentos apresentados e documentos liberados pela clínica. Nada é salvo no navegador.
const endpoint = new URL('../../api/dental.php', import.meta.url);
const central = new URL('../../api/clinic.php', import.meta.url);
const root = document.querySelector('#portal');
let csrf = ''; let tab = 'horarios';
const h = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const tz = 'America/Sao_Paulo';
const dt = v => v ? new Date(v.replace(' ', 'T') + 'Z').toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short', timeZone: tz }) : '—';
const dLabel = v => v ? v.split('-').reverse().join('/') : '—';
const todayISO = () => new Date().toLocaleDateString('en-CA', { timeZone: tz });
function toast(msg, error = false) { const el = document.querySelector('#toast'); el.textContent = msg; el.classList.toggle('toast--error', error); el.hidden = false; clearTimeout(toast.t); toast.t = setTimeout(() => { el.hidden = true; }, 5000); }
async function api(route, body = null, isCentral = false) {
  const url = new URL(isCentral ? central : endpoint); url.searchParams.set('r', route);
  const r = await fetch(url, { method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
  const type = r.headers.get('content-type') || ''; if (!type.includes('application/json')) throw new Error('Servidor indisponível.');
  const j = await r.json(); if (j.data?.csrf) csrf = j.data.csrf;
  if (!r.ok || !j.ok) { const e = new Error(j.error?.message || 'Não foi possível concluir.'); e.code = j.error?.code; throw e; }
  return j.data;
}
function bindForm(form, run) {
  form.addEventListener('submit', async e => { e.preventDefault(); const err = form.querySelector('.form-error'); err.hidden = true; const btn = form.querySelector('button[type=submit]'); btn.disabled = true;
    try { await run(Object.fromEntries(new FormData(form)), form); } catch (x) { err.textContent = x.message; err.hidden = false; } finally { btn.disabled = false; } });
}
const fieldHtml = (label, name, type = 'text', extra = '') => `<label class="field"><span>${h(label)}</span><input name="${name}" type="${type}" ${extra}></label>`;

const money = v => Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const PURPOSE = { consulta: 'Consulta', procedimento: 'Procedimento', retorno: 'Retorno', manutencao: 'Manutenção ortodôntica', urgencia: 'Urgência' };
const STATUS = { scheduled: 'Agendado', confirmed: 'Confirmado', completed: 'Realizado' };
function activateScreen(token) {
  root.innerHTML = `<section class="np-card np-auth"><h2>Ative seu acesso</h2><p class="muted">Crie uma senha pessoal para acessar horários, orçamentos e documentos liberados pela clínica. O convite vale uma única vez.</p><form>${fieldHtml('Nova senha (mínimo 12 caracteres)', 'password', 'password', 'minlength="12" maxlength="72" autocomplete="new-password" required')}${fieldHtml('Confirme a senha', 'confirm', 'password', 'minlength="12" maxlength="72" autocomplete="new-password" required')}<p class="form-error" role="alert" hidden></p><button class="btn btn--primary" type="submit">Ativar acesso</button></form></section>`;
  bindForm(root.querySelector('form'), async d => { if (d.password !== d.confirm) throw new Error('As senhas não conferem.'); await api('portal/activate', { token, password: d.password }); toast('Acesso ativado.'); await home(); });
}
function loginScreen(message = '') {
  root.innerHTML = `<section class="np-card np-auth"><h2>Entrar no portal</h2><p class="muted">Use o e-mail cadastrado pela clínica e a senha que você criou no convite.</p>${message ? `<p class="notice">${h(message)}</p>` : ''}<form>${fieldHtml('E-mail', 'email', 'email', 'maxlength="254" autocomplete="username" required')}${fieldHtml('Senha', 'password', 'password', 'maxlength="72" autocomplete="current-password" required')}<div data-choose hidden></div><p class="form-error" role="alert" hidden></p><button class="btn btn--primary" type="submit">Entrar</button></form><p class="small muted">Esqueceu a senha? Peça um novo convite à sua clínica.</p></section>`;
  bindForm(root.querySelector('form'), async (d, f) => {
    const r = await api('portal/login', { email: d.email, password: d.password, account_id: d.account_id || null });
    if (r.choose) { const box = f.querySelector('[data-choose]'); box.hidden = false; box.innerHTML = `<label class="field"><span>Escolha a clínica</span><select name="account_id">${r.choose.map(c => `<option value="${c.account_id}">${h(c.clinic)}</option>`).join('')}</select></label>`; return; }
    await home();
  });
}
async function download(route, name) {
  const url = new URL(endpoint); url.searchParams.set('r', route);
  const r = await fetch(url, { credentials: 'same-origin', cache: 'no-store' }); if (!r.ok) throw new Error('Arquivo indisponível.');
  const blob = await r.blob(); const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 4000);
}
async function home() {
  let me; try { me = await api('portal/me'); } catch (e) { if (e.code === 'unauthenticated') return loginScreen(e.message === 'Entre no portal para continuar.' ? '' : e.message); throw e; }
  const tabs = [['horarios', 'Horários'], ['orcamentos', 'Orçamentos'], ['documentos', 'Documentos e orientações']];
  const who = me.holder === 'representative' ? `Acesso de ${h(me.representative_name)}${me.relation ? ' (' + h(me.relation) + ')' : ''} · paciente ${h(me.name)}` : h(me.clinic);
  root.innerHTML = `<section class="np-card"><div class="page-head"><div><h1>Olá, ${h((me.holder === 'representative' ? me.representative_name : me.name).split(' ')[0])}.</h1><p class="muted">${who}${me.holder === 'representative' ? ' · ' + h(me.clinic) : ''}</p></div><button class="btn" type="button" data-logout>Sair</button></div><nav class="np-tabs" aria-label="Seções do portal">${tabs.map(([k, l]) => `<button type="button" data-tab="${k}" class="btn btn--small" aria-pressed="${tab === k}">${l}</button>`).join('')}</nav></section><div data-content></div>`;
  root.querySelector('[data-logout]').onclick = async () => { await api('portal/logout', {}); loginScreen('Você saiu do portal.'); };
  root.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => { tab = b.dataset.tab; home(); });
  const box = root.querySelector('[data-content]');
  try {
    if (tab === 'horarios') { const r = await api('portal/appointments'); box.innerHTML = `<section class="np-card"><h2>Horários</h2>${r.items.length ? `<ul class="np-list">${r.items.map(a => `<li><strong>${h(dt(a.start_at))}</strong> · ${h(PURPOSE[a.purpose] || 'Atendimento')}${a.procedure_name ? ' · ' + h(a.procedure_name) : ''} · ${h(a.professional_name)} <small class="muted">${h(STATUS[a.status] || a.status)}</small></li>`).join('')}</ul>` : '<p class="muted">Nenhum horário recente ou futuro.</p>'}<p class="small muted">Para remarcar ou cancelar, fale com a clínica.</p></section>`; }
    if (tab === 'orcamentos') { const r = await api('portal/quotes'); box.innerHTML = `<section class="np-card"><h2>Orçamentos</h2>${r.items.length ? `<ul class="np-list">${r.items.map(q => `<li><strong>Orçamento nº ${q.number}</strong> · ${h(q.title || '')} · ${h(money(Number(q.subtotal) - Number(q.discount)))} <small class="muted">${h(q.status_label)} · válido até ${h(dLabel(q.valid_until))}${q.accepted_total !== null ? ' · aceito ' + h(money(q.accepted_total)) : ''}</small>${q.payment_terms ? `<small class="muted"> · ${h(q.payment_terms)}</small>` : ''} <button class="btn btn--small" type="button" data-quote="${q.id}" data-n="${q.number}">PDF</button></li>`).join('')}</ul>` : '<p class="muted">Nenhum orçamento disponível.</p>'}<p class="small muted">O aceite é registrado pela clínica. Dúvidas sobre o tratamento devem ser esclarecidas com o dentista.</p></section>`; }
    if (tab === 'documentos') { const r = await api('portal/documents'); box.innerHTML = `<section class="np-card"><h2>Documentos e orientações</h2>${r.items.length ? `<ul class="np-list">${r.items.map(d => `<li><strong>${h(d.title)}</strong> <small class="muted">liberado em ${h(dt(d.portal_released_at))}</small> <button class="btn btn--small" type="button" data-doc="${d.id}">Baixar PDF</button></li>`).join('')}</ul>` : '<p class="muted">Nenhum documento liberado.</p>'}</section>`; }
    box.querySelectorAll('[data-quote]').forEach(b => b.onclick = () => download(`portal/quotes/${b.dataset.quote}/pdf`, `orcamento-${b.dataset.n}.pdf`).catch(e => toast(e.message, true)));
    box.querySelectorAll('[data-doc]').forEach(b => b.onclick = () => download(`portal/documents/${b.dataset.doc}/pdf`, `documento-${b.dataset.doc}.pdf`).catch(e => toast(e.message, true)));
  } catch (e) { box.innerHTML = `<p class="notice notice--error">${h(e.message)}</p>`; }
}
async function boot() {
  try { const s = await api('auth/session', null, true); csrf = s.csrf; } catch { root.innerHTML = '<p class="notice notice--error">O portal está indisponível no momento.</p>'; return; }
  const m = location.hash.match(/convite=([a-f0-9]{20,128})/);
  if (m) { history.replaceState(null, '', location.pathname); return activateScreen(m[1]); }
  await home();
}
boot();

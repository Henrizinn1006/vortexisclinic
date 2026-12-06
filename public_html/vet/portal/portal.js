// Portal do tutor do Vortexis Vet.
// Mostra apenas os animais com vínculo vigente e autorização, e só as áreas do escopo de cada vínculo: agenda, carteira de vacinação, documentos liberados e pedidos de retorno. Nada é salvo no navegador.
const endpoint = new URL('../../api/vet.php', import.meta.url);
const central = new URL('../../api/clinic.php', import.meta.url);
const root = document.querySelector('#portal');
let csrf = ''; let tab = 'horarios'; let animalId = 0;
const h = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const tz = 'America/Sao_Paulo';
const dt = v => v ? new Date(v.replace(' ', 'T') + 'Z').toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short', timeZone: tz }) : '—';
const dLabel = v => v ? v.split('-').reverse().join('/') : '—';
const todayISO = () => new Date().toLocaleDateString('en-CA', { timeZone: tz });
function toast(msg, error = false) { const el = document.querySelector('#toast'); el.textContent = msg; el.classList.toggle('toast--error', error); el.hidden = false; clearTimeout(toast.t); toast.t = setTimeout(() => { el.hidden = true; }, 5000); }
async function api(route, body = null, isCentral = false) {
  const [path, qs] = route.split('?'); const url = new URL(isCentral ? central : endpoint); url.searchParams.set('r', path); new URLSearchParams(qs || '').forEach((v, k) => url.searchParams.set(k, v));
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

const PREV = { vaccine: 'Vacina', deworming: 'Vermifugação', ectoparasite: 'Controle de ectoparasitas', other: 'Outro preventivo' };
const STATUS = { scheduled: 'Agendado', confirmed: 'Confirmado', completed: 'Concluído' };
const RET = { open: 'Aguardando a clínica', scheduled: 'Agendado', declined: 'Não agendado', canceled: 'Cancelado' };
function activateScreen(token) {
  root.innerHTML = `<section class="np-card np-auth"><h2>Ative seu acesso</h2><p class="muted">Crie uma senha pessoal para acompanhar horários, a carteira de vacinação e os documentos liberados pela clínica para os seus animais. O convite vale uma única vez.</p><form>${fieldHtml('Nova senha (mínimo 12 caracteres)', 'password', 'password', 'minlength="12" maxlength="72" autocomplete="new-password" required')}${fieldHtml('Confirme a senha', 'confirm', 'password', 'minlength="12" maxlength="72" autocomplete="new-password" required')}<p class="form-error" role="alert" hidden></p><button class="btn btn--primary" type="submit">Ativar acesso</button></form></section>`;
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
  if (!me.animals.some(a => a.id === animalId)) animalId = me.animals[0]?.id || 0;
  const pet = me.animals.find(a => a.id === animalId);
  const all = [['horarios', 'Agenda', 'schedule'], ['vacinas', 'Vacinas', 'vaccines'], ['documentos', 'Documentos', 'documents'], ['retornos', 'Pedir retorno', 'returns']];
  const tabs = pet ? all.filter(t => pet.scope.includes(t[2])) : []; if (!tabs.some(t => t[0] === tab)) tab = tabs[0]?.[0] || '';
  root.innerHTML = `<section class="np-card"><div class="page-head"><div><h1>Olá, ${h(me.tutor_name.split(' ')[0])}.</h1><p class="muted">${h(me.clinic)}</p></div><button class="btn" type="button" data-logout>Sair</button></div>
    ${me.animals.length > 1 ? `<label class="field"><span>Animal</span><select data-animal>${me.animals.map(a => `<option value="${a.id}" ${a.id === animalId ? 'selected' : ''}>${h(a.name)} · ${h(a.species)}</option>`).join('')}</select></label>` : pet ? `<p><strong>${h(pet.name)}</strong> · ${h(pet.species)}</p>` : ''}
    <nav class="np-tabs" aria-label="Seções do portal">${tabs.map(([k, l]) => `<button type="button" data-tab="${k}" class="btn btn--small" aria-pressed="${tab === k}">${h(l)}</button>`).join('')}</nav></section><div data-content></div>`;
  root.querySelector('[data-logout]').onclick = async () => { await api('portal/logout', {}); loginScreen('Você saiu do portal.'); };
  root.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => { tab = b.dataset.tab; home(); });
  const sel = root.querySelector('[data-animal]'); if (sel) sel.onchange = () => { animalId = Number(sel.value); home(); };
  const box = root.querySelector('[data-content]');
  if (!pet) { box.innerHTML = '<p class="notice">Nenhum animal liberado para este acesso no momento. Fale com a clínica.</p>'; return; }
  if (!tabs.length) { box.innerHTML = '<p class="notice">Este acesso ainda não tem áreas liberadas para este animal. Fale com a clínica.</p>'; return; }
  const q = r => `${r}?animal_id=${animalId}`;
  try {
    if (tab === 'horarios') { const r = await api(q('portal/appointments')); box.innerHTML = `<section class="np-card"><h2>Agenda de ${h(pet.name)}</h2>${r.items.length ? `<ul class="np-list">${r.items.map(a => `<li><strong>${h(dt(a.start_at))}</strong> · ${h(a.service_name || 'Atendimento')} · ${h(a.professional_name)} <small class="muted">${h(STATUS[a.status] || a.status)}</small></li>`).join('')}</ul>` : '<p class="muted">Nenhum horário recente ou futuro.</p>'}</section>`; }
    if (tab === 'vacinas') { const r = await api(q('portal/vaccines')); box.innerHTML = `<section class="np-card"><h2>Carteira de vacinação e preventivos</h2><p class="small muted">Datas previstas são definidas pelo veterinário. Em caso de dúvida, fale com a clínica.</p>${r.items.length ? `<ul class="np-list">${r.items.map(v => `<li><strong>${h(PREV[v.category] || v.category)} · ${h(v.name)}</strong> ${v.status === 'applied' ? `aplicada em ${h(dLabel(v.applied_on))}${v.lot ? ` · lote ${h(v.lot)}` : ''}${v.manufacturer ? ` · ${h(v.manufacturer)}` : ''}${v.next_due_on ? ` <small class="muted">próxima: ${h(dLabel(v.next_due_on))}</small>` : ''}` : `<span class="badge">prevista para ${h(dLabel(v.planned_on))}</span>${v.planned_on < todayISO() ? ' <small class="muted">data passada — fale com a clínica</small>' : ''}`}</li>`).join('')}</ul>` : '<p class="muted">Nenhum registro na carteira.</p>'}</section>`; }
    if (tab === 'retornos') {
      const r = await api(q('portal/returns')); const open = r.items.some(x => x.status === 'open');
      box.innerHTML = `<section class="np-card"><h2>Pedido de retorno</h2>${open ? '<p class="notice">Você já tem um pedido aguardando a clínica.</p>' : `<form data-return><label class="field"><span>Preferência de dia e horário *</span><input name="preference" maxlength="300" minlength="3" required placeholder="Ex.: manhãs, de terça a quinta"></label><p class="small muted">Não escreva sintomas aqui. Em emergência, ligue para a clínica.</p><p class="form-error" role="alert" hidden></p><button class="btn btn--primary" type="submit">Enviar pedido</button></form>`}${r.items.length ? `<h3>Pedidos anteriores</h3><ul class="np-list">${r.items.map(x => `<li>${h(dt(x.created_at))} · ${h(x.preference)} <small class="muted">${h(RET[x.status] || x.status)}${x.start_at ? ' · ' + h(dt(x.start_at)) : ''}</small></li>`).join('')}</ul>` : ''}</section>`;
      const f = box.querySelector('form[data-return]'); if (f) bindForm(f, async d => { await api('portal/returns', { animal_id: animalId, preference: d.preference }); toast('Pedido enviado.'); await home(); });
    }
    if (tab === 'documentos') { const r = await api(q('portal/documents')); box.innerHTML = `<section class="np-card"><h2>Documentos liberados pelo veterinário</h2>${r.items.length ? `<ul class="np-list">${r.items.map(d => `<li><strong>${h(d.title)}</strong> <small class="muted">liberado em ${h(dt(d.portal_released_at))}</small> <button class="btn btn--small" type="button" data-doc="${d.id}">Baixar PDF</button></li>`).join('')}</ul>` : '<p class="muted">Nenhum documento liberado.</p>'}<p class="small muted">Documentos impressos para assinatura manuscrita, com código de verificação. Não têm assinatura digital certificada.</p></section>`;
      box.querySelectorAll('[data-doc]').forEach(b => b.onclick = async () => { b.disabled = true; try { await download(`portal/documents/${b.dataset.doc}/pdf`, `documento-${b.dataset.doc}.pdf`); } catch (e) { toast(e.message, true); } finally { b.disabled = false; } }); }
  } catch (e) { box.innerHTML = `<p class="notice notice--error">${h(e.message)}</p>`; }
}
async function boot() {
  try { const s = await api('auth/session', null, true); csrf = s.csrf; } catch { root.innerHTML = '<p class="notice notice--error">O portal está indisponível no momento.</p>'; return; }
  const m = location.hash.match(/convite=([a-f0-9]{20,128})/);
  if (m) { history.replaceState(null, '', location.pathname); return activateScreen(m[1]); }
  await home();
}
boot();

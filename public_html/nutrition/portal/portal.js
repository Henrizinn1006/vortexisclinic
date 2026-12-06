// Portal do paciente do Vortexis Nutrition. Mostra apenas planos publicados, orientações e as próprias consultas.
// Nada é salvo no navegador; tudo o que o paciente envia fica marcado como autorrelato.
const endpoint = new URL('../../api/nutrition.php', import.meta.url);
const central = new URL('../../api/clinic.php', import.meta.url);
const root = document.querySelector('#portal');
let csrf = ''; let tab = 'planos';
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

function activateScreen(token) {
  root.innerHTML = `<section class="np-card np-auth"><h2>Ative seu acesso</h2><p class="muted">Crie uma senha pessoal para acessar seus planos alimentares. O convite vale uma única vez.</p><form>${fieldHtml('Nova senha (mínimo 12 caracteres)', 'password', 'password', 'minlength="12" maxlength="72" autocomplete="new-password" required')}${fieldHtml('Repita a senha', 'confirm', 'password', 'minlength="12" maxlength="72" autocomplete="new-password" required')}<p class="form-error" role="alert" hidden></p><button class="btn btn--primary" type="submit">Ativar acesso</button></form></section>`;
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
async function home() {
  let me; try { me = await api('portal/me'); } catch (e) { if (e.code === 'unauthenticated') return loginScreen(e.message === 'Entre no portal para continuar.' ? '' : e.message); throw e; }
  const tabs = [['planos', 'Planos alimentares'], ['consultas', 'Minhas consultas'], ['registros', 'Enviar registros']];
  root.innerHTML = `<section class="np-card"><div class="page-head"><div><h1>Olá, ${h(me.name.split(' ')[0])}.</h1><p class="muted">${h(me.clinic)}</p></div><button class="btn" type="button" data-logout>Sair</button></div><nav class="np-tabs" aria-label="Seções">${tabs.map(([k, l]) => `<button class="btn" type="button" data-tab="${k}" aria-pressed="${tab === k}">${h(l)}</button>`).join('')}</nav></section><div data-content><p class="muted">Carregando…</p></div>`;
  root.querySelector('[data-logout]').onclick = async () => { await api('portal/logout', {}); loginScreen('Você saiu do portal.'); };
  root.querySelectorAll('[data-tab]').forEach(b => b.onclick = () => { tab = b.dataset.tab; home(); });
  const box = root.querySelector('[data-content]');
  try {
    if (tab === 'planos') box.innerHTML = me.plans.length ? `<section class="np-card"><h2>Planos publicados</h2><ul class="np-list">${me.plans.map(p => `<li><strong>${h(p.title)}</strong><small class="muted"> · versão ${p.version} · ${h(dt(p.published_at))}</small><div class="actions"><button class="btn btn--small btn--primary" type="button" data-plan="${p.id}">Ver plano</button><a class="btn btn--small" href="${h(new URL(`?r=portal/plans/${p.id}/pdf`, endpoint).href)}" target="_blank" rel="noopener">PDF</a></div></li>`).join('')}</ul></section>` : '<section class="np-card"><p class="muted">Nenhum plano publicado ainda. Ele aparece aqui depois que seu nutricionista revisar e publicar.</p></section>';
    if (tab === 'consultas') { const r = await api('portal/appointments'); box.innerHTML = `<section class="np-card"><h2>Consultas</h2>${r.items.length ? `<ul class="np-list">${r.items.map(a => `<li><strong>${h(dt(a.start_at))}</strong> · ${h(a.service_name || 'Consulta')} com ${h(a.professional_name)}<small class="muted"> · ${a.mode === 'online' ? 'Teleatendimento' : 'Presencial'} · ${{ scheduled: 'Agendada', confirmed: 'Confirmada', completed: 'Realizada' }[a.status]}</small>${a.meeting_url ? `<div><a class="btn btn--small btn--primary" href="${h(a.meeting_url)}" target="_blank" rel="noopener noreferrer">Entrar na sala virtual</a></div>` : ''}</li>`).join('')}</ul>` : '<p class="muted">Nenhuma consulta.</p>'}</section>`; }
    if (tab === 'registros') { const r = await api('portal/entries'); box.innerHTML = entriesHtml(r.items); bindEntries(box); }
    box.querySelectorAll('[data-plan]').forEach(b => b.onclick = () => planView(b.dataset.plan));
  } catch (e) { box.innerHTML = `<p class="notice notice--error">${h(e.message)}</p>`; }
}
async function planView(id) {
  const p = await api(`portal/plans/${id}`); const box = root.querySelector('[data-content]');
  box.innerHTML = `<section class="np-card"><button class="btn btn--small btn--text" type="button" data-back>← Voltar</button><h2>${h(p.title)}</h2><p class="small muted">Versão ${p.version} · publicada em ${h(dt(p.published_at))}</p>${p.meals.map(m => `<h3>${h(m.name)}${m.time ? ' · ' + h(m.time) : ''}</h3>${m.items.map(i => `<div class="np-item"><strong>${h(i.name)}</strong> — ${h(i.amount_label)}${i.preparation ? `<small>${h(i.preparation)}</small>` : ''}${i.notes ? `<small>${h(i.notes)}</small>` : ''}${i.substitutions.length ? `<small>Pode trocar por: ${h(i.substitutions.map(s => `${s.name} (${s.amount_label})`).join('; '))}</small>` : ''}</div>`).join('')}${m.notes ? `<p class="small">${h(m.notes)}</p>` : ''}`).join('')}${p.guidance ? `<h3>Orientações</h3><p class="record-text">${h(p.guidance)}</p>` : ''}<div class="actions"><a class="btn btn--primary" href="${h(new URL(`?r=portal/plans/${p.id}/pdf`, endpoint).href)}" target="_blank" rel="noopener">Baixar PDF</a></div><p class="small muted">Dúvidas sobre o plano? Envie pela aba "Enviar registros" ou fale com seu nutricionista. Não altere quantidades sem orientação.</p></section>`;
  box.querySelector('[data-back]').onclick = () => home();
}
const KIND = { water: 'Água', adherence: 'Adesão ao plano', question: 'Dúvida', measure: 'Medida' };
function entriesHtml(items) {
  const t = todayISO();
  return `<section class="np-card"><h2>Enviar registros</h2><p class="small muted">O que você envia aparece para seu nutricionista como autorrelato. Em caso de sintomas ou urgência, procure atendimento de saúde.</p><div class="np-entry-forms">
    <form data-kind="water"><h3>Água</h3>${fieldHtml('Data', 'entry_on', 'date', `value="${t}" max="${t}" required`)}${fieldHtml('Quantidade (ml)', 'ml', 'number', 'min="1" max="20000" required')}<p class="form-error" role="alert" hidden></p><button class="btn" type="submit">Enviar</button></form>
    <form data-kind="adherence"><h3>Adesão ao plano</h3>${fieldHtml('Data', 'entry_on', 'date', `value="${t}" max="${t}" required`)}<label class="field"><span>Como foi?</span><select name="level"><option value="full">Segui o plano</option><option value="partial">Segui em parte</option><option value="none">Não segui</option></select></label>${fieldHtml('Comentário', 'note', 'text', 'maxlength="1000"')}<p class="form-error" role="alert" hidden></p><button class="btn" type="submit">Enviar</button></form>
    <form data-kind="measure"><h3>Medida em casa</h3>${fieldHtml('Data', 'entry_on', 'date', `value="${t}" max="${t}" required`)}<label class="field"><span>Medida</span><select name="measure"><option value="weight_kg">Peso (kg)</option><option value="waist_cm">Cintura (cm)</option></select></label>${fieldHtml('Valor', 'value', 'text', 'inputmode="decimal" maxlength="7" required')}<p class="form-error" role="alert" hidden></p><button class="btn" type="submit">Enviar</button></form>
    <form data-kind="question"><h3>Dúvida</h3><label class="field"><span>Mensagem</span><textarea name="text" rows="3" minlength="3" maxlength="2000" required></textarea></label><p class="form-error" role="alert" hidden></p><button class="btn" type="submit">Enviar</button></form>
    <form data-kind="diary"><h3>Diário alimentar</h3>${fieldHtml('Data', 'entry_on', 'date', `value="${t}" max="${t}" required`)}${fieldHtml('Horário', 'time', 'time', '')}${fieldHtml('Refeição', 'meal', 'text', 'maxlength="60" placeholder="Ex.: almoço"')}${fieldHtml('O que comeu', 'description', 'text', 'maxlength="300" required')}${fieldHtml('Quantidade', 'quantity', 'text', 'maxlength="80"')}<p class="form-error" role="alert" hidden></p><button class="btn" type="submit">Enviar</button></form>
  </div></section><section class="np-card"><h2>Enviados</h2>${items.length ? `<ul class="np-list">${items.map(e => `<li><strong>${h(KIND[e.kind] || e.kind)}</strong> · ${h(dLabel(e.entry_on))} <span class="np-self">(autorrelato)</span><div>${h(e.kind === 'water' ? `${e.content.ml} ml` : e.kind === 'adherence' ? `${{ full: 'Segui o plano', partial: 'Segui em parte', none: 'Não segui' }[e.content.level]} ${e.content.note || ''}` : e.kind === 'measure' ? `${e.content.measure === 'weight_kg' ? 'Peso' : 'Cintura'}: ${String(e.content.value).replace('.', ',')}` : e.content.text)}</div>${e.answer ? `<div class="notice notice--neutral"><strong>Resposta:</strong> ${h(e.answer)}</div>` : ''}</li>`).join('')}</ul>` : '<p class="muted">Nada enviado ainda.</p>'}</section>`;
}
function bindEntries(box) {
  box.querySelectorAll('form[data-kind]').forEach(f => bindForm(f, async d => {
    const kind = f.dataset.kind; const body = kind === 'diary' ? { kind, entry_on: d.entry_on, entries: [{ time: d.time, meal: d.meal, description: d.description, quantity: d.quantity }] } : { kind, ...d };
    await api('portal/entries', body); toast('Enviado ao nutricionista.'); home();
  }));
}
async function boot() {
  try { const s = await api('auth/session', null, true); csrf = s.csrf; } catch { root.innerHTML = '<p class="notice notice--error">O portal está indisponível no momento.</p>'; return; }
  const m = location.hash.match(/convite=([a-f0-9]{20,128})/);
  if (m) { history.replaceState(null, '', location.pathname); return activateScreen(m[1]); }
  await home();
}
boot();

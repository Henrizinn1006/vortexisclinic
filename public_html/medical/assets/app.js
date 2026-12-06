import { installButton } from './pwa.js';
import { state, api, h, can, toast, icons, errorBox, field, formHandler, closeModal, modal, formFoot, labels, dateLabel, NAV } from './core.js';
import { renderView } from './views.js';
import { mfaScreen } from './medical.js';
import { action } from './actions.js';

const app = document.querySelector('#app'); let loginMode = 'login';
const mobile = window.matchMedia?.('(max-width: 760px)');
state.agendaMode = mobile?.matches ? 'day' : 'week';

function authScreen(message = '') {
  state.user = null; document.title = 'Vortexis Medical | Vortexis Clinic'; closeModal();
  app.innerHTML = `<main class="auth-layout"><section class="auth-story"><a href="../"><img class="wordmark" src="../assets/images/marca-texto-branco.png" width="640" height="119" alt="Vortexis Clinic"></a><div><img class="symbol" src="../assets/images/simbolo.png" width="256" height="249" alt=""><h1>Seu consultório.<br>Seus pacientes.<br><span>Em um só lugar.</span></h1><p>Agenda e recepção, prontuário com consultas, exames, documentos, portal do paciente e financeiro com convênios para clínicas médicas e consultórios.</p></div><a href="../vortexis-medical/">← Conhecer o Vortexis Medical</a></section><section class="auth-content" id="view"><div class="auth-box"><span class="eyebrow">Vortexis Medical</span><h2>${loginMode === 'login' ? 'Bom ter você aqui.' : 'Crie o ambiente da sua clínica.'}</h2><p class="muted">${loginMode === 'login' ? 'Use a mesma conta Vortexis de todos os sistemas.' : 'Um ambiente independente, separado de outras clínicas.'}</p>${state.environment === 'development' ? '<div class="notice">Ambiente local de desenvolvimento. Use somente dados fictícios.</div>' : ''}${message ? errorBox(message) : ''}${state.registration ? `<div class="auth-tabs"><button type="button" data-auth-mode="login" class="${loginMode === 'login' ? 'active' : ''}">Entrar</button><button type="button" data-auth-mode="register" class="${loginMode === 'register' ? 'active' : ''}">Criar conta</button></div>` : ''}<form>${loginMode === 'register' ? field('Seu nome', 'name', '', 'text', 'maxlength="100" autocomplete="name"', true) + field('Nome da clínica ou do seu espaço', 'workspace', '', 'text', 'maxlength="120"', true) : ''}${field('E-mail', 'email', '', 'email', 'autocomplete="email" maxlength="254"', true)}${field('Senha', 'password', '', 'password', `autocomplete="${loginMode === 'login' ? 'current-password' : 'new-password'}" minlength="${loginMode === 'login' ? 1 : 12}" maxlength="72"`, true)}<p class="form-error" role="alert" hidden></p><button class="btn btn--primary btn--wide" type="submit">${loginMode === 'login' ? 'Entrar' : 'Criar ambiente'}</button></form>${installButton()}<p class="small muted auth-help">Sem acesso? Fale com a Vortexis Clinic para receber seu token de ativação.</p></div></section></main>`;
  app.querySelectorAll('[data-auth-mode]').forEach(btn => btn.onclick = () => { loginMode = btn.dataset.authMode; authScreen(); });
  formHandler(app, data => loginMode === 'login' ? api('auth/login', { body: { email: data.email, password: data.password }, central: true }) : api('account/register', { body: data }), async () => { await start(); });
}
async function loadUser() { state.user = await api('me'); return state.user; }
function passwordScreen() {
  app.innerHTML = `<main class="auth-content boot-state" id="view"><div class="auth-box"><span class="eyebrow">Primeiro acesso</span><h2>Defina sua senha pessoal.</h2><p class="muted">A senha inicial foi criada por outra pessoa. Escolha uma nova senha com pelo menos 12 caracteres.</p><form>${field('Senha atual', 'current_password', '', 'password', 'autocomplete="current-password"', true)}${field('Nova senha', 'password', '', 'password', 'autocomplete="new-password" minlength="12" maxlength="72"', true)}<p class="form-error" role="alert" hidden></p><button class="btn btn--primary btn--wide" type="submit">Salvar senha</button></form></div></main>`;
  formHandler(app, data => api('account/password', { body: data }), async () => { toast('Senha atualizada.'); await start(); });
}
function workspaceScreen(message = '') {
  const u = state.user; const list = u.workspaces || [];
  const active = list.filter(w => w.status === 'active'); const invites = list.filter(w => w.status === 'invited');
  app.innerHTML = `<main class="auth-content boot-state oc-workspaces" id="view"><img src="../assets/images/marca-texto.png" width="220" height="41" alt="Vortexis Clinic"><h1>Olá, ${h(u.name.split(' ')[0])}.</h1><p class="muted">Escolha o ambiente do Vortexis Medical que deseja abrir.</p>${message ? errorBox(message) : ''}
  ${active.length ? `<div class="oc-workspace-list">${active.map(w => `<button class="oc-workspace" type="button" data-select="${w.id}" ${w.tenant_status !== 'active' ? 'disabled' : ''}><strong>${h(w.name)}</strong><small>${h(labels[w.role] || w.role)}${Number(w.is_owner) ? ' · titular' : ''}${w.tenant_status !== 'active' ? ' · suspenso' : ''}</small></button>`).join('')}</div>` : '<div class="notice notice--neutral">Você ainda não participa de nenhum ambiente do Vortexis Medical.</div>'}
  ${invites.length ? `<h2>Convites</h2><div class="oc-workspace-list">${invites.map(w => `<div class="oc-workspace"><strong>${h(w.name)}</strong><small>Convite como ${h(labels[w.role] || w.role)}</small><div class="actions"><button class="btn btn--primary btn--small" data-invite="${w.id}|accept">Aceitar</button><button class="btn btn--small" data-invite="${w.id}|decline">Recusar</button></div></div>`).join('')}</div>` : ''}
  <div class="actions"><button class="btn" type="button" data-new-workspace>+ Criar novo ambiente</button><button class="btn" type="button" data-logout>Sair</button></div></main>`;
  app.querySelectorAll('[data-select]').forEach(b => b.onclick = async () => { b.disabled = true; try { await api('workspaces/select', { body: { tenant_id: Number(b.dataset.select) } }); await start(); } catch (e) { workspaceScreen(e.message); } });
  app.querySelectorAll('[data-invite]').forEach(b => b.onclick = async () => { const [id, op] = b.dataset.invite.split('|'); b.disabled = true; try { await api(`workspaces/${id}/${op}`, { body: {} }); await loadUser(); workspaceScreen(); toast(op === 'accept' ? 'Convite aceito.' : 'Convite recusado.'); } catch (e) { workspaceScreen(e.message); } });
  app.querySelector('[data-new-workspace]').onclick = () => { const box = modal('Novo ambiente', `<form>${field('Nome da clínica ou do seu espaço', 'name', '', 'text', 'maxlength="120"', true)}<p class="muted">O ambiente começa sem acesso ativo: resgate um token Medical ou contrate um plano em Assinatura.</p>${formFoot('Criar ambiente')}</form>`); formHandler(box, d => api('workspaces', { body: { name: d.name } }), async () => { closeModal(); await start(); }); };
  app.querySelector('[data-logout]').onclick = logout;
}
async function logout() { try { await api('account/logout', { body: {} }); } catch { /* sessão já encerrada */ } state.user = null; const s = await api('auth/session', { central: true }); state.csrf = s.csrf; location.hash = ''; authScreen(); }
function sidebarSet(open) {
  const sidebar = document.querySelector('.sidebar'); if (!sidebar) return; const isMobile = mobile?.matches !== false; open = isMobile && open;
  sidebar.classList.toggle('is-open', open); document.body.classList.toggle('menu-open', open); document.querySelector('.screen-overlay')?.classList.toggle('is-open', open);
  const toggle = document.querySelector('.mobile-toggle'); toggle?.setAttribute('aria-expanded', String(open)); sidebar.inert = isMobile && !open;
  if (isMobile && !open) sidebar.setAttribute('aria-hidden', 'true'); else sidebar.removeAttribute('aria-hidden');
  const shell = document.querySelector('.shell'); if (shell) shell.inert = open; if (open) sidebar.querySelector('.sidebar-close')?.focus();
}
mobile?.addEventListener?.('change', () => sidebarSet(false));
function shell() {
  const u = state.user; const access = u.access || {};
  const banner = access.status === 'grace' ? `<div class="notice">Assinatura em carência até ${h(dateLabel(access.grace_until))}. Regularize para manter o acesso completo.</div>` : access.read_only ? '<div class="notice notice--error">Assinatura expirada: o ambiente está em modo somente leitura. Seus dados continuam preservados.</div>' : access.blocked ? '<div class="notice notice--error">Este ambiente ainda não tem acesso ativo. Resgate um token Medical ou contrate um plano em Assinatura.</div>' : '';
  app.innerHTML = `<button class="screen-overlay" type="button" aria-label="Fechar navegação"></button><aside class="sidebar" id="sidebar" aria-label="Menu do sistema"><button class="icon-btn sidebar-close" type="button" aria-label="Fechar menu">×</button><a class="sidebar-brand" href="../" aria-label="Voltar ao site institucional"><img class="symbol" src="../assets/images/simbolo.png" width="256" height="249" alt=""><img class="wordmark" src="../assets/images/marca-texto.png" width="640" height="119" alt="Vortexis Clinic"></a><p class="workspace-label">Vortexis Medical</p><nav aria-label="Menu do sistema">${NAV.filter(([, , p]) => !p || can(p)).map(([key, label]) => `<a class="nav-item" href="#${key}">${icons(key)}<span>${label}</span></a>`).join('')}</nav><div class="sidebar-foot"><strong>${h(u.tenant.name)}</strong><span>${h(u.role_label)}${u.is_professional && u.role !== 'professional' ? ' · atende' : ''}</span>${installButton()}${u.workspaces.filter(w => w.status !== 'inactive').length > 1 ? '<button class="nav-item" type="button" data-action="switch-workspace">⇄ Trocar ambiente</button>' : ''}<a class="nav-item" href="../vortexis-medical/">← Voltar ao site</a></div></aside><div class="shell">${state.environment === 'development' ? '<div class="demo-notice">DESENVOLVIMENTO LOCAL · Use somente dados fictícios.</div>' : ''}<header class="topbar"><div class="topbar-left"><button class="icon-btn mobile-toggle" type="button" aria-label="Abrir menu" aria-expanded="false" aria-controls="sidebar">${icons('menu')}</button><span class="crumb">Medical</span></div>${can('patients.read') ? `<div class="global-search">${icons('search')}<input type="search" aria-label="Buscar paciente" placeholder="Buscar paciente…" maxlength="100" autocomplete="off"><div class="search-results" hidden></div></div>` : ''}<div class="profile"><span class="avatar">${h(u.name.slice(0, 1).toUpperCase())}</span><div><strong>${h(u.name)}</strong><small>${h(u.role_label)}</small></div><button class="icon-btn" type="button" data-action="logout" aria-label="Sair">${icons('logout')}</button></div></header>${banner}<main class="view" id="view" tabindex="-1"></main></div>`;
  app.querySelector('.mobile-toggle').onclick = e => sidebarSet(e.currentTarget.getAttribute('aria-expanded') !== 'true');
  app.querySelector('.sidebar-close').onclick = () => sidebarSet(false); app.querySelector('.screen-overlay').onclick = () => sidebarSet(false);
  app.querySelectorAll('.nav-item').forEach(a => a.addEventListener('click', () => sidebarSet(false))); sidebarSet(false);
  const search = app.querySelector('.global-search input'); let timer, rev = 0;
  search?.addEventListener('input', () => { clearTimeout(timer); const mine = ++rev; const results = app.querySelector('.search-results'); if (search.value.trim().length < 2) { results.hidden = true; return; } timer = setTimeout(async () => { try { const data = await api('patients', { query: { q: search.value.trim() } }); if (mine !== rev) return; results.innerHTML = data.items.length ? data.items.slice(0, 8).map(c => `<a href="#paciente/${c.id}/dados">${h(c.name)}<small>${h(c.phone || c.email || '')}</small></a>`).join('') : '<p class="small muted">Nenhum paciente encontrado.</p>'; results.hidden = false; results.querySelectorAll('a').forEach(a => a.onclick = () => { results.hidden = true; search.value = ''; }); } catch (e) { toast(e.message, true); } }, 250); });
  if (!location.hash || location.hash === '#') location.hash = can('dashboard') ? 'dashboard' : 'configuracoes';
  renderView();
}
async function start() {
  try { await loadUser(); } catch (e) { if (e.status === 401) return authScreen(); if (e.code === 'password_change_required') return passwordScreen(); throw e; }
  if (state.user.must_change_password) return passwordScreen();
  if (!state.user.tenant) { const usable = state.user.workspaces.filter(w => w.status === 'active' && w.tenant_status === 'active'); if (usable.length === 1 && !state.user.workspaces.some(w => w.status === 'invited')) { try { await api('workspaces/select', { body: { tenant_id: Number(usable[0].id) } }); await loadUser(); } catch (e) { return workspaceScreen(e.message); } } else return workspaceScreen(); }
  if (!state.user.tenant) return workspaceScreen();
  // Segundo fator obrigatório para gestor, médico e auditor antes de qualquer dado do ambiente.
  if (state.user.mfa?.required && !state.user.mfa?.ok) return mfaScreen(app, () => start());
  shell();
}
document.addEventListener('click', async event => {
  const target = event.target.closest('[data-action]');
  if (target && !target.closest('#app .auth-layout')) {
    event.preventDefault(); if (target.disabled) return; target.disabled = true;
    try {
      if (target.dataset.action === 'logout') await logout();
      else if (target.dataset.action === 'switch-workspace') { state.user.tenant = null; workspaceScreen(); }
      else await action(target.dataset.action, target.dataset.id || '', target);
    } catch (e) { toast(e.message, true); } finally { target.disabled = false; }
  }
  if (!event.target.closest('.global-search')) { const r = document.querySelector('.search-results'); if (r) r.hidden = true; }
});
document.addEventListener('keydown', e => { if (e.key === 'Escape' && !document.querySelector('dialog[open]')) sidebarSet(false); });
window.addEventListener('hashchange', () => { sidebarSet(false); closeModal(); if (state.user?.tenant) renderView(); });
window.addEventListener('refresh-view', () => { if (state.user?.tenant) renderView(); });
window.addEventListener('reload-user', async () => { await loadUser(); shell(); });
window.addEventListener('mfa-required', async () => { if (state.user?.tenant) { closeModal(); await loadUser().catch(() => null); if (state.user) mfaScreen(app, () => start()); } });
window.addEventListener('logout-request', () => logout());
window.addEventListener('session-expired', () => { if (state.user) authScreen('Sua sessão expirou. Entre novamente.'); });
window.addEventListener('tenant-required', async () => { if (state.user) { closeModal(); await loadUser().catch(() => null); if (state.user) workspaceScreen('Selecione novamente o ambiente.'); } });
window.addEventListener('subscription-required', () => { if (state.user?.tenant && location.hash !== '#assinatura') { closeModal(); location.hash = 'assinatura'; } });
async function boot() {
  try { const info = await api('auth/session', { central: true }); state.csrf = info.csrf; state.environment = info.environment; state.registration = info.registration_enabled; await start(); }
  catch (e) { app.innerHTML = `<main class="auth-content boot-state" id="view"><img src="../assets/images/marca-texto.png" width="220" height="41" alt="Vortexis Clinic"><h1>O Vortexis Medical ainda não está disponível.</h1>${errorBox(e.message)}<p class="muted">O sistema requer o servidor PHP e o banco MySQL configurados.</p><a class="btn" href="../vortexis-medical/">Voltar à apresentação</a><button class="btn btn--primary" id="retry-boot">Tentar novamente</button></main>`; document.querySelector('#retry-boot').onclick = boot; }
}
boot();

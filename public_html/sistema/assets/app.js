import { installButton } from './pwa.js';
import { state, api, h, can, toast, icons, errorBox, field, formHandler, navigate, closeModal } from './core.js';
import { renderView } from './views.js';
import { action, openSlot, requirePasswordChange } from './actions.js';
const app = document.querySelector('#app'); let loginMode = 'login'; let searchRevision = 0;
const mobileScreen = window.matchMedia?.('(max-width: 760px)');
state.agendaMode = mobileScreen?.matches ? 'day' : 'week';

function authScreen(message = '') {
  sidebarClose(false);
  state.user = null; document.title = 'Vortexis Therapy | Vortexis Clinic';
  app.innerHTML = `<main class="auth-layout"><section class="auth-story"><a href="../"><img class="wordmark" src="../assets/images/marca-texto-branco.png" width="640" height="119" alt="Vortexis Clinic"></a><div><img class="symbol" src="../assets/images/simbolo.png" width="256" height="249" alt=""><h1>Seu cuidado.<br>Sua rotina.<br><span>Seu espaço.</span></h1><p>Uma organização que acompanha o seu trabalho, sem perder de vista as pessoas.</p></div><a href="../sistema-para-terapeutas/">← Conhecer o Vortexis Therapy</a></section><section class="auth-content" id="view"><div class="auth-box"><span class="eyebrow">Vortexis Therapy</span><h2>${loginMode === 'login' ? 'Bom ter você aqui.' : 'Um novo espaço para cuidar.'}</h2><p class="muted">${loginMode === 'login' ? 'Entre na sua conta para organizar o próximo passo.' : 'Crie um ambiente independente para o seu trabalho.'}</p>${state.environment === 'development' ? '<div class="notice">Ambiente local de desenvolvimento. Use somente dados fictícios.</div>' : ''}${message ? errorBox(message) : ''}${state.registration ? `<div class="auth-tabs"><button type="button" data-auth-mode="login" class="${loginMode === 'login' ? 'active' : ''}">Entrar</button><button type="button" data-auth-mode="register" class="${loginMode === 'register' ? 'active' : ''}">Criar conta</button></div>` : ''}<form>${loginMode === 'register' ? field('Seu nome', 'name', '', 'text', 'maxlength="100" autocomplete="name"', true) + field('Nome do ambiente', 'workspace', '', 'text', 'maxlength="120" placeholder="Ex.: Consultório da Ana"', true) : ''}${field('E-mail', 'email', '', 'email', 'maxlength="254" autocomplete="username"', true)}${field('Senha', 'password', '', 'password', `maxlength="72" ${loginMode === 'register' ? 'minlength="12"' : ''} autocomplete="${loginMode === 'login' ? 'current-password' : 'new-password'}"`, true)}${loginMode === 'register' ? '<p class="muted small">Use uma senha exclusiva de pelo menos 12 caracteres.</p>' : ''}<p class="form-error" role="alert" hidden></p><button class="btn btn--primary" type="submit">${loginMode === 'login' ? 'Acessar meu ambiente ↗' : 'Criar meu ambiente ↗'}</button></form>${installButton()}<p class="auth-help">${loginMode === 'login' ? 'Precisa recuperar o acesso? Solicite atendimento pelo canal oficial da VortexisClinic. A recuperação exige verificação de identidade.' : 'Configure responsabilidades, privacidade e retenção antes de utilizar dados reais.'}</p></div></section></main>`;
  app.querySelectorAll('[data-auth-mode]').forEach(btn => btn.onclick = () => { loginMode = btn.dataset.authMode; authScreen(); });
  formHandler(app, data => api(`auth/${loginMode}`, { body: data }), async () => { await loadUser(); location.hash = can('platform') ? 'platform' : 'dashboard'; shell(); });
}
async function loadUser() { state.user = await api('auth/me'); if (state.user.role === 'platform_admin' && !state.user.must_change_password) { await api('auth/clinic-workspace', { body: {} }); state.user = await api('auth/me'); } }
function sidebarSet(open, restoreFocus = true) {
  const sidebar = document.querySelector('.sidebar'); if (!sidebar) return;
  const mobile = mobileScreen?.matches !== false;
  const wasOpen = sidebar.classList.contains('is-open'); open = mobile && open;
  sidebar.classList.toggle('is-open', open);
  document.body.classList.toggle('menu-open', open);
  document.querySelector('.screen-overlay')?.classList.toggle('is-open', open);
  const toggle = document.querySelector('.mobile-toggle'); toggle?.setAttribute('aria-expanded', String(open));
  sidebar.inert = mobile && !open;
  if (mobile && !open) sidebar.setAttribute('aria-hidden', 'true'); else sidebar.removeAttribute('aria-hidden');
  if (open) { sidebar.setAttribute('role', 'dialog'); sidebar.setAttribute('aria-modal', 'true'); }
  else { sidebar.removeAttribute('role'); sidebar.removeAttribute('aria-modal'); }
  const shell = document.querySelector('.shell'); if (shell) shell.inert = open;
  if (open) sidebar.querySelector('.sidebar-close')?.focus();
  else if (wasOpen && restoreFocus) toggle?.focus();
}
function sidebarClose(restoreFocus = true) { sidebarSet(false, restoreFocus); }
mobileScreen?.addEventListener?.('change', () => sidebarClose(false));
function shell() {
  if (can('platform')) { location.replace(new URL('../admin/', location.href).href); return; }
  const nav = can('platform') ? [['platform', 'Contas da plataforma', 'platform'], ['assinaturas-admin', 'Assinaturas e tokens', 'platform']] : [['dashboard', 'Visão Geral', 'patients'], ['agenda', 'Agenda', 'appointments'], ['pacientes', 'Pacientes', 'patients'], ['sessoes', 'Sessões', 'appointments'], ['financeiro', 'Financeiro', 'finance'], ['relatorios', 'Relatórios', 'reports'], ['assinatura', 'Minha assinatura', null], ['configuracoes', 'Configurações', null]];
  const role = { therapist: 'Terapeuta', assistant: 'Assistente', platform_admin: 'Administrador da plataforma' }[state.user.role];
  app.innerHTML = `<button class="screen-overlay" type="button" aria-label="Fechar navegação"></button><aside class="sidebar" id="sidebar" aria-label="Menu do sistema"><button class="icon-btn sidebar-close" type="button" aria-label="Fechar menu">×</button><a class="sidebar-brand" href="../" aria-label="Voltar ao site institucional"><img class="symbol" src="../assets/images/simbolo.png" width="256" height="249" alt=""><img class="wordmark" src="../assets/images/marca-texto.png" width="640" height="119" alt="Vortexis Clinic"></a><p class="workspace-label">Vortexis Therapy</p><nav aria-label="Menu do sistema">${nav.filter(([, , permission]) => !permission || can(permission)).map(([key, label]) => `<a class="nav-item" href="#${key}">${icons(key)}<span>${label}</span></a>`).join('')}</nav><div class="sidebar-foot"><strong>${h(state.user.tenant?.name || 'VortexisClinic')}</strong><span>${h(role)}</span>${installButton()}${state.user.is_platform_admin ? '<a class="nav-item" href="../admin/">← Administração</a>' : ''}<a class="nav-item" href="../sistema-para-terapeutas/">← Voltar ao site</a></div></aside><div class="shell">${state.environment === 'development' ? '<div class="demo-notice">DESENVOLVIMENTO LOCAL · Utilize somente dados fictícios. Os dados deste ambiente não são de pacientes reais.</div>' : ''}<header class="topbar"><div class="topbar-left"><button class="icon-btn mobile-toggle" type="button" aria-label="Abrir menu" aria-expanded="false" aria-controls="sidebar">${icons('menu')}</button><span class="crumb">Meu ambiente</span></div>${can('patients') ? `<div class="global-search">${icons('search')}<input type="search" aria-label="Pesquisar pacientes autorizados" placeholder="Buscar paciente…" maxlength="100" autocomplete="off"><div class="search-results" hidden></div></div>` : ''}<div class="profile"><span class="avatar">${h(state.user.name.slice(0, 1).toUpperCase())}</span><div><strong>${h(state.user.name)}</strong><small>${h(role)}</small></div><button class="icon-btn" data-action="logout" aria-label="Sair da conta" title="Sair">${icons('logout')}</button></div></header><main class="view" id="view" tabindex="-1"></main></div>`;
  app.querySelector('.mobile-toggle').onclick = e => sidebarSet(e.currentTarget.getAttribute('aria-expanded') !== 'true');
  app.querySelector('.sidebar-close').onclick = () => sidebarClose();
  app.querySelector('[data-pwa-install]')?.addEventListener('click', () => sidebarClose());
  sidebarClose(false);
  app.querySelector('.screen-overlay').onclick = sidebarClose;
  app.querySelectorAll('.nav-item').forEach(a => a.addEventListener('click', sidebarClose));
  const search = app.querySelector('.global-search input'); let timer;
  search?.addEventListener('input', () => { clearTimeout(timer); const rev = ++searchRevision; const results = app.querySelector('.search-results'); if (search.value.trim().length < 2) { results.hidden = true; return; } timer = setTimeout(async () => { try { const data = await api('search', { query: { q: search.value.trim(), per_page: 8 } }); if (rev !== searchRevision || !state.user) return; results.innerHTML = data.items.length ? data.items.map(p => `<a href="#paciente/${p.id}/dados">${h(p.name)}</a>`).join('') : '<p class="small muted">Nenhum paciente encontrado.</p>'; results.hidden = false; results.querySelectorAll('a').forEach(a => a.onclick = () => { results.hidden = true; search.value = ''; }); } catch (e) { toast(e.message, true); } }, 250); });
  if (state.user.must_change_password) { app.querySelector('#view').innerHTML = '<div class="notice">Defina sua senha pessoal para ativar seu acesso.</div>'; requirePasswordChange(); } else renderView();
}
document.addEventListener('click', async event => {
  const target = event.target.closest('[data-action],[data-slot]');
  if (target) { event.preventDefault(); if (target.disabled) return; target.disabled = true; try { if (target.dataset.slot) await openSlot(target.dataset.slot); else await action(target.dataset.action, target.dataset.id || '', target); } catch (e) { toast(e.message, true); } finally { target.disabled = false; } }
  if (!event.target.closest('.global-search')) { const results = document.querySelector('.search-results'); if (results) results.hidden = true; }
});
document.addEventListener('keydown', e => {
  if (document.querySelector('dialog[open]')) return;
  if (e.key === 'Escape') { sidebarClose(); const results = document.querySelector('.search-results'); if (results) results.hidden = true; }
  if (e.key === 'Tab') {
    const sidebar = document.querySelector('.sidebar.is-open'); if (!sidebar) return;
    const controls = [...sidebar.querySelectorAll('a,button')].filter(el => !el.disabled && !el.closest('[hidden]'));
    const first = controls[0], last = controls.at(-1);
    if (!first) return;
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  }
});
window.addEventListener('hashchange', () => { sidebarClose(); state.patientFrom = ''; state.patientTo = ''; state.noteQuery = ''; if (state.user && !state.user.must_change_password) renderView(); });
window.addEventListener('refresh-view', renderView);
window.addEventListener('subscription-required', () => { if (state.user) { closeModal(); state.user.billing = { enforced: true, active: false }; location.hash = 'assinatura'; } });
window.addEventListener('profile-updated', () => { shell(); toast('Configurações atualizadas.'); });
window.addEventListener('signed-out', async () => { closeModal(); const boot = await api('auth/session'); state.csrf = boot.csrf; location.hash = ''; authScreen(); });
window.addEventListener('session-expired', () => { if (state.user) { closeModal(); authScreen('Sua sessão expirou. Entre novamente.'); } });
async function boot() { try { const info = await api('auth/session'); state.csrf = info.csrf; state.environment = info.environment; state.registration = info.registration_enabled; try { await loadUser(); shell(); } catch (e) { if (e.status === 401) authScreen(); else throw e; } } catch (e) { app.innerHTML = `<main class="auth-content boot-state" id="view"><img src="../assets/images/marca-texto.png" width="220" height="41" alt="Vortexis Clinic"><h1>Seu ambiente ainda não está disponível.</h1>${errorBox(e.message)}<p class="muted">A área privada requer o servidor PHP e o banco MySQL configurados.</p><a class="btn" href="../sistema-para-terapeutas/">Voltar à apresentação</a><button class="btn btn--primary" id="retry-boot">Tentar novamente</button></main>`; document.querySelector('#retry-boot').onclick = boot; } }
boot();

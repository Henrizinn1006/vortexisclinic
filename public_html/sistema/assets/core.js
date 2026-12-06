export const state = { user: null, csrf: '', environment: '', registration: false, agendaDate: '', agendaMode: 'week', professional: '', patientPage: 1, patientQuery: '', patientStatus: 'active' };
const endpoint = new URL('../../api/clinic.php', import.meta.url);
export class ApiError extends Error { constructor(error, status) { super(error.message || 'Não foi possível concluir.'); this.code = error.code; this.fields = error.fields || {}; this.status = status; } }
export async function api(route, options = {}) {
  const url = new URL(endpoint); url.searchParams.set('r', route);
  Object.entries(options.query || {}).forEach(([key, value]) => { if (value !== '' && value != null) url.searchParams.set(key, value); });
  const multipart = options.body instanceof FormData;
  const init = { method: options.method || (options.body ? 'POST' : 'GET'), credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': state.csrf, 'X-Clinic-Area': /\/admin(?:\/|$)/.test(location.pathname) ? 'admin' : 'clinic', ...(multipart ? {} : { 'Content-Type': 'application/json' }) } };
  if (options.body) init.body = multipart ? options.body : JSON.stringify(options.body);
  const controller = new AbortController(); init.signal = controller.signal; const timeout = setTimeout(() => controller.abort(), 30000);
  try {
    const response = await fetch(url, init);
    if (options.download && response.ok && !response.headers.get('content-type')?.includes('application/json')) return { blob: await response.blob(), filename: response.headers.get('content-disposition')?.match(/filename="([^"]+)"/)?.[1] || 'exportacao' };
    if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('O servidor PHP do sistema não está disponível.');
    const result = await response.json();
    if (!response.ok || !result.ok) {
      const error = new ApiError(result.error || {}, response.status);
      if (error.code === 'subscription_required') window.dispatchEvent(new Event('subscription-required'));
      if (error.code === 'unauthenticated') window.dispatchEvent(new Event('session-expired'));
      throw error;
    }
    if (result.data?.csrf) state.csrf = result.data.csrf;
    return result.data;
  } catch (error) {
    if (error.name === 'AbortError') throw new Error('Não foi possível confirmar a operação. Confira os dados antes de repetir.');
    if (error instanceof TypeError) throw new Error('Não foi possível conectar. O conteúdo preenchido foi preservado.');
    throw error;
  } finally { clearTimeout(timeout); }
}
export const h = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
export const money = cents => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(cents || 0) / 100);
export function cents(value) { const normalized = String(value).trim().replace(',', '.'); if (!/^\d+(?:\.\d{1,2})?$/.test(normalized)) throw new Error('Informe o valor com até duas casas decimais, sem separador de milhar.'); const [whole, decimal = ''] = normalized.split('.'); return Number(whole) * 100 + Number(decimal.padEnd(2, '0')); }
export const currencyInput = value => (Number(value || 0) / 100).toFixed(2);
export const timezone = () => state.user?.tenant?.timezone || 'America/Sao_Paulo';
export function localParts(value) { const date = value instanceof Date ? value : new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z'); return Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: timezone(), year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date).map(p => [p.type, p.value])); }
export function localISO(value = new Date()) { const p = localParts(value); return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`; }
export const today = () => localISO().slice(0, 10);
export const addDays = (date, days) => { const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10); };
export const dateLabel = value => value ? new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(new Date(value.slice(0, 10) + 'T12:00:00')) : '—';
export const datetime = value => value ? new Intl.DateTimeFormat('pt-BR', { timeZone: timezone(), day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }).format(new Date(value.replace(' ', 'T') + (value.endsWith('Z') ? '' : 'Z'))) : '—';
export const timeLabel = value => localISO(value).slice(11, 16);
export const labels = { scheduled: 'Agendado', confirmed: 'Confirmado', completed: 'Realizado', canceled: 'Cancelado', missed: 'Faltou', rescheduled: 'Reagendado', active: 'Ativo', inactive: 'Inativo', pending: 'Pendente', paid: 'Em dia', overdue: 'Vencido', partial: 'Parcialmente pago', void: 'Anulado', draft: 'Rascunho', final: 'Finalizado', presencial: 'Presencial', online: 'Online', hibrido: 'Híbrido', assistant: 'Assistente', therapist: 'Terapeuta', platform_admin: 'Administração Vortexis', administrative: 'Administrativo', clinical: 'Prontuário', restricted: 'Restrito' };
export const badge = status => `<span class="badge badge--${h(status)}">${h(labels[status] || status)}</span>`;
export const can = permission => state.user?.permissions.includes(permission);
export const navigate = route => { location.hash = route; };
export function toast(message, error = false) { const el = document.querySelector('#toast'); el.textContent = message; el.classList.toggle('toast--error', error); el.hidden = false; clearTimeout(toast.timer); toast.timer = setTimeout(() => { el.hidden = true; }, 6000); }
export function errorBox(message) { return `<div class="notice notice--error" role="alert">${h(message)}</div>`; }
export const empty = (title, text = '', action = '') => `<div class="empty"><div class="empty__symbol" aria-hidden="true">＋</div><h3>${h(title)}</h3><p>${h(text)}</p>${action}</div>`;
export function button(text, action, id = '', className = 'btn') { return `<button class="${className}" type="button" data-action="${h(action)}" data-id="${h(id)}">${h(text)}</button>`; }
export const loading = () => '<div class="loading" role="status"><span class="spinner"></span>Carregando seu ambiente…</div>';
export function modal(title, html, wide = false) { const el = document.querySelector('#modal'); if (el.open) el.close(); el.oncancel = null; el.className = wide ? 'modal modal--wide' : 'modal'; el.innerHTML = `<div class="modal__head"><h2 id="modal-title">${h(title)}</h2><button class="icon-btn" type="button" data-close aria-label="Fechar janela">×</button></div><div class="modal__body">${html}</div>`; el.querySelector('[data-close]').onclick = () => el.close(); el.showModal(); return el; }
export const closeModal = () => document.querySelector('#modal').close();
export function field(label, name, value = '', type = 'text', extra = '', required = false) { return `<label class="field"><span>${h(label)}${required ? ' *' : ''}</span><input name="${h(name)}" type="${type}" value="${h(value)}" ${required ? 'required' : ''} ${extra}></label>`; }
export function select(label, name, options, value = '', required = false) { return `<label class="field"><span>${h(label)}${required ? ' *' : ''}</span><select name="${h(name)}" ${required ? 'required' : ''}>${options.map(([id, text]) => `<option value="${h(id)}" ${String(id) === String(value) ? 'selected' : ''}>${h(text)}</option>`).join('')}</select></label>`; }
export const area = (label, name, value = '', extra = '') => `<label class="field"><span>${h(label)}</span><textarea name="${h(name)}" rows="4" ${extra}>${h(value)}</textarea></label>`;
export const formFoot = (label = 'Salvar') => `<p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">${h(label)}</button><button class="btn" type="button" data-cancel>Cancelar</button></div>`;
export function formHandler(container, callback, after) { const form = container.querySelector('form'); form?.querySelector('[data-cancel]')?.addEventListener('click', closeModal); if (!form) return; form.addEventListener('submit', async event => { event.preventDefault(); if (form.dataset.busy) return; if (!form.reportValidity()) return; const error = form.querySelector('.form-error'); error.hidden = true; form.dataset.busy = 'true'; const submit = form.querySelector('[type=submit]'); submit.disabled = true; form.setAttribute('aria-busy', 'true'); try { await callback(Object.fromEntries(new FormData(form)), form); if (after) await after(); else { closeModal(); window.dispatchEvent(new Event('refresh-view')); toast('Alterações salvas.'); } } catch (e) { error.textContent = e.message; error.hidden = false; } finally { delete form.dataset.busy; submit.disabled = false; form.removeAttribute('aria-busy'); } }); }
export async function download(route, query = {}, clinical = false) {
  const box = modal('Confirmar exportação', `<p class="muted">O arquivo ficará fora do sistema após o download. Confirme o destino e preserve o sigilo.</p><form>${select('Finalidade', 'purpose', clinical ? [['continuidade', 'Continuidade do acompanhamento'], ['solicitacao_titular', 'Solicitação do titular'], ['obrigacao_profissional', 'Obrigação profissional']] : [['administrativo', 'Uso administrativo autorizado']])}${field('Sua senha', 'password', '', 'password', 'autocomplete="current-password"', true)}${formFoot('Exportar arquivo')}</form>`);
  formHandler(box, async data => { await api('auth/reauth', { body: { password: data.password } }); const file = await api(route, { query: { ...query, purpose: data.purpose }, download: true }); const url = URL.createObjectURL(file.blob); const anchor = document.createElement('a'); anchor.href = url; anchor.download = file.filename; anchor.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); }, () => { closeModal(); toast('Arquivo exportado. Guarde-o em local protegido.'); });
}
export function icons(name) { const paths = { dashboard: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>', agenda: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 11h18M7 15h3m4 0h3m-10 3h3"/>', pacientes: '<circle cx="9" cy="7" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3m1-17a3 3 0 0 1 0 6m2 4c3 0 3 4 3 7"/>', sessoes: '<path d="M9 4H5v17h14V4h-4M8 3h8v4H8zM8 12h8m-8 4h5"/>', financeiro: '<rect x="2" y="5" width="20" height="15" rx="2"/><path d="M2 10h20m-5 5h2M6 5V3h12"/>', relatorios: '<path d="M4 3v18h17M8 17v-5m5 5V8m5 9V4"/>', configuracoes: '<circle cx="12" cy="12" r="4"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M5 19l2-2M17 7l2-2"/>', logout: '<path d="M9 3H3v18h6m5-14 5 5-5 5m-6-5h13"/>', search: '<circle cx="10" cy="10" r="6"/><path d="m15 15 6 6"/>', menu: '<path d="M4 6h16M4 12h16M4 18h16"/>', platform: '<path d="M3 21h18M5 21V8l7-5 7 5v13M9 11h1m4 0h1m-6 4h1m4 0h1"/>' }; return `<svg viewBox="0 0 24 24" aria-hidden="true">${paths[name] || (name.startsWith('assinatura') ? paths.financeiro : paths.dashboard)}</svg>`; }

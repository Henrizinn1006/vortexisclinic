// Vortexis Management: utilitários de interface e acesso à API. Nenhum dado privado é salvo no navegador.
export const state = { user: null, csrf: '', environment: '', registration: false, agendaDate: '', agendaMode: 'week', agenda: {}, financeTab: 'receber', payoutTab: 'lotes', catalogTab: 'unidades', settingsTab: 'geral', reportType: 'appointments', receptionUnit: '', patientQuery: '', patientPage: 1 };
const endpoint = new URL('../../api/management.php', import.meta.url);
const central = new URL('../../api/clinic.php', import.meta.url);
export class ApiError extends Error { constructor(error, status) { super(error.message || 'Não foi possível concluir.'); this.code = error.code; this.fields = error.fields || {}; this.status = status; } }
export async function api(route, options = {}) {
  const url = new URL(options.central ? central : endpoint); url.searchParams.set('r', route);
  Object.entries(options.query || {}).forEach(([key, value]) => { if (value !== '' && value != null) url.searchParams.set(key, value); });
  const multipart = options.body instanceof FormData;
  const init = { method: options.method || (options.body ? 'POST' : 'GET'), credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': state.csrf, ...(multipart ? {} : { 'Content-Type': 'application/json' }) } };
  if (options.body) init.body = multipart ? options.body : JSON.stringify(options.body);
  const controller = new AbortController(); init.signal = controller.signal; const timeout = setTimeout(() => controller.abort(), 45000);
  try {
    const response = await fetch(url, init);
    const type = response.headers.get('content-type') || '';
    if (options.download && response.ok && !type.includes('application/json')) return { blob: await response.blob(), filename: response.headers.get('content-disposition')?.match(/filename="([^"]+)"/)?.[1] || 'arquivo' };
    if (!type.includes('application/json')) throw new Error('O servidor PHP do sistema não está disponível.');
    const result = await response.json();
    if (!response.ok || !result.ok) {
      const error = new ApiError(result.error || {}, response.status);
      if (['subscription_required'].includes(error.code)) window.dispatchEvent(new Event('subscription-required'));
      if (error.code === 'unauthenticated') window.dispatchEvent(new Event('session-expired'));
      if (error.code === 'tenant_required') window.dispatchEvent(new Event('tenant-required'));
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
export const apiUrl = (route, query = {}) => { const url = new URL(endpoint); url.searchParams.set('r', route); Object.entries(query).forEach(([k, v]) => url.searchParams.set(k, v)); return url.href; };
export const h = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
const brl = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
export const toCents = value => { if (value == null || value === '') return 0; const s = String(value); const neg = s.startsWith('-'); const [i, d = ''] = s.replace('-', '').split('.'); const v = Number(i) * 100 + Number((d + '00').slice(0, 2)); return neg ? -v : v; };
export const money = value => brl.format(toCents(value) / 100);
export const moneyCents = cents => brl.format(Number(cents || 0) / 100);
export const moneyInput = value => (value == null || value === '') ? '' : (toCents(value) / 100).toFixed(2).replace('.', ',');
export const qtyLabel = value => { const n = String(value ?? '0'); return n.includes('.') ? n.replace(/\.?0+$/, '').replace('.', ',') : n; };
export const timezone = () => state.user?.tenant?.timezone || 'America/Sao_Paulo';
const utcDate = value => new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z');
export function localParts(value) { const date = value instanceof Date ? value : utcDate(value); return Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: timezone(), year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date).map(p => [p.type, p.value])); }
export function localISO(value = new Date()) { const p = localParts(value); return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`; }
export const today = () => localISO().slice(0, 10);
export const addDays = (date, days) => { const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10); };
export const dateLabel = value => value ? `${value.slice(8, 10)}/${value.slice(5, 7)}/${value.slice(0, 4)}` : '—';
export const datetime = value => value ? new Intl.DateTimeFormat('pt-BR', { timeZone: timezone(), day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(utcDate(value)) : '—';
export const timeLabel = value => localISO(value).slice(11, 16);
export const minutesBetween = (a, b) => Math.round((utcDate(b) - utcDate(a)) / 60000);
export const labels = {
  requested: 'Solicitado', confirmed: 'Confirmado', waiting: 'Aguardando', in_service: 'Em atendimento', completed: 'Realizado', no_show: 'Faltou', canceled: 'Cancelado',
  scheduled: 'Agendado', in_progress: 'Em atendimento', rescheduled: 'Remarcado',
  active: 'Ativo', suspended: 'Suspenso', inactive: 'Inativo', archived: 'Arquivado', revoked: 'Revogado', expired: 'Vencido', used: 'Utilizado',
  open: 'Em aberto', partial: 'Parcial', paid: 'Pago', overdue: 'Em atraso', closed: 'Fechado', approved: 'Aprovado', pending: 'Pendente', sent: 'Enviado', failed: 'Falhou', skipped: 'Ignorado',
  owner: 'Proprietário', manager: 'Gestor', reception: 'Recepção', finance: 'Financeiro', professional: 'Profissional', auditor: 'Auditor',
  room: 'Sala', equipment: 'Equipamento', available: 'Disponível', maintenance: 'Em manutenção', unavailable: 'Indisponível',
  pix: 'Pix', dinheiro: 'Dinheiro', debito: 'Cartão de débito', credito: 'Cartão de crédito', boleto: 'Boleto', transferencia: 'Transferência', convenio: 'Convênio', gateway: 'Gateway',
  income: 'Receita', expense: 'Despesa', fixed: 'Valor fixo', percent: 'Percentual', gross: 'Bruto', net: 'Líquido', received: 'Recebido',
  low: 'Baixa', normal: 'Normal', high: 'Alta', declined: 'Recusado', courtesy: 'Cortesia', grace: 'Em carência', appointment: 'Atendimento', block: 'Bloqueio',
  clt: 'CLT', autonomo: 'Autônomo', socio: 'Sócio', pj: 'PJ', residente: 'Residente', outro: 'Outro',
  therapy: 'Vortexis Therapy', aesthetics: 'Vortexis Aesthetics', physio: 'Vortexis Physio', nutrition: 'Vortexis Nutrition', dental: 'Vortexis Dental', speech: 'Vortexis Speech', occupational: 'Vortexis Occupational', management: 'Management'
};
const badgeClass = { requested: 'pending', waiting: 'pending', in_service: 'confirmed', no_show: 'missed', suspended: 'pending', revoked: 'canceled', open: 'pending', partial: 'pending', overdue: 'overdue', closed: 'inactive', approved: 'active', maintenance: 'pending', unavailable: 'overdue', available: 'active', failed: 'overdue', sent: 'active', courtesy: 'active', grace: 'pending', declined: 'canceled' };
export const badge = status => `<span class="badge badge--${h(badgeClass[status] || status)}">${h(labels[status] || status)}</span>`;
export const can = permission => !!state.user?.permissions?.includes(permission);
export const isManager = () => ['owner', 'manager'].includes(state.user?.role);
export function toast(message, error = false) { const el = document.querySelector('#toast'); el.textContent = message; el.classList.toggle('toast--error', error); el.hidden = false; clearTimeout(toast.timer); toast.timer = setTimeout(() => { el.hidden = true; }, 6000); }
export const errorBox = message => `<div class="notice notice--error" role="alert">${h(message)}</div>`;
export const empty = (title, text = '', action = '') => `<div class="empty"><div class="empty__symbol" aria-hidden="true">＋</div><h3>${h(title)}</h3><p>${h(text)}</p>${action}</div>`;
export const button = (text, action, id = '', className = 'btn') => `<button class="${className}" type="button" data-action="${h(action)}" data-id="${h(id)}">${h(text)}</button>`;
export const loading = () => '<div class="loading" role="status"><span class="spinner"></span>Carregando…</div>';
export const panel = (title, content, action = '') => `<section class="panel"><div class="panel__head"><h2>${h(title)}</h2>${action}</div>${content}</section>`;
export const head = (title, subtitle, actions = '') => `<div class="page-head"><div><h1>${h(title)}</h1><p>${h(subtitle)}</p></div><div class="actions">${actions}</div></div>`;
export const table = (headers, rows) => `<div class="table-wrap"><table><thead><tr>${headers.map(x => `<th scope="col">${h(x)}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`;
export const metric = (label, value, note = '', highlight = false) => `<article class="metric ${highlight ? 'metric--highlight' : ''}"><div class="metric__label"><span>${h(label)}</span></div><p class="metric__value">${h(value)}</p><p class="metric__note">${h(note)}</p></article>`;
export function modal(title, html, wide = false) { const el = document.querySelector('#modal'); if (el.open) el.close(); el.oncancel = null; el.className = wide ? 'modal modal--wide' : 'modal'; el.innerHTML = `<div class="modal__head"><h2 id="modal-title">${h(title)}</h2><button class="icon-btn" type="button" data-close aria-label="Fechar janela">×</button></div><div class="modal__body">${html}</div>`; el.querySelector('[data-close]').onclick = () => el.close(); el.showModal(); return el; }
export const closeModal = () => { const el = document.querySelector('#modal'); if (el.open) el.close(); };
export const field = (label, name, value = '', type = 'text', extra = '', required = false) => `<label class="field"><span>${h(label)}${required ? ' *' : ''}</span><input name="${h(name)}" type="${type}" value="${h(value)}" ${required ? 'required' : ''} ${extra}></label>`;
export const select = (label, name, options, value = '', required = false, extra = '') => `<label class="field"><span>${h(label)}${required ? ' *' : ''}</span><select name="${h(name)}" ${required ? 'required' : ''} ${extra}>${options.map(([id, text]) => `<option value="${h(id)}" ${String(id) === String(value ?? '') ? 'selected' : ''}>${h(text)}</option>`).join('')}</select></label>`;
export const area = (label, name, value = '', extra = '') => `<label class="field full"><span>${h(label)}</span><textarea name="${h(name)}" rows="4" ${extra}>${h(value)}</textarea></label>`;
export const check = (label, name, checked = false, extra = '') => `<label class="check"><input type="checkbox" name="${h(name)}" ${checked ? 'checked' : ''} ${extra}> ${h(label)}</label>`;
export const formFoot = (label = 'Salvar') => `<p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">${h(label)}</button><button class="btn" type="button" data-cancel>Cancelar</button></div>`;
/** Envia o formulário com proteção contra duplo clique; erros aparecem sem perder o que foi preenchido. */
export function formHandler(container, callback, after) {
  const form = container.querySelector('form'); if (!form) return;
  form.querySelector('[data-cancel]')?.addEventListener('click', closeModal);
  form.addEventListener('submit', async event => {
    event.preventDefault(); if (form.dataset.busy || !form.reportValidity()) return;
    const error = form.querySelector('.form-error'); error.hidden = true; form.dataset.busy = 'true';
    const submit = form.querySelector('[type=submit]'); submit.disabled = true; form.setAttribute('aria-busy', 'true');
    try { const result = await callback(Object.fromEntries(new FormData(form)), form); if (after) await after(result); else { closeModal(); window.dispatchEvent(new Event('refresh-view')); toast('Alterações salvas.'); } }
    catch (e) { error.textContent = e.message; error.hidden = false; }
    finally { delete form.dataset.busy; submit.disabled = false; form.removeAttribute('aria-busy'); }
  });
}
/** Confirmação para ações destrutivas, com motivo obrigatório quando pedido. */
export function confirmAction(title, text, run, { reason = false, label = 'Confirmar', extra = '' } = {}) {
  const box = modal(title, `<p>${h(text)}</p><form>${extra}${reason ? area('Motivo *', 'reason', '', 'minlength="5" maxlength="300" required') : ''}${formFoot(label)}</form>`);
  formHandler(box, data => run(data));
}
export async function saveDownload(route, query = {}) { const file = await api(route, { query, download: true }); const url = URL.createObjectURL(file.blob); const a = document.createElement('a'); a.href = url; a.download = file.filename; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1500); }
export const uuid = () => crypto.randomUUID ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
export const proOptions = (all = false) => [...(all ? [['', 'Todos os profissionais']] : []), ...(state.user?.professionals || []).map(p => [p.id, p.name])];
export const unitOptions = (label = 'Todas as unidades') => [...(label ? [['', label]] : []), ...(state.user?.units || []).map(r => [r.id, r.name])];
export const roomOptions = (unit = '', label = 'Sem sala') => [['', label], ...(state.user?.rooms || []).filter(r => !unit || String(r.unit_id) === String(unit)).map(r => [r.id, r.name])];
export const equipmentOptions = (unit = '', label = 'Sem equipamento') => [['', label], ...(state.user?.equipment || []).filter(r => !unit || String(r.unit_id) === String(unit)).map(r => [r.id, r.name])];
export const specialtyOptions = (label = 'Todas as especialidades') => [['', label], ...(state.user?.specialties || []).map(s => [s.id, s.name])];
export const METHODS = ['pix', 'dinheiro', 'debito', 'credito', 'boleto', 'transferencia', 'convenio'];
export const methodOptions = () => METHODS.map(m => [m, labels[m]]);
/** Filtros na URL (#rota?chave=valor): permitem drill-down a partir do painel e links compartilháveis internamente. */
export function routeParams() { const q = location.hash.split('?')[1] || ''; return Object.fromEntries(new URLSearchParams(q)); }
export const go = (route, params = {}) => { const q = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '' && v != null)).toString(); location.hash = route + (q ? '?' + q : ''); };
export const centsInput = c => c == null ? '' : (Number(c) / 100).toFixed(2).replace('.', ',');
export function icons(name) {
  const paths = { dashboard: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>', agenda: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 11h18M7 15h3m4 0h3m-10 3h3"/>', pacientes: '<circle cx="9" cy="7" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3m1-17a3 3 0 0 1 0 6m2 4c3 0 3 4 3 7"/>', consultas: '<path d="M9 4H5v17h14V4h-4M8 3h8v4H8zM8 12h8m-8 4h5"/>', servicos: '<path d="M12 3l2.5 5 5.5.8-4 3.9.9 5.5L12 15.6 7.1 18.2 8 12.7 4 8.8 9.5 8z"/>', pacotes: '<path d="M3 7l9-4 9 4-9 4-9-4zm0 0v10l9 4 9-4V7M12 11v10"/>', financeiro: '<rect x="2" y="5" width="20" height="15" rx="2"/><path d="M2 10h20m-5 5h2M6 5V3h12"/>', alimentos: '<path d="M6 8h2v8H6zm10 0h2v8h-2zM3 10h3v4H3zm15 0h3v4h-3zM8 12h8"/>', documentos: '<path d="M6 2h9l5 5v15H6zM14 2v6h6M9 13h8m-8 4h6"/>', relatorios: '<path d="M4 3v18h17M8 17v-5m5 5V8m5 9V4"/>', equipe: '<circle cx="8" cy="8" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M2 20a6 6 0 0 1 12 0m1 0a5 5 0 0 1 7-4"/>', configuracoes: '<circle cx="12" cy="12" r="4"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M5 19l2-2M17 7l2-2"/>', assinatura: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>', modelosplano: '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6zM9 12h6m-3-3v6"/>', recursos: '<path d="M4 7h16v13H4zM9 7V4h6v3M4 12h16M10 12v3h4v-3"/>', search: '<circle cx="10" cy="10" r="6"/><path d="m15 15 6 6"/>', menu: '<path d="M4 6h16M4 12h16M4 18h16"/>', logout: '<path d="M9 3H3v18h6m5-14 5 5-5 5m-6-5h13"/>' };
  const alias = { unidades: 'recursos', recepcao: 'consultas', salas: 'pacotes', repasses: 'assinatura', estoque: 'alimentos' };
  return `<svg viewBox="0 0 24 24" aria-hidden="true">${paths[alias[name] || name] || paths.dashboard}</svg>`;
}

export const NAV = [['dashboard', 'Painel', 'dashboard'], ['unidades', 'Unidades', 'units.manage'], ['equipe', 'Equipe', 'team.manage'], ['pacientes', 'Pacientes', 'patients.read'], ['agenda', 'Agenda', 'schedule.read'], ['recepcao', 'Recepção', 'reception.operate'], ['salas', 'Salas e Recursos', 'resources.manage'], ['financeiro', 'Financeiro', 'finance.read'], ['repasses', 'Repasses', 'payouts.read'], ['estoque', 'Estoque', 'stock.read'], ['relatorios', 'Relatórios', 'reports'], ['configuracoes', 'Configurações', null]];

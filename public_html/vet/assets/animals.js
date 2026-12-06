// Vortexis Vet: tutores, animais, vínculos, pesagens e carteira de vacinação/preventivos.
// O sistema registra o que a equipe informa. Não sugere calendário vacinal, doses nem condutas.
import { state, api, h, today, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, head, empty, uuid, qtyLabel } from './core.js';

const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const done = (message = 'Alterações salvas.') => async () => { closeModal(); toast(message); refresh(); };
export const SEX = { male: 'Macho', female: 'Fêmea', unknown: 'Não informado' };
export const REPRO = { intact: 'Não castrado(a)', neutered: 'Castrado(a)', unknown: 'Não informado' };
export const SCOPES = { schedule: 'Agenda', vaccines: 'Carteira de vacinação', documents: 'Documentos liberados', returns: 'Pedidos de retorno', financial: 'Financeiro' };
const PREV = { vaccine: 'Vacina', deworming: 'Vermifugação', ectoparasite: 'Controle de ectoparasitas', other: 'Outro preventivo' };
const CONTACT = [['whatsapp', 'WhatsApp'], ['telefone', 'Telefone'], ['email', 'E-mail'], ['nenhum', 'Não contatar']];
export const animalLink = (id, name) => id ? `<a class="table-link" href="#animal/${Number(id)}/dados">${h(name || 'Animal')}</a>` : '<strong>Horário bloqueado</strong>';
export const kg = v => v ? `${qtyLabel(v)} kg` : '—';
export function ageLabel(birth, estimated) {
  if (!birth) return '—'; const [y, m, d] = birth.split('-').map(Number); const [ty, tm, td] = today().split('-').map(Number);
  let months = (ty - y) * 12 + (tm - m) - (td < d ? 1 : 0); months = Math.max(0, months);
  const txt = months < 1 ? 'menos de 1 mês' : months < 24 ? `${months} ${months === 1 ? 'mês' : 'meses'}` : `${Math.floor(months / 12)} anos`;
  return (estimated ? '≈ ' : '') + txt + (estimated ? ' (estimada)' : '');
}
let speciesCache = null;
export async function speciesOptions(all = false) { if (!speciesCache) { speciesCache = (await api('species')).items; setTimeout(() => { speciesCache = null; }, 30000); } return [...(all ? [['', 'Todas as espécies']] : []), ...speciesCache.filter(s => Number(s.active) || all).map(s => [s.id, s.name])]; }

// ---------- Listas ----------
export async function animaisPage() {
  const q = state.animalQuery || ''; const st = state.animalStatus ?? 'active'; const sp = state.animalSpecies || '';
  const [data, species] = await Promise.all([api('animals', { query: { q, status: st, species_id: sp, page: state.animalPage || 1 } }), speciesOptions(true)]);
  const pages = Math.max(1, Math.ceil(data.total / data.per_page)); const items = data.items;
  return head('Animais', 'Cadastro administrativo de cada animal, com tutores, pesagens e carteira de vacinação. O prontuário fica separado e só abre para o veterinário.', can('patients.write') ? button('+ Novo animal', 'animal-new', '', 'btn btn--primary') : '') +
    `<form class="filters" id="animal-filters">${field('Buscar', 'q', q, 'search', 'maxlength="100" placeholder="Nome do animal, microchip, tutor ou telefone"')}${select('Espécie', 'species_id', species, sp)}${select('Situação', 'status', [['active', 'Ativos'], ['archived', 'Arquivados'], ['deceased', 'Óbito'], ['transferred', 'Transferidos'], ['', 'Todos']], st)}<button class="btn" type="submit">Pesquisar</button></form>` +
    panel(`${data.total} animal(is)`, items.length ? table(['Animal', 'Espécie / raça', 'Idade', 'Tutor(es)', 'Próximo horário', 'Situação'], items.map(a => `<tr><td>${animalLink(a.id, a.name)}<small>${h(SEX[a.sex] || '')}${a.microchip ? ' · chip ' + h(a.microchip) : ''}</small></td><td>${h(a.species)}<small>${h(a.breed || '')}</small></td><td>${h(ageLabel(a.birth_date, Number(a.birth_estimated)))}</td><td>${h(a.tutors || '—')}</td><td>${h(a.next_visit ? datetime(a.next_visit) : '—')}</td><td>${badge(a.status)}</td></tr>`)) +
      `<div class="pager"><span>Página ${data.page} de ${pages}</span><div class="actions">${data.page > 1 ? button('Anterior', 'animal-page', data.page - 1) : ''}${data.page < pages ? button('Próxima', 'animal-page', data.page + 1) : ''}</div></div>` : empty(q ? 'Nenhum animal encontrado.' : 'Nenhum animal cadastrado.', 'Cadastre o animal já com o tutor responsável.', can('patients.write') ? button('Cadastrar animal', 'animal-new', '', 'btn btn--primary') : ''));
}
export async function tutoresPage() {
  const q = state.tutorQuery || ''; const data = await api('tutors', { query: { q, page: state.tutorPage || 1 } }); const pages = Math.max(1, Math.ceil(data.total / data.per_page));
  return head('Tutores', 'Pessoas responsáveis pelos animais. Um animal pode ter vários tutores com papéis diferentes: principal, financeiro e autorizado a receber informações.', can('patients.write') ? button('+ Novo tutor', 'tutor-new', '', 'btn btn--primary') : '') +
    `<form class="filters" id="tutor-filters">${field('Buscar', 'q', q, 'search', 'maxlength="100" placeholder="Nome, e-mail, telefone ou CPF"')}<button class="btn" type="submit">Pesquisar</button></form>` +
    panel(`${data.total} tutor(es)`, data.items.length ? table(['Tutor', 'Contato', 'Animais vinculados', 'Situação'], data.items.map(g => `<tr><td><a class="table-link" href="#tutor/${Number(g.id)}">${h(g.name)}</a></td><td>${h(g.phone || '—')}<small>${h(g.email || '')}</small></td><td>${Number(g.animals)}</td><td>${badge(g.status)}</td></tr>`)) +
      `<div class="pager"><span>Página ${data.page} de ${pages}</span><div class="actions">${data.page > 1 ? button('Anterior', 'tutor-page', data.page - 1) : ''}${data.page < pages ? button('Próxima', 'tutor-page', data.page + 1) : ''}</div></div>` : empty('Nenhum tutor encontrado.', 'Tutores também podem ser criados junto com o animal.'));
}
const roleTags = l => [Number(l.is_primary) ? 'Tutor principal' : '', Number(l.is_financial) ? 'Financeiro' : '', Number(l.can_receive_info) ? 'Recebe informações' : ''].filter(Boolean).map(x => `<span class="badge">${x}</span>`).join(' ');
const vigencia = l => `${h(dateLabel(l.valid_from))} a ${h(l.valid_until ? dateLabel(l.valid_until) : 'indeterminado')}${l.revoked_at ? `<small>revogado${l.revoke_reason ? ': ' + h(l.revoke_reason) : ''}</small>` : l.active === false || l.active === 0 ? '<small>fora da vigência</small>' : ''}`;
export async function tutorPage(id) {
  const d = await api(`tutors/${id}`); const g = d.tutor; state.currentTutor = g;
  const portal = can('portal.manage') ? await api(`tutors/${id}/portal`) : null;
  const links = d.links || [];
  return `<div class="page-head"><div><p class="small muted"><a href="#tutores">Tutores</a> / Ficha</p><h1>${h(g.name)}</h1></div><div class="actions">${can('patients.write') ? button('Editar', 'tutor-edit', g.id) : ''}</div></div>` +
    panel('Cadastro', `<div class="panel__body"><dl class="details-list">${[['Telefone', g.phone], ['E-mail', g.email], ['CPF', g.cpf], ['Preferência de contato', Object.fromEntries(CONTACT)[g.contact_preference]], ['Observações', g.notes]].map(([k, v]) => `<div><dt>${h(k)}</dt><dd>${h(v || '—')}</dd></div>`).join('')}</dl>${d.can_see_address ? `<h3>Endereço</h3><p class="muted" id="address-box">${g.has_address ? 'Endereço protegido.' : 'Não informado.'}</p>${g.has_address ? button('Mostrar endereço', 'tutor-address', g.id, 'btn btn--small') : ''}` : ''}</div>`) +
    panel('Animais vinculados', links.length ? table(['Animal', 'Papéis', 'Escopo', 'Vigência'], links.map(l => `<tr><td>${animalLink(l.animal_id, l.animal_name)}<small>${h(l.species || '')}${l.relation ? ' · ' + h(l.relation) : ''}</small></td><td>${roleTags(l)}</td><td>${h((l.scope || []).map(x => SCOPES[x] || x).join(', ') || '—')}</td><td>${vigencia(l)}</td></tr>`)) : empty('Nenhum animal vinculado.')) +
    (portal ? panel('Portal do tutor', `<div class="panel__body"><p class="small muted">O portal mostra somente os animais com vínculo vigente, autorização para receber informações e consentimento de portal registrado, conforme o escopo de cada vínculo. Prontuário nunca aparece.</p>${!portal.enabled ? '<p class="notice">O portal está desativado nas Configurações.</p>' : ''}${portal.account ? table(['Acesso', 'Situação', 'Último acesso', ''], [`<tr><td>${h(portal.account.email)}</td><td>${badge(portal.account.status)}${portal.account.status === 'invited' && portal.account.invite_expires_at ? `<small>convite até ${h(datetime(portal.account.invite_expires_at))}</small>` : ''}</td><td>${h(portal.account.last_login_at ? datetime(portal.account.last_login_at) : '—')}</td><td>${portal.account.status !== 'revoked' ? button('Revogar', 'portal-revoke', portal.account.id, 'btn btn--small btn--danger') : ''}</td></tr>`]) : '<p class="muted">Nenhum acesso criado.</p>'}${portal.animals.length ? `<h3>Animais no portal</h3><ul class="vt-portal-animals">${portal.animals.map(a => `<li>${a.active && a.can_receive_info && a.consent ? '✓' : '✗'} ${h(a.animal_name)}<small>${!a.can_receive_info ? 'sem autorização para receber informações' : !a.consent ? 'consentimento de portal não registrado' : h((a.scope || []).map(x => SCOPES[x] || x).join(', ') || 'sem escopo')}</small></li>`).join('')}</ul>` : ''}</div>`, portal.enabled ? button(portal.account && portal.account.status === 'active' ? 'Reenviar convite' : '+ Convidar', 'tutor-portal-invite', g.id, 'btn btn--small btn--primary') : '') : '');
}

// ---------- Ficha do animal: aba de dados ----------
export function animalDataTab(data) {
  const c = data.patient; const links = data.tutors || [];
  const pairs = [['Nome', c.name], ['Espécie', c.species], ['Raça', c.breed], ['Sexo', SEX[c.sex]], ['Situação reprodutiva', REPRO[c.reproductive_status]], ['Nascimento', c.birth_date ? `${dateLabel(c.birth_date)}${Number(c.birth_estimated) ? ' (estimado)' : ''}` : '—'], ['Idade', ageLabel(c.birth_date, Number(c.birth_estimated))], ['Pelagem', c.coat], ['Microchip', c.microchip], ['Situação', labels[c.status] + (c.status_note ? ` · ${c.status_note}` : '')], ['Observações', c.notes]];
  const writer = can('patients.write') && !['merged'].includes(c.status);
  return panel('Cadastro do animal', `<div class="panel__body"><dl class="details-list">${pairs.map(([k, v]) => `<div><dt>${h(k)}</dt><dd>${h(v || '—')}</dd></div>`).join('')}</dl></div>`, writer ? `<div class="actions">${button('Editar', 'animal-edit', c.id, 'btn btn--small')}${button('Situação', 'animal-status', c.id, 'btn btn--small')}${can('patients.merge') ? button('Unificar duplicado', 'patient-merge', c.id, 'btn btn--small btn--text') : ''}</div>` : '') +
    panel('Tutores e autorizações', links.length ? table(['Tutor', 'Papéis', 'Escopo', 'Vigência', ''], links.map(l => `<tr><td><a class="table-link" href="#tutor/${Number(l.tutor_id)}">${h(l.name)}</a><small>${h([l.relation, l.phone, l.email].filter(Boolean).join(' · '))}</small></td><td>${roleTags(l)}</td><td>${h((l.scope || []).map(x => SCOPES[x] || x).join(', ') || '—')}</td><td>${vigencia(l)}</td><td>${!l.revoked_at && writer ? button('Revogar', 'tutor-link-revoke', l.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : empty('Nenhum tutor vinculado.'), writer ? button('+ Vincular tutor', 'tutor-link-new', c.id, 'btn btn--small') : '');
}
export async function weightsTab(id, status) {
  const r = await api(`animals/${id}/weights`); const canWrite = can('clinical.assist') || can('clinical.write');
  const rows = r.items; const max = Math.max(...rows.map(w => Number(w.weight_kg)), 0.001);
  const chart = rows.length > 1 ? `<div class="vt-weight-chart" role="img" aria-label="Evolução do peso">${rows.slice(0, 24).reverse().map(w => `<span style="height:${Math.max(6, Math.round(Number(w.weight_kg) / max * 100))}%" title="${h(dateLabel(String(w.measured_at).slice(0, 10)))}: ${h(kg(w.weight_kg))}"></span>`).join('')}</div>` : '';
  const vi = await api('vitals', { query: { animal_id: id } }); const defs = vi.definitions || {};
  const vtext = vals => Object.entries(vals || {}).map(([k, v]) => `${h(defs[k]?.label || k)}: <strong>${h(String(v).replace('.', ','))}</strong> ${h(defs[k]?.unit || '')}`).join(' · ');
  const vitals = panel('Sinais vitais', vi.items.length ? table(['Data', 'Medidas', 'Registrado por'], vi.items.slice(0, 30).map(v => `<tr><td>${h(datetime(v.measured_at))}</td><td>${vtext(v.values)}</td><td>${h(v.recorded_by || '—')}</td></tr>`)) : empty('Nenhum registro de sinais vitais.'), canWrite && status === 'active' ? button('+ Sinais vitais', 'vitals-new', id, 'btn btn--small') : '');
  return vitals + panel('Histórico de peso', (rows.length ? chart + table(['Data', 'Peso', 'Registrado por', ''], rows.map(w => `<tr><td>${h(datetime(w.measured_at))}</td><td><strong>${h(kg(w.weight_kg))}</strong></td><td>${h(w.recorded_by || '—')}</td><td>${canWrite ? button('Marcar erro', 'weight-error', w.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : empty('Nenhuma pesagem registrada.', 'Pesagens marcadas como erro somem da lista, mas ficam na auditoria.')), canWrite && status === 'active' ? button('+ Pesagem', 'weight-new', id, 'btn btn--small btn--primary') : '');
}
const prevRow = (x, writer) => `<tr><td>${h(PREV[x.category] || x.category)}<small>${h(x.name)}</small></td><td>${badge(x.status)}</td><td>${x.status === 'applied' ? h(dateLabel(x.applied_on)) : x.status === 'planned' ? 'Previsto: ' + h(dateLabel(x.planned_on)) : '—'}${x.next_due_on ? `<small>próxima: ${h(dateLabel(x.next_due_on))}</small>` : ''}</td><td>${h([x.manufacturer, x.lot ? 'lote ' + x.lot : '', x.lot_expires_on ? 'val. ' + dateLabel(x.lot_expires_on) : '', x.dose].filter(Boolean).join(' · ') || '—')}</td><td>${h(x.professional_name || x.created_by_name || '—')}${x.cancel_reason ? `<small>${h(x.cancel_reason)}</small>` : ''}</td><td><div class="actions">${writer && x.status === 'planned' ? button('Registrar aplicação', 'preventive-apply', `${x.id}|${x.version}`, 'btn btn--small btn--primary') : ''}${writer && x.status !== 'canceled' ? button('Cancelar', 'preventive-cancel', x.id, 'btn btn--small btn--text') : ''}</div></td></tr>`;
export async function preventiveTab(id, status) {
  const r = await api('preventive', { query: { animal_id: id } }); state.preventiveData = r; const writer = can('clinical.write') && state.user.is_professional;
  const planned = r.items.filter(x => x.status === 'planned'); const other = r.items.filter(x => x.status !== 'planned');
  const cols = ['Tipo', 'Situação', 'Data', 'Produto / lote', 'Responsável', ''];
  return `<div class="notice notice--neutral">${h(r.note)}</div>` + panel('Previstos', planned.length ? table(cols, planned.map(x => prevRow(x, writer))) : empty('Nada previsto.', 'O veterinário registra cada previsão com a data que definir.'), writer && status === 'active' ? button('+ Prever', 'preventive-new', `${id}|planned`, 'btn btn--small') + button('+ Registrar aplicação', 'preventive-new', `${id}|applied`, 'btn btn--small btn--primary') : '') +
    panel('Aplicados e cancelados', other.length ? table(cols, other.map(x => prevRow(x, writer))) : empty('Nenhuma aplicação registrada.'));
}

// ---------- Formulários ----------
function tutorFields(g = {}) {
  return `${field('Nome completo', 'name', g.name, 'text', 'maxlength="160" autocomplete="off"', true)}${field('Telefone', 'phone', g.phone, 'tel', 'maxlength="30"')}${field('E-mail', 'email', g.email, 'email', 'maxlength="254"')}${field('CPF (opcional)', 'cpf', g.cpf, 'text', 'maxlength="14" inputmode="numeric"')}${select('Preferência de contato', 'contact_preference', CONTACT, g.contact_preference || 'whatsapp')}`;
}
async function tutorForm(id = '') {
  const g = id ? (await api(`tutors/${id}`)).tutor : null;
  const box = modal(g ? 'Editar tutor' : 'Novo tutor', `<form><div class="form-grid">${tutorFields(g || {})}${area('Observações administrativas', 'notes', g?.notes || '', 'maxlength="500"')}${area('Endereço (guardado cifrado)', 'address', '', `maxlength="400"${g?.has_address ? ' placeholder="Deixe em branco para manter o atual"' : ''}`)}</div>${formFoot()}</form>`);
  formHandler(box, d => { if (g && !d.address) delete d.address; return g ? api(`tutors/${g.id}`, { body: { ...d, version: Number(g.version) } }) : api('tutors', { body: d }); }, async r => { closeModal(); toast('Tutor salvo.'); if (!g && r?.id) location.hash = `tutor/${r.id}`; else refresh(); });
}
/** Busca de tutor existente ou cadastro de um novo no mesmo formulário. */
function tutorChooser(prefix = '') {
  return `<fieldset class="full vt-tutor-choice"><legend>Tutor *</legend><div class="segmented" role="radiogroup"><label><input type="radio" name="${prefix}tutor_mode" value="existing" checked> Já cadastrado</label><label><input type="radio" name="${prefix}tutor_mode" value="new"> Novo tutor</label></div><div data-tutor-existing class="form-grid"><label class="field"><span>Buscar tutor</span><input type="search" data-tutor-search maxlength="100" placeholder="Nome, telefone ou CPF" autocomplete="off"></label><label class="field"><span>Tutor</span><select name="tutor_id"><option value="">Digite para buscar</option></select></label></div><div data-tutor-new class="form-grid" hidden>${tutorFields()}</div></fieldset>`;
}
function bindTutorChooser(box, preset) {
  const input = box.querySelector('[data-tutor-search]'); const sel = box.querySelector('select[name=tutor_id]'); let timer, rev = 0;
  if (preset) sel.innerHTML = `<option value="${preset.id}" selected>${h(preset.name)}</option>`;
  input?.addEventListener('input', () => { clearTimeout(timer); const mine = ++rev; if (input.value.trim().length < 2) return; timer = setTimeout(async () => { try { const r = await api('tutors', { query: { q: input.value.trim() } }); if (mine !== rev) return; sel.innerHTML = r.items.length ? r.items.map(g => `<option value="${g.id}">${h(g.name)}${g.phone ? ' · ' + h(g.phone) : ''}</option>`).join('') : '<option value="">Nenhum tutor encontrado</option>'; } catch (e) { toast(e.message, true); } }, 250); });
  const toggle = () => { const mode = box.querySelector('input[name$=tutor_mode]:checked').value; const ex = box.querySelector('[data-tutor-existing]'); const nw = box.querySelector('[data-tutor-new]'); ex.hidden = mode !== 'existing'; nw.hidden = mode !== 'new'; nw.querySelector('[name=name]').required = mode === 'new'; sel.required = mode === 'existing'; };
  box.querySelectorAll('input[name$=tutor_mode]').forEach(r => r.addEventListener('change', toggle)); toggle();
}
function tutorPayload(d) { const t = { name: d.name, phone: d.phone, email: d.email, cpf: d.cpf, contact_preference: d.contact_preference }; ['name', 'phone', 'email', 'cpf', 'contact_preference'].forEach(k => delete d[k]); return t; }
async function animalForm(id = '') {
  const data = id ? await api(`animals/${id}`) : null; const c = data?.patient; const species = await speciesOptions();
  const preset = !c && state.currentTutor ? state.currentTutor : null;
  const animalFields = `${field('Nome do animal', c ? 'name' : 'animal_name', c?.name, 'text', 'maxlength="120" autocomplete="off"', true)}${select('Espécie', 'species_id', species, c?.species_id || species[0]?.[0], true)}${field('Raça', 'breed', c?.breed, 'text', 'maxlength="80" placeholder="Ex.: SRD"')}${select('Sexo', 'sex', Object.entries(SEX), c?.sex || 'unknown')}${select('Situação reprodutiva', 'reproductive_status', Object.entries(REPRO), c?.reproductive_status || 'unknown')}${field('Nascimento', 'birth_date', c?.birth_date || '', 'date', `max="${today()}"`)}${check('Data estimada', 'birth_estimated', Number(c?.birth_estimated))}${field('Pelagem', 'coat', c?.coat, 'text', 'maxlength="80"')}${field('Microchip', 'microchip', c?.microchip, 'text', 'maxlength="30" pattern="[A-Za-z0-9-]{6,30}"')}${area('Observações administrativas', 'notes', c?.notes || '', 'maxlength="4000"')}`;
  const box = modal(c ? 'Editar animal' : 'Novo animal', `<form><div class="form-grid">${animalFields}${c ? '' : tutorChooser()}</div>${!c ? field('Relação do tutor com o animal (opcional)', 'relation', '', 'text', 'maxlength="60" placeholder="Ex.: tutora, cuidador"') : ''}<div data-dup></div>${formFoot()}</form>`, true);
  if (!c) bindTutorChooser(box, preset);
  let confirmDup = false;
  formHandler(box, async (d, f) => {
    d.birth_estimated = f.elements.birth_estimated.checked; d.birth_date = d.birth_date || null;
    if (c) return api(`animals/${c.id}`, { body: { ...d, version: Number(c.version) } });
    const mode = d.tutor_mode; delete d.tutor_mode; const tutor = tutorPayload(d); d.name = d.animal_name; delete d.animal_name;
    const body = { ...d, confirm_duplicate: confirmDup, ...(mode === 'new' ? { tutor } : { tutor_id: Number(d.tutor_id) || null }) };
    if (mode === 'new') delete body.tutor_id;
    try { return await api('animals', { body }); } catch (e) {
      if (e.code === 'possible_duplicate') { confirmDup = true; box.querySelector('[data-dup]').innerHTML = `<div class="notice">Este tutor já tem animal com o mesmo nome e espécie: ${(e.fields?.items || []).map(x => `<a href="#animal/${Number(x.id)}/dados">${h(x.name)}</a>`).join(', ')}. Confira; se for outro animal, salve de novo para confirmar.</div>`; }
      throw e;
    }
  }, async r => { closeModal(); toast('Animal salvo.'); state.currentTutor = null; if (!c && r?.id) location.hash = `animal/${r.id}/dados`; else refresh(); });
}
function linkForm(animalId) {
  const box = modal('Vincular tutor', `<form><div class="form-grid">${tutorChooser()}${field('Relação com o animal', 'relation', '', 'text', 'maxlength="60"')}</div><fieldset class="full"><legend>Papéis</legend>${check('Tutor principal', 'is_primary')}${check('Responsável financeiro', 'is_financial')}${check('Autorizado a receber informações', 'can_receive_info')}</fieldset><fieldset class="full"><legend>Escopo no portal e nas informações</legend>${Object.entries(SCOPES).map(([k, l]) => check(l, 'scope_' + k)).join('')}<p class="small muted">Agenda, vacinas, documentos e retornos exigem "autorizado a receber informações".</p></fieldset><div class="form-grid">${field('Vigente desde', 'valid_from', today(), 'date', '', true)}${field('Vigente até (opcional)', 'valid_until', '', 'date')}</div>${formFoot('Vincular')}</form>`, true);
  bindTutorChooser(box);
  formHandler(box, (d, f) => {
    const mode = d.tutor_mode; const tutor = tutorPayload(d);
    const body = { relation: d.relation, valid_from: d.valid_from, valid_until: d.valid_until || null, is_primary: f.elements.is_primary.checked, is_financial: f.elements.is_financial.checked, can_receive_info: f.elements.can_receive_info.checked, scope: Object.keys(SCOPES).filter(k => f.elements['scope_' + k].checked) };
    return api(`animals/${animalId}/tutors`, { body: mode === 'new' ? { ...body, ...tutor } : { ...body, tutor_id: Number(d.tutor_id) } });
  }, done('Tutor vinculado.'));
}
function statusForm(animal) {
  const box = modal('Situação do cadastro', `<form>${select('Situação', 'status', [['active', 'Ativo'], ['archived', 'Arquivado'], ['deceased', 'Óbito'], ['transferred', 'Transferido']], animal.status === 'merged' ? 'active' : animal.status, true)}${area('Observação (obrigatória exceto para reativar)', 'note', '', 'maxlength="300"')}<p class="small muted">Nada é apagado. Previsões de vacinas e preventivos pendentes são canceladas ao arquivar, registrar óbito ou transferência. Horários futuros precisam ser cancelados antes.</p>${formFoot()}</form>`);
  formHandler(box, d => api(`animals/${animal.id}/status`, { body: d }), done('Situação atualizada.'));
}
function weightForm(animalId) {
  const box = modal('Nova pesagem', `<form><div class="form-grid">${field('Peso (kg)', 'weight_kg', '', 'text', 'inputmode="decimal" maxlength="10" placeholder="Ex.: 12,4"', true)}${field('Data e hora', 'measured_at', '', 'datetime-local', 'step="60"')}</div><p class="small muted">Em branco, usa o horário atual.</p>${formFoot()}</form>`);
  formHandler(box, d => api('weights', { body: { animal_id: Number(animalId), weight_kg: d.weight_kg, ...(d.measured_at ? { measured_at: d.measured_at } : {}) } }), done('Pesagem registrada.'));
}
const lotOptions = lots => [['', 'Sem baixa de estoque (lote informado manualmente)'], ...lots.map(l => [l.id, `${l.product_name} · lote ${l.lot} · val. ${dateLabel(l.expires_on)} · ${qtyLabel(l.qty)} disp.`])];
const applyFields = lots => `${select('Lote do estoque', 'lot_id', lotOptions(lots), '')}<div data-manual class="form-grid">${field('Fabricante', 'manufacturer', '', 'text', 'maxlength="120"')}${field('Lote', 'lot', '', 'text', 'maxlength="40"')}${field('Validade do lote', 'lot_expires_on', '', 'date')}</div>${field('Dose / apresentação (texto do veterinário)', 'dose', '', 'text', 'maxlength="40"')}${field('Data da aplicação', 'applied_on', today(), 'date', `max="${today()}"`, true)}${field('Próxima dose (definida pelo veterinário)', 'next_due_on', '', 'date')}`;
function bindManual(box) { const sel = box.querySelector('[name=lot_id]'); const m = box.querySelector('[data-manual]'); const t = () => { m.hidden = !!sel.value; }; sel?.addEventListener('change', t); t(); }
async function preventiveForm(animalId, status) {
  const r = state.preventiveData || await api('preventive', { query: { animal_id: animalId } });
  const box = modal(status === 'planned' ? 'Prever vacina ou preventivo' : 'Registrar aplicação', `<form><div class="form-grid">${select('Tipo', 'category', Object.entries(PREV), 'vaccine', true)}${field('Nome / produto', 'name', '', 'text', 'maxlength="160" placeholder="Como o veterinário registra"', true)}${status === 'planned' ? field('Data prevista', 'planned_on', '', 'date', `min="${today()}"`, true) + area('Observação', 'notes', '', 'maxlength="500"') : applyFields(r.lots || []) + check('Criar a próxima previsão na data informada', 'schedule_next') + area('Observação', 'notes', '', 'maxlength="500"')}</div><p class="small muted">O sistema não calcula datas nem doses: tudo é informado pelo veterinário.</p>${formFoot()}</form>`, true);
  if (status !== 'planned') bindManual(box);
  formHandler(box, (d, f) => { d.lot_id = d.lot_id || null; d.next_due_on = d.next_due_on || null; d.lot_expires_on = d.lot_expires_on || null; return api('preventive', { body: { ...d, animal_id: Number(animalId), status } }).then(async x => { if (status === 'applied' && f.elements.schedule_next?.checked && d.next_due_on) await api('preventive', { body: { animal_id: Number(animalId), category: d.category, name: d.name, status: 'planned', planned_on: d.next_due_on } }); return x; }); }, done(status === 'planned' ? 'Previsão registrada.' : 'Aplicação registrada.'));
}
async function preventiveApply(id, version) {
  const r = state.preventiveData; const x = r?.items.find(i => Number(i.id) === Number(id));
  const box = modal('Registrar aplicação', `<p>${h(PREV[x?.category] || '')} · <strong>${h(x?.name || '')}</strong> · previsto para ${h(dateLabel(x?.planned_on))}</p><form><div class="form-grid">${applyFields(r?.lots || [])}${check('Criar a próxima previsão na data informada', 'schedule_next')}${area('Observação', 'notes', '', 'maxlength="500"')}</div>${formFoot('Registrar')}</form>`, true);
  bindManual(box);
  formHandler(box, (d, f) => api(`preventive/${id}/apply`, { body: { ...d, version: Number(version), lot_id: d.lot_id || null, next_due_on: d.next_due_on || null, lot_expires_on: d.lot_expires_on || null, schedule_next: f.elements.schedule_next.checked } }), done('Aplicação registrada.'));
}
async function portalInvite(tutorId) {
  const g = (await api(`tutors/${tutorId}`)).tutor;
  const box = modal('Convite para o portal do tutor', `<form><div class="form-grid">${field('E-mail de acesso', 'email', g.email || '', 'email', 'maxlength="254"', true)}${field('Validade do convite (horas)', 'valid_hours', '72', 'number', 'min="1" max="336"', true)}</div><p class="small muted">Exige consentimento de portal registrado em cada animal. O link vale uma vez e pode ser revogado.</p>${formFoot('Gerar convite')}</form>`);
  formHandler(box, d => api(`tutors/${tutorId}/portal/invite`, { body: { email: d.email, valid_hours: Number(d.valid_hours) } }), r => {
    const link = new URL('../' + r.path.replace(/^vet\//, ''), location.href.replace(/#.*$/, '')).href;
    modal('Convite gerado', `<p>${h(r.note)}</p><label class="field full"><span>Link de ativação (válido até ${h(datetime(r.expires_at))})</span><input readonly value="${h(link)}" onclick="this.select()"></label><div class="form-actions"><button class="btn btn--primary" type="button" data-copy>Copiar link</button></div>`);
    document.querySelector('[data-copy]').onclick = async () => { try { await navigator.clipboard.writeText(link); toast('Link copiado.'); } catch { toast('Copie o link manualmente.', true); } };
    refresh();
  });
}
async function speciesForm(id = '') {
  const r = await api('species'); const s = id ? r.items.find(x => Number(x.id) === Number(id)) : null;
  const box = modal(s ? 'Editar espécie' : 'Nova espécie', `<form>${field('Nome', 'name', s?.name, 'text', 'maxlength="60"', true)}<fieldset class="full"><legend>Sinais vitais exibidos no atendimento</legend>${Object.entries(r.vitals).map(([k, v]) => check(`${v.label} (${v.unit})`, 'v_' + k, !s || (s.vitals || []).length === 0 || s.vitals.includes(k))).join('')}<p class="small muted">Apenas organiza o formulário; não há faixas de referência automáticas.</p></fieldset>${check('Ativa', 'active', !s || Number(s.active))}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(s ? `species/${s.id}` : 'species', { body: { name: d.name, active: f.elements.active.checked, vitals: Object.keys(r.vitals).filter(k => f.elements['v_' + k].checked) } }), done('Espécie salva.'));
}
export async function speciesPanel() {
  const r = await api('species');
  return panel('Espécies', table(['Espécie', 'Sinais vitais no formulário', 'Situação', ''], r.items.map(s => `<tr><td>${h(s.name)}</td><td>${h((s.vitals || []).length ? s.vitals.map(k => r.vitals[k]?.label || k).join(', ') : 'Todos')}</td><td>${badge(Number(s.active) ? 'active' : 'inactive')}</td><td>${button('Editar', 'species-edit', s.id, 'btn btn--small')}</td></tr>`)), button('+ Espécie', 'species-new', '', 'btn btn--small'));
}

export function animalActions(id, a2, a3, rawId) {
  return {
    'animal-page': () => { state.animalPage = Number(id); refresh(); }, 'tutor-page': () => { state.tutorPage = Number(id); refresh(); },
    'animal-new': () => animalForm(), 'animal-edit': () => animalForm(id), 'animal-status': () => statusForm(state.currentPatient),
    'tutor-new': () => { state.currentTutor = null; return tutorForm(); }, 'tutor-edit': () => tutorForm(id),
    'tutor-address': async () => { const r = await api(`tutors/${id}/address`); const el = document.querySelector('#address-box'); if (el) el.textContent = r.address || 'Não informado.'; },
    'tutor-link-new': () => linkForm(id),
    'tutor-link-revoke': () => confirmAction('Revogar vínculo do tutor', 'O tutor deixa de receber informações e perde o acesso deste animal no portal imediatamente. O histórico é preservado. O animal precisa manter ao menos um tutor.', d => api(`tutor-links/${id}/revoke`, { body: { reason: d.reason } }), { reason: true, label: 'Revogar' }),
    'tutor-portal-invite': () => portalInvite(id),
    'weight-new': () => weightForm(id), 'weight-error': () => confirmAction('Marcar pesagem como erro', 'A pesagem sai do histórico exibido e fica registrada na auditoria.', d => api(`weights/${id}/error`, { body: { reason: d.reason } }), { reason: true, label: 'Marcar erro' }),
    'preventive-new': () => preventiveForm(id, a2 || 'planned'), 'preventive-apply': () => preventiveApply(id, a2),
    'preventive-cancel': () => confirmAction('Cancelar registro', 'O registro fica no histórico como cancelado. Se houve baixa de estoque, registre um ajuste caso o produto não tenha sido usado.', async d => { const r = await api(`preventive/${id}/cancel`, { body: { reason: d.reason } }); if (r.stock_note) toast(r.stock_note); }, { reason: true, label: 'Cancelar registro' }),
    'species-new': () => speciesForm(), 'species-edit': () => speciesForm(id),
    'idempotency': () => uuid(),
  };
}

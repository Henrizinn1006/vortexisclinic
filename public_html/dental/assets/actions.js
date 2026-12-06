import { state, api, apiUrl, h, money, moneyInput, today, addDays, dateLabel, datetime, timeLabel, localISO, minutesBetween, labels, badge, can, isManager, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, saveDownload, uuid, proOptions, roomOptions, equipmentOptions, methodOptions } from './core.js';
import { renderView, pairs } from './views.js';
import { perioTable, orthoPairs, chartActions } from './chart.js';
import { treatmentActions } from './treatment.js';
import { stockActions } from './stock.js';

// Vortexis Dental: formulários e ações. Todo conteúdo clínico é escrito e validado pelo dentista; o sistema organiza e registra, não diagnostica nem prescreve.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const done = (message = 'Alterações salvas.') => async () => { closeModal(); toast(message); refresh(); };
let svcCache = null;
export async function services() { if (!svcCache) svcCache = (await api('procedures', { query: { active: '1' } })).items; setTimeout(() => { svcCache = null; }, 30000); return svcCache; }
export const svcOptions = (list, empty = 'Selecione') => [['', empty], ...list.filter(p => Number(p.active)).map(p => [p.id, `${p.code ? p.code + ' · ' : ''}${p.name} · ${p.duration_minutes} min · ${money(p.price)}`])];
const contactOptions = [['whatsapp', 'WhatsApp'], ['telefone', 'Telefone'], ['email', 'E-mail'], ['nenhum', 'Não contatar']];
const eventText = e => { try { const d = JSON.parse(e.details); return d.reason ? `<small>${h(d.reason)}</small>` : d.to && d.from ? `<small>${h(labels[d.from] || d.from)} → ${h(labels[d.to] || d.to)}</small>` : ''; } catch { return ''; } };
const fmt = (v, d = 1) => v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString('pt-BR', { maximumFractionDigits: d });
const revisionsTable = (list, action, id) => list.length ? `<details><summary>Histórico de versões (${list.length})</summary>${table(['Versão', 'Data', 'Pessoa', 'Motivo', ''], list.map(r => `<tr><td>v${Number(r.version)}</td><td>${h(datetime(r.created_at))}</td><td>${h(r.actor_name)}</td><td>${h(r.reason)}</td><td>${button('Ver', action, `${id}|${r.version}`, 'btn btn--small')}</td></tr>`))}</details>` : '';

/** Seletor de paciente com busca no servidor. */
export function patientPicker(preset = null) {
  return `<div class="dt-picker full form-grid">${preset ? '' : `<label class="field"><span>Buscar paciente *</span><input type="search" data-patient-search placeholder="Digite nome, telefone ou CPF" maxlength="100" autocomplete="off"></label>`}<label class="field" data-patient-choice ${preset ? '' : 'hidden'}><span>Paciente *</span><select name="patient_id" required>${preset ? `<option value="${preset.id}" selected>${h(preset.name)}</option>` : '<option value="">Selecione</option>'}</select></label></div>`;
}
export function bindPatientPicker(box, onChange) {
  const input = box.querySelector('[data-patient-search]'); const sel = box.querySelector('select[name=patient_id]'); let timer, rev = 0;
  input?.addEventListener('input', () => { clearTimeout(timer); const mine = ++rev; if (input.value.trim().length < 2) return; timer = setTimeout(async () => { const r = await api('patients', { query: { q: input.value.trim(), status: 'active' } }); if (mine !== rev) return; sel.innerHTML = r.items.length ? r.items.map(c => `<option value="${c.id}">${h(c.name)}${c.phone ? ' · ' + h(c.phone) : ''}</option>`).join('') : '<option value="">Nenhum paciente encontrado</option>'; box.querySelector('[data-patient-choice]').hidden = false; sel.dispatchEvent(new Event('change')); }, 250); });
  sel?.addEventListener('change', () => onChange?.(sel.value)); if (sel?.value) onChange?.(sel.value);
}
export const presetPatient = async id => state.currentPatient && Number(state.currentPatient.id) === Number(id) ? state.currentPatient : (await api(`patients/${id}`)).patient;
const PURPOSES = [['consulta', 'Consulta / avaliação'], ['procedimento', 'Procedimento'], ['retorno', 'Retorno'], ['manutencao', 'Manutenção ortodôntica'], ['urgencia', 'Urgência']];

// ---------- Agenda ----------
async function appointmentForm(preset = '') {
  const list = await services(); let patient = null; let start = '';
  if (preset.startsWith('patient:')) patient = await presetPatient(preset.slice(8)); else if (preset) start = preset;
  if (!start) start = localISO(new Date(Date.now() + 3600000)).slice(0, 14) + '00';
  const days = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
  const box = modal('Novo agendamento', `<form><div class="form-grid">${patientPicker(patient)}${select('Finalidade', 'purpose', PURPOSES, 'consulta', true)}${select('Procedimento (opcional)', 'service_id', svcOptions(list, 'Sem procedimento definido'), '')}${select('Dentista', 'professional_id', proOptions(), state.agendaPro || (state.user.is_professional ? state.user.id : ''), true)}${select('Cadeira', 'room_id', roomOptions(true, 'Sem cadeira definida'), state.agendaRoom || '')}${select('Equipamento', 'equipment_id', equipmentOptions(), '')}${field('Início', 'start_local', start, 'datetime-local', 'step="300"', true)}${field('Duração (min)', 'duration_minutes', '', 'number', 'min="5" max="720" placeholder="Padrão do procedimento ou 30"')}${field('Valor (R$)', 'price', '', 'text', 'inputmode="decimal" placeholder="Opcional"')}<label class="field" data-plan-field hidden><span>Plano de tratamento</span><select name="treatment_plan_id"><option value="">Sem vínculo com plano</option></select></label></div>
    <fieldset class="full"><legend>Repetir (opcional, ex.: manutenções)</legend><div class="dt-weekdays">${days.map((d, i) => `<label class="check"><input type="checkbox" name="wd_${i}"> ${d}</label>`).join('')}</div>${field('Total de horários da série', 'rec_count', '', 'number', 'min="2" max="60" placeholder="Ex.: 6"')}<p class="small muted">A série é criada inteira ou nenhum horário é criado, se algum estiver indisponível (dentista, cadeira ou equipamento).</p></fieldset>
    ${area('Observações operacionais (sem dados clínicos)', 'notes', '', 'maxlength="500"')}${formFoot('Agendar')}</form>`, true);
  const loadPlans = async id => {
    const wrap = box.querySelector('[data-plan-field]');
    if (!id || !can('treatment.read')) { wrap.hidden = true; return; }
    try { const r = await api('plans', { query: { patient_id: id } }); const open = r.items.filter(p => ['accepted', 'in_progress', 'presented', 'draft'].includes(p.status)); wrap.querySelector('select').innerHTML = '<option value="">Sem vínculo com plano</option>' + open.map(p => `<option value="${p.id}">${h(p.title)} · ${h(p.status_label)}</option>`).join(''); wrap.hidden = !open.length; } catch { wrap.hidden = true; }
  };
  bindPatientPicker(box, loadPlans);
  formHandler(box, (d, f) => {
    const weekdays = days.map((_, i) => i).filter(i => f.elements['wd_' + i].checked);
    const body = { kind: 'appointment', patient_id: d.patient_id, purpose: d.purpose, service_id: d.service_id || null, professional_id: d.professional_id, start_local: d.start_local, duration_minutes: d.duration_minutes || 0, price: d.price || null, room_id: d.room_id || null, equipment_id: d.equipment_id || null, treatment_plan_id: d.treatment_plan_id || null, notes: d.notes };
    if (weekdays.length || d.rec_count) { if (!weekdays.length || Number(d.rec_count) < 2) throw new Error('Para repetir, marque os dias da semana e o total de horários.'); body.recurrence = { weekdays, count: Number(d.rec_count) }; }
    return api('appointments', { body });
  }, async r => { closeModal(); toast(r?.ids ? `${r.ids.length} horários agendados.` : 'Horário agendado.'); refresh(); });
}
function blockForm() {
  const start = localISO(new Date(Date.now() + 3600000)).slice(0, 14) + '00';
  const box = modal('Bloquear horário', `<form><div class="form-grid">${select('Dentista', 'professional_id', proOptions(), state.agendaPro || (state.user.is_professional ? state.user.id : ''), true)}${select('Cadeira (opcional)', 'room_id', roomOptions(), '')}${select('Equipamento (opcional)', 'equipment_id', equipmentOptions(), '')}${field('Início', 'start_local', start, 'datetime-local', 'step="300"', true)}${field('Duração (min)', 'duration_minutes', 60, 'number', 'min="5" max="720"', true)}</div>${field('Motivo', 'notes', '', 'text', 'maxlength="500" placeholder="Ex.: curso, reunião, almoço"')}${formFoot('Bloquear')}</form>`);
  formHandler(box, d => api('appointments', { body: { ...d, kind: 'block', room_id: d.room_id || null, equipment_id: d.equipment_id || null } }), done('Horário bloqueado.'));
}
async function appointmentOpen(id) {
  const a = await api(`appointments/${id}`); const block = a.kind === 'block'; state.openAppointment = a;
  const verbs = { confirmed: 'Confirmar', in_progress: 'Iniciar atendimento', scheduled: 'Desfazer confirmação' };
  const statusButtons = a.transitions.map(s => s === 'completed' ? button('Concluir', 'appointment-complete', a.id, 'btn btn--primary') : ['canceled', 'no_show'].includes(s) ? button(s === 'no_show' ? 'Registrar falta' : 'Cancelar', 'appointment-cancel', `${a.id}|${s}|${a.version}`, 'btn btn--danger') : button(verbs[s] || labels[s], 'quick-status', `${a.id}|${s}|${a.version}`)).join('');
  const pro = can('clinical.write') && state.user.is_professional;
  modal(block ? 'Horário bloqueado' : a.patient_name, `${pairs([['Quando', `${datetime(a.start_at)} – ${timeLabel(a.end_at)}`], ['Dentista', a.professional_name], ['Cadeira', a.room_name], ['Equipamento', a.equipment_name], ...(block ? [['Motivo', a.notes]] : [['Finalidade', a.purpose_label || a.purpose], ['Procedimento', a.service_name], ['Plano de tratamento', a.plan_title], ['Situação', labels[a.status]], ['Série', a.series_key ? `${a.series_future} consulta(s) desta série a partir deste horário` : ''], ['Observações', a.notes]])])}
    ${a.rescheduled_from_id ? `<p class="small muted">Reagendado a partir do horário #${Number(a.rescheduled_from_id)}.</p>` : ''}
    <div class="actions dt-modal-actions">${block ? (can('schedule.write') && a.status !== 'canceled' ? button('Remover bloqueio', 'block-remove', a.id, 'btn btn--danger') : '') : `${can('schedule.write') ? statusButtons : ''}${can('schedule.write') && ['scheduled', 'confirmed'].includes(a.status) ? button('Reagendar', 'appointment-reschedule', a.id) + button('Editar', 'appointment-edit', a.id) : ''}${['scheduled', 'confirmed'].includes(a.status) ? button('Lembrete WhatsApp', 'appointment-reminder', a.id) : ''}${pro && !a.record_id && ['in_progress', 'completed'].includes(a.status) ? button('Registrar consulta', 'record-new', `${a.patient_id}|consultation|${a.id}`) : ''}${a.record_id && can('clinical.read') ? button('Ver registro', 'record-open', a.record_id) : ''}${a.status === 'completed' && can('finance.write') && !a.receivable_id && !a.patient_package_id && Number(a.price) > 0 ? button('Gerar cobrança', 'receivable-new', `${a.patient_id}|${a.id}|${a.price}`) : ''}${a.receivable_id ? button('Ver cobrança', 'receivable-open', a.receivable_id) : ''}${['completed', 'no_show', 'canceled'].includes(a.status) && isManager() ? button('Reabrir (estorno)', 'appointment-reopen', `${a.id}|${a.version}`, 'btn btn--text') : ''}<a class="btn btn--text" href="#paciente/${a.patient_id}/dados">Abrir ficha</a>`}</div>
    <details><summary>Histórico do horário</summary>${table(['Data', 'Pessoa', 'Ação'], a.events.map(e => `<tr><td>${h(datetime(e.created_at))}</td><td>${h(e.actor_name)}</td><td>${h(e.action)}${eventText(e)}</td></tr>`))}</details>`, true);
}
const setStatus = (id, status, version, extra = {}) => api(`appointments/${id}/status`, { body: { status, version: Number(version), ...extra } });
async function completeForm(id) {
  const a = await api(`appointments/${id}`);
  const charge = Number(a.price) > 0 && can('finance.write') && !a.receivable_id;
  const box = modal('Concluir atendimento', `<p>${h(a.patient_name)} · ${h(a.service_name || a.purpose_label || '')} · ${h(datetime(a.start_at))}</p><p class="small muted">Procedimentos do plano de tratamento são marcados como executados na ficha do paciente (aba Tratamento), com baixa de materiais.</p><form>${charge ? check(`Gerar cobrança de ${money(a.price)} para o paciente`, 'create_receivable', true) : ''}${formFoot('Concluir')}</form>`);
  formHandler(box, (d, f) => setStatus(a.id, 'completed', a.version, { create_receivable: !!f.elements.create_receivable?.checked }), async () => {
    closeModal(); toast('Atendimento concluído.'); refresh();
    if (can('clinical.write') && !a.record_id && Number(a.professional_id) === Number(state.user.id)) recordForm(a.patient_id, 'evolution', a.id);
  });
}
function cancelForm(id, status, version) {
  const a = state.openAppointment; const series = status === 'canceled' && a?.series_key && a.series_future > 1;
  confirmAction(status === 'no_show' ? 'Registrar falta' : 'Cancelar horário', status === 'no_show' ? 'A falta fica registrada no histórico e nos relatórios.' : 'O histórico do horário é preservado.', d => setStatus(id, status, version, { reason: d.reason, apply_to_series: !!document.querySelector('#modal [name=apply_to_series]')?.checked }), { reason: true, extra: series ? check(`Cancelar também os próximos ${a.series_future - 1} horário(s) desta série`, 'apply_to_series') : '' });
}
function rescheduleForm() {
  const a = state.openAppointment;
  const box = modal('Reagendar', `<p class="muted">O horário atual fica registrado como reagendado, com histórico.</p><form><div class="form-grid">${field('Novo início', 'start_local', localISO(a.start_at), 'datetime-local', 'step="300"', true)}${field('Duração (min)', 'duration_minutes', minutesBetween(a.start_at, a.end_at), 'number', 'min="5" max="720"', true)}${select('Dentista', 'professional_id', proOptions(), a.professional_id, true)}${select('Cadeira', 'room_id', roomOptions(true, 'Sem cadeira definida'), a.room_id || '')}${select('Equipamento', 'equipment_id', equipmentOptions(), a.equipment_id || '')}</div>${field('Motivo', 'reason', '', 'text', 'maxlength="300"')}${formFoot('Reagendar')}</form>`);
  formHandler(box, d => api(`appointments/${a.id}/reschedule`, { body: { ...d, room_id: d.room_id || null, equipment_id: d.equipment_id || null, version: Number(a.version) } }), done('Horário reagendado.'));
}
function editAppointment() {
  const a = state.openAppointment;
  const box = modal('Editar agendamento', `<form><div class="form-grid">${select('Cadeira', 'room_id', roomOptions(true, 'Sem cadeira definida'), a.room_id || '')}${select('Equipamento', 'equipment_id', equipmentOptions(), a.equipment_id || '')}${field('Valor (R$)', 'price', moneyInput(a.price), 'text', 'inputmode="decimal"')}</div>${area('Observações operacionais', 'notes', a.notes, 'maxlength="500"')}${formFoot()}</form>`);
  formHandler(box, d => api(`appointments/${a.id}`, { body: { ...d, price: d.price || '0', room_id: d.room_id || null, equipment_id: d.equipment_id || null, version: Number(a.version) } }));
}
async function reminder(id) {
  const r = await api(`appointments/${id}/reminder`);
  modal('Lembrete por WhatsApp', `<p class="muted">O envio é manual: o WhatsApp abre com a mensagem pronta. A mensagem não contém informações clínicas.</p>${r.consent === false ? '<div class="notice notice--error">O paciente recusou contato por WhatsApp.</div>' : r.consent === null ? '<div class="notice">Consentimento para WhatsApp não registrado.</div>' : ''}<div class="record-text dt-message">${h(r.text)}</div>${r.sent_at ? `<p class="small muted">Último envio marcado em ${h(datetime(r.sent_at))}.</p>` : ''}<div class="actions">${r.whatsapp_url && r.consent !== false ? `<a class="btn btn--primary" href="${h(r.whatsapp_url)}" target="_blank" rel="noopener noreferrer">Abrir WhatsApp</a>` : '<p class="muted">Sem telefone cadastrado.</p>'}${can('schedule.write') ? button('Marcar como enviado', 'reminder-mark', id) : ''}</div>`);
}

// ---------- Pacientes e equipe de cuidado ----------
function patientForm(c = null) {
  const box = modal(c ? 'Editar paciente' : 'Novo paciente', `<form><div class="form-grid">${field('Nome completo', 'name', c?.name, 'text', 'maxlength="160" autocomplete="off"', true)}${field('Telefone', 'phone', c?.phone, 'tel', 'maxlength="30"')}${field('E-mail', 'email', c?.email, 'email', 'maxlength="254"')}${field('Nascimento', 'birth_date', c?.birth_date || '', 'date')}${field('CPF (opcional)', 'cpf', c?.cpf, 'text', 'maxlength="14" inputmode="numeric"')}${select('Preferência de contato', 'contact_preference', contactOptions, c?.contact_preference || 'whatsapp')}${field('Responsável legal (se aplicável)', 'guardian_name', c?.guardian_name, 'text', 'maxlength="160"')}${field('Contato do responsável', 'guardian_contact', c?.guardian_contact, 'text', 'maxlength="160"')}${field('Encaminhamento / origem', 'referral', c?.referral, 'text', 'maxlength="300" placeholder="Ex.: indicação, convênio"')}${select('Convênio', 'insurer_id', [['', 'Particular'], ...(state.user.insurers || []).filter(i => Number(i.active) || Number(i.id) === Number(c?.insurer_id)).map(i => [i.id, i.name])], c?.insurer_id || '')}${field('Nº da carteirinha', 'insurance_card', c?.insurance_card, 'text', 'maxlength="60"')}</div>${area('Observações administrativas (sem dados clínicos)', 'notes', c?.notes || '', 'maxlength="4000"')}<p class="small muted">Alergias, condições de saúde e condutas ficam no prontuário, com acesso restrito à equipe de cuidado.</p>${formFoot()}</form>`, true);
  formHandler(box, d => { d.insurer_id = d.insurer_id || null; return c ? api(`patients/${c.id}`, { body: { ...d, version: Number(c.version) } }) : api('patients', { body: d }); }, async r => {
    closeModal(); toast('Cadastro salvo.');
    if (!c && r?.possible_duplicates?.length) modal('Possível cadastro duplicado', `<p>O cadastro foi criado, mas há pacientes com o mesmo CPF, e-mail, telefone ou nome e nascimento neste ambiente:</p><ul>${r.possible_duplicates.map(x => `<li><a href="#paciente/${Number(x.id)}/dados">${h(x.name)}</a> · ${h(labels[x.status])}</li>`).join('')}</ul><p class="small muted">Confira antes de continuar. Se for duplicado, arquive um dos cadastros.</p><div class="actions"><a class="btn btn--primary" href="#paciente/${Number(r.id)}/dados">Abrir o novo cadastro</a></div>`);
    else if (!c && r?.id) location.hash = `paciente/${r.id}/dados`; else refresh();
  });
  if (!c) { const warn = document.createElement('p'); warn.className = 'notice'; warn.hidden = true; box.querySelector('form').prepend(warn);
    let timer; box.querySelectorAll('[name=cpf],[name=email],[name=phone],[name=birth_date],[name=name]').forEach(i => i.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(async () => { const f = box.querySelector('form'); const q = { name: f.elements.name.value, cpf: f.elements.cpf.value, email: f.elements.email.value, phone: f.elements.phone.value, birth_date: f.elements.birth_date.value }; try { const r = await api('patients/duplicates', { body: q }); warn.hidden = !r.items.length; warn.innerHTML = r.items.length ? `Já existe(m) cadastro(s) parecido(s): ${r.items.map(x => `<a href="#paciente/${Number(x.id)}/dados">${h(x.name)}</a>`).join(', ')}.` : ''; } catch { warn.hidden = true; } }, 300); })); }
}
function consentForm(patientId, kind = '') {
  const kinds = ['whatsapp', 'data_processing', 'image_use', 'portal'];
  const box = modal('Registrar consentimento', `<form>${select('Tipo', 'kind', kinds.map(k => [k, labels[k]]), kind || kinds[0], true)}${select('Decisão do paciente', 'granted', [['1', 'Autorizou'], ['0', 'Não autorizou']], '1', true)}${field('Observações (forma do registro, documento físico etc.)', 'notes', '', 'text', 'maxlength="500"')}<p class="small muted">Um novo registro substitui o anterior do mesmo tipo.</p>${formFoot('Registrar')}</form>`);
  formHandler(box, d => api('consents', { body: { patient_id: Number(patientId), kind: d.kind, granted: d.granted === '1', notes: d.notes } }), done('Consentimento registrado.'));
}
function careAdd(patientId) {
  const pros = state.user.care_members || [];
  const box = modal('Adicionar à equipe de cuidado', `<form>${select('Dentista ou auxiliar autorizado', 'professional_id', pros.map(p => [p.id, `${p.name} · ${labels[p.role] || p.role}`]), '', true)}<p class="small muted">Somente a equipe de cuidado acessa o prontuário deste paciente. Auxiliares registram rascunhos; a validação é do dentista. O vínculo fica na auditoria.</p>${formFoot('Adicionar')}</form>`);
  formHandler(box, d => api(`patients/${patientId}/care-team`, { body: { professional_id: Number(d.professional_id), op: 'add' } }), done('Equipe de cuidado atualizada.'));
}

// ---------- Prontuário: anamnese, evolução, exames e anotações ----------
let anaCache = null;
async function anamnesisMeta() { if (!anaCache) anaCache = await api('anamnesis/templates'); setTimeout(() => { anaCache = null; }, 30000); return anaCache; }
function answerInput(f, value = null) {
  const name = `q_${f.key}`; const req = f.required ? ' *' : '';
  if (f.type === 'textarea') return area(f.label + req, name, value ?? '', 'maxlength="5000"');
  if (f.type === 'select') return select(f.label + req, name, [['', 'Selecione'], ...f.options.map(o => [o, o])], value ?? '');
  if (f.type === 'boolean') return select(f.label + req, name, [['', 'Não informado'], ['sim', 'Sim'], ['nao', 'Não']], value === true ? 'sim' : value === false ? 'nao' : '');
  if (f.type === 'date') return field(f.label + req, name, value ?? '', 'date');
  if (f.type === 'number') return field(f.label + req, name, value ?? '', 'text', 'inputmode="decimal" maxlength="12"');
  return field(f.label + req, name, value ?? '', 'text', 'maxlength="500"');
}
const recordFieldsFor = (kind, meta) => Object.entries(meta.standard_fields[kind] || { notes: 'Anotação' });
export async function recordForm(patientId, kind = 'evolution', appointmentId = '', existing = null) {
  const meta = await anamnesisMeta(); kind = existing?.kind || kind; const x = existing?.content || {};
  const tpls = meta.items.filter(t => Number(t.active)); const tplFields = existing ? existing.template?.fields || [] : [];
  const tagBox = kind === 'anamnesis' ? `<fieldset class="full"><legend>Marcadores de atenção informados (alergias, medicamentos, condições)</legend><div class="dt-tags">${Object.entries(meta.alert_tags).map(([k, l]) => check(l, 'tag_' + k, (x.alert_tags || []).includes(k))).join('')}</div><small class="muted">Os marcadores aparecem em destaque ao planejar e executar procedimentos. Valem a partir da anamnese finalizada mais recente. Não geram condutas.</small></fieldset>` : '';
  const answers = fields => fields.length ? `<fieldset class="full"><legend>Campos do modelo</legend><div class="form-grid">${fields.map(f => answerInput(f, (x.answers || {})[f.key])).join('')}</div></fieldset>` : '';
  const final = existing?.status === 'final'; const canValidate = state.user.is_professional && can('clinical.validate');
  const box = modal(existing ? (final ? `Retificar ${labels[kind].toLowerCase()}` : `Editar ${labels[kind].toLowerCase()}`) : `Nova ${labels[kind].toLowerCase()}`, `<form>${existing ? `<p class="small muted">${h(dateLabel(existing.recorded_on))}${existing.template ? ` · modelo ${h(existing.template.name)} v${existing.template.version}` : ''}</p>` : `<div class="form-grid">${appointmentId ? '' : field('Data', 'recorded_on', today(), 'date', `max="${today()}"`, true)}${kind === 'anamnesis' && tpls.filter(t => (t.kind || 'anamnesis') === 'anamnesis').length ? select('Modelo complementar', 'template_id', [['', 'Somente campos padrão'], ...tpls.filter(t => (t.kind || 'anamnesis') === 'anamnesis').map(t => [t.id, `${t.name} · v${t.current_version}`])], '') : ''}</div>`}
    ${recordFieldsFor(kind, meta).map(([k, l]) => area(l, 'c_' + k, x[k] || '', 'maxlength="6000" rows="3"')).join('')}${tagBox}<div data-answers>${answers(tplFields)}</div>
    ${final ? area('Motivo da retificação *', 'reason', '', 'minlength="5" maxlength="500" required') : existing || !canValidate ? (canValidate ? '' : '<p class="notice notice--neutral">Você registra como rascunho; a validação é feita pelo dentista responsável.</p>') : check('Validar e finalizar ao salvar (campos obrigatórios do modelo são exigidos)', 'finalize', false)}
    <p class="small muted">O conteúdo é cifrado e só aparece para a equipe de cuidado. ${final ? 'A versão anterior fica preservada no histórico.' : 'Rascunhos podem ser editados; depois de finalizado, só por retificação com motivo.'}</p>${formFoot(final ? 'Salvar retificação' : 'Salvar')}</form>`, true);
  const tplSel = box.querySelector('[name=template_id]');
  tplSel?.addEventListener('change', () => { const t = tpls.find(z => Number(z.id) === Number(tplSel.value)); box.querySelector('[data-answers]').innerHTML = answers(t?.fields || []); });
  formHandler(box, (d, f) => {
    const fields = existing ? tplFields : (tpls.find(z => Number(z.id) === Number(d.template_id))?.fields || []);
    const content = Object.fromEntries(recordFieldsFor(kind, meta).map(([k]) => [k, d['c_' + k] || '']));
    const body = { content, alert_tags: Object.keys(meta.alert_tags).filter(k => f.elements['tag_' + k]?.checked), answers: Object.fromEntries(fields.map(q => [q.key, d['q_' + q.key] ?? ''])) };
    if (existing) return api(`records/${existing.id}${final ? '/revise' : ''}`, { body: { ...body, version: existing.version, reason: d.reason } });
    return api('records', { body: { ...body, patient_id: Number(patientId), kind, recorded_on: d.recorded_on, template_id: d.template_id || null, appointment_id: appointmentId ? Number(appointmentId) : null, finalize: !!f.elements.finalize?.checked } });
  }, async r => { closeModal(); toast('Registro salvo.'); refresh(); if (existing) await recordOpen(existing.id); else if (r?.id && kind !== 'note') await recordOpen(r.id); });
}
export function recordBody(r) {
  const x = r.content; const extra = r.kind === 'periodontal' ? perioTable(x.probing || {}) : r.kind === 'orthodontic' ? orthoPairs(x.measures || {}) : ''; const list = Object.entries(r.labels).map(([k, l]) => [l, x[k]]).filter(([, v]) => v);
  const tags = (x.alert_tags || []).map(t => r.alert_tags[t] || t);
  const ans = r.template?.fields?.length ? `<h3>${h(r.template.name)} (v${r.template.version})</h3>${pairs(r.template.fields.map(f => [f.label, x.answers?.[f.key] === true ? 'Sim' : x.answers?.[f.key] === false ? 'Não' : x.answers?.[f.key] ?? '']))}` : '';
  return `${list.length ? `<dl class="details-list dt-record-body">${list.map(([k, v]) => `<div><dt>${h(k)}</dt><dd class="record-text">${h(v)}</dd></div>`).join('')}</dl>` : '<p class="muted">Sem conteúdo.</p>'}${tags.length ? `<p class="notice notice--error"><strong>Marcadores de alerta:</strong> ${h(tags.join(', '))}</p>` : ''}${ans}${extra}`;
}
async function recordOpen(id) {
  const r = await api(`records/${id}`); state.openRecord = r;
  modal(`${labels[r.kind]} · ${dateLabel(r.recorded_on)}`, `<p class="small muted">${h(r.professional_name)} · ${badge(r.status)} · versão ${r.version}${r.finalized_by_name ? ' · validado por ' + h(r.finalized_by_name) : ''}</p>${recordBody(r)}${revisionsTable(r.revisions, 'record-revision', r.id)}
    <div class="actions dt-modal-actions">${r.can_edit ? (r.status === 'draft' ? button('Editar', 'record-edit', r.id) + (r.can_validate ? button('Validar e finalizar', 'record-finalize', r.id, 'btn btn--primary') : '') : button('Retificar', 'record-edit', r.id)) : r.status === 'draft' && r.can_validate ? button('Validar e finalizar', 'record-finalize', r.id, 'btn btn--primary') : ''}<a class="btn btn--text" href="#paciente/${r.patient_id}/prontuario">Linha do tempo</a></div>`, true);
}

// ---------- Avaliação antropométrica ----------
let catCache = null;
function portalInvite(patientId) {
  const p = state.currentPatient;
  const box = modal('Convite para o portal', `<form><div class="form-grid">${select('Quem vai acessar', 'holder', [['patient', 'O próprio paciente'], ['representative', 'Responsável legal / representante']], 'patient', true)}${field('E-mail de acesso', 'email', p?.email || '', 'email', 'maxlength="254"', true)}<div class="full form-grid" data-rep hidden>${field('Nome do responsável', 'representative_name', '', 'text', 'maxlength="160"')}${field('Vínculo (ex.: mãe, pai, tutor)', 'relation', '', 'text', 'maxlength="60"')}</div></div><p class="small muted">Menores de idade exigem responsável. Quem acessa cria a própria senha pelo link e vê apenas horários, orçamentos apresentados e documentos liberados. Prontuário e odontograma não aparecem no portal.</p>${formFoot('Gerar convite')}</form>`);
  const holder = box.querySelector('[name=holder]'); const sync = () => { box.querySelector('[data-rep]').hidden = holder.value !== 'representative'; }; holder.addEventListener('change', sync); sync();
  formHandler(box, d => api(`patients/${patientId}/portal/invite`, { body: d }), r => {
    const base = location.href.replace(/dental\/.*$/, ''); const link = base + r.path; refresh();
    modal('Link de convite', `<p>${h(r.note || '')}</p><label class="field full"><span>Link (válido até ${h(datetime(r.expires_at))})</span><input readonly value="${h(link)}" data-copy></label><div class="actions"><button class="btn btn--primary" type="button" data-copy-btn>Copiar link</button></div><p class="small muted">O link não é exibido novamente. Se perder, gere um novo convite.</p>`);
    document.querySelector('#modal [data-copy-btn]').addEventListener('click', async () => { const i = document.querySelector('#modal [data-copy]'); i.select(); try { await navigator.clipboard.writeText(i.value); toast('Link copiado.'); } catch { toast('Copie o link selecionado.'); } });
  });
}
export async function anamnesisTemplateForm(id = '') {
  const r = await api('anamnesis/templates'); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const types = [['text', 'Texto curto'], ['textarea', 'Texto longo'], ['number', 'Número'], ['select', 'Seleção'], ['boolean', 'Sim/Não'], ['date', 'Data']];
  const row = (f = {}) => `<div class="dt-entry-row dt-entry-row--field">${field('Identificador', 'f_key', f.key || '', 'text', 'maxlength="40" pattern="[a-z0-9_]+" placeholder="ex.: ultima_visita"')}${field('Pergunta', 'f_label', f.label || '', 'text', 'maxlength="200"')}${select('Tipo', 'f_type', types, f.type || 'text')}${field('Opções (separe por ;)', 'f_options', (f.options || []).join('; '), 'text', 'maxlength="1000"')}<label class="check"><input type="checkbox" name="f_required" ${f.required ? 'checked' : ''}> Obrigatório</label></div>`;
  const box = modal(t ? 'Editar modelo' : 'Novo modelo de ficha', `<form><div class="form-grid">${field('Nome', 'name', t?.name || '', 'text', 'maxlength="160"', true)}${select('Uso', 'kind', [['anamnesis', 'Anamnese'], ['periodontal', 'Periodontia'], ['orthodontic', 'Ortodontia'], ['other', 'Outro']], t?.kind || 'anamnesis', true)}</div><p class="small muted">Os campos padrão da anamnese (${h(Object.values(r.standard_fields.anamnesis).join(', '))}) sempre aparecem. O modelo acrescenta perguntas estruturadas; obrigatórias são exigidas na finalização.</p><div data-rows>${(t?.fields || []).map(row).join('')}${row()}</div><button class="btn btn--small" type="button" data-add>+ Campo</button>${check('Ativo', 'active', t ? !!Number(t.active) : true)}<p class="small muted">Alterar campos cria uma nova versão; anamneses já registradas mantêm a versão usada.</p>${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const rows = [...f.querySelectorAll('.dt-entry-row--field')].map(x => ({ key: x.querySelector('[name=f_key]').value.trim(), label: x.querySelector('[name=f_label]').value.trim(), type: x.querySelector('[name=f_type]').value, required: x.querySelector('[name=f_required]').checked, options: x.querySelector('[name=f_options]').value.split(';').map(o => o.trim()).filter(Boolean) })).filter(x => x.key || x.label);
    rows.forEach(x => { if (x.type !== 'select') delete x.options; });
    return api(t ? `anamnesis/templates/${t.id}` : 'anamnesis/templates', { body: { name: d.name, kind: d.kind, fields: rows, active: f.elements.active.checked } }); }, async () => { anaCache = null; closeModal(); toast('Modelo salvo.'); refresh(); });
}
// ---------- Anexos, documentos e relatórios ----------
function attachmentUpload(patientId) {
  const box = modal('Enviar anexo', `<form><div class="form-grid">${select('Tipo', 'category', [['radiograph', 'Radiografia'], ['intraoral', 'Foto intraoral'], ['exam', 'Exame / laudo'], ['referral', 'Encaminhamento'], ['other', 'Outro']], 'radiograph', true)}${field('Título', 'title', '', 'text', 'maxlength="160"', true)}${field('Dente (FDI, opcional)', 'tooth', '', 'text', 'inputmode="numeric" maxlength="2" pattern="[1-8][1-8]"')}${field('Data do documento', 'taken_on', today(), 'date', `max="${today()}"`, true)}<label class="field"><span>Arquivo (PDF, JPEG, PNG ou WEBP) *</span><input type="file" name="file" accept="application/pdf,image/jpeg,image/png,image/webp" required></label></div><p class="small muted">Imagens são reprocessadas (metadados removidos). PDFs com conteúdo ativo são recusados. Os arquivos ficam cifrados fora da pasta pública. Fotos de evolução exigem o consentimento do paciente para uso de fotos.</p>${formFoot('Enviar')}</form>`);
  formHandler(box, (d, f) => { const fd = new FormData(f); fd.set('patient_id', patientId); return api('attachments', { body: fd }); }, done('Anexo enviado.'));
}
function attachmentView(id) {
  modal('Anexo', `<p class="small muted">O arquivo abre em uma nova aba, direto do servidor. Nada é salvo no navegador.</p><div class="actions"><a class="btn btn--primary" href="${h(apiUrl(`attachments/${id}/file`))}" target="_blank" rel="noopener">Abrir arquivo</a></div>`);
}
async function documentNew(patientId) {
  const t = (await api('documents/templates')).items.filter(x => Number(x.active));
  if (!t.length) return modal('Emitir documento', `<p>Nenhum modelo ativo.</p>${can('settings.manage') ? '<a class="btn btn--primary" href="#documentos">Cadastrar modelo</a>' : ''}`);
  const box = modal('Emitir documento', `<form>${select('Modelo', 'template_id', t.map(x => [x.id, `${x.name} · ${labels[x.kind]} · v${x.current_version}`]), t[0].id, true)}<p class="small muted">O documento é preenchido com os dados do cadastro e guarda a versão do modelo usada.</p>${formFoot('Emitir')}</form>`);
  formHandler(box, d => api('documents', { body: { patient_id: Number(patientId), template_id: Number(d.template_id) } }), async r => { closeModal(); toast('Documento emitido.'); refresh(); await documentOpen(r.id); });
}
function reportNew(patientId) {
  const box = modal('Relatório de tratamento', `<form><div class="form-grid">${field('De', 'from', addDays(today(), -365), 'date', '', true)}${field('Até', 'to', today(), 'date', `max="${today()}"`, true)}</div><p class="small muted">O rascunho reúne atendimentos e procedimentos executados no período, sem interpretação. O texto clínico é escrito por você, e o PDF só fica disponível após sua revisão.</p>${formFoot('Gerar rascunho')}</form>`);
  formHandler(box, d => api('documents/report', { body: { patient_id: Number(patientId), from: d.from, to: d.to } }), async r => { closeModal(); refresh(); await documentOpen(r.id); });
}
async function documentOpen(id) {
  const d = await api(`documents/${id}`); state.openDocument = d; const draft = d.status === 'draft';
  modal(d.title, `<p class="small muted">${h(d.patient_name)} · ${h(datetime(d.created_at))} · ${h(d.author_name)}${d.reg ? ' · ' + h(d.reg) : ''} · ${badge(d.status)} · versão ${d.version}${d.voided_at ? ' · <strong>ANULADO</strong>' : ''}</p>
    ${draft && d.can_edit ? `<form id="report-edit"><label class="field full"><span>Conteúdo do relatório</span><textarea name="body" rows="16" maxlength="30000" required>${h(d.body)}</textarea></label><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn" type="submit">Salvar rascunho</button>${button('Revisar e aprovar', 'report-review', d.id, 'btn btn--primary')}</div></form>` : `<div class="record-text dt-document">${h(d.body)}</div>`}
    ${d.requires_acceptance ? (d.accepted_at ? `<p class="notice notice--neutral">Aceite registrado em ${h(datetime(d.accepted_at))} (${h(d.acceptance_method)}) por ${h(d.accepted_by_name)}. ${h(d.acceptance_note || '')}</p>` : '<p class="notice">Aceite pendente.</p>') : ''}<p class="small muted">Sem assinatura digital certificada.</p>
    <div class="actions">${!draft ? button('Baixar PDF', 'document-pdf', d.id, 'btn btn--primary') : ''}${d.requires_acceptance && !d.accepted_at && !d.voided_at ? button('Registrar aceite', 'document-accept', d.id) : ''}${!draft && !d.voided_at && can('documents') ? button(d.portal_released_at ? 'Retirar do portal' : 'Liberar no portal', 'document-release', `${d.id}|${d.portal_released_at ? 0 : 1}`) : ''}${!d.voided_at && (d.can_edit || isManager()) ? button('Anular', 'document-void', d.id, 'btn btn--text') : ''}</div>`, true);
  const form = document.querySelector('#report-edit');
  form?.addEventListener('submit', async e => { e.preventDefault(); const err = form.querySelector('.form-error'); err.hidden = true; try { await api(`documents/${d.id}`, { body: { body: form.elements.body.value, version: state.openDocument.version } }); toast('Rascunho salvo.'); await documentOpen(d.id); } catch (x) { err.textContent = x.message; err.hidden = false; } });
}
async function reportReview(id) {
  const form = document.querySelector('#report-edit'); const d = state.openDocument;
  if (form && form.elements.body.value !== d.body) { await api(`documents/${id}`, { body: { body: form.elements.body.value, version: d.version } }); d.version += 1; }
  confirmAction('Revisar e aprovar relatório', 'Confirme que você revisou todo o conteúdo. Depois de aprovado, o relatório não é mais editado; para corrigir, anule e emita outro.', () => api(`documents/${id}/review`, { body: { confirm: true, version: d.version } }), { label: 'Aprovar relatório', extra: '' });
}

// ---------- Pacotes e financeiro ----------
function receivableForm(patientId = '', appointmentId = '', price = '') {
  const preset = patientId && state.currentPatient && Number(state.currentPatient.id) === Number(patientId) ? state.currentPatient : patientId ? { id: patientId, name: 'Paciente selecionado' } : null;
  const box = modal('Nova cobrança', `<form><div class="form-grid">${patientPicker(preset)}${field('Descrição', 'description', appointmentId ? 'Atendimento odontológico' : '', 'text', 'maxlength="200"', true)}${field('Valor total (R$)', 'amount', price ? moneyInput(price) : '', 'text', 'inputmode="decimal"', true)}${field('Desconto (R$)', 'discount', '', 'text', 'inputmode="decimal"')}${field('Motivo do desconto', 'discount_reason', '', 'text', 'maxlength="300"')}${field('Parcelas', 'installments', 1, 'number', 'min="1" max="24"', true)}${field('1º vencimento', 'first_due', today(), 'date', '', true)}${field('Competência', 'competence_date', today(), 'date', '', true)}${select('Nutricionista (comissão no recebimento)', 'professional_id', [['', 'Nenhum'], ...proOptions()], '')}</div><p class="small muted">Valor faturado não é valor recebido: registre cada pagamento separadamente, inclusive parciais.</p>${formFoot('Criar cobrança')}</form>`, true);
  bindPatientPicker(box);
  formHandler(box, d => api('finance/receivables', { body: { ...d, patient_id: Number(d.patient_id), discount: d.discount || '0', appointment_id: appointmentId ? Number(appointmentId) : null, professional_id: d.professional_id || null } }), done('Cobrança criada.'));
}
async function receivableOpen(id) {
  const r = await api(`finance/receivables/${id}`);
  modal('Cobrança', `${pairs([['Paciente', r.patient_name], ['Descrição', r.description], ['Vencimento', dateLabel(r.due_date)], ['Competência', dateLabel(r.competence_date)], ['Valor', money(r.amount)], ['Desconto', `${money(r.discount)} ${r.discount_reason ? '· ' + r.discount_reason : ''}`], ['Pago', money(r.paid)], ['Saldo', money(r.balance)], ['Situação', labels[r.state]], ...(r.cancel_reason ? [['Cancelamento', r.cancel_reason]] : [])])}<h3>Pagamentos</h3>${r.payments.length ? table(['Data', 'Forma', 'Valor', 'Situação', ''], r.payments.map(p => `<tr><td>${h(dateLabel(p.paid_on))}<small>${h(p.created_by_name)}</small></td><td>${h(labels[p.method])}</td><td>${h(money(p.amount))}</td><td>${p.reversed_at ? `Estornado: ${h(p.reversal_reason)}` : p.reconciled_at ? 'Conciliado' : 'Confirmado'}</td><td>${!p.reversed_at && can('finance.write') ? button('Estornar', 'payment-reverse', p.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : '<p class="muted">Nenhum pagamento.</p>'}<div class="actions dt-modal-actions">${can('finance.write') && !['paid', 'canceled'].includes(r.state) ? button('Registrar pagamento', 'payment-new', r.id, 'btn btn--primary') : ''}${can('finance.write') && r.state !== 'canceled' && Number(r.paid) === 0 ? button('Cancelar cobrança', 'receivable-cancel', r.id, 'btn btn--danger') : ''}</div>`, true);
}
async function paymentForm(receivableId) {
  const r = await api(`finance/receivables/${receivableId}`); const key = uuid();
  const box = modal('Registrar pagamento', `<p>${h(r.patient_name)} · ${h(r.description)} · saldo <strong>${h(money(r.balance))}</strong></p><form><div class="form-grid">${field('Valor recebido (R$)', 'amount', moneyInput(r.balance), 'text', 'inputmode="decimal"', true)}${select('Forma', 'method', methodOptions(), 'pix', true)}${field('Data', 'paid_on', today(), 'date', `max="${today()}"`, true)}</div>${field('Observação', 'note', '', 'text', 'maxlength="300"')}${formFoot('Registrar pagamento')}</form>`);
  formHandler(box, d => api('finance/payments', { body: { ...d, receivable_id: Number(receivableId), idempotency_key: key } }), done('Pagamento registrado.'));
}
async function expenseForm(categories = '') {
  const s = await api('finance/suppliers');
  const box = modal('Nova despesa', `<form><div class="form-grid">${field('Categoria', 'category', '', 'text', 'maxlength="80" list="exp-cat"', true)}<datalist id="exp-cat">${[...new Set(['Aluguel', 'Equipamentos', 'Manutenção', 'Materiais', 'Bases de dados', 'Marketing', 'Impostos', 'Salários', 'Serviços', ...categories.split('|').filter(Boolean)])].map(c => `<option value="${h(c)}">`).join('')}</datalist>${field('Descrição', 'description', '', 'text', 'maxlength="200"', true)}${field('Valor (R$)', 'amount', '', 'text', 'inputmode="decimal"', true)}${select('Fornecedor', 'supplier_id', [['', 'Nenhum'], ...s.items.map(x => [x.id, x.name])], '')}${field('Vencimento', 'due_date', today(), 'date', '', true)}${field('Competência', 'competence_date', today(), 'date', '', true)}${field('Pago em (se já pago)', 'paid_on', '', 'date', `max="${today()}"`)}${select('Forma (se pago)', 'method', [['', '—'], ...methodOptions()], '')}</div>${formFoot('Salvar despesa')}</form>`, true);
  formHandler(box, d => api('finance/expenses', { body: { ...d, supplier_id: d.supplier_id || null, paid_on: d.paid_on || null } }), done('Despesa registrada.'));
}

// ---------- Cadastros da clínica ----------
async function procedureForm(id = '') {
  const all = await api('procedures'); const p = all.items.find(x => Number(x.id) === Number(id)) || null;
  const box = modal(p ? 'Editar procedimento' : 'Novo procedimento', `<form><div class="form-grid">${field('Código interno (opcional)', 'code', p?.code, 'text', 'maxlength="30"')}${field('Nome', 'name', p?.name, 'text', 'maxlength="160" placeholder="Ex.: restauração em resina"', true)}${field('Especialidade', 'specialty', p?.specialty, 'text', 'maxlength="80" placeholder="Ex.: Dentística"')}${select('Registro por', 'tooth_scope', Object.entries(all.scopes), p?.tooth_scope || 'none', true)}${field('Duração (min)', 'duration_minutes', p?.duration_minutes || 30, 'number', 'min="5" max="720"', true)}${field('Preço (R$)', 'price', moneyInput(p?.price || '0'), 'text', 'inputmode="decimal"', true)}${field('Custo estimado (R$)', 'estimated_cost', moneyInput(p?.estimated_cost || '0'), 'text', 'inputmode="decimal"')}${select('Equipamento exigido', 'equipment_id', equipmentOptions('Nenhum'), p?.equipment_id || '')}</div>${area('Descrição', 'description', p?.description || '', 'maxlength="4000"')}
    <fieldset class="full"><legend>Dentistas habilitados (vazio = todos)</legend><div class="dt-tags">${(state.user.professionals || []).map(x => check(x.name, 'pro_' + x.id, (p?.professional_ids || []).map(Number).includes(Number(x.id)))).join('')}</div></fieldset>
    ${check('Exige cadeira na agenda', 'requires_room', p ? !!Number(p.requires_room) : true)}${check('Ativo', 'active', p ? !!Number(p.active) : true)}<p class="small muted">Preço e custo são valores de referência; o plano de tratamento guarda o valor vigente no momento do planejamento.</p>${formFoot()}</form>`, true);
  formHandler(box, (d, f) => api(p ? `procedures/${p.id}` : 'procedures', { body: { ...d, version: p?.version, equipment_id: d.equipment_id || null, professional_ids: (state.user.professionals || []).filter(x => f.elements['pro_' + x.id]?.checked).map(x => x.id), requires_room: f.elements.requires_room.checked, active: f.elements.active.checked } }), async () => { svcCache = null; closeModal(); toast('Procedimento salvo.'); refresh(); });
}
function resourceForm(kind = 'room', id = '') {
  const r = id ? (state.resourceData || []).find(x => Number(x.id) === Number(id)) : null; kind = r?.kind || kind;
  const box = modal(r ? `Editar ${labels[kind].toLowerCase()}` : kind === 'room' ? 'Nova cadeira' : 'Novo equipamento', `<form><div class="form-grid">${field('Nome', 'name', r?.name, 'text', 'maxlength="100"', true)}${select('Unidade', 'unit_id', [['', 'Sem unidade'], ...(state.user.units || []).map(u => [u.id, u.name])], r?.unit_id || '')}${field('Capacidade simultânea', 'capacity', r?.capacity || 1, 'number', 'min="1" max="50"', true)}${kind === 'equipment' ? field('Indisponível até (manutenção)', 'maintenance_until', r?.maintenance_until || '', 'date') + field('Próxima manutenção', 'next_maintenance_on', r?.next_maintenance_on || '', 'date') + field('Nota de manutenção', 'maintenance_note', r?.maintenance_note || '', 'text', 'maxlength="300"') : ''}</div>${check('Ativo', 'active', r ? !!Number(r.active) : true)}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(r ? `resources/${r.id}` : 'resources', { body: { ...d, kind, unit_id: d.unit_id || null, maintenance_until: d.maintenance_until || null, next_maintenance_on: d.next_maintenance_on || null, active: f.elements.active.checked } }), async () => { closeModal(); toast('Recurso salvo.'); window.dispatchEvent(new Event('reload-user')); });
}
function templateBody(kind) {
  return { consent: 'TERMO DE CONSENTIMENTO PARA TRATAMENTO ODONTOLÓGICO\n\nEu, {{paciente.nome}}, CPF {{paciente.cpf}}, declaro que fui informado(a) por {{profissional.nome}} ({{profissional.registro}}), em {{ambiente.nome}}, sobre o tratamento proposto, alternativas, riscos, cuidados e custos, e que minhas dúvidas foram esclarecidas.\n\nO aceite comercial do orçamento não substitui este consentimento.\n\n[descrever o procedimento]\n\nData: {{data}}',
    declaration: 'DECLARAÇÃO DE COMPARECIMENTO\n\nDeclaro que {{paciente.nome}} esteve em atendimento odontológico em {{ambiente.nome}} na data de {{data}}.\n\n{{profissional.nome}} · {{profissional.registro}}',
    referral: 'ENCAMINHAMENTO\n\nEncaminho {{paciente.nome}} para avaliação de [especialidade], conforme [motivo].\n\n{{profissional.nome}} · {{profissional.registro}} · {{data}}',
    guidance: 'ORIENTAÇÕES PÓS-ATENDIMENTO\n\n{{paciente.nome}}, seguem as orientações combinadas:\n\n[texto]\n\n{{profissional.nome}} · {{profissional.registro}} · {{data}}' }[kind];
}
async function docTemplateForm(id = '') {
  const r = await api('documents/templates'); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const box = modal(t ? 'Editar modelo' : 'Novo modelo de documento', `<form><div class="form-grid">${field('Nome', 'name', t?.name, 'text', 'maxlength="160"', true)}${select('Tipo', 'kind', [['consent', 'Consentimento'], ['guidance', 'Orientação'], ['declaration', 'Declaração'], ['referral', 'Encaminhamento']], t?.kind || 'consent', true)}</div><label class="field full"><span>Texto do modelo *</span><textarea name="body" rows="14" maxlength="30000" required>${h(t?.body || templateBody('consent'))}</textarea><small>Campos disponíveis: ${h(r.placeholders.join(' '))}</small></label>${check('Exige registro de aceite', 'requires_acceptance', t ? !!Number(t.requires_acceptance) : true)}${check('Ativo', 'active', t ? !!Number(t.active) : true)}<p class="small muted">Alterar o texto cria uma nova versão; documentos já emitidos não mudam.</p>${formFoot()}</form>`, true);
  if (!t) box.querySelector('[name=kind]').addEventListener('change', e => { box.querySelector('[name=body]').value = templateBody(e.target.value); });
  formHandler(box, (d, f) => api(t ? `documents/templates/${t.id}` : 'documents/templates', { body: { ...d, requires_acceptance: f.elements.requires_acceptance.checked, active: f.elements.active.checked } }));
}
function memberForm(id = '') {
  const d = state.teamData; const m = d.items.find(x => Number(x.id) === Number(id)) || null; const roles = Object.entries(d.roles); const perms = Object.entries(d.permissions);
  const box = modal(m ? `Gerenciar ${m.name}` : 'Adicionar pessoa', `<form>${m ? `<p class="muted">${h(m.email)}</p>` : `${field('E-mail', 'email', '', 'email', 'maxlength="254"', true)}${field('Nome (se for uma conta nova)', 'name', '', 'text', 'maxlength="100"')}${field('Senha inicial (se for uma conta nova)', 'password', '', 'password', 'minlength="12" maxlength="72" autocomplete="new-password"')}<p class="small muted">Se o e-mail já tiver conta Vortexis, a pessoa recebe um convite e precisa aceitá-lo ao entrar.</p>`}<div class="form-grid">${select('Perfil', 'role', roles, m?.role || 'reception', true)}${m && m.status !== 'invited' ? select('Situação', 'status', [['active', 'Ativo'], ['inactive', 'Inativo']], m.status) : ''}${field('Registro profissional (CRO)', 'professional_registration', m?.professional_registration || '', 'text', 'maxlength="80" placeholder="Ex.: CRO-SP 00000"')}${field('Especialidade', 'specialty', m?.specialty || '', 'text', 'maxlength="80" placeholder="Ex.: Ortodontia"')}</div>${check('Atende na agenda (dentistas; acessa prontuários apenas da equipe de cuidado)', 'is_professional', m ? m.is_professional : false)}<details ${m?.custom_permissions ? 'open' : ''}><summary>Personalizar permissões</summary><p class="small muted">O gestor administra a equipe, mas só acessa prontuários se também for dentista da equipe de cuidado do paciente.</p>${check('Usar permissões personalizadas', 'custom', !!m?.custom_permissions)}<div class="dt-perms">${perms.map(([k, l]) => check(l, 'perm_' + k.replace('.', '_'), (m?.permissions || d.role_defaults[m?.role || 'reception']).includes(k))).join('')}</div></details>${formFoot()}</form>`, true);
  formHandler(box, (v, f) => { const custom = f.elements.custom.checked; const permissions = custom ? perms.map(([k]) => k).filter(k => f.elements['perm_' + k.replace('.', '_')].checked) : null; const body = { role: v.role, is_professional: f.elements.is_professional.checked, professional_registration: v.professional_registration, specialty: v.specialty, permissions }; if (m) { if (v.status) body.status = v.status; return api(`team/${m.id}`, { body }); } return api('team', { body: { ...body, email: v.email, name: v.name, password: v.password } }); }, async r => { closeModal(); toast(r?.message || 'Equipe atualizada.'); window.dispatchEvent(new Event('reload-user')); });
}
async function hoursForm(id) {
  const r = await api('hours', { query: { professional_id: id } }); const days = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
  const row = (s = {}) => `<div class="dt-entry-row">${select('Dia', 'h_day', days.map((d, i) => [i, d]), s.weekday ?? 1)}${field('Início', 'h_start', s.start || '08:00', 'time', '')}${field('Fim', 'h_end', s.end || '18:00', 'time', '')}</div>`;
  const box = modal('Jornada de trabalho', `<p class="muted">Cadastre intervalos por dia. Pausas são os espaços entre intervalos. Sem jornada, a agenda fica livre.</p><form><div data-hours>${r.items.map(row).join('')}</div><button class="btn btn--small" type="button" data-add-hour>+ Intervalo</button>${formFoot()}</form>`, true);
  box.querySelector('[data-add-hour]').addEventListener('click', () => box.querySelector('[data-hours]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const s = [...f.querySelectorAll('[name=h_day]')].map((x, i) => ({ weekday: Number(x.value), start: f.querySelectorAll('[name=h_start]')[i].value, end: f.querySelectorAll('[name=h_end]')[i].value })); return api('hours', { body: { professional_id: Number(id), slots: s } }); });
}
const simple = (title, fields, run) => { const box = modal(title, `<form>${fields}${formFoot()}</form>`); formHandler(box, run, async () => { closeModal(); toast('Salvo.'); window.dispatchEvent(new Event('reload-user')); }); };


export async function action(name, rawId = '', element) {
  const [id, a2, a3] = String(rawId).split('|');
  const map = {
    'agenda-move': () => { const d = state.agendaDate || today(); const step = Number(id); state.agendaDate = state.agendaMode === 'day' ? addDays(d, step) : state.agendaMode === 'week' ? addDays(d, 7 * step) : (() => { const x = new Date(d + 'T12:00Z'); x.setUTCMonth(x.getUTCMonth() + step, 1); return x.toISOString().slice(0, 10); })(); renderView(); },
    'agenda-today': () => { state.agendaDate = today(); renderView(); }, 'agenda-mode': () => { state.agendaMode = id; renderView(); },
    'patient-page': () => { state.patientPage = Number(id); renderView(); },
    'alert-dismiss': () => confirmAction('Dispensar alerta', 'O alerta deixará de aparecer até que a situação mude.', () => api('alerts/dismiss', { body: { key: rawId, state: 'dismissed' } }), { label: 'Dispensar' }),
    'quick-status': async () => { await setStatus(id, a2, a3); closeModal(); toast(`Status: ${labels[a2]}.`); refresh(); },
    'appointment-reopen': () => confirmAction('Reabrir atendimento', 'Comissões pendentes geradas pela conclusão são canceladas. Fica registrado na auditoria.', d => api(`appointments/${id}/reopen`, { body: { reason: d.reason, version: Number(a2) } }), { reason: true, label: 'Reabrir' }),
    'reminder-mark': async () => { await api(`appointments/${id}/reminder`, { body: {} }); closeModal(); toast('Envio registrado.'); },
    'block-remove': () => confirmAction('Remover bloqueio', 'O horário volta a ficar disponível.', () => api(`appointments/${id}/cancel-block`, { body: {} })),
    'appointment-new': () => appointmentForm(rawId), 'block-new': () => blockForm(), 'appointment-open': () => appointmentOpen(id),
    'appointment-complete': () => completeForm(id), 'appointment-cancel': () => cancelForm(id, a2, a3),
    'appointment-reschedule': () => rescheduleForm(), 'appointment-edit': () => editAppointment(), 'appointment-reminder': () => reminder(id),
    'patient-new': () => patientForm(), 'patient-edit': () => patientForm(state.currentPatient),
    'patient-archive': () => confirmAction('Arquivar paciente', 'O cadastro sai da lista de ativos. O prontuário é preservado e pode ser restaurado.', () => api(`patients/${id}/archive`, { body: {} }), { label: 'Arquivar' }),
    'patient-restore': async () => { await api(`patients/${id}/restore`, { body: {} }); toast('Cadastro restaurado.'); refresh(); },
    'consent-new': () => consentForm(id, a2 || ''), 'consent-revoke': () => confirmAction('Revogar consentimento', 'A revogação fica registrada com data e autoria.', () => api(`consents/${id}/revoke`, { body: {} }), { label: 'Revogar' }),
    'care-add': () => careAdd(id), 'care-remove': () => confirmAction('Remover da equipe de cuidado', 'A pessoa deixa de acessar o prontuário deste paciente. Registros feitos por ela são preservados.', () => api(`patients/${id}/care-team`, { body: { professional_id: Number(a2), op: 'remove' } }), { label: 'Remover' }),
    'record-new': () => recordForm(id, a2 || 'evolution', a3 || ''), 'record-open': () => recordOpen(id), 'record-edit': () => recordForm(state.openRecord.patient_id, '', '', state.openRecord),
    'record-finalize': () => confirmAction('Validar e finalizar registro', 'Depois de finalizado, o registro só aceita retificações com motivo e histórico. A validação fica registrada em seu nome.', () => api(`records/${id}/finalize`, { body: { version: state.openRecord?.version ?? 1 } }), { label: 'Validar e finalizar' }),
    'record-revision': async () => { const r = await api(`records/${id}/revisions/${a2}`); modal(`Versão ${r.version} · ${datetime(r.created_at)}`, `<p class="small muted">${h(r.reason)}</p>${recordBody({ ...state.openRecord, content: r.content })}`, true); },
    'record-pdf': () => saveDownload('record/pdf', { patient_id: id }),
    'portal-invite': () => portalInvite(id),
    'portal-revoke': () => confirmAction('Revogar acesso ao portal', 'A pessoa deixa de acessar o portal imediatamente.', () => api(`portal-accounts/${id}/revoke`, { body: {} }), { label: 'Revogar' }),
    'attachment-upload': () => attachmentUpload(id), 'attachment-view': () => attachmentView(id),
    'attachment-delete': () => confirmAction('Remover anexo', 'O anexo deixa de aparecer no prontuário. A remoção fica registrada na auditoria.', d => api(`attachments/${id}/delete`, { body: { reason: d.reason } }), { reason: true, label: 'Remover' }),
    'document-new': () => documentNew(id), 'report-new': () => reportNew(id), 'report-review': () => reportReview(id),
    'document-open': () => documentOpen(id), 'document-pdf': () => saveDownload(`documents/${id}/pdf`),
    'document-release': () => confirmAction(a2 === '0' ? 'Retirar do portal' : 'Liberar no portal', a2 === '0' ? 'O documento deixa de aparecer no portal do paciente.' : 'O documento emitido passa a aparecer no portal do paciente/responsável. Rascunhos e anotações clínicas nunca aparecem.', () => api(`documents/${id}/release`, { body: { released: a2 !== '0' } }), { label: 'Confirmar' }),
    'document-accept': () => { const box = modal('Registrar aceite', `<form>${select('Forma', 'method', [['presencial', 'Aceite presencial'], ['assinatura_fisica', 'Assinatura em via física'], ['outro', 'Outro meio']], 'assinatura_fisica', true)}${field('Observação', 'note', '', 'text', 'maxlength="500"')}<p class="small muted">Este registro não equivale a assinatura digital certificada.</p>${formFoot('Registrar')}</form>`); formHandler(box, d => api(`documents/${id}/accept`, { body: d }), done('Aceite registrado.')); },
    'document-void': () => confirmAction('Anular documento', 'O documento continua no histórico, marcado como anulado.', d => api(`documents/${id}/void`, { body: { reason: d.reason } }), { reason: true, label: 'Anular' }),
    'receivable-new': () => receivableForm(id, a2 || '', a3 || ''), 'receivable-open': () => receivableOpen(id), 'payment-new': () => paymentForm(id),
    'receivable-cancel': () => confirmAction('Cancelar cobrança', 'A cobrança fica registrada como cancelada.', d => api(`finance/receivables/${id}/cancel`, { body: { reason: d.reason } }), { reason: true }),
    'payment-reverse': () => confirmAction('Estornar pagamento', 'O pagamento não é excluído: fica marcado como estornado e o saldo volta a ficar em aberto.', async d => { const r = await api(`finance/payments/${id}/reverse`, { body: { reason: d.reason } }); if (r.paid_commissions_to_review) toast('Há comissão já repassada ligada a este pagamento: revise manualmente.', true); }, { reason: true, label: 'Estornar' }),
    'payment-reconcile': async () => { await api(`finance/payments/${id}/reconcile`, { body: {} }); toast('Pagamento conciliado.'); refresh(); },
    'expense-new': () => expenseForm(rawId),
    'expense-pay': () => { const box = modal('Pagar despesa', `<form>${field('Data do pagamento', 'paid_on', today(), 'date', `max="${today()}"`, true)}${select('Forma', 'method', methodOptions(), 'pix', true)}${formFoot('Confirmar pagamento')}</form>`); formHandler(box, d => api(`finance/expenses/${id}/pay`, { body: d })); },
    'expense-cancel': () => confirmAction('Cancelar despesa', 'A despesa fica registrada como cancelada.', d => api(`finance/expenses/${id}/cancel`, { body: { reason: d.reason } }), { reason: true }),
    'commission-rule-new': async () => { const list = await services(); const box = modal('Nova regra de comissão', `<form><div class="form-grid">${select('Dentista', 'professional_id', proOptions(), '', true)}${select('Procedimento', 'service_id', svcOptions(list, 'Todos os procedimentos'), '')}${select('Tipo', 'kind', [['percent', 'Percentual'], ['fixed', 'Valor fixo']], 'percent', true)}${field('Valor (% ou R$)', 'value', '', 'text', 'inputmode="decimal"', true)}${select('Gerar comissão', 'basis', [['completion', 'Na execução do procedimento'], ['receipt', 'No recebimento']], 'completion', true)}</div>${formFoot()}</form>`); formHandler(box, d => api('commissions/rules', { body: { ...d, service_id: d.service_id || null } })); },
    'commission-rule-off': () => confirmAction('Desativar regra', 'Novas comissões deixam de ser geradas por esta regra.', () => api(`commissions/rules/${id}/deactivate`, { body: {} })),
    'supplier-new': () => { const box = modal('Novo fornecedor', `<form>${field('Nome', 'name', '', 'text', 'maxlength="160"', true)}${field('Contato', 'contact', '', 'text', 'maxlength="250"')}${formFoot()}</form>`); formHandler(box, d => api('finance/suppliers', { body: d })); },
    'procedure-new': () => procedureForm(), 'procedure-edit': () => procedureForm(id),
    'doc-template-new': () => docTemplateForm(), 'doc-template-edit': () => docTemplateForm(id),
    'anamnesis-template-new': () => anamnesisTemplateForm(), 'anamnesis-template-edit': () => anamnesisTemplateForm(id),
    'report-export': () => { const p = state.reportPeriod || { from: today().slice(0, 8) + '01', to: today(), professional_id: '' }; return saveDownload(`reports/${state.reportType}`, { ...p, format: id }); },
    'member-new': () => memberForm(), 'member-edit': () => memberForm(id), 'hours-edit': () => hoursForm(id),
    'unit-new': () => simple('Nova unidade', field('Nome', 'name', '', 'text', 'maxlength="100"', true), d => api('units', { body: d })),
    'unit-toggle': async () => { await api(`units/${id}`, { body: { name: a3, active: a2 !== '1' } }); window.dispatchEvent(new Event('reload-user')); },
    'resource-new': () => resourceForm(id), 'resource-edit': () => resourceForm('', id),
    'profile-edit': () => simple('Seu nome', field('Nome', 'name', state.user.name, 'text', 'maxlength="100"', true), d => api('account/profile', { body: d })),
    'password-edit': () => { const box = modal('Alterar senha', `<form>${field('Senha atual', 'current_password', '', 'password', 'autocomplete="current-password"', true)}${field('Nova senha', 'password', '', 'password', 'autocomplete="new-password" minlength="12" maxlength="72"', true)}${formFoot('Alterar senha')}</form>`); formHandler(box, d => api('account/password', { body: d }), async () => { closeModal(); toast('Senha alterada.'); }); },
    ...chartActions(id, a2, a3, rawId), ...treatmentActions(id, a2, a3, rawId), ...stockActions(id, a2, a3, rawId),
  };
  if (!map[name]) throw new Error('Ação indisponível.');
  return map[name]();
}

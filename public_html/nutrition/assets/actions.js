import { state, api, apiUrl, h, money, moneyInput, today, addDays, dateLabel, datetime, timeLabel, localISO, minutesBetween, labels, badge, can, isManager, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, saveDownload, uuid, proOptions, roomOptions, equipmentOptions, methodOptions } from './core.js';
import { renderView, pairs } from './views.js';

// Vortexis Nutrition: formulários e ações. Todo conteúdo clínico é escrito pelo nutricionista; o sistema calcula e organiza, não prescreve.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const done = (message = 'Alterações salvas.') => async () => { closeModal(); toast(message); refresh(); };
let svcCache = null;
async function services() { if (!svcCache) svcCache = (await api('services', { query: { active: '1' } })).items; setTimeout(() => { svcCache = null; }, 30000); return svcCache; }
const svcOptions = (list, empty = 'Selecione') => [['', empty], ...list.filter(p => Number(p.active)).map(p => [p.id, `${p.name} · ${p.duration_minutes} min · ${money(p.price)}`])];
const contactOptions = [['whatsapp', 'WhatsApp'], ['telefone', 'Telefone'], ['email', 'E-mail'], ['nenhum', 'Não contatar']];
const eventText = e => { try { const d = JSON.parse(e.details); return d.reason ? `<small>${h(d.reason)}</small>` : d.to && d.from ? `<small>${h(labels[d.from] || d.from)} → ${h(labels[d.to] || d.to)}</small>` : ''; } catch { return ''; } };
const fmt = (v, d = 1) => v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString('pt-BR', { maximumFractionDigits: d });
const revisionsTable = (list, action, id) => list.length ? `<details><summary>Histórico de versões (${list.length})</summary>${table(['Versão', 'Data', 'Pessoa', 'Motivo', ''], list.map(r => `<tr><td>v${Number(r.version)}</td><td>${h(datetime(r.created_at))}</td><td>${h(r.actor_name)}</td><td>${h(r.reason)}</td><td>${button('Ver', action, `${id}|${r.version}`, 'btn btn--small')}</td></tr>`))}</details>` : '';

/** Seletor de paciente com busca no servidor. */
function patientPicker(preset = null) {
  return `<div class="nu-picker full form-grid">${preset ? '' : `<label class="field"><span>Buscar paciente *</span><input type="search" data-patient-search placeholder="Digite nome, telefone ou CPF" maxlength="100" autocomplete="off"></label>`}<label class="field" data-patient-choice ${preset ? '' : 'hidden'}><span>Paciente *</span><select name="patient_id" required>${preset ? `<option value="${preset.id}" selected>${h(preset.name)}</option>` : '<option value="">Selecione</option>'}</select></label></div>`;
}
function bindPatientPicker(box, onChange) {
  const input = box.querySelector('[data-patient-search]'); const sel = box.querySelector('select[name=patient_id]'); let timer, rev = 0;
  input?.addEventListener('input', () => { clearTimeout(timer); const mine = ++rev; if (input.value.trim().length < 2) return; timer = setTimeout(async () => { const r = await api('patients', { query: { q: input.value.trim(), status: 'active' } }); if (mine !== rev) return; sel.innerHTML = r.items.length ? r.items.map(c => `<option value="${c.id}">${h(c.name)}${c.phone ? ' · ' + h(c.phone) : ''}</option>`).join('') : '<option value="">Nenhum paciente encontrado</option>'; box.querySelector('[data-patient-choice]').hidden = false; sel.dispatchEvent(new Event('change')); }, 250); });
  sel?.addEventListener('change', () => onChange?.(sel.value)); if (sel?.value) onChange?.(sel.value);
}
const presetPatient = async id => state.currentPatient && Number(state.currentPatient.id) === Number(id) ? state.currentPatient : (await api(`patients/${id}`)).patient;
const telehealth = () => !!state.user?.settings?.telehealth_enabled;
function bindMode(box) {
  const sel = box.querySelector('[name=mode]'); if (!sel) return;
  const sync = () => { const online = sel.value === 'online'; box.querySelector('[data-online]').hidden = !online; box.querySelectorAll('[data-presencial]').forEach(x => { x.hidden = online; }); };
  sel.addEventListener('change', sync); sync();
}
const modeFields = (mode = 'presencial', url = '') => telehealth() ? `${select('Formato', 'mode', [['presencial', 'Presencial'], ['online', 'Teleatendimento']], mode, true)}<div class="full" data-online hidden>${field('Link da sala virtual (https://)', 'meeting_url', url, 'url', 'maxlength="500" placeholder="https://"')}<small class="muted">O link é criado na ferramenta de vídeo escolhida pela clínica. O Vortexis não grava nem transmite a consulta.</small></div>` : '';

// ---------- Agenda ----------
async function appointmentForm(preset = '') {
  const list = await services(); let patient = null; let start = '';
  if (preset.startsWith('patient:')) patient = await presetPatient(preset.slice(8)); else if (preset) start = preset;
  if (!start) start = localISO(new Date(Date.now() + 3600000)).slice(0, 14) + '00';
  const days = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
  const box = modal('Nova consulta', `<form><div class="form-grid">${patientPicker(patient)}${select('Tipo de consulta', 'service_id', svcOptions(list), '', true)}${select('Nutricionista', 'professional_id', proOptions(), state.agendaPro || (state.user.is_professional ? state.user.id : ''), true)}${modeFields()}<div class="full form-grid" data-presencial>${select('Sala', 'room_id', roomOptions(), state.agendaRoom || '')}${select('Equipamento', 'equipment_id', equipmentOptions(), '')}</div>${field('Início', 'start_local', start, 'datetime-local', 'step="300"', true)}${field('Duração (min)', 'duration_minutes', '', 'number', 'min="5" max="720" placeholder="Padrão do tipo"')}${field('Valor (R$)', 'price', '', 'text', 'inputmode="decimal" placeholder="Padrão do tipo"')}<label class="field" data-pay-field hidden><span>Pacote de acompanhamento</span><select name="patient_package_id"><option value="">Avulsa (sem pacote)</option></select></label></div>
    <fieldset class="full"><legend>Repetir (opcional)</legend><div class="nu-weekdays">${days.map((d, i) => `<label class="check"><input type="checkbox" name="wd_${i}"> ${d}</label>`).join('')}</div>${field('Total de consultas da série', 'rec_count', '', 'number', 'min="2" max="60" placeholder="Ex.: 6"')}<p class="small muted">A série é criada inteira ou nenhuma consulta é criada, se algum horário estiver indisponível.</p></fieldset>
    ${area('Observações operacionais (sem dados clínicos)', 'notes', '', 'maxlength="500"')}${formFoot('Agendar')}</form>`, true);
  bindMode(box);
  const loadLinks = async id => {
    const payWrap = box.querySelector('[data-pay-field]'); const svc = box.querySelector('[name=service_id]').value;
    if (!id || !can('packages.read')) { payWrap.hidden = true; return; }
    const pk = await api('packages', { query: { patient_id: id, status: 'active' } });
    const pkgs = pk.items.filter(k => k.available > 0 && (!svc || Number(k.service_id) === Number(svc)));
    payWrap.querySelector('select').innerHTML = '<option value="">Avulsa (sem pacote)</option>' + pkgs.map(k => `<option value="${k.id}">Pacote: ${h(k.name)} · ${k.available} disponível(is)</option>`).join('');
    payWrap.hidden = !pkgs.length;
  };
  bindPatientPicker(box, loadLinks); box.querySelector('[name=service_id]').addEventListener('change', () => loadLinks(box.querySelector('[name=patient_id]').value));
  formHandler(box, (d, f) => {
    const weekdays = days.map((_, i) => i).filter(i => f.elements['wd_' + i].checked); const online = d.mode === 'online';
    const body = { kind: 'appointment', patient_id: d.patient_id, service_id: d.service_id, professional_id: d.professional_id, start_local: d.start_local, duration_minutes: d.duration_minutes || 0, price: d.price || null, mode: d.mode || 'presencial', meeting_url: online ? d.meeting_url : '', room_id: online ? null : d.room_id || null, equipment_id: online ? null : d.equipment_id || null, patient_package_id: d.patient_package_id || null, notes: d.notes };
    if (weekdays.length || d.rec_count) { if (!weekdays.length || Number(d.rec_count) < 2) throw new Error('Para repetir, marque os dias da semana e o total de consultas.'); body.recurrence = { weekdays, count: Number(d.rec_count) }; }
    return api('appointments', { body });
  }, async r => { closeModal(); toast(r?.ids ? `${r.ids.length} consultas agendadas.` : 'Consulta agendada.'); refresh(); });
}
function blockForm() {
  const start = localISO(new Date(Date.now() + 3600000)).slice(0, 14) + '00';
  const box = modal('Bloquear horário', `<form><div class="form-grid">${select('Nutricionista', 'professional_id', proOptions(), state.agendaPro || (state.user.is_professional ? state.user.id : ''), true)}${select('Sala (opcional)', 'room_id', roomOptions(), '')}${select('Equipamento (opcional)', 'equipment_id', equipmentOptions(), '')}${field('Início', 'start_local', start, 'datetime-local', 'step="300"', true)}${field('Duração (min)', 'duration_minutes', 60, 'number', 'min="5" max="720"', true)}</div>${field('Motivo', 'notes', '', 'text', 'maxlength="500" placeholder="Ex.: curso, reunião, almoço"')}${formFoot('Bloquear')}</form>`);
  formHandler(box, d => api('appointments', { body: { ...d, kind: 'block', room_id: d.room_id || null, equipment_id: d.equipment_id || null } }), done('Horário bloqueado.'));
}
async function appointmentOpen(id) {
  const a = await api(`appointments/${id}`); const block = a.kind === 'block'; state.openAppointment = a;
  const verbs = { confirmed: 'Confirmar', in_progress: 'Iniciar consulta', scheduled: 'Desfazer confirmação' };
  const statusButtons = a.transitions.map(s => s === 'completed' ? button('Concluir', 'appointment-complete', a.id, 'btn btn--primary') : ['canceled', 'no_show'].includes(s) ? button(s === 'no_show' ? 'Registrar falta' : 'Cancelar', 'appointment-cancel', `${a.id}|${s}|${a.version}`, 'btn btn--danger') : button(verbs[s] || labels[s], 'quick-status', `${a.id}|${s}|${a.version}`)).join('');
  const pro = can('clinical.write') && state.user.is_professional; const online = a.mode === 'online';
  modal(block ? 'Horário bloqueado' : a.patient_name, `${pairs([['Quando', `${datetime(a.start_at)} – ${timeLabel(a.end_at)}`], ['Nutricionista', a.professional_name], ...(online ? [['Formato', 'Teleatendimento']] : [['Sala', a.room_name], ['Equipamento', a.equipment_name]]), ...(block ? [['Motivo', a.notes]] : [['Tipo de consulta', a.service_name], ['Cobertura', a.patient_package_id ? 'Pacote de acompanhamento' : money(a.price)], ['Situação', labels[a.status]], ['Série', a.series_key ? `${a.series_future} consulta(s) desta série a partir deste horário` : ''], ['Observações', a.notes]])])}
    ${online && a.meeting_url && ['scheduled', 'confirmed', 'in_progress'].includes(a.status) ? `<p><a class="btn btn--primary" href="${h(a.meeting_url)}" target="_blank" rel="noopener noreferrer">Entrar na sala virtual</a></p>` : online && !a.meeting_url ? '<p class="notice">Teleatendimento sem link de sala cadastrado.</p>' : ''}
    ${a.consumed ? '<p class="notice notice--neutral">Consulta debitada do pacote.</p>' : ''}${a.rescheduled_from_id ? `<p class="small muted">Reagendado a partir do horário #${Number(a.rescheduled_from_id)}.</p>` : ''}
    <div class="actions nu-modal-actions">${block ? (can('schedule.write') && a.status !== 'canceled' ? button('Remover bloqueio', 'block-remove', a.id, 'btn btn--danger') : '') : `${can('schedule.write') ? statusButtons : ''}${can('schedule.write') && ['scheduled', 'confirmed'].includes(a.status) ? button('Reagendar', 'appointment-reschedule', a.id) + button('Editar', 'appointment-edit', a.id) : ''}${['scheduled', 'confirmed'].includes(a.status) ? button('Lembrete WhatsApp', 'appointment-reminder', a.id) : ''}${pro && !a.record_id && ['in_progress', 'completed'].includes(a.status) ? button('Registrar consulta', 'record-new', `${a.patient_id}|consultation|${a.id}`) : ''}${a.record_id && can('clinical.read') ? button('Ver registro', 'record-open', a.record_id) : ''}${a.status === 'completed' && can('finance.write') && !a.receivable_id && !a.patient_package_id && Number(a.price) > 0 ? button('Gerar cobrança', 'receivable-new', `${a.patient_id}|${a.id}|${a.price}`) : ''}${a.receivable_id ? button('Ver cobrança', 'receivable-open', a.receivable_id) : ''}${['completed', 'no_show', 'canceled'].includes(a.status) && isManager() ? button('Reabrir (estorno)', 'appointment-reopen', `${a.id}|${a.version}`, 'btn btn--text') : ''}<a class="btn btn--text" href="#paciente/${a.patient_id}/dados">Abrir ficha</a>`}</div>
    <details><summary>Histórico do horário</summary>${table(['Data', 'Pessoa', 'Ação'], a.events.map(e => `<tr><td>${h(datetime(e.created_at))}</td><td>${h(e.actor_name)}</td><td>${h(e.action)}${eventText(e)}</td></tr>`))}</details>`, true);
}
const setStatus = (id, status, version, extra = {}) => api(`appointments/${id}/status`, { body: { status, version: Number(version), ...extra } });
async function completeForm(id) {
  const a = await api(`appointments/${id}`);
  const charge = !a.patient_package_id && Number(a.price) > 0 && can('finance.write') && !a.receivable_id;
  const box = modal('Concluir consulta', `<p>${h(a.patient_name)} · ${h(a.service_name)} · ${h(datetime(a.start_at))}</p>${a.patient_package_id ? '<p class="notice notice--neutral">Uma consulta do pacote vinculado será consumida (uma única vez).</p>' : ''}<form>${charge ? check(`Gerar cobrança de ${money(a.price)} para o paciente`, 'create_receivable', true) : ''}${formFoot('Concluir')}</form>`);
  formHandler(box, (d, f) => setStatus(a.id, 'completed', a.version, { create_receivable: !!f.elements.create_receivable?.checked }), async () => {
    closeModal(); toast('Consulta concluída.'); refresh();
    if (can('clinical.write') && state.user.is_professional && !a.record_id && Number(a.professional_id) === Number(state.user.id)) recordForm(a.patient_id, 'consultation', a.id);
  });
}
function cancelForm(id, status, version) {
  const a = state.openAppointment; const series = status === 'canceled' && a?.series_key && a.series_future > 1;
  confirmAction(status === 'no_show' ? 'Registrar falta' : 'Cancelar horário', status === 'no_show' ? 'Se a política do pacote prever, a falta consome uma consulta.' : 'O histórico do horário é preservado.', d => setStatus(id, status, version, { reason: d.reason, apply_to_series: !!document.querySelector('#modal [name=apply_to_series]')?.checked }), { reason: true, extra: series ? check(`Cancelar também as próximas ${a.series_future - 1} consulta(s) desta série`, 'apply_to_series') : '' });
}
function rescheduleForm() {
  const a = state.openAppointment;
  const box = modal('Reagendar', `<p class="muted">O horário atual fica registrado como reagendado, com histórico.</p><form><div class="form-grid">${field('Novo início', 'start_local', localISO(a.start_at), 'datetime-local', 'step="300"', true)}${field('Duração (min)', 'duration_minutes', minutesBetween(a.start_at, a.end_at), 'number', 'min="5" max="720"', true)}${select('Nutricionista', 'professional_id', proOptions(), a.professional_id, true)}${modeFields(a.mode, a.meeting_url || '')}<div class="full form-grid" data-presencial>${select('Sala', 'room_id', roomOptions(), a.room_id || '')}${select('Equipamento', 'equipment_id', equipmentOptions(), a.equipment_id || '')}</div></div>${field('Motivo', 'reason', '', 'text', 'maxlength="300"')}${formFoot('Reagendar')}</form>`);
  bindMode(box);
  formHandler(box, d => { const online = (d.mode || a.mode) === 'online'; return api(`appointments/${a.id}/reschedule`, { body: { ...d, mode: d.mode || a.mode, meeting_url: online ? d.meeting_url ?? a.meeting_url : '', room_id: online ? null : d.room_id || null, equipment_id: online ? null : d.equipment_id || null, version: Number(a.version) } }); }, done('Horário reagendado.'));
}
function editAppointment() {
  const a = state.openAppointment;
  const box = modal('Editar consulta', `<form><div class="form-grid">${modeFields(a.mode, a.meeting_url || '')}<div class="full form-grid" data-presencial>${select('Sala', 'room_id', roomOptions(), a.room_id || '')}${select('Equipamento', 'equipment_id', equipmentOptions(), a.equipment_id || '')}</div>${a.patient_package_id ? '' : field('Valor (R$)', 'price', moneyInput(a.price), 'text', 'inputmode="decimal"', true)}</div>${area('Observações operacionais', 'notes', a.notes, 'maxlength="500"')}${formFoot()}</form>`);
  bindMode(box);
  formHandler(box, d => { const online = (d.mode || a.mode) === 'online'; return api(`appointments/${a.id}`, { body: { ...d, mode: d.mode || a.mode, meeting_url: online ? d.meeting_url ?? a.meeting_url : '', room_id: online ? null : d.room_id || null, equipment_id: online ? null : d.equipment_id || null, version: Number(a.version) } }); });
}
async function reminder(id) {
  const r = await api(`appointments/${id}/reminder`);
  modal('Lembrete por WhatsApp', `<p class="muted">O envio é manual: o WhatsApp abre com a mensagem pronta. A mensagem não contém informações clínicas.</p>${r.consent === false ? '<div class="notice notice--error">O paciente recusou contato por WhatsApp.</div>' : r.consent === null ? '<div class="notice">Consentimento para WhatsApp não registrado.</div>' : ''}<div class="record-text nu-message">${h(r.text)}</div>${r.sent_at ? `<p class="small muted">Último envio marcado em ${h(datetime(r.sent_at))}.</p>` : ''}<div class="actions">${r.whatsapp_url && r.consent !== false ? `<a class="btn btn--primary" href="${h(r.whatsapp_url)}" target="_blank" rel="noopener noreferrer">Abrir WhatsApp</a>` : '<p class="muted">Sem telefone cadastrado.</p>'}${can('schedule.write') ? button('Marcar como enviado', 'reminder-mark', id) : ''}</div>`);
}

// ---------- Pacientes e equipe de cuidado ----------
function patientForm(c = null) {
  const box = modal(c ? 'Editar paciente' : 'Novo paciente', `<form><div class="form-grid">${field('Nome completo', 'name', c?.name, 'text', 'maxlength="160" autocomplete="off"', true)}${field('Telefone', 'phone', c?.phone, 'tel', 'maxlength="30"')}${field('E-mail', 'email', c?.email, 'email', 'maxlength="254"')}${field('Nascimento', 'birth_date', c?.birth_date || '', 'date')}${field('CPF (opcional)', 'cpf', c?.cpf, 'text', 'maxlength="14" inputmode="numeric"')}${select('Preferência de contato', 'contact_preference', contactOptions, c?.contact_preference || 'whatsapp')}${field('Responsável legal (se aplicável)', 'guardian_name', c?.guardian_name, 'text', 'maxlength="160"')}${field('Contato do responsável', 'guardian_contact', c?.guardian_contact, 'text', 'maxlength="160"')}${field('Encaminhamento / origem', 'referral', c?.referral, 'text', 'maxlength="300" placeholder="Ex.: médico, indicação"')}</div>${area('Observações administrativas (sem dados clínicos)', 'notes', c?.notes || '', 'maxlength="4000"')}<p class="small muted">Alergias, condições de saúde e condutas ficam no prontuário, com acesso restrito à equipe de cuidado.</p>${formFoot()}</form>`, true);
  formHandler(box, d => c ? api(`patients/${c.id}`, { body: { ...d, version: Number(c.version) } }) : api('patients', { body: d }), async r => {
    closeModal(); toast('Cadastro salvo.');
    if (!c && r?.possible_duplicates?.length) modal('Possível cadastro duplicado', `<p>O cadastro foi criado, mas há pacientes com o mesmo CPF, e-mail, telefone ou nome e nascimento neste ambiente:</p><ul>${r.possible_duplicates.map(x => `<li><a href="#paciente/${Number(x.id)}/dados">${h(x.name)}</a> · ${h(labels[x.status])}</li>`).join('')}</ul><p class="small muted">Confira antes de continuar. Se for duplicado, arquive um dos cadastros.</p><div class="actions"><a class="btn btn--primary" href="#paciente/${Number(r.id)}/dados">Abrir o novo cadastro</a></div>`);
    else if (!c && r?.id) location.hash = `paciente/${r.id}/dados`; else refresh();
  });
  if (!c) { const warn = document.createElement('p'); warn.className = 'notice'; warn.hidden = true; box.querySelector('form').prepend(warn);
    let timer; box.querySelectorAll('[name=cpf],[name=email],[name=phone],[name=birth_date],[name=name]').forEach(i => i.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(async () => { const f = box.querySelector('form'); const q = { name: f.elements.name.value, cpf: f.elements.cpf.value, email: f.elements.email.value, phone: f.elements.phone.value, birth_date: f.elements.birth_date.value }; try { const r = await api('patients/duplicates', { body: q }); warn.hidden = !r.items.length; warn.innerHTML = r.items.length ? `Já existe(m) cadastro(s) parecido(s): ${r.items.map(x => `<a href="#paciente/${Number(x.id)}/dados">${h(x.name)}</a>`).join(', ')}.` : ''; } catch { warn.hidden = true; } }, 300); })); }
}
function consentForm(patientId, kind = '') {
  const kinds = ['whatsapp', 'data_processing', 'photo_use', 'portal', 'telehealth'];
  const box = modal('Registrar consentimento', `<form>${select('Tipo', 'kind', kinds.map(k => [k, labels[k]]), kind || kinds[0], true)}${select('Decisão do paciente', 'granted', [['1', 'Autorizou'], ['0', 'Não autorizou']], '1', true)}${field('Observações (forma do registro, documento físico etc.)', 'notes', '', 'text', 'maxlength="500"')}<p class="small muted">Um novo registro substitui o anterior do mesmo tipo.</p>${formFoot('Registrar')}</form>`);
  formHandler(box, d => api('consents', { body: { patient_id: Number(patientId), kind: d.kind, granted: d.granted === '1', notes: d.notes } }), done('Consentimento registrado.'));
}
function careAdd(patientId) {
  const pros = state.user.professionals || [];
  const box = modal('Adicionar à equipe de cuidado', `<form>${select('Nutricionista', 'professional_id', pros.map(p => [p.id, p.name]), '', true)}<p class="small muted">Somente nutricionistas da equipe de cuidado acessam o prontuário deste paciente. O vínculo fica registrado na auditoria.</p>${formFoot('Adicionar')}</form>`);
  formHandler(box, d => api(`patients/${patientId}/care-team`, { body: { professional_id: Number(d.professional_id), op: 'add' } }), done('Equipe de cuidado atualizada.'));
}

// ---------- Prontuário: anamnese, consultas e anotações ----------
const CONSULT = [['subjective', 'Relato do paciente'], ['evolution', 'Evolução'], ['conduct', 'Conduta registrada pelo nutricionista'], ['guidance', 'Orientações passadas'], ['next_steps', 'Próximos passos'], ['notes', 'Observações']];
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
const recordFieldsFor = (kind, meta) => kind === 'anamnesis' ? Object.entries(meta.standard_fields) : kind === 'consultation' ? CONSULT : [['notes', 'Anotação']];
async function recordForm(patientId, kind = 'consultation', appointmentId = '', existing = null) {
  const meta = await anamnesisMeta(); kind = existing?.kind || kind; const x = existing?.content || {};
  const tpls = meta.items.filter(t => Number(t.active)); const tplFields = existing ? existing.template?.fields || [] : [];
  const tagBox = kind === 'anamnesis' ? `<fieldset class="full"><legend>Marcadores de alerta para o planejamento (alergias, intolerâncias e restrições)</legend><div class="nu-tags">${Object.entries(meta.alert_tags).map(([k, l]) => check(l, 'tag_' + k, (x.alert_tags || []).includes(k))).join('')}</div><small class="muted">Os marcadores geram alertas nos planos alimentares quando um alimento ou receita tem a mesma etiqueta. Eles valem a partir da anamnese finalizada mais recente.</small></fieldset>` : '';
  const answers = fields => fields.length ? `<fieldset class="full"><legend>Campos do modelo</legend><div class="form-grid">${fields.map(f => answerInput(f, (x.answers || {})[f.key])).join('')}</div></fieldset>` : '';
  const final = existing?.status === 'final';
  const box = modal(existing ? (final ? `Retificar ${labels[kind].toLowerCase()}` : `Editar ${labels[kind].toLowerCase()}`) : `Nova ${labels[kind].toLowerCase()}`, `<form>${existing ? `<p class="small muted">${h(dateLabel(existing.recorded_on))}${existing.template ? ` · modelo ${h(existing.template.name)} v${existing.template.version}` : ''}</p>` : `<div class="form-grid">${appointmentId ? '' : field('Data', 'recorded_on', today(), 'date', `max="${today()}"`, true)}${kind === 'anamnesis' && tpls.length ? select('Modelo complementar', 'template_id', [['', 'Somente campos padrão'], ...tpls.map(t => [t.id, `${t.name} · v${t.current_version}`])], '') : ''}</div>`}
    ${recordFieldsFor(kind, meta).map(([k, l]) => area(l, 'c_' + k, x[k] || '', 'maxlength="6000" rows="3"')).join('')}${tagBox}<div data-answers>${answers(tplFields)}</div>
    ${final ? area('Motivo da retificação *', 'reason', '', 'minlength="5" maxlength="500" required') : existing ? '' : check('Finalizar ao salvar (campos obrigatórios do modelo são exigidos)', 'finalize', false)}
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
function recordBody(r) {
  const x = r.content; const list = Object.entries(r.labels).map(([k, l]) => [l, x[k]]).filter(([, v]) => v);
  const tags = (x.alert_tags || []).map(t => r.alert_tags[t] || t);
  const ans = r.template?.fields?.length ? `<h3>${h(r.template.name)} (v${r.template.version})</h3>${pairs(r.template.fields.map(f => [f.label, x.answers?.[f.key] === true ? 'Sim' : x.answers?.[f.key] === false ? 'Não' : x.answers?.[f.key] ?? '']))}` : '';
  return `${list.length ? `<dl class="details-list nu-record-body">${list.map(([k, v]) => `<div><dt>${h(k)}</dt><dd class="record-text">${h(v)}</dd></div>`).join('')}</dl>` : '<p class="muted">Sem conteúdo.</p>'}${tags.length ? `<p class="notice notice--error"><strong>Marcadores de alerta:</strong> ${h(tags.join(', '))}</p>` : ''}${ans}`;
}
async function recordOpen(id) {
  const r = await api(`records/${id}`); state.openRecord = r;
  modal(`${labels[r.kind]} · ${dateLabel(r.recorded_on)}`, `<p class="small muted">${h(r.professional_name)} · ${badge(r.status)} · versão ${r.version}</p>${recordBody(r)}${revisionsTable(r.revisions, 'record-revision', r.id)}
    <div class="actions nu-modal-actions">${r.can_edit ? (r.status === 'draft' ? button('Editar', 'record-edit', r.id) + button('Finalizar', 'record-finalize', r.id, 'btn btn--primary') : button('Retificar', 'record-edit', r.id)) : ''}<a class="btn btn--text" href="#paciente/${r.patient_id}/prontuario">Linha do tempo</a></div>`, true);
}

// ---------- Avaliação antropométrica ----------
let catCache = null;
async function catalog() { if (!catCache) catCache = await api('assessments/catalog'); return catCache; }
const GROUPS = [['basic', 'Peso e estatura'], ['circ', 'Circunferências'], ['skinfold', 'Dobras cutâneas'], ['composition', 'Composição corporal medida por equipamento']];
async function assessmentForm(patientId, existing = null) {
  const cat = await catalog(); const x = existing?.content || {}; const ms = x.measures || {}; const calc = x.calculations || {}; const final = existing?.status === 'final';
  const groupMethod = g => Object.entries(ms).find(([k]) => cat.measures[k]?.group === g)?.[1] || {};
  const group = ([g, l]) => `<fieldset class="full"><legend>${h(l)}</legend><div class="form-grid">${Object.entries(cat.measures).filter(([, m]) => m.group === g).map(([k, m]) => field(`${m.label} (${m.unit})`, 'm_' + k, ms[k]?.value ?? '', 'text', `inputmode="decimal" maxlength="9" placeholder="${m.min}–${m.max}"`)).join('')}${field(g === 'composition' ? 'Equipamento e modelo' : 'Instrumento', 'eq_' + g, groupMethod(g).equipment || '', 'text', 'maxlength="120" placeholder="Ex.: balança, fita, adipômetro, bioimpedância"')}${field('Técnica / protocolo', 'mt_' + g, groupMethod(g).method || '', 'text', 'maxlength="120"')}</div></fieldset>`;
  const fat = Object.entries(cat.fat_methods); const bmr = Object.entries(cat.bmr_methods);
  const box = modal(existing ? (final ? 'Corrigir avaliação' : 'Editar avaliação') : 'Nova avaliação antropométrica', `<form><div class="form-grid">${existing ? '' : field('Data', 'assessed_on', today(), 'date', `max="${today()}"`, true)}${select('População', 'population', Object.entries(cat.populations), x.population || 'adult', true)}${field('Idade usada nas equações (anos)', 'age_years', x.age_years ?? '', 'number', 'min="0" max="130" placeholder="Calculada pelo nascimento"')}${select('Sexo usado nas equações', 'sex_for_equations', [['', 'Não usar equações por sexo'], ['female', 'Feminino'], ['male', 'Masculino']], x.sex_for_equations || '')}</div>
    <p class="small muted">Campo vazio = medida não realizada. Zero é registrado como zero. Use vírgula ou ponto.</p>${GROUPS.map(group).join('')}
    <fieldset class="full"><legend>Estimativas (opcionais, escolhidas pelo nutricionista)</legend><div class="form-grid">${select('Composição corporal por dobras', 'fat_method', [['', 'Não estimar'], ...fat.map(([k, m]) => [k, `${m.label} · adultos; ${m.female[0]}–${m.female[1]} anos (F), ${m.male[0]}–${m.male[1]} anos (M)`])], calc.body_fat?.method || '')}${select('Gasto energético basal', 'bmr_method', [['', 'Não estimar'], ...bmr.map(([k, m]) => [k, k === 'manual' ? m.label : `${m.label} · ${m.min_age}–${m.max_age} anos`])], calc.bmr?.method || '')}${field('GEB informado (kcal/dia)', 'bmr_manual', calc.bmr?.method === 'manual' ? calc.bmr.value : '', 'text', 'inputmode="decimal"')}${field('Referência do GEB informado', 'bmr_reference', calc.bmr?.params?.referencia || '', 'text', 'maxlength="200" placeholder="Ex.: calorimetria indireta, equação específica"')}${field('Fator de atividade', 'activity_factor', calc.tee?.params?.fator_atividade || '', 'text', 'inputmode="decimal" placeholder="Ex.: 1,5"')}</div><p class="small muted">O sistema recusa equações fora da população e da faixa etária em que foram validadas. Crianças, adolescentes e gestantes exigem métodos específicos: informe o valor manualmente com a referência usada. Cálculos versão ${h(cat.formula_version)}.</p></fieldset>
    ${area('Observações', 'notes', x.notes || '', 'maxlength="4000"')}${final ? area('Motivo da correção *', 'reason', '', 'minlength="5" maxlength="500" required') : existing ? '' : check('Finalizar ao salvar', 'finalize', false)}${formFoot(final ? 'Salvar correção' : 'Salvar')}</form>`, true);
  formHandler(box, (d, f) => {
    const measures = {}; for (const [k, m] of Object.entries(cat.measures)) { const v = (d['m_' + k] || '').trim(); if (v !== '') measures[k] = { value: v, method: d['mt_' + m.group] || '', equipment: d['eq_' + m.group] || '' }; }
    const body = { population: d.population, age_years: d.age_years, sex_for_equations: d.sex_for_equations, measures, fat_method: d.fat_method, bmr_method: d.bmr_method, bmr_manual: d.bmr_manual, bmr_reference: d.bmr_reference, activity_factor: d.activity_factor, notes: d.notes };
    if (existing) return api(`assessments/${existing.id}${final ? '/revise' : ''}`, { body: { ...body, version: existing.version, reason: d.reason } });
    return api('assessments', { body: { ...body, patient_id: Number(patientId), assessed_on: d.assessed_on, finalize: !!f.elements.finalize?.checked } });
  }, async r => { closeModal(); toast('Avaliação salva.'); refresh(); await assessmentOpen(existing ? existing.id : r.id); });
}
const calcNames = { bmi: 'IMC (calculado)', body_fat: 'Gordura corporal (estimativa)', bmr: 'Gasto energético basal (estimativa)', tee: 'Gasto energético total (estimativa)' };
async function assessmentOpen(id) {
  const [a, cat] = await Promise.all([api(`assessments/${id}`), catalog()]); state.openAssessment = a; const x = a.content;
  const mRows = Object.entries(x.measures).map(([k, m]) => `<tr><td>${h(cat.measures[k]?.label || k)}</td><td>${h(fmt(m.value, 2))} ${h(m.unit)}</td><td>${h([m.equipment, m.method].filter(Boolean).join(' · ') || '—')}</td></tr>`);
  const cRows = Object.entries(x.calculations).map(([k, c]) => `<div class="nu-calc ${c.estimate ? 'nu-calc--estimate' : ''}"><strong>${h(calcNames[k] || k)}: ${h(fmt(c.value, 2))} ${h(c.unit)}</strong><small>${h(c.method_label || c.formula || '')}${c.params ? ' · parâmetros: ' + h(Object.entries(c.params).map(([p, v]) => `${p.replace(/_/g, ' ')} ${Array.isArray(v) ? v.length + ' dobras' : labels[v] || String(v).replace('.', ',')}`).join(', ')) : ''}${c.density ? ' · densidade ' + h(c.density) : ''} · ${h(c.version)}</small><small>Limitações: ${h(c.limitations)}</small></div>`).join('');
  modal(`Avaliação · ${dateLabel(a.assessed_on)}`, `<p class="small muted">${h(a.professional_name)} · ${badge(a.status)} · versão ${a.version} · ${h(cat.populations[x.population])}${x.age_years !== null ? ` · ${x.age_years} anos` : ''}</p>
    ${mRows.length ? table(['Medida', 'Valor', 'Instrumento / técnica'], mRows) : '<p class="muted">Sem medidas.</p>'}${x.extra?.length ? table(['Outra medida', 'Valor'], x.extra.map(e => `<tr><td>${h(e.label)}</td><td>${h(e.value)} ${h(e.unit)}</td></tr>`)) : ''}
    ${cRows ? `<h3>Cálculos</h3>${cRows}<p class="small muted">Valores calculados não constituem diagnóstico nem classificação.</p>` : ''}
    ${a.comparison.length ? `<h3>Comparação com ${h(dateLabel(a.previous.assessed_on))}</h3>${table(['Medida', 'Anterior', 'Atual', 'Diferença'], a.comparison.map(c => `<tr><td>${h(c.label)}</td><td>${h(fmt(c.previous, 2))} ${h(c.unit)}</td><td>${h(fmt(c.current, 2))} ${h(c.unit)}</td><td>${h(fmt(c.difference, 2))}</td></tr>`))}` : ''}
    ${x.notes ? `<h3>Observações</h3><p class="record-text">${h(x.notes)}</p>` : ''}${revisionsTable(a.revisions, 'assessment-revision', a.id)}
    <div class="actions nu-modal-actions">${a.can_edit ? (a.status === 'draft' ? button('Editar', 'assessment-edit', a.id) + button('Finalizar', 'assessment-finalize', a.id, 'btn btn--primary') : button('Corrigir', 'assessment-edit', a.id)) : ''}</div>`, true);
}

// ---------- Metas, exames e registros alimentares ----------
const GOAL_CATS = [['weight', 'Peso'], ['measure', 'Medida corporal'], ['intake', 'Consumo alimentar'], ['habit', 'Hábito'], ['other', 'Outra']];
function goalForm(patientId, g = null) {
  const box = modal(g ? 'Atualizar meta' : 'Nova meta', `<form><div class="form-grid">${select('Categoria', 'category', GOAL_CATS, g?.category || 'habit', true)}${field('Prazo', 'deadline', g?.deadline || '', 'date')}${field('Alvo (opcional)', 'target', g?.target || '', 'text', 'maxlength="40"')}${field('Unidade', 'unit', g?.unit || '', 'text', 'maxlength="20" placeholder="kg, cm, porções/dia"')}${g ? select('Situação registrada', 'status', [['active', 'Em acompanhamento'], ['achieved', 'Atingida'], ['partial', 'Parcialmente atingida'], ['not_achieved', 'Não atingida'], ['canceled', 'Cancelada']], g.status, true) : ''}</div>${area('Meta combinada com o paciente *', 'description', g?.description || '', 'minlength="3" maxlength="500" required')}${area('Observações', 'notes', g?.notes || '', 'maxlength="1000"')}${g ? area('Motivo da atualização *', 'reason', '', 'minlength="5" maxlength="500" required') : ''}<p class="small muted">A situação é registrada pelo nutricionista; o sistema não avalia automaticamente.</p>${formFoot()}</form>`);
  formHandler(box, d => g ? api(`goals/${g.id}`, { body: { ...d, deadline: d.deadline || null, version: g.version } }) : api('goals', { body: { ...d, deadline: d.deadline || null, patient_id: Number(patientId) } }), done('Meta salva.'));
}
async function labForm(patientId, l = null) {
  const att = can('attachments') ? (await api('attachments', { query: { patient_id: patientId || l?.patient_id || state.currentPatient?.id } })).items.filter(a => a.category === 'exam') : [];
  const box = modal(l ? 'Corrigir exame' : 'Registrar exame', `<form><div class="form-grid">${field('Exame', 'exam', l?.exam || '', 'text', 'maxlength="160" placeholder="Ex.: Glicemia de jejum"', true)}${field('Data da coleta', 'collected_on', l?.collected_on || today(), 'date', `max="${today()}"`, true)}${field('Resultado', 'result', l?.result || '', 'text', 'maxlength="80"', true)}${field('Unidade', 'unit', l?.unit || '', 'text', 'maxlength="30"')}${field('Referência informada pelo laboratório', 'reference', l?.reference || '', 'text', 'maxlength="300"')}${field('Laboratório', 'laboratory', l?.laboratory || '', 'text', 'maxlength="160"')}${l ? '' : select('Anexo do laudo', 'attachment_id', [['', 'Sem anexo'], ...att.map(a => [a.id, `${a.title} · ${dateLabel(a.taken_on)}`])], '')}</div>${area('Observações', 'notes', l?.notes || '', 'maxlength="1000"')}${l ? area('Motivo da correção *', 'reason', '', 'minlength="5" maxlength="500" required') : ''}<p class="small muted">Transcreva o resultado e a referência exatamente como no laudo. O sistema não interpreta exames.</p>${formFoot()}</form>`);
  formHandler(box, d => l ? api(`labs/${l.id}`, { body: { ...d, version: l.version } }) : api('labs', { body: { ...d, patient_id: Number(patientId), attachment_id: d.attachment_id || null } }), done('Exame salvo.'));
}
const FREQ_GROUPS = ['Frutas', 'Verduras e legumes', 'Cereais e tubérculos', 'Leguminosas', 'Carnes e ovos', 'Leite e derivados', 'Doces', 'Refrigerantes e bebidas açucaradas', 'Ultraprocessados', 'Frituras', 'Bebidas alcoólicas'];
async function foodRecordForm(patientId, kind) {
  const freq = Object.entries({ never: 'Nunca', rarely: 'Raramente', monthly: '1 a 3 vezes por mês', weekly_1_2: '1 a 2 vezes por semana', weekly_3_4: '3 a 4 vezes por semana', daily: 'Diariamente', multiple_daily: 'Mais de uma vez por dia' });
  const row = () => `<div class="nu-entry-row">${field('Hora', 'e_time', '', 'time', '')}${field('Refeição', 'e_meal', '', 'text', 'maxlength="60" list="nu-meals"')}${field('Alimento / preparação', 'e_description', '', 'text', 'maxlength="300"')}${field('Quantidade relatada', 'e_quantity', '', 'text', 'maxlength="80" placeholder="Ex.: 2 colheres de sopa"')}${field('Observação', 'e_notes', '', 'text', 'maxlength="300"')}</div>`;
  const fRow = g => `<div class="nu-entry-row nu-entry-row--freq">${field('Grupo', 'f_group', g, 'text', 'maxlength="120"')}${select('Frequência', 'f_freq', freq, 'weekly_1_2')}${field('Observação', 'f_notes', '', 'text', 'maxlength="300"')}</div>`;
  const body = kind === 'frequency' ? `<div data-rows>${FREQ_GROUPS.map(fRow).join('')}</div><button class="btn btn--small" type="button" data-add>+ Grupo</button>` : `<datalist id="nu-meals">${['Café da manhã', 'Lanche da manhã', 'Almoço', 'Lanche da tarde', 'Jantar', 'Ceia'].map(m => `<option value="${m}">`).join('')}</datalist><div data-rows>${row()}${row()}${row()}</div><button class="btn btn--small" type="button" data-add>+ Alimento</button><div class="form-grid">${field('Água (ml)', 'water_ml', '', 'number', 'min="0" max="20000"')}</div>${area('Adesão e dificuldades relatadas', 'adherence_notes', '', 'maxlength="2000"')}`;
  const box = modal(labels[kind], `<form><div class="form-grid">${field(kind === 'frequency' ? 'Data do registro' : 'Dia relatado', 'record_on', kind === 'recall24h' ? addDays(today(), -1) : today(), 'date', `max="${today()}"`, true)}</div>${body}${area('Observações', 'notes', '', 'maxlength="2000"')}<p class="small muted">Registre o que foi relatado; a análise é do nutricionista.</p>${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', kind === 'frequency' ? fRow('') : row()));
  formHandler(box, (d, f) => {
    const all = n => [...f.querySelectorAll(`[name=${n}]`)].map(i => i.value);
    if (kind === 'frequency') { const g = all('f_group'), q = all('f_freq'), n = all('f_notes'); return api('food-records', { body: { patient_id: Number(patientId), kind, record_on: d.record_on, notes: d.notes, items: g.map((x, i) => ({ food_group: x, frequency: q[i], notes: n[i] })).filter(x => x.food_group.trim()) } }); }
    const t = all('e_time'), m = all('e_meal'), ds = all('e_description'), q = all('e_quantity'), n = all('e_notes');
    return api('food-records', { body: { patient_id: Number(patientId), kind, record_on: d.record_on, notes: d.notes, water_ml: d.water_ml, adherence_notes: d.adherence_notes, entries: ds.map((x, i) => ({ time: t[i], meal: m[i], description: x, quantity: q[i], notes: n[i] })).filter(x => x.description.trim()) } });
  }, done('Registro alimentar salvo.'));
}

// ---------- Alimentos, medidas caseiras e receitas ----------
async function foodCatalog() { if (!state.foodCatalog) state.foodCatalog = await api('foods/catalog'); return state.foodCatalog; }
async function foodForm(id = '') {
  const cat = await foodCatalog(); const f = id ? await api(`foods/${id}`) : null; const n = f?.nutrients || {};
  const pRow = (p = {}) => `<div class="nu-entry-row nu-entry-row--portion">${field('Medida caseira', 'p_label', p.label || '', 'text', 'maxlength="100" placeholder="Ex.: colher de sopa cheia"')}${field(`Equivale a (${f?.base_unit || 'g ou ml'})`, 'p_amount', p.amount ? String(Number(p.amount)).replace('.', ',') : '', 'text', 'inputmode="decimal"')}</div>`;
  const box = modal(f ? `Editar ${f.name}` : 'Novo alimento', `<form><div class="form-grid">${field('Nome', 'name', f?.name, 'text', 'maxlength="200"', true)}${field('Grupo', 'food_group', f?.food_group || '', 'text', 'maxlength="80"')}${select('Unidade-base', 'base_unit', [['g', 'Gramas (g)'], ['ml', 'Mililitros (ml)']], f?.base_unit || 'g', true)}${field('Quantidade de referência', 'base_quantity', f ? String(Number(f.base_quantity)).replace('.', ',') : '100', 'text', 'inputmode="decimal"', true)}${field('Fonte dos dados', 'source', f?.source || 'Cadastro próprio', 'text', 'maxlength="200"', true)}${field('Versão / edição da fonte', 'source_version', f?.source_version || '', 'text', 'maxlength="60"')}${field('Código na fonte', 'source_code', f?.source_code || '', 'text', 'maxlength="60"')}</div>
    <fieldset class="full"><legend>Composição na quantidade de referência (vazio = sem dado, nunca zero)</legend><div class="form-grid nu-nutrients">${Object.entries(cat.nutrients).map(([k, x]) => field(`${x.label} (${x.unit})`, 'n_' + k, n[k] === null || n[k] === undefined ? '' : String(n[k]).replace('.', ','), 'text', 'inputmode="decimal" maxlength="12"')).join('')}</div></fieldset>
    <fieldset class="full"><legend>Etiquetas de alergênicos e restrições</legend><div class="nu-tags">${Object.entries(cat.allergens).map(([k, l]) => check(l, 'a_' + k, (f?.allergens || []).includes(k))).join('')}</div></fieldset>
    <fieldset class="full"><legend>Medidas caseiras (conversão só por fator específico do alimento)</legend><div data-portions>${(f?.portions || []).map(pRow).join('')}${pRow()}</div><button class="btn btn--small" type="button" data-add>+ Medida</button></fieldset>
    ${check('Ativo', 'active', f ? !!Number(f.active) : true)}${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-portions]').insertAdjacentHTML('beforeend', pRow()));
  formHandler(box, (d, frm) => {
    const labelsP = [...frm.querySelectorAll('[name=p_label]')].map(i => i.value.trim()); const amounts = [...frm.querySelectorAll('[name=p_amount]')].map(i => i.value.trim());
    const body = { name: d.name, food_group: d.food_group, base_unit: d.base_unit, base_quantity: d.base_quantity, source: d.source, source_version: d.source_version, source_code: d.source_code, nutrients: Object.fromEntries(Object.keys(cat.nutrients).map(k => [k, (d['n_' + k] || '').trim() || null])), allergens: Object.keys(cat.allergens).filter(k => frm.elements['a_' + k]?.checked), portions: labelsP.map((l, i) => ({ label: l, amount: amounts[i] })).filter(p => p.label), active: frm.elements.active.checked };
    return api(f ? `foods/${f.id}` : 'foods', { body: f ? { ...body, version: Number(f.version) } : body });
  }, done('Alimento salvo.'));
}
async function foodImport() {
  const cat = await foodCatalog();
  const box = modal('Importar alimentos (CSV)', `<form><div class="form-grid">${field('Nome da fonte', 'source', '', 'text', 'maxlength="200" placeholder="Ex.: tabela própria da clínica"', true)}${field('Versão / edição', 'source_version', '', 'text', 'maxlength="60"', true)}<label class="field full"><span>Arquivo CSV (até 5 MB, separador ; ou ,) *</span><input type="file" name="file" accept=".csv,text/csv" required></label></div>
    <p class="small">Colunas obrigatórias: <code>name</code>, <code>base_unit</code> (g ou ml), <code>base_quantity</code>. Opcionais: <code>food_group</code>, <code>source_code</code>, <code>allergens</code> (separados por vírgula) e nutrientes: <code>${h(Object.keys(cat.nutrients).join(', '))}</code>.</p>
    <p class="small muted">Valores como "tr", "NA", "*" ou vazio são importados como <strong>sem dado</strong>, nunca como zero. Qualquer linha inválida cancela a importação inteira e a linha é informada. Alimentos com mesmo nome, fonte e código são atualizados.</p>
    ${check('Confirmo que a clínica tem direito de uso desta base de dados (licença ou autorização da fonte).', 'license_confirmed', false)}${formFoot('Importar')}</form>`, true);
  formHandler(box, (d, f) => { if (!f.elements.license_confirmed.checked) throw new Error('Confirme o direito de uso da base.'); const fd = new FormData(f); fd.set('license_confirmed', '1'); return api('foods/import', { body: fd }); }, async r => { closeModal(); toast(`Importação concluída: ${r.created} novo(s), ${r.updated} atualizado(s).`); refresh(); });
}
/** Linha com busca de alimento (ou receita) no servidor. */
export function itemPicker(prefix, item = {}, opts = {}) {
  return `<div class="nu-pick" data-pick="${prefix}">${opts.recipes ? select('Tipo', prefix + '_type', [['food', 'Alimento'], ['recipe', 'Receita']], item.type || 'food') : ''}<label class="field"><span>Buscar</span><input type="search" data-pick-search maxlength="100" placeholder="Digite ao menos 2 letras" autocomplete="off"></label><label class="field"><span>Item</span><select name="${prefix}_ref" data-pick-select>${item.ref_id ? `<option value="${Number(item.ref_id)}" selected>${h(item.name || 'Selecionado')}</option>` : '<option value="">—</option>'}</select></label></div>`;
}
export function bindPickers(root, onPick) {
  root.querySelectorAll('[data-pick]').forEach(box => {
    if (box.dataset.bound) return; box.dataset.bound = '1';
    const input = box.querySelector('[data-pick-search]'); const sel = box.querySelector('[data-pick-select]'); const type = box.querySelector('select[name$=_type]'); let timer, rev = 0;
    input.addEventListener('input', () => { clearTimeout(timer); const mine = ++rev; if (input.value.trim().length < 2) return; timer = setTimeout(async () => { const kind = type?.value || 'food'; const r = await api(kind === 'recipe' ? 'recipes' : 'foods', { query: { q: input.value.trim(), active: '1' } }); if (mine !== rev) return; sel.innerHTML = r.items.length ? r.items.map(x => `<option value="${x.id}" data-unit="${h(x.base_unit || 'g')}" data-portions='${h(JSON.stringify(x.portions || []))}'>${h(x.name)}${x.base_unit ? ` · ${fmt(x.base_quantity)} ${h(x.base_unit)}` : ' · receita'}</option>`).join('') : '<option value="">Nada encontrado</option>'; sel.dispatchEvent(new Event('change')); }, 250); });
    sel.addEventListener('change', () => onPick?.(box, sel.selectedOptions[0]));
  });
}
async function recipeForm(id = '') {
  const r = id ? await api(`recipes/${id}`) : null;
  const row = (i = {}) => `<div class="nu-entry-row nu-entry-row--recipe">${itemPicker('ri', { type: 'food', ref_id: i.food_id, name: i.name })}${field(`Quantidade${i.unit ? ` (${i.unit})` : ' (unidade-base)'}`, 'ri_amount', i.amount ? String(Number(i.amount)).replace('.', ',') : '', 'text', 'inputmode="decimal"')}${field('Observação', 'ri_note', i.note || '', 'text', 'maxlength="160"')}</div>`;
  const box = modal(r ? `Editar ${r.name}` : 'Nova receita', `<form><div class="form-grid">${field('Nome', 'name', r?.name, 'text', 'maxlength="200"', true)}${field('Rendimento pronto (g)', 'yield_grams', r ? String(Number(r.yield_grams)).replace('.', ',') : '', 'text', 'inputmode="decimal"', true)}${field('Porções', 'portions', r?.portions || 1, 'number', 'min="1" max="500"', true)}</div><fieldset class="full"><legend>Ingredientes (quantidade crua na unidade-base do alimento)</legend><div data-rows>${(r?.items || []).map(row).join('')}${row()}</div><button class="btn btn--small" type="button" data-add>+ Ingrediente</button></fieldset>${area('Modo de preparo', 'instructions', r?.instructions || '', 'maxlength="6000"')}<p class="small muted">A composição por 100 g usa o rendimento informado (peso da preparação pronta). Se algum ingrediente não tiver um nutriente, o total desse nutriente aparece como incompleto.</p>${check('Ativa', 'active', r ? !!Number(r.active) : true)}${formFoot()}</form>`, true);
  const label = (rowEl, opt) => { const u = opt?.dataset.unit; if (u) rowEl.closest('.nu-entry-row').querySelector('[name=ri_amount]').closest('label').querySelector('span').textContent = `Quantidade (${u})`; };
  bindPickers(box, label);
  box.querySelector('[data-add]').addEventListener('click', () => { box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', row()); bindPickers(box, label); });
  formHandler(box, (d, f) => { const refs = [...f.querySelectorAll('[name=ri_ref]')].map(i => i.value); const am = [...f.querySelectorAll('[name=ri_amount]')].map(i => i.value); const no = [...f.querySelectorAll('[name=ri_note]')].map(i => i.value);
    return api(r ? `recipes/${r.id}` : 'recipes', { body: { name: d.name, yield_grams: d.yield_grams, portions: d.portions, instructions: d.instructions, active: f.elements.active.checked, version: r ? Number(r.version) : 0, items: refs.map((x, i) => ({ food_id: Number(x), amount: am[i], note: no[i] })).filter(x => x.food_id && x.amount) } }); }, done('Receita salva.'));
}
async function recipeOpen(id) {
  const [r, cat] = await Promise.all([api(`recipes/${id}`), foodCatalog()]); const keys = ['energy_kcal', 'protein_g', 'carbohydrate_g', 'fat_g', 'fiber_g'];
  const cell = (obj, k) => obj[k] === null ? '<span class="nu-missing">sem dado</span>' : h(fmt(obj[k], 2));
  modal(r.name, `<p class="small muted">Rendimento ${h(fmt(r.yield_grams))} g · ${Number(r.portions)} porção(ões) de ${h(fmt(r.portion_grams))} g · versão ${Number(r.version)}${r.allergens.length ? ' · contém: ' + h(r.allergens.map(a => cat.allergens[a]).join(', ')) : ''}</p>
    ${table(['Ingrediente', 'Quantidade', ...keys.map(k => cat.nutrients[k].label)], r.items.map(i => `<tr><td>${h(i.name)}<small>${h(i.note)}</small></td><td>${h(fmt(i.amount, 2))} ${h(i.unit)}</td>${keys.map(k => `<td>${cell(i.nutrients, k)}</td>`).join('')}</tr>`))}
    ${table(['', ...keys.map(k => `${cat.nutrients[k].label} (${cat.nutrients[k].unit})`)], [`<tr><td><strong>Total</strong></td>${keys.map(k => `<td>${h(fmt(r.totals[k], 2))}${r.incomplete.includes(k) ? ' *' : ''}</td>`).join('')}</tr>`, `<tr><td><strong>Por 100 g pronto</strong></td>${keys.map(k => `<td>${cell(r.per_100g, k)}</td>`).join('')}</tr>`])}
    ${r.incomplete.length ? '<p class="small muted">* Total incompleto: há ingrediente sem esse dado. Por 100 g fica sem dado.</p>' : ''}${r.instructions ? `<h3>Preparo</h3><p class="record-text">${h(r.instructions)}</p>` : ''}<div class="actions">${button('Editar', 'recipe-edit', r.id)}</div>`, true);
}

// ---------- Planos alimentares ----------
const DEFAULT_MEALS = [['Café da manhã', '07:00'], ['Lanche da manhã', '10:00'], ['Almoço', '12:30'], ['Lanche da tarde', '16:00'], ['Jantar', '19:30']].map(([name, time]) => ({ name, time, notes: '', items: [] }));
function planNew(patientId, template = false) {
  const box = modal(template ? 'Novo modelo de plano' : 'Novo plano alimentar', `<form>${field('Título', 'title', template ? '' : 'Plano alimentar', 'text', 'minlength="3" maxlength="160"', true)}<p class="small muted">O plano começa como rascunho com as refeições do dia. Nada é preenchido automaticamente: você monta, revisa e publica.</p>${formFoot('Criar e abrir editor')}</form>`);
  formHandler(box, d => api('meal-plans', { body: { title: d.title, patient_id: template ? null : Number(patientId), is_template: template, meals: DEFAULT_MEALS, targets: {}, guidance: '' } }), async r => { closeModal(); location.hash = `plano/${r.id}`; });
}
async function planFromTemplate(patientId) {
  const t = await api('meal-plans', { query: { templates: '1' } });
  if (!t.items.length) return modal('Usar modelo', '<p>Nenhum modelo de plano cadastrado.</p><a class="btn btn--primary" href="#modelosplano">Criar modelo</a>');
  const box = modal('Usar modelo de plano', `<form>${select('Modelo', 'source', t.items.map(x => [x.id, x.title]), t.items[0].id, true)}${field('Título do plano do paciente', 'title', 'Plano alimentar', 'text', 'minlength="3" maxlength="160"', true)}<p class="small muted">O conteúdo do modelo é copiado como rascunho para este paciente. Os alertas de alergias e restrições do paciente aparecem no editor. Revise antes de publicar.</p>${formFoot('Copiar e abrir editor')}</form>`);
  formHandler(box, d => api(`meal-plans/${d.source}/duplicate`, { body: { title: d.title, patient_id: Number(patientId) } }), async r => { closeModal(); location.hash = `plano/${r.id}`; });
}
function planDuplicate(id) {
  const p = state.planData;
  const box = modal('Duplicar plano', `<form>${field('Título da cópia', 'title', `${p.title} (cópia)`, 'text', 'minlength="3" maxlength="160"', true)}${select('Destino', 'target', [...(p.patient_id ? [['patient', 'Mesmo paciente (novo rascunho)']] : []), ['template', 'Modelo de plano']], p.patient_id ? 'patient' : 'template', true)}${formFoot('Duplicar')}</form>`);
  formHandler(box, d => api(`meal-plans/${id}/duplicate`, { body: { title: d.title, is_template: d.target === 'template', patient_id: d.target === 'template' ? null : p.patient_id } }), async r => { closeModal(); toast('Cópia criada.'); location.hash = `plano/${r.id}`; });
}
const mealTable = s => s.meals.map(m => `<h3>${h(m.name)}${m.time ? ' · ' + h(m.time) : ''}</h3>${m.items.length ? table(['Alimento', 'Quantidade', 'Energia (kcal)', 'Substituições'], m.items.map(i => `<tr><td>${h(i.name)}<small>${h([i.preparation, i.notes].filter(Boolean).join(' · '))}</small></td><td>${h(i.amount_label)}</td><td>${i.nutrients.energy_kcal === null ? '<span class="nu-missing">sem dado</span>' : h(fmt(i.nutrients.energy_kcal))}</td><td>${h(i.substitutions.map(x => `${x.name} — ${x.amount_label}`).join('; ') || '—')}</td></tr>`)) : '<p class="muted">Sem itens.</p>'}${m.notes ? `<p class="small">${h(m.notes)}</p>` : ''}`).join('');
async function planVersion(id, version) {
  const s = await api(`meal-plans/${id}/versions/${version}`);
  modal(`Versão publicada v${s.version}`, `<p class="small muted">Publicada em ${h(datetime(s.published_at))}${s.review_note ? ' · ' + h(s.review_note) : ''}. A composição desta versão está congelada.</p>${mealTable(s)}${s.guidance ? `<h3>Orientações</h3><p class="record-text">${h(s.guidance)}</p>` : ''}<h3>Totais diários</h3>${pairs([['Energia', `${fmt(s.day_totals.energy_kcal)} kcal`], ['Proteínas', `${fmt(s.day_totals.protein_g)} g`], ['Carboidratos', `${fmt(s.day_totals.carbohydrate_g)} g`], ['Gorduras', `${fmt(s.day_totals.fat_g)} g`], ['Fibras', `${fmt(s.day_totals.fiber_g)} g`]])}${s.incomplete.length ? '<p class="small muted">Há nutrientes com total incompleto (alimentos sem o dado).</p>' : ''}<div class="actions">${button('Baixar PDF', 'plan-pdf', `${id}|${s.version}`, 'btn btn--primary')}</div>`, true);
}
async function planShopping(id, days = 7) {
  const r = await api(`meal-plans/${id}/shopping`, { query: { days } });
  const box = modal('Lista de compras', `<form class="filters" data-shop>${field('Dias', 'days', r.days, 'number', 'min="1" max="31"', true)}<button class="btn" type="submit">Recalcular</button></form><p class="small muted">${h(r.note)} Base: versão publicada v${r.version}.</p>${r.items.length ? table(['Item', 'Quantidade'], r.items.map(i => `<tr><td>${h(i.name)}</td><td>${h(fmt(i.amount))} ${h(i.unit)}</td></tr>`)) : '<p class="muted">Sem itens.</p>'}`);
  box.querySelector('[data-shop]').addEventListener('submit', e => { e.preventDefault(); planShopping(id, e.target.elements.days.value); });
}

// ---------- Portal do paciente ----------
function portalInvite(patientId) {
  const p = state.currentPatient;
  const box = modal('Convite para o portal', `<form>${field('E-mail do paciente', 'email', p?.email || '', 'email', 'maxlength="254"', true)}<p class="small muted">O paciente cria a própria senha pelo link. No portal ele vê apenas planos publicados, orientações e as próprias consultas, e pode enviar registros que aparecem como autorrelato.</p>${formFoot('Gerar convite')}</form>`);
  formHandler(box, d => api(`patients/${patientId}/portal/invite`, { body: d }), r => {
    const base = location.href.replace(/nutrition\/.*$/, ''); const link = base + r.path; refresh();
    modal('Link de convite', `<p>${h(r.note)}</p><label class="field full"><span>Link (válido até ${h(datetime(r.expires_at))})</span><input readonly value="${h(link)}" data-copy></label><div class="actions"><button class="btn btn--primary" type="button" data-copy-btn>Copiar link</button></div><p class="small muted">O link não é exibido novamente. Se perder, gere um novo convite.</p>`);
    document.querySelector('#modal [data-copy-btn]').addEventListener('click', async () => { const i = document.querySelector('#modal [data-copy]'); i.select(); try { await navigator.clipboard.writeText(i.value); toast('Link copiado.'); } catch { toast('Copie o link selecionado.'); } });
  });
}
function portalAnswer(id) {
  const box = modal('Responder dúvida', `<form>${area('Resposta *', 'answer', '', 'minlength="2" maxlength="2000" required rows="5"')}<p class="small muted">A resposta aparece no portal do paciente. Para orientações clínicas extensas, prefira a consulta.</p>${formFoot('Enviar resposta')}</form>`);
  formHandler(box, d => api(`portal-entries/${id}/answer`, { body: d }), done('Resposta registrada.'));
}

// ---------- Modelos de anamnese ----------
async function anamnesisTemplateForm(id = '') {
  const r = await api('anamnesis/templates'); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const types = [['text', 'Texto curto'], ['textarea', 'Texto longo'], ['number', 'Número'], ['select', 'Seleção'], ['boolean', 'Sim/Não'], ['date', 'Data']];
  const row = (f = {}) => `<div class="nu-entry-row nu-entry-row--field">${field('Identificador', 'f_key', f.key || '', 'text', 'maxlength="40" pattern="[a-z0-9_]+" placeholder="ex.: refeicoes_fora"')}${field('Pergunta', 'f_label', f.label || '', 'text', 'maxlength="200"')}${select('Tipo', 'f_type', types, f.type || 'text')}${field('Opções (separe por ;)', 'f_options', (f.options || []).join('; '), 'text', 'maxlength="1000"')}<label class="check"><input type="checkbox" name="f_required" ${f.required ? 'checked' : ''}> Obrigatório</label></div>`;
  const box = modal(t ? 'Editar modelo de anamnese' : 'Novo modelo de anamnese', `<form>${field('Nome', 'name', t?.name || '', 'text', 'maxlength="160"', true)}<p class="small muted">Os campos padrão (${h(Object.values(r.standard_fields).join(', '))}) sempre aparecem. O modelo acrescenta perguntas estruturadas; obrigatórias são exigidas na finalização.</p><div data-rows>${(t?.fields || []).map(row).join('')}${row()}</div><button class="btn btn--small" type="button" data-add>+ Campo</button>${check('Ativo', 'active', t ? !!Number(t.active) : true)}<p class="small muted">Alterar campos cria uma nova versão; anamneses já registradas mantêm a versão usada.</p>${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const rows = [...f.querySelectorAll('.nu-entry-row--field')].map(x => ({ key: x.querySelector('[name=f_key]').value.trim(), label: x.querySelector('[name=f_label]').value.trim(), type: x.querySelector('[name=f_type]').value, required: x.querySelector('[name=f_required]').checked, options: x.querySelector('[name=f_options]').value.split(';').map(o => o.trim()).filter(Boolean) })).filter(x => x.key || x.label);
    rows.forEach(x => { if (x.type !== 'select') delete x.options; });
    return api(t ? `anamnesis/templates/${t.id}` : 'anamnesis/templates', { body: { name: d.name, fields: rows, active: f.elements.active.checked } }); }, async () => { anaCache = null; closeModal(); toast('Modelo salvo.'); refresh(); });
}
// ---------- Anexos, documentos e relatórios ----------
function attachmentUpload(patientId) {
  const box = modal('Enviar anexo', `<form><div class="form-grid">${select('Tipo', 'category', [['exam', 'Exame / laudo'], ['photo', 'Foto de evolução'], ['referral', 'Encaminhamento'], ['other', 'Outro']], 'exam', true)}${field('Título', 'title', '', 'text', 'maxlength="160"', true)}${field('Data do documento', 'taken_on', today(), 'date', `max="${today()}"`, true)}<label class="field"><span>Arquivo (PDF, JPEG, PNG ou WEBP) *</span><input type="file" name="file" accept="application/pdf,image/jpeg,image/png,image/webp" required></label></div><p class="small muted">Imagens são reprocessadas (metadados removidos). PDFs com conteúdo ativo são recusados. Os arquivos ficam cifrados fora da pasta pública. Fotos de evolução exigem o consentimento do paciente para uso de fotos.</p>${formFoot('Enviar')}</form>`);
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
  const box = modal('Relatório de evolução nutricional', `<form><div class="form-grid">${field('De', 'from', addDays(today(), -180), 'date', '', true)}${field('Até', 'to', today(), 'date', `max="${today()}"`, true)}</div><fieldset class="full"><legend>Incluir</legend>${check('Medidas das avaliações finalizadas', 'measures', true)}${check('Metas e situação registrada', 'goals', true)}</fieldset><p class="small muted">O rascunho reúne datas e valores registrados, sem interpretação. A análise e a conduta são escritas por você, e o PDF só fica disponível após sua revisão.</p>${formFoot('Gerar rascunho')}</form>`);
  formHandler(box, (d, f) => api('documents/report', { body: { patient_id: Number(patientId), from: d.from, to: d.to, sections: ['measures', 'goals'].filter(k => f.elements[k].checked) } }), async r => { closeModal(); refresh(); await documentOpen(r.id); });
}
async function documentOpen(id) {
  const d = await api(`documents/${id}`); state.openDocument = d; const draft = d.status === 'draft';
  modal(d.title, `<p class="small muted">${h(d.patient_name)} · ${h(datetime(d.created_at))} · ${h(d.author_name)}${d.reg ? ' · ' + h(d.reg) : ''} · ${badge(d.status)} · versão ${d.version}${d.voided_at ? ' · <strong>ANULADO</strong>' : ''}</p>
    ${draft && d.can_edit ? `<form id="report-edit"><label class="field full"><span>Conteúdo do relatório</span><textarea name="body" rows="16" maxlength="30000" required>${h(d.body)}</textarea></label><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn" type="submit">Salvar rascunho</button>${button('Revisar e aprovar', 'report-review', d.id, 'btn btn--primary')}</div></form>` : `<div class="record-text nu-document">${h(d.body)}</div>`}
    ${d.requires_acceptance ? (d.accepted_at ? `<p class="notice notice--neutral">Aceite registrado em ${h(datetime(d.accepted_at))} (${h(d.acceptance_method)}) por ${h(d.accepted_by_name)}. ${h(d.acceptance_note || '')}</p>` : '<p class="notice">Aceite pendente.</p>') : ''}<p class="small muted">Sem assinatura digital certificada.</p>
    <div class="actions">${!draft ? button('Baixar PDF', 'document-pdf', d.id, 'btn btn--primary') : ''}${d.requires_acceptance && !d.accepted_at && !d.voided_at ? button('Registrar aceite', 'document-accept', d.id) : ''}${!d.voided_at && (d.can_edit || isManager()) ? button('Anular', 'document-void', d.id, 'btn btn--text') : ''}</div>`, true);
  const form = document.querySelector('#report-edit');
  form?.addEventListener('submit', async e => { e.preventDefault(); const err = form.querySelector('.form-error'); err.hidden = true; try { await api(`documents/${d.id}`, { body: { body: form.elements.body.value, version: state.openDocument.version } }); toast('Rascunho salvo.'); await documentOpen(d.id); } catch (x) { err.textContent = x.message; err.hidden = false; } });
}
async function reportReview(id) {
  const form = document.querySelector('#report-edit'); const d = state.openDocument;
  if (form && form.elements.body.value !== d.body) { await api(`documents/${id}`, { body: { body: form.elements.body.value, version: d.version } }); d.version += 1; }
  confirmAction('Revisar e aprovar relatório', 'Confirme que você revisou todo o conteúdo. Depois de aprovado, o relatório não é mais editado; para corrigir, anule e emita outro.', () => api(`documents/${id}/review`, { body: { confirm: true, version: d.version } }), { label: 'Aprovar relatório', extra: '' });
}

// ---------- Pacotes e financeiro ----------
async function packageSell(patientId) {
  const [plans, list] = await Promise.all([api('packages/plans'), services()]); const active = plans.items.filter(p => Number(p.active));
  const box = modal('Vender pacote', `<form><div class="form-grid">${select('Modelo', 'plan_id', [['', 'Personalizado'], ...active.map(p => [p.id, `${p.name} · ${p.sessions} consultas · ${money(p.price)}`])], active[0]?.id || '')}<div data-custom class="full form-grid" ${active.length ? 'hidden' : ''}>${select('Tipo de consulta', 'service_id', svcOptions(list), '')}${field('Nome do pacote', 'name', '', 'text', 'maxlength="160"')}${field('Consultas', 'sessions', '', 'number', 'min="1" max="200"')}${field('Validade (dias)', 'validity_days', '', 'number', 'min="1" max="3650" placeholder="Sem validade"')}${field('Cancelamento tardio consome (horas antes)', 'late_cancel_hours', '', 'number', 'min="1" max="168" placeholder="Não consome"')}<label class="check"><input type="checkbox" name="consume_on_no_show"> Falta consome consulta</label></div>${field('Preço (R$)', 'price', '', 'text', 'inputmode="decimal" placeholder="Preço do modelo"')}${field('Data da compra', 'purchased_on', today(), 'date', '', true)}</div><fieldset class="full"><legend>Cobrança</legend>${check('Gerar parcelas a receber', 'create_receivable', true)}<div class="form-grid">${field('Parcelas', 'installments', 1, 'number', 'min="1" max="24"')}${field('1º vencimento', 'first_due', today(), 'date')}${field('Desconto (R$)', 'discount', '', 'text', 'inputmode="decimal"')}${select('Nutricionista (comissão no recebimento)', 'professional_id', [['', 'Nenhum'], ...proOptions()], '')}</div></fieldset>${formFoot('Vender pacote')}</form>`, true);
  box.querySelector('[name=plan_id]').addEventListener('change', e => { box.querySelector('[data-custom]').hidden = !!e.target.value; });
  formHandler(box, (d, f) => api('packages', { body: { ...d, patient_id: Number(patientId), plan_id: d.plan_id || null, consume_on_no_show: !!f.elements.consume_on_no_show?.checked, create_receivable: !!f.elements.create_receivable?.checked, professional_id: d.professional_id || null, discount: d.discount || '0' } }), done('Pacote vendido.'));
}
const reasonText = { completed: 'Consulta realizada', no_show: 'Falta (política do pacote)', late_cancel: 'Cancelamento tardio', reopen: 'Estorno', manual: 'Ajuste' };
async function packageOpen(id) {
  const k = await api(`packages/${id}`);
  modal(k.name, `${pairs([['Paciente', k.patient_name], ['Tipo de consulta', k.service_name], ['Consultas', `${k.used_sessions} usadas de ${k.total_sessions} · ${k.available} disponível(is) · ${k.reserved} agendada(s)`], ['Compra', dateLabel(k.purchased_on)], ['Validade', dateLabel(k.expires_on)], ['Valor', money(k.price)], ['Situação', labels[k.status]], ['Falta', Number(k.consume_on_no_show) ? 'Consome consulta' : 'Não consome'], ['Cancelamento tardio', k.late_cancel_hours ? `Consome se cancelado com menos de ${k.late_cancel_hours} h` : 'Não consome'], ['Política', k.cancellation_policy], ...(k.canceled_reason ? [['Motivo do cancelamento', k.canceled_reason]] : [])])}<h3>Consumo</h3>${k.history.length ? table(['Data', 'Consulta', 'Movimento', 'Pessoa'], k.history.map(s => `<tr><td>${h(datetime(s.created_at))}</td><td>${h(datetime(s.start_at))}</td><td>${h(reasonText[s.reason_code] || s.kind)} (${s.quantity > 0 ? '+' : ''}${s.quantity})${s.reason ? `<small>${h(s.reason)}</small>` : ''}</td><td>${h(s.actor_name)}</td></tr>`)) : '<p class="muted">Nenhuma consulta consumida.</p>'}${k.appointments?.length ? `<h3>Agendadas</h3><ul>${k.appointments.map(a => `<li>${h(datetime(a.start_at))} · ${h(labels[a.status])}</li>`).join('')}</ul>` : ''}<div class="actions nu-modal-actions">${can('packages.write') && ['active', 'expired'].includes(k.status) ? button('Cancelar pacote', 'package-cancel', `${k.id}|${k.version}`, 'btn btn--danger') : ''}${isManager() && ['active', 'expired'].includes(k.status) ? button('Alterar validade', 'package-extend', `${k.id}|${k.version}|${k.expires_on || ''}`) : ''}</div>`, true);
}
function receivableForm(patientId = '', appointmentId = '', price = '') {
  const preset = patientId && state.currentPatient && Number(state.currentPatient.id) === Number(patientId) ? state.currentPatient : patientId ? { id: patientId, name: 'Paciente selecionado' } : null;
  const box = modal('Nova cobrança', `<form><div class="form-grid">${patientPicker(preset)}${field('Descrição', 'description', appointmentId ? 'Consulta' : '', 'text', 'maxlength="200"', true)}${field('Valor total (R$)', 'amount', price ? moneyInput(price) : '', 'text', 'inputmode="decimal"', true)}${field('Desconto (R$)', 'discount', '', 'text', 'inputmode="decimal"')}${field('Motivo do desconto', 'discount_reason', '', 'text', 'maxlength="300"')}${field('Parcelas', 'installments', 1, 'number', 'min="1" max="24"', true)}${field('1º vencimento', 'first_due', today(), 'date', '', true)}${field('Competência', 'competence_date', today(), 'date', '', true)}${select('Nutricionista (comissão no recebimento)', 'professional_id', [['', 'Nenhum'], ...proOptions()], '')}</div><p class="small muted">Valor faturado não é valor recebido: registre cada pagamento separadamente, inclusive parciais.</p>${formFoot('Criar cobrança')}</form>`, true);
  bindPatientPicker(box);
  formHandler(box, d => api('finance/receivables', { body: { ...d, patient_id: Number(d.patient_id), discount: d.discount || '0', appointment_id: appointmentId ? Number(appointmentId) : null, professional_id: d.professional_id || null } }), done('Cobrança criada.'));
}
async function receivableOpen(id) {
  const r = await api(`finance/receivables/${id}`);
  modal('Cobrança', `${pairs([['Paciente', r.patient_name], ['Descrição', r.description], ['Vencimento', dateLabel(r.due_date)], ['Competência', dateLabel(r.competence_date)], ['Valor', money(r.amount)], ['Desconto', `${money(r.discount)} ${r.discount_reason ? '· ' + r.discount_reason : ''}`], ['Pago', money(r.paid)], ['Saldo', money(r.balance)], ['Situação', labels[r.state]], ...(r.cancel_reason ? [['Cancelamento', r.cancel_reason]] : [])])}<h3>Pagamentos</h3>${r.payments.length ? table(['Data', 'Forma', 'Valor', 'Situação', ''], r.payments.map(p => `<tr><td>${h(dateLabel(p.paid_on))}<small>${h(p.created_by_name)}</small></td><td>${h(labels[p.method])}</td><td>${h(money(p.amount))}</td><td>${p.reversed_at ? `Estornado: ${h(p.reversal_reason)}` : p.reconciled_at ? 'Conciliado' : 'Confirmado'}</td><td>${!p.reversed_at && can('finance.write') ? button('Estornar', 'payment-reverse', p.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : '<p class="muted">Nenhum pagamento.</p>'}<div class="actions nu-modal-actions">${can('finance.write') && !['paid', 'canceled'].includes(r.state) ? button('Registrar pagamento', 'payment-new', r.id, 'btn btn--primary') : ''}${can('finance.write') && r.state !== 'canceled' && Number(r.paid) === 0 ? button('Cancelar cobrança', 'receivable-cancel', r.id, 'btn btn--danger') : ''}</div>`, true);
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
async function serviceForm(id = '') {
  const all = (await api('services')).items; const p = all.find(x => Number(x.id) === Number(id)) || null;
  const box = modal(p ? 'Editar tipo de consulta' : 'Novo tipo de consulta', `<form><div class="form-grid">${field('Nome', 'name', p?.name, 'text', 'maxlength="160" placeholder="Ex.: consulta inicial, retorno"', true)}${field('Categoria', 'category', p?.category, 'text', 'maxlength="80" placeholder="Ex.: clínica, esportiva, materno-infantil"')}${field('Duração (min)', 'duration_minutes', p?.duration_minutes || 60, 'number', 'min="5" max="720"', true)}${field('Valor (R$)', 'price', moneyInput(p?.price ?? ''), 'text', 'inputmode="decimal"', true)}${select('Equipamento padrão', 'equipment_id', equipmentOptions('Nenhum'), p?.equipment_id || '')}</div>${area('Descrição', 'description', p?.description, 'maxlength="4000"')}<fieldset class="full"><legend>Nutricionistas habilitados (nenhum marcado = todos)</legend>${state.user.professionals.map(x => check(x.name, 'pro_' + x.id, p?.professional_ids?.map(Number).includes(Number(x.id)))).join('')}</fieldset>${check('Exige sala (presencial)', 'requires_room', !!Number(p?.requires_room))}${check('Ativo', 'active', p ? !!Number(p.active) : true)}${formFoot()}</form>`, true);
  formHandler(box, (d, f) => api(p ? `services/${p.id}` : 'services', { body: { ...d, equipment_id: d.equipment_id || null, professional_ids: state.user.professionals.filter(x => f.elements['pro_' + x.id]?.checked).map(x => x.id), requires_room: f.elements.requires_room.checked, active: f.elements.active.checked, version: p ? Number(p.version) : 0 } }), async () => { svcCache = null; closeModal(); toast('Tipo de consulta salvo.'); refresh(); });
}
async function pkgPlanForm(id = '') {
  const [plans, list] = await Promise.all([api('packages/plans'), api('services')]); const p = plans.items.find(x => Number(x.id) === Number(id)) || null;
  const box = modal(p ? 'Editar modelo de pacote' : 'Novo modelo de pacote', `<form><div class="form-grid">${field('Nome', 'name', p?.name, 'text', 'maxlength="160"', true)}${select('Tipo de consulta', 'service_id', svcOptions(list.items), p?.service_id || '', true)}${field('Consultas', 'sessions', p?.sessions || 10, 'number', 'min="1" max="200"', true)}${field('Preço (R$)', 'price', moneyInput(p?.price ?? ''), 'text', 'inputmode="decimal"', true)}${field('Validade (dias)', 'validity_days', p?.validity_days || '', 'number', 'min="1" max="3650" placeholder="Sem validade"')}${field('Cancelamento tardio consome (horas antes)', 'late_cancel_hours', p?.late_cancel_hours || '', 'number', 'min="1" max="168" placeholder="Não consome"')}</div>${check('Falta consome consulta', 'consume_on_no_show', !!Number(p?.consume_on_no_show))}${field('Política (texto exibido ao paciente)', 'cancellation_policy', p?.cancellation_policy, 'text', 'maxlength="500"')}${check('Ativo', 'active', p ? !!Number(p.active) : true)}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(p ? `packages/plans/${p.id}` : 'packages/plans', { body: { ...d, consume_on_no_show: f.elements.consume_on_no_show.checked, active: f.elements.active.checked } }));
}
function resourceForm(kind = 'room', id = '') {
  const r = id ? (state.resourceData || []).find(x => Number(x.id) === Number(id)) : null; kind = r?.kind || kind;
  const box = modal(r ? `Editar ${labels[kind].toLowerCase()}` : kind === 'room' ? 'Nova sala' : 'Novo equipamento', `<form><div class="form-grid">${field('Nome', 'name', r?.name, 'text', 'maxlength="100"', true)}${select('Unidade', 'unit_id', [['', 'Sem unidade'], ...(state.user.units || []).map(u => [u.id, u.name])], r?.unit_id || '')}${field('Capacidade simultânea', 'capacity', r?.capacity || 1, 'number', 'min="1" max="50"', true)}${kind === 'equipment' ? field('Indisponível até (manutenção)', 'maintenance_until', r?.maintenance_until || '', 'date') + field('Próxima manutenção', 'next_maintenance_on', r?.next_maintenance_on || '', 'date') + field('Nota de manutenção', 'maintenance_note', r?.maintenance_note || '', 'text', 'maxlength="300"') : ''}</div>${check('Ativo', 'active', r ? !!Number(r.active) : true)}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(r ? `resources/${r.id}` : 'resources', { body: { ...d, kind, unit_id: d.unit_id || null, maintenance_until: d.maintenance_until || null, next_maintenance_on: d.next_maintenance_on || null, active: f.elements.active.checked } }), async () => { closeModal(); toast('Recurso salvo.'); window.dispatchEvent(new Event('reload-user')); });
}
function templateBody(kind) {
  return { consent: 'TERMO DE CONSENTIMENTO PARA ACOMPANHAMENTO NUTRICIONAL\n\nEu, {{paciente.nome}}, CPF {{paciente.cpf}}, declaro que fui informado(a) sobre o acompanhamento nutricional realizado por {{profissional.nome}} ({{profissional.registro}}), em {{ambiente.nome}}, e sobre o tratamento dos meus dados pessoais.\n\n[Revise este texto com o responsável técnico da clínica.]\n\nData: {{data}}',
    declaration: 'DECLARAÇÃO DE COMPARECIMENTO\n\nDeclaro que {{paciente.nome}} compareceu a consulta nutricional em {{ambiente.nome}} na data de {{data}}.\n\n{{profissional.nome}} · {{profissional.registro}}',
    referral: 'ENCAMINHAMENTO\n\nEncaminho {{paciente.nome}} para avaliação de [especialidade], conforme [motivo].\n\n{{profissional.nome}} · {{profissional.registro}} · {{data}}',
    guidance: 'ORIENTAÇÕES NUTRICIONAIS\n\n{{paciente.nome}}, seguem as orientações combinadas:\n\n[texto]\n\n{{profissional.nome}} · {{profissional.registro}} · {{data}}' }[kind];
}
async function docTemplateForm(id = '') {
  const r = await api('documents/templates'); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const box = modal(t ? 'Editar modelo' : 'Novo modelo de documento', `<form><div class="form-grid">${field('Nome', 'name', t?.name, 'text', 'maxlength="160"', true)}${select('Tipo', 'kind', [['consent', 'Consentimento'], ['guidance', 'Orientação'], ['declaration', 'Declaração'], ['referral', 'Encaminhamento']], t?.kind || 'consent', true)}</div><label class="field full"><span>Texto do modelo *</span><textarea name="body" rows="14" maxlength="30000" required>${h(t?.body || templateBody('consent'))}</textarea><small>Campos disponíveis: ${h(r.placeholders.join(' '))}</small></label>${check('Exige registro de aceite', 'requires_acceptance', t ? !!Number(t.requires_acceptance) : true)}${check('Ativo', 'active', t ? !!Number(t.active) : true)}<p class="small muted">Alterar o texto cria uma nova versão; documentos já emitidos não mudam.</p>${formFoot()}</form>`, true);
  if (!t) box.querySelector('[name=kind]').addEventListener('change', e => { box.querySelector('[name=body]').value = templateBody(e.target.value); });
  formHandler(box, (d, f) => api(t ? `documents/templates/${t.id}` : 'documents/templates', { body: { ...d, requires_acceptance: f.elements.requires_acceptance.checked, active: f.elements.active.checked } }));
}
function memberForm(id = '') {
  const d = state.teamData; const m = d.items.find(x => Number(x.id) === Number(id)) || null; const roles = Object.entries(d.roles); const perms = Object.entries(d.permissions);
  const box = modal(m ? `Gerenciar ${m.name}` : 'Adicionar pessoa', `<form>${m ? `<p class="muted">${h(m.email)}</p>` : `${field('E-mail', 'email', '', 'email', 'maxlength="254"', true)}${field('Nome (se for uma conta nova)', 'name', '', 'text', 'maxlength="100"')}${field('Senha inicial (se for uma conta nova)', 'password', '', 'password', 'minlength="12" maxlength="72" autocomplete="new-password"')}<p class="small muted">Se o e-mail já tiver conta Vortexis, a pessoa recebe um convite e precisa aceitá-lo ao entrar.</p>`}<div class="form-grid">${select('Perfil', 'role', roles, m?.role || 'reception', true)}${m && m.status !== 'invited' ? select('Situação', 'status', [['active', 'Ativo'], ['inactive', 'Inativo']], m.status) : ''}${field('Registro profissional (CRN)', 'professional_registration', m?.professional_registration || '', 'text', 'maxlength="80" placeholder="Ex.: CRN-3 00000"')}</div>${check('Nutricionista que atende (aparece na agenda; acessa prontuários apenas da equipe de cuidado)', 'is_professional', m ? m.is_professional : false)}<details ${m?.custom_permissions ? 'open' : ''}><summary>Personalizar permissões</summary><p class="small muted">O gestor administra a equipe, mas só acessa prontuários se também for nutricionista da equipe de cuidado do paciente.</p>${check('Usar permissões personalizadas', 'custom', !!m?.custom_permissions)}<div class="nu-perms">${perms.map(([k, l]) => check(l, 'perm_' + k.replace('.', '_'), (m?.permissions || d.role_defaults[m?.role || 'reception']).includes(k))).join('')}</div></details>${formFoot()}</form>`, true);
  formHandler(box, (v, f) => { const custom = f.elements.custom.checked; const permissions = custom ? perms.map(([k]) => k).filter(k => f.elements['perm_' + k.replace('.', '_')].checked) : null; const body = { role: v.role, is_professional: f.elements.is_professional.checked, professional_registration: v.professional_registration, permissions }; if (m) { if (v.status) body.status = v.status; return api(`team/${m.id}`, { body }); } return api('team', { body: { ...body, email: v.email, name: v.name, password: v.password } }); }, async r => { closeModal(); toast(r?.message || 'Equipe atualizada.'); window.dispatchEvent(new Event('reload-user')); });
}
async function hoursForm(id) {
  const r = await api('hours', { query: { professional_id: id } }); const days = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
  const row = (s = {}) => `<div class="nu-entry-row">${select('Dia', 'h_day', days.map((d, i) => [i, d]), s.weekday ?? 1)}${field('Início', 'h_start', s.start || '08:00', 'time', '')}${field('Fim', 'h_end', s.end || '18:00', 'time', '')}</div>`;
  const box = modal('Jornada de trabalho', `<p class="muted">Cadastre intervalos por dia. Pausas são os espaços entre intervalos. Sem jornada, a agenda fica livre.</p><form><div data-hours>${r.items.map(row).join('')}</div><button class="btn btn--small" type="button" data-add-hour>+ Intervalo</button>${formFoot()}</form>`, true);
  box.querySelector('[data-add-hour]').addEventListener('click', () => box.querySelector('[data-hours]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const s = [...f.querySelectorAll('[name=h_day]')].map((x, i) => ({ weekday: Number(x.value), start: f.querySelectorAll('[name=h_start]')[i].value, end: f.querySelectorAll('[name=h_end]')[i].value })); return api('hours', { body: { professional_id: Number(id), slots: s } }); });
}
const simple = (title, fields, run) => { const box = modal(title, `<form>${fields}${formFoot()}</form>`); formHandler(box, run, async () => { closeModal(); toast('Salvo.'); window.dispatchEvent(new Event('reload-user')); }); };

export async function action(name, rawId = '', element) {
  const [id, a2, a3, a4] = String(rawId).split('|');
  const map = {
    'agenda-move': () => { const d = state.agendaDate || today(); const step = Number(id); state.agendaDate = state.agendaMode === 'day' ? addDays(d, step) : state.agendaMode === 'week' ? addDays(d, 7 * step) : (() => { const x = new Date(d + 'T12:00Z'); x.setUTCMonth(x.getUTCMonth() + step, 1); return x.toISOString().slice(0, 10); })(); renderView(); },
    'agenda-today': () => { state.agendaDate = today(); renderView(); }, 'agenda-mode': () => { state.agendaMode = id; renderView(); },
    'patient-page': () => { state.patientPage = Number(id); renderView(); },
    'alert-dismiss': () => confirmAction('Dispensar alerta', 'O alerta deixará de aparecer até que a situação mude.', () => api('alerts/dismiss', { body: { key: rawId, state: 'dismissed' } }), { label: 'Dispensar' }),
    'quick-status': async () => { await setStatus(id, a2, a3); closeModal(); toast(`Status: ${labels[a2]}.`); refresh(); },
    'appointment-reopen': () => confirmAction('Reabrir consulta', 'A consulta consumida do pacote é restaurada e comissões pendentes são canceladas. Fica registrado na auditoria.', d => api(`appointments/${id}/reopen`, { body: { reason: d.reason, version: Number(a2) } }), { reason: true, label: 'Reabrir' }),
    'reminder-mark': async () => { await api(`appointments/${id}/reminder`, { body: {} }); closeModal(); toast('Envio registrado.'); },
    'block-remove': () => confirmAction('Remover bloqueio', 'O horário volta a ficar disponível.', () => api(`appointments/${id}/cancel-block`, { body: {} })),
    'patient-archive': () => confirmAction('Arquivar paciente', 'O cadastro sai da lista de ativos. O prontuário é preservado e pode ser restaurado.', () => api(`patients/${id}/archive`, { body: {} }), { label: 'Arquivar' }),
    'patient-restore': async () => { await api(`patients/${id}/restore`, { body: {} }); toast('Cadastro restaurado.'); refresh(); },
    'attachment-upload': () => attachmentUpload(id), 'attachment-view': () => attachmentView(id),
    'attachment-delete': () => confirmAction('Remover anexo', 'O anexo deixa de aparecer no prontuário. A remoção fica registrada na auditoria.', d => api(`attachments/${id}/delete`, { body: { reason: d.reason } }), { reason: true, label: 'Remover' }),
    'document-new': () => documentNew(id), 'report-new': () => reportNew(id), 'report-review': () => reportReview(id),
    'document-open': () => documentOpen(id), 'document-pdf': () => saveDownload(`documents/${id}/pdf`),
    'document-accept': () => { const box = modal('Registrar aceite', `<form>${select('Forma', 'method', [['presencial', 'Aceite presencial'], ['assinatura_fisica', 'Assinatura em via física'], ['outro', 'Outro meio']], 'assinatura_fisica', true)}${field('Observação', 'note', '', 'text', 'maxlength="500"')}<p class="small muted">Este registro não equivale a assinatura digital certificada.</p>${formFoot('Registrar')}</form>`); formHandler(box, d => api(`documents/${id}/accept`, { body: d }), done('Aceite registrado.')); },
    'document-void': () => confirmAction('Anular documento', 'O documento continua no histórico, marcado como anulado.', d => api(`documents/${id}/void`, { body: { reason: d.reason } }), { reason: true, label: 'Anular' }),
    'package-sell': () => packageSell(id), 'package-open': () => packageOpen(id),
    'package-cancel': () => confirmAction('Cancelar pacote', 'Consultas restantes deixam de estar disponíveis. Reembolsos e parcelas devem ser tratados no financeiro.', d => api(`packages/${id}/cancel`, { body: { reason: d.reason, version: Number(a2) } }), { reason: true }),
    'package-extend': () => { const box = modal('Alterar validade', `<form>${field('Nova validade', 'expires_on', a3 || '', 'date')}${area('Motivo *', 'reason', '', 'minlength="5" maxlength="500" required')}${formFoot()}</form>`); formHandler(box, d => api(`packages/${id}/extend`, { body: { ...d, expires_on: d.expires_on || null, version: Number(a2) } })); },
    'receivable-new': () => receivableForm(id, a2 || '', a3 || ''), 'receivable-open': () => receivableOpen(id), 'payment-new': () => paymentForm(id),
    'receivable-cancel': () => confirmAction('Cancelar cobrança', 'A cobrança fica registrada como cancelada.', d => api(`finance/receivables/${id}/cancel`, { body: { reason: d.reason } }), { reason: true }),
    'payment-reverse': () => confirmAction('Estornar pagamento', 'O pagamento não é excluído: fica marcado como estornado e o saldo volta a ficar em aberto.', async d => { const r = await api(`finance/payments/${id}/reverse`, { body: { reason: d.reason } }); if (r.paid_commissions_to_review) toast('Há comissão já repassada ligada a este pagamento: revise manualmente.', true); }, { reason: true, label: 'Estornar' }),
    'payment-reconcile': async () => { await api(`finance/payments/${id}/reconcile`, { body: {} }); toast('Pagamento conciliado.'); refresh(); },
    'expense-new': () => expenseForm(rawId), 'expense-pay': () => { const box = modal('Pagar despesa', `<form>${field('Data do pagamento', 'paid_on', today(), 'date', `max="${today()}"`, true)}${select('Forma', 'method', methodOptions(), 'pix', true)}${formFoot('Confirmar pagamento')}</form>`); formHandler(box, d => api(`finance/expenses/${id}/pay`, { body: d }), done('Despesa paga.')); },
    'expense-cancel': () => confirmAction('Cancelar despesa', 'A despesa fica registrada como cancelada.', d => api(`finance/expenses/${id}/cancel`, { body: { reason: d.reason } }), { reason: true }),
    'commission-rule-new': async () => { const list = await services(); const box = modal('Nova regra de comissão', `<form><div class="form-grid">${select('Nutricionista', 'professional_id', proOptions(), '', true)}${select('Tipo de consulta', 'service_id', svcOptions(list, 'Todos os tipos'), '')}${select('Tipo', 'kind', [['percent', 'Percentual (%)'], ['fixed', 'Valor fixo (R$)']], 'percent', true)}${field('Valor', 'value', '', 'text', 'inputmode="decimal"', true)}${select('Reconhecer', 'basis', [['completion', 'Na conclusão da consulta'], ['receipt', 'No recebimento do pagamento']], 'completion', true)}</div><p class="small muted">Comissões já calculadas não mudam quando a regra é alterada.</p>${formFoot()}</form>`); formHandler(box, d => api('commissions/rules', { body: { ...d, service_id: d.service_id || null } })); },
    'commission-rule-off': () => confirmAction('Desativar regra', 'Novas comissões deixam de ser geradas por esta regra.', () => api(`commissions/rules/${id}/deactivate`, { body: {} })),
    'supplier-new': () => { const box = modal('Novo fornecedor', `<form>${field('Nome', 'name', '', 'text', 'maxlength="160"', true)}${field('Contato', 'contact', '', 'text', 'maxlength="250"')}${formFoot()}</form>`); formHandler(box, d => api('finance/suppliers', { body: d })); },
    'doc-template-new': () => docTemplateForm(), 'doc-template-edit': () => docTemplateForm(id),
    'report-export': () => { const p = state.reportPeriod || { from: today().slice(0, 8) + '01', to: today(), professional_id: '' }; return saveDownload(`reports/${state.reportType}`, { ...p, format: id }); },
    'member-new': () => memberForm(), 'member-edit': () => memberForm(id), 'hours-edit': () => hoursForm(id),
    'unit-new': () => simple('Nova unidade', field('Nome', 'name', '', 'text', 'maxlength="100"', true), d => api('units', { body: d })),
    'unit-toggle': async () => { await api(`units/${id}`, { body: { name: a3, active: a2 !== '1' } }); window.dispatchEvent(new Event('reload-user')); },
    'resource-new': () => resourceForm(id), 'resource-edit': () => resourceForm('', id),
    'profile-edit': () => simple('Seu nome', field('Nome', 'name', state.user.name, 'text', 'maxlength="100"', true), d => api('account/profile', { body: d })),
    'password-edit': () => { const box = modal('Alterar senha', `<form>${field('Senha atual', 'current_password', '', 'password', 'autocomplete="current-password"', true)}${field('Nova senha', 'password', '', 'password', 'autocomplete="new-password" minlength="12" maxlength="72"', true)}<p class="small muted">Suas outras sessões serão encerradas.</p>${formFoot()}</form>`); formHandler(box, d => api('account/password', { body: d }), done('Senha alterada.')); },
    'appointment-new': () => appointmentForm(rawId), 'block-new': () => blockForm(), 'appointment-open': () => appointmentOpen(id),
    'appointment-complete': () => completeForm(id), 'appointment-cancel': () => cancelForm(id, a2, a3),
    'appointment-reschedule': () => rescheduleForm(), 'appointment-edit': () => editAppointment(), 'appointment-reminder': () => reminder(id),
    'patient-new': () => patientForm(), 'patient-edit': () => patientForm(state.currentPatient),
    'consent-new': () => consentForm(id, a2 || ''), 'consent-revoke': () => confirmAction('Revogar consentimento', 'A revogação fica registrada com data e autoria.', () => api(`consents/${id}/revoke`, { body: {} }), { label: 'Revogar' }),
    'care-add': () => careAdd(id), 'care-remove': () => confirmAction('Remover da equipe de cuidado', 'O nutricionista deixa de acessar o prontuário deste paciente. Registros feitos por ele são preservados.', () => api(`patients/${id}/care-team`, { body: { professional_id: Number(a2), op: 'remove' } }), { label: 'Remover' }),
    'record-new': () => recordForm(id, a2 || 'consultation', a3 || ''), 'record-open': () => recordOpen(id), 'record-edit': () => recordForm(state.openRecord.patient_id, '', '', state.openRecord),
    'record-finalize': () => confirmAction('Finalizar registro', 'Depois de finalizado, o registro só aceita retificações com motivo e histórico. Campos obrigatórios do modelo são verificados.', () => api(`records/${id}/finalize`, { body: { version: state.openRecord.version } }), { label: 'Finalizar' }),
    'record-revision': async () => { const r = await api(`records/${id}/revisions/${a2}`); modal(`Versão ${r.version} · ${datetime(r.created_at)}`, `<p class="small muted">${h(r.reason)}</p>${recordBody({ ...state.openRecord, content: r.content })}`, true); },
    'record-pdf': () => saveDownload('record/pdf', { patient_id: id }),
    'assessment-new': () => assessmentForm(id), 'assessment-open': () => assessmentOpen(id), 'assessment-edit': () => assessmentForm(state.openAssessment.patient_id, state.openAssessment),
    'assessment-finalize': () => confirmAction('Finalizar avaliação', 'Depois de finalizada, a avaliação só aceita correções auditadas, com motivo. Apenas avaliações finalizadas entram nos gráficos.', () => api(`assessments/${id}/finalize`, { body: { version: state.openAssessment.version } }), { label: 'Finalizar' }),
    'assessment-revision': async () => { const r = await api(`assessments/${id}/revisions/${a2}`); const cat = await catalog(); modal(`Avaliação · versão ${r.version}`, `<p class="small muted">${h(r.reason)} · ${h(datetime(r.created_at))}</p>${table(['Medida', 'Valor'], Object.entries(r.content.measures).map(([k, m]) => `<tr><td>${h(cat.measures[k]?.label || k)}</td><td>${h(fmt(m.value, 2))} ${h(m.unit)}</td></tr>`))}`, true); },
    'goal-new': () => goalForm(id), 'goal-edit': () => goalForm('', (state.goalsData || []).find(g => Number(g.id) === Number(id))),
    'lab-new': () => labForm(id), 'lab-edit': () => { const l = (state.labsData || []).find(x => Number(x.id) === Number(id)); const box = modal('Exame', `<p>${h(l.exam)} · ${h(dateLabel(l.collected_on))}</p><div class="actions">${button('Corrigir dados', 'lab-correct', l.id, 'btn btn--primary')}${button('Anular registro', 'lab-void', l.id, 'btn btn--danger')}</div>`); return box; },
    'lab-correct': () => labForm('', (state.labsData || []).find(x => Number(x.id) === Number(id))),
    'lab-void': () => confirmAction('Anular exame', 'O registro continua no histórico, marcado como anulado.', d => api(`labs/${id}/void`, { body: { reason: d.reason } }), { reason: true, label: 'Anular' }),
    'foodrec-new': () => foodRecordForm(id, a2),
    'food-new': () => foodForm(), 'food-edit': () => foodForm(id), 'food-import': () => foodImport(), 'food-page': () => { state.foodPage = Number(id); renderView(); },
    'recipe-new': () => recipeForm(), 'recipe-edit': () => recipeForm(id), 'recipe-open': () => recipeOpen(id),
    'plan-new': () => planNew(id), 'plan-new-template': () => planNew('', true), 'plan-from-template': () => planFromTemplate(id), 'plan-open': () => { closeModal(); location.hash = `plano/${id}`; },
    'plan-duplicate': () => planDuplicate(id), 'plan-version': () => planVersion(id, a2), 'plan-shopping': () => planShopping(id),
    'plan-pdf': () => saveDownload(`meal-plans/${id}/pdf`, a2 ? { version: a2 } : {}),
    'plan-archive': () => confirmAction('Arquivar plano', 'O plano deixa de ser editado. Versões publicadas continuam no histórico.', () => api(`meal-plans/${id}/archive`, { body: { draft_version: state.planData.draft_version } }), { label: 'Arquivar' }),
    'portal-invite': () => portalInvite(id), 'portal-answer': () => portalAnswer(id),
    'portal-revoke': () => confirmAction('Revogar acesso ao portal', 'O paciente deixa de acessar o portal imediatamente. Os registros enviados ficam preservados.', () => api(`patients/${id}/portal/revoke`, { body: {} }), { label: 'Revogar' }),
    'attachment-view': () => attachmentView(id), 'report-new': () => reportNew(id), 'report-review': () => reportReview(id), 'document-pdf': () => saveDownload(`documents/${id}/pdf`),
    'package-open': () => packageOpen(id), 'receivable-open': () => receivableOpen(id), 'payment-new': () => paymentForm(id),
    'expense-pay': () => { const box = modal('Pagar despesa', `<form>${field('Data do pagamento', 'paid_on', today(), 'date', `max="${today()}"`, true)}${select('Forma', 'method', methodOptions(), 'pix', true)}${formFoot('Confirmar pagamento')}</form>`); formHandler(box, d => api(`finance/expenses/${id}/pay`, { body: d }), done('Despesa paga.')); },
    'service-new': () => serviceForm(), 'service-edit': () => serviceForm(id), 'pkgplan-new': () => pkgPlanForm(), 'pkgplan-edit': () => pkgPlanForm(id),
    'doc-template-edit': () => docTemplateForm(id), 'anamnesis-template-new': () => anamnesisTemplateForm(), 'anamnesis-template-edit': () => anamnesisTemplateForm(id),
    'member-edit': () => memberForm(id), 'hours-edit': () => hoursForm(id), 'resource-edit': () => resourceForm('', id),
  };
  if (!map[name]) throw new Error('Ação indisponível.');
  return map[name]();
}

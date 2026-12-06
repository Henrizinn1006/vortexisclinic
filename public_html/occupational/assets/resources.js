import { CONTEXTS, SOURCES, contextLabel, state, api, h, today, addDays, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, head, unitOptions } from './core.js';

// Vortexis Occupational: recursos terapêuticos (salas, equipamentos, materiais e tecnologias assistivas) com disponibilidade,
// higienização, manutenção, incidentes, reservas por atendimento e empréstimos; plano de adaptação ambiental e de rotina.
// O sistema registra uso e disponibilidade; não recomenda dispositivos nem adaptações.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const KINDS = [['room', 'Sala'], ['equipment', 'Equipamento'], ['material', 'Material terapêutico'], ['assistive', 'Tecnologia assistiva']];
const kindLabel = k => (KINDS.find(x => x[0] === k) || [k, k])[1];
const CONDITION = [['ok', 'Em ordem'], ['needs_hygiene', 'Precisa de higienização'], ['damaged', 'Com dano / incidente']];

// ---------- Página Recursos ----------
export async function recursosPage() {
  const kind = state.resourceKind || ''; const [r, loans] = await Promise.all([api('resources', { query: { kind } }), api('loans')]);
  state.resourceList = r.items;
  state.afterRender = view => { const f = view.querySelector('#resource-kind'); f?.addEventListener('change', () => { state.resourceKind = f.elements.kind.value; refresh(); }); };
  const row = x => `<tr><td><strong>${h(x.name)}</strong><small>${h(kindLabel(x.kind))}${x.location ? ' · ' + h(x.location) : ''}${x.unit_name ? ' · ' + h(x.unit_name) : ''}</small></td><td>${Number(x.capacity)}${Number(x.loanable) ? `<small>emprestável · ${Number(x.on_loan)} emprestado(s)${Number(x.overdue) ? ` · <strong>${Number(x.overdue)} em atraso</strong>` : ''}</small>` : ''}</td><td>${badge(x.availability)}${x.maintenance_until ? `<small>até ${h(dateLabel(x.maintenance_until))}</small>` : x.next_maintenance_on ? `<small>próxima manutenção ${h(dateLabel(x.next_maintenance_on))}</small>` : ''}</td><td>${x.last_hygiene_at ? h(datetime(x.last_hygiene_at)) : '—'}<small>${h(x.hygiene_rule || '')}</small></td><td>${badge(Number(x.active) ? 'active' : 'inactive')}</td><td><div class="actions">${button('Abrir', 'resource-open', x.id, 'btn btn--small')}${Number(x.loanable) && x.availability === 'available' ? button('Emprestar', 'loan-new', `${x.id}|`, 'btn btn--small btn--text') : ''}</div></td></tr>`;
  return head('Recursos', 'Salas, equipamentos, materiais e tecnologias assistivas: localização, disponibilidade, higienização, manutenção, reservas por sessão e empréstimos. Conflitos são verificados no servidor.', `${button('+ Recurso', 'resource-new', '', 'btn btn--primary')}`) +
    `<form class="filters" id="resource-kind">${select('Tipo', 'kind', [['', 'Todos'], ...KINDS], kind)}</form>` +
    panel(`${r.items.length} recurso(s)`, r.items.length ? table(['Recurso', 'Quantidade', 'Disponibilidade', 'Última higienização', 'Situação', ''], r.items.map(row)) : empty('Nenhum recurso cadastrado.', 'Cadastre salas, equipamentos, materiais e tecnologias assistivas para reservar nas sessões e controlar empréstimos.')) +
    panel(`Empréstimos em aberto (${loans.items.length})`, loans.items.length ? loanTable(loans.items, true) : '<p class="panel__body muted">Nenhum empréstimo em aberto.</p>');
}
const loanTable = (items, withPatient) => table([...(withPatient ? ['Paciente'] : []), 'Recurso', 'Qtde', 'Período', 'Situação', ''], items.map(l => `<tr>${withPatient ? `<td><a class="table-link" href="#paciente/${Number(l.patient_id)}/emprestimos">${h(l.patient_name)}</a></td>` : ''}<td>${h(l.resource_name)}<small>${h(kindLabel(l.kind))}${l.condition_out ? ' · saída: ' + h(l.condition_out) : ''}</small></td><td>${Number(l.quantity)}</td><td>${h(dateLabel(l.loaned_on))} a ${h(dateLabel(l.due_on))}${Number(l.overdue) ? ' <span class="badge badge--overdue">atrasado</span>' : ''}${l.returned_on ? `<small>devolvido ${h(dateLabel(l.returned_on))}${l.condition_in ? ' · ' + h(l.condition_in) : ''}</small>` : ''}</td><td>${badge(l.status)}</td><td>${l.status === 'open' && can('resources.manage') ? `<div class="actions">${button('Devolver', 'loan-return', l.id, 'btn btn--small')}${button('Extravio', 'loan-lost', l.id, 'btn btn--small btn--text')}</div>` : ''}</td></tr>`));
function resourceForm(id = '') {
  const x = id ? state.openResource : null;
  const box = modal(x ? `Editar: ${x.name}` : 'Novo recurso', `<form><div class="form-grid">${x ? `<p class="full">${h(kindLabel(x.kind))}</p>` : select('Tipo', 'kind', KINDS, state.resourceKind || 'material', true)}${field('Nome', 'name', x?.name, 'text', 'maxlength="100"', true)}${field('Quantidade / capacidade', 'capacity', x?.capacity || 1, 'number', 'min="1" max="50"', true)}${field('Localização', 'location', x?.location, 'text', 'maxlength="160" placeholder="Ex.: armário 2, sala de integração"')}${(state.user.units || []).length ? select('Unidade', 'unit_id', unitOptions('Sem unidade'), x?.unit_id || '') : ''}${field('Regra de higienização', 'hygiene_rule', x?.hygiene_rule, 'text', 'maxlength="300" placeholder="Ex.: higienizar após cada uso"')}${field('Próxima manutenção', 'next_maintenance_on', x?.next_maintenance_on || '', 'date')}</div>${area('Descrição', 'description', x?.description || '', 'maxlength="500" rows="2"')}${check('Disponível para empréstimo ao paciente', 'loanable', x ? !!Number(x.loanable) : false)}${x ? check('Ativo', 'active', !!Number(x.active)) : ''}<p class="small muted">Disponibilidade (manutenção, higienização, indisponível) é alterada pelos registros do recurso, com histórico.</p>${formFoot()}</form>`);
  formHandler(box, (d, f) => api(x ? `resources/${x.id}` : 'resources', { body: { ...d, kind: x?.kind || d.kind, loanable: f.elements.loanable.checked, active: x ? f.elements.active.checked : true, version: x?.version, maintenance_until: x?.maintenance_until || null, maintenance_note: x?.maintenance_note || '' } }), async () => { closeModal(); toast('Recurso salvo.'); refresh(); });
}
async function resourceOpen(id) {
  const r = await api(`resources/${id}`); state.openResource = r;
  const ev = r.events.length ? table(['Data', 'Registro', 'Observação', 'Pessoa'], r.events.map(e => `<tr><td>${h(datetime(e.created_at))}</td><td>${h(r.event_kinds[e.kind])}</td><td>${h(e.note)}</td><td>${h(e.actor_name)}</td></tr>`)) : '<p class="muted">Sem registros.</p>';
  const res = r.reservations.length ? table(['Horário', 'Qtde', 'Situação', 'Profissional'], r.reservations.map(x => `<tr><td>${h(datetime(x.start_at))}</td><td>${Number(x.quantity)}</td><td>${badge(x.status)}</td><td>${h(x.professional_name || '—')}</td></tr>`)) : '<p class="muted">Sem reservas próximas.</p>';
  modal(`${r.kind_label}: ${r.name}`, `<p class="small muted">${badge(r.availability)} · ${Number(r.capacity)} unidade(s)${r.location ? ' · ' + h(r.location) : ''}${Number(r.loanable) ? ' · emprestável' : ''}</p>${r.description ? `<p class="record-text">${h(r.description)}</p>` : ''}
    <div class="actions oc-modal-actions">${button('Editar', 'resource-edit', r.id)}${r.availability !== 'available' ? button('Liberar para uso', 'resource-event', `${r.id}|available`, 'btn btn--primary') : ''}${button('Higienização feita', 'resource-event', `${r.id}|hygiene`)}${button('Manutenção', 'resource-event', `${r.id}|maintenance`)}${button('Incidente', 'resource-event', `${r.id}|incident`)}${r.availability === 'available' ? button('Marcar indisponível', 'resource-event', `${r.id}|unavailable`, 'btn btn--text') : ''}${Number(r.loanable) && r.availability === 'available' ? button('Emprestar', 'loan-new', `${r.id}|`) : ''}</div>
    <h3>Próximas reservas</h3>${res}${r.loans.length ? `<h3>Empréstimos</h3>${loanTable(r.loans.map(l => ({ ...l, resource_name: r.name, kind: r.kind })), true)}` : ''}<h3>Histórico</h3>${ev}`, true);
}
function resourceEvent(id, kind) {
  const titles = { available: 'Liberar recurso para uso', hygiene: 'Registrar higienização', maintenance: 'Registrar manutenção', incident: 'Registrar incidente', unavailable: 'Marcar como indisponível' };
  const box = modal(titles[kind], `<form>${kind === 'maintenance' ? field('Indisponível até', 'until', addDays(today(), 7), 'date') : ''}${area(kind === 'incident' || kind === 'unavailable' ? 'Descrição *' : 'Observação', 'note', '', `maxlength="500" rows="3" ${kind === 'incident' || kind === 'unavailable' ? 'minlength="5" required' : ''}`)}${kind === 'incident' ? check('Tirar o recurso de uso até a liberação', 'make_unavailable', true) : ''}${formFoot('Registrar')}</form>`);
  formHandler(box, (d, f) => api(`resources/${id}/events`, { body: { ...d, kind, make_unavailable: !!f.elements.make_unavailable?.checked } }), async () => { closeModal(); toast('Registro salvo.'); refresh(); await resourceOpen(id); });
}
async function loanForm(resourceId, patientId) {
  const list = resourceId ? null : (await api('resources')).items.filter(x => Number(x.loanable) && Number(x.active) && x.availability === 'available');
  let patients = [];
  if (!patientId) patients = (await api('patients', { query: { status: 'active' } })).items;
  if (list && !list.length) return modal('Novo empréstimo', '<p>Nenhum recurso emprestável disponível. Marque recursos como emprestáveis em Recursos.</p>');
  const box = modal('Novo empréstimo', `<form><div class="form-grid">${resourceId ? '' : select('Recurso', 'resource_id', list.map(x => [x.id, `${x.name} · ${kindLabel(x.kind)}`]), list[0].id, true)}${patientId ? '' : select('Paciente', 'patient_id', patients.map(p => [p.id, p.name]), patients[0]?.id || '', true)}${field('Quantidade', 'quantity', 1, 'number', 'min="1" max="50"', true)}${field('Data do empréstimo', 'loaned_on', today(), 'date', `max="${today()}"`, true)}${field('Devolução prevista', 'due_on', addDays(today(), 14), 'date', '', true)}</div>${field('Condição na saída', 'condition_out', '', 'text', 'maxlength="300"')}<p class="small muted">O recurso fica indisponível para reservas no período. Empréstimo não é indicação de dispositivo: a decisão é do terapeuta.</p>${formFoot('Registrar empréstimo')}</form>`);
  formHandler(box, d => api('loans', { body: { ...d, resource_id: resourceId || d.resource_id, patient_id: patientId || d.patient_id } }), async () => { closeModal(); toast('Empréstimo registrado.'); refresh(); });
}
function loanReturn(id) {
  const box = modal('Registrar devolução', `<form><div class="form-grid">${field('Data da devolução', 'returned_on', today(), 'date', `max="${today()}"`, true)}${select('Condição', 'condition', CONDITION, 'ok', true)}</div>${field('Observação da condição', 'condition_in', '', 'text', 'maxlength="300"')}<p class="small muted">Se precisar de higienização ou tiver dano, o recurso sai de uso até ser liberado.</p>${formFoot('Registrar')}</form>`);
  formHandler(box, d => api(`loans/${id}/return`, { body: d }));
}

// ---------- Reservas do atendimento (chamado pelo detalhe do agendamento) ----------
export async function reservationsBlock(appointment) {
  if (!can('schedule.read')) return '';
  const r = await api('reservations', { query: { appointment_id: appointment.id } });
  const open = ['scheduled', 'confirmed', 'in_progress'].includes(appointment.status);
  const rows = r.items.map(x => `<li>${h(x.name)} <small>${h(kindLabel(x.kind))}${x.location ? ' · ' + h(x.location) : ''} · ${Number(x.quantity)} un. · ${h(labels[x.status])}${x.return_note ? ' · ' + h(x.return_note) : ''}</small>${x.status === 'reserved' ? ` ${button('Devolver', 'reservation-return', x.id, 'btn btn--small btn--text')}${open ? button('Cancelar', 'reservation-cancel', x.id, 'btn btn--small btn--text') : ''}` : ''}</li>`).join('');
  return `<h3>Recursos reservados</h3>${rows ? `<ul class="oc-team">${rows}</ul>` : '<p class="muted small">Nenhum recurso reservado.</p>'}${open && (can('schedule.write') || can('resources.manage')) ? button('+ Reservar recurso', 'reservation-new', appointment.id, 'btn btn--small') : ''}`;
}
async function reservationForm(appointmentId) {
  const list = (await api('resources')).items.filter(x => x.kind !== 'room' && Number(x.active));
  if (!list.length) return modal('Reservar recurso', '<p>Nenhum equipamento, material ou tecnologia assistiva cadastrado.</p><a class="btn btn--primary" href="#recursos">Cadastrar recursos</a>');
  const box = modal('Reservar recurso para o atendimento', `<form><div class="form-grid">${select('Recurso', 'resource_id', list.map(x => [x.id, `${x.name} · ${kindLabel(x.kind)}${x.availability !== 'available' ? ' · ' + labels[x.availability].toLowerCase() : ''}`]), list[0].id, true)}${field('Quantidade', 'quantity', 1, 'number', 'min="1" max="50"', true)}</div><p class="small muted">A reserva vale para o horário do atendimento e acompanha remarcações. Conflitos com outras reservas, empréstimos, manutenção e higienização são verificados no servidor.</p>${formFoot('Reservar')}</form>`);
  formHandler(box, d => api('reservations', { body: { ...d, appointment_id: Number(appointmentId) } }), async () => { closeModal(); toast('Recurso reservado.'); window.dispatchEvent(new CustomEvent('reopen-appointment', { detail: appointmentId })); });
}
function reservationReturn(id) {
  const box = modal('Devolver recurso da sessão', `<form>${select('Condição', 'condition', CONDITION, 'ok', true)}${field('Observação', 'note', '', 'text', 'maxlength="300"')}${formFoot('Registrar devolução')}</form>`);
  formHandler(box, d => api(`reservations/${id}/return`, { body: d }), async () => { closeModal(); toast('Devolução registrada.'); refresh(); if (state.openAppointment) window.dispatchEvent(new CustomEvent('reopen-appointment', { detail: state.openAppointment.id })); });
}

// ---------- Ficha do paciente: empréstimos e adaptações ----------
export async function loansTab(patientId) {
  const r = await api('loans', { query: { patient_id: patientId } });
  return panel('Empréstimos de recursos', r.items.length ? loanTable(r.items, false) : empty('Nenhum empréstimo.', 'Recursos emprestados ao paciente, com prazo de devolução e condição.'), can('resources.manage') ? button('+ Empréstimo', 'loan-new', `|${patientId}`, 'btn btn--small btn--primary') : '');
}
export async function adaptationsTab(patientId, writer) {
  const r = await api('adaptations', { query: { patient_id: patientId } }); state.adaptations = r.items;
  return `<div class="notice notice--neutral">Plano de adaptação ambiental e de rotina: barreiras observadas, adaptações propostas por você, responsável pela implementação, contexto, prazo e resultado. Nada é recomendado automaticamente.</div>` +
    panel('Adaptações', r.items.length ? table(['Barreira e adaptação', 'Contexto', 'Responsável e prazo', 'Situação', ''], r.items.map(a => `<tr><td><strong>${h(a.proposal)}</strong><small>Barreira: ${h(a.barrier)} · ${h(r.sources[a.source] || '')}</small>${a.resource_name ? `<small>Recurso: ${h(a.resource_name)}</small>` : ''}${a.result ? `<small>Resultado: ${h(a.result)}</small>` : ''}${a.assistive_use ? `<small>Uso do recurso: ${h(a.assistive_use)}</small>` : ''}</td><td>${h(a.context_label)}</td><td>${h(a.responsible)}<small>${a.due_on ? 'até ' + h(dateLabel(a.due_on)) : 'sem prazo'}${a.due_on && a.due_on < today() && ['planned', 'in_progress'].includes(a.status) ? ' · <strong>vencido</strong>' : ''}</small></td><td>${badge(a.status)}<small>v${a.version} · ${h(a.professional_name)}</small></td><td>${writer && ['planned', 'in_progress'].includes(a.status) ? button('Atualizar', 'adaptation-edit', a.id, 'btn btn--small') : ''}</td></tr>`)) : empty('Nenhuma adaptação registrada.'), writer ? button('+ Adaptação', 'adaptation-new', patientId, 'btn btn--small btn--primary') : '');
}
async function adaptationForm(patientId, id = '') {
  const a = id ? state.adaptations.find(x => Number(x.id) === Number(id)) : null;
  const res = (await api('resources')).items.filter(x => ['assistive', 'equipment', 'material'].includes(x.kind));
  const box = modal(a ? 'Atualizar adaptação' : 'Nova adaptação', `<form><div class="form-grid">${select('Contexto', 'context', CONTEXTS, a?.context || 'domiciliar', true)}${field('Responsável pela implementação', 'responsible', a?.responsible, 'text', 'maxlength="160" placeholder="Ex.: família, escola, paciente"', true)}${field('Prazo', 'due_on', a?.due_on || '', 'date')}${select('Situação', 'status', [['planned', 'Planejada'], ['in_progress', 'Em implementação'], ['done', 'Concluída'], ['discarded', 'Descartada']], a?.status || 'planned', true)}${select('Origem da barreira', 'source', SOURCES, a?.source || 'observation')}${select('Recurso assistivo acompanhado (opcional)', 'resource_id', [['', 'Nenhum'], ...res.map(x => [x.id, `${x.name} · ${kindLabel(x.kind)}`])], a?.resource_id || '')}</div>${area('Barreira observada *', 'barrier', a?.barrier || '', 'minlength="3" maxlength="2000" rows="2" required')}${area('Adaptação proposta pelo terapeuta *', 'proposal', a?.proposal || '', 'minlength="3" maxlength="2000" rows="2" required')}${area('Resultado', 'result', a?.result || '', 'maxlength="2000" rows="2"')}${area('Acompanhamento do uso do recurso', 'assistive_use', a?.assistive_use || '', 'maxlength="2000" rows="2"')}${a ? field('Motivo da atualização', 'reason', '', 'text', 'maxlength="300"') : ''}<p class="small muted">Concluir exige o resultado; descartar exige o motivo. A versão anterior fica guardada.</p>${formFoot()}</form>`, true);
  formHandler(box, d => api(a ? `adaptations/${a.id}` : 'adaptations', { body: { ...d, patient_id: Number(patientId), resource_id: d.resource_id || null, due_on: d.due_on || null, version: a?.version } }));
}

export function resourceActions(id, a2) {
  return {
    'resource-new': () => resourceForm(), 'resource-open': () => resourceOpen(id), 'resource-edit': () => resourceForm(id), 'resource-event': () => resourceEvent(id, a2),
    'loan-new': () => loanForm(id || '', a2 || ''), 'loan-return': () => loanReturn(id),
    'loan-lost': () => confirmAction('Registrar extravio', 'O empréstimo é encerrado como extraviado e a quantidade do recurso é reduzida. A ocorrência fica no histórico do recurso.', d => api(`loans/${id}/lost`, { body: { note: d.reason } }), { reason: true, label: 'Registrar extravio' }),
    'reservation-new': () => reservationForm(id), 'reservation-return': () => reservationReturn(id),
    'reservation-cancel': () => confirmAction('Cancelar reserva', 'O recurso volta a ficar disponível neste horário.', async () => { await api(`reservations/${id}/cancel`, { body: {} }); if (state.openAppointment) setTimeout(() => window.dispatchEvent(new CustomEvent('reopen-appointment', { detail: state.openAppointment.id })), 50); }, { label: 'Cancelar reserva' }),
    'adaptation-new': () => adaptationForm(id), 'adaptation-edit': () => adaptationForm(state.currentPatient.id, id),
  };
}

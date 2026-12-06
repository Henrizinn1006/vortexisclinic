import { state, api, h, today, addDays, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, head, unitOptions } from './core.js';

// Vortexis Vet: salas e equipamentos com disponibilidade, higienização, manutenção, incidentes e reservas por atendimento.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const KINDS = [['room', 'Sala / consultório'], ['equipment', 'Equipamento']];
const kindLabel = k => (KINDS.find(x => x[0] === k) || [k, k])[1];
const CONDITION = [['ok', 'Em ordem'], ['needs_hygiene', 'Precisa de higienização'], ['damaged', 'Com dano / incidente']];

// ---------- Página Recursos ----------
export async function recursosPage() {
  const kind = state.resourceKind || ''; const r = await api('resources', { query: { kind } });
  state.resourceList = r.items;
  state.afterRender = view => { const f = view.querySelector('#resource-kind'); f?.addEventListener('change', () => { state.resourceKind = f.elements.kind.value; refresh(); }); };
  const row = x => `<tr><td><strong>${h(x.name)}</strong><small>${h(kindLabel(x.kind))}${x.location ? ' · ' + h(x.location) : ''}${x.unit_name ? ' · ' + h(x.unit_name) : ''}</small></td><td>${Number(x.capacity)}</td><td>${badge(x.availability)}${x.maintenance_until ? `<small>até ${h(dateLabel(x.maintenance_until))}</small>` : x.next_maintenance_on ? `<small>próxima manutenção ${h(dateLabel(x.next_maintenance_on))}</small>` : ''}</td><td>${x.last_hygiene_at ? h(datetime(x.last_hygiene_at)) : '—'}<small>${h(x.hygiene_rule || '')}</small></td><td>${badge(Number(x.active) ? 'active' : 'inactive')}</td><td><div class="actions">${button('Abrir', 'resource-open', x.id, 'btn btn--small')}</div></td></tr>`;
  return head('Salas e equipamentos', 'Localização, disponibilidade, higienização, manutenção e reservas por atendimento. Conflitos são verificados no servidor.', `${button('+ Recurso', 'resource-new', '', 'btn btn--primary')}`) +
    `<form class="filters" id="resource-kind">${select('Tipo', 'kind', [['', 'Todos'], ...KINDS], kind)}</form>` +
    panel(`${r.items.length} recurso(s)`, r.items.length ? table(['Recurso', 'Quantidade', 'Disponibilidade', 'Última higienização', 'Situação', ''], r.items.map(row)) : empty('Nenhum recurso cadastrado.', 'Cadastre salas e equipamentos para reservar nos atendimentos.'));
}
function resourceForm(id = '') {
  const x = id ? state.openResource : null;
  const box = modal(x ? `Editar: ${x.name}` : 'Novo recurso', `<form><div class="form-grid">${x ? `<p class="full">${h(kindLabel(x.kind))}</p>` : select('Tipo', 'kind', KINDS, state.resourceKind || 'room', true)}${field('Nome', 'name', x?.name, 'text', 'maxlength="100"', true)}${field('Quantidade / capacidade', 'capacity', x?.capacity || 1, 'number', 'min="1" max="50"', true)}${field('Localização', 'location', x?.location, 'text', 'maxlength="160" placeholder="Ex.: 2º andar, sala 3"')}${(state.user.units || []).length ? select('Unidade', 'unit_id', unitOptions('Sem unidade'), x?.unit_id || '') : ''}${field('Regra de higienização', 'hygiene_rule', x?.hygiene_rule, 'text', 'maxlength="300" placeholder="Ex.: higienizar após cada uso"')}${field('Próxima manutenção', 'next_maintenance_on', x?.next_maintenance_on || '', 'date')}</div>${area('Descrição', 'description', x?.description || '', 'maxlength="500" rows="2"')}${x ? check('Ativo', 'active', !!Number(x.active)) : ''}<p class="small muted">Disponibilidade (manutenção, higienização, indisponível) é alterada pelos registros do recurso, com histórico.</p>${formFoot()}</form>`);
  formHandler(box, (d, f) => api(x ? `resources/${x.id}` : 'resources', { body: { ...d, kind: x?.kind || d.kind, active: x ? f.elements.active.checked : true, version: x?.version, maintenance_until: x?.maintenance_until || null, maintenance_note: x?.maintenance_note || '' } }), async () => { closeModal(); toast('Recurso salvo.'); refresh(); });
}
async function resourceOpen(id) {
  const r = await api(`resources/${id}`); state.openResource = r;
  const ev = r.events.length ? table(['Data', 'Registro', 'Observação', 'Pessoa'], r.events.map(e => `<tr><td>${h(datetime(e.created_at))}</td><td>${h(r.event_kinds[e.kind])}</td><td>${h(e.note)}</td><td>${h(e.actor_name)}</td></tr>`)) : '<p class="muted">Sem registros.</p>';
  const res = r.reservations.length ? table(['Horário', 'Qtde', 'Situação', 'Profissional'], r.reservations.map(x => `<tr><td>${h(datetime(x.start_at))}</td><td>${Number(x.quantity)}</td><td>${badge(x.status)}</td><td>${h(x.professional_name || '—')}</td></tr>`)) : '<p class="muted">Sem reservas próximas.</p>';
  modal(`${r.kind_label}: ${r.name}`, `<p class="small muted">${badge(r.availability)} · ${Number(r.capacity)} unidade(s)${r.location ? ' · ' + h(r.location) : ''}</p>${r.description ? `<p class="record-text">${h(r.description)}</p>` : ''}
    <div class="actions oc-modal-actions">${button('Editar', 'resource-edit', r.id)}${r.availability !== 'available' ? button('Liberar para uso', 'resource-event', `${r.id}|available`, 'btn btn--primary') : ''}${button('Higienização feita', 'resource-event', `${r.id}|hygiene`)}${button('Manutenção', 'resource-event', `${r.id}|maintenance`)}${button('Incidente', 'resource-event', `${r.id}|incident`)}${r.availability === 'available' ? button('Marcar indisponível', 'resource-event', `${r.id}|unavailable`, 'btn btn--text') : ''}</div>
    <h3>Próximas reservas</h3>${res}<h3>Histórico</h3>${ev}`, true);
}
function resourceEvent(id, kind) {
  const titles = { available: 'Liberar recurso para uso', hygiene: 'Registrar higienização', maintenance: 'Registrar manutenção', incident: 'Registrar incidente', unavailable: 'Marcar como indisponível' };
  const box = modal(titles[kind], `<form>${kind === 'maintenance' ? field('Indisponível até', 'until', addDays(today(), 7), 'date') : ''}${area(kind === 'incident' || kind === 'unavailable' ? 'Descrição *' : 'Observação', 'note', '', `maxlength="500" rows="3" ${kind === 'incident' || kind === 'unavailable' ? 'minlength="5" required' : ''}`)}${kind === 'incident' ? check('Tirar o recurso de uso até a liberação', 'make_unavailable', true) : ''}${formFoot('Registrar')}</form>`);
  formHandler(box, (d, f) => api(`resources/${id}/events`, { body: { ...d, kind, make_unavailable: !!f.elements.make_unavailable?.checked } }), async () => { closeModal(); toast('Registro salvo.'); refresh(); await resourceOpen(id); });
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
  if (!list.length) return modal('Reservar recurso', '<p>Nenhum equipamento cadastrado.</p><a class="btn btn--primary" href="#recursos">Cadastrar</a>');
  const box = modal('Reservar recurso para o atendimento', `<form><div class="form-grid">${select('Recurso', 'resource_id', list.map(x => [x.id, `${x.name} · ${kindLabel(x.kind)}${x.availability !== 'available' ? ' · ' + labels[x.availability].toLowerCase() : ''}`]), list[0].id, true)}${field('Quantidade', 'quantity', 1, 'number', 'min="1" max="50"', true)}</div><p class="small muted">A reserva vale para o horário do atendimento e acompanha remarcações. Conflitos com outras reservas, manutenção e higienização são verificados no servidor.</p>${formFoot('Reservar')}</form>`);
  formHandler(box, d => api('reservations', { body: { ...d, appointment_id: Number(appointmentId) } }), async () => { closeModal(); toast('Recurso reservado.'); window.dispatchEvent(new CustomEvent('reopen-appointment', { detail: appointmentId })); });
}
function reservationReturn(id) {
  const box = modal('Devolver recurso do atendimento', `<form>${select('Condição', 'condition', CONDITION, 'ok', true)}${field('Observação', 'note', '', 'text', 'maxlength="300"')}${formFoot('Registrar devolução')}</form>`);
  formHandler(box, d => api(`reservations/${id}/return`, { body: d }), async () => { closeModal(); toast('Devolução registrada.'); refresh(); if (state.openAppointment) window.dispatchEvent(new CustomEvent('reopen-appointment', { detail: state.openAppointment.id })); });
}

export function resourceActions(id, a2) {
  return {
    'resource-new': () => resourceForm(), 'resource-open': () => resourceOpen(id), 'resource-edit': () => resourceForm(id), 'resource-event': () => resourceEvent(id, a2),
    'reservation-new': () => reservationForm(id), 'reservation-return': () => reservationReturn(id),
    'reservation-cancel': () => confirmAction('Cancelar reserva', 'O recurso volta a ficar disponível neste horário.', async () => { await api(`reservations/${id}/cancel`, { body: {} }); if (state.openAppointment) setTimeout(() => window.dispatchEvent(new CustomEvent('reopen-appointment', { detail: state.openAppointment.id })), 50); }, { label: 'Cancelar reserva' }),
  };
}

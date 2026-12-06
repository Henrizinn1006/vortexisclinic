import { billingView, billingAdminView, bindBilling, stopBillingPolling } from './billing.js';
import { state, api, h, money, today, addDays, dateLabel, datetime, timeLabel, localISO, labels, badge, can, button, field, select, area, empty, loading, errorBox, icons, navigate } from './core.js';

const panel = (title, content, action = '') => `<section class="panel"><div class="panel__head"><h2>${h(title)}</h2>${action}</div>${content}</section>`;
const head = (title, subtitle, actions = '') => `<div class="page-head"><div><h1>${h(title)}</h1><p>${h(subtitle)}</p></div><div class="actions">${actions}</div></div>`;
const metric = (label, value, note = '', icon = 'dashboard', highlight = false) => `<article class="metric ${highlight ? 'metric--highlight' : ''}"><div class="metric__label"><span>${h(label)}</span>${icons(icon)}</div><p class="metric__value">${h(value)}</p><p class="metric__note">${h(note)}</p></article>`;
const table = (headers, rows) => `<div class="table-wrap"><table><thead><tr>${headers.map(x => `<th scope="col">${h(x)}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`;
const patientLink = (id, name) => `<a class="table-link" href="#paciente/${Number(id)}/dados">${h(name)}</a>`;
const professionalOptions = () => state.user.professionals.map(p => [p.id, p.name]);
const periodFilters = (id, from, to) => `<form class="filters" id="${id}">${field('De', 'from', from, 'date', '', true)}${field('Até', 'to', to, 'date', '', true)}<button class="btn" type="submit">Aplicar período</button></form>`;
const MONTHS = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
let chartSeq = 0;
const shortValue = (v, currency) => currency ? (v >= 100000 ? `R$ ${Math.round(v / 100000)}k` : `R$ ${Math.round(v / 100)}`) : String(Math.round(v));
export function chart(series, key, title, currency = false) {
  const id = 'cg' + (++chartSeq); const values = series.map(s => Number(s[key])); const max = Math.max(currency ? 100 : 1, ...values);
  const left = 44, width = 520, top = 8, base = 150, plot = base - top - 6; const unit = (width - left) / Math.max(1, series.length);
  const y = v => base - v / max * plot; const x = i => left + i * unit + unit / 2;
  let shapes = `<defs><linearGradient id="${id}b" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="chart-stop-b"/><stop offset="1" class="chart-stop-a"/></linearGradient><linearGradient id="${id}a" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="chart-area-a"/><stop offset="1" class="chart-area-b"/></linearGradient></defs>`;
  shapes += [0, .5, 1].map(f => `<line class="chart-grid" x1="${left}" x2="${width}" y1="${y(max * f)}" y2="${y(max * f)}" stroke-dasharray="3 5"/><text class="chart-axis" x="${left - 8}" y="${y(max * f) + 3}" text-anchor="end">${h(shortValue(max * f, currency))}</text>`).join('');
  if (currency) shapes += series.map((s, i) => { const v = values[i]; const bar = v / max * plot; return `<rect x="${x(i) - unit * .24}" y="${base - bar}" width="${unit * .48}" height="${Math.max(bar, v ? 2 : 0)}" rx="6" fill="url(#${id}b)"><title>${h(s.month)}: ${h(money(v))}</title></rect>`; }).join('');
  else {
    const pts = series.map((s, i) => [x(i), y(values[i])]);
    const d = pts.map((p, i) => { if (!i) return `M${p[0]} ${p[1]}`; const q = pts[i - 1]; const cx = (q[0] + p[0]) / 2; return `C${cx} ${q[1]} ${cx} ${p[1]} ${p[0]} ${p[1]}`; }).join(' ');
    if (pts.length) shapes += `<path d="${d} L${pts[pts.length - 1][0]} ${base} L${pts[0][0]} ${base} Z" fill="url(#${id}a)"/><path class="chart-line" d="${d}" fill="none" stroke-width="2.5" stroke-linecap="round"/>`;
    shapes += series.map((s, i) => `<circle class="chart-dot" cx="${x(i)}" cy="${y(values[i])}" r="4" stroke-width="2.5"><title>${h(s.month)}: ${values[i]}</title></circle>`).join('');
  }
  shapes += series.map((s, i) => `<text class="chart-axis chart-month" x="${x(i)}" y="${base + 20}" text-anchor="middle">${h(MONTHS[Number(s.month.slice(5)) - 1] || s.month)}</text>`).join('');
  return panel(title, `<div class="chart"><svg viewBox="0 0 ${width} ${base + 28}" role="img" aria-label="${h(title)}. Dados disponíveis na tabela abaixo.">${shapes}</svg><details><summary>Ver dados do gráfico</summary>${table(['Mês', title], series.map(s => `<tr><td>${h(s.month)}</td><td>${h(currency ? money(s[key]) : s[key])}</td></tr>`))}</details></div>`);
}
function appointmentRows(items, showRecord = false) { return items.map(a => `<tr><td>${a.patient_id ? patientLink(a.patient_id, a.patient_name || 'Paciente') : '<strong>Horário bloqueado</strong>'}<small>${h(a.professional_name || '')}</small></td><td>${h(datetime(a.start_at))}<small>${h(labels[a.modality])}</small></td><td>${badge(a.status)}</td><td><div class="actions">${button('Detalhes', 'appointment-open', a.id, 'btn btn--small')}${showRecord && can('clinical') && a.kind === 'session' && !['canceled', 'rescheduled'].includes(a.status) ? button('Registrar', 'record-new', a.id, 'btn btn--small') : ''}</div></td></tr>`); }

async function dashboard() {
  const data = await api('dashboard'); const m = data.metrics;
  return head('Seu dia, com mais clareza.', `Olá, ${state.user.name.split(' ')[0]}. Acompanhe a rotina do seu ambiente.`, button('+ Agendar sessão', 'appointment-new', '', 'btn btn--primary')) + `<div class="metrics">${metric('Pacientes ativos', m.active_patients, 'No seu escopo de acesso', 'pacientes')}${metric('Sessões hoje', m.today_sessions, 'Agendadas ou confirmadas', 'agenda')}${metric('Próximos atendimentos', m.upcoming_week, 'Nos próximos 7 dias', 'agenda')}${metric('Realizadas no mês', m.completed, 'Comparecimento registrado', 'sessoes')}${metric('Pagamentos pendentes', m.pending_invoices, 'Cobranças com saldo em aberto', 'financeiro')}${metric('Receita recebida no mês', money(m.received_cents), 'Inclui antecipações recebidas', 'financeiro', true)}${metric('Valores a receber', money(m.pending_cents), 'Saldo total, não é receita recebida', 'financeiro')}${metric('Faltas e cancelamentos', Number(m.missed) + Number(m.canceled), `${m.missed} falta(s) · ${m.canceled} cancelamento(s) no mês`, 'agenda')}</div><div class="grid-two">${chart(data.series, 'received_cents', 'Recebimentos · últimos 6 meses', true)}${chart(data.series, 'completed', 'Atendimentos realizados · últimos 6 meses')}</div>${panel('Próximos atendimentos', data.upcoming.length ? table(['Paciente', 'Data e modalidade', 'Status', ''], appointmentRows(data.upcoming)) : empty('A agenda está aberta para novos encontros.', 'Seus próximos atendimentos aparecerão aqui.', button('Agendar sessão', 'appointment-new')), '<a class="btn btn--small" href="#agenda">Ver agenda ↗</a>')}`;
}
async function patients() {
  const data = await api('patients', { query: { q: state.patientQuery, status: state.patientStatus, page: state.patientPage } });
  return head('Pacientes', 'Organize cadastros e acompanhe cada pessoa no seu contexto.', button('+ Novo paciente', 'patient-new', '', 'btn btn--primary')) + `<form class="filters" id="patient-filters">${field('Buscar por nome ou e-mail', 'q', state.patientQuery, 'search', 'maxlength="100" placeholder="Pesquisar pacientes"')}${select('Status', 'status', [['', 'Todos'], ['active', 'Ativos'], ['inactive', 'Inativos']], state.patientStatus)}<button class="btn" type="submit">Pesquisar</button></form>` + panel(`${data.total} paciente(s)`, data.items.length ? table(['Paciente', 'Contato', 'Modalidade / frequência', 'Valor por sessão', 'Status', ''], data.items.map(p => `<tr><td>${patientLink(p.id, p.name)}<small>${h(p.professional_name)}</small></td><td>${h(p.phone || '—')}<small>${h(p.email)}</small></td><td>${h(labels[p.modality])}<small>${h(p.frequency || 'Não informada')}</small></td><td>${money(p.session_price_cents)}</td><td>${badge(p.status)}</td><td>${button('Abrir ficha', 'patient-open', p.id, 'btn btn--small')}</td></tr>`)) + `<div class="pager"><span>Página ${data.page} de ${Math.max(1, Math.ceil(data.total / data.per_page))}</span><div class="actions"><button class="btn btn--small" data-page="${data.page - 1}" ${data.page <= 1 ? 'disabled' : ''}>Anterior</button><button class="btn btn--small" data-page="${data.page + 1}" ${data.page * data.per_page >= data.total ? 'disabled' : ''}>Próxima</button></div></div>` : empty('Nenhum paciente encontrado.', state.patientQuery ? 'Tente outro nome ou altere os filtros.' : 'O ambiente começa vazio. Cadastre seu primeiro paciente quando estiver configurado para uso.', button('Novo paciente', 'patient-new')));
}
function noteCard(n) {
  const edited = n.updated_at && n.updated_at !== n.created_at ? ` · editada em ${datetime(n.updated_at)}` : '';
  return `<article class="note-card"><header class="note-card__head"><div><strong>${h(n.title || 'Anotação')}</strong><small>${h(dateLabel(n.note_date))}${n.author_name ? ' · ' + h(n.author_name) : ''}${h(edited)}</small></div><div class="actions">${button('Editar', 'note-edit', n.id, 'btn btn--small')}${button('Excluir', 'note-delete', n.id, 'btn btn--small')}</div></header><p class="record-text">${h(n.text)}</p></article>`;
}
function patientDataView(p) {
  const pairs = [['Nome completo', p.name], ['Nascimento', dateLabel(p.birth_date)], ['Telefone', p.phone || '—'], ['E-mail', p.email || '—'], ['Contato de emergência', p.emergency_contact || '—'], ['Início do acompanhamento', dateLabel(p.start_date)], ['Modalidade', labels[p.modality]], ['Frequência', p.frequency || '—'], ['Valor combinado', money(p.session_price_cents)], ['Status', labels[p.status]]];
  return panel('Dados cadastrais', `<div class="panel__body"><dl class="details-list">${pairs.map(([label, value]) => `<div><dt>${h(label)}</dt><dd>${h(value)}</dd></div>`).join('')}</dl><h3>Observações administrativas</h3><p class="record-text muted">${h(p.administrative_notes || 'Nenhuma observação administrativa.')}</p></div>`, button('Editar cadastro', 'patient-edit', p.id, 'btn btn--small'));
}
async function patient(id, tab = 'dados', kind = 'clinical') {
  const data = await api(`patients/${id}`); const p = data.patient; const s = data.summary; state.currentPatient = p;
  const tabs = [['dados', 'Dados cadastrais'], ['sessoes', 'Histórico de sessões'], ['agenda', 'Agenda'], ['financeiro', 'Financeiro'], ...(can('clinical') ? [['caderno', 'Caderno'], ['prontuario', 'Prontuário']] : []), ['documentos', 'Documentos']];
  if (!tabs.some(([key]) => key === tab)) throw new Error('Você não tem acesso a esta área da ficha.');
  let content = '';
  if (tab === 'dados') content = patientDataView(p);
  if (tab === 'sessoes' || tab === 'agenda') {
    const from = state.patientFrom || (tab === 'agenda' ? today() : addDays(today(), -90)); const to = state.patientTo || (tab === 'agenda' ? addDays(today(), 90) : today());
    const sessions = await api('appointments', { query: { patient_id: id, from, to } }); content = periodFilters('patient-period', from, to) + panel(tab === 'agenda' ? 'Agenda do paciente' : 'Histórico de sessões', sessions.items.length ? table(['Atendimento', 'Data e modalidade', 'Status', ''], appointmentRows(sessions.items, true)) : empty('Nenhuma sessão neste período.', 'Ajuste o período ou crie um agendamento.', button('Agendar sessão', 'appointment-new', id)));
  }
  if (tab === 'financeiro') content = await financeContent(id);
  if (tab === 'caderno') {
    const q = state.noteQuery || ''; const result = await api('notes', { query: q ? { patient_id: id, q } : { patient_id: id } });
    content = `<div class="notice notice--neutral">Seu caderno sobre este paciente: histórias que ele contou, nomes, detalhes e lembretes para as próximas sessões. O conteúdo é criptografado e só quem tem acesso clínico vê.</div><form class="filters" id="note-filters">${field('Buscar no caderno', 'q', q, 'search', 'maxlength="100" placeholder="Palavra ou trecho"')}<button class="btn" type="submit">Buscar</button></form>` + panel(`Caderno · ${result.items.length} anotação(ões)`, result.items.length ? `<div class="notes-list">${result.items.map(noteCard).join('')}</div>` : empty(q ? 'Nenhuma anotação encontrada.' : 'O caderno está vazio.', q ? 'Tente outra palavra.' : 'Anote aqui o que o paciente contou para lembrar depois.', button('Nova anotação', 'note-new', id)), button('+ Nova anotação', 'note-new', id, 'btn btn--small btn--primary'));
  }
  if (tab === 'prontuario') {
    const result = await api('records', { query: { patient_id: id, kind } });
    content = `<div class="subtabs"><a class="btn ${kind === 'clinical' ? 'active' : ''}" href="#paciente/${id}/prontuario/clinical">Prontuário psicológico</a><a class="btn ${kind === 'restricted' ? 'active' : ''}" href="#paciente/${id}/prontuario/restricted">Registro documental restrito</a></div><div class="notice ${kind === 'restricted' ? 'notice--neutral' : ''}">${kind === 'restricted' ? 'Espaço exclusivo do profissional. Este conteúdo não integra a exportação do prontuário.' : 'Registre somente informações pertinentes ao acompanhamento. Registros finalizados recebem adendos, sem alteração do original.'}</div>` + panel(kind === 'clinical' ? 'Prontuários por sessão' : 'Registros restritos por sessão', result.items.length ? table(['Sessão', 'Estado', 'Versão', ''], result.items.map(r => `<tr><td>${h(datetime(r.start_at))}</td><td>${badge(r.status)}</td><td>${Number(r.version)}</td><td>${button('Consultar registro', 'record-open', `${r.id}|${kind}`, 'btn btn--small')}</td></tr>`)) : empty('Nenhum registro neste espaço.', 'Abra uma sessão no histórico para iniciar seu registro.', `<a class="btn" href="#paciente/${id}/sessoes">Ver histórico de sessões</a>`));
  }
  if (tab === 'documentos') {
    const result = await api('documents', { query: { patient_id: id } }); content = panel('Documentos protegidos', result.items.length ? table(['Documento', 'Acesso', 'Tamanho', 'Incluído em', ''], result.items.map(d => `<tr><td>${h(d.title)}</td><td>${badge(d.visibility)}</td><td>${(Number(d.byte_size) / 1024).toFixed(0)} KB</td><td>${h(datetime(d.created_at))}</td><td>${button('Baixar', 'document-download', `${d.id}|${d.visibility}`, 'btn btn--small')}</td></tr>`)) : empty('Nenhum documento adicionado.', 'PDFs e imagens são armazenados com criptografia fora da pasta pública.'), button('+ Adicionar documento', 'document-upload', id, 'btn btn--small'));
  }
  return `<div class="page-head"><div class="patient-head"><span class="avatar">${h(p.name.slice(0, 1).toUpperCase())}</span><div><p class="small muted"><a href="#pacientes">Pacientes</a> / Ficha individual</p><h1>${h(p.name)}</h1></div></div>${badge(p.status)}</div><div class="patient-summary"><div><small>Próxima sessão</small><strong>${h(datetime(s.next_session?.start_at))}</strong></div><div><small>Última realizada</small><strong>${h(datetime(s.last_session?.start_at))}</strong></div><div><small>Atendimentos / faltas</small><strong>${s.completed} / ${s.missed}</strong></div><div><small>Frequência</small><strong>${h(p.frequency || 'Não informada')}</strong></div><div><small>Valor pendente</small><strong>${money(s.pending_cents)}</strong> ${badge(s.financial_status)}</div></div><div class="patient-quick">${button('＋ Agendar sessão', 'appointment-new', id, 'btn btn--primary')}${can('clinical') ? `${button('✎ Anotar no caderno', 'note-new', id)}<a class="btn" href="#paciente/${id}/sessoes">Registrar atendimento</a><a class="btn" href="#paciente/${id}/prontuario">Consultar prontuário</a>` : ''}${button('Registrar pagamento', 'payment-new', id)}<a class="btn" href="#paciente/${id}/sessoes">Consultar histórico</a></div><nav class="tabs" aria-label="Seções da ficha">${tabs.map(([key, label]) => `<a href="#paciente/${id}/${key}" class="${tab === key ? 'active' : ''}" ${tab === key ? 'aria-current="page"' : ''}>${label}</a>`).join('')}</nav>${content}`;
}
function calendarRange() {
  const date = state.agendaDate || today(); const weekday = (new Date(`${date}T12:00Z`).getUTCDay() + 6) % 7;
  if (state.agendaMode === 'day') return [date, date];
  if (state.agendaMode === 'week') return [addDays(date, -weekday), addDays(date, 6 - weekday)];
  const first = date.slice(0, 8) + '01'; const offset = (new Date(`${first}T12:00Z`).getUTCDay() + 6) % 7; return [addDays(first, -offset), addDays(first, 41 - offset)];
}
function eventCard(a) { return `<button class="calendar-event calendar-event--${h(a.kind === 'block' ? 'block' : a.status)}" data-action="appointment-open" data-id="${a.id}" aria-label="${h(timeLabel(a.start_at) + ', ' + (a.patient_name || 'Bloqueio') + ', ' + labels[a.status])}"><strong>${h(timeLabel(a.start_at))} · ${h(a.patient_name || 'Horário bloqueado')}</strong><small>${h(timeLabel(a.end_at))} · ${h(labels[a.status])}</small></button>`; }
async function agenda() {
  if (!state.agendaDate) state.agendaDate = today(); if (!state.professional) state.professional = String(state.user.professionals[0]?.id || '');
  const [from, to] = calendarRange(); const result = await api('appointments', { query: { from, to, professional_id: state.professional } }); const items = result.items;
  const byDate = date => items.filter(a => localISO(a.start_at).slice(0, 10) === date);
  const dateCount = Math.round((new Date(to) - new Date(from)) / 86400000) + 1; const days = Array.from({ length: dateCount }, (_, i) => addDays(from, i));
  let calendar = '';
  if (state.agendaMode === 'month') {
    const weeks = Array.from({ length: 6 }, (_, i) => days.slice(i * 7, i * 7 + 7));
    calendar = `<table class="calendar-month"><thead><tr>${['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'].map(d => `<th>${d}</th>`).join('')}</tr></thead><tbody>${weeks.map(week => `<tr>${week.map(date => `<td class="${date.slice(0, 7) !== state.agendaDate.slice(0, 7) ? 'other-month' : ''} ${date === today() ? 'today-cell' : ''}"><div class="month-date"><strong>${date.slice(8)}</strong><button aria-label="Agendar em ${h(dateLabel(date))}" data-slot="${date}T09:00">＋</button></div>${byDate(date).map(eventCard).join('')}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
  } else {
    calendar = `<table class="calendar ${state.agendaMode === 'day' ? 'calendar--day' : ''}"><thead><tr><th scope="col">Hora</th>${days.map(date => `<th scope="col" class="${date === today() ? 'today-cell' : ''}">${h(new Intl.DateTimeFormat('pt-BR', { weekday: 'short' }).format(new Date(date + 'T12:00')))}<br>${h(dateLabel(date).slice(0, 5))}</th>`).join('')}</tr></thead><tbody>`;
    for (let minute = 7 * 60; minute < 21 * 60; minute += 30) {
      const label = `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`;
      calendar += `<tr><td class="time-label">${label}</td>${days.map(date => {
        const current = byDate(date); const starts = current.filter(a => { const parts = timeLabel(a.start_at).split(':').map(Number); const m = parts[0] * 60 + parts[1]; return m >= minute && m < minute + 30; });
        const occupied = current.some(a => { if (['canceled', 'rescheduled'].includes(a.status)) return false; const start = timeLabel(a.start_at).split(':').map(Number); const end = timeLabel(a.end_at).split(':').map(Number); return start[0] * 60 + start[1] < minute + 30 && end[0] * 60 + end[1] > minute; });
        return `<td><div class="slot ${occupied ? 'slot-occupied' : ''}">${starts.map(eventCard).join('')}${!occupied ? `<button class="slot-button" data-slot="${date}T${label}" aria-label="Agendar ${dateLabel(date)} às ${label}">＋ Agendar</button>` : ''}</div></td>`;
      }).join('')}</tr>`;
    } calendar += '</tbody></table>';
  }
  const outside = items.filter(a => Number(timeLabel(a.start_at).slice(0, 2)) < 7 || Number(timeLabel(a.start_at).slice(0, 2)) >= 21);
  return head('Agenda', `Organize horários, recorrências e bloqueios. Fuso: ${result.timezone}.`, button('Bloquear horário', 'block-new') + button('+ Agendar sessão', 'appointment-new', '', 'btn btn--primary')) + `<div class="calendar-toolbar"><div class="actions"><button class="btn" data-calendar-shift="-1" aria-label="Período anterior">←</button><button class="btn" data-calendar-today>Hoje</button><button class="btn" data-calendar-shift="1" aria-label="Próximo período">→</button>${field('Data de referência', 'agenda-date', state.agendaDate, 'date')}</div><div class="actions">${select('Profissional', 'agenda-professional', professionalOptions(), state.professional)}<div class="segmented" aria-label="Visualização da agenda">${[['day', 'Dia'], ['week', 'Semana'], ['month', 'Mês']].map(([key, label]) => `<button data-calendar-mode="${key}" class="${state.agendaMode === key ? 'active' : ''}" aria-pressed="${state.agendaMode === key}">${label}</button>`).join('')}</div></div></div>${state.agendaMode !== 'day' ? '<p class="calendar-hint">Deslize a agenda para os lados para ver todos os dias, ou escolha Dia.</p>' : ''}<div class="calendar-scroll" tabindex="0" role="region" aria-label="Horários da agenda">${calendar}</div>${outside.length && state.agendaMode !== 'month' ? panel('Atendimentos fora da grade de 07h às 21h', table(['Paciente', 'Data', 'Status', ''], appointmentRows(outside))) : ''}<p class="muted small">Clique em um horário livre para agendar. Cada alteração é validada no servidor; cancelamentos e reagendamentos preservam o histórico.</p>`;
}
async function sessions() {
  const from = state.sessionsFrom || addDays(today(), -30), to = state.sessionsTo || today();
  const data = await api('appointments', { query: { from, to } });
  const items = data.items.filter(a => a.kind === 'session' && (!state.sessionStatus || a.status === state.sessionStatus));
  return head('Sessões', 'Comparecimento, histórico e registros de cada atendimento.') + `<form class="filters" id="session-filters">${field('De', 'from', from, 'date')}${field('Até', 'to', to, 'date')}${select('Comparecimento', 'status', [['', 'Todos'], ...['scheduled', 'confirmed', 'completed', 'missed', 'canceled', 'rescheduled'].map(s => [s, labels[s]])], state.sessionStatus || '')}<button class="btn" type="submit">Filtrar</button></form>` + panel('Atendimentos no período', items.length ? table(['Paciente', 'Data e modalidade', 'Status', ''], appointmentRows(items, true)) : empty('Nenhum atendimento neste período.', 'Use a agenda para criar sessões ou altere as datas.'));
}
async function financeContent(patientId = '') {
  const from = state.financeFrom || today().slice(0, 8) + '01', to = state.financeTo || today();
  const data = await api('finance', { query: { patient_id: patientId, from, to } }); state.financeData = data;
  return periodFilters('finance-period', from, to) + `<div class="metrics">${metric('Recebido no período', money(data.summary.received_cents), 'Somente recebimentos, sem estornos', 'financeiro', true)}${metric('Saldo em aberto', money(data.summary.pending_cents), 'Todas as cobranças ativas', 'financeiro')}${metric('Valores vencidos', money(data.summary.overdue_cents), 'Saldo com vencimento anterior a hoje', 'financeiro')}${metric('Crédito disponível', money(data.summary.credit_cents), 'Antecipações ainda não alocadas', 'financeiro')}</div><div class="actions patient-quick">${button('+ Cobrança avulsa', 'invoice-new', patientId)}${button('+ Pacote de sessões', 'package-new', patientId)}${button('+ Registrar pagamento', 'payment-new', patientId, 'btn btn--primary')}</div>` + panel('Cobranças e valores a receber', data.invoices.length ? table(['Paciente / descrição', 'Vencimento', 'Valor líquido', 'Recebido', 'Saldo', 'Situação', ''], data.invoices.map(i => `<tr><td>${patientLink(i.patient_id, i.patient_name)}<small>${h(i.description)}${i.package_id ? ' · pacote' : ''}</small></td><td>${h(dateLabel(i.due_date))}</td><td>${money(i.net_cents)}${Number(i.discount_cents) ? `<small>Desconto ${money(i.discount_cents)}</small>` : ''}</td><td>${money(i.paid_cents)}</td><td>${money(i.balance_cents)}</td><td>${badge(i.financial_status)}${i.paid_cents > 0 && i.balance_cents > 0 ? '<small>Pagamento parcial</small>' : ''}</td><td><div class="actions">${i.balance_cents > 0 ? button('Receber', 'payment-for-invoice', i.id, 'btn btn--small') : ''}${!i.voided_at && !i.paid_cents ? button('Anular', 'invoice-void', i.id, 'btn btn--small') : ''}</div></td></tr>`)) : empty('Nenhuma cobrança cadastrada.', 'Crie cobranças avulsas, pacotes ou vincule uma cobrança ao agendar.')) + panel('Histórico de recebimentos e antecipações', data.payments.length ? table(['Paciente', 'Data / forma', 'Valor', 'Crédito disponível', 'Situação', ''], data.payments.map(p => `<tr><td>${patientLink(p.patient_id, p.patient_name)}</td><td>${h(dateLabel(p.paid_date))}<small>${h(p.method)}</small></td><td>${money(p.amount_cents)}</td><td>${money(p.available_cents)}</td><td>${p.reversed_at ? badge('void') : badge('paid')}</td><td><div class="actions">${p.available_cents > 0 ? button('Alocar crédito', 'allocate', p.id, 'btn btn--small') : ''}${!p.reversed_at && can('settings') ? button('Estornar', 'payment-reverse', p.id, 'btn btn--small') : ''}</div></td></tr>`)) : empty('Nenhum recebimento registrado.', 'Registrar uma sessão realizada não gera receita automaticamente.')) + panel('Pacotes de sessões', data.packages.length ? table(['Paciente', 'Pacote', 'Sessões reservadas / usadas', 'Disponíveis'], data.packages.map(p => `<tr><td>${patientLink(p.patient_id, p.patient_name)}</td><td>${h(p.name)}</td><td>${p.used_sessions} / ${p.total_sessions}</td><td>${Math.max(0, Number(p.total_sessions) - Number(p.used_sessions))}</td></tr>`)) : empty('Nenhum pacote cadastrado.', 'Um pacote reúne uma cobrança e uma quantidade definida de sessões.'));
}
async function finance() { return head('Financeiro', 'Atendimento realizado e pagamento recebido são acompanhados separadamente.') + await financeContent(); }
async function reports() {
  const from = state.reportFrom || today().slice(0, 8) + '01', to = state.reportTo || today(); const data = await api('reports', { query: { from, to } }); const m = data.metrics;
  return head('Relatórios', 'Uma visão do período, limitada aos profissionais autorizados.') + periodFilters('report-period', from, to) + `<div class="metrics">${metric('Pacientes ativos', m.active_patients, 'Situação atual', 'pacientes')}${metric('Novos pacientes', m.new_patients, 'Cadastrados no período', 'pacientes')}${metric('Sessões realizadas', m.completed, 'No período selecionado', 'sessoes')}${metric('Faltas / cancelamentos', `${m.missed} / ${m.canceled}`, 'No período selecionado', 'agenda')}${metric('Receita recebida', money(m.received_cents), 'Recebimentos no período', 'financeiro', true)}${metric('Valores pendentes', money(m.pending_cents), 'Saldo atual total', 'financeiro')}</div><div class="grid-two">${chart(data.series, 'received_cents', 'Evolução financeira', true)}${chart(data.series, 'completed', 'Atendimentos por mês')}</div>` + panel('Sessões por profissional', data.professionals.length ? table(['Profissional', 'Total no período', 'Realizadas'], data.professionals.map(p => `<tr><td>${h(p.name)}</td><td>${p.total}</td><td>${p.completed}</td></tr>`)) : empty('Sem atendimentos no período.')) + panel('Exportar relatório', `<div class="panel__body"><p class="muted">Relatórios administrativos não incluem prontuários ou registros restritos.</p><div class="actions">${button('Atendimentos · CSV', 'report-export', 'activity|csv')}${button('Atendimentos · PDF', 'report-export', 'activity|pdf')}${button('Recebimentos · CSV', 'report-export', 'finance|csv')}${button('Recebimentos · PDF', 'report-export', 'finance|pdf')}</div></div>`);
}
async function settings() {
  const data = await api('settings'); state.settingsData = data;
  let html = head('Configurações', 'Seu perfil, ambiente e pessoas autorizadas.') + `<div class="settings-section">` + panel('Seu perfil', `<div class="panel__body"><form id="profile-form">${field('Nome de exibição', 'name', data.name, 'text', 'maxlength="100"', true)}<p class="muted">${h(data.email)}</p><p class="form-error" role="alert" hidden></p><div class="form-actions">${button('Alterar senha', 'password')}<button class="btn btn--primary" type="submit">Salvar perfil</button></div></form></div>`);
  if (data.is_owner) {
    html += panel('Ambiente de trabalho', `<div class="panel__body"><form id="workspace-form"><div class="form-grid">${field('Nome do ambiente', 'name', data.tenant_name, 'text', 'maxlength="120"', true)}${select('Fuso horário', 'timezone', [['America/Sao_Paulo', 'Brasília / São Paulo'], ['America/Manaus', 'Manaus'], ['America/Rio_Branco', 'Rio Branco'], ['America/Noronha', 'Fernando de Noronha'], ['Europe/Lisbon', 'Lisboa']], data.timezone)}</div>${area('Política de retenção definida pelo responsável', 'retention_note', data.retention_note, 'maxlength="1000"')}<p class="muted small">${h(data.retention_policy)}</p><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">Salvar ambiente</button></div></form></div>`);
    html += panel('Equipe e permissões', table(['Pessoa', 'Função', 'Situação', ''], data.members.map(u => `<tr><td>${h(u.name)}<small>${h(u.email)}</small></td><td>${h(labels[u.role_id])}</td><td>${badge(Number(u.active) ? 'active' : 'inactive')}</td><td>${Number(u.id) !== Number(state.user.id) ? button('Gerenciar', 'member-edit', u.id, 'btn btn--small') : '<span class="muted small">Responsável</span>'}</td></tr>`)), button('+ Adicionar pessoa', 'member-new', '', 'btn btn--small'));
    html += panel('Auditoria recente', table(['Data (UTC)', 'Operação', 'Recurso'], data.audit.map(e => `<tr><td>${h(e.created_at)}</td><td>${h(e.action)}</td><td>${h(e.resource_type)} ${h(e.resource_id || '')}</td></tr>`)));
  }
  return html + '</div>';
}
async function platform() {
  const data = await api('platform'); state.platformData = data;
  return head('Administração da plataforma', 'Gestão operacional de contas. Sem acesso automático a dados clínicos.', button('+ Criar conta', 'platform-new', '', 'btn btn--primary')) + `<div class="metrics">${metric('Contas cadastradas', data.metrics.accounts)}${metric('Contas ativas', data.metrics.active)}</div>` + panel('Contas', data.tenants.length ? table(['Ambiente', 'Criado em', 'Pessoas ativas', 'Status', ''], data.tenants.map(t => `<tr><td>${h(t.name)}</td><td>${h(dateLabel(t.created_at))}</td><td>${t.members}</td><td>${badge(t.status === 'active' ? 'active' : 'inactive')}</td><td>${button('Configurar conta', 'platform-edit', t.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma conta cadastrada.'));
}

let renderId = 0;
export async function renderView() {
  stopBillingPolling();
  const id = ++renderId; const view = document.querySelector('#view'); if (!view || !state.user) return;
  const parts = (location.hash.slice(1) || (can('platform') ? 'platform' : 'dashboard')).split('/'); let route = parts[0];
  if (state.user.billing?.enforced && !state.user.billing.active && route !== 'assinatura') { location.hash = 'assinatura'; return; }
  state.currentPatient = null; document.querySelectorAll('.nav-item').forEach(a => a.classList.toggle('active', a.hash.slice(1) === (route === 'paciente' ? 'pacientes' : route)));
  view.innerHTML = loading();
  try {
    const routes = { dashboard, pacientes: patients, agenda, sessoes: sessions, financeiro: finance, relatorios: reports, configuracoes: settings, platform, assinatura: billingView, 'assinaturas-admin': billingAdminView };
    const html = route === 'paciente' && /^\d+$/.test(parts[1]) ? await patient(Number(parts[1]), parts[2], parts[3]) : routes[route] ? await routes[route]() : empty('Esta página não existe.', '', '<a class="btn" href="#dashboard">Voltar à visão geral</a>');
    if (id !== renderId) return; view.innerHTML = html; document.title = `${view.querySelector('h1')?.textContent || 'Área privada'} | Vortexis Clinic`;
    prepareResponsiveTables(view); bindFilters(view); bindBilling(view, route);
  } catch (error) { if (id === renderId && state.user) view.innerHTML = errorBox(error.message) + button('Tentar novamente', 'refresh'); }
}
function prepareResponsiveTables(view) {
  for (const table of view.querySelectorAll('.table-wrap > table')) {
    table.classList.add('responsive-table'); table.setAttribute('role', 'table');
    const headings = [...table.querySelectorAll('thead th')].map(th => { th.setAttribute('role', 'columnheader'); return th.textContent.trim() || 'Ações'; });
    table.querySelectorAll('thead,tbody').forEach(group => group.setAttribute('role', 'rowgroup'));
    table.querySelectorAll('tr').forEach(row => row.setAttribute('role', 'row'));
    for (const row of table.querySelectorAll('tbody tr')) [...row.cells].forEach((cell, index) => {
      cell.setAttribute('role', 'cell');
      const label = document.createElement('span'); label.className = 'mobile-cell-label'; label.setAttribute('aria-hidden', 'true'); label.textContent = headings[index] || 'Informação'; cell.prepend(label);
    });
  }
}
function bindFilters(view) {
  const onForm = (id, action) => view.querySelector(`#${id}`)?.addEventListener('submit', event => { event.preventDefault(); if (!event.target.reportValidity()) return; action(Object.fromEntries(new FormData(event.target))); renderView(); });
  onForm('patient-filters', d => { state.patientQuery = d.q; state.patientStatus = d.status; state.patientPage = 1; });
  onForm('note-filters', d => { state.noteQuery = d.q.trim(); });
  onForm('session-filters', d => { state.sessionsFrom = d.from; state.sessionsTo = d.to; state.sessionStatus = d.status; });
  for (const [name, prefix] of [['finance', 'finance'], ['report', 'report'], ['patient', 'patient']]) onForm(`${name}-period`, d => { state[`${prefix}From`] = d.from; state[`${prefix}To`] = d.to; });
  view.querySelectorAll('[data-page]').forEach(b => b.onclick = () => { state.patientPage = Number(b.dataset.page); renderView(); });
  view.querySelectorAll('[data-calendar-mode]').forEach(b => b.onclick = () => { state.agendaMode = b.dataset.calendarMode; renderView(); });
  view.querySelectorAll('[data-calendar-shift]').forEach(b => b.onclick = () => { const shift = Number(b.dataset.calendarShift); if (state.agendaMode === 'month') { const d = new Date(state.agendaDate.slice(0, 8) + '01T12:00:00Z'); d.setUTCMonth(d.getUTCMonth() + shift); state.agendaDate = d.toISOString().slice(0, 10); } else state.agendaDate = addDays(state.agendaDate, shift * (state.agendaMode === 'week' ? 7 : 1)); renderView(); });
  view.querySelector('[data-calendar-today]')?.addEventListener('click', () => { state.agendaDate = today(); renderView(); });
  view.querySelector('[name=agenda-date]')?.addEventListener('change', e => { if (e.target.value) { state.agendaDate = e.target.value; renderView(); } });
  view.querySelector('[name=agenda-professional]')?.addEventListener('change', e => { state.professional = e.target.value; renderView(); });
  for (const [id, route] of [['profile-form', 'settings/profile'], ['workspace-form', 'settings/workspace']]) view.querySelector(`#${id}`)?.addEventListener('submit', async e => {
    e.preventDefault(); const form = e.target; if (form.dataset.busy || !form.reportValidity()) return; form.dataset.busy = 'true'; const btn = form.querySelector('[type=submit]'); btn.disabled = true;
    try { await api(route, { body: Object.fromEntries(new FormData(form)) }); state.user = await api('auth/me'); window.dispatchEvent(new Event('profile-updated')); }
    catch (error) { form.querySelector('.form-error').hidden = false; form.querySelector('.form-error').textContent = error.message; }
    finally { delete form.dataset.busy; btn.disabled = false; }
  });
}

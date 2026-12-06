import { CONTEXTS, contextLabel, state, api, h, today, addDays, dateLabel, datetime, timeLabel, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, head } from './core.js';

// Vortexis Occupational: episódios de cuidado, planos terapêuticos com metas ocupacionais, sessões e evolução por meta.
// Metas, níveis de apoio, unidades, linha de base e critérios são definidos pelo terapeuta. Níveis de apoio são ordinais:
// o gráfico mostra degraus por categoria (sem média, sem linha contínua) e escalas diferentes nunca são comparadas.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const AREA_LIST = [['avd', 'Atividades de vida diária (AVD)'], ['aivd', 'Atividades instrumentais (AIVD)'], ['educacao', 'Educação e estudo'], ['trabalho', 'Trabalho'], ['brincar', 'Brincar'], ['lazer', 'Lazer'], ['participacao_social', 'Participação social'], ['descanso_sono', 'Descanso e sono'], ['gestao_saude', 'Gestão da saúde e da rotina'], ['geral', 'Geral']];
const areaLabel = k => (AREA_LIST.find(a => a[0] === k) || [k, k])[1];
const ATT = [['present', 'Presente'], ['late', 'Atrasou'], ['remote', 'Remoto'], ['absent', 'Ausente']];
const GOAL_ST = { active: 'Em andamento', achieved: 'Atingida', partial: 'Parcialmente atingida', not_achieved: 'Não atingida', suspended: 'Suspensa' };
const PRIO = [['1', 'Alta'], ['2', 'Média'], ['3', 'Baixa']];
const MTYPES = [['support', 'Nível de apoio (ordinal)'], ['quantitative', 'Medida numérica'], ['qualitative', 'Qualitativa']];
const levelLabel = (scale, key) => (scale || []).find(l => l.key === key)?.label || key || '—';
const goalValue = (g, v) => v == null || v === '' ? '—' : g.measure_type === 'support' ? levelLabel(g.scale, v) : g.measure_type === 'quantitative' ? `${String(v).replace('.', ',')} ${g.unit}` : v;

// ---------- Episódios ----------
export async function episodesPanel(patientId, writer) {
  const r = await api('episodes', { query: { patient_id: patientId } }); state.episodes = r.items;
  const hist = e => e.history?.length ? `<details><summary>Histórico (${e.history.length})</summary><ul class="oc-history">${e.history.map(x => `<li><strong>${h(dateLabel(x.on))}</strong> · ${h(x.action === 'reopened' ? 'Reaberto' : r.status_labels[x.action])} · ${h(x.by)}<div class="record-text">${h(x.justification)}${x.summary ? '\n' + h(x.summary) : ''}${x.referral_to ? '\nEncaminhado para: ' + h(x.referral_to) : ''}</div></li>`).join('')}</ul></details>` : '';
  return panel('Episódios de cuidado', r.items.length ? table(['Início', 'Foco', 'Situação', 'Profissional', ''], r.items.map(e => `<tr><td>${h(dateLabel(e.started_on))}${e.closed_on ? `<small>até ${h(dateLabel(e.closed_on))}</small>` : ''}</td><td>${h(r.areas[e.area])}<small>${h(e.reason || '')}</small>${hist(e)}</td><td>${badge(e.status)}</td><td>${h(e.professional_name)}</td><td>${writer ? (e.status === 'active' ? button('Alta / pausa / encaminhamento', 'episode-close', `${e.id}|${e.version}`, 'btn btn--small') : button('Reabrir', 'episode-reopen', `${e.id}|${e.version}`, 'btn btn--small')) : ''}</td></tr>`)) : empty('Nenhum episódio.', 'O episódio organiza o período de atendimento e registra alta, pausa, abandono ou encaminhamento com justificativa.'), writer ? button('+ Episódio', 'episode-new', patientId, 'btn btn--small btn--primary') : '');
}
function episodeForm(patientId) {
  const box = modal('Novo episódio de cuidado', `<form><div class="form-grid">${select('Foco ocupacional', 'area', AREA_LIST, 'avd', true)}${field('Início', 'started_on', today(), 'date', `max="${today()}"`, true)}</div>${area('Motivo / encaminhamento', 'reason', '', 'maxlength="2000" rows="3"')}${formFoot('Abrir episódio')}</form>`);
  formHandler(box, d => api('episodes', { body: { ...d, patient_id: Number(patientId) } }));
}
function episodeClose(id, version) {
  const box = modal('Encerrar ou pausar episódio', `<form><div class="form-grid">${select('Situação', 'status', [['discharged', 'Alta'], ['paused', 'Pausa'], ['abandoned', 'Abandono'], ['referred', 'Encaminhamento']], 'discharged', true)}${field('Data', 'closed_on', today(), 'date', `max="${today()}"`, true)}</div>${area('Justificativa profissional *', 'justification', '', 'minlength="5" maxlength="3000" required rows="3"')}${area('Resumo', 'summary', '', 'maxlength="6000" rows="3"')}<div data-ref hidden>${field('Encaminhado para', 'referral_to', '', 'text', 'maxlength="300"')}</div><p class="small muted">O histórico é preservado e o episódio pode ser reaberto com justificativa.</p>${formFoot('Registrar')}</form>`);
  const s = box.querySelector('[name=status]'); const sync = () => { box.querySelector('[data-ref]').hidden = s.value !== 'referred'; }; s.addEventListener('change', sync); sync();
  formHandler(box, d => api(`episodes/${id}/close`, { body: { ...d, version: Number(version) } }));
}

// ---------- Planos terapêuticos ----------
export async function plansTab(patientId, writer) {
  const r = await api('care-plans', { query: { patient_id: patientId } });
  return (await episodesPanel(patientId, writer)) + panel('Planos terapêuticos', r.items.length ? table(['Plano', 'Situação', 'Revisão', 'Metas', 'Profissional', ''], r.items.map(p => `<tr><td>#${p.id}<small>${h(datetime(p.updated_at))}</small></td><td>${badge(p.status)}</td><td>${h(p.review_on ? dateLabel(p.review_on) : '—')}</td><td>${p.goals}</td><td>${h(p.professional_name)}</td><td>${button('Abrir', 'plan-open', p.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum plano.', 'Metas com atividade-alvo, contexto, linha de base, nível de apoio, indicador, critério de alcance, prazo, prioridade e revisão.'), writer ? button('+ Plano terapêutico', 'plan-new', patientId, 'btn btn--small btn--primary') : '');
}
let levels = [];
function valueInput(name, g, value) {
  const t = g.measure_type || 'support';
  if (t === 'support') return select(name === 'g_baseline' ? 'Linha de base (nível de apoio)' : 'Meta (nível de apoio)', name, [['', '—'], ...(g.scale || levels).map(l => [l.key, l.label])], value ?? '');
  return field(name === 'g_baseline' ? 'Linha de base' : 'Meta', name, value ?? '', 'text', t === 'quantitative' ? 'inputmode="decimal" maxlength="12"' : 'maxlength="300"');
}
function goalRow(g = {}) {
  const t = g.measure_type || 'support';
  return `<div class="oc-goal-row" data-goal="${g.id || ''}"><div class="form-grid">${select('Tipo', 'g_kind', [['general', 'Geral'], ['specific', 'Específica']], g.kind || 'specific')}${select('Área de ocupação', 'g_domain', AREA_LIST, g.domain || 'avd')}${select('Contexto', 'g_context', CONTEXTS, g.context || 'clinico')}${select('Prioridade', 'g_priority', PRIO, String(g.priority || 2))}
    ${field('Meta', 'g_description', g.description || '', 'text', 'maxlength="1000"', true)}${field('Atividade-alvo', 'g_target_activity', g.target_activity || '', 'text', 'maxlength="300" placeholder="Ex.: vestir camiseta sem botões"')}${field('Indicador', 'g_indicator', g.indicator || '', 'text', 'maxlength="300"')}${select('Como medir', 'g_type', MTYPES, t)}
    <div data-unit ${t === 'quantitative' ? '' : 'hidden'}>${field('Unidade (definida por você)', 'g_unit', g.unit || '', 'text', 'maxlength="30" placeholder="Ex.: itens, min"')}</div>${field('Método / condição de observação', 'g_method', g.method || '', 'text', 'maxlength="120"')}
    <div data-values class="form-grid full">${valueInput('g_baseline', g, g.baseline)}${valueInput('g_target', g, g.target)}</div>
    ${field('Critério de alcance', 'g_criteria', g.success_criteria || '', 'text', 'maxlength="500" placeholder="Ex.: supervisão em 3 sessões seguidas"')}${field('Adaptações', 'g_adaptations', g.adaptations || '', 'text', 'maxlength="500"')}${field('Definida em conjunto com', 'g_agreed', g.agreed_with || '', 'text', 'maxlength="200" placeholder="Ex.: paciente e mãe"')}${field('Prazo', 'g_due', g.due_on || '', 'date')}${field('Revisão', 'g_review', g.review_on || '', 'date')}${field('Meta geral ligada (nº)', 'g_parent', g.parent_index ?? '', 'number', 'min="1" max="60" placeholder="Opcional"')}</div><button class="btn btn--small btn--text" type="button" data-del-goal>Remover meta</button></div>`;
}
async function planForm(patientId, existing = null) {
  const eps = (await api('episodes', { query: { patient_id: patientId } })).items.filter(e => e.status === 'active');
  if (!levels.length || !existing) levels = (await api('sessions', { query: { patient_id: patientId } })).support_levels;
  const c = existing?.content || {}; const goals = (existing?.goals || []).filter(g => g.status !== 'suspended');
  goals.forEach(g => { const idx = goals.findIndex(x => x.id === g.parent_id); g.parent_index = idx >= 0 ? idx + 1 : ''; });
  const box = modal(existing ? `Revisar plano #${existing.id}` : 'Novo plano terapêutico', `<form><div class="form-grid">${existing ? '' : select('Episódio', 'episode_id', [['', 'Sem vínculo'], ...eps.map(e => [e.id, `${areaLabel(e.area)} · desde ${dateLabel(e.started_on)}`])], eps[0]?.id || '')}${field('Frequência planejada', 'frequency', c.frequency || '', 'text', 'maxlength="160" placeholder="Ex.: 2x por semana, 45 min"')}${field('Revisão do plano', 'review_on', existing?.review_on || addDays(today(), 90), 'date')}</div>${area('Objetivos gerais (acordados com paciente / responsáveis quando pertinente)', 'general_objectives', c.general_objectives || '', 'maxlength="4000" rows="2"')}
    <h3>Metas</h3><p class="small muted">As metas são numeradas na ordem abaixo; para ligar uma específica a uma geral, informe o número da geral. Nível de apoio usa a escala de Configurações e fica guardado na meta. Meta retirada de um plano já usado fica suspensa, preservando o histórico.</p><div data-goals>${(goals.length ? goals : [{ kind: 'general', measure_type: 'qualitative' }, {}]).map(goalRow).join('')}</div><button class="btn btn--small" type="button" data-add-goal>+ Meta</button>
    ${area('Observações', 'notes', c.notes || '', 'maxlength="4000" rows="2"')}${existing ? field('Motivo da revisão', 'reason', '', 'text', 'maxlength="300"') : ''}${formFoot()}</form>`, true);
  const bind = () => {
    box.querySelectorAll('[data-del-goal]').forEach(b => b.onclick = () => b.closest('.oc-goal-row').remove());
    box.querySelectorAll('[name=g_type]').forEach(s => s.onchange = () => { const row = s.closest('.oc-goal-row'); const g = { measure_type: s.value }; row.querySelector('[data-unit]').hidden = s.value !== 'quantitative'; row.querySelector('[data-values]').innerHTML = valueInput('g_baseline', g, '') + valueInput('g_target', g, ''); });
  };
  box.querySelector('[data-add-goal]').onclick = () => { box.querySelector('[data-goals]').insertAdjacentHTML('beforeend', goalRow()); bind(); }; bind();
  formHandler(box, (d, f) => {
    const gl = [...f.querySelectorAll('.oc-goal-row')].map(r => { const v = n => r.querySelector(`[name=${n}]`).value; const pi = v('g_parent'); const o = { kind: v('g_kind'), domain: v('g_domain'), context: v('g_context'), priority: Number(v('g_priority')), description: v('g_description'), target_activity: v('g_target_activity'), indicator: v('g_indicator'), measure_type: v('g_type'), unit: v('g_unit'), method: v('g_method'), baseline: v('g_baseline'), target: v('g_target'), success_criteria: v('g_criteria'), adaptations: v('g_adaptations'), agreed_with: v('g_agreed'), due_on: v('g_due') || null, review_on: v('g_review') || null, parent_index: pi ? Number(pi) - 1 : '' }; if (r.dataset.goal) o.id = Number(r.dataset.goal); return o; }).filter(g => g.description);
    const body = { general_objectives: d.general_objectives, frequency: d.frequency, notes: d.notes, review_on: d.review_on || null, goals: gl };
    if (existing) return api(`care-plans/${existing.id}`, { body: { ...body, version: existing.version, reason: d.reason } });
    return api('care-plans', { body: { ...body, patient_id: Number(patientId), episode_id: d.episode_id || null } });
  }, async r => { closeModal(); toast('Plano salvo.'); refresh(); await planOpen(existing ? existing.id : r.id); });
}
async function planOpen(id) {
  const p = await api(`care-plans/${id}`); state.openPlan = p; const c = p.content; levels = p.support_levels;
  const goals = p.goals.map((g, i) => `<tr><td>${i + 1}. ${g.kind === 'general' ? '<strong>[Geral]</strong> ' : ''}${h(g.description)}${g.target_activity ? `<small>Atividade-alvo: ${h(g.target_activity)}</small>` : ''}${g.parent_id ? `<small>ligada à meta ${p.goals.findIndex(x => x.id === g.parent_id) + 1}</small>` : ''}<small>${h(areaLabel(g.domain))} · ${h(contextLabel(g.context))} · prioridade ${h(p.priorities[g.priority])}${g.agreed_with ? ' · com ' + h(g.agreed_with) : ''}</small></td><td>${h(goalValue(g, g.baseline))} → ${h(goalValue(g, g.target))}<small>${h([g.indicator, g.success_criteria && 'Critério: ' + g.success_criteria, g.method].filter(Boolean).join(' · '))}</small></td><td>${h(g.due_on ? dateLabel(g.due_on) : '—')}<small>revisão ${h(g.review_on ? dateLabel(g.review_on) : '—')}</small></td><td>${h(GOAL_ST[g.status])}</td><td>${p.can_edit && g.status !== 'suspended' ? button('Situação', 'goal-status', `${g.id}|${g.status}`, 'btn btn--small') : ''}</td></tr>`);
  modal(`Plano terapêutico #${p.id}`, `<p class="small muted">${h(p.professional_name)} · ${badge(p.status)} · versão ${p.version}${p.review_on ? ' · revisão ' + h(dateLabel(p.review_on)) : ''}</p><dl class="details-list">${[['Objetivos gerais', c.general_objectives], ['Frequência planejada', c.frequency], ['Observações', c.notes]].filter(x => x[1]).map(([k, v]) => `<div><dt>${h(k)}</dt><dd class="record-text">${h(v)}</dd></div>`).join('')}</dl>${table(['Meta', 'Linha de base → meta', 'Prazo', 'Situação', ''], goals)}
    ${p.revisions.length ? `<details><summary>Versões anteriores (${p.revisions.length})</summary>${table(['Versão', 'Data', 'Pessoa', 'Motivo'], p.revisions.map(r => `<tr><td>v${r.version}</td><td>${h(datetime(r.created_at))}</td><td>${h(r.actor_name)}</td><td>${h(r.reason)}</td></tr>`))}</details>` : ''}
    <div class="actions oc-modal-actions">${p.can_edit ? button('Revisar plano', 'plan-edit', p.id) : ''}${p.status === 'draft' && p.can_edit ? button('Ativar', 'plan-status', `${p.id}|active`, 'btn btn--primary') : ''}${p.status !== 'closed' && p.can_edit ? button('Encerrar', 'plan-status', `${p.id}|closed`, 'btn btn--text') : ''}</div>`, true);
}
export async function planosPage() {
  const r = await api('care-plans');
  return head('Planos terapêuticos', 'Planos dos pacientes da sua equipe de cuidado, por data de revisão.') + panel(`${r.items.length} plano(s)`, r.items.length ? table(['Paciente', 'Situação', 'Revisão', 'Metas ativas', ''], r.items.map(p => `<tr><td><a class="table-link" href="#paciente/${p.patient_id}/plano">${h(p.patient_name)}</a></td><td>${badge(p.status)}</td><td>${p.review_on ? `${h(dateLabel(p.review_on))}${p.review_on < today() ? ' <span class="badge badge--overdue">vencida</span>' : ''}` : '—'}</td><td>${Number(p.active_goals)}</td><td>${button('Abrir', 'plan-open', p.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum plano em aberto.'));
}

// ---------- Sessões ----------
export async function sessionForm(patientId, appointmentId = '', existing = null) {
  const meta = await api('sessions', { query: { patient_id: patientId } }); levels = meta.support_levels;
  const plans = existing ? [] : (await api('care-plans', { query: { patient_id: patientId } })).items.filter(p => p.status === 'active');
  let planId = existing?.plan_id || plans[0]?.id || ''; let goals = existing?.goals || (planId ? (await api(`care-plans/${planId}`)).goals.filter(g => g.status !== 'suspended') : []);
  const x = existing?.content || {}; const measured = Object.fromEntries((x.measures || []).map(m => [m.goal_id, m]));
  const input = g => g.measure_type === 'support' ? select(`Nível de apoio observado`, `gm_${g.id}`, [['', 'Não registrado'], ...(g.scale || []).map(l => [l.key, l.label])], measured[g.id]?.value ?? '')
    : g.measure_type === 'quantitative' ? `<label class="field"><span>Medida (${h(g.unit)}${g.method ? ' · ' + h(g.method) : ''})</span><input name="gm_${g.id}" inputmode="decimal" maxlength="12" value="${h(measured[g.id]?.value ?? '')}"></label>`
      : `<label class="field"><span>Registro qualitativo</span><input name="gm_${g.id}" maxlength="300" value="${h(measured[g.id]?.value ?? '')}"></label>`;
  const goalRows = gl => gl.length ? gl.map(g => `<div class="oc-session-goal"><label class="check"><input type="checkbox" name="gw_${g.id}" ${(x.goals_worked || []).map(Number).includes(Number(g.id)) ? 'checked' : ''}> ${h(g.description)}${g.target_activity ? ` <small>(${h(g.target_activity)})</small>` : ''}</label><div class="form-grid">${input(g)}${select('Contexto', `gc_${g.id}`, CONTEXTS, measured[g.id]?.context || g.context)}${field('Adaptações usadas', `ga_${g.id}`, measured[g.id]?.adaptations || '', 'text', 'maxlength="300"')}</div></div>`).join('') : '<p class="muted">Sem plano vigente: registre tarefas e observações. Para acompanhar metas, ative um plano.</p>';
  const box = modal(existing ? 'Editar sessão' : 'Registrar sessão', `<form><div class="form-grid">${existing ? `<p class="full">${h(dateLabel(existing.held_on))}</p>` : `${appointmentId ? '' : field('Data', 'held_on', today(), 'date', `max="${today()}"`, true)}${plans.length ? select('Plano terapêutico', 'plan_id', [['', 'Sem plano'], ...plans.map(p => [p.id, `Plano #${p.id}${p.review_on ? ' · revisão ' + dateLabel(p.review_on) : ''}`])], planId) : ''}`}${select('Presença', 'attendance', ATT, existing?.attendance || 'present', true)}${field('Duração (min)', 'duration_minutes', existing?.duration_minutes || '', 'number', 'min="1" max="600"')}${select('Nível de apoio geral', 'support_level', [['', 'Não registrado'], ...levels.map(l => [l.key, l.label])], x.support_level || '')}</div>
    <fieldset class="full"><legend>Metas trabalhadas</legend><div data-goals>${goalRows(goals)}</div></fieldset>
    ${area('Tarefas realizadas', 'activities', x.activities || '', 'maxlength="4000" rows="2"')}${area('Materiais e recursos', 'materials', x.materials || '', 'maxlength="2000" rows="2"')}${area('Respostas observadas', 'responses', x.responses || '', 'maxlength="6000" rows="2"')}${area('Barreiras', 'barriers', x.barriers || '', 'maxlength="3000" rows="2"')}${area('Intercorrências', 'incidents', x.incidents || '', 'maxlength="2000" rows="2"')}${area('Orientações', 'guidance', x.guidance || '', 'maxlength="3000" rows="2"')}${area('Observações', 'notes', x.notes || '', 'maxlength="4000" rows="2"')}
    ${existing ? '' : check('Revisar e finalizar agora', 'finalize', false)}<p class="small muted">A sessão é o registro clínico do atendimento. A cobrança segue a agenda e o financeiro, sem duplicidade.</p>${formFoot()}</form>`, true);
  box.querySelector('[name=plan_id]')?.addEventListener('change', async e => { planId = e.target.value; goals = planId ? (await api(`care-plans/${planId}`)).goals.filter(g => g.status !== 'suspended') : []; box.querySelector('[data-goals]').innerHTML = goalRows(goals); });
  formHandler(box, (d, f) => {
    const worked = goals.filter(g => f.elements['gw_' + g.id]?.checked).map(g => g.id);
    const measures = goals.filter(g => (f.elements['gm_' + g.id]?.value || '').trim() !== '').map(g => ({ goal_id: g.id, value: f.elements['gm_' + g.id].value.trim(), context: f.elements['gc_' + g.id]?.value, adaptations: f.elements['ga_' + g.id]?.value || '' }));
    const body = { attendance: d.attendance, duration_minutes: d.duration_minutes, support_level: d.support_level, activities: d.activities, materials: d.materials, responses: d.responses, barriers: d.barriers, incidents: d.incidents, guidance: d.guidance, notes: d.notes, goals_worked: worked, measures };
    if (existing) return api(`sessions/${existing.id}`, { body: { ...body, version: existing.version } });
    return api('sessions', { body: { ...body, patient_id: Number(patientId), appointment_id: appointmentId ? Number(appointmentId) : null, plan_id: d.plan_id || planId || null, held_on: d.held_on, finalize: !!f.elements.finalize?.checked } });
  }, async r => { closeModal(); toast('Sessão salva.'); refresh(); await sessionOpen(existing ? existing.id : r.id); });
}
async function sessionOpen(id) {
  const s = await api(`sessions/${id}`); state.openSession = s; const x = s.content; const goal = gid => s.goals.find(g => Number(g.id) === Number(gid));
  const lv = k => s.support_levels.find(l => l.key === k)?.label || k;
  const reg = m => { const g = goal(m.goal_id); return m.state !== 'value' ? 'não avaliado' : g ? goalValue(g, m.value) : m.value; };
  modal(`Sessão · ${dateLabel(s.held_on)}`, `<p class="small muted">${h(s.professional_name)} · ${badge(s.status)} · ${h(s.attendance_labels[s.attendance])}${s.duration_minutes ? ' · ' + Number(s.duration_minutes) + ' min' : ''}${x.support_level ? ' · apoio geral: ' + h(lv(x.support_level)) : ''}</p>
    ${x.goals_worked.length ? `<h3>Metas trabalhadas</h3><ul>${x.goals_worked.map(g => `<li>${h(goal(g)?.description || 'Meta #' + g)}${(() => { const m = x.measures.find(z => Number(z.goal_id) === Number(g)); return m ? ` · <strong>${h(reg(m))}</strong> <small>${h(contextLabel(m.context))}${m.adaptations ? ' · adaptações: ' + h(m.adaptations) : ''}</small>` : ''; })()}</li>`).join('')}</ul>` : ''}
    <dl class="details-list">${[['Tarefas realizadas', x.activities], ['Materiais e recursos', x.materials], ['Respostas observadas', x.responses], ['Barreiras', x.barriers], ['Intercorrências', x.incidents], ['Orientações', x.guidance], ['Observações', x.notes]].filter(z => z[1]).map(([k, v]) => `<div><dt>${h(k)}</dt><dd class="record-text">${h(v)}</dd></div>`).join('')}</dl>
    ${s.reservations?.length ? `<p class="small muted">Recursos reservados no horário: ${h(s.reservations.map(r => `${r.name} (${labels[r.status]})`).join(', '))}</p>` : ''}
    ${s.addenda.length ? `<h3>Adendos</h3><ul class="oc-addenda">${s.addenda.map(a => `<li><strong>${h(datetime(a.created_at))}</strong> · ${h(a.author_name)} · <em>${h(a.reason)}</em><div class="record-text">${h(a.text)}</div></li>`).join('')}</ul>` : ''}
    <div class="actions oc-modal-actions">${s.can_edit ? button('Editar', 'session-edit', s.id) + button('Revisar e finalizar', 'session-finalize', s.id, 'btn btn--primary') : ''}${s.can_addendum ? button('+ Adendo', 'addendum-new', `sessions|${s.id}`) : ''}${can('attachments') ? button('+ Anexo da sessão', 'attachment-upload', `${s.patient_id}|${s.id}`) : ''}</div>`, true);
}
export async function sessionsTab(patientId, writer) {
  const r = await api('sessions', { query: { patient_id: patientId } });
  return panel('Sessões', r.items.length ? table(['Data', 'Presença', 'Duração', 'Profissional', 'Situação', ''], r.items.map(s => `<tr><td>${h(dateLabel(s.held_on))}</td><td>${h(r.attendance[s.attendance])}</td><td>${s.duration_minutes ? Number(s.duration_minutes) + ' min' : '—'}</td><td>${h(s.professional_name)}</td><td>${badge(s.status)}${Number(s.addenda) ? `<small>${Number(s.addenda)} adendo(s)</small>` : ''}</td><td>${button('Abrir', 'session-open', s.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma sessão registrada.'), writer ? button('+ Sessão', 'session-new', patientId, 'btn btn--small btn--primary') : '');
}
export async function sessoesPage() {
  const date = state.dayDate || today(); const day = await api('appointments', { query: { from: date, to: date } });
  const pro = state.user.is_professional && can('clinical.read'); const pend = pro ? await api('sessions') : { missing: [], drafts: [] };
  const rows = day.items.filter(a => a.kind === 'appointment').map(a => `<tr><td>${h(timeLabel(a.start_at))}</td><td><a class="table-link" href="#paciente/${a.patient_id}/sessoes">${h(a.patient_name)}</a><small>${h(a.service_name || '')}${a.mode && a.mode !== 'presencial' ? ' · ' + h((labels[a.mode] || a.mode).toLowerCase()) : ''}</small></td><td>${h(a.professional_name)}</td><td>${badge(a.status)}</td><td><div class="actions">${a.status === 'scheduled' && can('schedule.write') ? button('Confirmar', 'quick-status', `${a.id}|confirmed|${a.version}`, 'btn btn--small') : ''}${['confirmed', 'in_progress', 'scheduled'].includes(a.status) && can('schedule.write') ? button('Concluir', 'appointment-complete', a.id, 'btn btn--small btn--primary') : ''}${button('Detalhes', 'appointment-open', a.id, 'btn btn--small btn--text')}</div></td></tr>`);
  return head('Sessões', 'Atendimentos do dia e pendências de registro clínico.') + `<form class="filters" id="day-filter">${field('Data', 'date', date, 'date', '', true)}<button class="btn" type="submit">Mostrar</button></form>` +
    panel(`Atendimentos de ${dateLabel(date)}`, rows.length ? table(['Hora', 'Paciente', 'Profissional', 'Status', ''], rows) : empty('Nenhum atendimento nesta data.')) +
    (pro ? panel(`Atendimentos sem registro de sessão (${pend.missing.length})`, pend.missing.length ? table(['Data', 'Paciente', 'Serviço', ''], pend.missing.map(m => `<tr><td>${h(datetime(m.start_at))}</td><td>${h(m.patient_name)}</td><td>${h(m.service_name || '')}</td><td>${button('Registrar sessão', 'session-new', `${m.patient_id}|${m.appointment_id}`, 'btn btn--small btn--primary')}</td></tr>`)) : '<p class="panel__body muted">Nenhuma pendência nos últimos 60 dias.</p>') +
      panel(`Sessões em rascunho (${pend.drafts.length})`, pend.drafts.length ? table(['Data', 'Paciente', ''], pend.drafts.map(s => `<tr><td>${h(dateLabel(s.held_on))}</td><td>${h(s.patient_name)}</td><td>${button('Abrir', 'session-open', s.id, 'btn btn--small')}</td></tr>`)) : '<p class="panel__body muted">Nenhum rascunho.</p>') : '');
}

// ---------- Evolução ----------
/** Medida numérica compatível (mesma unidade e método): linha com pontos. */
function lineChart(points, opts) {
  const W = 560, H = 200, P = 40; const vals = points.map(p => Number(p.value)).concat([opts.baseline, opts.target].filter(v => v !== null && v !== undefined && v !== '').map(Number));
  if (!points.length) return '<p class="muted">Sem registros compatíveis no período.</p>';
  let min = Math.min(...vals), max = Math.max(...vals); if (min === max) { min -= 1; max += 1; }
  const x = i => points.length === 1 ? W / 2 : P + i * (W - 2 * P) / (points.length - 1); const y = v => H - P - (Number(v) - min) * (H - 2 * P) / (max - min);
  const ref = (v, label, cls) => v === null || v === undefined || v === '' ? '' : `<line x1="${P}" x2="${W - P}" y1="${y(v).toFixed(1)}" y2="${y(v).toFixed(1)}" class="${cls}"/><text x="${W - P + 4}" y="${(y(v) + 4).toFixed(1)}" class="oc-chart__ref">${h(label)}</text>`;
  const line = points.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(p.value).toFixed(1)}`).join(' ');
  return `<svg class="oc-chart" viewBox="0 0 ${W + 40} ${H}" role="img" aria-label="${h(`${opts.label}: ${points.map(p => `${dateLabel(p.date)} ${p.value} ${opts.unit}`).join('; ')}${opts.baseline != null && opts.baseline !== '' ? `; linha de base ${opts.baseline}` : ''}${opts.target != null && opts.target !== '' ? `; meta ${opts.target}` : ''}`)}"><line x1="${P}" y1="${H - P}" x2="${W - P}" y2="${H - P}" class="oc-chart__axis"/>${ref(opts.baseline, 'base', 'oc-chart__base')}${ref(opts.target, 'meta', 'oc-chart__target')}<path d="${line}" class="oc-chart__line"/>${points.map((p, i) => `<circle cx="${x(i).toFixed(1)}" cy="${y(p.value).toFixed(1)}" r="4" class="oc-chart__dot"><title>${h(dateLabel(p.date))}: ${h(p.value)} ${h(opts.unit)}</title></circle><text x="${x(i).toFixed(1)}" y="${H - P + 16}" text-anchor="middle" class="oc-chart__date">${h(dateLabel(p.date).slice(0, 5))}</text>`).join('')}</svg>`;
}
/** Nível de apoio (ordinal): cada registro é uma marca na faixa da categoria. Sem linha entre pontos, sem média, sem escala numérica. */
function ordinalChart(points, opts) {
  if (!points.length) return '<p class="muted">Sem registros compatíveis no período.</p>';
  const scale = opts.scale || []; const rowH = 34, L = 210, W = 600, top = 10; const H = top + scale.length * rowH + 32;
  const x = i => points.length === 1 ? L + (W - L) / 2 : L + 14 + i * (W - L - 28) / (points.length - 1); const y = r => top + r * rowH + rowH / 2;
  const band = (r, cls, label) => r == null ? '' : `<rect x="${L}" y="${top + r * rowH}" width="${W - L}" height="${rowH}" class="${cls}"/><text x="${W + 4}" y="${y(r) + 4}" class="oc-chart__ref">${h(label)}</text>`;
  return `<svg class="oc-chart oc-chart--ordinal" viewBox="0 0 ${W + 50} ${H}" role="img" aria-label="${h(`${opts.label} (categorias ordinais): ${points.map(p => `${dateLabel(p.date)} ${p.label}`).join('; ')}${opts.baseline_label ? `; linha de base ${opts.baseline_label}` : ''}${opts.target_label ? `; meta ${opts.target_label}` : ''}`)}">
    ${scale.map((l, r) => `<line x1="${L}" x2="${W}" y1="${y(r)}" y2="${y(r)}" class="oc-chart__grid"/><text x="${L - 8}" y="${y(r) + 4}" text-anchor="end" class="oc-chart__cat">${h(l)}</text>`).join('')}
    ${band(opts.baseline_rank, 'oc-chart__band-base', 'base')}${band(opts.target_rank, 'oc-chart__band-target', 'meta')}
    ${points.map((p, i) => `<rect x="${(x(i) - 8).toFixed(1)}" y="${(y(p.rank) - 8).toFixed(1)}" width="16" height="16" rx="3" class="oc-chart__mark"><title>${h(dateLabel(p.date))}: ${h(p.label)}${p.context ? ' · ' + h(contextLabel(p.context)) : ''}</title></rect><text x="${x(i).toFixed(1)}" y="${H - 8}" text-anchor="middle" class="oc-chart__date">${h(dateLabel(p.date).slice(0, 5))}</text>`).join('')}</svg>`;
}
export async function evolutionTab(patientId) {
  const f = state.evoFilter || {}; const r = await api('evolution', { query: { patient_id: patientId, ...f } });
  const info = g => `${g.points.length} registro(s)${g.gaps.length ? ` · ${g.gaps.length} sessão(ões) sem registro desta meta (${h(g.gaps.map(dateLabel).join(', '))}) — lacuna, não ausência de progresso` : ''}${g.incompatible ? ` · ${g.incompatible} registro(s) com escala, unidade ou método diferente fora do gráfico` : ''}`;
  const goal = g => panel(`${g.description}${g.status !== 'active' ? ' · ' + (GOAL_ST[g.status] || '') : ''}`, `<div class="panel__body"><p class="small muted">${h(areaLabel(g.domain))} · ${h(contextLabel(g.context))}${g.target_activity ? ' · ' + h(g.target_activity) : ''} · ${g.measure_type === 'support' ? 'nível de apoio (ordinal)' : h(g.unit) + (g.method ? ' · ' + h(g.method) : '')} · linha de base ${h(g.baseline_label)} · meta ${h(g.target_label)}${g.success_criteria ? ' · critério: ' + h(g.success_criteria) : ''}</p><p class="small muted">${info(g)}</p>${g.measure_type === 'support' ? ordinalChart(g.points, { ...g, label: g.description }) : lineChart(g.points, { ...g, label: g.description })}</div>`);
  const as = s => panel(`${s.label} · ${contextLabel(s.context)}`, `<div class="panel__body"><p class="small muted">${s.type === 'support' ? 'nível de apoio (ordinal)' : h(s.unit) + (s.method ? ' · ' + h(s.method) : '')} · ${h(s.source)} · ${s.points.length} avaliação(ões)</p>${s.type === 'support' ? ordinalChart(s.points, { ...s, label: s.label }) : lineChart(s.points, { ...s, baseline: null, target: null, label: s.label })}</div>`);
  const filters = `<form class="filters" id="evo-filter">${select('Ambiente', 'context', [['', 'Todos'], ...CONTEXTS], f.context || '')}${select('Área', 'domain', [['', 'Todas'], ...AREA_LIST], f.domain || '')}${field('De', 'from', f.from || '', 'date')}${field('Até', 'to', f.to || '', 'date')}<button class="btn" type="submit">Filtrar</button></form>`;
  const revs = r.plan_revisions.length ? `<p class="small muted">Revisões de plano: ${h(r.plan_revisions.map(x => `${dateLabel(x.date)} (${x.reason})`).join(' · '))}</p>` : '';
  state.afterRender = view => { const fm = view.querySelector('#evo-filter'); fm?.addEventListener('submit', e => { e.preventDefault(); state.evoFilter = Object.fromEntries(new FormData(fm)); refresh(); }); };
  return `<div class="notice notice--neutral">${h(r.note)}</div>${filters}${revs}` + (r.goals.length ? `<h2 class="oc-section">Metas</h2><div class="oc-measures">${r.goals.map(goal).join('')}</div>` : '') + (r.assessments.length ? `<h2 class="oc-section">Itens das avaliações</h2><div class="oc-measures">${r.assessments.map(as).join('')}</div>` : '') + (!r.goals.length && !r.assessments.length ? empty('Sem registros para os filtros.', 'Defina metas por nível de apoio ou medida numérica no plano e registre nas sessões.') : '');
}

export function therapyActions(id, a2, a3) {
  return {
    'episode-new': () => episodeForm(id), 'episode-close': () => episodeClose(id, a2),
    'episode-reopen': () => confirmAction('Reabrir episódio', 'O histórico de encerramento é preservado e a reabertura fica registrada.', d => api(`episodes/${id}/reopen`, { body: { justification: d.reason, version: Number(a2) } }), { reason: true, label: 'Reabrir' }),
    'plan-new': () => planForm(id), 'plan-open': () => planOpen(id), 'plan-edit': () => planForm(state.openPlan.patient_id, state.openPlan),
    'plan-status': () => confirmAction(a2 === 'active' ? 'Ativar plano' : 'Encerrar plano', a2 === 'active' ? 'O plano passa a ser usado nas sessões.' : 'Plano encerrado não é mais alterado.', d => api(`care-plans/${id}/status`, { body: { status: a2, reason: d.reason || '' } }), { label: 'Confirmar' }),
    'goal-status': () => { const box = modal('Situação da meta', `<form>${select('Situação', 'status', Object.entries(GOAL_ST), a2, true)}${field('Observação', 'note', '', 'text', 'maxlength="500"')}${formFoot()}</form>`); formHandler(box, d => api(`goals/${id}/status`, { body: d }), async () => { closeModal(); toast('Meta atualizada.'); await planOpen(state.openPlan.id); }); },
    'session-new': () => sessionForm(id, a2 || ''), 'session-open': () => sessionOpen(id), 'session-edit': () => sessionForm(state.openSession.patient_id, '', state.openSession),
    'session-finalize': () => confirmAction('Revisar e finalizar sessão', 'Depois de finalizada, o registro é preservado; correções só por adendo.', () => api(`sessions/${id}/finalize`, { body: { version: state.openSession.version } }), { label: 'Finalizar' }),
  };
}

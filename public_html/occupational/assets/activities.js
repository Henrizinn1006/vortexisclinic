import { CONTEXTS, contextLabel, state, api, apiUrl, h, today, addDays, dateLabel, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, toast, table, panel, empty, head, badge } from './core.js';

// Vortexis Occupational: biblioteca privada de atividades terapêuticas e atividades domiciliares.
// Nada é prescrito automaticamente e nenhuma exposição sensorial é sugerida: tudo é escrito e decidido pelo terapeuta.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const ADH = { full: 'Fez', partial: 'Fez em parte', none: 'Não fez' };
const ST = { active: 'Em andamento', completed: 'Concluída', canceled: 'Cancelada' };
let libCache = null;
async function library(active = false) { const r = await api('activities', { query: { ...(active ? { active: '1' } : {}), ...(!active && state.activityCat ? { category: state.activityCat } : {}) } }); libCache = r; return r; }

export async function atividadesPage() {
  const r = await library(); state.activityLib = r.items;
  state.afterRender = view => { const fm = view.querySelector('#activity-cat'); fm?.addEventListener('change', () => { state.activityCat = fm.elements.category.value; refresh(); }); };
  return head('Atividades', 'Biblioteca privada da clínica: objetivo, contexto, materiais, instruções, adaptações, supervisão e segurança escritos pelo profissional. A atribuição ao paciente é feita na ficha, aba Atividades.', button('+ Atividade', 'activity-new', '', 'btn btn--primary')) +
    `<form class="filters" id="activity-cat">${select('Categoria', 'category', [['', 'Todas'], ...r.categories.map(c => [c, c])], state.activityCat || '')}</form>` +
    panel(`${r.items.length} atividade(s)`, r.items.length ? table(['Atividade', 'Categoria / contexto', 'Faixa etária', 'Materiais', 'Arquivos', 'Situação', ''], r.items.map(a => `<tr><td><strong>${h(a.title)}</strong><small>${h(a.purpose)}</small>${a.supervision ? `<small>Supervisão: ${h(a.supervision)}</small>` : ''}${a.tags ? `<small>${h(a.tags.split(',').map(t => '#' + t).join(' '))}</small>` : ''}</td><td>${h(a.category || '—')}<small>${a.context ? h(contextLabel(a.context)) : ''}</small></td><td>${h(a.age_range || '—')}</td><td class="small">${h(a.materials || '—')}</td><td>${a.files.map(f => `<a class="table-link" href="${h(apiUrl(`attachments/${f.id}/file`))}" target="_blank" rel="noopener">${h(f.title)}</a>`).join('<br>') || '—'}</td><td>${badge(Number(a.active) ? 'active' : 'inactive')}</td><td><div class="actions">${button('Editar', 'activity-edit', a.id, 'btn btn--small')}${button('+ Arquivo', 'activity-file', a.id, 'btn btn--small btn--text')}</div></td></tr>`)) : empty('Nenhuma atividade.', 'Cadastre atividades com instruções escritas por você para atribuir aos pacientes.'));
}
function activityForm(id = '') {
  const a = id ? state.activityLib.find(x => Number(x.id) === Number(id)) : null;
  const cats = libCache?.categories || [];
  const box = modal(a ? 'Editar atividade' : 'Nova atividade', `<form><div class="form-grid">${field('Título', 'title', a?.title, 'text', 'maxlength="160"', true)}${field('Objetivo', 'purpose', a?.purpose, 'text', 'maxlength="500"')}${select('Categoria', 'category', [['', 'Sem categoria'], ...cats.map(c => [c, c]), ...(a?.category && !cats.includes(a.category) ? [[a.category, a.category]] : [])], a?.category || '')}${select('Contexto', 'context', [['', 'Qualquer'], ...CONTEXTS], a?.context || '')}${field('Faixa etária (opcional)', 'age_range', a?.age_range, 'text', 'maxlength="40" placeholder="Ex.: 4 a 6 anos"')}${field('Tags (separe por vírgula)', 'tags', a?.tags, 'text', 'maxlength="300"')}</div>${area('Materiais', 'materials', a?.materials || '', 'maxlength="3000" rows="2"')}${area('Instruções (escritas por você) *', 'instructions', a?.instructions || '', 'minlength="5" maxlength="12000" rows="5" required')}${area('Adaptações possíveis', 'adaptations', a?.adaptations || '', 'maxlength="3000" rows="2"')}${field('Supervisão necessária', 'supervision', a?.supervision, 'text', 'maxlength="300" placeholder="Ex.: adulto presente durante toda a atividade"')}${area('Cuidados de segurança', 'safety', a?.safety || '', 'maxlength="3000" rows="2"')}<p class="small muted">Quando houver supervisão necessária, a atribuição para casa exige condições de segurança escritas por você.</p>${a ? check('Ativa', 'active', !!Number(a.active)) : ''}${formFoot()}</form>`, true);
  formHandler(box, (d, f) => api(a ? `activities/${a.id}` : 'activities', { body: { ...d, version: a?.version, active: a ? f.elements.active.checked : true } }), async () => { closeModal(); toast('Atividade salva.'); refresh(); });
}
function activityFile(id) {
  const box = modal('Arquivo da atividade', `<form><div class="form-grid">${field('Título', 'title', '', 'text', 'maxlength="160"', true)}<label class="field"><span>Arquivo (PDF ou imagem, até 15 MB) *</span><input type="file" name="file" accept="application/pdf,image/jpeg,image/png,image/webp" required></label></div><p class="small muted">Material de apoio sem dados de pacientes. Pacientes só o veem quando a atividade for atribuída e liberada no portal.</p>${formFoot('Enviar')}</form>`);
  formHandler(box, (d, f) => { const fd = new FormData(f); fd.set('activity_id', id); fd.set('taken_on', today()); return api('attachments', { body: fd }); }, async () => { closeModal(); toast('Arquivo enviado.'); refresh(); });
}
export async function assignmentsTab(patientId, writer) {
  const r = await api('assignments', { query: { patient_id: patientId } }); state.assignments = r.items;
  const adh = a => a.adherence.length ? `<details><summary>Adesão relatada (${a.adherence.length})</summary><ul class="oc-history">${a.adherence.map(x => `<li>${h(dateLabel(x.entry_on))} · <strong>${h(ADH[x.done])}</strong> · ${x.source === 'portal' ? '<span class="badge badge--pending">autorrelato (portal)</span>' : 'registrado pela equipe'}${x.note ? ` · ${h(x.note)}` : ''}${x.difficulties ? ` · dificuldades: ${h(x.difficulties)}` : ''}</li>`).join('')}</ul></details>` : '<small class="muted">Sem registros de adesão.</small>';
  return panel('Atividades domiciliares', r.items.length ? table(['Atividade', 'Frequência e prazo', 'Portal', 'Situação', ''], r.items.map(a => `<tr><td><strong>${h(a.title)}</strong>${a.guidance ? `<small>${h(a.guidance)}</small>` : ''}${a.safety ? `<small>Segurança: ${h(a.safety)}</small>` : ''}${adh(a)}</td><td>${h(a.frequency)}${a.duration_minutes ? ` · ${Number(a.duration_minutes)} min` : ''}<small>${h(dateLabel(a.starts_on))}${a.due_on ? ' a ' + h(dateLabel(a.due_on)) : ''}</small></td><td>${a.portal_visible ? '<span class="badge badge--active">Liberada</span>' : '—'}</td><td>${h(ST[a.status])}</td><td><div class="actions">${writer && a.status === 'active' ? button('Registrar adesão', 'adherence-new', a.id, 'btn btn--small') + button('Atualizar', 'assignment-edit', a.id, 'btn btn--small btn--text') : ''}</div></td></tr>`)) : empty('Nenhuma atividade atribuída.', 'A frequência, a duração, as condições de segurança e o prazo são definidos por você. O paciente ou responsável pode relatar a adesão pelo portal, quando liberado.'), writer ? button('+ Atribuir atividade', 'assignment-new', patientId, 'btn btn--small btn--primary') : '');
}
async function assignmentForm(patientId) {
  const lib = (await library(true)).items; if (!lib.length) return modal('Atribuir atividade', `<p>Nenhuma atividade ativa na biblioteca.</p>${can('activities.manage') ? '<a class="btn btn--primary" href="#atividades">Cadastrar atividade</a>' : ''}`);
  const plans = (await api('care-plans', { query: { patient_id: patientId } })).items.filter(p => p.status === 'active');
  const goals = plans.length ? (await api(`care-plans/${plans[0].id}`)).goals.filter(g => g.status === 'active') : [];
  const box = modal('Atribuir atividade', `<form><div class="form-grid">${select('Atividade', 'activity_id', lib.map(a => [a.id, a.title]), lib[0].id, true)}${select('Meta do plano (opcional)', 'goal_id', [['', 'Sem vínculo'], ...goals.map(g => [g.id, g.description])], '')}${field('Frequência', 'frequency', '', 'text', 'maxlength="160" placeholder="Ex.: 3 vezes por semana"', true)}${field('Duração (min)', 'duration_minutes', '', 'number', 'min="1" max="600"')}${field('Início', 'starts_on', today(), 'date', '', true)}${field('Prazo', 'due_on', addDays(today(), 14), 'date')}</div><p class="small muted" data-sup></p>${area('Orientações ao paciente / responsável', 'guidance', '', 'maxlength="3000" rows="3"')}${area('Condições de segurança', 'safety', '', 'maxlength="2000" rows="2"')}${check('Liberar no portal (paciente ou responsável com escopo de atividades)', 'portal_visible', false)}${formFoot('Atribuir')}</form>`);
  const sel = box.querySelector('[name=activity_id]'); const sync = () => { const a = lib.find(x => Number(x.id) === Number(sel.value)); box.querySelector('[data-sup]').textContent = a?.supervision ? `Exige supervisão: ${a.supervision}. Descreva as condições de segurança.` : ''; box.querySelector('[name=safety]').required = !!a?.supervision; }; sel.addEventListener('change', sync); sync();
  formHandler(box, (d, f) => api('assignments', { body: { ...d, patient_id: Number(patientId), goal_id: d.goal_id || null, due_on: d.due_on || null, duration_minutes: d.duration_minutes || null, portal_visible: f.elements.portal_visible.checked } }));
}
function assignmentEdit(id) {
  const a = state.assignments.find(x => Number(x.id) === Number(id));
  const box = modal(`Atualizar: ${a.title}`, `<form>${select('Situação', 'status', Object.entries(ST), a.status, true)}${area('Orientações', 'guidance', a.guidance || '', 'maxlength="3000" rows="3"')}${area('Condições de segurança', 'safety', a.assignment_safety || '', 'maxlength="2000" rows="2"')}${check('Liberada no portal', 'portal_visible', a.portal_visible)}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(`assignments/${id}`, { body: { ...d, version: a.version, portal_visible: f.elements.portal_visible.checked } }));
}
function adherenceForm(id) {
  const box = modal('Registrar adesão relatada', `<form><div class="form-grid">${field('Dia', 'entry_on', today(), 'date', `max="${today()}"`, true)}${select('Realização', 'done', Object.entries(ADH), 'full', true)}</div>${field('Observação', 'note', '', 'text', 'maxlength="1000"')}${field('Dificuldades relatadas', 'difficulties', '', 'text', 'maxlength="1000"')}${formFoot()}</form>`);
  formHandler(box, d => api(`assignments/${id}/adherence`, { body: d }));
}
export function activityActions(id) {
  return {
    'activity-new': () => activityForm(), 'activity-edit': () => activityForm(id), 'activity-file': () => activityFile(id),
    'assignment-new': () => assignmentForm(id), 'assignment-edit': () => assignmentEdit(id), 'adherence-new': () => adherenceForm(id),
  };
}

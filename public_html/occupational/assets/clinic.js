import { CONTEXTS, SOURCES, contextLabel, state, api, h, today, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, head, saveDownload } from './core.js';

// Vortexis Occupational: perfil ocupacional, anotações, avaliações (AVD, AIVD, participação e habilidades), instrumentos e adendos.
// Relato do paciente, relato do cuidador e observação clínica ficam separados.
// Cada campo aceita valor, "não avaliado" ou "não se aplica". Nada é classificado automaticamente.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const STATES = [['value', 'Preencher'], ['not_assessed', 'Não avaliado'], ['not_applicable', 'Não se aplica']];
let metaCache = null;
async function meta() { if (!metaCache) metaCache = await api('anamnesis/templates'); setTimeout(() => { metaCache = null; }, 30000); return metaCache; }
export const shown = v => v && typeof v === 'object' ? (v.state === 'not_assessed' ? 'Não avaliado' : v.state === 'not_applicable' ? 'Não se aplica' : String(v.value ?? '')) : v === true ? 'Sim' : v === false ? 'Não' : String(v ?? '');
const stateOf = v => v && typeof v === 'object' ? v.state : 'value';
const valueOf = v => v && typeof v === 'object' ? (v.value ?? '') : (v ?? '');
/** Campo com seletor de estado: valor, não avaliado ou não se aplica. */
function stateField(label, name, value, input) {
  return `<div class="oc-state-field full"><div class="oc-state-field__head"><span>${h(label)}</span><select name="st_${h(name)}" aria-label="Situação de ${h(label)}">${STATES.map(([k, l]) => `<option value="${k}" ${stateOf(value) === k ? 'selected' : ''}>${l}</option>`).join('')}</select></div>${input}</div>`;
}
function answerInput(f, value) {
  const name = `q_${f.key}`; const v = valueOf(value);
  const input = f.type === 'textarea' ? `<textarea name="${name}" rows="2" maxlength="5000" aria-label="${h(f.label)}">${h(v)}</textarea>`
    : f.type === 'select' ? `<select name="${name}" aria-label="${h(f.label)}"><option value="">Selecione</option>${f.options.map(o => `<option ${o === v ? 'selected' : ''}>${h(o)}</option>`).join('')}</select>`
      : f.type === 'boolean' ? `<select name="${name}" aria-label="${h(f.label)}"><option value="">Selecione</option><option value="sim" ${v === true ? 'selected' : ''}>Sim</option><option value="nao" ${v === false ? 'selected' : ''}>Não</option></select>`
        : `<input name="${name}" type="${f.type === 'date' ? 'date' : 'text'}" ${['number', 'score'].includes(f.type) ? 'inputmode="decimal" maxlength="12"' : 'maxlength="500"'} value="${h(v)}" aria-label="${h(f.label)}">`;
  return stateField(`${f.label}${f.required ? ' *' : ''}${f.unit ? ` (${f.unit})` : ''}${f.reference ? ` · ref.: ${f.reference}` : ''}`, `q_${f.key}`, value, input);
}
const readAnswer = (f, fields) => { const st = f.elements['st_q_' + fields.key]?.value || 'value'; return st === 'value' ? (f.elements['q_' + fields.key]?.value ?? '') : { state: st }; };
const readState = (f, key) => { const st = f.elements['st_c_' + key]?.value || 'value'; return st === 'value' ? (f.elements['c_' + key]?.value ?? '') : { state: st }; };

export async function recordForm(patientId, kind = 'anamnesis', existing = null) {
  const m = await meta(); kind = existing?.kind || kind; const x = existing?.content || {};
  const tpls = m.items.filter(t => Number(t.active)); const tplFields = existing ? existing.template?.fields || [] : [];
  const std = kind === 'anamnesis' ? Object.entries(m.standard_fields).map(([k, l]) => stateField(l, 'c_' + k, x[k], `<textarea name="c_${k}" rows="2" maxlength="6000" aria-label="${h(l)}">${h(valueOf(x[k]))}</textarea>`)).join('') : area('Anotação', 'c_notes', x.notes || '', 'maxlength="6000" rows="6"');
  const tags = kind === 'anamnesis' ? `<fieldset class="full"><legend>Marcadores de atenção informados</legend><div class="oc-tags">${Object.entries(m.alert_tags).map(([k, l]) => check(l, 'tag_' + k, (x.alert_tags || []).includes(k))).join('')}</div><small class="muted">Aparecem em destaque na ficha. Não geram condutas.</small></fieldset>` : '';
  const answers = fields => fields.length ? `<fieldset class="full"><legend>Campos do modelo</legend><div class="oc-state-grid">${fields.map(f => answerInput(f, (x.answers || {})[f.key])).join('')}</div></fieldset>` : '';
  const box = modal(existing ? `Editar ${labels[kind].toLowerCase()}` : `Nova ${labels[kind].toLowerCase()}`, `<form>${existing ? '' : `<div class="form-grid">${field('Data', 'recorded_on', today(), 'date', `max="${today()}"`, true)}${kind === 'anamnesis' && tpls.length ? select('Modelo', 'template_id', [['', 'Somente campos padrão'], ...tpls.map(t => [t.id, `${t.name} · ${m.contexts[t.context] || t.context} · ${m.age_bands[t.age_band] || t.age_band} · v${t.current_version}`])], '') : ''}</div>`}
    ${kind === 'anamnesis' ? `<div class="form-grid">${select('Quem forneceu as informações', 'informant', Object.entries(m.sources), x.informant || 'patient_report')}</div>` : ''}<div class="oc-state-grid">${std}</div>${tags}<div data-answers>${answers(tplFields)}</div>
    ${existing ? '' : check('Finalizar ao salvar (o original fica preservado; depois, só adendos)', 'finalize', false)}<p class="small muted">Conteúdo cifrado, visível só para a equipe de cuidado. Colete apenas o que for pertinente.</p>${formFoot()}</form>`, true);
  const sel = box.querySelector('[name=template_id]');
  sel?.addEventListener('change', () => { const t = tpls.find(z => Number(z.id) === Number(sel.value)); box.querySelector('[data-answers]').innerHTML = answers(t?.fields || []); });
  formHandler(box, (d, f) => {
    const fields = existing ? tplFields : (tpls.find(z => Number(z.id) === Number(d.template_id))?.fields || []);
    const content = kind === 'anamnesis' ? Object.fromEntries(Object.keys(m.standard_fields).map(k => [k, readState(f, k)])) : { notes: d.c_notes };
    const body = { informant: d.informant, content, alert_tags: Object.keys(m.alert_tags).filter(k => f.elements['tag_' + k]?.checked), answers: Object.fromEntries(fields.map(q => [q.key, readAnswer(f, q)])) };
    if (existing) return api(`records/${existing.id}`, { body: { ...body, version: existing.version } });
    return api('records', { body: { ...body, patient_id: Number(patientId), kind, recorded_on: d.recorded_on, template_id: d.template_id || null, finalize: !!f.elements.finalize?.checked } });
  }, async r => { closeModal(); toast('Registro salvo.'); refresh(); await recordOpen(existing ? existing.id : r.id); });
}
const addendaHtml = list => list?.length ? `<h3>Adendos</h3><ul class="oc-addenda">${list.map(a => `<li><strong>${h(datetime(a.created_at))}</strong> · ${h(a.author_name)} · <em>${h(a.reason)}</em><div class="record-text">${h(a.text)}</div></li>`).join('')}</ul>` : '';
export function recordBody(r) {
  const x = r.content; const list = Object.entries(r.labels).map(([k, l]) => [l, shown(x[k])]).filter(([, v]) => v);
  const tags = (x.alert_tags || []).map(t => r.alert_tags[t] || t);
  const ans = r.template?.fields?.length ? `<h3>${h(r.template.name)} (v${r.template.version})</h3><dl class="details-list">${r.template.fields.map(f => `<div><dt>${h(f.label)}</dt><dd>${h(shown(x.answers?.[f.key]) || '—')}</dd></div>`).join('')}</dl>` : '';
  const src = r.kind === 'anamnesis' && x.informant ? `<p class="small muted">Fonte das informações: ${h(r.sources?.[x.informant] || x.informant)}</p>` : '';
  return `${src}${list.length ? `<dl class="details-list">${list.map(([k, v]) => `<div><dt>${h(k)}</dt><dd class="record-text">${h(v)}</dd></div>`).join('')}</dl>` : '<p class="muted">Sem conteúdo.</p>'}${tags.length ? `<p class="notice notice--error"><strong>Marcadores:</strong> ${h(tags.join(', '))}</p>` : ''}${ans}`;
}
export async function recordOpen(id) {
  const r = await api(`records/${id}`); state.openRecord = r;
  modal(`${labels[r.kind]} · ${dateLabel(r.recorded_on)}`, `<p class="small muted">${h(r.professional_name)} · ${badge(r.status)}${r.finalized_at ? ' · finalizado em ' + h(datetime(r.finalized_at)) : ''}</p>${recordBody(r)}${addendaHtml(r.addenda)}
    <div class="actions oc-modal-actions">${r.can_edit ? button('Editar', 'record-edit', r.id) + button('Finalizar', 'record-finalize', r.id, 'btn btn--primary') : ''}${r.can_addendum ? button('+ Adendo', 'addendum-new', `records|${r.id}`) : ''}</div>`, true);
}
function addendumForm(entity, id) {
  const box = modal('Adendo identificado', `<form><p class="small muted">O registro original não é alterado. O adendo guarda autor, data e justificativa.</p>${field('Justificativa *', 'reason', '', 'text', 'minlength="5" maxlength="500" required')}${area('Texto do adendo *', 'text', '', 'minlength="3" maxlength="6000" required')}${formFoot('Registrar adendo')}</form>`);
  formHandler(box, d => api(`${entity}/${id}/addendum`, { body: d }), async () => { closeModal(); toast('Adendo registrado.'); refresh(); });
}
export async function anamnesisTemplateForm(id = '') {
  const r = await meta(); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const types = [['text', 'Texto curto'], ['textarea', 'Texto longo'], ['number', 'Número'], ['score', 'Escore'], ['select', 'Seleção'], ['boolean', 'Sim/Não'], ['date', 'Data']];
  const row = (f = {}) => `<div class="oc-entry-row oc-entry-row--field">${field('Identificador', 'f_key', f.key || '', 'text', 'maxlength="40" pattern="[a-z0-9_]+" placeholder="ex.: turno_escolar"')}${field('Pergunta', 'f_label', f.label || '', 'text', 'maxlength="200"')}${select('Tipo', 'f_type', types, f.type || 'text')}${field('Opções (separe por ;)', 'f_options', (f.options || []).join('; '), 'text', 'maxlength="1000"')}${field('Unidade', 'f_unit', f.unit || '', 'text', 'maxlength="30"')}<label class="check"><input type="checkbox" name="f_required" ${f.required ? 'checked' : ''}> Obrigatória</label></div>`;
  const box = modal(t ? 'Editar modelo de perfil ocupacional' : 'Novo modelo de perfil ocupacional', `<form><div class="form-grid">${field('Nome', 'name', t?.name || '', 'text', 'maxlength="160"', true)}${select('Contexto', 'context', Object.entries(r.contexts), t?.context || 'geral', true)}${select('Faixa etária', 'age_band', Object.entries(r.age_bands), t?.age_band || 'todas', true)}</div><p class="small muted">Os campos padrão sempre aparecem. O modelo acrescenta perguntas; mudar perguntas gera nova versão, e perfis antigos guardam a versão usada.</p><div data-rows>${(t?.fields || []).map(row).join('')}${row()}</div><button class="btn btn--small" type="button" data-add>+ Pergunta</button>${check('Ativo', 'active', t ? !!Number(t.active) : true)}${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const rows = [...f.querySelectorAll('.oc-entry-row--field')].map(x => ({ key: x.querySelector('[name=f_key]').value.trim(), label: x.querySelector('[name=f_label]').value.trim(), type: x.querySelector('[name=f_type]').value, unit: x.querySelector('[name=f_unit]').value.trim(), required: x.querySelector('[name=f_required]').checked, options: x.querySelector('[name=f_options]').value.split(';').map(o => o.trim()).filter(Boolean) })).filter(x => x.key || x.label);
    rows.forEach(x => { if (x.type !== 'select') delete x.options; });
    return api(t ? `anamnesis/templates/${t.id}` : 'anamnesis/templates', { body: { name: d.name, context: d.context, age_band: d.age_band, fields: rows, active: f.elements.active.checked } }); }, async () => { metaCache = null; closeModal(); toast('Modelo salvo.'); refresh(); });
}

// ---------- Avaliações ----------
let instCache = null;
async function instruments() { if (!instCache) instCache = await api('instruments'); setTimeout(() => { instCache = null; }, 30000); return instCache; }
export async function avaliacoesPage() {
  const r = await instruments();
  return head('Avaliações', 'Instrumentos e protocolos cadastrados pela clínica, com versão, referência e licença. As avaliações de cada paciente ficam na ficha, aba Avaliações.', can('activities.manage') ? button('+ Instrumento', 'instrument-new', '', 'btn btn--primary') : '') +
    `<div class="notice notice--neutral">${h(r.note)}</div>` +
    panel(`${r.items.length} instrumento(s)`, r.items.length ? table(['Instrumento', 'Domínio', 'Versão', 'Referência / licença', 'Campos', 'Situação', ''], r.items.map(i => `<tr><td>${h(i.name)}</td><td>${h(r.domains[i.domain])}</td><td>${h(i.version_label || '—')}</td><td>${h(i.reference)}<small>${h(i.license_note)}</small></td><td>${i.fields.length}</td><td>${badge(Number(i.active) ? 'active' : 'inactive')}</td><td>${can('activities.manage') ? button('Editar', 'instrument-edit', i.id, 'btn btn--small') : ''}</td></tr>`)) : empty('Nenhum instrumento.', 'Avaliações também podem ser registradas sem instrumento: itens observados, nível de apoio, frequência, relatos e observações.'));
}
async function instrumentForm(id = '') {
  const r = await instruments(); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const row = (f = {}) => `<div class="oc-entry-row oc-entry-row--field">${field('Identificador', 'f_key', f.key || '', 'text', 'maxlength="40" pattern="[a-z0-9_]+"')}${field('Item / escore', 'f_label', f.label || '', 'text', 'maxlength="200"')}${select('Tipo', 'f_type', [['score', 'Escore'], ['number', 'Número'], ['text', 'Texto'], ['select', 'Seleção']], f.type || 'score')}${field('Unidade', 'f_unit', f.unit || '', 'text', 'maxlength="30"')}${field('Referência (opcional, informada por você)', 'f_reference', f.reference || '', 'text', 'maxlength="200"')}${field('Opções (;)', 'f_options', (f.options || []).join('; '), 'text', 'maxlength="1000"')}<label class="check"><input type="checkbox" name="f_required" ${f.required ? 'checked' : ''}> Obrigatório</label></div>`;
  const box = modal(t ? 'Editar instrumento' : 'Novo instrumento', `<form><div class="form-grid">${field('Nome', 'name', t?.name || '', 'text', 'maxlength="160"', true)}${select('Domínio', 'domain', Object.entries(r.domains), t?.domain || 'avd', true)}${field('Versão', 'version_label', t?.version_label || '', 'text', 'maxlength="40"')}${field('Referência bibliográfica / origem', 'reference', t?.reference || '', 'text', 'maxlength="500"')}${field('Licença / direito de uso', 'license_note', t?.license_note || '', 'text', 'maxlength="500"')}</div><div data-rows>${(t?.fields || []).map(row).join('')}${row()}</div><button class="btn btn--small" type="button" data-add>+ Item</button>${t ? check('Ativo', 'active', !!Number(t.active)) : check('Confirmo que a clínica tem direito de uso deste instrumento (protocolo próprio ou licença)', 'rights_confirmed', false, 'required')}<p class="small muted">Não reproduza testes protegidos sem autorização nem cadastre valores normativos que você não tem direito de usar.</p>${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const rows = [...f.querySelectorAll('.oc-entry-row--field')].map(x => ({ key: x.querySelector('[name=f_key]').value.trim(), label: x.querySelector('[name=f_label]').value.trim(), type: x.querySelector('[name=f_type]').value, unit: x.querySelector('[name=f_unit]').value.trim(), reference: x.querySelector('[name=f_reference]').value.trim(), required: x.querySelector('[name=f_required]').checked, options: x.querySelector('[name=f_options]').value.split(';').map(o => o.trim()).filter(Boolean) })).filter(x => x.key || x.label);
    rows.forEach(x => { if (x.type !== 'select') delete x.options; });
    return api(t ? `instruments/${t.id}` : 'instruments', { body: { ...d, fields: rows, rights_confirmed: !!f.elements.rights_confirmed?.checked, active: t ? f.elements.active.checked : true } }); }, async () => { instCache = null; closeModal(); toast('Instrumento salvo.'); refresh(); });
}
export async function assessmentsTab(patientId, writer) {
  const r = await api('assessments', { query: { patient_id: patientId } });
  return panel('Avaliações de desempenho ocupacional', r.items.length ? table(['Data', 'Domínio', 'Contexto', 'Instrumento', 'Profissional', 'Situação', ''], r.items.map(a => `<tr><td>${h(dateLabel(a.assessed_on))}</td><td>${h(r.domains[a.domain])}</td><td>${h(contextLabel(a.context))}</td><td>${h(a.instrument_name || '—')}</td><td>${h(a.professional_name)}</td><td>${badge(a.status)}</td><td>${button('Abrir', 'assessment-open', a.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma avaliação.', 'Registre AVD, AIVD, participação e habilidades: item, nível de apoio, frequência, adaptações, fonte (relato ou observação) e a interpretação feita por você.'), writer ? button('+ Avaliação', 'assessment-new', patientId, 'btn btn--small btn--primary') : '');
}
let levelsCache = null;
function measureRow(m = {}) {
  const st = m.state || 'value'; const lv = levelsCache || [];
  return `<div class="oc-measure-row">${field('Atividade / item', 'm_label', m.label || '', 'text', 'maxlength="120" placeholder="Ex.: Vestir camiseta"')}${select('Situação', 'm_state', STATES, st)}${select('Nível de apoio', 'm_support', [['', '—'], ...lv.map(l => [l.key, l.label])], m.support || '')}${field('Frequência / desempenho', 'm_frequency', m.frequency || '', 'text', 'maxlength="120" placeholder="Ex.: 2 de 3 tentativas"')}${field('Valor numérico', 'm_value', m.value ?? '', 'text', 'inputmode="decimal" maxlength="12"')}${field('Unidade', 'm_unit', m.unit || '', 'text', 'maxlength="30" placeholder="min, itens, %"')}${field('Método', 'm_method', m.method || '', 'text', 'maxlength="120"')}${select('Fonte', 'm_source', SOURCES, m.source || 'observation')}${field('Adaptações', 'm_adaptations', m.adaptations || '', 'text', 'maxlength="300"')}${field('Observação', 'm_note', m.note || '', 'text', 'maxlength="300"')}<button class="btn btn--small btn--text" type="button" data-del-measure aria-label="Remover item">Remover</button></div>`;
}
async function assessmentForm(patientId, existing = null) {
  const r = await instruments(); const x = existing?.content || {}; const domain = existing?.domain || 'avd';
  if (!levelsCache) levelsCache = (await api('assessments', { query: { patient_id: patientId } })).support_levels;
  const inst = existing?.instrument || null;
  const scores = i => i ? `<fieldset class="full"><legend>${h(i.name)} ${h(i.version_label || '')}</legend><div class="oc-state-grid">${i.fields.map(f => answerInput(f, (x.scores || {})[f.key])).join('')}</div></fieldset>` : '';
  const box = modal(existing ? 'Editar avaliação' : 'Nova avaliação', `<form><div class="form-grid">${existing ? `<p class="full">${h(existing.domain_label)} · ${h(existing.context_label)} · ${h(dateLabel(existing.assessed_on))}</p>` : `${select('Domínio', 'domain', Object.entries(r.domains), domain, true)}${select('Contexto', 'context', CONTEXTS, 'clinico', true)}${field('Data', 'assessed_on', today(), 'date', `max="${today()}"`, true)}${select('Instrumento (opcional)', 'instrument_id', [['', 'Sem instrumento'], ...r.items.filter(i => Number(i.active)).map(i => [i.id, `${i.name} ${i.version_label || ''} · ${r.domains[i.domain]}`])], '')}`}</div>
    ${field('Método', 'method', x.method || '', 'text', 'maxlength="300"')}${area('Condições de observação', 'conditions', x.conditions || '', 'maxlength="1000" rows="2"')}${area('Observação clínica', 'observations', x.observations || '', 'maxlength="8000" rows="3"')}
    <div class="form-grid">${area('Relato do paciente', 'patient_report', x.patient_report || '', 'maxlength="4000" rows="2"')}${area('Relato do cuidador / responsável', 'caregiver_report', x.caregiver_report || '', 'maxlength="4000" rows="2"')}</div>
    <div data-scores>${scores(inst)}</div><fieldset class="full"><legend>Itens avaliados</legend><div data-measures>${(x.measures || []).map(m => measureRow(m)).join('')}</div><button class="btn btn--small" type="button" data-add-measure>+ Item</button><small class="muted">Nível de apoio é uma categoria ordinal da escala configurada. Valores numéricos exigem unidade; comparações só entre itens com a mesma unidade e método. O sistema não converte medidas em diagnóstico.</small></fieldset>
    ${area('Interpretação registrada pelo profissional', 'interpretation', x.interpretation || '', 'maxlength="8000" rows="3"')}${existing ? '' : check('Finalizar ao salvar', 'finalize', false)}${formFoot()}</form>`, true);
  const bindDel = () => box.querySelectorAll('[data-del-measure]').forEach(b => b.onclick = () => b.closest('.oc-measure-row').remove());
  box.querySelector('[data-add-measure]').onclick = () => { box.querySelector('[data-measures]').insertAdjacentHTML('beforeend', measureRow({})); bindDel(); }; bindDel();
  box.querySelector('[name=instrument_id]')?.addEventListener('change', e => { const i = r.items.find(z => Number(z.id) === Number(e.target.value)); box.querySelector('[data-scores]').innerHTML = scores(i); if (i) box.querySelector('[name=domain]').value = i.domain; });
  formHandler(box, (d, f) => {
    const i = existing ? inst : r.items.find(z => Number(z.id) === Number(d.instrument_id));
    const measures = [...f.querySelectorAll('.oc-measure-row')].map(row => { const v = n => row.querySelector(`[name=${n}]`)?.value ?? ''; return { label: v('m_label'), state: v('m_state'), support: v('m_support'), frequency: v('m_frequency'), value: v('m_value'), unit: v('m_unit'), method: v('m_method'), source: v('m_source'), adaptations: v('m_adaptations'), note: v('m_note') }; }).filter(m => m.label);
    const body = { method: d.method, conditions: d.conditions, observations: d.observations, patient_report: d.patient_report, caregiver_report: d.caregiver_report, interpretation: d.interpretation, measures, scores: i ? Object.fromEntries(i.fields.map(q => [q.key, readAnswer(f, q)])) : {} };
    if (existing) return api(`assessments/${existing.id}`, { body: { ...body, version: existing.version } });
    return api('assessments', { body: { ...body, patient_id: Number(patientId), domain: d.domain, context: d.context, assessed_on: d.assessed_on, instrument_id: d.instrument_id || null, finalize: !!f.elements.finalize?.checked } });
  }, async res => { closeModal(); toast('Avaliação salva.'); refresh(); await assessmentOpen(existing ? existing.id : res.id); });
}
async function assessmentOpen(id) {
  const a = await api(`assessments/${id}`); state.openAssessment = a; levelsCache = a.support_levels; const x = a.content;
  const ms = x.measures.length ? table(['Atividade / item', 'Registro'], x.measures.map((m, i) => `<tr><td>${h(m.label)}</td><td>${h(a.measure_texts[i])}</td></tr>`)) : '';
  const sc = a.instrument ? `<h3>${h(a.instrument.name)} ${h(a.instrument.version_label || '')}</h3><dl class="details-list">${a.instrument.fields.map(f => `<div><dt>${h(f.label)}${f.unit ? ` (${h(f.unit)})` : ''}</dt><dd>${h(shown(x.scores?.[f.key]) || '—')}</dd></div>`).join('')}</dl>` : '';
  modal(`Avaliação · ${a.domain_label} · ${dateLabel(a.assessed_on)}`, `<p class="small muted">${h(a.context_label)} · ${h(a.professional_name)} · ${badge(a.status)}</p><dl class="details-list">${[['Método', x.method], ['Condições de observação', x.conditions], ['Observação clínica', x.observations], ['Relato do paciente', x.patient_report], ['Relato do cuidador / responsável', x.caregiver_report], ['Interpretação registrada pelo profissional', x.interpretation]].filter(z => z[1]).map(([k, v]) => `<div><dt>${h(k)}</dt><dd class="record-text">${h(v)}</dd></div>`).join('')}</dl>${sc}${ms}${addendaHtml(a.addenda)}
    <div class="actions oc-modal-actions">${a.can_edit ? button('Editar', 'assessment-edit', a.id) + button('Finalizar', 'assessment-finalize', a.id, 'btn btn--primary') : ''}${a.can_addendum ? button('+ Adendo', 'addendum-new', `assessments|${a.id}`) : ''}</div>`, true);
}
export async function recordsTab(patientId, writer, alerts) {
  const r = await api('records', { query: { patient_id: patientId } });
  return panel('Perfil ocupacional e anotações', r.items.length ? table(['Data', 'Tipo', 'Profissional', 'Situação', ''], r.items.map(x => `<tr><td>${h(dateLabel(x.recorded_on))}</td><td>${h(labels[x.kind])}${x.template_name ? `<small>${h(x.template_name)}</small>` : ''}${Number(x.addenda) ? `<small>${Number(x.addenda)} adendo(s)</small>` : ''}</td><td>${h(x.professional_name)}</td><td>${badge(x.status)}</td><td>${button('Abrir', 'record-open', x.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum registro.'), writer ? `<div class="actions">${button('+ Perfil ocupacional', 'record-new', `${patientId}|anamnesis`, 'btn btn--small btn--primary')}${button('+ Anotação', 'record-new', `${patientId}|note`, 'btn btn--small')}${button('Prontuário em PDF', 'record-pdf', patientId, 'btn btn--small btn--text')}</div>` : '');
}
async function exportForm(patientId) {
  const box = modal('Compartilhamento autorizado', `<form><div class="form-grid">${select('Tipo de destinatário', 'recipient_kind', [['other', 'Outro'], ['school', 'Escola'], ['external_team', 'Equipe externa / outro profissional'], ['patient', 'Paciente'], ['guardian', 'Responsável']], 'school', true)}${field('Destinatário', 'recipient', '', 'text', 'maxlength="200" placeholder="Ex.: Escola X, Dra. Fulana (neurologista)"', true)}${field('Finalidade', 'purpose', '', 'text', 'maxlength="300"', true)}${field('De', 'from', '', 'date', '', true)}${field('Até', 'to', today(), 'date', `max="${today()}"`, true)}</div><fieldset class="full"><legend>Seções (somente registros finalizados)</legend>${check('Perfil ocupacional e anotações', 'records', false)}${check('Avaliações', 'assessments', true)}${check('Planos terapêuticos', 'plans', true)}${check('Sessões', 'sessions', false)}${check('Adaptações ambientais e de rotina', 'adaptations', true)}</fieldset><p class="small muted">Escola ou equipe externa: exige a autorização de compartilhamento registrada em Consentimentos (e responsável legal para menores). O envio fica registrado com destinatário, finalidade, período, seções e autor. Compartilhe só o necessário.</p>${formFoot('Gerar PDF')}</form>`);
  formHandler(box, async (d, f) => { const r = await fetch(new URL(`../../api/occupational.php?r=record/export`, import.meta.url), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: JSON.stringify({ patient_id: Number(patientId), recipient_kind: d.recipient_kind, recipient: d.recipient, purpose: d.purpose, from: d.from, to: d.to, sections: ['records', 'assessments', 'plans', 'sessions', 'adaptations'].filter(k => f.elements[k].checked) }) });
    if (!r.ok || !(r.headers.get('content-type') || '').includes('pdf')) { const j = await r.json().catch(() => ({})); throw new Error(j.error?.message || 'Não foi possível exportar.'); }
    const url = URL.createObjectURL(await r.blob()); const a = document.createElement('a'); a.href = url; a.download = `exportacao-${patientId}.pdf`; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 4000); }, async () => { closeModal(); toast('Exportação gerada e registrada.'); refresh(); });
}
export function clinicActions(id, a2) {
  return {
    'record-new': () => recordForm(id, a2 || 'anamnesis'), 'record-open': () => recordOpen(id), 'record-edit': () => recordForm(state.openRecord.patient_id, '', state.openRecord),
    'record-finalize': () => confirmAction('Finalizar registro', 'Depois de finalizado, o original é preservado e só recebe adendos identificados. Campos obrigatórios do modelo são verificados.', () => api(`records/${id}/finalize`, { body: { version: state.openRecord.version } }), { label: 'Finalizar' }),
    'addendum-new': () => addendumForm(id, a2),
    'anamnesis-template-new': () => anamnesisTemplateForm(), 'anamnesis-template-edit': () => anamnesisTemplateForm(id),
    'instrument-new': () => instrumentForm(), 'instrument-edit': () => instrumentForm(id),
    'assessment-new': () => assessmentForm(id), 'assessment-open': () => assessmentOpen(id), 'assessment-edit': () => assessmentForm(state.openAssessment.patient_id, state.openAssessment),
    'assessment-finalize': () => confirmAction('Finalizar avaliação', 'O original fica preservado; correções só por adendo.', () => api(`assessments/${id}/finalize`, { body: { version: state.openAssessment.version } }), { label: 'Finalizar' }),
    'record-export': () => exportForm(id),
  };
}

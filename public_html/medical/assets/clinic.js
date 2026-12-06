import { state, api, h, today, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, head, saveDownload } from './core.js';

// Vortexis Medical: histórico clínico, anotações, modelos por especialidade e adendos.
// Cada campo aceita valor, "não avaliado" ou "não se aplica". Nada é classificado, sugerido ou inferido automaticamente.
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

export async function recordForm(patientId, kind = 'history', existing = null) {
  const m = await meta(); kind = existing?.kind || kind; const x = existing?.content || {};
  const tpls = m.items.filter(t => Number(t.active) && t.kind === 'history'); const tplFields = existing ? existing.template?.fields || [] : [];
  const std = kind === 'history' ? Object.entries(m.standard_fields).map(([k, l]) => stateField(l, 'c_' + k, x[k], `<textarea name="c_${k}" rows="2" maxlength="6000" aria-label="${h(l)}">${h(valueOf(x[k]))}</textarea>`)).join('') : area('Anotação', 'c_notes', x.notes || '', 'maxlength="6000" rows="6"');
  const tags = '';
  const answers = fields => fields.length ? `<fieldset class="full"><legend>Campos do modelo</legend><div class="oc-state-grid">${fields.map(f => answerInput(f, (x.answers || {})[f.key])).join('')}</div></fieldset>` : '';
  const box = modal(existing ? `Editar ${labels[kind].toLowerCase()}` : `Nova ${labels[kind].toLowerCase()}`, `<form>${existing ? '' : `<div class="form-grid">${field('Data', 'recorded_on', today(), 'date', `max="${today()}"`, true)}${kind === 'history' && tpls.length ? select('Modelo', 'template_id', [['', 'Somente campos padrão'], ...tpls.map(t => [t.id, `${t.name}${t.specialty ? ' · ' + t.specialty : ''} · ${m.age_bands[t.age_band] || t.age_band} · v${t.current_version}`])], '') : ''}</div>`}
    ${kind === 'history' ? `<div class="form-grid">${select('Quem forneceu as informações', 'informant', Object.entries(m.informants), x.informant || Object.keys(m.informants)[0])}</div>` : ''}<div class="oc-state-grid">${std}</div>${tags}<div data-answers>${answers(tplFields)}</div>
    ${existing ? '' : check('Finalizar ao salvar (o original fica preservado; depois, só adendos)', 'finalize', false)}<p class="small muted">Conteúdo cifrado, visível só para a equipe de cuidado. Colete apenas o que for pertinente.</p>${formFoot()}</form>`, true);
  const sel = box.querySelector('[name=template_id]');
  sel?.addEventListener('change', () => { const t = tpls.find(z => Number(z.id) === Number(sel.value)); box.querySelector('[data-answers]').innerHTML = answers(t?.fields || []); });
  formHandler(box, (d, f) => {
    const fields = existing ? tplFields : (tpls.find(z => Number(z.id) === Number(d.template_id))?.fields || []);
    const content = kind === 'history' ? Object.fromEntries(Object.keys(m.standard_fields).map(k => [k, readState(f, k)])) : { notes: d.c_notes };
    const body = { informant: d.informant, content, answers: Object.fromEntries(fields.map(q => [q.key, readAnswer(f, q)])) };
    if (existing) return api(`records/${existing.id}`, { body: { ...body, version: existing.version } });
    return api('records', { body: { ...body, patient_id: Number(patientId), kind, recorded_on: d.recorded_on, template_id: d.template_id || null, finalize: !!f.elements.finalize?.checked } });
  }, async r => { closeModal(); toast('Registro salvo.'); refresh(); await recordOpen(existing ? existing.id : r.id); });
}
const addendaHtml = list => list?.length ? `<h3>Adendos</h3><ul class="oc-addenda">${list.map(a => `<li><strong>${h(datetime(a.created_at))}</strong> · ${h(a.author_name)} · <em>${h(a.reason)}</em><div class="record-text">${h(a.text)}</div></li>`).join('')}</ul>` : '';
export function recordBody(r) {
  const x = r.content; const list = Object.entries(r.labels).map(([k, l]) => [l, shown(x[k])]).filter(([, v]) => v);
  const tags = [];
  const ans = r.template?.fields?.length ? `<h3>${h(r.template.name)} (v${r.template.version})</h3><dl class="details-list">${r.template.fields.map(f => `<div><dt>${h(f.label)}</dt><dd>${h(shown(x.answers?.[f.key]) || '—')}</dd></div>`).join('')}</dl>` : '';
  const src = r.kind === 'history' && x.informant ? `<p class="small muted">Fonte das informações: ${h(r.informants?.[x.informant] || x.informant)}</p>` : '';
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
export const addendum = (entity, id) => addendumForm(entity, id);
export async function anamnesisTemplateForm(id = '') {
  const r = await meta(); const t = r.items.find(x => Number(x.id) === Number(id)) || null;
  const types = [['text', 'Texto curto'], ['textarea', 'Texto longo'], ['number', 'Número'], ['score', 'Escore'], ['select', 'Seleção'], ['boolean', 'Sim/Não'], ['date', 'Data']];
  const row = (f = {}) => `<div class="oc-entry-row oc-entry-row--field">${field('Identificador', 'f_key', f.key || '', 'text', 'maxlength="40" pattern="[a-z0-9_]+" placeholder="ex.: tabagismo_macos_ano"')}${field('Pergunta', 'f_label', f.label || '', 'text', 'maxlength="200"')}${select('Tipo', 'f_type', types, f.type || 'text')}${field('Opções (separe por ;)', 'f_options', (f.options || []).join('; '), 'text', 'maxlength="1000"')}${field('Unidade', 'f_unit', f.unit || '', 'text', 'maxlength="30"')}<label class="check"><input type="checkbox" name="f_required" ${f.required ? 'checked' : ''}> Obrigatória</label></div>`;
  const box = modal(t ? 'Editar modelo' : 'Novo modelo clínico', `<form><div class="form-grid">${field('Nome', 'name', t?.name || '', 'text', 'maxlength="160"', true)}${select('Uso', 'kind', Object.entries(r.kinds), t?.kind || 'history', true, t ? 'disabled' : '')}${field('Especialidade', 'specialty', t?.specialty || '', 'text', 'maxlength="120" placeholder="Ex.: Cardiologia, Pediatria"')}${select('Faixa etária', 'age_band', Object.entries(r.age_bands), t?.age_band || 'todas', true)}</div><p class="small muted">Os campos padrão (histórico ou SOAP) sempre aparecem. O modelo acrescenta perguntas; mudar perguntas gera nova versão, e registros antigos guardam a versão usada.</p><div data-rows>${(t?.fields || []).map(row).join('')}${row()}</div><button class="btn btn--small" type="button" data-add>+ Pergunta</button>${check('Ativo', 'active', t ? !!Number(t.active) : true)}${formFoot()}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-rows]').insertAdjacentHTML('beforeend', row()));
  formHandler(box, (d, f) => { const rows = [...f.querySelectorAll('.oc-entry-row--field')].map(x => ({ key: x.querySelector('[name=f_key]').value.trim(), label: x.querySelector('[name=f_label]').value.trim(), type: x.querySelector('[name=f_type]').value, unit: x.querySelector('[name=f_unit]').value.trim(), required: x.querySelector('[name=f_required]').checked, options: x.querySelector('[name=f_options]').value.split(';').map(o => o.trim()).filter(Boolean) })).filter(x => x.key || x.label);
    rows.forEach(x => { if (x.type !== 'select') delete x.options; });
    return api(t ? `anamnesis/templates/${t.id}` : 'anamnesis/templates', { body: { name: d.name, kind: t?.kind || d.kind, specialty: d.specialty, age_band: d.age_band, fields: rows, active: f.elements.active.checked } }); }, async () => { metaCache = null; closeModal(); toast('Modelo salvo.'); refresh(); });
}

export async function recordsTab(patientId, writer, alerts) {
  const r = await api('records', { query: { patient_id: patientId } });
  return panel('Histórico clínico e anotações', r.items.length ? table(['Data', 'Tipo', 'Profissional', 'Situação', ''], r.items.map(x => `<tr><td>${h(dateLabel(x.recorded_on))}</td><td>${h(labels[x.kind])}${x.template_name ? `<small>${h(x.template_name)}</small>` : ''}${Number(x.addenda) ? `<small>${Number(x.addenda)} adendo(s)</small>` : ''}</td><td>${h(x.professional_name)}</td><td>${badge(x.status)}</td><td>${button('Abrir', 'record-open', x.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum registro.'), writer ? `<div class="actions">${button('+ Histórico clínico', 'record-new', `${patientId}|history`, 'btn btn--small btn--primary')}${button('+ Anotação', 'record-new', `${patientId}|note`, 'btn btn--small')}${button('Prontuário em PDF', 'record-pdf', patientId, 'btn btn--small btn--text')}${button('Compartilhar (PDF)', 'record-export', patientId, 'btn btn--small btn--text')}</div>` : '');
}
async function exportForm(patientId) {
  const r = null; const kinds = r?.recipient_kinds || { patient: 'Paciente', guardian: 'Responsável legal', professional: 'Outro profissional de saúde', insurer: 'Operadora / auditoria', other: 'Outro' };
  const secs = r?.sections || { summary: 'Alergias, medicamentos e sinais vitais', history: 'Histórico clínico e anotações', encounters: 'Consultas', exams: 'Exames' };
  const box = modal('Compartilhamento autorizado', `<form><div class="form-grid">${select('Tipo de destinatário', 'recipient_kind', Object.entries(kinds), 'professional', true)}${field('Destinatário', 'recipient', '', 'text', 'maxlength="200" placeholder="Ex.: Dra. Fulana (cardiologista)"', true)}${field('Finalidade', 'purpose', '', 'text', 'maxlength="300"', true)}${field('De', 'from', '', 'date', '', true)}${field('Até', 'to', today(), 'date', `max="${today()}"`, true)}</div><fieldset class="full"><legend>Seções (somente registros finalizados)</legend>${Object.entries(secs).map(([k, l]) => check(l, 'sec_' + k, k !== 'history')).join('')}</fieldset><p class="small muted">Para terceiros exige o consentimento de compartilhamento externo registrado. O envio fica registrado com destinatário, finalidade, período, seções e autor. Compartilhe só o necessário.</p>${formFoot('Gerar PDF')}</form>`);
  formHandler(box, async (d, f) => { const res = await fetch(new URL(`../../api/medical.php?r=record/export`, import.meta.url), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: JSON.stringify({ patient_id: Number(patientId), recipient_kind: d.recipient_kind, recipient: d.recipient, purpose: d.purpose, from: d.from, to: d.to, sections: Object.keys(secs).filter(k => f.elements['sec_' + k].checked) }) });
    if (!res.ok || !(res.headers.get('content-type') || '').includes('pdf')) { const j = await res.json().catch(() => ({})); throw new Error(j.error?.message || 'Não foi possível exportar.'); }
    const url = URL.createObjectURL(await res.blob()); const a = document.createElement('a'); a.href = url; a.download = `prontuario-${patientId}.pdf`; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 4000); }, async () => { closeModal(); toast('Exportação gerada e registrada.'); refresh(); });
}
export function clinicActions(id, a2) {
  return {
    'record-new': () => recordForm(id, a2 || 'history'), 'record-open': () => recordOpen(id), 'record-edit': () => recordForm(state.openRecord.patient_id, '', state.openRecord),
    'record-finalize': () => confirmAction('Finalizar registro', 'Depois de finalizado, o original é preservado e só recebe adendos identificados. Campos obrigatórios do modelo são verificados.', () => api(`records/${id}/finalize`, { body: { version: state.openRecord.version } }), { label: 'Finalizar' }),
    'addendum-new': () => addendumForm(id, a2),
    'anamnesis-template-new': () => anamnesisTemplateForm(), 'anamnesis-template-edit': () => anamnesisTemplateForm(id),
    'record-export': () => exportForm(id),
  };
}

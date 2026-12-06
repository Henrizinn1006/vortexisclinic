import { state, api, h, money, moneyInput, today, dateLabel, datetime, timeLabel, labels, badge, can, isManager, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, head, saveDownload, proOptions } from './core.js';
import { addendum } from './clinic.js';

// Vortexis Medical: consulta (SOAP), resumo clínico, exames, documentos, fila de recepção, catálogos, convênios e guias.
// O sistema registra e organiza o que o médico escreve. Não diagnostica, não prescreve, não sugere códigos nem condutas.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const done = (message = 'Alterações salvas.') => async () => { closeModal(); toast(message); refresh(); };
const SEV = { leve: 'Leve', moderada: 'Moderada', grave: 'Grave', desconhecida: 'Não informada' };
const SRC = [['patient_report', 'Relato do paciente'], ['guardian_report', 'Relato do responsável'], ['professional', 'Informado pelo médico'], ['document', 'Documento / laudo externo']];
const EXAM = { requested: 'Solicitado', collected: 'Coletado', resulted: 'Com resultado', canceled: 'Cancelado' };
const GUIDE = { open: 'Aberta', sent: 'Enviada (fora do sistema)', paid: 'Paga', partial: 'Paga parcialmente', denied: 'Glosada', canceled: 'Cancelada' };
const isDoctor = () => !!state.user?.is_professional && can('clinical.write');
const addendaHtml = list => list?.length ? `<h3>Adendos</h3><ul class="oc-addenda">${list.map(a => `<li><strong>${h(datetime(a.created_at))}</strong> · ${h(a.author_name)} · <em>${h(a.reason)}</em><div class="record-text">${h(a.text)}</div></li>`).join('')}</ul>` : '';
export const allergyBanner = al => al?.allergies?.length ? `<div class="notice notice--error md-allergy" role="note"><strong>Alergias registradas:</strong> ${al.allergies.map(a => `${h(a.substance)}${a.severity && a.severity !== 'desconhecida' ? ` (${h(SEV[a.severity] || a.severity)})` : ''}`).join(' · ')}</div>` : '';

// ---------- Consulta (SOAP) ----------
let catCache = null;
async function catalogs() { if (!catCache) catCache = (await api('catalogs')).items.filter(k => Number(k.active)); setTimeout(() => { catCache = null; }, 30000); return catCache; }
const hypRow = (cats, x = {}) => `<div class="oc-entry-row md-hyp">${select('Tipo', 'hy_kind', [['hypothesis', 'Hipótese diagnóstica'], ['confirmed', 'Diagnóstico registrado']], x.kind || 'hypothesis')}${select('Catálogo', 'hy_cat', [['', 'Sem código'], ...cats.map(k => [k.id, `${k.name} ${k.version}`])], x.catalog_id || '')}<label class="field"><span>Código</span><input name="hy_code" value="${h(x.code || '')}" maxlength="20" autocomplete="off" list="md-codes" placeholder="Digite para buscar"></label>${field('Descrição', 'hy_desc', x.description || '', 'text', 'maxlength="300"')}<button class="btn btn--small btn--text" type="button" data-hy-del aria-label="Remover hipótese">Remover</button></div>`;
export async function encounterStart(patientId, appointmentId = '') {
  const r = await api('encounters', { body: { patient_id: Number(patientId), appointment_id: appointmentId ? Number(appointmentId) : null } });
  refresh(); return encounterOpen(r.id);
}
export async function encounterOpen(id) {
  const e = await api(`encounters/${id}`); state.openEncounter = e; const x = e.content || {};
  const vit = e.vitals.length ? `<p class="small">${e.vitals.map(v => vitalText(v.values)).join('<br>')}</p>` : '<p class="small muted">Sem sinais vitais nesta consulta.</p>';
  if (!e.can_edit) {
    const groups = Object.entries(e.soap).map(([g, l]) => { const items = Object.entries(e.fields).filter(([, f]) => f.group === g && x[Object.keys(e.fields).find(k => e.fields[k] === f)]); return items.length ? `<h3>${h(l)}</h3><dl class="details-list">${Object.entries(e.fields).filter(([k, f]) => f.group === g && x[k]).map(([k, f]) => `<div><dt>${h(f.label)}</dt><dd class="record-text">${h(x[k])}</dd></div>`).join('')}</dl>` : ''; }).join('');
    const hyp = (x.hypotheses || []).length ? `<h3>Hipóteses / diagnósticos registrados pelo médico</h3><ul>${x.hypotheses.map(y => `<li>${h(e.hypothesis_kinds[y.kind] || y.kind)}: ${y.code ? `<strong>${h(y.code)}</strong> ` : ''}${h(y.description)}${y.catalog ? ` <small class="muted">(${h(y.catalog)})</small>` : ''}</li>`).join('')}</ul>` : '';
    return modal(`Consulta · ${datetime(e.started_at)}`, `${allergyBanner(e.alerts)}<p class="small muted">${h(e.professional_name)} · ${badge(e.status)}${e.finalized_at ? ` · finalizada em ${h(datetime(e.finalized_at))}` : ''}${e.content_hash ? ` · integridade ${h(e.content_hash.slice(0, 12))}` : ''}</p>${groups || '<p class="muted">Sem conteúdo.</p>'}${hyp}<h3>Sinais vitais</h3>${vit}${addendaHtml(e.addenda)}
      ${e.versions?.length ? `<details><summary>Histórico de versões (${e.versions.length})</summary><ul>${e.versions.map(v => `<li>v${Number(v.version)} · ${h(datetime(v.created_at))} · ${h(v.actor_name || '')}</li>`).join('')}</ul></details>` : ''}
      <div class="actions oc-modal-actions">${e.can_addendum ? button('+ Adendo', 'addendum-new', `encounters|${e.id}`) : ''}${isDoctor() ? button('Pedir exame', 'exam-order-new', `${e.patient_id}|${e.id}`) + button('Documento', 'document-new', e.patient_id) : ''}</div>`, true);
  }
  const cats = await catalogs();
  const groups = Object.entries(e.soap).map(([g, l]) => `<fieldset class="full md-soap"><legend>${h(g)} · ${h(l)}</legend>${Object.entries(e.fields).filter(([, f]) => f.group === g).map(([k, f]) => `<label class="field full"><span>${h(f.label)}${k === 'chief_complaint' ? ' *' : ''}</span><textarea name="c_${k}" rows="${f.max > 3000 ? 4 : 2}" maxlength="${f.max}">${h(x[k] || '')}</textarea></label>`).join('')}${g === 'A' ? `<div class="full"><p class="small muted">Hipóteses e códigos são escolhidos pelo médico. Códigos são conferidos no catálogo licenciado importado; nada é sugerido automaticamente.</p><div data-hyps>${(x.hypotheses || []).map(y => hypRow(cats, y)).join('')}</div><button class="btn btn--small" type="button" data-hy-add>+ Hipótese</button><datalist id="md-codes"></datalist></div>` : ''}</fieldset>`).join('');
  const box = modal(`Consulta em andamento · ${datetime(e.started_at)}`, `${allergyBanner(e.alerts)}<form>${groups}<div class="full"><h3>Sinais vitais</h3>${vit}${button('+ Sinais vitais', 'vitals-new', `${e.patient_id}|${e.id}`, 'btn btn--small')}</div>
    <p class="small muted">Rascunho salvo só por você. Para finalizar: queixa principal e avaliação ou conduta. Depois de finalizada, a consulta não muda; correções entram por adendo.</p><p class="form-error" role="alert" hidden></p>
    <div class="form-actions"><button class="btn" type="submit">Salvar rascunho</button><button class="btn btn--primary" type="button" data-finalize>Finalizar consulta</button>${button('Pedir exame', 'exam-order-new', `${e.patient_id}|${e.id}`, 'btn btn--text')}${button('Documento', 'document-new', e.patient_id, 'btn btn--text')}</div></form>`, true);
  const form = box.querySelector('form'); const err = form.querySelector('.form-error');
  box.querySelector('[data-hy-add]')?.addEventListener('click', () => box.querySelector('[data-hyps]').insertAdjacentHTML('beforeend', hypRow(cats)));
  box.addEventListener('click', ev => { if (ev.target.matches('[data-hy-del]')) ev.target.closest('.md-hyp').remove(); });
  let timer; box.addEventListener('input', ev => { if (!ev.target.matches('[name=hy_code]')) return; const row = ev.target.closest('.md-hyp'); const cat = row.querySelector('[name=hy_cat]').value; const q = ev.target.value.trim(); clearTimeout(timer); if (!cat || q.length < 2) return;
    timer = setTimeout(async () => { try { const r = await api('codes', { query: { q, catalog_id: cat } }); box.querySelector('#md-codes').innerHTML = r.items.map(c => `<option value="${h(c.code)}">${h(c.description)}</option>`).join(''); } catch { /* busca opcional */ } }, 250); });
  const content = () => ({ ...x, ...Object.fromEntries(Object.keys(e.fields).map(k => [k, form.elements['c_' + k].value])), hypotheses: [...box.querySelectorAll('.md-hyp')].map(r => ({ kind: r.querySelector('[name=hy_kind]').value, catalog_id: r.querySelector('[name=hy_cat]').value || null, code: r.querySelector('[name=hy_code]').value.trim(), description: r.querySelector('[name=hy_desc]').value.trim() })).filter(y => y.code || y.description) });
  form.addEventListener('submit', async ev => { ev.preventDefault(); err.hidden = true; try { await api(`encounters/${e.id}`, { body: { version: e.version, content: content() } }); toast('Rascunho salvo.'); refresh(); } catch (x2) { err.textContent = x2.message; err.hidden = false; } });
  box.querySelector('[data-finalize]').addEventListener('click', async () => { err.hidden = true; const c = content();
    try { await api(`encounters/${e.id}`, { body: { version: e.version, content: c } }); } catch (x2) { err.textContent = x2.message; err.hidden = false; return; }
    confirmAction('Finalizar consulta', 'Confirme que revisou o registro. Depois de finalizada, a consulta fica com código de integridade e só recebe adendos identificados.', () => api(`encounters/${e.id}/finalize`, { body: { version: e.version, content: c } }), { label: 'Finalizar' }); });
}
export async function encountersTab(patientId, writer) {
  const r = await api('encounters', { query: { patient_id: patientId } });
  return panel('Consultas', r.items.length ? table(['Início', 'Médico(a)', 'Situação', ''], r.items.map(e => `<tr><td>${h(datetime(e.started_at))}${Number(e.addenda) ? `<small>${Number(e.addenda)} adendo(s)</small>` : ''}</td><td>${h(e.professional_name)}</td><td>${badge(e.status)}</td><td>${button('Abrir', 'encounter-open', e.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma consulta registrada.'), writer && isDoctor() ? button('+ Consulta avulsa', 'encounter-start', `${patientId}|`, 'btn btn--small btn--primary') : '');
}

// ---------- Resumo clínico: alergias, medicamentos, sinais vitais ----------
let vitalDefs = null;
const vitalText = v => Object.entries(v || {}).map(([k, val]) => { const d = vitalDefs?.[k]; return `${h(d?.label || k)}: <strong>${h(String(val).replace('.', ','))}</strong> ${h(d?.unit || '')}`; }).join(' · ');
export async function summaryTab(patientId, writer) {
  const [al, me, vi] = await Promise.all([api('allergies', { query: { patient_id: patientId } }), api('medications', { query: { patient_id: patientId } }), api('vitals', { query: { patient_id: patientId } })]); vitalDefs = vi.definitions;
  const w = writer && isDoctor();
  return panel('Alergias', al.items.length ? table(['Substância', 'Reação', 'Gravidade', 'Fonte', 'Situação', ''], al.items.map(a => `<tr><td><strong>${h(a.substance)}</strong>${a.onset ? `<small>${h(a.onset)}</small>` : ''}</td><td>${h(a.reaction || '—')}</td><td>${h(SEV[a.severity] || a.severity)}</td><td>${h(al.sources?.[a.source] || a.source)}</td><td>${badge(a.status)}</td><td>${w && a.status === 'active' ? button('Inativar', 'allergy-off', a.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : empty('Nenhuma alergia registrada.', 'Ausência de registro não significa ausência de alergia.'), w ? button('+ Alergia', 'allergy-new', patientId, 'btn btn--small btn--primary') : '') +
    panel('Medicamentos em uso (informados)', me.items.length ? table(['Medicamento', 'Dose', 'Via / frequência', 'Fonte', 'Situação', ''], me.items.map(m => `<tr><td><strong>${h(m.name)}</strong>${m.started_on ? `<small>desde ${h(dateLabel(m.started_on))}</small>` : ''}</td><td>${h([m.dose, m.unit].filter(Boolean).join(' ') || '—')}</td><td>${h([m.route, m.frequency].filter(Boolean).join(' · ') || '—')}</td><td>${h(me.sources?.[m.source] || m.source)}</td><td>${badge(m.status === 'stopped' ? 'inactive' : m.status)}</td><td>${w && m.status === 'active' ? button('Suspender', 'medication-stop', m.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : empty('Nenhum medicamento registrado.'), w ? button('+ Medicamento', 'medication-new', patientId, 'btn btn--small') : '') +
    panel('Sinais vitais', vi.items.length ? table(['Data', 'Medidas', 'Registrado por', ''], vi.items.slice(0, 30).map(v => `<tr><td>${h(datetime(v.measured_at))}</td><td>${vitalText(v.values)}</td><td>${h(v.recorded_by)}</td><td>${w ? button('Marcar erro', 'vital-error', v.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : empty('Sem medidas.'), w ? button('+ Sinais vitais', 'vitals-new', `${patientId}|`, 'btn btn--small') : '');
}
async function vitalsForm(patientId, encounterId = '') {
  if (!vitalDefs) vitalDefs = (await api('vitals', { query: { patient_id: patientId } })).definitions;
  const box = modal('Sinais vitais', `<form><div class="form-grid">${Object.entries(vitalDefs).map(([k, d]) => field(`${d.label} (${d.unit})`, 'v_' + k, '', 'text', `inputmode="decimal" maxlength="8" placeholder="${d.min}–${d.max}"`)).join('')}</div><p class="small muted">Preencha só o que foi medido. Pressão arterial exige sistólica e diastólica. Valores fora da faixa física são recusados; nada é classificado como normal ou alterado.</p>${formFoot('Registrar')}</form>`, true);
  formHandler(box, d => api('vitals', { body: { patient_id: Number(patientId), encounter_id: encounterId ? Number(encounterId) : null, values: Object.fromEntries(Object.keys(vitalDefs).map(k => [k, d['v_' + k]]).filter(([, v]) => v !== '')) } }), async () => { closeModal(); toast('Sinais vitais registrados.'); refresh(); if (encounterId) await encounterOpen(encounterId); });
}

// ---------- Exames ----------
export async function examsTab(patientId, writer) {
  const r = await api('exams', { query: { patient_id: patientId } }); const w = writer && isDoctor();
  const res = r.results.map(x => `<tr><td>${h(dateLabel(x.reported_on))}<small>${h(x.lab || '')}</small></td><td>${(x.items || []).map(i => `${h(i.analyte)}: <strong>${h([i.value, i.unit].filter(Boolean).join(' '))}</strong>${i.reference ? ` <small class="muted">ref. ${h(i.reference)}</small>` : ''}${i.lab_flag ? ` <small>(${h(i.lab_flag)})</small>` : ''}`).join('<br>')}</td><td>${x.interpretation ? `<div class="record-text">${h(x.interpretation.text)}</div><small>${h(x.interpretation.by)} · ${h(datetime(x.interpretation.at))}</small>` : '<span class="muted">—</span>'}</td><td>${badge(x.status)}</td><td>${w ? (x.status === 'draft' ? button('Finalizar', 'exam-result-finalize', x.id, 'btn btn--small') : button('Interpretação', 'exam-interpret', x.id, 'btn btn--small') + button('Adendo', 'addendum-new', `exams/results|${x.id}`, 'btn btn--small btn--text')) : ''}</td></tr>`);
  return `<div class="notice notice--neutral">${h(r.note)}</div>` + panel('Pedidos de exame', r.orders.length ? table(['Data', 'Pedido', 'Médico(a)', 'Situação', ''], r.orders.map(o => `<tr><td>${h(dateLabel(o.requested_on))}${o.urgency === 'urgent' ? '<small>urgente</small>' : ''}</td><td class="record-text">${h(o.description)}</td><td>${h(o.professional_name)}</td><td>${h(EXAM[o.status] || o.status)}</td><td>${w && ['requested', 'collected'].includes(o.status) ? (o.status === 'requested' ? button('Coletado', 'exam-collected', o.id, 'btn btn--small') : '') + button('Resultado', 'exam-result-new', `${patientId}|${o.id}`, 'btn btn--small btn--primary') + button('Cancelar', 'exam-cancel', o.id, 'btn btn--small btn--text') : ''}</td></tr>`)) : empty('Nenhum pedido.'), w ? button('+ Pedido de exame', 'exam-order-new', `${patientId}|`, 'btn btn--small btn--primary') + button('+ Resultado externo', 'exam-result-new', `${patientId}|`, 'btn btn--small') : '') +
    panel('Resultados (transcritos do laudo) e interpretação médica', res.length ? table(['Data / laboratório', 'Resultado do laboratório', 'Interpretação do médico', 'Situação', ''], res) : empty('Nenhum resultado.'));
}
function examOrderForm(patientId, encounterId = '') {
  const box = modal('Pedido de exame', `<form>${area('Exames solicitados *', 'description', '', 'minlength="3" maxlength="4000" required rows="5"')}<div class="form-grid">${select('Prioridade', 'urgency', [['routine', 'Rotina'], ['urgent', 'Urgente']], 'routine')}${field('Data do pedido', 'requested_on', today(), 'date', `max="${today()}"`, true)}</div>${area('Observações', 'notes', '', 'maxlength="2000"')}<p class="small muted">O pedido é registrado no prontuário. Para entregar ao paciente, emita um documento do tipo encaminhamento ou relatório.</p>${formFoot('Registrar pedido')}</form>`);
  formHandler(box, d => api('exams/orders', { body: { ...d, patient_id: Number(patientId), encounter_id: encounterId ? Number(encounterId) : null } }), done('Pedido registrado.'));
}
const itemRow = (i = {}) => `<div class="oc-entry-row md-item">${field('Item', 'i_analyte', i.analyte || '', 'text', 'maxlength="120"')}${field('Valor', 'i_value', i.value || '', 'text', 'maxlength="60"')}${field('Unidade', 'i_unit', i.unit || '', 'text', 'maxlength="20" placeholder="g/dL"')}${field('Referência do laboratório', 'i_reference', i.reference || '', 'text', 'maxlength="120"')}${field('Marcação do laudo', 'i_lab_flag', i.lab_flag || '', 'text', 'maxlength="20" placeholder="H, L…"')}</div>`;
function examResultForm(patientId, orderId = '') {
  const box = modal('Resultado de exame', `<form><div class="form-grid">${field('Laboratório / origem', 'lab', '', 'text', 'maxlength="160"', true)}${field('Data do laudo', 'reported_on', today(), 'date', `max="${today()}"`, true)}</div><p class="small muted">Transcreva como está no laudo. Valor numérico exige unidade. A marcação (alto/baixo) é a do laboratório; o sistema não classifica nada.</p><div data-items>${itemRow()}${itemRow()}</div><button class="btn btn--small" type="button" data-add>+ Item</button>${area('Observações do laudo', 'notes', '', 'maxlength="4000"')}${check('Finalizar ao salvar', 'finalize', true)}${formFoot('Registrar resultado')}</form>`, true);
  box.querySelector('[data-add]').addEventListener('click', () => box.querySelector('[data-items]').insertAdjacentHTML('beforeend', itemRow()));
  formHandler(box, (d, f) => api('exams/results', { body: { patient_id: Number(patientId), order_id: orderId ? Number(orderId) : null, lab: d.lab, reported_on: d.reported_on, notes: d.notes, finalize: f.elements.finalize.checked,
    items: [...f.querySelectorAll('.md-item')].map(r => Object.fromEntries(['analyte', 'value', 'unit', 'reference', 'lab_flag'].map(k => [k, r.querySelector(`[name=i_${k}]`).value.trim()]))).filter(i => i.analyte) } }), done('Resultado registrado.'));
}
export async function examesPage() {
  if (!isDoctor()) return head('Exames', 'Pedidos e resultados ficam no prontuário de cada paciente, visíveis apenas à equipe de cuidado.') + empty('Área do médico', 'Abra a ficha do paciente para ver exames.');
  const r = await api('exams/pending');
  return head('Exames', 'Seus pedidos ainda sem resultado. Abra a ficha para registrar o resultado e a sua interpretação, separada do laudo.') +
    panel(`${r.items.length} pedido(s) pendente(s)`, r.items.length ? table(['Pedido em', 'Paciente', 'Situação', ''], r.items.map(o => `<tr><td>${h(dateLabel(o.requested_on))}</td><td>${h(o.patient_name)}</td><td>${h(EXAM[o.status])}</td><td><a class="btn btn--small" href="#paciente/${Number(o.patient_id)}/exames">Abrir</a></td></tr>`)) : empty('Nenhum pedido pendente.'));
}

// ---------- Documentos ----------
const KINDS = { attendance: 'Declaração de comparecimento', certificate: 'Atestado', referral: 'Encaminhamento', report: 'Relatório médico', prescription: 'Prescrição (impressa)', consent: 'Termo de consentimento', guidance: 'Orientações' };
async function documentNew(patientId) {
  const t = (await api('documents/templates')).items.filter(x => Number(x.active));
  const box = modal('Novo documento (rascunho)', `<form>${select('Origem', 'template_id', [['', 'Em branco'], ...t.map(x => [x.id, `${x.name} · ${KINDS[x.kind] || x.kind} · v${x.current_version}`])], '')}<div class="form-grid" data-blank>${select('Tipo', 'kind', Object.entries(KINDS), 'attendance', true)}${field('Título', 'title', 'Declaração de comparecimento', 'text', 'maxlength="160"')}</div><p class="small muted">Todo documento nasce como rascunho. Você revisa, confere seu CRM e finaliza. Não há assinatura digital certificada; o PDF traz linha para assinatura manuscrita e código de verificação. Receita eletrônica e medicamentos controlados não são suportados.</p>${formFoot('Criar rascunho')}</form>`);
  const tpl = box.querySelector('[name=template_id]'); tpl.addEventListener('change', () => { box.querySelector('[data-blank]').hidden = !!tpl.value; });
  box.querySelector('[name=kind]').addEventListener('change', ev => { box.querySelector('[name=title]').value = KINDS[ev.target.value]; });
  formHandler(box, d => api('documents', { body: d.template_id ? { patient_id: Number(patientId), template_id: Number(d.template_id) } : { patient_id: Number(patientId), kind: d.kind, title: d.title || KINDS[d.kind], body: '' } }), async r => { closeModal(); refresh(); await documentOpen(r.id); });
}
export async function documentOpen(id) {
  const d = await api(`documents/${id}`); state.openDocument = d; const draft = d.status === 'draft';
  const pro = d.professional || {};
  modal(d.title, `<p class="small muted">${h(d.kind_label)} · ${h(d.author_name)}${pro.crm ? ` · CRM ${h(pro.crm)}/${h(pro.crm_uf)}` : ''} · ${badge(d.status)} · versão ${d.version}${d.voided_at ? ` · <strong>ANULADO</strong>: ${h(d.void_reason || '')}` : ''}</p>${d.prescription_notice ? `<p class="notice">${h(d.prescription_notice)}</p>` : ''}
    ${draft && d.can_edit ? `<form id="doc-edit">${field('Título', 'title', d.title, 'text', 'maxlength="160" required')}<label class="field full"><span>Texto</span><textarea name="body" rows="14" maxlength="30000" required minlength="10">${h(d.body)}</textarea></label><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn" type="submit">Salvar rascunho</button>${button('Revisar e finalizar', 'document-finalize', d.id, 'btn btn--primary')}</div></form>` : `<div class="record-text oc-document">${h(d.body)}</div>`}
    ${!draft && d.content_hash ? `<p class="small muted">Código de verificação: <code>${h(d.content_hash.slice(0, 32))}</code> · finalizado em ${h(datetime(d.finalized_at))}</p>` : ''}${d.requires_acceptance ? (d.accepted_at ? `<p class="notice notice--neutral">Aceite registrado em ${h(datetime(d.accepted_at))}.</p>` : '<p class="notice">Aceite pendente.</p>') : ''}
    <div class="actions">${!draft ? button('Baixar PDF', 'document-pdf', d.id, 'btn btn--primary') : ''}${d.requires_acceptance && !d.accepted_at && !draft && !d.voided_at ? button('Registrar aceite', 'document-accept', d.id) : ''}${!draft && !d.voided_at && can('documents') ? button(d.portal_released_at ? 'Retirar do portal' : 'Liberar no portal', 'document-release', `${d.id}|${d.portal_released_at ? 0 : 1}`) : ''}${!draft && !d.voided_at ? button('Anular', 'document-void', d.id, 'btn btn--text') : ''}</div>`, true);
  const form = document.querySelector('#doc-edit');
  form?.addEventListener('submit', async ev => { ev.preventDefault(); const err = form.querySelector('.form-error'); err.hidden = true; try { await api(`documents/${d.id}`, { body: { title: form.elements.title.value, body: form.elements.body.value, version: state.openDocument.version } }); toast('Rascunho salvo.'); await documentOpen(d.id); } catch (x) { err.textContent = x.message; err.hidden = false; } });
}
async function documentFinalize(id) {
  const form = document.querySelector('#doc-edit'); const d = state.openDocument;
  if (form && (form.elements.body.value !== d.body || form.elements.title.value !== d.title)) { const r = await api(`documents/${id}`, { body: { title: form.elements.title.value, body: form.elements.body.value, version: d.version } }); d.version = r.version; }
  const rx = d.kind === 'prescription';
  confirmAction('Finalizar documento', 'Depois de finalizado, o texto não muda e recebe código de verificação. Para corrigir, anule e emita outro.', f => api(`documents/${id}/finalize`, { body: { version: d.version, confirm: true, no_controlled: rx ? !!document.querySelector('#modal [name=no_controlled]')?.checked : undefined } }), { label: 'Finalizar', extra: `${check('Revisei todo o conteúdo e meus dados profissionais (CRM/UF)', 'confirm_review', false, 'required')}${rx ? check('Esta prescrição não contém medicamento sujeito a controle especial', 'no_controlled', false, 'required') : ''}` });
}
export async function documentsTab(patientId) {
  const r = await api('documents', { query: { patient_id: patientId } });
  return panel('Documentos', r.items.length ? table(['Documento', 'Situação', 'Portal', ''], r.items.map(d => `<tr><td>${h(d.title)}<small>${h(KINDS[d.kind] || d.kind)} · ${h(datetime(d.created_at))} · ${h(d.author_name)}</small></td><td>${d.voided_at ? '<span class="badge badge--overdue">Anulado</span>' : badge(d.status)}</td><td>${d.portal_released_at ? 'Liberado' : '—'}</td><td>${button('Abrir', 'document-open', d.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum documento.'), can('documents') && isDoctor() ? button('+ Documento', 'document-new', patientId, 'btn btn--small btn--primary') : '');
}
export function verifyPanel() {
  return panel('Verificar documento', `<form class="filters" id="verify-form">${field('Código de verificação', 'code', '', 'text', 'minlength="16" maxlength="64" pattern="[a-fA-F0-9]+" placeholder="Impresso no rodapé do PDF"', true)}<button class="btn" type="submit">Verificar</button></form><div id="verify-out" class="panel__body"></div>`);
}
export function bindVerify(view) {
  const f = view.querySelector('#verify-form'); f?.addEventListener('submit', async ev => { ev.preventDefault(); const out = view.querySelector('#verify-out');
    try { const r = await api('documents/verify', { query: { code: f.elements.code.value.trim() } }); out.innerHTML = r.valid ? `<p class="notice notice--neutral">Documento válido: ${h(r.kind)} · ${h(r.title)} · finalizado em ${h(datetime(r.finalized_at))} · ${h(r.professional?.name || '')}${r.professional?.crm ? ` · CRM ${h(r.professional.crm)}/${h(r.professional.crm_uf)}` : ''}.</p>` : `<p class="notice notice--error">${h(r.voided ? 'Este documento foi anulado.' : r.message)}</p>`; }
    catch (x) { out.innerHTML = `<p class="notice notice--error">${h(x.message)}</p>`; } });
}

// ---------- Fila do dia (recepção e médico) ----------
export async function consultasPage() {
  const date = state.queueDate || today(); const r = await api('reception', { query: { date, professional_id: state.queuePro || '' } }); const mine = a => isDoctor() && Number(a.professional_id) === Number(state.user.id);
  const act = a => [can('reception.operate') && ['scheduled', 'confirmed'].includes(a.status) && date === today() ? button('Chegou', 'queue-arrive', `${a.id}|${a.version}`, 'btn btn--small btn--primary') : '',
    mine(a) && ['waiting', 'confirmed', 'scheduled', 'in_progress'].includes(a.status) ? button(a.encounter_id ? 'Continuar consulta' : 'Atender', a.encounter_id ? 'encounter-open' : 'encounter-start', a.encounter_id ? a.encounter_id : `${a.patient_id}|${a.id}`, 'btn btn--small btn--primary') : '',
    mine(a) && a.status === 'in_progress' && a.encounter_status === 'final' ? button('Concluir', 'appointment-complete', a.id, 'btn btn--small') : ''].join('');
  const row = a => `<tr><td>${h(timeLabel(a.start_at))}${a.arrived_at ? `<small>chegou ${h(timeLabel(a.arrived_at))}</small>` : ''}</td><td>${h(a.patient_name)}${Number(a.is_return) ? '<small>retorno</small>' : ''}</td><td>${h(a.professional_name)}<small>${h([a.service_name, a.room_name].filter(Boolean).join(' · '))}</small></td><td>${badge(a.status)}</td><td><div class="actions">${act(a)}</div></td></tr>`;
  const cols = ['Horário', 'Paciente', 'Médico(a)', 'Situação', ''];
  return head('Consultas do dia', 'Fila por ordem de chegada. A recepção registra a chegada; o médico abre a consulta, registra e finaliza antes de concluir. Nenhum motivo clínico aparece aqui.') +
    `<form class="filters" id="queue-filter">${field('Data', 'date', date, 'date')}${can('schedule.write') ? select('Médico(a)', 'professional_id', proOptions(true), state.queuePro || '') : ''}<button class="btn" type="submit">Aplicar</button></form>` +
    panel(`Aguardando (${r.queue.length})`, r.queue.length ? table(cols, r.queue.map(row)) : empty('Ninguém aguardando.')) +
    panel(`Em atendimento (${r.in_progress.length})`, r.in_progress.length ? table(cols, r.in_progress.map(row)) : empty('Nenhum atendimento em andamento.')) +
    panel(`Previstos (${r.expected.length})`, r.expected.length ? table(cols, r.expected.map(row)) : empty('Sem consultas previstas.')) +
    panel(`Encerrados (${r.done.length})`, r.done.length ? table(cols, r.done.map(row)) : empty('—'));
}
export async function prontuariosPage() {
  if (!can('clinical.read') || !state.user.is_professional) return head('Prontuários', 'Acesso restrito aos médicos da equipe de cuidado de cada paciente.') + empty('Sem acesso clínico', 'Gestores, recepção, financeiro e auditoria não acessam conteúdo clínico.');
  const q = state.recordQuery || ''; const r = await api('patients', { query: { q, status: 'active', page: 1 } });
  return head('Prontuários', 'Busque o paciente. O prontuário só abre para quem está na equipe de cuidado; cada acesso fica na auditoria.') +
    `<form class="filters" id="record-search">${field('Paciente', 'q', q, 'search', 'maxlength="100" placeholder="Nome, CPF ou telefone"')}<button class="btn" type="submit">Buscar</button></form>` +
    panel('Pacientes', r.items.length ? table(['Paciente', 'Nascimento', ''], r.items.map(p => `<tr><td>${h(p.social_name || p.name)}</td><td>${h(dateLabel(p.birth_date))}</td><td><a class="btn btn--small" href="#paciente/${Number(p.id)}/resumo">Prontuário</a></td></tr>`)) : empty('Nenhum paciente encontrado.'));
}

// ---------- Configurações: catálogos, convênios, webhook, segundo fator ----------
export async function catalogsPanel() {
  const r = await api('catalogs');
  return panel('Catálogos de códigos (licenciados)', `<p class="panel__body small muted">Importe catálogos que a clínica tem licença para usar (CSV "CÓDIGO;descrição"). Versões importadas não mudam; para atualizar, importe nova versão. O sistema só confere se o código existe; não sugere códigos.</p>${r.items.length ? table(['Catálogo', 'Versão', 'Códigos', 'Licença', 'Situação', ''], r.items.map(k => `<tr><td>${h(k.name)}<small>${h(datetime(k.created_at))} · ${h(k.imported_by_name)}</small></td><td>${h(k.version)}</td><td>${Number(k.codes)}</td><td>${h(k.license_note)}</td><td>${badge(Number(k.active) ? 'active' : 'inactive')}</td><td>${button(Number(k.active) ? 'Desativar' : 'Ativar', 'catalog-toggle', `${k.id}|${Number(k.active) ? 'deactivate' : 'activate'}`, 'btn btn--small btn--text')}</td></tr>`)) : empty('Nenhum catálogo importado.')}`, can('settings.manage') ? button('+ Importar catálogo', 'catalog-new', '', 'btn btn--small btn--primary') : '');
}
function catalogForm() {
  const box = modal('Importar catálogo de códigos', `<form><div class="form-grid">${field('Nome', 'name', '', 'text', 'maxlength="120" placeholder="Ex.: CID-10"', true)}${field('Versão', 'version', '', 'text', 'maxlength="40"', true)}</div>${field('Licença / origem', 'license_note', '', 'text', 'minlength="5" maxlength="300" placeholder="Ex.: uso conforme licença da clínica"', true)}<label class="field full"><span>Arquivo CSV (CÓDIGO;descrição, até 30 mil linhas) *</span><input type="file" name="file" accept=".csv,text/csv,text/plain" required></label>${check('Confirmo que a clínica tem licença para usar este catálogo', 'license_confirmed', false, 'required')}${formFoot('Importar')}</form>`);
  formHandler(box, async (d, f) => { const text = await f.elements.file.files[0].text(); return api('catalogs', { body: { name: d.name, version: d.version, license_note: d.license_note, license_confirmed: true, content: text } }); }, async r => { catCache = null; closeModal(); toast(`${r.codes} código(s) importado(s).`); refresh(); });
}
export async function insurersPanel() {
  const r = await api('insurers');
  return panel('Convênios', r.items.length ? table(['Convênio', 'Registro ANS', 'Prazo de pagamento', 'Situação', ''], r.items.map(i => `<tr><td>${h(i.name)}</td><td>${h(i.registry || '—')}</td><td>${Number(i.payment_days)} dias</td><td>${badge(Number(i.active) ? 'active' : 'inactive')}</td><td>${button('Editar', 'insurer-edit', i.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum convênio cadastrado.', 'Cadastro administrativo: não há integração com operadoras.'), can('services.manage') ? button('+ Convênio', 'insurer-new', '', 'btn btn--small btn--primary') : '');
}
async function insurerForm(id = '') {
  const i = id ? (await api('insurers')).items.find(x => Number(x.id) === Number(id)) : null;
  const box = modal(i ? 'Editar convênio' : 'Novo convênio', `<form><div class="form-grid">${field('Nome', 'name', i?.name || '', 'text', 'maxlength="160"', true)}${field('Registro ANS (opcional)', 'registry', i?.registry || '', 'text', 'maxlength="20"')}${field('Prazo de pagamento (dias)', 'payment_days', i?.payment_days ?? 30, 'number', 'min="0" max="365"')}</div>${check('Ativo', 'active', i ? !!Number(i.active) : true)}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(i ? `insurers/${i.id}` : 'insurers', { body: { ...d, active: f.elements.active.checked } }), async () => { closeModal(); toast('Convênio salvo.'); window.dispatchEvent(new Event('reload-user')); });
}
export function webhookPanel(configured) {
  return panel('Webhook de pagamentos (gateway)', `<div class="panel__body"><p class="small muted">Para receber confirmações de pagamento de cobranças de pacientes. Assinatura HMAC-SHA256 com janela de 5 minutos; eventos repetidos são ignorados. ${configured ? 'Segredo configurado.' : 'Sem segredo configurado.'}</p></div>`, can('settings.manage') ? button(configured ? 'Gerar novo segredo' : 'Gerar segredo', 'webhook-secret', '', 'btn btn--small') : '');
}
export async function mfaPanel() {
  const m = state.user.mfa || {};
  return panel('Segundo fator (TOTP)', `<div class="panel__body"><p>${m.enrolled ? `Ativo desde ${h(datetime(m.confirmed_at))}.` : 'Não configurado.'} ${m.required ? 'Obrigatório para o seu perfil.' : 'Opcional para o seu perfil.'}</p><p class="small muted">Use um aplicativo autenticador (Google Authenticator, Microsoft Authenticator, 1Password etc.).</p></div>`, !m.enrolled ? button('Configurar', 'mfa-setup', '', 'btn btn--small btn--primary') : '');
}

// ---------- Financeiro: guias de convênio ----------
export async function guidesTab() {
  const r = await api('guides', { query: { status: state.guideStatus || '' } });
  return `<div class="notice notice--neutral">${h(r.note)} Pagamento e glosa são informados manualmente.</div><form class="filters" id="guide-filter">${select('Situação', 'status', [['', 'Todas'], ...Object.entries(GUIDE)], state.guideStatus || '')}<button class="btn" type="submit">Filtrar</button></form>` +
    panel('Guias de convênio', r.items.length ? table(['Data', 'Convênio', 'Paciente', 'Número', 'Valor', 'Pago', 'Situação', ''], r.items.map(g => `<tr><td>${h(datetime(g.created_at))}${g.start_at ? `<small>atend. ${h(datetime(g.start_at))}</small>` : ''}</td><td>${h(g.insurer_name)}</td><td>${h(g.patient_name)}</td><td>${h(g.number || '—')}<small>${h(r.kinds[g.kind] || g.kind)}</small></td><td>${h(money(g.amount))}</td><td>${h(money(g.paid_amount))}</td><td>${h(GUIDE[g.status])}${g.denial_reason ? `<small>${h(g.denial_reason)}</small>` : ''}</td><td>${can('finance.write') && !['paid', 'canceled'].includes(g.status) ? button('Atualizar', 'guide-update', g.id, 'btn btn--small') : ''}</td></tr>`)) : empty('Nenhuma guia.'), can('finance.write') ? button('+ Guia', 'guide-new', '', 'btn btn--small btn--primary') : '');
}
async function guideForm(appointmentId = '') {
  const ins = (await api('insurers')).items.filter(i => Number(i.active));
  if (!ins.length) return modal('Nova guia', `<p>Cadastre um convênio em Configurações primeiro.</p>`);
  const box = modal('Nova guia (registro administrativo)', `<form><div class="form-grid">${field('Paciente (ID)', 'patient_id', state.currentPatient?.id || '', 'number', 'min="1"', true)}${select('Convênio', 'insurer_id', ins.map(i => [i.id, i.name]), state.currentPatient?.insurer_id || ins[0].id, true)}${field('Agendamento (ID, opcional)', 'appointment_id', appointmentId, 'number', 'min="1"')}${select('Tipo', 'kind', [['consulta', 'Consulta'], ['sadt', 'SP/SADT'], ['honorario', 'Honorário'], ['outro', 'Outro']], 'consulta')}${field('Número da guia', 'number', '', 'text', 'maxlength="40"')}${field('Senha / autorização', 'authorization_code', '', 'text', 'maxlength="40"')}${field('Valor (R$)', 'amount', '', 'text', 'inputmode="decimal" placeholder="Padrão: valor do agendamento"')}</div>${field('Observação', 'note', '', 'text', 'maxlength="300"')}<p class="small muted">O sistema não envia guias às operadoras (sem TISS eletrônico).</p>${formFoot('Registrar')}</form>`);
  formHandler(box, d => api('guides', { body: { ...d, appointment_id: d.appointment_id || null } }), done('Guia registrada.'));
}
async function guideUpdate(id) {
  const g = (await api('guides')).items.find(x => Number(x.id) === Number(id));
  const box = modal(`Guia ${g.number || '#' + g.id}`, `<p>${h(g.insurer_name)} · ${h(g.patient_name)} · ${h(money(g.amount))}</p><form><div class="form-grid">${select('Situação', 'status', Object.entries(GUIDE).filter(([k]) => k !== 'open' || g.status === 'open'), g.status, true)}${field('Valor pago acumulado (R$)', 'paid_amount', moneyInput(g.paid_amount), 'text', 'inputmode="decimal"')}${field('Data do pagamento', 'paid_on', today(), 'date', `max="${today()}"`)}${field('Número da guia', 'number', g.number || '', 'text', 'maxlength="40"')}</div>${field('Motivo da glosa', 'denial_reason', g.denial_reason || '', 'text', 'maxlength="300"')}<p class="small muted">Pagamentos geram recebimento no financeiro (forma: convênio).</p>${formFoot()}</form>`);
  formHandler(box, d => api(`guides/${g.id}`, { body: { ...d, version: g.version } }), done('Guia atualizada.'));
}

// ---------- Segundo fator ----------
export function mfaScreen(app, onDone, message = '') {
  const enrolled = !!state.user?.mfa?.enrolled;
  app.innerHTML = `<main class="auth-content boot-state" id="view"><div class="auth-box"><img src="../assets/images/marca-texto.png" width="220" height="41" alt="Vortexis Clinic"><span class="eyebrow">Segundo fator</span><h2>${enrolled ? 'Confirme o código do autenticador.' : 'Configure o segundo fator.'}</h2><p class="muted">Gestores, médicos e auditores usam código de aplicativo autenticador para acessar o ambiente.</p>${message ? `<p class="notice notice--error">${h(message)}</p>` : ''}<div data-mfa></div><div class="actions"><button class="btn btn--text" type="button" data-mfa-out>Sair</button></div></div></main>`;
  const box = app.querySelector('[data-mfa]');
  const verify = () => { box.innerHTML = `<form>${field('Código de 6 dígitos ou código de recuperação', 'code', '', 'text', 'autocomplete="one-time-code" inputmode="numeric" maxlength="20" autofocus', true)}${formFoot('Confirmar')}</form>`; formHandler(box, d => api('account/mfa/verify', { body: { code: d.code.replace(/\s/g, '') } }), onDone); };
  if (enrolled) verify();
  else { box.innerHTML = `<button class="btn btn--primary" type="button" data-start>Gerar chave</button>`; box.querySelector('[data-start]').onclick = async () => { try { const s = await api('account/mfa/setup', { body: {} });
    box.innerHTML = `<p>Adicione no aplicativo autenticador a chave abaixo (ou o endereço otpauth).</p><p><code class="md-secret">${h(s.secret.replace(/(.{4})/g, '$1 ').trim())}</code></p><details><summary>Endereço otpauth</summary><code class="md-secret">${h(s.otpauth || '')}</code></details><form>${field('Código mostrado no aplicativo', 'code', '', 'text', 'autocomplete="one-time-code" inputmode="numeric" maxlength="6"', true)}${formFoot('Ativar')}</form>`;
    formHandler(box, d => api('account/mfa/confirm', { body: { code: d.code } }), r => { box.innerHTML = `<p class="notice">Guarde estes códigos de recuperação em local seguro. Cada um funciona uma vez e eles não serão mostrados de novo.</p><pre class="md-secret">${h(r.recovery_codes.join('\n'))}</pre><button class="btn btn--primary" type="button" data-go>Continuar</button>`; box.querySelector('[data-go]').onclick = onDone; });
  } catch (x) { toast(x.message, true); } }; }
  app.querySelector('[data-mfa-out]').onclick = () => window.dispatchEvent(new Event('logout-request'));
}

export function medicalActions(id, a2) {
  const e = state.openEncounter;
  return {
    'encounter-start': () => encounterStart(id, a2 || ''), 'encounter-open': () => encounterOpen(id),
    'vitals-new': () => vitalsForm(id, a2 || ''),
    'vital-error': () => confirmAction('Marcar medida como erro', 'A medida sai das listas, mas fica preservada na auditoria.', d => api(`vitals/${id}/error`, { body: { reason: d.reason } }), { reason: true }),
    'allergy-new': () => { const box = modal('Registrar alergia', `<form><div class="form-grid">${field('Substância / agente', 'substance', '', 'text', 'maxlength="160"', true)}${field('Reação', 'reaction', '', 'text', 'maxlength="500"')}${select('Gravidade informada', 'severity', Object.entries(SEV), 'desconhecida')}${select('Fonte', 'source', SRC, 'patient_report')}${field('Desde', 'onset', '', 'text', 'maxlength="80"')}</div>${field('Observações', 'notes', '', 'text', 'maxlength="500"')}${formFoot('Registrar')}</form>`); formHandler(box, d => api('allergies', { body: { ...d, patient_id: Number(id) } }), done('Alergia registrada.')); },
    'allergy-off': () => confirmAction('Inativar alergia', 'O registro original é preservado com o motivo.', d => api(`allergies/${id}/inactivate`, { body: { reason: d.reason } }), { reason: true }),
    'medication-new': () => { const box = modal('Medicamento em uso', `<form><div class="form-grid">${field('Medicamento', 'name', '', 'text', 'maxlength="160"', true)}${field('Dose', 'dose', '', 'text', 'maxlength="40"')}${field('Unidade (obrigatória com dose)', 'unit', '', 'text', 'maxlength="20" placeholder="mg, mL, gotas"')}${field('Via', 'route', '', 'text', 'maxlength="60"')}${field('Frequência', 'frequency', '', 'text', 'maxlength="120"')}${field('Desde', 'started_on', '', 'date', `max="${today()}"`)}${select('Fonte', 'source', SRC, 'patient_report')}</div>${field('Observações', 'notes', '', 'text', 'maxlength="500"')}<p class="small muted">Registro do que o paciente usa. Não é prescrição.</p>${formFoot('Registrar')}</form>`); formHandler(box, d => api('medications', { body: { ...d, patient_id: Number(id), started_on: d.started_on || null } }), done('Medicamento registrado.')); },
    'medication-stop': () => confirmAction('Suspender medicamento', 'O registro fica no histórico com o motivo.', d => api(`medications/${id}/stop`, { body: { reason: d.reason } }), { reason: true }),
    'exam-order-new': () => examOrderForm(id, a2 || ''), 'exam-result-new': () => examResultForm(id, a2 || ''),
    'exam-collected': async () => { await api(`exams/orders/${id}/collected`, { body: {} }); toast('Coleta registrada.'); refresh(); },
    'exam-cancel': () => confirmAction('Cancelar pedido', 'O pedido fica no histórico como cancelado.', d => api(`exams/orders/${id}/cancel`, { body: { reason: d.reason } }), { reason: true }),
    'exam-result-finalize': () => confirmAction('Finalizar resultado', 'Depois de finalizado, correções do laudo entram por adendo.', () => api(`exams/results/${id}/finalize`, { body: {} }), { label: 'Finalizar' }),
    'exam-interpret': () => { const box = modal('Interpretação médica', `<form>${area('Sua interpretação *', 'text', '', 'minlength="3" maxlength="6000" required rows="6"')}<p class="small muted">Fica separada do resultado do laboratório. Uma nova interpretação preserva a anterior no histórico.</p>${formFoot('Registrar')}</form>`); formHandler(box, d => api(`exams/results/${id}/interpretation`, { body: d }), done('Interpretação registrada.')); },
    'addendum-new': () => addendum(id, a2), 'document-new': () => documentNew(id), 'document-open': () => documentOpen(id), 'document-finalize': () => documentFinalize(id),
    'queue-arrive': async () => { await api(`appointments/${id}/status`, { body: { status: 'waiting', version: Number(a2) } }); toast('Chegada registrada.'); refresh(); },
    'catalog-new': () => catalogForm(), 'catalog-toggle': async () => { await api(`catalogs/${id}/${a2}`, { body: {} }); catCache = null; refresh(); },
    'insurer-new': () => insurerForm(), 'insurer-edit': () => insurerForm(id),
    'guide-new': () => guideForm(id), 'guide-update': () => guideUpdate(id),
    'webhook-secret': () => confirmAction('Gerar segredo do webhook', 'O segredo anterior deixa de valer. O novo é mostrado uma única vez.', async () => { const r = await api('settings/webhook-secret', { body: {} }); setTimeout(() => modal('Segredo do webhook', `<p>Configure no gateway:</p><p>Endpoint: <code class="md-secret">${h(new URL('../../' + r.endpoint, import.meta.url).href)}</code></p><p>Segredo: <code class="md-secret">${h(r.secret)}</code></p><p class="small muted">Não será exibido de novo.</p>`), 50); return r; }, { label: 'Gerar' }),
    'mfa-setup': () => { state.user.mfa = { ...(state.user.mfa || {}), enrolled: false }; mfaScreen(document.querySelector('#app'), () => window.dispatchEvent(new Event('reload-user'))); },
    'member-mfa-reset': () => confirmAction('Redefinir segundo fator', 'A pessoa precisará configurar o autenticador de novo no próximo acesso.', () => api(`team/${id}/mfa-reset`, { body: {} }), { label: 'Redefinir' }),
    'record-pdf': () => saveDownload('record/pdf', { patient_id: id }),
    _e: () => e,
  };
}

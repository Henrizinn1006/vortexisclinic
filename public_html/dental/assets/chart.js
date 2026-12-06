import { state, api, h, today, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, empty, saveDownload } from './core.js';

// Vortexis Dental: odontograma interativo (FDI), periodontia e ortodontia.
// O odontograma registra o que o dentista informa; nenhum estado é inferido automaticamente.
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
let catalogCache = null;
export async function chartCatalog() { if (!catalogCache) catalogCache = await api('charts/catalog'); return catalogCache; }

export const ROWS = {
  permanent: [[18, 17, 16, 15, 14, 13, 12, 11, 21, 22, 23, 24, 25, 26, 27, 28], [48, 47, 46, 45, 44, 43, 42, 41, 31, 32, 33, 34, 35, 36, 37, 38]],
  deciduous: [[55, 54, 53, 52, 51, 61, 62, 63, 64, 65], [85, 84, 83, 82, 81, 71, 72, 73, 74, 75]],
};
const KIND_STYLE = { existing: { color: '#2563EB', mark: 'E', text: 'Existente' }, planned: { color: '#D97706', mark: 'P', text: 'Planejado' }, done: { color: '#15803D', mark: 'X', text: 'Executado' } };
const STATE_CODE = { sound: 'HG', caries: 'CA', restoration: 'RS', sealant: 'SL', fracture: 'FR', missing: 'AU', extraction: 'EX', implant: 'IM', crown: 'CO', bridge: 'PF', denture: 'PR', endo: 'EN', unerupted: 'NE', other: 'OU' };
const anterior = t => t % 10 <= 3;
const upper = t => [1, 2, 5, 6].includes(Math.floor(t / 10));
const rightSide = t => [1, 4, 5, 8].includes(Math.floor(t / 10)); // lado direito do paciente = esquerda de quem olha
/** Geometria das cinco faces de um dente visto de frente: centro = oclusal/incisal. */
function faces(t) {
  const top = upper(t) ? 'V' : 'L'; const bottom = upper(t) ? 'L' : 'V';
  const left = rightSide(t) ? 'D' : 'M'; const right = rightSide(t) ? 'M' : 'D';
  return { [top]: '0,0 30,0 22,8 8,8', [bottom]: '8,22 22,22 30,30 0,30', [left]: '0,0 8,8 8,22 0,30', [right]: '30,0 30,30 22,22 22,8', [anterior(t) ? 'I' : 'O']: '8,8 22,8 22,22 8,22' };
}
const surfaceList = s => String(s || '').split('').filter(Boolean);
export function entryText(e, cat) {
  const st = cat.states[e.state]?.label || e.state; const surf = surfaceList(e.surfaces).map(x => cat.surfaces[x] || x).join(', ');
  return `${st}${e.label ? ` (${e.label})` : ''}${surf ? ' · ' + surf : ''} · ${KIND_STYLE[e.kind]?.text || e.kind}`;
}
/** SVG do odontograma. Cada dente é focável e acionável por teclado. */
export function chartSvg(entries, cat, dentition = 'mixed', interactive = false) {
  const rows = dentition === 'permanent' ? [ROWS.permanent] : dentition === 'deciduous' ? [ROWS.deciduous] : [ROWS.permanent, ROWS.deciduous];
  const W = 16 * 40 + 20; let y = 10; let out = '';
  const byTooth = {}; entries.forEach(e => { (byTooth[e.tooth] ||= []).push(e); });
  rows.forEach(set => set.forEach((row, ri) => {
    const offset = (W - row.length * 40) / 2;
    row.forEach((t, i) => {
      const x = offset + i * 40 + (i >= row.length / 2 ? 4 : 0); const list = byTooth[t] || []; const f = faces(t);
      const surfaceFill = sf => { const e = list.filter(z => surfaceList(z.surfaces).includes(sf)).sort((a, b) => ['existing', 'done', 'planned'].indexOf(b.kind) - ['existing', 'done', 'planned'].indexOf(a.kind))[0]; return e ? KIND_STYLE[e.kind].color : '#FFFFFF'; };
      const whole = list.filter(e => !e.surfaces); const label = list.length ? list.map(e => entryText(e, cat)).join('; ') : 'sem registro';
      const numY = ri === 0 ? 0 : 44; const toothY = ri === 0 ? 10 : 8;
      out += `<g class="dt-tooth${list.length ? ' dt-tooth--marked' : ''}" transform="translate(${x},${y})" data-tooth="${t}" ${interactive ? `role="button" tabindex="0"` : 'role="img"'} aria-label="Dente ${t}: ${h(label)}"><title>Dente ${t}: ${h(label)}</title>`;
      out += `<text x="15" y="${numY + 8}" text-anchor="middle" class="dt-tooth__num">${t}</text><g transform="translate(0,${toothY + (ri === 0 ? 0 : -8)})">`;
      Object.entries(f).forEach(([sf, pts]) => { out += `<polygon points="${pts}" fill="${surfaceFill(sf)}" stroke="#334155" stroke-width="1" data-surface="${sf}"><title>${t} ${cat.surfaces[sf] || sf}</title></polygon>`; });
      whole.forEach((e, k) => {
        const c = KIND_STYLE[e.kind].color; const dash = e.kind === 'planned' ? ' stroke-dasharray="3 2"' : '';
        if (['missing', 'extraction'].includes(e.state)) out += `<path d="M2 2 L28 28 M28 2 L2 28" stroke="${c}" stroke-width="3"${dash}/>`;
        else out += `<rect x="-2" y="-2" width="34" height="34" rx="5" fill="none" stroke="${c}" stroke-width="2.5"${dash}/>`;
        out += `<text x="15" y="${ri === 0 ? 44 + k * 9 : -6 - k * 9}" text-anchor="middle" class="dt-tooth__code" fill="${c}">${STATE_CODE[e.state] || '?'}·${KIND_STYLE[e.kind].mark}</text>`;
      });
      out += '</g></g>';
    });
    y += ri === 0 ? 62 : 70;
  }));
  return `<svg class="dt-chart" viewBox="0 0 ${W} ${y}" role="group" aria-label="Odontograma (numeração FDI). Superior acima, inferior abaixo; lado direito do paciente à esquerda.">${out}<line x1="${W / 2 + 2}" y1="4" x2="${W / 2 + 2}" y2="${y - 6}" stroke="#94A3B8" stroke-dasharray="4 4"/></svg>`;
}
export const chartLegend = cat => `<div class="dt-legend" aria-label="Legenda">${Object.entries(KIND_STYLE).map(([k, v]) => `<span><i style="background:${v.color}"></i>${h(v.text)} (${v.mark})</span>`).join('')}<span><i class="dt-legend__dash"></i>Planejado: contorno tracejado</span><span>Códigos: ${Object.entries(STATE_CODE).map(([k, v]) => `${v} = ${h(cat.states[k]?.label || k)}`).join(' · ')}</span><span>Faces: ${Object.entries(cat.surfaces).map(([k, v]) => `${k} ${h(v)}`).join(' · ')}</span></div>`;

/** Aba Odontograma da ficha. */
export async function chartTab(patientId, writer) {
  const [cat, list] = await Promise.all([chartCatalog(), api('charts', { query: { patient_id: patientId } })]);
  const current = list.items[0]; let view = '';
  if (current) {
    const c = await api(`charts/${current.id}`); state.openChart = c;
    view = `<div class="panel__body"><p class="small muted">Versão de ${h(dateLabel(c.charted_on))} · ${h(c.professional_name)} · ${badge(c.status)} · ${h(cat.dentitions[c.dentition])}${c.addenda.length ? ` · ${c.addenda.length} adendo(s)` : ''}</p>${chartSvg(c.entries, cat, c.dentition)}${chartLegend(cat)}</div>`;
  }
  const rows = list.items.map(x => `<tr><td>${h(dateLabel(x.charted_on))}</td><td>${h(cat.dentitions[x.dentition])}</td><td>${h(x.professional_name)}</td><td>${badge(x.status)}</td><td><div class="actions">${button('Abrir', 'chart-open', x.id, 'btn btn--small')}${button('PDF', 'chart-pdf', x.id, 'btn btn--small btn--text')}</div></td></tr>`);
  return panel('Odontograma atual', current ? view : empty('Nenhum odontograma.', 'Crie a primeira versão no atendimento. Cada atendimento pode gerar uma nova versão, preservando as anteriores.'), writer ? `<div class="actions">${button(current ? '+ Nova versão (a partir da atual)' : '+ Novo odontograma', 'chart-new', `${patientId}||${current?.id || ''}`, 'btn btn--small btn--primary')}${list.items.length > 1 ? button('Comparar versões', 'chart-compare', patientId, 'btn btn--small') : ''}</div>` : '') +
    panel('Versões', rows.length ? table(['Data', 'Dentição', 'Dentista', 'Situação', ''], rows) : empty('Sem versões.'));
}
/** Editor do odontograma: clique no dente ou na face para registrar. */
async function chartOpen(id) {
  const [cat, c] = await Promise.all([chartCatalog(), api(`charts/${id}`)]); state.openChart = c; let entries = c.entries.map(e => ({ ...e }));
  const editable = c.can_edit; const final = c.status === 'final';
  const render = () => {
    box.querySelector('[data-chart]').innerHTML = chartSvg(entries, cat, c.dentition, editable || (final && can('clinical.write')));
    box.querySelector('[data-entries]').innerHTML = entries.length ? table(['Dente', 'Registro', 'Observação', ''], [...entries].sort((a, b) => a.tooth - b.tooth).map(e => `<tr><td><strong>${e.tooth}</strong></td><td><span class="dt-kind dt-kind--${h(e.kind)}">${h(KIND_STYLE[e.kind].mark)}</span> ${h(entryText(e, cat))}</td><td>${h(e.note || '')}</td><td>${editable ? `<button class="btn btn--small btn--text" type="button" data-remove="${entries.indexOf(e)}">Remover</button>` : ''}</td></tr>`)) : '<p class="muted">Nenhum registro. Clique em um dente ou face.</p>';
    box.querySelectorAll('[data-remove]').forEach(b => b.onclick = () => { entries.splice(Number(b.dataset.remove), 1); dirty = true; render(); });
    box.querySelectorAll('.dt-tooth[role=button]').forEach(g => {
      const go = ev => { const surface = ev.target?.dataset?.surface || ''; if (editable) entryPanel(Number(g.dataset.tooth), surface); else if (final) addendumForm(c, cat, Number(g.dataset.tooth)); };
      g.addEventListener('click', go); g.addEventListener('keydown', ev => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); go(ev); } });
    });
  };
  let dirty = false;
  const box = modal(`Odontograma · ${dateLabel(c.charted_on)}`, `<p class="small muted">${h(c.professional_name)} · ${badge(c.status)} · ${h(cat.dentitions[c.dentition])} · revisão ${c.revision}${c.finalized_at ? ' · finalizado em ' + h(datetime(c.finalized_at)) : ''}</p>
    ${editable ? '<p class="notice notice--neutral">Clique em uma face para registrar nela, ou no número do dente para o dente inteiro. O servidor valida dente e faces (incisal só em anteriores, oclusal só em posteriores).</p>' : final ? '<p class="notice notice--neutral">Versão finalizada: alterações somente por adendo com motivo. O registro original é preservado.</p>' : ''}
    <div data-chart class="dt-chart-wrap"></div>${chartLegend(cat)}<div data-entry class="dt-entry-panel" hidden></div><h3>Registros</h3><div data-entries></div>
    ${c.addenda.length ? `<h3>Adendos</h3><ul class="dt-addenda">${c.addenda.map(a => `<li><strong>${h(datetime(a.created_at))}</strong> · ${h(a.author_name || '')}: ${h(a.reason)}${a.text ? ' — ' + h(a.text) : ''}<small>${a.add?.length ? 'Incluído: ' + h(a.add.map(e => `${e.tooth} ${entryText(e, cat)}`).join('; ')) : ''} ${a.remove?.length ? 'Retirado: ' + h(a.remove.map(e => `${e.tooth} ${entryText(e, cat)}`).join('; ')) : ''}</small></li>`).join('')}</ul>` : ''}
    ${editable ? area('Observações gerais da versão', 'chart_notes', c.notes || '', 'maxlength="2000" data-notes') : c.notes ? `<p class="record-text">${h(c.notes)}</p>` : ''}
    <p class="form-error" role="alert" hidden></p><div class="actions dt-modal-actions">${editable ? '<button class="btn" type="button" data-save>Salvar rascunho</button>' : ''}${c.status === 'draft' && c.can_finalize ? '<button class="btn btn--primary" type="button" data-finalize>Validar e finalizar</button>' : ''}${final && can('clinical.write') ? button('+ Adendo', 'chart-addendum', c.id) : ''}${button('PDF', 'chart-pdf', c.id, 'btn btn--text')}</div>`, true);
  const err = box.querySelector('.form-error');
  const entryPanel = (tooth, surface) => {
    const p = box.querySelector('[data-entry]'); p.hidden = false;
    p.innerHTML = `<form data-entry-form><h3>Dente ${tooth}${surface ? ' · face ' + h(cat.surfaces[surface] || surface) : ''}</h3>${entryFields(tooth, surface, cat)}<p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">Incluir registro</button><button class="btn" type="button" data-entry-cancel>Fechar</button></div></form>`;
    const f = p.querySelector('form'); const sync = () => { p.querySelector('[data-surfaces]').hidden = cat.states[f.elements.state.value]?.scope !== 'surface'; }; f.elements.state.addEventListener('change', sync); sync();
    p.querySelector('[data-entry-cancel]').onclick = () => { p.hidden = true; p.innerHTML = ''; };
    f.addEventListener('submit', ev => { ev.preventDefault(); const e = readEntry(tooth, f, cat); const fe = f.querySelector('.form-error'); if (cat.states[e.state].scope === 'surface' && !e.surfaces) { fe.textContent = 'Selecione ao menos uma face.'; fe.hidden = false; return; } entries.push(e); dirty = true; p.hidden = true; p.innerHTML = ''; render(); toast(`Dente ${tooth}: registro incluído. Salve o rascunho.`); });
    f.elements.state.focus();
  };
  const save = async () => { const r = await api(`charts/${c.id}`, { body: { entries, notes: box.querySelector('[data-notes]')?.value ?? c.notes, revision: c.revision } }); c.revision = r.revision; dirty = false; return r; };
  box.querySelector('[data-save]')?.addEventListener('click', async e => { e.target.disabled = true; err.hidden = true; try { await save(); toast('Rascunho salvo.'); refresh(); } catch (x) { err.textContent = x.message; err.hidden = false; } finally { e.target.disabled = false; } });
  box.querySelector('[data-finalize]')?.addEventListener('click', async e => { e.target.disabled = true; err.hidden = true; try { if (editable && dirty) await save(); await api(`charts/${c.id}/finalize`, { body: { revision: c.revision } }); closeModal(); toast('Odontograma finalizado.'); refresh(); } catch (x) { err.textContent = x.message; err.hidden = false; } finally { e.target.disabled = false; } });
  render();
}
function entryFields(tooth, surface, cat, values = {}) {
  const allowed = Object.keys(cat.surfaces).filter(s => s !== (anterior(tooth) ? 'O' : 'I'));
  const sel = surfaceList(values.surfaces ?? surface);
  return `<div class="form-grid">${select('Estado', 'state', Object.entries(cat.states).map(([k, v]) => [k, v.label]), values.state || (surface ? 'caries' : 'missing'), true)}${select('Natureza', 'kind', Object.entries(cat.kinds), values.kind || 'existing', true)}</div>
    <fieldset class="full" data-surfaces><legend>Faces (obrigatórias para estados por face)</legend><div class="dt-tags">${allowed.map(s => check(`${s} · ${cat.surfaces[s]}`, 'sf_' + s, sel.includes(s))).join('')}</div></fieldset>
    ${field('Complemento (ex.: material, outro)', 'label', values.label || '', 'text', 'maxlength="80"')}${field('Observação', 'note', values.note || '', 'text', 'maxlength="300"')}`;
}
const readEntry = (tooth, f, cat) => ({ tooth, state: f.elements.state.value, kind: f.elements.kind.value, surfaces: cat.states[f.elements.state.value]?.scope === 'surface' ? Object.keys(cat.surfaces).filter(s => f.elements['sf_' + s]?.checked).join('') : '', label: f.elements.label.value, note: f.elements.note.value, procedure_id: null });
function addendumForm(c, cat, tooth = '') {
  const box = modal('Adendo ao odontograma finalizado', `<p class="small muted">O registro original não é alterado. O adendo guarda motivo, autoria e data, e passa a valer na visualização atual.</p><form>${field('Motivo *', 'reason', '', 'text', 'minlength="5" maxlength="500" required')}${area('Texto do adendo', 'text', '', 'maxlength="2000"')}
    <fieldset class="full"><legend>Incluir registro (opcional)</legend><div class="form-grid">${field('Dente (FDI)', 'tooth', tooth, 'text', 'inputmode="numeric" maxlength="2" pattern="[1-8][1-8]"')}</div>${entryFields(Number(tooth) || 11, '', cat)}</fieldset>
    <fieldset class="full"><legend>Retirar registros existentes</legend>${c.entries.length ? c.entries.map((e, i) => check(`${e.tooth} · ${entryText(e, cat)}`, 'rm_' + i)).join('') : '<p class="muted">Nenhum.</p>'}</fieldset>${formFoot('Registrar adendo')}</form>`, true);
  formHandler(box, (d, f) => {
    const add = d.tooth ? [readEntry(Number(d.tooth), f, cat)] : []; if (add[0] && cat.states[add[0].state].scope === 'surface' && !add[0].surfaces) throw new Error('Selecione as faces do registro incluído.');
    const remove = c.entries.filter((e, i) => f.elements['rm_' + i]?.checked);
    return api(`charts/${c.id}/addendum`, { body: { reason: d.reason, text: d.text, add, remove } });
  }, async () => { closeModal(); toast('Adendo registrado.'); refresh(); });
}
async function chartNew(patientId, appointmentId = '', basedOn = '') {
  const cat = await chartCatalog();
  const box = modal('Nova versão do odontograma', `<form>${select('Dentição', 'dentition', Object.entries(cat.dentitions), state.openChart?.dentition || 'permanent', true)}${field('Data', 'charted_on', today(), 'date', `max="${today()}"`, true)}${basedOn ? check('Copiar os registros da versão atual (inclui adendos)', 'copy', true) : ''}<p class="small muted">A versão anterior é preservada. Depois de criada, clique nos dentes para registrar.</p>${formFoot('Criar')}</form>`);
  formHandler(box, (d, f) => api('charts', { body: { patient_id: Number(patientId), dentition: d.dentition, charted_on: d.charted_on, appointment_id: appointmentId ? Number(appointmentId) : null, based_on_id: basedOn && f.elements.copy?.checked ? Number(basedOn) : null } }), async r => { closeModal(); refresh(); await chartOpen(r.id); });
}
async function chartCompare(patientId) {
  const [cat, list] = await Promise.all([chartCatalog(), api('charts', { query: { patient_id: patientId } })]);
  const opts = list.items.map(x => [x.id, `${dateLabel(x.charted_on)} · ${labels[x.status]} · ${x.professional_name}`]);
  const box = modal('Comparar versões do odontograma', `<form><div class="form-grid">${select('Versão anterior', 'a', opts, list.items[1]?.id, true)}${select('Versão posterior', 'b', opts, list.items[0]?.id, true)}</div><p class="form-error" role="alert" hidden></p><div class="form-actions"><button class="btn btn--primary" type="submit">Comparar</button></div></form><div data-result></div>`, true);
  formHandler(box, d => api('charts/compare', { query: { a: d.a, b: d.b } }), r => {
    box.querySelector('[data-result]').innerHTML = r.changes.length ? table(['Dente', 'Mudança', 'Registro'], r.changes.map(x => `<tr><td>${x.tooth}</td><td>${x.change === 'added' ? '<span class="badge badge--active">Incluído</span>' : '<span class="badge badge--canceled">Retirado</span>'}</td><td>${h(entryText(x, cat))}</td></tr>`)) : '<p class="muted">Sem diferenças entre as versões.</p>';
  });
}

// ---------- Periodontia ----------
const SITES = ['MV', 'V', 'DV', 'ML', 'L', 'DL'];
export function perioTable(probing) {
  const teeth = Object.keys(probing).sort((a, b) => Number(a) - Number(b));
  if (!teeth.length) return '';
  const six = arr => (arr || []).map(v => v === null || v === undefined ? '·' : v).join(' ');
  return `<h3>Sondagem (mm)</h3>${table(['Dente', `PS (${SITES.join(' ')})`, 'Recessão', 'Sangramento', 'Mobilidade', 'Furca', 'Placa'], teeth.map(t => { const x = probing[t]; return `<tr><td>${t}</td><td>${h(six(x.pd))}</td><td>${h(six(x.rec))}</td><td>${h((x.bop || []).map(b => b ? '●' : '○').join(' '))}</td><td>${x.mobility ?? '—'}</td><td>${x.furcation ?? '—'}</td><td>${x.plaque ? 'Sim' : '—'}</td></tr>`; }))}<p class="small muted">Valores registrados pelo profissional. O sistema não calcula diagnóstico nem índice.</p>`;
}
export const orthoPairs = m => { const cls = v => v ? v.replace('_', ' div. ') : '—'; return `<h3>Medidas ortodônticas</h3><dl class="details-list">${[['Sobressaliência (mm)', m.overjet_mm], ['Sobremordida (mm)', m.overbite_mm], ['Molar direito', cls(m.molar_right)], ['Molar esquerdo', cls(m.molar_left)], ['Canino direito', cls(m.canine_right)], ['Canino esquerdo', cls(m.canine_left)], ['Desvio de linha média (mm)', m.midline_mm]].map(([k, v]) => `<div><dt>${h(k)}</dt><dd>${h(v ?? '—')}</dd></div>`).join('')}</dl>`; };
export async function perioTab(patientId, writer) {
  const r = await api('records', { query: { patient_id: patientId, kind: 'periodontal' } }); const items = r.items.filter(x => x.kind === 'periodontal');
  return panel('Avaliações periodontais', items.length ? table(['Data', 'Profissional', 'Situação', ''], items.map(x => `<tr><td>${h(dateLabel(x.recorded_on))}</td><td>${h(x.professional_name)}</td><td>${badge(x.status)}</td><td>${button('Abrir', 'record-open', x.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma avaliação periodontal.', 'Registre profundidade de sondagem, recessão e sangramento em seis sítios por dente.'), writer ? button('+ Periograma', 'perio-new', patientId, 'btn btn--small btn--primary') : '');
}
function perioForm(patientId) {
  const teeth = [...ROWS.permanent[0], ...ROWS.permanent[1]];
  const n = (name, max) => `<input class="dt-perio__n" name="${name}" inputmode="numeric" maxlength="2" pattern="[0-9]{0,2}" aria-label="${name}" data-max="${max}">`;
  const rows = teeth.map(t => `<tr data-t="${t}"><th scope="row">${t}</th><td>${SITES.map(s => n(`pd_${t}_${s}`, 20)).join('')}</td><td>${SITES.map(s => n(`rec_${t}_${s}`, 20)).join('')}</td><td>${SITES.map(s => `<input type="checkbox" name="bop_${t}_${s}" aria-label="Sangramento ${t} ${s}">`).join('')}</td><td>${n(`mob_${t}`, 3)}</td><td>${n(`fur_${t}`, 3)}</td><td><input type="checkbox" name="pl_${t}" aria-label="Placa ${t}"></td></tr>`).join('');
  const box = modal('Nova avaliação periodontal', `<form><div class="form-grid">${field('Data', 'recorded_on', today(), 'date', `max="${today()}"`, true)}</div><p class="small muted">Preencha apenas os dentes avaliados. Sítios: ${SITES.join(', ')}. Mobilidade e furca de 0 a 3.</p><div class="table-wrap dt-perio"><table><thead><tr><th>Dente</th><th>Profundidade de sondagem</th><th>Recessão</th><th>Sangramento</th><th>Mob.</th><th>Furca</th><th>Placa</th></tr></thead><tbody>${rows}</tbody></table></div>${area('Observações do profissional', 'notes', '', 'maxlength="6000"')}${state.user.is_professional && can('clinical.validate') ? check('Validar e finalizar ao salvar', 'finalize', false) : ''}${formFoot('Salvar periograma')}</form>`, true);
  formHandler(box, (d, f) => {
    const probing = {};
    teeth.forEach(t => {
      const val = k => d[k] === '' || d[k] === undefined ? null : Number(d[k]);
      const pd = SITES.map(s => val(`pd_${t}_${s}`)); const rec = SITES.map(s => val(`rec_${t}_${s}`)); const bop = SITES.map(s => !!f.elements[`bop_${t}_${s}`].checked);
      const mob = val(`mob_${t}`); const fur = val(`fur_${t}`); const pl = f.elements[`pl_${t}`].checked;
      if ([...pd, ...rec].some(v => v !== null) || bop.some(Boolean) || mob !== null || fur !== null || pl) probing[t] = { pd, rec, bop, mobility: mob ?? '', furcation: fur ?? '', plaque: pl };
    });
    if (!Object.keys(probing).length) throw new Error('Preencha ao menos um dente.');
    return api('records', { body: { patient_id: Number(patientId), kind: 'periodontal', recorded_on: d.recorded_on, probing, content: { notes: d.notes }, finalize: !!f.elements.finalize?.checked } });
  }, async () => { closeModal(); toast('Avaliação periodontal salva.'); refresh(); });
}

// ---------- Ortodontia ----------
export async function orthoTab(patientId, writer) {
  const [rec, ev] = await Promise.all([api('records', { query: { patient_id: patientId, kind: 'orthodontic' } }), api('ortho-events', { query: { patient_id: patientId } })]);
  const items = rec.items.filter(x => x.kind === 'orthodontic'); const validator = state.user.is_professional && can('clinical.validate');
  return panel('Avaliações ortodônticas', items.length ? table(['Data', 'Profissional', 'Situação', ''], items.map(x => `<tr><td>${h(dateLabel(x.recorded_on))}</td><td>${h(x.professional_name)}</td><td>${badge(x.status)}</td><td>${button('Abrir', 'record-open', x.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma avaliação ortodôntica.'), writer ? button('+ Avaliação ortodôntica', 'ortho-new', patientId, 'btn btn--small btn--primary') : '') +
    panel('Aparelhos e manutenções', ev.items.length ? table(['Data', 'Evento', 'Aparelho', 'Próximo retorno', 'Profissional', 'Observações'], ev.items.map(e => `<tr><td>${h(dateLabel(e.event_on))}</td><td>${h(e.kind_label)}</td><td>${h(e.appliance)}</td><td>${h(e.next_return_on ? dateLabel(e.next_return_on) : '—')}</td><td>${h(e.professional_name)}</td><td>${h(e.notes || '')}</td></tr>`)) : empty('Nenhum evento registrado.', 'Instalação, manutenções, trocas e remoção do aparelho. O próximo retorno gera alerta quando não houver horário.'), validator ? button('+ Evento', 'ortho-event', `${patientId}|${JSON.stringify(Object.entries(ev.kinds))}`, 'btn btn--small') : '');
}
function orthoForm(patientId) {
  const cls = [['', 'Não registrado'], ['I', 'Classe I'], ['II_1', 'Classe II div. 1'], ['II_2', 'Classe II div. 2'], ['III', 'Classe III']];
  const box = modal('Avaliação ortodôntica', `<form><div class="form-grid">${field('Data', 'recorded_on', today(), 'date', `max="${today()}"`, true)}${field('Sobressaliência (mm)', 'overjet_mm', '', 'text', 'inputmode="decimal" maxlength="6"')}${field('Sobremordida (mm)', 'overbite_mm', '', 'text', 'inputmode="decimal" maxlength="6"')}${field('Desvio de linha média (mm)', 'midline_mm', '', 'text', 'inputmode="decimal" maxlength="6"')}${select('Molar direito', 'molar_right', cls, '')}${select('Molar esquerdo', 'molar_left', cls, '')}${select('Canino direito', 'canine_right', cls, '')}${select('Canino esquerdo', 'canine_left', cls, '')}</div>${area('Análise facial (registro)', 'facial_analysis', '', 'maxlength="3000"')}${area('Aparelho e mecânica registrados pelo profissional', 'appliance_plan', '', 'maxlength="3000"')}${area('Observações', 'notes', '', 'maxlength="4000"')}${state.user.is_professional && can('clinical.validate') ? check('Validar e finalizar ao salvar', 'finalize', false) : ''}${formFoot()}</form>`, true);
  formHandler(box, (d, f) => api('records', { body: { patient_id: Number(patientId), kind: 'orthodontic', recorded_on: d.recorded_on, measures: { overjet_mm: d.overjet_mm, overbite_mm: d.overbite_mm, midline_mm: d.midline_mm, molar_right: d.molar_right, molar_left: d.molar_left, canine_right: d.canine_right, canine_left: d.canine_left }, content: { facial_analysis: d.facial_analysis, appliance_plan: d.appliance_plan, notes: d.notes }, finalize: !!f.elements.finalize?.checked } }), async () => { closeModal(); toast('Avaliação salva.'); refresh(); });
}
function orthoEvent(patientId, kindsJson) {
  const kinds = JSON.parse(kindsJson || '[]');
  const box = modal('Evento ortodôntico', `<form><div class="form-grid">${select('Evento', 'kind', kinds, 'maintenance', true)}${field('Data', 'event_on', today(), 'date', `max="${today()}"`, true)}${field('Aparelho', 'appliance', '', 'text', 'maxlength="120" placeholder="Ex.: aparelho fixo metálico"', true)}${field('Próximo retorno previsto', 'next_return_on', '', 'date')}</div>${area('Observações', 'notes', '', 'maxlength="2000"')}${formFoot()}</form>`);
  formHandler(box, d => api('ortho-events', { body: { ...d, patient_id: Number(patientId), next_return_on: d.next_return_on || null } }), async () => { closeModal(); toast('Evento registrado.'); refresh(); });
}

export function chartActions(id, a2, a3, rawId) {
  return {
    'chart-open': () => chartOpen(id), 'chart-new': () => chartNew(id, a2 || '', a3 || ''), 'chart-compare': () => chartCompare(id),
    'chart-pdf': () => saveDownload(`charts/${id}/pdf`),
    'chart-addendum': async () => { const cat = await chartCatalog(); const c = state.openChart && Number(state.openChart.id) === Number(id) ? state.openChart : await api(`charts/${id}`); addendumForm(c, cat); },
    'perio-new': () => perioForm(id), 'ortho-new': () => orthoForm(id), 'ortho-event': () => orthoEvent(id, rawId.slice(String(id).length + 1)),
  };
}

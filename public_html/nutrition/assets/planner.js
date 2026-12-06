import { state, api, h, button, toast, modal, closeModal, check, formFoot, formHandler, area } from './core.js';
import { itemPicker, bindPickers } from './actions.js';

// Editor de plano alimentar. Cálculos vêm do servidor (pré-visualização sem gravar); o arredondamento é só de apresentação.
// Nada é sugerido automaticamente: o nutricionista escolhe cada alimento, quantidade e substituição.
const MACROS = ['energy_kcal', 'protein_g', 'carbohydrate_g', 'fat_g', 'fiber_g'];
const SHORT = { energy_kcal: 'Energia (kcal)', protein_g: 'Proteínas (g)', carbohydrate_g: 'Carboidratos (g)', fat_g: 'Gorduras (g)', fiber_g: 'Fibras (g)' };
const fmt = v => v === null || v === undefined ? '—' : Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 1 });
const foodInfo = new Map();
function loadFood(id) { if (!foodInfo.has(id)) { const entry = {}; entry.promise = api(`foods/${id}`).catch(() => null).then(v => { entry.resolved = v; return v; }); foodInfo.set(id, entry); } return foodInfo.get(id).promise; }

export async function planEditor(view, plan) {
  const root = view.querySelector('#planner'); if (!root) return;
  const model = structuredClone(plan.draft); let evaluation = plan.evaluation; let dirty = false; let timer = null; let rev = 0;
  const editable = plan.can_edit;
  model.meals.forEach(m => m.items.forEach(i => { i.substitutions ||= []; }));
  // Nomes vêm da avaliação do servidor; informações de medidas caseiras, do cadastro do alimento.
  const nameOf = (mi, ii, si) => { const e = evaluation?.meals?.[mi]?.items?.[ii]; return si === undefined ? e?.name : e?.substitutions?.[si]?.name; };
  await Promise.all(model.meals.flatMap(m => m.items.flatMap(i => [i, ...i.substitutions])).filter(x => x.type === 'food').map(x => loadFood(x.ref_id)));

  const foodInfoSync = id => foodInfo.get(id)?.resolved;
  const itemRow = (x, path, mi, ii, si) => {
    const info = x.type === 'food' && x.ref_id ? foodInfoSync(x.ref_id) : null;
    const units = x.type === 'recipe' ? [['g', 'g'], ['portion', 'porção da receita']] : [[info?.base_unit || 'g', info?.base_unit || 'g'], ...(info?.portions?.length ? [['portion', 'medida caseira']] : [])];
    const sub = si !== undefined;
    return `<div class="nu-item ${sub ? 'nu-item--sub' : ''}" data-path="${path}">${itemPicker('it', { type: x.type, ref_id: x.ref_id, name: nameOf(mi, ii, si) }, { recipes: true })}
      <label class="field nu-qty"><span>Quantidade</span><input name="amount" inputmode="decimal" maxlength="9" value="${h(String(x.amount ?? '').replace('.', ','))}" ${editable ? '' : 'disabled'}></label>
      <label class="field"><span>Unidade</span><select name="unit" ${editable ? '' : 'disabled'}>${units.map(([v, l]) => `<option value="${v}" ${x.unit === v ? 'selected' : ''}>${h(l)}</option>`).join('')}</select></label>
      ${x.unit === 'portion' && x.type === 'food' ? `<label class="field"><span>Medida</span><select name="portion_id" ${editable ? '' : 'disabled'}>${(info?.portions || []).map(p => `<option value="${p.id}" ${Number(x.portion_id) === Number(p.id) ? 'selected' : ''}>${h(p.label)} (${fmt(p.amount)} ${h(info.base_unit)})</option>`).join('')}</select></label>` : ''}
      <label class="field"><span>Preparo</span><input name="preparation" maxlength="160" value="${h(x.preparation || '')}" ${editable ? '' : 'disabled'}></label>
      <label class="field"><span>Observação</span><input name="notes" maxlength="300" value="${h(x.notes || '')}" ${editable ? '' : 'disabled'}></label>
      ${editable ? `<div class="nu-item__actions">${sub ? '' : `<button class="btn btn--small" type="button" data-op="add-sub">+ Substituição</button>`}<button class="btn btn--small btn--text" type="button" data-op="remove">Remover</button></div>` : ''}</div>`;
  };
  const mealBlock = (m, mi) => `<section class="nu-meal" data-meal="${mi}"><div class="nu-meal__head"><label class="field"><span>Refeição</span><input name="meal_name" maxlength="80" value="${h(m.name)}" ${editable ? '' : 'disabled'}></label><label class="field"><span>Horário</span><input name="meal_time" type="time" value="${h(m.time || '')}" ${editable ? '' : 'disabled'}></label>${editable ? `<div class="actions">${mi > 0 ? '<button class="btn btn--small" type="button" data-op="meal-up">↑</button>' : ''}<button class="btn btn--small btn--text" type="button" data-op="meal-remove">Remover refeição</button></div>` : ''}</div>
    <div class="nu-meal__items">${m.items.map((i, ii) => `<div class="nu-item-group">${itemRow(i, `${mi}.${ii}`, mi, ii)}${i.substitutions.length ? `<div class="nu-subs"><p class="small muted">Substituições equivalentes escolhidas pelo nutricionista:</p>${i.substitutions.map((s, si) => itemRow(s, `${mi}.${ii}.${si}`, mi, ii, si)).join('')}</div>` : ''}</div>`).join('') || '<p class="muted small">Nenhum item.</p>'}</div>
    ${editable ? '<button class="btn btn--small" type="button" data-op="add-item">+ Alimento ou receita</button>' : ''}<label class="field full"><span>Orientações da refeição</span><textarea name="meal_notes" rows="2" maxlength="500" ${editable ? '' : 'disabled'}>${h(m.notes || '')}</textarea></label>${totalsLine(mi)}</section>`;
  const totalsLine = mi => { const e = evaluation?.meals?.[mi]; if (!e) return ''; return `<p class="nu-meal__totals small">${MACROS.map(k => `${SHORT[k]}: <strong>${fmt(e.totals[k])}${e.incomplete.includes(k) ? '*' : ''}</strong>`).join(' · ')}</p>`; };
  const summary = () => {
    const e = evaluation; if (!e) return '';
    const pa = e.patient_alerts || {}; const labels = e.alert_labels || {};
    const patientTags = (pa.tags || []).map(t => labels[t] || t);
    return `${patientTags.length || pa.allergies || pa.intolerances || pa.restrictions ? `<div class="notice notice--error"><strong>Paciente:</strong> ${h([...patientTags, pa.allergies, pa.intolerances, pa.restrictions].filter(Boolean).join(' · '))}</div>` : plan.patient_id ? '<p class="small muted">Nenhuma alergia, intolerância ou restrição na anamnese finalizada mais recente.</p>' : ''}
      ${e.alerts.length ? `<div class="notice notice--error" role="alert"><strong>Itens que coincidem com alertas do paciente:</strong><ul>${e.alerts.map(a => `<li>${h(a.item)}: ${h(a.tags.map(t => labels[t] || t).join(', '))}</li>`).join('')}</ul></div>` : ''}
      <div class="table-wrap"><table class="nu-totals"><thead><tr><th scope="col">Nutriente</th><th scope="col">Total</th><th scope="col">Meta</th><th scope="col">Dif.</th></tr></thead><tbody>
      ${MACROS.map(k => `<tr><th scope="row">${SHORT[k]}</th><td>${fmt(e.day_totals[k])}${e.incomplete.includes(k) ? '*' : ''}</td><td><input name="target_${k}" inputmode="decimal" maxlength="9" value="${h(String(model.targets?.[k] ?? '').replace('.', ','))}" ${editable ? '' : 'disabled'} aria-label="Meta de ${SHORT[k]}"></td><td>${e.difference[k] === null ? '—' : (e.difference[k] > 0 ? '+' : '') + fmt(e.difference[k])}</td></tr>`).join('')}</tbody></table></div>
      ${e.incomplete.length ? '<p class="small muted">* Total incompleto: há alimento sem esse dado na tabela de composição. O valor real pode ser maior.</p>' : ''}<p class="small muted">Valores estimados a partir da composição cadastrada (fonte e versão de cada alimento). As metas são definidas pelo nutricionista.</p>`;
  };
  function render() {
    root.innerHTML = `<div class="nu-planner">${editable ? '' : '<p class="notice notice--neutral">Somente leitura.</p>'}<div class="nu-planner__main"><label class="field full"><span>Título</span><input name="plan_title" maxlength="160" value="${h(plan.title)}" ${editable ? '' : 'disabled'}></label>${model.meals.map(mealBlock).join('')}${editable ? '<button class="btn" type="button" data-op="add-meal">+ Refeição</button>' : ''}<label class="field full"><span>Orientações gerais do plano</span><textarea name="guidance" rows="5" maxlength="6000" ${editable ? '' : 'disabled'}>${h(model.guidance || '')}</textarea></label></div>
      <aside class="nu-planner__side"><div class="nu-planner__sticky"><h2>Resumo</h2><p class="form-error" role="alert" data-error hidden></p><div data-summary>${summary()}</div>${editable ? `<div class="actions"><button class="btn" type="button" data-op="save">Salvar rascunho</button>${plan.is_template ? '' : '<button class="btn btn--primary" type="button" data-op="publish">Revisar e publicar</button>'}</div><p class="small muted" data-dirty hidden>Alterações não salvas.</p>` : ''}</div></aside></div>`;
    bindPickers(root, onPick);
  }
  const pathGet = path => { const [mi, ii, si] = path.split('.').map(Number); const item = model.meals[mi].items[ii]; return si === undefined ? item : item.substitutions[si]; };
  async function onPick(box, opt) {
    const path = box.closest('[data-path]').dataset.path; const x = pathGet(path); const type = box.querySelector('select[name$=_type]').value;
    x.type = type; x.ref_id = Number(opt?.value || 0) || null;
    if (type === 'food' && x.ref_id) { const f = await loadFood(x.ref_id); x.unit = f?.base_unit || 'g'; x.portion_id = null; } else if (type === 'recipe') { x.unit = 'g'; x.portion_id = null; }
    changed(true);
  }
  const markDirty = () => { dirty = true; const d = root.querySelector('[data-dirty]'); if (d) d.hidden = false; };
  function changed(rerender = false) { markDirty(); if (rerender) render(); clearTimeout(timer); timer = setTimeout(preview, 450); }
  const valid = x => x.ref_id && String(x.amount ?? '').trim() !== '';
  const draftBody = () => ({ targets: model.targets || {}, guidance: model.guidance || '', meals: model.meals.map(m => ({ name: m.name, time: m.time, notes: m.notes, items: m.items.filter(valid).map(i => ({ ...i, amount: String(i.amount).replace(',', '.'), substitutions: i.substitutions.filter(valid).map(s => ({ ...s, amount: String(s.amount).replace(',', '.') })) })) })) });
  async function preview() {
    const mine = ++rev; const err = root.querySelector('[data-error]');
    try { const e = await api(`meal-plans/${plan.id}/preview`, { body: draftBody() }); if (mine !== rev) return; evaluation = e; err.hidden = true;
      // Os índices da avaliação correspondem aos itens completos; reconstrói-se a tela para exibir nomes e totais atualizados.
      if (model.meals.every(m => m.items.every(i => valid(i) && i.substitutions.every(valid)))) { const focus = document.activeElement?.name; const fpath = document.activeElement?.closest?.('[data-path]')?.dataset.path; render(); if (focus) { const sel = fpath ? `[data-path="${fpath}"] [name="${focus}"]` : `[name="${focus}"]`; const el = root.querySelector(sel); el?.focus(); if (el?.setSelectionRange && el.type !== 'time') { try { el.setSelectionRange(el.value.length, el.value.length); } catch { /* campo sem cursor */ } } } }
      else root.querySelector('[data-summary]').innerHTML = summary();
    } catch (x) { if (mine === rev) { err.textContent = x.message; err.hidden = false; } }
  }
  async function save() {
    const r = await api(`meal-plans/${plan.id}`, { body: { ...draftBody(), title: plan.title, draft_version: plan.draft_version } });
    plan.draft_version = r.draft_version; dirty = false; const d = root.querySelector('[data-dirty]'); if (d) d.hidden = true; return r;
  }
  root.addEventListener('input', e => {
    const t = e.target; if (!editable || t.matches('[data-pick-search]')) return;
    const mealEl = t.closest('[data-meal]'); const itemEl = t.closest('[data-path]');
    if (t.name === 'plan_title') { plan.title = t.value; return markDirty(); }
    if (t.name === 'guidance') { model.guidance = t.value; return markDirty(); }
    if (t.name?.startsWith('target_')) { model.targets ||= {}; model.targets[t.name.slice(7)] = t.value.trim() === '' ? null : t.value.replace(',', '.'); return changed(); }
    if (itemEl && ['amount', 'preparation', 'notes'].includes(t.name)) { pathGet(itemEl.dataset.path)[t.name] = t.value; return t.name === 'amount' ? changed() : markDirty(); }
    if (mealEl) { const m = model.meals[Number(mealEl.dataset.meal)]; if (t.name === 'meal_name') m.name = t.value; if (t.name === 'meal_time') m.time = t.value; if (t.name === 'meal_notes') m.notes = t.value; markDirty(); }
  });
  root.addEventListener('change', e => {
    const t = e.target; const itemEl = t.closest('[data-path]'); if (!editable || !itemEl) return;
    const x = pathGet(itemEl.dataset.path);
    if (t.name === 'unit') { x.unit = t.value; x.portion_id = t.value === 'portion' ? foodInfoSync(x.ref_id)?.portions?.[0]?.id || null : null; changed(true); }
    if (t.name === 'portion_id') { x.portion_id = Number(t.value); changed(); }
    if (t.name === 'it_type') { x.type = t.value; x.ref_id = null; x.unit = 'g'; x.portion_id = null; changed(true); }
  });
  root.addEventListener('click', async e => {
    const b = e.target.closest('[data-op]'); if (!b || !editable) return; const op = b.dataset.op;
    const mealEl = b.closest('[data-meal]'); const mi = mealEl ? Number(mealEl.dataset.meal) : -1; const path = b.closest('[data-path]')?.dataset.path;
    const blank = () => ({ type: 'food', ref_id: null, amount: '', unit: 'g', portion_id: null, preparation: '', notes: '', substitutions: [] });
    if (op === 'add-meal') { model.meals.push({ name: 'Nova refeição', time: '', notes: '', items: [] }); return changed(true); }
    if (op === 'meal-remove') { if (model.meals[mi].items.length && !confirm('Remover a refeição e seus itens?')) return; model.meals.splice(mi, 1); return changed(true); }
    if (op === 'meal-up') { const [m] = model.meals.splice(mi, 1); model.meals.splice(mi - 1, 0, m); return changed(true); }
    if (op === 'add-item') { model.meals[mi].items.push(blank()); markDirty(); return render(); }
    if (op === 'add-sub') { const [a, i] = path.split('.').map(Number); const s = blank(); delete s.substitutions; model.meals[a].items[i].substitutions.push(s); markDirty(); return render(); }
    if (op === 'remove') { const [a, i, s] = path.split('.').map(Number); if (s === undefined) model.meals[a].items.splice(i, 1); else model.meals[a].items[i].substitutions.splice(s, 1); return changed(true); }
    if (op === 'save') { b.disabled = true; try { await save(); toast('Rascunho salvo.'); } catch (x) { toast(x.message, true); } finally { b.disabled = false; } return; }
    if (op === 'publish') {
      try { if (dirty) await save(); await preview(); } catch (x) { return toast(x.message, true); }
      const ev = evaluation; const hasAlerts = ev?.alerts?.length;
      const box = modal('Revisar e publicar', `<p>Ao publicar, a composição atual fica congelada nesta versão: mudanças futuras nos alimentos não a alteram. O PDF e o portal mostram apenas versões publicadas.</p>${hasAlerts ? `<div class="notice notice--error"><strong>${ev.alerts.length} item(ns) coincidem com alertas do paciente.</strong> ${h(ev.alerts.map(a => a.item).join(', '))}</div>` : ''}${ev?.incomplete?.length ? '<p class="notice">Há nutrientes com total incompleto por falta de dados na tabela de composição.</p>' : ''}<form>${check('Revisei todas as refeições, quantidades, substituições e orientações deste plano.', 'reviewed', false)}${hasAlerts ? check('Estou ciente dos alertas de alergia/restrição e mantenho os itens após avaliação profissional.', 'alerts_acknowledged', false) : ''}${area('Nota de revisão (opcional)', 'review_note', '', 'maxlength="500"')}${formFoot('Publicar')}</form>`);
      formHandler(box, (d, f) => { if (!f.elements.reviewed.checked) throw new Error('Confirme a revisão antes de publicar.'); return api(`meal-plans/${plan.id}/publish`, { body: { draft_version: plan.draft_version, reviewed: true, alerts_acknowledged: !!f.elements.alerts_acknowledged?.checked, review_note: d.review_note } }); }, async r => { closeModal(); toast(`Plano publicado (versão ${r.version}).`); window.dispatchEvent(new Event('refresh-view')); });
    }
  });
  render();
  window.addEventListener('hashchange', function leave() { window.removeEventListener('hashchange', leave); if (dirty) toast('Saiu do editor com alterações não salvas no plano.', true); });
  state.planDirty = () => dirty;
}

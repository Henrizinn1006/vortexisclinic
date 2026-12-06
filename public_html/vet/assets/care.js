// Vortexis Vet: vacinas previstas e lembretes, estoque por lote, orçamentos e internação.
// Nada aqui calcula dose, sugere conduta ou simula monitoramento. Lembretes são enviados manualmente, com autorização.
import { state, api, h, money, moneyInput, today, addDays, dateLabel, datetime, labels, badge, can, button, field, select, area, check, modal, closeModal, formFoot, formHandler, confirmAction, toast, table, panel, head, empty, metric, uuid, qtyLabel, unitOptions } from './core.js';
import { animalLink } from './animals.js';

const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const done = (message = 'Alterações salvas.') => async () => { closeModal(); toast(message); refresh(); };
const PREV = { vaccine: 'Vacina', deworming: 'Vermifugação', ectoparasite: 'Ectoparasitas', other: 'Outro preventivo' };
const CAT = { medicine: 'Medicamento', vaccine: 'Vacina', supply: 'Insumo', retail: 'Item de venda' };
const MOVE = { in: 'Entrada', out: 'Saída / venda', consume: 'Consumo em atendimento', loss: 'Perda / descarte', adjust: 'Ajuste' };
const QUOTE = { draft: 'Rascunho', sent: 'Enviado', accepted: 'Aceito', rejected: 'Recusado', expired: 'Vencido', canceled: 'Cancelado' };
const OUTCOME = { discharged: 'Alta', transferred: 'Transferência', deceased: 'Óbito' };
const ENTRY = { evolution: 'Evolução', order: 'Ordem do veterinário', administration: 'Administração', feeding: 'Alimentação' };
const RESULT = { done: 'Feito', not_done: 'Não feito', partial: 'Parcial' };
const ACCEPT = [['presencial', 'Aceite presencial'], ['assinatura_fisica', 'Assinatura em via física'], ['whatsapp', 'WhatsApp'], ['email', 'E-mail'], ['telefone', 'Telefone']];

/** Seletor de animal com busca. */
export function animalPicker(preset = null, name = 'animal_id') {
  return `<div class="oc-picker full form-grid">${preset ? '' : `<label class="field"><span>Buscar animal *</span><input type="search" data-animal-search placeholder="Nome, microchip, tutor ou telefone" maxlength="100" autocomplete="off"></label>`}<label class="field" data-animal-choice ${preset ? '' : 'hidden'}><span>Animal *</span><select name="${name}" required>${preset ? `<option value="${preset.id}" selected>${h(preset.name)}</option>` : '<option value="">Selecione</option>'}</select></label></div>`;
}
export function bindAnimalPicker(box, onChange) {
  const input = box.querySelector('[data-animal-search]'); const sel = box.querySelector('[data-animal-choice] select'); let timer, rev = 0;
  input?.addEventListener('input', () => { clearTimeout(timer); const mine = ++rev; if (input.value.trim().length < 2) return; timer = setTimeout(async () => { try { const r = await api('animals', { query: { q: input.value.trim(), status: 'active' } }); if (mine !== rev) return; sel.innerHTML = r.items.length ? r.items.map(a => `<option value="${a.id}">${h(a.name)} · ${h(a.species)}${a.tutors ? ' · ' + h(a.tutors) : ''}</option>`).join('') : '<option value="">Nenhum animal encontrado</option>'; box.querySelector('[data-animal-choice]').hidden = false; sel.dispatchEvent(new Event('change')); } catch (e) { toast(e.message, true); } }, 250); });
  sel?.addEventListener('change', () => onChange?.(sel.value)); if (sel?.value) onChange?.(sel.value);
}

// ---------- Vacinas e lembretes ----------
export async function vacinasPage() {
  const days = state.dueDays || 30; const st = state.reminderStatus || 'pending';
  const [due, rem] = await Promise.all([api('preventive/due', { query: { from: addDays(today(), -90), to: addDays(today(), Number(days)) } }), can('schedule.write') ? api('reminders', { query: { status: st } }) : null]);
  const dueRows = due.items.map(x => `<tr class="${x.planned_on < today() ? 'vt-overdue' : ''}"><td>${h(dateLabel(x.planned_on))}${x.planned_on < today() ? '<small>atrasado</small>' : ''}</td><td>${animalLink(x.animal_id, x.animal_name)}<small>${h(x.species)}</small></td><td>${h(PREV[x.category] || x.category)}<small>${h(x.name)}</small></td><td>${h(x.tutor_name || '—')}</td><td><a class="btn btn--small" href="#animal/${Number(x.animal_id)}/vacinas">Carteira</a></td></tr>`);
  return head('Vacinas e preventivos', 'Previsões registradas pelo veterinário em cada animal. O sistema não sugere calendário: só lista o que foi previsto.') +
    `<form class="filters" id="due-filter">${select('Período', 'days', [['7', 'Próximos 7 dias'], ['30', 'Próximos 30 dias'], ['60', 'Próximos 60 dias'], ['120', 'Próximos 120 dias']], String(days))}<button class="btn" type="submit">Aplicar</button></form>` +
    panel(`Previstos e atrasados (${due.items.length})`, due.items.length ? table(['Data prevista', 'Animal', 'Preventivo', 'Tutor', ''], dueRows) : empty('Nada previsto no período.')) +
    (rem ? `<div class="notice notice--neutral">${h(rem.note)}</div>` + `<nav class="tabs" aria-label="Lembretes">${[['pending', 'Para enviar'], ['blocked', 'Sem autorização'], ['sent_manual', 'Enviados'], ['dismissed', 'Dispensados']].map(([k, l]) => `<a href="#vacinas" data-action="reminder-tab" data-id="${k}" class="${st === k ? 'active' : ''}">${l}</a>`).join('')}</nav>` +
      panel('Lembretes', rem.items.length ? table(['Data', 'Animal / tutor', 'Tipo', 'Mensagem', ''], rem.items.map(r => `<tr><td>${h(dateLabel(r.due_on))}</td><td>${animalLink(r.animal_id, r.animal_name)}<small>${h(r.tutor_name || 'sem tutor autorizado')}</small></td><td>${h(rem.kinds[r.kind] || r.kind)}</td><td><small>${h(r.text)}</small></td><td><div class="actions">${r.whatsapp_url ? `<a class="btn btn--small btn--primary" href="${h(r.whatsapp_url)}" target="_blank" rel="noopener noreferrer">Abrir WhatsApp</a>` : ''}${r.status === 'pending' ? button('Marcar enviado', 'reminder-sent', r.id, 'btn btn--small') : ''}${['pending', 'blocked'].includes(r.status) ? button('Dispensar', 'reminder-dismiss', r.id, 'btn btn--small btn--text') : ''}</div></td></tr>`)) : empty(st === 'blocked' ? 'Nenhum lembrete bloqueado.' : 'Nenhum lembrete nesta lista.', st === 'blocked' ? 'Lembretes bloqueados aguardam o consentimento "lembretes" registrado no animal.' : '')) : '');
}

// ---------- Estoque ----------
export async function estoquePage(tab = 'produtos') {
  const r = await api('stock'); state.stockData = r; const w = can('stock.write'); const a = r.alerts;
  const tabs = [['produtos', 'Produtos e lotes'], ['movimentos', 'Movimentações']];
  let content = '';
  if (tab === 'movimentos') { const m = await api('stock/movements', { query: { from: state.stockFrom || addDays(today(), -30), to: today() } }); content = panel(`${m.items.length} movimentação(ões) nos últimos 30 dias`, m.items.length ? table(['Data', 'Produto / lote', 'Tipo', 'Quantidade', 'Vínculo', 'Pessoa'], m.items.map(x => `<tr><td>${h(datetime(x.created_at))}</td><td>${h(x.product_name)}<small>lote ${h(x.lot)} · val. ${h(dateLabel(x.expires_on))}</small></td><td>${h(MOVE[x.kind] || x.kind)}${x.reason ? `<small>${h(x.reason)}</small>` : ''}</td><td>${h(qtyLabel(x.qty))} ${h(x.measure_unit)}</td><td>${x.animal_id ? animalLink(x.animal_id, x.animal_name) : '—'}</td><td>${h(x.actor_name)}</td></tr>`)) : empty('Nenhuma movimentação.')); }
  else content = panel(`${r.items.length} produto(s)`, r.items.length ? table(['Produto', 'Categoria', 'Disponível', 'Lotes (validade)', ''], r.items.map(p => `<tr class="${Number(p.active) ? '' : 'muted'}"><td><strong>${h(p.name)}</strong><small>${h(p.sku)}${p.manufacturer ? ' · ' + h(p.manufacturer) : ''}${Number(p.controlled) ? ' · <b>controle especial: bloqueado</b>' : ''}</small></td><td>${h(CAT[p.category])}<small>${Number(p.sale_price) ? 'venda ' + h(money(p.sale_price)) : ''}</small></td><td><strong>${h(qtyLabel(p.usable))}</strong> ${h(p.measure_unit)}${p.total !== p.usable ? `<small>${h(qtyLabel(p.total))} com vencidos</small>` : ''}${Number(p.min_qty) ? `<small>mínimo ${h(qtyLabel(p.min_qty))}</small>` : ''}</td><td>${p.lots.length ? p.lots.map(l => `<span class="badge ${l.expired ? 'badge--overdue' : ''}">${h(l.lot)} · ${h(dateLabel(l.expires_on))} · ${h(qtyLabel(l.qty))}</span>`).join(' ') : '—'}</td><td><div class="actions">${w && Number(p.active) ? button('Entrada', 'stock-in', p.id, 'btn btn--small btn--primary') : ''}${w && p.lots.length && !Number(p.controlled) ? button('Saída', 'stock-out', p.id, 'btn btn--small') : ''}${w && p.lots.length ? button('Ajuste / perda', 'stock-adjust', p.id, 'btn btn--small btn--text') : ''}${w ? button('Editar', 'product-edit', p.id, 'btn btn--small btn--text') : ''}</div></td></tr>`)) : empty('Nenhum produto cadastrado.', 'Cadastre vacinas, medicamentos e insumos para controlar lotes e validade.'), w ? button('+ Produto', 'product-new', '', 'btn btn--small btn--primary') + button('+ Fornecedor', 'stock-supplier-new', '', 'btn btn--small') : '');
  return head('Estoque', 'Entradas por lote e validade, saídas, consumo em atendimento, perdas e ajustes. Saldo negativo e lote vencido são bloqueados no servidor. Medicamentos de controle especial não são movimentados por este sistema.') +
    `<div class="metrics">${metric('Abaixo do mínimo', a.low.length, a.low.slice(0, 3).map(x => x.name).join(', ') || 'Nenhum', !!a.low.length)}${metric('Vencendo em breve', a.expiring.filter(l => !Number(l.expired)).length, 'Lotes com saldo')}${metric('Vencidos com saldo', a.expiring.filter(l => Number(l.expired)).length, 'Bloqueados para uso')}</div>` +
    `<nav class="tabs" aria-label="Estoque">${tabs.map(([k, l]) => `<a class="${tab === k ? 'active' : ''}" href="#estoque/${k}">${l}</a>`).join('')}</nav>${content}`;
}
const lotChoices = (p, includeExpired = false) => p.lots.filter(l => includeExpired || !l.expired).map(l => [l.id, `Lote ${l.lot} · val. ${dateLabel(l.expires_on)} · ${qtyLabel(l.qty)} ${p.measure_unit}${l.expired ? ' · VENCIDO' : ''}`]);
const product = id => state.stockData.items.find(p => Number(p.id) === Number(id));
function productForm(id = '') {
  const p = id ? product(id) : null; const sup = state.stockData.suppliers || [];
  const box = modal(p ? 'Editar produto' : 'Novo produto', `<form><div class="form-grid">${field('Código (SKU)', 'sku', p?.sku, 'text', 'maxlength="40" pattern="[A-Za-z0-9._-]+"', true)}${field('Nome', 'name', p?.name, 'text', 'maxlength="160"', true)}${select('Categoria', 'category', Object.entries(CAT), p?.category || 'supply', true)}${field('Unidade de medida', 'measure_unit', p?.measure_unit || 'un', 'text', 'maxlength="20" placeholder="dose, ml, comprimido, un"', true)}${field('Estoque mínimo', 'min_qty', p ? qtyLabel(p.min_qty) : '', 'text', 'inputmode="decimal"')}${field('Preço de venda (R$)', 'sale_price', p ? moneyInput(p.sale_price) : '', 'text', 'inputmode="decimal"')}${field('Fabricante', 'manufacturer', p?.manufacturer, 'text', 'maxlength="120"')}${select('Fornecedor', 'supplier_id', [['', '—'], ...sup.map(s => [s.id, s.name])], p?.supplier_id || '')}</div>${check('Sujeito a controle especial (bloqueia saídas, orçamentos e aplicações por este sistema)', 'controlled', Number(p?.controlled))}${p ? check('Ativo', 'active', Number(p.active)) : ''}${formFoot()}</form>`, true);
  formHandler(box, (d, f) => api(p ? `stock/products/${p.id}` : 'stock/products', { body: { ...d, supplier_id: d.supplier_id || null, controlled: f.elements.controlled.checked, ...(p ? { active: f.elements.active.checked } : {}) } }), done('Produto salvo.'));
}
function stockIn(id) {
  const p = product(id); const sup = state.stockData.suppliers || [];
  const box = modal(`Entrada · ${p.name}`, `<form><div class="form-grid">${field('Lote', 'lot', '', 'text', 'maxlength="40"', true)}${field('Validade', 'expires_on', '', 'date', '', true)}${field(`Quantidade (${p.measure_unit})`, 'qty', '', 'text', 'inputmode="decimal"', true)}${field('Custo unitário (R$)', 'unit_cost', '', 'text', 'inputmode="decimal"')}${select('Fornecedor', 'supplier_id', [['', '—'], ...sup.map(s => [s.id, s.name])], p.supplier_id || '')}</div><p class="small muted">Mesmo lote precisa ter a mesma validade. A entrada soma ao saldo do lote.</p>${formFoot('Registrar entrada')}</form>`);
  const key = uuid(); formHandler(box, d => api('stock/in', { body: { ...d, product_id: p.id, supplier_id: d.supplier_id || null, idempotency_key: key } }), done('Entrada registrada.'));
}
function stockOut(id) {
  const p = product(id);
  const box = modal(`Saída · ${p.name}`, `<form><div class="form-grid">${select('Tipo', 'kind', [['out', 'Saída / venda'], ['consume', 'Consumo em atendimento (vinculado ao animal)']], 'out', true)}${select('Lote', 'lot_id', lotChoices(p), '', true)}${field(`Quantidade (${p.measure_unit})`, 'qty', '', 'text', 'inputmode="decimal"', true)}${field('Motivo / observação', 'reason', '', 'text', 'maxlength="300"')}</div><div data-animal hidden>${animalPicker()}</div>${formFoot('Registrar saída')}</form>`);
  const kind = box.querySelector('[name=kind]'); const wrap = box.querySelector('[data-animal]'); const t = () => { wrap.hidden = kind.value !== 'consume'; wrap.querySelector('select').required = kind.value === 'consume'; }; kind.onchange = t; t(); bindAnimalPicker(box);
  const key = uuid(); formHandler(box, d => api(`stock/${d.kind}`, { body: { lot_id: Number(d.lot_id), qty: d.qty, reason: d.reason, idempotency_key: key, ...(d.kind === 'consume' ? { animal_id: Number(d.animal_id) } : {}) } }), done('Saída registrada.'));
}
function stockAdjust(id) {
  const p = product(id);
  const box = modal(`Ajuste ou perda · ${p.name}`, `<form><div class="form-grid">${select('Tipo', 'kind', [['loss', 'Perda / descarte (sai do saldo)'], ['adjust', 'Ajuste de inventário (+ ou −)']], 'loss', true)}${select('Lote', 'lot_id', lotChoices(p, true), '', true)}${field(`Quantidade (${p.measure_unit})`, 'qty', '', 'text', 'inputmode="decimal" placeholder="No ajuste, use − para reduzir"', true)}</div>${area('Motivo *', 'reason', '', 'minlength="5" maxlength="300" required')}${formFoot('Registrar')}</form>`);
  const key = uuid(); formHandler(box, d => api(d.kind === 'loss' ? 'stock/loss' : 'stock/adjust', { body: { lot_id: Number(d.lot_id), qty: d.qty, reason: d.reason, idempotency_key: key } }), done('Movimentação registrada.'));
}

// ---------- Orçamentos ----------
export async function quotesTab(animalId = '') {
  const st = state.quoteStatus ?? ''; const r = await api('quotes', { query: animalId ? { animal_id: animalId } : { status: st } });
  return (animalId ? '' : `<form class="filters" id="quote-filter">${select('Situação', 'status', [['', 'Todas'], ...Object.entries(QUOTE)], st)}<button class="btn" type="submit">Filtrar</button></form>`) +
    `<div class="notice notice--neutral">Orçamento aceito não é pagamento: depois do aceite, gere a cobrança no financeiro. Descontos e alteração de preço exigem permissão.</div>` +
    panel('Orçamentos', r.items.length ? table(['Nº', 'Animal / tutor', 'Título', 'Validade', 'Total', 'Situação', ''], r.items.map(q => `<tr><td>#${Number(q.id)}<small>rev. ${Number(q.revision)}</small></td><td>${animalLink(q.animal_id, q.animal_name)}<small>${h(q.tutor_name)}</small></td><td>${h(q.title)}</td><td>${h(dateLabel(q.valid_until))}</td><td>${h(money(q.total))}</td><td>${badge(q.status)}</td><td>${button('Abrir', 'quote-open', q.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum orçamento.'), can('quotes.write') ? button('+ Orçamento', 'quote-new', animalId, 'btn btn--small btn--primary') : '');
}
async function catalog() { const [s, st] = await Promise.all([api('services', { query: { active: '1' } }), can('stock.read') ? api('stock') : { items: [] }]); return { services: s.items.filter(x => Number(x.active)), products: st.items.filter(p => Number(p.active) && !Number(p.controlled)) }; }
const itemRow = (cat, it = {}) => `<div class="vt-quote-item form-grid"><label class="field"><span>Item</span><select name="ref" data-ref>${[['other:', 'Item livre'], ...cat.services.map(s => [`service:${s.id}`, `Serviço · ${s.name}`]), ...cat.products.map(p => [`product:${p.id}`, `Produto · ${p.name}`])].map(([v, l]) => `<option value="${h(v)}" ${`${it.item_kind}:${it.item_id ?? ''}` === v ? 'selected' : ''}>${h(l)}</option>`).join('')}</select></label>${field('Descrição', 'description', it.description || '', 'text', 'maxlength="200"')}${field('Qtde', 'qty', it.qty ? qtyLabel(it.qty) : '1', 'text', 'inputmode="decimal"', true)}${field('Preço unit. (R$)', 'unit_price', it.unit_price ? moneyInput(it.unit_price) : '', 'text', 'inputmode="decimal" placeholder="Tabela"')}<button class="btn btn--small btn--text" type="button" data-remove aria-label="Remover item">×</button></div>`;
async function quoteForm(animalId = '', q = null) {
  const cat = await catalog(); const disc = can('discounts.authorize');
  const preset = q ? { id: q.animal_id, name: q.animal_name } : animalId && state.currentPatient && Number(state.currentPatient.id) === Number(animalId) ? state.currentPatient : null;
  const box = modal(q ? `Editar orçamento #${q.id} (rev. ${q.revision})` : 'Novo orçamento', `<form><div class="form-grid">${q ? `<p class="full"><strong>${h(q.animal_name)}</strong></p>` : animalPicker(preset)}${field('Título', 'title', q?.title || '', 'text', 'maxlength="160" placeholder="Ex.: castração, exames pré-operatórios"', true)}${(state.user.units || []).length ? select('Unidade (tabela de preço)', 'unit_id', unitOptions('Preço base'), q?.unit_id || '') : ''}${field('Validade', 'valid_until', q?.valid_until || addDays(today(), 15), 'date', `min="${today()}"`, true)}</div><h3>Itens</h3><div data-items>${(q?.items?.length ? q.items : [{}]).map(i => itemRow(cat, i)).join('')}</div><button class="btn btn--small" type="button" data-add>+ Item</button>${disc ? `<div class="form-grid">${field('Desconto (R$)', 'discount', q ? moneyInput(q.discount) : '', 'text', 'inputmode="decimal"')}${field('Motivo do desconto', 'discount_reason', q?.discount_reason || '', 'text', 'maxlength="300"')}</div>` : '<p class="small muted">Desconto e alteração de preço de tabela exigem permissão de autorizar descontos. Os valores são recalculados no servidor.</p>'}${area('Observações', 'notes', q?.notes || '', 'maxlength="1000"')}${formFoot(q ? 'Salvar rascunho' : 'Criar rascunho')}</form>`, true);
  if (!q) bindAnimalPicker(box);
  const list = box.querySelector('[data-items]'); box.querySelector('[data-add]').onclick = () => list.insertAdjacentHTML('beforeend', itemRow(cat));
  list.addEventListener('click', e => { if (e.target.closest('[data-remove]') && list.children.length > 1) e.target.closest('.vt-quote-item').remove(); });
  formHandler(box, d => {
    const items = [...list.querySelectorAll('.vt-quote-item')].map(row => { const [kind, ref] = row.querySelector('[data-ref]').value.split(':'); const get = n => row.querySelector(`[name=${n}]`).value; return { item_kind: kind, item_id: ref ? Number(ref) : null, description: get('description'), qty: get('qty'), unit_price: get('unit_price') }; });
    if (items.some(i => i.item_kind === 'other' && (!i.description || !i.unit_price))) throw new Error('Itens livres precisam de descrição e preço.');
    const body = { title: d.title, unit_id: d.unit_id || null, valid_until: d.valid_until, items, notes: d.notes, ...(disc ? { discount: d.discount || '0', discount_reason: d.discount_reason } : {}) };
    return q ? api(`quotes/${q.id}`, { body: { ...body, version: Number(q.version) } }) : api('quotes', { body: { ...body, animal_id: Number(d.animal_id) } });
  }, async r => { closeModal(); toast('Orçamento salvo.'); refresh(); if (!q && r?.id) quoteOpen(r.id); });
}
async function quoteOpen(id) {
  const q = await api(`quotes/${id}`); const w = can('quotes.write');
  const ops = [w && q.status === 'draft' ? button('Editar', 'quote-edit', q.id, 'btn') : '', w && q.status === 'draft' ? button('Enviar ao tutor', 'quote-op', `${q.id}|send`, 'btn btn--primary') : '', w && q.status === 'sent' ? button('Registrar aceite', 'quote-accept', q.id, 'btn btn--primary') : '', w && ['sent', 'expired', 'rejected'].includes(q.status) ? button('Nova revisão', 'quote-op', `${q.id}|revise`, 'btn') : '', w && q.status === 'sent' ? button('Recusado', 'quote-close', `${q.id}|reject`, 'btn') : '', w && !['accepted', 'canceled'].includes(q.status) ? button('Cancelar', 'quote-close', `${q.id}|cancel`, 'btn btn--text') : '', can('finance.write') && q.status === 'accepted' && !q.receivable_ids.length ? button('Gerar cobrança', 'quote-charge', q.id, 'btn btn--primary') : ''].join('');
  modal(`Orçamento #${q.id} · rev. ${q.revision}`, `<p>${badge(q.status)} · ${h(q.title)} · validade ${h(dateLabel(q.valid_until))}</p>` + table(['Item', 'Qtde', 'Unitário', 'Total'], q.items.map(i => `<tr><td>${h(i.description)}</td><td>${h(qtyLabel(i.qty))}</td><td>${h(money(i.unit_price))}</td><td>${h(money(i.total))}</td></tr>`)) +
    `<p class="vt-quote-total">Subtotal ${h(money(q.subtotal))}${Number(q.discount) ? ` · desconto ${h(money(q.discount))}${q.discount_reason ? ` (${h(q.discount_reason)})` : ''}` : ''} · <strong>Total ${h(money(q.total))}</strong></p>` +
    (q.accepted_at ? `<p class="small muted">Aceite registrado em ${h(datetime(q.accepted_at))} (${h(Object.fromEntries(ACCEPT)[q.acceptance_method] || q.acceptance_method)})${q.acceptance_note ? ' · ' + h(q.acceptance_note) : ''}. ${q.receivable_ids.length ? `Cobrança gerada (${q.receivable_ids.length} parcela[s]).` : 'Ainda sem cobrança.'}</p>` : '') +
    (q.closed_reason ? `<p class="small muted">${h(q.closed_reason)}</p>` : '') +
    (q.revisions.length ? `<details><summary>Revisões enviadas (${q.revisions.length})</summary><ul>${q.revisions.map(r => `<li>rev. ${Number(r.revision)} · ${h(datetime(r.created_at))} · ${h(r.actor_name)}</li>`).join('')}</ul></details>` : '') +
    `<div class="actions oc-modal-actions">${ops}</div>`, true);
}
function quoteAccept(id) {
  const box = modal('Registrar aceite do tutor', `<form>${select('Como o tutor aceitou', 'method', ACCEPT, 'presencial', true)}${field('Observação', 'note', '', 'text', 'maxlength="300"')}<p class="small muted">O aceite não registra pagamento. A cobrança é gerada à parte, no financeiro.</p>${formFoot('Registrar aceite')}</form>`);
  formHandler(box, d => api(`quotes/${id}/accept`, { body: d }), async () => { closeModal(); toast('Aceite registrado.'); refresh(); quoteOpen(id); });
}
function quoteCharge(id) {
  const box = modal('Gerar cobrança do orçamento', `<form><div class="form-grid">${field('Primeiro vencimento', 'due_date', today(), 'date', '', true)}${field('Parcelas', 'installments', '1', 'number', 'min="1" max="24"', true)}</div>${formFoot('Gerar cobrança')}</form>`);
  formHandler(box, d => api(`quotes/${id}/charge`, { body: { due_date: d.due_date, installments: Number(d.installments) } }), async () => { closeModal(); toast('Cobrança gerada no financeiro.'); refresh(); });
}
export async function pricesPanel() {
  if (!(state.user.units || []).length) return '';
  const r = await api('prices');
  return panel('Preços por unidade', `<p class="panel__body small muted">Sem preço específico, vale o preço base do serviço ou produto.</p>` + (r.items.length ? table(['Unidade', 'Item', 'Preço', ''], r.items.map(p => `<tr><td>${h(p.unit_name)}</td><td>${h(p.item_name)}<small>${p.item_kind === 'service' ? 'serviço' : 'produto'}</small></td><td>${h(money(p.price))}</td><td>${button('Remover', 'price-remove', `${p.unit_id}|${p.item_kind}|${p.item_id}`, 'btn btn--small btn--text')}</td></tr>`)) : empty('Nenhum preço específico.')), button('+ Preço por unidade', 'price-new', '', 'btn btn--small'));
}
async function priceForm() {
  const cat = await catalog();
  const box = modal('Preço por unidade', `<form><div class="form-grid">${select('Unidade', 'unit_id', (state.user.units || []).map(u => [u.id, u.name]), '', true)}${select('Item', 'ref', [...cat.services.map(s => [`service:${s.id}`, `Serviço · ${s.name}`]), ...cat.products.map(p => [`product:${p.id}`, `Produto · ${p.name}`])], '', true)}${field('Preço (R$)', 'price', '', 'text', 'inputmode="decimal"', true)}</div>${formFoot()}</form>`);
  formHandler(box, d => { const [kind, ref] = d.ref.split(':'); return api('prices', { body: { unit_id: Number(d.unit_id), item_kind: kind, item_id: Number(ref), price: d.price } }); }, done('Preço salvo.'));
}

// ---------- Internação ----------
export async function internacoesPage() {
  const st = state.admissionStatus || 'admitted'; const r = await api('admissions', { query: { status: st } });
  if (!r.enabled && st === 'admitted' && !r.items.length) return head('Internação', r.note) + empty('Módulo de internação desativado.', 'O gestor pode ativá-lo em Configurações, e cadastrar leitos em Salas, equipamentos e leitos.', '<a class="btn" href="#atendimentos">Voltar aos atendimentos</a>');
  const beds = r.beds.map(b => `<li class="vt-bed ${Number(b.occupied) >= Number(b.capacity) ? 'vt-bed--busy' : ''}"><strong>${h(b.name)}</strong><small>${Number(b.occupied)}/${Number(b.capacity)} ocupado(s)${b.availability !== 'available' ? ' · indisponível' : ''}</small></li>`).join('');
  return head('Internação', r.note, r.enabled && can('clinical.write') && state.user.is_professional ? button('+ Internar animal', 'admission-new', '', 'btn btn--primary') : '') +
    `<nav class="tabs" aria-label="Atendimentos"><a href="#atendimentos">Fila do dia</a><a class="active" href="#internacao">Internação</a></nav>` +
    (beds ? `<ul class="vt-beds">${beds}</ul>` : '') + `<form class="filters" id="admission-filter">${select('Situação', 'status', [['admitted', 'Internados'], ['discharged', 'Altas'], ['transferred', 'Transferidos'], ['deceased', 'Óbitos']], st)}<button class="btn" type="submit">Filtrar</button></form>` +
    panel(`${r.items.length} registro(s)`, r.items.length ? table(['Animal', 'Leito', 'Entrada', 'Veterinário(a)', 'Situação', ''], r.items.map(a => `<tr><td>${animalLink(a.animal_id, a.animal_name)}<small>${h(a.species)}</small></td><td>${h(a.bed_name || '—')}</td><td>${h(datetime(a.admitted_at))}${a.discharged_at ? `<small>saída ${h(datetime(a.discharged_at))}</small>` : ''}</td><td>${h(a.professional_name)}</td><td>${badge(a.status)}</td><td>${button('Abrir', 'admission-open', a.id, 'btn btn--small btn--primary')}</td></tr>`)) : empty('Nenhum animal nesta situação.'));
}
async function admissionForm(animalId = '') {
  const r = await api('admissions'); const beds = r.beds.filter(b => b.availability === 'available' && Number(b.occupied) < Number(b.capacity));
  const preset = animalId && state.currentPatient && Number(state.currentPatient.id) === Number(animalId) ? state.currentPatient : null;
  const box = modal('Internar animal', `<form><div class="form-grid">${animalPicker(preset)}${select('Leito', 'bed_id', [['', 'Sem leito definido'], ...beds.map(b => [b.id, b.name])], '')}</div>${area('Motivo da internação *', 'reason', '', 'minlength="3" maxlength="4000" required')}${area('Estado na entrada', 'initial_state', '', 'maxlength="4000"')}${field('Autorização do tutor (registro)', 'consent_note', '', 'text', 'maxlength="500" placeholder="Ex.: termo assinado na recepção"')}${formFoot('Internar')}</form>`, true);
  bindAnimalPicker(box);
  formHandler(box, d => api('admissions', { body: { animal_id: Number(d.animal_id), bed_id: d.bed_id || null, reason: d.reason, initial_state: d.initial_state, consent_note: d.consent_note } }), async x => { closeModal(); toast('Internação registrada.'); refresh(); admissionOpen(x.id); });
}
async function admissionOpen(id) {
  const a = await api(`admissions/${id}`); const vet = can('clinical.write') && state.user.is_professional; const assist = can('clinical.assist') || vet; const open = a.status === 'admitted';
  const orders = a.entries.filter(e => e.kind === 'order'); const others = a.entries.filter(e => e.kind !== 'order');
  const orderRow = o => `<tr><td><strong>${h(o.item)}</strong><small>${h([o.dose_text, o.route, o.frequency].filter(Boolean).join(' · '))}</small>${o.instructions ? `<small>${h(o.instructions)}</small>` : ''}</td><td>${badge(o.status)}</td><td>${h(o.author_name)}<small>${h(datetime(o.recorded_at))}</small></td><td><div class="actions">${open && assist && o.status === 'active' ? button(o.order_type === 'feeding' ? 'Registrar alimentação' : 'Registrar administração', 'admission-administer', `${a.id}|${o.id}|${o.order_type === 'feeding' ? 'feeding' : 'administration'}`, 'btn btn--small btn--primary') : ''}${open && vet && o.status === 'active' ? button('Suspender', 'admission-order-op', `${o.id}|suspend|${a.id}`, 'btn btn--small btn--text') + button('Concluir', 'admission-order-op', `${o.id}|complete|${a.id}`, 'btn btn--small btn--text') : ''}</div></td></tr>`;
  const entryText = e => e.kind === 'evolution' ? h(e.text) : `${h(RESULT[e.result] || e.result)}${e.amount_text ? ' · ' + h(e.amount_text) : ''}${e.food ? ' · ' + h(e.food) : ''}${e.note ? ` — ${h(e.note)}` : ''}${e.order_id ? `<small>ordem #${Number(e.order_id)}${(() => { const o = orders.find(x => x.id === e.order_id); return o ? ' · ' + h(o.item) : ''; })()}</small>` : ''}`;
  modal(`Internação · ${a.animal_name}`, `<p>${badge(a.status)} · leito ${h(a.bed_name || '—')} · entrada ${h(datetime(a.admitted_at))} · ${h(a.professional_name)}${a.tutor_name ? ' · tutor ' + h(a.tutor_name) : ''}</p>` +
    (a.alerts?.length ? `<div class="notice notice--error">${a.alerts.map(x => h(x.text || x.title || x)).join(' · ')}</div>` : '') +
    (a.details?.reason ? `<details open><summary>Motivo e estado na entrada</summary><p>${h(a.details.reason)}</p>${a.details.initial_state ? `<p>${h(a.details.initial_state)}</p>` : ''}${a.details.consent_note ? `<p class="small muted">${h(a.details.consent_note)}</p>` : ''}</details>` : '') +
    `<h3>Ordens do veterinário</h3>` + (orders.length ? table(['Ordem', 'Situação', 'Registro', ''], orders.map(orderRow)) : '<p class="muted">Nenhuma ordem registrada.</p>') +
    `<h3>Registros</h3>` + (others.length ? table(['Quando', 'Tipo', 'Registro', 'Pessoa'], others.slice().reverse().map(e => `<tr><td>${h(datetime(e.recorded_at))}</td><td>${h(ENTRY[e.kind])}</td><td>${entryText(e)}</td><td>${h(e.author_name)}</td></tr>`)) : '<p class="muted">Nenhum registro.</p>') +
    `<p class="small muted">Sem monitoramento em tempo real. Administrações e alimentação são registradas por quem executou, sempre contra uma ordem do veterinário.</p>` +
    `<div class="actions oc-modal-actions">${open && vet ? button('+ Evolução', 'admission-entry', `${a.id}|evolution`, 'btn') + button('+ Ordem', 'admission-entry', `${a.id}|order`, 'btn') + button('Trocar leito', 'admission-bed', a.id, 'btn btn--text') + button('Encerrar', 'admission-close', a.id, 'btn btn--danger') : ''}</div>`, true);
}
function admissionEntry(id, kind, orderId = '') {
  const forms = {
    evolution: area('Evolução *', 'text', '', 'minlength="3" maxlength="6000" required rows="6"'),
    order: `<div class="form-grid">${select('Tipo', 'order_type', [['medication', 'Medicação'], ['feeding', 'Alimentação'], ['procedure', 'Procedimento / cuidado']], 'medication', true)}${field('Item', 'item', '', 'text', 'minlength="2" maxlength="200"', true)}${field('Dose / quantidade (texto do veterinário)', 'dose_text', '', 'text', 'maxlength="120"', true)}${field('Via', 'route', '', 'text', 'maxlength="60"')}${field('Frequência', 'frequency', '', 'text', 'minlength="2" maxlength="120" placeholder="Ex.: a cada 12 h"', true)}</div>${area('Instruções', 'instructions', '', 'maxlength="1000"')}<p class="small muted">A ordem é escrita pelo veterinário. O sistema não calcula dose nem horários.</p>`,
    administration: `<div class="form-grid">${select('Resultado', 'result', Object.entries(RESULT), 'done', true)}${field('Quantidade dada (como executada)', 'amount_text', '', 'text', 'maxlength="120"')}${field('Horário (se não for agora)', 'recorded_local', '', 'datetime-local', 'step="60"')}</div>${area('Observação (obrigatória se não feito ou parcial)', 'note', '', 'maxlength="1000"')}`,
    feeding: `<div class="form-grid">${select('Resultado', 'result', [['done', 'Comeu'], ['partial', 'Comeu parcialmente'], ['not_done', 'Não comeu']], 'done', true)}${field('Alimento', 'food', '', 'text', 'maxlength="200"')}${field('Quantidade', 'amount_text', '', 'text', 'maxlength="120"')}${field('Horário (se não for agora)', 'recorded_local', '', 'datetime-local', 'step="60"')}</div>${area('Observação (obrigatória se não comeu ou parcial)', 'note', '', 'maxlength="1000"')}`,
  };
  const box = modal(ENTRY[kind], `<form>${forms[kind]}${formFoot('Registrar')}</form>`, true);
  formHandler(box, d => { if (!d.recorded_local) delete d.recorded_local; return api(`admissions/${id}/entries`, { body: { ...d, kind, ...(orderId ? { order_id: Number(orderId) } : {}) } }); }, async () => { closeModal(); toast('Registro salvo.'); admissionOpen(id); });
}
async function admissionBed(id) {
  const r = await api('admissions'); const beds = r.beds.filter(b => b.availability === 'available' && Number(b.occupied) < Number(b.capacity));
  const box = modal('Trocar leito', `<form>${select('Novo leito', 'bed_id', beds.map(b => [b.id, b.name]), '', true)}${formFoot()}</form>`);
  formHandler(box, d => api(`admissions/${id}/bed`, { body: { bed_id: Number(d.bed_id) } }), async () => { closeModal(); toast('Leito atualizado.'); admissionOpen(id); });
}
function admissionClose(id) {
  const box = modal('Encerrar internação', `<form>${select('Desfecho', 'outcome', Object.entries(OUTCOME), 'discharged', true)}${area('Resumo *', 'summary', '', 'minlength="3" maxlength="4000" required')}<p class="small muted">Óbito também atualiza a situação do cadastro do animal. Ordens ativas são encerradas.</p>${formFoot('Encerrar')}</form>`);
  formHandler(box, d => api(`admissions/${id}/close`, { body: d }), done('Internação encerrada.'));
}

export function careActions(id, a2, a3) {
  return {
    'reminder-tab': () => { state.reminderStatus = id; refresh(); },
    'reminder-sent': async () => { await api(`reminders/${id}/sent`, { body: {} }); toast('Envio registrado.'); refresh(); },
    'reminder-dismiss': () => confirmAction('Dispensar lembrete', 'O lembrete sai da lista. A previsão continua na carteira do animal.', () => api(`reminders/${id}/dismiss`, { body: {} }), { label: 'Dispensar' }),
    'product-new': () => productForm(), 'product-edit': () => productForm(id), 'stock-in': () => stockIn(id), 'stock-out': () => stockOut(id), 'stock-adjust': () => stockAdjust(id),
    'stock-supplier-new': () => { const box = modal('Novo fornecedor', `<form>${field('Nome', 'name', '', 'text', 'maxlength="160"', true)}${field('Contato', 'contact', '', 'text', 'maxlength="250"')}${formFoot()}</form>`); formHandler(box, d => api('suppliers', { body: d }), done('Fornecedor salvo.')); },
    'quote-new': () => quoteForm(id), 'quote-open': () => quoteOpen(id), 'quote-edit': async () => quoteForm('', await api(`quotes/${id}`)),
    'quote-op': async () => { await api(`quotes/${id}/${a2}`, { body: {} }); toast(a2 === 'send' ? 'Orçamento enviado: a versão foi congelada.' : 'Nova revisão em rascunho.'); refresh(); a2 === 'revise' ? quoteForm('', await api(`quotes/${id}`)) : quoteOpen(id); },
    'quote-accept': () => quoteAccept(id), 'quote-charge': () => quoteCharge(id),
    'quote-close': () => confirmAction(a2 === 'reject' ? 'Registrar recusa' : 'Cancelar orçamento', 'O orçamento fica no histórico com o motivo informado.', d => api(`quotes/${id}/${a2}`, { body: { reason: d.reason } }), { reason: true, label: 'Confirmar' }),
    'price-new': () => priceForm(), 'price-remove': () => confirmAction('Remover preço da unidade', 'A unidade volta a usar o preço base.', () => api('prices', { body: { unit_id: Number(id), item_kind: a2, item_id: Number(a3), remove: true } }), { label: 'Remover' }),
    'admission-new': () => admissionForm(id), 'admission-open': () => admissionOpen(id),
    'admission-entry': () => admissionEntry(id, a2), 'admission-administer': () => admissionEntry(id, a3, a2),
    'admission-order-op': () => confirmAction(a2 === 'suspend' ? 'Suspender ordem' : 'Concluir ordem', 'A ordem deixa de aceitar novos registros. O histórico é preservado.', async d => { await api(`admission-entries/${id}/${a2}`, { body: { reason: d.reason } }); }, { reason: true, label: 'Confirmar' }),
    'admission-bed': () => admissionBed(id), 'admission-close': () => admissionClose(id),
  };
}

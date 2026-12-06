import { state, api, h, money, moneyInput, today, dateLabel, datetime, can, isManager, button, field, select, area, check, modal, closeModal, formFoot, formHandler, toast, table, panel, empty, head, metric, uuid, unitOptions } from './core.js';
import { patientPicker, bindPatientPicker } from './actions.js';

// Vortexis Dental: estoque com lotes e validade, e convênios (autorizações e faturamento).
const refresh = () => window.dispatchEvent(new Event('refresh-view'));
const qty = v => { const s = String(v ?? '0'); return (s.includes('.') ? s.replace(/\.?0+$/, '') : s).replace('.', ','); };

export async function stockPage() {
  const [r, mv] = await Promise.all([api('inventory/items', { query: { q: state.stockQuery || '' } }), api('inventory/movements')]); state.stockItems = r.items; state.stockKinds = r.kinds; state.stockNegative = r.allow_negative;
  const alerts = r.items.filter(i => i.below_min || i.expired_lots || i.expiring_lots);
  const lots = i => i.lots.filter(l => Number(l.quantity) !== 0).map(l => `${l.lot_code}${l.expires_on ? ' · ' + dateLabel(l.expires_on) : ''}: ${qty(l.quantity)}`).join('<br>') || '—';
  const flags = i => [i.below_min ? '<span class="badge badge--overdue">Abaixo do mínimo</span>' : '', i.expired_lots ? `<span class="badge badge--canceled">${i.expired_lots} lote(s) vencido(s)</span>` : '', i.expiring_lots ? `<span class="badge badge--pending">${i.expiring_lots} vencendo</span>` : ''].join(' ');
  const write = can('inventory.write');
  return head('Estoque', 'Itens, lotes e validade, consumo por procedimento e perdas. Saldo negativo é bloqueado, salvo política explícita e auditada.', `${can('inventory.manage') ? button('+ Item', 'stock-item-new', '', 'btn') : ''}${write ? button('+ Movimentação', 'stock-move', '', 'btn btn--primary') : ''}`) +
    `<div class="metrics">${metric('Itens ativos', r.items.filter(i => Number(i.active)).length)}${metric('Com alerta', alerts.length, 'Mínimo ou validade', !!alerts.length)}${metric('Saldo negativo', r.allow_negative ? 'Permitido com autorização' : 'Bloqueado', isManager() ? 'Política em Configurações' : '')}</div>` +
    `<form class="filters" id="stock-filter">${field('Buscar', 'q', state.stockQuery || '', 'search', 'maxlength="100" placeholder="Nome ou categoria"')}<button class="btn" type="submit">Pesquisar</button></form>` +
    panel(`${r.items.length} item(ns)`, r.items.length ? table(['Item', 'Saldo', 'Mínimo', 'Lotes (validade: saldo)', 'Alertas', ''], r.items.map(i => `<tr><td><strong>${h(i.name)}</strong><small>${h([i.category, i.supplier_name, i.unit_name].filter(Boolean).join(' · '))}</small></td><td>${h(qty(i.quantity))} ${h(i.unit)}</td><td>${h(qty(i.min_quantity))}</td><td class="small">${lots(i)}</td><td>${flags(i)}</td><td><div class="actions">${write ? button('Movimentar', 'stock-move', i.id, 'btn btn--small') : ''}${can('inventory.manage') ? button('Editar', 'stock-item-edit', i.id, 'btn btn--small btn--text') : ''}</div></td></tr>`)) : empty('Nenhum item.', 'Cadastre materiais e insumos com unidade, mínimo e custo.')) +
    panel('Movimentações recentes', mv.items.length ? table(['Data', 'Item', 'Tipo', 'Quantidade', 'Lote', 'Motivo', 'Pessoa'], mv.items.slice(0, 100).map(m => `<tr><td>${h(datetime(m.created_at))}</td><td>${h(m.item_name)}</td><td>${h(r.kinds[m.kind] || m.kind)}${Number(m.negative_authorized) ? '<small>saldo negativo autorizado</small>' : ''}${m.plan_item_id ? '<small>procedimento do plano</small>' : ''}</td><td>${h(qty(m.quantity))} ${h(m.unit)}</td><td>${h(m.lot_code || '—')}${m.expires_on ? `<small>${h(dateLabel(m.expires_on))}</small>` : ''}</td><td>${h(m.reason || '')}</td><td>${h(m.actor_name)}</td></tr>`)) : empty('Sem movimentações.'));
}
function itemForm(id = '') {
  const i = id ? state.stockItems.find(x => Number(x.id) === Number(id)) : null;
  const box = modal(i ? `Editar ${i.name}` : 'Novo item de estoque', `<form><div class="form-grid">${field('Nome', 'name', i?.name, 'text', 'maxlength="160"', true)}${field('Categoria', 'category', i?.category, 'text', 'maxlength="80" placeholder="Ex.: resinas, anestésicos"')}${field('Unidade de medida', 'unit', i?.unit || 'un', 'text', 'maxlength="20" placeholder="un, g, ml, tubete"', true)}${field('Estoque mínimo', 'min_quantity', i ? qty(i.min_quantity) : '0', 'text', 'inputmode="decimal"')}${field('Custo unitário (R$)', 'unit_cost', moneyInput(i?.unit_cost || '0'), 'text', 'inputmode="decimal"')}${field('Local', 'location', i?.location, 'text', 'maxlength="80"')}${select('Unidade da clínica', 'unit_id', unitOptions('Todas / única'), i?.unit_id || '')}</div>${i ? check('Ativo', 'active', !!Number(i.active)) : ''}<p class="small muted">O saldo só muda por movimentações (entrada, consumo, ajuste ou descarte), sempre registradas.</p>${formFoot()}</form>`);
  formHandler(box, (d, f) => api(i ? `inventory/items/${i.id}` : 'inventory/items', { body: { ...d, unit_id: d.unit_id || null, version: i?.version, active: i ? f.elements.active.checked : true } }), async () => { closeModal(); toast('Item salvo.'); refresh(); });
}
function moveForm(itemId = '') {
  const items = state.stockItems.filter(i => Number(i.active)); const kinds = Object.entries(state.stockKinds); const key = uuid();
  const box = modal('Movimentação de estoque', `<form><div class="form-grid">${select('Item', 'item_id', items.map(i => [i.id, `${i.name} · saldo ${qty(i.quantity)} ${i.unit}`]), itemId || items[0]?.id || '', true)}${select('Tipo', 'kind', kinds, 'in', true)}${field('Quantidade', 'quantity', '', 'text', 'inputmode="decimal" maxlength="14"', true)}<div class="full form-grid" data-in>${field('Lote', 'lot_code', '', 'text', 'maxlength="60"')}${field('Validade', 'expires_on', '', 'date')}${field('Custo unitário (R$)', 'unit_cost', '', 'text', 'inputmode="decimal" placeholder="Custo do item"')}</div><label class="field" data-lot hidden><span>Lote</span><select name="lot_id"><option value="">Automático (validade mais próxima)</option></select></label></div>${field('Motivo', 'reason', '', 'text', 'maxlength="300"')}<p class="small muted" data-help></p>${state.stockNegative && can('inventory.manage') ? check('Autorizar saldo negativo nesta saída (exceção auditada)', 'authorize_negative', false) : ''}${formFoot('Registrar')}</form>`);
  const f = box.querySelector('form');
  const sync = () => {
    const k = f.elements.kind.value; const it = items.find(i => Number(i.id) === Number(f.elements.item_id.value));
    box.querySelector('[data-in]').hidden = k !== 'in'; box.querySelector('[data-lot]').hidden = k === 'in' || !it?.lots?.length;
    f.elements.lot_id.innerHTML = '<option value="">Automático (validade mais próxima)</option>' + (it?.lots || []).filter(l => Number(l.quantity) > 0).map(l => `<option value="${l.id}">${h(l.lot_code)}${l.expires_on ? ' · ' + h(dateLabel(l.expires_on)) : ''} · ${h(qty(l.quantity))}</option>`).join('');
    box.querySelector('[data-help]').textContent = { in: 'Entrada aumenta o saldo; informe lote e validade quando houver.', consume: 'Consumo avulso. Consumos de procedimentos são registrados na execução do plano.', adjust: 'Ajuste de inventário: informe a diferença (positiva ou negativa) e o motivo.', discard: 'Descarte ou perda: motivo obrigatório.' }[k];
  };
  f.elements.kind.addEventListener('change', sync); f.elements.item_id.addEventListener('change', sync); sync();
  formHandler(box, (d, fm) => api('inventory/movements', { body: { ...d, item_id: Number(d.item_id), lot_id: d.lot_id || null, expires_on: d.expires_on || null, unit_cost: d.unit_cost || null, authorize_negative: !!fm.elements.authorize_negative?.checked, idempotency_key: key } }), async r => { closeModal(); toast(r.duplicate ? 'Movimentação já registrada.' : 'Movimentação registrada.'); refresh(); });
}

export async function insurancePage() {
  const st = state.authStatus ?? 'active'; const [ins, a] = await Promise.all([api('insurers'), api('insurance/authorizations', { query: { status: st } })]); state.insurers = ins.items; state.authData = a;
  return head('Convênios', 'Operadoras, elegibilidade, autorizações e faturamento. A integração eletrônica (TISS) não é feita pelo sistema: registre aqui os dados das guias.', `${button('+ Convênio', 'insurer-new', '', 'btn')}${button('+ Autorização', 'auth-new', '', 'btn btn--primary')}`) +
    panel('Convênios cadastrados', ins.items.length ? table(['Convênio', 'Registro ANS', 'Situação', ''], ins.items.map(i => `<tr><td>${h(i.name)}</td><td>${h(i.ans_code || '—')}</td><td>${Number(i.active) ? '<span class="badge badge--active">Ativo</span>' : '<span class="badge badge--inactive">Inativo</span>'}</td><td>${button('Editar', 'insurer-edit', i.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhum convênio.')) +
    `<form class="filters" id="auth-filter">${select('Situação', 'status', [['', 'Todas'], ...Object.entries(a.status_labels)], st)}<button class="btn" type="submit">Filtrar</button></form>` +
    panel(`${a.items.length} autorização(ões)`, a.items.length ? table(['Paciente', 'Convênio', 'Autorização / guia', 'Validade', 'Valor', 'Faturamento', ''], a.items.map(x => `<tr><td>${h(x.patient_name)}</td><td>${h(x.insurer_name)}</td><td>${h(x.authorization_number || '—')}<small>${h(x.guide_number || '')} ${h(x.description || '')}</small></td><td>${h(dateLabel(x.valid_from))} a ${h(x.valid_until ? dateLabel(x.valid_until) : '—')}<small>${h(a.status_labels[x.status])}</small></td><td>${h(money(x.amount))}${Number(x.paid_amount) ? `<small>recebido ${h(money(x.paid_amount))}</small>` : ''}</td><td>${h(a.billing_labels[x.billing_status])}${x.billing_note ? `<small>${h(x.billing_note)}</small>` : ''}</td><td>${button('Atualizar', 'auth-edit', x.id, 'btn btn--small')}</td></tr>`)) : empty('Nenhuma autorização nesta situação.'));
}
function insurerForm(id = '') {
  const i = id ? state.insurers.find(x => Number(x.id) === Number(id)) : null;
  const box = modal(i ? 'Editar convênio' : 'Novo convênio', `<form><div class="form-grid">${field('Nome', 'name', i?.name, 'text', 'maxlength="160"', true)}${field('Registro ANS (opcional)', 'ans_code', i?.ans_code, 'text', 'maxlength="20"')}</div>${i ? check('Ativo', 'active', !!Number(i.active)) : ''}${formFoot()}</form>`);
  formHandler(box, (d, f) => api(i ? `insurers/${i.id}` : 'insurers', { body: { ...d, active: i ? f.elements.active.checked : true } }), async () => { closeModal(); toast('Convênio salvo.'); window.dispatchEvent(new Event('reload-user')); });
}
function authForm() {
  const ins = (state.insurers || state.user.insurers || []).filter(i => Number(i.active));
  const box = modal('Nova autorização', `<form><div class="form-grid">${patientPicker()}${select('Convênio', 'insurer_id', [['', 'Convênio do cadastro do paciente'], ...ins.map(i => [i.id, i.name])], '')}${field('Nº da autorização', 'authorization_number', '', 'text', 'maxlength="60"')}${field('Nº da guia', 'guide_number', '', 'text', 'maxlength="60"')}${field('Valor autorizado (R$)', 'amount', '', 'text', 'inputmode="decimal"')}${field('Válida de', 'valid_from', today(), 'date', '', true)}${field('Válida até', 'valid_until', '', 'date')}</div>${field('Procedimentos autorizados', 'description', '', 'text', 'maxlength="500"', true)}${field('Elegibilidade (como foi verificada)', 'eligibility_note', '', 'text', 'maxlength="500"')}${formFoot()}</form>`, true);
  bindPatientPicker(box);
  formHandler(box, d => api('insurance/authorizations', { body: { ...d, patient_id: Number(d.patient_id), insurer_id: d.insurer_id || null, amount: d.amount || '0', valid_until: d.valid_until || null } }), async () => { closeModal(); toast('Autorização registrada.'); refresh(); });
}
function authEdit(id) {
  const a = state.authData.items.find(x => Number(x.id) === Number(id));
  const box = modal(`Autorização · ${a.patient_name}`, `<form><div class="form-grid">${select('Situação', 'status', Object.entries(state.authData.status_labels), a.status, true)}${select('Faturamento', 'billing_status', Object.entries(state.authData.billing_labels), a.billing_status, true)}${field('Valor recebido (R$)', 'paid_amount', moneyInput(a.paid_amount || '0'), 'text', 'inputmode="decimal"')}${field('Válida até', 'valid_until', a.valid_until || '', 'date')}</div>${field('Observação do faturamento (glosa, lote, protocolo)', 'billing_note', a.billing_note || '', 'text', 'maxlength="500"')}<p class="small muted">Glosa total ou parcial exige observação. Pagamento parcial ou total exige valor recebido.</p>${formFoot()}</form>`);
  formHandler(box, d => api(`insurance/authorizations/${a.id}`, { body: { ...d, valid_until: d.valid_until || null, version: Number(a.version) } }), async () => { closeModal(); toast('Autorização atualizada.'); refresh(); });
}

export function stockActions(id) {
  return {
    'stock-item-new': () => itemForm(), 'stock-item-edit': () => itemForm(id), 'stock-move': () => moveForm(id),
    'insurer-new': () => insurerForm(), 'insurer-edit': () => insurerForm(id), 'auth-new': () => authForm(), 'auth-edit': () => authEdit(id),
  };
}

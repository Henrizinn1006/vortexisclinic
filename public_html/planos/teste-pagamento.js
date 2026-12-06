// Provedor de TESTES dos planos: só existe com environment=development e plans_provider=sandbox no servidor.
// Simula a tela do gateway; a decisão volta ao servidor como notificação e o servidor consulta o estado antes de liberar.
const API = new URL('../api/clinic.php', location.href); const main = document.querySelector('main'); let csrf = '';
const brl = c => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
async function api(route, body) {
  const url = new URL(API); url.searchParams.set('r', route);
  const r = await fetch(url, { method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': csrf, ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined });
  const d = await r.json(); if (!r.ok || !d.ok) throw new Error(d.error?.message || 'Falha.'); if (d.data?.csrf) csrf = d.data.csrf; return d.data;
}
async function boot() {
  const ref = location.hash.slice(1);
  try {
    csrf = (await api('auth/session')).csrf; const p = await api(`plans/sandbox/${encodeURIComponent(ref)}`);
    const label = { pending: 'Aguardando decisão', approved: 'Aprovado', rejected: 'Recusado', refunded: 'Estornado' }[p.status];
    main.innerHTML = `<div class="pl-sandbox__banner">AMBIENTE DE TESTES — nenhum valor é cobrado. Esta tela não existe em produção.</div><section class="pl-panel"><h1 class="pl-h1">Pagamento de teste</h1><p>Valor: <strong>${brl(p.amount_cents)}</strong></p><p>Situação no provedor de testes: <strong>${label}</strong></p>
      <div class="pl-actions">${p.status === 'pending' ? '<button class="button" data-a="approve">Aprovar pagamento</button><button class="button pl-secondary" data-a="reject">Recusar</button>' : ''}${p.status === 'approved' ? '<button class="button pl-secondary" data-a="refund">Estornar</button>' : ''}<a class="button pl-secondary" href="./#conta">Voltar para minha conta</a></div></section>`;
    main.querySelectorAll('[data-a]').forEach(b => b.onclick = async () => { b.disabled = true; try { await api(`plans/sandbox/${encodeURIComponent(ref)}/${b.dataset.a}`, {}); location.href = './#conta'; } catch (e) { alert(e.message); b.disabled = false; } });
  } catch (e) { main.innerHTML = `<section class="pl-panel"><p class="pl-error">${String(e.message).replace(/</g, '&lt;')}</p><a class="button" href="./#conta">Voltar</a></section>`; }
}
boot();

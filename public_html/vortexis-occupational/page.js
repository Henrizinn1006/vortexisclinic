import { initNavigation } from '../assets/js/components/navigation.js';
document.body.classList.add('enhanced');
document.querySelectorAll('[data-year]').forEach(el => { el.textContent = new Date().getFullYear(); });
initNavigation();
// Preços vêm do painel central. Sem preço definido, a página mantém "Sob consulta".
const brl = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
fetch(new URL('../api/site.php', import.meta.url), { cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout(7000) })
  .then(r => r.ok ? r.json() : null).then(result => {
    const plans = result?.data?.plans?.occupational; if (!plans) return;
    for (const [id, cents] of Object.entries(plans)) { const el = document.querySelector(`[data-plan="${id}"]`); if (el && Number.isInteger(cents) && cents > 0) el.textContent = brl.format(cents / 100) + (id === 'annual' ? '/ano' : '/mês'); }
    const system = result.data.systems?.find(s => s.launch_url === 'occupational/');
    if (system?.status === 'maintenance') { const note = document.createElement('p'); note.className = 'notice'; note.textContent = system.maintenance_message; document.querySelector('.system-hero')?.after(note); }
  }).catch(() => {});

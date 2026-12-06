import { modal } from './core.js';

let pendingPrompt = null;
let installing = false;
let installed = false;
const displayMode = window.matchMedia?.('(display-mode: standalone)');
const isInstalled = () => installed || !!displayMode?.matches || navigator.standalone === true;
const isIOS = () => /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

export function installButton() {
  return `<button class="pwa-install" type="button" data-pwa-install ${isInstalled() ? 'hidden' : ''}><img src="${new URL('../icons/clinic-192.png', import.meta.url).href}" width="32" height="32" alt=""><span>Instalar aplicativo</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M5 16v5h14v-5"/></svg></button>`;
}
function updateButtons() {
  document.querySelectorAll('[data-pwa-install]').forEach(button => { button.hidden = isInstalled(); button.disabled = installing; });
}
function showInstructions() {
  const ios = isIOS();
  const steps = ios
    ? '<li>Toque em <strong>Compartilhar</strong> no navegador (quadrado com uma seta para cima).</li><li>Escolha <strong>Adicionar à Tela de Início</strong>.</li><li>Se aparecer, mantenha <strong>Abrir como App</strong> ativado e toque em <strong>Adicionar</strong>.</li>'
    : /Android/i.test(navigator.userAgent)
      ? '<li>Abra o menu <strong>⋮</strong> do Chrome.</li><li>Toque em <strong>Instalar aplicativo</strong> ou <strong>Adicionar à tela inicial</strong>.</li><li>Confirme a instalação. A logo da Vortexis aparecerá com o nome Vortexis Occupational.</li>'
      : '<li>No Chrome ou Edge, procure o ícone de instalação na barra de endereço ou a opção <strong>Instalar aplicativo</strong> no menu.</li><li>No Safari do Mac, use <strong>Arquivo → Adicionar ao Dock</strong>.</li>';
  const box = modal('Instalar Vortexis Occupational', `<div class="pwa-guide"><img src="${new URL('../icons/clinic-192.png', import.meta.url).href}" width="72" height="72" alt="Logo Vortexis Clinic"><p>Tenha o Vortexis Occupational na tela inicial e abra sua clínica com um toque. Ele é instalado separadamente dos outros sistemas Vortexis.</p><ol>${steps}</ol>${ios ? '<p class="muted">Se a opção não aparecer, abra este endereço no Safari e repita os passos.</p>' : ''}<p class="muted">O aplicativo usa seu mesmo login. É preciso estar conectado à internet para consultar e salvar dados.</p><button class="btn btn--primary" type="button" data-pwa-close>Entendi</button></div>`);
  box.querySelector('[data-pwa-close]').onclick = () => box.close();
}
export async function requestInstall() {
  if (isInstalled() || installing) return;
  if (!pendingPrompt) { showInstructions(); return; }
  const prompt = pendingPrompt; pendingPrompt = null; installing = true; updateButtons();
  try {
    await prompt.prompt();
    await prompt.userChoice;
  } catch { showInstructions(); }
  finally { installing = false; updateButtons(); }
}
window.addEventListener('beforeinstallprompt', event => { event.preventDefault(); pendingPrompt = event; updateButtons(); });
window.addEventListener('appinstalled', () => { installed = true; pendingPrompt = null; updateButtons(); });
displayMode?.addEventListener?.('change', updateButtons);
document.addEventListener('click', event => {
  if (event.target.closest('[data-pwa-install]')) { event.preventDefault(); void requestInstall(); }
});
function connectionState() {
  const notice = document.querySelector('#pwa-connectivity');
  if (notice) notice.hidden = navigator.onLine !== false;
}
window.addEventListener('online', connectionState);
window.addEventListener('offline', connectionState);
connectionState();
if ('serviceWorker' in navigator && window.isSecureContext) {
  navigator.serviceWorker.register(new URL('../sw.js', import.meta.url), { scope: new URL('../', import.meta.url).pathname, updateViaCache: 'none' }).catch(() => { /* Instalação manual continua disponível no navegador. */ });
}

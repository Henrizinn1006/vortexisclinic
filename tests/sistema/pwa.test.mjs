import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';
import { JSDOM } from '../../.tools/ui-tests/node_modules/jsdom/lib/api.js';

const root = new URL('../../public_html/sistema/', import.meta.url);
test('manifest e ícones Android/iPhone têm escopo, identidade e dimensões válidas', async () => {
  const manifest = JSON.parse(await readFile(new URL('manifest.webmanifest', root)));
  assert.equal(manifest.name, 'Vortexis Therapy'); assert.equal(manifest.id, './');
  assert.equal(manifest.scope, './'); assert.equal(manifest.display, 'standalone');
  assert.equal(new URL(manifest.start_url, 'https://fixture.test/sistema/').pathname, '/sistema/');
  for (const [file, size] of [['icons/clinic-192.png',192], ['icons/clinic-512.png',512], ['icons/apple-touch-icon.png',180]]) {
    const png = await readFile(new URL(file, root));
    assert.equal(png.readUInt32BE(16), size); assert.equal(png.readUInt32BE(20), size);
  }
  const html = await readFile(new URL('index.html', root), 'utf8');
  assert.match(html, /rel="manifest"/); assert.match(html, /apple-touch-icon/);
  assert.match(html, /viewport-fit=cover/);
});

async function worker() {
  const handlers = {}, cached = [], deleted = [], network = [];
  let offline = false;
  const cache = { addAll: async urls => cached.push(...urls), match: async url => String(url).endsWith('offline.html') ? { offline: true } : undefined };
  const context = vm.createContext({ URL, self: { location: { href: 'https://fixture.test/sistema/sw.js' }, addEventListener: (name, action) => handlers[name] = action, skipWaiting: async () => {}, clients: { claim: async () => {} } },
    caches: { open: async () => cache, keys: async () => ['unrelated-app','vortexis-clinic-offline-old','vortexis-clinic-offline-v1'], delete: async key => deleted.push(key) },
    fetch: async request => { network.push(request.url || request); if (offline) throw new Error('offline'); return { network: true }; } });
  vm.runInContext(await readFile(new URL('sw.js', root), 'utf8'), context);
  return { handlers, cached, deleted, network, disconnect: () => offline = true,
    request: (url, method='GET', mode='cors') => { let response; handlers.fetch({ request: { url, method, mode }, respondWith: p => response = p }); return response; } };
}
test('cache de instalação contém apenas página de desconexão e identidade pública', async () => {
  const w = await worker(); let work;
  w.handlers.install({waitUntil:p=>work=p}); await work;
  assert.equal(w.cached.length,5);
  assert(w.cached.every(url => /\/(offline\.html|assets\/offline\.css|icons\/[a-z0-9-]+\.png)$/.test(url)));
  w.handlers.activate({waitUntil:p=>work=p}); await work;
  assert.deepEqual(w.deleted,['vortexis-clinic-offline-old']);
});
test('API, documentos, exports e POST nunca são interceptados ou guardados', async () => {
  const w = await worker();
  for (const path of ['/api/clinic.php?r=auth/session','/api/clinic.php?r=records/1','/api/clinic.php?r=documents/1/download','/api/clinic.php?r=reports/export','/sistema/assets/app.js']) {
    assert.equal(w.request('https://fixture.test'+path), undefined);
  }
  assert.equal(w.request('https://fixture.test/sistema/', 'POST','navigate'), undefined);
  assert.equal(w.request('https://other.test/sistema/','GET','navigate'), undefined);
  assert.equal(w.cached.length,0);
});
test('sem internet a navegação recebe somente a página pública de reconexão', async () => {
  const w = await worker();
  assert.deepEqual(await w.request('https://fixture.test/sistema/?origem=pwa','GET','navigate'), {network:true});
  w.disconnect();
  assert.deepEqual(await w.request('https://fixture.test/sistema/','GET','navigate'), {offline:true});
  assert.equal(w.cached.length,0);
});

const dom = new JSDOM('<div id="app"></div><div id="pwa-connectivity" hidden></div><dialog id="modal"></dialog><div id="toast"></div>',{url:'https://fixture.test/sistema/'});
for (const key of ['window','document','location','Event','FormData','HTMLElement']) globalThis[key]=dom.window[key];
Object.defineProperty(globalThis,'navigator',{configurable:true,value:dom.window.navigator});
let standalone = false;
window.matchMedia=()=>({get matches(){return standalone;},addEventListener:()=>{}});
dom.window.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
dom.window.HTMLDialogElement.prototype.close=function(){this.open=false;};
const pwa = await import('../../public_html/sistema/assets/pwa.js');
test('iPhone recebe os passos de instalação pelo menu Compartilhar', async () => {
  Object.defineProperty(navigator,'userAgent',{configurable:true,value:'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit Safari'});
  await pwa.requestInstall();
  assert.match(document.querySelector('#modal').textContent,/Compartilhar/);
  assert.match(document.querySelector('#modal').textContent,/Adicionar à Tela de Início/);
  assert.match(document.querySelector('#modal').textContent,/internet/);
  document.querySelector('[data-pwa-close]').click(); assert.equal(document.querySelector('#modal').open,false);
});
test('Android recebe instruções quando o prompt nativo não está disponível', async () => {
  Object.defineProperty(navigator,'userAgent',{configurable:true,value:'Mozilla Android Chrome'});
  await pwa.requestInstall(); assert.match(document.querySelector('#modal').textContent,/menu ⋮ do Chrome/);
});
test('prompt nativo é acionado pelo clique e consumido só uma vez', async () => {
  document.querySelector('#app').innerHTML=pwa.installButton();
  let prompted=0;
  const event=new Event('beforeinstallprompt',{cancelable:true});
  event.prompt=async()=>{prompted++;}; event.userChoice=Promise.resolve({outcome:'dismissed'});
  window.dispatchEvent(event); assert.equal(event.defaultPrevented,true);
  await pwa.requestInstall(); await pwa.requestInstall();
  assert.equal(prompted,1); assert.equal(document.querySelector('[data-pwa-install]').disabled,false);
});
test('modo instalado oculta a instalação e offline informa que é preciso reconectar', () => {
  standalone=true; assert.match(pwa.installButton(),/hidden/); standalone=false;
  Object.defineProperty(navigator,'onLine',{configurable:true,value:false});
  window.dispatchEvent(new Event('offline')); assert.equal(document.querySelector('#pwa-connectivity').hidden,false);
  Object.defineProperty(navigator,'onLine',{configurable:true,value:true});
  window.dispatchEvent(new Event('online')); assert.equal(document.querySelector('#pwa-connectivity').hidden,true);
  window.dispatchEvent(new Event('appinstalled')); assert.equal(document.querySelector('[data-pwa-install]').hidden,true);
});
test.after(()=>dom.window.close());

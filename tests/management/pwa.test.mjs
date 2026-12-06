// PWA do Vortexis Management: manifest próprio, ícone oficial, service worker isolado do Therapy.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const root = new URL('../../public_html/management/', import.meta.url);
const therapy = new URL('../../public_html/sistema/', import.meta.url);
test('manifest próprio, nome distinto, escopo exclusivo e ícones oficiais', async () => {
  const m = JSON.parse(await readFile(new URL('manifest.webmanifest', root)));
  const t = JSON.parse(await readFile(new URL('manifest.webmanifest', therapy)));
  assert.equal(m.name, 'Vortexis Management'); assert.equal(m.short_name, 'Vortexis Management'); assert.notEqual(m.name, t.name);
  assert.equal(m.display, 'standalone'); assert.equal(m.scope, './'); assert.equal(m.id, './');
  assert.equal(new URL(m.start_url, 'https://fixture.test/management/').pathname, '/management/');
  for (const [file, size] of [['icons/clinic-192.png', 192], ['icons/clinic-512.png', 512], ['icons/apple-touch-icon.png', 180]]) {
    const png = await readFile(new URL(file, root)); const official = await readFile(new URL(file, therapy));
    assert.equal(png.readUInt32BE(16), size); assert(png.equals(official), 'ícone deve ser o oficial');
  }
  const html = await readFile(new URL('index.html', root), 'utf8');
  assert.match(html, /rel="manifest" href="manifest.webmanifest"/); assert.match(html, /apple-mobile-web-app-title" content="Vortexis Management"/);
  assert.doesNotMatch(html, /<script(?![^>]*src=)/, 'sem scripts inline (CSP)');
});
async function worker() {
  const handlers = {}, cached = [], deleted = [];
  let offline = false;
  const cache = { addAll: async urls => cached.push(...urls), match: async url => String(url).endsWith('offline.html') ? { offline: true } : undefined };
  const ctx = vm.createContext({ URL, self: { location: { href: 'https://fixture.test/management/sw.js' }, addEventListener: (n, a) => handlers[n] = a, skipWaiting: async () => {}, clients: { claim: async () => {} } },
    caches: { open: async () => cache, keys: async () => ['vortexis-clinic-offline-v1', 'vortexis-management-offline-v0', 'vortexis-management-offline-v1'], delete: async k => deleted.push(k) },
    fetch: async () => { if (offline) throw new Error('offline'); return { network: true }; } });
  vm.runInContext(await readFile(new URL('sw.js', root), 'utf8'), ctx);
  return { handlers, cached, deleted, disconnect: () => offline = true, request: (url, method = 'GET', mode = 'cors') => { let r; handlers.fetch({ request: { url, method, mode }, respondWith: p => r = p }); return r; } };
}
test('cache versionado por produto: não remove o cache do Therapy', async () => {
  const w = await worker(); let work;
  w.handlers.install({ waitUntil: p => work = p }); await work;
  assert(w.cached.every(u => /\/management\/(offline\.html|assets\/offline\.css|icons\/[a-z0-9-]+\.png)$/.test(u)));
  w.handlers.activate({ waitUntil: p => work = p }); await work;
  assert.deepEqual(w.deleted, ['vortexis-management-offline-v0']);
});
test('API, anexos, PDFs e páginas de outros sistemas nunca são interceptados', async () => {
  const w = await worker();
  for (const p of ['/api/management.php?r=attachments/1/file', '/api/management.php?r=documents/1/pdf', '/api/management.php?r=me', '/management/assets/app.js']) assert.equal(w.request('https://fixture.test' + p), undefined);
  assert.equal(w.request('https://fixture.test/sistema/', 'GET', 'navigate'), undefined);
  assert.equal(w.request('https://fixture.test/management/', 'POST', 'navigate'), undefined);
  w.disconnect(); assert.deepEqual(await w.request('https://fixture.test/management/', 'GET', 'navigate'), { offline: true });
});
test('menu do Management conforme o escopo e sem módulos clínicos', async () => {
  const core = await readFile(new URL('assets/core.js', root), 'utf8');
  const nav = core.match(/export const NAV = (\[.*\]);/)[1];
  for (const label of ['Painel', 'Unidades', 'Equipe', 'Pacientes', 'Agenda', 'Recepção', 'Salas e Recursos', 'Financeiro', 'Repasses', 'Estoque', 'Relatórios', 'Configurações']) assert(nav.includes(`'${label}'`), label);
  assert.doesNotMatch(nav, /prontu|clinical|anamnes|evolu/i);
});
test('sem armazenamento local, gravação ou rotas clínicas no front-end', async () => {
  for (const f of ['assets/app.js', 'assets/core.js', 'assets/views.js', 'assets/actions.js']) {
    const js = await readFile(new URL(f, root), 'utf8');
    assert.doesNotMatch(js, /localStorage|sessionStorage|indexedDB|getUserMedia|MediaRecorder/, f);
    assert.doesNotMatch(js, /api\('(records|anamnesis|sessions|evolution|attachments|documents)/, f);
  }
  const app = await readFile(new URL('assets/app.js', root), 'utf8');
  assert.match(app, /history\.replaceState/, 'o token do convite sai da URL');
});

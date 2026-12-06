// PWA do Vortexis Vet: manifest próprio, ícone oficial, service worker isolado do Therapy.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const root = new URL('../../public_html/vet/', import.meta.url);
const therapy = new URL('../../public_html/sistema/', import.meta.url);
test('manifest próprio, nome distinto, escopo exclusivo e ícones oficiais', async () => {
  const m = JSON.parse(await readFile(new URL('manifest.webmanifest', root)));
  const t = JSON.parse(await readFile(new URL('manifest.webmanifest', therapy)));
  assert.equal(m.name, 'Vortexis Vet'); assert.equal(m.short_name, 'Vortexis Vet'); assert.notEqual(m.name, t.name);
  assert.equal(m.display, 'standalone'); assert.equal(m.scope, './'); assert.equal(m.id, './');
  assert.equal(new URL(m.start_url, 'https://fixture.test/vet/').pathname, '/vet/');
  for (const [file, size] of [['icons/clinic-192.png', 192], ['icons/clinic-512.png', 512], ['icons/apple-touch-icon.png', 180]]) {
    const png = await readFile(new URL(file, root)); const official = await readFile(new URL(file, therapy));
    assert.equal(png.readUInt32BE(16), size); assert(png.equals(official), 'ícone deve ser o oficial');
  }
  const html = await readFile(new URL('index.html', root), 'utf8');
  assert.match(html, /rel="manifest" href="manifest.webmanifest"/); assert.match(html, /apple-mobile-web-app-title" content="Vortexis Vet"/);
  assert.doesNotMatch(html, /<script(?![^>]*src=)/, 'sem scripts inline (CSP)');
});
async function worker() {
  const handlers = {}, cached = [], deleted = [];
  let offline = false;
  const cache = { addAll: async urls => cached.push(...urls), match: async url => String(url).endsWith('offline.html') ? { offline: true } : undefined };
  const ctx = vm.createContext({ URL, self: { location: { href: 'https://fixture.test/vet/sw.js' }, addEventListener: (n, a) => handlers[n] = a, skipWaiting: async () => {}, clients: { claim: async () => {} } },
    caches: { open: async () => cache, keys: async () => ['vortexis-clinic-offline-v1', 'vortexis-vet-offline-v0', 'vortexis-vet-offline-v1'], delete: async k => deleted.push(k) },
    fetch: async () => { if (offline) throw new Error('offline'); return { network: true }; } });
  vm.runInContext(await readFile(new URL('sw.js', root), 'utf8'), ctx);
  return { handlers, cached, deleted, disconnect: () => offline = true, request: (url, method = 'GET', mode = 'cors') => { let r; handlers.fetch({ request: { url, method, mode }, respondWith: p => r = p }); return r; } };
}
test('cache versionado por produto: não remove o cache do Therapy', async () => {
  const w = await worker(); let work;
  w.handlers.install({ waitUntil: p => work = p }); await work;
  assert(w.cached.every(u => /\/vet\/(offline\.html|assets\/offline\.css|icons\/[a-z0-9-]+\.png)$/.test(u)));
  w.handlers.activate({ waitUntil: p => work = p }); await work;
  assert.deepEqual(w.deleted, ['vortexis-vet-offline-v0']);
});
test('API, anexos, PDFs e páginas de outros sistemas nunca são interceptados', async () => {
  const w = await worker();
  for (const p of ['/api/vet.php?r=attachments/1/file', '/api/vet.php?r=documents/1/pdf', '/api/vet.php?r=me', '/vet/assets/app.js']) assert.equal(w.request('https://fixture.test' + p), undefined);
  assert.equal(w.request('https://fixture.test/sistema/', 'GET', 'navigate'), undefined);
  assert.equal(w.request('https://fixture.test/vet/', 'POST', 'navigate'), undefined);
  w.disconnect(); assert.deepEqual(await w.request('https://fixture.test/vet/', 'GET', 'navigate'), { offline: true });
});
test('portal do tutor: página própria, sem script inline e sem dados no navegador', async () => {
  const html = await readFile(new URL('portal/index.html', root), 'utf8'); const js = await readFile(new URL('portal/portal.js', root), 'utf8');
  assert.doesNotMatch(html, /<script(?![^>]*src=)/); assert.match(html, /noindex/);
  assert.doesNotMatch(js, /localStorage|sessionStorage|indexedDB|caches\./);
  assert.match(js, /history\.replaceState/, 'o token do convite sai da URL');
});
test('sem gravação, análise por IA ou armazenamento local de dados clínicos no front-end', async () => {
  for (const f of ['assets/actions.js', 'assets/clinic.js', 'assets/vet.js', 'assets/views.js', 'assets/resources.js', 'assets/animals.js', 'assets/care.js', 'portal/portal.js']) {
    const js = await readFile(new URL(f, root), 'utf8');
    assert.doesNotMatch(js, /getUserMedia|MediaRecorder|SpeechRecognition|webkitSpeechRecognition|FaceDetector|localStorage|sessionStorage|indexedDB/, f);
  }
});

test('Vet: menu exigido, segundo fator opcional e sem prescrição eletrônica, cálculo de dose, calendário automático ou diagnóstico', async () => {
  const core = await readFile(new URL('assets/core.js', root), 'utf8'); const med = await readFile(new URL('assets/vet.js', root), 'utf8'); const app = await readFile(new URL('assets/app.js', root), 'utf8');
  const care = await readFile(new URL('assets/care.js', root), 'utf8'); const animals = await readFile(new URL('assets/animals.js', root), 'utf8');
  for (const label of ['Painel', 'Tutores', 'Animais', 'Agenda', 'Atendimentos', 'Vacinas', 'Exames', 'Documentos', 'Estoque', 'Financeiro', 'Relatórios', 'Configurações']) assert.match(core, new RegExp(`'${label}'`), label);
  assert.match(core, /api\/vet\.php/); assert.match(app, /mfaScreen/); assert.match(core, /mfa_required/);
  assert.match(med, /no_controlled/); assert.match(med, /confirm: true/);
  for (const js of [med, care, animals]) assert.doesNotMatch(js, /openai|anthropic|\/v1\/chat|suggestCode|autoDiagnos|doseCalc|mg\/kg|calcularDose/i);
  assert.match(care, /idempotency_key/, 'movimentações de estoque com chave de idempotência');
  assert.doesNotMatch(core, /convenio/, 'sem convênio no Vet');
});

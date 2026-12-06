import { readFile, readdir, stat } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
const root = fileURLToPath(new URL('../', import.meta.url));
const web = path.join(root, 'public_html');
const html = await readFile(path.join(web, 'index.html'), 'utf8');
const ids = [...html.matchAll(/\bid="([^"]+)"/g)].map(match => match[1]);
assert.equal(ids.length, new Set(ids).size, 'IDs duplicados');
assert.equal((html.match(/<h1\b/g) || []).length, 1, 'Um único H1');
assert.match(html, /<html lang="pt-BR">/);
for (const [, target] of html.matchAll(/(?:src|href|action)="([^"]+)"/g)) {
  if (target.startsWith('#')) assert(ids.includes(target.slice(1)), `Âncora inexistente: ${target}`);
  else if (!/^(?:https?:|mailto:|tel:)/.test(target)) {
    const pathname = target.split(/[?#]/, 1)[0];
    const resolved = path.join(web, pathname);
    const entry = await stat(resolved);
    assert(entry.isFile() || (entry.isDirectory() && (await stat(path.join(resolved, 'index.html'))).isFile()), `Página ausente: ${target}`);
  }
}
for (const [, target] of html.matchAll(/aria-(?:describedby|controls|labelledby)="([^"]+)"/g)) {
  for (const id of target.split(' ')) assert(ids.includes(id), `Referência ARIA inexistente: ${id}`);
}
for (const [, attrs] of html.matchAll(/<img\s+([^>]+)>/g)) {
  assert.match(attrs, /\balt="/); assert.match(attrs, /\bwidth="/); assert.match(attrs, /\bheight="/);
}
for (const file of await readdir(path.join(web, 'assets/css'))) {
  const css = await readFile(path.join(web, 'assets/css', file), 'utf8');
  for (const [, url] of css.matchAll(/url\(['"]?([^)'" ]+)['"]?\)/g)) {
    assert((await stat(path.resolve(web, 'assets/css', url))).isFile(), `Asset CSS ausente: ${url}`);
  }
}
assert(!/checkout|carrinho|mercadopago|data-product|products\.js/i.test(html), 'Elemento fora do escopo');
const original = path.resolve(root, '../Vortexisclinic/Sitevortexisclinic/assets/images');
try {
  await stat(original);
  for (const name of ['favicon.png','icone-192.png','marca-completa.png','marca-texto.png','marca-texto-branco.png','simbolo.png']) {
    const digest = data => createHash('sha256').update(data).digest('hex');
    assert.equal(digest(await readFile(path.join(web, 'assets/images', name))), digest(await readFile(path.join(original, name))), `Imagem alterada: ${name}`);
  }
  console.log('Logos e ícones idênticos aos originais (SHA-256).');
} catch (error) { if (error.code !== 'ENOENT') throw error; }
console.log('Estrutura, assets, âncoras, referências ARIA e escopo: OK.');

import assert from 'node:assert/strict';
import { readFile,stat } from 'node:fs/promises';
import path from 'node:path';
import { JSDOM } from '../.tools/ui-tests/node_modules/jsdom/lib/api.js';
const root=path.resolve('public_html');
for (const name of ['index.html','politica-de-privacidade/index.html','termos-de-uso/index.html','sistema-para-terapeutas/index.html']) {
  const file=path.join(root,name), html=await readFile(file,'utf8'), dom=new JSDOM(html,{url:'https://vortexisclinic.com.br/'+name});
  const doc=dom.window.document, ids=[...doc.querySelectorAll('[id]')].map(e=>e.id);
  assert.equal(new Set(ids).size,ids.length,`${name}: IDs duplicados`);
  assert.equal(doc.querySelectorAll('h1').length,1,`${name}: H1`);
  for(const element of doc.querySelectorAll('[href],[src],[action]')) {
    for (const attr of ['href','src','action']) {
      const value=element.getAttribute(attr);if(!value||/^(https?:|mailto:|tel:)/.test(value))continue;
      if(value.startsWith('#')) { assert(doc.getElementById(value.slice(1)),`${name}: âncora ${value}`);continue; }
      let target=path.resolve(path.dirname(file),value.split(/[?#]/)[0]);
      if(value.split(/[?#]/)[0].endsWith('/')) target=path.join(target,'index.html');
      assert((await stat(target)).isFile(),`${name}: recurso ${value}`);
    }
  }
  for(const el of doc.querySelectorAll('[aria-controls],[aria-describedby],[aria-labelledby]'))for(const attr of ['aria-controls','aria-describedby','aria-labelledby'])for(const id of (el.getAttribute(attr)||'').split(' ').filter(Boolean))assert(doc.getElementById(id),`${name}: referência ${id}`);
  for(const img of doc.images)assert(img.hasAttribute('alt')&&img.width&&img.height,`${name}: imagem acessível`);
  for(const a of doc.querySelectorAll('a[href*="wa.me"]')) {
    const u=new URL(a.href);assert.equal(u.pathname,'/5511972291006');assert(u.searchParams.get('text'));
  }
  assert(doc.querySelector('.whatsapp-float'),`${name}: WhatsApp flutuante`);
  assert(!/Texto institucional provisório|Deixe este campo vazio|Ative o JavaScript|Em breve/.test(doc.body.textContent),`${name}: texto provisório`);
  if(name==='index.html') {
    assert(doc.querySelector('form [name=website]').closest('[hidden]'),'Anti-spam oculto');
    assert.equal(doc.querySelectorAll('.faq-list details').length,6);
    assert.equal(doc.querySelectorAll('.profession-card').length,5);
    assert.match(doc.body.textContent,/7 dias/);
    assert.equal(doc.querySelectorAll('a[href="mailto:vortexistec@gmail.com"]').length,2);
    assert.equal(doc.querySelectorAll('.feature-card').length,6);
  }
  console.log(`${name}: links, acessibilidade estrutural e contato OK`);
}
console.log('Landing e páginas públicas conferidas.');

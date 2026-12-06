import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { JSDOM } from '../.tools/ui-tests/node_modules/jsdom/lib/api.js';
import { initContactForm } from '../public_html/assets/js/components/contact.js';
const html = await readFile(new URL('../public_html/index.html', import.meta.url),'utf8');
const settle = () => new Promise(resolve => setTimeout(resolve, 10));
function setup(available, postResult={ok:true,status:200}) {
  const dom = new JSDOM(html,{url:'https://fixture.example.test/'});
  for (const key of ['document','FormData']) globalThis[key]=dom.window[key];
  const calls=[];
  globalThis.fetch=async(url,options={})=>{
    calls.push(options);
    return new Response(JSON.stringify(options.method==='POST'?postResult:{available,csrf:'synthetic'}),{status:options.method==='POST'?postResult.status:200,headers:{'content-type':'application/json'}});
  };
  initContactForm();
  const form=dom.window.document.querySelector('form');
  const fill=()=>{form.elements.name.value='Pessoa fictícia';form.elements.phone.value='11999999999';form.elements.profession.value='Terapeuta';form.elements.message.value='Quero conhecer o sistema.';};
  const submit=()=>form.dispatchEvent(new dom.window.Event('submit',{bubbles:true,cancelable:true}));
  return {dom,form,fill,submit,calls,status:document.querySelector('#form-status')};
}
test('formulário comercial valida antes de enviar',async()=>{
  const t=setup(true); await settle();t.submit();await settle();
  assert.equal(t.calls.filter(c=>c.method==='POST').length,0);
  assert.equal(t.form.querySelectorAll('[aria-invalid=true]').length,4);
});
test('sem SMTP, prepara WhatsApp e não confirma envio',async()=>{
  const t=setup(false);await settle();t.fill();t.submit();await settle();
  const a=document.querySelector('.contact-fallback'),url=new URL(a.href);
  assert.equal(a.hidden,false);assert.equal(url.hostname,'wa.me');assert.equal(url.pathname,'/5511972291006');
  assert.match(url.searchParams.get('text'),/Pessoa fictícia/);assert.match(url.searchParams.get('text'),/Terapeuta/);
  assert.doesNotMatch(t.status.textContent,/Recebemos/);assert.equal(t.calls.filter(c=>c.method==='POST').length,0);
  t.form.elements.name.dispatchEvent(new t.dom.window.Event('input'));
  assert.equal(a.hidden,true);
});
test('sucesso somente depois da confirmação do servidor',async()=>{
  const t=setup(true);await settle();t.fill();t.submit();await settle();
  assert.equal(t.status.dataset.state,'success');assert.match(t.status.textContent,/Recebemos sua mensagem!/);
  const posted=JSON.parse(t.calls.find(c=>c.method==='POST').body);assert.equal(posted.csrf,'synthetic');assert.equal(posted.profession,'Terapeuta');assert.equal(t.form.elements.name.value,'');
});
test('falha preserva mensagem e não simula sucesso',async()=>{
  const t=setup(true,{ok:false,status:503,message:'Não foi possível confirmar o envio.'});await settle();t.fill();t.submit();await settle();
  assert.equal(t.status.dataset.state,'error');assert.equal(t.form.elements.message.value,'Quero conhecer o sistema.');assert.equal(t.form.querySelector('[data-submit]').disabled,false);
});

import { renderCatalog } from '../../codigos/catalogo.js';
const endpoint = new URL('../../api/site.php', import.meta.url);
function setText(selector, value) { const element=document.querySelector(selector);if(element && typeof value==='string'){element.textContent=value;element.classList.add('managed-text');} }
function hero(selector, content) { const element=document.querySelector(selector);if(!element)return;const highlight=document.createElement('span');highlight.textContent=content.hero_accent;const br=document.createElement('br');element.replaceChildren(document.createTextNode(content.hero_title),br,highlight);element.classList.add('managed-text'); }
export async function loadManagedSite(page, applyContact) {
  const preview=new URLSearchParams(location.search).get('preview')==='1';const url=new URL(endpoint);if(preview)url.searchParams.set('preview',page);
  try {
    const response=await fetch(url,{cache:'no-store',credentials:preview?'same-origin':'omit',signal:AbortSignal.timeout(7000)});
    if(!response.ok)throw new Error('unavailable');const result=await response.json();if(!result.ok)throw new Error('unavailable');
    const data=result.data;const content=data.pages[page];
    if(content){
      document.title=content.page_title;
      for(const selector of ['meta[name="description"]','meta[property="og:description"]'])document.querySelector(selector)?.setAttribute('content',content.meta_description);
      document.querySelector('meta[property="og:title"]')?.setAttribute('content',content.page_title);
      if(page==='home'){
        hero('#hero-title',content);setText('.hero__description',content.hero_description);setText('#about-title',content.about_title);setText('.about__intro > p',content.about_description);setText('#contact-title',content.contact_title);setText('[data-contact-description]',content.contact_description);
        if(applyContact)applyContact({contact:{email:content.email,whatsapp:content.whatsapp,whatsappLabel:'Falar pelo WhatsApp'},social:[['Instagram',content.instagram],['LinkedIn',content.linkedin]].filter(([,url])=>url).map(([label,url])=>({label,url}))});
      } else {hero('.system-hero h1',content);setText('.system-lead',content.hero_description);setText('.system-cta h2',content.cta_title);}
    }
    const catalog=document.querySelector('[data-system-catalog]');
    if (catalog && Array.isArray(data.systems)) renderCatalog(catalog, data.systems);
    if(preview){const notice=document.createElement('div');notice.className='managed-preview';notice.textContent='PRÉVIA DO RASCUNHO · Este conteúdo ainda não foi publicado.';document.body.prepend(notice);}
  } catch {if(preview){const notice=document.createElement('p');notice.className='managed-preview';notice.textContent='Não foi possível carregar o rascunho. Entre na administração e abra a prévia novamente.';document.body.prepend(notice);}}
}

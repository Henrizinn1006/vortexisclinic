const specialties = {
  medical: ['Medicina', 'blue', 'M12 4v16M4 12h16'],
  clinic: ['Psicologia e terapias', 'violet', 'M5 4h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-8l-6 4v-4H4a2 2 0 0 1-2-2V7a3 3 0 0 1 3-3Zm2 5h9m-9 4h6'],
  aesthetics: ['Estética', 'sand', 'm12 3 2.6 6.4L21 12l-6.4 2.6L12 21l-2.6-6.4L3 12l6.4-2.6Z'],
  physio: ['Fisioterapia', 'blue', 'M2 13h5l3-8 4 14 3-8 2 2h3'],
  nutrition: ['Nutrição', 'green', 'M20 3C10 3 4 7 4 13a6 6 0 0 0 6 6c7 0 10-7 10-16ZM3 21l12-12'],
  dental: ['Odontologia', 'blue', 'M12 5c-4-3-9-2-9 3 0 4 2 5 3 10 .6 4 2.5 4 3.2.6.8-4 1.8-5.6 2.8-5.6s2 1.6 2.8 5.6C15.5 22 17.4 22 18 18c1-5 3-6 3-10 0-5-5-6-9-3Z'],
  speech: ['Fonoaudiologia', 'violet', 'M3 10v4m4-7v10m5-14v18m5-14v10m4-7v4'],
  occupational: ['Terapia ocupacional', 'green', 'M3 20h18M5 19v-5h4v5m1-1V9h4v10m1-1V4h4v15'],
  management: ['Gestão de clínicas', 'sand', 'M3 21h18M5 21V7l7-4 7 4v14M9 9h1m4 0h1m-6 4h1m4 0h1m-4 8v-4h2v4']
};
const generic = ['Sistema clínico', 'green', 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z'];
const svgNS = 'http://www.w3.org/2000/svg';
const groups = [
  ['Psicologia e reabilitação', ['clinic', 'therapy', 'physio', 'speech', 'occupational']],
  ['Nutrição e estética', ['nutrition', 'aesthetics']],
  ['Medicina e odontologia', ['medical', 'dental']],
  ['Gestão administrativa', ['management']],
  ['Outras áreas', []]
];
const siteRoot = new URL('../', import.meta.url);

function identity(slug) {
  const key = slug === 'therapy' ? 'clinic' : slug;
  const [specialty, tone, outline] = Object.hasOwn(specialties, key) ? specialties[key] : generic;
  const identity = document.createElement('div');
  identity.className = 'system-identity';
  const tile = document.createElement('span');
  tile.className = 'system-icon';
  const icon = document.createElementNS(svgNS, 'svg');
  icon.setAttribute('viewBox', '0 0 24 24');
  icon.setAttribute('fill', 'none');
  icon.setAttribute('stroke', 'currentColor');
  icon.setAttribute('stroke-width', '1.6');
  icon.setAttribute('stroke-linecap', 'round');
  icon.setAttribute('stroke-linejoin', 'round');
  icon.setAttribute('aria-hidden', 'true');
  const path = document.createElementNS(svgNS, 'path');
  path.setAttribute('d', outline);
  icon.append(path);
  tile.append(icon);
  identity.append(tile, specialty);
  return { identity, tone };
}

function productLink(value, label, name, access = false) {
  if (!value) return null;
  let url;
  try { url = new URL(value, siteRoot); } catch { return null; }
  const local = url.origin === location.origin;
  if (!(local && ['http:', 'https:'].includes(url.protocol)) && (access || url.protocol !== 'https:')) return null;
  const link = document.createElement('a');
  link.href = url.href;
  link.textContent = label;
  link.setAttribute('aria-label', label + ' — ' + name);
  if (access) link.className = 'system-access';
  if (!local) { link.target = '_blank'; link.rel = 'noopener noreferrer'; }
  return link;
}

function systemCard(system) {
  const card = document.createElement('details');
  card.className = 'system-card';
  card.name = 'clinic-systems';
  const brand = identity(system.slug);
  card.dataset.tone = brand.tone;
  const summary = document.createElement('summary');
  const title = document.createElement('strong');
  title.textContent = system.name;
  const text = document.createElement('span');
  text.className = 'system-name';
  text.append(brand.identity.lastChild, title);
  const indicator = document.createElement('span');
  indicator.className = 'expand-icon';
  indicator.setAttribute('aria-hidden', 'true');
  summary.append(brand.identity.firstChild, text, indicator);
  const body = document.createElement('div');
  body.className = 'system-body';
  const description = document.createElement('p');
  description.textContent = system.description;
  body.append(description);
  card.append(summary, body);
  if (system.status === 'maintenance') {
    const note = document.createElement('p');
    note.className = 'managed-system-status';
    note.textContent = 'Em manutenção. ' + (system.maintenance_message || '');
    body.append(note);
  } else {
    const links = document.createElement('div');
    links.className = 'system-links';
    const learn = productLink(system.landing_url || system.launch_url, 'Conhecer sistema', system.name);
    const access = productLink(system.launch_url, 'Acessar', system.name, true);
    if (learn) links.append(learn);
    if (access) links.append(access);
    body.append(links);
  }
  return card;
}

const normalize = text => text.toLocaleLowerCase('pt-BR').normalize('NFD').replace(/[\u0300-\u036f]/g, '');

export function renderCatalog(catalog, systems) {
  const list = catalog.querySelector('[data-system-items]');
  const message = catalog.querySelector('[data-catalog-message]');
  const noMatch = catalog.querySelector('[data-catalog-no-match]');
  const tools = catalog.querySelector('[data-catalog-tools]');
  const query = catalog.querySelector('[data-catalog-query]');
  const count = catalog.querySelector('[data-catalog-count]');
  const sections = groups.map(([label, slugs]) => {
    const section = document.createElement('section');
    section.className = 'catalog-group';
    const heading = document.createElement('h3');
    heading.textContent = label;
    const products = slugs.length
      ? slugs.flatMap(slug => systems.filter(system => system.slug === slug))
      : systems.filter(system => !groups.some(([, keys]) => keys.includes(system.slug)));
    const cards = products.map(system => {
      const card = systemCard(system);
      const keywords = normalize([card.querySelector('.system-name').textContent, system.description, label].join(' '));
      return { card, keywords };
    });
    section.append(heading, ...cards.map(({ card }) => card));
    return { section, cards };
  });
  const cards = sections.flatMap(group => group.cards);
  list.replaceChildren(...sections.map(group => group.section));
  if (cards.length === 1 && ['clinic', 'therapy'].includes(systems[0].slug)) {
    const preview = document.createElement('img');
    preview.className = 'system-screenshot';
    preview.src = new URL('assets/images/agenda.jpg', siteRoot).href;
    preview.alt = 'Agenda semanal do sistema para terapeutas com dados de demonstração.';
    preview.loading = 'lazy';
    preview.width = 1280;
    preview.height = 800;
    cards[0].card.querySelector('.system-body').append(preview);
  }
  tools.hidden = cards.length < 2;
  message.hidden = cards.length > 0;
  noMatch.hidden = true;
  query.value = '';
  query.oninput = null;
  function filter() {
    const term = normalize(query.value.trim());
    let matches = 0;
    for (const { card, keywords } of cards) {
      card.hidden = !keywords.includes(term);
      if (!card.hidden) matches++;
    }
    for (const group of sections) {
      group.section.hidden = !group.cards.some(({ card }) => !card.hidden);
    }
    const first = cards.find(item => !item.card.hidden);
    if (first && !cards.some(item => !item.card.hidden && item.card.open)) first.card.open = true;
    count.textContent = matches === 1 ? '1 sistema' : matches + ' sistemas';
    noMatch.hidden = matches > 0 || cards.length === 0;
  }
  query.oninput = filter;
  filter();
}

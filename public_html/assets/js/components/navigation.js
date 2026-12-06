export function initNavigation() {
  const toggle = document.querySelector('.menu-toggle');
  const nav = document.querySelector('#navegacao');
  if (!toggle || !nav) return;
  const mobile = matchMedia('(max-width: 760px)');
  toggle.hidden = false;
  nav.dataset.enhanced = '';

  function close(restoreFocus = false) {
    nav.classList.remove('is-open');
    document.body.classList.remove('menu-open');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-label', 'Abrir menu');
    if (restoreFocus) toggle.focus();
  }
  toggle.addEventListener('click', () => {
    const isOpen = toggle.getAttribute('aria-expanded') === 'true';
    if (isOpen) return close();
    nav.classList.add('is-open');
    document.body.classList.add('menu-open');
    toggle.setAttribute('aria-expanded', 'true');
    toggle.setAttribute('aria-label', 'Fechar menu');
  });
  nav.addEventListener('click', (event) => {
    const anchor = event.target.closest('a');
    if (!anchor) return;
    close();
    // Leva também o foco de teclado à seção escolhida no menu móvel.
    if (mobile.matches && anchor.hash && anchor.pathname === location.pathname) {
      const target = document.querySelector(anchor.hash);
      target?.setAttribute('tabindex', '-1');
      target?.focus({ preventScroll: true });
    }
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') close(true);
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('[data-header]')) close();
  });
  nav.addEventListener('focusout', () => {
    requestAnimationFrame(() => {
      if (!nav.contains(document.activeElement) && document.activeElement !== toggle) close();
    });
  });
  mobile.addEventListener('change', () => close());

  const links = [...nav.querySelectorAll('.nav__link')].filter(link => link.hash && link.pathname === location.pathname);
  const sections = links.map(link => document.querySelector(link.hash));
  let scheduled = false;
  function updateActive() {
    const line = window.innerHeight * 0.4;
    let active = -1;
    sections.forEach((section, index) => {
      if (section && section.getBoundingClientRect().top <= line) active = index;
    });
    links.forEach((link, index) => {
      if (index === active) link.setAttribute('aria-current', 'location');
      else link.removeAttribute('aria-current');
    });
    scheduled = false;
  }
  window.addEventListener('scroll', () => {
    if (!scheduled) { scheduled = true; requestAnimationFrame(updateActive); }
  }, { passive: true });
  updateActive();
}

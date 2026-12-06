import { siteConfig } from './config.js';
import { loadManagedSite } from './managed-site.js';
import { initNavigation } from './components/navigation.js';
import { initMotion } from './components/motion.js';
import { renderContactChannels, initContactForm } from './components/contact.js';

document.body.classList.add('enhanced');
document.querySelectorAll('[data-year]').forEach(element => { element.textContent = new Date().getFullYear(); });
initNavigation();
renderContactChannels(siteConfig);
// A API só substitui os campos publicados pelo administrador. Campos sem publicação usam o HTML.
if (!document.body.classList.contains('legal-page')) loadManagedSite('home', renderContactChannels);
initContactForm();
initMotion();

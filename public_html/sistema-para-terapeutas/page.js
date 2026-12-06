import { initNavigation } from '../assets/js/components/navigation.js';
import { loadManagedSite } from '../assets/js/managed-site.js';
document.body.classList.add('enhanced');
document.querySelectorAll('[data-year]').forEach(el => el.textContent = new Date().getFullYear());
initNavigation();
loadManagedSite('therapists');

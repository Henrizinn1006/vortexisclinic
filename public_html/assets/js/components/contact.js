import { siteConfig } from '../config.js';

export const fieldRules = {
  name(value) {
    return value.length < 2 || value.length > 100 || /[\r\n\x00-\x1F\x7F]/.test(value) ? 'Informe seu nome, com 2 a 100 caracteres.' : '';
  },
  email(value) {
    return value.length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) ? 'Informe um e-mail válido, como voce@exemplo.com.' : '';
  },
  phone(value) {
    if (!value) return '';
    const digits = value.replace(/\D/g, '');
    return !/^[+()\d\s.-]+$/.test(value) || /[\r\n]/.test(value) || digits.length < 10 || digits.length > 15 || value.length > 25 ? 'Informe um telefone com DDD ou deixe o campo vazio.' : '';
  },
  profession(value) {
    return ['Dentista', 'Terapeuta', 'Esteticista', 'Massagista', 'Clínica', 'Outra área', 'Psicologia e terapias', 'Fisioterapia', 'Fonoaudiologia', 'Terapia ocupacional', 'Nutrição', 'Estética', 'Medicina', 'Odontologia', 'Gestão de clínicas', 'Massoterapia'].includes(value) ? '' : 'Selecione sua profissão ou área.';
  },
  message(value) {
    return value.length < 10 || value.length > 3000 ? 'Escreva uma mensagem com 10 a 3.000 caracteres.' : '';
  },
};

export function renderContactChannels(config) {
  const email = document.querySelector('[data-contact-email]'); if (email) email.textContent = 'Endereço oficial em confirmação';
  const whatsapp = document.querySelector('[data-contact-whatsapp]'); if (whatsapp) whatsapp.textContent = 'Canal oficial em definição';
  document.querySelector('[data-email-status]')?.removeAttribute('hidden');
  document.querySelector('[data-whatsapp-status]')?.removeAttribute('hidden');
  const social = document.querySelector('[data-social-links]'); if (social) { social.replaceChildren(); social.hidden = true; }
  const setChannel = (selector, statusSelector, href, text) => {
    const container = document.querySelector(selector);
    if (!container) return;
    const link = document.createElement('a');
    link.href = href;
    link.textContent = text;
    if (href.startsWith('https://')) { link.target = '_blank'; link.rel = 'noopener noreferrer'; }
    container.replaceChildren(link);
    document.querySelector(statusSelector)?.setAttribute('hidden', '');
  };
  if (config.contact.email && !fieldRules.email(config.contact.email)) {
    setChannel('[data-contact-email]', '[data-email-status]', `mailto:${config.contact.email}`, config.contact.email);
  }
  if (/^\d{10,15}$/.test(config.contact.whatsapp)) {
    setChannel('[data-contact-whatsapp]', '[data-whatsapp-status]', `https://wa.me/${config.contact.whatsapp}`, config.contact.whatsappLabel);
  }
  const socialContainer = document.querySelector('[data-social-links]');
  config.social.forEach(({ label, url }) => {
    try {
      if (new URL(url).protocol !== 'https:' || !label || !socialContainer) return;
      const link = document.createElement('a');
      link.textContent = label; link.href = url; link.target = '_blank'; link.rel = 'noopener noreferrer';
      socialContainer.append(link); socialContainer.hidden = false;
    } catch { /* Um endereço inválido não vira link público. */ }
  });
}

export function initContactForm() {
  const form = document.querySelector('#contact-form');
  if (!form) return;
  const button = form.querySelector('[data-submit]');
  const status = form.querySelector('#form-status');
  const availability = document.querySelector('#form-availability');
  const buttonText = button.innerHTML;
  const fallback = document.createElement('a');
  fallback.className = 'button button--full contact-fallback';
  fallback.textContent = 'Continuar no WhatsApp';
  fallback.target = '_blank'; fallback.rel = 'noopener noreferrer'; fallback.hidden = true;
  status.after(fallback);
  const fields = Object.keys(fieldRules).map(name => form.elements.namedItem(name)).filter(Boolean);
  let session = null;
  let busy = false;
  button.disabled = false;

  function showStatus(message, state = 'error') {
    status.textContent = message; status.dataset.state = state; status.hidden = false;
  }
  function prepareWhatsApp() {
    const values = Object.fromEntries(new FormData(form));
    const text = `Olá! Vim pelo site da Vortexis Clinic.\nNome: ${values.name}\nWhatsApp: ${values.phone || 'Não informado'}\nÁrea: ${values.profession || 'Não informada'}\n\n${values.message}`;
    fallback.href = `https://wa.me/${siteConfig.contact.whatsapp}?text=${encodeURIComponent(text)}`;
    fallback.hidden = false;
    showStatus('Sua mensagem está pronta. Clique em Continuar no WhatsApp e envie na conversa para concluir o contato.', 'ready');
    fallback.focus({ preventScroll: true });
  }
  function setFieldError(field, message) {
    document.getElementById(`${field.name}-error`).textContent = message;
    if (message) field.setAttribute('aria-invalid', 'true');
    else field.removeAttribute('aria-invalid');
  }
  function validate(field) {
    const value = field.value.trim();
    const error = field.name === 'phone' && field.required && !value ? 'Informe seu WhatsApp com DDD.' : fieldRules[field.name](value);
    setFieldError(field, error);
    return !error;
  }
  fields.forEach(field => {
    field.addEventListener('blur', () => validate(field));
    field.addEventListener('input', () => {
      if (field.hasAttribute('aria-invalid')) validate(field);
      if (!busy) { status.hidden = true; fallback.hidden = true; }
    });
  });

  async function request(options = {}) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 25000);
    try {
      const response = await fetch(form.action, { credentials: 'same-origin', cache: 'no-store', ...options, signal: controller.signal });
      if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('unavailable');
      return { response, data: await response.json() };
    } finally { clearTimeout(timeout); }
  }
  async function loadSession() {
    try {
      const { response, data } = await request();
      if (!response.ok || !data.csrf) throw new Error('unavailable');
      session = data;
      availability.textContent = data.available
        ? 'Deixe sua mensagem. Respondemos em até 1 dia útil.'
        : 'Preencha o formulário e continue a conversa pelo WhatsApp.';
      return data;
    } catch {
      session = null;
      availability.textContent = 'Preencha o formulário e continue a conversa pelo WhatsApp.';
      return null;
    }
  }
  const sessionReady = loadSession();

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const valid = fields.map(validate).every(Boolean);
    if (!valid) {
      showStatus('Revise os campos indicados para continuar.');
      fields.find(field => field.hasAttribute('aria-invalid'))?.focus();
      return;
    }
    busy = true; button.disabled = true; form.setAttribute('aria-busy', 'true');
    button.textContent = 'Enviando…'; status.hidden = true;
    try {
      await sessionReady;
      if (!session) await loadSession();
      if (!session?.available) {
        prepareWhatsApp();
        return;
      }
      const payload = Object.fromEntries(new FormData(form));
      payload.csrf = session.csrf;
      const { response, data } = await request({ method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
      if (!response.ok || data.ok !== true) {
        if (data.errors) fields.forEach(field => setFieldError(field, data.errors[field.name] || ''));
        if (response.status === 403) await loadSession();
        showStatus(data.message || 'Não foi possível enviar. Seu texto foi preservado; tente novamente.');
        fields.find(field => field.hasAttribute('aria-invalid'))?.focus();
        return;
      }
      form.reset();
      fallback.hidden = true;
      fields.forEach(field => setFieldError(field, ''));
      showStatus('Recebemos sua mensagem! Respondemos em até 1 dia útil.', 'success');
      status.focus({ preventScroll: true });
      session = null;
      await loadSession();
    } catch {
      showStatus('Não foi possível confirmar o envio. Seu texto foi preservado. Verifique sua conexão antes de tentar novamente.');
    } finally {
      busy = false; button.disabled = false; button.innerHTML = buttonText; form.removeAttribute('aria-busy');
    }
  });
}

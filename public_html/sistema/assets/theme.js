/* Vortexis Clinic · tema claro (padrão) ou escuro, escolhido pela pessoa e guardado só neste navegador.
   Script clássico no <head>: aplica o tema antes da primeira pintura e coloca o botão de alternância no topo. */
(function () {
  var KEY = 'vortexis-theme', root = document.documentElement;
  function read() { try { return localStorage.getItem(KEY) === 'dark' ? 'dark' : 'light'; } catch (e) { return 'light'; } }
  function apply(t) {
    root.setAttribute('data-theme', t);
    var meta = document.querySelector('meta[name="theme-color"]'); if (meta) meta.setAttribute('content', t === 'dark' ? '#061A24' : '#F3F9F8');
    var btns = document.querySelectorAll('.theme-toggle');
    for (var i = 0; i < btns.length; i++) { btns[i].setAttribute('aria-pressed', String(t === 'dark')); btns[i].setAttribute('aria-label', t === 'dark' ? 'Usar tema claro' : 'Usar tema escuro'); btns[i].title = btns[i].getAttribute('aria-label'); }
  }
  apply(read());
  var ICON = '<svg class="icon-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/></svg><svg class="icon-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>';
  function make(extra) {
    var b = document.createElement('button'); b.type = 'button'; b.className = 'icon-btn theme-toggle' + (extra ? ' ' + extra : ''); b.innerHTML = ICON;
    b.addEventListener('click', function () { var t = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark'; try { localStorage.setItem(KEY, t); } catch (e) {} apply(t); });
    return b;
  }
  function place() {
    var profile = document.querySelector('.topbar .profile');
    if (profile && !profile.querySelector('.theme-toggle')) profile.insertBefore(make(), profile.firstChild);
    var fab = document.querySelector('.theme-fab');
    var needFab = !document.querySelector('.topbar') && document.querySelector('.auth-layout,.boot-state,.auth-content');
    if (needFab && !fab) document.body.appendChild(make('theme-fab'));
    if (!needFab && fab) fab.remove();
    apply(root.getAttribute('data-theme'));
  }
  function start() { place(); new MutationObserver(function () { place(); }).observe(document.body, { childList: true, subtree: true }); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
  window.addEventListener('storage', function (e) { if (e.key === KEY) apply(read()); });
})();

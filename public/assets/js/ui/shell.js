// The frame around every page: skip link, header with the signed-in person, offline banner, main area, footer.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { auth } from '../core/auth.js';
import { announce } from '../core/a11y.js';

export function mountShell(root, { onLogout }) {
  const main = h('main', { id: 'main', class: 'main container', tabindex: '-1' });
  const banner = h('div', { class: 'banner', role: 'status', hidden: true }, fa.states.offline);
  const userMenu = h('div', { class: 'user-menu' });
  const skip = h('a', { class: 'skip-link', href: '#main', onClick: (event) => { event.preventDefault(); main.focus(); } }, fa.app.skip);

  // Built once and shown or hidden with the signed-in role: the shell is mounted before loadMe() knows who is signed in.
  const adminLink = h('a', { href: '#/admin', 'data-nav': '/admin', hidden: true }, fa.nav.admin);

  const renderUser = (state) => {
    adminLink.hidden = !(state.status === 'authenticated' && state.user?.role === 'admin');
    userMenu.replaceChildren();
    if (state.status !== 'authenticated') { return; }
    userMenu.append(h('span', {}, h('bdi', {}, state.user.displayName)), h('button', { type: 'button', class: 'btn btn--quiet', onClick: onLogout }, fa.nav.logout));
  };
  auth.subscribe(renderUser);
  renderUser(auth.get());

  const navLinks = () => [...root.querySelectorAll('[data-nav]')];
  const updateNav = () => {
    const path = (window.location.hash.replace(/^#/, '').split('?')[0].replace(/\/+$/, '') || '/');
    for (const link of navLinks()) {
      const target = link.getAttribute('data-nav');
      const active = target === '/' ? path === '/' : path === target || path.startsWith(`${target}/`);
      if (active) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
    }
  };
  window.addEventListener('hashchange', updateNav);
  const setOffline = (offline) => { banner.hidden = !offline; announce(offline ? fa.states.offline : fa.states.online); };
  window.addEventListener('offline', () => setOffline(true));
  window.addEventListener('online', () => setOffline(false));
  if (navigator.onLine === false) { setOffline(true); }

  root.replaceChildren(skip, h('div', { class: 'shell' },
    h('header', { class: 'site-header' }, banner, h('div', { class: 'container site-header__bar' },
      h('a', { class: 'brand', href: '#/' }, h('span', { class: 'brand__mark' }, '◆ '), fa.app.name),
      h('nav', { class: 'site-nav', 'aria-label': 'ناوبری اصلی' },
        h('div', { class: 'site-nav__links', role: 'list' },
          h('a', { href: '#/', 'data-nav': '/' }, fa.nav.home),
          h('a', { href: '#/subjects', 'data-nav': '/subjects' }, fa.nav.subjects),
          h('a', { href: '#/assignments', 'data-nav': '/assignments' }, fa.nav.assignments),
          h('a', { href: '#/exams', 'data-nav': '/exams' }, fa.nav.exams),
          h('a', { href: '#/quizzes', 'data-nav': '/quizzes' }, fa.nav.quizzes),
          h('a', { href: '#/resources', 'data-nav': '/resources' }, fa.nav.resources),
          adminLink,
          h('a', { href: '#/community', 'data-nav': '/community' }, 'جامعه'),
          h('a', { href: '#/gamification', 'data-nav': '/gamification' }, 'امتیاز'),
          h('a', { href: '#/suggestions', 'data-nav': '/suggestions' }, fa.suggestions.title),
        ),
        userMenu))),
    main, h('footer', { class: 'site-footer' }, h('div', { class: 'container' }, fa.app.footer))));
  updateNav();
  return { main };
}

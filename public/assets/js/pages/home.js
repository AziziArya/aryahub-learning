// Signed-in landing page. In this first step it only confirms the sign-in; the real dashboard comes with the next checkpoint.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { auth } from '../core/auth.js';

export const title = fa.nav.home;

export function render() {
  const user = auth.get().user;
  return h('section', { class: 'sheet sheet--wide stack' }, h('h1', {}, fa.home.hello, ' ', h('bdi', {}, user.displayName)),
    h('p', {}, fa.home.intro), h('p', {}, `${fa.home.role}: `, fa.roles[user.role] ?? user.role));
}

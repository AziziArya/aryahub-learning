// The platform sends no e-mail: this page says how to get back in.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { authLayout } from '../../ui/auth-layout.js';

export const title = fa.auth.forgotTitle;

export function render() {
  return authLayout(h('section', { class: 'sheet stack' }, h('h1', {}, fa.auth.forgotTitle),
    h('div', { class: 'alert', role: 'note' }, h('p', {}, fa.recovery.how)), h('p', {}, fa.recovery.then),
    h('p', {}, h('a', { class: 'btn', href: '#/login' }, fa.auth.toLogin))));
}

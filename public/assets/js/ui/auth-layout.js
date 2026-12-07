// Sign-in screens: an ink panel (brand, data transparency, credit) next to the form.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { credit } from './credit.js';

/** The short sentence about what is recorded, with its details one press away. */
export function transparency() {
  const t = fa.transparency;
  return h('details', { class: 'transparency' },
    h('summary', {}, h('span', {}, t.short), ' ', h('span', { class: 'transparency__more' }, t.more)),
    h('ul', {}, Object.values(t.items).map((item) => h('li', {}, item))));
}

export function authLayout(form) {
  return h('div', { class: 'auth' },
    h('aside', { class: 'auth__panel sheet-dark' },
      h('p', { class: 'auth__brand' }, h('span', { class: 'brand__mark', 'aria-hidden': 'true' }), h('bdi', {}, fa.app.product)),
      h('p', { class: 'auth__tagline' }, fa.auth.tagline),
      transparency(),
      credit('credit--on-ink auth__credit')),
    form);
}

// The credit line, shown on every page and prominently on the sign-in screens.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';

export function credit(extraClass = '') {
  return h('p', { class: `credit ${extraClass}`.trim() }, h('span', { class: 'credit__mark', 'aria-hidden': 'true' }),
    h('span', {}, h('bdi', {}, fa.app.product), ' · ', fa.app.madeBy));
}

// Short facts side by side. Each one is isolated, so Latin words ("XP") and numbers never reorder their neighbours.
import { h } from '../../core/dom.js';
import { faNumber } from '../../core/format.js';

/** "۱۰ XP", read from the right: the number, then the unit. */
export const xp = (n, sign = '') => h('bdi', { dir: 'rtl' }, `${sign}${faNumber(n)} `, h('bdi', { dir: 'ltr' }, 'XP'));

/** @param {Array<string|Node|Array<string|Node>|null>} items each becomes its own isolated piece */
export const facts = (items) => items.filter(Boolean).map((item) => h('bdi', { class: 'fact', dir: 'rtl' }, item));

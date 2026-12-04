// Loading, empty, error and dialog states shared by every page.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { messageFor } from '../core/errors.js';

export function skeleton() {
  return h('div', { class: 'skeleton', 'aria-busy': 'true', role: 'status' },
    h('span', { class: 'visually-hidden' }, fa.common.loading), h('div', { class: 'skeleton__line' }), h('div', { class: 'skeleton__line' }), h('div', { class: 'skeleton__line' }));
}

export function emptyState({ title, text, action }) {
  return h('section', { class: 'state' }, h('h1', { class: 'state__title' }, title), text ? h('p', {}, text) : null, action ?? null);
}

export function errorState({ title = fa.states.errorTitle, error, onRetry }) {
  return h('section', { class: 'state' }, h('h1', { class: 'state__title' }, title), h('p', {}, messageFor(error)),
    error?.requestId ? h('p', { class: 'state__ref' }, `${fa.common.ref}: `, h('bdi', {}, error.requestId)) : null,
    onRetry ? h('button', { type: 'button', class: 'btn', onClick: onRetry }, fa.common.retry) : null);
}

/** A modal message with one button, using the native <dialog> (focus trap and Escape come for free). */
export function infoDialog({ title, text, button, onClose }) {
  const dialog = h('dialog', { 'aria-labelledby': 'dialog-title' }, h('h2', { id: 'dialog-title' }, title), h('p', {}, text),
    h('button', { type: 'button', class: 'btn', onClick: () => dialog.close() }, button));
  dialog.addEventListener('close', () => { dialog.remove(); onClose?.(); });
  document.body.append(dialog);
  if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { dialog.setAttribute('open', ''); }
  return dialog;
}

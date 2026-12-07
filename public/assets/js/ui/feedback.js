// Loading, empty, error and dialog states shared by every page.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { messageFor } from '../core/errors.js';

export function skeleton() {
  return h('div', { class: 'skeleton', 'aria-busy': 'true', role: 'status' },
    h('span', { class: 'visually-hidden' }, fa.common.loading), [1, 2, 3, 4].map(() => h('div', { class: 'skeleton__line' })));
}

/** A whole empty page by default; `inline` is the compact form for one section of a page. */
export function emptyState({ title, text, action, inline = false }) {
  return h(inline ? 'div' : 'section', { class: inline ? 'state state--inline' : 'state' },
    h(inline ? 'p' : 'h1', { class: 'state__title' }, title), text ? h('p', {}, text) : null, action ?? null);
}

/** No connection, no permission, or a failure. Retrying cannot help a refusal, so that one offers the way home instead. */
export function errorState({ title, error, onRetry }) {
  const offline = error?.code === 'NETWORK';
  const forbidden = error?.status === 403;
  const heading = title ?? (offline ? fa.states.offlineTitle : forbidden ? fa.states.forbiddenTitle : fa.states.errorTitle);
  return h('section', { class: 'state', role: 'alert' }, h('h1', { class: 'state__title' }, heading), h('p', {}, messageFor(error)),
    error?.requestId ? h('p', { class: 'state__ref' }, `${fa.common.ref}: `, h('bdi', {}, error.requestId)) : null,
    forbidden ? h('a', { class: 'btn', href: '#/' }, fa.common.backHome)
      : onRetry ? h('button', { type: 'button', class: 'btn', onClick: onRetry }, fa.common.retry) : null);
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

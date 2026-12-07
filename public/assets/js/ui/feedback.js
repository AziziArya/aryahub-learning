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

let dialogs = 0;

/** A modal question inside the page (native <dialog>: focus trap and Escape), because managed browsers may suppress window.confirm. */
function ask({ title, text, confirm = fa.common.confirm, danger = false, input = null }) {
  return new Promise((resolve) => {
    const id = `ask-${++dialogs}`;
    const opener = document.activeElement;
    const field = input ? h('textarea', { id: `${id}-input`, class: 'field__input', rows: 3, maxlength: input.maxlength ?? 500, dir: 'auto' }) : null;
    const error = h('p', { class: 'field__error', role: 'alert', hidden: true }, fa.validation.required);
    let answer = null;
    const dialog = h('dialog', { role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': `${id}-title` },
      h('h2', { id: `${id}-title` }, title),
      text ? h('p', {}, text) : null,
      input ? h('div', { class: 'field' }, h('label', { class: 'field__label', for: `${id}-input` }, input.label), field, error) : null,
      h('div', { class: 'button-row' },
        h('button', { type: 'button', class: danger ? 'btn btn--danger' : 'btn', onClick: () => {
          if (field && field.value.trim() === '') { error.hidden = false; field.focus(); return; }
          answer = field ? field.value.trim() : true;
          dialog.close();
        } }, confirm),
        h('button', { type: 'button', class: 'btn btn--quiet', autofocus: !input, onClick: () => dialog.close() }, fa.common.cancel)));
    const leave = () => dialog.close();   // the page under the question went away (for example the quiz time ran out)
    window.addEventListener('hashchange', leave);
    dialog.addEventListener('close', () => { window.removeEventListener('hashchange', leave); dialog.remove(); opener?.focus?.(); resolve(answer); });
    document.body.append(dialog);
    if (typeof dialog.showModal === 'function') { dialog.showModal(); } else { dialog.setAttribute('open', ''); }
    field?.focus();
  });
}

/** Resolves to true only when the confirm button was pressed (Escape and cancel give false). */
export const confirmDialog = async (options) => (await ask(options)) === true;

/** Resolves to the typed text, or null when cancelled. */
export const promptDialog = (options) => ask({ ...options, input: { label: options.label, maxlength: options.maxlength } });

// Form building blocks: labelled fields, an error summary that links back to the fields, and a busy-aware submit button.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { fieldErrors, messageFor } from '../core/errors.js';

export const isEmail = (value) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);

export function field({ id, name = id, label, type = 'text', autocomplete, dir, hint, required = true, maxlength, inputmode }) {
  const hintId = `${id}-hint`; const errorId = `${id}-error`;
  const input = h('input', { id, name, type, autocomplete, dir, maxlength, inputmode, class: 'field__input', 'aria-required': required ? 'true' : null, 'aria-describedby': hint ? hintId : null });
  const error = h('p', { id: errorId, class: 'field__error', hidden: true });
  const root = h('div', { class: 'field' },
    h('label', { class: 'field__label', for: id }, label, required ? '' : ` (${fa.common.optional})`),
    hint ? h('span', { id: hintId, class: 'field__hint' }, hint) : null, input, error);
  const api = {
    name, input, root,
    value: () => input.value,
    setError(message) {
      error.textContent = message; error.hidden = false; input.setAttribute('aria-invalid', 'true');
      input.setAttribute('aria-describedby', hint ? `${hintId} ${errorId}` : errorId);
    },
    clear() {
      error.textContent = ''; error.hidden = true; input.removeAttribute('aria-invalid');
      if (hint) { input.setAttribute('aria-describedby', hintId); } else { input.removeAttribute('aria-describedby'); }
    },
  };
  return api;
}

export function errorSummary() {
  const el = h('div', { class: 'alert alert--error', role: 'alert', tabindex: '-1', hidden: true });
  return {
    el,
    hide() { el.hidden = true; el.replaceChildren(); },
    /** @param {{message: string, field?: ReturnType<typeof field>}[]} items */
    show(items) {
      el.replaceChildren(h('p', { class: 'alert__title' }, fa.validation.summary),
        h('ul', {}, items.map((item) => h('li', {}, item.field
          ? h('button', { type: 'button', class: 'link-button', onClick: () => item.field.input.focus() }, item.message)
          : item.message))));
      el.hidden = false; el.focus();
    },
  };
}

export function submitButton(label) {
  const el = h('button', { type: 'submit', class: 'btn btn--block' }, label);
  return { el, setBusy(busy) { el.textContent = busy ? fa.auth.busy : label; if (busy) { el.setAttribute('aria-disabled', 'true'); } else { el.removeAttribute('aria-disabled'); } } };
}

/** Puts a server error on the right fields (by detail path or by error code) and in the summary, in Persian. */
export function showServerError(error, fields, summary, { codeFields = {}, codeMessages = {} } = {}) {
  const items = [];
  for (const [name, message] of Object.entries(fieldErrors(error))) { if (fields[name]) { items.push({ field: fields[name], message }); } }
  if (items.length === 0) {
    const target = codeFields[error?.code];
    items.push({ field: target ? fields[target] : undefined, message: codeMessages[error?.code] ?? messageFor(error) });
  }
  summary.show(items);
  for (const item of items) { item.field?.setError(item.message); }
}

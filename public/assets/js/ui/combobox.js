// A text field that suggests existing names and offers to create a new one. Any text is accepted.
// With the list open, arrows move and Enter picks; with it closed, Enter submits the form as usual.
import { h } from '../core/dom.js';
import { suggest, nameKey } from '../core/names.js';

export function combobox({ id, rows, createText, newHint }) {
  const input = h('input', { id, class: 'field__input', type: 'text', autocomplete: 'off', maxlength: '150', role: 'combobox', 'aria-expanded': 'false', 'aria-autocomplete': 'list', 'aria-controls': `${id}-list` });
  const list = h('ul', { id: `${id}-list`, class: 'combo__list', role: 'listbox', hidden: true });
  const hint = h('span', { class: 'field__hint', role: 'status' });
  let options = [];
  let active = -1;
  // archived names (for example merged ones) are offered only when typed in full
  const offered = () => rows().filter((r) => r.status !== 'archived' || nameKey(r.name) === nameKey(input.value));

  const note = () => { hint.textContent = suggest(offered(), input.value).isNew ? newHint(input.value.trim()) : ''; };
  const close = () => { list.hidden = true; active = -1; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); };
  const pick = (value) => { input.value = value; close(); note(); input.dispatchEvent(new Event('change', { bubbles: true })); };
  const highlight = (index) => {
    active = index;
    [...list.children].forEach((li, i) => { li.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
    if (active >= 0) { input.setAttribute('aria-activedescendant', list.children[active].id); }
  };
  const open = () => {
    const { matches, isNew } = suggest(offered(), input.value);
    options = matches.map((r) => ({ value: r.name, text: r.name }));
    if (isNew) { options.push({ value: input.value.trim(), text: createText(input.value.trim()) }); }
    list.replaceChildren(...options.map((o, i) => h('li', { id: `${id}-option-${i}`, class: 'combo__option', role: 'option', 'aria-selected': 'false',
      onPointerdown: (e) => { e.preventDefault(); pick(o.value); } }, o.text)));
    list.hidden = options.length === 0;
    input.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
    highlight(!list.hidden && input.value.trim() !== '' ? 0 : -1);
  };

  input.addEventListener('input', () => { open(); note(); });
  input.addEventListener('focus', open);
  input.addEventListener('blur', () => { close(); note(); });
  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (list.hidden) { open(); return; }
      const step = e.key === 'ArrowDown' ? 1 : -1;
      highlight((active + step + options.length) % options.length);
    } else if (e.key === 'Enter' && !list.hidden && active >= 0 && nameKey(options[active].value) !== '') {
      e.preventDefault();
      pick(options[active].value);
    } else if (e.key === 'Escape' && !list.hidden) {
      e.preventDefault();
      close();
    }
  });

  return {
    input,
    el: h('div', { class: 'combo' }, input, list, hint),
    set: (rowId) => { input.value = rows().find((r) => r.id === rowId)?.name ?? ''; },
    /** { id } for a listed name, { name } for anything else, { name: null } when empty. */
    choice: () => {
      const typed = input.value.trim();
      const row = rows().find((r) => r.name === typed);
      return row ? { id: row.id } : { name: typed === '' ? null : typed };
    },
  };
}

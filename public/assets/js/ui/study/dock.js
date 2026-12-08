// The row of clearly labelled buttons under the clock. Each opens one panel (a bottom sheet on phones); only one is open,
// and a closed button still says in one line what is chosen.
import { h, append } from '../../core/dom.js';
import { fa } from '../../core/fa.js';

export function createDock(items) {
  let open = null;
  const entries = new Map();

  const set = (name, { focus = true } = {}) => {
    const previous = open;
    open = name;
    for (const [key, entry] of entries) {
      const shown = key === name;
      entry.button.setAttribute('aria-expanded', String(shown));
      entry.panel.hidden = !shown;
    }
    if (!focus) { return; }
    if (name) { entries.get(name).heading.focus(); } else if (previous) { entries.get(previous).button.focus(); }
  };

  const buttons = h('div', { class: 'dock__buttons' });
  const panels = h('div', { class: 'dock__panels' });
  for (const { name, title, body } of items) {
    const summary = h('span', { class: 'dock__summary' });
    const button = h('button', { type: 'button', class: 'dock__button', 'aria-expanded': 'false', 'aria-controls': `dock-${name}`, onClick: () => set(open === name ? null : name) },
      h('span', { class: 'dock__title' }, title), summary, h('span', { class: 'dock__arrow', 'aria-hidden': 'true' }));
    const heading = h('h2', { class: 'dock__heading', tabindex: '-1' }, title);
    const panel = h('section', { class: 'study-panel dock__panel', id: `dock-${name}`, 'aria-label': title, hidden: true },
      h('div', { class: 'dock__top' }, heading, h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => set(null) }, fa.study.closePanel)));
    append(panel, [body]);
    entries.set(name, { button, panel, summary, heading });
    buttons.append(button);
    panels.append(panel);
  }
  const el = h('div', { class: 'dock', onKeydown: (event) => { if (event.key === 'Escape' && open) { event.preventDefault(); set(null); } } }, buttons, panels);

  return {
    el,
    open: set,
    summarize(name, text) { const entry = entries.get(name); if (entry) { entry.summary.textContent = text; } },
  };
}

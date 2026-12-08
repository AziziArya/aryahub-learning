// Checkboxes on the content list and the bar that changes the chosen items together.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { faNumber, digitsToLatin } from '../core/format.js';
import { isoFrom } from '../core/jalali.js';
import { announce } from '../core/a11y.js';
import { messageFor } from '../core/errors.js';
import { adminApi } from '../api/admin.js';
import { confirmDialog } from './feedback.js';
import { purgeDialog } from './purge-dialog.js';

const T = fa.bulk;
const field = (id, label, props) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), h('input', { id, class: 'field__input', type: 'text', dir: 'ltr', ...props }));

export function bulkBar({ entity, onDone }) {
  const chosen = new Set();
  const boxes = [];
  const count = h('span', { role: 'status' }, `${T.selected}: ${faNumber(0)}`);
  const message = h('p', { class: 'field__error', role: 'alert' });
  const sync = () => { count.textContent = `${T.selected}: ${faNumber(chosen.size)}`; };
  const mark = (box, id, on) => { box.checked = on; if (on) { chosen.add(id); } else { chosen.delete(id); } };

  const checkbox = (id, name) => {
    const box = h('input', { type: 'checkbox', 'aria-label': `${T.pick}: ${name}`, onChange: () => { mark(box, id, box.checked); sync(); } });
    boxes.push([box, id]);
    return box;
  };
  const all = h('input', { type: 'checkbox', onChange: () => { boxes.forEach(([box, id]) => mark(box, id, all.checked)); sync(); } });

  const run = async (action, extra = {}) => {
    message.textContent = '';
    if (chosen.size === 0) { message.textContent = T.none; return; }
    if (action === 'archive' && !await confirmDialog({ title: T.archiveTitle, text: `${T.archiveText} (${faNumber(chosen.size)})`, confirm: T.archive, danger: true })) { return; }
    try {
      const { changed } = await adminApi.bulkContent({ entity, action, ids: [...chosen], ...extra });
      announce(`${faNumber(changed)} ${T.done}`);
      onDone();
    } catch (error) { message.textContent = messageFor(error); }
  };
  const button = (text, fn) => h('button', { type: 'button', class: 'btn btn--quiet', onClick: fn }, text);

  const dated = entity === 'assignments' || entity === 'exams';
  const publishable = !(entity === 'subjects' || entity === 'topics');
  const date = field('b-date', fa.content.dateHint, {});
  const time = field('b-time', fa.content.time, { placeholder: entity === 'exams' ? '08:00' : '23:59' });
  const days = field('b-days', T.days, { inputmode: 'numeric' });
  const value = (el) => el.querySelector('input').value.trim();

  const el = h('fieldset', { class: 'files-panel' }, h('legend', {}, T.title),
    h('div', { class: 'button-row' }, h('label', { class: 'check-row' }, all, T.all), count, publishable ? button(T.publish, () => run('publish')) : null, button(T.archive, () => run('archive')),
      entity === 'topics' ? null : button(fa.purge.button, async () => {
        message.textContent = '';
        if (chosen.size === 0) { message.textContent = T.none; return; }
        try { await purgeDialog({ entity, ids: [...chosen], onDone }); } catch (error) { message.textContent = messageFor(error); }
      })),
    dated ? h('div', { class: 'filter-bar' }, date, time, button(T.setDate, () => {
      const iso = isoFrom(value(date), value(time), entity === 'exams' ? '08:00' : '23:59');
      if (!iso) { message.textContent = fa.content.badDate; return; }
      run('setDate', { date: iso });
    }), days, button(T.shift, () => {
      const n = Number(digitsToLatin(value(days)));
      if (!Number.isInteger(n) || n === 0) { message.textContent = T.needDays; return; }
      run('shiftDays', { days: n });
    })) : null,
    message);
  return { el, checkbox };
}

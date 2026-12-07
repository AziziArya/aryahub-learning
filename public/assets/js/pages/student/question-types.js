// Answer controls of the matching and ordering questions. Both work with a keyboard and by touch (selects and buttons).
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { speakButton } from '../../ui/speak.js';

export function matchingAnswer(question, current, onChange, language) {
  const matches = { ...(current?.matches ?? {}) };
  // A choice belongs to one row only: giving it to another row moves it.
  const assign = (leftId, value) => {
    for (const [key, choice] of Object.entries(matches)) { if (choice === value) { delete matches[key]; } }
    if (value) { matches[leftId] = value; } else { delete matches[leftId]; }
    onChange({ matches: { ...matches } });
  };
  return h('fieldset', { class: 'quiz-options' },
    h('legend', { class: 'field__label' }, fa.quiz.matchPrompt),
    h('p', { class: 'meta' }, fa.quiz.dragHint),
    h('div', { class: 'match-chips', 'aria-hidden': 'true' }, question.choices.map((c) => h('span', {
      class: 'match-chip', draggable: 'true', dir: 'auto', onDragstart: (event) => { event.dataTransfer.setData('text/plain', c.id); },
    }, c.text))),
    question.options.map((left) => h('div', {
      class: 'match-row',
      onDragover: (event) => { event.preventDefault(); },
      onDrop: (event) => {
        event.preventDefault();
        const id = event.dataTransfer.getData('text/plain');
        if (question.choices.some((c) => c.id === id)) { assign(left.id, id); }
      },
    },
      h('span', {}, h('label', { for: `match-${left.id}`, dir: 'auto' }, left.text), ' ', speakButton(left.text, language)),
      h('select', {
        id: `match-${left.id}`, class: 'field__input', dir: 'auto',
        onChange: (event) => assign(left.id, event.currentTarget.value),
      },
      h('option', { value: '' }, fa.quiz.choose),
      question.choices.map((c) => h('option', { value: c.id, selected: matches[left.id] === c.id }, c.text))))),
  );
}

export function orderingAnswer(question, current, onChange) {
  const byId = new Map(question.options.map((o) => [o.id, o.text]));
  const order = current?.order?.length ? [...current.order] : question.options.map((o) => o.id);
  const move = (index, step) => {
    const next = [...order];
    [next[index], next[index + step]] = [next[index + step], next[index]];
    onChange({ order: next });
  };
  const arrow = (id, index, step, label, sign) => h('button', {
    type: 'button', id: `move-${sign}-${id}`, class: 'btn btn--quiet', 'aria-label': `${label}: ${byId.get(id)}`,
    disabled: index + step < 0 || index + step >= order.length, onClick: () => move(index, step),
  }, step < 0 ? '↑' : '↓');
  return h('div', { class: 'stack' },
    h('p', { class: 'field__label' }, fa.quiz.orderPrompt),
    h('ol', { class: 'order-list' }, order.map((id, index) => h('li', {},
      h('span', { dir: 'auto' }, byId.get(id)), arrow(id, index, -1, fa.quiz.moveUp, 'up'), arrow(id, index, 1, fa.quiz.moveDown, 'down')))),
    // The shown order may already be right: it only counts once it is saved.
    current?.order?.length ? null : h('button', { type: 'button', id: 'order-keep', class: 'btn btn--quiet', onClick: () => onChange({ order }) }, fa.quiz.keepOrder),
  );
}

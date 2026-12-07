// A small quiz builder over POST /api/my/quizzes. The server validates the definition; these checks only say early what is missing.
import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { communityApi } from '../../api/community.js';
import { errorSummary, submitButton, showServerError } from '../../ui/form.js';
import { pageHeader, card } from './common.js';

export const title = fa.builder.title;

let uid = 0;

function control(label, input) {
  input.id = `builder-${++uid}`;
  input.classList.add('field__input');
  return h('div', { class: 'field' }, h('label', { class: 'field__label', for: input.id }, label), input);
}
const text = (max) => h('input', { type: 'text', maxlength: max, dir: 'auto' });
const select = (entries) => h('select', {}, entries.map(([value, label]) => h('option', { value }, label)));

function questionEditor(onRemove) {
  const type = select(Object.entries(fa.builder.types));
  const prompt = h('textarea', { rows: 2, maxlength: 2000, dir: 'auto' });
  const explanation = text(2000);
  const answer = h('div', { class: 'stack' });
  let read = () => ({});

  const build = () => {
    if (type.value === 'true_false') {
      const correct = select([['true', fa.quiz.trueText], ['false', fa.quiz.falseText]]);
      replaceChildrenOf(answer, control(fa.builder.correctAnswer, correct));
      read = () => ({ correct_answer: correct.value === 'true' });
    } else if (type.value === 'short_answer') {
      const accepted = text(200);
      replaceChildrenOf(answer, control(fa.builder.accepted, accepted));
      read = () => ({ accepted_answers: accepted.value.trim() ? [accepted.value.trim()] : [] });
    } else {
      const name = `correct-${++uid}`;
      const rows = [1, 2, 3, 4].map((n) => {
        const input = text(500);
        const mark = h('input', { type: type.value === 'single_choice' ? 'radio' : 'checkbox', name });
        return { input, mark, root: h('div', { class: 'builder-option' }, control(`${fa.builder.option} ${faNumber(n)}`, input), h('label', { class: 'builder-option__mark' }, mark, fa.builder.correct)) };
      });
      replaceChildrenOf(answer, rows.map((x) => x.root));
      read = () => ({ options: rows.filter((x) => x.input.value.trim()).map((x) => ({ text: x.input.value.trim(), correct: x.mark.checked })) });
    }
  };
  type.addEventListener('change', build);
  build();

  const heading = h('h2', {});
  const root = card([heading, h('div', { class: 'stack' }, control(fa.builder.type, type), control(fa.builder.prompt, prompt), answer, control(fa.builder.explanation, explanation),
    h('button', { type: 'button', class: 'btn btn--danger', onClick: () => onRemove(root) }, fa.builder.remove))]);
  return {
    root, heading,
    definition: () => ({ type: type.value, prompt: prompt.value.trim(), ...(explanation.value.trim() ? { explanation: explanation.value.trim() } : {}), ...read() }),
  };
}

function problem(q) {
  if (!q.prompt) { return fa.builder.needPrompt; }
  if (q.options) {
    if (q.options.length < 2) { return fa.builder.needOptions; }
    if (!q.options.some((o) => o.correct)) { return fa.builder.needCorrect; }
  }
  if (q.accepted_answers && !q.accepted_answers.length) { return fa.builder.needAccepted; }
  return null;
}

export function render({ go }) {
  const name = text(200);
  const description = text(2000);
  const difficulty = select(Object.entries(fa.quiz.difficulty));
  const summary = errorSummary();
  const button = submitButton(fa.builder.save);
  const host = h('div', { class: 'stack' });
  let questions = [];
  let busy = false;

  const number = () => questions.forEach((q, i) => { q.heading.textContent = `${fa.builder.question} ${faNumber(i + 1)}`; });
  const remove = (root) => { if (questions.length === 1) { return; } questions = questions.filter((q) => q.root !== root); root.remove(); number(); };
  const add = () => { const q = questionEditor(remove); questions.push(q); host.append(q.root); number(); };
  for (let i = 0; i < 3; i += 1) { add(); }   // a community quiz needs three questions before it can be sent for review

  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    summary.hide();
    const definition = { title: name.value.trim(), description: description.value.trim(), difficulty: difficulty.value, questions: questions.map((q) => q.definition()) };
    const items = definition.title ? [] : [{ message: fa.builder.needTitle }];
    definition.questions.forEach((q, i) => { const p = problem(q); if (p) { items.push({ message: `${fa.builder.question} ${faNumber(i + 1)}: ${p}` }); } });
    if (items.length) { summary.show(items); return; }
    busy = true; button.setBusy(true);
    try { await communityApi.create(definition); go('/community'); }
    catch (error) { showServerError(error, {}, summary); }
    finally { busy = false; button.setBusy(false); }
  };

  return h('div', { class: 'student-page stack builder' }, pageHeader(fa.builder.title, fa.builder.intro), summary.el,
    h('form', { class: 'stack', novalidate: true, onSubmit },
      card([h('div', { class: 'stack' }, control(fa.builder.name, name), control(fa.builder.description, description), control(fa.builder.difficulty, difficulty))]),
      host,
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: add }, fa.builder.add),
      button.el));
}

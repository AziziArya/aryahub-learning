// Make a quiz with a chatbot of your choice: copy the prompt, paste the answer, check, edit, save. AryaHub calls no AI service.
import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { quizApi } from '../../api/quiz.js';
import { auth } from '../../core/auth.js';
import { messageFor } from '../../core/errors.js';
import { TYPES, buildPrompt, errorLine, repairPrompt, entriesOf, withEntries } from '../../core/quiz-ai.js';
import { pageHeader, card, statusBadge } from './common.js';

export const title = fa.quizAi.title;

const field = (id, label, control) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), control);
const select = (id, options, selected) => h('select', { id, class: 'field__input' }, options.map(([v, t]) => h('option', { value: v, selected: v === selected }, t)));

function copyButton(label, source) {
  const button = h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
    try { await navigator.clipboard.writeText(source.value); button.textContent = fa.quizAi.copied; } catch { source.focus(); source.select(); button.textContent = fa.quizAi.copyByHand; }
  } }, label);
  return button;
}

export async function render({ go }) {
  const t = fa.quizAi;
  const info = await quizApi.aiInfo();
  const admin = auth.get().user?.role === 'admin';

  const topic = h('input', { id: 'ai-topic', class: 'field__input', maxlength: 100, dir: 'auto' });
  const count = h('input', { id: 'ai-count', class: 'field__input', type: 'number', min: 1, max: info.maxQuestions, value: 10 });
  const level = select('ai-level', Object.entries(t.prompt.levels), 'medium');
  const language = select('ai-language', Object.entries(t.prompt.languages), 'fa');
  const boxes = TYPES.map((type) => h('input', { type: 'checkbox', value: type, checked: type === 'multiple_choice' }));
  const prompt = h('textarea', { id: 'ai-prompt', class: 'field__input', rows: 10, readonly: true, dir: 'auto' });
  const promptBox = h('div', { class: 'stack', hidden: true }, field('ai-prompt', t.promptLabel, prompt), copyButton(t.copyPrompt, prompt));
  const makePrompt = (event) => {
    event.preventDefault();
    const types = boxes.filter((b) => b.checked).map((b) => b.value);
    const subject = topic.value.trim();
    if (!subject || !types.length) { (subject ? boxes[0] : topic).focus(); return; }
    const wanted = Math.min(info.maxQuestions, Math.max(1, Number(count.value) || 10));
    prompt.value = buildPrompt({ topic: subject, count: wanted, level: level.value, language: language.value, types }, t.prompt);
    promptBox.hidden = false;
  };

  const paste = h('textarea', { id: 'ai-paste', class: 'field__input', rows: 8, dir: 'auto', maxlength: info.maxBytes });
  const output = h('div', { class: 'stack', role: 'region', 'aria-live': 'polite' });
  const fail = (error) => replaceChildrenOf(output, h('p', { class: 'alert alert--error', role: 'alert' }, messageFor(error)));

  const showProblems = (problems) => {
    const found = problems.map((e) => errorLine(e, t, faNumber));
    const repair = h('textarea', { id: 'ai-repair', class: 'field__input', rows: 5, readonly: true, dir: 'auto' });
    repair.value = repairPrompt(found, t);
    replaceChildrenOf(output, h('div', { class: 'alert alert--error', role: 'alert' }, h('p', { class: 'alert__title' }, t.problems), h('ul', {}, found.map((l) => h('li', { dir: 'auto' }, l)))),
      field('ai-repair', t.repairLabel, repair), copyButton(t.copyRepair, repair));
  };

  const showPreview = (quiz) => {
    const name = h('input', { id: 'ai-title', class: 'field__input', maxlength: 200, value: quiz.title, dir: 'auto' });
    const rows = quiz.questions.map((q, i) => {
      const text = h('textarea', { id: `ai-q-${i}`, class: 'field__input', rows: 2, dir: 'auto' });
      text.value = q.text;
      const truth = q.type === 'true_false' ? select(`ai-t-${i}`, [['true', fa.quiz.trueText], ['false', fa.quiz.falseText]], String(q.answer)) : null;
      const entries = q.type === 'true_false' ? null : h('textarea', { id: `ai-e-${i}`, class: 'field__input', rows: 4, dir: 'auto' });
      if (entries) { entries.value = entriesOf(q); }
      const keep = h('input', { type: 'checkbox', checked: true });
      const node = card([
        h('div', { class: 'card__topline' }, statusBadge(`${t.question} ${faNumber(i + 1)}`), statusBadge(t.types[q.type] ?? t.shortAnswer, 'info')),
        field(`ai-q-${i}`, t.questionText, text),
        truth ? field(`ai-t-${i}`, t.rightAnswer, truth) : field(`ai-e-${i}`, t.entries[q.type] ?? t.entries.fill_blank, entries),
        q.explanation ? h('p', { class: 'meta', dir: 'auto' }, `${fa.quiz.explanationLabel}: ${q.explanation}`) : null,
        q.hint ? h('p', { class: 'meta', dir: 'auto' }, `${fa.quiz.hintLabel}: ${q.hint}`) : null,
        h('label', { class: 'check' }, keep, h('span', {}, t.include)),
      ]);
      return { node, keep, value: () => withEntries(q, text.value.trim(), entries?.value ?? '', truth?.value === 'true') };
    });
    const publish = admin ? h('input', { type: 'checkbox', checked: true }) : null;
    const status = h('div', { role: 'status' });
    const save = h('button', { type: 'button', class: 'btn', onClick: async () => {
      save.disabled = true;
      replaceChildrenOf(status);
      const edited = { ...quiz, title: name.value.trim(), questions: rows.filter((r) => r.keep.checked).map((r) => r.value()) };
      try {
        const checked = await quizApi.aiCheck(JSON.stringify(edited));
        if (!checked.valid) {
          replaceChildrenOf(status, h('div', { class: 'alert alert--error' }, h('ul', {}, checked.errors.map((e) => h('li', {}, errorLine(e, t, faNumber))))));
          save.disabled = false;
          return;
        }
        const done = await quizApi.aiSave(publish ? { quiz: checked.quiz, publish: publish.checked } : { quiz: checked.quiz });
        const access = done.access === 'official' ? t.saved[done.status] : t.saved[done.access];
        replaceChildrenOf(output, h('div', { class: 'alert alert--ok', role: 'status' }, h('p', { class: 'alert__title' }, access), done.reason ? h('p', {}, t.reasons[done.reason] ?? '') : null),
          done.status === 'published' ? h('button', { type: 'button', class: 'btn', onClick: () => go(`/quizzes/${done.quizId}`) }, fa.quiz.openQuiz) : h('a', { href: '#/admin/quizzes' }, t.toDrafts));
      } catch (error) {
        replaceChildrenOf(status, h('p', { class: 'alert alert--error', role: 'alert' }, messageFor(error)));
        save.disabled = false;
      }
    } }, t.save);
    replaceChildrenOf(output, h('h2', {}, `${t.preview} (${faNumber(quiz.questions.length)})`), h('p', { class: 'meta' }, t.previewHelp), field('ai-title', t.quizTitle, name),
      ...rows.map((r) => r.node), publish ? h('label', { class: 'check' }, publish, h('span', {}, t.publishNow)) : h('p', { class: 'alert' }, t.visibility[info.publishing]), status, save);
  };

  const check = h('button', { type: 'button', class: 'btn', onClick: async () => {
    if (!paste.value.trim()) { paste.focus(); return; }
    check.disabled = true;
    try {
      const result = await quizApi.aiCheck(paste.value);
      if (result.valid) { showPreview(result.quiz); } else { showProblems(result.errors); }
    } catch (error) { fail(error); } finally { check.disabled = false; }
  } }, t.check);

  return h('div', { class: 'student-page stack' },
    pageHeader(title, t.intro),
    h('div', { class: 'alert alert--warn' }, h('p', {}, t.warning), h('details', {}, h('summary', {}, t.keptShort), h('p', {}, t.kept))),
    h('form', { class: 'sheet sheet--wide stack', onSubmit: makePrompt },
      h('h2', {}, t.step1),
      field('ai-topic', t.topic, topic), field('ai-count', t.count, count), field('ai-level', t.level, level), field('ai-language', t.language, language),
      h('fieldset', { class: 'stack' }, h('legend', { class: 'field__label' }, t.typesLabel), TYPES.map((type, i) => h('label', { class: 'check' }, boxes[i], h('span', {}, t.types[type])))),
      h('button', { type: 'submit', class: 'btn' }, t.makePrompt), promptBox),
    h('section', { class: 'sheet sheet--wide stack' }, h('h2', {}, t.step2), field('ai-paste', admin ? t.pasteAdmin : t.paste, paste), check),
    output);
}

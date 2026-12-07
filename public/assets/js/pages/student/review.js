// Mistake notebook and flashcards ("I know it" / "again").
import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDate } from '../../core/format.js';
import { reviewApi } from '../../api/review.js';
import { academicApi } from '../../api/academic.js';
import { emptyState } from '../../ui/feedback.js';
import { messageFor } from '../../core/errors.js';
import { speakButton } from '../../ui/speak.js';
import { pageHeader, card, statusBadge } from './common.js';

export const title = fa.review.title;

const word = (question, text) => (question.type === 'true_false' ? (text === 'True' ? fa.quiz.trueText : fa.quiz.falseText) : text);

function player(cards, go) {
  const t = fa.review;
  const root = h('div', { class: 'student-page stack' });
  let index = 0; let known = 0; let open = false; let failure = null;
  const draw = () => {
    if (index >= cards.length) {
      replaceChildrenOf(root, pageHeader(t.cards, ''), h('div', { class: 'alert alert--ok', role: 'status' }, h('p', {}, `${t.finished} ${faNumber(known)} / ${faNumber(cards.length)}`)),
        h('button', { type: 'button', class: 'btn', onClick: () => go('/review') }, t.back));
      return;
    }
    const c = cards[index];
    const rate = async (knows) => {
      failure = null;
      try { await reviewApi.answer(c.questionId, knows); } catch (error) { failure = messageFor(error); draw(); return; }
      if (knows) { known += 1; }
      index += 1; open = false; draw();
    };
    replaceChildrenOf(root,
      pageHeader(t.cards, `${faNumber(index + 1)} ${fa.quiz.of} ${faNumber(cards.length)}`),
      card([
        h('p', { class: 'meta', dir: 'auto' }, c.quizTitle),
        h('h2', { dir: 'auto' }, c.prompt, ' ', speakButton(c.prompt, c.language)),
        c.choices.length ? h('ul', {}, c.choices.map((x) => h('li', { dir: 'auto' }, x, ' ', speakButton(x, c.language)))) : null,
        open ? h('div', { class: 'alert alert--ok' },
          h('p', { class: 'alert__title' }, fa.quiz.correctOption),
          h('ul', {}, c.answer.map((x) => h('li', { dir: 'auto' }, word(c, x)))),
          c.explanation ? h('p', { dir: 'auto' }, c.explanation) : null) : null,
      ], 'card--ribbon'),
      failure ? h('p', { class: 'alert alert--error', role: 'alert' }, failure) : null,
      h('div', { class: 'row' }, open ? h('div', { class: 'quiz-actions' },
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => rate(false) }, t.again),
        h('button', { type: 'button', class: 'btn', onClick: () => rate(true) }, t.known))
        : h('button', { type: 'button', class: 'btn', onClick: () => { open = true; draw(); root.querySelector('.quiz-actions button')?.focus(); } }, t.show),
      h('button', { type: 'button', class: 'link-button', onClick: () => go('/review') }, t.back)));
  };
  draw();
  return root;
}

export async function render({ query, go }) {
  const t = fa.review;
  if (query.scope) {
    const { cards } = await reviewApi.deck({ scope: query.scope, quizId: query.quizId, subjectId: query.subjectId });
    if (cards.length) { return player(cards, go); }
    return h('div', { class: 'student-page stack' }, pageHeader(t.cards, ''), emptyState({ title: query.scope === 'quiz' ? t.noQuizCards : t.nothingDue, inline: true }),
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/review') }, t.back));
  }
  const [{ review }, { cards }, { subjects }] = await Promise.all([reviewApi.today(), reviewApi.deck({ scope: 'all', subjectId: query.subjectId }), academicApi.subjects()]);
  if (!review.available) { return h('div', { class: 'student-page stack' }, pageHeader(title, t.intro), emptyState({ title: t.unavailable, inline: true })); }
  const enabled = h('input', { type: 'checkbox', checked: review.enabled });
  const cap = h('input', { id: 'review-cap', class: 'field__input', type: 'number', min: 5, max: 100, value: review.dailyCap });
  const status = h('p', { class: 'meta', role: 'status' });
  const filter = h('select', { id: 'review-subject', class: 'field__input', onChange: (e) => go('/review', e.currentTarget.value ? { subjectId: e.currentTarget.value } : {}) },
    h('option', { value: '' }, t.allSubjects), subjects.map((s) => h('option', { value: s.id, selected: s.id === query.subjectId }, s.name)));
  return h('div', { class: 'student-page stack' },
    pageHeader(title, t.intro),
    card([
      h('p', {}, `${t.dueNow}: ${faNumber(review.due)} · ${t.inNotebook}: ${faNumber(review.total)}`),
      h('div', { class: 'row' },
        h('button', { type: 'button', class: 'btn', disabled: !review.due, onClick: () => go('/review', { scope: 'due' }) }, t.startDue),
        h('button', { type: 'button', class: 'btn btn--quiet', disabled: !cards.length, onClick: () => go('/review', { scope: 'all', ...(query.subjectId ? { subjectId: query.subjectId } : {}) }) }, t.practise)),
    ], 'card--ribbon'),
    h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'review-subject' }, fa.academic.subjectLabel), filter),
    cards.length ? h('div', { class: 'card-grid' }, cards.map((c) => {
      const node = card([
        h('div', { class: 'card__topline' }, c.topic ? statusBadge(c.topic, 'info') : null, c.dueAt ? statusBadge(`${t.due}: ${formatDate(c.dueAt)}`) : null),
        h('h3', { dir: 'auto' }, c.prompt),
        h('p', { class: 'meta', dir: 'auto' }, c.quizTitle),
        h('button', { type: 'button', class: 'link-button', onClick: async () => { try { await reviewApi.remove(c.questionId); node.remove(); } catch (error) { status.textContent = messageFor(error); } } }, t.remove),
      ]);
      return node;
    })) : emptyState({ title: t.empty, inline: true }),
    h('form', { class: 'sheet stack', onSubmit: async (e) => {
      e.preventDefault();
      try { await reviewApi.settings({ enabled: enabled.checked, dailyCap: Number(cap.value) }); status.textContent = t.saved; } catch (error) { status.textContent = messageFor(error); }
    } },
    h('h2', {}, t.settings),
    h('label', { class: 'check' }, enabled, h('span', {}, t.enabled)),
    h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'review-cap' }, t.cap), cap),
    h('button', { type: 'submit', class: 'btn btn--quiet' }, fa.workspace.save), status),
    h('details', { class: 'transparency' }, h('summary', {}, h('span', {}, t.recordShort), ' ', h('span', { class: 'transparency__more' }, fa.academic.detail)), h('p', {}, t.recordDetail)),
  );
}

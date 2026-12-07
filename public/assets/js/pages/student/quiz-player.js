import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { quizApi } from '../../api/quiz.js';
import { statusBadge } from './common.js';
import { optionText } from './quiz-common.js';
import { matchingAnswer, orderingAnswer } from './question-types.js';
import { speakButton } from '../../ui/speak.js';
import { faNumber } from '../../core/format.js';
import { messageFor } from '../../core/errors.js';
import { transparency } from '../../ui/auth-layout.js';
import { confirmDialog } from '../../ui/feedback.js';

export const title = fa.quiz.title;

function questionAnswer(question, current, onChange, language) {
  if (question.type === 'matching') { return matchingAnswer(question, current, onChange, language); }
  if (question.type === 'ordering') { return orderingAnswer(question, current, onChange); }
  if (question.type === 'short_answer' || question.type === 'fill_blank') {
    return h('div', { class: 'field' },
      h('label', { class: 'field__label', for: `answer-${question.id}` }, question.type === 'fill_blank' ? fa.quiz.fillBlank : fa.quiz.shortAnswer),
      h('input', {
        id: `answer-${question.id}`, class: 'field__input', type: 'text', dir: 'auto',
        value: current?.text ?? '', autocomplete: 'off',
        onChange: (event) => onChange({ text: event.currentTarget.value }),
      }),
    );
  }
  const multiple = question.type === 'multiple_choice';
  const selected = new Set(current?.optionIds ?? []);
  return h('fieldset', { class: 'quiz-options' },
    h('legend', { class: 'field__label' }, multiple ? fa.quiz.chooseMany : fa.quiz.chooseOne),
    question.options.map((option) => h('label', { class: 'quiz-option' },
      h('input', {
        id: `option-${option.id}`,
        type: multiple ? 'checkbox' : 'radio',
        name: `question-${question.id}`,
        value: option.id,
        checked: selected.has(option.id),
        onChange: (event) => {
          if (multiple) {
            if (event.currentTarget.checked) selected.add(option.id); else selected.delete(option.id);
            onChange({ optionIds: [...selected] });
          } else {
            onChange({ optionIds: [option.id] });
          }
        },
      }),
      h('span', { dir: 'auto' }, optionText(question, option)),
    )),
  );
}

function formatTimer(seconds) {
  if (seconds === null || seconds === undefined) return fa.quiz.noLimit;
  const safe = Math.max(0, seconds);
  return `${faNumber(Math.floor(safe / 60), { minimumIntegerDigits: 2 })}:${faNumber(safe % 60, { minimumIntegerDigits: 2 })}`;
}

export async function render({ params, go }) {
  const { attempt } = await quizApi.attempt(params.id);
  if (attempt.status !== 'in_progress') {
    go(`/attempts/${params.id}/result`);
    return h('div');
  }

  let state = {
    attempt,
    index: 0,
    answers: { ...(attempt.answers ?? {}) },
    saving: false,
    saved: false,
    submitting: false,
    failure: null,
  };

  const root = h('div', { class: 'student-page stack quiz-player' });
  let timerId = null;

  // Time on screen per question (research data, never used for scoring): counted only while the question is shown and the tab is
  // visible. Each save sends what was counted for that question since its last successful save.
  const seen = { id: null, since: null };
  const pendingMs = {};
  const pause = () => {
    if (seen.id !== null && seen.since !== null) {
      pendingMs[seen.id] = (pendingMs[seen.id] ?? 0) + (performance.now() - seen.since);
      seen.since = null;
    }
  };
  const resume = () => {
    if (seen.id !== null && seen.since === null && document.visibilityState === 'visible') seen.since = performance.now();
  };
  const showQuestion = (id) => {
    if (seen.id !== id) { pause(); seen.id = id; }
    resume();
  };
  const onVisibility = () => { if (document.visibilityState === 'visible') resume(); else pause(); };
  document.addEventListener('visibilitychange', onVisibility);
  const stop = () => { clearInterval(timerId); document.removeEventListener('visibilitychange', onVisibility); };

  const answered = (a) => Boolean(a) && ((a.optionIds?.length ?? 0) > 0 || (a.order?.length ?? 0) > 0 || Object.keys(a.matches ?? {}).length > 0 || String(a.text ?? '').trim() !== '');

  const renderView = () => {
    const focused = document.activeElement?.id;   // the view is rebuilt: keyboard users must stay on the control they used
    const q = state.attempt.questions[state.index];
    const answeredCount = Object.values(state.answers).filter(answered).length;
    const total = state.attempt.questions.length;
    showQuestion(q.id);

    const save = async (answer) => {
      state.answers[q.id] = answer;
      state.saving = true;
      state.failure = null;
      pause();
      const visibleMs = Math.round(pendingMs[q.id] ?? 0);
      resume();
      renderView();
      try {
        await quizApi.saveAnswer(state.attempt.attemptId, q.id, answer, visibleMs);
        pendingMs[q.id] = Math.max(0, (pendingMs[q.id] ?? 0) - visibleMs);
      } catch (error) {
        state.saving = false;
        state.failure = { text: `${fa.quiz.saveFailed} ${messageFor(error)}`, retry: () => save(answer) };
        renderView();
        return;
      }
      state.saving = false;
      state.saved = true;
      renderView();
    };

    const question = h('section', { class: 'quiz-question card card--ribbon', 'aria-labelledby': 'quiz-question-title' },
      h('div', { class: 'card__topline' },
        statusBadge(`${fa.quiz.question} ${faNumber(state.index + 1)} ${fa.quiz.of} ${faNumber(total)}`, 'info'),
        q.points ? statusBadge(`${faNumber(q.points)} ${fa.quiz.score}`) : null,
      ),
      h('h1', { id: 'quiz-question-title', class: 'quiz-question__prompt', dir: 'auto' }, q.prompt),
      speakButton(q.prompt, state.attempt.language),
      questionAnswer(q, state.answers[q.id], save, state.attempt.language),
      q.hint ? h('details', { class: 'transparency' }, h('summary', {}, fa.quiz.hintShow), h('p', { dir: 'auto' }, q.hint)) : null,
    );

    const segments = h('div', { class: 'segments', 'aria-hidden': 'true' }, state.attempt.questions.map((item, i) =>
      h('span', { class: i === state.index ? 'segments__current' : answered(state.answers[item.id]) ? 'segments__done' : '' })));

    const nav = h('nav', { class: 'quiz-question-nav', 'aria-label': fa.quiz.quizNavigation },
      ...state.attempt.questions.map((item, i) => h('button', {
        type: 'button',
        id: `jump-${item.id}`,
        class: `quiz-question-nav__item ${i === state.index ? 'quiz-question-nav__item--active' : answered(state.answers[item.id]) ? 'quiz-question-nav__item--done' : ''}`,
        'aria-label': `${fa.quiz.question} ${i + 1}: ${answered(state.answers[item.id]) ? fa.quiz.answered : fa.quiz.unanswered}`,
        'aria-current': i === state.index ? 'step' : null,
        onClick: () => { state.index = i; renderView(); },
      }, faNumber(i + 1))),
    );

    const actions = h('div', { class: 'quiz-actions' },
      h('button', { type: 'button', id: 'quiz-previous', class: 'btn btn--quiet', disabled: state.index === 0, onClick: () => { state.index -= 1; renderView(); } }, fa.quiz.previous),
      state.index < total - 1
        ? h('button', { type: 'button', id: 'quiz-next', class: 'btn', onClick: () => { state.index += 1; renderView(); } }, fa.quiz.next)
        : h('button', { type: 'button', id: 'quiz-submit', class: 'btn btn--accent', disabled: state.submitting, onClick: async () => {
            if (!await confirmDialog({ title: fa.quiz.submitConfirm })) return;
            state.submitting = true; state.failure = null; renderView();
            try {
              await quizApi.submit(state.attempt.attemptId);
              go(`/attempts/${state.attempt.attemptId}/result`);
            } catch (error) {
              state.submitting = false;
              state.failure = { text: `${fa.quiz.submitFailed} ${messageFor(error)}` };
              renderView();
            }
          } }, state.submitting ? fa.auth.busy : fa.quiz.submit),
    );

    const progress = h('div', { class: 'quiz-progress' },
      h('div', { class: 'quiz-progress__meta' },
        h('strong', {}, `${faNumber(answeredCount)} / ${faNumber(total)}`),
        h('span', {}, fa.quiz.answered),
        h('span', { class: 'meta', role: 'status' }, state.saving ? fa.quiz.saving : state.saved ? `✓ ${fa.quiz.saved}` : fa.quiz.autosave),
      ),
      h('div', { class: 'quiz-timer', role: 'timer' },
        h('span', {}, fa.quiz.timeRemaining),
        h('strong', { id: 'quiz-time' }, formatTimer(state.attempt.remainingSeconds)),
      ),
      segments,
    );

    replaceChildrenOf(root,
      progress,
      state.failure ? h('div', { class: 'alert alert--error', role: 'alert' }, h('p', {}, state.failure.text),
        state.failure.retry ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: state.failure.retry }, fa.common.retry) : null) : null,
      question,
      nav,
      actions,
      transparency(),
      h('button', {
        type: 'button', class: 'link-button',
        onClick: async () => {
          if (!await confirmDialog({ title: fa.quiz.abandonConfirm, danger: true })) return;
          await quizApi.abandon(state.attempt.attemptId);
          go(`/quizzes/${state.attempt.quizId}`);
        },
      }, fa.quiz.abandon),
    );
    if (focused) { root.querySelector(`#${CSS.escape(focused)}`)?.focus({ preventScroll: true }); }
  };

  const tick = () => {
    if (!root.isConnected) { stop(); return; }
    if (state.attempt.remainingSeconds === null) return;
    state.attempt.remainingSeconds = Math.max(0, state.attempt.remainingSeconds - 1);
    const el = root.querySelector('#quiz-time');
    if (el) el.textContent = formatTimer(state.attempt.remainingSeconds);
    if (state.attempt.remainingSeconds === 0) {
      stop();
      quizApi.submit(state.attempt.attemptId).then(() => {
        go(`/attempts/${state.attempt.attemptId}/result`);
      }).catch(() => {});
    }
    if (!root.isConnected) { stop(); }
  };

  renderView();
  timerId = window.setInterval(tick, 1000);
  root.addEventListener('remove', stop, { once: true });
  return root;
}

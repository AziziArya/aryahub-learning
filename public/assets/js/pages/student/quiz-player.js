import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { quizApi } from '../../api/quiz.js';
import { pageHeader, card, statusBadge } from './common.js';

export const title = fa.quiz.title;

function questionAnswer(question, current, onChange) {
  if (question.type === 'short_answer') {
    return h('div', { class: 'field' },
      h('label', { class: 'field__label', for: `answer-${question.id}` }, fa.quiz.shortAnswer),
      h('input', {
        id: `answer-${question.id}`, class: 'field__input', type: 'text',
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
      h('span', {}, option.text),
    )),
  );
}

function formatTimer(seconds) {
  if (seconds === null || seconds === undefined) return fa.quiz.noLimit;
  const safe = Math.max(0, seconds);
  return `${String(Math.floor(safe / 60)).padStart(2, '0')}:${String(safe % 60).padStart(2, '0')}`;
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
    submitting: false,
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

  const renderView = () => {
    const q = state.attempt.questions[state.index];
    const answeredCount = Object.keys(state.answers).filter((key) => {
      const a = state.answers[key];
      return a && ((a.optionIds?.length ?? 0) > 0 || String(a.text ?? '').trim() !== '');
    }).length;
    const total = state.attempt.questions.length;
    showQuestion(q.id);

    const save = async (answer) => {
      state.answers[q.id] = answer;
      state.saving = true;
      pause();
      const visibleMs = Math.round(pendingMs[q.id] ?? 0);
      resume();
      renderView();
      try {
        await quizApi.saveAnswer(state.attempt.attemptId, q.id, answer, visibleMs);
        pendingMs[q.id] = Math.max(0, (pendingMs[q.id] ?? 0) - visibleMs);
      } catch (error) {
        state.saving = false;
        renderView();
        throw error;
      }
      state.saving = false;
      renderView();
    };

    const question = h('section', { class: 'quiz-question card', 'aria-labelledby': 'quiz-question-title' },
      h('div', { class: 'card__topline' },
        statusBadge(`${fa.quiz.question} ${state.index + 1} ${fa.quiz.of} ${total}`, 'info'),
        q.points ? statusBadge(`${q.points} ${fa.quiz.score}`) : null,
      ),
      h('h2', { id: 'quiz-question-title' }, q.prompt),
      questionAnswer(q, state.answers[q.id], save),
    );

    const nav = h('nav', { class: 'quiz-question-nav', 'aria-label': fa.quiz.quizNavigation },
      ...state.attempt.questions.map((item, i) => h('button', {
        type: 'button',
        class: `quiz-question-nav__item ${i === state.index ? 'quiz-question-nav__item--active' : ''}`,
        'aria-label': `${fa.quiz.question} ${i + 1}`,
        'aria-current': i === state.index ? 'step' : null,
        onClick: () => { state.index = i; renderView(); },
      }, String(i + 1))),
    );

    const actions = h('div', { class: 'quiz-actions' },
      h('button', { type: 'button', class: 'btn btn--quiet', disabled: state.index === 0, onClick: () => { state.index -= 1; renderView(); } }, fa.quiz.previous),
      state.index < total - 1
        ? h('button', { type: 'button', class: 'btn', onClick: () => { state.index += 1; renderView(); } }, fa.quiz.next)
        : h('button', { type: 'button', class: 'btn', disabled: state.submitting, onClick: async () => {
            if (!window.confirm(fa.quiz.submitConfirm)) return;
            state.submitting = true; renderView();
            try {
              await quizApi.submit(state.attempt.attemptId);
              go(`/attempts/${state.attempt.attemptId}/result`);
            } catch (error) {
              state.submitting = false; renderView();
              throw error;
            }
          } }, state.submitting ? fa.auth.busy : fa.quiz.submit),
    );

    const progress = h('div', { class: 'quiz-progress' },
      h('div', { class: 'quiz-progress__meta' },
        h('strong', {}, `${answeredCount} / ${total}`),
        h('span', {}, state.saving ? fa.common.loading : fa.quiz.answered),
      ),
      h('div', { class: 'quiz-timer', role: 'timer', 'aria-live': 'polite' },
        h('span', {}, fa.quiz.timeRemaining),
        h('strong', { id: 'quiz-time' }, formatTimer(state.attempt.remainingSeconds)),
      ),
    );

    replaceChildrenOf(root,
      pageHeader(fa.quiz.title),
      progress,
      question,
      nav,
      actions,
      h('button', {
        type: 'button', class: 'link-button',
        onClick: async () => {
          if (!window.confirm(fa.quiz.abandonConfirm)) return;
          await quizApi.abandon(state.attempt.attemptId);
          go(`/quizzes/${state.attempt.quizId}`);
        },
      }, fa.quiz.abandon),
    );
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

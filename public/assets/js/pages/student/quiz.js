import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { quizApi } from '../../api/quiz.js';
import { pageHeader, card, statusBadge, suggestLink } from './common.js';

export const title = fa.quiz.title;

function fmtLimit(seconds) {
  if (seconds === null || seconds === undefined) return fa.quiz.noLimit;
  const minutes = Math.ceil(Number(seconds) / 60);
  return `${minutes} ${fa.academic.minutes}`;
}

export async function render({ params, go }) {
  const { quiz } = await quizApi.detail(params.id);
  const typeLabel = quiz.type === 'community' ? fa.quiz.community : fa.quiz.official;
  const canStart = quiz.openAttemptId || quiz.attemptsRemaining === null || quiz.attemptsRemaining > 0;
  return h('div', { class: 'student-page stack' },
    h('button', { type: 'button', class: 'link-button back-link', onClick: () => go('/quizzes') }, `‹ ${fa.quiz.listTitle}`),
    pageHeader(quiz.title, quiz.description ?? ''),
    suggestLink('quiz', quiz.id, go),
    card([
      h('div', { class: 'card__topline' },
        statusBadge(typeLabel, 'info'),
        quiz.difficulty ? statusBadge(fa.quiz.difficulty[quiz.difficulty] ?? quiz.difficulty) : null,
      ),
      h('dl', { class: 'meta-list' },
        h('div', {}, h('dt', {}, fa.quiz.questions), h('dd', {}, String(quiz.questionCount))),
        h('div', {}, h('dt', {}, fa.academic.duration), h('dd', {}, fmtLimit(quiz.timeLimitSeconds))),
        quiz.maxAttempts !== null ? h('div', {}, h('dt', {}, fa.quiz.attemptsLeft), h('dd', {}, `${quiz.attemptsUsed} / ${quiz.maxAttempts}`)) : null,
        quiz.passingPercentage !== null ? h('div', {}, h('dt', {}, fa.quiz.percentage), h('dd', {}, `${quiz.passingPercentage}٪`)) : null,
      ),
      h('div', { class: 'row' },
        quiz.openAttemptId
          ? h('button', { type: 'button', class: 'btn', onClick: () => go(`/attempts/${quiz.openAttemptId}`) }, fa.quiz.continue)
          : canStart
            ? h('button', { type: 'button', class: 'btn', onClick: async (e) => {
                e.currentTarget.disabled = true;
                try {
                  const { attempt } = await quizApi.start(quiz.id);
                  go(`/attempts/${attempt.attemptId}`);
                } catch (error) {
                  e.currentTarget.disabled = false;
                  throw error;
                }
              } }, fa.quiz.start)
            : h('span', { class: 'badge badge--bad' }, fa.quiz.attemptsRemaining === 0 ? fa.quiz.noAttemptsLeft : fa.errors.GENERIC),
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(`/quizzes/${quiz.id}/history`) }, fa.quiz.historyTitle),
      ),
    ]),
  );
}

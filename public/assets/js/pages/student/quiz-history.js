import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { quizApi } from '../../api/quiz.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge } from './common.js';
import { formatDateTime, faNumber } from '../../core/format.js';

export const title = fa.quiz.historyTitle;

function status(item) {
  const map = {
    submitted: [fa.quiz.submitted, 'ok'],
    in_progress: [fa.quiz.inProgress, 'warn'],
    abandoned: [fa.quiz.abandoned, 'bad'],
  };
  return map[item.status] ?? [item.status, ''];
}

export async function render({ params, go }) {
  const { attempts } = await quizApi.history(params.id);
  return h('div', { class: 'student-page stack' },
    h('button', { type: 'button', class: 'link-button back-link', onClick: () => go(`/quizzes/${params.id}`) }, `‹ ${fa.quiz.backToQuiz}`),
    pageHeader(title),
    attempts.length
      ? h('div', { class: 'card-grid' }, attempts.map((item) => {
          const [label, kind] = status(item);
          return card([
            h('div', { class: 'card__topline' }, statusBadge(label, kind)),
            h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(item.startedAt))),
            item.percentage !== null ? h('p', {}, `${fa.quiz.percentage}: ${faNumber(item.percentage, { maximumFractionDigits: 1 })}٪`) : null,
            item.score !== null ? h('p', {}, `${fa.quiz.score}: ${faNumber(item.score, { maximumFractionDigits: 1 })} / ${faNumber(item.maxScore, { maximumFractionDigits: 1 })}`) : null,
            item.status === 'submitted'
              ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(`/attempts/${item.attemptId}/result`) }, fa.quiz.showReview)
              : item.status === 'in_progress'
                ? h('button', { type: 'button', class: 'btn', onClick: () => go(`/attempts/${item.attemptId}`) }, fa.quiz.continue)
                : null,
          ]);
        }))
      : emptyState({ title: fa.quiz.noHistory, inline: true }),
  );
}

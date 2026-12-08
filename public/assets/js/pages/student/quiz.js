import { h, replaceChildrenOf } from '../../core/dom.js';
import { promptDialog } from '../../ui/feedback.js';
import { messageFor } from '../../core/errors.js';
import { fa } from '../../core/fa.js';
import { quizApi } from '../../api/quiz.js';
import { isAdmin } from '../../core/auth.js';
import { pageHeader, card, statusBadge, suggestLink } from './common.js';
import { faNumber } from '../../core/format.js';

export const title = fa.quiz.title;

function fmtLimit(seconds) {
  if (seconds === null || seconds === undefined) return fa.quiz.noLimit;
  const minutes = Math.ceil(Number(seconds) / 60);
  return `${faNumber(minutes)} ${fa.academic.minutes}`;
}

function reportButton(id) {
  const box = h('div', { role: 'status' });
  box.append(h('button', { type: 'button', class: 'link-button', onClick: async () => {
    const reason = await promptDialog({ title: fa.quiz.report, label: fa.quiz.reportReason, confirm: fa.quiz.reportSend, maxlength: 200 });
    if (!reason) { return; }
    try { await quizApi.report(id, reason); replaceChildrenOf(box, h('p', { class: 'alert alert--ok' }, fa.quiz.reported)); }
    catch (error) { box.append(h('p', { class: 'alert alert--error' }, messageFor(error))); }
  } }, fa.quiz.report));
  return box;
}

// The link only opens the quiz for someone signed in who may already see it.
function shareButton(quizId) {
  const status = h('p', { class: 'meta', role: 'status' });
  const link = `${window.location.href.split('#')[0]}#/quizzes/${quizId}`;
  return h('span', {}, h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
    try { await navigator.clipboard.writeText(link); status.textContent = fa.share.copied; } catch { status.replaceChildren(`${fa.share.manual} `, h('bdi', { dir: 'ltr' }, link)); }
  } }, fa.share.button), status);
}

export async function render({ params, go }) {
  const { quiz } = await quizApi.detail(params.id);
  const typeLabel = quiz.type === 'community' ? fa.quiz.community : fa.quiz.official;
  const canStart = quiz.openAttemptId || quiz.attemptsRemaining === null || quiz.attemptsRemaining > 0;
  return h('div', { class: 'student-page stack' },
    h('button', { type: 'button', class: 'link-button back-link', onClick: () => go('/quizzes') }, `‹ ${fa.quiz.listTitle}`),
    pageHeader(quiz.title, quiz.description ?? ''),
    suggestLink('quiz', quiz.id, go),
    quiz.type === 'community' && !quiz.own ? reportButton(quiz.id) : null,
    card([
      h('div', { class: 'card__topline' },
        statusBadge(typeLabel, 'info'),
        quiz.difficulty ? statusBadge(fa.quiz.difficulty[quiz.difficulty] ?? quiz.difficulty) : null,
      ),
      h('dl', { class: 'meta-list' },
        h('div', {}, h('dt', {}, fa.quiz.questions), h('dd', {}, faNumber(quiz.questionCount))),
        h('div', {}, h('dt', {}, fa.academic.duration), h('dd', {}, fmtLimit(quiz.timeLimitSeconds))),
        quiz.maxAttempts !== null ? h('div', {}, h('dt', {}, fa.quiz.attemptsLeft), h('dd', {}, `${faNumber(quiz.attemptsUsed)} / ${faNumber(quiz.maxAttempts)}`)) : null,
        quiz.passingPercentage !== null ? h('div', {}, h('dt', {}, fa.quiz.percentage), h('dd', {}, `${faNumber(quiz.passingPercentage, { maximumFractionDigits: 1 })}٪`)) : null,
      ),
      h('div', { class: 'row' },
        isAdmin()
          ? h('p', { class: 'meta' }, fa.errors.ADMIN_READ_ONLY)
          : quiz.openAttemptId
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
        quiz.attemptsUsed > 0 || quiz.own ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/review', { scope: 'quiz', quizId: quiz.id }) }, fa.quiz.flashcards) : null,
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(`/quizzes/${quiz.id}/history`) }, fa.quiz.historyTitle),
        shareButton(quiz.id),
      ),
    ]),
  );
}

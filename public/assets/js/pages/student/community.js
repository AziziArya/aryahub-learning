import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { messageFor } from '../../core/errors.js';
import { communityApi } from '../../api/community.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge, sectionHeader } from './common.js';

export const title = fa.community.title;

function publishedCard(q) {
  return card([
    h('div', { class: 'card__topline' }, statusBadge(fa.community.title, 'info'), q.difficulty ? statusBadge(fa.quiz.difficulty[q.difficulty] ?? q.difficulty) : null),
    h('h3', {}, h('a', { href: `#/quizzes/${encodeURIComponent(q.id)}`, dir: 'auto' }, q.title)),
    q.description ? h('p', { dir: 'auto' }, q.description) : null,
    q.ratingAverage != null ? h('p', { class: 'meta' }, `${fa.community.rating}: ${faNumber(q.ratingAverage)} / ${faNumber(5)}`) : null,
  ]);
}

const status = (value) => ({
  draft: [fa.community.draft, ''], pending_review: [fa.community.pending, 'warn'], published: [fa.community.live, 'ok'],
  rejected: [fa.community.rejected, 'bad'], archived: [fa.community.archived, ''],
}[value] ?? [value, '']);

function mineCard(q, refresh) {
  const [label, kind] = status(q.status);
  const error = h('p', { class: 'field__error', role: 'alert', hidden: true });
  const act = (text, call, style = 'btn btn--quiet') => h('button', { class: style, type: 'button', onClick: async () => {
    try { await call(q.id); await refresh(); } catch (e) {
      error.textContent = e.details?.some((d) => d.field === 'questions') ? fa.community.needThree : messageFor(e);
      error.hidden = false;
    }
  } }, text);
  const buttons = [];
  if (q.pendingReviewVersion !== null) { buttons.push(act(fa.community.withdraw, communityApi.withdraw)); }
  else if (q.status !== 'archived' && q.latestVersion && q.liveVersion !== q.latestVersion) { buttons.push(act(fa.community.send, communityApi.submit, 'btn')); }
  if (q.status !== 'archived') { buttons.push(act(fa.community.archive, communityApi.archive)); }
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind)),
    h('h3', { dir: 'auto' }, q.title),
    q.reviewNote ? h('p', { class: 'alert alert--warn', dir: 'auto' }, `${fa.community.note}: ${q.reviewNote}`) : null,
    h('p', { class: 'meta' }, `${fa.community.completions}: ${faNumber(q.metrics?.completions ?? 0)} · ${fa.community.ratings}: ${faNumber(q.metrics?.ratingCount ?? 0)}`),
    buttons.length ? h('div', { class: 'workspace-actions' }, buttons) : null,
    error,
  ]);
}

export async function render() {
  const [publishedResult, mineResult] = await Promise.all([communityApi.published(), communityApi.mine()]);
  const published = publishedResult?.quizzes ?? [];
  const mineHost = h('div', { class: 'card-grid' });
  const showMine = (list) => replaceChildrenOf(mineHost, list.length ? list.map((q) => mineCard(q, refresh)) : emptyState({ title: fa.community.noMine, inline: true }));
  const refresh = async () => showMine((await communityApi.mine()).quizzes);
  showMine(mineResult?.quizzes ?? []);
  return h('div', { class: 'student-page stack' },
    pageHeader(fa.community.title, fa.community.intro),
    card([h('h2', {}, fa.community.create), h('p', {}, fa.community.review), h('a', { class: 'btn', href: '#/community/new' }, fa.community.create)], 'card--ribbon'),
    h('section', { class: 'section' }, sectionHeader(fa.community.mine), mineHost),
    h('section', { class: 'section' }, sectionHeader(fa.community.published),
      published.length ? h('div', { class: 'card-grid' }, published.map(publishedCard)) : emptyState({ title: fa.community.noPublished, inline: true })));
}

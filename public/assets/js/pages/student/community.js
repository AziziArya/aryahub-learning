import { h } from '../../core/dom.js';
import { communityApi } from '../../api/community.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge } from './common.js';

export const title = 'جامعه';

const quizStatus = (s) => ({
  draft: ['پیش‌نویس', ''],
  pending_review: ['در انتظار بررسی', 'warn'],
  published: ['منتشرشده', 'ok'],
  rejected: ['ردشده', 'bad'],
  archived: ['بایگانی‌شده', ''],
}[s] ?? [s, '']);

function link(go, path, text) {
  return h('a', { href: `#${path}`, onClick: (e) => { e.preventDefault(); go(path); } }, text);
}

function publishedCard(q, go) {
  return card([
    h('div', { class: 'card__topline' }, statusBadge('جامعه', 'info'), q.difficulty ? statusBadge(q.difficulty) : null),
    h('h3', {}, link(go, `/quizzes/${q.id}`, q.title)),
    q.description ? h('p', {}, q.description) : null,
    h('div', { class: 'meta-list' },
      q.ratingAverage != null ? h('div', {}, h('dt', {}, 'امتیاز'), h('dd', {}, `${q.ratingAverage}/۵`)) : null,
      q.ratingCount != null ? h('div', {}, h('dt', {}, 'تعداد امتیاز'), h('dd', {}, q.ratingCount)) : null,
    ),
  ]);
}

function mineCard(q, refresh) {
  const [label, kind] = quizStatus(q.status);
  const buttons = [];
  if (q.pendingReviewVersion !== null) {
    buttons.push(h('button', { class: 'btn btn--quiet', type: 'button', onClick: async () => { await communityApi.withdraw(q.id); await refresh(); } }, 'پس‌گرفتن از بررسی'));
  } else if (q.status !== 'archived' && q.latestVersion && q.liveVersion !== q.latestVersion) {
    buttons.push(h('button', { class: 'btn', type: 'button', onClick: async () => { await communityApi.submit(q.id); await refresh(); } }, 'ارسال برای بررسی'));
  }
  if (q.status !== 'archived') {
    buttons.push(h('button', { class: 'btn btn--quiet', type: 'button', onClick: async () => { await communityApi.archive(q.id); await refresh(); } }, 'بایگانی'));
  }
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind)),
    h('h3', {}, q.title),
    q.reviewNote ? h('p', { class: 'alert alert--error' }, `یادداشت بررسی: ${q.reviewNote}`) : null,
    h('p', { class: 'meta' }, `تکمیل‌ها: ${q.metrics?.completions ?? 0} · امتیازها: ${q.metrics?.ratingCount ?? 0}`),
    buttons.length ? h('div', { class: 'workspace-actions' }, buttons) : null,
  ]);
}

export async function render({ go }) {
  const [publishedResult, mineResult] = await Promise.all([communityApi.published(), communityApi.mine()]);
  const published = publishedResult?.quizzes ?? [];
  const mine = mineResult?.quizzes ?? [];
  const refresh = async () => {
    const next = await communityApi.mine();
    const host = document.querySelector('[data-community-mine]');
    if (host) host.replaceChildren(...((next?.quizzes ?? []).map((q) => mineCard(q, refresh))));
  };
  return h('div', { class: 'student-page stack' }, [
    pageHeader('جامعه', 'آزمون‌های ساخته‌شده توسط دانش‌آموزان و وضعیت آزمون‌های خودتان.'),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'آزمون‌های جامعه')),
      published.length ? h('div', { class: 'card-grid' }, published.map((q) => publishedCard(q, go))) : emptyState({ title: 'هنوز آزمون عمومی‌ای وجود ندارد.' }),
    ]),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'آزمون‌های من')),
      mine.length ? h('div', { class: 'card-grid', 'data-community-mine': '' }, mine.map((q) => mineCard(q, refresh))) : emptyState({ title: 'هنوز آزمون جامعه‌ای نساخته‌اید.' }),
    ]),
    h('section', { class: 'section' }, card([
      h('h2', {}, 'ساخت آزمون جامعه'),
      h('p', {}, 'آزمون‌های جامعه قبل از انتشار توسط مدیر بررسی می‌شوند. ساخت و ویرایش تعریف کامل آزمون از API پشتیبانی می‌شود و رابط سازنده در مرحله بعدی تکمیل خواهد شد.'),
    ])),
  ]);
}

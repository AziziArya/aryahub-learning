import { h } from '../../core/dom.js';
import { gamificationApi } from '../../api/gamification.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge } from './common.js';
import { faNumber, formatDateTime } from '../../core/format.js';
import { fa } from '../../core/fa.js';

export const title = 'امتیاز و پیشرفت';

function progressBar(current, target) {
  const pct = target ? Math.min(100, Math.round((current / target) * 100)) : 0;
  return h('div', { class: 'progress-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': String(target), 'aria-valuenow': String(current), vars: { '--progress': `${pct}%` } },
    h('span', {}, `${faNumber(current)} از ${faNumber(target)}`));
}

function overviewCard(g) {
  return card([
    h('p', { class: 'stat-card__label' }, 'XP کل'),
    h('strong', { class: 'stat-card__value' }, faNumber(g.xp)),
    h('p', { class: 'meta' }, `سطح ${faNumber(g.level)} · ${faNumber(g.badgesEarned)} نشان · ${faNumber(g.streak?.current ?? 0)} روز زنجیره فعلی`),
  ], 'stat-card');
}

function badgeCard(b) {
  return card([
    h('div', { class: 'card__topline' }, statusBadge(fa.badges.categories[b.category] ?? b.category), b.earned ? statusBadge('کسب‌شده', 'ok') : statusBadge('در مسیر')),
    h('h3', {}, fa.badges.catalog[b.code]?.name ?? b.name),
    h('p', {}, fa.badges.catalog[b.code]?.description ?? b.description),
    progressBar(b.progress.current, b.progress.target),
    b.awardedAt ? h('p', { class: 'meta' }, `کسب‌شده در ${formatDateTime(b.awardedAt)}`) : null,
  ], 'badge-card');
}

function challengeCard(c, refresh) {
  const phase = c.phase === 'running' ? 'در حال برگزاری' : c.phase === 'upcoming' ? 'به‌زودی' : 'پایان‌یافته';
  const action = c.joined ? statusBadge(c.completed ? 'تکمیل‌شده' : `${c.progress}/${c.target}`, c.completed ? 'ok' : 'info') :
    c.phase === 'running' ? h('button', { class: 'btn', type: 'button', onClick: async () => { await gamificationApi.join(c.id); await refresh(); } }, 'شرکت می‌کنم') :
    statusBadge(phase);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(phase), c.rewardXp ? statusBadge(`+${c.rewardXp} XP`, 'info') : null),
    h('h3', {}, c.title),
    c.description ? h('p', {}, c.description) : null,
    c.joined ? progressBar(c.progress, c.target) : null,
    h('p', { class: 'meta' }, `تا ${formatDateTime(c.endAt)}`),
    action,
  ]);
}

function leaderboardRows(data) {
  return data.entries?.length ? h('ol', { class: 'leaderboard' }, data.entries.map((e) =>
    h('li', { class: e.isMe ? 'leaderboard__me' : '' }, h('span', {}, `#${faNumber(e.rank)}`), h('bdi', {}, e.displayName), h('strong', {}, `${faNumber(e.xp)} XP`))
  )) : emptyState({ title: 'داده‌ای برای رتبه‌بندی وجود ندارد.' });
}

export async function render() {
  const [overview, badges, xp, board, creators, challenges] = await Promise.all([
    gamificationApi.overview(), gamificationApi.badges(), gamificationApi.xp(), gamificationApi.leaderboard(), gamificationApi.creators(), gamificationApi.challenges(),
  ]);
  const g = overview.gamification;
  const refreshChallenges = async () => {
    const next = await gamificationApi.challenges();
    const host = document.querySelector('[data-challenges]');
    if (host) host.replaceChildren(...((next?.challenges ?? []).map((c) => challengeCard(c, refreshChallenges))));
  };
  const earned = badges.badges ?? [];
  const recent = xp.xp ?? [];
  return h('div', { class: 'student-page stack' }, [
    pageHeader('امتیاز و پیشرفت', 'XP، نشان‌ها، زنجیره یادگیری، چالش‌ها و رتبه‌بندی شما.'),
    h('section', { class: 'stats-grid', 'aria-label': 'خلاصه امتیاز' }, overviewCard(g), card([
      h('p', { class: 'stat-card__label' }, 'زنجیره یادگیری'),
      h('strong', { class: 'stat-card__value' }, `${faNumber(g.streak?.current ?? 0)} روز`),
      h('p', { class: 'meta' }, `بهترین: ${faNumber(g.streak?.longest ?? 0)} روز`),
    ], 'stat-card')),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'نشان‌ها')),
      h('p', { class: 'meta' }, fa.badges.intro),
      earned.length ? h('div', { class: 'card-grid' }, earned.map(badgeCard)) : emptyState({ title: 'هنوز نشانی ندارید.' }),
    ]),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'چالش‌ها')),
      challenges.challenges?.length ? h('div', { class: 'card-grid', 'data-challenges': '' }, challenges.challenges.map((c) => challengeCard(c, refreshChallenges))) : emptyState({ title: 'چالش فعالی وجود ندارد.' }),
    ]),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'رتبه‌بندی XP'), h('span', { class: 'meta' }, board.leaderboard?.formula ?? '')),
      leaderboardRows(board.leaderboard ?? {}),
    ]),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'رتبه‌بندی سازندگان'), h('span', { class: 'meta' }, creators.leaderboard?.formula ?? '')),
      creators.leaderboard?.entries?.length ? h('ol', { class: 'leaderboard' }, creators.leaderboard.entries.map((e) =>
        h('li', {}, h('span', {}, `#${faNumber(e.rank)}`), h('bdi', {}, e.displayName), h('strong', {}, `${faNumber(e.creatorScore)} نفر`), e.averageRating != null ? ` · ${e.averageRating}/۵` : null)
      )) : emptyState({ title: 'هنوز رتبه‌بندی سازندگان داده‌ای ندارد.' }),
    ]),
    h('section', { class: 'section' }, [
      h('div', { class: 'section-header' }, h('h2', {}, 'آخرین XP')),
      recent.length ? h('div', { class: 'card-grid' }, recent.slice(0, 10).map((e) => card([
        h('strong', {}, `+${faNumber(e.amount)} XP`), h('p', { class: 'meta' }, e.reason), h('p', { class: 'meta' }, formatDateTime(e.at)),
      ]))) : emptyState({ title: 'هنوز رویداد XP ثبت نشده است.' }),
    ]),
  ]);
}

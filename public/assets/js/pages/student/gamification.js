import { h, replaceChildrenOf } from '../../core/dom.js';
import { gamificationApi } from '../../api/gamification.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge, sectionHeader } from './common.js';
import { faNumber, formatDateTime } from '../../core/format.js';
import { messageFor } from '../../core/errors.js';
import { fa } from '../../core/fa.js';
import { groupsApi } from '../../api/groups.js';
import { weeklyCard } from '../../ui/weekly.js';

export const title = fa.game.title;

const empty = (text) => emptyState({ title: text, inline: true });
const section = (heading, ...body) => h('section', { class: 'section' }, sectionHeader(heading), ...body);

function progressBar(current, target) {
  const pct = target ? Math.min(100, Math.round((current / target) * 100)) : 0;
  return h('div', {},
    h('div', { class: 'progress-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': String(target), 'aria-valuenow': String(current), vars: { '--progress': `${pct}%` } }),
    h('p', { class: 'meta' }, `${faNumber(current)} ${fa.game.of} ${faNumber(target)}`));
}

function levelCard(g) {
  const span = g.nextLevelAt - g.levelStartsAt;
  const pct = span > 0 ? Math.min(100, Math.round(((g.xp - g.levelStartsAt) / span) * 100)) : 100;
  return card([
    h('div', { class: 'score-ring' },
      h('div', { class: 'ring', role: 'img', 'aria-label': `${fa.game.level} ${faNumber(g.level)}`, vars: { '--progress': `${pct}%` } },
        h('div', { class: 'ring__inner' }, h('span', {}, fa.game.level), h('span', { class: 'ring__value' }, faNumber(g.level)))),
      h('div', {},
        h('p', { class: 'next-step__name' }, `${fa.game.xpTotal}: ${faNumber(g.xp)}`),
        g.nextLevelAt > g.xp ? h('p', { class: 'meta' }, `${fa.game.toNext}: ${faNumber(g.nextLevelAt - g.xp)}`) : null,
        h('p', { class: 'meta' }, `${fa.game.streak}: ${faNumber(g.streak?.current ?? 0)} ${fa.game.day} · ${fa.game.best}: ${faNumber(g.streak?.longest ?? 0)}`))),
  ], 'card--ribbon');
}

function badgeCard(b) {
  return card([
    h('div', { class: 'card__topline' }, statusBadge(fa.badges.categories[b.category] ?? b.category), b.earned ? statusBadge(fa.game.earned, 'ok') : statusBadge(fa.game.onTheWay)),
    h('h3', {}, fa.badges.catalog[b.code]?.name ?? b.name),
    h('p', {}, fa.badges.catalog[b.code]?.description ?? b.description),
    progressBar(b.progress.current, b.progress.target),
    b.awardedAt ? h('p', { class: 'meta' }, `${fa.game.earnedAt} ${formatDateTime(b.awardedAt)}`) : null,
  ], `badge-card ${b.earned ? 'card--ribbon' : ''}`);
}

function challengeCard(c, refresh) {
  const phase = fa.game[c.phase] ?? fa.game.ended;
  const error = h('p', { class: 'field__error', role: 'alert', hidden: true });
  const action = c.joined ? statusBadge(c.completed ? fa.game.completed : `${faNumber(c.progress)} ${fa.game.of} ${faNumber(c.target)}`, c.completed ? 'ok' : 'info')
    : c.phase === 'running' ? h('button', { class: 'btn', type: 'button', onClick: async () => {
      try { await gamificationApi.join(c.id); await refresh(); } catch (e) { error.textContent = messageFor(e); error.hidden = false; }
    } }, fa.game.join) : null;
  return card([
    h('div', { class: 'card__topline' }, statusBadge(phase), c.rewardXp ? statusBadge(`+${faNumber(c.rewardXp)} XP`, 'info') : null),
    h('h3', { dir: 'auto' }, c.title),
    c.description ? h('p', { dir: 'auto' }, c.description) : null,
    c.joined ? progressBar(c.progress, c.target) : null,
    h('p', { class: 'meta' }, `${fa.game.until} ${formatDateTime(c.endAt)}`),
    action, error,
  ]);
}

const row = (e, value) => h('li', { class: e.isMe ? 'leaderboard__me' : '' }, h('span', {}, faNumber(e.rank)),
  h('span', {}, h('bdi', {}, e.displayName), e.isMe ? ` (${fa.game.me})` : ''), h('strong', {}, value));

export async function render() {
  const [overview, badges, xp, board, creators, challenges] = await Promise.all([
    gamificationApi.overview(), gamificationApi.badges(), gamificationApi.xp(), gamificationApi.leaderboard(), gamificationApi.creators(), gamificationApi.challenges(),
  ]);
  const weekly = await groupsApi.weekly().catch(() => ({ challenge: null }));
  const challengeHost = h('div', { class: 'card-grid' });
  const showChallenges = (list) => replaceChildrenOf(challengeHost, list.length ? list.map((c) => challengeCard(c, refresh)) : empty(fa.game.noChallenges));
  const refresh = async () => showChallenges((await gamificationApi.challenges()).challenges);
  showChallenges(challenges.challenges ?? []);

  const entries = board.leaderboard?.entries ?? [];
  const makers = creators.leaderboard?.entries ?? [];
  const recent = xp.xp ?? [];
  return h('div', { class: 'student-page stack' },
    pageHeader(fa.game.title, fa.game.intro),
    levelCard(overview.gamification),
    weeklyCard(weekly.challenge),
    section(fa.game.badges, h('p', { class: 'meta' }, fa.badges.intro),
      badges.badges?.length ? h('div', { class: 'card-grid' }, [...badges.badges].sort((a, b) => Number(b.earned) - Number(a.earned)).map(badgeCard)) : empty(fa.game.noBadges)),
    section(fa.game.board, h('p', { class: 'meta' }, fa.game.boardNote),
      board.leaderboard?.me?.hidden ? h('p', { class: 'alert' }, fa.game.hidden) : null,
      entries.length ? h('ol', { class: 'leaderboard' }, entries.map((e) => row(e, `${faNumber(e.xp)} XP`))) : empty(fa.game.noBoard)),
    section(fa.game.challenges, challengeHost),
    section(fa.game.creators, h('p', { class: 'meta' }, fa.game.creatorsNote),
      makers.length ? h('ol', { class: 'leaderboard' }, makers.map((e) => row(e, `${faNumber(e.creatorScore)} ${fa.game.people}`))) : empty(fa.game.noCreators)),
    section(fa.game.recent, recent.length ? card([h('ul', { class: 'item-list' }, recent.slice(0, 10).map((e) => h('li', {},
      h('span', {}, fa.game.reasons[e.reason] ?? fa.game.other), h('strong', {}, `+${faNumber(e.amount)} XP`), h('span', { class: 'meta' }, formatDateTime(e.at)))))]) : empty(fa.game.noRecent)));
}

// The two panels of what stays: today's missions, level, streak and opened looks; and the week, the year and the best hour.
import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDate } from '../../core/format.js';
import { heatLevel, heatWeeks } from '../../core/study-progress.js';
import { xp, facts } from './facts.js';
import { saveWeekCard } from './week-card.js';

const T = fa.study;
const NAMES = { face: 'faces', scene: 'scenes', plant: 'species' };
const dayText = (day, options) => formatDate(`${day}T12:00:00Z`, options);
const minutes = (n) => `${faNumber(n)} ${T.minute}`;

const bar = (value, label) => h('div', { class: 'meter', role: 'img', 'aria-label': label }, h('span', { vars: { '--p': Math.max(0, Math.min(1, value)) } }));

export function progressPanel({ together }) {
  const body = h('div', { class: 'study-fields' }, h('p', { class: 'meta' }, T.loading));
  const el = h('div', { class: 'study-fields' }, body, together);

  const show = (data, locks) => {
    const { level, missions, streak } = data;
    const span = level.nextLevelAt - level.levelStartsAt;
    const rewards = Object.entries(locks).flatMap(([key, values]) => Object.entries(values).map(([value, need]) => ({ name: T[NAMES[key]][value], kind: T.settingNames[key], need })))
      .sort((a, b) => a.need - b.need);
    replaceChildrenOf(body, [
      h('h3', {}, `${T.level} ${faNumber(level.level)}`),
      bar((level.xp - level.levelStartsAt) / span, `${faNumber(level.xp)} XP`),
      h('p', { class: 'meta facts' }, facts([xp(level.xp), [`${T.toNext}: `, xp(level.nextLevelAt - level.xp)]])),
      h('h3', {}, T.missions),
      h('ul', { class: 'missions' }, missions.map((m) => h('li', { class: m.done ? 'is-done' : '' },
        h('span', {}, T.missionNames[m.id]),
        h('span', { class: 'meta facts' }, facts(m.done ? [T.missionDone, xp(m.xp, '+')] : [`${faNumber(m.have)} ${T.of} ${faNumber(m.need)}`, xp(m.xp)]))))),
      h('p', { class: 'meta' }, T.missionsHint),
      h('h3', {}, T.streak),
      h('p', { class: 'study-big' }, `${faNumber(streak.days)} ${T.days}`),
      h('p', { class: 'meta facts' }, facts([streak.todayDone ? T.streakDone : T.streakNeed, streak.shieldLeft ? T.shieldLeft : T.shieldUsed, `${T.streakBest}: ${faNumber(streak.best)}`])),
      h('p', { class: 'meta' }, T.streakRule),
      h('h3', {}, T.rewards),
      rewards.length ? null : h('p', { class: 'meta' }, T.allOpen),
      h('ul', { class: 'rewards' }, rewards.map((r) => h('li', { class: r.need <= level.level ? 'is-done' : '' },
        h('span', {}, `${r.kind}: ${r.name}`),
        h('span', { class: 'meta' }, r.need <= level.level ? T.opened : `${T.opensAt} ${faNumber(r.need)}`)))),
    ]);
  };
  const fail = (text) => replaceChildrenOf(body, [h('p', { class: 'meta' }, text)]);
  return { el, show, fail };
}

export function statsPanel() {
  const el = h('div', { class: 'study-fields' }, h('p', { class: 'meta' }, T.loading));

  const show = (data) => {
    const { week, year, bestHour } = data;
    const top = Math.max(60, ...week.days.map((d) => d.minutes));
    const studied = Object.keys(year.minutes).length;
    const result = h('p', { class: 'meta', role: 'status' });
    let month = '';
    replaceChildrenOf(el, [
      h('h3', {}, T.thisWeek),
      h('p', { class: 'study-big' }, minutes(week.minutes)),
      h('p', { class: 'meta' }, `${T.lastWeek}: ${minutes(week.previousMinutes)}`),
      h('ul', { class: 'weekbars' }, week.days.map((d) => h('li', {},
        h('span', {}, dayText(d.date, { weekday: 'long' })), bar(d.minutes / top, minutes(d.minutes)), h('span', { class: 'meta' }, minutes(d.minutes))))),
      h('p', {}, bestHour === null ? T.noBestHour : `${T.bestHour}: ${T.hour} ${faNumber(bestHour)} ${T.until} ${faNumber((bestHour + 1) % 24)}`),
      h('button', { type: 'button', class: 'btn', onClick: async () => { result.textContent = (await saveWeekCard(data)) ? T.cardSaved : T.cardFailed; } }, T.saveCard),
      h('p', { class: 'meta' }, T.cardHint), result,
      h('h3', {}, T.yearTitle),
      h('p', { class: 'meta' }, `${faNumber(studied)} ${T.studiedDays}`),
      h('div', { class: 'heat', role: 'img', 'aria-label': `${T.yearTitle}: ${faNumber(studied)} ${T.studiedDays}` }, heatWeeks(year).map((w) => {
        const name = dayText(w.start, { month: 'long' });
        const label = name === month ? '' : name;
        month = name;
        return h('div', { class: 'heat__week' }, h('span', { class: 'heat__month' }, label),
          w.days.map((d) => (d ? h('span', { class: `heat__day heat__day--${heatLevel(d.minutes)}`, title: `${dayText(d.date, { day: 'numeric', month: 'long' })}: ${minutes(d.minutes)}` }) : h('span', {}))));
      })),
    ]);
  };
  const fail = (text) => replaceChildrenOf(el, [h('p', { class: 'meta' }, text)]);
  return { el, show, fail };
}

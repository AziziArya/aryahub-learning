// The large card at the top of the home page: today's minutes, the best day, and one button that starts a session.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { messageFor } from '../../core/errors.js';
import { studyApi } from '../../api/study.js';
import { startSummary } from '../../core/study-summary.js';

const T = fa.study;

/** @param {object|null} state GET /api/study, or null when it could not be read: the card still leads to the room */
export function studyCard(state, go) {
  const error = h('p', { role: 'alert' });
  const stat = (label, value) => h('div', {}, h('strong', {}, `${faNumber(value)} ${T.minute}`), h('span', {}, label));
  let main = h('a', { class: 'btn btn--accent', href: '#/study' }, T.enter);
  let line = null;
  if (state?.session) {
    main = h('a', { class: 'btn btn--accent', href: '#/study' }, T.cardResume);
    line = T.cardRunning;
  } else if (state) {
    const s = state.settings;
    main = h('button', { type: 'button', class: 'btn btn--accent', onClick: async () => {
      main.disabled = true;
      error.textContent = '';
      const body = { rhythm: s.rhythm, ...(s.rhythm === 'custom' ? { minutes: s.focusMinutes, breakMinutes: s.breakMinutes } : {}) };
      try { await studyApi.start(body); go('/study'); }
      catch (e) { error.textContent = messageFor(e); main.disabled = false; }
    } }, T.cardTitle);
    line = startSummary(s, T, faNumber);
  }
  return h('section', { class: 'study-card', 'aria-labelledby': 'study-card-title' },
    h('h2', { id: 'study-card-title' }, T.title),
    line ? h('p', {}, line) : null,
    state ? h('div', { class: 'study-card__stats' }, stat(T.cardToday, state.today.minutes), stat(T.cardBest, state.bestDayMinutes)) : null,
    h('div', { class: 'study-card__actions' }, main, h('a', { class: 'link-button', href: '#/study' }, T.cardRoom)),
    error);
}

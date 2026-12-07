import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDateTime } from '../../core/format.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, field, selectField, pagination, guard } from './workspace-common.js';
import { card, statusBadge } from './common.js';

export const title = fa.workspace.focus;

function clock(seconds) {
  const s = Math.max(0, Math.floor(seconds ?? 0)); const m = Math.floor(s / 60); const sec = s % 60;
  return `${faNumber(m, { minimumIntegerDigits: 2 })}:${faNumber(sec, { minimumIntegerDigits: 2 })}`;
}

function startForm(go) {
  const form = h('form', { class: 'sheet stack', onSubmit: guard(async () => {
    const fd = new FormData(form);
    const type = fd.get('timerType'); const body = { timerType: type };
    if (type === 'custom') body.plannedMinutes = Number(fd.get('plannedMinutes'));
    await workspaceApi.startFocus(body); go('/workspace/focus');
  }) },
    h('h2', {}, fa.workspace.startFocus),
    selectField(fa.workspace.focusTitle, 'timerType', Object.entries(fa.workspace.focusTypes), 'focus_25'),
    field(fa.workspace.minutes, '', { name: 'plannedMinutes', type: 'number', required: false, placeholder: '۱ تا ۱۸۰' }),
    h('button', { type: 'submit', class: 'btn' }, fa.workspace.startFocus)
  );
  return form;
}

function liveCard(session, go) {
  let remaining = session.remainingSeconds ?? 0;
  const time = h('strong', { class: 'focus-clock', role: 'timer' }, clock(remaining));
  let timer = null;
  // The ring shows how much of the planned time is left.
  const ring = h('div', { class: 'ring ring--focus' }, h('div', { class: 'ring__inner' }, time));
  const renderTime = () => {
    time.textContent = clock(remaining);
    ring.style.setProperty('--progress', `${session.plannedSeconds ? Math.round((remaining / session.plannedSeconds) * 100) : 0}%`);
  };
  renderTime();
  if (session.status === 'active') {
    timer = window.setInterval(() => {
      if (!time.isConnected) { clearInterval(timer); return; }   // the page was left
      remaining = Math.max(0, remaining - 1); renderTime();
    }, 1000);
  }
  const action = (name, label) => h('button', { type: 'button', class: name === 'finish' ? 'btn btn--accent' : 'btn btn--quiet', onClick: guard(async () => { await workspaceApi.focusAction(session.id, name); if (timer) clearInterval(timer); go('/workspace/focus'); }) }, label);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(session.status === 'active' ? fa.workspace.inProgress : fa.workspace.pending, 'warn')),
    h('h2', {}, fa.workspace.focusTypes[session.timerType] ?? session.timerType),
    ring,
    h('p', { class: 'meta' }, `${fa.workspace.focusMinutes}: ${faNumber(Math.floor(session.focusSeconds / 60))}`),
    h('div', { class: 'row' },
      session.status === 'active' ? action('pause', fa.workspace.pause) : action('resume', fa.workspace.resume),
      action('finish', fa.workspace.finish),
      action('cancel', fa.workspace.abandon)
    )
  ], 'focus-live-card sheet-dark');
}

export async function render({ query, go }) {
  const current = (await workspaceApi.currentFocus()).session;
  if (query.start === '1' && !current) return h('div', { class: 'student-page stack' }, ...header(title, '', go), startForm(go));
  const history = await workspaceApi.focus({ page: query.page ?? 1, pageSize: 10 });
  return h('div', { class: 'student-page stack' },
    ...header(title, '', go),
    current ? liveCard(current, go) : h('div', { class: 'sheet sheet--wide' }, h('p', {}, fa.workspace.noCurrentFocus), h('a', { class: 'btn', href: '#/workspace/focus?start=1', onClick: (e) => { e.preventDefault(); go('/workspace/focus', { start: 1 }); } }, fa.workspace.startFocus)),
    h('section', { class: 'section' },
      h('div', { class: 'section-header' }, h('h2', {}, fa.workspace.history)),
      history.sessions.length ? h('div', { class: 'card-grid' }, history.sessions.map((s) => card([
        h('div', { class: 'card__topline' }, statusBadge(fa.workspace[s.status] ?? s.status, s.status === 'completed' ? 'ok' : '')),
        h('h3', {}, fa.workspace.focusTypes[s.timerType] ?? s.timerType),
        h('p', { class: 'score' }, clock(s.focusSeconds)),
        h('p', { class: 'meta' }, s.endedAt ? h('bdi', {}, formatDateTime(s.endedAt)) : '')
      ]))) : emptyState({ title: fa.workspace.noFocus, inline: true }),
      pagination(history.page, history.pageSize, history.total, go, '/workspace/focus')
    )
  );
}

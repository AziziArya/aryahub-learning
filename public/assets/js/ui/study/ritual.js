// The opening form (rhythm, one-line intention, state of mind, optional link) and the closing screen.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { plantArt } from './garden.js';

const T = fa.study;
const field = (id, label, control) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), control);
const select = (id, options, value = '') => {
  const el = h('select', { id, class: 'field__input' }, options.map(([v, t]) => h('option', { value: v }, t)));
  el.value = value;
  return el;
};

export function openingForm({ settings, available, subjects, tasks, assignments, submit, onStart, onChange, onInvalid }) {
  const rhythm = select('s-rhythm', Object.entries(T.rhythms), settings.rhythm);
  const minutes = h('input', { id: 's-minutes', class: 'field__input', type: 'number', min: '5', max: '180', value: String(settings.focusMinutes) });
  const pause = h('input', { id: 's-break', class: 'field__input', type: 'number', min: '1', max: '60', value: String(settings.breakMinutes) });
  const custom = h('div', { class: 'study-row' }, field('s-minutes', T.focusMinutes, minutes), field('s-break', T.breakMinutes, pause));
  const sync = () => { custom.hidden = rhythm.value !== 'custom'; };
  rhythm.addEventListener('change', sync);
  sync();
  const intention = h('input', { id: 's-intention', class: 'field__input', type: 'text', maxlength: '140', autocomplete: 'off', dir: 'auto' });
  const mood = select('s-mood', [['', T.noMood], ...Object.entries(T.moods)]);
  const list = (id, rows) => select(id, [['', T.none], ...rows.map((r) => [r.id, r.name ?? r.title])]);
  const task = list('s-task', tasks);
  const assignment = list('s-assignment', assignments);
  const subject = list('s-subject', subjects);
  const chosen = () => ({ rhythm: rhythm.value, focusMinutes: Number(minutes.value), breakMinutes: Number(pause.value) });

  const form = h('form', { id: 'study-form', class: 'study-fields', onInput: () => onChange(chosen()), onChange: () => onChange(chosen()), onSubmit: async (e) => {
    e.preventDefault();
    const body = { rhythm: rhythm.value };
    if (rhythm.value === 'custom') { body.minutes = Number(minutes.value); body.breakMinutes = Number(pause.value); }
    if (available && intention.value.trim() !== '') { body.intention = intention.value.trim(); }
    if (available && mood.value) { body.mood = mood.value; }
    if (available && subject.value) { body.subjectId = subject.value; }
    if (task.value) { body.taskId = task.value; }
    if (assignment.value) { body.assignmentId = assignment.value; }
    submit.disabled = true;
    await onStart(body, chosen());
    intention.value = '';
    mood.value = '';
    submit.disabled = false;
  } },
  field('s-rhythm', T.rhythm, rhythm), custom,
  available ? field('s-intention', T.intention, intention) : null,
  available ? field('s-mood', T.mood, mood) : null,
  h('details', {}, h('summary', {}, T.link), h('div', { class: 'study-fields' }, field('s-task', T.task, task), field('s-assignment', T.assignment, assignment), available ? field('s-subject', T.subject, subject) : null)),
  available ? h('p', { class: 'meta' }, T.recorded) : null);
  // a wrong value inside a closed panel must open it, or the start button would seem dead
  form.addEventListener('invalid', onInvalid, true);
  return form;
}

export function closingScreen({ summary, breakMinutes, available, onReflect, onBreak, onDone }) {
  const said = h('p', { class: 'meta', role: 'status' });
  const stat = (label, value) => h('div', { class: 'study-stat' }, h('strong', {}, value), h('span', {}, label));
  const records = [summary.record.newBestDay ? T.newBestDay : null, summary.record.newLongest ? T.newLongest : null].filter(Boolean);
  const buttons = [1, 2, 3, 4, 5].map((n) => h('button', { type: 'button', class: 'study-score', 'aria-pressed': summary.study?.reflection === n ? 'true' : 'false', 'aria-label': `${T.reflect} ${faNumber(n)}`, onClick: async () => {
    if (await onReflect(n)) { buttons.forEach((b, i) => b.setAttribute('aria-pressed', i === n - 1 ? 'true' : 'false')); said.textContent = T.saved; }
  } }, faNumber(n)));
  return h('section', { class: 'study-panel', 'aria-labelledby': 'study-end-title' },
    h('h2', { id: 'study-end-title' }, summary.status === 'completed' ? T.finished : T.stopped),
    summary.study?.intention ? h('p', {}, h('bdi', {}, summary.study.intention)) : null,
    h('div', { class: 'study-stats' }, stat(T.thisSession, faNumber(summary.minutes)), stat(T.todayMinutes, faNumber(summary.today.minutes)), stat(T.todayRounds, faNumber(summary.today.rounds)), stat(T.bestDay, faNumber(summary.record.bestDayMinutes))),
    records.length ? h('p', { class: 'alert alert--ok' }, records.join(' · ')) : null,
    summary.plant ? h('div', { class: 'study-plant-result' }, plantArt(summary.plant.species, summary.plant.state), h('p', {}, summary.plant.state === 'grown' ? T.plantGrown : T.plantWithered)) : null,
    summary.status !== 'completed' ? h('p', { class: 'meta' }, T.earlyNote) : null,
    available && summary.study ? h('div', {}, h('p', { class: 'field__label' }, T.reflectQuestion), h('div', { class: 'study-scores' }, buttons), said) : null,
    h('div', { class: 'button-row' },
      summary.status === 'completed' ? h('button', { type: 'button', class: 'btn btn--accent', onClick: () => onBreak(breakMinutes) }, `${T.takeBreak} (${faNumber(breakMinutes)} ${T.minute})`) : null,
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: onDone }, T.done)));
}

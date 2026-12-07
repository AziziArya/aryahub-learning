// Planner: today, week, Jalali month and all tasks. Every change goes through the ordinary task API (and the offline queue).
import { h, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDate, formatDateTime, dayKey, dayStart, addDays, fromLocalInput, jalaliParts } from '../../core/format.js';
import { weekDays, monthDays, dayLoad } from '../../core/planner.js';
import { workspaceApi } from '../../api/workspace.js';
import { academicApi } from '../../api/academic.js';
import { saveOrQueue } from '../../core/sync.js';
import { emptyState, confirmDialog } from '../../ui/feedback.js';
import { card, statusBadge } from './common.js';
import { header, field, selectField, formSheet, guard, localInput, savedOffline, pagination } from './workspace-common.js';

export const title = fa.planner.title;

const isOpen = (t) => t.status === 'pending' || t.status === 'in_progress';
const dayLabel = (key, options = { weekday: 'long', day: 'numeric', month: 'long' }) => formatDate(new Date(dayStart(key) + 12 * 3600000).toISOString(), options);

function taskForm(task, subjects, date, done) {
  const t = fa.planner; const plan = task?.plan ?? {};
  const repeatKind = plan.repeat?.startsWith('days:') ? 'days' : (plan.repeat ?? '');
  const chosen = plan.repeat?.startsWith('days:') ? plan.repeat.slice(5).split(',').map(Number) : [];
  const days = [6, 0, 1, 2, 3, 4, 5].map((n) => h('label', { class: 'check' }, h('input', { type: 'checkbox', name: 'day', value: n, checked: chosen.includes(n) }), h('span', {}, t.weekdays[`d${n}`])));
  const important = h('input', { type: 'checkbox', name: 'important', checked: plan.important });
  return formSheet(task ? fa.workspace.edit : fa.workspace.newTask, [
    field(fa.workspace.titleField, task?.title ?? '', { name: 'title', maxlength: 200, required: true }),
    field(fa.workspace.description, task?.description ?? '', { tag: 'textarea', name: 'description', maxlength: 5000, rows: '3' }),
    selectField(fa.workspace.priority, 'priority', [['low', fa.workspace.low], ['normal', fa.workspace.normal], ['high', fa.workspace.high]], task?.priority ?? 'normal'),
    selectField(fa.workspace.subject, 'subjectId', [['', t.none], ...subjects.map((s) => [s.id, s.name])], plan.subjectId ?? ''),
    field(t.plannedDate, plan.plannedDate ?? date ?? '', { name: 'plannedDate', type: 'date' }),
    field(fa.workspace.dueAt, localInput(task?.dueAt), { name: 'dueAt', type: 'datetime-local' }),
    field(t.estimate, plan.estimateMinutes ?? '', { name: 'estimate', type: 'number' }),
    h('div', { class: 'row' }, field(t.blockStart, plan.blockStart ?? '', { name: 'blockStart', type: 'time' }), field(t.blockEnd, plan.blockEnd ?? '', { name: 'blockEnd', type: 'time' })),
    field(t.steps, (plan.checklist ?? []).map((s) => s.text).join('\n'), { tag: 'textarea', name: 'steps', rows: '4' }),
    selectField(t.repeat, 'repeat', [['', t.none], ['daily', t.daily], ['weekly', t.weekly], ['days', t.chosenDays]], repeatKind),
    h('fieldset', { class: 'planner-days' }, h('legend', { class: 'field__label' }, t.chosenDays), days),
    h('label', { class: 'check' }, important, h('span', {}, t.important)),
  ], async (fd, form) => {
    const done0 = new Set((plan.checklist ?? []).filter((s) => s.done).map((s) => s.text));
    const kind = fd.get('repeat'); const picked = fd.getAll('day');
    const body = {
      title: fd.get('title'), description: fd.get('description') || null, priority: fd.get('priority'), dueAt: fromLocalInput(fd.get('dueAt')),
      plan: {
        plannedDate: fd.get('plannedDate') || null, subjectId: fd.get('subjectId') || null, estimateMinutes: fd.get('estimate') ? Number(fd.get('estimate')) : null,
        blockStart: fd.get('blockStart') || null, blockEnd: fd.get('blockEnd') || null, important: important.checked,
        checklist: String(fd.get('steps')).split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 20).map((text) => ({ text, done: done0.has(text) })),
        repeat: kind === 'days' ? (picked.length ? `days:${picked.join(',')}` : null) : (kind || null),
      },
    };
    const { queued } = await saveOrQueue({ kind: 'task', targetId: task?.id, body, base: task?.updatedAt });
    if (queued) { savedOffline(form); } else { done(); }
  });
}

function taskItem(task, ctx) {
  const t = fa.planner; const plan = task.plan; const done = task.status === 'completed';
  const send = (body) => guard(async () => { const { queued } = await saveOrQueue({ kind: 'task', targetId: task.id, body }); if (!queued) { ctx.reload(); } });
  const subject = ctx.subjects.find((s) => s.id === plan.subjectId);
  const move = h('select', { class: 'field__input', 'aria-label': `${t.moveTo}: ${task.title}`, onChange: (event) => { const value = event.currentTarget.value; if (value) { send({ plan: { plannedDate: value } })(event); } } },
    h('option', { value: '' }, t.moveTo), ctx.moveDays.map((d) => h('option', { value: d }, dayLabel(d))));
  const node = card([
    h('div', { class: 'card__topline' },
      done ? statusBadge(fa.workspace.completed, 'ok') : task.overdue ? statusBadge(fa.workspace.overdue, 'warn') : null,
      task.priority === 'high' ? statusBadge(`${fa.workspace.priority}: ${fa.workspace.high}`, 'info') : null,
      subject ? statusBadge(subject.name) : null,
      plan.blockStart ? statusBadge(`⁦${plan.blockStart}–${plan.blockEnd}⁩`, 'info') : null),
    h('h3', { dir: 'auto' }, task.title),
    task.description ? h('p', { class: 'meta', dir: 'auto' }, task.description) : null,
    h('p', { class: 'meta' }, [plan.estimateMinutes ? `${t.estimate}: ${faNumber(plan.estimateMinutes)}` : null, task.actualMinutes ? `${t.actual}: ${faNumber(task.actualMinutes)}` : null, plan.repeat ? t.repeats : null].filter(Boolean).join(' · ')),
    task.dueAt ? h('p', { class: 'meta' }, `${fa.workspace.dueAt}: `, h('bdi', {}, formatDateTime(task.dueAt))) : null,
    plan.checklist.length ? h('ul', { class: 'planner-steps' }, plan.checklist.map((step, i) => h('li', {}, h('label', { class: 'check' },
      h('input', { type: 'checkbox', checked: step.done, onChange: (event) => send({ plan: { checklist: plan.checklist.map((s, j) => (j === i ? { ...s, done: !s.done } : s)) } })(event) }),
      h('span', { dir: 'auto' }, step.text))))) : null,
    h('div', { class: 'row' },
      h('button', { type: 'button', class: done ? 'btn btn--quiet' : 'btn', onClick: send({ status: done ? 'pending' : 'completed' }) }, done ? t.reopen : t.complete),
      done ? null : h('button', { type: 'button', class: 'btn btn--quiet', onClick: guard(async () => { await workspaceApi.startFocus({ timerType: 'focus_25', taskId: task.id }); ctx.go('/workspace/focus'); }) }, fa.workspace.startFocus),
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => ctx.go('/workspace/planner', { ...ctx.query, edit: task.id }) }, fa.workspace.edit),
      done ? null : move),
  ], plan.important ? 'card--ribbon planner-task' : 'planner-task');
  if (!done) { node.draggable = true; node.addEventListener('dragstart', (event) => { event.dataTransfer.setData('text/plain', task.id); }); }
  return node;
}

const list = (tasks, ctx) => h('div', { class: 'stack' }, tasks.map((x) => taskItem(x, ctx)));

function dayDropZone(day, ctx, children) {
  return h('section', {
    class: `planner-column${day === ctx.today ? ' planner-column--today' : ''}`,
    onDragover: (event) => { event.preventDefault(); },
    onDrop: async (event) => {
      event.preventDefault();
      const id = event.dataTransfer.getData('text/plain');
      if (!ctx.tasks.some((t) => t.id === id)) { return; }
      const { queued } = await saveOrQueue({ kind: 'task', targetId: id, body: { plan: { plannedDate: day } } });
      if (!queued) { ctx.reload(); }
    },
  }, children);
}

function todayView(data, ctx) {
  const t = fa.planner; const day = ctx.date;
  const mine = data.tasks.filter((x) => x.day === day);
  const left = data.tasks.filter((x) => x.day === null && isOpen(x));
  const load = dayLoad(mine, data.dailyMinutes);
  const minutes = h('input', { id: 'daily-minutes', class: 'field__input', type: 'number', min: 15, max: 960, value: data.dailyMinutes });
  return [
    card([
      h('h2', {}, day === ctx.today ? t.todayPlan : dayLabel(day)),
      h('p', {}, `${t.planned}: ${faNumber(load.planned)} · ${t.available}: ${faNumber(load.available)} ${fa.workspace.minutes}`),
      load.over ? h('p', { class: 'alert', role: 'status' }, t.tooMuch) : null,
      h('form', { class: 'row', onSubmit: guard(async () => { await workspaceApi.plannerSettings({ dailyMinutes: Number(minutes.value) }); ctx.reload(); }) },
        h('label', { class: 'field__label', for: 'daily-minutes' }, t.available), minutes, h('button', { type: 'submit', class: 'btn btn--quiet' }, fa.workspace.save)),
    ], 'card--ribbon'),
    data.exams.filter((e) => e.day === day).map((e) => h('p', { class: 'alert' }, `${t.exam}: `, h('a', { href: `#/exams/${e.id}` }, e.title))),
    dayDropZone(day, ctx, mine.length ? list(mine, ctx) : emptyState({ title: t.emptyDay, inline: true })),
    left.length ? h('section', { class: 'section' }, h('h2', {}, t.leftOpen), list(left, ctx)) : null,
  ];
}

function weekView(data, ctx) {
  const t = fa.planner; const days = weekDays(ctx.date);
  const done = data.tasks.filter((x) => x.status === 'completed' && x.completedAt && days.includes(dayKey(x.completedAt))).length;
  const still = data.tasks.filter((x) => isOpen(x) && x.day !== null).length;
  const name = h('input', { id: 'template-name', class: 'field__input', maxlength: 100, required: true });
  return [
    h('div', { class: 'planner-week' }, days.map((day) => dayDropZone(day, ctx, [
      h('h2', {}, h('a', { href: `#/workspace/planner?view=today&date=${day}` }, `${dayLabel(day, { weekday: 'long' })} ${faNumber(jalaliParts(dayStart(day) + 12 * 3600000).day)}`)),
      data.exams.filter((e) => e.day === day).map((e) => statusBadge(`${t.exam}: ${e.title}`, 'warn')),
      list(data.tasks.filter((x) => x.day === day), ctx),
    ]))),
    card([
      h('h2', {}, t.review),
      h('p', {}, `${t.reviewDone}: ${faNumber(done)} · ${fa.workspace.focusMinutes}: ${faNumber(data.focusMinutes)} · ${t.reviewOpen}: ${faNumber(still)}`),
      h('p', { class: 'meta' }, t.reviewNote),
    ]),
    h('form', { class: 'sheet stack', onSubmit: guard(async () => {
      const items = data.tasks.filter((x) => x.day !== null).slice(0, 50).map((x) => ({ title: x.title, dayOffset: days.indexOf(x.day), minutes: x.plan.estimateMinutes }));
      await workspaceApi.addTemplate({ name: name.value, items }); ctx.reload();
    }) },
    h('h2', {}, t.templates),
    h('div', { class: 'row' }, [{ name: t.examWeek, items: t.examWeekItems.split('|').map((title2, i) => ({ title: title2, dayOffset: i, minutes: 40 })) }, ...ctx.templates].map((template) => h('span', { class: 'row' },
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: guard(async () => {
        if (!(await confirmDialog({ title: `${t.apply}: ${template.name}` }))) { return; }
        for (const item of template.items) {
          await workspaceApi.createTask({ title: item.title, plan: { plannedDate: addDays(days[0], item.dayOffset), estimateMinutes: item.minutes } });
        }
        ctx.reload();
      }) }, `${t.apply}: ${template.name}`),
      template.id ? h('button', { type: 'button', class: 'link-button', 'aria-label': `${fa.workspace.delete}: ${template.name}`, onClick: guard(async () => { await workspaceApi.deleteTemplate(template.id); ctx.reload(); }) }, fa.workspace.delete) : null))),
    h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'template-name' }, t.templateName), name),
    h('button', { type: 'submit', class: 'btn btn--quiet' }, t.saveTemplate)),
  ];
}

function monthView(data, ctx, month) {
  return h('div', { class: 'planner-month' },
    fa.planner.weekdaysShort.split(' ').map((d) => h('span', { class: 'planner-month__head', 'aria-hidden': 'true' }, d)),
    Array.from({ length: month.lead }, () => h('span', { 'aria-hidden': 'true' })),
    month.days.map((day) => {
      const count = data.tasks.filter((x) => x.day === day && isOpen(x)).length;
      const exams = data.exams.filter((e) => e.day === day).length;
      return h('a', {
        class: `planner-month__day${day === ctx.today ? ' planner-column--today' : ''}`, href: `#/workspace/planner?view=today&date=${day}`,
        'aria-label': `${dayLabel(day)}: ${faNumber(count)} ${fa.workspace.tasks}${exams ? `، ${fa.planner.exam}` : ''}`,
      }, h('span', {}, faNumber(jalaliParts(dayStart(day) + 12 * 3600000).day)), count ? h('b', {}, faNumber(count)) : null, exams ? h('span', { class: 'planner-month__exam' }) : null);
    }));
}

async function allView(ctx) {
  const q = ctx.query;
  const filter = { status: q.status ?? 'open', q: q.q, subjectId: q.subjectId, priority: q.priority, important: q.important, page: q.page ?? 1, pageSize: 20 };
  const data = await workspaceApi.tasks(filter);
  const form = h('form', { class: 'sheet stack', role: 'search', onSubmit: (event) => {
    event.preventDefault();
    const fd = new FormData(form);
    ctx.go('/workspace/planner', Object.fromEntries([['view', 'all'], ...fd.entries()].filter(([, v]) => v !== '')));
  } },
  field(fa.workspace.search, q.q ?? '', { name: 'q', maxlength: 100 }),
  selectField(fa.workspace.subject, 'subjectId', [['', fa.workspace.all], ...ctx.subjects.map((s) => [s.id, s.name])], q.subjectId ?? ''),
  selectField(fa.workspace.priority, 'priority', [['', fa.workspace.all], ['low', fa.workspace.low], ['normal', fa.workspace.normal], ['high', fa.workspace.high]], q.priority ?? ''),
  selectField(fa.planner.status, 'status', [['open', fa.workspace.open], ['completed', fa.workspace.completed], ['cancelled', fa.workspace.cancelled]], filter.status),
  selectField(fa.planner.important, 'important', [['', fa.workspace.all], ['true', fa.planner.onlyImportant]], q.important ?? ''),
  h('button', { type: 'submit', class: 'btn btn--quiet' }, fa.workspace.search));
  ctx.tasks = data.tasks;
  return [form, data.tasks.length ? list(data.tasks, ctx) : emptyState({ title: fa.workspace.noTasks, inline: true }),
    pagination(data.page, data.pageSize, data.total, ctx.go, '/workspace/planner', { ...q, view: 'all' })];
}

function autoPlan(ctx) {
  const t = fa.planner; const box = h('div', { class: 'stack' });
  const open = guard(async () => {
    const { items } = await workspaceApi.plannerDraft();
    if (!items.length) { replaceChildrenOf(box, h('p', { class: 'alert', role: 'status' }, t.draftEmpty)); return; }
    const rows = items.map((item) => ({ item, keep: h('input', { type: 'checkbox', checked: true }), date: h('input', { class: 'field__input', type: 'date', value: item.plannedDate, 'aria-label': `${t.plannedDate}: ${item.title}` }) }));
    replaceChildrenOf(box, card([
      h('h2', {}, t.draftTitle), h('p', { class: 'meta' }, t.draftRules),
      h('ul', { class: 'item-list' }, rows.map(({ item, keep, date }) => h('li', {},
        h('label', { class: 'check' }, keep, h('span', { dir: 'auto' }, item.title)), date, h('span', { class: 'meta' }, `${t.draftReason[item.reason]} ${dayLabel(item.targetDay)}`)))),
      h('button', { type: 'button', class: 'btn', onClick: guard(async () => {
        for (const { item, keep, date } of rows) {
          if (!keep.checked) { continue; }
          await workspaceApi.createTask({ title: `${t.draftPrefix[item.reason]} ${item.title}`.slice(0, 200), sourceType: item.sourceType, sourceId: item.sourceId,
            plan: { plannedDate: date.value || null, estimateMinutes: item.estimateMinutes, subjectId: item.subjectId } });
        }
        ctx.reload();
      }) }, t.accept),
    ]));
  });
  return h('div', { class: 'stack' }, h('button', { type: 'button', class: 'btn btn--quiet', onClick: open }, t.draft), box);
}

export async function render({ query, go }) {
  const t = fa.planner;
  const view = ['today', 'week', 'month', 'all'].includes(query.view) ? query.view : 'today';
  const today = dayKey();
  const date = /^\d{4}-\d{2}-\d{2}$/.test(query.date ?? '') ? query.date : today;
  const reload = () => go('/workspace/planner', { ...query, edit: undefined, new: undefined, r: Date.now().toString(36) });
  const back = () => go('/workspace/planner', { view, date });
  const subjects = await academicApi.subjects().then((x) => x.subjects, () => []);
  // A new task needs nothing from the server, so the form also opens without a connection.
  if (query.new === '1') { return h('div', { class: 'student-page stack' }, ...header(title, '', go), taskForm(null, subjects, date, back)); }

  const month = view === 'month' ? monthDays(date) : null;
  const days = view === 'month' ? month.days : view === 'week' ? weekDays(date) : [date];
  let data = null;
  try {
    data = await workspaceApi.planner(days[0], days[days.length - 1]);
  } catch (error) {
    if (error?.code !== 'MIGRATION_PENDING') { throw error; }
    return h('div', { class: 'student-page stack' }, ...header(title, '', go), emptyState({ title: t.unavailable, inline: true }), h('a', { class: 'btn', href: '#/workspace/tasks' }, fa.workspace.tasks));
  }
  const ctx = { query: { ...query, view }, go, reload, today, date, subjects, tasks: data.tasks, moveDays: Array.from({ length: 8 }, (_, i) => addDays(today, i)), templates: [] };
  if (query.edit) {
    const task = data.tasks.find((x) => x.id === query.edit) ?? (await workspaceApi.tasks({ status: 'open', pageSize: 100 })).tasks.find((x) => x.id === query.edit);
    if (task) { return h('div', { class: 'student-page stack' }, ...header(title, '', go), taskForm(task, subjects, date, back)); }
  }
  if (view === 'week') { ctx.templates = (await workspaceApi.templates()).templates; ctx.moveDays = days; }

  const step = view === 'month' ? [addDays(days[0], -1), addDays(days[days.length - 1], 1)] : view === 'week' ? [addDays(date, -7), addDays(date, 7)] : [addDays(date, -1), addDays(date, 1)];
  const heading = view === 'month' ? dayLabel(days[0], { month: 'long', year: 'numeric' }) : view === 'week' ? `${dayLabel(days[0], { day: 'numeric', month: 'long' })} – ${dayLabel(days[6], { day: 'numeric', month: 'long' })}` : dayLabel(date);
  const nav = h('div', { class: 'filter-bar' }, ['today', 'week', 'month', 'all'].map((v) => h('button', {
    type: 'button', class: `filter-chip${view === v ? ' filter-chip--active' : ''}`, 'aria-pressed': view === v, onClick: () => go('/workspace/planner', { view: v, date: v === 'today' ? today : date }),
  }, t.views[v])), h('button', { type: 'button', class: 'btn', onClick: () => go('/workspace/planner', { view, date, new: 1 }) }, fa.workspace.newTask));

  return h('div', { class: 'student-page stack' },
    ...header(title, '', go), nav,
    view === 'all' ? null : h('div', { class: 'row planner-period' },
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/workspace/planner', { view, date: step[0] }) }, t.previous),
      h('strong', {}, heading),
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/workspace/planner', { view, date: step[1] }) }, t.next)),
    view === 'today' ? todayView(data, ctx) : view === 'week' ? weekView(data, ctx) : view === 'month' ? monthView(data, ctx, month) : await allView(ctx),
    view === 'today' || view === 'week' ? autoPlan(ctx) : null,
    h('details', { class: 'transparency' }, h('summary', {}, h('span', {}, t.recordShort), ' ', h('span', { class: 'transparency__more' }, fa.academic.detail)), h('p', {}, t.recordDetail)),
  );
}

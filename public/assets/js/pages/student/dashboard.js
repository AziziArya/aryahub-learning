import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime, formatDate, faNumber, dayKey, dayStart, addDays } from '../../core/format.js';
import { messageFor } from '../../core/errors.js';
import { auth } from '../../core/auth.js';
import { academicApi } from '../../api/academic.js';
import { workspaceApi } from '../../api/workspace.js';
import { quizApi } from '../../api/quiz.js';
import { gamificationApi } from '../../api/gamification.js';
import { communityApi } from '../../api/community.js';
import { reviewApi } from '../../api/review.js';
import { groupsApi } from '../../api/groups.js';
import { weeklyCard } from '../../ui/weekly.js';
import { studyApi } from '../../api/study.js';
import { studyCard } from '../../ui/study/home-card.js';
import { emptyState } from '../../ui/feedback.js';
import { card, sectionHeader, statusBadge, assignmentState, examLabel } from './common.js';

export const title = fa.academic.dashboardTitle;

const endOfToday = () => dayStart(addDays(dayKey(), 1)) - 1;   // Tehran midnight
const empty = (text) => emptyState({ title: text, inline: true });
const section = (heading, link, ...body) => card([sectionHeader(heading, link ? h('a', { class: 'link-button', href: `#${link}` }, fa.dash.all) : null), ...body]);

/** A part of the page that could not load says so and offers another try; the rest of the page stays usable. */
function part(result, build, retry) {
  if (result.status === 'fulfilled') { return build(result.value); }
  return h('div', { class: 'alert alert--error', role: 'alert' }, h('p', {}, `${fa.dash.sectionFailed} ${messageFor(result.reason)}`),
    h('button', { type: 'button', class: 'btn btn--quiet', onClick: retry }, fa.common.retry));
}

function suggestedQuiz(quizzes) {
  const open = quizzes.filter((q) => !q.openAttemptId && q.type === 'official');
  return open.find((q) => q.myAttempts === 0) ?? [...open].sort((a, b) => (a.myBestPercentage ?? 0) - (b.myBestPercentage ?? 0))[0] ?? null;
}

function nextStep(dashboard, quiz) {
  const attempt = dashboard.openAttempts[0];
  const assignment = dashboard.assignments.open[0];
  const [heading, name, href, label] = attempt ? [fa.dash.nextAttempt, attempt.title, `#/attempts/${attempt.attemptId}`, fa.quiz.continue]
    : assignment ? [fa.dash.nextAssignment, assignment.title, `#/assignments/${assignment.id}`, fa.academic.open]
      : quiz ? [fa.dash.nextQuiz, quiz.title, `#/quizzes/${quiz.id}`, fa.quiz.openQuiz]
        : [fa.dash.nextNothing, '', '#/workspace', fa.dash.nextWorkspace];
  return card([
    h('p', { class: 'eyebrow' }, fa.dash.nextTitle),
    h('h2', {}, heading),
    name ? h('p', { class: 'next-step__name', dir: 'auto' }, name) : null,
    assignment && !attempt && assignment.dueAt ? h('p', { class: 'meta' }, `${fa.academic.deadline}: `, h('bdi', {}, formatDateTime(assignment.dueAt))) : null,
    h('a', { class: 'btn btn--accent', href }, label),
  ], 'card--ribbon next-step');
}

function todayTasks({ tasks }, retry) {
  const due = tasks.filter((t) => t.dueAt && new Date(t.dueAt).getTime() <= endOfToday());
  if (!due.length) { return empty(fa.dash.noToday); }
  const error = h('p', { class: 'field__error', role: 'alert', hidden: true });
  return h('div', {}, h('ul', { class: 'task-list' }, due.slice(0, 5).map((t) => h('li', {},
    h('span', { dir: 'auto' }, t.title), t.overdue ? statusBadge(fa.workspace.overdue, 'bad') : null,
    h('button', { type: 'button', class: 'btn btn--quiet', 'aria-label': `${fa.dash.done}: ${t.title}`, onClick: async (event) => {
      event.currentTarget.disabled = true;
      try { await workspaceApi.updateTask(t.id, { status: 'completed' }); retry(); }
      catch (e) { error.textContent = messageFor(e); error.hidden = false; }
    } }, fa.dash.done)))), error);
}

/** The next step chosen by clear server rules, with the rule shown as its reason. */
function reasonedStep(next) {
  const t = fa.today;
  const href = { exam_soon: next.subjectId ? `#/review?scope=all&subjectId=${next.subjectId}` : `#/exams/${next.id}`, review_due: '#/review?scope=due', task_overdue: '#/workspace/tasks', weak_subject: '#/quizzes' }[next.reason];
  const action = next.reason === 'exam_soon' && !next.reviewCount ? fa.academic.open : t.actions[next.reason];
  return card([
    h('p', { class: 'eyebrow' }, fa.dash.nextTitle),
    h('h2', {}, t.reasons[next.reason]),
    next.title ? h('p', { class: 'next-step__name', dir: 'auto' }, next.title) : null,
    h('p', { class: 'meta' }, `${t.why} `, next.reason === 'exam_soon' ? (next.days === 0 ? t.today : `${faNumber(next.days)} ${t.daysLeft}`)
      : next.reason === 'review_due' ? `${faNumber(next.count)} ${t.cards}` : next.reason === 'weak_subject' ? `${t.average}: ${faNumber(next.percentage)}٪` : t.reasons.task_overdue),
    h('a', { class: 'btn btn--accent', href: next.reason === 'exam_soon' && !next.reviewCount ? `#/exams/${next.id}` : href }, action),
  ], 'card--ribbon next-step');
}

const reminderLine = ({ overdue, today: due }) => (overdue || due ? h('p', { class: 'alert', role: 'status' },
  h('a', { href: '#/workspace/planner' }, [due ? `${faNumber(due)} ${fa.planner.reminder}` : null, overdue ? `${faNumber(overdue)} ${fa.planner.reminderOverdue}` : null].filter(Boolean).join(' · '))) : null);

function mission({ mission: m, streak, review }) {
  const t = fa.today;
  return h('div', { class: 'stack' },
    h('ul', { class: 'item-list' },
      m.cards ? h('li', {}, h('span', {}, `${t.cards}: ${faNumber(m.reviewed)} / ${faNumber(m.cards)}`), m.reviewed >= m.cards ? statusBadge(fa.dash.done, 'ok') : h('a', { href: '#/review?scope=due' }, t.start)) : null,
      h('li', {}, m.taskDone ? statusBadge(`${t.task}: ${fa.dash.done}`, 'ok') : m.task ? h('a', { href: '#/workspace/tasks', dir: 'auto' }, `${t.task}: ${m.task.title}`) : h('span', {}, t.noTask))),
    h('p', { class: 'meta', role: 'status' }, m.done ? t.done : t.calm),
    streak > 1 ? h('p', { class: 'meta' }, `${faNumber(streak)} ${t.streak}`) : null,
    review.available ? h('a', { class: 'link-button', href: '#/review' }, fa.review.title) : null);
}

const countdown = (exams) => h('ul', { class: 'item-list' }, exams.slice(0, 4).map((e) => h('li', {},
  h('a', { href: `#/exams/${e.id}`, dir: 'auto' }, e.title), statusBadge(e.daysLeft === 0 ? fa.today.today : `${faNumber(e.daysLeft)} ${fa.today.daysLeft}`, e.daysLeft <= 3 ? 'warn' : 'info'),
  e.reviewCount ? h('a', { href: `#/review?scope=all&subjectId=${e.subjectId}` }, `${fa.today.reviewFor} (${faNumber(e.reviewCount)})`) : null)));

/** Seven bars, one per local day, from the XP ledger. */
function weekChart({ xp }) {
  const today = dayKey();
  const days = Array.from({ length: 7 }, (_, i) => ({ start: dayStart(addDays(today, i - 6)), total: 0 }));
  for (const e of xp) {
    const at = new Date(e.at).getTime();
    const day = [...days].reverse().find((d) => at >= d.start);
    if (day) { day.total += e.amount; }
  }
  const max = Math.max(...days.map((d) => d.total));
  if (max === 0) { return empty(fa.dash.weekEmpty); }
  return h('ol', { class: 'week', 'aria-label': fa.dash.weekNote }, days.map((d) => h('li', {},
    h('span', { class: 'week__value' }, faNumber(d.total)),
    h('span', { class: 'week__track', 'aria-hidden': 'true' }, h('span', { class: 'week__bar', vars: { '--progress': `${Math.round((d.total / max) * 100)}%` } })),
    h('span', { class: 'week__day' }, formatDate(d.start, { weekday: 'narrow' })))));
}

/** The way to the suggestions page: it sits here, at the bottom of the home page, instead of in the menu. */
const contact = () => h('section', { class: 'card dashboard__contact', 'aria-labelledby': 'contact-title' },
  h('h2', { id: 'contact-title' }, fa.dash.contactTitle),
  h('p', { class: 'meta' }, fa.dash.contactText),
  h('a', { class: 'btn btn--quiet', href: '#/suggestions' }, fa.nav.suggestions));

export async function render({ go }) {
  const { dashboard } = await academicApi.dashboard();
  const [study, weekly, today, reminders, quizzes, tasks, xp, community] = await Promise.allSettled([
    studyApi.state(), groupsApi.weekly(), reviewApi.today(), workspaceApi.reminders(), quizApi.list(), workspaceApi.tasks({ status: 'open', page: 1, pageSize: 50 }), gamificationApi.xp(1, 100), communityApi.published(),
  ]);
  const retry = () => go('/', { t: Date.now() });
  const quiz = quizzes.status === 'fulfilled' ? suggestedQuiz(quizzes.value.quizzes) : null;
  const a = dashboard.assignments;
  const name = auth.get().user?.displayName ?? '';

  return h('div', { class: 'student-page dashboard' },
    h('header', { class: 'page-header' }, h('h1', {}, `${fa.dash.hello} `, h('bdi', {}, name)), h('p', { class: 'page-header__text' }, fa.dash.intro)),
    studyCard(study.status === 'fulfilled' ? study.value : null, go),
    today.status === 'fulfilled' && today.value.next.reason !== 'none' && !dashboard.openAttempts[0] ? reasonedStep(today.value.next) : nextStep(dashboard, quiz),
    reminders.status === 'fulfilled' ? reminderLine(reminders.value) : null,
    weekly.status === 'fulfilled' ? weeklyCard(weekly.value.challenge) : null,
    h('div', { class: 'card-grid dashboard__grid' },
      section(fa.today.mission, null, part(today, mission, retry)),
      today.status === 'fulfilled' && today.value.exams.length ? section(fa.today.exams, '/exams', countdown(today.value.exams)) : null,
      section(fa.dash.today, '/workspace/tasks', part(tasks, (v) => todayTasks(v, retry), retry)),
      section(fa.dash.upcoming, '/assignments', a.open.length ? h('ul', { class: 'item-list' }, a.open.map((x) => {
        const [label, kind] = assignmentState(x.state);
        return h('li', {}, h('a', { href: `#/assignments/${x.id}`, dir: 'auto' }, x.title), statusBadge(label, kind),
          x.dueAt ? h('span', { class: 'meta' }, h('bdi', {}, formatDateTime(x.dueAt))) : null);
      })) : empty(fa.academic.noAssignments), h('p', { class: 'meta' }, `${fa.academic.completedCount}: ${faNumber(a.completed)} / ${faNumber(a.total)}`)),
      section(fa.dash.suggested, '/quizzes', part(quizzes, () => (quiz ? h('div', {}, h('h3', { dir: 'auto' }, quiz.title),
        h('p', { class: 'meta' }, `${faNumber(quiz.questionCount)} ${fa.quiz.questions}`),
        h('a', { class: 'btn', href: `#/quizzes/${quiz.id}` }, fa.quiz.openQuiz)) : empty(fa.dash.noSuggested)), retry)),
      section(fa.dash.week, '/workspace/progress', part(xp, weekChart, retry)),
      section(fa.academic.upcomingExams, '/exams', dashboard.exams.length ? h('ul', { class: 'item-list' }, dashboard.exams.map((x) => {
        const [label, kind] = examLabel(x);
        return h('li', {}, h('a', { href: `#/exams/${x.id}`, dir: 'auto' }, x.title), statusBadge(label, kind), h('span', { class: 'meta' }, h('bdi', {}, formatDateTime(x.examAt))));
      })) : empty(fa.academic.noExams)),
      section(fa.academic.recentResults, '/quizzes', dashboard.recentResults.length ? h('ul', { class: 'item-list' }, dashboard.recentResults.map((x) => h('li', {},
        h('a', { href: `#/attempts/${x.attemptId}/result`, dir: 'auto' }, x.title), h('strong', {}, `${faNumber(x.percentage, { maximumFractionDigits: 1 })}٪`),
        h('span', { class: 'meta' }, h('bdi', {}, formatDateTime(x.submittedAt)))))) : empty(fa.academic.noRecentResults)),
      section(fa.dash.community, '/community', part(community, ({ quizzes: list }) => (list.length ? h('ul', { class: 'item-list' }, list.slice(0, 3).map((q) => h('li', {},
        h('a', { href: `#/quizzes/${q.id}`, dir: 'auto' }, q.title), h('span', { class: 'meta' }, `${faNumber(q.questionCount)} ${fa.quiz.questions}`)))) : empty(fa.dash.noCommunity)), retry)),
    ),
    contact());
}

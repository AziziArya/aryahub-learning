// Study groups joined with a code: members, weekly points and results of the group's quizzes.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { groupsApi } from '../../api/groups.js';
import { quizApi } from '../../api/quiz.js';
import { emptyState, confirmDialog } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge } from './common.js';
import { field, selectField, guard } from './workspace-common.js';
import { adminTag } from '../../ui/admin-tag.js';

export const title = fa.groups.title;

const transparency = () => h('details', { class: 'transparency' },
  h('summary', {}, h('span', {}, fa.groups.recordShort), ' ', h('span', { class: 'transparency__more' }, fa.academic.detail)), h('p', {}, fa.groups.recordDetail));

async function groupPage(id, go) {
  const t = fa.groups;
  const [{ group }, { quizzes }] = await Promise.all([groupsApi.show(id), quizApi.list()]);
  const reload = () => go('/groups', { id, r: Date.now().toString(36) });
  const ask = (text, action) => guard(async () => { if (await confirmDialog({ title: text, danger: true })) { await action(); } });
  const choices = quizzes.filter((q) => !group.quizzes.some((x) => x.id === q.id));
  const add = h('form', { class: 'sheet stack', onSubmit: guard(async () => { await groupsApi.addQuiz(id, new FormData(add).get('quizId')); reload(); }) },
    selectField(t.addQuiz, 'quizId', choices.map((q) => [q.id, q.title]), choices[0]?.id), h('button', { type: 'submit', class: 'btn btn--quiet' }, t.add));
  return h('div', { class: 'student-page stack' },
    pageHeader(group.name, `${faNumber(group.memberCount)} / ${faNumber(group.maxMembers)} ${t.members}`),
    card([h('p', {}, `${t.code}: `, h('bdi', { class: 'invite-code' }, group.code)), h('p', { class: 'meta' }, t.codeHint)], 'card--ribbon'),
    h('section', { class: 'section' }, h('h2', {}, t.ranking), h('ol', { class: 'item-list' }, group.members.map((m) => h('li', {},
      h('span', {}, h('bdi', {}, m.name), m.isAdmin ? adminTag() : null, m.isMe ? ` (${t.me})` : '', m.isOwner ? ` · ${t.owner}` : ''),
      h('span', {}, m.xp === null ? '—' : `${faNumber(m.xp)} XP`),
      group.isOwner && !m.isMe ? h('button', { type: 'button', class: 'link-button', 'aria-label': `${t.remove}: ${m.name}`, onClick: ask(`${t.remove}: ${m.name}`, async () => { await groupsApi.removeMember(id, m.userId); reload(); }) }, t.remove) : null)))),
    h('section', { class: 'section' }, h('h2', {}, t.quizzes),
      group.quizzes.length ? h('div', { class: 'card-grid' }, group.quizzes.map((q) => card([
        h('h3', { dir: 'auto' }, q.title),
        q.results.length ? h('ol', {}, q.results.map((r) => h('li', {}, h('bdi', {}, r.name), `: ${faNumber(r.percentage)}٪`))) : h('p', { class: 'meta' }, t.noResults),
        h('div', { class: 'row' }, h('a', { class: 'btn', href: `#/quizzes/${q.id}` }, t.open),
          h('button', { type: 'button', class: 'link-button', onClick: guard(async () => { await groupsApi.removeQuiz(id, q.id); reload(); }) }, t.removeQuiz)),
      ]))) : emptyState({ title: t.noQuizzes, inline: true }),
      choices.length ? add : null),
    h('div', { class: 'row' },
      h('a', { class: 'btn btn--quiet', href: '#/groups' }, t.back),
      group.isOwner
        ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: ask(t.deleteConfirm, async () => { await groupsApi.delete(id); go('/groups'); }) }, t.delete)
        : h('button', { type: 'button', class: 'btn btn--quiet', onClick: ask(t.leaveConfirm, async () => { await groupsApi.leave(id); go('/groups'); }) }, t.leave)),
    transparency());
}

export async function render({ query, go }) {
  const t = fa.groups;
  if (query.id) { return groupPage(query.id, go); }
  const { available, groups } = await groupsApi.mine();
  if (!available) { return h('div', { class: 'student-page stack' }, pageHeader(title, t.intro), emptyState({ title: t.unavailable, inline: true })); }
  const join = h('form', { class: 'sheet stack', onSubmit: guard(async () => { const { id } = await groupsApi.join(new FormData(join).get('code')); go('/groups', { id }); }) },
    h('h2', {}, t.joinTitle), field(t.code, '', { name: 'code', maxlength: 20, required: true, dir: 'ltr' }), h('button', { type: 'submit', class: 'btn' }, t.join));
  const create = h('form', { class: 'sheet stack', onSubmit: guard(async () => { const { id } = await groupsApi.create(new FormData(create).get('name')); go('/groups', { id }); }) },
    h('h2', {}, t.createTitle), field(t.name, '', { name: 'name', maxlength: 60, required: true }), h('button', { type: 'submit', class: 'btn btn--quiet' }, t.create));
  return h('div', { class: 'student-page stack' },
    pageHeader(title, t.intro),
    groups.length ? h('div', { class: 'card-grid' }, groups.map((g) => card([
      g.isOwner ? statusBadge(t.owner, 'info') : null, h('h2', { dir: 'auto' }, g.name), h('p', { class: 'meta' }, `${faNumber(g.members)} ${t.members}`),
      h('a', { class: 'btn', href: `#/groups?id=${g.id}` }, t.open),
    ]))) : emptyState({ title: t.empty, inline: true }),
    join, create, transparency());
}

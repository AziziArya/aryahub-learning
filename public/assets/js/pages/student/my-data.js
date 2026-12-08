// "My data": what is stored, a JSON copy of it, and deleting the account.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { api } from '../../core/api.js';
import { auth } from '../../core/auth.js';
import { faNumber } from '../../core/format.js';
import { confirmDialog } from '../../ui/feedback.js';
import { clearQueue } from '../../core/sync.js';
import { pageHeader, card } from './common.js';
import { field, guard } from './workspace-common.js';

export const title = fa.myData.title;

export async function render() {
  const t = fa.myData;
  const { counts } = await api.get('/api/me/data');
  const download = guard(async () => {
    const data = await api.get('/api/me/export');
    const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
    const link = h('a', { href: url, download: 'aryahub-my-data.json' });
    document.body.append(link); link.click(); link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  });
  const remove = h('form', { class: 'sheet stack', onSubmit: guard(async () => {
    if (!(await confirmDialog({ title: t.deleteConfirm, danger: true }))) { return; }
    await api.delete('/api/me', { body: { password: new FormData(remove).get('password'), confirm: true } });
    clearQueue();
    window.location.hash = '#/login';
    window.location.reload();
  }) },
  h('h2', {}, t.deleteTitle), h('p', {}, t.deleteText), h('p', { class: 'meta' }, t.anonymise),
  field(fa.profile.current, '', { name: 'password', type: 'password', required: true, dir: 'ltr' }),
  h('button', { type: 'submit', class: 'btn btn--quiet' }, t.deleteButton));
  return h('div', { class: 'student-page stack' },
    pageHeader(title, t.intro),
    card([h('h2', {}, t.stored), h('ul', { class: 'item-list' }, Object.entries(counts).map(([key, n]) => h('li', {}, h('span', {}, t.kinds[key] ?? key), h('strong', {}, faNumber(n)))))]),
    card([h('h2', {}, t.togetherTitle), h('p', {}, t.togetherText), h('h2', {}, t.studyComputedTitle), h('p', {}, t.studyComputedText)]),
    card([h('h2', {}, t.copyTitle), h('p', {}, t.copyText), h('button', { type: 'button', class: 'btn', onClick: download }, t.download)], 'card--ribbon'),
    auth.get().user.role === 'admin' ? h('p', { class: 'alert' }, t.adminStays) : remove);
}

import { confirmDialog } from '../../ui/feedback.js';
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime } from '../../core/format.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, field, selectField, formSheet, pagination, guard } from './workspace-common.js';
import { academicApi } from '../../api/academic.js';
import { card, statusBadge } from './common.js';

export const title = fa.workspace.notes;

function noteForm(note, subjects, go) {
  return formSheet(note ? fa.workspace.edit : fa.workspace.newNote, [
    field(fa.workspace.titleField, note?.title ?? '', { name: 'title', maxlength: 200, required: true }),
    field(fa.workspace.content, note?.content ?? '', { tag: 'textarea', name: 'content', maxlength: 20000, rows: 10 }),
    selectField(fa.workspace.subject, 'subjectId', [['', '—'], ...subjects.map((s) => [s.id, s.name])], note?.subjectId ?? ''),
    note ? h('label', { class: 'field' }, h('span', { class: 'field__label' }, fa.workspace.archived), h('input', { type: 'checkbox', name: 'archived', checked: note.archived })) : null,
  ], async (fd) => {
    const body = { title: fd.get('title'), content: fd.get('content'), subjectId: fd.get('subjectId') || null };
    if (note) body.archived = fd.get('archived') === 'on';
    await (note ? workspaceApi.updateNote(note.id, body) : workspaceApi.createNote(body));
    go('/workspace/notes');
  });
}

export async function render({ query, go }) {
  const archived = query.archived ?? 'false';
  const data = await workspaceApi.notes({ q: query.q ?? '', archived, subjectId: query.subjectId, page: query.page ?? 1, pageSize: 20 });
  if (query.new === '1' || query.edit) {
    const { subjects } = await academicApi.subjects();
    const note = query.edit ? (await workspaceApi.note(query.edit)).note : null;   // by id: an archived or later-page note can be edited too
    // A subject that is no longer active stays selectable, so saving the note does not drop it.
    if (note?.subjectId && !subjects.some((x) => x.id === note.subjectId)) { subjects.push({ id: note.subjectId, name: fa.workspace.subject }); }
    return h('div', { class: 'student-page stack' }, ...header(title, '', go), noteForm(note, subjects, go));
  }
  const search = h('form', { class: 'filter-bar filter-bar--form', onSubmit: (e) => { e.preventDefault(); const fd = new FormData(e.currentTarget); go('/workspace/notes', { q: fd.get('q'), archived }); } },
    field(fa.workspace.search, query.q ?? '', { name: 'q', maxlength: 100, required: false, placeholder: fa.workspace.search }),
    h('button', { type: 'submit', class: 'btn' }, fa.workspace.search),
    h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/workspace/notes', { archived: archived === 'true' ? 'false' : 'true' }) }, archived === 'true' ? fa.workspace.notArchived : fa.workspace.archived),
    h('a', { class: 'btn btn--quiet', href: '#/workspace/notes?new=1', onClick: (e) => { e.preventDefault(); go('/workspace/notes', { new: 1 }); } }, fa.workspace.newNote)
  );
  return h('div', { class: 'student-page stack' },
    ...header(title, '', go), search,
    data.notes.length ? h('div', { class: 'card-grid' }, data.notes.map((note) => card([
      h('div', { class: 'card__topline' }, statusBadge(note.archived ? fa.workspace.archived : fa.workspace.notArchived, note.archived ? '' : 'ok')),
      h('h2', {}, note.title), h('p', {}, note.excerpt),
      h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(note.updatedAt))),
      h('div', { class: 'row' },
        h('button', { type: 'button', class: 'btn', onClick: () => go('/workspace/notes', { edit: note.id }) }, fa.workspace.edit),
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: guard(async () => { if (await confirmDialog({ title: fa.workspace.deleteConfirm, danger: true })) { await workspaceApi.deleteNote(note.id); go('/workspace/notes', { archived }); } }) }, fa.workspace.delete)
      )
    ]))) : emptyState({ title: fa.workspace.noNotes, inline: true }),
    pagination(data.page, data.pageSize, data.total, go, '/workspace/notes', { q: query.q ?? '', archived })
  );
}

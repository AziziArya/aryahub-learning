// "Delete for good": asks first, shows exactly what goes with the choice, and offers archiving instead.
// The server counts the dependents again and checks the typed text itself.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { faNumber } from '../core/format.js';
import { announce } from '../core/a11y.js';
import { messageFor } from '../core/errors.js';
import { adminApi } from '../api/admin.js';

const T = fa.purge;
const KEPT = ['tasks', 'focusSessions'];

const lines = (counts, keys) => keys.map((key) => h('li', {}, `${T.counts[key]}: ${faNumber(counts[key])}`));

/** @param {{entity: string, ids: string[], onDone: () => void}} options */
export async function purgeDialog({ entity, ids, onDone }) {
  const { items, phrase } = await adminApi.purgePreview({ entity, ids });
  const opener = document.activeElement;
  const blocked = items.some((item) => item.blocked);
  const message = h('p', { class: 'field__error', role: 'alert' });
  const typed = phrase === null || blocked ? null : h('input', { id: 'purge-confirm', class: 'field__input', type: 'text', autocomplete: 'off', dir: 'auto' });

  const detail = (item) => {
    const keys = Object.keys(item.counts);
    const gone = keys.filter((key) => !KEPT.includes(key));
    const kept = keys.filter((key) => KEPT.includes(key));
    return h('li', { class: 'purge__item' }, h('strong', {}, h('bdi', {}, item.title)),
      keys.length === 0 ? h('p', { class: 'meta' }, T.nothing) : null,
      gone.length ? [h('p', { class: 'meta' }, item.blocked ? T.connected : T.goes), h('ul', {}, lines(item.counts, gone))] : null,
      kept.length ? [h('p', { class: 'meta' }, T.stays), h('ul', {}, lines(item.counts, kept))] : null);
  };

  const finish = async (work, said) => {
    message.textContent = '';
    for (const button of buttons.querySelectorAll('button')) { button.disabled = true; }
    try {
      await work();
      dialog.close();
      announce(said);
      onDone();
    } catch (error) {
      message.textContent = error?.code === 'CONFIRMATION_MISMATCH' ? T.mismatch : error?.code === 'PURGE_NEEDS_MIGRATION' ? T.needsMigration : error?.code === 'PURGE_BLOCKED' ? T.blocked : messageFor(error);
      for (const button of buttons.querySelectorAll('button')) { button.disabled = false; }
    }
  };
  const archive = () => (entity === 'quizzes' ? Promise.all(ids.map((id) => adminApi.archiveQuiz(id))) : adminApi.bulkContent({ entity, action: 'archive', ids }));

  const buttons = h('div', { class: 'button-row' },
    blocked ? null : h('button', { type: 'button', class: 'btn btn--danger', onClick: () => {
      if (typed && typed.value.trim() === '') { message.textContent = T.mismatch; typed.focus(); return; }
      finish(() => adminApi.purge({ entity, ids, confirm: typed?.value ?? '' }), T.deleted);
    } }, T.delete),
    h('button', { type: 'button', class: 'btn', onClick: () => finish(archive, T.archived) }, T.archive),
    h('button', { type: 'button', class: 'btn btn--quiet', autofocus: !typed, onClick: () => dialog.close() }, fa.common.cancel));

  const dialog = h('dialog', { class: 'purge', 'aria-labelledby': 'purge-title' },
    h('h2', { id: 'purge-title' }, T.title),
    h('p', {}, blocked ? T.blocked : `${T.sure} (${faNumber(items.length)} ${T.kinds[entity]})`),
    h('ul', { class: 'purge__list' }, items.map(detail)),
    blocked ? null : h('p', { class: 'meta' }, T.never),
    typed ? h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'purge-confirm' }, T.type, ' ', h('strong', {}, h('bdi', {}, phrase))), typed) : null,
    message, buttons);
  dialog.addEventListener('close', () => { dialog.remove(); opener?.focus?.(); });
  window.addEventListener('hashchange', () => dialog.close(), { once: true });
  document.body.append(dialog);
  dialog.showModal();
  typed?.focus();
}

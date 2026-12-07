// Shown, and nothing else, while the account still has the temporary password the administrator made.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { api } from '../../core/api.js';
import { loadMe, logout } from '../../core/auth.js';
import { authLayout } from '../../ui/auth-layout.js';
import { field, errorSummary, submitButton, showServerError } from '../../ui/form.js';

export const title = fa.newPassword.title;

export function render({ go }) {
  const current = field({ id: 'current', label: fa.newPassword.temporary, type: 'password', autocomplete: 'current-password', dir: 'ltr' });
  const password = field({ id: 'password', label: fa.auth.passwordNew, type: 'password', autocomplete: 'new-password', dir: 'ltr', hint: fa.auth.passwordHint });
  const repeat = field({ id: 'repeat', label: fa.auth.passwordRepeat, type: 'password', autocomplete: 'new-password', dir: 'ltr' });
  const summary = errorSummary(); const button = submitButton(fa.newPassword.submit); let busy = false;

  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    current.clear(); password.clear(); repeat.clear(); summary.hide();
    const length = [...password.value()].length; const items = [];
    if (current.value() === '') { items.push({ field: current, message: fa.validation.required }); }
    if (length < 10) { items.push({ field: password, message: fa.validation.passwordMin }); } else if (length > 128) { items.push({ field: password, message: fa.validation.passwordMax }); }
    if (password.value() !== repeat.value()) { items.push({ field: repeat, message: fa.validation.mismatch }); }
    if (items.length > 0) { summary.show(items); for (const i of items) { i.field.setError(i.message); } return; }
    busy = true; button.setBusy(true);
    try {
      await api.post('/api/auth/change-password', { currentPassword: current.value(), newPassword: password.value() });
      await loadMe();
      go('/');
    } catch (error) { showServerError(error, { current, password }, summary, { codeFields: { WRONG_PASSWORD: 'current', WEAK_PASSWORD: 'password', SAME_AS_TEMPORARY: 'password' } }); }
    finally { busy = false; button.setBusy(false); }
  };

  return authLayout(h('section', { class: 'sheet stack' }, h('h1', {}, fa.newPassword.title), h('p', {}, fa.newPassword.intro), summary.el,
    h('form', { class: 'stack', novalidate: true, onSubmit }, current.root, password.root, repeat.root, button.el),
    h('p', {}, h('button', { type: 'button', class: 'link-button', onClick: async () => { try { await logout(); } finally { go('/login'); } } }, fa.newPassword.logout))));
}

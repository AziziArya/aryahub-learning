// The emailed link arrives as /reset-password?token=...; main.js moves the token into memory and removes it from the address bar.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { api } from '../../core/api.js';
import { authLayout } from '../../ui/auth-layout.js';
import { field, errorSummary, submitButton, showServerError } from '../../ui/form.js';

export const title = fa.auth.resetTitle;

export function render({ resetToken }) {
  if (!resetToken) {
    return authLayout(h('section', { class: 'sheet stack' }, h('h1', {}, fa.auth.resetTitle), h('div', { class: 'alert alert--error', role: 'alert' }, fa.auth.resetNoToken), h('p', {}, h('a', { href: '#/forgot' }, fa.auth.toForgotAgain))));
  }
  const password = field({ id: 'password', label: fa.auth.passwordNew, type: 'password', autocomplete: 'new-password', dir: 'ltr', hint: fa.auth.passwordHint });
  const repeat = field({ id: 'repeat', label: fa.auth.passwordRepeat, type: 'password', autocomplete: 'new-password', dir: 'ltr' });
  const summary = errorSummary(); const button = submitButton(fa.auth.resetSubmit); let busy = false;
  const section = h('section', { class: 'sheet stack' });

  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    password.clear(); repeat.clear(); summary.hide();
    const length = [...password.value()].length; const items = [];
    if (length < 10) { items.push({ field: password, message: fa.validation.passwordMin }); } else if (length > 128) { items.push({ field: password, message: fa.validation.passwordMax }); }
    if (password.value() !== repeat.value()) { items.push({ field: repeat, message: fa.validation.mismatch }); }
    if (items.length > 0) { summary.show(items); for (const i of items) { i.field.setError(i.message); } return; }
    busy = true; button.setBusy(true);
    try {
      await api.post('/api/auth/reset-password', { token: resetToken, password: password.value() });
      section.replaceChildren(h('h1', {}, fa.auth.resetTitle), h('div', { class: 'alert alert--ok', role: 'status' }, fa.auth.resetDone), h('p', {}, h('a', { class: 'btn', href: '#/login' }, fa.auth.toLoginAfterReset)));
    } catch (error) { showServerError(error, { password }, summary, { codeFields: { WEAK_PASSWORD: 'password' } }); }
    finally { busy = false; button.setBusy(false); }
  };

  section.append(h('h1', {}, fa.auth.resetTitle), summary.el, h('form', { class: 'stack', novalidate: true, onSubmit }, password.root, repeat.root, button.el));
  return authLayout(section);
}

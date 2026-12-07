import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { login } from '../../core/auth.js';
import { safeNext } from '../../core/router.js';
import { authLayout } from '../../ui/auth-layout.js';
import { field, errorSummary, submitButton, showServerError, isEmail } from '../../ui/form.js';

export const title = fa.auth.loginTitle;

export function render({ query, go }) {
  const email = field({ id: 'email', label: fa.auth.email, type: 'email', autocomplete: 'username', dir: 'ltr', inputmode: 'email' });
  const password = field({ id: 'password', label: fa.auth.password, type: 'password', autocomplete: 'current-password', dir: 'ltr' });
  const summary = errorSummary(); const button = submitButton(fa.auth.loginSubmit); let busy = false;

  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    for (const f of [email, password]) { f.clear(); } summary.hide();
    const items = [];
    if (!isEmail(email.value().trim())) { items.push({ field: email, message: email.value().trim() === '' ? fa.validation.required : fa.validation.email }); }
    if (password.value() === '') { items.push({ field: password, message: fa.validation.required }); }
    if (items.length > 0) { summary.show(items); for (const i of items) { i.field.setError(i.message); } return; }
    busy = true; button.setBusy(true);
    try { await login(email.value().trim(), password.value()); go(safeNext(query.next)); }
    catch (error) { showServerError(error, { email, password }, summary); }
    finally { busy = false; button.setBusy(false); }
  };

  return authLayout(h('section', { class: 'sheet stack' }, h('h1', {}, fa.auth.loginTitle), h('p', { class: 'meta' }, fa.auth.oneDevice),
    query.reason === 'replaced' ? h('p', { class: 'alert alert--error', role: 'alert' }, fa.errors.SESSION_REPLACED) : null, summary.el,
    h('form', { class: 'stack', novalidate: true, onSubmit }, email.root, password.root, button.el),
    h('p', {}, h('a', { href: '#/forgot' }, fa.auth.toForgot)), h('p', {}, h('a', { href: '#/register' }, fa.auth.toRegister))));
}

import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { api } from '../../core/api.js';
import { authLayout } from '../../ui/auth-layout.js';
import { field, errorSummary, submitButton, showServerError, isEmail } from '../../ui/form.js';

export const title = fa.auth.forgotTitle;

export function render() {
  const email = field({ id: 'email', label: fa.auth.email, type: 'email', autocomplete: 'email', dir: 'ltr', inputmode: 'email' });
  const summary = errorSummary(); const button = submitButton(fa.auth.forgotSubmit); let busy = false;
  const section = h('section', { class: 'sheet stack' });

  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    email.clear(); summary.hide();
    const mail = email.value().trim();
    if (!isEmail(mail)) { const message = mail === '' ? fa.validation.required : fa.validation.email; summary.show([{ field: email, message }]); email.setError(message); return; }
    busy = true; button.setBusy(true);
    try {
      await api.post('/api/auth/forgot-password', { email: mail });
      section.replaceChildren(h('h1', {}, fa.auth.forgotTitle), h('div', { class: 'alert alert--ok', role: 'status' }, fa.auth.forgotDone), h('p', {}, h('a', { href: '#/login' }, fa.auth.toLoginAfterReset)));
    } catch (error) { showServerError(error, { email }, summary); }
    finally { busy = false; button.setBusy(false); }
  };

  section.append(h('h1', {}, fa.auth.forgotTitle), summary.el, h('form', { class: 'stack', novalidate: true, onSubmit }, email.root, button.el), h('p', {}, h('a', { href: '#/login' }, fa.auth.toLogin)));
  return authLayout(section);
}

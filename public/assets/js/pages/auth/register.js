import { h } from '../../core/dom.js';
import { fa, faRegisterForbidden } from '../../core/fa.js';
import { register } from '../../core/auth.js';
import { digitsToLatin } from '../../core/format.js';
import { authLayout } from '../../ui/auth-layout.js';
import { field, errorSummary, submitButton, showServerError, isEmail } from '../../ui/form.js';

export const title = fa.auth.registerTitle;

export function render({ go }) {
  const displayName = field({ id: 'displayName', label: fa.auth.displayName, autocomplete: 'name', maxlength: 60, hint: fa.auth.fullNameHint });
  const email = field({ id: 'email', label: fa.auth.email, type: 'email', autocomplete: 'email', dir: 'ltr', inputmode: 'email' });
  const password = field({ id: 'password', label: fa.auth.passwordNew, type: 'password', autocomplete: 'new-password', dir: 'ltr', hint: fa.auth.passwordHint });
  // the shell says whether this site asks for a code (true/false only, never the code); with open registration nothing claims it is needed
  const needed = document.querySelector('meta[name="invite-required"]') !== null;
  const inviteCode = field({ id: 'inviteCode', label: needed ? fa.auth.inviteCodeRequired : fa.auth.inviteCode, dir: 'ltr', hint: needed ? `${fa.auth.inviteNeeded} ${fa.auth.inviteHint}` : fa.auth.inviteHint });
  const fields = { displayName, email, password, inviteCode };
  const summary = errorSummary(); const button = submitButton(fa.auth.registerSubmit); let busy = false;

  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    for (const f of Object.values(fields)) { f.clear(); } summary.hide();
    const name = displayName.value().trim(); const mail = email.value().trim(); const items = [];
    if (name === '') { items.push({ field: displayName, message: fa.validation.required }); } else if ([...name].length > 60) { items.push({ field: displayName, message: fa.validation.nameMax }); } else if (name.split(/\s+/).filter((w) => /\p{L}/u.test(w)).length < 2) { items.push({ field: displayName, message: fa.validation.fullName }); }
    if (!isEmail(mail)) { items.push({ field: email, message: mail === '' ? fa.validation.required : fa.validation.email }); }
    if ([...password.value()].length < 10) { items.push({ field: password, message: fa.validation.passwordMin }); } else if ([...password.value()].length > 128) { items.push({ field: password, message: fa.validation.passwordMax }); }
    const code = digitsToLatin(inviteCode.value()).trim();
    if (code === '') { items.push({ field: inviteCode, message: fa.validation.required }); }
    if (items.length > 0) { summary.show(items); for (const i of items) { i.field.setError(i.message); } return; }
    const body = { displayName: name, email: mail, password: password.value(), inviteCode: code };
    busy = true; button.setBusy(true);
    try { await register(body); go('/'); }
    catch (error) { showServerError(error, fields, summary, { codeFields: { FULL_NAME_REQUIRED: 'displayName', EMAIL_TAKEN: 'email', WEAK_PASSWORD: 'password', FORBIDDEN: 'inviteCode' }, codeMessages: { FORBIDDEN: faRegisterForbidden } }); }
    finally { busy = false; button.setBusy(false); }
  };

  return authLayout(h('section', { class: 'sheet stack' }, h('h1', {}, fa.auth.registerTitle), h('p', { class: 'meta' }, fa.auth.oneDevice), summary.el,
    h('form', { class: 'stack', novalidate: true, onSubmit }, displayName.root, email.root, password.root, inviteCode.root, button.el),
    h('p', {}, h('a', { href: '#/login' }, fa.auth.toLogin))));
}

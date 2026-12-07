// Profile: the existing PATCH /api/me and POST /api/auth/change-password.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { api } from '../../core/api.js';
import { auth, loadMe } from '../../core/auth.js';
import { field, errorSummary, submitButton, showServerError } from '../../ui/form.js';
import { pageHeader, card } from './common.js';
import { CHOICES, readChoice, setChoice } from '../../core/display.js';

export const title = fa.profile.title;

/** One form card with its own error summary and success line. `run` returns client-side problems, or sends and returns null. */
function formCard(heading, parts, label, done, fields, run, options) {
  const summary = errorSummary(); const button = submitButton(label);
  const status = h('p', { class: 'alert alert--ok', role: 'status', hidden: true }, done);
  let busy = false;
  const onSubmit = async (event) => {
    event.preventDefault();
    if (busy) { return; }
    for (const f of Object.values(fields)) { f.clear(); } summary.hide(); status.hidden = true;
    busy = true; button.setBusy(true);
    try {
      const items = await run();
      if (items?.length) { summary.show(items); for (const i of items) { i.field.setError(i.message); } } else { status.hidden = false; }
    } catch (error) { showServerError(error, fields, summary, options); }
    finally { busy = false; button.setBusy(false); }
  };
  return card([h('h2', {}, heading), summary.el, status, h('form', { class: 'stack', novalidate: true, onSubmit }, parts, button.el)]);
}

/** Theme, text size and motion: kept on this device only. */
function displayCard() {
  const t = fa.display;
  return card([h('h2', {}, t.title), h('p', { class: 'meta' }, t.note), Object.entries(CHOICES).map(([key, values]) => h('div', { class: 'field' },
    h('label', { class: 'field__label', for: `display-${key}` }, t.labels[key]),
    h('select', { id: `display-${key}`, class: 'field__input', onChange: (event) => setChoice(key, event.currentTarget.value) },
      values.map((value) => h('option', { value, selected: readChoice(key) === value }, t.values[key][value || 'auto'])))))]);
}

export async function render() {
  await loadMe();
  const user = auth.get().user;
  const name = field({ id: 'displayName', label: fa.auth.displayName, maxlength: 60, autocomplete: 'name' });
  name.input.value = user.displayName;
  const visible = h('input', { type: 'checkbox', id: 'profile-leaderboard', checked: user.preferences?.showOnLeaderboard !== false });
  const current = field({ id: 'currentPassword', label: fa.profile.current, type: 'password', autocomplete: 'current-password', dir: 'ltr' });
  const next = field({ id: 'newPassword', label: fa.auth.passwordNew, type: 'password', autocomplete: 'new-password', dir: 'ltr', hint: fa.auth.passwordHint });

  return h('div', { class: 'student-page stack profile' }, pageHeader(fa.profile.title, fa.profile.intro),
    h('p', { class: 'meta' }, h('bdi', {}, user.email)),
    h('a', { class: 'btn btn--quiet', href: '#/my-data' }, fa.myData.title),
    displayCard(),
    formCard(fa.profile.account, [name.root, h('label', { class: 'export-form__check' }, visible, h('span', {}, fa.profile.leaderboard))], fa.profile.save, fa.profile.saved, { displayName: name }, async () => {
      const value = name.value().trim();
      if (!value) { return [{ field: name, message: fa.validation.required }]; }
      await api.patch('/api/me', { displayName: value, showOnLeaderboard: visible.checked });
      await loadMe();
      return null;
    }, { codeFields: { FULL_NAME_REQUIRED: 'displayName' } }),
    formCard(fa.profile.password, [current.root, next.root], fa.profile.change, fa.profile.changed, { currentPassword: current, newPassword: next }, async () => {
      if (!current.value()) { return [{ field: current, message: fa.validation.required }]; }
      if ([...next.value()].length < 10) { return [{ field: next, message: fa.validation.passwordMin }]; }
      await api.post('/api/auth/change-password', { currentPassword: current.value(), newPassword: next.value() });
      current.input.value = ''; next.input.value = '';
      return null;
    }, { codeFields: { WRONG_PASSWORD: 'currentPassword', WEAK_PASSWORD: 'newPassword' } }));
}

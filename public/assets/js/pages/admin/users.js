import { h, replaceChildrenOf } from '../../core/dom.js';
import { adminApi } from '../../api/admin.js';
import { auth } from '../../core/auth.js';
import { messageFor } from '../../core/errors.js';
import { faNumber } from '../../core/format.js';
import { page, badge, date } from './common.js';
import { fa } from '../../core/fa.js';
import { confirmDialog } from '../../ui/feedback.js';

export const title = 'مدیریت کاربران';

const PAGE_SIZE = 25;
const ROLES = { student: 'دانش‌آموز', admin: 'مدیر' };
const STATUSES = { active: 'فعال', suspended: 'معلق', disabled: 'غیرفعال', pending: 'در انتظار' };
const STATUS_TONE = { active: 'ok', suspended: 'warn', disabled: 'bad', pending: 'info' };
const BLOCKERS = {
  self: 'این حساب خود شماست و حذف حساب خودتان ممکن نیست.',
  not_student: 'فقط حساب دانش‌آموز حذف می‌شود. اگر این حساب باید حذف شود، اول نقش آن را به «دانش‌آموز» تغییر دهید و ذخیره کنید.',
};
const ACTIVITY = [
  ['quizAttempts', 'تلاش در آزمون'], ['submittedAttempts', 'آزمون تکمیل‌شده'], ['createdQuizzes', 'آزمون ساخته‌شده'], ['publishedQuizzes', 'آزمون منتشرشده'],
  ['ratings', 'امتیازی که داده'], ['reports', 'گزارشی که داده'], ['feedback', 'بازخورد'], ['tasks', 'کار'], ['notes', 'یادداشت'], ['goals', 'هدف'],
  ['focusSessions', 'جلسهٔ تمرکز'], ['badges', 'نشان'], ['xp', 'امتیاز تجربه (XP)'], ['devices', 'دستگاه'], ['flaggedDevices', 'دستگاه مشکوک'],
];

const options = (map, current) => Object.entries(map).map(([value, label]) => h('option', { value, selected: value === current }, label));
const labelled = (id, text, control) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, text), control);
const notice = (kind, text) => h('div', { class: `alert alert--${kind}`, role: kind === 'error' ? 'alert' : 'status' }, h('p', {}, text));
const wordsOf = (name) => name.trim().split(/\s+/).filter((w) => /\p{L}/u.test(w));

export async function render({ go }) {
  const state = { q: '', role: '', accountStatus: '', page: 1, selected: null, token: 0 };
  const message = h('div', { 'aria-live': 'polite' });
  const listBox = h('div', {});
  const detailBox = h('div', {});
  const say = (kind, text) => replaceChildrenOf(message, text ? notice(kind, text) : null);

  // ---- the list ----
  const search = h('input', { id: 'user-q', class: 'field__input', type: 'search', dir: 'auto', placeholder: 'نام یا ایمیل' });
  const role = h('select', { id: 'user-role', class: 'field__input' }, h('option', { value: '' }, 'همه'), options(ROLES, ''));
  const status = h('select', { id: 'user-status', class: 'field__input' }, h('option', { value: '' }, 'همه'), options(STATUSES, ''));
  const filters = h('form', { class: 'user-filters', role: 'search', onSubmit: (event) => {
    event.preventDefault();
    Object.assign(state, { q: search.value.trim(), role: role.value, accountStatus: status.value, page: 1 });
    loadList();
  } },
  labelled('user-q', 'جست‌وجو', search), labelled('user-role', 'نقش', role), labelled('user-status', 'وضعیت', status),
  h('button', { type: 'submit', class: 'btn' }, 'اعمال'));

  async function loadList() {
    const token = ++state.token;
    replaceChildrenOf(listBox, h('p', { class: 'meta' }, 'در حال بارگذاری…'));
    try {
      const d = await adminApi.users({ page: state.page, pageSize: PAGE_SIZE, q: state.q, role: state.role, accountStatus: state.accountStatus });
      if (token !== state.token) { return; }
      const users = d.users ?? [];
      const pages = Math.max(1, Math.ceil((d.total ?? 0) / PAGE_SIZE));
      const rows = users.map((x) => h('tr', { class: x.id === state.selected ? 'user-table__selected' : '' },
        h('td', { 'data-label': 'کاربر' }, h('button', { type: 'button', class: 'link-button', onClick: () => openUser(x.id) }, h('bdi', {}, x.displayName || '—'))),
        h('td', { 'data-label': 'ایمیل' }, h('bdi', { dir: 'ltr' }, x.email)),
        h('td', { 'data-label': 'نقش' }, ROLES[x.role] ?? x.role),
        h('td', { 'data-label': 'وضعیت' }, badge(STATUSES[x.accountStatus] ?? x.accountStatus, STATUS_TONE[x.accountStatus] ?? 'info')),
        h('td', { 'data-label': 'آخرین ورود' }, date(x.lastLoginAt)),
        h('td', { 'data-label': 'دستگاه' }, faNumber(x.deviceCount || 0))));
      replaceChildrenOf(listBox,
        h('p', { class: 'meta' }, `${faNumber(d.total ?? 0)} کاربر`),
        users.length === 0 ? h('p', {}, 'کاربری با این شرایط پیدا نشد.') : h('div', { class: 'user-table-wrap' },
          h('table', { class: 'user-table' },
            h('thead', {}, h('tr', {}, ['کاربر', 'ایمیل', 'نقش', 'وضعیت', 'آخرین ورود', 'دستگاه'].map((t) => h('th', { scope: 'col' }, t)))),
            h('tbody', {}, rows))),
        h('nav', { class: 'button-row', 'aria-label': 'صفحه‌بندی' },
          h('button', { type: 'button', class: 'btn btn--quiet', disabled: state.page <= 1, onClick: () => { state.page -= 1; loadList(); } }, 'صفحهٔ قبل'),
          h('span', { class: 'meta' }, `صفحهٔ ${faNumber(state.page)} از ${faNumber(pages)}`),
          h('button', { type: 'button', class: 'btn btn--quiet', disabled: state.page >= pages, onClick: () => { state.page += 1; loadList(); } }, 'صفحهٔ بعد')));
    } catch (error) {
      if (token === state.token) { replaceChildrenOf(listBox, notice('error', messageFor(error))); }
    }
  }

  // ---- one account ----
  async function openUser(id) {
    state.selected = id;
    replaceChildrenOf(detailBox, h('p', { class: 'meta' }, 'در حال بارگذاری…'));
    try {
      const d = await adminApi.user(id);
      replaceChildrenOf(detailBox, card(d.user));
      detailBox.querySelector('h2')?.focus();
    } catch (error) {
      replaceChildrenOf(detailBox, notice('error', messageFor(error)));
      if (error.status === 404) { state.selected = null; loadList(); }
    }
  }

  function card(u) {
    const isSelf = u.id === auth.get().user?.id;
    const name = h('input', { id: 'edit-name', class: 'field__input', type: 'text', value: u.displayName, maxlength: 60, autocomplete: 'off', disabled: isSelf });
    const roleSelect = h('select', { id: 'edit-role', class: 'field__input', disabled: isSelf }, options(ROLES, u.role));
    const statusSelect = h('select', { id: 'edit-status', class: 'field__input', disabled: isSelf }, options(STATUSES, u.accountStatus));
    const nameError = h('p', { class: 'field__error', hidden: true });
    const result = h('div', { 'aria-live': 'polite' });

    const save = async (event) => {
      event.preventDefault();
      nameError.hidden = true; replaceChildrenOf(result);
      const body = {};
      const newName = name.value.trim();
      if (newName !== u.displayName) {
        if (newName === '') { nameError.textContent = 'نام را بنویسید.'; nameError.hidden = false; return; }
        if ([...newName].length > 60) { nameError.textContent = 'نام حداکثر ۶۰ نویسه باشد.'; nameError.hidden = false; return; }
        if (wordsOf(newName).length < 2) { nameError.textContent = 'نام و نام خانوادگی را با هم وارد کنید (دست‌کم دو کلمه).'; nameError.hidden = false; return; }
        body.displayName = newName;
      }
      if (roleSelect.value !== u.role) { body.role = roleSelect.value; }
      if (statusSelect.value !== u.accountStatus) { body.accountStatus = statusSelect.value; }
      if (Object.keys(body).length === 0) { replaceChildrenOf(result, notice('ok', 'تغییری برای ذخیره نیست.')); return; }
      try {
        await adminApi.patchUser(u.id, body);
        say('ok', 'تغییرات ذخیره شد.');
        await openUser(u.id);
        loadList();
      } catch (error) {
        if (error.code === 'FULL_NAME_REQUIRED') { nameError.textContent = messageFor(error); nameError.hidden = false; } else { replaceChildrenOf(result, notice('error', messageFor(error))); }
      }
    };

    return h('section', { class: 'card user-detail', 'aria-labelledby': 'user-detail-title' },
      h('h2', { id: 'user-detail-title', tabindex: '-1' }, h('bdi', {}, u.displayName || '—')),
      h('p', {}, h('bdi', { dir: 'ltr' }, u.email), ' ', badge(ROLES[u.role] ?? u.role, 'info'), ' ', badge(STATUSES[u.accountStatus] ?? u.accountStatus, STATUS_TONE[u.accountStatus] ?? 'info')),
      h('p', { class: 'meta' }, `ثبت‌نام: ${date(u.createdAt)} — آخرین ورود: ${date(u.lastLoginAt)}`),
      h('dl', { class: 'activity-grid' }, ACTIVITY.map(([key, label]) => h('div', {}, h('dt', {}, label), h('dd', {}, faNumber(u.activity?.[key] ?? 0))))),
      h('form', { class: 'stack', novalidate: true, onSubmit: save },
        h('h3', {}, 'ویرایش مشخصات'),
        isSelf ? h('p', { class: 'meta' }, 'مشخصات حساب خودتان از این‌جا قابل تغییر نیست.') : null,
        h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'edit-name' }, 'نام و نام خانوادگی'), name, nameError),
        labelled('edit-role', 'نقش', roleSelect), labelled('edit-status', 'وضعیت حساب', statusSelect),
        h('button', { type: 'submit', class: 'btn', disabled: isSelf }, 'ذخیره'), result),
      temporary(u),
      deletion(u),
      h('p', {}, h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => { state.selected = null; replaceChildrenOf(detailBox); loadList(); } }, 'بستن')));
  }

  function temporary(u) {
    const t = u.temporaryAccess ?? { available: false };
    const heading = h('h3', { id: 'temp-title' }, fa.tempPassword.title);
    if (!t.available) { return h('section', { 'aria-labelledby': 'temp-title' }, heading, h('p', { class: 'meta' }, fa.tempPassword.unavailable)); }
    const own = h('input', { id: 'temp-own', class: 'field__input', type: 'text', dir: 'ltr', autocomplete: 'off', maxlength: 128, spellcheck: 'false' });
    const result = h('div', { 'aria-live': 'polite' });
    const create = async () => {
      replaceChildrenOf(result);
      const body = {};
      if (own.value !== '') {
        if ([...own.value].length < 12) { replaceChildrenOf(result, notice('error', fa.tempPassword.tooShort)); return; }
        body.password = own.value;
      }
      if (!await confirmDialog({ title: fa.tempPassword.confirm, danger: true })) { return; }
      try {
        const r = await adminApi.temporaryPassword(u.id, body);
        own.value = '';
        const shown = h('input', { class: 'field__input', type: 'text', dir: 'ltr', readonly: true, value: r.password, 'aria-label': fa.tempPassword.title });
        const copy = h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
          shown.select();
          try { await navigator.clipboard.writeText(r.password); copy.textContent = fa.tempPassword.copied; } catch { /* the text is selected: it can be copied by hand */ }
        } }, fa.tempPassword.copy);
        replaceChildrenOf(result, h('div', { class: 'alert alert--ok' }, h('p', {}, h('strong', {}, fa.tempPassword.once)), shown, copy,
          h('p', { class: 'meta' }, `${fa.tempPassword.expires} ${date(r.expiresAt)}`)));
      } catch (error) { replaceChildrenOf(result, notice('error', messageFor(error))); }
    };
    return h('section', { 'aria-labelledby': 'temp-title' }, heading, h('p', {}, fa.tempPassword.about),
      t.active ? notice('warn', t.expired ? fa.tempPassword.expired : fa.tempPassword.active) : null,
      labelled('temp-own', fa.tempPassword.own, own), h('p', { class: 'meta' }, fa.tempPassword.ownHint),
      h('button', { type: 'button', class: 'btn', onClick: create }, fa.tempPassword.create), result);
  }

  function deletion(u) {
    const d = u.deletion ?? { allowed: false, blockers: [] };
    if (!d.allowed) {
      return h('section', { class: 'danger-zone', 'aria-labelledby': 'delete-title' }, h('h3', { id: 'delete-title' }, 'حذف کامل'),
        h('p', {}, 'حذف این حساب ممکن نیست:'), h('ul', {}, d.blockers.map((b) => h('li', {}, BLOCKERS[b] ?? 'این حساب را نمی‌توان حذف کرد.'))));
    }
    const confirm = h('input', { id: 'delete-confirm', class: 'field__input', type: 'email', dir: 'ltr', autocomplete: 'off', inputmode: 'email' });
    const button = h('button', { type: 'button', class: 'btn btn--danger', disabled: true }, 'حذف کامل حساب');
    const result = h('div', { 'aria-live': 'polite' });
    const matches = () => confirm.value.trim() === u.email;
    confirm.addEventListener('input', () => { button.disabled = !matches(); });
    button.addEventListener('click', async () => {
      if (!matches()) { return; }
      button.disabled = true; replaceChildrenOf(result);
      try {
        await adminApi.deleteUser(u.id, u.email);
        state.selected = null; replaceChildrenOf(detailBox);
        say('ok', 'حساب برای همیشه حذف شد.');
        loadList();
      } catch (error) {
        button.disabled = !matches();
        replaceChildrenOf(result, notice('error', messageFor(error)));
        if (error.status === 404) { state.selected = null; loadList(); }
      }
    });
    return h('section', { class: 'danger-zone', 'aria-labelledby': 'delete-title' },
      h('h3', { id: 'delete-title' }, 'حذف کامل'),
      h('p', {}, h('strong', {}, 'این کار برگشت‌پذیر نیست.')),
      h('ul', {},
        h('li', {}, h('strong', {}, 'پاک می‌شود: '), `حساب و پروفایل، دستگاه‌ها و نشست‌ها، همهٔ تلاش‌ها و پاسخ‌ها و تاریخچهٔ پاسخ‌ها، امتیازها و نشان‌ها، کارها، یادداشت‌ها، هدف‌ها و جلسه‌های تمرکز، بازخوردها، گزارش‌ها و امتیازهایی که داده، رویدادهای تحلیلی و امنیتی این حساب، و ${faNumber(d.quizzesDeleted ?? 0)} آزمونی که ساخته و هرگز منتشر نشده است.`),
        h('li', {}, h('strong', {}, 'بایگانی می‌شود: '), `${faNumber(d.quizzesArchived ?? 0)} آزمونِ منتشرشده یا استفاده‌شده توسط دیگران. این آزمون‌ها بایگانی می‌شوند و سازندهٔ آن‌ها «حساب حذف‌شده» نمایش داده می‌شود، تا نتیجهٔ دانش‌آموزان دیگر بماند.`),
        h('li', {}, h('strong', {}, 'می‌ماند: '), 'گزارش مدیریتی (audit) فقط با شناسهٔ داخلی، بدون نام و ایمیل، و همهٔ داده‌های دانش‌آموزان دیگر.'),
        h('li', {}, h('strong', {}, 'اثر جانبی: '), 'امتیاز سازندگان (creatorScore) و میانگین امتیاز آزمون‌ها ممکن است کمی تغییر کند.')),
      labelled('delete-confirm', 'برای تأیید، ایمیل این کاربر را دقیقاً همان‌طور که در بالا نوشته شده تایپ کنید:', confirm),
      button, result);
  }

  loadList();
  return page(title, 'جست‌وجو، ویرایش و حذف کامل حساب‌ها.', go, '/admin/users', message, filters, detailBox, listBox);
}

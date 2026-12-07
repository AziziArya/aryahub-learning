// Admin: download pseudonymous research datasets (CSV/JSON). The server decides what is exported; this page only picks dataset,
// window and format. Dates are whole UTC days: "to" is inclusive here and sent to the server as the next midnight (half-open range).
import { h } from '../../core/dom.js';
import { download } from '../../core/api.js';
import { announce } from '../../core/a11y.js';
import { messageFor } from '../../core/errors.js';
import { faNumber } from '../../core/format.js';
import { page } from './common.js';

export const title = 'خروجی داده';

const DATASETS = [
  ['students', 'دانش‌آموزان (شناسهٔ تحلیلی و ماه ثبت‌نام)'],
  ['quiz_attempts', 'تلاش‌های آزمون'],
  ['quiz_answers', 'پاسخ هر سؤال'],
  ['answer_events', 'تاریخچهٔ ذخیرهٔ پاسخ‌ها (هر تغییر پاسخ)'],
  ['items', 'شناسنامهٔ سؤال‌ها (بدون متن سؤال)'],
  ['events', 'رویدادهای یادگیری'],
  ['xp', 'امتیاز تجربه (XP)'],
  ['workspace_daily', 'خلاصهٔ روزانهٔ فضای کار'],
  ['student_weekly', 'خلاصهٔ هفتگی با زمان نسبی (بدون تاریخ و شناسهٔ تحلیلی)'],
];
const MAX_DAYS = 90;
const DAY = 86400000;
const MESSAGES = {
  EXPORT_TOO_LARGE: 'تعداد ردیف‌های این خروجی از سقف مجاز بیشتر است. بازهٔ کوتاه‌تری انتخاب کنید.',
  RATE_LIMITED: 'در یک ساعت حداکثر ۱۰ خروجی مجاز است. کمی بعد دوباره تلاش کنید.',
  VALIDATION_ERROR: 'بازه یا گزینه‌ها پذیرفته نشد. تاریخ‌ها را بررسی کنید (حداکثر ۹۰ روز).',
  MIGRATION_PENDING: 'این خروجی به به‌روزرسانی پایگاه داده (migration 010) نیاز دارد. اول آن را در صفحهٔ setup اجرا کنید.',
};

const isoDay = (ms) => new Date(ms).toISOString().slice(0, 10);
const dayMs = (value) => (/^\d{4}-\d{2}-\d{2}$/.test(value) ? Date.parse(`${value}T00:00:00Z`) : Number.NaN);

function select(id, label, options) {
  const input = h('select', { id, name: id, class: 'field__input' }, ...options.map(([value, text]) => h('option', { value }, text)));
  return { input, root: h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), input) };
}

function dateField(id, label, value) {
  const input = h('input', { id, name: id, type: 'date', class: 'field__input', dir: 'ltr', value, required: true });
  return { input, root: h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), input) };
}

export async function render({ go }) {
  const today = Date.parse(`${isoDay(Date.now())}T00:00:00Z`);
  const dataset = select('export-dataset', 'مجموعه‌داده', DATASETS);
  const format = select('export-format', 'قالب فایل', [['csv', 'CSV (جدول)'], ['json', 'JSON']]);
  const from = dateField('export-from', 'از تاریخ (UTC)', isoDay(today - 29 * DAY));
  const to = dateField('export-to', 'تا تاریخ (UTC، خود این روز هم حساب می‌شود)', isoDay(today));
  const bomInput = h('input', { id: 'export-bom', type: 'checkbox', class: 'export-form__check-input' });
  const bom = h('div', { class: 'export-form__check' }, bomInput, h('label', { for: 'export-bom' }, 'افزودن BOM برای باز کردن درست فارسی در Excel'));
  const minInput = h('input', { id: 'export-min', type: 'number', class: 'field__input', dir: 'ltr', min: 1, max: 1000, step: 1, value: 5 });
  const minStudents = h('div', { class: 'field export-form__wide' }, h('label', { class: 'field__label', for: 'export-min' }, 'حداقل تعداد دانش‌آموز در هر هفته'), minInput,
    h('p', { class: 'export-form__note' }, 'پیش‌فرض ۵ است. هرچه کمتر باشد، خطر شناسایی دوبارهٔ دانش‌آموز بیشتر است (با ۱ هیچ هفته‌ای حذف نمی‌شود). پایین آوردن آن فقط با رضایت مکتوب.'));
  const syncMin = () => { minStudents.hidden = dataset.input.value !== 'student_weekly'; };
  dataset.input.addEventListener('change', syncMin);
  syncMin();
  const status = h('p', { class: 'export-form__status', role: 'status' });
  const error = h('div', { class: 'alert alert--error', role: 'alert', tabindex: '-1', hidden: true });
  const button = h('button', { type: 'submit', class: 'btn export-form__submit' }, 'دریافت فایل');
  let busy = false;

  const syncBom = () => { const csv = format.input.value === 'csv'; bomInput.disabled = !csv; if (!csv) { bomInput.checked = false; } };
  format.input.addEventListener('change', syncBom);
  syncBom();

  const fail = (text) => { error.replaceChildren(h('strong', {}, 'خطا'), h('p', {}, text)); error.hidden = false; error.focus(); };

  async function submit(event) {
    event.preventDefault();
    if (busy) { return; }
    error.hidden = true; status.textContent = '';
    const start = dayMs(from.input.value); const end = dayMs(to.input.value);
    if (Number.isNaN(start) || Number.isNaN(end)) { fail('هر دو تاریخ را وارد کنید.'); return; }
    if (end < start) { fail('«تا تاریخ» نباید پیش از «از تاریخ» باشد.'); return; }
    if ((end - start) / DAY + 1 > MAX_DAYS) { fail(`بازه حداکثر ${faNumber(MAX_DAYS)} روز است.`); return; }
    const weekly = dataset.input.value === 'student_weekly';
    const min = Number(minInput.value);
    if (weekly && !(Number.isInteger(min) && min >= 1 && min <= 1000)) { fail('حداقل تعداد دانش‌آموز باید عددی از ۱ تا ۱۰۰۰ باشد.'); return; }
    busy = true; button.setAttribute('aria-disabled', 'true'); button.textContent = 'در حال آماده‌سازی…';
    status.textContent = 'در حال آماده‌سازی فایل. برای بازه‌های بزرگ ممکن است کمی طول بکشد.';
    try {
      const query = { from: `${isoDay(start)}T00:00:00Z`, to: `${isoDay(end + DAY)}T00:00:00Z`, format: format.input.value, bom: bomInput.checked ? 1 : null, minStudents: weekly ? min : null };
      const { blob, filename } = await download(`/api/admin/export/${encodeURIComponent(dataset.input.value)}`, { query });
      const url = URL.createObjectURL(blob);
      const link = h('a', { href: url, download: filename, hidden: true });
      document.body.append(link); link.click(); link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 10000);
      status.textContent = `فایل ${filename} آماده شد و دانلود آن شروع شد.`;
      announce(status.textContent);
    } catch (e) {
      status.textContent = '';
      fail(MESSAGES[e?.code] ?? messageFor(e));
    } finally {
      busy = false; button.removeAttribute('aria-disabled'); button.textContent = 'دریافت فایل';
    }
  }

  const form = h('form', { class: 'export-form', novalidate: true, onSubmit: submit },
    dataset.root, format.root, from.root, to.root, minStudents, bom, error, button, status);
  return page(title, 'دادهٔ دانش‌آموزان بدون نام، ایمیل یا متن آزاد، فقط با شناسهٔ تحلیلی. هر خروجی در گزارش مدیریتی ثبت می‌شود.', go, '/admin/export',
    h('section', { class: 'section' }, h('h2', {}, 'دریافت مجموعه‌داده'), form,
      h('p', { class: 'export-form__note' }, 'شرح ستون‌ها در docs/analytics/dataset-dictionary.md آمده است.')));
}

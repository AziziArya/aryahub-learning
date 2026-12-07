// Persian presentation of numbers and dates. The API always speaks Latin digits and UTC/ISO; conversion happens only for display.
// Everything is shown in Tehran time with the Jalali calendar, whatever the device is set to.
const LOCALE = 'fa-IR';
const PERSIAN_DIGITS = '۰۱۲۳۴۵۶۷۸۹';
const ARABIC_DIGITS = '٠١٢٣٤٥٦٧٨٩';
export const TIME_ZONE = 'Asia/Tehran';
const DAY = 86400000;
// Right-to-left isolate: a date keeps its reading order (day, month, year, time) wherever it is placed.
const RLI = '\u2067';
const PDI = '\u2069';

/** Number -> Persian digits (no grouping by default: these are counts and scores, not money). */
export function faNumber(value, options = {}) {
  return new Intl.NumberFormat(LOCALE, { useGrouping: false, ...options }).format(value);
}

/** Persian/Arabic-Indic digits in a typed string -> Latin digits, for values that go to the API (never for passwords). */
export function digitsToLatin(text) {
  return String(text).replace(/[۰-۹٠-٩]/g, (ch) => {
    const p = PERSIAN_DIGITS.indexOf(ch);
    return String(p >= 0 ? p : ARABIC_DIGITS.indexOf(ch));
  });
}

const valid = (value) => { const d = new Date(value); return Number.isNaN(d.getTime()) ? null : d; };

function parts(formatter, date) {
  const out = {};
  for (const p of formatter.formatToParts(date)) { out[p.type] = p.value; }
  return out;
}

const gregorian = new Intl.DateTimeFormat('en-CA', { timeZone: TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
const jalali = new Intl.DateTimeFormat('en-US-u-ca-persian-nu-latn', { timeZone: TIME_ZONE, year: 'numeric', month: 'numeric', day: 'numeric' });

/** The Gregorian wall clock in Tehran: { year, month, day, hour, minute } as numbers. */
export function tehranClock(value) {
  const p = parts(gregorian, new Date(value));
  return { year: Number(p.year), month: Number(p.month), day: Number(p.day), hour: Number(p.hour) % 24, minute: Number(p.minute) };
}

/** The Jalali calendar day in Tehran: { year, month, day } as numbers. */
export function jalaliParts(value) {
  const p = parts(jalali, new Date(value));
  return { year: Number.parseInt(p.year, 10), month: Number(p.month), day: Number(p.day) };
}

const pad = (n) => String(n).padStart(2, '0');

/** 'YYYY-MM-DD' of the Tehran day holding this instant. */
export function dayKey(value = Date.now()) {
  const c = tehranClock(value);
  return `${c.year}-${pad(c.month)}-${pad(c.day)}`;
}

/** The instant (milliseconds) at which the Tehran wall clock shows these Gregorian numbers. */
export function tehranInstant(year, month, day, hour = 0, minute = 0) {
  const wall = Date.UTC(year, month - 1, day, hour, minute);
  const offset = (at) => { const c = tehranClock(at); return Date.UTC(c.year, c.month - 1, c.day, c.hour, c.minute) - Math.floor(at / 60000) * 60000; };
  return wall - offset(wall - offset(wall));
}

/** Start of the Tehran day of 'YYYY-MM-DD', and the same for the day `n` days later. */
export function dayStart(key) { const [y, m, d] = key.split('-').map(Number); return tehranInstant(y, m, d); }
export function addDays(key, n) { const [y, m, d] = key.split('-').map(Number); return new Date(Date.UTC(y, m - 1, d + n)).toISOString().slice(0, 10); }

/** ISO instant -> value of a datetime-local input, in Tehran time. */
export function toLocalInput(iso) {
  if (!iso || !valid(iso)) { return ''; }
  const c = tehranClock(iso);
  return `${c.year}-${pad(c.month)}-${pad(c.day)}T${pad(c.hour)}:${pad(c.minute)}`;
}

/** Value of a datetime-local input (read as Tehran time) -> ISO instant, or null. */
export function fromLocalInput(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(String(value ?? ''));
  return m ? new Date(tehranInstant(Number(m[1]), Number(m[2]), Number(m[3]), Number(m[4]), Number(m[5]))).toISOString() : null;
}

/** Jalali date text in Tehran: "۱۶ آذر ۱۴۰۵" by default; other Intl options give other shapes (for example a weekday). */
export function formatDate(iso, options = null) {
  const date = valid(iso);
  if (!date) { return ''; }
  const base = `${LOCALE}-u-ca-persian`;
  if (options) { return RLI + new Intl.DateTimeFormat(base, { ...options, timeZone: TIME_ZONE }).format(date) + PDI; }
  const p = parts(new Intl.DateTimeFormat(base, { timeZone: TIME_ZONE, year: 'numeric', month: 'long', day: 'numeric' }), date);
  return `${RLI}${p.day} ${p.month} ${p.year}${PDI}`;
}

export function formatTime(iso) {
  const date = valid(iso);
  return date ? new Intl.DateTimeFormat(LOCALE, { timeZone: TIME_ZONE, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date) : '';
}

export function formatDateTime(iso) {
  return valid(iso) ? `${RLI}${formatDate(iso).slice(1, -1)}، ساعت ${formatTime(iso)}${PDI}` : '';
}

/** Calendar days in Tehran from `now` to `iso`, in words ("فردا", "۳ روز پیش"). */
export function relativeDays(iso, now = Date.now()) {
  if (!valid(iso)) { return ''; }
  const days = Math.round((dayStart(dayKey(iso)) - dayStart(dayKey(now))) / DAY);
  return new Intl.RelativeTimeFormat(LOCALE, { numeric: 'auto' }).format(days, 'day');
}

/** "۵ دقیقه پیش", "۲ ساعت دیگر"; a day or more away falls back to relativeDays. */
export function relativeTime(iso, now = Date.now()) {
  const date = valid(iso);
  if (!date) { return ''; }
  const diff = date.getTime() - now;
  const rtf = new Intl.RelativeTimeFormat(LOCALE, { numeric: 'auto' });
  if (Math.abs(diff) < 60000) { return 'همین حالا'; }
  if (Math.abs(diff) < 3600000) { return rtf.format(Math.round(diff / 60000), 'minute'); }
  if (Math.abs(diff) < DAY) { return rtf.format(Math.round(diff / 3600000), 'hour'); }
  return relativeDays(iso, now);
}

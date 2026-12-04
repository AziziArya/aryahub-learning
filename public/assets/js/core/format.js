// Persian presentation of numbers and dates. The API always speaks Latin digits and UTC/ISO; conversion happens only for display.
const LOCALE = 'fa-IR';
const PERSIAN_DIGITS = '۰۱۲۳۴۵۶۷۸۹';
const ARABIC_DIGITS = '٠١٢٣٤٥٦٧٨٩';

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

function zone(timeZone) {
  try { new Intl.DateTimeFormat(LOCALE, { timeZone }); return timeZone; } catch { return 'UTC'; }
}

/** ISO (UTC) -> Jalali date text in the person's time zone. */
export function formatDate(iso, timeZone = 'UTC', options = { dateStyle: 'long' }) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) { return ''; }
  return new Intl.DateTimeFormat(`${LOCALE}-u-ca-persian`, { ...options, timeZone: zone(timeZone) }).format(date);
}

export function formatDateTime(iso, timeZone = 'UTC') {
  return formatDate(iso, timeZone, { dateStyle: 'long', timeStyle: 'short' });
}

/** Whole days from `now` to `iso`, in words ("فردا", "۳ روز دیگر", "دیروز"). */
export function relativeDays(iso, now = Date.now()) {
  const target = new Date(iso).getTime();
  if (Number.isNaN(target)) { return ''; }
  const days = Math.round((target - now) / 86400000);
  return new Intl.RelativeTimeFormat(LOCALE, { numeric: 'auto' }).format(days, 'day');
}

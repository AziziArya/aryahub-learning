// Typed dates of the admin forms: Jalali (1405/09/20) or Gregorian (2026-12-11), Tehran wall clock.
import { digitsToLatin, jalaliParts, tehranInstant, tehranClock } from './format.js';

const DAY = 86400000;
const pad = (n) => String(n).padStart(2, '0');

/** @returns {{year: number, month: number, day: number} | null} the Gregorian day */
export function parseDay(text) {
  const m = /^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$/.exec(digitsToLatin(String(text ?? '')).trim());
  if (!m) { return null; }
  const [year, month, day] = [Number(m[1]), Number(m[2]), Number(m[3])];
  if (month < 1 || month > 12 || day < 1 || day > 31) { return null; }
  if (year >= 1900) {
    const d = new Date(Date.UTC(year, month - 1, day));
    return d.getUTCMonth() === month - 1 && d.getUTCDate() === day ? { year, month, day } : null;
  }
  if (year < 1300 || year > 1499) { return null; }
  const ofYear = (month <= 7 ? (month - 1) * 31 : 186 + (month - 7) * 30) + day;
  const guess = Date.UTC(year + 621, 2, 21, 8) + (ofYear - 1) * DAY;
  for (let shift = -3; shift <= 3; shift++) {
    const at = guess + shift * DAY;
    const j = jalaliParts(at);
    if (j.year === year && j.month === month && j.day === day) {
      const g = new Date(at);
      return { year: g.getUTCFullYear(), month: g.getUTCMonth() + 1, day: g.getUTCDate() };
    }
  }
  return null;   // for example 30 Esfand of a year that has 29
}

/** @returns {string | null} ISO instant; an empty time uses `fallback` ("HH:MM") */
export function isoFrom(dateText, timeText, fallback = '00:00') {
  const day = parseDay(dateText);
  const m = /^(\d{1,2}):(\d{2})$/.exec(digitsToLatin(String(timeText || fallback)).trim());
  if (!day || !m || Number(m[1]) > 23 || Number(m[2]) > 59) { return null; }
  return new Date(tehranInstant(day.year, day.month, day.day, Number(m[1]), Number(m[2]))).toISOString();
}

export function dayText(iso) { if (!iso) { return ''; } const j = jalaliParts(iso); return `${j.year}/${pad(j.month)}/${pad(j.day)}`; }
export function timeText(iso) { if (!iso) { return ''; } const c = tehranClock(iso); return `${pad(c.hour)}:${pad(c.minute)}`; }

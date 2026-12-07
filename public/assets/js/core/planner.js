// Calendar arithmetic of the planner: Saturday-first weeks and Jalali months, all in Tehran days ('YYYY-MM-DD').
import { addDays, dayStart, jalaliParts } from './format.js';

const noon = (key) => dayStart(key) + 12 * 3600000;

/** 0 = Sunday ... 6 = Saturday. */
export const weekday = (key) => new Date(`${key}T00:00:00Z`).getUTCDay();

/** The seven days of the week (Saturday first) that holds the day. */
export function weekDays(key) {
  const first = addDays(key, -((weekday(key) + 1) % 7));
  return Array.from({ length: 7 }, (_, i) => addDays(first, i));
}

/** The days of the Jalali month holding the day, and how many empty cells precede the first in a Saturday-first grid. */
export function monthDays(key) {
  const { month } = jalaliParts(noon(key));
  let first = addDays(key, 1 - jalaliParts(noon(key)).day);
  const days = [];
  for (let day = first; jalaliParts(noon(day)).month === month; day = addDays(day, 1)) { days.push(day); }
  return { days, lead: (weekday(first) + 1) % 7 };
}

/** Planned minutes of open tasks against the time the student has. */
export function dayLoad(tasks, available) {
  const planned = tasks.filter((t) => t.status === 'pending' || t.status === 'in_progress').reduce((sum, t) => sum + (t.plan?.estimateMinutes ?? 0), 0);
  return { planned, available, over: Math.max(0, planned - available) };
}

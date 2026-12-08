// Pure rules of the quick-add sheet: which kinds exist, and the request each one sends to the existing API.
import { addDays, dayKey, fromLocalInput, digitsToLatin } from './format.js';

export const KINDS = ['task', 'goal', 'note'];

/** "today", "tomorrow" or "pick" (with a YYYY-MM-DD) -> the end of that Tehran day, or null. */
export function dueFrom(choice, picked, now = Date.now()) {
  const key = choice === 'today' ? dayKey(now) : choice === 'tomorrow' ? addDays(dayKey(now), 1) : choice === 'pick' ? picked : '';
  return key ? fromLocalInput(`${key}T23:59`) : null;
}

/** @returns {{body: object}|{error: 'title'|'target'|'date', field: string}} nothing empty is ever sent */
export function quickBody(kind, values, now = Date.now()) {
  const title = String(values.title ?? '').trim();
  if (title === '') { return { error: 'title', field: 'title' }; }
  if (values.due === 'pick' && !values.date) { return { error: 'date', field: 'date' }; }
  const due = dueFrom(values.due, values.date, now);
  if (kind === 'task') {
    return { body: { title, priority: values.priority || 'normal', dueAt: due, ...(values.subjectId ? { plan: { subjectId: values.subjectId } } : {}) } };
  }
  if (kind === 'goal') {
    const target = Number(digitsToLatin(String(values.target ?? '')).trim());
    if (!(target > 0 && target <= 1000000)) { return { error: 'target', field: 'target' }; }
    const unit = String(values.unit ?? '').trim();
    return { body: { title, targetValue: target, unit: unit || null, endAt: due } };
  }
  const content = String(values.content ?? '').trim();
  return { body: { title, content, ...(values.subjectId ? { subjectId: values.subjectId } : {}) } };
}

import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDate, formatDateTime, faNumber, relativeDays } from '../../core/format.js';

export function pageHeader(title, text = '') {
  return h('header', { class: 'page-header' }, h('h1', {}, title), text ? h('p', { class: 'page-header__text' }, text) : null);
}

export function card(children, extraClass = '') {
  return h('article', { class: `card ${extraClass}`.trim() }, children);
}

/** A link from a piece of content to the suggestion form about it. */
export function suggestLink(type, id, go) {
  return h('button', { type: 'button', class: 'link-button', onClick: () => go('/suggestions', { type, id }) }, fa.suggestions.link);
}

export function statusBadge(label, kind = '') {
  return h('span', { class: `badge ${kind ? `badge--${kind}` : ''}`.trim() }, label);
}

export function sectionHeader(title, action = null) {
  return h('div', { class: 'section-header' }, h('h2', {}, title), action);
}

export function backLink(go, text = fa.common.back) {
  return h('button', { type: 'button', class: 'link-button back-link', onClick: () => go('/') }, `‹ ${text}`);
}

export function dateText(iso) {
  return iso ? formatDateTime(iso) : fa.academic.noDate;
}

export function relativeDateText(iso) {
  return iso ? relativeDays(iso) : '';
}

export function assignmentState(state) {
  const map = {
    available: [fa.academic.assignmentStates.available, 'ok'],
    upcoming: [fa.academic.assignmentStates.upcoming, 'info'],
    in_progress: [fa.academic.assignmentStates.inProgress, 'warn'],
    completed: [fa.academic.assignmentStates.completed, 'ok'],
    overdue: [fa.academic.assignmentStates.overdue, 'bad'],
  };
  return map[state] ?? [state, ''];
}

export function examLabel(exam) {
  if (exam?.past) return [fa.academic.examStates.past, ''];
  if (exam?.daysRemaining === 0) return [fa.academic.examStates.today, 'warn'];
  return [fa.academic.examStates.upcoming, 'info'];
}

export function statCard(label, value, note = '') {
  return card([h('p', { class: 'stat-card__label' }, label), h('strong', { class: 'stat-card__value' }, faNumber(value)), note ? h('p', { class: 'stat-card__note' }, note) : null], 'stat-card');
}

export function resourceTypeLabel(type) {
  return fa.academic.resourceTypes[type] ?? type ?? fa.academic.unknown;
}

export function resourceCard(resource, go) {
  return card([
    h('div', { class: 'card__topline' }, statusBadge(resourceTypeLabel(resource.type), 'info')),
    h('h3', {}, h('a', { href: `#/resources/${encodeURIComponent(resource.id)}`, onClick: (event) => { event.preventDefault(); go(`/resources/${resource.id}`); } }, resource.title)),
    resource.description ? h('p', {}, resource.description) : null,
    resource.externalUrl ? h('a', { class: 'btn btn--quiet', href: resource.externalUrl, target: '_blank', rel: 'noopener noreferrer' }, fa.academic.openResource) : null,
  ], 'resource-card');
}

export function quizLink(quiz, go) {
  if (!quiz?.id) return h('span', {}, quiz?.title ?? fa.academic.unknown);
  return h('a', {
    href: `#/quizzes/${encodeURIComponent(quiz.id)}`,
    onClick: (event) => { event.preventDefault(); go(`/quizzes/${quiz.id}`); },
  }, quiz.title);
}

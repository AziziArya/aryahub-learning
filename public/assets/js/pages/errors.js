import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { emptyState } from '../ui/feedback.js';

const home = () => h('a', { class: 'btn', href: '#/' }, fa.common.backHome);

export const notFound = { title: fa.states.notFoundTitle, render: () => emptyState({ title: fa.states.notFoundTitle, text: fa.states.notFoundText, action: home() }) };
export const forbidden = { title: fa.states.forbiddenTitle, render: () => emptyState({ title: fa.states.forbiddenTitle, text: fa.states.forbiddenText, action: home() }) };

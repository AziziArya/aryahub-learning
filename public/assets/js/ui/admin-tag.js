// The small mark beside the administrator's name, wherever that name is shown.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';

export const adminTag = () => h('span', { class: 'badge badge--info admin-tag' }, fa.common.adminTag);

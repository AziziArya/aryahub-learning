// The study garden: four plants of our own drawing, in four growth steps, and withered when a session was left early.
import { h, replaceChildrenOf } from '../../core/dom.js';
import { facts } from './facts.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDate } from '../../core/format.js';
import { stageOf } from '../../core/garden.js';
import { svg } from './svg.js';

const T = fa.study;
const LIVE = { stem: '#3F7A4E', leaf: '#57996A', crocus: '#7B5BC4', heart: '#F0A021', tulip: '#D8433F', tulipDark: '#B02F36', cypress: '#2F6B4F', cypressDark: '#235240', fruit: '#C0332F', trunk: '#7A5238', crown: '#4E8C54' };
const DRY = Object.fromEntries(Object.keys(LIVE).map((k, i) => [k, i % 2 ? '#8A7256' : '#A08A68']));

const path = (d, fill, extra = {}) => svg('path', { d, fill, ...extra });
const stroke = (d, color, width) => svg('path', { d, fill: 'none', stroke: color, 'stroke-width': width, 'stroke-linecap': 'round' });
const circle = (cx, cy, r, fill) => svg('circle', { cx, cy, r, fill });
const oval = (cx, cy, rx, ry, fill, turn = 0) => svg('ellipse', { cx, cy, rx, ry, fill, transform: `rotate(${turn} ${cx} ${cy})` });

// each drawing stands on (50, 90) in a 100 x 100 box
const DRAW = {
  crocus: (c, step) => {
    const parts = [stroke('M50 90 Q42 70 34 62', c.leaf, 3), stroke('M50 90 Q58 68 68 58', c.leaf, 3), stroke('M50 90 Q50 74 44 56', c.stem, 3)];
    if (step >= 2) { parts.push(stroke('M50 90 L50 52', c.stem, 4)); }
    if (step === 3) { parts.push(path('M50 36 Q39 48 50 56 Q61 48 50 36 Z', c.crocus)); }
    if (step === 4) {
      parts.push(path('M50 56 C28 52 28 28 36 22 C46 30 50 42 50 56 Z', c.crocus), path('M50 56 C72 52 72 28 64 22 C54 30 50 42 50 56 Z', c.crocus), path('M50 58 C38 44 40 24 50 16 C60 24 62 44 50 58 Z', c.crocus, { opacity: '0.85' }),
        stroke('M50 46 Q46 32 42 28', c.heart, 2.5), stroke('M50 46 Q50 30 51 24', c.heart, 2.5), stroke('M50 46 Q55 34 60 30', c.heart, 2.5));
    }
    return parts;
  },
  tulip: (c, step) => {
    const parts = [path('M50 90 Q26 80 28 54 Q46 66 50 84 Z', c.leaf)];
    if (step >= 2) { parts.push(path('M50 90 Q74 78 70 50 Q54 64 50 84 Z', c.stem), stroke('M50 90 L50 46', c.stem, 4)); }
    if (step === 3) { parts.push(path('M50 30 Q40 40 50 50 Q60 40 50 30 Z', c.tulip)); }
    if (step === 4) { parts.push(path('M34 24 Q30 52 50 52 Q70 52 66 24 L58 34 L50 20 L42 34 Z', c.tulip), path('M50 20 Q40 36 50 52 Q60 36 50 20 Z', c.tulipDark)); }
    return parts;
  },
  cypress: (c, step) => {
    const height = [0, 22, 38, 56, 76][step];
    const top = 86 - height;
    const half = 5 + step * 3;
    return [stroke('M50 90 L50 82', c.trunk, 5),
      path(`M50 ${top} C${50 + half} ${top + height * 0.35} ${50 + half * 1.2} ${top + height * 0.85} 50 86 C${50 - half * 1.2} ${top + height * 0.85} ${50 - half} ${top + height * 0.35} 50 ${top} Z`, c.cypress),
      stroke(`M50 ${top + 8} Q46 ${top + height * 0.5} 50 82`, c.cypressDark, 2)];
  },
  pomegranate: (c, step) => {
    const parts = [stroke(`M50 90 L50 ${[0, 70, 62, 54, 52][step]}`, c.trunk, 3 + step)];
    if (step === 1) { return [...parts, oval(43, 68, 8, 4, c.leaf, 30), oval(58, 66, 8, 4, c.leaf, -30)]; }
    const r = [0, 0, 14, 19, 22][step];
    parts.push(circle(50, 44, r, c.crown), circle(50 - r * 0.8, 52, r * 0.7, c.crown), circle(50 + r * 0.8, 52, r * 0.7, c.crown), circle(52, 44 - r * 0.55, r * 0.6, c.leaf));
    if (step === 4) {
      for (const [x, y] of [[36, 52], [62, 46], [50, 32], [58, 62]]) { parts.push(circle(x, y, 6, c.fruit), path(`M${x - 3} ${y + 5} l1.5 3.5 l1.5 -2.5 l1.5 2.5 l1.5 -3.5 Z`, c.fruit), circle(x - 2, y - 2, 1.5, '#FFB3A8')); }
    }
    return parts;
  },
};

export function plantArt(species, state, progress = 0) {
  const colors = state === 'withered' ? DRY : LIVE;
  const body = svg('g', state === 'withered' ? { transform: 'rotate(14 50 90) skewX(-6)', opacity: '0.9' } : {}, ...(DRAW[species] ?? DRAW.crocus)(colors, stageOf(state, progress)));
  const fallen = state === 'withered' ? [oval(28, 90, 6, 2.5, DRY.leaf, 12), oval(72, 92, 5, 2, DRY.stem, -20)] : [];
  return svg('svg', { class: 'plant', viewBox: '0 0 100 100', role: 'img', 'aria-label': `${T.species[species] ?? species}، ${T.plantStates[state]}` },
    oval(50, 91, 30, 6, '#6E4A31'), oval(50, 89, 24, 4, '#8A6141'), body, ...fallen);
}

export function gardenPanel() {
  const totals = h('p', { class: 'meta facts' });
  const grid = h('div', { class: 'garden' });
  const el = h('div', { class: 'study-fields' }, h('p', { class: 'meta' }, T.gardenHint), totals, grid);
  return {
    el,
    show(data) {
      replaceChildrenOf(totals, facts([`${T.grownCount}: ${faNumber(data.grown)}`, `${T.witheredCount}: ${faNumber(data.withered)}`]));
      grid.replaceChildren(...(data.plants.length ? data.plants.map((p) => h('figure', { class: 'garden__plot' }, plantArt(p.species, p.state, 0.5),
        h('figcaption', {}, formatDate(p.startedAt, { day: 'numeric', month: 'short' })))) : [h('p', { class: 'meta' }, T.gardenEmpty)]));
    },
  };
}

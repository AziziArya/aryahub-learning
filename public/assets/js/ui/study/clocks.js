// The five clock faces. Each gets the same model: { values: number[], hands: {hour, minute, second} | null per value, progress 0..1, label }.
// All drawing is our own HTML and SVG.
import { h } from '../../core/dom.js';
import { faNumber } from '../../core/format.js';
import { handAngles } from '../../core/study-timer.js';

const NS = 'http://www.w3.org/2000/svg';
function svg(tag, attrs = {}, ...children) {
  const el = document.createElementNS(NS, tag);
  for (const [k, v] of Object.entries(attrs)) { el.setAttribute(k, String(v)); }
  el.append(...children);
  return el;
}

const two = (n) => faNumber(n, { minimumIntegerDigits: 2 });
const joined = (values) => values.map(two).join(':');
const set = (el, text) => { if (el.textContent !== text) { el.textContent = text; } };

function plain(kind) {
  const text = h('span', { class: `clock__${kind}`, dir: 'ltr' });
  return { el: text, update: (m) => { set(text, joined(m.values)); } };
}

function flip() {
  const row = h('div', { class: 'flip', dir: 'ltr' });
  let cards = [];
  return {
    el: row,
    update: (m) => {
      if (cards.length !== m.values.length) {
        cards = m.values.map(() => h('span', { class: 'flip__card' }));
        row.replaceChildren(...cards);
      }
      m.values.forEach((value, i) => {
        const text = two(value);
        if (cards[i].textContent === text) { return; }
        cards[i].textContent = text;
        cards[i].classList.remove('flip__card--turn');
        void cards[i].offsetWidth;   // restart the animation
        cards[i].classList.add('flip__card--turn');
      });
    },
  };
}

function analog() {
  const hand = (name, length, width) => svg('line', { class: `dial__hand dial__hand--${name}`, x1: 100, y1: 100, x2: 100, y2: 100 - length, 'stroke-width': width, 'stroke-linecap': 'round' });
  const hands = { hour: hand('hour', 45, 7), minute: hand('minute', 68, 5), second: hand('second', 76, 2) };
  const ticks = Array.from({ length: 60 }, (_, i) => svg('line', { class: i % 5 === 0 ? 'dial__tick dial__tick--five' : 'dial__tick', x1: 100, y1: 8, x2: 100, y2: i % 5 === 0 ? 18 : 12, transform: `rotate(${i * 6} 100 100)` }));
  const dial = svg('svg', { class: 'dial', viewBox: '0 0 200 200', 'aria-hidden': 'true' }, svg('circle', { class: 'dial__face', cx: 100, cy: 100, r: 96 }), ...ticks, hands.hour, hands.minute, hands.second, svg('circle', { class: 'dial__pin', cx: 100, cy: 100, r: 5 }));
  const text = h('span', { class: 'clock__sub', dir: 'ltr' });
  return {
    el: h('div', { class: 'clock__stack' }, dial, text),
    update: (m) => {
      let angles;
      if (m.hands) {
        angles = handAngles(m.hands.hour, m.hands.minute, m.hands.second);
        hands.hour.removeAttribute('visibility');
      } else {   // a countdown: minute and second hands show what is left
        const total = m.seconds;
        angles = handAngles(0, Math.floor(total / 60) % 60, total % 60);
        hands.hour.setAttribute('visibility', 'hidden');
      }
      for (const name of Object.keys(hands)) { hands[name].setAttribute('transform', `rotate(${angles[name]} 100 100)`); }
      hands.second.setAttribute('visibility', m.showSeconds ? 'visible' : 'hidden');
      set(text, joined(m.values));
    },
  };
}

function ring() {
  const length = 2 * Math.PI * 90;
  const arc = svg('circle', { class: 'ring-clock__arc', cx: 100, cy: 100, r: 90, 'stroke-dasharray': length, transform: 'rotate(-90 100 100)' });
  const text = h('span', { class: 'ring-clock__text', dir: 'ltr' });
  return {
    el: h('div', { class: 'ring-clock' }, svg('svg', { viewBox: '0 0 200 200', 'aria-hidden': 'true' }, svg('circle', { class: 'ring-clock__track', cx: 100, cy: 100, r: 90 }), arc), text),
    update: (m) => { arc.setAttribute('stroke-dashoffset', String(length * (1 - m.progress))); set(text, joined(m.values)); },
  };
}

const FACES = { digital: () => plain('digital'), minimal: () => plain('minimal'), flip, analog, ring };

/** A holder whose face can be swapped at any time. */
export function createClock() {
  const el = h('div', { class: 'clock', role: 'timer' });
  let name = null;
  let face = null;
  return {
    el,
    update(faceName, model) {
      if (faceName !== name) {
        name = faceName;
        face = (FACES[name] ?? FACES.digital)();
        el.replaceChildren(face.el);
      }
      face.update(model);
      el.setAttribute('aria-label', `${model.label} ${joined(model.values)}`);
    },
  };
}

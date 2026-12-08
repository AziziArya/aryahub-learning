// h() makes HTML elements; SVG needs its own namespace.
const NS = 'http://www.w3.org/2000/svg';

export function svg(tag, attrs = {}, ...children) {
  const el = document.createElementNS(NS, tag);
  for (const [k, v] of Object.entries(attrs)) { el.setAttribute(k, String(v)); }
  el.append(...children.filter(Boolean));
  return el;
}

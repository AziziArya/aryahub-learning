// Safe DOM building. Text always goes in as text nodes, never as markup. Inline `style` attributes are blocked by the
// Content-Security-Policy, so dynamic values travel as CSS custom properties through the `vars` prop (CSSOM is allowed).
export function h(tag, props = {}, ...children) {
  const el = document.createElement(tag);
  for (const [key, value] of Object.entries(props ?? {})) {
    if (value === null || value === undefined || value === false) { continue; }
    if (key === 'class') { el.className = value; }
    else if (key === 'vars') { for (const [name, v] of Object.entries(value)) { el.style.setProperty(name, String(v)); } }
    else if (key === 'style') { throw new Error('Inline style attributes are blocked by the CSP: use classes or the vars prop.'); }
    else if (key.startsWith('on') && typeof value === 'function') { el.addEventListener(key.slice(2).toLowerCase(), value); }
    else { el.setAttribute(key, value === true ? '' : String(value)); }
  }
  append(el, children);
  return el;
}

export function append(el, children) {
  for (const child of children.flat(Infinity)) {
    if (child === null || child === undefined || child === false) { continue; }
    el.append(child instanceof Node ? child : document.createTextNode(String(child)));
  }
  return el;
}

export function replaceChildrenOf(el, ...children) { el.replaceChildren(); append(el, children); return el; }

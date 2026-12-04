// Screen-reader and focus helpers shared by every page.
let region;
export function setupLiveRegion(root) {
  region = document.createElement('div');
  region.className = 'visually-hidden';
  region.setAttribute('role', 'status');
  region.setAttribute('aria-live', 'polite');
  root.append(region);
}
export function announce(message) { if (region) { region.textContent = ''; window.setTimeout(() => { region.textContent = message; }, 50); } }
export function setTitle(title, productName) { document.title = title ? `${title} | ${productName}` : productName; }
export function setBusy(element, busy) {
  if (!element) { return; }
  if (busy) { element.setAttribute('aria-busy', 'true'); }
  else { element.removeAttribute('aria-busy'); }
}

export function focusHeading(main) {
  const heading = main?.querySelector('h1');
  const target = heading ?? main;
  if (!target) { return; }
  target.setAttribute('tabindex', '-1');
  target.focus({ preventScroll: true });
}

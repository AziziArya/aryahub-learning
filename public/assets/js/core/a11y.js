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
export function focusHeading(main) { const heading = main.querySelector('h1'); if (heading) { heading.setAttribute('tabindex', '-1'); heading.focus(); } else { main.focus(); } }

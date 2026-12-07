// Display choices of this device (nothing is sent to the server). theme-boot.js applies them on load.
export const CHOICES = { theme: ['', 'light', 'dark'], text: ['', 'large', 'xlarge'], motion: ['', 'reduce'] };

export const readChoice = (key) => { try { return window.localStorage.getItem(`aryahub.${key}`) ?? ''; } catch { return ''; } };

export function setChoice(key, value) {
  const root = document.documentElement;
  if (value) { root.setAttribute(`data-${key}`, value); } else { root.removeAttribute(`data-${key}`); }
  try { if (value) { window.localStorage.setItem(`aryahub.${key}`, value); } else { window.localStorage.removeItem(`aryahub.${key}`); } } catch { /* kept for this visit only */ }
}

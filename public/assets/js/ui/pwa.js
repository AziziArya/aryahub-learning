// Installing the app and updating it. Everything here is optional: a browser without service workers works as before.
import { createStore } from '../core/store.js';
import { withBase } from '../core/base.js';
import { fa } from '../core/fa.js';
import { infoDialog } from './feedback.js';

export const pwa = createStore({ installable: false, updateReady: false });
let promptEvent = null;
let waiting = null;
let reloading = false;

const standalone = () => window.matchMedia?.('(display-mode: standalone)').matches || navigator.standalone === true;
const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

const set = (patch) => pwa.set({ ...pwa.get(), ...patch });

export async function install() {
  if (promptEvent) {
    const event = promptEvent;
    promptEvent = null;
    set({ installable: false });
    await event.prompt();
    return;
  }
  infoDialog({ title: fa.pwa.install, text: fa.pwa.iosSteps, button: fa.common.close });
}

export function applyUpdate() {
  if (!waiting) { return; }
  reloading = true;
  waiting.postMessage('SKIP_WAITING');
}

function offer(worker) { waiting = worker; set({ updateReady: true }); }

export async function setupPwa() {
  window.addEventListener('beforeinstallprompt', (event) => { event.preventDefault(); promptEvent = event; set({ installable: true }); });
  window.addEventListener('appinstalled', () => { promptEvent = null; set({ installable: false }); });
  if (isIos() && !standalone()) { set({ installable: true }); }
  if (!('serviceWorker' in navigator)) { return; }
  navigator.serviceWorker.addEventListener('controllerchange', () => { if (reloading) { window.location.reload(); } });
  let registration;
  try { registration = await navigator.serviceWorker.register(withBase('/sw.js'), { scope: withBase('/') }); } catch { return; }
  if (registration.waiting && navigator.serviceWorker.controller) { offer(registration.waiting); }
  registration.addEventListener('updatefound', () => {
    const worker = registration.installing;
    worker?.addEventListener('statechange', () => { if (worker.state === 'installed' && navigator.serviceWorker.controller) { offer(worker); } });
  });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { registration.update().catch(() => {}); } });
}

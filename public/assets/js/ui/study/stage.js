// Full screen and keeping the screen on, each with a plain fallback: where real full screen is missing (iPhone) the room
// simply covers the page; where there is no wake lock the student is told.
export function stage(el, onChange) {
  let wanted = false;
  let lock = null;

  const isFull = () => document.fullscreenElement === el || el.classList.contains('study--cover');
  const acquire = async () => {
    if (!wanted || document.visibilityState !== 'visible' || !navigator.wakeLock) { return; }
    try { lock = await navigator.wakeLock.request('screen'); } catch { lock = null; }
  };

  const onFullscreen = () => onChange(isFull());
  const onVisible = () => { acquire(); };
  document.addEventListener('fullscreenchange', onFullscreen);
  document.addEventListener('visibilitychange', onVisible);

  return {
    async toggleFull() {
      if (isFull()) {
        el.classList.remove('study--cover');
        if (document.fullscreenElement) { await document.exitFullscreen().catch(() => {}); }
      } else if (el.requestFullscreen) {
        await el.requestFullscreen().catch(() => { el.classList.add('study--cover'); });
      } else {
        el.classList.add('study--cover');
      }
      onChange(isFull());
    },
    /** @returns {Promise<boolean>} false when the browser cannot keep the screen on */
    async keepAwake(on) {
      wanted = on;
      if (!on) { await lock?.release().catch(() => {}); lock = null; return true; }
      await acquire();
      return Boolean(navigator.wakeLock) && lock !== null;
    },
    destroy() {
      document.removeEventListener('fullscreenchange', onFullscreen);
      document.removeEventListener('visibilitychange', onVisible);
      this.keepAwake(false);
      if (document.fullscreenElement === el) { document.exitFullscreen().catch(() => {}); }
    },
  };
}

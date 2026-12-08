// How much the living scene may move: nothing (reduced motion), gently (weak phone), or fully. Pure, so it can be tested.

/** @returns {'still'|'low'|'full'} */
export function powerMode(setting, { reducedMotion = false, cores = 8, memory = 8, saveData = false } = {}) {
  if (reducedMotion) { return 'still'; }
  if (setting === 'low' || setting === 'full') { return setting; }
  return cores <= 4 || memory <= 3 || saveData ? 'low' : 'full';
}

export const FRAME_MS = { low: 1000 / 12, full: 1000 / 30 };

/** Watches how long frames take to draw; says once that this device should drop to the low mode. */
export function createGovernor(limitMs = 14, frames = 40) {
  let total = 0;
  let count = 0;
  return (spentMs) => {
    total += spentMs;
    count += 1;
    if (count < frames) { return false; }
    const slow = total / count > limitMs;
    total = 0;
    count = 0;
    return slow;
  };
}

/** Repeatable randomness: the same scene looks the same each time it is opened. */
export function seeded(seed) {
  let a = seed >>> 0;
  return () => {
    a = (a + 0x6D2B79F5) >>> 0;
    let t = Math.imul(a ^ (a >>> 15), 1 | a);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

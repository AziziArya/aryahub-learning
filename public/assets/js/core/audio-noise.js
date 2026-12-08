// Pure parts of the sound mixer: noise samples, levels, the sleep timer. No audio files anywhere.
export const CHANNELS = ['rain', 'thunder', 'fire', 'wind', 'cafe', 'brown', 'white'];
export const SLEEP_MINUTES = [15, 30, 60, 90];
export const FADE_SECONDS = 20;

/** @param {'white'|'brown'|'pink'} kind @returns {Float32Array} samples within -1..1 */
export function noise(kind, length, random = Math.random) {
  const out = new Float32Array(length);
  let last = 0;
  let b0 = 0; let b1 = 0; let b2 = 0;
  for (let i = 0; i < length; i += 1) {
    const white = random() * 2 - 1;
    if (kind === 'brown') {
      last = (last + 0.02 * white) / 1.02;
      out[i] = Math.max(-1, Math.min(1, last * 3.5));
    } else if (kind === 'pink') {
      b0 = 0.99765 * b0 + white * 0.099046;
      b1 = 0.963 * b1 + white * 0.2965164;
      b2 = 0.57 * b2 + white * 1.0526913;
      out[i] = Math.max(-1, Math.min(1, (b0 + b1 + b2 + white * 0.1848) * 0.2));
    } else {
      out[i] = white;
    }
  }
  return out;
}

/** Slider 0..100 -> gain. Squared, because ears are not linear. */
export const gainFor = (level) => (Math.max(0, Math.min(100, level)) / 100) ** 2;

/** Only known channels with a level above zero, as whole numbers. */
export function cleanLevels(levels) {
  const out = {};
  for (const channel of CHANNELS) {
    const value = Math.round(Number(levels?.[channel] ?? 0));
    if (value > 0) { out[channel] = Math.min(100, value); }
  }
  return out;
}

/** Seconds left before the sleep timer silences everything. */
export const sleepLeft = (endsAt, now) => Math.max(0, Math.ceil((endsAt - now) / 1000));

/** The bell's three loudness steps. */
export const BELL_PEAK = { soft: 0.07, medium: 0.18, loud: 0.45 };

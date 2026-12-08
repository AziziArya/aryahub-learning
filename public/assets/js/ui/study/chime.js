// A soft bell made with Web Audio. Nothing is created before the first touch or key press (browser rule and ours);
// the bell is placed on the audio clock in advance, which also rings in a background tab where the browser allows it.
let context = null;
let blocked = false;
let planned = [];

/** Call from a user gesture. @returns {Promise<'ready'|'blocked'|'unsupported'>} */
export async function unlock() {
  const Audio = window.AudioContext ?? window.webkitAudioContext;
  if (!Audio) { return 'unsupported'; }
  try {
    context ??= new Audio();
    // resume() may stay pending for ever when the browser refuses: never let that hold up starting a session
    if (context.state !== 'running') { await Promise.race([context.resume(), new Promise((done) => { setTimeout(done, 500); })]); }
  } catch { blocked = true; return 'blocked'; }
  blocked = context.state !== 'running';
  return blocked ? 'blocked' : 'ready';
}

export const ready = () => context !== null && context.state === 'running' && !blocked;

function bell(at) {
  return [[660, 0], [880, 0.35], [1320, 0.7]].map(([frequency, delay]) => {
    const tone = context.createOscillator();
    const volume = context.createGain();
    tone.type = 'sine';
    tone.frequency.value = frequency;
    volume.gain.setValueAtTime(0.0001, at + delay);
    volume.gain.exponentialRampToValueAtTime(0.18, at + delay + 0.05);
    volume.gain.exponentialRampToValueAtTime(0.0001, at + delay + 1.6);
    tone.connect(volume).connect(context.destination);
    tone.start(at + delay);
    tone.stop(at + delay + 1.7);
    return tone;
  });
}

export function cancel() {
  for (const tone of planned) { try { tone.stop(0); tone.disconnect(); } catch { /* already over */ } }
  planned = [];
}

/** @returns {boolean} true when the bell is now waiting on the audio clock */
export function ringIn(seconds) {
  cancel();
  if (!ready()) { return false; }
  planned = bell(context.currentTime + Math.max(0, seconds));
  return true;
}

// Pure time arithmetic of the study room. Everything is derived from a start point and the current time, never from counting
// ticks, so a throttled background tab shows the right value as soon as it looks again.

/** @param {{remainingSeconds: number, status: string, at: number}} snapshot what the server said, and when it said it */
export function remainingAt(snapshot, now) {
  if (snapshot.status !== 'active') { return Math.max(0, snapshot.remainingSeconds); }
  return Math.max(0, Math.ceil(snapshot.remainingSeconds - (now - snapshot.at) / 1000));
}

/** @param {{endsAt: number}} pause a break kept in the browser only */
export const breakRemaining = (pause, now) => Math.max(0, Math.ceil((pause.endsAt - now) / 1000));

export const progressOf = (remaining, planned) => (planned > 0 ? Math.min(1, Math.max(0, 1 - remaining / planned)) : 0);

/** The rest suggested after `rounds` finished rounds today. */
export function breakFor(rhythm, rounds, custom = 5) {
  if (rhythm === 'pomodoro') { return rounds > 0 && rounds % 4 === 0 ? 15 : 5; }
  return rhythm === 'deep' ? 10 : custom;
}

/** Seconds -> the pieces a countdown face shows; hours appear only from one hour up. */
export function pieces(seconds, showSeconds) {
  const s = Math.max(0, Math.floor(seconds));
  const h = Math.floor(s / 3600);
  // without seconds, round up: "1 minute" stays until the end instead of "0"
  const total = showSeconds ? s : Math.ceil(s / 60) * 60;
  const hours = showSeconds ? h : Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const out = hours > 0 ? [hours, minutes] : [minutes];
  return showSeconds ? [...out, total % 60] : out;
}

/** Clock hand angles in degrees, 0 at twelve o'clock. */
export const handAngles = (hours, minutes, seconds) => ({ hour: ((hours % 12) + minutes / 60) * 30, minute: (minutes + seconds / 60) * 6, second: seconds * 6 });

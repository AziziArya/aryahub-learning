// The one line a closed button of the room shows. Pure, so it can be tested.
const MINUTES = { pomodoro: 25, deep: 50 };

export const minutesOf = (chosen) => MINUTES[chosen.rhythm] ?? chosen.focusMinutes;

export function startSummary(chosen, T, number) {
  return `${T.rhythmShort[chosen.rhythm]} · ${number(minutesOf(chosen))} ${T.minute}`;
}

/** The two loudest sounds, e.g. "rain 60% · fire 20%". */
export function soundSummary(levels, T, number) {
  const on = Object.entries(levels ?? {}).filter(([, level]) => level > 0).sort((a, b) => b[1] - a[1]);
  if (!on.length) { return T.silent; }
  const named = on.slice(0, 2).map(([name, level]) => `${T.sounds[name]} ${number(level)}٪`).join(' · ');
  return on.length > 2 ? `${named} +${number(on.length - 2)}` : named;
}

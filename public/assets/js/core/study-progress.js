// Pure rules for the progress panels: which looks are still locked, and how the year's map is laid out.

/** The level that opens this choice, or 0 when it is already open. The server checks again when it is saved. */
export function lockedAt(locks, key, value, level) {
  const need = locks?.[key]?.[value] ?? 0;
  return need > level ? need : 0;
}

export function heatLevel(minutes) {
  if (!minutes) { return 0; }
  return minutes < 25 ? 1 : (minutes < 60 ? 2 : (minutes < 120 ? 3 : 4));
}

const nextDay = (day) => new Date(Date.parse(`${day}T12:00:00Z`) + 86400000).toISOString().slice(0, 10);

/** Weeks from `from` (a Saturday) to `to`, newest first; days after `to` are null. */
export function heatWeeks({ from, to, minutes }) {
  const weeks = [];
  let day = from;
  while (day <= to) {
    const week = { start: day, days: [] };
    for (let i = 0; i < 7; i += 1) {
      week.days.push(day <= to ? { date: day, minutes: minutes[day] ?? 0 } : null);
      day = nextDay(day);
    }
    weeks.push(week);
  }
  return weeks.reverse();
}

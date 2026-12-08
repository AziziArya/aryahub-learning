// Same rule as SubjectDirectory::key on the server: spaces, ZWNJ, Arabic yeh/kaf and case do not make a new name.
export function nameKey(text) {
  return String(text ?? '').replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').toLowerCase().replace(/[\s\u200c-\u200f\u0640]+/g, '');
}

/** The suggestions for what is typed, and whether it is a name nobody has yet. */
export function suggest(rows, typed, limit = 8) {
  const key = nameKey(typed);
  const matches = rows.filter((r) => nameKey(r.name).includes(key));
  const exact = matches.find((r) => nameKey(r.name) === key) ?? null;
  const first = exact ? [exact, ...matches.filter((r) => r !== exact)] : matches;
  return { matches: first.slice(0, limit), isNew: key !== '' && !exact };
}

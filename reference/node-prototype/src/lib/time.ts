/** All timestamps are stored as ISO-8601 UTC strings (spec s.102). */
export const nowIso = (): string => new Date().toISOString();
export const addDays = (iso: string, days: number): string =>
  new Date(new Date(iso).getTime() + days * 86_400_000).toISOString();
export const addMinutes = (iso: string, minutes: number): string =>
  new Date(new Date(iso).getTime() + minutes * 60_000).toISOString();

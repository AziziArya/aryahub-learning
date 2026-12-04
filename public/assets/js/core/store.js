// A very small observable value holder.
export function createStore(initial) {
  let value = initial;
  const listeners = new Set();
  return {
    get: () => value,
    set(next) { value = next; for (const fn of [...listeners]) { fn(value); } },
    subscribe(fn) { listeners.add(fn); return () => listeners.delete(fn); },
  };
}

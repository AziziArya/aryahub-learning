// What a plant looks like at each moment. Pure; the server decides grown, growing or withered.
export const SPECIES = ['crocus', 'tulip', 'cypress', 'pomegranate'];

/** Growth step 1..4 from the share of the session already done. A finished plant is always step 4. */
export function stageOf(state, progress = 0) {
  if (state === 'grown') { return 4; }
  if (state === 'withered') { return 2; }
  return Math.min(3, 1 + Math.floor(Math.max(0, progress) * 3));
}

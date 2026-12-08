import test from 'node:test';
import assert from 'node:assert/strict';
import { noise, gainFor, cleanLevels, sleepLeft, BELL_PEAK } from '../../public/assets/js/core/audio-noise.js';
import { powerMode, createGovernor, seeded } from '../../public/assets/js/core/study-power.js';
import { stageOf } from '../../public/assets/js/core/garden.js';

test('generated noise stays in range and is not silent', () => {
  for (const kind of ['white', 'pink', 'brown']) {
    const samples = noise(kind, 48000, seeded(7));
    let peak = 0;
    let energy = 0;
    for (const s of samples) { peak = Math.max(peak, Math.abs(s)); energy += s * s; }
    assert.ok(peak <= 1, `${kind} clips`);
    assert.ok(Math.sqrt(energy / samples.length) > 0.05, `${kind} is silent`);
  }
});

test('levels, loudness and the sleep timer', () => {
  assert.deepEqual(cleanLevels({ rain: 40.4, fire: 0, music: 9, wind: 500 }), { rain: 40, wind: 100 });
  assert.equal(gainFor(50), 0.25);
  assert.equal(sleepLeft(61000, 1000), 60);
  assert.equal(sleepLeft(1000, 5000), 0);
  assert.ok(BELL_PEAK.soft < BELL_PEAK.medium && BELL_PEAK.medium < BELL_PEAK.loud);
});

test('a weak device or reduced motion moves less', () => {
  assert.equal(powerMode('auto', { cores: 8, memory: 8 }), 'full');
  assert.equal(powerMode('auto', { cores: 4 }), 'low');
  assert.equal(powerMode('auto', { saveData: true }), 'low');
  assert.equal(powerMode('full', { cores: 2 }), 'full');
  assert.equal(powerMode('full', { reducedMotion: true }), 'still');
  const slow = createGovernor(14, 3);
  assert.deepEqual([slow(30), slow(30), slow(30)], [false, false, true]);
});

test('a plant grows with the session', () => {
  assert.deepEqual([0, 0.4, 0.9, 1].map((p) => stageOf('growing', p)), [1, 2, 3, 3]);
  assert.equal(stageOf('grown'), 4);
  assert.equal(stageOf('withered', 0.9), 2);
});

// Sliders for the generated sounds, named mixes and a sleep timer. Sound starts only from a touch on this panel.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { CHANNELS, SLEEP_MINUTES, cleanLevels, sleepLeft } from '../../core/audio-noise.js';
import { messageFor } from '../../core/errors.js';
import { studyApi } from '../../api/study.js';
import { createSynth } from './synth.js';
import * as chime from './chime.js';

const T = fa.study;

export function createMixer({ available, mixes, onChange }) {
  let synth = null;
  let timer = 0;
  let sleepAt = null;
  const levels = Object.fromEntries(CHANNELS.map((c) => [c, 0]));
  const note = h('p', { class: 'meta', role: 'status' });
  const left = h('p', { class: 'meta' });
  const sliders = {};
  const shown = {};

  const show = (channel, level) => {
    levels[channel] = level;
    sliders[channel].value = String(level);
    shown[channel].textContent = faNumber(level);
    onChange({ ...levels });
  };

  const halt = () => {
    clearInterval(timer);
    timer = 0;
    sleepAt = null;
    synth?.stop();
    synth?.sleepIn(null);
    left.textContent = '';
    sleep.value = '';
    for (const c of CHANNELS) { show(c, 0); }
  };

  const beat = () => {
    synth.schedule(chime.audio().currentTime + 1.6);
    if (sleepAt) {
      const seconds = sleepLeft(sleepAt, Date.now());
      left.textContent = `${T.sleepLeft}: ${faNumber(Math.ceil(seconds / 60))} ${T.minute}`;
      if (seconds === 0) { halt(); note.textContent = T.sleptNow; }
    }
  };

  /** @returns {Promise<boolean>} false when the browser refused; the reason is shown */
  const open = async () => {
    const result = await chime.unlock();
    if (result !== 'ready') { note.textContent = result === 'unsupported' ? T.soundUnsupported : T.soundBlocked; return false; }
    note.textContent = '';
    synth ??= createSynth(chime.audio());
    if (!timer) { timer = window.setInterval(beat, 500); }
    return true;
  };

  const apply = async () => {
    if (!await open()) { return; }
    for (const c of CHANNELS) { synth.set(c, levels[c]); }
    synth.schedule(chime.audio().currentTime + 1.6);
  };

  const rows = CHANNELS.map((c) => {
    shown[c] = h('span', { class: 'mixer__value' }, faNumber(0));
    sliders[c] = h('input', { type: 'range', min: '0', max: '100', step: '1', value: '0', id: `mix-${c}`, onInput: () => { show(c, Number(sliders[c].value)); apply(); } });
    return h('div', { class: 'mixer__row' }, h('label', { for: `mix-${c}` }, T.sounds[c]), sliders[c], shown[c]);
  });

  const sleep = h('select', { id: 'mix-sleep', class: 'field__input', onChange: async () => {
    if (!sleep.value) { sleepAt = null; synth?.sleepIn(null); left.textContent = ''; return; }
    if (!await open()) { sleep.value = ''; return; }
    sleepAt = Date.now() + Number(sleep.value) * 60000;
    synth.sleepIn(Number(sleep.value) * 60);
    beat();
  } }, h('option', { value: '' }, T.noSleep), SLEEP_MINUTES.map((m) => h('option', { value: String(m) }, `${faNumber(m)} ${T.minute}`)));

  const list = h('div', { class: 'mixer__saved' });
  const showSaved = (items) => {
    list.replaceChildren(...items.map((mix) => h('span', { class: 'mixer__chip' },
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => { for (const c of CHANNELS) { show(c, mix.levels[c] ?? 0); } apply(); } }, h('bdi', {}, mix.name)),
      h('button', { type: 'button', class: 'btn btn--quiet', 'aria-label': `${T.deleteMix} ${mix.name}`, onClick: async () => {
        try { showSaved((await studyApi.deleteMix(mix.id)).mixes); } catch (error) { note.textContent = messageFor(error); }
      } }, '×'))));
  };
  showSaved(mixes);

  const name = h('input', { id: 'mix-name', class: 'field__input', type: 'text', maxlength: '40', dir: 'auto', autocomplete: 'off' });
  const save = h('button', { type: 'button', class: 'btn', onClick: async () => {
    const chosen = cleanLevels(levels);
    if (!name.value.trim() || !Object.keys(chosen).length) { note.textContent = T.mixNeeds; return; }
    try { showSaved((await studyApi.saveMix(name.value.trim(), chosen)).mixes); name.value = ''; note.textContent = T.saved; }
    catch (error) { note.textContent = error.code === 'MIX_LIMIT' ? T.mixLimit : messageFor(error); }
  } }, T.saveMix);

  const el = h('div', { class: 'study-fields mixer' },
    h('p', { class: 'meta' }, T.mixerHint),
    h('div', { class: 'study-fields' }, rows),
    h('button', { type: 'button', class: 'btn btn--quiet', onClick: halt }, T.silence),
    note,
    h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'mix-sleep' }, T.sleep), sleep), left,
    available
      ? h('div', { class: 'study-fields' }, list, h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'mix-name' }, T.mixName), name), save)
      : h('p', { class: 'meta' }, T.mixesPending));

  return { el, destroy: halt };
}

// The study room: a large clock, rhythms with a gentle bell, and the ritual around each focus session.
// The server measures the time; this page only shows it. Breaks live in the browser and are never recorded.
import { h, append, replaceChildrenOf } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDate, tehranClock } from '../../core/format.js';
import { remainingAt, breakRemaining, progressOf, breakFor, pieces } from '../../core/study-timer.js';
import { messageFor } from '../../core/errors.js';
import { announce } from '../../core/a11y.js';
import { studyApi } from '../../api/study.js';
import { workspaceApi } from '../../api/workspace.js';
import { academicApi } from '../../api/academic.js';
import { createClock } from '../../ui/study/clocks.js';
import { openingForm, closingScreen } from '../../ui/study/ritual.js';
import * as chime from '../../ui/study/chime.js';
import { stage } from '../../ui/study/stage.js';
import { createScene } from '../../ui/study/scene.js';
import { createMixer } from '../../ui/study/mixer.js';
import { createDock } from '../../ui/study/dock.js';
import { startSummary, soundSummary } from '../../core/study-summary.js';
import { gardenPanel, plantArt } from '../../ui/study/garden.js';
import { progressPanel, statsPanel } from '../../ui/study/progress.js';
import { lockedAt } from '../../core/study-progress.js';
import { quickAddButton } from '../../ui/quick-add.js';
import { facts } from '../../ui/study/facts.js';
import { stageOf } from '../../core/garden.js';
import { confirmDialog } from '../../ui/feedback.js';

export const title = fa.study.title;

const T = fa.study;
const SESSION_KEY = 'aryahub.study.session';   // an id, so a session that ended while away still gets its closing screen
const BREAK_KEY = 'aryahub.study.break';
const keep = (key, value) => { try { if (value === null) { localStorage.removeItem(key); } else { localStorage.setItem(key, JSON.stringify(value)); } } catch { /* private mode */ } };
const kept = (key) => { try { return JSON.parse(localStorage.getItem(key)); } catch { return null; } };

export async function render() {
  const [state, subjects, tasks, assignments] = await Promise.all([
    studyApi.state(),
    academicApi.subjects().then((d) => d.subjects).catch(() => []),
    workspaceApi.tasks({ status: 'open', page: 1, pageSize: 50 }).then((d) => d.tasks).catch(() => []),
    academicApi.assignments({ filter: 'open', pageSize: 50 }).then((d) => d.assignments).catch(() => []),
  ]);
  let { settings, session, today } = state;
  const available = state.available;
  const worldAvailable = state.worldAvailable;
  const saved = worldAvailable ? await studyApi.mixes().then((d) => d.mixes).catch(() => []) : [];
  let snapshot = null;
  let rest = kept(BREAK_KEY);
  let belled = false;
  let settling = false;

  const clock = createClock();
  const mode = h('p', { class: 'study__mode' });
  const wallClock = h('p', { class: 'study__now facts' });
  const todayLine = h('p', { class: 'meta facts' });
  const panel = h('div', { class: 'study__panel' });
  const message = h('p', { class: 'field__error', role: 'alert' });
  const soundNote = h('p', { class: 'meta', role: 'status' });
  const fullButton = h('button', { type: 'button', class: 'btn btn--quiet study__full' }, T.fullScreen);
  const room = h('div', { class: 'study' });
  const screen = stage(room, (full) => { fullButton.textContent = full ? T.leaveFullScreen : T.fullScreen; });
  fullButton.addEventListener('click', () => screen.toggleFull());

  const fail = (error) => { message.textContent = messageFor(error); };
  const scene = createScene();
  let dock = null;
  const mixer = createMixer({ available: worldAvailable, mixes: saved, onChange: (levels) => dock?.summarize('sound', soundSummary(levels, T, faNumber)) });
  const garden = worldAvailable ? gardenPanel() : null;
  const refreshGarden = () => { if (garden) { studyApi.garden().then((d) => { garden.show(d); dock.summarize('garden', `${faNumber(d.grown)} ${T.plantsWord}`); }).catch(fail); } };
  const growing = h('div', { class: 'study__plant' });
  // ---- what stays: level, missions, statistics, and the anonymous count ----
  const { locks, togetherAvailable } = state;
  let level = state.level;
  const togetherLine = h('p', { class: 'meta study__together', role: 'status' });
  let lastBeat = 0;
  const beat = (now) => {
    if (!togetherAvailable || !settings.together || session?.status !== 'active') { togetherLine.textContent = ''; lastBeat = 0; return; }
    if (now - lastBeat < 60000) { return; }
    lastBeat = now;
    studyApi.presence().then((d) => { togetherLine.textContent = d.count === null ? T.togetherFew : `${faNumber(d.count)} ${T.togetherMany}`; }).catch(() => { togetherLine.textContent = ''; });
  };
  const togetherBox = h('input', { type: 'checkbox', disabled: !togetherAvailable, onChange: async () => { await change({ together: togetherBox.checked }); lastBeat = 0; beat(Date.now()); } });
  togetherBox.checked = settings.together;
  const progress = progressPanel({ together: h('div', { class: 'study-fields' }, h('h3', {}, T.together), h('label', { class: 'check' }, togetherBox, T.together),
    h('p', { class: 'meta' }, T.togetherAbout), togetherAvailable ? null : h('p', { class: 'meta' }, T.togetherPending)) });
  const stats = statsPanel();
  const refreshProgress = () => studyApi.progress().then((d) => {
    level = d.level.level;
    progress.show(d, locks);
    stats.show(d);
    applyLocks();
    dock.summarize('progress', `${T.level} ${faNumber(level)} · ${faNumber(d.missions.filter((m) => m.done).length)} ${T.of} ${faNumber(d.missions.length)}`);
    dock.summarize('stats', `${faNumber(d.week.minutes)} ${T.minute}`);
  }).catch((error) => { progress.fail(messageFor(error)); stats.fail(messageFor(error)); });
  let plantShown = '';
  const showPlant = (progress) => {
    const plant = session?.plant;
    const key = plant ? `${session.id}:${stageOf('growing', progress)}` : '';
    if (key === plantShown) { return; }
    plantShown = key;
    growing.replaceChildren(...(plant ? [plantArt(plant.species, 'growing', progress)] : []));
  };
  const paint = () => {
    room.dataset.color = settings.color;
    room.dataset.size = settings.size;
    room.dataset.font = settings.font;
    room.dataset.scene = settings.scene;
    scene.set(settings.scene, settings.power);
    summarize();
  };
  const summarize = () => {
    dock?.summarize('scene', T.scenes[settings.scene]);
    dock?.summarize('look', `${T.faceShort[settings.face]} · ${T.colors[settings.color]}`);
  };

  // ---- sound: only after the first touch ----
  // a refusal is only reported when a sound was really wanted: the end of a count, or the test button
  const refusal = (result) => (result === 'unsupported' ? T.soundUnsupported : T.soundBlocked);
  const wake = async () => {
    if (!settings.chime || chime.ready()) { return; }
    if (await chime.unlock() === 'ready') { plan(); }
  };
  const ringNow = async () => {
    const result = await chime.unlock();
    if (result === 'ready') { chime.ringIn(0, settings.volume); return ''; }
    return refusal(result);
  };
  const testBell = async () => {
    const result = await chime.unlock();
    if (result !== 'ready') { bellNote.textContent = refusal(result); return; }
    bellNote.textContent = '';
    chime.test(settings.volume);
    plan();
  };
  room.addEventListener('pointerdown', wake);
  room.addEventListener('keydown', wake);

  const left = (now) => (session ? remainingAt(snapshot, now) : (rest ? breakRemaining(rest, now) : 0));
  const running = () => (session ? session.status === 'active' : Boolean(rest));
  const plan = () => {
    chime.cancel();
    belled = false;
    if (settings.chime && running()) { belled = chime.ringIn(left(Date.now()), settings.volume); }
  };

  let wallShown = '';
  const tick = () => {
    const now = Date.now();
    const wall = tehranClock(now);
    const second = new Date(now).getSeconds();
    const minuteKey = `${wall.hour}:${wall.minute}`;
    if (wallShown !== minuteKey) {
      wallShown = minuteKey;
      replaceChildrenOf(wallClock, facts([h('bdi', { dir: 'ltr' }, `${faNumber(wall.hour, { minimumIntegerDigits: 2 })}:${faNumber(wall.minute, { minimumIntegerDigits: 2 })}`), formatDate(new Date(now).toISOString(), { weekday: 'long', day: 'numeric', month: 'long' })]));
    }
    if (session || rest) {
      const seconds = left(now);
      const planned = session ? session.plannedSeconds : rest.minutes * 60;
      mode.textContent = session ? (session.status === 'paused' ? T.paused : T.focusing) : T.onBreak;
      clock.update(settings.face, { values: pieces(seconds, settings.seconds), seconds, showSeconds: settings.seconds, hands: null, progress: progressOf(seconds, planned), label: T.remaining });
      showPlant(progressOf(seconds, planned));
      if (seconds === 0 && running()) { ended(); }
    } else {
      mode.textContent = T.idle;
      clock.update(settings.face, { values: settings.seconds ? [wall.hour, wall.minute, second] : [wall.hour, wall.minute], seconds: second, showSeconds: settings.seconds,
        hands: { hour: wall.hour, minute: wall.minute, second }, progress: second / 60, label: T.now });
      showPlant(0);
    }
    beat(now);
  };

  const showToday = () => { replaceChildrenOf(todayLine, facts([`${T.todayMinutes}: ${faNumber(today.minutes)}`, `${T.todayRounds}: ${faNumber(today.rounds)}`])); };

  // ---- panels ----
  const adopt = (data) => {
    session = data.session;
    today = data.today;
    if (session) {
      snapshot = { remainingSeconds: session.remainingSeconds, status: session.status, at: Date.now() };
      keep(SESSION_KEY, session.id);
      rest = null;
      keep(BREAK_KEY, null);
    }
    showToday();
  };

  const startButton = h('button', { type: 'submit', form: 'study-form', class: 'btn btn--accent study__start' }, T.start);
  const form = openingForm({ settings, available, subjects, tasks, assignments, submit: startButton,
    onInvalid: () => dock.open('rhythm'),
    onChange: (chosen) => dock?.summarize('rhythm', startSummary(chosen, T, faNumber)),
    onStart: async (body, chosen) => {
      message.textContent = '';
      await wake();
      try {
        adopt(await studyApi.start(body));
        // remembering the choice must never get in the way of the session that has already started
        if (available) { settings = await studyApi.saveSettings(chosen).then((d) => d.settings, () => settings); }
        screen.keepAwake(true).then((ok) => { if (!ok) { soundNote.textContent = T.noWakeLock; } });
        plan();
        dock.open(null, { focus: false });
        show();
        announce(T.focusing);
      } catch (error) { fail(error); }
    } });

  const act = async (name) => {
    message.textContent = '';
    try {
      await workspaceApi.focusAction(session.id, name);
      if (name === 'finish' || name === 'cancel') { chime.cancel(); await close(session.id); return; }
      adopt(await studyApi.state());
      plan();
      show();
    } catch (error) { fail(error); }
  };

  const controls = () => h('div', { class: 'button-row study__controls' },
    h('button', { type: 'button', class: 'btn', onClick: () => act(session.status === 'active' ? 'pause' : 'resume') }, session.status === 'active' ? fa.workspace.pause : fa.workspace.resume),
    h('button', { type: 'button', class: 'btn btn--accent', onClick: () => act('finish') }, fa.workspace.finish),
    h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => { if (await confirmDialog({ title: T.abandonTitle, text: T.abandonText, confirm: fa.workspace.abandon, danger: true })) { act('cancel'); } } }, fa.workspace.abandon));

  const live = () => h('div', { class: 'study__live' }, session.study?.intention ? h('p', { class: 'study__intention' }, h('bdi', {}, session.study.intention)) : null, controls());

  const resting = () => h('div', { class: 'study__live' }, h('p', {}, T.breakHint),
    h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => { rest = null; keep(BREAK_KEY, null); chime.cancel(); show(); } }, T.endBreak));

  const show = () => {
    paint();
    panel.replaceChildren(session ? live() : (rest ? resting() : startButton));
    tick();
  };

  async function close(id) {
    session = null;
    screen.keepAwake(false);
    try {
      const { summary } = await studyApi.summary(id);
      today = summary.today;
      showToday();
      const done = () => { keep(SESSION_KEY, null); show(); };
      panel.replaceChildren(closingScreen({
        summary, available, breakMinutes: breakFor(summary.study?.rhythm ?? settings.rhythm, summary.today.rounds, summary.study?.breakMinutes ?? settings.breakMinutes),
        onReflect: async (n) => { try { await studyApi.reflect(id, n); return true; } catch (error) { fail(error); return false; } },
        onBreak: async (minutes) => { await wake(); keep(SESSION_KEY, null); rest = { minutes, endsAt: Date.now() + minutes * 60000 }; keep(BREAK_KEY, rest); plan(); show(); },
        onDone: done,
      }));
      panel.scrollIntoView({ block: 'nearest' });
      announce(summary.status === 'completed' ? T.finished : T.stopped);
      refreshGarden();
      refreshProgress();
      tick();
    } catch (error) {
      keep(SESSION_KEY, null);
      if (error.status !== 404) { fail(error); }   // 404: an id left by another account on this device
      show();
    }
  }

  /** The count reached zero: the server decides whether the session is really over. */
  async function ended() {
    if (settling) { return; }
    settling = true;
    // the bell was placed in advance; if that never happened (or the sound was cut off), try now and say if it is refused
    const refused = settings.chime && !(belled && chime.ready()) ? await ringNow() : '';
    soundNote.textContent = refused;
    if (rest && !session) {
      rest = null;
      keep(BREAK_KEY, null);
      announce(T.breakOver);
      show();
      message.textContent = '';
      soundNote.textContent = [T.breakOver, refused].filter(Boolean).join(' ');
    } else if (session) {
      try {
        const id = session.id;
        const data = await studyApi.state();
        if (data.session) { adopt(data); show(); } else { await close(id); }
      } catch (error) { fail(error); }
    }
    settling = false;
  }

  // ---- settings ----
  const change = async (patch) => {
    settings = { ...settings, ...patch };
    paint();
    tick();
    if ('chime' in patch || 'volume' in patch) { await wake(); plan(); }
    if (!available) { return; }
    try { await studyApi.saveSettings(patch); } catch (error) { fail(error); }
  };
  const choose = (key, labels) => {
    const el = h('select', { id: `v-${key}`, class: 'field__input', onChange: () => change({ [key]: el.value }) }, Object.entries(labels).map(([v, t]) => h('option', { value: v }, t)));
    el.value = settings[key];
    return h('div', { class: 'field' }, h('label', { class: 'field__label', for: `v-${key}` }, T.settingNames[key]), el);
  };
  const check = (key) => {
    const el = h('input', { type: 'checkbox', onChange: () => change({ [key]: el.checked }) });
    el.checked = settings[key];
    return h('label', { class: 'check' }, el, T.settingNames[key]);
  };
  /** Marks the looks above the student's level; the server refuses them too. */
  function applyLocks() {
    for (const button of sceneButtons) {
      const value = button.getAttribute('data-scene-choice');
      const need = lockedAt(locks, 'scene', value, level);
      button.disabled = need > 0 && value !== settings.scene;
      button.textContent = need ? `${T.scenes[value]} · ${T.lockedChoice} ${faNumber(need)}` : T.scenes[value];
    }
    for (const [key, labels] of [['face', T.faces], ['plant', T.species]]) {
      for (const option of room.querySelectorAll(`#v-${key} option`)) {
        const need = lockedAt(locks, key, option.value, level);
        option.disabled = need > 0 && option.value !== settings[key];
        option.textContent = need ? `${labels[option.value]} · ${T.lockedChoice} ${faNumber(need)}` : labels[option.value];
      }
    }
  }
  const bellNote = h('p', { class: 'field__error', role: 'status' });
  const look = h('div', { class: 'study-fields' },
    h('div', { class: 'study-fields' }, choose('face', T.faces), choose('font', T.fonts), choose('color', T.colors), choose('size', T.sizes), check('seconds')),
    h('div', { class: 'study-fields' }, check('chime'), choose('volume', T.volumes),
      h('div', { class: 'study-bell' }, h('button', { type: 'button', class: 'btn btn--quiet', onClick: testBell }, T.testBell), h('span', { class: 'meta' }, T.testBellHint)), bellNote),
    h('p', { class: 'meta' }, T.bellWhen),
    h('p', { class: 'meta' }, T.bellLimit),
    available ? null : h('p', { class: 'meta' }, T.settingsNotKept));

  // one tap per scene
  const sceneButtons = Object.entries(T.scenes).map(([value, label]) => h('button', { type: 'button', class: 'chip', 'data-scene-choice': value, 'aria-pressed': String(settings.scene === value), onClick: () => {
    for (const button of sceneButtons) { button.setAttribute('aria-pressed', String(button.getAttribute('data-scene-choice') === value)); }
    change({ scene: value });
  } }, label));
  const sceneBody = h('div', { class: 'study-fields' }, h('div', { class: 'chips', role: 'group', 'aria-label': T.settingNames.scene }, sceneButtons), choose('power', T.powers));
  const gardenBody = garden ? h('div', { class: 'study-fields' }, choose('plant', T.species), garden.el) : null;

  dock = createDock([
    { name: 'scene', title: T.settingNames.scene, body: sceneBody },
    { name: 'sound', title: T.soundTab, body: mixer.el },
    { name: 'rhythm', title: T.rhythm, body: form },
    { name: 'look', title: T.lookTab, body: look },
    ...(garden ? [{ name: 'garden', title: T.gardenTab, body: gardenBody }] : []),
    { name: 'progress', title: T.progressTab, body: progress.el },
    { name: 'stats', title: T.statsTab, body: stats.el },
  ]);
  dock.summarize('sound', soundSummary({}, T, faNumber));
  dock.summarize('rhythm', startSummary({ rhythm: settings.rhythm, focusMinutes: settings.focusMinutes }, T, faNumber));

  // append() from core/dom skips null and undefined; the browser's own append would print them as words
  append(room, [
    h('h1', { class: 'study__title' }, T.title),
    h('div', { class: 'study__view' }, scene.el, fullButton, h('div', { class: 'study__face' }, mode, clock.el, wallClock, todayLine, togetherLine), growing),
    message, soundNote, panel,
    quickAddButton({ kinds: ['note', 'task'], className: 'btn--quiet quick-add', host: () => room }),
    available ? null : h('p', { class: 'meta' }, T.pending),
    dock.el,
  ]);

  paint();
  showToday();
  if (session) { adopt(state); }
  if (rest && breakRemaining(rest, Date.now()) === 0) { rest = null; keep(BREAK_KEY, null); }
  show();
  refreshGarden();
  applyLocks();
  refreshProgress();
  const pending = kept(SESSION_KEY);
  if (!session && pending) { await close(pending); }

  const resync = async () => {
    if (document.visibilityState !== 'visible' || !session) { tick(); return; }
    try {
      const id = session.id;
      const data = await studyApi.state();
      if (data.session) { adopt(data); show(); } else { await close(id); }
    } catch (error) { fail(error); }
  };
  document.addEventListener('visibilitychange', resync);

  let seen = false;
  const timer = window.setInterval(() => {
    if (room.isConnected) { seen = true; tick(); return; }
    if (!seen) { return; }   // not on screen yet
    clearInterval(timer);
    document.removeEventListener('visibilitychange', resync);
    chime.cancel();
    mixer.destroy();
    scene.destroy();
    screen.destroy();
  }, 250);

  return room;
}

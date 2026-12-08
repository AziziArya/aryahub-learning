// The canvas behind the clock. Fixed layers are painted once into hidden canvases; only the moving parts are redrawn,
// slowly on weak devices, not at all with reduced motion or while the page is hidden.
import { h } from '../../core/dom.js';
import { powerMode, createGovernor, seeded, FRAME_MS } from '../../core/study-power.js';
import { rain, forest, city } from './scenes-outdoor.js';
import { cafe, fireplace, library } from './scenes-indoor.js';

export const SCENES = { rain, cafe, fireplace, library, forest, city };

const reducedMotion = () => document.documentElement.dataset.motion === 'reduce' || window.matchMedia('(prefers-reduced-motion: reduce)').matches;

export function createScene() {
  const canvas = h('canvas', { class: 'study-scene', 'aria-hidden': 'true' });
  let name = 'none';
  let setting = 'auto';
  let mode = 'full';
  let forcedLow = false;
  let art = null;
  let layers = null;
  let frame = 0;
  let last = 0;
  let size = '';
  const governor = createGovernor();

  const draw = (now) => {
    const g = canvas.getContext('2d');
    const t = now / 1000;
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.drawImage(layers.back, 0, 0);
    g.setTransform(layers.scale, 0, 0, layers.scale, 0, 0);
    art.move(g, t);
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.drawImage(layers.front, 0, 0);
    g.setTransform(layers.scale, 0, 0, layers.scale, 0, 0);
    art.over(g, t);
  };

  const stop = () => { cancelAnimationFrame(frame); frame = 0; };
  const run = () => { if (art && mode !== 'still' && !frame && !document.hidden) { frame = requestAnimationFrame(loop); } };

  function loop(now) {
    frame = 0;
    if (!art || !canvas.isConnected || document.hidden) { return; }
    if (now - last >= FRAME_MS[mode] - 4) {
      last = now;
      const before = performance.now();
      draw(now);
      if (mode === 'full' && setting === 'auto' && governor(performance.now() - before)) { forcedLow = true; build(); return; }
    }
    frame = requestAnimationFrame(loop);
  }

  function build() {
    stop();
    art = null;
    const width = canvas.clientWidth;
    const height = canvas.clientHeight;
    size = `${width}x${height}`;
    if (name === 'none' || !SCENES[name] || width < 10 || height < 10) { return; }
    mode = powerMode(setting, { reducedMotion: reducedMotion(), cores: navigator.hardwareConcurrency, memory: navigator.deviceMemory, saveData: navigator.connection?.saveData });
    if (mode === 'full' && forcedLow) { mode = 'low'; }
    const scale = mode === 'low' ? 1 : Math.min(window.devicePixelRatio || 1, 1.5);
    canvas.width = Math.round(width * scale);
    canvas.height = Math.round(height * scale);
    canvas.dataset.mode = mode;
    // one unit is about 1% of a portrait phone; wide screens keep the same look instead of growing huge
    const u = Math.min(width / 100, height / 130) * (width > height ? 1.15 : 1);
    art = SCENES[name]({ w: width, h: height, u, r: seeded(name.length * 7919 + name.charCodeAt(0)), density: mode === 'low' ? 0.5 : 1 });
    const layer = (paint) => {
      const c = document.createElement('canvas');
      c.width = canvas.width;
      c.height = canvas.height;
      const g = c.getContext('2d');
      g.setTransform(scale, 0, 0, scale, 0, 0);
      paint(g);
      return c;
    };
    layers = { back: layer(art.back), front: layer(art.front), scale };
    draw(mode === 'still' ? 7000 : performance.now());
    run();
  }

  const resized = new ResizeObserver(() => { if (`${canvas.clientWidth}x${canvas.clientHeight}` !== size) { build(); } });
  resized.observe(canvas);
  const visibility = () => { if (document.hidden) { stop(); } else { run(); } };
  document.addEventListener('visibilitychange', visibility);

  return {
    el: canvas,
    set(nextName, nextSetting) {
      if (nextName === name && nextSetting === setting && art) { return; }
      name = nextName;
      setting = nextSetting;
      forcedLow = false;
      build();
    },
    destroy() {
      stop();
      art = null;
      resized.disconnect();
      document.removeEventListener('visibilitychange', visibility);
    },
  };
}

// Every sound is made here with Web Audio from generated noise and short tones. Works on any audio context, so it can
// also be rendered silently to check that each channel really produces sound.
import { noise, gainFor, FADE_SECONDS } from '../../core/audio-noise.js';

export function createSynth(context, random = Math.random) {
  const master = context.createGain();
  master.gain.value = 0.9;
  master.connect(context.destination);
  const buffers = {};
  const channels = new Map();

  const buffer = (kind) => {
    if (!buffers[kind]) {
      const b = context.createBuffer(1, context.sampleRate * 5, context.sampleRate);
      b.getChannelData(0).set(noise(kind, b.length, random));
      buffers[kind] = b;
    }
    return buffers[kind];
  };
  const loop = (kind) => {
    const source = context.createBufferSource();
    source.buffer = buffer(kind);
    source.loop = true;
    source.start(0, random() * 4);
    return source;
  };
  const filter = (type, frequency, q = 0.7) => {
    const f = context.createBiquadFilter();
    f.type = type;
    f.frequency.value = frequency;
    f.Q.value = q;
    return f;
  };
  const gain = (value) => { const g = context.createGain(); g.gain.value = value; return g; };
  const chain = (...nodes) => { nodes.reduce((a, b) => { a.connect(b); return b; }); return nodes[0]; };

  /** One short shaped sound: a noise grain or a tone. */
  const hit = (out, { at, length, peak, kind, frequency, type = 'highpass', tone = false, attack = 0.004 }) => {
    const source = tone ? context.createOscillator() : context.createBufferSource();
    const envelope = gain(0);
    envelope.gain.setValueAtTime(0.0001, at);
    envelope.gain.exponentialRampToValueAtTime(peak, at + attack);
    envelope.gain.exponentialRampToValueAtTime(0.0001, at + length);
    if (tone) {
      source.frequency.value = frequency;
      chain(source, envelope, out);
      source.start(at);
    } else {
      source.buffer = buffer(kind);
      chain(source, filter(type, frequency), envelope, out);
      source.start(at, random() * 3);
    }
    source.stop(at + length + 0.05);
  };

  const wobble = (parameter, rate, depth, nodes) => {
    const lfo = context.createOscillator();
    const amount = gain(depth);
    lfo.frequency.value = rate;
    lfo.connect(amount);
    amount.connect(parameter);
    lfo.start();
    nodes.push(lfo);
  };

  // Each maker wires its steady sound into `out` and may return a function that schedules random events.
  const MAKERS = {
    white: (out, nodes) => { const s = loop('white'); nodes.push(s); chain(s, gain(0.25), out); },
    brown: (out, nodes) => { const s = loop('brown'); nodes.push(s); chain(s, gain(0.8), out); },
    rain: (out, nodes) => {
      const s = loop('pink'); nodes.push(s);
      chain(s, filter('highpass', 500), filter('lowpass', 6500), gain(0.9), out);
      return { every: () => 0.03 + random() * 0.09, play: (at) => hit(out, { at, length: 0.03, peak: 0.04 + random() * 0.12, kind: 'white', frequency: 2500 + random() * 4000 }) };
    },
    thunder: (out) => ({ first: 1.5, every: () => 12 + random() * 25, play: (at) => {
      hit(out, { at, length: 4 + random() * 3, peak: 0.9, kind: 'brown', type: 'lowpass', frequency: 130 + random() * 120, attack: 0.25 });
      hit(out, { at: at + 0.5, length: 2.5, peak: 0.5, kind: 'brown', type: 'lowpass', frequency: 320, attack: 0.4 });
    } }),
    fire: (out, nodes) => {
      const s = loop('brown'); nodes.push(s);
      chain(s, filter('lowpass', 420), gain(0.7), out);
      return { every: () => 0.02 + random() ** 2 * 0.45, play: (at) => hit(out, { at, length: 0.008 + random() * 0.035, peak: 0.08 + random() ** 2 * 0.55, kind: 'white', frequency: 900 + random() * 3000, attack: 0.001 }) };
    },
    wind: (out, nodes) => {
      const s = loop('brown'); nodes.push(s);
      const band = filter('bandpass', 480, 1.4);
      const body = gain(1.6);
      chain(s, band, body, out);
      wobble(band.frequency, 0.07, 220, nodes);
      wobble(body.gain, 0.11, 0.8, nodes);
    },
    cafe: (out, nodes) => {
      const s = loop('pink'); nodes.push(s);
      const murmur = gain(0.55);
      chain(s, filter('bandpass', 420, 0.8), murmur, out);
      wobble(murmur.gain, 0.31, 0.18, nodes);
      wobble(murmur.gain, 1.7, 0.09, nodes);
      return { every: () => 1.5 + random() * 6, play: (at) => {
        const base = 2100 + random() * 1600;
        hit(out, { at, length: 0.35, peak: 0.05, tone: true, frequency: base });
        hit(out, { at: at + 0.02, length: 0.25, peak: 0.025, tone: true, frequency: base * 1.52 });
      } };
    },
  };

  const add = (name) => {
    const out = gain(0);
    out.connect(master);
    const nodes = [];
    const events = MAKERS[name](out, nodes) ?? null;
    const channel = { out, nodes, events, next: context.currentTime + (events ? events.first ?? random() * 0.5 : 0) };
    channels.set(name, channel);
    return channel;
  };
  const drop = (name) => {
    const channel = channels.get(name);
    if (!channel) { return; }
    for (const node of channel.nodes) { try { node.stop(); } catch { /* already stopped */ } }
    channel.out.disconnect();
    channels.delete(name);
  };

  return {
    set(name, level) {
      if (!MAKERS[name]) { return; }
      if (level <= 0) { drop(name); return; }
      const channel = channels.get(name) ?? add(name);
      channel.out.gain.setTargetAtTime(gainFor(level), context.currentTime, 0.05);
    },
    /** Places random events on the audio clock up to `until`. */
    schedule(until) {
      for (const channel of channels.values()) {
        if (!channel.events) { continue; }
        if (channel.next < context.currentTime) { channel.next = context.currentTime; }
        while (channel.next < until) { channel.events.play(channel.next); channel.next += channel.events.every(); }
      }
    },
    /** Fade to silence at `seconds` from now; null clears. Lives on the audio clock, so it also works in the background. */
    sleepIn(seconds) {
      const now = context.currentTime;
      master.gain.cancelScheduledValues(now);
      master.gain.setValueAtTime(0.9, now);
      if (seconds === null) { return; }
      master.gain.setValueAtTime(0.9, now + Math.max(0, seconds - FADE_SECONDS));
      master.gain.linearRampToValueAtTime(0.0001, now + seconds);
    },
    stop() { for (const name of [...channels.keys()]) { drop(name); } },
  };
}

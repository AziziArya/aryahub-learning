// Rainy window, misty forest and night city. Every shape is drawn here; there are no image files.
// A scene is built for one size: { back(g), move(g, t), front(g), over(g, t) }. back and front are painted once and kept.
import { TAU, linear, box, disc, oval, glow, poly, line, steam, flame, times } from './scene-draw.js';

export function rain({ w, h, u, r, density }) {
  const sill = h * 0.84;
  const lights = times(46, () => ({ x: r() * w, y: h * (0.5 + r() * 0.3), s: u * (1.2 + r() * 3.2), c: ['255,196,110', '255,140,120', '150,190,255', '255,225,160'][Math.floor(r() * 4)], a: 0.25 + r() * 0.45 }));
  const drops = times((w * h / 2200) * density, () => ({ x: r() * w * 1.2, y: r(), v: 0.7 + r() * 0.8, l: u * (3 + r() * 5), a: 0.12 + r() * 0.25 }));
  const beads = times(70 * density, () => ({ x: r() * w, y: r() * sill, s: u * (0.35 + r() * 0.7), v: r() < 0.18 ? 6 + r() * 14 : 0 }));
  const mug = { x: w * 0.7, y: sill, s: u * 9 };
  return {
    back(g) {
      box(g, 0, 0, w, h, linear(g, 0, 0, 0, h, [[0, '#0A1230'], [0.6, '#24325C'], [1, '#3C3A5E']]));
      glow(g, w * 0.76, h * 0.12, u * 30, '200,215,255', 0.35);
      disc(g, w * 0.76, h * 0.12, u * 5, '#EEF2FF');
      let x = 0;
      while (x < w) {
        const bw = u * (9 + r() * 12);
        const top = h * (0.52 + r() * 0.2);
        box(g, x, top, bw, h - top, '#121A35');
        for (let wy = top + u * 3; wy < sill - u * 3; wy += u * 4.5) {
          for (let wx = x + u * 1.5; wx < x + bw - u * 2; wx += u * 3.5) { if (r() < 0.3) { box(g, wx, wy, u * 1.4, u * 2, r() < 0.8 ? '#F6C56B' : '#9CC3FF'); } }
        }
        x += bw + u;
      }
      for (const l of lights) { glow(g, l.x, l.y, l.s * 2.2, l.c, l.a); disc(g, l.x, l.y, l.s * 0.5, `rgba(${l.c},${l.a})`); }
    },
    move(g, t) {
      for (const d of drops) {
        const y = ((d.y + t * d.v * 0.75) % 1) * (h + d.l) - d.l;
        line(g, d.x - y * 0.18, y, d.x - y * 0.18 - d.l * 0.18, y + d.l, `rgba(190,210,255,${d.a})`, u * 0.28);
      }
      for (const b of beads) {
        const y = b.v ? (b.y + t * b.v) % sill : b.y;
        if (b.v) { line(g, b.x, Math.max(0, y - u * 7), b.x, y, 'rgba(210,225,255,0.14)', b.s * 0.9); }
        oval(g, b.x, y, b.s * 0.8, b.s, 'rgba(200,220,255,0.28)');
        disc(g, b.x - b.s * 0.25, y - b.s * 0.3, b.s * 0.25, 'rgba(255,255,255,0.75)');
      }
    },
    front(g) {
      const wood = '#3A2418';
      const edge = '#5A3A26';
      for (const x of [w * 0.13, w * 0.87]) { box(g, x - u * 0.9, 0, u * 1.8, sill, wood); box(g, x - u * 0.9, 0, u * 0.4, sill, edge); }
      box(g, 0, 0, w, u * 3, wood);
      for (const side of [0, 1]) {   // curtains, gathered at the middle
        const X = (v) => (side ? w - v : v);
        g.fillStyle = linear(g, X(0), 0, X(w * 0.16), 0, [[0, '#4A1620'], [0.35, '#7A2A34'], [0.55, '#511822'], [0.8, '#83303A'], [1, '#3E121B']]);
        g.beginPath();
        g.moveTo(X(0), 0); g.lineTo(X(w * 0.17), 0);
        g.quadraticCurveTo(X(w * 0.13), h * 0.35, X(w * 0.045), h * 0.6);
        g.quadraticCurveTo(X(w * 0.12), h * 0.74, X(w * 0.13), h); g.lineTo(X(0), h);
        g.fill();
        box(g, side ? w - w * 0.07 : 0, h * 0.585, w * 0.07, u * 2.2, '#C9973F', u);
      }
      box(g, 0, sill, w, h - sill, linear(g, 0, sill, 0, h, [[0, '#6B452C'], [0.12, '#4C2F1E'], [1, '#24150D']]));
      box(g, 0, sill, w, u * 0.8, '#8E6340');
      [['#2F5D62', 15], ['#A4452F', 13], ['#D9A441', 11]].forEach(([c, len], i) => {   // books
        box(g, w * 0.2 + i * u, sill - (i + 1) * u * 2.4, u * len, u * 2.4, c, u * 0.4);
        box(g, w * 0.2 + i * u + u, sill - (i + 1) * u * 2.4 + u * 0.8, u * (len - 2), u * 0.5, 'rgba(255,255,255,0.35)');
      });
      const px = w * 0.44;   // potted plant
      for (let i = 0; i < 9; i += 1) { const a = -Math.PI / 2 + (i - 4) * 0.28; oval(g, px + Math.cos(a) * u * 5, sill - u * 9 + Math.sin(a) * u * 5, u * 4.2, u * 1.5, i % 2 ? '#3F7A55' : '#2F6244', a); }
      poly(g, [[px - u * 4.5, sill - u * 7], [px + u * 4.5, sill - u * 7], [px + u * 3.2, sill], [px - u * 3.2, sill]], '#B4603C');
      box(g, px - u * 5, sill - u * 8, u * 10, u * 1.8, '#C87048', u * 0.4);
      box(g, mug.x - mug.s / 2, mug.y - mug.s, mug.s, mug.s, '#E9E1CF', mug.s * 0.18);
      g.strokeStyle = '#E9E1CF'; g.lineWidth = mug.s * 0.12; g.beginPath(); g.arc(mug.x + mug.s / 2, mug.y - mug.s * 0.55, mug.s * 0.22, -Math.PI / 2, Math.PI / 2); g.stroke();
      box(g, mug.x - mug.s / 2, mug.y - mug.s * 0.62, mug.s, mug.s * 0.16, '#C2562F');
      box(g, w * 0.8, sill - u * 6, u * 3, u * 6, '#F1E6D0', u * 0.5);
    },
    over(g, t) {
      steam(g, mug.x, mug.y - mug.s * 1.1, mug.s, t);
      flame(g, w * 0.8 + u * 1.5, sill - u * 6.4, u * 1.5, t);
    },
  };
}

function pine(g, x, base, height, color) {
  const half = height * 0.22;
  box(g, x - height * 0.02, base - height * 0.12, height * 0.04, height * 0.12, color);
  for (let i = 0; i < 4; i += 1) {
    const top = base - height + i * height * 0.19;
    const wide = half * (0.5 + i * 0.22);
    poly(g, [[x, top], [x + wide, top + height * 0.34], [x + wide * 0.35, top + height * 0.3], [x - wide * 0.35, top + height * 0.3], [x - wide, top + height * 0.34]], color);
  }
}

function fog(g, y, thick, w, t, speed, alpha) {
  for (let i = 0; i < 6; i += 1) {
    const x = (((i * 0.23 + t * speed) % 1.4) - 0.2) * w;
    g.save();
    g.translate(x, y + Math.sin(t * 0.3 + i) * thick * 0.15);
    g.scale(3.4, 1);
    glow(g, 0, 0, thick, '214,236,232', alpha);
    g.restore();
  }
}

export function forest({ w, h, u, r, density }) {
  const row = (count, base, size, jitter) => times(count, (i) => ({ x: (i + 0.5 + (r() - 0.5) * 0.7) * (w / count), base: base + r() * jitter, height: size * (0.7 + r() * 0.6) }));
  const far = row(Math.ceil(w / (u * 6)), h * 0.64, h * 0.16, h * 0.02);
  const mid = row(Math.ceil(w / (u * 9)), h * 0.76, h * 0.25, h * 0.03);
  const near = row(Math.ceil(w / (u * 15)), h * 0.95, h * 0.4, h * 0.06).filter((p) => Math.abs(p.x - w / 2) > w * 0.2);
  const flies = times(26 * density, () => ({ x: r() * w, y: h * (0.62 + r() * 0.34), a: r() * TAU, v: 0.2 + r() * 0.5 }));
  const cabin = { x: w * 0.62, y: h * 0.8, s: u * 11 };
  const ridge = (g, base, rise, color) => {
    const pts = [[0, h]];
    for (let i = 0; i <= 8; i += 1) { pts.push([(i / 8) * w, base - r() * rise]); }
    pts.push([w, h]);
    poly(g, pts, color);
  };
  return {
    back(g) {
      box(g, 0, 0, w, h, linear(g, 0, 0, 0, h * 0.8, [[0, '#0F2A3A'], [0.55, '#33626A'], [1, '#C7CDA8']]));
      glow(g, w * 0.28, h * 0.46, u * 40, '255,226,160', 0.6);
      disc(g, w * 0.28, h * 0.46, u * 6.5, '#FFF0C4');
      ridge(g, h * 0.56, h * 0.14, '#47727A');
      ridge(g, h * 0.62, h * 0.1, '#355C63');
      for (const p of far) { pine(g, p.x, p.base, p.height, '#2B4D52'); }
      box(g, 0, h * 0.64, w, h * 0.36, '#23413F');
    },
    move(g, t) { fog(g, h * 0.64, h * 0.055, w, t, 0.008, 0.5); },
    front(g) {
      for (const p of mid) { pine(g, p.x, p.base, p.height, '#17332F'); }
      box(g, 0, h * 0.76, w, h * 0.24, linear(g, 0, h * 0.76, 0, h, [[0, '#17332F'], [1, '#0A1917']]));
      poly(g, [[w * 0.42, h], [w * 0.6, cabin.y], [w * 0.66, cabin.y], [w * 0.62, h]], '#2F4A41');   // path
      box(g, cabin.x - cabin.s / 2, cabin.y - cabin.s * 0.62, cabin.s, cabin.s * 0.62, '#3B2A20');
      poly(g, [[cabin.x - cabin.s * 0.66, cabin.y - cabin.s * 0.58], [cabin.x, cabin.y - cabin.s * 1.15], [cabin.x + cabin.s * 0.66, cabin.y - cabin.s * 0.58]], '#241712');
      box(g, cabin.x + cabin.s * 0.22, cabin.y - cabin.s * 1.1, cabin.s * 0.12, cabin.s * 0.34, '#241712');
      box(g, cabin.x - cabin.s * 0.34, cabin.y - cabin.s * 0.46, cabin.s * 0.24, cabin.s * 0.24, '#FFC663');
      box(g, cabin.x + cabin.s * 0.1, cabin.y - cabin.s * 0.42, cabin.s * 0.2, cabin.s * 0.42, '#1B100B');
      for (const p of near) { pine(g, p.x, p.base, p.height, '#08161A'); }
      for (let i = 0; i < w / (u * 3); i += 1) {   // ferns and grass
        const x = i * u * 3 + r() * u * 3;
        for (let k = -2; k <= 2; k += 1) { line(g, x, h, x + k * u * 1.8 + r() * u, h - u * (4 + r() * 6), '#0C2220', u * 0.7); }
      }
    },
    over(g, t) {
      glow(g, cabin.x - cabin.s * 0.22, cabin.y - cabin.s * 0.34, cabin.s, '255,190,90', 0.3 + Math.sin(t * 2) * 0.04);
      for (let i = 0; i < 4; i += 1) { const p = (t * 0.12 + i / 4) % 1; disc(g, cabin.x + cabin.s * 0.28 + p * u * 7, cabin.y - cabin.s * 1.15 - p * u * 13, u * (1 + p * 3), `rgba(220,230,225,${0.3 * (1 - p)})`); }
      fog(g, h * 0.84, h * 0.045, w, t + 40, 0.014, 0.28);
      for (const f of flies) {
        const x = f.x + Math.sin(t * f.v + f.a) * u * 8;
        const y = f.y + Math.cos(t * f.v * 1.4 + f.a) * u * 4;
        const a = 0.35 + 0.65 * Math.max(0, Math.sin(t * 1.7 + f.a * 3));
        glow(g, x, y, u * 2.4, '225,255,140', a * 0.7);
        disc(g, x, y, u * 0.4, `rgba(245,255,190,${a})`);
      }
      for (let i = 0; i < 3; i += 1) {   // a few birds crossing the sky
        const x = (((t * 0.025 + i * 0.045) % 1.3) - 0.15) * w;
        const y = h * 0.1 + i * u * 3 + Math.sin(t + i) * u;
        const flap = Math.sin(t * 6 + i) * u * 0.9;
        line(g, x - u * 1.8, y - flap, x, y, '#0B1D26', u * 0.4);
        line(g, x, y, x + u * 1.8, y - flap, '#0B1D26', u * 0.4);
      }
    },
  };
}

export function city({ w, h, u, r, density }) {
  const water = h * 0.82;
  const stars = times(90 * density, () => ({ x: r() * w, y: r() * h * 0.5, s: u * (0.15 + r() * 0.3), p: r() * TAU }));
  const row = (minH, maxH, wide) => {
    const out = [];
    for (let x = -u * 2; x < w;) { const bw = u * (wide + r() * wide); out.push({ x, w: bw, top: water - h * (minH + r() * (maxH - minH)), spire: r() < 0.25 }); x += bw + u * 0.6; }
    return out;
  };
  const tall = h > w ? 1.35 : 1;   // a phone screen has more sky to fill
  const far = row(0.2 * tall, 0.38 * tall, 7);
  const near = row(0.1 * tall, 0.27 * tall, 10);
  const blinking = [];
  const windows = (g, b, lit, size) => {
    for (let y = b.top + u * 2.4; y < water - u * 6; y += size * 2.2) {
      for (let x = b.x + u * 1.4; x < b.x + b.w - size - u; x += size * 2) {
        const roll = r();
        if (roll < lit) { box(g, x, y, size, size * 1.3, roll < lit * 0.75 ? '#FFD27A' : '#BFE0FF'); } else if (roll > 0.985) { blinking.push({ x, y, s: size, p: r() * TAU, v: 0.2 + r() * 0.5 }); }
      }
    }
  };
  return {
    back(g) {
      box(g, 0, 0, w, h, linear(g, 0, 0, 0, water, [[0, '#070B22'], [0.55, '#23245A'], [0.85, '#6A3B6E'], [1, '#C46A62']]));
      glow(g, w * 0.2, h * 0.11, u * 26, '255,236,200', 0.3);
      disc(g, w * 0.2, h * 0.11, u * 5.5, '#FFF3D6');
      disc(g, w * 0.2 + u * 2.4, h * 0.11 - u * 1.4, u * 4.8, '#141845');
      for (const b of far) { box(g, b.x, b.top, b.w, water - b.top, '#1A1B44'); if (b.spire) { line(g, b.x + b.w / 2, b.top, b.x + b.w / 2, b.top - u * 8, '#1A1B44', u * 0.7); } windows(g, b, 0.22, u * 0.9); }
    },
    move(g, t) {
      for (const s of stars) { disc(g, s.x, s.y, s.s, `rgba(255,255,255,${0.35 + 0.55 * Math.abs(Math.sin(t * 0.8 + s.p))})`); }
      const plane = (((t * 0.018) % 1.4) - 0.2) * w;
      disc(g, plane, h * 0.06, u * 0.5, '#FFFFFF');
      if (Math.sin(t * 5) > 0.4) { disc(g, plane - u * 2, h * 0.06, u * 0.5, '#FF5A5A'); }
    },
    front(g) {
      for (const b of near) { box(g, b.x, b.top, b.w, water - b.top, '#0B0E27'); box(g, b.x, b.top, b.w, u * 0.7, '#2E2F66'); windows(g, b, 0.3, u * 1.3); }
      box(g, 0, water, w, h - water, linear(g, 0, water, 0, h, [[0, '#2B2150'], [1, '#070917']]));
      const deck = water - u * 4;   // bridge
      box(g, 0, deck, w, u * 1.6, '#05060F');
      for (let x = u * 6; x < w; x += u * 18) {
        box(g, x, deck, u * 1.8, water - deck + u * 3, '#05060F');
        g.strokeStyle = '#05060F'; g.lineWidth = u * 0.8; g.beginPath(); g.arc(x + u * 9.9, deck + u * 9, u * 9, Math.PI * 1.17, Math.PI * 1.83); g.stroke();
      }
      for (let x = u * 3; x < w; x += u * 9) { line(g, x, deck, x, deck - u * 4, '#05060F', u * 0.5); glow(g, x, deck - u * 4, u * 3.4, '255,200,120', 0.55); disc(g, x, deck - u * 4, u * 0.55, '#FFE3AE'); }
    },
    over(g, t) {
      for (const win of blinking) { if (Math.sin(t * win.v + win.p) > 0) { box(g, win.x, win.y, win.s, win.s * 1.3, '#FFD27A'); } }
      const deck = water - u * 4;
      const train = (((t * 0.07) % 1.6) - 0.3) * w;
      for (let i = 0; i < 4; i += 1) {
        box(g, train + i * u * 10.5, deck - u * 3.4, u * 10, u * 3.4, '#C9CEE8', u * 0.8);
        for (let k = 0; k < 4; k += 1) { box(g, train + i * u * 10.5 + u * (0.9 + k * 2.3), deck - u * 2.6, u * 1.5, u * 1.5, '#FFD27A'); }
      }
      for (let i = 0; i < 70 * density; i += 1) {   // reflections on the water
        const x = ((i * 0.6180339) % 1) * w;
        const y = water + u * 2 + ((i * 0.4142135) % 1) * (h - water - u * 3);
        const len = u * (2 + (i % 5)) * (1 + Math.sin(t * 1.5 + i) * 0.3);
        const x2 = x + Math.sin(t * 0.9 + i) * u * 1.5;
        line(g, x2 - len / 2, y, x2 + len / 2, y, i % 4 === 0 ? 'rgba(150,200,255,0.45)' : 'rgba(255,196,120,0.45)', u * 0.45);
      }
    },
  };
}

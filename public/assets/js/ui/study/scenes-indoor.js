// Café, fireplace and library. Same contract as the outdoor scenes; all art is drawn here.
import { TAU, linear, box, disc, oval, glow, poly, line, steam, flame, times } from './scene-draw.js';

function cup(g, x, base, s, color = '#EFE6D3') {
  oval(g, x, base, s * 0.85, s * 0.18, '#CBBFA6');
  poly(g, [[x - s / 2, base - s * 0.7], [x + s / 2, base - s * 0.7], [x + s * 0.36, base - s * 0.05], [x - s * 0.36, base - s * 0.05]], color);
  oval(g, x, base - s * 0.7, s / 2, s * 0.13, '#5A3420');
  g.strokeStyle = color; g.lineWidth = s * 0.1; g.beginPath(); g.arc(x + s * 0.5, base - s * 0.45, s * 0.17, -Math.PI / 2, Math.PI / 2); g.stroke();
}

function person(g, x, base, s, color) {
  disc(g, x, base - s * 1.55, s * 0.34, color);
  g.fillStyle = color;
  g.beginPath();
  g.moveTo(x - s * 0.72, base);
  g.quadraticCurveTo(x - s * 0.68, base - s * 1.2, x, base - s * 1.18);
  g.quadraticCurveTo(x + s * 0.68, base - s * 1.2, x + s * 0.72, base);
  g.fill();
}

export function cafe({ w, h, u, r, density }) {
  const table = h * 0.86;
  const win = { x: w * 0.2, y: h * 0.4, w: w * 0.6, h: h * 0.34 };
  const bokeh = times(26 * density, () => ({ x: win.x + r() * win.w, y: win.y + r() * win.h * 0.85, s: u * (1 + r() * 2.5), p: r() * TAU, c: r() < 0.6 ? '255,190,110' : '170,200,255' }));
  const lamps = [[w * 0.1, h * 0.3], [w * 0.9, h * 0.25]];
  const arch = (g) => { g.beginPath(); g.moveTo(win.x, win.y + win.h); g.lineTo(win.x, win.y + u * 12); g.quadraticCurveTo(w / 2, win.y - u * 9, win.x + win.w, win.y + u * 12); g.lineTo(win.x + win.w, win.y + win.h); g.closePath(); };
  return {
    back(g) {
      box(g, 0, 0, w, h, linear(g, 0, 0, 0, h, [[0, '#2B1A14'], [0.7, '#5A3624'], [1, '#2A170E']]));
      for (let x = 0; x < w; x += u * 11) { line(g, x, h * 0.7, x, h, 'rgba(0,0,0,0.25)', u * 0.5); }
      box(g, 0, h * 0.7, w, u * 1.2, '#7B5034');
      g.save(); arch(g); g.clip();
      box(g, win.x, win.y - u * 10, win.w, win.h + u * 10, linear(g, 0, win.y, 0, win.y + win.h, [[0, '#2A3466'], [0.65, '#8A5C86'], [1, '#E08E6A']]));
      for (let x = win.x; x < win.x + win.w; x += u * 10) {
        const top = win.y + win.h * (0.35 + r() * 0.35);
        box(g, x, top, u * 9, win.y + win.h - top, '#2E2748');
        for (let y = top + u * 2; y < win.y + win.h - u * 3; y += u * 3.5) { if (r() < 0.6) { box(g, x + u * (1.5 + r() * 5), y, u * 1.3, u * 1.7, '#FFCF80'); } }
      }
      g.restore();
    },
    move(g, t) {
      g.save(); arch(g); g.clip();
      for (const b of bokeh) { glow(g, b.x, b.y, b.s * 2, b.c, 0.3 + 0.2 * Math.sin(t * 0.9 + b.p)); }
      const x = win.x - u * 12 + ((t * 0.045) % 1.4) * (win.w + u * 24);   // someone passing outside, with an umbrella
      const bob = Math.abs(Math.sin(t * 4)) * u * 0.6;
      person(g, x, win.y + win.h + u * 2 - bob, u * 8, '#1B1530');
      g.fillStyle = '#B4453C'; g.beginPath(); g.arc(x, win.y + win.h - u * 15 - bob, u * 8, Math.PI, 0); g.fill();
      g.restore();
    },
    front(g) {
      g.strokeStyle = '#2A160C'; g.lineWidth = u * 1.8; arch(g); g.stroke();
      line(g, w / 2, win.y + u, w / 2, win.y + win.h, '#2A160C', u);
      line(g, win.x, win.y + win.h * 0.55, win.x + win.w, win.y + win.h * 0.55, '#2A160C', u);
      for (const y of [h * 0.5, h * 0.62]) {   // shelves with jars
        box(g, 0, y, w * 0.17, u * 1.2, '#8B5A38');
        for (let i = 0; i < 3; i += 1) { const x = u * 2 + i * w * 0.05; box(g, x, y - u * 5.5, u * 3.4, u * 5.5, ['#7FA79B', '#D9A860', '#B9705A'][(i + Math.round(y)) % 3], u); box(g, x + u * 0.5, y - u * 6.4, u * 2.4, u, '#3A2418'); }
      }
      box(g, w * 0.84, h * 0.48, w * 0.14, h * 0.17, '#1E2B24', u);   // chalk board
      for (let i = 0; i < 5; i += 1) { line(g, w * 0.855, h * 0.5 + i * h * 0.03, w * (0.9 + r() * 0.06), h * 0.5 + i * h * 0.03, 'rgba(240,240,225,0.7)', u * 0.4); }
      for (const [x, y] of lamps) {
        line(g, x, 0, x, y - u * 5, '#120A06', u * 0.5);
        poly(g, [[x - u * 2, y - u * 5], [x + u * 2, y - u * 5], [x + u * 6, y], [x - u * 6, y]], '#C2702F');
        oval(g, x, y, u * 6, u * 1.1, '#FFE2A8');
      }
      const mx = w * 0.06;   // espresso machine on the counter
      box(g, mx, h * 0.7 - u * 12, u * 15, u * 12, '#9FA6AD', u * 1.5);
      box(g, mx + u * 2, h * 0.7 - u * 9, u * 11, u * 6, '#3A3F45', u);
      disc(g, mx + u * 4, h * 0.7 - u * 10.4, u * 0.8, '#E9A53A'); disc(g, mx + u * 7, h * 0.7 - u * 10.4, u * 0.8, '#C9D0D6');
      cup(g, mx + u * 7.5, h * 0.7 - u * 3, u * 3.4);
      person(g, w * 0.16, table + u * 3, u * 11, '#1D100B');
      person(g, w * 0.86, table + u * 3, u * 10, '#24140D');
      oval(g, w / 2, table + u * 5, w * 0.62, u * 8, '#7A4A2C');
      box(g, 0, table + u * 6, w, h - table, '#3A2214');
      cup(g, w * 0.34, table + u * 3, u * 9);
      cup(g, w * 0.66, table + u * 4, u * 7.5, '#C9593B');
      box(g, w * 0.46, table, u * 13, u * 4, '#E9DEC4', u * 0.4);
      line(g, w * 0.46 + u * 6.5, table, w * 0.46 + u * 6.5, table + u * 4, '#B7A988', u * 0.4);
      for (let i = 1; i < 4; i += 1) { line(g, w * 0.46 + u, table + i * u, w * 0.46 + u * 5.5, table + i * u, '#8E8468', u * 0.25); }
    },
    over(g, t) {
      for (const [i, [x, y]] of lamps.entries()) { glow(g, x, y + u * 4, u * 24, '255,190,100', 0.24 + Math.sin(t * 1.4 + i * 2) * 0.03); }
      steam(g, w * 0.34, table - u * 4, u * 8, t);
      steam(g, w * 0.66, table - u * 2, u * 6.5, t + 1.3);
      steam(g, w * 0.06 + u * 12, h * 0.7 - u * 12, u * 5, t + 2.1);
    },
  };
}

export function fireplace({ w, h, u, r, density }) {
  const floor = h * 0.82;
  const fw = Math.min(w * 0.7, u * 62);
  const fx = w / 2 - fw / 2;
  const mantel = floor - Math.min(h * 0.34, u * 52);
  const mouth = { x: fx + fw * 0.14, y: mantel + u * 9, w: fw * 0.72, h: floor - mantel - u * 9 };
  const tongues = times(11, (i) => ({ x: mouth.x + mouth.w * (0.2 + 0.6 * (i / 10)), s: u * (3 + r() * 3.5) * (1 - Math.abs(i - 5) * 0.07), p: r() * TAU }));
  const sparks = times(34 * density, () => ({ x: r(), p: r(), v: 0.2 + r() * 0.35, s: u * (0.25 + r() * 0.35) }));
  const candles = [fx + fw * 0.1, fx + fw * 0.17, fx + fw * 0.9];
  const cat = { x: Math.min(w * 0.8, fx + fw), y: floor + (h - floor) * 0.62, s: u * 7 };
  const arch = (g) => { g.beginPath(); g.moveTo(mouth.x, floor); g.lineTo(mouth.x, mouth.y + mouth.h * 0.28); g.quadraticCurveTo(w / 2, mouth.y - mouth.h * 0.14, mouth.x + mouth.w, mouth.y + mouth.h * 0.28); g.lineTo(mouth.x + mouth.w, floor); g.closePath(); };
  return {
    back(g) {
      box(g, 0, 0, w, h, '#2A1512');
      for (let row = 0, y = 0; y < floor; row += 1, y += u * 5) {
        for (let x = -(row % 2) * u * 6; x < w; x += u * 12) { box(g, x + u * 0.3, y + u * 0.3, u * 11.4, u * 4.4, ['#4A231C', '#55291F', '#421F1A', '#5E2E22'][Math.floor(r() * 4)], u * 0.5); }
      }
      box(g, 0, floor, w, h - floor, linear(g, 0, floor, 0, h, [[0, '#5A3722'], [1, '#26160D']]));
      for (let x = -w; x < w * 2; x += u * 13) { line(g, w / 2 + (x - w / 2) * 0.55, floor, x, h, 'rgba(0,0,0,0.35)', u * 0.4); }
      box(g, fx, mantel, fw, floor - mantel, '#8D8173', u);
      for (let y = mantel + u * 5; y < floor - u * 2; y += u * 7) { for (const x of [fx + u, fx + fw - fw * 0.13]) { box(g, x, y, fw * 0.11, u * 6, '#9C9082', u); } }
      g.fillStyle = '#120806'; arch(g); g.fill();
      if (h > w * 1.7) {   // a painting of the sea at dusk fills the tall wall above the mantel
        const p = { x: w / 2 - u * 18, y: mantel - u * 36, w: u * 36, h: u * 20 };
        box(g, p.x - u * 2, p.y - u * 2, p.w + u * 4, p.h + u * 4, '#B08D45', u);
        box(g, p.x - u * 0.8, p.y - u * 0.8, p.w + u * 1.6, p.h + u * 1.6, '#3A2418');
        box(g, p.x, p.y, p.w, p.h, linear(g, 0, p.y, 0, p.y + p.h, [[0, '#2C3A66'], [0.6, '#C4735A'], [1, '#E8B06A']]));
        disc(g, p.x + p.w * 0.66, p.y + p.h * 0.62, u * 4, '#FFE3A0');
        box(g, p.x, p.y + p.h * 0.66, p.w, p.h * 0.34, '#2B4562');
        for (let i = 0; i < 14; i += 1) { const y = p.y + p.h * (0.7 + r() * 0.27); const x = p.x + r() * (p.w - u * 8); line(g, x, y, x + u * (2 + r() * 5), y, 'rgba(255,214,150,0.55)', u * 0.35); }
        poly(g, [[p.x + p.w * 0.22, p.y + p.h * 0.42], [p.x + p.w * 0.22, p.y + p.h * 0.7], [p.x + p.w * 0.36, p.y + p.h * 0.7]], '#F1E7D2');
        poly(g, [[p.x + p.w * 0.16, p.y + p.h * 0.72], [p.x + p.w * 0.4, p.y + p.h * 0.72], [p.x + p.w * 0.35, p.y + p.h * 0.8], [p.x + p.w * 0.2, p.y + p.h * 0.8]], '#241712');
      }
    },
    move(g, t) {
      g.save(); arch(g); g.clip();
      glow(g, w / 2, floor - u * 4, mouth.w * 0.75, '255,120,40', 0.8 + Math.sin(t * 9) * 0.06);
      g.globalCompositeOperation = 'lighter';
      for (const f of tongues) { flame(g, f.x + Math.sin(t * 3 + f.p) * u * 0.8, floor - u * 4, f.s * (1 + Math.sin(t * 6 + f.p) * 0.16), t, f.p); }
      for (const s of sparks) {
        const p = (s.p + t * s.v) % 1;
        disc(g, mouth.x + mouth.w * (0.2 + 0.6 * s.x) + Math.sin(t * 2 + s.x * 9) * u * 2.5, floor - u * 7 - p * mouth.h * 0.85, s.s * (1 - p * 0.5), `rgba(255,${Math.round(210 - p * 110)},80,${1 - p})`);
      }
      g.restore();
    },
    front(g) {
      for (const [dx, tilt] of [[-0.14, 0.18], [0.14, -0.18], [0, 0.02]]) {   // logs
        g.save(); g.translate(w / 2 + mouth.w * dx, floor - u * (dx === 0 ? 2.2 : 4)); g.rotate(tilt);
        box(g, -mouth.w * 0.26, -u * 2.2, mouth.w * 0.52, u * 4.4, '#3A2013', u * 2);
        oval(g, mouth.w * 0.26 - u, 0, u * 1.6, u * 2.1, '#B9793F'); oval(g, mouth.w * 0.26 - u, 0, u * 0.7, u, '#7A4A25');
        line(g, -mouth.w * 0.2, -u * 0.6, mouth.w * 0.14, -u * 0.4, '#FF8A33', u * 0.3);
        g.restore();
      }
      box(g, fx - u * 3, mantel - u * 3, fw + u * 6, u * 4, '#6A432A', u * 0.8);
      box(g, fx - u * 3, mantel - u * 3, fw + u * 6, u * 1, '#8E6140', u * 0.5);
      for (const x of candles) { box(g, x - u, mantel - u * 9, u * 2, u * 6, '#F2E7CF', u * 0.4); }
      [['#2F5D62', 8], ['#A4452F', 9.5], ['#D9A441', 7], ['#4D4A7C', 9], ['#3F7A55', 8]].forEach(([c, tall], i) => box(g, fx + fw * 0.6 + i * u * 2.5, mantel - u * 3 - u * tall, u * 2.2, u * tall, c, u * 0.3));
      disc(g, w / 2, mantel - u * 8.5, u * 5.5, '#6A432A'); disc(g, w / 2, mantel - u * 8.5, u * 4.2, '#EFE4CA');
      line(g, w / 2, mantel - u * 8.5, w / 2, mantel - u * 11.5, '#2A1A10', u * 0.5); line(g, w / 2, mantel - u * 8.5, w / 2 + u * 2.2, mantel - u * 8, '#2A1A10', u * 0.5);
      const rug = floor + (h - floor) * 0.62;
      oval(g, w / 2, rug, Math.min(w * 0.46, u * 46), (h - floor) * 0.34, '#8C2F33');
      oval(g, w / 2, rug, Math.min(w * 0.36, u * 36), (h - floor) * 0.24, '#C58A45');
      oval(g, w / 2, rug, Math.min(w * 0.3, u * 30), (h - floor) * 0.18, '#7A2A30');
      const ax = Math.max(u * 2, fx - u * 20);   // armchair
      box(g, ax, floor - u * 20, u * 17, u * 28, '#1F3A34', u * 5);
      box(g, ax - u * 2, floor - u * 4, u * 6, u * 14, '#2A4C44', u * 2.5);
      box(g, ax + u * 13, floor - u * 4, u * 6, u * 14, '#2A4C44', u * 2.5);
      box(g, ax + u * 2, floor + u * 1, u * 13, u * 6, '#356055', u * 2);
    },
    over(g, t) {
      candles.forEach((x, i) => flame(g, x, mantel - u * 9.3, u * 1.2, t, i * 2));
      const breath = 1 + Math.sin(t * 1.5) * 0.045;   // the cat sleeps by the fire
      const c = '#1B1210';
      oval(g, cat.x, cat.y - cat.s * 0.42 * breath, cat.s * 1.15, cat.s * 0.58 * breath, c);
      disc(g, cat.x - cat.s * 0.85, cat.y - cat.s * 0.52, cat.s * 0.42, c);
      for (const dx of [-1.14, -0.68]) { poly(g, [[cat.x + cat.s * dx - cat.s * 0.16, cat.y - cat.s * 0.8], [cat.x + cat.s * dx, cat.y - cat.s * 1.14], [cat.x + cat.s * dx + cat.s * 0.16, cat.y - cat.s * 0.8]], c); }
      g.strokeStyle = c; g.lineWidth = cat.s * 0.24; g.lineCap = 'round'; g.beginPath(); g.moveTo(cat.x + cat.s, cat.y - cat.s * 0.2); g.quadraticCurveTo(cat.x + cat.s * 0.4, cat.y + cat.s * 0.22, cat.x - cat.s * 0.4 + Math.sin(t * 0.8) * cat.s * 0.14, cat.y); g.stroke();
      for (let i = 0; i < 2; i += 1) { g.strokeStyle = 'rgba(255,160,90,0.75)'; g.lineWidth = cat.s * 0.05; g.beginPath(); g.arc(cat.x - cat.s * (1 - i * 0.3), cat.y - cat.s * 0.52, cat.s * 0.09, 0.15, Math.PI - 0.15); g.stroke(); }
      glow(g, w / 2, floor - u * 6, Math.max(w, h) * 0.55, '255,140,60', 0.16 + Math.sin(t * 7) * 0.02 + Math.sin(t * 13) * 0.015);
    },
  };
}

export function library({ w, h, u, r, density }) {
  const desk = h * 0.84;
  const win = { x: w * 0.34, y: h * 0.06, w: w * 0.32, h: h * 0.5 };
  const motes = times(60 * density, () => ({ x: r(), y: r(), v: 0.012 + r() * 0.025, p: r() * TAU, s: u * (0.15 + r() * 0.3) }));
  const lamp = { x: w * 0.22, y: desk - u * 15 };
  const candle = { x: w * 0.76, y: desk - u * 9 };
  const arch = (g) => { g.beginPath(); g.moveTo(win.x, win.y + win.h); g.lineTo(win.x, win.y + win.w * 0.4); g.arc(w / 2, win.y + win.w * 0.4 + 0.01, win.w / 2, Math.PI, 0); g.lineTo(win.x + win.w, win.y + win.h); g.closePath(); };
  return {
    back(g) {
      box(g, 0, 0, w, h, '#241309');
      const row = u * 15;
      for (let y = row; y < desk + row; y += row) {
        let x = u;
        while (x < w - u) {
          const bw = u * (1.7 + r() * 2.3);
          const tall = row * (0.55 + r() * 0.33);
          const color = ['#7C2E28', '#244C55', '#8A6A2A', '#3C4F32', '#4A315E', '#9A4A2A', '#2C3A60', '#B7A27A'][Math.floor(r() * 8)];
          if (r() < 0.06) { g.save(); g.translate(x + bw * 2, y); g.rotate(-0.35); box(g, -bw, -tall, bw, tall, color); g.restore(); x += bw * 3; continue; }
          box(g, x, y - tall, bw, tall, color, u * 0.2);
          box(g, x, y - tall + u * 1.6, bw, u * 0.5, 'rgba(255,220,140,0.55)');
          box(g, x, y - u * 2.2, bw, u * 0.5, 'rgba(255,220,140,0.35)');
          x += bw + u * 0.25;
        }
        box(g, 0, y, w, u * 1.6, '#6B4227');
        box(g, 0, y + u * 1.6, w, u * 1.2, 'rgba(0,0,0,0.45)');
      }
      box(g, 0, 0, w, h, linear(g, 0, 0, 0, h, [[0, 'rgba(10,5,2,0.55)'], [0.6, 'rgba(10,5,2,0.25)'], [1, 'rgba(10,5,2,0.55)']]));
      box(g, win.x - u * 2.5, win.y - u * 2.5, win.w + u * 5, win.h + u * 5, '#4A2C19', u * 3);
      g.save(); arch(g); g.clip();
      box(g, win.x, win.y, win.w, win.h, linear(g, 0, win.y, 0, win.y + win.h, [[0, '#0C1740'], [1, '#34508A']]));
      for (let i = 0; i < 40; i += 1) { disc(g, win.x + r() * win.w, win.y + r() * win.h * 0.7, u * (0.15 + r() * 0.25), 'rgba(255,255,255,0.85)'); }
      glow(g, win.x + win.w * 0.66, win.y + win.h * 0.24, u * 16, '210,225,255', 0.55);
      disc(g, win.x + win.w * 0.66, win.y + win.h * 0.24, u * 4, '#F2F5FF');
      g.restore();
      g.strokeStyle = '#8B5C37'; g.lineWidth = u * 1.4; arch(g); g.stroke();
      line(g, w / 2, win.y, w / 2, win.y + win.h, '#8B5C37', u * 0.8);
      for (const f of [0.45, 0.72]) { line(g, win.x, win.y + win.h * f, win.x + win.w, win.y + win.h * f, '#8B5C37', u * 0.8); }
      const lx = w * 0.82;   // ladder
      line(g, lx, desk, lx + u * 7, h * 0.18, '#A0744A', u * 1.1); line(g, lx + u * 8, desk, lx + u * 15, h * 0.18, '#A0744A', u * 1.1);
      for (let i = 1; i < 12; i += 1) { const f = i / 12; line(g, lx + u * 7 * f, desk - (desk - h * 0.18) * f, lx + u * 8 + u * 7 * f, desk - (desk - h * 0.18) * f, '#A0744A', u * 0.8); }
    },
    move(g, t) {
      poly(g, [[w / 2 + win.w * 0.1, win.y + u * 6], [win.x + win.w, win.y + win.h * 0.4], [w * 0.5, desk], [w * 0.12, desk]], `rgba(170,200,255,${0.09 + Math.sin(t * 0.4) * 0.02})`);
      for (const m of motes) {
        const p = (m.y + t * m.v) % 1;
        const x = w * 0.18 + m.x * w * 0.5 + (1 - p) * w * 0.12 + Math.sin(t * 0.5 + m.p) * u * 2;
        disc(g, x, desk - p * (desk - win.y), m.s, `rgba(255,236,200,${0.55 * Math.sin(p * Math.PI)})`);
      }
    },
    front(g) {
      box(g, 0, desk, w, h - desk, linear(g, 0, desk, 0, h, [[0, '#6E4226'], [1, '#2B170C']]));
      box(g, 0, desk, w, u * 1, '#9A6A42');
      oval(g, lamp.x, desk, u * 5, u * 1.2, '#B08D45');   // banker lamp
      line(g, lamp.x, desk, lamp.x, lamp.y + u * 3, '#C6A255', u * 1.2);
      g.fillStyle = '#1F6B4C'; g.beginPath(); g.moveTo(lamp.x - u * 9, lamp.y + u * 3); g.quadraticCurveTo(lamp.x, lamp.y - u * 7, lamp.x + u * 9, lamp.y + u * 3); g.fill();
      box(g, lamp.x - u * 9, lamp.y + u * 2.4, u * 18, u * 1.2, '#FFE6A6', u * 0.6);
      const bx = w * 0.5; const by = desk + u * 5;   // open book
      poly(g, [[bx - u * 18, by - u], [bx, by - u * 4], [bx + u * 18, by - u], [bx + u * 17, by + u * 4], [bx, by + u * 2], [bx - u * 17, by + u * 4]], '#EFE3C4');
      line(g, bx, by - u * 4, bx, by + u * 2, '#A8976F', u * 0.5);
      for (let i = 0; i < 4; i += 1) { line(g, bx - u * 15, by - u * 0.6 + i * u, bx - u * 3, by - u * 2.4 + i * u, '#9C8C68', u * 0.25); line(g, bx + u * 3, by - u * 2.4 + i * u, bx + u * 15, by - u * 0.6 + i * u, '#9C8C68', u * 0.25); }
      const gx = w * 0.91;   // globe
      disc(g, gx, desk - u * 8, u * 6.5, '#2E6E86');
      oval(g, gx - u * 2, desk - u * 10, u * 2.6, u * 2, '#6FA36B', 0.5); oval(g, gx + u * 2.4, desk - u * 6, u * 1.8, u * 2.8, '#6FA36B', -0.3);
      g.strokeStyle = '#C6A255'; g.lineWidth = u * 0.8; g.beginPath(); g.arc(gx, desk - u * 8, u * 7.6, -1.9, 1.9); g.stroke();
      line(g, gx, desk - u * 0.6, gx, desk, '#C6A255', u); oval(g, gx, desk, u * 4, u, '#B08D45');
      box(g, candle.x - u * 1.2, candle.y, u * 2.4, desk - candle.y, '#F2E7CF', u * 0.4);
      oval(g, candle.x, desk, u * 3.4, u * 0.9, '#B08D45');
    },
    over(g, t) {
      glow(g, lamp.x, lamp.y + u * 6, u * 26, '255,214,140', 0.36 + Math.sin(t * 1.1) * 0.025);
      flame(g, candle.x, candle.y - u * 0.4, u * 1.5, t);
    },
  };
}

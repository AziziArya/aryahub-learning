// Small drawing helpers shared by the scenes.
export const TAU = Math.PI * 2;

export function linear(g, x0, y0, x1, y1, stops) {
  const fill = g.createLinearGradient(x0, y0, x1, y1);
  stops.forEach(([at, color]) => fill.addColorStop(at, color));
  return fill;
}

export function box(g, x, y, w, h, color, radius = 0) {
  g.fillStyle = color;
  g.beginPath();
  if (radius && g.roundRect) { g.roundRect(x, y, w, h, radius); } else { g.rect(x, y, w, h); }
  g.fill();
}

export function disc(g, x, y, r, color) {
  g.fillStyle = color;
  g.beginPath();
  g.arc(x, y, Math.max(0, r), 0, TAU);
  g.fill();
}

export function oval(g, x, y, rx, ry, color, tilt = 0) {
  g.fillStyle = color;
  g.beginPath();
  g.ellipse(x, y, Math.max(0, rx), Math.max(0, ry), tilt, 0, TAU);
  g.fill();
}

/** A soft round light. `rgb` is "r,g,b". */
export function glow(g, x, y, r, rgb, alpha) {
  const fill = g.createRadialGradient(x, y, 0, x, y, Math.max(1, r));
  fill.addColorStop(0, `rgba(${rgb},${alpha})`);
  fill.addColorStop(1, `rgba(${rgb},0)`);
  g.fillStyle = fill;
  g.fillRect(x - r, y - r, r * 2, r * 2);
}

export function poly(g, points, color) {
  g.fillStyle = color;
  g.beginPath();
  points.forEach(([x, y], i) => (i ? g.lineTo(x, y) : g.moveTo(x, y)));
  g.closePath();
  g.fill();
}

export function line(g, x0, y0, x1, y1, color, width = 1) {
  g.strokeStyle = color;
  g.lineWidth = width;
  g.lineCap = 'round';
  g.beginPath();
  g.moveTo(x0, y0);
  g.lineTo(x1, y1);
  g.stroke();
}

/** Rising steam: a few soft wisps. */
export function steam(g, x, y, size, t) {
  for (let i = 0; i < 3; i += 1) {
    const phase = (t * 0.25 + i / 3) % 1;
    const sway = Math.sin(t * 1.3 + i * 2) * size * 0.25;
    g.strokeStyle = `rgba(255,255,255,${0.38 * Math.sin(phase * Math.PI)})`;
    g.lineWidth = size * 0.14;
    g.lineCap = 'round';
    g.beginPath();
    const base = y - phase * size * 1.6;
    g.moveTo(x + (i - 1) * size * 0.2, base);
    g.bezierCurveTo(x + sway, base - size * 0.35, x - sway, base - size * 0.65, x + sway * 0.6, base - size);
    g.stroke();
  }
}

/** A small flame with its light. */
export function flame(g, x, y, size, t, seed = 0) {
  const f = 1 + Math.sin(t * 11 + seed) * 0.08 + Math.sin(t * 23 + seed * 3) * 0.06;
  glow(g, x, y - size, size * 5 * f, '255,176,80', 0.28);
  const shape = (s, color) => {
    g.fillStyle = color;
    g.beginPath();
    g.moveTo(x - s * 0.45, y);
    g.quadraticCurveTo(x - s * 0.5, y - s * 0.9, x + Math.sin(t * 7 + seed) * s * 0.18, y - s * 2 * f);
    g.quadraticCurveTo(x + s * 0.5, y - s * 0.9, x + s * 0.45, y);
    g.quadraticCurveTo(x, y + s * 0.35, x - s * 0.45, y);
    g.fill();
  };
  shape(size, '#FF9D3A');
  shape(size * 0.55, '#FFE7A0');
}

export const times = (n, make) => Array.from({ length: Math.max(0, Math.round(n)) }, (_, i) => make(i));

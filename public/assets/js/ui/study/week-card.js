// "Your week" as a picture the student can keep: drawn in the browser, never uploaded. No name and no private text on it.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDate } from '../../core/format.js';

const T = fa.study;
const day = (d, options) => formatDate(`${d}T12:00:00Z`, options);

export function drawWeekCard(canvas, { week, streak, level, bestHour }) {
  canvas.width = 1080;
  canvas.height = 1350;
  const g = canvas.getContext('2d');
  const text = (value, x, y, size, color, align = 'center', weight = 400) => {
    g.font = `${weight} ${size}px Vazirmatn, Tahoma, sans-serif`;
    g.fillStyle = color;
    g.textAlign = align;
    g.direction = 'rtl';
    g.fillText(value, x, y);
  };
  g.fillStyle = '#14171f';
  g.fillRect(0, 0, 1080, 1350);
  g.fillStyle = '#e0a030';
  g.fillRect(0, 0, 1080, 16);
  text(T.weekCardTitle, 540, 150, 76, '#f4efe4', 'center', 800);
  text(`${day(week.days[0].date, { day: 'numeric', month: 'long' })} ${T.until} ${day(week.days[6].date, { day: 'numeric', month: 'long' })}`, 540, 220, 36, '#a9adb8');
  text(faNumber(week.minutes), 540, 420, 180, '#e0a030', 'center', 800);
  text(T.studiedMinutes, 540, 490, 40, '#f4efe4');

  const top = Math.max(60, ...week.days.map((d) => d.minutes));
  week.days.forEach((d, i) => {
    const x = 540 + (3 - i) * 137;   // centred, Saturday on the right
    const height = Math.max(d.minutes ? 12 : 4, (d.minutes / top) * 300);
    g.fillStyle = d.minutes ? '#e0a030' : '#333845';
    g.fillRect(x - 40, 900 - height, 80, height);
    text(day(d.date, { weekday: 'narrow' }), x, 955, 34, '#a9adb8');
  });

  const facts = [`${T.streak}: ${faNumber(streak.days)} ${T.days}`, `${T.level} ${faNumber(level.level)}`];
  if (bestHour !== null) { facts.push(`${T.bestHour}: ${T.hour} ${faNumber(bestHour)}`); }
  facts.forEach((line, i) => text(line, 540, 1060 + i * 70, 42, '#f4efe4'));
  g.direction = 'ltr';
  g.font = '600 32px Vazirmatn, sans-serif';
  g.fillStyle = '#a9adb8';
  g.textAlign = 'center';
  g.fillText('AryaHub Learning', 540, 1300);
}

export async function saveWeekCard(data) {
  try {
    await Promise.all([document.fonts.load('400 40px Vazirmatn'), document.fonts.load('800 80px Vazirmatn')]);
    const canvas = h('canvas', {});
    drawWeekCard(canvas, data);
    const blob = await new Promise((done) => canvas.toBlob(done, 'image/png'));
    if (!blob) { return false; }
    const url = URL.createObjectURL(blob);
    const link = h('a', { href: url, download: 'aryahub-week.png' });
    document.body.append(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 10000);
    return true;
  } catch { return false; }
}

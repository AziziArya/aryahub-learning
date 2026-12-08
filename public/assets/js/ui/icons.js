// Small line icons drawn with the DOM (the CSP allows no data: images). Decorative: every icon sits next to a text label.
const PATHS = {
  home: 'M4 11l8-7 8 7M6 10v10h12V10',
  study: 'M12 8v5l3 2M12 4a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM9 2h6',
  learning: 'M4 5h6a2 2 0 0 1 2 2v13a2 2 0 0 0-2-2H4zM20 5h-6a2 2 0 0 0-2 2v13a2 2 0 0 1 2-2h6z',
  quiz: 'M9 9a3 3 0 1 1 4 3c-1 .5-1 1-1 2M12 18h.01M5 3h14v18H5z',
  workspace: 'M4 5h16v14H4zM8 10l2 2 4-4M8 16h8',
  community: 'M9 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM3 20c0-3 3-5 6-5s6 2 6 5M16 5a3 3 0 0 1 0 6M18 15c2 .6 3 2.500 3 5',
  progress: 'M4 20V11M10 20V5M16 20v-7M22 20H2',
  tasks: 'M5 4h14v16H5zM8 9h8M8 13h8M8 17h5',
  admin: 'M12 3l8 3v6c0 5-4 8-8 9-4-1-8-4-8-9V6z',
  more: 'M5 12h.01M12 12h.01M19 12h.01',
};

export function icon(name) {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  for (const [key, value] of Object.entries({ viewBox: '0 0 24 24', class: 'icon', 'aria-hidden': 'true', focusable: 'false' })) { svg.setAttribute(key, value); }
  const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
  path.setAttribute('d', PATHS[name] ?? PATHS.more);
  svg.append(path);
  return svg;
}

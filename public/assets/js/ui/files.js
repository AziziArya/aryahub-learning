// Attachments: the admin's drop zone with queue and progress, and the download list students see.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { faNumber } from '../core/format.js';
import { download } from '../core/api.js';
import { messageFor } from '../core/errors.js';
import { adminApi } from '../api/admin.js';
import { confirmDialog } from './feedback.js';

export function sizeText(bytes) {
  if (bytes < 1024) { return `${faNumber(bytes)} ${fa.files.size.b}`; }
  if (bytes < 1048576) { return `${faNumber(Math.round(bytes / 1024))} ${fa.files.size.kb}`; }
  return `${faNumber(bytes / 1048576, { maximumFractionDigits: 1 })} ${fa.files.size.mb}`;
}

async function save(file) {
  const { blob } = await download(`/api/files/${encodeURIComponent(file.id)}`);
  const url = URL.createObjectURL(blob);
  const a = h('a', { href: url, download: file.name });
  document.body.append(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 60000);
}

const downloadButton = (file, status) => h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
  try { await save(file); status.textContent = ''; } catch (error) { status.textContent = messageFor(error); }
} }, fa.files.download);

const fileName = (file) => h('span', { class: 'file-row__name' }, h('bdi', {}, file.name), h('span', { class: 'meta' }, ` ${sizeText(file.size)}`));

/** The list on a resource or assignment page; null when there is nothing. */
export function fileList(files) {
  if (!files?.length) { return null; }
  const status = h('p', { class: 'field__error', role: 'alert' });
  return h('section', { class: 'section' }, h('h2', {}, fa.files.heading),
    h('ul', { class: 'file-list' }, files.map((f) => h('li', { class: 'file-row' }, fileName(f), downloadButton(f, status)))), status);
}

export function limitsText(limits) {
  const php = (v) => (v === null ? fa.files.unlimited : sizeText(v));
  return [
    h('p', { class: 'meta' }, `${fa.files.maxFile}: ${sizeText(limits.maxFile)} · ${fa.files.php}: `, h('bdi', { dir: 'ltr' }, fa.files.phpUpload), ` ${php(limits.phpUploadMax)}، `,
      h('bdi', { dir: 'ltr' }, fa.files.phpPost), ` ${php(limits.phpPostMax)}`),
    h('p', { class: 'meta' }, `${fa.files.used}: ${sizeText(limits.used)} ${fa.files.of} ${sizeText(limits.quota)}`),
    h('progress', { class: 'meter', max: String(limits.quota || 1), value: String(limits.used), 'aria-label': fa.files.used }),
    h('p', { class: 'meta' }, `${fa.files.allowed}: `, h('bdi', { dir: 'ltr' }, limits.extensions.join(', '))),
  ];
}

/**
 * Files of one item. While the item is not saved yet (ownerId null) chosen files wait; flush(id) sends them.
 * Pasting works anywhere inside `pasteTarget` (the whole form).
 */
export function uploader({ ownerType, ownerId = null, pasteTarget }) {
  let owner = ownerId;
  let limits = null;
  const queue = [];
  const stored = h('ul', { class: 'file-list' });
  const pending = h('ul', { class: 'file-list', 'aria-live': 'polite' });
  const info = h('div', {});
  const status = h('p', { class: 'field__error', role: 'alert' });
  const input = h('input', { type: 'file', multiple: true, class: 'field__input', 'aria-label': fa.files.choose });
  const zone = h('div', { class: 'dropzone' }, h('p', {}, fa.files.drop), input);
  const el = h('fieldset', { class: 'files-panel' }, h('legend', {}, fa.files.heading), zone, pending, stored, status, info, h('p', { class: 'meta' }, fa.files.record));

  const refresh = async () => {
    const data = await adminApi.files(owner ? { ownerType, ownerId: owner } : {});
    limits = data.limits;
    info.replaceChildren(...limitsText(limits));
    if (!limits.available) { el.replaceChildren(h('legend', {}, fa.files.heading), h('p', { class: 'alert alert--warn' }, fa.files.pending)); return; }
    input.setAttribute('accept', limits.extensions.map((x) => `.${x}`).join(','));
    stored.replaceChildren(...data.files.map((f) => h('li', { class: 'file-row' }, fileName(f), downloadButton(f, status),
      h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
        if (!await confirmDialog({ title: fa.files.removeTitle, text: `${fa.files.removeText} (${f.name})`, confirm: fa.files.remove, danger: true })) { return; }
        try { await adminApi.deleteFile(f.id); await refresh(); } catch (error) { status.textContent = messageFor(error); }
      } }, fa.files.remove))));
  };

  const send = async (item) => {
    item.state.textContent = fa.files.sending;
    item.retry.hidden = true;
    item.bar.hidden = false;
    try {
      await adminApi.uploadFile(ownerType, owner, item.file, (done) => { item.bar.value = done; });
      item.row.remove();
      queue.splice(queue.indexOf(item), 1);
    } catch (error) {
      item.state.textContent = messageFor(error);
      item.bar.hidden = true;
      item.retry.hidden = false;
    }
  };

  const flush = async (id = owner) => {
    owner = id;
    if (!owner) { return true; }
    for (const item of [...queue]) { if (!item.blocked) { await send(item); } }
    await refresh();
    return queue.every((i) => i.blocked);   // refused files stay listed but do not hold the form open
  };

  const add = (files) => {
    for (const file of files) {
      const extension = file.name.split('.').pop().toLowerCase();
      const problem = limits && file.size > limits.maxFile ? fa.files.tooBig : (limits && !limits.extensions.includes(extension) ? fa.files.badType : null);
      const item = { file, blocked: Boolean(problem), state: h('span', { class: problem ? 'field__error' : 'meta' }, problem ?? fa.files.waiting), bar: h('progress', { class: 'meter', max: '1', value: '0', hidden: true }) };
      item.retry = h('button', { type: 'button', class: 'btn btn--quiet', hidden: true, onClick: () => send(item).then(refresh) }, fa.files.retry);
      item.row = h('li', { class: 'file-row' }, fileName({ name: file.name, size: file.size }), item.state, item.bar, item.retry,
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => { item.row.remove(); queue.splice(queue.indexOf(item), 1); } }, fa.files.remove));
      queue.push(item);
      pending.append(item.row);
    }
    if (owner) { flush(); }
  };

  input.addEventListener('change', () => { add([...input.files]); input.value = ''; });
  zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('dropzone--over'); });
  zone.addEventListener('dragleave', () => zone.classList.remove('dropzone--over'));
  zone.addEventListener('drop', (e) => { e.preventDefault(); zone.classList.remove('dropzone--over'); add([...e.dataTransfer.files]); });
  (pasteTarget ?? el).addEventListener('paste', (e) => {
    const images = [...(e.clipboardData?.files ?? [])].filter((f) => f.type.startsWith('image/'));
    if (images.length === 0) { return; }   // pasted text goes into the field as usual
    e.preventDefault();
    add(images);
  });

  refresh().catch((error) => { status.textContent = messageFor(error); });
  return { el, flush, count: () => queue.filter((i) => !i.blocked).length, first: () => queue.find((i) => !i.blocked)?.file ?? null, refresh };
}

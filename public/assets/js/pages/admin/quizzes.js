import { h } from '../../core/dom.js'; import { fa } from '../../core/fa.js'; import { faNumber } from '../../core/format.js'; import { messageFor } from '../../core/errors.js'; import { purgeDialog } from '../../ui/purge-dialog.js'; import { adminApi } from '../../api/admin.js'; import { page,table,badge,actionButton,apiError } from './common.js'; export const title='مدیریت آزمون‌ها'; const download=async(x)=>{const j=await adminApi.quizJson(x.id);const url=URL.createObjectURL(new Blob([JSON.stringify(j.quiz,null,2)],{type:'application/json'}));const link=h('a',{href:url,download:`quiz-${x.id}.json`});document.body.append(link);link.click();link.remove();URL.revokeObjectURL(url)}; export async function render({ go }) {
  try {
    const d = await adminApi.quizzes();
    const chosen = new Set();
    const message = h('p', { class: 'field__error', role: 'alert' });
    const count = h('span', { role: 'status' });
    const sync = () => { count.textContent = `${fa.bulk.selected}: ${faNumber(chosen.size)}`; };
    const purge = async (ids) => {
      message.textContent = '';
      if (ids.length === 0) { message.textContent = fa.purge.none; return; }
      try { await purgeDialog({ entity: 'quizzes', ids, onDone: () => location.reload() }); } catch (error) { message.textContent = messageFor(error); }
    };
    const rows = d.quizzes ?? [];
    const boxes = rows.map((x) => {
      const box = h('input', { type: 'checkbox', 'aria-label': `${fa.bulk.pick}: ${x.title}`, onChange: () => { if (box.checked) { chosen.add(x.id); } else { chosen.delete(x.id); } sync(); } });
      return box;
    });
    const all = h('input', { type: 'checkbox', onChange: () => { boxes.forEach((box) => { box.checked = all.checked; box.dispatchEvent(new Event('change')); }); } });
    sync();
    return page(title,'مدیریت آزمون‌های رسمی و جامعه.',go,'/admin/quizzes',h('p',{},h('a',{class:'btn',href:'#/quiz-ai'},'ساخت یا وارد کردن کوییز (JSON)')),
      h('div', { class: 'button-row' }, h('label', { class: 'check-row' }, all, fa.bulk.all), count, h('button', { type: 'button', class: 'btn btn--quiet btn--delete', onClick: () => purge([...chosen]) }, fa.purge.button)), message,
      table(['عنوان','نوع','وضعیت','عملیات'],rows.map((x, i)=>[h('label', { class: 'check-row' }, boxes[i], h('bdi', {}, x.title||'—')),badge(x.type==='community'?'جامعه':'رسمی'),badge(x.status||'—'),h('div',{class:'button-row'},actionButton('خروجی JSON',()=>download(x)),x.status==='draft'?actionButton('انتشار',async()=>{await adminApi.publishQuiz(x.id);location.reload()}):null,x.status!=='archived'?actionButton('بایگانی',async()=>{await adminApi.archiveQuiz(x.id);location.reload()}):null,h('button', { type: 'button', class: 'btn btn--quiet btn--delete', onClick: () => purge([x.id]) }, fa.purge.button))])));
  } catch (e) { return page(title,'مدیریت آزمون‌ها.',go,'/admin/quizzes',apiError(e)); }
}

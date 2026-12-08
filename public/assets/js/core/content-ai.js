// The prompt the admin gives to a chatbot. Pure: all wording is passed in (core/fa.js), so it is testable without a browser.
export const EXAMPLE = {
  schema: 'aryahub.content.v1',
  subjects: [{ name: 'ریاضی' }],
  topics: [{ subject: 'ریاضی', name: 'کسرها' }],
  assignments: [{ title: 'تمرین صفحهٔ ۲۰', subject: 'ریاضی', topic: 'کسرها', dueDate: '1405/09/25', dueTime: '23:59', description: '...' }],
  exams: [{ title: 'امتحان نوبت اول', subject: 'ریاضی', date: '1405/10/10', time: '08:00', duration: 60 }],
  resources: [{ title: 'فیلم کسرها', subject: 'ریاضی', type: 'link', url: 'https://example.com/video' }],
};

const fill = (text, values) => text.replace(/\{(\w+)\}/g, (all, key) => (key in values ? String(values[key]) : all));

/** @param {{today: string, subjects: string[]}} spec @param texts fa.contentAi.prompt */
export function buildContentPrompt(spec, texts) {
  return [texts.intro, fill(texts.today, spec), spec.subjects.length ? fill(texts.subjects, { subjects: spec.subjects.join('، ') }) : texts.noSubjects, '',
    texts.rulesTitle, ...Object.values(texts.rules).map((r) => `- ${r}`), '', texts.exampleTitle, JSON.stringify(EXAMPLE, null, 2), '', texts.textTitle, ''].join('\n');
}

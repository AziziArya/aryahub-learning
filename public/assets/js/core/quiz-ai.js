// Pure helpers of the "make a quiz with a chatbot" page: the prompt, readable problems, and one-line-per-entry editing.
// All wording is passed in (it lives in core/fa.js), so this file can be tested without a browser.

export const TYPES = ['multiple_choice', 'true_false', 'fill_blank', 'matching', 'ordering'];

const EXAMPLES = {
  multiple_choice: { type: 'multiple_choice', text: '2 + 3 = ?', options: ['4', '5', '6'], answer: '5', explanation: '2 + 3 = 5', hint: 'Count on your fingers.' },
  true_false: { type: 'true_false', text: 'Water boils at 100 °C at sea level.', answer: true },
  fill_blank: { type: 'fill_blank', text: 'The capital of France is ___.', answers: ['Paris'] },
  matching: { type: 'matching', text: 'Match each word with its meaning.', pairs: [{ left: 'book', right: 'something you read' }, { left: 'pen', right: 'something you write with' }] },
  ordering: { type: 'ordering', text: 'Put the numbers from smallest to largest.', items: ['1', '5', '20'] },
};

const fill = (text, values) => text.replace(/\{(\w+)\}/g, (all, key) => (key in values ? String(values[key]) : all));

/** Quizzes are English only: the language is fixed here, not chosen. @param {{topic: string, count: number, level: string, types: string[]}} spec @param texts fa.quizAi.prompt */
export const QUIZ_LANGUAGE = 'en';

export function buildPrompt(spec, texts) {
  const example = { schema: 'aryahub.quiz.v1', title: '...', language: QUIZ_LANGUAGE, level: spec.level, topic: spec.topic, questions: spec.types.map((t) => EXAMPLES[t]) };
  const rules = [texts.english, texts.onlyJson, fill(texts.count, spec), fill(texts.types, { types: spec.types.join(', ') }), texts.unique,
    ...spec.types.map((t) => texts.byType[t]), texts.extras, texts.noCopy];
  return [fill(texts.intro, { ...spec, levelName: texts.levels[spec.level] }), '', texts.rulesTitle,
    ...rules.map((r) => `- ${r}`), '', texts.exampleTitle, JSON.stringify(example, null, 2)].join('\n');
}

/** "سؤال ۴: پاسخ درست در گزینه‌ها نیست". @param texts fa.quizAi @param number formats digits */
export function errorLine(error, texts, number = String) {
  const message = texts.errors[error.code] ?? texts.errors.JSON_INVALID;
  const value = error.value ? ` («${error.value}»)` : '';
  return `${error.question ? `${texts.question} ${number(error.question)}: ` : ''}${message}${value}`;
}

export function repairPrompt(lines, texts) {
  return [texts.repairIntro, ...lines.map((l) => `- ${l}`), '', texts.repairOutro].join('\n');
}

const lines = (text) => String(text).split('\n').map((l) => l.trim()).filter(Boolean);

/** The editable text of a question's choices. Correct options start with "*"; pairs are "left = right". */
export function entriesOf(q) {
  if (q.type === 'multiple_choice') { const right = [].concat(q.answer); return q.options.map((o) => (right.includes(o) ? `* ${o}` : o)).join('\n'); }
  if (q.type === 'matching') { return q.pairs.map((p) => `${p.left} = ${p.right}`).join('\n'); }
  if (q.type === 'ordering') { return q.items.join('\n'); }
  if (q.type === 'true_false') { return ''; }
  return q.answers.join('\n');
}

/** Rebuilds a question from the edited fields. The server checks the result again. */
export function withEntries(q, text, entries, truth) {
  const out = { ...q, text };
  if (q.type === 'multiple_choice') {
    const rows = lines(entries).map((l) => (l.startsWith('*') ? { text: l.slice(1).trim(), right: true } : { text: l, right: false }));
    const right = rows.filter((r) => r.right).map((r) => r.text);
    out.options = rows.map((r) => r.text);
    out.answer = right.length === 1 ? right[0] : right;
  } else if (q.type === 'matching') {
    out.pairs = lines(entries).map((l) => { const at = l.indexOf('='); return at < 0 ? { left: l, right: '' } : { left: l.slice(0, at).trim(), right: l.slice(at + 1).trim() }; });
  } else if (q.type === 'ordering') {
    out.items = lines(entries);
  } else if (q.type === 'true_false') {
    out.answer = truth;
  } else {
    out.answers = lines(entries);
  }
  return out;
}

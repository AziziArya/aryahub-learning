// node --test tests/js/*.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { TYPES, buildPrompt, errorLine, entriesOf, withEntries } from '../../public/assets/js/core/quiz-ai.js';
import { fa } from '../../public/assets/js/core/fa.js';

test('the prompt states the choices, the rules and a parsable example', () => {
  const prompt = buildPrompt({ topic: 'فتوسنتز', count: 7, level: 'medium', language: 'fa', types: ['matching', 'true_false'] }, fa.quizAi.prompt);
  assert.ok(prompt.includes('فتوسنتز') && prompt.includes('7'));
  assert.ok(!/\{\w+\}/.test(prompt), 'no placeholder is left');
  const example = JSON.parse(prompt.slice(prompt.indexOf('{\n')));
  assert.equal(example.schema, 'aryahub.quiz.v1');
  assert.deepEqual(example.questions.map((q) => q.type), ['matching', 'true_false']);
  for (const type of TYPES) { assert.ok(fa.quizAi.prompt.byType[type], type); assert.ok(fa.quizAi.types[type], type); }
});

test('the prompt always asks for English and never offers another language', () => {
  const prompt = buildPrompt({ topic: 'فتوسنتز', count: 3, level: 'easy', language: 'de', types: TYPES }, fa.quizAi.prompt);
  assert.ok(prompt.includes('English only') && prompt.includes('زبان سؤال‌ها: انگلیسی'));
  const example = JSON.parse(prompt.slice(prompt.indexOf('{\n')));
  assert.equal(example.language, 'en');
  assert.ok(!/[؀-ۿ]/.test(JSON.stringify(example.questions)), 'the example questions have no Persian text');
  assert.equal(fa.quizAi.prompt.languages, undefined);
});

test('the prompt asks for one valid JSON in a code block, nothing else, with an example', () => {
  const prompt = buildPrompt({ topic: 'x', count: 2, level: 'easy', types: ['multiple_choice'] }, fa.quizAi.prompt);
  for (const part of ['فقط به‌صورت یک JSON معتبر و درون یک بلوک کد', 'هیچ متن اضافه، توضیح یا مارک‌داون بیرون از آن ننویس', 'escape']) { assert.ok(prompt.includes(part), part); }
  assert.ok(prompt.includes(fa.quizAi.prompt.exampleTitle));
  assert.equal(JSON.parse(prompt.slice(prompt.indexOf('{' + String.fromCharCode(10)))).schema, 'aryahub.quiz.v1');
});

test('a problem is named by question number', () => {
  assert.equal(errorLine({ question: 4, code: 'ANSWER_NOT_IN_OPTIONS', value: null }, fa.quizAi), `${fa.quizAi.question} 4: ${fa.quizAi.errors.ANSWER_NOT_IN_OPTIONS}`);
  assert.equal(errorLine({ question: null, code: 'SOMETHING_NEW' }, fa.quizAi), fa.quizAi.errors.JSON_INVALID);
});

test('editing as lines and back keeps the question', () => {
  const questions = [
    { type: 'multiple_choice', text: 'a', options: ['x', 'y'], answer: 'y' },
    { type: 'multiple_choice', text: 'a', options: ['x', 'y', 'z'], answer: ['x', 'z'] },
    { type: 'matching', text: 'b', pairs: [{ left: 'cat', right: 'گربه' }, { left: 'e', right: 'm = c2' }] },
    { type: 'ordering', text: 'c', items: ['1', '2'] },
    { type: 'fill_blank', text: 'd ___', answers: ['e', 'f'] },
    { type: 'true_false', text: 'g', answer: false },
  ];
  for (const q of questions) { assert.deepEqual(withEntries(q, q.text, entriesOf(q), q.answer), q); }
});

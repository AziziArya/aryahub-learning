import test from 'node:test';
import assert from 'node:assert/strict';
import { buildContentPrompt, EXAMPLE } from '../../public/assets/js/core/content-ai.js';
import { fa } from '../../public/assets/js/core/fa.js';

test('the prompt carries the format, the rules and the existing subjects', () => {
  const prompt = buildContentPrompt({ today: '1405/09/17', subjects: ['ریاضی', 'علوم'] }, fa.contentAi.prompt);
  assert.ok(prompt.includes('1405/09/17') && prompt.includes('ریاضی، علوم') && prompt.includes('aryahub.content.v1'));
  assert.ok(!/\{(today|subjects)\}/.test(prompt));
  assert.deepEqual(Object.keys(EXAMPLE), ['schema', 'subjects', 'topics', 'assignments', 'exams', 'resources']);
});

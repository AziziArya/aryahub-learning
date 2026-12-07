// Shared by the quiz player and the result page.
import { fa } from '../../core/fa.js';

/** The server names the two choices of a true/false question "True" and "False". */
export function optionText(question, option) {
  if (question.type === 'true_false' && option.text === 'True') { return fa.quiz.trueText; }
  if (question.type === 'true_false' && option.text === 'False') { return fa.quiz.falseText; }
  return option.text;
}

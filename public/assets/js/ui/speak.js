// Reading words aloud with the voice built into the device. No button at all when the device has no voice for the language.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';

const matches = (voice, language) => voice.lang.toLowerCase().replace('_', '-').split('-')[0] === language.split('-')[0];

export function speakButton(text, language) {
  const synth = window.speechSynthesis;
  if (!synth || !language || !text) { return null; }
  const button = h('button', { type: 'button', class: 'speak', hidden: true, 'aria-label': `${fa.quiz.speak}: ${text}` }, '🔊');
  const voice = () => synth.getVoices().find((v) => matches(v, language));
  const show = () => { button.hidden = !voice(); };
  button.addEventListener('click', (event) => {
    event.preventDefault();
    synth.cancel();
    const say = new SpeechSynthesisUtterance(text.replace(/_{3,}/g, ' '));
    say.voice = voice() ?? null;
    say.lang = say.voice?.lang ?? language;
    synth.speak(say);
  });
  show();
  // Some browsers list their voices a moment later.
  if (button.hidden) { synth.addEventListener?.('voiceschanged', show, { once: true }); }
  return button;
}

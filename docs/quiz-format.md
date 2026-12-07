# Quiz exchange format `aryahub.quiz.v1`

Used by the page «ساخت کوییز با هوش مصنوعی» (`#/quiz-ai`) and by the admin's JSON export. The platform calls no AI service; pasted text is checked and not stored. Only the saved quiz is kept.

```json
{
  "schema": "aryahub.quiz.v1",
  "title": "Animals", "description": "optional", "language": "en", "level": "easy", "topic": "Vocabulary",
  "questions": [
    {"type": "multiple_choice", "text": "Which one barks?", "options": ["Cat", "Dog"], "answer": "Dog"},
    {"type": "true_false", "text": "A whale is a fish.", "answer": false},
    {"type": "fill_blank", "text": "The opposite of big is ___.", "answers": ["small", "little"]},
    {"type": "matching", "text": "Match.", "pairs": [{"left": "cat", "right": "گربه"}, {"left": "dog", "right": "سگ"}]},
    {"type": "ordering", "text": "Smallest first.", "items": ["ant", "cat", "whale"]}
  ]
}
```

Every question may have `explanation` (shown after submitting), `hint` (available while answering), `topic` and `level` (`easy|medium|hard`). `short_answer` (`answers`) is also accepted, so older quizzes export.

| Type | Rules | Grading (all or nothing) |
|---|---|---|
| multiple_choice | 2-10 distinct options; `answer` is the exact text of the right option, or a list when several are right | exactly the right set |
| true_false | `answer` true/false | |
| fill_blank | `text` contains `___`; 1-10 accepted `answers` | typed text matches one after normalising spaces, case and Persian/Arabic letters |
| matching | 2-8 `pairs`, no repeated side | every pair right |
| ordering | 2-10 distinct `items` listed in the correct order | the whole order right |

Limits: 100 000 bytes of pasted text, 50 questions, title 200, question text 2000, option 500, pair side and item 200, hint 500 characters. Per person and hour: 60 checks, 15 saves.

The parser forgives: code fences and text around the JSON, a byte-order mark, curly quotes used as JSON quotes, trailing commas, raw line breaks inside strings (the last three only when the text is not already valid JSON). Unknown fields are dropped. Markup in any text is shown as text.

Who sees a saved quiz: the admin's is official (draft or published). A student's is available to them at once; it becomes public after the admin approves it, or immediately if the admin chose "direct" (needs migration 013; at least 3 questions in both cases).

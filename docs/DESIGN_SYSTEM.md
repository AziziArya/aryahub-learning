# AryaHub Learning — Design System v1 («مرکب و زعفران»)

Status: PROPOSED, owner-approved direction (2026-12-07). Visual reference: the design canvas
https://claude.ai/artifact/BqT1q1kbVpob8NgLkx9oUw (boards: Main, Components, Dashboard, Quiz, Result, Focus, Mobile, Login, Workspace, Progress).
Scope: UI/UX layer ONLY. No backend, DB, API, route, or auth changes.

## Philosophy
Calm paper-and-ink notebook. One important thing per screen. Show progress, not pressure (no punishing red, a wrong answer is "برای مرور"). Be transparent about data collection (short sentence + "جزئیات" link wherever behaviour is recorded).
Signature element: the **bookmark ribbon** (نشانک), a small saffron tab hanging from a card's top edge.

## Credit (required)
Footer line on main screens and a prominent line on the login screen:
"AryaHub Learning · طراحی و ساخت: آریا عزیزی" with a small ribbon mark. Must be visible, not hidden.

## Tokens
Colors
- paper #F4EFE4 (page) · leaf #FFFCF5 (cards/fields) · line #E3DAC6 · line-strong #C9BDA4
- ink #16263A (text, nav rail, focus mode) · ink-2 #4B5B6B · ink-3 #5A6675 (labels)
- indigo #25396B (primary action, links) · indigo-soft #E6E9F4
- saffron #E9A53A (emphasis/progress; ONLY as background with ink text, never as text on paper) · saffron-soft #FBEBC8 (text #7A4B00)
- sage #2E7D5A (correct/done) · sage-soft #DDEFE5 (text #1F5A40)
- clay #B5452E (error/review) · clay-soft #F6DDD5 (text #8E3320)
Status is never color-only: always icon or text label too.

Type: Vazirmatn (already self-hosted). Scale (px size/line-height/weight): display 40/52/800, h1 28/36/700, h2 20/30/700, body 16/30/400, small 14/24/400, label 12/18/600 (12px is the minimum). Persian digits in UI; math expressions dir="ltr".
Spacing (4-base): 4 8 12 16 24 32 48 64. Card padding 24, gap between cards 20, between sections 48-64.
Radius: control 10-12, option 14, card 18-22, pill 999.
Elevation: 0 = line only; 1 = 0 1px 0 rgba(22,38,58,.04), 0 8px 24px rgba(22,38,58,.06); 2 = 0 16px 40px rgba(22,38,58,.14).
Motion: 120/240/480ms, ease-out, opacity/transform only; celebration = ribbon unfurls (no confetti); honor prefers-reduced-motion.
Focus ring: 3px indigo, 2px offset, always visible.
Touch targets >= 44px; controls 48px high.
Breakpoints: 600 / 960 / 1280. Content max 1120.

## Layout and navigation
- Desktop: ink nav rail on the right (96px), 6 destinations: خانه، یادگیری، کوییز، فضای کار، جامعه، پیشرفت.
- Mobile (<600): bottom bar, 5 items (4 + «بیشتر»). Rail becomes bottom bar.
- Quiz/exam/focus: no global nav (focus mode), only exit + progress.
- Every page designs 6 states: loading (skeleton), empty (one sentence + one action), error (human text + retry), offline, forbidden, success.

## Components (see Components board)
Buttons: primary(indigo), accent(saffron), secondary(outline), ghost, danger(outline clay), disabled, loading. Fields: default/focus/error/disabled with label above. Chips: new / in-progress / done / late, each with icon. Progress: bar, ring, segments. Answer option: default / selected / correct / review / disabled. Alerts: info/success/warning/error with icon. Card with ribbon. Empty state, skeleton.

## Implementation rules for Claude Code
1. Do NOT change API contracts, routes, backend, DB, tests' expected behaviour. Keep existing ids/data attributes the JS uses.
2. Step 1 only: CSS tokens (custom properties in one file, e.g. `assets/css/tokens.css`) and base components in `components.css`; keep old class names working or migrate them in the same step. Reuse `fa.js` texts; add new texts there.
3. Then migrate pages one at a time, in this order: login/register, shell/nav, dashboard, quiz (attempt) + result, workspace, progress/achievements, community, admin.
4. Keep RTL, a11y (real buttons/links/labels, aria-current, aria-pressed), reduced-motion support.
5. After each step: run php tests, JS syntax and import checks, report exact numbers; bump version; no deploy claims without evidence.
6. Provide before/after screenshots at 390px and 1280px for each migrated page.

## Known risks
- Warm background may look yellow on weak school projectors: test.
- Contrast ratios in the canvas are computed estimates; verify with a tool.
- Dark theme exists only for focus mode.
- Sample numbers/names in the mockups are fictional.

## Implementation status (0.8.0)

«پیاده‌شده» = built from the spec and the canvas, with the differences listed below. «پیشنهادی» = the canvas has no board for it; it was built with the same tokens and components and needs the owner's approval. Nothing here is verified on the host.

| Page | Status |
|---|---|
| Tokens, base components, credit line | پیاده‌شده |
| Navigation: rail, bottom bar, focus mode | پیاده‌شده |
| Sign in, register | پیاده‌شده |
| Forgot / reset password (same layout) | پیشنهادی |
| Home | پیاده‌شده |
| Quiz attempt, result | پیاده‌شده |
| Workspace: overview, tasks, notes, goals, focus | پیاده‌شده |
| Progress, badges, leaderboard | پیاده‌شده |
| Community, community quiz builder | پیشنهادی |
| Profile | پیشنهادی |
| Quiz list, quiz details, history | پیشنهادی (shared components only) |
| Assignments, exams, resources, subjects, suggestions | پیشنهادی (shared components only) |
| Admin pages | پیشنهادی (shared components and Persian error text only) |
| Dialogs, temporary password, offline and install notices | پیشنهادی |
| Quiz with AI, matching and ordering answers, flashcards, review notebook | پیشنهادی |
| Home: five-minute mission, exam countdown, reason for the next step, weekly challenge | پیشنهادی |
| Planner (today, week, month, all) | پیشنهادی |
| Study groups, search, "my data", display settings | پیشنهادی |
| Dark theme (changes the canvas rule "focus mode is the one dark surface") | پیشنهادی |
| Admin: site status, learning views, log filters, groups and weekly challenge | پیشنهادی |
| Admin: content forms, upload panel, bulk import, bulk changes; file list on resource and assignment pages | پیشنهادی |
| Study room: clock faces, opening form, closing screen | پیشنهادی |
| Study room: six scenes (night pictures in both themes), sound mixer, garden, bell controls | پیشنهادی |
| Study room entry in the main menu, home card, one-panel button row (bottom sheet on phones) | پیشنهادی |
| Study room: progress and statistics panels, locked looks, "studying together", week picture | پیشنهادی |

### Known differences from the canvas
- Sign in: a link between sign in and register, not a segmented switch; a different headline and brand mark.
- Data sentence: the wording differs. The canvas says learning behaviour is stored "without your name"; the application stores it with the account (only exports are pseudonymous), so that sentence was not copied. The new wording needs the owner's approval.
- Home: no "readiness" percentage, no streak/points chips in the header, no solve counts on community quizzes (no API for the first and last); the week chart shows XP per day, not study minutes.
- Quiz: no "mark for review", no letter labels on options.
- Progress: a level card instead of four summary tiles; no "hide me from the leaderboard" setting.
- Workspace: separate pages with tabs instead of the three-column board.

### Checks done
Local server only (sample data), in the desktop app's browser: every route at 390px and 1280px loaded with a heading, no horizontal overflow and no visible error box (the quiz attempt was checked by screenshot and overflow). Screenshots were viewed for the main pages, not for every page. No "before" screenshots were taken (rule 6 not met). Contrast was not measured with a tool; `line-strong` (#C9BDA4) control borders are probably under 3:1.

0.7.0: headless Chrome on a local server at 390px and 1280px, no horizontal overflow on the pages tried. Contrast of the main text pairs is computed by `tests/js/contrast.test.mjs` (lowest 5.10 light, 7.22 dark); control borders are not part of it. No screen-reader pass.

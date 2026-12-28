# Super Strengths 6.0.0: changes (#19)

**From:** 5.7.0 · **Spec:** `handovers/specs-2026-10-23/WEEK1_RETROFITS_16_19_CHANGES_v1_0_3.md` §1, §5 and `SuperStrengths_TechSpec_CHANGES_v5_7_0_Commitments_checked.md` §2–§5 (the commitment card, never built in 5.7.0; Mark 7 Dec 2026: built as 6.0.0) · **Built:** 28 Dec 2026

## Safeguarding
- **Required.** Without `mfsd-safeguarding` the task shows "Steve's having a quick break…", and the card-saving routes (`/validate-text`, `/memory/self-save`, `/memory/others-save`, `/submission/save`, `/demo/self-submit`, `/commitment/save`) return 503.
- **Keyword check on the child's own words** (the STUDENT player only; family members' cards are adult text), after the existing validator, which still blocks swearing and personal details:
  - free-text cards: when the child adds one (`/validate-text`) and again when it is saved (memory `others-save`, old game `submission/save`), item "Strength card";
  - own picks typed as free text (memory `self-save`, demo `self-submit`), item "Own strength";
  - the commitment sentence: checked by MFSD Commitments on the card (as Dream & Junk Jobs); when Commitments is inactive, here, item "Commitment".
  - Repeats of the same text merge into one flag (mfsd-safeguarding dedupes on item + text).
- **A moderation word holds the card back** exactly like the validator's "flag": `flagged = 1`, the child sees "This card is waiting for a quick check… please pick another strength", and it never reaches the board, a summary prompt, a parent or `mfsd_get_super_strengths()`. A self pick with a moderation word is not kept. Concern and urgent words are flagged and kept (parents see everything except moderation).
- **Withheld texts** (unreleased moderation flags) are also filtered out of the summary data and `mfsd_get_super_strengths()`, covering older rows.
- **Every Steve call carries a safeguarding context** (Prompt Layer §7): welcome intro, game strengths summary, student summary and demo summary `summary`; parent summary `parent_summary` with the parent-visible flags (and its PARENT_NOTE line saved if Steve writes one); demo picker `suggestion`. `MFSD_SS_Game::steve_task()` now requires the context.
- **Slots:** all ten carry `task_slug => 'super_strengths'`, so SteveGPT's chat check files chat flags under this task; Parent summary and Parent summary chat carry `audience => 'parent'`.
- Safeguarding source label "Super Strengths". A new flag (on this task or on its commitment card) clears the cached parent summaries.

## Other tasks through the Content service (24i)
- Solution Lens and Word Association are read with `mfsd_content_result()` (`solution_lens`, `word_association`) instead of their tables, so a flagged own word or answer never reaches a Super Strengths prompt. Word Association lines are the most recent answers (the old "fastest" order needed `time_taken`, which isn't carried). Steve's earlier Solution Lens summary is no longer sent.
- The student's age comes from `mfsd_content_age()` (fallback: the old `mfsd_age` meta). `Requires Plugins: mfsd-content`; admin notice when it isn't active.
- The PHP fallback prompts (used only when a slot's prompt template is empty) lose their "You are…" persona lines (style guide §2).

## The commitment card (v5.7 §2–§5)
- On the **student's** summary screen, below Steve's summary, in family and demo games: "Pick a strength to use this week". Up to 6 chips: family picks first (moderated cards, deduplicated, "Picked by Mum and Dad"), then the child's own ("You picked this"). The child picks one and finishes "I'll use my [strength] when…" (140 characters). **Required:** no "Not now".
- **Save** (`POST /commitment/save`): `mfsd_create_commitment()` (type action, source_task `super_strengths`, source_ref `ss:game{id}`, title "Use my [strength] on purpose: [their words]" trimmed to 140, detail the picked-by label). Without MFSD Commitments the sentence is kept on the player row. New player columns: `commitment_id`, `commitment_strength`, `commitment_text`.
- **One open card at a time:** if an earlier game's Super Strengths card is still open, the screen shows "You're working on: …" with **Keep going with this one**, which links it instead.
- **Completion moves to the card save:** the task completes, and the completion badge and its coins are awarded, when the card is saved. `/memory/award-badge` and `/demo/award-badge` no longer complete the task or award the completion badge (the winner badge is unchanged; a completion badge already held is still shown in demo).
- **Parent summary:** gains `###SECTION:THEIR_COMMITMENT###` (the child's words, why it matters, how to notice it, how to confirm it on the home screen); "(not shown)" while safeguarding holds the card back. The cached parent summaries are cleared when the card is saved.
- Commitments source registered: "Super Strengths", Action, 💪, colour #C9A227 (to confirm).

## Not done (recorded)
- **Parent Portal "Choosing their strength":** the Parent Portal's Super Strengths status still reads the old guessing-game tables (`mfsd_ss_*`), not the memory game (`mfsd_sm_*`), so it can't show the new step. Needs a Parent Portal change (new build list item).
- **Demo chats are not excluded from flagging:** SteveGPT has no per-slot switch for that, so the demo chat is checked like the other chats.
- **Super Strengths parent summaries use `###SECTION:###` markers,** so a "Something to be aware of" section from the safeguarding block shows as text in the first section rather than as its own heading.

## Review fixes (Claude Code, 28 Dec 2026)
- **M1 — the keyword check always runs first.** At every point a child's text is saved (`/validate-text`, memory `self-save` and `others-save`, old `submission/save`), the safeguarding check now runs **before** the validator, whatever the validator then decides. Swearing, a phone number or a handle is still blocked, and now also raises a flag for an adult. Then the validator's block/flag stands, and a moderation word holds the card back (`MFSD_SS_Content::card_outcome()`).
- **S1 — the old guessing game no longer completes the task.** `MFSD_SS_Game::notify_task_complete()` does nothing: the page only starts memory and demo games (it never calls `/game/start`), and the old game can't offer the card. The academy runs the memory game with demo mode on (checked 28 Dec).
- **S2 — a held card isn't added.** When a free-text card comes back "waiting for a check" (the validator's flag or a moderation word), the page no longer adds it to the 5 and the message stays on screen, so the child picks another.
- **S3 — completion isn't gated by the course-management option** (the old demo path completed the task without it). Still to check in the test run: `mfsd_content_result()` only returns Solution Lens and Word Association once those tasks are completed in the student's course, so a user outside course management gets no such context.
- **S4 — the picker never strands the child.** If nothing can be offered (e.g. everything withheld), it falls back to the first six strengths of the library.
- **Minor:** `/validate-text` takes the game id, so the flag records `ss:game{id}`; the old game uses `ss:game{id}` too. A Commitments flag only clears the parent summaries when it is on this task's own card, and those card flags are passed to the parent summary (as Dream & Junk Jobs). The picker keeps the chips' own border and marks the chosen one with an outline. The admin notice asks for MFSD Content 1.2.0. The test file guards `mb_strlen`.
- Tests: 12.
- **Re-review (28 Dec):** `/validate-text` now gives the "pick another strength for now" message whenever a card is held (the validator's flag too), since a held card is never added. Memory self-save drops a pick the validator flags, like the other save points. `notify_task_complete()` is now an empty method with a comment. The picker only reads the library when there's nothing else to offer.
- **Already there, not changed:** the admin flag review only releases the old game's cards; memory-game cards held by the validator are never released.

## New files
- `includes/class-ss-content.php` (pure rules), `includes/class-ss-safeguarding.php`, `includes/class-ss-commitment.php`, `tests/run.php`, `tests/test-content.php` (12 tests)
- `includes/mfsd-shared-helpers.php`: copied unchanged from the Week 2 plugins

## Set-up after deploy
- **Parent summary bot** (`chatbot_6a0beff60e2a6`): add the THEIR_COMMITMENT section to its OUTPUT FORMAT.
- Super Strengths bots: remove their own hand-written safeguarding replies (style guide line 29); SteveGPT now adds the safety block.
- Content aware stays ON for the child bots; OFF for the parent bots (#34).

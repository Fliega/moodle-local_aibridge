# Test plan

Tester: ______  Date: ______  Version: ______  Browser: ______  Site: ______

Tick the boxes in your own copy. "Auto" names the automatic test that covers the case as well.

## Setup

- Moodle 5.0 to 5.3, PHP 8.2 or later, PostgreSQL or MariaDB. Debugging level DEVELOPER, as the script below needs it.
- The backend "Mock" answers without a model and is enough for the short round.
- For the cases with a model: Ollama with `qwen2.5:7b` and `nomic-embed-text`. Settings, page 1: backend *OpenAI-compatible
  endpoint*, the address without `/v1`, both models, the host and port under *Allowed hosts*, tutor on.
- The teacher and the student accept the AI usage policy when the page asks for it.
- Cron does not have to run by itself. After each step that queues work, run
  `php admin/cli/adhoc_task.php --execute` (from Moodle 5.1 on, the path starts with `public/admin`).

The course of the plan:

```bash
cd local/aibridge
php tests/fixtures/seed_pulse.php --password=<password for the new users>
```

It prints the names of the users and the address of the course. `--learners=300` makes a large one.

## Test data

| What | Name | For |
|---|---|---|
| People | `teacher…`, `tutor…` (group Lab 1), `nogroup…` (no group), 60 learners `p1x…` to `p60x…` | roles, groups |
| Names | Zoë O'Brien, Anna al-Khatib, 王 O'Brien, a Greek and a Vietnamese name | replacement of names |
| Course | "Statistics A & B …", four separate groups | dashboard |
| Page | "Small samples: n<30", which names one of the learners | tutor, drafts, names |
| Quiz 1 | three multiple-choice questions with options that contain "; ", true/false, a text between them, an essay without a mark | item analysis |
| Assignments | "Report 1" (closed), "Hidden report" (closed and hidden) | missed deadlines |
| Events | 35 days, 8 a day and learner; four learners stop a week ago | figures, alerts |

A small server that accepts a connection and never answers is needed for TP-60 to TP-64, for example `nc -lk 8903`.

## Automatic tests

| What | Command, from the Moodle root | Passed when |
|---|---|---|
| Unit tests | `vendor/bin/phpunit --testsuite local_aibridge_testsuite` | no failures |
| One test | `vendor/bin/phpunit --filter test_similar_questions local/aibridge/tests/router_test.php` | OK |
| JavaScript tests, in the folder of the plugin, Node.js 22.15 or later | `node --test 'tests/js/*.test.mjs'` | `fail 0` |
| Browser tests | `php admin/tool/behat/cli/run.php --tags=@local_aibridge` | all scenarios passed |
| Code | `moodle-plugin-ci phpcs --max-warnings 0`, also `phplint`, `phpmd`, `phpdoc`, `validate`, `savepoints`, `mustache`, `grunt` | no error, no warning |

No automatic test uses a network or a model.

## Short round

- [ ] TP-01 As the teacher, *More > CoursePulse* shows 60 learners, 56 to 60 active, a heatmap and four alerts.
- [ ] TP-02 Change the group to Lab 1: 15 learners.
- [ ] TP-03 Item analysis of Quiz 1: four rows, no row for the text, "Questions that wait for manual grading and are left out: 1".
- [ ] TP-04 *Review* next to an alert, write "p<0.05 & more", *Send message*. The learner receives exactly this text.
- [ ] TP-05 *More > AI studio*, paste a paragraph, choose GIFT, *Generate draft*, run the ad hoc tasks. Questions appear.
- [ ] TP-06 Change a question and *Import into question bank*. The changed question is there.
- [ ] TP-07 The same with a rubric and the assignment "Report 1". The rubric editor opens with the criteria.
- [ ] TP-08 As a learner, the page shows *Ask the tutor*. It covers neither "Next" nor the help button at 390 and 1366 pixels.
- [ ] TP-09 As a learner, the dashboard and the studio are refused.
- [ ] TP-10 As the tutor, the dashboard shows Lab 1 only (15 learners), and the studio is refused.
- [ ] TP-11 As the tutor without a group, the dashboard shows nobody.
- [ ] TP-12 As a manager, *Operations*, *Institutional analytics* and *AI disclosure log* open. No link leads to a refused page.

## AI studio (teacher, with a model)

- [ ] TP-20 Five questions as Moodle XML from the page "Small samples: n<30", topic `n<30 & p<0.05`. "n<30" is complete in the draft
  and in the question bank.
- [ ] TP-21 The same as GIFT. A draft without braces is still read. Auto: `test_gift_without_braces`.
- [ ] TP-22 Replace the draft by "My notes n<30" and import. The page comes back with a message and with your text.
  Auto: `ai_studio.feature`.
- [ ] TP-23 A double click on *Import* creates each question once.
- [ ] TP-24 Rubric: change a score to a text, save. The message names the criterion, your text is still there.
- [ ] TP-25 Summary of a forum and of a text file in Latin-1 with "ä": readable.
- [ ] TP-91 As a non-editing teacher with the right to generate content, but without *Always see Q and A posts*, use a question and
  answer forum as source. The draft knows the questions, not the answers of others. Auto: `test_question_and_answer_forum`.
- [ ] TP-92 Change a finished draft by hand, stop the model server and press *Generate draft* again. After the message, the changed draft is
  still there. Auto: `studio.test.mjs`.
- [ ] TP-26 *Repair weak distractors with AI* in the item analysis, first choice question. No proposal repeats an option; "p<0.1" and
  "p<0.05" count as different. Auto: `test_comparisons`.
- [ ] TP-27 Import a draft with `<img src=x onerror=alert(1)>` and `<script>`. The preview of the question runs nothing.
- [ ] TP-28 Queue six drafts without running the tasks. The sixth is refused.
- [ ] TP-29 End the process of the ad hoc task during a draft and run the tasks again: "The draft was interrupted".
  Auto: `test_interrupted_job`.
- [ ] TP-30 `qwen2.5:32b` or another slow model: a draft may take up to five minutes, also with a timeout of 60 seconds.
- [ ] TP-31 With the backend *Mock*, paste "A sample with n<30 learners is small. The median resists outliers better than the
  mean." and ask for two questions. There are two, and "n<30" is complete. Auto: `test_comparisons`.

## Tutor (learner, with a model)

- [ ] TP-35 "What is a median?" is answered with a question, not with the solution.
- [ ] TP-36 "How do I calculate the median?" and "How can I calculate the median?" may get the same answer. "What is a mean?" and
  the same question on another page get their own. Auto: `test_similar_questions`.
- [ ] TP-37 "What does p<0.05 mean?" and "What does p>0.05 mean?" get different answers.
- [ ] TP-38 During an answer, open the course in a second tab: it does not wait for the model.
- [ ] TP-39 No tutor in a quiz and while it is turned off.
- [ ] TP-40 Decline the policy: no request is sent.
- [ ] TP-41 At 390 pixels, open the course index and then the block drawer. The button of the tutor is behind them, and every entry
  can be tapped. Close them: the button can be used again.
- [ ] TP-42 At 390 pixels, scroll to the end of the page. *Log out* is next to the button or above it and can be tapped.
- [ ] TP-43 Open the tutor at 390 and 1366 pixels. The panel with the question lies above everything else on the page, also above the
  buttons of Study Notebook and Annotator.
- [ ] TP-81 Ask with a local model. The line below the answer names the model, for example "qwen2.5:7b". *Automatic for the name: test_label*

## CoursePulse (teacher and tutor)

- [ ] TP-45 Compare the figures with your own count: events and writes per course in `local_aibridge_metrics`, for enrolled learners.
- [ ] TP-46 *Ask your data*: "Which activity type was used most?" names quizzes; "How many events in the last 7 days?" and "... 14
  days?" give different figures. "Tell me a joke" gives a message, and so does the second attempt.
- [ ] TP-47 A question grouped by day, with your time zone set to America/New_York: the dates are those of the events.
- [ ] TP-48 *Draft with AI* for one learner, close the drawer, open another learner, run the tasks. The second drawer stays empty.
- [ ] TP-49 The draft names "Report 1" if the learner has not handed it in. It never names "Hidden report", an extended
  deadline or work the group has handed in. Auto: `test_missed_deadlines`.
- [ ] TP-50 Send twice at the same moment from two windows: one message, the other window says the alert is closed.
- [ ] TP-87 Create the group "Lunch table" with *Group membership visibility* on *Hidden* or without *Show group in dropdown menu for activities
  in group mode*. Put `tutor…` and a learner of Lab 2 into it. The tutor still sees Lab 1 only, and the list of groups does not offer
  "Lunch table". Auto: `test_message_groups_give_no_access`, `journeys.feature`.
- [ ] TP-88 Type a message to a learner, press Escape, open the alert again: the text is there. Press *Draft with AI*: the field cannot be
  changed until the draft is there. Auto: `dashboard.test.mjs`.
- [ ] TP-89 Slow the network down and change the group twice, quickly. The figures belong to the group that is shown. Auto: `dashboard.test.mjs`.
- [ ] TP-90 Set *Minimum group size* to 0 and choose a group with one active learner: "< k" instead of figures.
  Auto: `test_no_figures_of_one_person`.
- [ ] TP-51 Institutional analytics with a funnel `Statistics: <small course>, <large course>`: no bar is wider than the card.
- [ ] TP-82 Have three drafts written by the smallest model in use. Each greets the student, offers help, and has no subject line, numbers or brackets.
  *Automatic for the clean-up: test_clean_message*

## Failures

- [ ] TP-60 Model stopped: the tutor and the drafts say "The AI backend did not answer" within a second.
- [ ] TP-61 Model hangs: the tutor gives up after the timeout of the settings; other pages open meanwhile.
- [ ] TP-62 The same through the AI subsystem of Moodle as backend. Auto: `test_time_limit_of_core_ai`.
- [ ] TP-63 HTTP 503, an empty answer, and an answer that is no JSON: one message, no debugging output, nothing in the question bank.
- [ ] TP-64 ClickHouse address that hangs: the delivery task ends after 20 seconds, the events stay and are sent later.
- [ ] TP-65 Log out in a second tab, then *Generate draft*: "You are no longer logged in" appears, and the source text is still there.
  Log in again in the second tab and press *Generate draft* once more: the draft is queued. Auto: `journeys.feature`.
- [ ] TP-83 The same with a question to the tutor and with a check-in message. The question comes back into its field. Log in as somebody
  else in the second tab: nothing is sent in the name of this person. Auto: `request.test.mjs`.
- [ ] TP-84 Switch the network off, empty the cache of the browser before that, and ask the tutor: the message appears without a connection.
- [ ] TP-85 Start a draft, switch the network off for 20 seconds and on again. The draft still arrives. Auto: `job.test.mjs`.
- [ ] TP-86 Set the address of the model server to a page of another web server. *CoursePulse operations* shows a warning, not "Reachable".
  Auto: `test_health`.
- [ ] TP-66 Turn both parts off: no menu entries, the pages say so, cron runs without errors.

## Data

- [ ] TP-70 Look at what reaches the model (log of the model server): no name, e-mail address or ID number of a participant; they
  appear as `[STUDENT_1]`. Also try a learner whose ID number has digits only, one named Ann, and one named 王 小明 in the sentence
  "我觉得王小明的答案不对". Auto: `scrubber_test`.
- [ ] TP-71 Back up the course with users, restore it, back up the copy and restore that one. Counts and alerts are the same three
  times. Auto: `backup_test`.
- [ ] TP-72 Export and delete the data of one learner. No row with their number is left; the disclosure log keeps the call without
  the person. Auto: `privacy_provider_test`.
- [ ] TP-93 *Site administration > Users > Privacy and policies > Plugin privacy registry*: the plugin lists the kept questions and
  answers and the archive. Ask the tutor in two courses, then delete the expired data of one course: its question is gone from
  `local_aibridge_cache`, the other one stays. Auto: `privacy_provider_test`.
- [ ] TP-73 Archive with 24,000 log rows of three days and *Remove archived rows*: three files, and only these rows are gone.
- [ ] TP-74 Install 1.0.5, use tutor and drafts, update. The cache is empty, everything else is unchanged.
- [ ] TP-75 Delete a course with activity figures. The hourly figures stay until their retention has ended (400 days
  by default). Shorten the retention and run the cleanup task: those older than the new limit are gone.

- [ ] TP-76 As the teacher, send a check-in that begins with "Dear" and the first name, dismiss another alert and create a quiz draft. Export the data of the teacher: the
  message is there with `[learner]` instead of the name, the dismissed alert without a text, the draft with its result, and
  the edited share of the AI calls. Auto: `test_export_of_a_teacher`.
- [ ] TP-77 With ClickHouse as store, run the delivery task. Change the store to the Moodle database, delete a learner, run the
  delivery and the cleanup task. *CoursePulse operations* says that one erasure notice waits, and the delivery stays green. Change
  back to ClickHouse and run the delivery: the events of the learner are gone there, and nothing waits. The same with CoursePulse
  switched off. Auto: `test_erasure_notice_waits_for_stream`.
- [ ] TP-78 On a site that never had Kafka or an external store, delete a learner. `local_aibridge_outbox` has no row with the priority
  `tombstone`. Auto: `test_no_erasure_notice_without_stream`.
- [ ] TP-79 Reset a course with activity figures, alerts and drafts, with all options ticked. The figures stay as before.
- [ ] TP-80 With ClickHouse as store, let a learner open a few pages and deliver the events. Remove their rows from the tables of
  the plugin, as after the end of the retention periods. Approve a deletion request for them and run the delivery: Moodle deletes
  the account as well, and the events of the learner are gone in the store.

## Real test

One course with 300 learners in four separate groups and 92,910 events, one with 60 learners, a local model on a laptop, Chrome.
Work through TP-01 to TP-12, then the cases with a model, then the failures. Measure and compare:

| Figure | Measured, version 1.0.6, 26 December 2026 | Limit |
|---|---|---|
| Add up 92,910 events | 34.6 s | 2 minutes |
| Look for alerts among 300 learners | 0.2 s | 10 s |
| Dashboard with 60 learners | 0.2 s | 2 s |
| Tutor answer, qwen2.5:7b | 0.6 to 9 s | timeout of the settings |
| Another page during a tutor answer | 0.6 s (17.5 s in 1.0.5) | 2 s |
| Five questions, qwen2.5:7b | 7 to 15 s | 5 minutes |
| Archive 24,000 log rows and remove them | 1.2 s | 1 minute |

The figures come from one laptop with Docker, Moodle 5.3, PHP 8.3 and PostgreSQL 18. A model shared with other people is slower.

## Tracing a bug

- *CoursePulse operations* shows the state of the backend, the delivery and the tasks.
- `local_aibridge_audit`: one row per call with purpose, model, status, time and whether it came from the cache. Prompts are not kept.
- `local_aibridge_jobs`: status and message of each draft. `queued` for long means that cron does not run.
- `local_aibridge_outbox`: status `pending` waits for the task, `retry` has a message in `lasterror`, `dlq` needs a decision. Rows
  with the priority `tombstone` are erasure notices. Without Kafka and external store, they stay in `retry`.
- Site administration > Server > Tasks > Task logs, and the browser console with debugging on.
- An unexpected answer that comes back at once is from the cache: turn off *Semantic cache* to compare.
- For a report: version, Moodle and database, backend and model, the question or source text without personal data, the row of
  the audit table, and the text of the message.

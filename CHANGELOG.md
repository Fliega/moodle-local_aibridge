<!-- Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later. -->
# Changelog

## 1.0.9 (2027-01-01)

- The privacy page of Moodle did not say that questions to the model are kept for a while with their answers. It names this
  store now, the archive, and every stored column that says something about a person.
- Deleting the data of a course or an activity through the privacy tools also removes its kept questions and answers.
- The export for a learner shows the usual and the recent activity behind an alert.
- Every template and stylesheet names its copyright holder and licence, as Moodle asks for. Nothing changes in use.

## 1.0.8 (2027-01-01)

- The tutor and all drafts failed in courses where somebody has an ID number, or another replaced value, of digits only.
- Groups that are only for messages counted as separate groups: tutors saw figures, alerts and forum posts of people who share nothing but such a group with them.
- Sources from a question and answer forum contained the answers of others before the person had answered, and posts of a forum whose
  discussions the person may not open.
- First names of three letters ("Ann", "Max"), and Chinese, Japanese and Korean names in running text, reached the model unchanged.
- An ended session opened the login page, and a question, a source text or a check-in message was lost. Now a message appears and the text stays.
- A server that never answers left the tutor, the studio and the dashboard waiting for ever. A lost question to the tutor comes back into its field.
- A check-in message that was closed by mistake is there again. The field is locked while the model writes, because the draft replaced what was
  typed in the meantime.
- A failed second draft in the AI studio hid the first one with the changes in it.
- Two teachers who sent a check-in message at the same moment both reached the learner. Only the first message is sent.
- A minimum group size of 0 or 1 showed the figures of single learners. The minimum is 2.
- Several requests at the same moment could pass the hourly limit.
- The operations page called every web page with status 200 a working model server, and stopped with an error at some answers.
- Error messages could repeat an access key or a password when the server wrote it in an unusual form.
- The dashboard showed the figures of earlier filters when their answer came last. A double click on *Replay* put events into the queue twice.
- Draft questions with lists in place of texts became questions with the text "Array".

## 1.0.7 (2026-12-31)

- Under an answer of the tutor stands the name of the model. It said "openai" for every server with this interface, also for a model of the institution.
- Drafts of check-in messages: clearer instructions, so that small models write to the student and not about the message. Subject lines and
  placeholders such as "[Your Name]" are removed.
- Comparison of grades with and without a resource: the grade of a course counts against the maximum of the work that was marked. Everybody
  looked weak while work was still ungraded.

## 1.0.6 (2026-12-26)

Tutor and questions about figures

- Different questions about the same page or course often got the answer to the first one, because the cache compared the whole request with the page in it. Now only the question is compared, and only for the tutor, with the same numbers and signs. The update empties the cache.
- While the model answers, other pages of the same person no longer wait.
- "none" as a filter in the answer of a small model is accepted. Unusable answers are not kept, so that a second attempt can work.
- The button of the tutor no longer covers the link to the next activity.
- On phones, the button of the tutor lies below the open course index, the open block drawer and the open notebook of Study
  Notebook. It covered entries and buttons there. The end of a page has room to scroll *Log out* clear of the button.

AI studio

- Scripts in the answer of a model are removed before questions reach the question bank. A forum post used as source could have made the model write one.
- Comparisons such as "p<0.05" and "n<30" stay complete in topics, options, rubrics and imported questions. The built-in
  example backend found no question in a text that contained one.
- When an import or a rubric is refused, the page keeps the edited draft. A double click imports once.
- Drafts in the background have at least five minutes, also when the timeout is short because of the tutor. Before, larger local models never finished.
- Requests through the AI subsystem of Moodle have a time limit. A server that did not answer held the page or cron without end.
- GIFT drafts without braces are read. If nothing can be read, the page says so and shows the answer of the model.
- A draft interrupted by a restart of the server fails with a message and no longer counts as waiting.
- Text files in older encodings can be used as source.

CoursePulse

- A draft for one learner could appear in the message window of another learner opened in the meantime.
- Check-in drafts named hidden activities, extended deadlines, work handed in by the group and assignments without online submission as missed.
- Item analysis: texts without a mark and essays that wait for grading counted as answered wrong by everybody and changed the reliability. Options with a semicolon or "<" were shown as never chosen. Random questions are no longer mixed into one list of options.
- Days in answers to questions about figures were one day early in time zones west of UTC.
- Bars of the curriculum funnel could be wider than the page.
- Flagged rows of the item analysis are readable in dark mode.
- Links to the settings are shown only to people who can open them.

Privacy

- When a person was deleted while CoursePulse, Kafka or the external store was switched off, the copies in Kafka and the
  store were never deleted. The notice to delete them now waits and leaves when they are switched on again. The page
  *CoursePulse operations* shows how many notices wait. Sites that never used Kafka or an external store keep none.
- The export of personal data was incomplete for teachers. It now contains the results of drafts, how much of them was
  changed, and the check-ins they sent, without the name of the learner.

## 1.0.5 (2026-12-26)

- Activity counts and engagement alerts are part of course backups with user data. A restore links the counts to the restored activities and adds nothing twice. Events that wait for delivery and the log of AI calls stay out.
- The privacy registry of Moodle shows all descriptions of the plugin. Seven texts were missing, which stopped the page with debugging switched on.
- Messages about unreadable questions, rubrics, distractors and analytics questions can be translated.

## 1.0.4 (2026-12-25)

- Engagement figures count learners only. Clicks of teachers were included before, so that more than 100 % could be active.
- The audit log opens on Moodle 5.3 with debugging switched on.
- Questions, messages and answers with text such as "p<0.05" are accepted and shown in full.
- Answers of a model that hold a list where text belongs no longer appear as "Array", and every failure of a model ends the request with a message.
- Questions about many courses need fewer database queries.
- Names with characters such as `&` are shown correctly, and the question field uses the available width.

## 1.0.3 (2026-12-25)

Privacy release.

- Everybody has to accept the AI usage policy of Moodle before their first AI request, in the AI studio, the tutor, check-in drafts and analytics questions. The page shows the policy and continues after the acceptance. People who have already accepted it elsewhere in Moodle are not asked again.
- This applies to a configured endpoint and to the Moodle AI provider. Neither had such a check: the AI subsystem of Moodle leaves it to the plugin that sends the request.
- Drafts that wait in the background are not sent when the acceptance is missing.
- The mock backend sends nothing and needs no acceptance, unless a real backend is set as fallback.
- Dialogues and notices open above the drawer with the check-in message, no longer behind it.

## 1.0.2 (2026-12-23)

Privacy and security release. Updating is recommended for every site.

- Names of people are replaced in analytics questions in plain language, like in all other prompts. In questions about a category or the whole site, names that belong to an account of the site are recognised.
- The upgrade deletes cached analytics questions, because they could contain names.
- The tutor compares its reply with the right answers of lesson questions the learner has not solved yet, and shows a neutral text instead of a reply that contains one. The check existed, but received no answers to compare with.
- Analytics questions about one total figure work on PostgreSQL. They ended with a database error.
- The check looks for whole words, so an answer such as "cell" no longer blocks "cellular".

## 1.0.1 (2026-12-23)

Security release. Updating is recommended for every site.

- Separate groups: teachers without access to all groups see dashboard figures, quiz statistics, plain-language answers and engagement alerts of their own groups only, and can draft, send or dismiss messages only for learners in those groups.
- Distractor repair needs the right to edit the question in its own question bank.
- The tutor no longer uses text a learner cannot see yet: the description and task of an assignment that has not opened, rubrics that are hidden or unfinished, and lesson pages the learner has not completed.
- The tutor repeats names as the learner typed them and does not complete them to the full name.
- When the AI backend fails, users see a general message without server details. Administrators find the state of the backend on the Operations page.
- Quiz statistics need the quiz report capability. Hidden activities no longer appear for people who cannot see them.
- A check-in message that was sent or dismissed cannot be reopened by drafting it again.
- Background drafts check the person's capabilities again when they run.
- Event counts are hidden below the minimum group size, like the number of active learners.
- Plain-language analytics needs the capability to use AI.
- Data requests for deletion also reach external stores and Kafka, and remove check-in drafts about the person.
- The operations, audit and institution pages can be opened with their own capability, without site configuration.
- Check-in messages are delivered now. Moodle refused them, but the alert was marked as sent.
- Fixed a developer notice when personal data was replaced in prompts.

## 1.0.0 (2026-12-12)

First release.

- AIBridge: router with scrubbing, pedagogical modes, semantic cache, tiering, fallback and audit; OpenAI-compatible, core AI and mock backends; repair parsers for JSON, GIFT, Moodle XML, rubrics and distractors; AI studio; tutor; background jobs; AI disclosure log; optional browser models.
- CoursePulse: outbox capture, cubes, dashboards (heatmap, friction, psychometrics, attribution), engagement alerts with check-in messages, institutional funnels, plain-language analytics with a validated query spec, Kafka streaming, xAPI and Caliper, TimescaleDB, ClickHouse and MongoDB drivers, dead-letter queue, Parquet log archive to moodledata or S3.
- Privacy: pseudonyms outside Moodle, k-anonymity, Laplace noise, erasure cascade with tombstones, full privacy provider, retention settings.

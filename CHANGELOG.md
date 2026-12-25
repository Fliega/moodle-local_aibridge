<!-- Copyright 2026 Fliega (https://github.com/Fliega). GNU GPL v3 or later. -->
# Changelog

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

# Listing for the Moodle plugins directory

## Name

AIBridge and CoursePulse: AI tutor and learning analytics

## Short summary

Connect Moodle 5.0 to 5.3 to a local LLM such as Ollama or to the Moodle AI subsystem. Teachers draft quiz questions and rubrics, students can ask an AI tutor, and course dashboards show learning analytics.

## Description

Many institutions want to try language models in teaching, but do not want course texts and student names to end up with a provider they did not choose. At the same time, teachers ask which activities cause trouble and which students have gone quiet. This plugin deals with both tasks and contains two parts that can be used separately.

### AIBridge: language models under your control

An administrator decides where requests go: to an OpenAI-compatible endpoint, for example Ollama, vLLM, llama.cpp or LM Studio on your own server, or to the provider set up under Site administration > AI.

- In the AI studio, teachers create drafts of multiple-choice questions, rubrics and summaries from a page, book, lesson, PDF, forum, assignment or pasted text. They edit a draft before they import it into the question bank or save it as a rubric.
- The tutor answers students with a guiding question or one hint. It can appear on pages, books, lessons, files, assignments and labels, never in quizzes, and is switched off after installation.
- Each call is recorded in the AI disclosure log with purpose, model, duration and token count, but without the prompt or the answer.

### CoursePulse: figures from the course

- Activity by weekday and hour, effort compared with success for each activity, and use of materials
- Quiz item analysis with facility, discrimination, Cronbach's alpha and distractor efficiency
- Alerts when a student is much less active than usual, with a check-in message that the teacher edits and sends
- Reports for managers on course categories and on progress through a sequence of courses

The dashboards need no language model. They read from the Moodle database. Sites with a data platform can also send events to Kafka, TimescaleDB, ClickHouse or MongoDB as xAPI or Caliper statements.

### Default permissions

Editing teachers and managers can use the AI studio. Non-editing teachers can open the course dashboard and send check-in messages, but cannot create content. Students only get the tutor, if it is enabled. Category reports, operations pages and the disclosure log are for managers. In courses with separate groups, teachers without access to all groups see figures and alerts of their own groups.

### What is sent, and what stays

A prompt contains the selected course text, the topic or the question of the student. A draft check-in message also uses activity figures and missed deadlines. Names of course participants, email addresses, phone numbers and IP addresses are replaced by tokens first. This filter works with patterns and participant lists, so it can miss unusual formats and names of other people. With a model on your own server, the text stays there. With a hosted service it leaves your institution.

Before the first request, each person has to accept the AI usage policy of Moodle. This applies to a directly configured endpoint as well as to the Moodle AI provider.

### Data protection

The plugin stores hourly activity counts per student, alerts, message drafts, AI jobs and the disclosure log. External stores receive pseudonyms, which are still personal data under the GDPR. Figures based on fewer than five students are hidden by default. Data can be exported and deleted through the Moodle Privacy API. Log archives in Parquet format are off by default. If you use them, set a retention period, because without one they are kept and a deletion request does not reach them.

### First steps

1. Install the plugin. It starts to collect course activity at once, so decide beforehand whether you want this. The switch is on the page CoursePulse capture and streaming.
2. Go to Site administration > Plugins > Local plugins > AIBridge and CoursePulse and open the page AI backend. Until you choose another backend, a mock returns fixed test answers.
3. Enter the endpoint and model names, and add a server in your own network to the allowed hosts.
4. Open CoursePulse operations and read the health check.
5. In a course, open AI studio or CoursePulse from the course navigation.

### Limits to know about

- Models make mistakes. Every draft needs a review by a teacher, and the tutor can give wrong or too revealing hints.
- Alerts compare activity counts. They do not explain why a student is absent and predict nothing.
- Scanned PDF files without a text layer cannot be used as a source.
- Drafts are generated in the background, so cron has to run every minute.
- Kafka, MongoDB and TimescaleDB need additional PHP extensions.
- Course backups with user data contain activity counts and alerts, but not the log of AI calls or AI drafts.

## Tags

AI tutor, local LLM, Ollama, learning analytics, question generator, rubric, quiz item analysis, student engagement

## Links

- Source code: https://github.com/Fliega/moodle-local_aibridge
- Documentation: https://github.com/Fliega/moodle-local_aibridge#readme
- Issue tracker: https://github.com/Fliega/moodle-local_aibridge/issues

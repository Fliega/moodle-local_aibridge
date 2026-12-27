# AIBridge and CoursePulse for Moodle

A local plugin that connects Moodle to self-hosted language models or the AI subsystem of Moodle, and provides learning
analytics for courses and institutions. Both parts share one privacy layer.

[![CI](https://github.com/Fliega/moodle-local_aibridge/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-local_aibridge/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-local_aibridge?include_prereleases&label=release)](https://github.com/Fliega/moodle-local_aibridge/releases)
![Moodle 5.0 to 5.3](https://img.shields.io/badge/Moodle-5.0%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Installation](#installation) ·
[Architecture and privacy](docs/ARCHITECTURE_AND_PRIVACY.md) · [Docker setup](docs/docker-setup.md) ·
[Changelog](CHANGELOG.md) · [Support](SUPPORT.md)

![Course dashboard with activity heatmap, engagement alerts, friction matrix and quiz item analysis](docs/screenshots/dashboard.png)

## Overview

**AIBridge** sends requests to a language model that the institution chooses: an OpenAI-compatible endpoint such as
Ollama, vLLM, llama.cpp or LM Studio, or a provider configured in the AI subsystem of Moodle. Teachers draft quiz
questions, rubrics and check-in messages, and learners can use a tutor that asks guiding questions. Recognised names and
contact details are replaced by tokens before a prompt leaves Moodle and put back afterwards.

**CoursePulse** turns Moodle events into course dashboards and institutional reports about activity, quiz items,
engagement and the progress of cohorts through a sequence of courses. Dashboards read from the Moodle database. Events can
also be sent to Kafka, TimescaleDB, ClickHouse or MongoDB, and old log rows can be archived as Parquet files.

> **Note:** Test the plugin on a staging site first, check it against the data protection rules of the institution (for
> example GDPR, Swiss FADP or FERPA) and keep backups.

## Features

### AIBridge

- **AI studio:** drafts of multiple-choice questions (Moodle XML or GIFT), rubrics and summaries from pasted text or from a
  page, book, lesson, PDF, forum or assignment. Teachers review and edit a draft before they import or attach it
- **Tutor:** guiding questions or a single hint on pages, books, lessons, files, assignments and labels, never in quizzes.
  Off by default
- **Output checks:** a tutor reply without a question is replaced, hints are cut to two sentences, and invalid JSON, GIFT
  or Moodle XML is repaired and validated
- **Request routing:** rate limit, replacement of personal data, cache, a fast and a large model, and a fallback backend
- **Cache:** identical prompts, and tutor questions with the same meaning about the same page, are answered without another
  model call. Personal drafts are not cached
- **AI disclosure log:** purpose, model, duration, tokens and edit ratio of every call, without prompts and answers
- **Mock backend:** fixed answers for tests and demonstrations without a model
- **Browser models:** optional embedding models in the browser through WebGPU, loaded from the Moodle site. Off by default

### CoursePulse

- **Course dashboard:** activity by weekday and hour, effort against success per activity, and use of resources, filtered
  by period, activity type and group
- **Quiz item analysis:** facility, discrimination, Cronbach's alpha, standard error of measurement and distractor
  efficiency, with proposals of the model for better distractors
- **Engagement alerts:** comparison of each learner with their own usual activity. Teachers edit and send a check-in
  message or dismiss the alert
- **Institutional reports:** course overview per category and progress through a sequence of courses
- **Questions in plain language:** the model turns a question into a query specification that is checked against an allow
  list. Model output is never executed as SQL
- **Event delivery:** outbox with retries, a dead-letter queue with replay, and xAPI or Caliper 1.2 statements
- **Log archive:** pseudonymous Parquet files in the Moodle data directory or an S3-compatible bucket

## Screenshots

The images show the interface with invented data.

**AI studio with a draft for review**

![AI studio with a generated draft and its source](docs/screenshots/studio.png)

| Quiz item analysis | Course sequence | Operations |
| --- | --- | --- |
| ![Quiz item analysis with proposals for distractors](docs/screenshots/psychometrics.png) | ![Institutional report about a sequence of courses](docs/screenshots/institution.png) | ![Operations page with health check, dead-letter queue and archives](docs/screenshots/operations.png) |


## Compatibility

| | |
| --- | --- |
| Component | `local_aibridge` |
| Install path | `local/aibridge` |
| Moodle | 5.0 to 5.3 LTS |
| PHP | 8.2 or later, as required by the Moodle release |
| Databases | PostgreSQL and MariaDB (tested), MySQL |
| Release | 1.0.6 (stable) |
| Dependencies | None for the analytics. AI features need an OpenAI-compatible endpoint or a configured Moodle AI provider. |

Optional PHP extensions: `rdkafka` (Kafka), `pdo_pgsql` (TimescaleDB) and `mongodb` (MongoDB). ClickHouse and S3 are
accessed over HTTP. A feature whose extension is missing is reported as unavailable on the health page.

## Quality

Version 1.0.6, 26 and 27 December 2026:

| What | How much |
| --- | --- |
| Unit tests | 71 tests with 423 checks on Moodle 5.3 (PostgreSQL and MariaDB) |
| Browser tests | 9 scenarios in Chrome on Moodle 5.3, with accessibility checks |
| Size | One course with 300 learners and 92,910 events; figures compared with separate database counts |
| Local models | qwen2.5 with 7 billion parameters for tutor, drafts and questions about figures; 32 billion for a summary |
| Failures | Backend stopped, hanging, answering with an error, empty, or with invalid or malicious text |
| Deletion | Accounts deleted while the external store was on, off, or CoursePulse was off, with a small server in place of ClickHouse |
| Rights | Every page as learner, tutor of one group, tutor without a group, teacher, manager and administrator |

Not tested: paid AI services, Kafka, TimescaleDB, MongoDB, a running ClickHouse server, S3, other browsers than Chrome and
real phones. These figures do not replace a trial on your own site. The [test plan](docs/TEST_PLAN.md) has all cases, the test
data and the measured times.

## Installation

1. Download the ZIP file from the [releases page](https://github.com/Fliega/moodle-local_aibridge/releases) and upload it
   under *Site administration > Plugins > Install plugins*. Alternatively, copy the plugin to `local/aibridge`
   (`public/local/aibridge` in Moodle 5.1 and later).
2. Open *Site administration > Notifications*, or run `php admin/cli/upgrade.php`.
3. Go through the settings pages in their order.
4. Check the *Health* section under *CoursePulse operations*. Each line links to the setting concerned.

The capture of events for CoursePulse is active after the installation. The AI backend is set to the mock backend until
another one is chosen.

Uninstalling removes the tables, settings, tasks and the archive folder in the Moodle data directory. Data in external
stores, Kafka or S3 has to be removed with the tools of those systems.

## Configuration

*Site administration > Plugins > Local plugins > AIBridge and CoursePulse*

| Page | Important settings and defaults |
| --- | --- |
| 1. AI backend | Backend (mock), fallback backend (none), endpoint, fast and large model, allowed hosts, 30 calls per person and hour, cache (on), tutor (off) |
| 2. Privacy | Replacement of personal data (on), further patterns and profile fields, minimum group size (5), Laplace noise (off), retention of the AI disclosure log (730 days) |
| 3. CoursePulse capture and streaming | Capture (on), components, retries (6), statement format (xAPI), Kafka (off) |
| 4. Storage | Storage driver (Moodle database only), retention of hourly aggregates (400 days) |
| 5. Log archive | Archive (off), minimum age (90 days), location, deletion of archived log rows (off) |
| 6. Analytics and browser AI | Alert threshold (2.0 standard deviations), course sequences, pass threshold (50 %), browser models (off) |

A model server on the same host or in a private network has to be entered under *Allowed hosts*, because Moodle blocks
such addresses by default. Kafka topics are created by an operator with the commands shown on the operations page.

## Capabilities

| Capability | Context | Default roles | Purpose |
| --- | --- | --- | --- |
| `local/aibridge:useai` | Course | Student, teacher, editing teacher, manager | Tutor, questions in plain language, check-in drafts |
| `local/aibridge:generatecontent` | Course | Editing teacher, manager | AI studio, proposals for distractors |
| `local/aibridge:viewcoursedashboard` | Course | Teacher, editing teacher, manager | Course dashboard. Quiz figures also need `mod/quiz:viewreports` |
| `local/aibridge:sendnudges` | Course | Teacher, editing teacher, manager | Draft and send check-in messages |
| `local/aibridge:viewinstitutionaldata` | Category | Manager | Institutional reports |
| `local/aibridge:managedlq` | System | Manager | Operations pages, dead-letter queue |
| `local/aibridge:configure` | System | Manager | AI disclosure log. The settings pages need `moodle/site:config` |

In courses with separate groups, users without `moodle/site:accessallgroups` see figures and alerts of their own groups
only.

## Web services

The functions are AJAX functions for the pages of the plugin and need a login session.

| Function | Purpose |
| --- | --- |
| `local_aibridge_generate_content` | Queue a draft; returns the id of the job |
| `local_aibridge_get_job` | State and result of an own job |
| `local_aibridge_ask_tutor` | Answer of the tutor |
| `local_aibridge_query_analytics` | Data for one part of the dashboard |
| `local_aibridge_nl_query` | Analytics question in plain language; returns the checked specification and the result |
| `local_aibridge_draft_nudge` | Queue a check-in draft for an alert |
| `local_aibridge_send_nudge` | Send the reviewed message or dismiss the alert |
| `local_aibridge_replay_dlq` | Replay or delete events in the dead-letter queue |

## Security and privacy

- **Data sent to the model:** the prompt with the selected course text, the topic or the question of the learner. For
  check-in drafts it also contains activity figures and missed deadlines. Names of enrolled people, email addresses, ID
  numbers, IP addresses, phone numbers with an international prefix and configured fields are replaced by tokens.
  Analytics questions about a category or the site are searched for names of accounts on the site.
- **Where the data goes:** to the configured endpoint or the Moodle AI provider. With a hosted service, prompts leave the
  infrastructure of the institution. With a self-hosted model they do not.
- **AI policy:** before the first request, everybody has to accept the AI usage policy of Moodle, with a configured endpoint
  as well as with the Moodle AI provider. The acceptance counts for the whole site and is stored by Moodle, which has a
  report for it. The mock backend sends nothing and needs no acceptance.
- **Data sent to external stores:** pseudonyms instead of user ids, names or IP addresses. Pseudonymous data remains
  personal data.
- Figures based on fewer learners than the minimum group size are hidden.
- When a course or an activity is deleted, its hourly figures, disclosure log, alerts and finished jobs stay until their
  retention period ends. They are deleted or made anonymous earlier when a person is deleted
  or asks for it. A course reset does not delete them either.
- The Privacy API is implemented for export and deletion. Deletion requests are also passed to Kafka or the external store.
  If these are switched off at that moment, the request waits and is passed on when they are switched on again.
  Existing Parquet archives are deleted only at the end of their retention period; by default they are kept.

[Architecture and privacy](docs/ARCHITECTURE_AND_PRIVACY.md) describes data flows, stored fields and definitions of the
figures.

## Known limitations

- The replacement of personal data depends on patterns and the list of enrolled people. Names of other people and unusual
  formats are not recognised. In analytics questions about a category or the site, a single name written in lower case or
  at the start of the question is not recognised either. Additional patterns can be configured.
- Model output can be wrong, so drafts have to be reviewed. The tutor is instructed not to give solutions. In
  lessons, its replies are also compared with the right answers of short answer, multiple choice and numerical questions the
  learner has not solved yet. A reply that contains such an answer is replaced, also when it is an ordinary term.
  A paraphrased solution, and solutions in other activities, are not recognised.
- The rubric evaluator exists as a mode, but there is no page for grading drafts of individual submissions.
- Kafka topics cannot be created by the plugin, because the PHP extension has no administration interface.
- The rate limit is approximate on sites with several web nodes and no shared application cache.
- Use of resources is descriptive. Learners who open more material often have better results for other reasons.
- Scanned PDF files contain no text and cannot be used as a source.
- Log rows that are written later into days already archived stay in the database.
- Course backups with user data contain activity counts and alerts. The log of AI calls, AI drafts and events that wait for delivery are not included.

## Roadmap

- Grading drafts based on a rubric, shown beside the assignment grader
- Tutor in the Moodle app
- Consumer service that writes Kafka topics to the stores and Parquet
- Report builder data sources for the aggregates
- Option to exclude a course from CoursePulse

## Support and contributing

- Questions, bug reports and feature requests: [SUPPORT.md](SUPPORT.md)
- Security problems: [SECURITY.md](SECURITY.md)
- Development and pull requests: [CONTRIBUTING.md](CONTRIBUTING.md)
- Version history: [CHANGELOG.md](CHANGELOG.md)

## License

Copyright 2026 [Fliega](https://github.com/Fliega). Licensed under the [GNU General Public License v3 or later](LICENSE).
Provided without warranty; use at your own risk.

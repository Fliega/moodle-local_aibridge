<!-- Copyright 2026 Fliega (https://github.com/Fliega). GNU GPL v3 or later. -->
# AIBridge and CoursePulse

Private AI assistance and learning analytics for Moodle, run on your own infrastructure.

![Moodle 5.0 to 5.3](https://img.shields.io/badge/Moodle-5.0%20to%205.3-f98012)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)
[![Moodle Plugin CI](https://github.com/Fliega/moodle-local_aibridge/actions/workflows/ci.yml/badge.svg)](https://github.com/Fliega/moodle-local_aibridge/actions/workflows/ci.yml)
![License GPL v3](https://img.shields.io/badge/license-GPL%20v3-blue)

> **Use at your own risk.** Try the plugin on a staging site first, check it against your institution's data protection rules (GDPR, Swiss FADP, FERPA) and keep backups.

`local_aibridge` has two parts that share one privacy layer:

- **AIBridge** connects Moodle to language models you host yourself (Ollama, vLLM, llama.cpp, LM Studio or anything OpenAI-compatible) or to Moodle's own AI subsystem. Teachers draft quiz questions, rubrics and check-in messages; learners can get a tutor that guides instead of answering. Names and contact details are replaced by tokens before a prompt leaves Moodle, and put back afterwards.
- **CoursePulse** turns Moodle's event stream into course dashboards and institutional reports: when learners work, where they struggle, which quiz items do not measure anything, who suddenly went quiet, and how cohorts move through a sequence of courses. Events can also flow to Kafka, TimescaleDB, ClickHouse or MongoDB, and old log rows can be archived to Parquet.

It is meant for universities and large schools that want this kind of tooling without sending learner data to a third party.

## Features

### AIBridge

- **One router for every model call.** Rate limit, personal-data scrubbing, pedagogical mode, cache, fast or large model tier, fallback backend, output checks, audit and event, in that order and nowhere else.
- **Backends.** Any OpenAI-compatible endpoint, Moodle's core AI providers, or the built-in mock backend that answers deterministically for demos and tests.
- **Personal data never reaches the model.** Course participants' names (with aliases), e-mail addresses, phone numbers, IP addresses, chosen profile fields and your own patterns become `[STUDENT_1]`, `[EMAIL_2]` and so on.
- **Output repair for small models.** Broken JSON, GIFT and Moodle XML from 3B to 8B models are repaired and validated before anyone sees them: missing braces, smart quotes, trailing commas, duplicate options, fractions that do not add up.
- **AI studio for teachers.** Draft multiple-choice questions (Moodle XML or GIFT), rubrics and summaries from pasted text or from a page, book, lesson, PDF, forum or assignment of the course. Review, edit and import into the question bank or attach the rubric to an assignment.
- **Pedagogical modes.** Socratic tutor, hint only, rubric evaluator, citation-strict. Each comes with an output check: a tutor answer that gives the solution away is replaced, not shown.
- **Semantic cache.** Identical and near-identical prompts are served from MUC or by embedding similarity, so a lecture hall asking the same question costs one model call.
- **Background jobs.** Long generations run as ad hoc tasks; the page polls for the result.
- **AI disclosure log.** Every call is recorded with purpose, model, latency, tokens, redactions and how much of the draft the teacher changed before saving. No prompts or answers are stored in it.
- **Browser models (optional).** An admin-hosted Transformers.js build can run small embedding models in the learner's browser with WebGPU. Off by default; nothing is loaded from a CDN.

### CoursePulse

- **Capture without slowing pages.** Events are buffered during the request and written with one insert at the end, into a transactional outbox.
- **Dashboards from aggregated cubes.** Activity by weekday and hour, a friction matrix (effort against completion or grade per activity), quiz psychometrics and resource attribution, filtered by period, activity type and group.
- **Quiz psychometrics.** Facility, discrimination (upper and lower 27 %), Cronbach's alpha, standard error of measurement and distractor efficiency, with a button that asks the model for better distractors.
- **Engagement alerts.** Each learner is compared with their own EWMA baseline; a sharp drop raises an alert. Teachers draft a check-in message with AI, edit it and send it, or dismiss the alert.
- **Institutional reports.** Course overview per category and curriculum funnels such as MATH-101 → PHYS-102 → MECH-201.
- **Ask in plain language.** Questions are turned into a JSON query spec that is checked against an allow-list and run on the cubes. Model output is never executed as SQL.
- **Privacy by design.** k-anonymity (default k = 5) on every aggregate shown, optional Laplace noise, pseudonyms instead of user ids in everything that leaves Moodle, and a tombstone cascade when a user is deleted.
- **Streaming and storage.** Kafka topics per site (`aibridge_cp_events_highfreq`, `events_critical`, `events_xapi`, `tombstones`, `dlq`), xAPI 1.0.3 or Caliper 1.2 statements, and drivers for TimescaleDB, ClickHouse and MongoDB. Without Kafka the dispatcher writes to the store directly.
- **Reliable delivery.** Exponential backoff, a dead-letter queue with replay and discard, and a message to the people who manage it.
- **Log archive.** Standard log days older than a threshold are written to pseudonymous Parquet files in moodledata or an S3-compatible bucket, checked by checksum and, if you want, removed from the database.

## Use cases

- A biology lecturer turns the lab manual into twenty draft questions, keeps fourteen, rewrites three and imports them; the disclosure log shows a 21 % edit ratio.
- A computer science course finds an item with D = 0.08 whose two distractors nobody chooses, and replaces them with AI proposals based on common misconceptions.
- A tutor sees that four learners went quiet after week five and sends each a short personal message before the first deadline is missed.
- A dean compares pass rates along the engineering prerequisite chain without seeing a single learner's name.
- An IT department moves three years of standard log into Parquet on MinIO and shrinks the database by 70 %.

## Screenshots

Course dashboard with activity heatmap, friction matrix and engagement alerts:

![CoursePulse course dashboard](docs/screenshots/dashboard.png)

Quiz psychometrics with distractor repair:

![Quiz psychometrics](docs/screenshots/psychometrics.png)

AI studio with a reviewed draft:

![AI studio](docs/screenshots/studio.png)

Institutional curriculum funnel:

![Curriculum funnel](docs/screenshots/institution.png)

Operations: health check, dead-letter queue, Kafka topics and archives:

![Operations](docs/screenshots/operations.png)

More scenarios with sample payloads: [docs/SHOWCASE_MOCKUPS.md](docs/SHOWCASE_MOCKUPS.md). Data flows, privacy guarantees and schemas: [docs/ARCHITECTURE_AND_PRIVACY.md](docs/ARCHITECTURE_AND_PRIVACY.md).

## Requirements

- Moodle 5.0 to 5.3 (`$plugin->requires = 2025041400`), PHP 8.2 or later.
- PostgreSQL, MariaDB or MySQL.
- For AI features: an OpenAI-compatible endpoint (for example Ollama with `qwen2.5:3b` and `llama3.1:8b`) or a configured Moodle AI provider. The mock backend works without either.
- Optional, only for the matching feature: `ext-rdkafka` (Kafka), `ext-pdo_pgsql` (TimescaleDB), `ext-mongodb` (MongoDB). ClickHouse and S3 use HTTP and need no extension. Without an extension the feature reports itself as unavailable on the health page and everything else keeps working.

## Installation

1. Copy the plugin to `local/aibridge` (Moodle 5.0) or `public/local/aibridge` (Moodle 5.1 and later).
2. Run `php admin/cli/upgrade.php` or visit Site administration > Notifications.
3. Open Site administration > Plugins > Local plugins > AIBridge and CoursePulse and go through the pages in order: AI backend, Privacy, CoursePulse capture, Storage, Lakehouse, Analytics.
4. Check Site administration > Plugins > Local plugins > AIBridge and CoursePulse > CoursePulse operations > Health. Every line has a Settings button when something is missing.

If your model server runs on the same host or in a private network, add it under **Allowed AI hosts**; Moodle's blocked hosts list would otherwise refuse it.

### Five-minute Docker quickstart

For a local trial next to an existing Moodle development site (for example [moodle-docker](https://github.com/moodlehq/moodle-docker)):

```yaml
# compose.aibridge.yml
services:
  ollama:
    image: ollama/ollama:latest
    ports: ["11434:11434"]
    volumes: ["ollama:/root/.ollama"]
  redpanda:
    image: redpandadata/redpanda:latest
    command: ["redpanda", "start", "--overprovisioned", "--smp", "1", "--memory", "1G",
              "--kafka-addr", "PLAINTEXT://0.0.0.0:9092", "--advertise-kafka-addr", "PLAINTEXT://redpanda:9092"]
    ports: ["9092:9092"]
  clickhouse:
    image: clickhouse/clickhouse-server:latest
    ports: ["8123:8123"]
    environment:
      CLICKHOUSE_USER: coursepulse
      CLICKHOUSE_PASSWORD: change-me
  minio:
    image: minio/minio:latest
    command: ["server", "/data", "--console-address", ":9001"]
    ports: ["9000:9000", "9001:9001"]
volumes:
  ollama: {}
```

```sh
docker compose -f compose.aibridge.yml up -d
docker compose -f compose.aibridge.yml exec ollama ollama pull qwen2.5:3b
docker compose -f compose.aibridge.yml exec ollama ollama pull llama3.1:8b
docker compose -f compose.aibridge.yml exec ollama ollama pull nomic-embed-text
```

Then in the plugin settings: backend **OpenAI-compatible**, endpoint `http://ollama:11434` (add `ollama:11434` to Allowed AI hosts), storage driver **ClickHouse** with `http://clickhouse:8123`, and, if your PHP image has `ext-rdkafka`, Kafka brokers `redpanda:9092`. The operations page shows the commands that create the Kafka topics.

### Uninstalling

Site administration > Plugins > Plugins overview > Uninstall. The plugin's tables, settings, caches, tasks and the archive folder in moodledata are removed. Data you sent to external stores, Kafka or S3 stays there and has to be removed with those systems' tools.

## Capabilities

| Capability | Context | Default roles | Allows |
|---|---|---|---|
| `local/aibridge:useai` | Course | Student, teacher, editing teacher, manager | Use the AI tutor, plain-language analytics and check-in drafts |
| `local/aibridge:generatecontent` | Course | Editing teacher, manager | Use the AI studio, repair distractors |
| `local/aibridge:viewcoursedashboard` | Course | Teacher, editing teacher, manager | See the CoursePulse dashboard. Quiz statistics also need `mod/quiz:viewreports` |
| `local/aibridge:sendnudges` | Course | Teacher, editing teacher, manager | Draft and send check-in messages |
| `local/aibridge:viewinstitutionaldata` | Category | Manager | Institutional reports and funnels |
| `local/aibridge:managedlq` | System | Manager | Operations pages, dead-letter queue |
| `local/aibridge:configure` | System | Manager | AI disclosure log. The settings pages need `moodle/site:config` |

In courses with separate groups, people without `moodle/site:accessallgroups` see figures and alerts of their own groups only.

## Web services

All functions are AJAX functions for the plugin's own pages and require a logged-in session.

| Function | Purpose |
|---|---|
| `local_aibridge_generate_content` | Queue a draft: `courseid`, `purpose` (quiz_xml, gift, rubric, distractors, summary), optional `cmid`, `text`, `topic`, `count`, `questionid`, `weak`. Returns `jobid`. |
| `local_aibridge_get_job` | State and result of one of your jobs: `jobid`. |
| `local_aibridge_query_analytics` | Data for a dashboard widget: `courseid`, `widget`, optional `days`, `type`, `groupid`, `quizid`. |
| `local_aibridge_nl_query` | Plain-language analytics question: returns the validated spec and k-anonymous rows. |
| `local_aibridge_draft_nudge` | Queue a check-in draft for an alert. |
| `local_aibridge_send_nudge` | Send the reviewed message, or dismiss the alert. |
| `local_aibridge_ask_tutor` | Tutor or hint answer in the configured mode. |
| `local_aibridge_replay_dlq` | Replay or delete dead-letter events. |

Errors come back as standard Moodle exceptions, for example `errorratelimit` when the hourly AI limit is reached.

## Privacy

- Prompts are scrubbed before they leave Moodle; answers are rehydrated inside Moodle.
- External stores, Kafka and Parquet archives receive pseudonyms (HMAC of the user id with a site secret), never ids, names or IP addresses.
- Every aggregate shown is suppressed below k learners; optional Laplace noise.
- Deleting a user removes their cubes, outbox rows, alerts and jobs, anonymises their audit entries and sends a tombstone to Kafka or the store. A deletion through Moodle's data requests does the same for the approved contexts; the external store then forgets the person completely.
- The privacy provider exports and deletes all plugin data and declares the AI backend and analytics stores as external locations.
- Events are logged for AI calls, saved drafts, alerts, messages, dashboard and report views, archives, purges, dead-letter actions and erasures.

Details: [docs/ARCHITECTURE_AND_PRIVACY.md](docs/ARCHITECTURE_AND_PRIVACY.md).

## Compared with other approaches

| | AIBridge and CoursePulse | Cloud AI plugin | Kafka-to-Grafana pipeline |
|---|---|---|---|
| Models | Self-hosted or Moodle AI | Vendor cloud | – |
| Personal data in prompts | Tokens only | Usually sent | – |
| Output repair for small models | Yes | Rarely needed | – |
| Dashboards inside Moodle | Yes, per course and category | No | External |
| k-anonymity and erasure cascade | Yes | – | Manual |
| Works without Kafka | Yes, direct mode | – | No |

## Known limitations

- Rubric-based grading drafts for individual submissions are not part of this release; the rubric evaluator mode exists in the router but has no grading screen yet.
- Kafka topics are created by an operator with the commands shown on the operations page; the PHP Kafka extension has no admin API.
- The rate limit is per web node cache and approximate on multi-node sites without a shared application cache.
- Resource attribution is descriptive: learners who open more material also tend to be stronger.
- Scanned PDFs contain no text and give no source.
- Late log rows written into days that are already archived stay in the database.

## Roadmap

- Grading drafts with the rubric evaluator, shown beside the assignment grader.
- Moodle App support for the tutor.
- Consumer service that writes Kafka topics into the stores and Parquet.
- Report builder data sources for the cubes.
- Per-course opt-out of CoursePulse capture.

## License

GNU GPL v3 or later. © 2026 [Fliega](https://github.com/Fliega).

Use at your own risk.

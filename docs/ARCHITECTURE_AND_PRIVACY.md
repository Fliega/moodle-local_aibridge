<!-- Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later. -->
# Architecture and privacy

This document describes how data moves through `local_aibridge`, what is stored where, and which protection measures apply. It is written for data protection officers, system administrators and developers.

## 1. AI requests

```
teacher / learner page
        │  AJAX (session, capability, sesskey)
        ▼
external function ──► jobs (ad hoc task, for drafts)        ask_tutor (synchronous)
        │                                                    │
        └──────────────────────► router::run() ◄─────────────┘
                                   1 acceptance of the AI usage policy of Moodle
                                   2 rate limit (per user and hour)
                                   3 scrubber: names, e-mails, phones, IPs, fields, patterns → tokens
                                   4 pedagogical mode: system prompt
                                   5 cache: exact (MUC) then semantic (embeddings, cosine ≥ 0.92)
                                   6 model by tier: fast / large
                                   7 backend, then fallback backend
                                   8 mode check on the output (tutor question, hint length, citations)
                                   9 rehydrate tokens
                                   10 audit row + ai_content_generated event
```

- **AI usage policy.** With every backend except the mock, a person has to accept the policy of Moodle once before a request is sent, for a configured endpoint as well as for the Moodle AI provider. The page shows the policy when the acceptance is missing. Background drafts check it again when they run. Moodle stores the acceptance.
- **What the model sees.** The scrubbed prompt only, as long as the setting *scrubber* is on. The scrubber knows the participants of the course (students and staff), their aliases (first name, last name, "Ms Müller"), e-mail addresses and ID numbers, plus configurable profile fields and regular expressions. Names without spaces, as in Chinese, Japanese and Korean, are found inside of a sentence as well. Latin names under three letters stay, and names of three letters are replaced only with a capital letter, because they are ordinary words otherwise. People who have left the course are not known any more. Each person gets one token for the whole request, so the model can still refer to them consistently. Analytics questions about a category or the whole site have no participants, so names in the question that belong to an account of the site are recognised instead.
- **What comes back.** Tokens in the answer are replaced inside Moodle. In answers for teachers, an alias comes back as the full name. In answers of the tutor, names come back as the learner typed them.
- **Cache.** Only scrubbed prompts and answers are cached, keyed by purpose, mode, model, context and the normalised prompt. Personal drafts (check-in messages) are never cached. The entries carry no person, so an export or a deletion for one person cannot find them; they end with the retention period, or when the data of their context is deleted through the privacy tools.
- **Network.** Requests go through `\core\http_client` with Moodle's blocked hosts and ports. Cloud metadata addresses are always blocked. Private model servers must be listed under Allowed hosts. Timeouts and an 8 MB response cap apply. Error messages are stripped of credentials before they are logged.

### AI disclosure log (`local_aibridge_audit`)

| Field | Content |
|---|---|
| userid | Person who asked (0 for automatic work) |
| contextid, purpose, mode | Where and why |
| provider, model | Which backend answered |
| prompthash | SHA-256 of the scrubbed prompt, for cache analysis |
| cached, redactions, latencyms, tokensin, tokensout, status | Call metrics |
| editratio, timesaved | Share of the draft the teacher changed before saving |

Prompts and answers are not stored in the log.

## 2. CoursePulse event flow

```
Moodle event ──► observer (buffer, one bulk insert at request end)
                        │
                        ▼
               local_aibridge_outbox  (pending)
                        │  dispatch_outbox task, every minute, under a lock
                        ├─► aggregate into local_aibridge_metrics  ─┐ one transaction
                        │   mark rows retry                        ─┘
                        ▼
                  deliver
                   ├─ Kafka on:   aibridge_cp_events_highfreq / events_critical  (raw, pseudonymous)
                   │              aibridge_cp_events_xapi                         (xAPI or Caliper)
                   │              aibridge_cp_tombstones                          (erasures, compacted)
                   ├─ Kafka off:  storage driver (TimescaleDB, ClickHouse, MongoDB)  "direct mode"
                   └─ moodle_sql: cubes only
                        │
                  success → sent        failure → retry after 1, 2, 4 … 60 min → dlq after N tries
```

- Events of `local_aibridge` itself and anonymous events are never captured.
- `other` is reduced to numbers and flags; free text (search terms, file names) is dropped before storage.
- Quiz submissions, grading, completion and enrolment changes go to the critical topic (3 partitions, replication 3, `min.insync.replicas=2`); everything else to the high-frequency topic (6 partitions, replication 2).
- Messages are keyed by the learner's pseudonym, so one learner's events stay in order within a partition.
- Topic and consumer group names must match `^[a-z0-9_]+$`; consumer groups are `aibridge_cp_cg_<site>_<role>`, so several sites can share one cluster.

### Cubes (`local_aibridge_metrics`)

One row per course, learner, activity, activity type and hour, with event and write counts, weekday and hour of day in the site's time zone. Dashboards read only these cubes and core grade, completion and quiz tables.

## 3. Privacy measures

| Measure | How |
|---|---|
| Recognised personal data replaced in prompts | Scrubber before every call, if the setting is on (default). Names of people who are not enrolled in the course and phone numbers without an international prefix are not recognised; add patterns for them. Analytics questions about a category or the site are searched for names of accounts on the site |
| No ids outside Moodle | `pseudonym = HMAC-SHA256("user:" + id, site secret)`, 32 hex characters, in Kafka, stores and Parquet |
| No small groups in reports | Cells, rows and stages describing fewer than k learners (default 5) are suppressed |
| No exact counts if wanted | Laplace noise with the configured epsilon on heatmap counts |
| No raw SQL from the model | NL questions become a JSON spec; unknown keys, metrics, groupings or filters reject the whole spec; queries only touch the cubes of courses the user may see; there is no grouping by person |
| Right to erasure | `user_deleted` observer and data requests: cubes, outbox rows, alerts and jobs deleted; audit rows anonymised; tombstone queued for Kafka or the store, see below |
| Data minimisation in archives | Parquet archives keep ids of objects and contexts but replace people by pseudonyms and drop IP addresses and free text |
| Retention | Configurable for outbox, cubes, cache, audit and archives; alerts after 180 days; finished jobs after 7 days. Deleting a course or an activity does not shorten these periods |
| Accountability | Events for every AI call, saved draft, alert, message, dashboard and report view, archive, purge, dead-letter action and erasure |

Pseudonymous data is still personal data under GDPR and the Swiss FADP. Keep the site secret (`pseudonymsalt`) confidential: with it, pseudonyms can be linked back to users.

### Erasure in Kafka and external stores

- A tombstone is queued for a deleted account and for an approved deletion request. It makes Kafka consumers and the store forget everything about the person, in all courses.
- It is queued on every site that has used Kafka or an external store. If nothing leaves Moodle at the moment, because CoursePulse, Kafka or the store is switched off, it waits in the outbox without a time limit. *CoursePulse operations* shows how many wait. The cleanup task does not remove it.
- Sites that never used Kafka or an external store keep no tombstones. Use is noted at the first delivery. For deliveries before version 1.0.6, an address in the settings counts. If Kafka or the store was switched off and its address removed before the update, delete the data there by hand.
- Deleting the data of one context, for example an expired course, sends no tombstone, because the data of the person from other courses would be deleted as well.
- If deliveries fail too often, the tombstone goes to the dead-letter queue. Send it again from there: *discard* drops it for good.

### Legal bases (guidance, not legal advice)

- Engagement analytics and alerts usually rest on the institution's public task or legitimate interest in supporting learners. Inform learners in the privacy notice and consider a data protection impact assessment.
- AI drafts for teachers process course material, not learner data, unless the source is a forum or assignment; the scrubber still applies.
- Learners can request their data through Moodle's data requests; the privacy provider exports cubes, alerts, check-in messages, jobs with their results, and AI calls. Teachers also get the alerts they answered and the messages they sent, without the name and the figures of the learner.

The tutor works with the text the learner can open: no assignment text before it is shown, no hidden or unfinished rubric, and only completed lesson pages.

## 4. Parquet archive schema

Hive layout: `logstore/day=YYYY-MM-DD/part-<first id>.parquet`, GZIP pages, one row group per 50 000 rows.

| Column | Type | Notes |
|---|---|---|
| id | INT64 | logstore row id |
| eventname, component, action, target, crud | STRING | |
| objecttable | STRING, optional | |
| objectid | INT64, optional | |
| edulevel, contextid, contextlevel, contextinstanceid | INT64 | |
| actor | STRING | pseudonym, empty for system |
| courseid | INT64, optional | |
| related | STRING, optional | pseudonym |
| anonymous | BOOLEAN | |
| other | STRING (JSON), optional | numbers and flags only |
| timecreated | INT64 | Unix seconds |
| origin | STRING, optional | web, cli, ws, restore |
| realactor | STRING, optional | pseudonym of a "log in as" user |

Example with DuckDB:

```sql
SELECT courseid, count(*) AS events
FROM read_parquet('s3://moodle-archive/logstore/day=*/part-*.parquet', hive_partitioning = true)
WHERE day BETWEEN '2026-02-01' AND '2026-02-28'
GROUP BY courseid ORDER BY events DESC LIMIT 10;
```

Each archive is recorded with row count, size, id range and SHA-256. Rows are deleted from the database only after the file was stored, and only inside both the id range and the day.

## 5. xAPI and Caliper mapping

| Moodle event | xAPI verb | Caliper type / action |
|---|---|---|
| `\core\event\user_loggedin` | logged-in | SessionEvent / LoggedIn |
| `\core\event\course_viewed` | viewed | NavigationEvent / NavigatedTo |
| `\mod_quiz\event\attempt_started` | attempted | AssessmentEvent / Started |
| `\mod_quiz\event\attempt_submitted` | completed | AssessmentEvent / Submitted |
| `\mod_assign\event\assessable_submitted` | submit | AssignableEvent / Submitted |
| `\mod_assign\event\submission_graded`, `\core\event\user_graded` | scored | GradeEvent / Graded |
| `\mod_forum\event\post_created` | commented | MessageEvent / Posted |
| `\core\event\course_module_completion_updated` | completed | Event / Completed |
| other `*_viewed` and read events | viewed | ViewEvent / Viewed |
| other create, update, delete | create, update, delete | Event / Created, Modified, Deleted |

Sample xAPI statement:

```json
{
  "id": "4f8d0c2e-91aa-5b37-8c1e-2d7f0a9b6e13",
  "actor": {"objectType": "Agent", "account": {"homePage": "https://moodle.uni.example", "name": "9c2f6e0b41d87a35e1f0c4b2a8d6e7f1"}},
  "verb": {"id": "http://adlnet.gov/expapi/verbs/completed", "display": {"en-US": "completed"}},
  "object": {"objectType": "Activity", "id": "https://moodle.uni.example/mod/quiz/view.php?id=812",
             "definition": {"type": "http://adlnet.gov/expapi/activities/module"}},
  "result": {"score": {"scaled": 0.8}},
  "timestamp": "2026-03-10T09:41:12Z",
  "context": {"platform": "Moodle", "contextActivities": {"parent": [{"objectType": "Activity",
             "id": "https://moodle.uni.example/course/view.php?id=204"}]}}
}
```

Statement ids are name-based UUIDs of the outbox id, so a replayed event produces the same id and learning record stores deduplicate it.

## 6. Analytics definitions

- **Facility**: mean score fraction of an item, 0 to 1.
- **Discrimination D**: mean fraction of the upper 27 % minus the lower 27 % of attempts by total score. Below 0.2 is flagged, below 0 is a likely key error.
- **Reliability**: Cronbach's alpha (KR-20 for right/wrong items). **SEM** = SD × √(1 − alpha).
- **Distractor efficiency**: share of wrong options chosen by at least 5 % of attempts.
- **Engagement alert**: baseline = max(EWMA, mean) of daily events over 28 days; recent = mean of the last 7 days; z = (recent − baseline) / max(0.5, SD / √7). Watchlist at z ≤ −threshold (default 2), at risk at z ≤ −1.5 × threshold. Learners with fewer than two events a day are not checked.
- **Friction**: effort = events per active learner of an activity; success = completion rate, or mean grade where there is no completion. High effort and success below 60 % is the friction quadrant.
- **Resource attribution**: difference in mean course grade between learners who opened a resource and those who did not. Descriptive only.

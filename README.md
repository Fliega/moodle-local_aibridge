<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-dark.svg"><img src="docs/images/hero-light.svg" width="100%" alt="AIBridge and CoursePulse. Inside the wall of the institution, a request with the name Mia Keller passes a privacy layer and reaches the own model server as STUDENT_1. The names return inside Moodle. A hosted AI is outside and only used if you choose it."></picture>

<p align="center">
<a href="https://github.com/Fliega/moodle-local_aibridge/releases"><img src="docs/images/button-download.svg" width="124" alt="Download"></a>
<a href="docs/docker-setup.md"><img src="docs/images/button-setup.svg" width="170" alt="Try it with Docker"></a>
<a href="docs/ARCHITECTURE_AND_PRIVACY.md"><img src="docs/images/button-flow.svg" width="156" alt="Where data goes"></a>
</p>

A local plugin for Moodle 5.0 to 5.3 with two halves. Use one or both.

<table>
<tr>
<td width="50%" valign="top">

### AIBridge

Moodle talks to a language model that **you** choose: Ollama, vLLM, llama.cpp, LM Studio, or a provider set up in Moodle.

Teachers draft questions, rubrics and messages and edit them before use. A tutor, off by default, answers learners with a
question or a hint, never in quizzes.

</td>
<td width="50%" valign="top">

### CoursePulse

Dashboards from the events of Moodle: activity by hour, quiz items that do not work, learners who are quieter than usual
**for them**, and cohorts on their way through several courses.

Figures come from the Moodle database. No model and no other server is needed.

</td>
</tr>
</table>

> [!IMPORTANT]
> The privacy layer knows enrolled people and common patterns. It does not recognise names of other people or unusual
> formats. With a hosted service, the rest of the prompt leaves your institution. Try the plugin on a staging site and check it
> against your data protection rules first.

<details>
<summary><b>Can I try it without a model?</b> Yes, that is how it starts</summary>

<br>

After the installation the *mock* backend gives fixed answers and sends nothing. When you connect your own server, enter it
under *Allowed hosts* as well, because Moodle blocks private addresses.

</details>

<details>
<summary><b>Can the tutor give the solution away?</b> It is told not to, but a rewording can slip through</summary>

<br>

A reply without a question is replaced, and hints are cut to two sentences. In lessons, replies are also compared with the
right answers the learner has not found yet. A paraphrased solution, and solutions in other activities, are not recognised.

</details>

<details>
<summary><b>What is recorded about AI use?</b> Purpose, model, time and tokens, but no prompts and answers</summary>

<br>

The disclosure log also keeps how much of a draft the teacher changed, for 730 days by default. Before the first request
everybody accepts the AI usage policy of Moodle.

</details>

<details>
<summary><b>For data teams:</b> Kafka, TimescaleDB, ClickHouse, MongoDB, xAPI, Caliper, Parquet</summary>

<br>

Events can go to a store of your own with pseudonyms instead of user ids. They remain personal data. Failed deliveries are
tried again and then kept for a replay. Old log rows can be archived as Parquet files, on disk or in S3.
**None of these stores has been tested with a real server yet**, see below.
[Event flow](docs/ARCHITECTURE_AND_PRIVACY.md#2-coursepulse-event-flow)

</details>

### Install

Upload the [ZIP](https://github.com/Fliega/moodle-local_aibridge/releases) under *Site administration > Plugins > Install plugins*,
or copy it to `local/aibridge` (`public/local/aibridge` from Moodle 5.1 on). Then go through the six settings pages in their order.
The capture of events is on from the start; switch it off on page 3 if you only want AIBridge.

## Quality

<details>
<summary>131 unit tests, 92,910 events checked against the database, real local models. Not tried with paid AI services, Kafka or external stores.</summary>

<br>

| What | How much (version 1.0.9; the rows marked * were measured with 1.0.6) |
|---|---|
| Unit tests | 131 tests with 670 checks, Moodle 5.3, PostgreSQL and MariaDB |
| Browser tests | 14 scenarios with 192 steps in Chrome on Moodle 5.3, with accessibility checks; in Firefox with version 1.0.7 |
| JavaScript tests | 55 tests, also with a server that refuses, hangs or has ended the login |
| Size * | one course with 300 learners and 92,910 events, figures compared with separate database counts |
| Local models * | qwen2.5 with 7 billion parameters for tutor, drafts and questions about figures; 32 billion for a summary |
| Failures * | model server stopped, hanging, answering with an error, empty, or with invalid or malicious text |
| Deletion * | accounts deleted while the external store was on or off, or CoursePulse was off, with a small server in place of ClickHouse |
| Rights * | every page as learner, tutor of one group, tutor without a group, teacher, manager and administrator |

Not tested: paid AI services, Kafka, TimescaleDB, MongoDB, a running ClickHouse server, S3, browsers other than Chrome, and
real phones. The figures do not replace a trial on your own site; the [test plan](docs/TEST_PLAN.md) has every case.

</details>

---

[Reference](docs/reference.md) | [Changes](CHANGELOG.md) | [Help](SUPPORT.md) | [Security](SECURITY.md) | GPL v3 or later, by [Fliega](http://fliega.com), no warranty

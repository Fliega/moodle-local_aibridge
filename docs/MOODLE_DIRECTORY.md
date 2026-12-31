# Listing for the Moodle Marketplace

## Name

AIBridge and CoursePulse: AI tutor and learning analytics

## Short summary

AI tutor, AI question generator and learning analytics for Moodle 5.0 to 5.3. Works with a local LLM such as Ollama or with the Moodle AI subsystem. Teachers review every draft; the dashboards need no AI.

## Description

`Local plugin` `local/aibridge`

Two tools in one package, and you can use either without the other. AIBridge connects Moodle to a language model you choose; CoursePulse shows what is going on in a course and needs no AI at all. No other plugin is required.

**Highlights**

- **AI studio**: drafts of quiz questions, rubrics and summaries from your own course pages and files
- **You decide**: nothing gets into the question bank before a teacher has read and corrected it
- **Tutor**: answers students with a question or a short hint, never in quizzes, and is off at first
- **Your own model**: works with Ollama, vLLM and similar programs on your own servers, or with the AI provider set up in Moodle
- **Names taken out**: names, email addresses and phone numbers are replaced before a text is sent to the model
- **Course dashboard**: when learners work, and how active the course is
- **Quiet learners**: who does much less than usual, with a message you can write from there
- **Quiz questions**: which ones are too easy, too hard or unclear

*Limits: Needs Moodle 5.0 or later, and a model for the AI half. Removing names from texts does not catch every one. Paid AI services are not yet tried.*

## Pictures

The first picture is the header drawing of the README as a still PNG. The others are screenshots of a running Moodle, in this order:

1. AIBridge and CoursePulse. Inside the wall of the institution, a request with the name Mia Keller passes a privacy layer and reaches the own model server as STUDENT_1. The names return inside Moodle. A hosted AI is outside and only used if you choose it.
2. The AI studio: a page on hand hygiene is the source, five multiple-choice questions are requested. On the right the draft with questions and answers can be edited before the button "Import into question bank" is pressed.
3. A student has opened the tutor beside a page on hand hygiene and asks whether alcohol rub is enough. The tutor answers both questions with a question of its own, and a line says that the answer comes from AI and can be wrong.
4. The CoursePulse dashboard of a nursing course: 18 learners, a chart with the hours at which they work, and a list of four learners who do much less than usual, each with a button to look closer.
5. A panel beside the dashboard with a message to a learner who has become quiet. The teacher has written to ask whether everything is all right, and can send the text, get a draft from AI or dismiss the alert.
6. A table of the six questions of a quiz with the share of right answers, the discrimination and the wrong answers that work. Three questions are marked for review, one of them because everybody got it right.

## Tags

AI tutor, local LLM, Ollama, learning analytics, question generator, rubric, quiz item analysis, student engagement

## Privacy field

The plugin stores activity counts per learner and hour, engagement alerts, drafts of messages and AI content, and a log of AI calls without prompts and answers. If an AI backend is configured, course text, topics and questions of learners are sent to it. Names of course participants, email addresses, phone numbers and IP addresses are replaced first, but this filter can miss unusual formats and names of other people. With a model on your own server the text stays there; with a hosted service it leaves your institution. Optional event streaming sends pseudonymous learning events to a data store chosen by the administrator. The tutor and Parquet archives are off by default. Collecting activity starts with the installation and can be switched off. The Privacy API supports export and deletion, but does not reach Parquet archives, so set a retention period for them.

## Links

- Source code: https://fliega.github.io/#plugin=moodle-local_aibridge
- Documentation: https://github.com/Fliega/moodle-local_aibridge#readme
- Issue tracker: https://github.com/Fliega/moodle-local_aibridge/issues

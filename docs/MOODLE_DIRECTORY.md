# Listing for the Moodle Marketplace

## Name

AIBridge and CoursePulse: AI tutor and learning analytics

## Short summary

AI tutor, AI question generator and learning analytics for Moodle 5.0 to 5.3. Works with a local LLM such as Ollama or with the Moodle AI subsystem. Teachers review every draft; the dashboards need no AI.

## Description

This plugin is two tools in one package, and you can use one without the other.

AIBridge connects Moodle to a language model that you choose. Teachers use it for drafts of questions, rubrics and summaries, and students can get a tutor. CoursePulse shows teachers and managers what is going on in a course: when people work, which quiz questions fail, who has become quiet. CoursePulse only counts and needs no model at all.

**A quiz on chapter 4, with a model in your own building**

You teach nursing and have a page about hand hygiene in your course. In the AI studio you choose this page as the source and ask for five multiple-choice questions. The request goes to the model your administrator has set up, for example Ollama on a server in the cellar. A little later the draft is there.

Now read it. Question 3 has two right answers, so you change one. Question 5 asks about something that is not on the page, so you delete it. The other three are fine. Then you import them into the question bank. Nothing gets there before you have looked at it, and with a small local model you will find something to correct.

**Will the tutor do the homework?**

It is told not to. It answers with a question or with one short hint, on pages, books, lessons, files and assignments, never in quizzes. But a language model can be talked into things, and a solution in other words may slip through. That is why the tutor is off until an administrator turns it on. Try it for a while as a student before you do.

**The learner who went quiet**

CoursePulse compares people with themselves. Take somebody who usually makes 12 clicks a day in your course, and only 2 a day in the last week. This person appears in your list. Somebody who always makes 3 does not, because nothing has changed.

You can then write to them. If you like, the model drafts the message, and you edit and send it. The figures do not tell you why somebody is away. Perhaps they have the flu.

**Where do our texts go?**

With a model on your own server they stay there. With a hosted service they leave your institution. In both cases the plugin first replaces names of course participants, email addresses, phone numbers and IP addresses. This filter works with lists and patterns. It does not know the name of a grandmother in a reflection text.

Everybody has to accept the AI policy of Moodle before their first request. A log records purpose, model, time and length of each request, but not the text.

**Setting it up in the right order**

The plugin runs from Moodle 5.0 on and needs no other plugin. Drafts are made by cron, so it should run every minute. For the AI half you need either a server that speaks the OpenAI format (Ollama, vLLM, llama.cpp, LM Studio) or a provider set up in Moodle.

1. Decide about CoursePulse first. It starts to collect activity right after the installation. If you do not want that, switch it off on settings page 3.
2. Open Site administration > Plugins > Local plugins > AIBridge and CoursePulse. A test backend with fixed answers is active, so you can click through everything without a model.
3. Enter your own server, and add it to "Allowed hosts" as well. Moodle blocks private addresses otherwise.

**Not tested yet**

I have worked with local models of 7 and 32 billion parameters and with a course of 300 learners. Paid AI services have not been tried, and neither have the connections to Kafka, TimescaleDB, ClickHouse, MongoDB and S3, which exist for data teams. Scanned PDF files without text cannot be used as a source.

**Data about learners**

The plugin stores counts of activity per hour and person, alerts, drafts and the log of requests. Teachers do not see figures that are based on fewer than five people. The Privacy API exports and deletes the data. Log archives in Parquet format, off by default, are the exception: they are deleted only when their retention period ends, so set one. Talk to your data protection officer before you start.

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

<!-- Copyright 2026 Fliega (https://github.com/Fliega). GNU GPL v3 or later. -->
# Showcase

Three scenarios with what the screens show and what travels over the wire. All names and numbers are invented.

## 1. BIO-204 Cellular Metabolism (autumn semester, 340 students)

Dr. Lena Weber prepares the lab report assignment and follows up on learners who went quiet.

### Rubric draft in the AI studio

```
┌ AI studio ─────────────────────────────────────────────────────────────────────┐
│ Source   [ Lab 3: Glykolyse und Zellatmung (Assignment)            ▾ ]          │
│ Create   ( ) Questions, Moodle XML  ( ) Questions, GIFT  (•) Grading rubric      │
│ Topic    [ Lab report: aerobic respiration                          ]           │
│                                                     [ Generate draft ]          │
├────────────────────────────────────────────────────────────────────────────────┤
│ Draft ready. Please review it before using it.                                  │
│  Model: llama3.1:8b (large tier) · 0 personal data items removed · 41 s         │
│                                                                                 │
│  Hypothesis and aim            0 Missing · 2 Vague · 4 Testable · 5 Testable    │
│                                and linked to theory                             │
│  Method and controls           0 · 2 · 4 · 5                                    │
│  Data analysis (ATP yield)     0 · 2 · 4 · 5                                    │
│  Discussion and error sources  0 · 2 · 4 · 5                                    │
│                                                    Maximum 20 points            │
│  Attach to [ Lab 3 report ▾ ]  Name [ Lab report rubric 2026 ]  [ Save rubric ] │
└────────────────────────────────────────────────────────────────────────────────┘
```

After saving, the disclosure log records the edit ratio:

```json
{"purpose": "rubric", "provider": "openai", "model": "llama3.1:8b", "cached": 0, "redactions": 0,
 "latencyms": 41230, "tokensin": 1840, "tokensout": 612, "status": "ok", "editratio": 0.18}
```

### Engagement alert and check-in message

```
┌ Engagement alerts ─────────────────────────────────────────────────────────────┐
│  Jonas Keller     At risk     z −3.4   usually 14.2 events/day, now 1.1         │
│                   [ Draft message with AI ]  [ Dismiss ]                        │
│  Mia Carter       Watchlist   z −2.3   usually 9.8 events/day, now 3.0          │
└────────────────────────────────────────────────────────────────────────────────┘
```

What the model receives (the name is a token, the course name is not personal):

```
STUDENT: [STUDENT_14]
COURSE: BIO-204 Cellular Metabolism
FACTS:
- Activity in the last 7 days is 1.1 events per day, usually 14.2.
- Missed deadlines: Lab 3 report.
Write a short, warm check-in message from the teacher to the student, at most 90 words. ...
```

What Dr. Weber sees in the drawer, rehydrated and editable before sending:

```
Hi Jonas Keller,

I noticed you have been less active in BIO-204 over the last days and the Lab 3 report
is still open. Is everything going well? If something is in the way, reply to this
message or come to my office hours on Thursday – we can find a plan together.

Best regards                                     [ Send ]  [ Dismiss ]   AI draft ⓘ
```

## 2. CS-101 Data Structures and Algorithms

Prof. James Carter generates practice questions and checks last week's quiz.

### Moodle XML draft

Source: the "Hash tables" page. The model output, after repair (an unescaped `&` and a duplicate option were fixed):

```xml
<quiz>
  <question type="category"><category><text>KI-Entwurf: Hash tables</text></category></question>
  <question type="multichoice">
    <name><text>Average lookup cost</text></name>
    <questiontext format="html"><text><![CDATA[What is the average time to look up a key in a hash table with a good hash function and load factor below 0.75?]]></text></questiontext>
    <answer fraction="100"><text>O(1)</text><feedback><text>Each bucket holds a constant number of keys on average.</text></feedback></answer>
    <answer fraction="0"><text>O(log n)</text></answer>
    <answer fraction="0"><text>O(n)</text></answer>
    <answer fraction="0"><text>O(n log n)</text></answer>
    <single>true</single>
  </question>
</quiz>
```

### Quiz psychometrics

```
┌ Quiz psychometrics · Quiz 4: Trees and heaps ──────────────────────────────────┐
│  Attempts 212   Cronbach's alpha 0.81   SEM 1.6                                │
│                                                                                │
│  #  Question                    Facility  D      Distractors  Review           │
│  1  Heap insert cost            78 %      0.41   100 %                         │
│  2  BST in-order traversal      64 %      0.52   67 %                          │
│  3  AVL rotation after insert   92 %      0.08   33 %        ⚠ Review          │
│       Options: right rotation 92 % ✓ · left-right 6 % · no rotation 1 % ·       │
│                rebuild tree 1 %                                                 │
│                                       [ Repair weak distractors with AI ]       │
│  4  Priority queue as array     55 %      0.47   100 %                         │
└────────────────────────────────────────────────────────────────────────────────┘
```

Item 3 discriminates poorly (D = 0.08) because two of its three distractors attract almost nobody. The repair request:

```
QUESTION: After inserting 10 into the AVL tree shown, which rotation restores balance?
ANSWER: A single right rotation at 30
WEAK: no rotation is needed | the tree must be rebuilt
```

Proposals, shown next to the item; the teacher opens the question editor to apply them:

```json
{"distractors": [
  {"replaces": "no rotation is needed", "text": "A single left rotation at 30",
   "rationale": "Mixes up the direction for a left-left imbalance, a frequent error."},
  {"replaces": "the tree must be rebuilt", "text": "A left-right double rotation at 20",
   "rationale": "Applies the double rotation used for zig-zag cases."}
]}
```

## 3. Faculty of Engineering, dean's view

Prof. Anna Schneider looks at the first-year sequence in the "Engineering" category. She has `local/aibridge:viewinstitutionaldata` on the category and sees no learner names.

### Curriculum funnel (k = 5, pass threshold 50 %)

```
MATH-101 Analysis I            ████████████████████████████████████  enrolled 412  passed 318  (77 %)
        continued 291 of 318 (92 %)
PHYS-102 Mechanics             ███████████████████████████            enrolled 291  passed 236  (81 %)
        continued 201 of 236 (85 %)
MECH-201 Engineering Mechanics ██████████████████████                 enrolled 201  passed 174  (87 %)
```

The largest loss is MATH-101 itself (94 learners failed), not the transition to PHYS-102.

### Activity heatmap (MECH-201, last 28 days)

```
        00 03 06 09 12 15 18 21
Mon     ·  ·  ░  ▒  ▓  ▓  ▒  ░
Tue     ·  ·  ░  ▓  █  ▓  ▒  ▒
Wed     ·  ·  ░  ▒  ▓  ▒  ▒  ▓
Thu     ·  ·  ░  ▒  ▒  ▒  ▓  █     ← lab report due Friday 08:00
Fri     ×  ·  ░  ▒  ▒  ░  ░  ·
Sat     ·  ·  ·  ░  ░  ░  ░  ░
Sun     ·  ·  ·  ░  ░  ▒  ▓  ▓
× = fewer than 5 learners, hidden
```

### Plain-language question

> Which first-year courses had at least 25 % fewer quiz attempts in the last 2 weeks than before?

The model returns a query spec, which is validated before anything runs:

```json
{"metric": "quiz_attempts", "groupby": "course", "window": {"days": 14},
 "compare": "previous_window", "order": "asc", "limit": 10}
```

Result rows (only courses in the category, groups below k hidden):

```
Course       This period   Previous   Change
PHYS-102     1 204         1 690      −29 %
MATH-101     2 911         3 402      −14 %
MECH-201       822           840       −2 %
```

A spec with `"groupby": "userid"`, an unknown filter or any SQL text is rejected as a whole.

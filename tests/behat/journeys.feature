@local @local_aibridge @javascript
Feature: People keep their work, and see only what is theirs
  In order to rely on the AI Bridge
  As a teacher or a learner
  I need my texts to survive an ended session and my group to stay among itself

  Background:
    Given the following "users" exist:
      | username | firstname | lastname  | email               |
      | rahel    | Rahel     | Zimmerli  | rahel@example.com   |
      | tarek    | Tarek     | Haddad    | tarek@example.com   |
      | ann      | Ann       | O'Brien   | ann@example.com     |
      | zoe      | Zoë       | Łukasik   | zoe@example.com     |
    And the following "courses" exist:
      | fullname         | shortname | groupmode |
      | Statistics A & B | STATAB    | 1         |
    And the following "course enrolments" exist:
      | user  | course | role           |
      | rahel | STATAB | editingteacher |
      | tarek | STATAB | teacher        |
      | ann   | STATAB | student        |
      | zoe   | STATAB | student        |
    And the following "groups" exist:
      | name        | course | idnumber | participation |
      | Lab 1       | STATAB | L1       | 1             |
      | Lab 2       | STATAB | L2       | 1             |
      | Lunch table | STATAB | LT       | 0             |
    And the following "group members" exist:
      | user  | group |
      | tarek | L1    |
      | ann   | L1    |
      | zoe   | L2    |
      | tarek | LT    |
      | zoe   | LT    |
    And the following "activities" exist:
      | activity | name          | course | content                                |
      | page     | Small samples | STATAB | A sample with n<30 learners is small.  |
    And the following "local_aibridge > alerts" exist:
      | course | user |
      | STATAB | ann  |
      | STATAB | zoe  |
    And the following config values are set as admin:
      | backend      | mock | local_aibridge |
      | tutorenabled | 1    | local_aibridge |

  Scenario: A tutor shares only a group for messages with a learner of another lab
    Given I am on the "STATAB" "Course" page logged in as "tarek"
    When I navigate to "CoursePulse" in current page administration
    Then I should see "Ann O'Brien"
    And I should not see "Zoë Łukasik"
    And the "Group" select box should contain "Lab 1"
    And the "Group" select box should not contain "Lunch table"
    And the "Group" select box should not contain "Lab 2"

  Scenario: The lead teacher writes a check-in message and the learner reads it
    Given I am on the "STATAB" "Course" page logged in as "rahel"
    And I navigate to "CoursePulse" in current page administration
    And I click on "Review" "button" in the "Ann O'Brien" "list_item"
    And I set the field "Message" to "Dear Ann, did p<0.05 & the rest make sense?"
    And I press the escape key
    And I should not see "Send message"
    And I click on "Review" "button" in the "Ann O'Brien" "list_item"
    And the field "Message" matches value "Dear Ann, did p<0.05 & the rest make sense?"
    When I click twice on "Send message" in the AI Bridge
    Then I should see "Zoë Łukasik"
    And I should not see "Ann O'Brien"
    And "ann" should have "1" check-in message with the text "Dear Ann, did p<0.05 & the rest make sense?"
    And I reload the page
    And I should see "Zoë Łukasik"
    And I should not see "Ann O'Brien"

  Scenario: The session ends while a teacher writes to a learner
    Given I am on the "STATAB" "Course" page logged in as "rahel"
    And I navigate to "CoursePulse" in current page administration
    And I click on "Review" "button" in the "Zoë Łukasik" "list_item"
    And I set the field "Message" to "Dear Zoë, see you on Monday?"
    And the session of "rahel" ends beside the AI Bridge
    When I press "Send message"
    Then I should see "You are no longer logged in" in the ".local-aibridge-notice" "css_element"
    And the field "Message" matches value "Dear Zoë, see you on Monday?"

  Scenario: The session ends while a source text stands in the studio
    Given I am on the "STATAB" "Course" page logged in as "rahel"
    And I navigate to "AI studio" in current page administration
    And I set the field "Text" to "A sample with n<30 learners is small."
    And the session of "rahel" ends beside the AI Bridge
    When I press "Generate draft"
    Then I should see "You are no longer logged in" in the ".local-aibridge-notice" "css_element"
    And the field "Text" matches value "A sample with n<30 learners is small."
    And I click on "Close" "button" in the ".local-aibridge-notice" "css_element"
    And ".local-aibridge-notice" "css_element" should not exist

  Scenario: A learner asks the tutor, and gets the question back after an ended session
    Given I am on the "Small samples" "page activity" page logged in as "zoe"
    And I press "Ask the tutor"
    And I set the field "Your question" to "Is n<30 always small?"
    And I click on "Ask" "button" in the ".local-aibridge-tutor-panel" "css_element"
    And I should see "You: Is n<30 always small?"
    And I should see "Tutor:"
    And I set the field "Your question" to "And p<0.05?"
    And the session of "zoe" ends beside the AI Bridge
    When I click on "Ask" "button" in the ".local-aibridge-tutor-panel" "css_element"
    Then I should see "You are no longer logged in" in the ".local-aibridge-notice" "css_element"
    And the field "Your question" matches value "And p<0.05?"

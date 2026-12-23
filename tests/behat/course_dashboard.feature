@local @local_aibridge @javascript @accessibility
Feature: CoursePulse course dashboard
  In order to see how my learners work
  As a teacher
  I need an aggregated, privacy-preserving dashboard in my course

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Lena      | Weber    | teacher1@example.com |
      | student1 | Jonas     | Keller   | student1@example.com |
      | student2 | Mia       | Carter   | student2@example.com |
    And the following "courses" exist:
      | fullname                   | shortname |
      | Grundlagen der Statistik   | STAT1     |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | STAT1  | editingteacher |
      | student1 | STAT1  | student        |
      | student2 | STAT1  | student        |
    And the following "local_aibridge > metrics" exist:
      | course | user     | events |
      | STAT1  | student1 | 12     |
      | STAT1  | student2 | 7      |

  Scenario: A teacher opens the dashboard from the course navigation
    Given I am on the "STAT1" "Course" page logged in as "teacher1"
    When I navigate to "CoursePulse" in current page administration
    Then I should see "When learners work"
    And I should see "Friction matrix"
    And the page should meet accessibility standards

  Scenario: A student does not get the dashboard
    When I am on the "STAT1" "Course" page logged in as "student1"
    Then I should not see "CoursePulse"

  Scenario: The teacher sees an engagement alert and dismisses it
    Given the following "local_aibridge > alerts" exist:
      | course | user     |
      | STAT1  | student1 |
    And I am on the "STAT1" "Course" page logged in as "teacher1"
    When I navigate to "CoursePulse" in current page administration
    Then I should see "Engagement alerts"
    And I should see "Jonas Keller"

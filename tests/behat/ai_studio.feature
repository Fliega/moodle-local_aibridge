@local @local_aibridge @javascript @accessibility
Feature: AI studio drafts with the built-in mock backend
  In order to prepare quiz questions faster
  As a teacher
  I need to generate a draft, review it and import it into the question bank

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Lena      | Weber    | teacher1@example.com |
    And the following "courses" exist:
      | fullname       | shortname |
      | Zellbiologie   | BIO204    |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | BIO204 | editingteacher |
    And the following config values are set as admin:
      | backend | mock | local_aibridge |

  Scenario: Generate a GIFT draft from pasted text
    Given I am on the "BIO204" "Course" page logged in as "teacher1"
    And I navigate to "AI studio" in current page administration
    And I set the field "Text" to "The mitochondrion produces ATP for the cell. The ribosome builds proteins from amino acids. The nucleus stores the genetic information."
    And I click on "Multiple-choice questions (GIFT)" "radio"
    When I press "Generate draft"
    And I run all adhoc tasks
    Then I should see "Draft ready. Please review it before using it."
    And the page should meet accessibility standards

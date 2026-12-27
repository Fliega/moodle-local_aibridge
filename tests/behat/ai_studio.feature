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

  Scenario: A draft that cannot be imported comes back with the changes of the teacher
    Given I am on the "BIO204" "Course" page logged in as "teacher1"
    And I navigate to "AI studio" in current page administration
    And I set the field "Text" to "The mitochondrion produces ATP for the cell. The ribosome builds proteins from amino acids."
    And I press "Generate draft"
    And I run all adhoc tasks
    And I should see "Draft ready. Please review it before using it."
    When I set the field "Draft" to "My own notes about n<30 & more"
    And I press "Import into question bank"
    Then I should see "No valid question was found in the text"
    And the field "Draft" matches value "My own notes about n<30 & more"

  Scenario: A real model needs the acceptance of the AI usage policy
    Given the following config values are set as admin:
      | backend | openai | local_aibridge |
    And I am on the "BIO204" "Course" page logged in as "teacher1"
    And I navigate to "AI studio" in current page administration
    And I set the field "Text" to "The mitochondrion produces ATP for the cell."
    When I press "Generate draft"
    Then I should see "AI usage policy" in the ".modal-title" "css_element"
    And I click on "Decline" "button" in the ".modal" "css_element"
    And I should see "Please accept the AI usage policy of this site"
    And I press "Generate draft"
    And I click on "Accept and continue" "button" in the "AI usage policy" "dialogue"
    And I should see "Waiting"
    And I reload the page
    And I set the field "Text" to "The ribosome builds proteins from amino acids."
    And I press "Generate draft"
    And I should see "Waiting"
    And I should not see "AI usage policy"

@local @local_aibridge
Feature: CoursePulse operations for administrators
  In order to run CoursePulse safely
  As an administrator
  I need a health check, the dead-letter queue and the archive list in one place

  Scenario: The health page lists every part of the setup
    Given I log in as "admin"
    When I visit "/local/aibridge/lakehouse.php?view=health"
    Then I should see "Each line checks one part of the setup."
    And I should see "Dead-letter queue"

  Scenario: Teachers cannot open the operations pages
    Given the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Lena      | Weber    |
    And I log in as "teacher1"
    When I visit "/local/aibridge/lakehouse.php"
    Then I should not see "Each line checks one part of the setup."

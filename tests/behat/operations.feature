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

  Scenario: The operations page needs its own capability
    Given the following "users" exist:
      | username | firstname | lastname |
      | lena     | Lena      | Weber    |
      | jonas    | Jonas     | Keller   |
    And the following "roles" exist:
      | shortname | name            |
      | viewer    | Settings viewer |
      | operator  | Operator        |
    And the following "role capabilities" exist:
      | role     | moodle/site:configview | local/aibridge:managedlq |
      | viewer   | allow                  |                          |
      | operator | allow                  | allow                    |
    And the following "system role assigns" exist:
      | user  | role     |
      | lena  | viewer   |
      | jonas | operator |
    When I log in as "jonas"
    And I visit "/local/aibridge/lakehouse.php?view=health"
    Then I should see "Each line checks one part of the setup."
    And I visit "/admin/search.php"
    And "a[href*='/local/aibridge/lakehouse.php']" "css_element" should exist
    And I log out
    And I log in as "lena"
    And I visit "/admin/search.php"
    And "a[href*='/local/aibridge/lakehouse.php']" "css_element" should not exist

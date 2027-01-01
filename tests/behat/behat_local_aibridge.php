<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

use Behat\Mink\Exception\ExpectationException;

/**
 * Steps for the pages of the AI Bridge.
 *
 * @package    local_aibridge
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_aibridge extends behat_base {
    /**
     * Ends the session of a person while a page is open in the browser.
     *
     * @Given the session of :username ends beside the AI Bridge
     * @param string $username
     */
    public function the_session_ends(string $username): void {
        \core\session\manager::destroy_user_sessions($this->get_user_id_by_identifier($username));
    }

    /**
     * Clicks twice without waiting for the reply of the server.
     *
     * @When I click twice on :button in the AI Bridge
     * @param string $button
     */
    public function i_click_twice(string $button): void {
        $xpath = json_encode($this->find('button', $button)->getXpath());
        $this->execute_script("const button = document.evaluate($xpath, document, null, 9, null).singleNodeValue;"
            . 'button.click(); button.click();');
        $this->wait_for_pending_js();
    }

    /**
     * Checks how many messages somebody received, and the text of the last one.
     *
     * @Then :username should have :count check-in message with the text :text
     * @param string $username
     * @param int $count
     * @param string $text
     */
    public function should_have_messages(string $username, int $count, string $text): void {
        global $DB;
        $messages = array_values($DB->get_records(
            'notifications',
            ['useridto' => $this->get_user_id_by_identifier($username), 'component' => 'local_aibridge'],
            'id DESC'
        ));
        if (count($messages) !== $count || $messages[0]->fullmessage !== $text) {
            throw new ExpectationException(
                'Found: ' . json_encode(array_column($messages, 'fullmessage')),
                $this->getSession()
            );
        }
    }
}

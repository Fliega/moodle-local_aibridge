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

declare(strict_types=1);

namespace local_aibridge\admin;

/**
 * Kafka topic prefix: only lower-case letters, digits and underscores.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_topicprefix extends \admin_setting_configtext {

    /**
     * Constructor.
     *
     * @param string $name
     * @param \lang_string $visiblename
     * @param \lang_string $description
     * @param string $default
     */
    public function __construct($name, $visiblename, $description, $default) {
        parent::__construct($name, $visiblename, $description, $default, PARAM_RAW_TRIMMED, 30);
    }

    /**
     * Validates the prefix.
     *
     * @param string $data
     * @return true|string
     */
    public function validate($data) {
        if (!\local_aibridge\streaming\topic_manager::valid((string)$data) || strlen((string)$data) > 60) {
            return get_string('errortopicprefix', 'local_aibridge');
        }
        return true;
    }
}

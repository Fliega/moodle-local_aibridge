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

namespace local_aibridge;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aibridge\privacy\provider;

/**
 * Privacy provider.
 *
 * @package    local_aibridge
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_aibridge\privacy\provider
 */
final class privacy_provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * Two learners with cubes and an alert in one course.
     *
     * @return array
     */
    private function setup_data(): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $a = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $b = $this->getDataGenerator()->create_and_enrol($course, 'student');
        /** @var \local_aibridge_generator $gen */
        $gen = $this->getDataGenerator()->get_plugin_generator('local_aibridge');
        foreach ([$a, $b] as $user) {
            $gen->create_metric(['courseid' => $course->id, 'userid' => $user->id, 'events' => 4]);
        }
        $gen->create_alert(['courseid' => $course->id, 'userid' => $a->id]);
        return [$course, $a, $b, \context_course::instance($course->id)];
    }

    /**
     * Every declared table, field and external location has a text, else the privacy registry shows an error.
     */
    public function test_metadata_strings(): void {
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('local_aibridge'));
        $this->assertNotEmpty($collection->get_collection());
        foreach ($collection->get_collection() as $item) {
            foreach ([$item->get_summary(), ...array_values($item->get_privacy_fields())] as $key) {
                $this->assertTrue(get_string_manager()->string_exists($key, 'local_aibridge'), $key);
            }
        }
    }

    /**
     * Contexts, users, export and deletion.
     */
    public function test_provider(): void {
        global $DB;
        [$course, $a, $b, $context] = $this->setup_data();
        $contextids = provider::get_contexts_for_userid((int)$a->id)->get_contextids();
        $this->assertContains((int)$context->id, array_map('intval', $contextids));

        $userlist = new userlist($context, 'local_aibridge');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([(int)$a->id, (int)$b->id], array_map('intval', $userlist->get_userids()));

        provider::export_user_data(new approved_contextlist($a, 'local_aibridge', [$context->id]));
        $data = writer::with_context($context)->get_data([get_string('pluginname', 'local_aibridge')]);
        $this->assertCount(1, $data->activity);
        $this->assertCount(1, $data->alerts);
        $alert = (array)$data->alerts[0];
        $stored = $DB->get_record('local_aibridge_alerts', ['userid' => $a->id]);
        $this->assertSame((float)$stored->baseline, $alert['usualevents']);
        $this->assertSame((float)$stored->recent, $alert['recentevents']);

        provider::delete_data_for_users(new approved_userlist($context, 'local_aibridge', [$a->id]));
        $this->assertSame(0, $DB->count_records('local_aibridge_metrics', ['userid' => $a->id]));
        $this->assertSame(0, $DB->count_records('local_aibridge_alerts', ['userid' => $a->id]));
        $this->assertSame(1, $DB->count_records('local_aibridge_metrics', ['userid' => $b->id]));

        provider::delete_data_for_all_users_in_context($context);
        $this->assertSame(0, $DB->count_records('local_aibridge_metrics', ['courseid' => $course->id]));
    }

    /**
     * Deleting a person's data also reaches external stores and drafts other people made about them.
     */
    public function test_deletion_beyond_own_rows(): void {
        global $DB;
        [$course, $a, $b, $context] = $this->setup_data();
        /** @var \local_aibridge_generator $gen */
        $gen = $this->getDataGenerator()->get_plugin_generator('local_aibridge');
        $alerta = $DB->get_field('local_aibridge_alerts', 'id', ['userid' => $a->id]);
        $alertb = $gen->create_alert(['courseid' => $course->id, 'userid' => $b->id])->id;
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $joba = local\jobs::queue('nudge', ['alertid' => (int)$alerta], $context->id);
        $jobb = local\jobs::queue('nudge', ['alertid' => (int)$alertb], $context->id);
        $DB->delete_records('local_aibridge_outbox');
        set_config('streamused', 1, 'local_aibridge');

        provider::delete_data_for_user(new approved_contextlist($a, 'local_aibridge', [$context->id]));
        $this->assertFalse($DB->record_exists('local_aibridge_jobs', ['id' => $joba]));
        $this->assertTrue($DB->record_exists('local_aibridge_jobs', ['id' => $jobb]));
        $tombstone = $DB->get_record('local_aibridge_outbox', ['priority' => 'tombstone'], '*', MUST_EXIST);
        $this->assertSame(local\pseudonym::of((int)$a->id), json_decode($tombstone->payload)->pseudonym);
    }

    /**
     * What the registry names is in the export: results of drafts, the edited share and check-ins the person sent. The
     * name of the learner is not.
     */
    public function test_export_of_a_teacher(): void {
        global $DB;
        [$course, $a, , $context] = $this->setup_data();
        $DB->update_record('user', (object)['id' => $a->id, 'firstname' => 'Anna Lena', 'lastname' => "O'Neill"]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $alertid = (int)$DB->get_field('local_aibridge_alerts', 'id', ['userid' => $a->id]);
        $text = "Dear anna, we have missed you. Annals of history are open, Ms O'Neill.";
        $DB->update_record('local_aibridge_alerts', (object)['id' => $alertid, 'status' => 'sent', 'senderid' => $teacher->id,
            'draft' => $text]);
        $row = ['userid' => $teacher->id, 'contextid' => $context->id, 'status' => 'done', 'auditid' => 0, 'timecreated' => time(),
            'timemodified' => time()];
        $jobs = [
            ['nudge', ['alertid' => $alertid], ['message' => $text]],
            ['nudge', ['alertid' => 0], ['message' => 'Dear Somebody']],
            ['summary', ['text' => 'Source'], ['summary' => 'p<0.05 & more']],
        ];
        foreach ($jobs as [$purpose, $request, $result]) {
            $DB->insert_record('local_aibridge_jobs', (object)($row + ['purpose' => $purpose, 'request' => json_encode($request),
                'result' => json_encode($result)]));
        }
        foreach ([0.25, null] as $ratio) {
            $DB->insert_record('local_aibridge_audit', (object)['userid' => $teacher->id, 'contextid' => $context->id,
                'purpose' => 'summary', 'provider' => 'mock', 'model' => 'm', 'prompthash' => 'x', 'editratio' => $ratio,
                'timecreated' => time()]);
        }

        $contextids = provider::get_contexts_for_userid((int)$teacher->id)->get_contextids();
        provider::export_user_data(new approved_contextlist($teacher, 'local_aibridge', $contextids));
        $data = writer::with_context($context)->get_data([get_string('pluginname', 'local_aibridge')]);
        $masked = 'Dear [learner], we have missed you. Annals of history are open, Ms [learner].';
        $this->assertSame([['message' => $masked], null, ['summary' => 'p<0.05 & more']], array_column($data->aijobs, 'result'));
        $this->assertSame([0.25, null], array_column($data->aicalls, 'editratio'));
        $this->assertCount(1, $data->checkins);
        $this->assertSame(['sent', $masked], [$data->checkins[0]['status'], $data->checkins[0]['message']]);
        $this->assertObjectNotHasProperty('alerts', $data);
        $this->assertDoesNotMatchRegularExpression("/Lena|Neill|Somebody/i", json_encode($data));

        // The draft of an alert that was dismissed is about the learner and not from the person who dismissed it.
        $DB->set_field('local_aibridge_alerts', 'status', 'dismissed', ['id' => $alertid]);
        writer::reset();
        provider::export_user_data(new approved_contextlist($teacher, 'local_aibridge', $contextids));
        $data = writer::with_context($context)->get_data([get_string('pluginname', 'local_aibridge')]);
        $this->assertSame(['dismissed', null], [$data->checkins[0]['status'], $data->checkins[0]['message']]);
    }

    /**
     * Every column is declared, except keys and technical ones. A new column has to be declared, or named here with a reason.
     */
    public function test_metadata_covers_all_columns(): void {
        $technical = [
            // State of the delivery of an event.
            'local_aibridge_outbox' => ['priority', 'retries', 'lasterror', 'nextattempt'],
            // Key and counter of a stored answer, and the name of the model.
            'local_aibridge_cache' => ['hash', 'model', 'hits'],
            // Number of the audit entry, which is declared itself.
            'local_aibridge_alerts' => ['auditid'],
            'local_aibridge_jobs' => ['auditid'],
            // List of the files of the archive. The events in them are declared as an external location.
            'local_aibridge_archives' => true,
        ];
        $declared = [];
        foreach (provider::get_metadata(new \core_privacy\local\metadata\collection('local_aibridge'))->get_collection() as $item) {
            $declared[$item->get_name()] = array_keys($item->get_privacy_fields());
        }
        $file = new \xmldb_file(dirname(__DIR__) . '/db/install.xml');
        $this->assertTrue($file->loadXMLStructure());
        $checked = 0;
        foreach ($file->getStructure()->getTables() as $table) {
            $name = $table->getName();
            if (($technical[$name] ?? null) === true) {
                continue;
            }
            $columns = array_map(static fn(\xmldb_field $field): string => $field->getName(), $table->getFields());
            $left = array_diff($columns, $declared[$name] ?? [], $technical[$name] ?? [], ['id']);
            $this->assertSame([], array_values($left), $name);
            $checked++;
        }
        $this->assertSame(6, $checked);
    }

    /**
     * Stored answers belong to nobody, but what was typed in a question can name a person. They go with the data of the course.
     */
    public function test_deletion_of_stored_answers(): void {
        global $DB;
        [$course, , , $context] = $this->setup_data();
        $other = \context_course::instance($this->getDataGenerator()->create_course()->id);
        $this->assertNotEquals($course->id, $other->instanceid);
        foreach (['here' => $context, 'there' => $other] as $hash => $place) {
            \local_aibridge\cache\semantic_cache::put($hash, (int)$place->id, 'tutor', 'm', 'Is Zoe right?', 'Yes', null);
        }
        $cache = \cache::make('local_aibridge', 'semantic');
        $this->assertSame('Yes', $cache->get('here'));

        provider::delete_data_for_all_users_in_context($context);

        $this->assertSame(['there'], $DB->get_fieldset('local_aibridge_cache', 'hash', []));
        $this->assertFalse($cache->get('here'));
        $this->assertSame('Yes', $cache->get('there'));
    }
}

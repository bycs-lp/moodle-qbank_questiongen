<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace qbank_questiongen\local;

use Locale;
use qbank_questiongen\form\story_form;
use stdClass;

/**
 * Utility class for qbank_questiongen.
 *
 * @package    qbank_questiongen
 * @copyright  2025 ISB Bayern
 * @author     Philipp Memmel
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class utils {
    /** @var int Maximum number of characters of the pedagogical requirements. */
    public const MAX_PEDAGOGY_LENGTH = 4000;

    /** @var int Maximum JSON size in bytes of a stored selection snapshot (1 MiB). */
    public const MAX_SNAPSHOT_BYTES = 1048576;

    /** @var int Maximum JSON size in bytes of the whole catalogue; the rest of the snapshot is reserved for the user's input. */
    public const MAX_CATALOGUE_BYTES = self::MAX_SNAPSHOT_BYTES - 65536;

    /**
     * Read validated presets whose question types are currently installed.
     *
     * @param array|null $presets Already loaded preset records
     * @return array Preset snapshots indexed by ID
     */
    public static function get_preset_catalogue(?array $presets = null): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/question/engine/bank.php');
        $catalogue = [];
        // XML was validated when saved; catalogue reads only check stored metadata and current plugin availability.
        foreach ($presets ?? $DB->get_records('qbank_questiongen_preset', null, 'name, id') as $preset) {
            if (empty($preset->qtype) || !\question_bank::is_qtype_installed($preset->qtype)) {
                continue;
            }
            // Resolve language placeholders without changing records that the caller may still need unmodified.
            $preset = clone $preset;
            $preset->primer = self::filter_prompts($preset->primer);
            $preset->instructions = self::filter_prompts($preset->instructions);
            $preset->selectiondescription = self::filter_prompts($preset->selectiondescription ?: $preset->instructions);
            $catalogue[$preset->id] = $preset;
        }
        return $catalogue;
    }

    /**
     * Check whether the catalogue of all presets fits into an automatic selection snapshot.
     *
     * Enforced whenever presets are saved, so automatic selection is possible even without a type filter.
     *
     * @param array|null $presets Preset records indexed by ID; all stored presets if null
     * @return bool True if the catalogue does not exceed MAX_CATALOGUE_BYTES
     */
    public static function catalogue_fits(?array $presets = null): bool {
        $catalogue = self::get_preset_catalogue($presets);
        return strlen(json_encode($catalogue, JSON_THROW_ON_ERROR)) <= self::MAX_CATALOGUE_BYTES;
    }

    /**
     * Prepare immutable automatic-selection data in the submitting user's language.
     *
     * @param stdClass $data Submitted form data
     * @param array|null $catalogue Catalogue already loaded for this request
     * @return stdClass Task snapshot
     */
    public static function prepare_selection(stdClass $data, ?array $catalogue = null): stdClass {
        $pedagogy = trim($data->pedagogy ?? '');
        if (\core_text::strlen($pedagogy) > self::MAX_PEDAGOGY_LENGTH) {
            throw new questiongen_exception('errortexttoolong', 'qbank_questiongen', '', self::MAX_PEDAGOGY_LENGTH);
        }
        $qtypes = (array) ($data->qtypes ?? []);
        $catalogue ??= self::get_preset_catalogue();
        // Reject stale or unknown restrictions before filtering; an empty explicit selection means all available types.
        if (array_diff($qtypes, array_column($catalogue, 'qtype'))) {
            throw new \invalid_parameter_exception('Invalid question type filter');
        }
        if ($qtypes) {
            $catalogue = array_filter($catalogue, fn($preset) => in_array($preset->qtype, $qtypes, true));
        }
        if (!$catalogue) {
            throw new \invalid_parameter_exception('No suitable presets');
        }
        // Freeze candidates and guidance for this batch; later administrative changes must not alter queued requests.
        $snapshot = (object) ['catalogue' => $catalogue, 'pedagogy' => $pedagogy, 'qtypes' => $qtypes];
        if (strlen(json_encode($snapshot, JSON_THROW_ON_ERROR)) > self::MAX_SNAPSHOT_BYTES) {
            throw new questiongen_exception('errorselectioncataloguesize', 'qbank_questiongen');
        }
        return $snapshot;
    }

    /**
     * Stores the data from the story_form.php form in the qbank_questiongen table.
     *
     * @param stdClass $data the data submitted by the form
     * @param stdClass|null $selection Validated selection snapshot, stored once per batch
     * @return array the questiongen ids of the records that have been inserted into the DB
     */
    public static function store_questiongen_data(stdClass $data, ?stdClass $selection = null): array {
        global $DB, $USER;
        // ID of the selected preset.
        $preset = $data->preset ?? 0;
        $automatic = (int) ($data->selectionmode ?? story_form::SELECTION_FIXED) === story_form::SELECTION_AUTOMATIC;
        if ($automatic && $selection === null) {
            throw new \coding_exception('Automatic preset selection requires the snapshot validated by the form');
        }
        $transaction = $DB->start_delegated_transaction();

        // Create the DB entry.
        $dbrecord = new \stdClass();
        $dbrecord->mode = $data->mode;
        $dbrecord->numoftries = get_config('qbank_questiongen', 'numoftries');
        $dbrecord->aiidentifier = !empty($data->addidentifier) ? 1 : 0;
        $dbrecord->category = explode(',', $data->category)[0];
        $dbrecord->userid = $USER->id;
        $dbrecord->timecreated = \core\di::get(\core\clock::class)->time();
        $dbrecord->timemodified = $dbrecord->timecreated;
        $dbrecord->tries = 1;
        $dbrecord->selectionmode = $automatic ? story_form::SELECTION_AUTOMATIC : story_form::SELECTION_FIXED;

        if (intval($data->mode) === story_form::QUESTIONGEN_MODE_TOPIC) {
            $dbrecord->story = self::filter_prompts($data->topic);
        } else if (intval($data->mode) === story_form::QUESTIONGEN_MODE_STORY) {
            $dbrecord->story = self::filter_prompts($data->story);
        } else {
            // If the story should be created from course contents, we just leave the story field empty.
            // It will be filled from inside the adhoc task later on.
            $dbrecord->story = '';
        }

        $dbrecord->llmresponse = '';
        $dbrecord->success = '';
        // Automatic mode fills these fields only after choosing a preset; fixed mode retains the submitted prompt edits.
        $dbrecord->primer = $automatic ? '' : self::filter_prompts($data->{'primer' . $preset});
        $dbrecord->instructions = $automatic ? '' : self::filter_prompts($data->{'instructions' . $preset});
        $dbrecord->example = $automatic ? '' : $data->{'example' . $preset};
        $dbrecord->selectedpresetid = $automatic ? null : $preset;

        $i = 0;
        $questiongenids = [];
        while ($i < $data->numofquestions) {
            $dbrecord->uniqid = uniqid($USER->id, true);
            // Store the shared snapshot once, in plugin data rather than task customdata that Core may log.
            $dbrecord->selectiondata = $i === 0 && $selection ? json_encode($selection, JSON_THROW_ON_ERROR) : null;

            $insertedid = $DB->insert_record('qbank_questiongen', $dbrecord);
            if ($insertedid === 0) {
                throw new \moodle_exception('There was an error when storing the genai processing data to db.');
            }
            $questiongenids[] = $insertedid;

            $i++;
        }
        $transaction->allow_commit();
        return $questiongenids;
    }

    /**
     * Applies local filters to the prompts.
     *
     * For example, replaces {{currentlang}} by the current language of the user.
     *
     * @param string $prompt The prompt to filter
     * @return string The filtered prompt
     */
    public static function filter_prompts(string $prompt): string {
        return str_replace('{{currentlang}}', Locale::getDisplayLanguage(current_language(), 'en'), $prompt);
    }
}

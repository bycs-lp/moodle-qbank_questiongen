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

use SimpleXMLElement;
use stdClass;

/**
 * Class to handle the import of generated questions in XML format.
 *
 * @package    qbank_questiongen
 * @copyright  ISB Bayern, 2024
 * @author     Dr. Peter Mayer
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class xml_importer {
    /** @var string[] MIME types accepted for embedded files; question file areas can serve them inline. */
    private const ALLOWED_FILE_TYPES = ['image/gif', 'image/jpeg', 'image/png', 'image/webp'];

    /**
     * Resolve a single question without writing to the question bank.
     * Embedded files are excluded from type detection to avoid creating draft files.
     *
     * @param string $xml Moodle XML document
     * @return stdClass Derived internal Moodle question type
     * @throws \invalid_parameter_exception If the document cannot be used as a question preset
     */
    public static function validate_question(string $xml): stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/question/engine/bank.php');
        require_once($CFG->dirroot . '/question/format/xml/format.php');

        if (strlen($xml) > preset_transfer::MAX_FIELD_BYTES || trim($xml) === '') {
            throw new \invalid_parameter_exception('Invalid question XML size');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            // Do not fetch network resources or accept DTDs; the import contract is a self-contained quiz document.
            if (!$document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
                throw new \invalid_parameter_exception('Invalid question XML document');
            }
            $root = $document->documentElement;
            if ($root->tagName !== 'quiz' || $root->namespaceURI) {
                throw new \invalid_parameter_exception('Expected a quiz document');
            }
            $elements = [];
            // Count direct child elements, ignoring formatting whitespace and comments around the single question.
            foreach ($root->childNodes as $node) {
                if ($node instanceof \DOMElement) {
                    $elements[] = $node;
                }
            }
            if (count($elements) !== 1 || $elements[0]->tagName !== 'question' || $elements[0]->namespaceURI) {
                throw new \invalid_parameter_exception('Expected exactly one question');
            }
            $xmltype = $elements[0]->getAttribute('type');
            if ($xmltype === '' || in_array($xmltype, ['category', 'description'])) {
                throw new \invalid_parameter_exception('Unsupported question type');
            }
            // The legacy image path can create draft files while reading, so it is not accepted for validation.
            if ($document->getElementsByTagName('image_base64')->length) {
                throw new \invalid_parameter_exception('Legacy image fields are not supported');
            }
            // Remove embedded files from this parser copy only; snapshot the live node list before removing its nodes.
            foreach (iterator_to_array($document->getElementsByTagName('file')) as $file) {
                $content = $file->getAttribute('encoding') === 'base64' ? base64_decode($file->textContent, true) : false;
                // The import stores these files unchanged, so only raster images matching name and content are accepted.
                if ($content === false || !self::is_allowed_file($file->getAttribute('name'), $content)) {
                    throw new \invalid_parameter_exception('Invalid embedded file');
                }
                $file->parentNode->removeChild($file);
            }
            $format = new \qformat_xml();
            // Core readers can print diagnostics; expose a field error instead of rendering uploaded XML or parser output.
            ob_start();
            try {
                $questions = $format->readquestions([$document->saveXML()]);
            } catch (\Throwable $exception) {
                throw new \invalid_parameter_exception('Cannot read question XML');
            } finally {
                ob_end_clean();
            }
            if ($format->importerrors || !is_array($questions) || count($questions) !== 1) {
                throw new \invalid_parameter_exception('Cannot read a single question');
            }
            $qtype = $questions[0]->qtype ?? '';
            if (!\question_bank::is_qtype_installed($qtype) || in_array($qtype, ['category', 'description', 'missingtype'])) {
                throw new \invalid_parameter_exception('Question type is not installed');
            }
            return (object) ['qtype' => $qtype];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Check that an embedded file is an allowed image whose content matches its file name.
     *
     * @param string $filename File name from the XML
     * @param string $content Decoded file content
     * @return bool True if the file may be imported
     */
    private static function is_allowed_file(string $filename, string $content): bool {
        $mimetype = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        return in_array($mimetype, self::ALLOWED_FILE_TYPES, true) && mimeinfo('type', $filename) === $mimetype;
    }

    /**
     * Parse the XML questions.
     *
     * @param int $categoryid the question category to import the question to
     * @param stdClass $llmresponse the LLM response object that contains the question XML
     * @param bool $addidentifier if the question should be prefixed
     * @return true on success, false otherwise
     */
    public static function parse_questions(
        int $categoryid,
        stdClass $llmresponse,
        bool $addidentifier,
    ): bool {
        global $CFG, $DB;

        try {
            $actual = self::validate_question($llmresponse->text);
            // Compare resolved qtypes rather than XML spellings, allowing Core aliases such as matching/match.
            if (
                isset($llmresponse->expectedtype) &&
                $actual->qtype !== $llmresponse->expectedtype->qtype
            ) {
                return false;
            }
        } catch (\invalid_parameter_exception $exception) {
            return false;
        }

        $category = $DB->get_record('question_categories', ['id' => $categoryid], '*', MUST_EXIST);
        $context = \context::instance_by_id($category->contextid);
        // Recheck permission at the write boundary, including calls that do not originate from the generation form.
        require_capability('moodle/question:add', $context);
        // Eventually add a prefix to the question title. We have to do this in the XML before importing.
        $llmresponse->text = self::add_aiidentifiers($llmresponse->text, $addidentifier);

        $fileformat = 'xml';
        // Core's importer expects a filename; use a Moodle-managed temporary directory, not a client-supplied path.
        $filedir = make_request_directory();
        $realfilename = uniqid() . "." . $fileformat;
        $importfile = $filedir . '/' . $realfilename;
        $filecreated = file_put_contents($importfile, $llmresponse->text);

        $formatfile = $CFG->dirroot . '/question/format/xml/format.php';
        if (!is_readable($formatfile)) {
            throw new \moodle_exception('formatnotfound', 'question', '', $fileformat);
        }

        require_once($formatfile);

        // XML validity does not make its HTML trusted. Clean the parsed editor fields before Core stores them;
        // plain-text fields such as names and short answers must stay unchanged.
        $qformat = new class ($context) extends \qformat_xml {
            /**
             * Create the importer.
             *
             * @param \context $targetcontext Context of the target question category
             */
            public function __construct(
                /** @var \context Context of the target question category. */
                private readonly \context $targetcontext
            ) {
            }

            #[\Override]
            public function readquestions($lines) {
                // Core derives the qtype import method from the class name, so parse with a plain XML format object.
                $reader = new \qformat_xml();
                $questions = $reader->readquestions($lines);
                $this->importerrors = $reader->importerrors;
                return array_map(fn($question) => $this->clean_editor_fields($question), $questions);
            }

            /**
             * Clean all editor fields of a parsed question, including nested answers, hints and subquestions.
             *
             * Editor fields are either arrays with text and format or a text property with a sibling "<name>format".
             *
             * @param array|object $data Parsed question data
             * @return array|object The data with cleaned editor fields
             */
            private function clean_editor_fields(array|object $data): array|object {
                foreach ($data as $key => $value) {
                    if (is_array($value) && isset($value['text'], $value['format']) && is_string($value['text'])) {
                        [$value['text'], $value['format']] = $this->clean_html($value['text'], (string) $value['format']);
                    } else if (is_string($value) && is_object($data) && isset($data->{$key . 'format'})) {
                        [$value, $format] = $this->clean_html($value, (string) $data->{$key . 'format'});
                        $data->{$key . 'format'} = $format;
                    } else if (is_array($value) || is_object($value)) {
                        $value = $this->clean_editor_fields($value);
                    } else {
                        continue;
                    }
                    if (is_object($data)) {
                        $data->$key = $value;
                    } else {
                        $data[$key] = $value;
                    }
                }
                return $data;
            }

            /**
             * Clean one formatted text.
             *
             * @param string $text Text in the given format
             * @param string $format One of the FORMAT_* constants, which Core defines as strings
             * @return array Cleaned text and its resulting format
             */
            private function clean_html(string $text, string $format): array {
                if ($format === FORMAT_PLAIN) {
                    return [$text, $format];
                }
                if ($format === FORMAT_MARKDOWN) {
                    // Store the cleaned rendering as HTML so it is not interpreted as Markdown again.
                    $text = format_text($text, FORMAT_MARKDOWN, [
                        'context' => $this->targetcontext, 'filter' => false, 'noclean' => false, 'para' => false,
                    ]);
                    $format = FORMAT_HTML;
                }
                return [clean_text($text, FORMAT_HTML), $format];
            }
        };

        // Load data into class.
        $qformat->setCategory($category);
        $qformat->setContexts([$context]);
        $qformat->setFilename($importfile);
        $qformat->setRealfilename($realfilename);
        $qformat->setStoponerror(true);
        $qformat->set_display_progress(false);

        // Core importers also print error notices containing generated content such as question names;
        // keep all of it out of the background task log.
        ob_start();
        try {
            $imported = $qformat->importpreprocess() && $qformat->importprocess() && $qformat->importpostprocess();
        } finally {
            ob_end_clean();
        }
        if (!$imported) {
            mtrace('[qbank_questiongen] The generated question could not be imported.');
            return false;
        }

        $eventparams = [
            'contextid' => $qformat->category->contextid,
            'other' => ['format' => $fileformat, 'categoryid' => $qformat->category->id],
        ];

        $event = \core\event\questions_imported::create($eventparams);
        $event->trigger();
        return true;
    }

    /**
     * Helper function add AI identifiers to the question title and as tag.
     *
     * We cannot hook into the XML importing mechanism of moodle. We also cannot easily get the id of the imported question.
     * So we're left with adding the identifier straight to the XML before importing the questions.
     * This function adds an AI identifier prefix (admin setting) to the question title if the user has selected it.
     * If the tag subsystem is enabled in the moodle instance and the related admin setting is set it will also add a tag
     * (independent of what the user has selected or not).
     *
     * @param string $xmlquestionasstring the question as XML string
     * @param bool $addidentifier if the user wants to add an identifier to the question title
     * @return string the altered XML string
     */
    public static function add_aiidentifiers(string $xmlquestionasstring, bool $addidentifier): string {
        $aiidentifier = get_config('qbank_questiongen', 'aiidentifier');
        $aiidentifiertag = get_config('qbank_questiongen', 'aiidentifiertag');

        if (empty($aiidentifier) && empty($aiidentifiertag)) {
            return $xmlquestionasstring;
        }

        $xmlasobject = new SimpleXMLElement($xmlquestionasstring);
        // If the user chose to add an identifier to the question title and the global admin setting provides a proper identifier,
        // we add this to the question title.
        if (!empty($aiidentifier) && $addidentifier) {
            if (
                !isset($xmlasobject->question)
                || !isset($xmlasobject->question->name)
                || !isset($xmlasobject->question->name->text)
            ) {
                // The XML could be broken, so we just output some debugging and return.
                debugging('Could not add an AI identifier because the XML is broken. Parsed XML:');
                debugging($xmlasobject->asXML());
            }
            $xmlasobject->question->name->text = $aiidentifier . $xmlasobject->question->name->text;
        }
        // If we have a global identifier for tags, we add a tag, no matter what the user chose.
        if (!empty($aiidentifiertag)) {
            if (!isset($xmlasobject->tags)) {
                $xmlasobject->question->addChild('tags');
            }
            $tagelement = $xmlasobject->question->tags->addChild('tag');
            $tagelement->addChild('text', $aiidentifiertag);
        }
        return $xmlasobject->asXML();
    }
}

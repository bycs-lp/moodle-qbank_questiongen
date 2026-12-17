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

use core_question\local\bank\question_bank_helper;
use qbank_questiongen\form\story_form;
use stdClass;

/**
 * Unit tests for the question_generator class.
 *
 * @package   qbank_questiongen
 * @copyright 2025 ISB Bayern
 * @author    Philipp Memmel
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_generator_test extends \advanced_testcase {
    /**
     * Tests that render_system_prompt correctly handles the placeholders and the sendexistingquestions block.
     *
     * @param string $template the system prompt template to render
     * @param bool $sendexistingquestions whether the existing questions block should be included
     * @param array $values the scalar placeholder values
     * @param string[] $expectedcontains strings that must appear in the rendered output
     * @param string[] $expectednotcontains strings that must not appear in the rendered output
     * @dataProvider render_system_prompt_provider
     * @covers \qbank_questiongen\local\question_generator::render_system_prompt
     * @covers \qbank_questiongen\local\question_generator::substitute_placeholders
     * @covers \qbank_questiongen\local\question_generator::get_default_system_prompt
     */
    public function test_render_system_prompt(
        string $template,
        bool $sendexistingquestions,
        array $values,
        array $expectedcontains,
        array $expectednotcontains
    ): void {
        $rendered = question_generator::render_system_prompt($template, $sendexistingquestions, $values);
        foreach ($expectedcontains as $expected) {
            $this->assertStringContainsString($expected, $rendered);
        }
        foreach ($expectednotcontains as $notexpected) {
            $this->assertStringNotContainsString($notexpected, $rendered);
        }
    }

    /**
     * Data provider for test_render_system_prompt.
     *
     * @return array[]
     */
    public static function render_system_prompt_provider(): array {
        $default = question_generator::get_default_system_prompt();
        $primer = 'Test primer';
        $instructions = 'Test instructions';
        // The example deliberately contains XML special characters (<, >, ", &) that a templating engine like
        // Mustache would HTML-escape. We assert further down that they survive verbatim.
        $example = '<question type="multichoice"><text>2 < 3 && "true"</text></question>';
        $existingjson = '[{"title":"Q1","question_text":"Some text"}]';

        $values = [
            'primer' => $primer,
            'instructions' => $instructions,
            'example' => $example,
            'existingquestionsjson' => '',
        ];

        return [
            'no_existing_questions' => [
                'template' => $default,
                'sendexistingquestions' => false,
                'values' => $values,
                'expectedcontains' => [$primer, $instructions, $example],
                'expectednotcontains' => ['ALREADY EXISTING QUESTIONS', '{{primer}}', '{{example}}'],
            ],
            'with_existing_questions' => [
                'template' => $default,
                'sendexistingquestions' => true,
                'values' => array_merge($values, ['existingquestionsjson' => $existingjson]),
                'expectedcontains' => [$primer, $instructions, $example, 'ALREADY EXISTING QUESTIONS', $existingjson],
                'expectednotcontains' => ['{{existingquestionsjson}}'],
            ],
        ];
    }

    /**
     * Tests that placeholder values - especially the example XML - are substituted verbatim and never escaped.
     *
     * This is a regression test for the previous Mustache based implementation which would HTML-escape values in
     * double curly braces (e.g. turning "<" into "&lt;"), silently corrupting the example XML sent to the LLM.
     *
     * @covers \qbank_questiongen\local\question_generator::render_system_prompt
     * @covers \qbank_questiongen\local\question_generator::substitute_placeholders
     */
    public function test_placeholders_are_not_escaped(): void {
        $example = '<question type="multichoice"><text>2 < 3 && "quoted"</text></question>';

        // Via the plain substitute_placeholders helper.
        $substituted = question_generator::substitute_placeholders('EXAMPLE: {{example}}', ['example' => $example]);
        $this->assertSame('EXAMPLE: ' . $example, $substituted);

        // And via the full system prompt rendering, including the conditional block.
        $rendered = question_generator::render_system_prompt(
            question_generator::get_default_system_prompt(),
            false,
            [
                'primer' => 'p',
                'instructions' => 'i',
                'example' => $example,
                'existingquestionsjson' => '',
            ]
        );
        // The XML must appear byte for byte, i.e. it must NOT have been HTML-escaped.
        $this->assertStringContainsString($example, $rendered);
        $this->assertStringNotContainsString('&lt;', $rendered);
        $this->assertStringNotContainsString('&amp;', $rendered);
        $this->assertStringNotContainsString('&quot;', $rendered);
    }

    /**
     * Tests that placeholders contained in a value are not replaced again.
     *
     * @covers \qbank_questiongen\local\question_generator::substitute_placeholders
     */
    public function test_placeholders_in_values_are_not_replaced(): void {
        $this->assertSame(
            'P:{{example}}|E:x',
            question_generator::substitute_placeholders('P:{{primer}}|E:{{example}}', ['primer' => '{{example}}', 'example' => 'x'])
        );
    }

    /**
     * Tests that values with special characters end up in the prompts exactly as they are.
     *
     * @param string $value the value to insert into all placeholders
     * @dataProvider special_characters_provider
     * @covers \qbank_questiongen\local\question_generator::render_system_prompt
     * @covers \qbank_questiongen\local\question_generator::substitute_placeholders
     */
    public function test_special_characters_are_inserted_verbatim(string $value): void {
        $template = 'P:{{primer}}|I:{{instructions}}|E:{{example}}|'
            . '{{#sendexistingquestions}}J:{{existingquestionsjson}}{{/sendexistingquestions}}';
        $values = [
            'primer' => $value,
            'instructions' => $value,
            'example' => $value,
            'existingquestionsjson' => $value,
        ];

        $this->assertSame(
            'P:' . $value . '|I:' . $value . '|E:' . $value . '|J:' . $value,
            question_generator::render_system_prompt($template, true, $values)
        );
        $this->assertSame(
            'P:' . $value . '|I:' . $value . '|E:' . $value . '|',
            question_generator::render_system_prompt($template, false, $values)
        );
        $this->assertSame(
            'S:' . $value,
            question_generator::substitute_placeholders('S:{{story}}', ['story' => $value])
        );
    }

    /**
     * Data provider for test_special_characters_are_inserted_verbatim.
     *
     * @return array[]
     */
    public static function special_characters_provider(): array {
        return [
            'umlauts_and_quotes' => ["#'ßÄöü\""],
            'html' => ['<p class="x">a &amp; b<br></p>'],
            'latex' => ['\(\frac{1}{2}\) and \[x^{2}\], $1, \1, ${1}, \\\\'],
            'json' => ['{"a":"b {{primer}}","c":[1,{"d":null}]}'],
            'xml' => ['<question type="multichoice"><text>2 < 3 && "true"</text><![CDATA[x]]></question>'],
            'block_markers' => ['{{#sendexistingquestions}}x{{/sendexistingquestions}}'],
        ];
    }

    /**
     * Tests the functionality that substitutes certain placeholders in a string.
     *
     * @covers \qbank_questiongen\local\question_generator::generate_question
     * @covers \qbank_questiongen\local\question_generator::get_default_system_prompt
     * @covers \qbank_questiongen\local\question_generator::get_default_usermessage_topic
     * @covers \qbank_questiongen\local\question_generator::get_default_usermessage_content
     * @covers \qbank_questiongen\local\question_generator::get_default_usermessage_sources
     * @group baseline
     */
    public function test_generate_question(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('provider', 'local_ai_manager', 'qbank_questiongen');
        set_config('systemprompt', question_generator::get_default_system_prompt(), 'qbank_questiongen');
        set_config('usermessagetopic', question_generator::get_default_usermessage_topic(), 'qbank_questiongen');
        set_config('usermessagecontent', question_generator::get_default_usermessage_content(), 'qbank_questiongen');
        set_config('usermessagesources', question_generator::get_default_usermessage_sources(), 'qbank_questiongen');

        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $qbankcminfo = question_bank_helper::create_default_open_instance($course, 'testquestionbank');
        $questionplugingenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $questioncategory = $questionplugingenerator->create_question_category(['contextid' => $qbankcminfo->context->id]);
        $questioncategory2 = $questionplugingenerator->create_question_category(['contextid' => $qbankcminfo->context->id]);

        $generatedxmlfixture = file_get_contents($CFG->dirroot . '/question/bank/questiongen/tests/fixtures/multichoice.xml');
        $questiongenerator = $this->getMockBuilder(question_generator::class)
            ->setConstructorArgs([$qbankcminfo->context->id])->onlyMethods(['retrieve_llm_response'])->getMock();
        $questiongenerator->method('retrieve_llm_response')->willReturn(['generatedquestiontext' => $generatedxmlfixture,
            'errormessage' => '']);

        $dataobject = new stdClass();
        $dataobject->mode = story_form::QUESTIONGEN_MODE_TOPIC;
        $dataobject->category = $questioncategory->id;
        $dataobject->numoftries = 3;
        $dataobject->story = 'French revolution';
        // We import our initial presets and use the first one (for multiple choice question) for testing.
        // In reality the user is able to manipulate each of the preset entries, but we don't want to test that here.
        $presetjson = json_decode(file_get_contents($CFG->dirroot . '/question/bank/questiongen/db/initial_presets.json'))[0];
        $this->assertEquals('Multiple choice question', $presetjson->name);
        $dataobject->primer = $presetjson->primer;
        $dataobject->instructions = $presetjson->instructions;
        $dataobject->example = $presetjson->example;

        // Test topic mode without existing questions.
        $questionobject = $questiongenerator->generate_question($dataobject, false);
        $this->assertEquals($generatedxmlfixture, $questionobject->text);
        $this->assertEquals($presetjson->primer, $questionobject->primer);
        $this->assertEquals($presetjson->instructions, $questionobject->instructions);
        $this->assertEquals($presetjson->example, $questionobject->example);
        // The system prompt contains primer, instructions and example, but not the concrete generation instruction.
        $this->assertStringContainsString($dataobject->primer, $questionobject->systemprompt);
        $this->assertStringContainsString($dataobject->instructions, $questionobject->systemprompt);
        // The example XML must be contained verbatim, i.e. it must not have been escaped by any templating engine.
        $this->assertStringContainsString($dataobject->example, $questionobject->systemprompt);
        $this->assertStringNotContainsString('ALREADY EXISTING QUESTIONS', $questionobject->systemprompt);
        $this->assertEmpty($questionobject->questiontextsinqbankprompt);
        $this->assertStringNotContainsString('QUESTION GENERATION MODE', $questionobject->systemprompt);
        // The concrete instruction and the story go into the user message. In topic mode this is the topic template.
        $this->assertStringContainsString('QUESTION GENERATION MODE - TOPIC', $questionobject->storyprompt);
        $this->assertStringContainsString($dataobject->story, $questionobject->storyprompt);
        $this->assertStringNotContainsString('QUESTION GENERATION MODE - CONTENTS', $questionobject->storyprompt);

        // Now test if sending questions as context works.
        $questionplugingenerator->create_question(
            'essay',
            null,
            [
                'category' => $questioncategory->id,
                'name' => 'Test question 1',
                'questiontext' => ['text' => 'Write some intelligent stuff', 'format' => FORMAT_MOODLE],
            ]
        );
        $questionplugingenerator->create_question(
            'essay',
            null,
            [
                'category' => $questioncategory->id,
                'name' => 'Test question 2',
                'questiontext' => ['text' => 'Write some more intelligent stuff', 'format' => FORMAT_MOODLE],
            ]
        );
        $questionplugingenerator->create_question(
            'essay',
            null,
            [
                'category' => $questioncategory2->id,
                'name' => 'Test question 3',
                'questiontext' => ['text' => 'This question should not be sent, because it\'s in a different category',
                    'format' => FORMAT_MOODLE],
            ]
        );
        $questionobject = $questiongenerator->generate_question($dataobject, true);
        $this->assertEquals($generatedxmlfixture, $questionobject->text);
        $this->assertStringContainsString('ALREADY EXISTING QUESTIONS', $questionobject->systemprompt);
        $this->assertStringContainsString('Test question 1', $questionobject->questiontextsinqbankprompt);
        $this->assertStringContainsString('Test question 1', $questionobject->systemprompt);
        $this->assertStringContainsString('Write some intelligent stuff', $questionobject->systemprompt);
        $this->assertStringContainsString('Test question 2', $questionobject->systemprompt);
        $this->assertStringContainsString('Write some more intelligent stuff', $questionobject->systemprompt);
        $this->assertStringNotContainsString('Test question 3', $questionobject->systemprompt);
        $this->assertStringNotContainsString(
            'This question should not be sent, because it\'s in a different category',
            $questionobject->systemprompt
        );

        // Test story mode. The generation instruction now lives in the user message, not the system prompt.
        $dataobject->mode = story_form::QUESTIONGEN_MODE_STORY;
        $dataobject->story = 'This is a lot of content that the LLM can use to generate questions from.';
        $questionobject = $questiongenerator->generate_question($dataobject, false);
        $this->assertEquals($generatedxmlfixture, $questionobject->text);
        $this->assertEquals($presetjson->primer, $questionobject->primer);
        $this->assertEquals($presetjson->instructions, $questionobject->instructions);
        $this->assertEquals($presetjson->example, $questionobject->example);
        $this->assertStringContainsString($presetjson->primer, $questionobject->systemprompt);
        $this->assertStringNotContainsString('QUESTION GENERATION MODE', $questionobject->systemprompt);
        $this->assertStringContainsString('QUESTION GENERATION MODE - CONTENTS', $questionobject->storyprompt);
        $this->assertStringContainsString('START OF USER PROVIDED CONTENT', $questionobject->storyprompt);
        $this->assertStringContainsString($dataobject->story, $questionobject->storyprompt);
        $this->assertStringNotContainsString('QUESTION GENERATION MODE - TOPIC', $questionobject->storyprompt);

        // Test course contents mode: the content of the selected sources is added by local_ai_content, so the user message
        // only refers to it.
        $dataobject->mode = story_form::QUESTIONGEN_MODE_COURSECONTENTS;
        $dataobject->story = '';
        $questionobject = $questiongenerator->generate_question($dataobject, false, '12,13');
        $this->assertEquals($generatedxmlfixture, $questionobject->text);
        $this->assertStringContainsString('QUESTION GENERATION MODE - COURSE CONTENTS', $questionobject->storyprompt);
        $this->assertStringNotContainsString('START OF USER PROVIDED CONTENT', $questionobject->storyprompt);
        $this->assertStringNotContainsString('QUESTION GENERATION MODE - TOPIC', $questionobject->storyprompt);
    }

    /**
     * Tests that the line breaks of the prompt templates are normalized, but the values are inserted as they are.
     *
     * @covers \qbank_questiongen\local\question_generator::generate_question
     */
    public function test_generate_question_normalizes_template_line_breaks(): void {
        $this->resetAfterTest();
        set_config('provider', 'local_ai_manager', 'qbank_questiongen');
        set_config('systemprompt', "A\r\n{{primer}}\rB", 'qbank_questiongen');
        set_config('usermessagetopic', "C\r\n{{story}}", 'qbank_questiongen');
        set_config('usermessagecontent', 'D', 'qbank_questiongen');

        $questiongenerator = $this->getMockBuilder(question_generator::class)
            ->setConstructorArgs([\context_system::instance()->id])->onlyMethods(['retrieve_llm_response'])->getMock();
        $questiongenerator->method('retrieve_llm_response')->willReturn(['generatedquestiontext' => '', 'errormessage' => '']);

        // The mode is read from the database as a string.
        $dataobject = (object) [
            'mode' => (string) story_form::QUESTIONGEN_MODE_TOPIC,
            'story' => "x\r\ny",
            'primer' => "p\r\nq",
            'instructions' => 'i',
            'example' => 'e',
        ];
        $questionobject = $questiongenerator->generate_question($dataobject, false);
        $this->assertSame("A\np\r\nq\nB", $questionobject->systemprompt);
        $this->assertSame("C\nx\r\ny", $questionobject->storyprompt);
    }

    /**
     * Tests that {{currentlang}} is replaced in the prompt templates.
     *
     * @covers \qbank_questiongen\local\question_generator::generate_question
     */
    public function test_generate_question_replaces_currentlang(): void {
        $this->resetAfterTest();
        set_config('provider', 'local_ai_manager', 'qbank_questiongen');
        set_config('systemprompt', 'S:{{currentlang}}', 'qbank_questiongen');
        set_config('usermessagecontent', 'U:{{currentlang}}', 'qbank_questiongen');

        $questiongenerator = $this->getMockBuilder(question_generator::class)
            ->setConstructorArgs([\context_system::instance()->id])->onlyMethods(['retrieve_llm_response'])->getMock();
        $questiongenerator->method('retrieve_llm_response')->willReturn(['generatedquestiontext' => '', 'errormessage' => '']);

        $dataobject = (object) [
            'mode' => story_form::QUESTIONGEN_MODE_STORY,
            'story' => 's',
            'primer' => 'p',
            'instructions' => 'i',
            'example' => 'e',
        ];
        $questionobject = $questiongenerator->generate_question($dataobject, false);
        $this->assertSame('S:English', $questionobject->systemprompt);
        $this->assertSame('U:English', $questionobject->storyprompt);
    }
}

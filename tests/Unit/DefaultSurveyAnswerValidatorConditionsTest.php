<?php

namespace AsimNet\Schemava\Tests\Unit;

use AsimNet\Schemava\Models\SurveySchema;
use AsimNet\Schemava\Support\DefaultSurveyAnswerValidator;
use AsimNet\Schemava\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Conditionally required questions: enforced when the browser certainly showed
 * them as editable, never enforced when that is false or undecidable.
 */
class DefaultSurveyAnswerValidatorConditionsTest extends TestCase
{
    private const HAS_CAR = ['type' => 'radiogroup', 'name' => 'has_car', 'choices' => ['yes', 'no'], 'isRequired' => true];

    private const PLATE = ['type' => 'text', 'name' => 'plate', 'isRequired' => true, 'visibleIf' => "({has_car} = 'yes')"];

    /**
     * @param  array<int, array<string, mixed>>  $pages
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function errors(array $pages, array $data): array
    {
        $schema = new SurveySchema;
        $schema->survey_json = ['pages' => $pages];

        return app(DefaultSurveyAnswerValidator::class)->validate($schema, $data);
    }

    /**
     * @param  array<int, array<string, mixed>>  $elements
     * @return array<int, array<string, mixed>>
     */
    private function onePage(array $elements): array
    {
        return [['name' => 'p1', 'elements' => $elements]];
    }

    private function requiredError(string $field): string
    {
        return __('schemava::surveyjs.validation.required', ['field' => $field]);
    }

    #[Test]
    public function a_required_question_whose_condition_holds_must_be_answered(): void
    {
        $pages = $this->onePage([self::HAS_CAR, self::PLATE]);

        $this->assertSame([$this->requiredError('plate')], $this->errors($pages, ['has_car' => 'yes']));
        $this->assertSame([$this->requiredError('plate')], $this->errors($pages, ['has_car' => 'yes', 'plate' => '  ']));
        $this->assertSame([], $this->errors($pages, ['has_car' => 'yes', 'plate' => 'ABC 123']));
    }

    #[Test]
    public function a_required_question_whose_condition_fails_is_not_required(): void
    {
        $this->assertSame([], $this->errors($this->onePage([self::HAS_CAR, self::PLATE]), ['has_car' => 'no']));
    }

    #[Test]
    public function the_inverted_hide_form_is_enforced_too(): void
    {
        $pages = $this->onePage([
            ['type' => 'dropdown', 'name' => 'city', 'choices' => ['a', 'b', 'c']],
            ['type' => 'text', 'name' => 'other_city', 'isRequired' => true, 'visibleIf' => "(({city} <> 'a') and ({city} <> 'b'))"],
        ]);

        $this->assertSame([$this->requiredError('other_city')], $this->errors($pages, ['city' => 'c']));
        $this->assertSame([], $this->errors($pages, ['city' => 'a']));
    }

    #[Test]
    public function a_condition_outside_the_builder_grammar_is_never_enforced(): void
    {
        $pages = $this->onePage([
            ['type' => 'text', 'name' => 'dob'],
            ['type' => 'text', 'name' => 'guardian', 'isRequired' => true, 'visibleIf' => 'age({dob}) < 18'],
        ]);

        $this->assertSame([], $this->errors($pages, ['dob' => '2020-01-01']));
    }

    #[Test]
    public function a_condition_on_something_that_is_not_a_question_is_never_enforced(): void
    {
        $pages = $this->onePage([
            ['type' => 'text', 'name' => 'plate', 'isRequired' => true, 'visibleIf' => '({someVariable} empty)'],
        ]);

        $this->assertSame([], $this->errors($pages, []));
    }

    #[Test]
    public function a_required_question_on_a_page_hidden_by_its_condition_is_not_required(): void
    {
        $pages = [
            ['name' => 'p1', 'elements' => [self::HAS_CAR]],
            ['name' => 'p2', 'visibleIf' => "({has_car} = 'yes')", 'elements' => [
                ['type' => 'text', 'name' => 'plate', 'isRequired' => true],
            ]],
        ];

        $this->assertSame([], $this->errors($pages, ['has_car' => 'no']));
        $this->assertSame([$this->requiredError('plate')], $this->errors($pages, ['has_car' => 'yes']));
    }

    #[Test]
    public function a_required_question_in_a_panel_hidden_by_its_condition_is_not_required(): void
    {
        $pages = $this->onePage([
            self::HAS_CAR,
            ['type' => 'panel', 'name' => 'car', 'visibleIf' => "({has_car} = 'yes')", 'elements' => [
                ['type' => 'panel', 'name' => 'inner', 'elements' => [
                    ['type' => 'text', 'name' => 'plate', 'isRequired' => true],
                ]],
            ]],
        ]);

        $this->assertSame([], $this->errors($pages, ['has_car' => 'no']));
        $this->assertSame([$this->requiredError('plate')], $this->errors($pages, ['has_car' => 'yes']));
    }

    #[Test]
    public function a_required_question_in_a_statically_hidden_container_is_not_required(): void
    {
        $question = ['type' => 'text', 'name' => 'plate', 'isRequired' => true];

        $this->assertSame([], $this->errors([['name' => 'p1', 'visible' => false, 'elements' => [$question]]], []));
        $this->assertSame([], $this->errors($this->onePage([
            ['type' => 'panel', 'name' => 'car', 'visible' => false, 'elements' => [$question]],
        ]), []));
    }

    #[Test]
    public function a_read_only_or_disabled_required_question_is_not_required(): void
    {
        $this->assertSame([], $this->errors($this->onePage([
            ['type' => 'text', 'name' => 'plate', 'isRequired' => true, 'readOnly' => true],
        ]), []));

        $this->assertSame([], $this->errors($this->onePage([
            ['type' => 'panel', 'name' => 'car', 'readOnly' => true, 'elements' => [
                ['type' => 'text', 'name' => 'plate', 'isRequired' => true],
            ]],
        ]), []));

        $disabled = $this->onePage([
            self::HAS_CAR,
            ['type' => 'text', 'name' => 'plate', 'isRequired' => true, 'enableIf' => "({has_car} = 'yes')"],
        ]);

        $this->assertSame([], $this->errors($disabled, ['has_car' => 'no']));
        $this->assertSame([$this->requiredError('plate')], $this->errors($disabled, ['has_car' => 'yes']));
    }

    #[Test]
    public function a_missing_answer_of_a_hidden_question_proves_nothing_about_what_the_browser_saw(): void
    {
        // SurveyJS strips `a` on completion once it is hidden, but may have been
        // holding a stale value for it while deciding whether to show `b`.
        $pages = $this->onePage([
            ['type' => 'text', 'name' => 'x'],
            ['type' => 'text', 'name' => 'a', 'visibleIf' => '({x} = 1)'],
            ['type' => 'text', 'name' => 'b', 'isRequired' => true, 'visibleIf' => '({a} empty)'],
        ]);

        $this->assertSame([], $this->errors($pages, ['x' => 2]));
        // Once `a` is certainly visible, its absence does mean "left empty".
        $this->assertSame([$this->requiredError('b')], $this->errors($pages, ['x' => 1]));
        $this->assertSame([], $this->errors($pages, ['x' => 1, 'a' => 'filled']));
    }

    #[Test]
    public function conditions_that_depend_on_each_other_do_not_loop(): void
    {
        $pages = $this->onePage([
            ['type' => 'text', 'name' => 'a', 'isRequired' => true, 'visibleIf' => '({b} empty)'],
            ['type' => 'text', 'name' => 'b', 'isRequired' => true, 'visibleIf' => '({a} empty)'],
            ['type' => 'text', 'name' => 'c', 'isRequired' => true, 'visibleIf' => '({c} empty)'],
        ]);

        $this->assertSame([], $this->errors($pages, []));
    }

    #[Test]
    public function a_condition_on_a_question_stored_under_another_key_is_never_enforced(): void
    {
        $pages = $this->onePage([
            ['type' => 'text', 'name' => 'a', 'valueName' => 'shared'],
            ['type' => 'text', 'name' => 'b', 'isRequired' => true, 'visibleIf' => '({a} empty)'],
        ]);

        $this->assertSame([], $this->errors($pages, []));
    }

    #[Test]
    public function evaluation_can_be_switched_off(): void
    {
        config()->set('schemava.answer_validation.evaluate_conditions', false);

        $this->assertSame([], $this->errors($this->onePage([self::HAS_CAR, self::PLATE]), ['has_car' => 'yes']));
        // Unconditional requirements are unaffected.
        $this->assertSame([$this->requiredError('has_car')], $this->errors($this->onePage([self::HAS_CAR, self::PLATE]), []));
    }

    #[Test]
    public function a_validator_instance_does_not_carry_state_between_submissions(): void
    {
        $validator = app(DefaultSurveyAnswerValidator::class);
        $schema = new SurveySchema;
        $schema->survey_json = ['pages' => $this->onePage([self::HAS_CAR, self::PLATE])];

        $this->assertSame([], $validator->validate($schema, ['has_car' => 'no']));
        $this->assertSame([$this->requiredError('plate')], $validator->validate($schema, ['has_car' => 'yes']));
        $this->assertSame([], $validator->validate($schema, ['has_car' => 'no']));
    }
}

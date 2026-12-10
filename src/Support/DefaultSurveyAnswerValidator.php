<?php

namespace AsimNet\Schemava\Support;

use AsimNet\Schemava\Contracts\SurveyAnswerValidator;
use AsimNet\Schemava\Models\SurveySchema;

/**
 * Best-effort, schema-aware answer validator. It enforces what is safely
 * checkable from the raw JSON: unknown keys, required questions, `choices`
 * whitelists for single/multi-select types, and payload size/nesting caps
 * against abuse.
 *
 * A question is required only when it is certain the browser showed it as an
 * editable, required field. Conditions (`visibleIf` / `enableIf` on the
 * question, its panels and its page) are evaluated by SurveyConditionEvaluator,
 * which understands the canonical grammar the form builder emits and nothing
 * else — it is not a SurveyJS logic engine. Whenever a condition is outside
 * that grammar, or its outcome is uncertain, the question is NOT enforced:
 * wrongly accepting a blank answer is preferred over rejecting a valid one.
 */
class DefaultSurveyAnswerValidator implements SurveyAnswerValidator
{
    /** Element types that group child elements but store answers flat, under the children's own names. */
    private const FLATTENING_CONTAINER_TYPES = ['panel', 'flowpanel'];

    /** Element types that never carry a directly submitted answer value. */
    private const NON_QUESTION_TYPES = ['html', 'image', 'expression'];

    /** Types whose value(s) must come from the declared `choices` list. */
    private const CHOICE_TYPES = ['radiogroup', 'checkbox', 'dropdown'];

    /** @var array<string, array<array-key, mixed>> Questions of the schema being validated, keyed by name. */
    private array $questions = [];

    /** @var array<string, array<int, array<array-key, mixed>>> Page + enclosing panels of each question, outermost first. */
    private array $ancestors = [];

    /** @var array<array-key, mixed> */
    private array $data = [];

    /** @var array<string, bool|null> Memoised visibility per question; a missing key while resolving marks a cycle. */
    private array $visibility = [];

    /** @var array<string, true> */
    private array $resolving = [];

    private bool $evaluateConditions = true;

    public function __construct(private readonly SurveyConditionEvaluator $conditions = new SurveyConditionEvaluator) {}

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<int, string>
     */
    public function validate(SurveySchema $schema, array $data): array
    {
        $maxBytes = (int) config('schemava.answer_validation.max_payload_bytes', 65536);
        $maxDepth = (int) config('schemava.answer_validation.max_depth', 10);

        $encoded = json_encode($data);

        if ($encoded === false || strlen($encoded) > $maxBytes) {
            return [__('schemava::surveyjs.validation.payload_too_large', ['max' => $maxBytes])];
        }

        if ($this->depthOf($data) > $maxDepth) {
            return [__('schemava::surveyjs.validation.payload_too_deep', ['max' => $maxDepth])];
        }

        $this->questions = [];
        $this->ancestors = [];
        $this->visibility = [];
        $this->resolving = [];
        $this->data = $data;
        $this->evaluateConditions = (bool) config('schemava.answer_validation.evaluate_conditions', true);

        $this->extractQuestions((array) ($schema->survey_json ?? []));

        $questions = $this->questions;

        $errors = [];

        foreach (array_keys($data) as $key) {
            if (! is_string($key) || ! isset($questions[$key])) {
                $errors[] = __('schemava::surveyjs.validation.unknown_key', ['key' => (string) $key]);
            }
        }

        foreach ($questions as $name => $question) {
            $value = $data[$name] ?? null;

            if ($this->isBlank($value) && $this->mustBeAnswered($name)) {
                $errors[] = __('schemava::surveyjs.validation.required', ['field' => $name]);

                continue;
            }

            if (array_key_exists($name, $data) && ! $this->isBlank($value)) {
                $choiceError = $this->validateChoices($question, $value);

                if ($choiceError !== null) {
                    $errors[] = $choiceError;
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $surveyJson
     */
    private function extractQuestions(array $surveyJson): void
    {
        foreach (($surveyJson['pages'] ?? []) as $page) {
            if (! is_array($page)) {
                continue;
            }

            $elements = $page['elements'] ?? [];

            if (is_array($elements)) {
                $this->extractFromElements($elements, [$page]);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $elements
     * @param  array<int, array<array-key, mixed>>  $ancestors
     */
    private function extractFromElements(array $elements, array $ancestors): void
    {
        foreach ($elements as $element) {
            if (! is_array($element)) {
                continue;
            }

            $type = $element['type'] ?? null;

            if (in_array($type, self::FLATTENING_CONTAINER_TYPES, true)) {
                $nested = $element['elements'] ?? [];

                if (is_array($nested)) {
                    $this->extractFromElements($nested, [...$ancestors, $element]);
                }

                continue;
            }

            $name = $element['name'] ?? null;

            // Dynamic panels store an array of row-objects under their own name;
            // nested question names are not top-level keys, so don't flatten them.
            // `paneldynamic` itself is still registered as a known key below.
            if (is_string($name) && $name !== '' && ! in_array($type, self::NON_QUESTION_TYPES, true)) {
                $this->questions[$name] = $element;
                $this->ancestors[$name] = $ancestors;
            }
        }
    }

    /**
     * Is this a required question the browser certainly presented as editable?
     * SurveyJS skips the required check for hidden and for read-only questions,
     * including ones hidden or disabled through their page or panel.
     */
    private function mustBeAnswered(string $name): bool
    {
        if (($this->questions[$name]['isRequired'] ?? false) !== true) {
            return false;
        }

        return $this->isVisible($name) === true && $this->isEnabled($name) === true;
    }

    /**
     * true = certainly shown, false = certainly hidden, null = cannot tell.
     */
    private function isVisible(string $name): ?bool
    {
        if (array_key_exists($name, $this->visibility)) {
            return $this->visibility[$name];
        }

        // A condition that (directly or not) depends on its own question.
        if (isset($this->resolving[$name])) {
            return null;
        }

        $this->resolving[$name] = true;

        $result = $this->allOf([...$this->ancestors[$name], $this->questions[$name]], 'visible', 'visibleIf');

        unset($this->resolving[$name]);

        return $this->visibility[$name] = $result;
    }

    private function isEnabled(string $name): ?bool
    {
        $chain = [...$this->ancestors[$name], $this->questions[$name]];

        foreach ($chain as $element) {
            if (($element['readOnly'] ?? false) === true) {
                return false;
            }
        }

        return $this->allOf($chain, null, 'enableIf');
    }

    /**
     * Three-valued AND over one static flag and one condition per element.
     *
     * @param  array<int, array<array-key, mixed>>  $chain
     */
    private function allOf(array $chain, ?string $flag, string $condition): ?bool
    {
        $sawUnknown = false;

        foreach ($chain as $element) {
            if ($flag !== null && ($element[$flag] ?? true) === false) {
                return false;
            }

            $expression = $element[$condition] ?? null;

            if ($expression === null || $expression === '') {
                continue;
            }

            $result = is_string($expression) && $this->evaluateConditions
                ? $this->conditions->evaluate($expression, fn (string $field): array => $this->resolveField($field))
                : null;

            if ($result === false) {
                return false;
            }

            $sawUnknown = $sawUnknown || $result === null;
        }

        return $sawUnknown ? null : true;
    }

    /**
     * What did the browser see for a field a condition refers to?
     *
     * A submitted value is taken as-is. A missing value only counts as "left
     * empty" when the field was certainly visible: SurveyJS strips the values of
     * hidden questions on completion, yet still evaluated every condition
     * against them while the form was open, so their absence proves nothing.
     *
     * @return array{0: bool, 1: mixed}
     */
    private function resolveField(string $field): array
    {
        $question = $this->questions[$field] ?? null;

        if ($question === null) {
            return [false, null];
        }

        // Stored under another key, which this validator does not model.
        if (! in_array($question['valueName'] ?? $field, [$field, '', null], true)) {
            return [false, null];
        }

        // An explicit '' or [] is passed through: SurveyJS does not always
        // treat it like an absent answer, and the evaluator knows where.
        if (($this->data[$field] ?? null) !== null) {
            return [true, $this->data[$field]];
        }

        return [$this->isVisible($field) === true, null];
    }

    /**
     * @param  array<array-key, mixed>  $question
     */
    private function validateChoices(array $question, mixed $value): ?string
    {
        $type = $question['type'] ?? null;

        if (! in_array($type, self::CHOICE_TYPES, true)) {
            return null;
        }

        $choices = $question['choices'] ?? null;

        if (! is_array($choices) || $choices === []) {
            // Dynamic (choicesByUrl/choicesByValueName) or unspecified choices can't be
            // validated against a static list; leave it to the client-rendered form.
            return null;
        }

        $allowed = array_map(
            fn ($choice) => (string) (is_array($choice) ? ($choice['value'] ?? $choice['text'] ?? '') : $choice),
            $choices,
        );

        if (! empty($question['showNoneItem'] ?? false)) {
            $allowed[] = (string) ($question['noneValue'] ?? 'none');
        }

        if (! empty($question['hasOther'] ?? false)) {
            $allowed[] = (string) ($question['otherValue'] ?? 'other');
        }

        if ($type === 'checkbox' && ! empty($question['showSelectAllItem'] ?? false)) {
            $allowed[] = (string) ($question['selectAllValue'] ?? 'selectall');
        }

        foreach (is_array($value) ? $value : [$value] as $submitted) {
            if (is_array($submitted)) {
                continue;
            }

            if (! in_array((string) $submitted, $allowed, true)) {
                return __('schemava::surveyjs.validation.invalid_choice', [
                    'field' => (string) ($question['name'] ?? ''),
                ]);
            }
        }

        return null;
    }

    private function isBlank(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        return false;
    }

    private function depthOf(mixed $value, int $current = 1): int
    {
        if (! is_array($value) || $value === []) {
            return $current;
        }

        $max = $current;

        foreach ($value as $item) {
            $max = max($max, $this->depthOf($item, $current + 1));
        }

        return $max;
    }
}

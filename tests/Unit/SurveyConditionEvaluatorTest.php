<?php

namespace AsimNet\Schemava\Tests\Unit;

use AsimNet\Schemava\Support\SurveyConditionEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs the fixtures shared with tests/js/condition-fixtures.test.js, which
 * checks the same cases against the bundled survey-core.
 */
class SurveyConditionEvaluatorTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: bool|null}>
     */
    public static function sharedFixtures(): iterable
    {
        $fixtures = json_decode(
            (string) file_get_contents(__DIR__.'/../Fixtures/condition-expressions.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ($fixtures['cases'] as $index => $case) {
            yield sprintf('#%d %s with %s', $index, $case['expression'], json_encode($case['data'], JSON_UNESCAPED_UNICODE)) => [
                $case['expression'],
                $case['data'],
                $case['expected'],
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[Test]
    #[DataProvider('sharedFixtures')]
    public function it_matches_the_shared_fixture(string $expression, array $data, ?bool $expected): void
    {
        $result = (new SurveyConditionEvaluator)->evaluate(
            $expression,
            fn (string $field): array => [true, $data[$field] ?? null],
        );

        $this->assertSame($expected, $result);
    }

    #[Test]
    public function a_rule_on_a_field_the_caller_cannot_vouch_for_is_unknown(): void
    {
        $evaluator = new SurveyConditionEvaluator;
        $unknown = fn (string $field): array => [false, null];

        $this->assertNull($evaluator->evaluate("({a} = 'x')", $unknown));
        $this->assertNull($evaluator->evaluate('({a} empty)', $unknown));
    }

    #[Test]
    public function an_unknown_rule_does_not_hide_a_decisive_sibling(): void
    {
        $evaluator = new SurveyConditionEvaluator;
        $lookup = fn (string $field): array => $field === 'a' ? [true, 'x'] : [false, null];

        $this->assertTrue($evaluator->evaluate("({a} = 'x') or ({b} = 'y')", $lookup));
        $this->assertNull($evaluator->evaluate("({a} = 'x') and ({b} = 'y')", $lookup));
        $this->assertFalse($evaluator->evaluate("({a} = 'z') and ({b} = 'y')", $lookup));
        $this->assertNull($evaluator->evaluate("({a} = 'z') or ({b} = 'y')", $lookup));
    }

    #[Test]
    public function absurdly_nested_expressions_are_declined_rather_than_recursed(): void
    {
        $expression = str_repeat('(', 200)."{a} = 'x'".str_repeat(')', 200);

        $this->assertNull((new SurveyConditionEvaluator)->evaluate($expression, fn (string $field): array => [true, 'x']));
    }
}

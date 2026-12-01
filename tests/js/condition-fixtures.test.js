import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, it, expect } from 'vitest';

/**
 * Pins the PHP SurveyConditionEvaluator to the survey-core build the package
 * actually ships to browsers. The same fixture file is run by
 * tests/Unit/SurveyConditionEvaluatorTest.php: every case the PHP side answers
 * definitely (true/false) must get the same answer from SurveyJS here. Cases
 * the PHP side declines (`expected: null`) only have to be evaluable.
 */
const root = fileURLToPath(new URL('../../', import.meta.url));

function loadSurveyCore() {
    // The bundle is UMD; package.json is `"type": "module"`, so it cannot be
    // `require`d as-is. Hand it a CommonJS `module` instead.
    const source = readFileSync(`${root}resources/renderer/surveyjs/survey.core.min.js`, 'utf8');
    const module = { exports: {} };
    new Function('module', 'exports', source).call(globalThis, module, module.exports);

    return module.exports;
}

const Survey = loadSurveyCore();
const { cases } = JSON.parse(readFileSync(`${root}tests/Fixtures/condition-expressions.json`, 'utf8'));

function surveyJsVisibility(expression, data) {
    const model = new Survey.Model({ elements: [{ type: 'text', name: '__target', visibleIf: expression }] });
    model.data = data;

    return model.getQuestionByName('__target').isVisible;
}

describe('condition fixtures agree with the bundled survey-core', () => {
    it('has fixtures', () => {
        expect(cases.length).toBeGreaterThan(50);
    });

    it.each(cases.map((c) => [c.expression, JSON.stringify(c.data), c]))('%s  with %s', (_e, _d, c) => {
        const actual = surveyJsVisibility(c.expression, c.data);

        expect(typeof actual).toBe('boolean');

        if (c.expected !== null) {
            expect(actual).toBe(c.expected);
        }
    });
});

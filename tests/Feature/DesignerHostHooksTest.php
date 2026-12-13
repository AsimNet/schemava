<?php

namespace AsimNet\Schemava\Tests\Feature;

use AsimNet\Schemava\Models\SurveySchema;
use AsimNet\Schemava\Tests\TestCase;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;

class DesignerHostHooksTest extends TestCase
{
    #[Test]
    public function lock_locale_config_is_passed_into_designer_boot_payload(): void
    {
        $this->withoutMiddleware(Authenticate::class);
        config()->set('schemava.lock_locale', true);
        config()->set('schemava.designer_ui_locale', 'ar');

        $schema = SurveySchema::query()->create([
            'title' => 'نموذج تجريبي',
            'is_active' => true,
            'survey_json' => ['pages' => []],
        ]);

        $payload = $this->get(route('survey-designer.show', ['surveySchema' => $schema->getKey()]))
            ->assertOk()
            ->viewData('bootPayload');

        $this->assertTrue($payload['lockLocale']);
        $this->assertSame('ar', $payload['uiLocale']);
    }

    #[Test]
    public function save_enforces_upload_flags_on_matrix_file_columns(): void
    {
        $this->withoutMiddleware(Authenticate::class);

        $schema = SurveySchema::query()->create([
            'title' => 'نموذج',
            'is_active' => true,
            'survey_json' => ['pages' => []],
        ]);

        $this->postJson(route('survey-designer.save', ['surveySchema' => $schema->getKey()]), [
            'survey_json' => [
                'title' => 'نموذج',
                'pages' => [[
                    'name' => 'page1',
                    'elements' => [[
                        'type' => 'matrixdynamic',
                        'name' => 'items',
                        'columns' => [
                            ['name' => 'doc', 'cellType' => 'file', 'storeDataAsText' => true],
                            ['name' => 'label', 'cellType' => 'text'],
                        ],
                    ]],
                ]],
            ],
        ])->assertOk();

        $columns = $schema->fresh()->survey_json['pages'][0]['elements'][0]['columns'];
        $this->assertFalse($columns[0]['storeDataAsText']);
        $this->assertTrue($columns[0]['waitForUpload']);
        $this->assertArrayNotHasKey('storeDataAsText', $columns[1]);
    }

    #[Test]
    public function route_binding_resolves_configured_schema_subclass_for_base_type_hinted_designer_route(): void
    {
        $this->withoutMiddleware(Authenticate::class);
        config()->set('schemava.models.schema', HostSubclassSurveySchema::class);

        $schema = HostSubclassSurveySchema::query()->create([
            'title' => 'نموذج فرعي',
            'is_active' => true,
            'survey_json' => ['pages' => []],
        ]);

        $bound = null;
        Route::get('/_test-schemava-subclass/{surveySchema}', function (SurveySchema $surveySchema) use (&$bound) {
            $bound = $surveySchema;

            return response()->json(['class' => get_class($surveySchema)]);
        })->middleware('web');

        $this->get('/_test-schemava-subclass/'.$schema->getKey())
            ->assertOk()
            ->assertJson(['class' => HostSubclassSurveySchema::class]);

        $this->assertInstanceOf(HostSubclassSurveySchema::class, $bound);
    }

    #[Test]
    public function route_binding_leaves_raw_string_survey_schema_parameter_untouched(): void
    {
        Route::get('/_test-schemava-raw/{surveySchema}', function (string $surveySchema) {
            return response()->json(['raw' => $surveySchema]);
        })->middleware('web');

        $this->get('/_test-schemava-raw/not-a-model-id')
            ->assertOk()
            ->assertJson(['raw' => 'not-a-model-id']);
    }
}

class HostSubclassSurveySchema extends SurveySchema
{
    protected $table = 'survey_schemas';
}

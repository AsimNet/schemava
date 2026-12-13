<?php

namespace AsimNet\Schemava\Http\Controllers;

use AsimNet\Schemava\Contracts\AiAssistant;
use AsimNet\Schemava\Contracts\RuntimeContextProvider;
use AsimNet\Schemava\Contracts\SurveyUrlResolver;
use AsimNet\Schemava\Http\Requests\SurveyDesignerAiQueryRequest;
use AsimNet\Schemava\Models\SurveySchema;
use AsimNet\Schemava\SchemavaPlugin;
use AsimNet\Schemava\Support\DefaultSurveyUrlResolver;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Throwable;

/**
 * Hosts the SurveyJS form builder and its save / image-upload / AI endpoints.
 * Host-specific concerns are delegated to contracts: runtime piping context,
 * public/admin URLs, and the AI assistant. The boot payload is fully assembled
 * here and handed to the package's "dumb" designer view.
 */
class SurveyDesignerController
{
    use AuthorizesRequests;

    public function show(Request $request, SurveySchema $surveySchema): View
    {
        if (Gate::getPolicyFor($surveySchema)) {
            $this->authorize('update', $surveySchema);
        }

        $this->rememberOriginatingPanel($request);

        $locale = app()->getLocale();
        $runtime = app(RuntimeContextProvider::class);
        $urls = app(SurveyUrlResolver::class);

        $bootPayload = $this->bootPayload($surveySchema, $locale, $runtime, $urls);

        return view('schemava::survey-designer', [
            'bootPayload' => $bootPayload,
            'pageTitle' => __('schemava::surveyjs.designer.page_title').': '.$surveySchema->title,
            'locale' => $locale,
            'rendererVersion' => config('schemava.renderer_version'),
        ]);
    }

    /**
     * Assemble the boot payload passed to the Vue designer. Host subclasses
     * may override this to attach domain metadata (e.g. read-only rich-HTML
     * descriptions or pre-synced headers) without duplicating `show()`.
     *
     * @return array<string, mixed>
     */
    protected function bootPayload(
        SurveySchema $surveySchema,
        string $locale,
        RuntimeContextProvider $runtime,
        SurveyUrlResolver $urls,
    ): array {
        return [
            'surveyJson' => $surveySchema->survey_json ?: (object) [],
            'schema' => [
                'id' => $surveySchema->id,
                'title' => $surveySchema->title,
                'description' => $surveySchema->description,
            ],
            'hash' => $surveySchema->hash,
            'publicUrl' => $urls->publicUrl($surveySchema),
            'routes' => [
                'save' => route('survey-designer.save', ['surveySchema' => $surveySchema->id]),
                'uploadImage' => route('survey-designer.upload-image'),
                'aiQuery' => route('survey-designer.ai-query', ['surveySchema' => $surveySchema->id]),
                ...$this->backRoutes($urls, $surveySchema),
            ],
            'csrf' => csrf_token(),
            'runtimeContextKeys' => $runtime->keys(),
            'variableMeta' => $runtime->variableMeta(),
            'locale' => $locale,
            'uiLocale' => $this->designerUiLocale($locale),
            'lockLocale' => (bool) config('schemava.lock_locale', false),
            'aiEnabled' => config('schemava.ai.enabled', false) && app(AiAssistant::class)->isConfigured(),
        ];
    }

    /**
     * The designer's back control. A host-set URL (config / plugin / custom
     * resolver) is used as-is; otherwise the designer goes back through the
     * browser history and only uses `backFallbackUrl` when the tab has no
     * history (e.g. opened in a new tab).
     *
     * @return array{backUrl: ?string, backFallbackUrl: ?string}
     */
    protected function backRoutes(SurveyUrlResolver $urls, SurveySchema $schema): array
    {
        if (($default = $this->defaultBackResolver($urls)) !== null) {
            return [
                'backUrl' => $default->configuredBackUrl($schema),
                'backFallbackUrl' => $default->fallbackBackUrl($schema),
            ];
        }

        // A custom resolver's adminUrl() is an explicit choice by the host.
        return [
            'backUrl' => $urls->adminUrl($schema),
            'backFallbackUrl' => null,
        ];
    }

    /**
     * The resolver, only when it is the default one (or a subclass that does
     * NOT override adminUrl()). A subclass overriding the contract's adminUrl()
     * made an explicit choice that must keep winning over history navigation.
     */
    protected function defaultBackResolver(SurveyUrlResolver $urls): ?DefaultSurveyUrlResolver
    {
        if (! $urls instanceof DefaultSurveyUrlResolver) {
            return null;
        }

        $declaring = (new ReflectionMethod($urls, 'adminUrl'))->getDeclaringClass()->getName();

        return $declaring === DefaultSurveyUrlResolver::class ? $urls : null;
    }

    /**
     * Default designer UI language ('ar' | 'en'). `designer_ui_locale` set to
     * null (or 'app') follows the application locale instead of a fixed value.
     * The author's own pick from the designer menu still wins over this.
     */
    protected function designerUiLocale(string $appLocale): string
    {
        $configured = config('schemava.designer_ui_locale', 'ar');

        if ($configured === null || $configured === 'app') {
            $configured = strtolower(substr($appLocale, 0, 2));
        }

        return in_array($configured, ['ar', 'en'], true) ? $configured : 'ar';
    }

    /**
     * The designer route is panel-agnostic, so on this request Filament's
     * "current" panel is the default one — wrong for a designer opened from a
     * secondary panel (its plugin options and back URL would be ignored). The
     * bundled resources link here with a `panel` query parameter naming the
     * originating panel; honor it when it names a real panel that carries the
     * plugin, so panel-aware resolution (plugin options, back URL) uses it.
     */
    protected function rememberOriginatingPanel(Request $request): void
    {
        $panelId = $request->query('panel');

        if (! is_string($panelId) || $panelId === '') {
            return;
        }

        $panel = Filament::getPanels()[$panelId] ?? null;

        if ($panel?->hasPlugin(app(SchemavaPlugin::class)->getId())) {
            Filament::setCurrentPanel($panel);
        }
    }

    public function save(Request $request, SurveySchema $surveySchema): JsonResponse
    {
        if (Gate::getPolicyFor($surveySchema)) {
            $this->authorize('update', $surveySchema);
        }

        $validated = $request->validate([
            'survey_json' => 'required|array',
        ]);

        $surveyJson = $this->processSurveyJson($validated['survey_json']);

        $surveySchema->update($this->attributesForSave($surveySchema, $surveyJson));

        return response()->json([
            'success' => true,
            'message' => __('schemava::surveyjs.designer.saved'),
        ]);
    }

    /**
     * Build the attributes written to the schema model on save. Host
     * subclasses may override this to control title/description syncing.
     *
     * @param  array<string, mixed>  $surveyJson
     * @return array<string, mixed>
     */
    protected function attributesForSave(SurveySchema $surveySchema, array $surveyJson): array
    {
        // Sync title/description into the scalar columns. The builder may emit a
        // localized object ({default, en}) for these at the top level (valid
        // SurveyJS, kept verbatim in survey_json); the scalar columns must only
        // ever store the default string, never the array.
        $updateData = ['survey_json' => $surveyJson];

        $title = $this->localizedScalar($surveyJson['title'] ?? null);
        if ($title !== null) {
            $updateData['title'] = $title;
        }

        $description = $this->localizedScalar($surveyJson['description'] ?? null);
        if ($description !== null) {
            $updateData['description'] = $description;
        }

        return $updateData;
    }

    public function uploadImage(Request $request): JsonResponse
    {
        // Validate outside the try so a bad upload (wrong type / >5MB) returns
        // Laravel's standard 422 instead of a generic 500.
        $request->validate([
            'files' => 'required|array',
            'files.*' => 'required|image|max:5120', // 5MB max
        ]);

        try {
            $disk = config('schemava.storage.disk', 'public');
            $directory = config('schemava.storage.images_path', 'surveys/images');

            // The builder uploads one file at a time.
            $file = $request->file('files')[0];

            // Guard an empty path so we never hand back the disk base URL with an
            // empty path (the bug behind saved `.../tenant_.../` imageLinks).
            $path = $file->store($directory, $disk);

            if (! is_string($path) || $path === '') {
                Log::error('Survey image upload failed: store() returned an empty path', [
                    'disk' => $disk,
                    'original_name' => $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                    'mime' => $file->getClientMimeType(),
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => __('schemava::surveyjs.designer.upload_failed'),
                ], 500);
            }

            return response()->json([
                'status' => 'success',
                'url' => Storage::disk($disk)->url($path),
            ]);
        } catch (Throwable $e) {
            Log::error('Survey image upload error: '.$e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => __('schemava::surveyjs.designer.upload_failed'),
            ], 500);
        }
    }

    public function queryAi(SurveyDesignerAiQueryRequest $request, SurveySchema $surveySchema): JsonResponse
    {
        if (Gate::getPolicyFor($surveySchema)) {
            $this->authorize('update', $surveySchema);
        }

        // Hidden in the UI when unconfigured — refuse direct calls too.
        if (! config('schemava.ai.enabled', false) || ! app(AiAssistant::class)->isConfigured()) {
            return response()->json(['error' => __('schemava::surveyjs.ai.not_configured')], 503);
        }

        $validated = $request->validated();

        $result = app(AiAssistant::class)->query(
            $surveySchema,
            $validated['text'] ?? null,
            $validated['messageHistory'],
        );

        if (($result['ok'] ?? false) === true) {
            return response()->json(['text' => $result['text'] ?? '']);
        }

        return response()->json(
            ['error' => $result['error'] ?? 'AI request failed.'],
            (int) ($result['status'] ?? 502),
        );
    }

    /**
     * Reduce a SurveyJS localizable value (a plain string or a localized object
     * like `{default, en}`) to the default scalar stored in the title /
     * description columns. Returns null for unusable input so the caller skips
     * the column rather than writing an array/empty string into it.
     */
    protected function localizedScalar(mixed $value): ?string
    {
        if (is_string($value)) {
            return trim($value) === '' ? null : $value;
        }

        if (! is_array($value)) {
            return null;
        }

        $candidates = [];
        if (array_key_exists('default', $value)) {
            $candidates[] = $value['default'];
        }
        if (array_key_exists('ar', $value)) {
            $candidates[] = $value['ar'];
        }
        $candidates = array_merge($candidates, array_values($value));

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Enforce settings on certain question types: file/signature uploads must
     * wait for the upload to complete and be stored as files (not base64).
     *
     * @param  array<string, mixed>  $surveyJson
     * @return array<string, mixed>
     */
    protected function processSurveyJson(array $surveyJson): array
    {
        if (isset($surveyJson['pages']) && is_array($surveyJson['pages'])) {
            foreach ($surveyJson['pages'] as $pageIndex => $page) {
                if (isset($page['elements']) && is_array($page['elements'])) {
                    foreach ($page['elements'] as $elementIndex => $element) {
                        $surveyJson['pages'][$pageIndex]['elements'][$elementIndex] =
                            $this->processElement($element);
                    }
                }
            }
        }

        return $surveyJson;
    }

    /**
     * @param  array<string, mixed>  $element
     * @return array<string, mixed>
     */
    protected function processElement(array $element): array
    {
        if (in_array($element['type'] ?? '', ['signaturepad', 'file'], true)) {
            $element['storeDataAsText'] = false;
            $element['waitForUpload'] = true;
        }

        if (isset($element['elements']) && is_array($element['elements'])) {
            foreach ($element['elements'] as $index => $nestedElement) {
                if (is_array($nestedElement)) {
                    $element['elements'][$index] = $this->processElement($nestedElement);
                }
            }
        }

        if (isset($element['templateElements']) && is_array($element['templateElements'])) {
            foreach ($element['templateElements'] as $index => $nestedElement) {
                if (is_array($nestedElement)) {
                    $element['templateElements'][$index] = $this->processElement($nestedElement);
                }
            }
        }

        if (isset($element['columns']) && is_array($element['columns'])) {
            foreach ($element['columns'] as $index => $column) {
                if (is_array($column) && in_array($column['cellType'] ?? '', ['signaturepad', 'file'], true)) {
                    $element['columns'][$index]['storeDataAsText'] = false;
                    $element['columns'][$index]['waitForUpload'] = true;
                }
            }
        }

        return $element;
    }
}

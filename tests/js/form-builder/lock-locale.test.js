// @vitest-environment jsdom
import { describe, it, expect, afterEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { i18n, lockLocale, setLocale } from '../../../resources/js/form-builder/i18n.js';
import { loadFromBoot, setContentLocale, store } from '../../../resources/js/form-builder/store.js';
import { createPreviewModel } from '../../../resources/js/form-builder/survey-runtime.js';
import BuilderHeader from '../../../resources/js/form-builder/components/BuilderHeader.vue';

afterEach(() => {
    lockLocale(null);
    delete globalThis.window?.Survey;
});

describe('lockLocale & read-only HTML description host hooks', () => {
    it('locks UI and content locale and blocks runtime switching when lockLocale is true', () => {
        lockLocale('ar');
        loadFromBoot({
            surveyJson: { pages: [{ name: 'page1', elements: [] }] },
            locale: 'en',
            uiLocale: 'ar',
            lockLocale: true,
        });

        expect(i18n.locale).toBe('ar');
        expect(store.state.contentLocale).toBe('ar');

        setLocale('en');
        setContentLocale('en');

        expect(i18n.locale).toBe('ar');
        expect(store.state.contentLocale).toBe('ar');
    });

    it('hides bilingual switcher and shows read-only plain text description when locked', () => {
        lockLocale('ar');
        const boot = {
            surveyJson: { title: 'نموذج', pages: [{ name: 'page1', elements: [] }] },
            schema: {
                id: 1,
                title: 'نموذج',
                description: '<p>وصف <strong>منسق</strong></p>',
                descriptionReadOnly: true,
                descriptionHtml: '<p>وصف <strong>منسق</strong></p>',
                descriptionReadOnlyHint: 'يُعدَّل من القالب',
            },
            routes: {},
            uiLocale: 'ar',
            lockLocale: true,
        };
        loadFromBoot(boot);

        const wrapper = mount(BuilderHeader, { props: { boot, activeTab: 'build' } });

        expect(wrapper.find('.fb-segment').exists()).toBe(false);
        const desc = wrapper.find('.fb-desc-input');
        expect(desc.exists()).toBe(true);
        expect(desc.attributes('readonly')).toBeDefined();
        expect(desc.element.value).toBe('وصف منسق');
        expect(desc.attributes('title')).toBe('يُعدَّل من القالب');
    });

    it('wires onTextMarkdown for descriptionHtml in createPreviewModel', () => {
        const listeners = [];
        globalThis.window = {
            Survey: {
                surveyLocalization: { locales: {}, defaultLocale: 'en' },
                Model: class {
                    constructor(json) {
                        this.json = json;
                        this.onTextMarkdown = { add: (fn) => listeners.push(fn) };
                    }
                    setVariable() {}
                    mergeData() {}
                },
            },
        };

        const model = createPreviewModel(
            { title: 'T', description: 'plain' },
            { locale: 'ar', descriptionHtml: '<p><strong>HTML</strong></p>' },
        );

        expect(listeners).toHaveLength(1);
        const event = { element: model, name: 'description', html: '' };
        listeners[0](model, event);
        expect(event.html).toBe('<p><strong>HTML</strong></p>');
    });
});

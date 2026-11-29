import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import { File } from 'node:buffer';
import * as Vue from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
import { Script } from 'node:vm';
import {
    component,
    element,
    renderer,
    wrapper,
    InputError,
} from './support/vue.mjs';
const apps = [];
const originalPost = router.post.bind(router);
const originalPatch = router.patch.bind(router);
afterEach(() => {
    apps.splice(0).forEach((app) => app.unmount());
    router.post = originalPost;
    router.patch = originalPatch;
});
function module(path) {
    const exports = {};
    new Script(
        ts.transpileModule(readFileSync(path, 'utf8'), {
            compilerOptions: {
                module: ts.ModuleKind.CommonJS,
                target: ts.ScriptTarget.ES2022,
            },
        }).outputText,
    ).runInNewContext({ exports });
    return exports;
}
function mount() {
    const calls = [];
    const forms = [];
    let cancelled = 0;
    router.post = (url, data, options) => {
        calls.push({ url, data, options });
        options.onBefore?.({});
        options.onStart?.({});
    };
    const dialogs = Object.fromEntries(
        [
            'Dialog',
            'DialogClose',
            'DialogContent',
            'DialogDescription',
            'DialogFooter',
            'DialogHeader',
            'DialogTitle',
            'DialogTrigger',
        ].map((name) => [name, wrapper('div')]),
    );
    const common = {
        vue: Vue,
        '@inertiajs/vue3': {
            Head: wrapper('span'),
            Link: wrapper('a'),
            router,
            useForm: (data) => {
                const form = useForm(data);
                const cancel = form.cancel.bind(form);
                form.cancel = () => {
                    cancelled++;
                    cancel();
                };
                forms.push(form);
                return form;
            },
        },
        '@/components/InputError.vue': {
            __esModule: true,
            default: InputError,
        },
        '@/components/ui/button': { Button: wrapper('button') },
        '@/components/ui/label': { Label: wrapper('label') },
        '@/components/ui/dialog': dialogs,
    };
    const Upload = component(
        'resources/js/components/projects/DocumentUploadForm.vue',
        {
            ...common,
            '@/routes/projects/documents': {
                store: () => ({ url: '/projects/1/documents' }),
            },
        },
    );
    const Bibliography = component(
        'resources/js/components/projects/DocumentBibliographyForm.vue',
        {
            ...common,
            '@/actions/App/Http/Controllers/DocumentController': {
                __esModule: true,
                default: { updateBibliography: { url: () => '/bibliography' } },
            },
        },
    );
    const Analysis = component(
        'resources/js/components/projects/ProjectAnalysis.vue',
        {
            ...common,
            '@/types/analysis': module('resources/js/types/analysis.ts'),
        },
    );
    const Show = component('resources/js/pages/projects/Show.vue', {
        ...common,
        '@/actions/App/Http/Controllers/ProjectController': {
            __esModule: true,
            default: {},
        },
        '@/components/Heading.vue': {
            __esModule: true,
            default: wrapper('h1'),
        },
        '@/components/projects/DocumentUploadForm.vue': {
            __esModule: true,
            default: Upload,
        },
        '@/components/projects/DocumentBibliographyForm.vue': {
            __esModule: true,
            default: Bibliography,
        },
        '@/components/projects/ProjectAnalysis.vue': {
            __esModule: true,
            default: Analysis,
        },
        '@/components/projects/DocumentActions.vue': {
            __esModule: true,
            default: wrapper('div'),
        },
        '@/types/document': module('resources/js/types/document.ts'),
        '@/types/project': module('resources/js/types/project.ts'),
        '@/routes/projects': {
            index: () => '/projects',
            edit: () => '/projects/1/edit',
        },
    });
    const root = element('root');
    const app = renderer.createApp(Show, {
        project: {
            id: 1,
            title: 'Proyecto',
            status: 'draft',
            research_topic: 'Tema',
            documents_count: 5,
            created_at: '2026-11-28',
            updated_at: '2026-11-28',
        },
        canUpdate: true,
        canDelete: false,
        canUpload: true,
        analysisAvailable: true,
        analyses: { data: [], prev_page_url: null, next_page_url: null },
        documentLimits: {
            max_file_bytes: 10485760,
            max_files: 50,
            max_project_bytes: 262144000,
        },
        documents: Array.from({ length: 5 }, (_, i) => ({
            id: i + 1,
            original_name: 'D' + i + '.pdf',
            size: 50,
            status: 'stored',
            pdf_structure_status: 'valid_by_local_parser',
            text_diagnostic: 'recovered',
            can_edit_bibliography: true,
            bibliographic_metadata: null,
        })),
    });
    app.mount(root);
    apps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    const tab = async (key) => {
        nodes('button')
            .find((node) => node.props.id === 'project-tab-' + key)
            .props.onClick();
        await Vue.nextTick();
    };
    return { root, nodes, text, tab, calls, forms, cancelled: () => cancelled };
}
await test('tabs preserve real upload queue, uncertain outcomes, unsaved metadata, corpus and request key', async () => {
    const ui = mount();
    const forms = ui.forms.length;
    const uploadForm = ui.forms.find((form) => 'file' in form);
    const metadata = ui.forms.find((form) => 'authors' in form);
    const analysis = ui.forms.find((form) => 'idempotency_key' in form);
    const key = analysis.idempotency_key;
    await ui.tab('documents');
    metadata.title = 'Título sin guardar';
    analysis.documents = [1, 2, 3, 4, 5];
    const checkbox = ui
        .nodes('input')
        .find((node) => node.props.type === 'checkbox');
    checkbox.props['onUpdate:modelValue']([1, 2, 3, 4, 5]);
    const selector = ui
        .nodes('input')
        .find((node) => node.props.type === 'file');
    const files = ['uno.pdf', 'dos.pdf', 'tres.pdf'].map(
        (name) =>
            new File([new Uint8Array(80)], name, { type: 'application/pdf' }),
    );
    selector.props.onChange({ target: { files } });
    await Vue.nextTick();
    const submit = ui
        .nodes('button')
        .find((node) => ui.text(node) === 'Subir pendientes');
    submit.parent.props.onSubmit?.({ preventDefault() {} });
    // Submit the real upload form, whose root carries its submit handler.
    const uploadNode = ui
        .nodes('form')
        .find((node) => node.children.some((child) => child === selector));
    uploadNode.props.onSubmit({ preventDefault() {} });
    await Vue.nextTick();
    assert.equal(ui.calls.length, 1);
    assert.equal(uploadForm.file, files[0]);
    await ui.tab('analysis');
    await ui.tab('summary');
    assert.equal(ui.cancelled(), 0);
    assert.equal(ui.forms.length, forms);
    const first = ui.calls[0];
    first.options.onFlash({
        documentUpload: {
            attempt: first.options.headers['X-Document-Upload-Attempt'],
            project_id: 1,
            document_id: 8,
            status: 'stored',
        },
    });
    first.options.onSuccess({
        component: 'projects/Show',
        props: {
            project: { id: 1 },
            documents: [{ id: 8, status: 'stored' }],
            errors: {},
        },
    });
    first.options.onFinish({});
    await Vue.nextTick();
    await Vue.nextTick();
    assert.equal(ui.calls.length, 2);
    ui.calls[1].options.onNetworkError();
    ui.calls[1].options.onFinish({});
    await Vue.nextTick();
    for (const key of ['documents', 'analysis', 'summary', 'documents'])
        await ui.tab(key);
    const rows = ui
        .nodes('li')
        .filter((node) => node.props['data-upload-state']);
    assert.deepEqual(
        rows.map((node) => node.props['data-upload-state']),
        ['unconfirmed', 'pending'],
    );
    assert.ok(ui.text().includes('1 almacenados'));
    assert.equal(metadata.title, 'Título sin guardar');
    assert.equal(analysis.idempotency_key, key);
    assert.equal(ui.forms.length, forms);
    assert.equal(ui.cancelled(), 0);
    await ui.tab('analysis');
    assert.ok(ui.text().includes('5 seleccionados'));
    const start = ui
        .nodes('button')
        .find((node) => ui.text(node) === 'Iniciar análisis');
    assert.equal(start.props.disabled, false);
    const analysisNode = ui
        .nodes('form')
        .find((node) => node.children.some((child) => child === start));
    analysisNode.props.onSubmit({ preventDefault() {} });
    await Vue.nextTick();
    assert.equal(ui.calls.at(-1).data.idempotency_key, key);
    assert.deepEqual(
        Array.from(ui.calls.at(-1).data.documents),
        [1, 2, 3, 4, 5],
    );
});
await test('tab navigation has linked panels, roving focus and arrow/Home/End keyboard support', async () => {
    const ui = mount();
    const tabs = ui.nodes('button').filter((node) => node.props.role === 'tab');
    assert.deepEqual(
        tabs.map((node) => node.props['aria-selected']),
        [true, false, false],
    );
    for (const tab of tabs) {
        const panel = ui
            .nodes('section')
            .find((node) => node.props.id === tab.props['aria-controls']);
        assert.equal(panel.props['aria-labelledby'], tab.props.id);
    }
    let focused = -1;
    let prevented = 0;
    const event = (key) => ({
        key,
        preventDefault() {
            prevented++;
        },
        currentTarget: {
            parentElement: {
                querySelectorAll: () =>
                    tabs.map((_, i) => ({
                        focus() {
                            focused = i;
                        },
                    })),
            },
        },
    });
    tabs[0].props.onKeydown(event('ArrowRight'));
    await Vue.nextTick();
    assert.equal(focused, 1);
    assert.equal(tabs[1].props.tabindex, 0);
    assert.equal(
        ui
            .nodes('section')
            .find((node) => node.props.id === 'project-panel-documents').style
            .display,
        '',
    );
    tabs[1].props.onKeydown(event('End'));
    await Vue.nextTick();
    assert.equal(focused, 2);
    tabs[2].props.onKeydown(event('Home'));
    await Vue.nextTick();
    assert.equal(focused, 0);
    assert.equal(prevented, 3);
});

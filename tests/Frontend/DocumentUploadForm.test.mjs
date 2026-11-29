import assert from 'node:assert/strict';
import { File } from 'node:buffer';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import test, { afterEach } from 'node:test';
import { Script } from 'node:vm';
import { compileScript, parse } from '@vue/compiler-sfc';
import { router, useForm as inertiaUseForm } from '@inertiajs/vue3';
import ts from 'typescript';
import * as Vue from 'vue';

// Mount the actual Vue templates without a browser or additional dependencies.
// Only router transport and visual Button/Label wrappers are substituted; useForm is real.
function component(path, imports, globals = {}) {
    const { descriptor } = parse(readFileSync(path, 'utf8'), {
        filename: path,
    });
    const script = compileScript(descriptor, {
        id: path,
        inlineTemplate: true,
    });
    const { outputText } = ts.transpileModule(script.content, {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    });
    const module = { exports: {} };
    const load = (name) => {
        assert.ok(name in imports, 'Unexpected component dependency: ' + name);
        return imports[name];
    };
    new Script(outputText, { filename: path }).runInNewContext({
        ...globals,
        crypto: webcrypto,
        require: load,
        module,
        exports: module.exports,
    });
    return module.exports.default;
}

function element(type, text = '') {
    return { type, text, props: {}, style: {}, children: [], parent: null };
}
const renderer = Vue.createRenderer({
    createElement: (type) => element(type),
    createText: (text) => element('#text', text),
    createComment: (text) => element('#comment', text),
    setText: (node, text) => {
        node.text = text;
    },
    setElementText: (node, text) => {
        node.text = text;
        node.children = [];
    },
    patchProp: (node, key, _previous, value) => {
        node.props[key] = value;
    },
    parentNode: (node) => node.parent,
    nextSibling: (node) =>
        node.parent?.children[node.parent.children.indexOf(node) + 1] ?? null,
    insert(node, parent, anchor = null) {
        if (node.parent)
            node.parent.children.splice(node.parent.children.indexOf(node), 1);
        const index = anchor ? parent.children.indexOf(anchor) : -1;
        parent.children.splice(
            index < 0 ? parent.children.length : index,
            0,
            node,
        );
        node.parent = parent;
    },
    remove(node) {
        const index = node.parent?.children.indexOf(node) ?? -1;
        if (index >= 0) node.parent.children.splice(index, 1);
        node.parent = null;
    },
});
const InputError = component('resources/js/components/InputError.vue', {
    vue: Vue,
});
const wrapper = (tag) => ({
    setup:
        (_props, { slots }) =>
        () =>
            Vue.h(tag, slots.default?.()),
});

const originalPost = router.post.bind(router);
const originalReload = router.reload.bind(router);
const apps = [];
afterEach(() => {
    for (const app of apps.splice(0)) app.unmount();
    router.post = originalPost;
    router.reload = originalReload;
});
const pdf = (name = 'article.pdf', size = 500, type = 'application/pdf') =>
    new File([new Uint8Array(size)], name, { type });

function mount() {
    const calls = [];
    const reloads = [];
    let form;
    router.post = (url, data, callbacks) => {
        calls.push({ url, data, callbacks });
        callbacks.onBefore?.({});
        callbacks.onStart?.({});
    };
    router.reload = (options) => {
        reloads.push(options);
    };
    const Upload = component(
        'resources/js/components/projects/DocumentUploadForm.vue',
        {
            vue: Vue,
            '@inertiajs/vue3': {
                router,
                useForm: (data) => {
                    form = inertiaUseForm(data);
                    return form;
                },
            },
            '@/components/InputError.vue': {
                __esModule: true,
                default: InputError,
            },
            '@/components/ui/button': { Button: wrapper('button') },
            '@/components/ui/label': { Label: wrapper('label') },
            '@/routes/projects/documents': {
                store: (id) => ({ url: '/projects/' + id + '/documents' }),
            },
        },
    );
    const root = element('root');
    const pageProps = Vue.reactive({
        projectId: 1,
        listRefreshing: false,
        limits: {
            max_file_bytes: 1024,
            max_files: 50,
            max_project_bytes: 262144000,
        },
    });
    const app = renderer.createApp({
        setup: () => () =>
            Vue.h(Upload, { ...pageProps, key: pageProps.projectId }),
    });
    app.mount(root);
    apps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    const select = async (...files) => {
        nodes('input')[0].props.onChange({ target: { files } });
        await Vue.nextTick();
    };
    const submit = () =>
        nodes('form')[0].props.onSubmit({ preventDefault() {} });
    const click = (label) => {
        const button = nodes('button').find((node) =>
            text(node).includes(label),
        );
        assert.ok(button, 'Missing button: ' + label);
        assert.notEqual(button.props.disabled, true);
        button.props.onClick({});
    };
    const rows = () =>
        nodes('li').map((node) => ({
            id: node.props['data-upload-id'],
            state: node.props['data-upload-state'],
            text: text(node),
        }));
    const finish = async (call = calls.at(-1)) => {
        call.callbacks.onFinish({});
        await Vue.nextTick();
        await Vue.nextTick();
    };
    const page = (call = calls.at(-1), documentId = 10) => ({
        component: 'projects/Show',
        props: {
            project: { id: 1 },
            documents: [{ id: documentId, status: 'stored' }],
            errors: {},
        },
        flash: {
            documentUpload: {
                attempt: call.callbacks.headers['X-Document-Upload-Attempt'],
                project_id: 1,
                document_id: documentId,
                status: 'stored',
            },
            toast: { type: 'success', message: 'stored' },
        },
    });
    const success = async (call = calls.at(-1), response = page(call)) => {
        call.callbacks.onFlash?.(response.flash);
        await call.callbacks.onSuccess(response);
        await finish(call);
    };
    return {
        app,
        pageProps,
        calls,
        reloads,
        form: () => form,
        nodes,
        text,
        select,
        submit,
        click,
        rows,
        finish,
        page,
        success,
    };
}

await test('single or multiple selection renders only a file selector and unique rows even for identical names', async () => {
    const ui = mount();
    await ui.select(pdf(), pdf(), pdf('scan.pdf'));
    assert.equal(ui.nodes('input').length, 1);
    assert.equal(ui.nodes('input')[0].props.type, 'file');
    assert.notEqual(ui.nodes('input')[0].props.multiple, undefined);
    assert.equal(new Set(ui.rows().map((row) => row.id)).size, 3);
    assert.ok(ui.rows().every((row) => row.state === 'pending'));
    assert.equal(ui.calls.length, 0);
});

await test('real Inertia useForm serializes files and waits for onFinish before starting the next request', async () => {
    const ui = mount();
    const first = pdf('one.pdf');
    const second = pdf('two.pdf');
    await ui.select(first, second);
    ui.submit();
    ui.submit();
    await Vue.nextTick();
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.calls[0].data.file, first);
    assert.deepEqual(Object.keys(ui.calls[0].data), ['file']);
    assert.equal(ui.calls[0].callbacks.forceFormData, true);
    assert.equal(ui.calls[0].callbacks.preserveState, true);
    assert.equal(ui.calls[0].callbacks.preserveScroll, true);
    assert.equal(ui.nodes('input')[0].props.disabled, true);
    assert.equal(ui.form().processing, true);
    const response = ui.page();
    ui.calls[0].callbacks.onFlash(response.flash);
    await ui.calls[0].callbacks.onSuccess(response);
    assert.equal(ui.calls.length, 1);
    await ui.finish(ui.calls[0]);
    assert.equal(ui.calls.length, 2);
    assert.equal(ui.calls[1].data.file, second);
    await ui.success();
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        [],
    );
    assert.ok(ui.text().includes('2 almacenados'));
    assert.equal(ui.form().processing, false);
    assert.equal(ui.nodes('input')[0].props.disabled, false);
});

await test('progress is real, supports unknown totals and 100 percent never means stored', async () => {
    const ui = mount();
    await ui.select(pdf());
    ui.submit();
    const { callbacks } = ui.calls[0];
    callbacks.onProgress({ loaded: 25, total: 100, percentage: 25 });
    await Vue.nextTick();
    assert.equal(ui.nodes('progress')[0].props.value, 25);
    assert.equal(ui.rows()[0].state, 'uploading');
    callbacks.onProgress({ loaded: 30, total: undefined });
    await Vue.nextTick();
    assert.equal(ui.nodes('progress')[0].props.value, undefined);
    callbacks.onProgress({ loaded: 100, total: 100, percentage: 100 });
    await Vue.nextTick();
    assert.equal(ui.rows()[0].state, 'checking');
    assert.ok(!ui.text().includes('1 almacenados'));
    await ui.success();
    assert.equal(ui.rows().length, 0);
    assert.ok(ui.text().includes('1 almacenados'));
});

await test('an invalid selection or server rejection preserves its message and allows later valid files', async () => {
    const ui = mount();
    await ui.select(
        pdf('notes.txt', 10, 'text/plain'),
        pdf('large.pdf', 1025),
        pdf('fake.pdf'),
        pdf('valid.pdf'),
    );
    assert.ok(ui.text().includes('Selecciona un archivo PDF'));
    assert.ok(ui.text().includes('tamaño máximo'));
    ui.submit();
    assert.equal(ui.calls[0].data.file.name, 'fake.pdf');
    ui.calls[0].callbacks.onError({
        file: 'El archivo presenta daños o una estructura PDF inválida.',
    });
    await ui.finish();
    assert.equal(ui.calls.length, 2);
    await ui.success();
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        ['failed', 'failed', 'failed'],
    );
    assert.ok(ui.text().includes('estructura PDF inválida'));
});

await test('every F1.4 server message is visible in its own row with the legitimate InputError component', async () => {
    const ui = mount();
    const messages = [
        'Este PDF ya está cargado en el proyecto.',
        'El contenido del archivo debe ser un PDF.',
        'El archivo supera el tamaño máximo permitido.',
        'La estructura del PDF es inconclusa.',
        'Ocurrió un fallo técnico durante la inspección.',
        'El proyecto alcanzó el límite de documentos.',
        'No se pudo completar o confirmar el almacenamiento.',
    ];
    await ui.select(...messages.map((_message, index) => pdf(index + '.pdf')));
    ui.submit();
    for (const message of messages) {
        ui.calls.at(-1).callbacks.onError({ file: message });
        await ui.finish();
    }
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        messages.map(() => 'failed'),
    );
    for (const [index, message] of messages.entries())
        assert.ok(ui.rows()[index].text.includes(message));
    assert.equal(
        ui.nodes('div').filter((node) => node.props.role === 'alert').length,
        messages.length,
    );
});

await test('retry sends only failed files after confirmed files leave the queue', async () => {
    const ui = mount();
    await ui.select(pdf('one.pdf'), pdf('two.pdf'), pdf('three.pdf'));
    ui.submit();
    await ui.success();
    ui.calls[1].callbacks.onError({ file: 'Temporary storage failure' });
    await ui.finish();
    await ui.success();
    const oldAttempt =
        ui.calls[1].callbacks.headers['X-Document-Upload-Attempt'];
    ui.click('Reintentar fallidos');
    assert.equal(ui.calls.length, 4);
    assert.equal(ui.calls[3].data.file.name, 'two.pdf');
    assert.notEqual(
        ui.calls[3].callbacks.headers['X-Document-Upload-Attempt'],
        oldAttempt,
    );
    await ui.success();
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        [],
    );
});

await test('network errors pause as unconfirmed and duplicate retry allows refreshing the list without claiming success', async () => {
    const ui = mount();
    await ui.select(pdf('one.pdf'), pdf('two.pdf'));
    ui.submit();
    assert.equal(
        ui.calls[0].callbacks.onNetworkError(new Error('offline')),
        false,
    );
    await ui.finish();
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        ['unconfirmed', 'pending'],
    );
    assert.equal(ui.calls.length, 1);
    assert.ok(ui.text().includes('podría haber recibido'));
    assert.ok(ui.text().includes('Actualizar lista'));
    ui.click('Reintentar fallidos');
    ui.calls[1].callbacks.onError({
        file: 'Este PDF ya está cargado en el proyecto.',
    });
    await ui.finish();
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        ['failed', 'pending'],
    );
    assert.ok(ui.text().includes('ya existe'));
    assert.ok(
        !ui
            .nodes('button')
            .some((node) => ui.text(node).includes('Actualizar lista')),
    );
    assert.equal(ui.calls.length, 2);
    ui.submit();
    assert.equal(ui.calls[2].data.file.name, 'two.pdf');
});

for (const status of [403, 404, 419, 500]) {
    await test(
        'HTTP ' +
            status +
            ' pauses and authorization/session errors block pending sends',
        async () => {
            const ui = mount();
            await ui.select(pdf('one.pdf'), pdf('two.pdf'));
            ui.submit();
            assert.equal(
                ui.calls[0].callbacks.onHttpException({ status }),
                false,
            );
            await ui.finish();
            assert.deepEqual(
                ui.rows().map((row) => row.state),
                ['unconfirmed', 'pending'],
            );
            assert.equal(ui.calls.length, 1);
            if (status !== 500) {
                ui.submit();
                assert.equal(ui.calls.length, 1);
                assert.ok(
                    ui.nodes('button').every((node) => node.props.disabled),
                );
            }
        },
    );
}

for (const mismatch of [
    'missing',
    'oldAttempt',
    'wrongProject',
    'missingDocument',
    'wrongComponent',
    'toastOnly',
    'errors',
    'malformedDocuments',
]) {
    await test(
        'success callback refuses ' + mismatch + ' confirmation',
        async () => {
            const ui = mount();
            await ui.select(pdf(), pdf('next.pdf'));
            ui.submit();
            const page = ui.page();
            if (mismatch === 'missing') page.flash = {};
            if (mismatch === 'oldAttempt')
                page.flash.documentUpload.attempt =
                    '00000000-0000-4000-8000-000000000001';
            if (mismatch === 'wrongProject')
                page.flash.documentUpload.project_id = 2;
            if (mismatch === 'missingDocument') page.props.documents = [];
            if (mismatch === 'wrongComponent') page.component = 'auth/Login';
            if (mismatch === 'toastOnly') delete page.flash.documentUpload;
            if (mismatch === 'errors') page.props.errors = { file: 'Rejected' };
            if (mismatch === 'malformedDocuments') page.props.documents = {};
            await ui.success(ui.calls[0], page);
            assert.equal(ui.rows()[0].state, 'unconfirmed');
            assert.equal(ui.calls.length, 1);
        },
    );
}

await test('late callbacks cannot mutate a renewed attempt or advance the sequence twice', async () => {
    const ui = mount();
    await ui.select(pdf());
    ui.submit();
    const old = ui.calls[0];
    old.callbacks.onNetworkError(new Error('offline'));
    await ui.finish(old);
    ui.click('Reintentar fallidos');
    const fresh = ui.calls[1];
    old.callbacks.onProgress({ loaded: 100, total: 100 });
    old.callbacks.onError({ file: 'stale error' });
    old.callbacks.onFlash(ui.page(old).flash);
    await old.callbacks.onSuccess(ui.page(old));
    await ui.finish(old);
    assert.equal(ui.rows()[0].state, 'uploading');
    assert.equal(ui.calls.length, 2);
    assert.ok(!ui.text().includes('stale error'));
    await ui.success(fresh);
    assert.equal(ui.rows().length, 0);
    assert.ok(ui.text().includes('1 almacenados'));
});

await test('unmount stops scheduling pending uploads and ignores callbacks from the departed project', async () => {
    const ui = mount();
    await ui.select(pdf(), pdf('pending.pdf'));
    ui.submit();
    const current = ui.calls[0];
    ui.app.unmount();
    current.callbacks.onFlash(ui.page(current).flash);
    await current.callbacks.onSuccess(ui.page(current));
    await ui.finish(current);
    assert.equal(ui.calls.length, 1);
});

await test('finish without response or cancellation pauses, while oversized HTTP rejection continues', async () => {
    const ui = mount();
    await ui.select(pdf(), pdf('next.pdf'));
    ui.submit();
    await ui.finish();
    assert.equal(ui.rows()[0].state, 'unconfirmed');
    ui.click('Reintentar fallidos');
    ui.calls[1].callbacks.onHttpException({ status: 413 });
    await ui.finish();
    assert.equal(ui.rows()[0].state, 'failed');
    ui.submit();
    ui.calls[2].callbacks.onCancel({});
    await ui.finish();
    assert.equal(ui.rows()[1].state, 'unconfirmed');
});

await test('a new selection clears former local results without resending stored documents', async () => {
    const ui = mount();
    await ui.select(pdf());
    ui.submit();
    await ui.success();
    await ui.select(pdf('new.pdf'));
    assert.equal(ui.rows().length, 1);
    assert.equal(ui.rows()[0].state, 'pending');
    assert.ok(!ui.text().includes('1 almacenados'));
    ui.submit();
    assert.equal(ui.calls[1].data.file.name, 'new.pdf');
});

await test('same-project prop updates during redirects and validation preserve selection, progress and per-file errors', async () => {
    const ui = mount();
    await ui.select(pdf('one.pdf'), pdf('two.pdf'), pdf('three.pdf'));
    const ids = ui.rows().map((row) => row.id);
    ui.submit();
    ui.calls[0].callbacks.onProgress({ loaded: 70, total: 100 });
    ui.pageProps.limits = { ...ui.pageProps.limits };
    await Vue.nextTick();
    assert.equal(ui.nodes('progress')[0].props.value, 70);
    await ui.success();
    ui.calls[1].callbacks.onError({
        file: 'El contenido del archivo debe ser un PDF.',
    });
    ui.pageProps.limits = { ...ui.pageProps.limits };
    await Vue.nextTick();
    await ui.finish();
    await ui.success();
    assert.deepEqual(
        ui.rows().map((row) => row.id),
        [ids[1]],
    );
    assert.deepEqual(
        ui.rows().map((row) => row.state),
        ['failed'],
    );
    assert.ok(ui.rows()[0].text.includes('debe ser un PDF'));
});

await test('a different project creates a fresh component and late callbacks never upload the old pending files', async () => {
    const ui = mount();
    await ui.select(pdf('old.pdf'), pdf('pending.pdf'));
    ui.submit();
    const old = ui.calls[0];
    ui.pageProps.projectId = 2;
    await Vue.nextTick();
    assert.equal(ui.rows().length, 0);
    old.callbacks.onFlash(ui.page(old).flash);
    await old.callbacks.onSuccess(ui.page(old));
    await ui.finish(old);
    assert.equal(ui.calls.length, 1);
    await ui.select(pdf('new.pdf'));
    ui.submit();
    assert.equal(ui.calls[1].url, '/projects/2/documents');
    assert.equal(ui.calls[1].data.file.name, 'new.pdf');
});

await test('unknown validation errors pause rather than silently skip a document', async () => {
    const ui = mount();
    await ui.select(pdf(), pdf('pending.pdf'));
    ui.submit();
    ui.calls[0].callbacks.onError({ unexpected: 'Not a file field' });
    await ui.finish();
    assert.equal(ui.rows()[0].state, 'unconfirmed');
    assert.equal(ui.calls.length, 1);
});

await test('a validation outcome cannot be replaced by a late success from the same attempt', async () => {
    const ui = mount();
    await ui.select(pdf());
    ui.submit();
    const call = ui.calls[0];
    call.callbacks.onError({
        file: 'Este PDF ya está cargado en el proyecto.',
    });
    call.callbacks.onFlash(ui.page(call).flash);
    await call.callbacks.onSuccess(ui.page(call));
    await ui.finish(call);
    assert.equal(ui.rows()[0].state, 'failed');
    assert.ok(ui.rows()[0].text.includes('ya está cargado'));
});

await test('a correlated uncertain-storage validation pauses and is never classified as definitively rejected', async () => {
    const ui = mount();
    await ui.select(pdf(), pdf('pending.pdf'));
    ui.submit();
    const call = ui.calls[0];
    call.callbacks.onFlash({
        documentUploadError: {
            attempt: call.callbacks.headers['X-Document-Upload-Attempt'],
            kind: 'unconfirmed',
        },
    });
    call.callbacks.onError({
        file: 'No se pudo completar o confirmar el almacenamiento.',
    });
    await ui.finish();
    assert.equal(ui.rows()[0].state, 'unconfirmed');
    assert.equal(ui.rows()[1].state, 'pending');
    assert.equal(ui.calls.length, 1);
    assert.ok(ui.rows()[0].text.includes('confirmar el almacenamiento'));
});

await test('a list refresh disables upload controls without discarding pending rows', async () => {
    const ui = mount();
    await ui.select(pdf(), pdf('next.pdf'));
    ui.pageProps.listRefreshing = true;
    await Vue.nextTick();
    assert.equal(ui.nodes('input')[0].props.disabled, true);
    ui.submit();
    assert.equal(ui.calls.length, 0);
    ui.pageProps.listRefreshing = false;
    await Vue.nextTick();
    ui.submit();
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.rows().length, 2);
});

function typeModule(path) {
    const module = { exports: {} };
    const { outputText } = ts.transpileModule(readFileSync(path, 'utf8'), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    });
    new Script(outputText, { filename: path }).runInNewContext({
        module,
        exports: module.exports,
    });
    return module.exports;
}

await test('Documents owns refresh and separates accepted structure from failed local extraction', async () => {
    const reloads = [];
    router.reload = (options) => reloads.push(options);
    let setUploadBusy;
    let uploadProps;
    const UploadStub = Vue.defineComponent({
        props: ['listRefreshing'],
        emits: ['busy'],
        setup(props, { emit }) {
            uploadProps = props;
            setUploadBusy = (value) => emit('busy', value);
            return () => Vue.h('form');
        },
    });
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
    const Show = component('resources/js/pages/projects/Show.vue', {
        vue: Vue,
        '@inertiajs/vue3': {
            router,
            Form: wrapper('form'),
            useForm: inertiaUseForm,
            Head: wrapper('span'),
            Link: wrapper('a'),
        },
        '@/actions/App/Http/Controllers/ProjectController': {
            __esModule: true,
            default: {},
        },
        '@/components/projects/ProjectAnalysis.vue': {
            __esModule: true,
            default: wrapper('section'),
        },
        '@/types/analysis': typeModule('resources/js/types/analysis.ts'),
        '@/components/Heading.vue': {
            __esModule: true,
            default: wrapper('h1'),
        },
        '@/components/projects/DocumentUploadForm.vue': {
            __esModule: true,
            default: UploadStub,
        },
        '@/components/projects/DocumentBibliographyForm.vue': {
            __esModule: true,
            default: wrapper('div'),
        },
        '@/components/projects/DocumentActions.vue': {
            __esModule: true,
            default: wrapper('div'),
        },
        '@/types/document': typeModule('resources/js/types/document.ts'),
        '@/types/project': typeModule('resources/js/types/project.ts'),
        '@/components/InputError.vue': {
            __esModule: true,
            default: InputError,
        },
        '@/components/ui/button': { Button: wrapper('button') },
        '@/components/ui/dialog': dialogs,
        '@/routes/projects': {
            index: () => '/projects',
            edit: () => '/projects/1/edit',
        },
    });
    const root = element('root');
    const app = renderer.createApp(Show, {
        project: {
            id: 1,
            title: 'Synthetic',
            status: 'draft',
            documents_count: 3,
            research_topic: null,
        },
        canUpload: true,
        canUpdate: false,
        canDelete: false,
        documentLimits: {
            max_file_bytes: 1024,
            max_files: 50,
            max_project_bytes: 262144000,
        },
        documents: ['recovered', 'not_recovered', 'error'].map(
            (diagnostic, id) => ({
                id,
                original_name: id + '.pdf',
                size: 100,
                status: 'stored',
                pdf_structure_status: 'valid_by_local_parser',
                text_diagnostic: diagnostic,
                retry_available: false,
            }),
        ),
    });
    app.mount(root);
    apps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    const button = nodes('button').find(
        (node) => text(node) === 'Actualizar lista',
    );
    assert.ok(button);
    assert.equal(button.parent.children[0].props.id, 'documents-heading');
    assert.ok(
        text().includes('Estructura aceptada; texto recuperado localmente'),
    );
    assert.ok(
        text().includes('Estructura aceptada; no se detectó texto localmente'),
    );
    assert.ok(
        text().includes(
            'Estructura aceptada; falló la extracción local de texto',
        ),
    );
    assert.ok(!text().includes('Extracción local inconclusa'));
    setUploadBusy(true);
    await Vue.nextTick();
    assert.equal(button.props.disabled, true);
    button.props.onClick();
    assert.equal(reloads.length, 0);
    setUploadBusy(false);
    await Vue.nextTick();
    button.props.onClick();
    await Vue.nextTick();
    assert.equal(uploadProps.listRefreshing, true);
    assert.deepEqual(Array.from(reloads[0].only), [
        'project',
        'documents',
        'canUpload',
    ]);
    reloads[0].onNetworkError();
    reloads[0].onFinish();
    await Vue.nextTick();
    assert.equal(uploadProps.listRefreshing, false);
    assert.ok(text().includes('Comprueba tu conexión'));
});

const originalDelete = router.delete.bind(router);
afterEach(() => {
    router.delete = originalDelete;
});

function mountDocumentActions(fetchResult) {
    const calls = [];
    const links = [];
    const revoked = [];
    const busy = [];
    let signal;
    router.delete = (url, options) => {
        calls.push({ url, options });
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
    const Actions = component(
        'resources/js/components/projects/DocumentActions.vue',
        {
            vue: Vue,
            '@inertiajs/vue3': { useForm: inertiaUseForm },
            '@/components/InputError.vue': {
                __esModule: true,
                default: InputError,
            },
            '@/components/ui/button': { Button: wrapper('button') },
            '@/components/ui/dialog': dialogs,
            '@/routes/projects/documents': {
                download: () => ({ url: '/projects/1/documents/2/download' }),
                destroy: () => ({ url: '/projects/1/documents/2' }),
            },
        },
        {
            fetch: async (url, options) => {
                signal = options.signal;
                return typeof fetchResult === 'function'
                    ? fetchResult(url, options)
                    : fetchResult;
            },
            AbortController,
            URL: {
                createObjectURL: () => 'blob:local-only',
                revokeObjectURL: (value) => revoked.push(value),
            },
            document: {
                createElement: () => {
                    const link = {
                        click() {
                            links.push({
                                href: this.href,
                                download: this.download,
                            });
                        },
                    };
                    return link;
                },
            },
            setTimeout: (callback) => {
                callback();
            },
        },
    );
    const root = element('root');
    const app = renderer.createApp(Actions, {
        projectId: 1,
        busy: false,
        document: {
            id: 2,
            original_name: 'original científico.pdf',
            size: 3,
            status: 'stored',
            can_download: true,
            can_delete: true,
        },
        onBusy: (value) => busy.push(value),
    });
    app.mount(root);
    apps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    return {
        calls,
        links,
        revoked,
        busy,
        text,
        app,
        setConfirmation: (value) => {
            const dialog = nodes('div').find(
                (node) => typeof node.props['onUpdate:open'] === 'function',
            );
            dialog.props['onUpdate:open'](value);
        },
        confirmationOpen: () =>
            nodes('div').find(
                (node) => typeof node.props['onUpdate:open'] === 'function',
            ).props.open,
        cancelConfirmation: () => {
            const cancel = nodes('button').find(
                (node) => text(node) === 'Cancelar',
            );
            assert.equal(cancel.props.type, 'button');
            cancel.props.onClick?.({});
            // Exercise the DialogClose model contract; no form submit event.
            const dialog = nodes('div').find(
                (node) => typeof node.props['onUpdate:open'] === 'function',
            );
            dialog.props['onUpdate:open'](false);
        },
        signal: () => signal,
        download: () =>
            nodes('button')
                .find((node) => text(node) === 'Descargar')
                .props.onClick({}),
        remove: () => nodes('form')[0].props.onSubmit({ preventDefault() {} }),
    };
}
const settleActions = async () => {
    await new Promise((resolve) => setImmediate(resolve));
    await Vue.nextTick();
};

await test('document downloads create a temporary local URL only after a complete PDF response', async () => {
    const ui = mountDocumentActions({
        ok: true,
        redirected: false,
        headers: new Headers({ 'Content-Type': 'application/pdf' }),
        blob: async () => new Blob(['PDF']),
    });
    await ui.download();
    await settleActions();
    assert.deepEqual(ui.links, [
        { href: 'blob:local-only', download: 'original científico.pdf' },
    ]);
    assert.deepEqual(ui.revoked, ['blob:local-only']);
    assert.ok(ui.busy.includes(true));
    assert.equal(ui.busy.at(-1), false);
});

await test('download errors are visible without replacing the project page', async () => {
    const ui = mountDocumentActions({
        ok: false,
        redirected: false,
        headers: new Headers({ 'Content-Type': 'application/json' }),
        json: async () => ({
            message: 'El archivo no coincide con su registro.',
        }),
    });
    await ui.download();
    await settleActions();
    assert.ok(ui.text().includes('El archivo no coincide'));
    assert.equal(ui.links.length, 0);
});

await test('incomplete PDFs and login redirects are never offered as downloads', async () => {
    for (const response of [
        {
            ok: true,
            redirected: false,
            headers: new Headers({ 'Content-Type': 'application/pdf' }),
            blob: async () => new Blob(['P']),
        },
        {
            ok: true,
            redirected: true,
            headers: new Headers({ 'Content-Type': 'text/html' }),
        },
    ]) {
        const ui = mountDocumentActions(response);
        await ui.download();
        await settleActions();
        assert.equal(ui.links.length, 0);
        assert.match(ui.text(), /incompleta|sesión/);
    }
});

await test('document deletion sends explicit confirmation and shows recoverable server errors', async () => {
    const ui = mountDocumentActions(null);
    assert.equal(ui.calls.length, 0);
    assert.ok(ui.text().includes('Esta acción no se puede deshacer'));
    ui.remove();
    assert.equal(ui.calls.length, 1);
    assert.equal(ui.calls[0].options.data.confirmed, true);
    ui.calls[0].options.onError({
        document: 'Eliminación pendiente. Reintenta.',
    });
    ui.calls[0].options.onFinish({});
    await Vue.nextTick();
    assert.ok(ui.text().includes('Eliminación pendiente'));
    assert.equal(ui.busy.at(-1), false);
});

await test('uncertain delete responses advise refreshing before retrying', async () => {
    const ui = mountDocumentActions(null);
    ui.remove();
    ui.calls[0].options.onNetworkError({});
    ui.calls[0].options.onFinish({});
    await Vue.nextTick();
    assert.ok(ui.text().includes('Actualiza la lista antes de reintentar'));
});

await test('unmount aborts an unfinished download and late results cannot trigger it', async () => {
    let resolve;
    const ui = mountDocumentActions(
        () =>
            new Promise((done) => {
                resolve = done;
            }),
    );
    const promise = ui.download();
    await Vue.nextTick();
    ui.app.unmount();
    apps.splice(apps.indexOf(ui.app), 1);
    assert.equal(ui.signal().aborted, true);
    resolve({
        ok: true,
        redirected: false,
        headers: new Headers({ 'Content-Type': 'application/pdf' }),
        blob: async () => new Blob(['PDF']),
    });
    await promise;
    assert.equal(ui.links.length, 0);
});

function mountProjectLifecycle(status = 'deleting') {
    const calls = [];
    router.delete = (url, options) => {
        calls.push({ url, options });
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
    const Show = component('resources/js/pages/projects/Show.vue', {
        vue: Vue,
        '@inertiajs/vue3': {
            router,
            useForm: inertiaUseForm,
            Head: wrapper('span'),
            Link: wrapper('a'),
        },
        '@/actions/App/Http/Controllers/ProjectController': {
            __esModule: true,
            default: { destroy: { url: (id) => '/projects/' + id } },
        },
        '@/components/projects/ProjectAnalysis.vue': {
            __esModule: true,
            default: wrapper('section'),
        },
        '@/types/analysis': typeModule('resources/js/types/analysis.ts'),
        '@/components/Heading.vue': {
            __esModule: true,
            default: wrapper('h1'),
        },
        '@/components/projects/DocumentUploadForm.vue': {
            __esModule: true,
            default: wrapper('div'),
        },
        '@/components/projects/DocumentBibliographyForm.vue': {
            __esModule: true,
            default: wrapper('div'),
        },
        '@/components/projects/DocumentActions.vue': {
            __esModule: true,
            default: wrapper('div'),
        },
        '@/types/document': typeModule('resources/js/types/document.ts'),
        '@/types/project': typeModule('resources/js/types/project.ts'),
        '@/components/InputError.vue': {
            __esModule: true,
            default: InputError,
        },
        '@/components/ui/button': { Button: wrapper('button') },
        '@/components/ui/dialog': dialogs,
        '@/routes/projects': {
            index: () => '/projects',
            edit: () => '/projects/1/edit',
        },
    });
    const root = element('root');
    const app = renderer.createApp(Show, {
        project: {
            id: 1,
            title: 'Synthetic project',
            status,
            documents_count: 2,
            research_topic: null,
        },
        canUpdate: false,
        canDelete: true,
        canUpload: false,
        documents: [],
        documentLimits: {},
    });
    app.mount(root);
    apps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    return {
        calls,
        text,
        setConfirmation: (value) => {
            const dialog = nodes('div').find(
                (node) => typeof node.props['onUpdate:open'] === 'function',
            );
            dialog.props['onUpdate:open'](value);
        },
        confirmationOpen: () =>
            nodes('div').find(
                (node) => typeof node.props['onUpdate:open'] === 'function',
            ).props.open,
        cancelConfirmation: () => {
            const cancel = nodes('button').find(
                (node) => text(node) === 'Cancelar',
            );
            assert.equal(cancel.props.type, 'button');
            cancel.props.onClick?.({});
            // Exercise the DialogClose model contract; no form submit event.
            const dialog = nodes('div').find(
                (node) => typeof node.props['onUpdate:open'] === 'function',
            );
            dialog.props['onUpdate:open'](false);
        },
        submit: () => nodes('form')[0].props.onSubmit({ preventDefault() {} }),
    };
}
await test('pending project deletion shows remaining work and requires explicit confirmed submission', async () => {
    const ui = mountProjectLifecycle();
    assert.ok(ui.text().includes('Continuar eliminación'));
    assert.ok(ui.text().includes('Quedan 2 registros'));
    assert.ok(ui.text().includes('irreversible'));
    assert.equal(ui.calls.length, 0);
    ui.submit();
    assert.equal(ui.calls[0].options.data.confirmed, true);
    ui.calls[0].options.onError({ project: 'Quedan archivos pendientes.' });
    ui.calls[0].options.onFinish({});
    await Vue.nextTick();
    assert.ok(ui.text().includes('Quedan archivos pendientes.'));
});
await test('failed projects retain a recovery action and uncertain network results are explained', async () => {
    const ui = mountProjectLifecycle('deletion_failed');
    assert.ok(ui.text().includes('Eliminación incompleta o fallida'));
    ui.submit();
    ui.calls[0].options.onNetworkError({});
    ui.calls[0].options.onFinish({});
    await Vue.nextTick();
    assert.ok(ui.text().includes('Actualiza el listado antes de continuar'));
    assert.ok(ui.text().includes('Continuar eliminación'));
});

await test('dismissing the document confirmation before submission never sends a destructive request', async () => {
    const ui = mountDocumentActions({});
    ui.setConfirmation(true);
    await Vue.nextTick();
    assert.equal(ui.confirmationOpen(), true);
    ui.cancelConfirmation();
    await Vue.nextTick();
    assert.equal(ui.confirmationOpen(), false);
    assert.equal(ui.calls.length, 0);
    ui.setConfirmation(true);
    await Vue.nextTick();
    assert.equal(ui.confirmationOpen(), true);
    assert.equal(ui.calls.length, 0);
});
await test('dismissing the project confirmation keeps deletion unstarted', async () => {
    const ui = mountProjectLifecycle('draft');
    ui.setConfirmation(true);
    await Vue.nextTick();
    assert.equal(ui.confirmationOpen(), true);
    ui.cancelConfirmation();
    await Vue.nextTick();
    assert.equal(ui.confirmationOpen(), false);
    assert.equal(ui.calls.length, 0);
});

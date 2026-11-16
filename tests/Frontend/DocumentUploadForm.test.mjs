import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { Script } from 'node:vm';
import { compileScript, parse } from '@vue/compiler-sfc';
import ts from 'typescript';
import * as Vue from 'vue';

// Mount the actual Vue templates without a browser or additional dependencies.
// Only Inertia's transport and the visual Button/Label wrappers are substituted.
function component(path, imports) {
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

function mount() {
    let options;
    let posts = 0;
    const form = Vue.reactive({
        file: null,
        errors: {},
        processing: false,
        clearErrors() {
            this.errors = {};
            return this;
        },
        setError(key, value) {
            this.errors[key] = value;
            return this;
        },
        reset() {
            this.file = null;
        },
        post(_url, callbacks) {
            posts++;
            options = callbacks;
            this.processing = true;
        },
    });
    const Upload = component(
        'resources/js/components/projects/DocumentUploadForm.vue',
        {
            vue: Vue,
            '@inertiajs/vue3': { useForm: () => form },
            '@/components/InputError.vue': {
                __esModule: true,
                default: InputError,
            },
            '@/components/ui/button': { Button: wrapper('button') },
            '@/components/ui/label': { Label: wrapper('label') },
            '@/routes/projects/documents': {
                store: () => ({ url: '/projects/1/documents' }),
            },
        },
    );
    const root = element('root');
    renderer
        .createApp(Upload, {
            projectId: 1,
            limits: {
                max_file_bytes: 1024,
                max_files: 50,
                max_project_bytes: 262144000,
            },
        })
        .mount(root);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    const select = async (file) => {
        nodes('input')[0].props.onChange({ target: { files: [file] } });
        await Vue.nextTick();
    };
    const submit = () =>
        nodes('form')[0].props.onSubmit({ preventDefault() {} });
    return {
        form,
        nodes,
        text,
        select,
        submit,
        options: () => options,
        posts: () => posts,
    };
}

await test('the real template contains only the PDF file selector and renders every server error', async () => {
    const ui = mount();
    assert.equal(ui.nodes('input').length, 1);
    assert.equal(ui.nodes('input')[0].props.type, 'file');
    for (const message of [
        'Este PDF ya está cargado en el proyecto.',
        'El contenido del archivo debe ser un PDF.',
        'El archivo supera el tamaño máximo permitido.',
        'La estructura del PDF es inconclusa.',
        'Ocurrió un fallo técnico durante la inspección.',
        'El proyecto alcanzó el límite de documentos.',
        'No se pudo completar o confirmar el almacenamiento.',
    ]) {
        ui.form.setError('file', message);
        await Vue.nextTick();
        assert.ok(ui.text().includes(message));
        assert.equal(
            ui.nodes('div').find((node) => node.props.id === 'pdf-error').props
                .role,
            'alert',
        );
        assert.equal(ui.nodes('input')[0].props['aria-invalid'], true);
        assert.notEqual(
            ui.nodes('div').find((node) => node.props.id === 'pdf-error').style
                .display,
            'none',
        );
    }
});

await test('selection explains invalid types and oversized files without submitting them', async () => {
    const ui = mount();
    await ui.select({ name: 'notes.txt', size: 10, type: 'text/plain' });
    assert.ok(ui.text().includes('Selecciona un archivo PDF'));
    ui.submit();
    assert.equal(ui.posts(), 0);
    await ui.select({ name: 'large.pdf', size: 1025, type: 'application/pdf' });
    assert.ok(ui.text().includes('tamaño máximo'));
    ui.submit();
    assert.equal(ui.posts(), 0);
});

await test('pending uploads disable controls and failed uploads preserve selection for retry', async () => {
    const ui = mount();
    const file = { name: 'scan.pdf', size: 500, type: '' };
    await ui.select(file);
    ui.submit();
    await Vue.nextTick();
    assert.equal(ui.nodes('button')[0].props.disabled, true);
    assert.equal(ui.nodes('input')[0].props.disabled, true);
    ui.submit();
    assert.equal(ui.posts(), 1);
    const selectedInput = ui.nodes('input')[0];
    ui.form.setError('file', 'Este PDF ya está cargado en el proyecto.');
    ui.form.processing = false;
    await Vue.nextTick();
    assert.equal(Vue.toRaw(ui.form.file), file);
    assert.equal(ui.nodes('input')[0], selectedInput);
    assert.ok(ui.text().includes('ya está cargado'));
    assert.equal(ui.nodes('button')[0].props.disabled, false);
    ui.submit();
    assert.equal(ui.posts(), 2);
    assert.deepEqual(ui.form.errors, {});
});

await test('new selections clear old errors and success alone resets the native selector', async () => {
    const ui = mount();
    ui.form.setError('file', 'old failure');
    await ui.select({ name: 'valid.pdf', size: 500, type: 'application/pdf' });
    assert.ok(!ui.text().includes('old failure'));
    const original = ui.nodes('input')[0];
    ui.submit();
    ui.options().onSuccess();
    ui.form.processing = false;
    await Vue.nextTick();
    assert.equal(ui.form.file, null);
    assert.notEqual(ui.nodes('input')[0], original);
    assert.equal(ui.nodes('button')[0].props.disabled, true);
});

await test('network and HTTP failures display safe actionable messages and keep the selected file', async () => {
    const ui = mount();
    await ui.select({ name: 'valid.pdf', size: 500, type: 'application/pdf' });
    ui.submit();
    assert.equal(ui.options().onNetworkError(), false);
    await Vue.nextTick();
    assert.ok(ui.text().includes('Comprueba tu conexión'));
    for (const [status, expected] of [
        [413, 'límite de tamaño'],
        [419, 'sesión ha vencido'],
        [403, 'permiso'],
        [404, 'no está disponible'],
        [500, 'problema temporal'],
    ]) {
        assert.equal(ui.options().onHttpException({ status }), false);
        await Vue.nextTick();
        assert.ok(ui.text().includes(expected));
        assert.equal(ui.form.file.name, 'valid.pdf');
    }
});

import assert from 'node:assert/strict';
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

globalThis.Document ??= class {};
globalThis.ShadowRoot ??= class {};
function element(type, text = '') {
    return {
        type,
        text,
        props: {},
        style: {},
        children: [],
        parent: null,
        listeners: {},
        addEventListener(name, callback) {
            this.listeners[name] = callback;
        },
        removeEventListener(name) {
            delete this.listeners[name];
        },
        getRootNode() {
            return {};
        },
    };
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

const originalPatch = router.patch.bind(router);
const bibliographyApps = [];
afterEach(() => {
    for (const app of bibliographyApps.splice(0)) app.unmount();
    router.patch = originalPatch;
});
function mountBibliography(metadata = null) {
    let form;
    const calls = [];
    const events = [];
    router.patch = (url, data, callbacks) => {
        calls.push({ url, data, callbacks });
        callbacks.onBefore?.({});
        callbacks.onStart?.({});
    };
    const Form = component(
        'resources/js/components/projects/DocumentBibliographyForm.vue',
        {
            vue: Vue,
            '@inertiajs/vue3': {
                useForm: (data) => (form = inertiaUseForm(data)),
            },
            '@/actions/App/Http/Controllers/DocumentController': {
                __esModule: true,
                default: {
                    updateBibliography: {
                        url: ([project, document]) =>
                            '/projects/' +
                            project +
                            '/documents/' +
                            document +
                            '/bibliography',
                    },
                },
            },
            '@/components/InputError.vue': {
                __esModule: true,
                default: InputError,
            },
            '@/components/ui/button': { Button: wrapper('button') },
        },
    );
    const props = Vue.reactive({
        projectId: 1,
        documentId: 7,
        metadata,
        busy: false,
    });
    const root = element('root');
    const app = renderer.createApp({
        setup: () => () =>
            Vue.h(Form, { ...props, onBusy: (value) => events.push(value) }),
    });
    app.mount(root);
    bibliographyApps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) => node.text + node.children.map(text).join('');
    return {
        props,
        calls,
        events,
        nodes,
        text,
        form: () => form,
        submit: () => nodes('form')[0].props.onSubmit({ preventDefault() {} }),
        clear: () => nodes('button')[1].props.onClick({}),
    };
}
await test('optional bibliography form submits ordered literal authors and null optional fields', async () => {
    const ui = mountBibliography();
    assert.equal(ui.nodes('details').length, 1);
    assert.match(ui.text(), /sin verificación automática/);
    assert.match(ui.text(), /futuras ejecuciones/);
    for (const [field, value] of [
        ['title', ' Título ficticio '],
        ['authors', 'Ana de la Cruz\nInstitución Ficticia\n'],
        ['year', '2026'],
    ]) {
        const input = [...ui.nodes('input'), ...ui.nodes('textarea')].find(
            (node) => node.props.id === 'bibliography-7-' + field,
        );
        assert.ok(input);
        input.value = value;
        input.listeners.input({ target: input });
    }
    await Vue.nextTick();
    ui.submit();
    assert.deepEqual(JSON.parse(JSON.stringify(ui.calls[0].data)), {
        bibliographic_metadata: {
            title: 'Título ficticio',
            authors: ['Ana de la Cruz', 'Institución Ficticia'],
            year: 2026,
            journal: null,
            doi: null,
        },
    });
    assert.equal(ui.calls[0].url, '/projects/1/documents/7/bibliography');
    assert.equal(ui.calls[0].callbacks.errorBag, 'bibliography7');
    assert.equal(ui.events.at(-1), true);
    ui.calls[0].callbacks.onSuccess({});
    ui.calls[0].callbacks.onFinish({});
    await Vue.nextTick();
    assert.match(ui.text(), /Metadatos guardados/);
    assert.equal(ui.events.at(-1), false);
});
await test('bibliography clear persists null and empties the fields after success', async () => {
    const ui = mountBibliography({
        title: 'Original',
        authors: ['A', 'B'],
        year: 2020,
        journal: null,
        doi: null,
    });
    assert.equal(ui.form().authors, 'A\nB');
    ui.clear();
    assert.equal(ui.calls[0].data.bibliographic_metadata, null);
    ui.calls[0].callbacks.onSuccess({});
    ui.calls[0].callbacks.onFinish({});
    await Vue.nextTick();
    assert.equal(ui.form().title, '');
    assert.equal(ui.form().authors, '');
    assert.equal(ui.form().year, '');
});
await test('bibliography form preserves input on validation and reports an uncertain network result', async () => {
    const ui = mountBibliography();
    ui.form().title = 'Conservar';
    ui.submit();
    ui.calls[0].callbacks.onError({
        'bibliographic_metadata.year': 'Año inválido',
    });
    ui.calls[0].callbacks.onFinish({});
    await Vue.nextTick();
    assert.match(ui.text(), /Año inválido/);
    assert.equal(ui.form().title, 'Conservar');
    ui.submit();
    ui.calls[1].callbacks.onNetworkError({});
    ui.calls[1].callbacks.onFinish({});
    await Vue.nextTick();
    assert.match(ui.text(), /No se pudo confirmar el guardado/);
    assert.equal(ui.form().title, 'Conservar');
});
await test('bibliography form cannot submit while another document action is busy', async () => {
    const ui = mountBibliography();
    ui.props.busy = true;
    await Vue.nextTick();
    ui.submit();
    ui.clear();
    assert.equal(ui.calls.length, 0);
    assert.equal(
        ui.nodes('input').every((node) => node.props.disabled),
        true,
    );
});

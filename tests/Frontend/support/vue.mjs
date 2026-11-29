import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { Script } from 'node:vm';
import { compileScript, parse } from '@vue/compiler-sfc';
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
        style: { display: '' },
        children: [],
        parent: null,
        addEventListener() {},
        removeEventListener() {},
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

export { component, element, renderer, InputError, wrapper };

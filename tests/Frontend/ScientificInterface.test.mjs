import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import * as Vue from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
import { Script } from 'node:vm';
import {
    component,
    element,
    renderer,
    InputError,
    wrapper,
} from './support/vue.mjs';

const apps = [];
const originalPost = router.post.bind(router);
const originalReload = router.reload.bind(router);
afterEach(() => {
    for (const app of apps.splice(0)) app.unmount();
    router.post = originalPost;
    router.reload = originalReload;
});
function module(path) {
    const output = ts.transpileModule(readFileSync(path, 'utf8'), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            target: ts.ScriptTarget.ES2022,
        },
    }).outputText;
    const exports = {};
    new Script(output).runInNewContext({ exports });
    return exports;
}
const types = module('resources/js/types/analysis.ts');
function mount(path, props, inertia = {}, imports = {}) {
    const view = component(path, {
        vue: Vue,
        '@inertiajs/vue3': {
            Head: wrapper('span'),
            Link: wrapper('a'),
            useForm,
            router,
            ...inertia,
        },
        '@/components/Heading.vue': {
            __esModule: true,
            default: wrapper('h1'),
        },
        '@/components/InputError.vue': {
            __esModule: true,
            default: InputError,
        },
        '@/components/ui/button': { Button: wrapper('button') },
        '@/types/analysis': types,
        ...imports,
    });
    const root = element('root');
    const reactive = Vue.reactive(props);
    const app = renderer.createApp({
        setup: () => () => Vue.h(view, reactive),
    });
    app.mount(root);
    apps.push(app);
    const nodes = (type, node = root) => [
        ...(node.type === type ? [node] : []),
        ...node.children.flatMap((child) => nodes(type, child)),
    ];
    const text = (node = root) =>
        node.text + node.children.map((child) => text(child)).join('');
    return { nodes, text, props: reactive, app };
}

await test('project analysis exposes persisted history and blocks provider-disabled and insufficient starts', async () => {
    const calls = [];
    router.post = (...args) => calls.push(args);
    const ui = mount('resources/js/components/projects/ProjectAnalysis.vue', {
        project: {
            id: 1,
            title: 'Proyecto',
            status: 'draft',
            research_topic: 'Tema',
        },
        documents: [],
        available: false,
        busy: false,
        analyses: {
            data: [
                {
                    id: 3,
                    status: 'interrupted',
                    created_at: '2026-11-28T12:00:00Z',
                },
            ],
            prev_page_url: null,
            next_page_url: null,
        },
    });
    assert.match(ui.text(), /Inicio deshabilitado/);
    assert.match(ui.text(), /Interrumpido/);
    assert.equal(ui.nodes('button')[0].props.disabled, true);
    ui.nodes('form')[0].props.onSubmit({ preventDefault() {} });
    assert.equal(calls.length, 0);
    ui.props.available = true;
    await Vue.nextTick();
    assert.equal(ui.nodes('button')[0].props.disabled, true);
});

await test('progress displays persisted counts and partial availability then recovers final results', async () => {
    let polling;
    let started = 0;
    let stopped = 0;
    const reloads = [];
    router.reload = (options) => reloads.push(options);
    const ui = mount(
        'resources/js/pages/analyses/Show.vue',
        {
            project: { id: 1, title: 'Proyecto' },
            analysis: {
                id: 3,
                status: 'running',
                processing_status: 'active',
                preparation_status: 'ready',
                completed_units: 2,
                total_units: 15,
                stages: [
                    {
                        id: 1,
                        stage: 'P1',
                        state: 'completed',
                        run_document_id: 6,
                    },
                ],
            },
            results: {
                availability: 'partial',
                docx_available: false,
                writing: null,
            },
            resultError: null,
            canStart: false,
        },
        {
            usePoll: (_interval, options) => {
                polling = options;
                return { start: () => started++, stop: () => stopped++ };
            },
        },
        {
            '@/components/ScientificValue.vue': {
                __esModule: true,
                default: wrapper('div'),
            },
        },
    );
    assert.equal(started, 1);
    assert.match(ui.text(), /2 de 15/);
    assert.match(ui.text(), /Resultados parciales/);
    assert.equal(ui.nodes('progress')[0].props.value, 2);
    assert.ok(!ui.text().includes('Estado del arte · DOCX'));
    assert.ok(ui.text().includes('Reporte de resultados · HTML'));
    polling.onNetworkError();
    await Vue.nextTick();
    assert.match(ui.text(), /último estado recibido/);
    const refresh = ui
        .nodes('button')
        .find((node) => ui.text(node) === 'Actualizar estado');
    refresh.props.onClick();
    assert.deepEqual(Array.from(reloads[0].only), [
        'analysis',
        'results',
        'resultError',
        'canStart',
    ]);
    ui.props.analysis = {
        ...ui.props.analysis,
        status: 'completed',
        processing_status: 'completed',
        completed_units: 15,
    };
    ui.props.results = {
        availability: 'technically_complete',
        docx_available: true,
        writing: {
            writing_blocks: [{ id: 'b1', content: 'Síntesis literal [D1]' }],
        },
    };
    reloads[0].onFinish();
    await Vue.nextTick();
    assert.ok(stopped > 0);
    assert.match(ui.text(), /Paquete técnicamente completo/);
    assert.match(ui.text(), /Síntesis literal \[D1\]/);
    assert.ok(ui.text().includes('Estado del arte · DOCX'));
    assert.match(ui.text(), /revisión científica permanece pendiente/);
    ui.props.results = null;
    ui.props.resultError = 'No se pueden validar los resultados persistidos.';
    await Vue.nextTick();
    assert.ok(!ui.text().includes('Estado del arte · DOCX'));
    assert.ok(!ui.text().includes('Reporte de resultados · HTML'));
});

await test('scientific report values escape markup and distinguish absent partial sections', async () => {
    const ui = mount('resources/js/components/ScientificValue.vue', {
        value: null,
    });
    assert.match(ui.text(), /Todavía no disponible/);
    ui.props.value = '<script>unsafe()</script>';
    await Vue.nextTick();
    assert.match(ui.text(), /<script>unsafe/);
    assert.equal(ui.nodes('script').length, 0);
});

await test('navigation and appearance preserve the existing preference contract in Spanish', async () => {
    const calls = [];
    const appearance = Vue.ref('system');
    const icon = wrapper('svg');
    const ui = mount(
        'resources/js/components/AppearanceTabs.vue',
        {},
        {},
        {
            '@lucide/vue': { Monitor: icon, Moon: icon, Sun: icon },
            '@/composables/useAppearance': {
                useAppearance: () => ({
                    appearance,
                    updateAppearance: (value) => {
                        calls.push(value);
                        appearance.value = value;
                    },
                }),
            },
        },
    );
    assert.match(ui.text(), /Claro/);
    assert.match(ui.text(), /Oscuro/);
    assert.match(ui.text(), /Sistema/);
    assert.equal(ui.nodes('button')[2].props['aria-pressed'], true);
    ui.nodes('button')[1].props.onClick();
    await Vue.nextTick();
    assert.deepEqual(calls, ['dark']);
    assert.equal(ui.nodes('button')[1].props['aria-pressed'], true);
    const sidebar = readFileSync(
        'resources/js/components/AppSidebar.vue',
        'utf8',
    );
    assert.ok(!/Repository|Documentation|starter-kit/.test(sidebar));
    assert.ok(sidebar.includes("title: 'Inicio'"));
    assert.ok(
        sidebar.indexOf("title: 'Inicio'") <
            sidebar.indexOf("title: 'Proyectos'"),
    );
    const preference = readFileSync(
        'resources/js/composables/useAppearance.ts',
        'utf8',
    );
    assert.match(preference, /localStorage/);
    assert.match(preference, /matchMedia/);
});

await test('valid corpus submission retains its key across an uncertain retry and blocks concurrent sends', async () => {
    const calls = [];
    router.post = (url, data, options) => {
        calls.push({ url, data, options });
        options.onBefore?.({});
        options.onStart?.({});
    };
    const documents = Array.from({ length: 5 }, (_, index) => ({
        id: index + 1,
        original_name: 'D' + index + '.pdf',
        status: 'stored',
        pdf_structure_status: 'valid_by_local_parser',
    }));
    const ui = mount('resources/js/components/projects/ProjectAnalysis.vue', {
        project: { id: 1, status: 'draft', research_topic: 'Tema' },
        documents,
        available: true,
        busy: false,
        analyses: { data: [], prev_page_url: null, next_page_url: null },
    });
    ui.nodes('input')[0].props['onUpdate:modelValue']([1, 2, 3, 4, 5]);
    await Vue.nextTick();
    const submit = () =>
        ui.nodes('form')[0].props.onSubmit({ preventDefault() {} });
    submit();
    submit();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/projects/1/analyses');
    assert.deepEqual(Array.from(calls[0].data.documents), [1, 2, 3, 4, 5]);
    const key = calls[0].data.idempotency_key;
    assert.match(key, /^[a-f0-9-]{36}$/);
    calls[0].options.onNetworkError();
    calls[0].options.onFinish({});
    await Vue.nextTick();
    assert.match(ui.text(), /se conserva la clave/);
    submit();
    assert.equal(calls.length, 2);
    assert.equal(calls[1].data.idempotency_key, key);
    calls[1].options.onFinish({});
    ui.props.documents = documents.slice(0, 4);
    await Vue.nextTick();
    assert.equal(ui.nodes('button')[0].props.disabled, true);
});

await test('research presentation uses article fields, reference labels and explicit unsupported content', async () => {
    const ui = mount('resources/js/components/ScientificValue.vue', {
        kind: 'extraction',
        value: [
            {
                label: 'D1',
                document_ref: 'document:1',
                original_name: 'articulo.pdf',
                extraction: {
                    status: 'partial',
                    error: 'partial_extraction',
                    evidence: [
                        {
                            page_nullable: 2,
                            fragment: 'Fragmento documental conservado',
                            status: 'attributable',
                            reason: 'page_matches',
                        },
                    ],
                    facts: [
                        {
                            field_code: 'C02',
                            accepted_value: 'Objetivo declarado',
                            assessment: 'supported',
                            evidence_refs: ['e1'],
                        },
                        {
                            field_code: 'C06',
                            accepted_value: null,
                            proposal: { value: 'Resultado sin respaldo' },
                            assessment: 'unsupported',
                        },
                    ],
                },
            },
        ],
    });
    assert.equal(ui.nodes('table').length, 1);
    assert.match(ui.text(), /Objetivo declarado/);
    assert.match(ui.text(), /Resultados declarados/);
    assert.match(ui.text(), /Sin contenido documental confirmado/);
    assert.ok(!ui.text().includes('Resultado sin respaldo'));
    assert.match(ui.text(), /Referencias de evidencia/);
    assert.match(ui.text(), /partial_extraction/);
    assert.match(ui.text(), /Fragmento documental conservado/);
    ui.props.kind = 'utilization';
    ui.props.references = { f1: 'Hallazgo 1', b1: 'Bloque 1' };
    ui.props.value = {
        technical_valid: false,
        status: 'partial',
        warnings: [{ code: 'partial_match' }],
        semantic_checks_pending: ['Verificar el alcance'],
        usage_matches: [
            {
                source_ref: 'f1',
                usage_status: 'partially_used',
                matched_text: 'Fragmento exacto [D1]',
                block_ref: 'b1',
                explanation: 'Revisión pendiente',
                localization_verified: true,
                semantic_review: 'required',
            },
        ],
    };
    await Vue.nextTick();
    assert.match(ui.text(), /Hallazgo 1/);
    assert.match(ui.text(), /Uso parcial/);
    assert.match(ui.text(), /Fragmento exacto/);
    assert.match(ui.text(), /Advertencias/);
    assert.match(ui.text(), /partial_match/);
    assert.match(ui.text(), /Verificar el alcance/);
    assert.match(ui.text(), /Conformidad técnica: No/);
    assert.match(ui.text(), /Bloque 1/);
});

await test('findings and claim fragments remain readable without presenting technical IDs as headings', async () => {
    const ui = mount('resources/js/components/ScientificValue.vue', {
        kind: 'findings',
        references: { 'document:1': 'D1' },
        value: {
            status: 'partial',
            findings: [
                {
                    id: 'internal-sha',
                    proposal: {
                        type: 'difference',
                        description: 'Diferencia entre condiciones',
                        justification: 'Comparación acotada',
                        related_document_refs: ['document:1'],
                        uncertainty_note: 'No permite generalizar',
                        evidence_refs: ['e1'],
                    },
                    assessment: 'supported',
                    scientific_verification: 'not_performed',
                    relation_confirmed: false,
                },
            ],
        },
    });
    assert.match(ui.text(), /Diferencia entre condiciones/);
    assert.match(ui.text(), /Fuentes: D1/);
    assert.match(ui.text(), /No permite generalizar/);
    assert.ok(!ui.text().includes('internal-sha'));
    ui.props.kind = 'traceability';
    ui.props.value = {
        claims: [
            {
                claim_text: 'Afirmación propuesta',
                evidence_status: 'insufficient',
                assessment_note: 'Revisar atribución',
                source_text: 'Fragmento original',
                evidence_links: [
                    {
                        document_ref: 'document:1',
                        page_nullable: 2,
                        fragment: 'Evidencia textual',
                    },
                ],
                warnings: ['Requiere revisión'],
            },
        ],
        coverage: [
            { status: 'partial', uncovered_segments: ['Texto pendiente'] },
        ],
    };
    await Vue.nextTick();
    assert.match(ui.text(), /Respaldo propuesto insuficiente/);
    assert.match(ui.text(), /Página 2/);
    assert.match(ui.text(), /Evidencia textual/);
    assert.match(ui.text(), /Texto pendiente/);
    assert.match(ui.text(), /Requiere revisión/);
});

await test('a preauthorized corpus can be submitted from the real project component with one click', async () => {
    const calls = [];
    router.post = (url, data, options) => {
        calls.push({ url, data, options });
        options.onBefore?.({});
        options.onStart?.({});
    };
    const ids = [10, 11, 12, 13, 14, 15, 16];
    const ui = mount('resources/js/components/projects/ProjectAnalysis.vue', {
        project: { id: 2, status: 'draft', research_topic: 'Synthetic topic' },
        documents: ids.map((id) => ({
            id,
            original_name: 'sample-' + id + '.pdf',
            status: 'stored',
            pdf_structure_status: 'valid_by_local_parser',
        })),
        authorizedAnalysis: { id: 17, document_ids: ids },
        available: true,
        busy: false,
        analyses: { data: [], prev_page_url: null, next_page_url: null },
    });
    assert.match(ui.text(), /#17/);
    assert.equal(ui.nodes('button')[0].props.disabled, false);
    ui.nodes('form')[0].props.onSubmit({ preventDefault() {} });
    ui.nodes('form')[0].props.onSubmit({ preventDefault() {} });
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/projects/2/analyses');
    assert.deepEqual(Array.from(calls[0].data.documents), ids);
    calls[0].options.onFinish({});
});

await test('a durable web request polls while native preparation has not yet been admitted', async () => {
    let started = 0;
    let stopped = 0;
    const ui = mount(
        'resources/js/pages/analyses/Show.vue',
        {
            project: { id: 2, title: 'Synthetic project' },
            analysis: {
                id: 17,
                status: 'queued',
                web_requested_at: '2026-12-01T00:00:00Z',
                processing_status: null,
                preparation_status: null,
                stages: [],
            },
            results: null,
            resultError: null,
            canStart: false,
        },
        {
            usePoll: () => ({
                start: () => {
                    started++;
                },
                stop: () => {
                    stopped++;
                },
            }),
        },
        {
            '@/components/ScientificValue.vue': {
                __esModule: true,
                default: wrapper('div'),
            },
        },
    );
    assert.equal(started, 1);
    assert.match(ui.text(), /Solicitud registrada/);
    ui.props.analysis.status = 'cancelled';
    await Vue.nextTick();
    assert.equal(stopped, 1);
});

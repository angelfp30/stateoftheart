<script setup lang="ts">
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ScientificValue from '@/components/ScientificValue.vue';
import { Button } from '@/components/ui/button';
import type { AnalysisSummary } from '@/types/analysis';
import { analysisStatusLabels, stageLabels } from '@/types/analysis';
const props = defineProps<{
    project: { id: number; title: string };
    analysis: AnalysisSummary;
    results: Record<string, unknown> | null;
    resultError: string | null;
    canStart: boolean;
}>();
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Proyectos', href: '/projects' },
            { title: 'Análisis y resultados' },
        ],
    },
});
const refreshing = ref(false);
const networkError = ref('');
const form = useForm({});
const active = computed(
    () =>
        ['queued', 'running'].includes(props.analysis.status) &&
        (props.analysis.web_requested_at != null ||
            ['waiting', 'active'].includes(
                props.analysis.processing_status ?? '',
            )),
);
const { start, stop } = usePoll(
    10000,
    {
        only: ['analysis', 'results', 'resultError', 'canStart'],
        onError: () => {
            networkError.value = 'No se pudo actualizar el estado.';
        },
        onNetworkError: () => {
            networkError.value =
                'Sin conexión. Se muestra el último estado recibido; actualiza para recuperar el progreso.';
            return false;
        },
        onHttpException: () => {
            networkError.value =
                'No se pudo recuperar el estado. Comprueba tu sesión.';
            stop();
            return false;
        },
    },
    { autoStart: false },
);
watch(active, (value) => (value ? start() : stop()), { immediate: true });
function refresh(): void {
    if (refreshing.value || form.processing) return;
    refreshing.value = true;
    networkError.value = '';
    router.reload({
        only: ['analysis', 'results', 'resultError', 'canStart'],
        onNetworkError: () => {
            networkError.value =
                'No se pudo recuperar el estado. Comprueba tu conexión.';
            return false;
        },
        onHttpException: () => {
            networkError.value =
                'No se pudo recuperar el estado. Comprueba tu sesión.';
            return false;
        },
        onFinish: () => {
            refreshing.value = false;
        },
    });
}
const sections = [
    { key: 'extraction', title: 'Caracterización de artículos', code: 'P1' },
    { key: 'findings', title: 'Hallazgos comparativos', code: 'P2' },
    { key: 'gaps', title: 'Brechas de investigación', code: 'P2' },
    { key: 'selection', title: 'Selección de hallazgos', code: 'P3' },
    { key: 'utilization', title: 'Utilización de hallazgos', code: 'P5' },
    { key: 'traceability', title: 'Trazabilidad de afirmaciones', code: 'P6' },
    { key: 'references', title: 'Referencias documentales', code: '' },
];
const blocks = computed(
    () =>
        (
            props.results?.writing as {
                writing_blocks?: {
                    id: string;
                    title?: string;
                    content: string;
                }[];
            } | null
        )?.writing_blocks ?? [],
);
const referenceLabels = computed(() => {
    const labels: Record<string, string> = {};
    const items = (value: unknown): Record<string, unknown>[] =>
        Array.isArray(value) ? (value as Record<string, unknown>[]) : [];
    const object = (value: unknown): Record<string, unknown> =>
        value && typeof value === 'object' && !Array.isArray(value)
            ? (value as Record<string, unknown>)
            : {};
    for (const document of items(props.results?.extraction)) {
        labels[String(document.document_ref)] = String(document.label);
        for (const fact of items(object(document.extraction).facts))
            labels[String(fact.id)] =
                String(document.label) + ' · ' + String(fact.field_code);
    }
    items(object(props.results?.findings).findings).forEach((finding, i) => {
        labels[String(finding.id)] = 'Hallazgo ' + (i + 1);
    });
    blocks.value.forEach((block, i) => {
        labels[block.id] = 'Bloque ' + (i + 1);
    });
    return labels;
});
</script>
<template>
    <Head :title="'Análisis #' + analysis.id" />
    <div class="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="'Análisis #' + analysis.id"
                :description="project.title"
            />
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child
                    ><Link :href="'/projects/' + project.id"
                        >Volver al proyecto</Link
                    ></Button
                ><Button
                    variant="outline"
                    :disabled="refreshing || form.processing"
                    @click="refresh"
                    >{{
                        refreshing ? 'Actualizando…' : 'Actualizar estado'
                    }}</Button
                >
            </div>
        </header>
        <section
            class="space-y-4 rounded-xl border bg-card p-5"
            aria-labelledby="progress-heading"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="progress-heading" class="font-semibold">
                    Seguimiento de ejecución
                </h2>
                <span
                    class="rounded-md bg-muted px-3 py-1 text-sm font-medium"
                    >{{
                        analysisStatusLabels[analysis.status] ?? analysis.status
                    }}</span
                >
            </div>
            <p
                v-if="analysis.web_requested_at && !analysis.preparation_status"
                role="status"
                class="text-sm text-muted-foreground"
            >
                Solicitud registrada. Esperando al servicio de ejecución
                autorizado.
            </p>
            <dl class="grid gap-3 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-muted-foreground">
                        Preparación documental
                    </dt>
                    <dd>
                        {{
                            analysis.preparation_status
                                ? (analysisStatusLabels[
                                      analysis.preparation_status
                                  ] ?? analysis.preparation_status)
                                : 'Sin preparación solicitada'
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        Procesamiento científico
                    </dt>
                    <dd>
                        {{
                            analysis.processing_status
                                ? (analysisStatusLabels[
                                      analysis.processing_status
                                  ] ?? analysis.processing_status)
                                : 'Sin admisión de procesamiento'
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Unidades completadas</dt>
                    <dd>
                        {{ analysis.completed_units }} de
                        {{ analysis.total_units }} registradas
                    </dd>
                </div>
            </dl>
            <progress
                v-if="analysis.total_units"
                :value="analysis.completed_units"
                :max="analysis.total_units"
                class="scientific-progress h-2 w-full"
                aria-label="Unidades científicas completadas"
            />
            <p class="text-xs text-muted-foreground">
                {{
                    active
                        ? 'Consulta automática cada 10 segundos.'
                        : 'Usa «Actualizar estado» para recuperar la ejecución persistida.'
                }}
                El avance cuenta unidades confirmadas, sin estimación de tiempo.
            </p>
            <p v-if="analysis.error_code" class="text-sm text-destructive">
                Diagnóstico técnico: {{ analysis.error_code }}
            </p>
            <InputError :message="networkError" role="alert" />
            <details
                v-if="analysis.stages?.length"
                class="rounded-lg border p-3"
            >
                <summary class="cursor-pointer text-sm font-medium">
                    Ver etapas y documentos
                </summary>
                <ul class="mt-3 divide-y text-sm">
                    <li
                        v-for="stage in analysis.stages"
                        :key="stage.id"
                        class="flex flex-wrap justify-between gap-2 py-2"
                    >
                        <span
                            >{{ stage.stage }} ·
                            {{ stageLabels[stage.stage] ?? stage.stage
                            }}<span
                                v-if="stage.run_document_id"
                                class="text-muted-foreground"
                            >
                                · Documento de ejecución #{{
                                    stage.run_document_id
                                }}</span
                            ></span
                        ><span
                            >{{
                                analysisStatusLabels[stage.state] ??
                                stage.state
                            }}<span v-if="stage.error_code">
                                · {{ stage.error_code }}</span
                            ></span
                        >
                    </li>
                </ul>
            </details>
            <form
                v-if="canStart"
                @submit.prevent="
                    form.post(
                        '/projects/' +
                            project.id +
                            '/analyses/' +
                            analysis.id +
                            '/start',
                        { preserveScroll: true },
                    )
                "
            >
                <Button :disabled="form.processing || refreshing"
                    >Iniciar procesamiento simulado</Button
                ><InputError
                    v-for="(error, key) in form.errors"
                    :key="key"
                    :message="error"
                    role="alert"
                />
            </form>
        </section>
        <section class="space-y-4" aria-labelledby="results-heading">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="results-heading" class="text-lg font-semibold">
                    Resultados científicos
                </h2>
                <span class="text-sm text-muted-foreground">{{
                    results?.availability === 'technically_complete'
                        ? 'Paquete técnicamente completo'
                        : 'Resultados parciales'
                }}</span>
            </div>
            <p
                class="rounded-lg border bg-muted/40 p-4 text-sm leading-relaxed"
            >
                {{
                    results?.notice ??
                    'La conformidad técnica no acredita validez científica. La revisión científica permanece pendiente. Gemini real está deshabilitado.'
                }}
            </p>
            <InputError
                v-if="resultError"
                :message="resultError"
                role="alert"
            />
            <template v-if="results">
                <div class="flex flex-wrap gap-2">
                    <Button v-if="results.docx_available" as-child
                        ><a
                            :href="
                                '/projects/' +
                                project.id +
                                '/analyses/' +
                                analysis.id +
                                '/download/docx'
                            "
                            >Estado del arte · DOCX</a
                        ></Button
                    ><Button
                        v-for="format in ['html', 'json']"
                        :key="format"
                        variant="outline"
                        as-child
                        ><a
                            :href="
                                '/projects/' +
                                project.id +
                                '/analyses/' +
                                analysis.id +
                                '/download/' +
                                format
                            "
                            >{{
                                format === 'html'
                                    ? 'Reporte de resultados · HTML'
                                    : 'Datos y trazabilidad · JSON'
                            }}</a
                        ></Button
                    >
                </div>
                <p
                    v-if="!results.docx_available"
                    class="text-sm text-muted-foreground"
                >
                    DOCX disponible cuando exista redacción P4 técnicamente
                    válida. HTML y JSON pueden contener solo resultados
                    parciales o diagnósticos.
                </p>
                <section
                    class="space-y-4 rounded-xl border bg-card p-5"
                    aria-labelledby="writing-heading"
                >
                    <h3 id="writing-heading" class="font-semibold">
                        Estado del arte
                        <span
                            class="ml-2 text-xs font-normal text-muted-foreground"
                            >P4 · Síntesis por ejes</span
                        >
                    </h3>
                    <p
                        v-if="!blocks.length"
                        class="text-sm text-muted-foreground"
                    >
                        La redacción todavía no está disponible.
                    </p>
                    <ScientificValue :value="results.writing" kind="writing" />
                    <article
                        v-for="(block, i) in blocks"
                        :key="block.id ?? i"
                        class="space-y-2 border-t pt-4"
                    >
                        <h4 class="font-medium">
                            {{ block.title ?? 'Bloque ' + (i + 1) }}
                        </h4>
                        <p
                            class="text-sm leading-relaxed wrap-anywhere whitespace-pre-wrap"
                        >
                            {{ block.content }}
                        </p>
                    </article>
                </section>
                <details
                    v-for="section in sections"
                    :key="section.key"
                    class="rounded-xl border bg-card p-5"
                >
                    <summary class="cursor-pointer font-medium">
                        {{ section.title }}
                        <span
                            v-if="section.code"
                            class="ml-2 text-xs font-normal text-muted-foreground"
                            >{{ section.code }}</span
                        >
                    </summary>
                    <div class="mt-4">
                        <ScientificValue
                            :value="results[section.key]"
                            :kind="section.key"
                            :references="referenceLabels"
                        />
                    </div>
                </details>
            </template>
        </section>
    </div>
</template>

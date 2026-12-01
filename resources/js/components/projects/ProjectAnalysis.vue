<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import type { DocumentSummary } from '@/types/document';
import type { ProjectDetail } from '@/types/project';
import type { AnalysisSummary } from '@/types/analysis';
import { analysisStatusLabels } from '@/types/analysis';
const props = defineProps<{
    project: ProjectDetail;
    documents: DocumentSummary[];
    available: boolean;
    authorizedAnalysis?: { id: number; document_ids: number[] } | null;
    busy: boolean;
    analyses: {
        data: AnalysisSummary[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
const emit = defineEmits<{ busy: [value: boolean] }>();
const eligible = computed(() =>
    props.documents.filter(
        (d) =>
            d.status === 'stored' &&
            d.pdf_structure_status === 'valid_by_local_parser',
    ),
);
const selected = ref<number[]>([
    ...(props.authorizedAnalysis?.document_ids ?? []),
]);
watch(eligible, (documents) => {
    selected.value = selected.value.filter((id) =>
        documents.some((document) => document.id === id),
    );
});
// The key is created once per mounted form; retries after uncertain responses retain it.
function requestKey(): string {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    return Array.from(
        bytes,
        (byte, i) =>
            ([4, 6, 8, 10].includes(i) ? '-' : '') +
            byte.toString(16).padStart(2, '0'),
    ).join('');
}
const form = useForm({
    documents: [] as number[],
    idempotency_key: requestKey(),
});
const networkError = ref('');
function start(): void {
    if (
        props.busy ||
        form.processing ||
        !props.available ||
        selected.value.length < 5 ||
        !props.project.research_topic?.trim()
    )
        return;
    networkError.value = '';
    form.documents = [...selected.value];
    emit('busy', true);
    form.post('/projects/' + props.project.id + '/analyses', {
        preserveScroll: true,
        onNetworkError: () => {
            networkError.value =
                'No se pudo confirmar la solicitud. Actualiza el proyecto antes de reintentar; se conserva la clave de solicitud.';
            return false;
        },
        onHttpException: () => {
            networkError.value =
                'No se pudo confirmar el inicio. Comprueba tu sesión y actualiza el proyecto.';
            return false;
        },
        onFinish: () => emit('busy', false),
    });
}
onUnmounted(() => {
    form.cancel();
    emit('busy', false);
});
</script>
<template>
    <section
        class="space-y-4 rounded-xl border bg-card p-5"
        aria-labelledby="analysis-heading"
    >
        <div>
            <h2 id="analysis-heading" class="text-lg font-semibold">
                Análisis científico
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
                Extracción → hallazgos → selección → redacción → utilización →
                afirmaciones.
            </p>
        </div>
        <p
            v-if="!available"
            role="status"
            class="rounded-lg bg-muted p-3 text-sm"
        >
            Inicio deshabilitado: no hay un permiso vigente disponible para este
            corpus. Puedes consultar las ejecuciones persistidas y sus
            resultados disponibles.
        </p>
        <p v-if="authorizedAnalysis" class="text-sm text-muted-foreground">
            Permiso individual disponible para el análisis #{{
                authorizedAnalysis.id
            }}. La selección debe coincidir con el corpus autorizado.
        </p>
        <form
            v-if="project.status === 'draft'"
            class="space-y-3"
            @submit.prevent="start"
        >
            <p class="text-sm text-muted-foreground">
                Define el tema y selecciona al menos cinco PDF admitidos. Los
                metadatos bibliográficos son opcionales.
                {{ eligible.length }} PDF elegibles.
            </p>
            <details v-if="eligible.length" class="rounded-lg border p-3">
                <summary class="cursor-pointer text-sm font-medium">
                    Seleccionar corpus · {{ selected.length }} seleccionados
                </summary>
                <div class="mt-3 max-h-56 space-y-2 overflow-auto">
                    <label
                        v-for="document in eligible"
                        :key="document.id"
                        class="flex items-start gap-3 text-sm"
                        ><input
                            v-model="selected"
                            type="checkbox"
                            :value="document.id"
                            :disabled="busy || form.processing"
                            class="mt-1 accent-primary"
                        /><span class="wrap-anywhere">{{
                            document.original_name
                        }}</span></label
                    >
                </div>
            </details>
            <p
                v-if="!project.research_topic?.trim()"
                class="text-sm text-muted-foreground"
            >
                Completa el tema desde «Editar proyecto» antes de iniciar.
            </p>
            <InputError
                v-for="(error, key) in form.errors"
                :key="key"
                :message="error"
                role="alert"
            />
            <InputError :message="networkError" role="alert" />
            <Button
                type="submit"
                :disabled="
                    !available ||
                    busy ||
                    form.processing ||
                    selected.length < 5 ||
                    !project.research_topic?.trim()
                "
                >{{
                    form.processing ? 'Solicitando…' : 'Iniciar análisis'
                }}</Button
            >
        </form>
        <div class="border-t pt-4">
            <h3 class="mb-2 text-sm font-medium">Ejecuciones del proyecto</h3>
            <p
                v-if="!analyses.data.length"
                class="text-sm text-muted-foreground"
            >
                Todavía no hay ejecuciones registradas.
            </p>
            <ul class="divide-y">
                <li
                    v-for="run in analyses.data"
                    :key="run.id"
                    class="flex flex-wrap items-center justify-between gap-2 py-3 text-sm"
                >
                    <span
                        >Análisis #{{ run.id }}
                        <span class="ml-2 text-muted-foreground"
                            >{{
                                analysisStatusLabels[run.status] ?? run.status
                            }}
                            ·
                            {{
                                new Date(run.created_at).toLocaleString('es-PE')
                            }}</span
                        ></span
                    ><Link
                        :href="
                            '/projects/' + project.id + '/analyses/' + run.id
                        "
                        class="font-medium underline underline-offset-4"
                        >Ver progreso y resultados</Link
                    >
                </li>
            </ul>
            <nav
                v-if="analyses.prev_page_url || analyses.next_page_url"
                aria-label="Paginación de análisis"
                class="flex gap-4 text-sm"
            >
                <Link
                    v-if="analyses.prev_page_url"
                    :href="analyses.prev_page_url"
                    class="underline"
                    >Anteriores</Link
                ><Link
                    v-if="analyses.next_page_url"
                    :href="analyses.next_page_url"
                    class="underline"
                    >Siguientes</Link
                >
            </nav>
        </div>
    </section>
</template>

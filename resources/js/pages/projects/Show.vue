<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import ProjectController from '@/actions/App/Http/Controllers/ProjectController';
import Heading from '@/components/Heading.vue';
import ProjectAnalysis from '@/components/projects/ProjectAnalysis.vue';
import type { AnalysisSummary } from '@/types/analysis';
import DocumentUploadForm from '@/components/projects/DocumentUploadForm.vue';
import DocumentActions from '@/components/projects/DocumentActions.vue';
import DocumentBibliographyForm from '@/components/projects/DocumentBibliographyForm.vue';
import { documentStatusLabels, textDiagnosticLabels } from '@/types/document';
import type { DocumentSummary } from '@/types/document';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { edit, index } from '@/routes/projects';
import { projectStatusLabels } from '@/types/project';
import type { ProjectDetail } from '@/types/project';

const props = defineProps<{
    project: ProjectDetail;
    analysisAvailable?: boolean;
    authorizedAnalysis?: { id: number; document_ids: number[] } | null;
    analyses?: {
        data: AnalysisSummary[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    canUpdate: boolean;
    canDelete: boolean;
    canUpload: boolean;
    documents: DocumentSummary[];
    documentLimits: {
        max_file_bytes: number;
        max_files: number;
        max_project_bytes: number;
    };
}>();
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Proyectos', href: index() },
            { title: 'Detalle del proyecto' },
        ],
    },
});
type ProjectTab = 'summary' | 'documents' | 'analysis';
const activeTab = ref<ProjectTab>('summary');
const tabs: { key: ProjectTab; title: string }[] = [
    { key: 'summary', title: 'Resumen' },
    { key: 'documents', title: 'Documentos' },
    { key: 'analysis', title: 'Análisis' },
];
watch(
    () => props.project.id,
    () => {
        activeTab.value = 'summary';
    },
);
function navigateTabs(event: KeyboardEvent, current: ProjectTab): void {
    const position = tabs.findIndex((tab) => tab.key === current);
    const next =
        event.key === 'Home'
            ? 0
            : event.key === 'End'
              ? tabs.length - 1
              : event.key === 'ArrowRight'
                ? (position + 1) % tabs.length
                : event.key === 'ArrowLeft'
                  ? (position + tabs.length - 1) % tabs.length
                  : null;
    if (next === null) return;
    event.preventDefault();
    activeTab.value = tabs[next].key;
    (event.currentTarget as HTMLElement).parentElement
        ?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
        [next]?.focus();
}
function openPanel(tab: ProjectTab): void {
    activeTab.value = tab;
    void nextTick().then(() =>
        document.getElementById('project-tab-' + tab)?.focus(),
    );
}
const deleteOpen = ref(false);
const uploadBusy = ref(false);
const analysisBusy = ref(false);
const projectDelete = useForm({ confirmed: true });
const deletingProject = computed(() => projectDelete.processing);
const projectDeleteNetworkError = ref('');
const projectDeleteError = computed(
    () =>
        (projectDelete.errors as Record<string, string | undefined>).project ||
        projectDelete.errors.confirmed ||
        projectDeleteNetworkError.value,
);
const documentBusy = ref<Record<number, boolean>>({});
const bibliographyBusy = ref<Record<number, boolean>>({});
const actionsBusy = computed(
    () =>
        analysisBusy.value ||
        [
            ...Object.values(documentBusy.value),
            ...Object.values(bibliographyBusy.value),
        ].some(Boolean),
);
const refreshing = ref(false);
const listError = ref('');
function removeProject(): void {
    if (
        uploadBusy.value ||
        refreshing.value ||
        actionsBusy.value ||
        projectDelete.processing
    )
        return;
    projectDeleteNetworkError.value = '';
    projectDelete.clearErrors();
    projectDelete.delete(ProjectController.destroy.url(props.project.id), {
        preserveScroll: true,
        onSuccess: () => {
            deleteOpen.value = false;
        },
        onNetworkError: () => {
            projectDeleteNetworkError.value =
                'No se pudo confirmar la eliminación del proyecto. Actualiza el listado antes de continuar.';
            return false;
        },
        onHttpException: () => {
            projectDeleteNetworkError.value =
                'No se pudo confirmar el resultado. Comprueba tu sesión y actualiza el proyecto.';
            return false;
        },
    });
}
function refreshDocuments(): void {
    if (
        uploadBusy.value ||
        refreshing.value ||
        actionsBusy.value ||
        deletingProject.value
    )
        return;
    refreshing.value = true;
    listError.value = '';
    router.reload({
        only: ['project', 'documents', 'canUpload'],
        onNetworkError: () => {
            listError.value =
                'No se pudo actualizar la lista. Comprueba tu conexión y vuelve a intentarlo.';
            return false;
        },
        onHttpException: () => {
            listError.value =
                'No se pudo actualizar la lista. Comprueba tu sesión y el acceso al proyecto.';
            return false;
        },
        onFinish: () => {
            refreshing.value = false;
        },
    });
}
</script>

<template>
    <Head :title="project.title" />
    <div class="mx-auto flex w-full max-w-6xl flex-col gap-4 p-4 md:p-6">
        <header class="space-y-3">
            <Heading :title="project.title" />
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="mr-auto rounded-md bg-muted px-2 py-1 text-xs font-medium"
                    >{{ projectStatusLabels[project.status] }}</span
                >
                <Button v-if="canUpdate" as-child
                    ><Link :href="edit(project.id)"
                        >Editar proyecto</Link
                    ></Button
                >
                <Button variant="outline" as-child
                    ><Link :href="index()">Volver a proyectos</Link></Button
                >
                <Dialog v-if="canDelete" v-model:open="deleteOpen">
                    <DialogTrigger as-child
                        ><Button
                            variant="ghost"
                            class="text-muted-foreground hover:text-destructive"
                            :disabled="
                                uploadBusy ||
                                refreshing ||
                                actionsBusy ||
                                deletingProject
                            "
                            >{{
                                project.status === 'draft'
                                    ? 'Eliminar proyecto'
                                    : 'Continuar eliminación'
                            }}</Button
                        ></DialogTrigger
                    >
                    <DialogContent>
                        <form @submit.prevent="removeProject">
                            <DialogHeader>
                                <DialogTitle
                                    >¿Eliminar este proyecto?</DialogTitle
                                >
                                <DialogDescription>
                                    Se eliminará «{{ project.title }}» de forma
                                    permanente junto con sus PDF asociados. La
                                    eliminación es irreversible y puede requerir
                                    continuar por lotes.
                                </DialogDescription>
                            </DialogHeader>
                            <InputError
                                class="my-4"
                                :message="projectDeleteError"
                            />
                            <DialogFooter class="mt-4 gap-2">
                                <DialogClose as-child
                                    ><Button
                                        type="button"
                                        variant="secondary"
                                        :disabled="projectDelete.processing"
                                        @click="
                                            projectDelete.clearErrors();
                                            projectDeleteNetworkError = '';
                                        "
                                        >Cancelar</Button
                                    ></DialogClose
                                >
                                <Button
                                    type="submit"
                                    variant="destructive"
                                    :disabled="
                                        projectDelete.processing ||
                                        uploadBusy ||
                                        refreshing ||
                                        actionsBusy
                                    "
                                    >Confirmar eliminación</Button
                                >
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>
        </header>
        <div
            role="tablist"
            aria-label="Secciones del proyecto"
            class="flex gap-1 border-b"
        >
            <button
                v-for="tab in tabs"
                :id="'project-tab-' + tab.key"
                :key="tab.key"
                type="button"
                role="tab"
                :aria-selected="activeTab === tab.key"
                :aria-controls="'project-panel-' + tab.key"
                :tabindex="activeTab === tab.key ? 0 : -1"
                :class="[
                    'min-w-0 flex-1 border-b-2 px-3 py-3 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-ring sm:flex-none',
                    activeTab === tab.key
                        ? 'border-primary text-primary'
                        : 'border-transparent text-muted-foreground hover:text-foreground',
                ]"
                @click="activeTab = tab.key"
                @keydown="navigateTabs($event, tab.key)"
            >
                {{ tab.title }}
            </button>
        </div>
        <!-- Keep every panel mounted: hiding must never cancel a request or discard local input. -->
        <section
            id="project-panel-summary"
            v-show="activeTab === 'summary'"
            role="tabpanel"
            aria-labelledby="project-tab-summary"
            tabindex="0"
            class="space-y-4 focus-visible:outline-2 focus-visible:outline-ring"
        >
            <section
                class="space-y-3 rounded-xl border bg-card p-5"
                aria-labelledby="topic-heading"
            >
                <h2 id="topic-heading" class="text-lg font-semibold">
                    Tema de investigación
                </h2>
                <p
                    class="max-h-48 overflow-auto text-sm leading-relaxed wrap-anywhere whitespace-pre-wrap"
                >
                    {{ project.research_topic || 'Sin tema definido' }}
                </p>
            </section>
            <h2 class="text-sm font-semibold">Información general</h2>
            <dl
                class="grid gap-3 rounded-xl border bg-card p-4 text-sm sm:grid-cols-3"
            >
                <div>
                    <dt class="text-sm text-muted-foreground">
                        Documentos asociados
                    </dt>
                    <dd>{{ project.documents_count }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-muted-foreground">Creado</dt>
                    <dd>
                        {{
                            new Date(project.created_at).toLocaleDateString(
                                'es-PE',
                            )
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-sm text-muted-foreground">Actualizado</dt>
                    <dd>
                        {{
                            new Date(project.updated_at).toLocaleDateString(
                                'es-PE',
                            )
                        }}
                    </dd>
                </div>
            </dl>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" @click="openPanel('documents')"
                    >Documentos · {{ project.documents_count }}</Button
                ><Button variant="outline" @click="openPanel('analysis')"
                    >Revisar análisis</Button
                >
            </div>
        </section>
        <section
            id="project-panel-documents"
            v-show="activeTab === 'documents'"
            role="tabpanel"
            aria-labelledby="project-tab-documents"
            tabindex="0"
            class="focus-visible:outline-2 focus-visible:outline-ring"
        >
            <div
                :class="
                    canUpload
                        ? 'grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]'
                        : 'space-y-5'
                "
            >
                <DocumentUploadForm
                    v-if="canUpload"
                    :key="project.id"
                    :project-id="project.id"
                    :limits="documentLimits"
                    :list-refreshing="
                        refreshing || actionsBusy || deletingProject
                    "
                    @busy="uploadBusy = $event"
                />
                <p
                    v-if="project.status !== 'draft'"
                    class="rounded-lg border p-4 text-sm"
                    role="status"
                >
                    {{
                        project.status === 'deletion_failed'
                            ? 'Eliminación incompleta o fallida.'
                            : 'Eliminación pendiente.'
                    }}
                    Quedan {{ project.documents_count }} registros documentales.
                    Continúa la eliminación del proyecto para completarla.
                </p>
                <section aria-labelledby="documents-heading" class="space-y-3">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <h2
                            id="documents-heading"
                            class="text-lg font-semibold"
                        >
                            Documentos
                        </h2>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="
                                uploadBusy ||
                                refreshing ||
                                actionsBusy ||
                                deletingProject
                            "
                            @click="refreshDocuments"
                        >
                            {{
                                refreshing
                                    ? 'Actualizando…'
                                    : 'Actualizar lista'
                            }}
                        </Button>
                    </div>
                    <InputError
                        v-if="listError"
                        role="alert"
                        :message="listError"
                    />
                    <p
                        v-if="documents.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Todavía no hay documentos asociados.
                    </p>
                    <ul v-else class="divide-y rounded-xl border bg-card">
                        <li
                            v-for="document in documents"
                            :key="document.id"
                            class="space-y-3 p-4 sm:p-5"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-3"
                            >
                                <div class="min-w-0 flex-1">
                                    <p class="font-semibold wrap-anywhere">
                                        {{ document.original_name }}
                                    </p>
                                    <p class="text-sm text-muted-foreground">
                                        {{
                                            (document.size / 1048576).toFixed(2)
                                        }}
                                        MiB ·
                                        {{
                                            documentStatusLabels[
                                                document.status
                                            ]
                                        }}
                                    </p>
                                </div>
                                <DocumentActions
                                    :project-id="project.id"
                                    :document="document"
                                    :busy="
                                        uploadBusy ||
                                        refreshing ||
                                        deletingProject ||
                                        !!bibliographyBusy[document.id]
                                    "
                                    @busy="documentBusy[document.id] = $event"
                                />
                            </div>
                            <p
                                v-if="document.status === 'stored'"
                                class="text-sm"
                            >
                                {{
                                    textDiagnosticLabels[
                                        document.text_diagnostic
                                    ]
                                }}. Procesabilidad con Gemini no comprobada.
                            </p>
                            <p v-if="document.retry_available" class="text-sm">
                                Puedes volver a seleccionar el mismo PDF para
                                reintentar la carga.
                            </p>
                            <DocumentBibliographyForm
                                v-if="document.can_edit_bibliography"
                                :key="document.id"
                                :project-id="project.id"
                                :document-id="document.id"
                                :metadata="document.bibliographic_metadata"
                                :busy="
                                    uploadBusy ||
                                    refreshing ||
                                    deletingProject ||
                                    !!documentBusy[document.id]
                                "
                                @busy="bibliographyBusy[document.id] = $event"
                            />
                        </li>
                    </ul>
                </section>
            </div>
        </section>
        <section
            id="project-panel-analysis"
            v-show="activeTab === 'analysis'"
            role="tabpanel"
            aria-labelledby="project-tab-analysis"
            tabindex="0"
            class="focus-visible:outline-2 focus-visible:outline-ring"
        >
            <ProjectAnalysis
                :authorized-analysis="authorizedAnalysis"
                v-if="analyses"
                :key="project.id"
                :project="project"
                :documents="documents"
                :available="analysisAvailable === true"
                :analyses="analyses"
                :busy="
                    uploadBusy || refreshing || actionsBusy || deletingProject
                "
                @busy="analysisBusy = $event"
            />
        </section>
    </div>
</template>

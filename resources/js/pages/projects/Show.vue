<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ProjectController from '@/actions/App/Http/Controllers/ProjectController';
import Heading from '@/components/Heading.vue';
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
const deleteOpen = ref(false);
const uploadBusy = ref(false);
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
const actionsBusy = computed(() =>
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
    <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4 md:p-6">
        <Heading :title="project.title" />
        <dl class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
            <div>
                <dt class="text-sm text-muted-foreground">Estado</dt>
                <dd>{{ projectStatusLabels[project.status] }}</dd>
            </div>
            <div>
                <dt class="text-sm text-muted-foreground">
                    Documentos asociados
                </dt>
                <dd>{{ project.documents_count }}</dd>
            </div>
            <div>
                <dt class="text-sm text-muted-foreground">Creado</dt>
                <dd>
                    {{ new Date(project.created_at).toLocaleString('es-PE') }}
                </dd>
            </div>
            <div>
                <dt class="text-sm text-muted-foreground">Actualizado</dt>
                <dd>
                    {{ new Date(project.updated_at).toLocaleString('es-PE') }}
                </dd>
            </div>
        </dl>
        <section class="space-y-3" aria-labelledby="topic-heading">
            <h2 id="topic-heading" class="text-lg font-semibold">
                Tema de investigación
            </h2>
            <p class="rounded-lg border p-4 wrap-anywhere whitespace-pre-wrap">
                {{ project.research_topic || 'Sin tema definido' }}
            </p>
        </section>
        <DocumentUploadForm
            v-if="canUpload"
            :key="project.id"
            :project-id="project.id"
            :limits="documentLimits"
            :list-refreshing="refreshing || actionsBusy || deletingProject"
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
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="documents-heading" class="text-lg font-semibold">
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
                    {{ refreshing ? 'Actualizando…' : 'Actualizar lista' }}
                </Button>
            </div>
            <InputError v-if="listError" role="alert" :message="listError" />
            <p
                v-if="documents.length === 0"
                class="text-sm text-muted-foreground"
            >
                Todavía no hay documentos asociados.
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="document in documents"
                    :key="document.id"
                    class="space-y-1 p-4"
                >
                    <p class="font-medium wrap-anywhere">
                        {{ document.original_name }}
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ (document.size / 1048576).toFixed(2) }} MiB ·
                        {{ documentStatusLabels[document.status] }}
                    </p>
                    <p v-if="document.status === 'stored'" class="text-sm">
                        {{ textDiagnosticLabels[document.text_diagnostic] }}.
                        Procesabilidad con Gemini no comprobada.
                    </p>
                    <p v-if="document.retry_available" class="text-sm">
                        Puedes volver a seleccionar el mismo PDF para reintentar
                        la carga.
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
                </li>
            </ul>
        </section>
        <div class="flex flex-wrap gap-3">
            <Button v-if="canUpdate" as-child
                ><Link :href="edit(project.id)">Editar proyecto</Link></Button
            >
            <Button variant="outline" as-child
                ><Link :href="index()">Volver a proyectos</Link></Button
            >
            <Dialog v-if="canDelete" v-model:open="deleteOpen">
                <DialogTrigger as-child
                    ><Button
                        variant="destructive"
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
                            <DialogTitle>¿Eliminar este proyecto?</DialogTitle>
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
    </div>
</template>

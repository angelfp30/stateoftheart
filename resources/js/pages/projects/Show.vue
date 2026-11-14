<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import ProjectController from '@/actions/App/Http/Controllers/ProjectController';
import Heading from '@/components/Heading.vue';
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

defineProps<{
    project: ProjectDetail;
    canUpdate: boolean;
    canDelete: boolean;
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
        <div class="flex flex-wrap gap-3">
            <Button v-if="canUpdate" as-child
                ><Link :href="edit(project.id)">Editar proyecto</Link></Button
            >
            <Button variant="outline" as-child
                ><Link :href="index()">Volver a proyectos</Link></Button
            >
            <Dialog v-if="canDelete" v-model:open="deleteOpen">
                <DialogTrigger as-child
                    ><Button variant="destructive"
                        >Eliminar proyecto</Button
                    ></DialogTrigger
                >
                <DialogContent>
                    <Form
                        v-bind="ProjectController.destroy.form(project.id)"
                        v-slot="{ errors, processing, clearErrors }"
                        @success="deleteOpen = false"
                    >
                        <DialogHeader>
                            <DialogTitle>¿Eliminar este proyecto?</DialogTitle>
                            <DialogDescription>
                                Se eliminará «{{ project.title }}» de forma
                                permanente. Esta acción solo está disponible
                                para proyectos sin documentos asociados.
                            </DialogDescription>
                        </DialogHeader>
                        <p
                            v-if="project.documents_count > 0"
                            class="my-4 text-sm"
                        >
                            Este proyecto tiene documentos asociados y no puede
                            eliminarse todavía. La eliminación segura de esos
                            documentos aún no está disponible.
                        </p>
                        <InputError class="my-4" :message="errors.project" />
                        <DialogFooter class="mt-4 gap-2">
                            <DialogClose as-child
                                ><Button
                                    type="button"
                                    variant="secondary"
                                    :disabled="processing"
                                    @click="clearErrors()"
                                    >Cancelar</Button
                                ></DialogClose
                            >
                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="
                                    processing || project.documents_count > 0
                                "
                                >Confirmar eliminación</Button
                            >
                        </DialogFooter>
                    </Form>
                </DialogContent>
            </Dialog>
        </div>
    </div>
</template>

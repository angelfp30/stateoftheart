<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import ProjectFormFields from '@/components/projects/ProjectFormFields.vue';
import { Button } from '@/components/ui/button';
import { index, show, update } from '@/routes/projects';

const props = defineProps<{
    project: { id: number; title: string; research_topic: string | null };
}>();
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Proyectos', href: index() },
            { title: 'Editar proyecto' },
        ],
    },
});
const form = useForm({
    title: props.project.title,
    research_topic: props.project.research_topic ?? '',
});
</script>

<template>
    <Head title="Editar proyecto" />
    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-4 md:p-6">
        <Heading
            title="Editar proyecto"
            description="Actualiza el título y el tema de investigación de tu borrador."
        />
        <form
            class="space-y-6"
            @submit.prevent="form.patch(update(project.id).url)"
        >
            <ProjectFormFields
                v-model:title="form.title"
                v-model:research-topic="form.research_topic"
                :errors="form.errors"
                :disabled="form.processing"
            />
            <div class="flex flex-wrap gap-3">
                <Button type="submit" :disabled="form.processing"
                    >Guardar cambios</Button
                >
                <Button variant="outline" as-child
                    ><Link :href="show(project.id)">Cancelar</Link></Button
                >
            </div>
        </form>
    </div>
</template>

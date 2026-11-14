<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import ProjectFormFields from '@/components/projects/ProjectFormFields.vue';
import { Button } from '@/components/ui/button';
import { index, store } from '@/routes/projects';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Proyectos', href: index() },
            { title: 'Crear proyecto' },
        ],
    },
});
const form = useForm({ title: '', research_topic: '' });
</script>

<template>
    <Head title="Crear proyecto" />
    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-4 md:p-6">
        <Heading
            title="Crear proyecto"
            description="Guarda tu proyecto como borrador, aunque todavía no tenga tema ni documentos."
        />
        <form class="space-y-6" @submit.prevent="form.post(store().url)">
            <ProjectFormFields
                v-model:title="form.title"
                v-model:research-topic="form.research_topic"
                :errors="form.errors"
                :disabled="form.processing"
            />
            <div class="flex flex-wrap gap-3">
                <Button type="submit" :disabled="form.processing"
                    >Crear proyecto</Button
                >
                <Button variant="outline" as-child
                    ><Link :href="index()">Cancelar</Link></Button
                >
            </div>
        </form>
    </div>
</template>

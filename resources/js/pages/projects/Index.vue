<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/projects';
import { projectStatusLabels } from '@/types/project';
import type { ProjectSummary } from '@/types/project';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Proyectos', href: index() }] },
});
defineProps<{
    canCreate: boolean;
    projects: {
        data: ProjectSummary[];
        current_page: number;
        last_page: number;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
</script>

<template>
    <Head title="Proyectos" />
    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Mis proyectos"
                description="Organiza tus temas de investigación."
            />
            <Button v-if="canCreate" as-child
                ><Link :href="create()">Crear proyecto</Link></Button
            >
        </div>
        <div
            v-if="projects.total === 0"
            class="rounded-lg border p-8 text-center"
        >
            <h2 class="font-semibold">Todavía no tienes proyectos</h2>
            <p class="mt-2 text-sm text-muted-foreground">
                Crea tu primer borrador. Puedes completar el tema más adelante.
            </p>
        </div>
        <ul v-else class="divide-y rounded-xl border bg-card">
            <li
                v-for="project in projects.data"
                :key="project.id"
                class="flex flex-wrap items-center justify-between gap-4 p-5 transition-colors hover:bg-muted/30"
            >
                <div class="min-w-0 flex-1">
                    <Link
                        :href="show(project.id)"
                        class="text-base font-semibold break-words underline-offset-4 hover:underline"
                        >{{ project.title }}</Link
                    >
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ projectStatusLabels[project.status] }} ·
                        {{ project.documents_count }} documentos · Actualizado:
                        {{
                            new Date(project.updated_at).toLocaleDateString(
                                'es-PE',
                            )
                        }}
                    </p>
                </div>
                <Button variant="outline" as-child
                    ><Link :href="show(project.id)">Ver proyecto</Link></Button
                >
            </li>
        </ul>
        <nav
            v-if="projects.last_page > 1"
            aria-label="Paginación de proyectos"
            class="flex flex-wrap items-center justify-between gap-3"
        >
            <Button v-if="projects.prev_page_url" variant="outline" as-child
                ><Link :href="projects.prev_page_url">Anterior</Link></Button
            >
            <span class="text-sm text-muted-foreground"
                >Página {{ projects.current_page }} de
                {{ projects.last_page }} · {{ projects.total }} proyectos</span
            >
            <Button v-if="projects.next_page_url" variant="outline" as-child
                ><Link :href="projects.next_page_url">Siguiente</Link></Button
            >
        </nav>
        <p
            v-if="projects.total > 0 && projects.data.length === 0"
            class="text-sm text-muted-foreground"
        >
            Esta página no contiene proyectos.
            <Link :href="index()" class="underline"
                >Volver a la primera página</Link
            >
        </p>
    </div>
</template>

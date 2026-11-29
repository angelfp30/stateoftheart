<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/projects';
import { analysisStatusLabels } from '@/types/analysis';
import type { AnalysisSummary } from '@/types/analysis';
import type { ProjectSummary } from '@/types/project';
import { projectStatusLabels } from '@/types/project';
defineProps<{
    summary: { projects: number; documents: number; analyses: number };
    recentProjects: ProjectSummary[];
    recentAnalyses: (AnalysisSummary & { project_title: string })[];
}>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Inicio', href: '/dashboard' }] },
});
</script>
<template>
    <Head title="Inicio" />
    <div class="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Tu espacio de investigación"
                description="Organiza el corpus, sigue los análisis y consulta sus resultados."
            /><Button as-child
                ><Link :href="create()">Crear proyecto</Link></Button
            >
        </div>
        <dl
            class="grid grid-cols-1 gap-3 min-[360px]:grid-cols-2 sm:grid-cols-3"
        >
            <div
                v-for="item in [
                    { label: 'Proyectos', value: summary.projects },
                    { label: 'Documentos PDF', value: summary.documents },
                    { label: 'Análisis registrados', value: summary.analyses },
                ]"
                :key="item.label"
                class="rounded-xl border bg-card p-5"
            >
                <dt class="text-sm text-muted-foreground">{{ item.label }}</dt>
                <dd class="mt-2 text-3xl font-semibold tabular-nums">
                    {{ item.value }}
                </dd>
            </div>
        </dl>
        <div class="grid gap-6 lg:grid-cols-2">
            <section
                class="rounded-xl border bg-card"
                aria-labelledby="recent-projects"
            >
                <div class="flex items-center justify-between border-b p-4">
                    <h2 id="recent-projects" class="font-semibold">
                        Proyectos recientes
                    </h2>
                    <Link
                        :href="index()"
                        class="text-sm underline underline-offset-4"
                        >Ver todos</Link
                    >
                </div>
                <ul class="divide-y">
                    <li
                        v-for="project in recentProjects"
                        :key="project.id"
                        class="p-4"
                    >
                        <Link
                            :href="show(project.id)"
                            class="font-medium wrap-anywhere hover:underline"
                            >{{ project.title }}</Link
                        >
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ projectStatusLabels[project.status] }} ·
                            {{ project.documents_count }} documentos ·
                            {{
                                new Date(project.updated_at).toLocaleDateString(
                                    'es-PE',
                                )
                            }}
                        </p>
                    </li>
                </ul>
                <p
                    v-if="!recentProjects.length"
                    class="p-5 text-sm text-muted-foreground"
                >
                    Crea un proyecto y añade tus PDF para comenzar. Puedes
                    guardar borradores sin documentos.
                </p>
            </section>
            <section
                class="rounded-xl border bg-card"
                aria-labelledby="recent-analyses"
            >
                <h2 id="recent-analyses" class="border-b p-4 font-semibold">
                    Análisis recientes
                </h2>
                <ul class="divide-y">
                    <li v-for="run in recentAnalyses" :key="run.id" class="p-4">
                        <Link
                            :href="
                                '/projects/' +
                                run.project_id +
                                '/analyses/' +
                                run.id
                            "
                            class="font-medium wrap-anywhere hover:underline"
                            >{{ run.project_title }} · Análisis #{{
                                run.id
                            }}</Link
                        >
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ analysisStatusLabels[run.status] ?? run.status }}
                            ·
                            {{
                                new Date(run.created_at).toLocaleDateString(
                                    'es-PE',
                                )
                            }}
                        </p>
                    </li>
                </ul>
                <p
                    v-if="!recentAnalyses.length"
                    class="p-5 text-sm text-muted-foreground"
                >
                    Todavía no hay análisis registrados. El inicio requiere un
                    tema y al menos cinco PDF admitidos; Gemini real permanece
                    deshabilitado.
                </p>
            </section>
        </div>
        <p class="text-sm text-muted-foreground">
            Flujo de trabajo: proyecto y corpus → análisis → síntesis y reportes
            → revisión científica.
        </p>
    </div>
</template>

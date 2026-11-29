<script setup lang="ts">
import { computed } from 'vue';
const props = defineProps<{
    value: unknown;
    kind?: string;
    references?: Record<string, string>;
}>();
type Item = Record<string, unknown>;
function record(value: unknown): Item {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
        ? (value as Item)
        : {};
}
function list(value: unknown): Item[] {
    return Array.isArray(value) ? value.map(record) : [];
}
function text(value: unknown): string {
    return value === null || value === undefined
        ? 'Sin datos'
        : typeof value === 'boolean'
          ? value
              ? 'Sí'
              : 'No'
          : String(value);
}
const statusLabels: Record<string, string> = {
    needs_semantic_review: 'Revisión científica pendiente',
    planned: 'Selección planificada',
    draft_needs_semantic_review: 'Borrador; revisión científica pendiente',
    usage_proposed_needs_semantic_review:
        'Utilización propuesta; revisión científica pendiente',
    claims_need_review: 'Afirmaciones pendientes de revisión',
    supported: 'Con respaldo documental',
    unsupported: 'Sin respaldo confirmado',
    not_performed: 'No realizada',
    required: 'Pendiente de revisión',
    completed: 'Completado',
    partial: 'Parcial',
    failed: 'Fallido',
    uncertain: 'Incierto',
    present: 'Declarado',
    absent: 'No declarado',
    used: 'Utilizado',
    not_used: 'No utilizado',
    partially_used: 'Uso parcial',
    sufficient: 'Respaldo propuesto suficiente',
    insufficient: 'Respaldo propuesto insuficiente',
    similarity: 'Similitud',
    difference: 'Diferencia',
    research_gap: 'Brecha de investigación',
    contradiction: 'Contradicción',
    comparable: 'Comparable',
    not_comparable: 'No comparable',
};
function status(value: unknown): string {
    const label = text(value);
    return statusLabels[label] ?? label;
}
function reference(value: unknown): string {
    const key = text(value);
    return (
        props.references?.[key] ??
        (/^document:\d+$/.test(key) ? 'Documento ' + key.split(':')[1] : key)
    );
}
const fields: Record<string, string> = {
    C01: 'País y contexto',
    C02: 'Objetivo',
    C03: 'Metodología',
    C04: 'Población',
    C05: 'Muestra',
    C06: 'Resultados declarados',
    C07: 'Limitaciones',
    C08: 'Trabajos futuros declarados',
    C09: 'Brechas declaradas por el artículo',
};
const root = computed(() => record(props.value));
const rows = computed(() => {
    if (['extraction', 'gaps', 'references'].includes(props.kind ?? ''))
        return list(props.value);
    return list(
        root.value[
            props.kind === 'findings'
                ? 'findings'
                : props.kind === 'selection'
                  ? 'planned_axes'
                  : props.kind === 'utilization'
                    ? 'usage_matches'
                    : 'claims'
        ],
    );
});
const decisions = computed(() =>
    list(record(root.value.selection_snapshot).finding_decisions),
);
const labels: Record<string, string> = {
    status: 'Estado',
    error: 'Diagnóstico',
    code: 'Código técnico',
    field: 'Campo',
    reference: 'Referencia',
    block_ref: 'Bloque de redacción',
    warnings: 'Advertencias',
    semantic_checks_pending: 'Revisiones científicas pendientes',
    claim_positions: 'Afirmaciones',
    uncovered_segments: 'Fragmentos sin cubrir',
    review_required: 'Revisión requerida',
    semantic_coverage: 'Cobertura semántica',
    coverage: 'Cobertura',
    source_usage: 'Uso de fuentes',
    content: 'Contenido',
    text: 'Texto',
    title: 'Título',
};
const entries = computed(() =>
    Object.entries(root.value).filter(
        ([key]) =>
            ![
                'id',
                'run_id',
                'input_fingerprint',
                'content_sha256',
                'blocks_sha256',
            ].includes(key),
    ),
);
function refs(value: unknown): string {
    return Array.isArray(value)
        ? value.map(reference).join(' · ')
        : reference(value);
}
</script>
<template>
    <p
        v-if="value === null || value === undefined"
        class="text-sm text-muted-foreground"
    >
        Todavía no disponible.
    </p>
    <div v-else-if="kind" class="space-y-3">
        <div
            v-if="root.status || root.error || root.observation_only"
            class="flex flex-wrap gap-3 text-xs text-muted-foreground"
        >
            <span v-if="root.status">Estado: {{ status(root.status) }}</span
            ><span v-if="root.error">Diagnóstico: {{ text(root.error) }}</span
            ><span v-if="root.observation_only"
                >Solo diagnóstico; sin confirmación de resultado.</span
            >
        </div>
        <p
            v-if="root.technical_valid !== undefined"
            class="text-xs text-muted-foreground"
        >
            Conformidad técnica: {{ text(root.technical_valid) }}. Revisión
            científica pendiente.
        </p>
        <aside
            v-if="Array.isArray(root.warnings) && root.warnings.length"
            class="space-y-2 rounded-lg border p-3"
        >
            <h4 class="text-sm font-medium">Advertencias</h4>
            <ScientificValue :value="root.warnings" />
        </aside>
        <details
            v-if="
                Array.isArray(root.semantic_checks_pending) &&
                root.semantic_checks_pending.length
            "
            class="text-sm"
        >
            <summary class="cursor-pointer font-medium">
                Revisiones pendientes
            </summary>
            <ScientificValue
                class="mt-2"
                :value="root.semantic_checks_pending"
            />
        </details>
        <p
            v-if="!rows.length && kind !== 'writing'"
            class="text-sm text-muted-foreground"
        >
            Sin elementos registrados en esta sección.
        </p>
        <template v-if="kind === 'extraction'">
            <article
                v-for="row in rows"
                :key="text(row.document_ref)"
                class="rounded-lg border"
            >
                <header
                    class="flex flex-wrap items-center justify-between gap-2 border-b bg-muted/30 p-3"
                >
                    <h4 class="text-sm font-medium wrap-anywhere">
                        {{ text(row.label) }} · {{ text(row.original_name) }}
                    </h4>
                    <span class="text-xs text-muted-foreground">{{
                        row.extraction
                            ? status(record(row.extraction).status)
                            : 'Caracterización pendiente'
                    }}</span>
                </header>
                <p
                    v-if="record(row.extraction).error"
                    class="px-3 pt-3 text-sm text-muted-foreground"
                >
                    Diagnóstico: {{ text(record(row.extraction).error) }}
                </p>
                <details v-if="row.extraction" class="p-3 text-sm">
                    <summary class="cursor-pointer font-medium">
                        Ver caracterización y respaldo
                    </summary>
                    <div class="mt-3 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <caption class="sr-only">
                                Caracterización de
                                {{
                                    text(row.label)
                                }}
                            </caption>
                            <thead
                                class="border-b text-xs text-muted-foreground"
                            >
                                <tr>
                                    <th scope="col" class="p-2">Campo</th>
                                    <th scope="col" class="p-2">
                                        Contenido declarado
                                    </th>
                                    <th scope="col" class="p-2">
                                        Respaldo técnico
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr
                                    v-for="(fact, i) in list(
                                        record(row.extraction).facts,
                                    )"
                                    :key="i"
                                >
                                    <th
                                        scope="row"
                                        class="p-2 align-top font-medium"
                                    >
                                        {{
                                            fields[text(fact.field_code)] ??
                                            text(fact.field_code)
                                        }}
                                    </th>
                                    <td
                                        class="p-2 align-top leading-relaxed wrap-anywhere"
                                    >
                                        {{
                                            text(
                                                fact.accepted_value ??
                                                    'Sin contenido documental confirmado',
                                            )
                                        }}
                                        <p
                                            v-if="
                                                record(fact.proposal)
                                                    .uncertainty_note
                                            "
                                            class="mt-1 text-xs text-muted-foreground"
                                        >
                                            {{
                                                text(
                                                    record(fact.proposal)
                                                        .uncertainty_note,
                                                )
                                            }}
                                        </p>
                                    </td>
                                    <td class="p-2 align-top text-xs">
                                        {{ status(fact.assessment) }}
                                        <p v-if="fact.reason" class="mt-1">
                                            {{ text(fact.reason) }}
                                        </p>
                                        <p
                                            v-if="fact.scientific_verification"
                                            class="mt-1"
                                        >
                                            Verificación científica:
                                            {{
                                                status(
                                                    fact.scientific_verification,
                                                )
                                            }}
                                        </p>
                                        <details v-if="fact.evidence_refs">
                                            <summary
                                                class="mt-1 cursor-pointer"
                                            >
                                                Referencias de evidencia
                                            </summary>
                                            <p
                                                class="mt-1 font-mono wrap-anywhere"
                                            >
                                                {{ refs(fact.evidence_refs) }}
                                            </p>
                                        </details>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <details
                        v-if="list(record(row.extraction).evidence).length"
                        class="mt-3"
                    >
                        <summary class="cursor-pointer font-medium">
                            Fragmentos documentales
                        </summary>
                        <div
                            v-for="(evidence, j) in list(
                                record(row.extraction).evidence,
                            )"
                            :key="j"
                            class="mt-2 rounded-md bg-muted/30 p-3"
                        >
                            <p class="text-xs text-muted-foreground">
                                Página {{ text(evidence.page_nullable) }} ·
                                {{ status(evidence.status) }} ·
                                {{ text(evidence.reason) }}
                            </p>
                            <p
                                class="mt-1 text-sm leading-relaxed whitespace-pre-wrap"
                            >
                                {{ text(evidence.fragment) }}
                            </p>
                        </div>
                    </details>
                </details>
            </article>
        </template>
        <template v-else-if="kind === 'findings' || kind === 'gaps'">
            <article
                v-for="(row, i) in rows"
                :key="i"
                class="space-y-2 rounded-lg border p-3"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-sm font-medium">
                        {{ kind === 'gaps' ? 'Brecha' : 'Hallazgo' }}
                        {{ i + 1 }} · {{ status(record(row.proposal).type) }}
                    </h4>
                    <span class="text-xs text-muted-foreground">{{
                        status(row.assessment)
                    }}</span>
                </div>
                <p class="text-sm leading-relaxed whitespace-pre-wrap">
                    {{ text(record(row.proposal).description) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    Fuentes:
                    {{ refs(record(row.proposal).related_document_refs) }}
                </p>
                <p
                    v-if="record(row.proposal).uncertainty_note"
                    class="text-sm text-muted-foreground"
                >
                    {{ text(record(row.proposal).uncertainty_note) }}
                </p>
                <details class="text-sm">
                    <summary class="cursor-pointer font-medium">
                        Justificación y referencias
                    </summary>
                    <div class="mt-2 space-y-2">
                        <p>{{ text(record(row.proposal).justification) }}</p>
                        <p>
                            Verificación científica:
                            {{ status(row.scientific_verification) }}.
                        </p>
                        <p>
                            Relación confirmada:
                            {{ text(row.relation_confirmed) }}.
                        </p>
                        <p
                            v-if="row.reason"
                            class="text-xs text-muted-foreground"
                        >
                            Diagnóstico técnico: {{ text(row.reason) }}
                        </p>
                        <p class="font-mono text-xs wrap-anywhere">
                            {{ refs(record(row.proposal).evidence_refs) }}
                        </p>
                    </div>
                </details>
            </article>
        </template>
        <template v-else-if="kind === 'selection'">
            <p class="text-sm text-muted-foreground">
                Selección congelada: {{ text(root.frozen) }} · Lista para
                redacción: {{ text(root.ready_for_p4) }}
            </p>
            <article
                v-for="(row, i) in rows"
                :key="i"
                class="space-y-2 rounded-lg border p-3"
            >
                <h4 class="text-sm font-medium">{{ text(row.title) }}</h4>
                <p class="text-sm">{{ text(row.purpose) }}</p>
                <p
                    v-if="row.uncertainty_note"
                    class="text-sm text-muted-foreground"
                >
                    {{ text(row.uncertainty_note) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    Hallazgos: {{ refs(row.finding_refs) }}
                </p>
            </article>
            <div v-if="decisions.length" class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <caption class="mb-2 text-left font-medium">
                        Decisiones de selección
                    </caption>
                    <thead class="border-b text-xs text-muted-foreground">
                        <tr>
                            <th scope="col" class="p-2">Hallazgo</th>
                            <th scope="col" class="p-2">Seleccionado</th>
                            <th scope="col" class="p-2">Justificación</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="(decision, i) in decisions" :key="i">
                            <th scope="row" class="p-2 font-medium">
                                {{ reference(decision.finding_ref) }}
                            </th>
                            <td class="p-2">{{ text(decision.selected) }}</td>
                            <td class="p-2">{{ text(decision.reason) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <details v-if="root.document_coverage" class="text-sm">
                <summary class="cursor-pointer font-medium">
                    Cobertura documental de la selección
                </summary>
                <ScientificValue class="mt-2" :value="root.document_coverage" />
            </details>
        </template>
        <div
            v-else-if="kind === 'utilization' && rows.length"
            class="overflow-x-auto"
        >
            <table class="w-full table-fixed text-left text-sm">
                <caption class="sr-only">
                    Utilización de hallazgos y fuentes
                </caption>
                <thead class="border-b text-xs text-muted-foreground">
                    <tr>
                        <th scope="col" class="w-1/3 p-2">Hallazgo o fuente</th>
                        <th scope="col" class="p-2">
                            Utilización en el estado del arte
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="(row, i) in rows" :key="i">
                        <th
                            scope="row"
                            class="p-2 align-top font-medium wrap-anywhere"
                        >
                            {{ reference(row.source_ref) }}
                        </th>
                        <td class="space-y-1 p-2 align-top">
                            <p>{{ status(row.usage_status) }}</p>
                            <details class="text-xs">
                                <summary class="cursor-pointer">
                                    Fragmento y correspondencia
                                </summary>
                                <blockquote
                                    v-if="row.matched_text"
                                    class="my-2 border-l-2 pl-3 leading-relaxed"
                                >
                                    {{ text(row.matched_text) }}
                                </blockquote>
                                <p>{{ text(row.explanation) }}</p>
                                <p class="mt-1">
                                    Localización verificada:
                                    {{ text(row.localization_verified) }}.
                                    Revisión semántica:
                                    {{ status(row.semantic_review) }}.
                                </p>
                                <p class="mt-1 wrap-anywhere">
                                    Bloque: {{ reference(row.block_ref) }}
                                </p>
                            </details>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <template v-else-if="kind === 'traceability'">
            <article
                v-for="(row, i) in rows"
                :key="i"
                class="space-y-2 rounded-lg border p-3"
            >
                <h4 class="text-sm font-medium">Afirmación {{ i + 1 }}</h4>
                <p class="text-sm leading-relaxed">
                    {{ text(row.claim_text) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ status(row.evidence_status) }} · Propuesta pendiente de
                    revisión científica.
                </p>
                <p
                    v-if="row.assessment_note"
                    class="text-sm text-muted-foreground"
                >
                    {{ text(row.assessment_note) }}
                </p>
                <ScientificValue
                    v-if="Array.isArray(row.warnings) && row.warnings.length"
                    :value="{ warnings: row.warnings }"
                /><ScientificValue
                    v-if="
                        Array.isArray(row.reference_errors) &&
                        row.reference_errors.length
                    "
                    :value="{ error: row.reference_errors }"
                />
                <details class="text-sm">
                    <summary class="cursor-pointer font-medium">
                        Fragmentos y fuentes vinculadas
                    </summary>
                    <blockquote
                        v-if="row.source_text"
                        class="my-2 border-l-2 pl-3"
                    >
                        {{ text(row.source_text) }}
                    </blockquote>
                    <div
                        v-for="(evidence, j) in list(row.evidence_links)"
                        :key="j"
                        class="mt-2 space-y-1 rounded-md bg-muted/30 p-3"
                    >
                        <p class="text-xs font-medium">
                            {{ reference(evidence.document_ref) }} · Página
                            {{ text(evidence.page_nullable) }}
                        </p>
                        <p class="text-sm leading-relaxed whitespace-pre-wrap">
                            {{ text(evidence.fragment) }}
                        </p>
                    </div>
                </details>
            </article>
            <details v-if="root.coverage" class="text-sm">
                <summary class="cursor-pointer font-medium">
                    Cobertura y fragmentos pendientes
                </summary>
                <ScientificValue class="mt-2" :value="root.coverage" />
            </details>
        </template>
        <ul v-else-if="kind === 'references'" class="divide-y">
            <li v-for="(row, i) in rows" :key="i" class="space-y-1 py-3">
                <p class="text-sm font-medium wrap-anywhere">
                    {{ text(row.label) }} ·
                    {{ text(row.catalogue_text ?? row.original_name) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{
                        row.bibliographic_source === 'user'
                            ? 'Metadatos proporcionados por el usuario.'
                            : 'Referencia documental interna.'
                    }}
                    Bibliografía sin verificación científica.
                </p>
                <details class="text-xs">
                    <summary class="cursor-pointer text-muted-foreground">
                        Identidad documental
                    </summary>
                    <p class="mt-1 font-mono wrap-anywhere">
                        SHA-256: {{ text(row.sha256) }}
                    </p>
                </details>
            </li>
        </ul>
    </div>
    <ul v-else-if="Array.isArray(value)" class="space-y-2">
        <li v-if="!value.length" class="text-sm text-muted-foreground">
            Sin elementos registrados.
        </li>
        <li v-for="(item, i) in value" :key="i">
            <ScientificValue :value="item" />
        </li>
    </ul>
    <dl
        v-else-if="typeof value === 'object'"
        class="grid gap-2 text-sm sm:grid-cols-2"
    >
        <div v-for="[key, item] in entries" :key="key" class="min-w-0">
            <dt class="text-xs text-muted-foreground">
                {{ labels[key] ?? key.replaceAll('_', ' ') }}
            </dt>
            <dd class="mt-1 wrap-anywhere">
                <ScientificValue :value="item" />
            </dd>
        </div>
    </dl>
    <p v-else class="text-sm leading-relaxed wrap-anywhere whitespace-pre-wrap">
        {{ text(value) }}
    </p>
</template>

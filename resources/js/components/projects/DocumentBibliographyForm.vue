<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { onUnmounted, ref, watch } from 'vue';
import DocumentController from '@/actions/App/Http/Controllers/DocumentController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import type { BibliographicMetadata } from '@/types/document';

const props = defineProps<{
    projectId: number;
    documentId: number;
    metadata: BibliographicMetadata | null;
    busy: boolean;
}>();
const emit = defineEmits<{ busy: [value: boolean] }>();
const form = useForm({
    title: props.metadata?.title ?? '',
    authors: props.metadata?.authors.join('\n') ?? '',
    year: props.metadata?.year ?? ('' as number | ''),
    journal: props.metadata?.journal ?? '',
    doi: props.metadata?.doi ?? '',
});
const networkError = ref('');
const saved = ref(false);
watch(
    () => form.processing,
    (value) => emit('busy', value),
    { flush: 'sync' },
);
onUnmounted(() => {
    form.cancel();
    emit('busy', false);
});
watch(
    () => props.metadata,
    (metadata) => {
        if (form.processing || form.isDirty) return;
        form.defaults({
            title: metadata?.title ?? '',
            authors: metadata?.authors.join('\n') ?? '',
            year: metadata?.year ?? '',
            journal: metadata?.journal ?? '',
            doi: metadata?.doi ?? '',
        });
        form.reset();
    },
);
function save(clear = false): void {
    if (props.busy || form.processing) return;
    saved.value = false;
    networkError.value = '';
    form.clearErrors();
    form.transform(() => ({
        bibliographic_metadata: clear
            ? null
            : {
                  title: form.title.trim() || null,
                  authors: form.authors
                      .split(/\r?\n/)
                      .map((author) => author.trim())
                      .filter(Boolean),
                  year: form.year === '' ? null : form.year,
                  journal: form.journal.trim() || null,
                  doi: form.doi.trim() || null,
              },
    })).patch(
        DocumentController.updateBibliography.url([
            props.projectId,
            props.documentId,
        ]),
        {
            preserveScroll: true,
            errorBag: 'bibliography' + props.documentId,
            onSuccess: () => {
                if (clear) {
                    form.title = '';
                    form.authors = '';
                    form.year = '';
                    form.journal = '';
                    form.doi = '';
                }
                form.defaults();
                saved.value = true;
            },
            onNetworkError: () => {
                networkError.value =
                    'No se pudo confirmar el guardado. Actualiza la lista antes de reintentar.';
                return false;
            },
            onHttpException: () => {
                networkError.value =
                    'No se pudo guardar. Comprueba tu sesión y el acceso al documento.';
                return false;
            },
        },
    );
}
const fields = [
    { key: 'title', label: 'Título', max: 500 },
    { key: 'journal', label: 'Revista', max: 300 },
    { key: 'doi', label: 'DOI', max: 500 },
] as const;
</script>

<template>
    <details class="rounded-lg border bg-muted/20 p-3">
        <summary class="cursor-pointer text-sm font-medium">
            Metadatos bibliográficos opcionales
        </summary>
        <p class="my-3 text-sm text-muted-foreground">
            Proporcionados por el usuario, sin verificación automática. Las
            modificaciones afectan a futuras ejecuciones. Puedes dejar todos los
            campos vacíos. Este catálogo no constituye una bibliografía APA 7.
        </p>
        <form class="space-y-3" @submit.prevent="save()">
            <div v-for="field in fields" :key="field.key">
                <label
                    :for="'bibliography-' + documentId + '-' + field.key"
                    class="block text-sm"
                    >{{ field.label }}</label
                >
                <input
                    :id="'bibliography-' + documentId + '-' + field.key"
                    v-model="form[field.key]"
                    type="text"
                    :maxlength="field.max"
                    :disabled="busy || form.processing"
                    class="w-full rounded-md border border-input bg-background p-2 text-sm focus-visible:outline-2 focus-visible:outline-ring"
                />
            </div>
            <div>
                <label
                    :for="'bibliography-' + documentId + '-authors'"
                    class="block text-sm"
                    >Autores, uno por línea y en el orden de publicación</label
                >
                <textarea
                    :id="'bibliography-' + documentId + '-authors'"
                    v-model="form.authors"
                    rows="3"
                    :disabled="busy || form.processing"
                    class="w-full rounded-md border border-input bg-background p-2 text-sm focus-visible:outline-2 focus-visible:outline-ring"
                />
            </div>
            <div>
                <label
                    :for="'bibliography-' + documentId + '-year'"
                    class="block text-sm"
                    >Año</label
                >
                <input
                    :id="'bibliography-' + documentId + '-year'"
                    v-model.number="form.year"
                    type="number"
                    min="1"
                    max="9999"
                    step="1"
                    :disabled="busy || form.processing"
                    class="w-full rounded-md border border-input bg-background p-2 text-sm focus-visible:outline-2 focus-visible:outline-ring"
                />
            </div>
            <InputError
                v-for="(message, field) in form.errors"
                :key="field"
                :message="message"
                role="alert"
            />
            <InputError :message="networkError" role="alert" />
            <p v-if="saved && !form.isDirty" role="status" class="text-sm">
                Metadatos guardados para futuras ejecuciones.
            </p>
            <div class="flex gap-2">
                <Button type="submit" :disabled="busy || form.processing">{{
                    form.processing ? 'Guardando…' : 'Guardar metadatos'
                }}</Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="busy || form.processing"
                    @click="save(true)"
                    >Eliminar metadatos</Button
                >
            </div>
        </form>
    </details>
</template>

<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/projects/documents';

const props = defineProps<{
    projectId: number;
    limits: {
        max_file_bytes: number;
        max_files: number;
        max_project_bytes: number;
    };
}>();
const form = useForm<{ file: File | null }>({ file: null });
const selectionVersion = ref(0);
function selectFile(event: Event): void {
    const target = event.target as HTMLInputElement;
    form.clearErrors();
    form.file = target.files?.[0] ?? null;
    if (
        form.file &&
        !/\.pdf$/i.test(form.file.name) &&
        form.file.type !== 'application/pdf'
    ) {
        form.setError(
            'file',
            'Selecciona un archivo PDF. El servidor comprobará su contenido real.',
        );
    } else if (form.file && form.file.size > props.limits.max_file_bytes) {
        form.setError('file', 'El archivo supera el tamaño máximo permitido.');
    }
}
function submit(): void {
    if (form.processing || !form.file) return;
    if (form.file.size > props.limits.max_file_bytes) {
        form.setError('file', 'El archivo supera el tamaño máximo permitido.');
        return;
    }
    if (
        !/\.pdf$/i.test(form.file.name) &&
        form.file.type !== 'application/pdf'
    ) {
        form.setError(
            'file',
            'Selecciona un archivo PDF. El servidor comprobará su contenido real.',
        );
        return;
    }
    form.clearErrors();
    form.post(store(props.projectId).url, {
        forceFormData: true,
        preserveScroll: true,
        onNetworkError: () => {
            form.setError(
                'file',
                'No se pudo comunicar con el servidor. Comprueba tu conexión y vuelve a intentarlo.',
            );
            return false;
        },
        onHttpException: (response) => {
            const messages: Record<number, string> = {
                413: 'El servidor no pudo recibir el archivo porque supera su límite de tamaño.',
                419: 'Tu sesión ha vencido. Recarga la página antes de volver a intentarlo.',
                403: 'Ya no tienes permiso para cargar documentos en este proyecto.',
                404: 'El proyecto ya no está disponible.',
            };
            form.setError(
                'file',
                messages[response.status] ??
                    'Ocurrió un problema temporal en el servidor. Puedes volver a intentarlo.',
            );
            return false;
        },
        onSuccess: () => {
            form.reset();
            // Reset the native file selection without reaching into component internals.
            selectionVersion.value++;
        },
    });
}
</script>

<template>
    <form class="space-y-4 rounded-lg border p-4" @submit.prevent="submit">
        <h2 class="text-lg font-semibold">Subir un PDF</h2>
        <p id="pdf-limits" class="text-sm text-muted-foreground">
            Un archivo por envío. Máximo
            {{ limits.max_file_bytes / 1048576 }} MiB por PDF,
            {{ limits.max_files }} documentos y
            {{ limits.max_project_bytes / 1048576 }} MiB por proyecto.
        </p>
        <Label for="pdf-file">Archivo PDF</Label>
        <input
            class="block w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm file:mr-4 file:rounded file:border-0 file:bg-muted file:px-3 file:py-1 disabled:opacity-50"
            id="pdf-file"
            :key="selectionVersion"
            type="file"
            accept=".pdf,application/pdf"
            name="file"
            :disabled="form.processing"
            :aria-invalid="Boolean(form.errors.file)"
            aria-describedby="pdf-limits pdf-error"
            @change="selectFile"
        />
        <InputError
            id="pdf-error"
            role="alert"
            aria-live="polite"
            :message="form.errors.file"
        />
        <Button type="submit" :disabled="form.processing || !form.file">
            {{ form.processing ? 'Comprobando y almacenando…' : 'Subir PDF' }}
        </Button>
        <p class="text-sm text-muted-foreground">
            Un PDF sin texto recuperable localmente puede admitirse. Gemini
            todavía no se ha comprobado.
        </p>
    </form>
</template>

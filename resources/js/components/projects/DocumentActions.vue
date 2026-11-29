<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';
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
import { download, destroy } from '@/routes/projects/documents';
import type { DocumentSummary } from '@/types/document';

const props = defineProps<{
    projectId: number;
    document: DocumentSummary;
    busy: boolean;
}>();
const emit = defineEmits<{ busy: [value: boolean] }>();
const form = useForm({ confirmed: true });
const open = ref(false);
const downloading = ref(false);
const error = ref('');
const removalError = computed(
    () =>
        (form.errors as Record<string, string | undefined>).document ||
        form.errors.confirmed ||
        error.value,
);
let controller: AbortController | null = null;
let disposed = false;
watch(
    () => downloading.value || form.processing,
    (value) => emit('busy', value),
    { flush: 'sync' },
);
async function downloadFile(): Promise<void> {
    if (props.busy || downloading.value || form.processing) return;
    downloading.value = true;
    error.value = '';
    controller = new AbortController();
    try {
        const response = await fetch(
            download({ project: props.projectId, document: props.document.id })
                .url,
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            },
        );
        if (
            !response.ok ||
            response.redirected ||
            response.headers.get('Content-Type')?.split(';')[0] !==
                'application/pdf'
        ) {
            let message =
                'No se pudo descargar el PDF. Comprueba tu sesión y vuelve a intentarlo.';
            if (
                response.headers
                    .get('Content-Type')
                    ?.includes('application/json')
            ) {
                const body: unknown = await response.json();
                if (
                    typeof body === 'object' &&
                    body !== null &&
                    'message' in body &&
                    typeof body.message === 'string'
                )
                    message = body.message;
            }
            throw new Error(message);
        }
        const blob = await response.blob();
        if (blob.size !== props.document.size)
            throw new Error('La descarga llegó incompleta. Puedes reintentar.');
        if (disposed) return;
        const url = URL.createObjectURL(blob);
        const link = globalThis.document.createElement('a');
        link.href = url;
        link.download = props.document.original_name;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (failure) {
        if (!disposed)
            error.value =
                failure instanceof Error
                    ? failure.message
                    : 'La descarga se interrumpió. Puedes reintentar.';
    } finally {
        downloading.value = false;
        controller = null;
    }
}
function remove(): void {
    if (props.busy || downloading.value || form.processing) return;
    error.value = '';
    form.clearErrors();
    form.delete(
        destroy({ project: props.projectId, document: props.document.id }).url,
        {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
            },
            onNetworkError: () => {
                error.value =
                    'No se pudo confirmar la eliminación. Actualiza la lista antes de reintentar.';
                return false;
            },
            onHttpException: () => {
                error.value =
                    'No se pudo confirmar la eliminación. Comprueba tu sesión y actualiza la lista.';
                return false;
            },
        },
    );
}
onUnmounted(() => {
    disposed = true;
    controller?.abort();
    emit('busy', false);
});
</script>

<template>
    <div class="space-y-2 pt-2">
        <div class="flex flex-wrap gap-2">
            <Button
                v-if="document.can_download"
                type="button"
                variant="outline"
                :disabled="busy || downloading || form.processing"
                @click="downloadFile"
            >
                {{ downloading ? 'Descargando…' : 'Descargar' }}
            </Button>
            <Dialog v-if="document.can_delete" v-model:open="open">
                <DialogTrigger as-child
                    ><Button
                        type="button"
                        variant="ghost"
                        class="text-muted-foreground hover:text-destructive"
                        :disabled="busy || downloading || form.processing"
                    >
                        {{
                            document.status === 'deleting' ||
                            document.status === 'deletion_failed'
                                ? 'Reintentar eliminación'
                                : 'Eliminar'
                        }}
                    </Button></DialogTrigger
                >
                <DialogContent>
                    <form @submit.prevent="remove">
                        <DialogHeader>
                            <DialogTitle>¿Eliminar este documento?</DialogTitle>
                            <DialogDescription
                                >Se eliminará definitivamente «{{
                                    document.original_name
                                }}». Esta acción no se puede
                                deshacer.</DialogDescription
                            >
                        </DialogHeader>
                        <InputError
                            class="my-4"
                            role="alert"
                            :message="removalError"
                        />
                        <DialogFooter class="mt-4 gap-2">
                            <DialogClose as-child
                                ><Button
                                    type="button"
                                    variant="secondary"
                                    :disabled="form.processing"
                                    >Cancelar</Button
                                ></DialogClose
                            >
                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="
                                    busy || downloading || form.processing
                                "
                                >Confirmar eliminación</Button
                            >
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
        <p
            v-if="
                document.status === 'deleting' ||
                document.status === 'deletion_failed'
            "
            class="text-sm"
            role="status"
        >
            Eliminación pendiente de completar. Puedes reintentar; algunos
            archivos podrían haberse eliminado ya.
        </p>
        <InputError v-if="error" role="alert" :message="error" />
    </div>
</template>

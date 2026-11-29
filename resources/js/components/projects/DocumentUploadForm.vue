<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/projects/documents';
import type { UploadItem, UploadState } from '@/types/document';

const props = defineProps<{
    projectId: number;
    listRefreshing?: boolean;
    limits: {
        max_file_bytes: number;
        max_files: number;
        max_project_bytes: number;
    };
}>();
const emit = defineEmits<{ busy: [value: boolean] }>();
const form = useForm<{ file: File | null }>({ file: null });
const items = ref<UploadItem[]>([]);
const running = ref(false);
const inFlight = ref(false);
const blocked = ref(false);
const notice = ref('');
const completedCount = ref(0);
const selectionVersion = ref(0);
const busy = computed(
    () => running.value || inFlight.value || props.listRefreshing === true,
);
const pending = computed(() =>
    items.value.filter((item) => item.state === 'pending'),
);
const retryable = computed(() =>
    items.value.filter(
        (item) => item.state === 'failed' || item.state === 'unconfirmed',
    ),
);
const counts = computed(() => ({
    completed: completedCount.value,
    failed: items.value.filter((item) => item.state === 'failed').length,
    unconfirmed: items.value.filter((item) => item.state === 'unconfirmed')
        .length,
    pending: pending.value.length,
}));
const labels: Record<UploadState, string> = {
    pending: 'Pendiente',
    uploading: 'Enviando',
    checking: 'Comprobando y almacenando',
    completed: 'Almacenado',
    failed: 'No admitido en este intento',
    unconfirmed: 'Sin confirmación',
};
let nextId = 0;
let schedule: number[] = [];
let disposed = false;
let active: { id: number; attempt: string; projectId: number } | null = null;

function validationMessage(file: File): string {
    if (file.size > props.limits.max_file_bytes)
        return 'El archivo supera el tamaño máximo permitido.';
    if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') {
        return 'Selecciona un archivo PDF. El servidor comprobará su contenido real.';
    }
    return '';
}
function selectFiles(event: Event): void {
    if (busy.value || blocked.value) return;
    const files = Array.from((event.target as HTMLInputElement).files ?? []);
    if (!files.length) return;
    notice.value = '';
    completedCount.value = 0;
    items.value = files.map((file) => {
        const message = validationMessage(file);
        return {
            id: ++nextId,
            file,
            state: message ? 'failed' : 'pending',
            attempt: null,
            percentage: null,
            message,
        };
    });
}
function run(selected: UploadItem[]): void {
    if (busy.value || blocked.value || !selected.length) return;
    notice.value = '';
    schedule = selected
        .filter((item) => item.state !== 'completed')
        .map((item) => {
            item.state = 'pending';
            item.message = '';
            item.percentage = null;
            return item.id;
        });
    running.value = true;
    advance();
}
function advance(): void {
    if (disposed || !running.value || inFlight.value) return;
    while (schedule.length) {
        const id = schedule.shift();
        const item = items.value.find((candidate) => candidate.id === id);
        if (!item || item.state !== 'pending') continue;
        const message = validationMessage(item.file);
        if (message) {
            item.state = 'failed';
            item.message = message;
            continue;
        }
        send(item);
        return;
    }
    running.value = false;
    // Keep only failed, uncertain or pending files; confirmed files are already in the server list.
    selectionVersion.value++;
}
function newAttempt(): string {
    // getRandomValues also works on Laragon's HTTP .test domains.
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    return Array.from(
        bytes,
        (byte, index) =>
            ([4, 6, 8, 10].includes(index) ? '-' : '') +
            byte.toString(16).padStart(2, '0'),
    ).join('');
}
function send(item: UploadItem): void {
    const attempt = newAttempt();
    const context = { id: item.id, attempt, projectId: props.projectId };
    active = context;
    inFlight.value = true;
    item.attempt = attempt;
    item.percentage = null;
    item.state = 'uploading';
    item.message = '';
    let outcome = false;
    let receipt: Record<string, unknown> | null = null;
    let failureReceipt: Record<string, unknown> | null = null;
    const current = (): boolean =>
        !disposed &&
        active === context &&
        props.projectId === context.projectId &&
        item.attempt === attempt;
    const uncertain = (message: string, deny = false): void => {
        if (!current() || outcome) return;
        outcome = true;
        item.state = 'unconfirmed';
        item.message = message;
        notice.value =
            'Secuencia pausada. Revisa el resultado antes de reintentar o continuar los pendientes.';
        running.value = false;
        blocked.value = deny;
    };
    form.file = item.file;
    form.clearErrors();
    try {
        form.post(store(context.projectId).url, {
            forceFormData: true,
            preserveState: true,
            preserveScroll: true,
            headers: { 'X-Document-Upload-Attempt': attempt },
            onProgress: (progress) => {
                if (!current() || outcome) return;
                if (progress?.total !== undefined && progress.total > 0) {
                    item.percentage = Math.min(
                        100,
                        Math.max(
                            0,
                            Math.floor(
                                (progress.loaded / progress.total) * 100,
                            ),
                        ),
                    );
                    item.state =
                        progress.loaded >= progress.total
                            ? 'checking'
                            : 'uploading';
                } else {
                    item.percentage = null;
                    item.state = 'uploading';
                }
            },
            onFlash: (flash) => {
                if (!current() || outcome) return;
                const failure = flash.documentUploadError;
                failureReceipt =
                    typeof failure === 'object' && failure !== null
                        ? (failure as Record<string, unknown>)
                        : null;
                const value = flash.documentUpload;
                receipt =
                    typeof value === 'object' && value !== null
                        ? (value as Record<string, unknown>)
                        : null;
            },
            onSuccess: (page) => {
                if (!current() || outcome) return;
                const project = page.props.project as
                    | { id?: number }
                    | undefined;
                const documents = page.props.documents as
                    | { id: number; status: string }[]
                    | undefined;
                if (
                    page.component !== 'projects/Show' ||
                    project?.id !== context.projectId
                ) {
                    uncertain(
                        'La respuesta no corresponde al proyecto. Comprueba tu sesión y los permisos antes de continuar.',
                        true,
                    );
                    return;
                }
                if (
                    Object.keys(page.props.errors ?? {}).length > 0 ||
                    failureReceipt ||
                    !receipt ||
                    receipt.attempt !== attempt ||
                    receipt.project_id !== context.projectId ||
                    receipt.status !== 'stored' ||
                    !Array.isArray(documents) ||
                    !documents.some(
                        (document) =>
                            document.id === receipt?.document_id &&
                            document.status === 'stored',
                    )
                ) {
                    uncertain(
                        'No se recibió una confirmación válida de este intento. Actualiza el listado antes de reintentar.',
                    );
                    return;
                }
                outcome = true;
                item.state = 'completed';
                completedCount.value++;
                items.value = items.value.filter(
                    (candidate) => candidate.id !== item.id,
                );
            },
            onError: (errors) => {
                if (!current() || outcome) return;
                if (failureReceipt) {
                    uncertain(
                        failureReceipt.attempt === attempt &&
                            failureReceipt.kind === 'unconfirmed' &&
                            errors.file
                            ? errors.file
                            : 'No se pudo validar el resultado de este intento. Actualiza el listado antes de reintentar.',
                    );
                    return;
                }
                if (!errors.file) {
                    uncertain(
                        'El servidor devolvió una respuesta de validación inesperada. Revisa el listado antes de reintentar.',
                    );
                    return;
                }
                outcome = true;
                item.state = 'failed';
                item.message = errors.file;
            },
            onNetworkError: () => {
                uncertain(
                    'No se pudo confirmar el resultado por un problema de conexión. El servidor podría haber recibido el PDF.',
                );
                return false;
            },
            onHttpException: (response) => {
                if (current() && !outcome && response.status === 413) {
                    outcome = true;
                    item.state = 'failed';
                    item.message =
                        'El servidor no pudo recibir el archivo porque supera su límite de tamaño.';
                } else {
                    const messages: Record<number, string> = {
                        419: 'Tu sesión ha vencido. Recarga la página antes de volver a intentarlo.',
                        403: 'Ya no tienes permiso para cargar documentos en este proyecto.',
                        404: 'El proyecto ya no está disponible.',
                    };
                    uncertain(
                        messages[response.status] ??
                            'La respuesta del servidor no permite confirmar el almacenamiento. Revisa el listado antes de reintentar.',
                        [403, 404, 419].includes(response.status),
                    );
                }
                return false;
            },
            onCancel: () =>
                uncertain(
                    'El envío se interrumpió. No se pudo confirmar si el servidor almacenó el PDF.',
                ),
            onFinish: () => {
                if (!current()) return;
                if (!outcome)
                    uncertain(
                        'La solicitud terminó sin confirmación. Revisa el listado antes de reintentar.',
                    );
                active = null;
                inFlight.value = false;
                form.file = null;
                if (running.value) void nextTick().then(advance);
            },
        });
    } catch {
        uncertain(
            'No se pudo iniciar o confirmar el envío. Revisa el listado antes de reintentar.',
        );
        active = null;
        inFlight.value = false;
        form.file = null;
    }
}
watch(
    () => running.value || inFlight.value,
    (value) => emit('busy', value),
    {
        immediate: true,
        flush: 'sync',
    },
);
onUnmounted(() => {
    emit('busy', false);
    disposed = true;
    running.value = false;
    active = null;
    form.cancel();
});
</script>

<template>
    <form
        class="space-y-4 rounded-xl border bg-card p-5"
        @submit.prevent="run(pending)"
    >
        <h2 class="text-lg font-semibold">Subir documentos PDF</h2>
        <p id="pdf-limits" class="text-sm text-muted-foreground">
            Puedes seleccionar uno o varios PDF. Se envían de uno en uno. Máximo
            {{ limits.max_file_bytes / 1048576 }} MiB por PDF,
            {{ limits.max_files }} documentos y
            {{ limits.max_project_bytes / 1048576 }} MiB por proyecto. El
            servidor comprueba la capacidad disponible en cada envío.
        </p>
        <Label for="pdf-file">Archivos PDF</Label>
        <input
            id="pdf-file"
            :key="selectionVersion"
            type="file"
            multiple
            accept=".pdf,application/pdf"
            name="file"
            :disabled="busy || blocked"
            aria-describedby="pdf-limits pdf-selection-help"
            class="block w-full rounded-lg border border-dashed border-input bg-muted/30 p-4 text-sm file:mr-4 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-2 file:text-secondary-foreground disabled:opacity-50"
            @change="selectFiles"
        />
        <p id="pdf-selection-help" class="text-sm text-muted-foreground">
            Una nueva selección sustituye estos resultados locales; no elimina
            documentos del proyecto. La selección no se conserva al salir o
            recargar la página.
        </p>
        <p
            v-if="notice"
            role="alert"
            class="text-sm text-amber-700 dark:text-amber-400"
        >
            {{ notice }}
        </p>
        <ul
            v-if="items.length"
            class="divide-y rounded-lg border"
            aria-label="Archivos seleccionados"
        >
            <li
                v-for="item in items"
                :key="item.id"
                :data-upload-id="item.id"
                :data-upload-state="item.state"
                class="space-y-2 p-3"
            >
                <p class="font-medium wrap-anywhere">{{ item.file.name }}</p>
                <p class="text-sm text-muted-foreground">
                    {{ (item.file.size / 1048576).toFixed(2) }} MiB
                </p>
                <p class="text-sm" aria-live="polite">
                    {{ labels[item.state] }}
                </p>
                <template
                    v-if="
                        item.state === 'uploading' || item.state === 'checking'
                    "
                >
                    <progress
                        class="w-full"
                        :value="item.percentage ?? undefined"
                        max="100"
                        :aria-label="'Transferencia de ' + item.file.name"
                    />
                    <p class="text-sm">
                        {{
                            item.percentage === null
                                ? 'Enviando…'
                                : item.percentage + ' % transferido'
                        }}. La transferencia no confirma el almacenamiento.
                    </p>
                </template>
                <InputError
                    v-if="
                        item.state === 'failed' || item.state === 'unconfirmed'
                    "
                    role="alert"
                    :message="item.message"
                />
                <p v-else-if="item.message" class="text-sm">
                    {{ item.message }}
                </p>
                <Button
                    v-if="
                        item.state === 'failed' || item.state === 'unconfirmed'
                    "
                    type="button"
                    :disabled="busy || blocked"
                    :aria-label="'Reintentar ' + item.file.name"
                    @click="run([item])"
                    >Reintentar</Button
                >
            </li>
        </ul>
        <p v-if="items.length || completedCount" role="status" class="text-sm">
            {{ counts.completed }} almacenados · {{ counts.failed }} no
            admitidos · {{ counts.unconfirmed }} sin confirmación ·
            {{ counts.pending }} pendientes
            {{
                busy
                    ? '· Operación en curso'
                    : pending.length
                      ? '· Hay archivos pendientes'
                      : '· Selección finalizada'
            }}
        </p>
        <div class="flex flex-wrap gap-3">
            <Button
                type="submit"
                :disabled="busy || blocked || !pending.length"
            >
                {{ busy ? 'Procesando…' : 'Subir pendientes' }}
            </Button>
            <Button
                v-if="retryable.length"
                type="button"
                :disabled="busy || blocked"
                @click="run(retryable)"
                >Reintentar fallidos o sin confirmación</Button
            >
        </div>
        <p v-if="counts.unconfirmed > 0" class="text-sm text-muted-foreground">
            Antes de reintentar un archivo sin confirmación, revisa la sección
            <a href="#documents-heading" class="underline">Documentos</a> y
            pulsa «Actualizar lista».
        </p>
        <p v-if="retryable.length" class="text-sm text-muted-foreground">
            Si tras una desconexión el servidor informa que el PDF ya existe,
            actualiza el listado para comprobarlo. Un duplicado no se cuenta
            como una carga nueva. Los archivos almacenados no se reenvían al
            reintentar.
        </p>
        <p class="text-sm text-muted-foreground">
            Un PDF sin texto recuperable localmente puede admitirse. La
            procesabilidad con Gemini todavía no se ha comprobado.
        </p>
    </form>
</template>

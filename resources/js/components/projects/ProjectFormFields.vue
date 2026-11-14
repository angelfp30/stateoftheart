<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const title = defineModel<string>('title', { required: true });
const researchTopic = defineModel<string>('researchTopic', { required: true });
defineProps<{ errors: Record<string, string>; disabled: boolean }>();
</script>

<template>
    <div class="grid gap-2">
        <Label for="title">Título del proyecto</Label>
        <Input
            id="title"
            v-model="title"
            name="title"
            required
            maxlength="255"
            :disabled="disabled"
            :aria-invalid="Boolean(errors.title)"
            aria-describedby="title-error"
            autocomplete="off"
        />
        <InputError id="title-error" :message="errors.title" />
    </div>
    <div class="grid gap-2">
        <Label for="research_topic">Tema de investigación (opcional)</Label>
        <textarea
            id="research_topic"
            v-model="researchTopic"
            name="research_topic"
            rows="8"
            maxlength="10000"
            :disabled="disabled"
            :aria-invalid="Boolean(errors.research_topic)"
            aria-describedby="topic-help topic-error"
            class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:outline-2 focus-visible:outline-ring"
        />
        <p id="topic-help" class="text-sm text-muted-foreground">
            Puedes dejarlo vacío y completarlo más adelante. Límite técnico: 10
            000 caracteres.
        </p>
        <InputError id="topic-error" :message="errors.research_topic" />
    </div>
</template>

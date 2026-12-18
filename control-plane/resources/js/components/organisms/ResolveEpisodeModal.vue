<script setup lang="ts">
import Button from 'primevue/button';
import Checkbox from 'primevue/checkbox';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Message from 'primevue/message';
import Tag from 'primevue/tag';
import Textarea from 'primevue/textarea';
import { computed, ref, watch } from 'vue';
import type {
    EpisodeFull,
    ResolveEpisodePayload,
    SavedPostmortem,
    TelemetryEventItem,
} from '../../types/triage';

const props = defineProps<{
    visible: boolean;
    episode: EpisodeFull;
    telemetry: TelemetryEventItem[];
    savedPostmortem: SavedPostmortem | null;
    llmConfigured?: boolean;
    submitting: boolean;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
    submit: [payload: ResolveEpisodePayload];
}>();

const mitigationPrUrl = ref('');
const saveAsPostmortem = ref(true);
const title = ref('');
const symptoms = ref('');
const rootCause = ref('');
const resolution = ref('');

function buildDefaultSymptoms(): string {
    const latest = props.telemetry[0];
    if (!latest) {
        return props.episode.title;
    }

    const firstStackLine = latest.stack_trace
        ?.split('\n')
        .map((line) => line.trim())
        .find((line) => line !== '');

    return firstStackLine
        ? `${latest.severity}: ${latest.message}\n${firstStackLine}`
        : `${latest.severity}: ${latest.message}`;
}

function buildDefaultResolution(): string {
    const steps = props.episode.report?.remediation_steps ?? [];
    const lines = steps.map((step, index) => `${index + 1}. ${step}`);

    if (props.episode.patch_verified && props.episode.report?.suggested_patch) {
        lines.push('Verified sandbox patch applied cleanly.');
    }

    return lines.join('\n');
}

function populateForm(): void {
    mitigationPrUrl.value = props.episode.mitigation_pr_url ?? '';
    saveAsPostmortem.value =
        props.episode.report !== null ||
        props.savedPostmortem !== null ||
        props.episode.status === 'resolved';

    title.value =
        props.savedPostmortem?.title ??
        props.episode.report?.summary ??
        props.episode.title;

    symptoms.value = props.savedPostmortem?.symptoms ?? buildDefaultSymptoms();
    rootCause.value =
        props.savedPostmortem?.root_cause ?? props.episode.report?.root_cause ?? '';
    resolution.value =
        props.savedPostmortem?.resolution ?? buildDefaultResolution();
}

watch(
    () => props.visible,
    (isVisible) => {
        if (isVisible) {
            populateForm();
        }
    },
);

const canSubmit = computed<boolean>(() => {
    if (props.submitting) {
        return false;
    }

    if (!saveAsPostmortem.value) {
        return true;
    }

    return (
        title.value.trim() !== '' &&
        symptoms.value.trim() !== '' &&
        rootCause.value.trim() !== '' &&
        resolution.value.trim() !== ''
    );
});

const submitLabel = computed<string>(() => {
    if (props.episode.status === 'resolved') {
        return props.savedPostmortem ? 'Update Postmortem' : 'Save as Postmortem';
    }

    return saveAsPostmortem.value
        ? 'Resolve & Save Postmortem'
        : 'Mark Episode Resolved';
});

function handleSubmit(): void {
    if (!canSubmit.value) {
        return;
    }

    const trimmedUrl = mitigationPrUrl.value.trim();
    const payload: ResolveEpisodePayload = {
        mitigation_pr_url: trimmedUrl !== '' ? trimmedUrl : null,
        save_as_postmortem: saveAsPostmortem.value,
    };

    if (saveAsPostmortem.value) {
        payload.postmortem = {
            title: title.value.trim(),
            symptoms: symptoms.value.trim(),
            root_cause: rootCause.value.trim(),
            resolution: resolution.value.trim(),
        };
    }

    emit('submit', payload);
}
</script>

<template>
    <Dialog :visible="visible" modal
        :header="episode.status === 'resolved' ? 'Save Episode as Postmortem' : 'Resolve Incident Episode'"
        :style="{ width: '48rem', maxWidth: '95vw' }" class="border border-zinc-800 bg-[#0A0A0A]"
        @update:visible="emit('update:visible', $event)">
        <form class="space-y-4 text-xs" @submit.prevent="handleSubmit">
            <div class="space-y-1.5">
                <label class="block font-mono text-[11px] uppercase tracking-wider text-zinc-400">
                    Mitigation PR / Reference URL (optional)
                </label>
                <InputText v-model="mitigationPrUrl" placeholder="https://github.com/org/repo/pull/123"
                    class="w-full border-zinc-800 bg-black font-mono text-xs text-zinc-100" />
            </div>

            <div
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-zinc-800/90 bg-black px-3.5 py-2.5">
                <label class="flex cursor-pointer items-center gap-2.5">
                    <Checkbox v-model="saveAsPostmortem" binary />
                    <span class="font-mono text-xs font-medium text-zinc-100">
                        Save as reusable Postmortem
                    </span>
                </label>

                <Tag :value="llmConfigured ? 'Vector + FTS indexed' : 'Full-text (FTS) indexed'"
                    :severity="llmConfigured ? 'success' : 'info'" class="font-mono text-[10px]" />
            </div>

            <div v-if="saveAsPostmortem" class="space-y-3 rounded-lg border border-zinc-800/80 bg-zinc-950/60 p-3.5">
                <Message v-if="!llmConfigured" severity="info" :closable="false" class="font-mono text-[11px]">
                    No embedding LLM is configured right now — this postmortem will still be saved and searchable via
                    PostgreSQL full-text search and MCP.
                </Message>

                <div class="space-y-1.5">
                    <label class="block font-mono text-[11px] uppercase tracking-wider text-zinc-400">
                        Postmortem Title *
                    </label>
                    <InputText v-model="title" class="w-full border-zinc-800 bg-black font-mono text-xs text-zinc-100"
                        placeholder="Short incident summary" />
                </div>

                <div class="space-y-1.5">
                    <label class="block font-mono text-[11px] uppercase tracking-wider text-zinc-400">
                        Symptoms *
                    </label>
                    <Textarea v-model="symptoms" rows="3" auto-resize
                        class="w-full border-zinc-800 bg-black font-mono text-xs text-zinc-100"
                        placeholder="Observed error logs, stack frames, or latency breaches" />
                </div>

                <div class="space-y-1.5">
                    <label class="block font-mono text-[11px] uppercase tracking-wider text-zinc-400">
                        Verified Root Cause *
                    </label>
                    <Textarea v-model="rootCause" rows="3" auto-resize
                        class="w-full border-zinc-800 bg-black font-mono text-xs text-zinc-100"
                        placeholder="Explain what actually caused the failure" />
                </div>

                <div class="space-y-1.5">
                    <label class="block font-mono text-[11px] uppercase tracking-wider text-zinc-400">
                        Resolution / Fix *
                    </label>
                    <Textarea v-model="resolution" rows="3" auto-resize
                        class="w-full border-zinc-800 bg-black font-mono text-xs text-zinc-100"
                        placeholder="Steps taken or patch applied to mitigate the incident" />
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-2 border-t border-zinc-800/80 pt-3">
                <Button type="button" label="Cancel" severity="secondary" outlined size="small"
                    class="font-mono text-xs" :disabled="submitting" @click="emit('update:visible', false)" />
                <Button type="submit" :label="submitLabel" icon="pi pi-check" severity="success" size="small"
                    class="font-mono text-xs" :disabled="!canSubmit" :loading="submitting" />
            </div>
        </form>
    </Dialog>
</template>

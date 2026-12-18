<script setup lang="ts">
import Button from 'primevue/button';
import Message from 'primevue/message';
import Skeleton from 'primevue/skeleton';
import { computed, onMounted, ref, watch } from 'vue';
import { fetchEpisode, resolveEpisode, retriageEpisode } from '../api/triageApi';
import EpisodeHeaderCard from '../components/organisms/EpisodeHeaderCard.vue';
import MitigationPatchPanel from '../components/organisms/MitigationPatchPanel.vue';
import PostmortemsPanel from '../components/organisms/PostmortemsPanel.vue';
import ResolveEpisodeModal from '../components/organisms/ResolveEpisodeModal.vue';
import RootCausePanel from '../components/organisms/RootCausePanel.vue';
import SuspectCommitPanel from '../components/organisms/SuspectCommitPanel.vue';
import TelemetryTimelinePanel from '../components/organisms/TelemetryTimelinePanel.vue';
import type { EpisodeDetailResponse, ResolveEpisodePayload } from '../types/triage';

const props = defineProps<{
    episodeId: string;
    episodeTokenBudget: number;
    llmConfigured?: boolean;
    refreshTick: number;
}>();

const emit = defineEmits<{
    back: [];
    resolved: [];
    openLlmGuide: [];
}>();

const detail = ref<EpisodeDetailResponse | null>(null);
const loading = ref(true);
const resolving = ref(false);
const triaging = ref(false);
const resolveModalVisible = ref(false);
const error = ref<string | null>(null);
const feedback = ref<{ severity: 'success' | 'info' | 'warn'; text: string } | null>(null);

const episode = computed(() => detail.value?.episode ?? null);
const report = computed(() => episode.value?.report ?? null);
const savedPostmortem = computed(() => detail.value?.saved_postmortem ?? null);

async function loadDetail(silent = false): Promise<void> {
    if (!silent) {
        loading.value = true;
    }
    error.value = null;

    try {
        detail.value = await fetchEpisode(props.episodeId);
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Failed to load episode detail';
    } finally {
        loading.value = false;
    }
}

async function handleResolveSubmit(payload: ResolveEpisodePayload): Promise<void> {
    if (!episode.value || resolving.value) {
        return;
    }

    resolving.value = true;
    error.value = null;
    feedback.value = null;
    try {
        const result = await resolveEpisode(episode.value.id, payload);
        resolveModalVisible.value = false;

        if (result.postmortem) {
            feedback.value = result.postmortem_embedded
                ? {
                    severity: 'success',
                    text: 'Episode resolved and saved as a vector-embedded postmortem for future hybrid search.',
                }
                : {
                    severity: 'warn',
                    text: `Episode resolved and saved for full-text search (embedding skipped: ${result.embedding_warning ?? 'no embedding driver configured'}).`,
                };
        } else {
            feedback.value = {
                severity: 'success',
                text: 'Episode marked as resolved.',
            };
        }

        await loadDetail(true);
        emit('resolved');
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Failed to resolve episode';
    } finally {
        resolving.value = false;
    }
}

async function handleRetriage(): Promise<void> {
    if (!episode.value || triaging.value) {
        return;
    }

    triaging.value = true;
    error.value = null;
    feedback.value = null;
    try {
        const result = await retriageEpisode(episode.value.id);
        feedback.value = {
            severity: 'info',
            text: `Triage job queued on Horizon${result.llm_driver ? ` (${result.llm_driver})` : ''}. Results will appear shortly.`,
        };
        await loadDetail(true);
        emit('resolved');
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Failed to queue triage job';
    } finally {
        triaging.value = false;
    }
}

onMounted(() => {
    void loadDetail();
});

watch(
    () => props.episodeId,
    () => {
        feedback.value = null;
        void loadDetail();
    },
);

watch(
    () => props.refreshTick,
    () => {
        void loadDetail(true);
    },
);
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <Button type="button" label="Back to Episodes" icon="pi pi-arrow-left" size="small" severity="secondary"
                outlined class="font-mono text-xs" @click="emit('back')" />
        </div>

        <Message v-if="error" severity="error" :closable="false" class="font-mono text-xs">
            {{ error }}
        </Message>

        <Message v-if="feedback" :severity="feedback.severity" closable class="font-mono text-xs"
            @close="feedback = null">
            {{ feedback.text }}
        </Message>

        <div v-if="loading && !episode" class="space-y-4">
            <Skeleton height="7rem" class="bg-zinc-900" />
            <Skeleton height="16rem" class="bg-zinc-900" />
        </div>

        <template v-else-if="episode">
            <EpisodeHeaderCard :episode="episode" :episode-token-budget="episodeTokenBudget" :resolving="resolving"
                :triaging="triaging" :llm-configured="llmConfigured" :saved-postmortem="savedPostmortem"
                @open-resolve-modal="resolveModalVisible = true" @retriage="handleRetriage"
                @open-llm-guide="emit('openLlmGuide')" />

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <RootCausePanel :report="report" :llm-configured="llmConfigured"
                    :can-retriage="episode.status !== 'resolved'" :triaging="triaging || episode.status === 'triaging'"
                    @open-llm-guide="emit('openLlmGuide')" @retriage="handleRetriage" />
                <MitigationPatchPanel :report="report" />
            </div>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <SuspectCommitPanel :suspected-commit="episode.suspected_commit"
                    :commit-diff="detail?.suspected_commit_diff ?? null" />
                <PostmortemsPanel :postmortems="report?.matched_postmortems ?? []" />
            </div>

            <TelemetryTimelinePanel :telemetry="detail?.telemetry ?? []" />

            <ResolveEpisodeModal v-model:visible="resolveModalVisible" :episode="episode"
                :telemetry="detail?.telemetry ?? []" :saved-postmortem="savedPostmortem" :llm-configured="llmConfigured"
                :submitting="resolving" @submit="handleResolveSubmit" />
        </template>
    </div>
</template>

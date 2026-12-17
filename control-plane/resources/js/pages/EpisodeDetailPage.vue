<script setup lang="ts">
import Button from 'primevue/button';
import Message from 'primevue/message';
import Skeleton from 'primevue/skeleton';
import { computed, onMounted, ref, watch } from 'vue';
import { fetchEpisode, resolveEpisode } from '../api/triageApi';
import EpisodeHeaderCard from '../components/organisms/EpisodeHeaderCard.vue';
import MitigationPatchPanel from '../components/organisms/MitigationPatchPanel.vue';
import PostmortemsPanel from '../components/organisms/PostmortemsPanel.vue';
import RootCausePanel from '../components/organisms/RootCausePanel.vue';
import SuspectCommitPanel from '../components/organisms/SuspectCommitPanel.vue';
import TelemetryTimelinePanel from '../components/organisms/TelemetryTimelinePanel.vue';
import type { EpisodeDetailResponse } from '../types/triage';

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
const error = ref<string | null>(null);

const episode = computed(() => detail.value?.episode ?? null);
const report = computed(() => episode.value?.report ?? null);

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

async function handleResolve(): Promise<void> {
    if (!episode.value || episode.value.status === 'resolved' || resolving.value) {
        return;
    }

    resolving.value = true;
    error.value = null;
    try {
        await resolveEpisode(episode.value.id);
        await loadDetail(true);
        emit('resolved');
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Failed to resolve episode';
    } finally {
        resolving.value = false;
    }
}

onMounted(() => {
    void loadDetail();
});

watch(
    () => props.episodeId,
    () => {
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

        <div v-if="loading && !episode" class="space-y-4">
            <Skeleton height="7rem" class="bg-zinc-900" />
            <Skeleton height="16rem" class="bg-zinc-900" />
        </div>

        <template v-else-if="episode">
            <EpisodeHeaderCard :episode="episode" :episode-token-budget="episodeTokenBudget" :resolving="resolving"
                @resolve="handleResolve" />

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <RootCausePanel
                    :report="report"
                    :llm-configured="llmConfigured"
                    @open-llm-guide="emit('openLlmGuide')"
                />
                <MitigationPatchPanel :report="report" />
            </div>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <SuspectCommitPanel :suspected-commit="episode.suspected_commit"
                    :commit-diff="detail?.suspected_commit_diff ?? null" />
                <PostmortemsPanel :postmortems="report?.matched_postmortems ?? []" />
            </div>

            <TelemetryTimelinePanel :telemetry="detail?.telemetry ?? []" />
        </template>
    </div>
</template>

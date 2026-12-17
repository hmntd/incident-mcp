<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue';
import { fetchEpisodes, fetchStats } from './api/triageApi';
import LlmIntegrationModal from './components/organisms/LlmIntegrationModal.vue';
import AppShell from './components/templates/AppShell.vue';
import { useRouter } from './composables/useRouter';
import EpisodeDetailPage from './pages/EpisodeDetailPage.vue';
import EpisodesDashboardPage from './pages/EpisodesDashboardPage.vue';
import type { DashboardStats, EpisodeSummary, StatusFilter } from './types/triage';

const { route, goDashboard, goEpisode } = useRouter();

const episodes = ref<EpisodeSummary[]>([]);
const stats = ref<DashboardStats | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);

const statusFilter = ref<StatusFilter>('all');
const serviceFilter = ref<string>('');
const autoRefresh = ref<boolean>(true);
const lastUpdatedAt = ref<string | null>(null);
const detailRefreshTick = ref<number>(0);
const llmModalVisible = ref<boolean>(false);

let pollTimer: number | undefined;

async function refreshAll(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        const [fetchedStats, fetchedEpisodes] = await Promise.all([
            fetchStats(),
            fetchEpisodes({
                status: statusFilter.value,
                service_name: serviceFilter.value || undefined,
                limit: 50,
            }),
        ]);
        stats.value = fetchedStats;
        episodes.value = fetchedEpisodes;
        lastUpdatedAt.value = new Date().toTimeString().slice(0, 8);
        if (route.value.name === 'episode') {
            detailRefreshTick.value++;
        }
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Failed to fetch telemetry state';
    } finally {
        loading.value = false;
    }
}

function startPolling(): void {
    stopPolling();
    if (autoRefresh.value) {
        pollTimer = window.setInterval(() => {
            void refreshAll();
        }, 5000);
    }
}

function stopPolling(): void {
    if (pollTimer !== undefined) {
        window.clearInterval(pollTimer);
        pollTimer = undefined;
    }
}

function toggleAutoRefresh(): void {
    autoRefresh.value = !autoRefresh.value;
    startPolling();
}

watch([statusFilter, serviceFilter], () => {
    void refreshAll();
});

onMounted(() => {
    void refreshAll();
    startPolling();
});

onUnmounted(() => {
    stopPolling();
});
</script>

<template>
    <AppShell
        :auto-refresh="autoRefresh"
        :loading="loading"
        :llm-driver="stats?.llm_driver"
        :llm-configured="stats?.llm_configured"
        :last-updated-at="lastUpdatedAt"
        @navigate-home="goDashboard"
        @toggle-auto-refresh="toggleAutoRefresh"
        @refresh="refreshAll"
        @open-llm-guide="llmModalVisible = true"
    >
        <EpisodesDashboardPage
            v-if="route.name === 'dashboard'"
            :episodes="episodes"
            :stats="stats"
            :loading="loading"
            :error="error"
            :status-filter="statusFilter"
            :service-filter="serviceFilter"
            @select-episode="goEpisode"
            @update:status-filter="statusFilter = $event"
            @update:service-filter="serviceFilter = $event"
            @open-setup-guide="llmModalVisible = true"
        />

        <EpisodeDetailPage
            v-else
            :episode-id="route.id"
            :episode-token-budget="stats?.episode_token_budget ?? 15000"
            :llm-configured="stats?.llm_configured"
            :refresh-tick="detailRefreshTick"
            @back="goDashboard"
            @resolved="refreshAll"
            @open-llm-guide="llmModalVisible = true"
        />

        <LlmIntegrationModal
            v-model:visible="llmModalVisible"
            :current-driver="stats?.llm_driver ?? null"
        />
    </AppShell>
</template>

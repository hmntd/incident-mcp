<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import {
    fetchAuthStatus,
    fetchEpisodes,
    fetchStats,
    loginWithToken,
    logoutAuth,
} from './api/triageApi';
import AuthGateCard from './components/organisms/AuthGateCard.vue';
import LlmIntegrationModal from './components/organisms/LlmIntegrationModal.vue';
import AppShell from './components/templates/AppShell.vue';
import { useRouter } from './composables/useRouter';
import EpisodeDetailPage from './pages/EpisodeDetailPage.vue';
import EpisodesDashboardPage from './pages/EpisodesDashboardPage.vue';
import type { AuthStatus, DashboardStats, EpisodeSummary, StatusFilter } from './types/triage';

const { route, goDashboard, goEpisode } = useRouter();

const episodes = ref<EpisodeSummary[]>([]);
const stats = ref<DashboardStats | null>(null);
const authStatus = ref<AuthStatus | null>(null);
const authLoading = ref(false);
const authError = ref<string | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);

const statusFilter = ref<StatusFilter>('all');
const serviceFilter = ref<string>('');
const autoRefresh = ref<boolean>(true);
const lastUpdatedAt = ref<string | null>(null);
const detailRefreshTick = ref<number>(0);
const llmModalVisible = ref<boolean>(false);

const requiresLogin = computed<boolean>(
    () => Boolean(authStatus.value?.auth_enabled && !authStatus.value?.authenticated),
);

let pollTimer: number | undefined;

async function refreshAll(): Promise<void> {
    if (requiresLogin.value) {
        return;
    }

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
        const msg = err instanceof Error ? err.message : 'Failed to fetch telemetry state';
        if (msg.toLowerCase().includes('unauthorized')) {
            authStatus.value = await fetchAuthStatus();
            stopPolling();
        } else {
            error.value = msg;
        }
    } finally {
        loading.value = false;
    }
}

async function handleLogin(token: string): Promise<void> {
    authLoading.value = true;
    authError.value = null;
    try {
        authStatus.value = await loginWithToken(token);
        await refreshAll();
        startPolling();
    } catch (err) {
        authError.value = err instanceof Error ? err.message : 'Authentication failed';
    } finally {
        authLoading.value = false;
    }
}

async function handleLogout(): Promise<void> {
    stopPolling();
    try {
        authStatus.value = await logoutAuth();
        episodes.value = [];
        stats.value = null;
    } catch {
        // ignore logout network glitches
    }
}

function startPolling(): void {
    stopPolling();
    if (autoRefresh.value && !requiresLogin.value) {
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

onMounted(async () => {
    try {
        authStatus.value = await fetchAuthStatus();
    } catch {
        authStatus.value = {
            auth_enabled: false,
            authenticated: true,
            method: 'open',
            identity: null,
            token_enabled: false,
            sso_enabled: false,
        };
    }

    if (!requiresLogin.value) {
        await refreshAll();
        startPolling();
    }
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
        :auth-enabled="authStatus?.auth_enabled"
        :authenticated="authStatus?.authenticated"
        :auth-method="authStatus?.method"
        :auth-identity="authStatus?.identity"
        @navigate-home="goDashboard"
        @toggle-auto-refresh="toggleAutoRefresh"
        @refresh="refreshAll"
        @open-llm-guide="llmModalVisible = true"
        @logout="handleLogout"
    >
        <AuthGateCard
            v-if="requiresLogin"
            :token-enabled="authStatus?.token_enabled ?? false"
            :sso-enabled="authStatus?.sso_enabled ?? false"
            :loading="authLoading"
            :error="authError"
            @submit-token="handleLogin"
        />

        <template v-else>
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
        </template>
    </AppShell>
</template>

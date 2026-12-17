<script setup lang="ts">
import Message from 'primevue/message';
import FilterBar from '../components/molecules/FilterBar.vue';
import EpisodesTable from '../components/organisms/EpisodesTable.vue';
import StatsStrip from '../components/organisms/StatsStrip.vue';
import type { DashboardStats, EpisodeSummary, StatusFilter } from '../types/triage';

defineProps<{
    episodes: EpisodeSummary[];
    stats: DashboardStats | null;
    loading: boolean;
    error: string | null;
    statusFilter: StatusFilter;
    serviceFilter: string;
}>();

const emit = defineEmits<{
    selectEpisode: [id: string];
    'update:statusFilter': [value: StatusFilter];
    'update:serviceFilter': [value: string];
    openSetupGuide: [];
}>();
</script>

<template>
    <div class="space-y-6">
        <StatsStrip :stats="stats" />

        <FilterBar :status-filter="statusFilter" :service-filter="serviceFilter" :services="stats?.services ?? []"
            @update:status-filter="emit('update:statusFilter', $event)"
            @update:service-filter="emit('update:serviceFilter', $event)" />

        <Message v-if="error" severity="error" :closable="false" class="font-mono text-xs">
            {{ error }}
        </Message>

        <EpisodesTable
            :episodes="episodes"
            :loading="loading"
            :episode-token-budget="stats?.episode_token_budget ?? 15000"
            :has-active-filters="statusFilter !== 'all' || serviceFilter !== ''"
            :llm-configured="stats?.llm_configured ?? false"
            @select-episode="emit('selectEpisode', $event)"
            @open-setup-guide="emit('openSetupGuide')"
        />
    </div>
</template>

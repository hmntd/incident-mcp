<script setup lang="ts">
import { computed } from 'vue';
import type { DashboardStats } from '../../types/triage';
import { formatTokens } from '../../utils/formatters';
import StatCard from '../molecules/StatCard.vue';

const props = defineProps<{
    stats: DashboardStats | null;
}>();

const activeCount = computed<number>(() => {
    if (!props.stats) {
        return 0;
    }
    return props.stats.open_count + props.stats.triaging_count;
});
</script>

<template>
    <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Active Incidents" :value="stats ? activeCount : '—'"
            :sublabel="stats ? `${stats.open_count} open · ${stats.triaging_count} triaging` : 'loading...'"
            icon="pi pi-bolt" :tone="activeCount > 0 ? 'danger' : 'default'" />
        <StatCard label="Verified Mitigations" :value="stats ? stats.verified_mitigations : '—'"
            :sublabel="stats ? `${stats.mitigated_count} mitigated · ${stats.resolved_count} resolved` : 'loading...'"
            icon="pi pi-shield" tone="success" />
        <StatCard label="Total Occurrences" :value="stats ? stats.total_occurrences.toLocaleString() : '—'"
            :sublabel="stats ? `${stats.total_episodes} episodes · ${stats.services.length} services` : 'loading...'"
            icon="pi pi-chart-line" />
        <StatCard label="LLM Token Spend" :value="stats ? formatTokens(stats.total_tokens_consumed) : '—'" :sublabel="stats
                ? `daily cap ${formatTokens(stats.daily_token_budget)} · ep ${formatTokens(stats.episode_token_budget)}`
                : 'loading...'
            " icon="pi pi-microchip" tone="warn" />
    </section>
</template>

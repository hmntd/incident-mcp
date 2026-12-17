<script setup lang="ts">
import Button from 'primevue/button';
import Card from 'primevue/card';
import ProgressBar from 'primevue/progressbar';
import { computed } from 'vue';
import type { EpisodeFull } from '../../types/triage';
import { formatIsoTime, formatRelativeTime, formatTokens } from '../../utils/formatters';
import MetricValue from '../atoms/MetricValue.vue';
import ServiceBadge from '../atoms/ServiceBadge.vue';
import StatusTag from '../atoms/StatusTag.vue';

const props = defineProps<{
    episode: EpisodeFull;
    episodeTokenBudget: number;
    resolving: boolean;
}>();

const emit = defineEmits<{
    resolve: [];
}>();

const tokenPercent = computed<number>(() => {
    if (props.episodeTokenBudget <= 0) {
        return 0;
    }
    return Math.min(100, Math.round((props.episode.tokens_consumed / props.episodeTokenBudget) * 100));
});
</script>

<template>
    <Card class="border border-zinc-800/90 bg-[#0A0A0A] shadow-none">
        <template #content>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <ServiceBadge :name="episode.service_name" />
                        <StatusTag :value="episode.status" kind="status" />
                        <span class="font-mono text-xs text-zinc-500">
                            fp:{{ episode.fingerprint }}
                        </span>
                    </div>
                    <h1 class="text-lg font-semibold text-white">
                        {{ episode.title }}
                    </h1>
                </div>

                <div class="flex flex-wrap items-center gap-5">
                    <div class="grid grid-cols-3 gap-5 font-mono text-xs">
                        <div>
                            <div class="text-[10px] uppercase tracking-wider text-zinc-500">Occurrences</div>
                            <div class="mt-0.5 text-base">
                                <MetricValue :value="episode.occurrence_count.toLocaleString()" />
                            </div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase tracking-wider text-zinc-500">Tokens</div>
                            <div class="mt-0.5 text-base text-white">
                                {{ formatTokens(episode.tokens_consumed) }}
                                <span class="text-xs font-normal text-zinc-500">
                                    / {{ formatTokens(episodeTokenBudget) }}
                                </span>
                            </div>
                            <ProgressBar :value="tokenPercent" :show-value="false" class="mt-1 h-1.5" />
                        </div>
                        <div>
                            <div class="text-[10px] uppercase tracking-wider text-zinc-500">Last Seen</div>
                            <div class="mt-0.5 text-sm text-zinc-200">
                                {{ formatRelativeTime(episode.last_seen_at) }}
                            </div>
                        </div>
                    </div>

                    <Button type="button" :label="episode.status === 'resolved' ? 'Resolved' : 'Mark Resolved'"
                        :icon="episode.status === 'resolved' ? 'pi pi-verified' : 'pi pi-check'" size="small"
                        :severity="episode.status === 'resolved' ? 'secondary' : 'success'"
                        :disabled="episode.status === 'resolved' || resolving" :loading="resolving"
                        class="font-mono text-xs" @click="emit('resolve')" />
                </div>
            </div>

            <div
                class="mt-4 flex flex-wrap gap-x-6 gap-y-1 border-t border-zinc-900 pt-3 font-mono text-[11px] text-zinc-500">
                <span>id: {{ episode.id }}</span>
                <span>first_seen: {{ formatIsoTime(episode.first_seen_at) }}</span>
                <span>last_seen: {{ formatIsoTime(episode.last_seen_at) }}</span>
            </div>
        </template>
    </Card>
</template>

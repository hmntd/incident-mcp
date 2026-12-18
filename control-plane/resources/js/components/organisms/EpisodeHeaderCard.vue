<script setup lang="ts">
import Button from 'primevue/button';
import Card from 'primevue/card';
import ProgressBar from 'primevue/progressbar';
import Tag from 'primevue/tag';
import { computed } from 'vue';
import type { EpisodeFull, SavedPostmortem } from '../../types/triage';
import { formatIsoTime, formatRelativeTime, formatTokens } from '../../utils/formatters';
import MetricValue from '../atoms/MetricValue.vue';
import ServiceBadge from '../atoms/ServiceBadge.vue';
import StatusTag from '../atoms/StatusTag.vue';

const props = defineProps<{
    episode: EpisodeFull;
    episodeTokenBudget: number;
    resolving: boolean;
    triaging?: boolean;
    llmConfigured?: boolean;
    savedPostmortem?: SavedPostmortem | null;
}>();

const emit = defineEmits<{
    openResolveModal: [];
    retriage: [];
    openLlmGuide: [];
}>();

const isTriaging = computed<boolean>(
    () => props.episode.status === 'triaging' || Boolean(props.triaging),
);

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
                        <Tag v-if="savedPostmortem"
                            :value="savedPostmortem.embedded ? 'POSTMORTEM · VECTOR' : 'POSTMORTEM · FTS'"
                            severity="success" icon="pi pi-bookmark" class="font-mono text-[10px]" />
                        <span class="font-mono text-xs text-zinc-500">
                            fp:{{ episode.fingerprint }}
                        </span>
                    </div>
                    <h1 class="text-lg font-semibold text-white">
                        {{ episode.title }}
                    </h1>
                </div>

                <div class="flex flex-wrap items-center gap-4">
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

                    <div class="flex flex-wrap items-center gap-2">
                        <template v-if="episode.status !== 'resolved'">
                            <Button v-if="llmConfigured" type="button"
                                :label="isTriaging ? 'Triaging...' : (episode.has_report ? 'Re-run Triage' : 'Run Triage')"
                                icon="pi pi-bolt" size="small" severity="info" outlined
                                :disabled="isTriaging || resolving" :loading="isTriaging" class="font-mono text-xs"
                                @click="emit('retriage')" />
                            <Button v-else type="button" label="Connect LLM to Triage" icon="pi pi-microchip-ai"
                                size="small" severity="warn" outlined class="font-mono text-xs"
                                @click="emit('openLlmGuide')" />
                        </template>

                        <Button v-if="episode.status !== 'resolved'" type="button" label="Resolve" icon="pi pi-check"
                            size="small" severity="success" :disabled="resolving" :loading="resolving"
                            class="font-mono text-xs" @click="emit('openResolveModal')" />
                        <Button v-else type="button" :label="savedPostmortem ? 'Edit Postmortem' : 'Save as Postmortem'"
                            :icon="savedPostmortem ? 'pi pi-pencil' : 'pi pi-bookmark'" size="small"
                            :severity="savedPostmortem ? 'secondary' : 'success'" outlined :disabled="resolving"
                            :loading="resolving" class="font-mono text-xs" @click="emit('openResolveModal')" />
                    </div>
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

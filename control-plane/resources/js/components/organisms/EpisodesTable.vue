<script setup lang="ts">
import Button from 'primevue/button';
import Column from 'primevue/column';
import DataTable, { type DataTableRowClickEvent } from 'primevue/datatable';
import Skeleton from 'primevue/skeleton';
import Tag from 'primevue/tag';
import {
    GIT_WEBHOOK_SNIPPET,
    OTLP_ENV_SNIPPET,
    SIMULATOR_CMD,
} from '../../constants/onboardingSnippets';
import type { EpisodeSummary } from '../../types/triage';
import { formatRelativeTime, formatTokens, shortSha } from '../../utils/formatters';
import CopyButton from '../atoms/CopyButton.vue';
import MetricValue from '../atoms/MetricValue.vue';
import ServiceBadge from '../atoms/ServiceBadge.vue';
import StatusTag from '../atoms/StatusTag.vue';
import OnboardingSnippetCard from '../molecules/OnboardingSnippetCard.vue';

defineProps<{
    episodes: EpisodeSummary[];
    loading: boolean;
    episodeTokenBudget: number;
    hasActiveFilters?: boolean;
    llmConfigured?: boolean;
}>();

const emit = defineEmits<{
    selectEpisode: [id: string];
    openSetupGuide: [];
}>();

function onRowClick(event: DataTableRowClickEvent): void {
    const data = event.data as EpisodeSummary | undefined;
    if (data?.id) {
        emit('selectEpisode', data.id);
    }
}
</script>

<template>
    <div class="overflow-hidden rounded-lg border border-zinc-800/90 bg-[#0A0A0A]">
        <div v-if="loading && episodes.length === 0" class="space-y-3 p-5">
            <Skeleton v-for="n in 4" :key="n" height="3rem" class="bg-zinc-900" />
        </div>

        <DataTable v-else :value="episodes" data-key="id" row-hover :pt="{
            table: { class: 'w-full' },
            bodyRow: { class: 'cursor-pointer' },
        }" @row-click="onRowClick">
            <template #empty>
                <div v-if="hasActiveFilters" class="px-6 py-12 text-center">
                    <p class="font-mono text-sm text-zinc-300">No incident episodes match this filter.</p>
                    <p class="mt-1 text-xs text-zinc-500">
                        Try clearing the status or service filter above to view all recorded episodes.
                    </p>
                </div>

                <div v-else class="space-y-4 px-5 py-7">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="text-left">
                            <p class="font-mono text-sm font-semibold text-zinc-100">
                                Ready for telemetry — no incidents recorded yet
                            </p>
                            <p class="mt-1 text-xs text-zinc-400">
                                Point any OpenTelemetry SDK at the ingestor, optionally send Git deploy diffs from CI, or run the built-in outage simulator.
                            </p>
                        </div>

                        <Button
                            type="button"
                            :label="llmConfigured ? 'Setup & Integrations' : 'Setup Guide · Connect LLM'"
                            icon="pi pi-sliders-h"
                            size="small"
                            :severity="llmConfigured ? 'secondary' : 'warn'"
                            outlined
                            class="font-mono text-xs"
                            @click="emit('openSetupGuide')"
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                        <OnboardingSnippetCard
                            title="1. Send OTLP Telemetry"
                            badge="gRPC :4317 · HTTP :4318"
                            badge-severity="info"
                            description="Export logs and traces via gRPC, http/protobuf, or http/json — ERROR/FATAL logs and >2000ms spans stream directly to ingest-mcp:"
                            :code="OTLP_ENV_SNIPPET"
                        />

                        <OnboardingSnippetCard
                            title="2. Report Git Commits"
                            badge="GitHub · GitLab · /api/webhooks/git"
                            badge-severity="secondary"
                            description="Connect native GitHub or GitLab push webhooks (with HMAC/token verification) or post CI diffs directly:"
                            :code="GIT_WEBHOOK_SNIPPET"
                        />
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-800/80 bg-zinc-950 px-3.5 py-2.5">
                        <div class="flex flex-wrap items-center gap-2 font-mono text-[11px] text-zinc-400">
                            <Tag value="SIMULATOR" severity="success" class="font-mono text-[10px]" />
                            <span>Want an instant end-to-end demo? Run from the repository root:</span>
                            <code class="rounded bg-black px-2 py-0.5 text-zinc-200">{{ SIMULATOR_CMD }}</code>
                        </div>
                        <CopyButton :text="SIMULATOR_CMD" label="Copy command" />
                    </div>
                </div>
            </template>

            <Column header="Service" class="w-40">
                <template #body="{ data }">
                    <ServiceBadge :name="data.service_name" />
                </template>
            </Column>

            <Column header="Episode">
                <template #body="{ data }">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-sm font-medium text-zinc-100">
                            {{ data.title }}
                        </span>
                        <Tag v-if="data.patch_verified" value="PATCH VERIFIED" severity="success" icon="pi pi-check"
                            class="font-mono text-[10px]" />
                    </div>
                    <div class="mt-1 font-mono text-[11px] text-zinc-500">
                        fp:{{ data.fingerprint }} · id:{{ shortSha(data.id) }}
                    </div>
                </template>
            </Column>

            <Column header="Status" class="w-36">
                <template #body="{ data }">
                    <StatusTag :value="data.status" kind="status" />
                </template>
            </Column>

            <Column header="Count" class="w-24 text-right">
                <template #body="{ data }">
                    <MetricValue :value="data.occurrence_count.toLocaleString()" class="text-sm" />
                </template>
            </Column>

            <Column header="Suspect" class="w-28">
                <template #body="{ data }">
                    <Tag v-if="data.suspected_commit" :value="shortSha(data.suspected_commit)" severity="warn"
                        class="font-mono text-[11px]" />
                    <span v-else class="font-mono text-xs text-zinc-600">—</span>
                </template>
            </Column>

            <Column header="Tokens" class="w-36 text-right">
                <template #body="{ data }">
                    <span class="font-mono text-xs text-zinc-300">
                        {{ formatTokens(data.tokens_consumed) }}
                        <span class="text-zinc-600">/ {{ formatTokens(episodeTokenBudget) }}</span>
                    </span>
                </template>
            </Column>

            <Column header="Last Seen" class="w-28 text-right">
                <template #body="{ data }">
                    <span class="font-mono text-xs text-zinc-400">
                        {{ formatRelativeTime(data.last_seen_at) }}
                    </span>
                </template>
            </Column>
        </DataTable>
    </div>
</template>

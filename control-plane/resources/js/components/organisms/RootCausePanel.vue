<script setup lang="ts">
import Button from 'primevue/button';
import Panel from 'primevue/panel';
import Tag from 'primevue/tag';
import type { RootCauseReport } from '../../types/triage';
import { formatIsoTime } from '../../utils/formatters';

defineProps<{
    report: RootCauseReport | null;
    llmConfigured?: boolean;
    canRetriage?: boolean;
    triaging?: boolean;
}>();

const emit = defineEmits<{
    openLlmGuide: [];
    retriage: [];
}>();
</script>

<template>
    <Panel class="border border-zinc-800/90 bg-[#0A0A0A]">
        <template #header>
            <div class="flex w-full items-center justify-between gap-2">
                <span class="font-mono text-xs font-semibold uppercase tracking-wider text-zinc-300">
                    Root-Cause Report
                </span>
                <Tag v-if="report?.confidence !== null && report?.confidence !== undefined"
                    :value="`confidence ${Math.round(report.confidence * 100)}%`" severity="info"
                    class="font-mono text-[11px]" />
            </div>
        </template>

        <div v-if="report" class="space-y-4 text-sm">
            <div>
                <div class="font-mono text-[11px] uppercase tracking-wider text-zinc-500">
                    Summary
                </div>
                <p class="mt-1 leading-relaxed text-zinc-100">
                    {{ report.summary }}
                </p>
            </div>

            <div>
                <div class="font-mono text-[11px] uppercase tracking-wider text-zinc-500">
                    Root Cause Analysis
                </div>
                <p class="mt-1 whitespace-pre-wrap leading-relaxed text-zinc-300">
                    {{ report.root_cause || '—' }}
                </p>
            </div>

            <div v-if="report.remediation_steps?.length">
                <div class="font-mono text-[11px] uppercase tracking-wider text-zinc-500">
                    Remediation Steps
                </div>
                <ol class="mt-2 list-decimal space-y-1.5 pl-5 text-zinc-300">
                    <li v-for="(step, idx) in report.remediation_steps" :key="idx">
                        {{ step }}
                    </li>
                </ol>
            </div>

            <div class="flex flex-wrap gap-3 border-t border-zinc-900 pt-3 font-mono text-[11px] text-zinc-500">
                <span v-if="report.driver">driver: {{ report.driver }}</span>
                <span v-if="report.model">model: {{ report.model }}</span>
                <span v-if="report.triaged_at">triaged: {{ formatIsoTime(report.triaged_at) }}</span>
            </div>
        </div>

        <div v-else class="space-y-3 py-8 text-center font-mono text-xs text-zinc-500">
            <p v-if="!llmConfigured">
                No LLM provider is integrated yet. Connect a local or cloud LLM to enable autonomous root-cause
                analysis.
            </p>
            <p v-else>
                Triage report pending. Ensure Laravel Horizon and your configured LLM driver are running.
            </p>
            <Button v-if="!llmConfigured" type="button" label="How to integrate an LLM" icon="pi pi-microchip-ai"
                size="small" severity="warn" outlined class="font-mono text-xs" @click="emit('openLlmGuide')" />
            <Button v-else-if="canRetriage" type="button" :label="triaging ? 'Triaging...' : 'Run Triage Now'"
                icon="pi pi-bolt" size="small" severity="info" outlined :loading="triaging" :disabled="triaging"
                class="font-mono text-xs" @click="emit('retriage')" />
        </div>
    </Panel>
</template>

<script setup lang="ts">
import Panel from 'primevue/panel';
import Tag from 'primevue/tag';
import type { RootCauseReport } from '../../types/triage';
import DiffViewer from '../molecules/DiffViewer.vue';

defineProps<{
    report: RootCauseReport | null;
}>();
</script>

<template>
    <Panel class="border border-zinc-800/90 bg-[#0A0A0A]">
        <template #header>
            <div class="flex w-full items-center justify-between gap-2">
                <span class="font-mono text-xs font-semibold uppercase tracking-wider text-zinc-300">
                    Mitigation Patch Preview
                </span>
                <Tag v-if="report?.verification"
                    :value="`${report.verification.status.toUpperCase()} · exit ${report.verification.exit_code}`"
                    :severity="report.verification.verified
                            ? 'success'
                            : report.verification.status === 'skipped'
                                ? 'secondary'
                                : 'danger'
                        " :icon="report.verification.verified ? 'pi pi-check-circle' : 'pi pi-info-circle'"
                    class="font-mono text-[11px]" />
            </div>
        </template>

        <div v-if="report?.suggested_patch" class="space-y-3">
            <DiffViewer :diff="report.suggested_patch" title="suggested_patch.diff" />

            <div v-if="report.verification" class="rounded border border-zinc-800/90 bg-black p-3 font-mono text-xs">
                <div v-if="report.verification.command" class="text-zinc-400">
                    $ {{ report.verification.command }}
                </div>
                <pre class="mt-2 max-h-40 overflow-auto whitespace-pre-wrap text-[11px] text-zinc-300">{{
                    report.verification.output || '(no output)' }}</pre>
            </div>
        </div>

        <div v-else class="py-8 text-center font-mono text-xs text-zinc-500">
            No automated code patch generated for this episode.
        </div>
    </Panel>
</template>

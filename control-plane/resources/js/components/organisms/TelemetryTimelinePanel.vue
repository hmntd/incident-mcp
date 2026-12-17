<script setup lang="ts">
import Panel from 'primevue/panel';
import { computed } from 'vue';
import type { TelemetryEventItem } from '../../types/triage';
import TelemetryRow from '../molecules/TelemetryRow.vue';

const props = defineProps<{
    telemetry: TelemetryEventItem[];
}>();

const primaryStackTrace = computed<string | null>(() => {
    for (const ev of props.telemetry) {
        if (ev.stack_trace && ev.stack_trace.trim() !== '') {
            return ev.stack_trace;
        }
    }
    return null;
});
</script>

<template>
    <Panel class="border border-zinc-800/90 bg-[#0A0A0A]">
        <template #header>
            <div class="flex w-full items-center justify-between gap-2">
                <span class="font-mono text-xs font-semibold uppercase tracking-wider text-zinc-300">
                    Stack Trace &amp; Telemetry Timeline
                </span>
                <span class="font-mono text-xs text-zinc-500">
                    latest {{ telemetry.length }} events
                </span>
            </div>
        </template>

        <div v-if="primaryStackTrace" class="mb-4">
            <div class="mb-1.5 font-mono text-[11px] uppercase tracking-wider text-zinc-500">
                Normalized Stack Trace
            </div>
            <pre
                class="overflow-x-auto rounded border border-zinc-800/90 bg-black p-3.5 font-mono text-xs leading-5 text-rose-300">
        {{ primaryStackTrace }}</pre>
        </div>

        <div v-if="telemetry.length" class="space-y-2">
            <TelemetryRow v-for="(ev, idx) in telemetry" :key="`${ev.trace_id}-${ev.span_id}-${idx}`" :event="ev" />
        </div>

        <div v-else class="py-8 text-center font-mono text-xs text-zinc-500">
            No raw telemetry events retained for this episode.
        </div>
    </Panel>
</template>

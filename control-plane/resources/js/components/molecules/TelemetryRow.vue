<script setup lang="ts">
import type { TelemetryEventItem } from '../../types/triage';
import { formatIsoTime, shortSha } from '../../utils/formatters';
import StatusTag from '../atoms/StatusTag.vue';

defineProps<{
    event: TelemetryEventItem;
}>();
</script>

<template>
    <div
        class="flex flex-col gap-1.5 rounded-lg border border-zinc-800/80 bg-black px-3.5 py-2.5 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex flex-wrap items-center gap-2.5">
            <StatusTag :value="event.severity" kind="severity" />
            <span class="font-mono text-xs text-zinc-200">
                {{ event.message }}
            </span>
        </div>

        <div class="flex flex-wrap items-center gap-3 font-mono text-[11px] text-zinc-500">
            <span v-if="event.duration_ms !== null" class="text-amber-300">
                {{ event.duration_ms.toFixed(1) }}ms
            </span>
            <span>trace:{{ shortSha(event.trace_id) }}</span>
            <span>span:{{ shortSha(event.span_id) }}</span>
            <span>{{ formatIsoTime(event.time) }}</span>
        </div>
    </div>
</template>

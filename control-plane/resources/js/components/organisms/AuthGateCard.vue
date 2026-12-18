<script setup lang="ts">
import Button from 'primevue/button';
import Card from 'primevue/card';
import InputText from 'primevue/inputtext';
import Message from 'primevue/message';
import Tag from 'primevue/tag';
import { ref } from 'vue';

defineProps<{
    tokenEnabled: boolean;
    ssoEnabled: boolean;
    loading: boolean;
    error: string | null;
}>();

const emit = defineEmits<{
    submitToken: [token: string];
}>();

const token = ref('');

function onSubmit(): void {
    const trimmed = token.value.trim();
    if (trimmed !== '') {
        emit('submitToken', trimmed);
    }
}
</script>

<template>
    <div class="mx-auto max-w-md py-16">
        <Card class="border border-zinc-800 bg-[#0A0A0A] shadow-none">
            <template #content>
                <div class="space-y-4">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <i class="pi pi-lock text-emerald-400" />
                            <h1 class="font-mono text-sm font-semibold text-white">
                                Control Plane Authentication Required
                            </h1>
                        </div>
                        <Tag value="PROTECTED" severity="warn" class="font-mono text-[10px]" />
                    </div>

                    <p class="text-xs leading-relaxed text-zinc-400">
                        Access to incident episodes, metrics, and Horizon is protected.
                        <span v-if="tokenEnabled">
                            Enter your <code class="font-mono text-zinc-200">CONTROL_PLANE_AUTH_TOKEN</code> to start an HttpOnly session.
                        </span>
                        <span v-else-if="ssoEnabled">
                            Sign in through your organization&apos;s SSO reverse proxy before accessing this workspace.
                        </span>
                    </p>

                    <Message v-if="error" severity="error" :closable="false" class="font-mono text-xs">
                        {{ error }}
                    </Message>

                    <form v-if="tokenEnabled" class="space-y-3" @submit.prevent="onSubmit">
                        <div class="space-y-1.5">
                            <label class="block font-mono text-[11px] uppercase tracking-wider text-zinc-400">
                                Bearer Access Token
                            </label>
                            <InputText
                                v-model="token"
                                type="password"
                                autocomplete="current-password"
                                placeholder="Paste CONTROL_PLANE_AUTH_TOKEN"
                                class="w-full border-zinc-800 bg-black font-mono text-xs text-zinc-100"
                            />
                        </div>

                        <Button
                            type="submit"
                            label="Unlock Dashboard"
                            icon="pi pi-sign-in"
                            severity="success"
                            size="small"
                            class="w-full font-mono text-xs"
                            :loading="loading"
                            :disabled="loading || token.trim() === ''"
                        />
                    </form>
                </div>
            </template>
        </Card>
    </div>
</template>

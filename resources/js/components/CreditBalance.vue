<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Coins } from '@lucide/vue';
import { computed } from 'vue';
import { formatUsd, formatUsdRounded } from '@/lib/money';
import { index as credits } from '@/routes/credits';

const page = usePage();
const balance = computed(() => page.props.credits);
</script>

<template>
    <Link
        v-if="balance"
        :href="credits()"
        class="flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm transition-colors hover:bg-accent"
        :title="`Available: ${formatUsd(balance.available_nanos)} · Held for running generations: ${formatUsd(balance.reserved_nanos)}`"
        data-test="credit-balance"
    >
        <Coins class="size-4 text-muted-foreground" />
        <span class="font-medium tabular-nums">{{
            formatUsdRounded(balance.available_nanos)
        }}</span>
        <span class="hidden text-muted-foreground sm:inline">available</span>
    </Link>
</template>

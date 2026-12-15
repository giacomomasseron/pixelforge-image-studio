<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import CreditController from '@/actions/App/Http/Controllers/CreditController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { formatUsd } from '@/lib/money';
import { index } from '@/routes/credits';
import type { LedgerEntry } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Credits', href: index() }],
    },
});

defineProps<{
    entries: LedgerEntry[];
    packs: number[];
}>();

const page = usePage();
const credits = computed(() => page.props.credits);

// Which pack is being bought, so only that button shows as busy and none can be double-clicked.
const buying = ref<number | null>(null);

const buy = (dollars: number) => {
    router.post(
        CreditController.store.url(),
        { dollars },
        {
            preserveScroll: true,
            onStart: () => (buying.value = dollars),
            onFinish: () => (buying.value = null),
        },
    );
};

const describe = (entry: LedgerEntry): string => {
    switch (entry.type) {
        case 'purchase':
            return 'Credits purchased';
        case 'welcome_bonus':
            return 'Welcome credits';
        default:
            return entry.prompt ?? 'Image generation';
    }
};

const formatDate = (iso: string): string =>
    new Date(iso).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
</script>

<template>
    <Head title="Credits" />

    <div class="mx-auto w-full max-w-4xl space-y-8 p-4 lg:p-6">
        <Heading
            title="Credits"
            description="Credits are US dollars. Each image costs what Pixelforge charges for it, plus 25%."
        />

        <div v-if="credits" class="grid gap-4 sm:grid-cols-3">
            <Card>
                <CardHeader>
                    <CardDescription>Available to spend</CardDescription>
                    <CardTitle
                        class="text-2xl tabular-nums"
                        data-test="available-credits"
                    >
                        {{ formatUsd(credits.available_nanos) }}
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Held for running images</CardDescription>
                    <CardTitle class="text-2xl tabular-nums">
                        {{ formatUsd(credits.reserved_nanos) }}
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Balance</CardDescription>
                    <CardTitle class="text-2xl tabular-nums">
                        {{ formatUsd(credits.balance_nanos) }}
                    </CardTitle>
                </CardHeader>
            </Card>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>Buy credits</CardTitle>
                <CardDescription>
                    This is a demo: no payment is taken, the credits are simply
                    added to your balance.
                </CardDescription>
            </CardHeader>
            <CardContent class="flex flex-wrap gap-3">
                <Button
                    v-for="dollars in packs"
                    :key="dollars"
                    variant="outline"
                    size="lg"
                    :disabled="buying !== null"
                    :data-test="`buy-${dollars}`"
                    @click="buy(dollars)"
                >
                    {{ buying === dollars ? 'Adding…' : `Buy $${dollars}.00` }}
                </Button>
            </CardContent>
        </Card>

        <Card>
            <CardHeader>
                <CardTitle>Activity</CardTitle>
                <CardDescription>
                    Your latest purchases and charges. Failed generations are
                    never charged, so they don't appear here.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <p
                    v-if="entries.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    Nothing yet.
                </p>
                <ul v-else class="divide-y">
                    <li
                        v-for="entry in entries"
                        :key="entry.id"
                        class="flex items-center justify-between gap-4 py-3 text-sm"
                    >
                        <div class="min-w-0">
                            <p class="truncate">{{ describe(entry) }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ formatDate(entry.created_at) }}
                            </p>
                        </div>
                        <span
                            class="shrink-0 font-medium tabular-nums"
                            :class="
                                entry.amount_nanos > 0
                                    ? 'text-green-600 dark:text-green-500'
                                    : ''
                            "
                        >
                            {{ entry.amount_nanos > 0 ? '+' : ''
                            }}{{ formatUsd(entry.amount_nanos) }}
                        </span>
                    </li>
                </ul>
            </CardContent>
        </Card>
    </div>
</template>

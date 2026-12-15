<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck } from '@lucide/vue';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatUsd } from '@/lib/money';
import { report as reportRoute } from '@/routes/admin';
import type { AdminReport } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin report', href: reportRoute() }],
    },
});

const props = defineProps<{
    report: AdminReport;
    errors: Record<string, string>;
}>();

const startDate = ref(props.report.start_date);
const endDate = ref(props.report.end_date);

const applyRange = () => {
    router.get(
        reportRoute.url(),
        { start_date: startDate.value, end_date: endDate.value },
        { preserveState: true, preserveScroll: true },
    );
};
</script>

<template>
    <Head title="Admin report" />

    <div class="mx-auto w-full max-w-6xl space-y-8 p-4 lg:p-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <Heading
                class="mb-0"
                title="Admin report"
                description="What users were charged, what Pixelforge charged us, and the difference. Days are UTC, by the time a generation completed, like Pixelforge's own usage report."
            />

            <form class="flex items-end gap-2" @submit.prevent="applyRange">
                <div class="grid gap-1">
                    <Label for="start_date">From</Label>
                    <Input id="start_date" v-model="startDate" type="date" />
                </div>
                <div class="grid gap-1">
                    <Label for="end_date">To</Label>
                    <Input id="end_date" v-model="endDate" type="date" />
                </div>
                <Button type="submit" variant="outline">Apply</Button>
            </form>
        </div>

        <Alert
            v-if="errors.start_date || errors.end_date"
            variant="destructive"
        >
            <CircleAlert />
            <AlertTitle>That range can't be shown</AlertTitle>
            <AlertDescription>{{
                errors.start_date ?? errors.end_date
            }}</AlertDescription>
        </Alert>

        <Alert v-if="!report.pixelforge_available">
            <CircleAlert />
            <AlertTitle>Pixelforge's usage report is unavailable</AlertTitle>
            <AlertDescription>
                The numbers below are our own records. They could not be
                compared with GET /v1/usage just now.
            </AlertDescription>
        </Alert>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Card>
                <CardHeader>
                    <CardDescription>Credit spend</CardDescription>
                    <CardTitle
                        class="text-xl tabular-nums"
                        data-test="total-spend"
                    >
                        {{ formatUsd(report.total.spend_nanos) }}
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Provider cost</CardDescription>
                    <CardTitle class="text-xl tabular-nums">
                        {{ formatUsd(report.total.provider_cost_nanos) }}
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Profit</CardDescription>
                    <CardTitle class="text-xl tabular-nums">
                        {{ formatUsd(report.total.profit_nanos) }}
                    </CardTitle>
                </CardHeader>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Billed by Pixelforge</CardDescription>
                    <CardTitle
                        class="flex items-center gap-2 text-xl tabular-nums"
                    >
                        <template
                            v-if="report.total.pixelforge_cost_nanos !== null"
                        >
                            {{ formatUsd(report.total.pixelforge_cost_nanos) }}
                            <CircleCheck
                                v-if="report.total.matches_pixelforge"
                                class="size-5 text-green-600"
                                aria-label="Matches our records"
                            />
                            <CircleAlert
                                v-else
                                class="size-5 text-destructive"
                                aria-label="Does not match our records"
                            />
                        </template>
                        <template v-else>—</template>
                    </CardTitle>
                </CardHeader>
            </Card>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>By day</CardTitle>
                <CardDescription>
                    Each day's provider cost is checked against what Pixelforge
                    reports for the same day.
                </CardDescription>
            </CardHeader>
            <CardContent class="overflow-x-auto">
                <p
                    v-if="report.days.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    No completed generations in this range.
                </p>
                <table v-else class="w-full text-sm tabular-nums">
                    <thead
                        class="border-b text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="py-2 pr-4 font-medium">Day / user</th>
                            <th class="px-4 py-2 text-right font-medium">
                                Images
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Credit spend
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Provider cost
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Profit
                            </th>
                            <th class="py-2 pl-4 text-right font-medium">
                                Pixelforge says
                            </th>
                        </tr>
                    </thead>
                    <tbody v-for="day in report.days" :key="day.date">
                        <tr class="border-b bg-muted/40 font-medium">
                            <td class="py-2 pr-4">{{ day.date }}</td>
                            <td class="px-4 py-2 text-right">
                                {{ day.generations }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(day.spend_nanos) }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(day.provider_cost_nanos) }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(day.profit_nanos) }}
                            </td>
                            <td class="py-2 pl-4 text-right">
                                <span
                                    v-if="day.pixelforge_cost_nanos !== null"
                                    class="inline-flex items-center gap-1.5"
                                    :class="{
                                        'text-destructive':
                                            !day.matches_pixelforge,
                                    }"
                                >
                                    {{ formatUsd(day.pixelforge_cost_nanos) }}
                                    <CircleCheck
                                        v-if="day.matches_pixelforge"
                                        class="size-4 text-green-600"
                                        aria-label="Matches"
                                    />
                                    <CircleAlert
                                        v-else
                                        class="size-4"
                                        aria-label="Does not match"
                                    />
                                </span>
                                <span v-else class="text-muted-foreground"
                                    >—</span
                                >
                            </td>
                        </tr>
                        <tr
                            v-for="user in day.users"
                            :key="user.user_id ?? 'deleted'"
                            class="border-b text-muted-foreground"
                        >
                            <td class="py-2 pr-4 pl-4">
                                {{ user.name }}
                                <span class="text-xs">{{ user.email }}</span>
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ user.generations }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(user.spend_nanos) }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(user.provider_cost_nanos) }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(user.profit_nanos) }}
                            </td>
                            <td></td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>

        <Card>
            <CardHeader>
                <CardTitle>By user</CardTitle>
                <CardDescription
                    >Totals for the whole range, biggest spenders
                    first.</CardDescription
                >
            </CardHeader>
            <CardContent class="overflow-x-auto">
                <p
                    v-if="report.users.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    No completed generations in this range.
                </p>
                <table v-else class="w-full text-sm tabular-nums">
                    <thead
                        class="border-b text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="py-2 pr-4 font-medium">User</th>
                            <th class="px-4 py-2 text-right font-medium">
                                Images
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Credit spend
                            </th>
                            <th class="px-4 py-2 text-right font-medium">
                                Provider cost
                            </th>
                            <th class="py-2 pl-4 text-right font-medium">
                                Profit
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="user in report.users"
                            :key="user.user_id ?? 'deleted'"
                            class="border-b last:border-0"
                        >
                            <td class="py-2 pr-4">
                                {{ user.name }}
                                <span class="text-xs text-muted-foreground">{{
                                    user.email
                                }}</span>
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ user.generations }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(user.spend_nanos) }}
                            </td>
                            <td class="px-4 py-2 text-right">
                                {{ formatUsd(user.provider_cost_nanos) }}
                            </td>
                            <td class="py-2 pl-4 text-right">
                                {{ formatUsd(user.profit_nanos) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </div>
</template>

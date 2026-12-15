<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Images } from '@lucide/vue';
import { ref, watch } from 'vue';
import GenerationCard from '@/components/generations/GenerationCard.vue';
import GenerationForm from '@/components/generations/GenerationForm.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/generations';
import type { Generation, GenerationOptions, GenerationPage } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Generate', href: index() }],
    },
});

const props = defineProps<{
    generations: GenerationPage;
    options: GenerationOptions;
}>();

// Live status: while anything is still running, quietly reload the history and the
// balance every couple of seconds. When everything has finished, stop asking.
const { start, stop } = usePoll(
    2500,
    { only: ['generations', 'credits'] },
    { autoStart: false },
);

watch(
    () => props.generations.has_in_flight,
    (running) => (running ? start() : stop()),
    { immediate: true },
);

const form = ref<InstanceType<typeof GenerationForm> | null>(null);

const tryAgain = (generation: Generation) => {
    form.value?.fill(generation);
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
</script>

<template>
    <Head title="Generate" />

    <div class="grid gap-8 p-4 lg:grid-cols-[minmax(0,24rem)_1fr] lg:p-6">
        <section class="lg:sticky lg:top-6 lg:self-start">
            <Heading
                title="Generate an image"
                description="Describe what you want to see. You'll see the cost before you submit."
            />
            <GenerationForm ref="form" :options="options" />
        </section>

        <section>
            <Heading
                title="Your generations"
                :description="
                    generations.total === 0
                        ? undefined
                        : `${generations.total.toLocaleString()} in total. Statuses update on their own.`
                "
            />

            <div
                v-if="generations.data.length === 0"
                class="flex flex-col items-center gap-3 rounded-xl border border-dashed p-12 text-center text-muted-foreground"
            >
                <Images class="size-8" />
                <p class="font-medium text-foreground">No generations yet</p>
                <p class="text-sm">
                    Write a prompt and your images will appear here, with what
                    each one cost.
                </p>
            </div>

            <div v-else class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-3">
                <GenerationCard
                    v-for="generation in generations.data"
                    :key="generation.id"
                    :generation="generation"
                    @retry="tryAgain"
                />
            </div>

            <nav
                v-if="generations.last_page > 1"
                class="mt-6 flex items-center justify-between"
                aria-label="Pagination"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="generations.current_page <= 1"
                    as-child
                >
                    <Link
                        :href="
                            index({
                                query: { page: generations.current_page - 1 },
                            })
                        "
                        :class="{
                            'pointer-events-none opacity-50':
                                generations.current_page <= 1,
                        }"
                    >
                        <ChevronLeft /> Newer
                    </Link>
                </Button>
                <span class="text-sm text-muted-foreground tabular-nums">
                    Page {{ generations.current_page }} of
                    {{ generations.last_page }}
                </span>
                <Button variant="outline" size="sm" as-child>
                    <Link
                        :href="
                            index({
                                query: { page: generations.current_page + 1 },
                            })
                        "
                        :class="{
                            'pointer-events-none opacity-50':
                                generations.current_page >=
                                generations.last_page,
                        }"
                    >
                        Older <ChevronRight />
                    </Link>
                </Button>
            </nav>
        </section>
    </div>
</template>

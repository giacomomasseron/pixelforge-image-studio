<script setup lang="ts">
import {
    CircleAlert,
    Clock,
    ImageOff,
    LoaderCircle,
    RotateCcw,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatUsd, formatUsdRounded } from '@/lib/money';
import type { Generation } from '@/types';

const props = defineProps<{
    generation: Generation;
}>();

defineEmits<{
    retry: [generation: Generation];
}>();

const status = computed(() => {
    switch (props.generation.status) {
        case 'queued':
            return { label: 'Queued', variant: 'secondary' as const };
        case 'processing':
            return { label: 'Processing', variant: 'default' as const };
        case 'succeeded':
            return { label: 'Succeeded', variant: 'outline' as const };
        default:
            return { label: 'Failed', variant: 'destructive' as const };
    }
});

const createdAt = computed(() =>
    new Date(props.generation.created_at).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }),
);

// Pixelforge's image URLs stop working after 24 hours.
const imageBroken = ref(false);
const showImage = computed(
    () => props.generation.image_url !== null && !imageBroken.value,
);
</script>

<template>
    <article
        class="flex flex-col overflow-hidden rounded-xl border bg-card"
        :data-test="`generation-${generation.status}`"
    >
        <div
            class="relative flex aspect-[4/3] items-center justify-center bg-muted/50"
        >
            <a
                v-if="showImage"
                :href="generation.image_url!"
                target="_blank"
                rel="noopener"
                class="size-full"
            >
                <img
                    :src="generation.image_url!"
                    :alt="generation.prompt"
                    class="size-full object-contain"
                    loading="lazy"
                    @error="imageBroken = true"
                />
            </a>

            <div
                v-else-if="generation.status === 'succeeded'"
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <ImageOff class="size-6" />
                <p>This image is no longer available.</p>
                <p class="text-xs">Pixelforge keeps images for 24 hours.</p>
            </div>

            <div
                v-else-if="generation.status === 'queued'"
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <Clock class="size-6" />
                <p class="font-medium text-foreground">Queued</p>
                <p class="text-xs">
                    {{
                        generation.waiting_for_provider
                            ? 'Waiting for a free slot at Pixelforge.'
                            : 'Accepted by Pixelforge, starting shortly.'
                    }}
                </p>
            </div>

            <div
                v-else-if="generation.status === 'processing'"
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <LoaderCircle class="size-6 animate-spin" />
                <p class="font-medium text-foreground">Generating…</p>
                <p class="text-xs">This usually takes under a minute.</p>
            </div>

            <div
                v-else
                class="flex flex-col items-center gap-2 p-4 text-center text-sm"
            >
                <CircleAlert class="size-6 text-destructive" />
                <p class="font-medium">
                    {{ generation.error_message ?? 'This generation failed.' }}
                </p>
                <p class="text-xs text-muted-foreground">
                    You were not charged.
                </p>
                <Button
                    variant="outline"
                    size="sm"
                    @click="$emit('retry', generation)"
                >
                    <RotateCcw /> Try again
                </Button>
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4">
            <div class="flex items-start justify-between gap-3">
                <p class="line-clamp-2 text-sm" :title="generation.prompt">
                    {{ generation.prompt }}
                </p>
                <Badge :variant="status.variant">{{ status.label }}</Badge>
            </div>

            <p class="text-xs text-muted-foreground">
                {{ generation.size.replace('x', ' × ') }} ·
                <span class="capitalize">{{ generation.quality }}</span>
                <template v-if="generation.reference_images.length > 0">
                    · {{ generation.reference_images.length }} reference
                    {{
                        generation.reference_images.length === 1
                            ? 'image'
                            : 'images'
                    }}
                </template>
                · {{ createdAt }}
            </p>

            <dl
                class="mt-auto grid grid-cols-2 gap-3 border-t pt-3 text-sm tabular-nums"
            >
                <div>
                    <dt class="text-xs text-muted-foreground">Estimated</dt>
                    <dd>
                        ~{{
                            formatUsdRounded(generation.estimated_price_nanos)
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-muted-foreground">Actual cost</dt>
                    <dd
                        v-if="generation.status === 'succeeded'"
                        class="font-medium"
                        data-test="actual-cost"
                    >
                        {{ formatUsd(generation.price_nanos ?? 0) }}
                    </dd>
                    <dd v-else-if="generation.status === 'failed'">
                        $0.00
                        <span class="text-xs text-muted-foreground"
                            >(not charged)</span
                        >
                    </dd>
                    <dd v-else class="text-muted-foreground">
                        Known when it finishes
                    </dd>
                </div>
            </dl>

            <p
                v-if="generation.tokens"
                class="text-xs text-muted-foreground tabular-nums"
            >
                Tokens used:
                {{ generation.tokens.input_text.toLocaleString() }} prompt ·
                <template v-if="generation.tokens.input_image > 0">
                    {{ generation.tokens.input_image.toLocaleString() }}
                    reference ·
                </template>
                {{ generation.tokens.output.toLocaleString() }} image ·
                {{ generation.tokens.reasoning.toLocaleString() }} reasoning
            </p>
            <p
                v-else-if="generation.status !== 'failed'"
                class="text-xs text-muted-foreground tabular-nums"
            >
                At most {{ formatUsdRounded(generation.max_price_nanos) }}, held
                from your credits until it finishes.
            </p>
        </div>
    </article>
</template>

<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import {
    CircleAlert,
    LoaderCircle,
    Plus,
    RectangleHorizontal,
    RectangleVertical,
    Sparkles,
    Square,
    X,
} from '@lucide/vue';
import { computed } from 'vue';
import GenerationController from '@/actions/App/Http/Controllers/GenerationController';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useCostEstimate } from '@/composables/useCostEstimate';
import { formatUsdRounded } from '@/lib/money';
import { index as credits } from '@/routes/credits';
import type { GenerationOptions, GenerationRequest } from '@/types';

const props = defineProps<{
    options: GenerationOptions;
}>();

const page = usePage();

const form = useForm<GenerationRequest>({
    prompt: '',
    size: props.options.sizes[0],
    quality: props.options.qualities[1] ?? props.options.qualities[0],
    reference_images: [],
});

const sizeChoices = computed(() =>
    props.options.sizes.map((size) => {
        const [width, height] = size.split('x').map(Number);

        return {
            value: size,
            label:
                width === height
                    ? 'Square'
                    : width > height
                      ? 'Landscape'
                      : 'Portrait',
            icon:
                width === height
                    ? Square
                    : width > height
                      ? RectangleHorizontal
                      : RectangleVertical,
        };
    }),
);

// Blank rows are just unfinished inputs: they are neither priced nor sent.
const referenceImages = computed(() =>
    form.reference_images.map((url) => url.trim()).filter((url) => url !== ''),
);

const { estimate, unavailable, invalid, loading } = useCostEstimate(() => ({
    prompt: form.prompt,
    size: form.size,
    quality: form.quality,
    reference_image_count: referenceImages.value.length,
}));

// The live balance (it changes as generations finish), not the one from the last estimate.
const availableNanos = computed(() => page.props.credits?.available_nanos ?? 0);

const canAfford = computed(
    () =>
        estimate.value === null ||
        estimate.value.max_price_nanos <= availableNanos.value,
);

const canSubmit = computed(
    () =>
        form.prompt.trim() !== '' &&
        estimate.value !== null &&
        !unavailable.value &&
        canAfford.value &&
        !form.processing,
);

// Bound rather than written inline: a "//" inside a template attribute trips up vue-tsc.
const referenceImagePlaceholder = 'https://example.com/style.png';

const referenceImageError = (index: number): string | undefined =>
    (form.errors as Record<string, string>)[`reference_images.${index}`];

const submit = () => {
    form.transform((data) => ({
        ...data,
        reference_images: referenceImages.value,
    })).post(GenerationController.store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset('prompt', 'reference_images'),
    });
};

// Lets the history hand a past request back to the form ("Try again").
const fill = (request: GenerationRequest) => {
    form.clearErrors();
    form.prompt = request.prompt;
    form.size = request.size;
    form.quality = request.quality;
    form.reference_images = [...request.reference_images];
};

defineExpose({ fill });
</script>

<template>
    <form class="space-y-5" @submit.prevent="submit">
        <div class="grid gap-2">
            <div class="flex items-baseline justify-between">
                <Label for="prompt">Prompt</Label>
                <span
                    class="text-xs text-muted-foreground tabular-nums"
                    :class="{
                        'text-destructive':
                            form.prompt.length > options.max_prompt_characters,
                    }"
                >
                    {{ form.prompt.length.toLocaleString() }} /
                    {{ options.max_prompt_characters.toLocaleString() }}
                </span>
            </div>
            <textarea
                id="prompt"
                v-model="form.prompt"
                rows="5"
                required
                placeholder="A lighthouse on a cliff at dawn, oil painting"
                class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 md:text-sm dark:bg-input/30"
                data-test="prompt"
            />
            <InputError :message="form.errors.prompt" />
        </div>

        <div class="grid gap-2">
            <Label>Size</Label>
            <div class="grid grid-cols-3 gap-2">
                <button
                    v-for="choice in sizeChoices"
                    :key="choice.value"
                    type="button"
                    class="flex flex-col items-center gap-1 rounded-md border px-2 py-2.5 text-xs transition-colors hover:bg-accent"
                    :class="
                        form.size === choice.value
                            ? 'border-primary bg-accent font-medium'
                            : 'text-muted-foreground'
                    "
                    :aria-pressed="form.size === choice.value"
                    @click="form.size = choice.value"
                >
                    <component :is="choice.icon" class="size-5" />
                    <span>{{ choice.label }}</span>
                    <span class="tabular-nums opacity-70">{{
                        choice.value.replace('x', ' × ')
                    }}</span>
                </button>
            </div>
            <InputError :message="form.errors.size" />
        </div>

        <div class="grid gap-2">
            <Label>Quality</Label>
            <div class="grid grid-cols-3 gap-2">
                <button
                    v-for="quality in options.qualities"
                    :key="quality"
                    type="button"
                    class="rounded-md border px-2 py-2 text-sm capitalize transition-colors hover:bg-accent"
                    :class="
                        form.quality === quality
                            ? 'border-primary bg-accent font-medium'
                            : 'text-muted-foreground'
                    "
                    :aria-pressed="form.quality === quality"
                    @click="form.quality = quality"
                >
                    {{ quality }}
                </button>
            </div>
            <p class="text-xs text-muted-foreground">
                Higher quality uses more tokens, so it costs more and takes
                longer.
            </p>
            <InputError :message="form.errors.quality" />
        </div>

        <div class="grid gap-2">
            <div class="flex items-baseline justify-between">
                <Label>Reference images</Label>
                <span class="text-xs text-muted-foreground">Optional</span>
            </div>
            <div
                v-for="(_, index) in form.reference_images"
                :key="index"
                class="grid gap-1"
            >
                <div class="flex gap-2">
                    <Input
                        v-model="form.reference_images[index]"
                        type="url"
                        :placeholder="referenceImagePlaceholder"
                        :aria-label="`Reference image URL ${index + 1}`"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="`Remove reference image ${index + 1}`"
                        @click="form.reference_images.splice(index, 1)"
                    >
                        <X />
                    </Button>
                </div>
                <InputError :message="referenceImageError(index)" />
            </div>
            <Button
                v-if="
                    form.reference_images.length < options.max_reference_images
                "
                type="button"
                variant="outline"
                size="sm"
                class="w-fit"
                @click="form.reference_images.push('')"
            >
                <Plus /> Add an image URL
            </Button>
            <p class="text-xs text-muted-foreground">
                Up to {{ options.max_reference_images }} image URLs to guide the
                style. Each one adds to the cost.
            </p>
            <InputError :message="form.errors.reference_images" />
        </div>

        <!-- What it will cost, before submitting. -->
        <div
            class="space-y-3 rounded-lg border bg-muted/40 p-4"
            aria-live="polite"
            data-test="cost-estimate"
        >
            <template v-if="estimate">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <p class="text-xs text-muted-foreground">
                            Estimated cost
                        </p>
                        <p
                            class="text-2xl font-semibold tabular-nums transition-opacity"
                            :class="{ 'opacity-50': loading }"
                        >
                            {{
                                formatUsdRounded(estimate.estimated_price_nanos)
                            }}
                        </p>
                    </div>
                    <p class="text-right text-xs text-muted-foreground">
                        between
                        <span class="tabular-nums">{{
                            formatUsdRounded(estimate.min_price_nanos)
                        }}</span>
                        and
                        <span class="tabular-nums">{{
                            formatUsdRounded(estimate.max_price_nanos)
                        }}</span>
                    </p>
                </div>

                <dl
                    class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-xs text-muted-foreground"
                >
                    <dt>Prompt</dt>
                    <dd class="text-right tabular-nums">
                        ~{{
                            estimate.tokens.input_text.expected.toLocaleString()
                        }}
                        tokens
                    </dd>
                    <template v-if="estimate.tokens.input_image > 0">
                        <dt>Reference images</dt>
                        <dd class="text-right tabular-nums">
                            {{ estimate.tokens.input_image.toLocaleString() }}
                            tokens
                        </dd>
                    </template>
                    <dt>Image</dt>
                    <dd class="text-right tabular-nums">
                        {{ estimate.tokens.output.toLocaleString() }} tokens
                    </dd>
                    <dt>Reasoning (varies per image)</dt>
                    <dd class="text-right tabular-nums">
                        {{ estimate.tokens.reasoning.min.toLocaleString() }}–{{
                            estimate.tokens.reasoning.max.toLocaleString()
                        }}
                        tokens
                    </dd>
                </dl>

                <p class="text-xs text-muted-foreground">
                    You pay the actual cost once the image is ready, and nothing
                    if it fails. Until then
                    <span class="tabular-nums">{{
                        formatUsdRounded(estimate.max_price_nanos)
                    }}</span>
                    is held from your credits.
                </p>
            </template>

            <p
                v-else-if="invalid"
                class="flex items-center gap-2 text-sm text-destructive"
                data-test="cost-estimate-invalid"
            >
                <CircleAlert class="size-4 shrink-0" />
                {{ invalid }}
            </p>

            <p
                v-else-if="unavailable"
                class="flex items-center gap-2 text-sm text-destructive"
            >
                <CircleAlert class="size-4 shrink-0" />
                Pricing is unavailable right now, so we can't quote this
                generation. Please try again in a moment.
            </p>

            <p
                v-else
                class="flex items-center gap-2 text-sm text-muted-foreground"
            >
                <LoaderCircle class="size-4 animate-spin" /> Working out the
                cost…
            </p>
        </div>

        <Alert v-if="estimate && !canAfford" variant="destructive">
            <CircleAlert />
            <AlertTitle>Not enough credits</AlertTitle>
            <AlertDescription>
                <p>
                    This could cost up to
                    {{ formatUsdRounded(estimate.max_price_nanos) }} and you
                    have {{ formatUsdRounded(availableNanos) }} available.
                </p>
                <Link :href="credits()" class="font-medium underline"
                    >Buy credits</Link
                >
            </AlertDescription>
        </Alert>

        <InputError
            :message="
                (form.errors as Record<string, string>).credits ??
                (form.errors as Record<string, string>).pricing
            "
        />

        <Button
            type="submit"
            class="w-full"
            size="lg"
            :disabled="!canSubmit"
            data-test="generate-button"
        >
            <LoaderCircle v-if="form.processing" class="animate-spin" />
            <Sparkles v-else />
            Generate
            <span v-if="estimate" class="opacity-70"
                >· ~{{ formatUsdRounded(estimate.estimated_price_nanos) }}</span
            >
        </Button>
    </form>
</template>

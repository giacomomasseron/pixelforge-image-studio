import { useHttp } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { estimate as estimateRoute } from '@/routes/generations';
import type { CostEstimate } from '@/types';

type EstimateInput = {
    prompt: string;
    size: string;
    quality: string;
    reference_image_count: number;
};

/**
 * Keeps a price estimate in step with the form, as the user types.
 *
 * The server does the maths (the same code that holds the credits on submit), so the
 * price shown here can never disagree with what the backend will do.
 */
export function useCostEstimate(input: () => EstimateInput) {
    const estimate = ref<CostEstimate | null>(null);
    const unavailable = ref(false);
    // Why these inputs can't be priced (a prompt that is too long, for example).
    const invalid = ref<string | null>(null);

    // A price is only ever shown for the inputs it was worked out for: when a request
    // fails, the previous estimate is dropped instead of being left on screen.
    const fail = (reason: { unavailable: boolean; invalid: string | null }) => {
        estimate.value = null;
        unavailable.value = reason.unavailable;
        invalid.value = reason.invalid;
    };

    const http = useHttp<EstimateInput, CostEstimate>(
        'post',
        estimateRoute.url(),
        input(),
    );

    const refresh = () => {
        // Only the latest keystroke matters.
        http.cancel();

        http.transform(() => input())
            .post(estimateRoute.url(), {
                onSuccess: (response) => {
                    estimate.value = response;
                    unavailable.value = false;
                    invalid.value = null;
                },
                // Validation errors (422) arrive here, not in onHttpException.
                onError: (errors) => {
                    fail({
                        unavailable: false,
                        invalid:
                            Object.values(errors)[0] ??
                            'This generation cannot be priced.',
                    });
                },
                onHttpException: () => {
                    fail({ unavailable: true, invalid: null });
                },
                onNetworkError: () => {
                    fail({ unavailable: true, invalid: null });
                },
            })
            .catch(() => {
                // Cancelled or failed: handled by the callbacks above.
            });
    };

    watch(input, useDebounceFn(refresh, 300), { deep: true });

    refresh();

    return {
        estimate,
        unavailable,
        invalid,
        loading: computed(() => http.processing),
        refresh,
    };
}

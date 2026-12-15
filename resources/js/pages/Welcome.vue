<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Coins, Images, Sparkles } from '@lucide/vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Button } from '@/components/ui/button';
import { login, register } from '@/routes';
import { index as generations } from '@/routes/generations';
</script>

<template>
    <Head title="AI image generation" />

    <div class="flex min-h-screen flex-col bg-background text-foreground">
        <header
            class="mx-auto flex w-full max-w-5xl items-center justify-between p-6"
        >
            <div class="flex items-center gap-2 font-semibold">
                <AppLogoIcon class="size-6 fill-current" />
                {{ $page.props.name }}
            </div>
            <nav class="flex items-center gap-2">
                <Button v-if="$page.props.auth.user" as-child>
                    <Link :href="generations()">Open the studio</Link>
                </Button>
                <template v-else>
                    <Button variant="ghost" as-child>
                        <Link :href="login()">Log in</Link>
                    </Button>
                    <Button as-child>
                        <Link :href="register()">Create an account</Link>
                    </Button>
                </template>
            </nav>
        </header>

        <main
            class="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center gap-12 p-6"
        >
            <div class="max-w-2xl space-y-4">
                <h1 class="text-4xl font-semibold tracking-tight sm:text-5xl">
                    Generate images, and know exactly what each one costs.
                </h1>
                <p class="text-lg text-muted-foreground">
                    Write a prompt, see the price before you submit, and pay
                    only for images that succeed.
                </p>
                <Button size="lg" as-child>
                    <Link
                        :href="
                            $page.props.auth.user ? generations() : register()
                        "
                    >
                        <Sparkles /> Start generating
                    </Link>
                </Button>
            </div>

            <div class="grid gap-6 sm:grid-cols-3">
                <div class="space-y-2">
                    <Sparkles class="size-5" />
                    <h2 class="font-medium">A price before you commit</h2>
                    <p class="text-sm text-muted-foreground">
                        Every prompt, size and quality is quoted up front, with
                        the least and the most it can cost.
                    </p>
                </div>
                <div class="space-y-2">
                    <Coins class="size-5" />
                    <h2 class="font-medium">Charged the actual cost</h2>
                    <p class="text-sm text-muted-foreground">
                        Once an image is ready you pay what it really used, to
                        the fraction of a cent. Failed generations are free.
                    </p>
                </div>
                <div class="space-y-2">
                    <Images class="size-5" />
                    <h2 class="font-medium">Live history</h2>
                    <p class="text-sm text-muted-foreground">
                        Watch each generation go from queued to done, next to
                        its estimated and actual cost.
                    </p>
                </div>
            </div>
        </main>
    </div>
</template>

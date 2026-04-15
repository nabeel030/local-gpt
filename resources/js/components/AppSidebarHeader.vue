<script setup lang="ts">
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { Moon, Sun } from 'lucide-vue-next';
import { computed } from 'vue';
import { useAppearance } from '@/composables/useAppearance';
import type { BreadcrumbItem } from '@/types';

const { appearance, resolvedAppearance, updateAppearance } = useAppearance();

const appearanceIcon = computed(() =>
    resolvedAppearance.value === 'dark' ? Sun : Moon,
);

const appearanceLabel = computed(() =>
    resolvedAppearance.value === 'dark'
        ? 'Switch to light mode'
        : 'Switch to dark mode',
);

const toggleAppearance = () => {
    const nextAppearance = appearance.value === 'dark' ? 'light' : 'dark';
    updateAppearance(nextAppearance);
};

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);
</script>

<template>
    <header
        class="flex h-16 shrink-0 items-center justify-between gap-2 border-b border-sidebar-border/70 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
    >
        <div class="flex items-center gap-2">
            <SidebarTrigger class="-ml-1" />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumbs :breadcrumbs="breadcrumbs" />
            </template>
        </div>

        <TooltipProvider :delay-duration="0">
            <Tooltip>
                <TooltipTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="group h-9 w-9 cursor-pointer"
                        type="button"
                        @click="toggleAppearance"
                    >
                        <component
                            :is="appearanceIcon"
                            class="size-5 opacity-80 group-hover:opacity-100"
                        />
                    </Button>
                </TooltipTrigger>
                <TooltipContent>
                    <p>{{ appearanceLabel }}</p>
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    </header>
</template>

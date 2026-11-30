<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { FolderKanban } from 'lucide-vue-next';

type PortalProject = {
    slug: string;
    name: string;
    color: string | null;
    target_date: string | null;
    progress: { total: number; completed: number };
};

defineProps<{
    client: { name: string };
    projects: PortalProject[];
}>();

function percent(p: PortalProject): number {
    return p.progress.total === 0
        ? 0
        : Math.round((p.progress.completed / p.progress.total) * 100);
}

function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString('es-ES', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}
</script>

<template>
    <Head title="Tus proyectos" />

    <h1 class="text-xl font-semibold">{{ client.name }}</h1>
    <p class="mt-1 text-[13.5px] text-muted-foreground">
        Sigue aquí el avance de tus proyectos y deja comentarios en cualquier
        tarea.
    </p>

    <div
        v-if="projects.length === 0"
        class="mt-8 rounded-lg border border-dashed border-border p-8 text-center text-[13.5px] text-muted-foreground"
    >
        Todavía no hay proyectos compartidos contigo.
    </div>

    <ul v-else class="mt-6 grid gap-3 sm:grid-cols-2">
        <li v-for="p in projects" :key="p.slug">
            <Link
                :href="`/portal/proyectos/${p.slug}`"
                class="block rounded-lg border border-border bg-card p-4 transition-colors hover:border-primary/40"
            >
                <div class="flex items-center gap-2">
                    <FolderKanban
                        class="size-4"
                        :style="{ color: p.color ?? undefined }"
                    />
                    <span class="text-[14px] font-medium">{{ p.name }}</span>
                </div>
                <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-muted">
                    <div
                        class="h-full rounded-full bg-primary"
                        :style="{ width: `${percent(p)}%` }"
                    />
                </div>
                <div
                    class="mt-2 flex justify-between text-[12px] text-muted-foreground"
                >
                    <span
                        >{{ p.progress.completed }} de
                        {{ p.progress.total }} tareas hechas</span
                    >
                    <span v-if="p.target_date"
                        >Entrega: {{ formatDate(p.target_date) }}</span
                    >
                </div>
            </Link>
        </li>
    </ul>
</template>

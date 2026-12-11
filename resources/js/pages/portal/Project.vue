<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Layers } from 'lucide-vue-next';
import MarkdownContent from '@/components/repo/MarkdownContent.vue';
import StatusIcon from '@/components/repo/StatusIcon.vue';
import { longDate } from '@/lib/utils';

type TaskSummary = {
    identifier: string;
    title: string;
    state: { name: string; type: string; color: string } | null;
};

defineProps<{
    project: {
        slug: string;
        name: string;
        description: string | null;
        target_date: string | null;
    };
    epics: Array<
        TaskSummary & {
            children: TaskSummary[];
            delivery: { date: string; done: boolean } | null;
        }
    >;
    tasks: TaskSummary[];
}>();

function done(children: TaskSummary[]): number {
    return children.filter((c) => c.state?.type === 'completed').length;
}
</script>

<template>
    <Head :title="project.name" />

    <Link
        href="/portal"
        class="inline-flex items-center gap-1 text-[12.5px] text-muted-foreground hover:text-foreground"
    >
        <ArrowLeft class="size-3.5" /> Tus proyectos
    </Link>
    <h1 class="mt-2 text-xl font-semibold">{{ project.name }}</h1>
    <p
        v-if="project.target_date"
        class="mt-1 text-[13.5px] text-muted-foreground"
    >
        Entrega del proyecto prevista para el
        {{ longDate(project.target_date) }}
    </p>
    <div v-if="project.description" class="mt-3 text-[14px]">
        <MarkdownContent :source="project.description" />
    </div>

    <h2
        class="mt-8 text-[12px] font-medium tracking-wide text-muted-foreground uppercase"
    >
        Backlog
    </h2>

    <div
        v-if="epics.length === 0 && tasks.length === 0"
        class="mt-3 rounded-lg border border-dashed border-border p-8 text-center text-[13.5px] text-muted-foreground"
    >
        Este proyecto todavía no tiene tareas.
    </div>

    <section
        v-for="epic in epics"
        :key="epic.identifier"
        class="mt-3 overflow-hidden rounded-lg border border-border bg-card"
    >
        <Link
            :href="`/portal/tareas/${epic.identifier}`"
            class="flex items-center gap-2 border-b border-border bg-muted/40 px-4 py-2.5 hover:bg-muted"
        >
            <Layers class="size-4 shrink-0 text-primary" />
            <span class="min-w-0">
                <span class="block text-[14px] font-medium">{{
                    epic.title
                }}</span>
                <span
                    v-if="epic.delivery"
                    class="block text-[13px]"
                    :class="
                        epic.delivery.done
                            ? 'text-success'
                            : 'text-muted-foreground'
                    "
                    >{{
                        epic.delivery.done
                            ? 'Terminado el'
                            : 'Entrega prevista para el'
                    }}
                    {{ longDate(epic.delivery.date) }}</span
                >
            </span>
            <span class="ml-auto shrink-0 text-[12px] text-muted-foreground"
                >{{ done(epic.children) }} / {{ epic.children.length }}</span
            >
        </Link>
        <ul>
            <li v-for="t in epic.children" :key="t.identifier">
                <Link
                    :href="`/portal/tareas/${t.identifier}`"
                    class="flex items-center gap-2.5 px-4 py-2 text-[13.5px] hover:bg-accent"
                >
                    <StatusIcon
                        :type="t.state?.type"
                        :color="t.state?.color"
                        :title="t.state?.name"
                    />
                    <span class="truncate">{{ t.title }}</span>
                    <span class="ml-auto text-[12px] text-muted-foreground">{{
                        t.state?.name
                    }}</span>
                </Link>
            </li>
        </ul>
    </section>

    <section
        v-if="tasks.length"
        class="mt-3 overflow-hidden rounded-lg border border-border bg-card"
    >
        <div
            v-if="epics.length"
            class="border-b border-border bg-muted/40 px-4 py-2.5 text-[13px] text-muted-foreground"
        >
            Otras tareas
        </div>
        <ul>
            <li v-for="t in tasks" :key="t.identifier">
                <Link
                    :href="`/portal/tareas/${t.identifier}`"
                    class="flex items-center gap-2.5 px-4 py-2 text-[13.5px] hover:bg-accent"
                >
                    <StatusIcon
                        :type="t.state?.type"
                        :color="t.state?.color"
                        :title="t.state?.name"
                    />
                    <span class="truncate">{{ t.title }}</span>
                    <span class="ml-auto text-[12px] text-muted-foreground">{{
                        t.state?.name
                    }}</span>
                </Link>
            </li>
        </ul>
    </section>
</template>

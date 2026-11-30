<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft } from 'lucide-vue-next';
import MarkdownContent from '@/components/repo/MarkdownContent.vue';
import StatusIcon from '@/components/repo/StatusIcon.vue';
import { relativeTime } from '@/lib/utils';

type PortalComment = {
    id: number;
    body: string;
    author: string;
    is_mine: boolean;
    from_client: boolean;
    created_at: string | null;
};

const props = defineProps<{
    task: {
        identifier: string;
        title: string;
        description: string | null;
        state: { name: string; type: string; color: string } | null;
        epic: { identifier: string; title: string } | null;
        project: { slug: string; name: string } | null;
    };
    comments: PortalComment[];
}>();

const form = useForm({ body: '' });

function submit(): void {
    form.post(`/portal/tareas/${props.task.identifier}/comentarios`, {
        preserveScroll: true,
        onSuccess: () => form.reset('body'),
    });
}
</script>

<template>
    <Head :title="task.title" />

    <Link
        v-if="task.project"
        :href="`/portal/proyectos/${task.project.slug}`"
        class="inline-flex items-center gap-1 text-[12.5px] text-muted-foreground hover:text-foreground"
    >
        <ArrowLeft class="size-3.5" /> {{ task.project.name }}
    </Link>

    <div
        class="mt-2 flex items-center gap-2 text-[12.5px] text-muted-foreground"
    >
        <span class="font-mono">{{ task.identifier }}</span>
        <template v-if="task.epic">
            <span>·</span>
            <Link
                :href="`/portal/tareas/${task.epic.identifier}`"
                class="hover:text-foreground"
                >{{ task.epic.title }}</Link
            >
        </template>
    </div>
    <h1 class="mt-1 text-xl font-semibold">{{ task.title }}</h1>
    <div
        v-if="task.state"
        class="mt-2 inline-flex items-center gap-1.5 rounded-md border border-border px-2 py-0.5 text-[12.5px]"
    >
        <StatusIcon :type="task.state.type" :color="task.state.color" />
        {{ task.state.name }}
    </div>

    <div v-if="task.description" class="mt-6">
        <MarkdownContent :source="task.description" />
    </div>

    <h2
        class="mt-10 text-[12px] font-medium tracking-wide text-muted-foreground uppercase"
    >
        Comentarios
    </h2>

    <ul class="mt-3 space-y-3">
        <li
            v-for="c in comments"
            :key="c.id"
            class="rounded-lg border p-3"
            :class="
                c.from_client
                    ? 'border-border bg-card'
                    : 'border-primary/25 bg-primary/5'
            "
        >
            <div class="flex items-center gap-2 text-[12.5px]">
                <span class="font-medium">{{
                    c.is_mine ? 'Tú' : c.author
                }}</span>
                <span v-if="!c.from_client" class="text-primary">· equipo</span>
                <span
                    v-if="c.created_at"
                    class="ml-auto text-muted-foreground"
                    >{{ relativeTime(c.created_at) }}</span
                >
            </div>
            <div class="mt-1.5 text-[14px]">
                <MarkdownContent :source="c.body" />
            </div>
        </li>
        <li
            v-if="comments.length === 0"
            class="text-[13.5px] text-muted-foreground"
        >
            Aún no hay comentarios. Si tienes dudas sobre esta tarea, escríbelas
            aquí.
        </li>
    </ul>

    <form class="mt-4" @submit.prevent="submit">
        <label for="portal-comment" class="sr-only">Tu comentario</label>
        <textarea
            id="portal-comment"
            v-model="form.body"
            rows="3"
            placeholder="Escribe un comentario…"
            class="w-full rounded-lg border border-input bg-card px-3 py-2 text-[14px] outline-none focus:ring-2 focus:ring-ring/40"
        />
        <p v-if="form.errors.body" class="mt-1 text-[12.5px] text-destructive">
            {{ form.errors.body }}
        </p>
        <div class="mt-2 flex justify-end">
            <button
                type="submit"
                :disabled="form.processing || form.body.trim() === ''"
                class="rounded-md bg-primary px-3 py-1.5 text-[13px] font-medium text-primary-foreground transition-colors hover:bg-primary/90 disabled:opacity-50"
            >
                Enviar comentario
            </button>
        </div>
    </form>
</template>

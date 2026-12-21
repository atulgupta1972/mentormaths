<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    cases: { type: Array, default: () => [] },
    chapter_id: { type: [Number, String, null], default: null },
});

const groups = computed(() => {
    const map = {};
    props.cases.forEach((item) => {
        const key = `${item.class_label || 'Class'} · ${item.chapter_label || 'Word problems'}`;
        map[key] ??= [];
        map[key].push(item);
    });

    return Object.entries(map).map(([label, items]) => ({ label, items }));
});
</script>

<template>
    <Head title="MMWP — Word problems" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold text-gray-800">MMWP — Word problems</h2>
        </template>

        <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
            <p class="text-sm text-slate-600">
                Each case is a school-style word problem for your class chapter. Read the story, then fill every blank on the same screen.
            </p>
            <p v-if="chapter_id" class="text-sm font-semibold text-teal-900">
                Showing word problems for this chapter.
                <Link :href="route('student.mmwp.catalog')" class="ml-2 font-semibold text-teal-800 hover:underline">Show all chapters</Link>
            </p>

            <p
                v-if="!cases.length"
                class="rounded-lg bg-white px-4 py-8 text-center text-sm text-slate-500 shadow-sm ring-1 ring-gray-200"
            >
                No word problems for this class chapter yet.
            </p>

            <section
                v-for="group in groups"
                :key="group.label"
                class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200"
            >
                <div class="border-b border-slate-100 bg-slate-50 px-4 py-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        {{ group.label }}
                    </h3>
                </div>
                <ul class="divide-y divide-slate-100">
                    <li
                        v-for="item in group.items"
                        :key="item.id"
                        class="flex flex-wrap items-start justify-between gap-3 px-4 py-3"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-semibold uppercase tracking-wide text-teal-800">
                                {{ item.topic || 'Case study' }} · {{ item.difficulty }} · {{ item.parts_count }} blanks
                            </p>
                            <p class="mt-0.5 text-base font-semibold text-slate-900">{{ item.title }}</p>
                            <p class="mt-1 line-clamp-2 text-sm text-slate-600">{{ item.stem }}</p>
                        </div>
                        <Link
                            :href="item.open_url"
                            class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800"
                        >
                            Open
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    sets: { type: Array, default: () => [] },
    chapter_id: { type: [Number, String, null], default: null },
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
                A chapter can have several word-problem tests. Each screen shows one word problem with all its parts, as in the exam. A wrong part stays open until it is correct, or tap Need help to skip it.
            </p>
            <p v-if="chapter_id" class="text-sm font-semibold text-teal-900">
                Showing the word-problem set for this chapter.
                <Link :href="route('student.mmwp.catalog')" class="ml-2 font-semibold text-teal-800 hover:underline">Show all chapters</Link>
            </p>

            <p
                v-if="!sets.length"
                class="rounded-lg bg-white px-4 py-8 text-center text-sm text-slate-500 shadow-sm ring-1 ring-gray-200"
            >
                No word-problem sets for this class yet.
            </p>

            <section
                v-else
                class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200"
            >
                <div class="border-b border-slate-100 bg-slate-50 px-4 py-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        Chapter sets
                    </h3>
                </div>
                <ul class="divide-y divide-slate-100">
                    <li
                        v-for="item in sets"
                        :key="`${item.chapter_id}-${item.test_number}`"
                        class="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-semibold uppercase tracking-wide text-teal-800">
                                {{ [item.board_label, item.class_label].filter(Boolean).join(' · ') }}
                            </p>
                            <p class="mt-0.5 text-base font-semibold text-slate-900">{{ item.chapter_label }}</p>
                            <p class="mt-1 text-sm text-slate-600">
                                Test {{ item.test_number }} · {{ item.case_count }} case{{ item.case_count === 1 ? '' : 's' }} · {{ item.blank_count }} blank{{ item.blank_count === 1 ? '' : 's' }}
                                <span v-if="item.set_code"> · {{ item.set_code }}</span>
                            </p>
                        </div>
                        <Link
                            :href="item.open_url"
                            class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800"
                        >
                            Open set
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

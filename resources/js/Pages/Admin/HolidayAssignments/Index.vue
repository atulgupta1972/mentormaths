<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatDateTime } from '@/utils/dates';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    campaigns: { type: Array, default: () => [] },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success);
const flashWarning = computed(() => page.props.flash?.warning);
</script>

<template>
    <Head title="Holiday assignments" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">Holiday assignments</h2>
                    <p class="text-sm text-gray-500">
                        Assign chapter practice / tests with a target date and WhatsApp to parents.
                    </p>
                </div>
                <Link :href="route('admin.holiday-assignments.create')">
                    <PrimaryButton type="button">New HA</PrimaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900"
                >
                    {{ flashSuccess }}
                </div>

                <div
                    v-if="flashWarning"
                    class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950"
                >
                    {{ flashWarning }}
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow ring-1 ring-gray-200">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="px-4 py-3">Code</th>
                                <th class="px-4 py-3">Class</th>
                                <th class="px-4 py-3">Chapter</th>
                                <th class="px-4 py-3">Students</th>
                                <th class="px-4 py-3">Announced</th>
                                <th class="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="row in campaigns" :key="row.id" class="hover:bg-gray-50">
                                <td class="px-4 py-3 font-medium text-gray-900">{{ row.code }}</td>
                                <td class="px-4 py-3 text-gray-700">
                                    {{ row.grade_name }}
                                    <span v-if="row.board_code" class="text-gray-500">· {{ row.board_code }}</span>
                                </td>
                                <td class="px-4 py-3 text-gray-700">{{ row.chapter_name ?? '—' }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ row.recipients_count }}</td>
                                <td class="px-4 py-3 text-gray-600">{{ formatDateTime(row.announced_at) }}</td>
                                <td class="px-4 py-3 text-right">
                                    <Link
                                        :href="route('admin.holiday-assignments.show', row.id)"
                                        class="text-indigo-600 hover:text-indigo-800"
                                    >
                                        View
                                    </Link>
                                </td>
                            </tr>
                            <tr v-if="!campaigns.length">
                                <td colspan="6" class="px-4 py-10 text-center text-gray-500">
                                    No holiday assignments yet.
                                    <Link :href="route('admin.holiday-assignments.create')" class="text-indigo-600">
                                        Create HA-01
                                    </Link>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
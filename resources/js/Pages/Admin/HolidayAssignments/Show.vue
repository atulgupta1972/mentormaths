<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatDateTime } from '@/utils/dates';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    campaign: { type: Object, required: true },
});
</script>

<template>
    <Head :title="`Holiday assignment ${campaign.code}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">{{ campaign.code }}</h2>
                    <p class="text-sm text-gray-500">
                        {{ campaign.grade_name }}
                        <span v-if="campaign.board_code">· {{ campaign.board_code }}</span>
                        <span v-if="campaign.chapter_name"> · {{ campaign.chapter_name }}</span>
                    </p>
                </div>
                <Link :href="route('admin.holiday-assignments.index')" class="text-sm text-indigo-600 hover:text-indigo-800">
                    Back to list
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div class="rounded-lg bg-white p-6 shadow ring-1 ring-gray-200">
                    <h3 class="text-sm font-semibold text-gray-800">Included sets</h3>
                    <ul class="mt-2 list-inside list-disc text-sm text-gray-700">
                        <li v-for="(ws, index) in campaign.worksheets" :key="index">
                            {{ ws.set_code }} — {{ ws.question_count }} questions
                        </li>
                    </ul>
                    <p v-if="campaign.notes" class="mt-4 text-sm text-gray-600">{{ campaign.notes }}</p>
                    <p class="mt-2 text-xs text-gray-500">Announced {{ formatDateTime(campaign.announced_at) }}</p>
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow ring-1 ring-gray-200">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="px-4 py-3">Student</th>
                                <th class="px-4 py-3">Due</th>
                                <th class="px-4 py-3">Progress</th>
                                <th class="px-4 py-3">Last reminder</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="(row, index) in campaign.recipients" :key="index">
                                <td class="px-4 py-3 font-medium text-gray-900">{{ row.student_name }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ row.due_date }}</td>
                                <td class="px-4 py-3 text-gray-700">
                                    <ul class="space-y-1 text-xs">
                                        <li v-for="(item, idx) in row.items" :key="idx">
                                            <span v-if="item.completed_at" class="text-emerald-700">
                                                ✓ {{ item.set_code }} — done {{ formatDateTime(item.completed_at) }}
                                            </span>
                                            <span v-else class="text-amber-800">
                                                ○ {{ item.set_code }} — pending (due {{ row.due_date }})
                                            </span>
                                        </li>
                                    </ul>
                                </td>
                                <td class="px-4 py-3 text-gray-600">{{ formatDateTime(row.last_reminder_at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    cases: { type: Array, default: () => [] },
    coverage: { type: Array, default: () => [] },
    chapters: { type: Array, default: () => [] },
    selectedChapterId: { type: [Number, String, null], default: null },
    chapter: { type: Object, default: null },
    cursorPrompt: { type: String, default: null },
    targetCount: { type: [Number, String], default: 5 },
    focus: { type: String, default: '' },
    pageError: { type: String, default: null },
});

const page = usePage();
const chapterId = ref(props.selectedChapterId ? String(props.selectedChapterId) : '');
const total = ref(Number(props.targetCount) || 5);
const focus = ref(props.focus || '');
const jsonInput = ref('');
const copied = ref(false);

const promptForm = useForm({
    syllabus_chapter_id: props.selectedChapterId || '',
    total: Number(props.targetCount) || 5,
    focus: props.focus || '',
});

const saveForm = useForm({
    syllabus_chapter_id: props.selectedChapterId || '',
    json: '',
});

const generatePrompt = () => {
    if (!chapterId.value) {
        return;
    }
    promptForm.syllabus_chapter_id = chapterId.value;
    promptForm.total = total.value;
    promptForm.focus = focus.value;
    promptForm.post(route('admin.mmwp.prompt'));
};

const copyPrompt = async () => {
    if (!props.cursorPrompt) {
        return;
    }
    await navigator.clipboard.writeText(props.cursorPrompt);
    copied.value = true;
    window.setTimeout(() => {
        copied.value = false;
    }, 1500);
};

const saveCases = () => {
    if (!chapterId.value) {
        return;
    }
    saveForm.syllabus_chapter_id = chapterId.value;
    saveForm.json = jsonInput.value;
    saveForm.post(route('admin.mmwp.store'));
};

const openChapterBank = (row) => {
    if (!row?.syllabus_chapter_id) {
        return;
    }
    router.get(route('admin.mmwp.index', { syllabus_chapter_id: row.syllabus_chapter_id }));
};

watch(() => props.selectedChapterId, (id) => {
    chapterId.value = id ? String(id) : '';
});

const onChapterChange = () => {
    router.get(route('admin.mmwp.index'), chapterId.value ? { syllabus_chapter_id: chapterId.value } : {}, {
        preserveScroll: true,
    });
};

const grouped = computed(() => props.cases);
</script>

<template>
    <Head title="MMWP question bank" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800">MMWP — MentorMaths Word Problems</h2>
                <p class="mt-1 text-sm text-gray-600">
                    School-style case studies. Generate a prompt, paste the JSON, then students fill every blank on one screen.
                </p>
            </div>
        </template>

        <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
            <p
                v-if="page.props.flash?.success"
                class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900"
            >
                {{ page.props.flash.success }}
            </p>
            <p
                v-if="page.props.flash?.error || pageError"
                class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900"
            >
                {{ page.props.flash?.error || pageError }}
            </p>

            <section class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <div class="border-b border-slate-100 bg-slate-50 px-4 py-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        Coverage · classes and chapters generated
                    </h3>
                </div>
                <p v-if="!coverage.length" class="px-4 py-4 text-sm text-slate-500">
                    No MMWP cases yet.
                </p>
                <ul v-else class="divide-y divide-slate-100">
                    <li
                        v-for="row in coverage"
                        :key="`${row.class_label}-${row.chapter_label}-${row.syllabus_chapter_id || 'none'}`"
                        class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5"
                    >
                        <div>
                            <p class="text-sm font-semibold text-slate-900">
                                {{ row.class_label }} · {{ row.chapter_label }}
                            </p>
                            <p class="text-xs text-slate-500">
                                {{ row.cases_count }} case{{ row.cases_count === 1 ? '' : 's' }}
                                · {{ row.linked ? 'Linked to chapter' : 'Not linked to a syllabus chapter yet' }}
                            </p>
                        </div>
                        <button
                            v-if="row.linked"
                            type="button"
                            class="text-sm font-semibold text-teal-800 hover:underline"
                            @click="openChapterBank(row)"
                        >
                            Open chapter
                        </button>
                    </li>
                </ul>
            </section>

            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">1. Make the AI prompt</h3>
                <p v-if="chapter" class="mt-1 text-sm font-semibold text-teal-900">
                    Saving against {{ chapter.label }}
                </p>
                <div class="mt-3 grid gap-3 sm:grid-cols-3">
                    <div class="sm:col-span-2">
                        <InputLabel value="Class and chapter (required)" />
                        <select v-model="chapterId" class="mt-1 w-full rounded-md border-slate-300 text-sm" @change="onChapterChange">
                            <option value="">Choose class and chapter</option>
                            <option v-for="item in chapters" :key="item.id" :value="String(item.id)">{{ item.label }}</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">
                            The saved class comes from this chapter. Choose the class and chapter before generating or saving.
                        </p>
                    </div>
                    <div>
                        <InputLabel value="Number of cases" />
                        <input v-model.number="total" type="number" min="1" max="12" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                    </div>
                    <div class="sm:col-span-3">
                        <InputLabel value="Focus (optional)" />
                        <input
                            v-model="focus"
                            type="text"
                            class="mt-1 w-full rounded-md border-slate-300 text-sm"
                            placeholder="e.g. LCM case studies like school Section E; costume rental with x"
                        >
                    </div>
                </div>
                <PrimaryButton class="mt-3" :disabled="promptForm.processing || !chapterId" @click="generatePrompt">
                    Generate prompt
                </PrimaryButton>

                <div v-if="cursorPrompt" class="mt-4">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-semibold text-slate-700">Copy this into the AI, then paste the JSON below.</p>
                        <button type="button" class="text-sm font-semibold text-teal-800 hover:underline" @click="copyPrompt">
                            {{ copied ? 'Copied' : 'Copy prompt' }}
                        </button>
                    </div>
                    <textarea
                        :value="cursorPrompt"
                        readonly
                        rows="12"
                        class="mt-2 w-full rounded-md border-slate-300 font-mono text-xs"
                    />
                </div>
            </section>

            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">2. Import the JSON bank</h3>
                <textarea
                    v-model="jsonInput"
                    rows="10"
                    class="mt-3 w-full rounded-md border-slate-300 font-mono text-xs"
                    placeholder='{ "cases": [ ... ] }'
                />
                <PrimaryButton class="mt-3" :disabled="saveForm.processing || !jsonInput.trim() || !chapterId" @click="saveCases">
                    Save cases to this chapter
                </PrimaryButton>
            </section>

            <section class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <div class="border-b border-slate-100 bg-slate-50 px-4 py-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        Bank · {{ grouped.length }} case{{ grouped.length === 1 ? '' : 's' }}
                    </h3>
                </div>
                <ul class="divide-y divide-slate-100">
                    <li
                        v-for="item in grouped"
                        :key="item.id"
                        class="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
                    >
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-teal-800">
                                {{ item.class_label || 'All classes' }} · {{ item.chapter_label }} · {{ item.difficulty }}
                            </p>
                            <p class="font-semibold text-slate-900">{{ item.title }}</p>
                            <p class="text-sm text-slate-500">{{ item.parts_count }} blanks · {{ item.status }}</p>
                        </div>
                        <Link
                            :href="item.play_url"
                            class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800"
                        >
                            Preview
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

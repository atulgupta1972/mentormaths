<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps({
    cases: { type: Array, default: () => [] },
    dashboard: { type: Object, default: () => ({ chapters: [], class_rows: [], done_count: 0, pending_count: 0, unlinked_count: 0 }) },
    boards: { type: Array, default: () => [] },
    grades: { type: Array, default: () => [] },
    chapters: { type: Array, default: () => [] },
    selectedBoardId: { type: [Number, String, null], default: null },
    selectedGradeId: { type: [Number, String, null], default: null },
    selectedChapterId: { type: [Number, String, null], default: null },
    showUnlinked: { type: Boolean, default: false },
    chapter: { type: Object, default: null },
    cursorPrompt: { type: String, default: null },
    promptChapterId: { type: [Number, String, null], default: null },
    targetCount: { type: [Number, String], default: 5 },
    focus: { type: String, default: '' },
    figures: { type: Boolean, default: false },
    pageError: { type: String, default: null },
    oldJson: { type: String, default: '' },
    tests: { type: Array, default: () => [] },
});

const page = usePage();
const boardId = ref(props.selectedBoardId ? String(props.selectedBoardId) : '');
const gradeId = ref(props.selectedGradeId ? String(props.selectedGradeId) : '');
const chapterId = ref(props.selectedChapterId ? String(props.selectedChapterId) : '');
const statusFilter = ref('all');
const total = ref(Number(props.targetCount) || 5);
const focus = ref(props.focus || '');
const figures = ref(!!props.figures);
const jsonInput = ref(props.oldJson || '');
const zipFile = ref(null);
const copied = ref(false);
const showCoverage = ref(!props.selectedChapterId);

const promptForm = useForm({
    syllabus_chapter_id: props.selectedChapterId || '',
    total: Number(props.targetCount) || 5,
    focus: props.focus || '',
    figures: !!props.figures,
});

const saveForm = useForm({
    syllabus_chapter_id: props.selectedChapterId || '',
    json: '',
    pack: null,
    test_number: '',
    figures: !!props.figures,
});

const splitForm = useForm({
    syllabus_chapter_id: '',
    size: 5,
});

const nextTestNumber = computed(() => Math.max(0, ...props.tests.map((test) => test.number)) + 1);

const splitTests = () => {
    if (!window.confirm(`Regroup all word problems of this chapter into tests of ${splitForm.size}?`)) {
        return;
    }
    splitForm.syllabus_chapter_id = chapterId.value;
    splitForm.post(route('admin.mmwp.split'), { preserveScroll: true });
};

const linkForm = useForm({
    syllabus_chapter_id: props.selectedChapterId || '',
});

watch(() => [props.selectedBoardId, props.selectedGradeId, props.selectedChapterId], () => {
    boardId.value = props.selectedBoardId ? String(props.selectedBoardId) : '';
    gradeId.value = props.selectedGradeId ? String(props.selectedGradeId) : '';
    chapterId.value = props.selectedChapterId ? String(props.selectedChapterId) : '';
});

watch(() => props.figures, (value) => {
    figures.value = !!value;
});

const applyFilters = (next = {}) => {
    const query = {
        board_id: next.board_id !== undefined ? next.board_id : boardId.value,
        grade_level_id: next.grade_level_id !== undefined ? next.grade_level_id : gradeId.value,
        syllabus_chapter_id: next.syllabus_chapter_id !== undefined ? next.syllabus_chapter_id : chapterId.value,
    };

    if (props.showUnlinked && next.unlinked !== false && !query.syllabus_chapter_id) {
        query.unlinked = 1;
    }

    router.get(route('admin.mmwp.index'), query, {
        preserveScroll: !query.syllabus_chapter_id,
    });
};

const showUnlinkedCases = () => {
    router.get(route('admin.mmwp.index'), {
        board_id: boardId.value,
        grade_level_id: gradeId.value,
        syllabus_chapter_id: chapterId.value,
        unlinked: 1,
    }, { preserveScroll: true });
};

const onBoardChange = () => {
    gradeId.value = '';
    chapterId.value = '';
    applyFilters({ board_id: boardId.value, grade_level_id: '', syllabus_chapter_id: '' });
};

const onGradeChange = () => {
    chapterId.value = '';
    applyFilters({ grade_level_id: gradeId.value, syllabus_chapter_id: '' });
};

const onChapterChange = () => {
    applyFilters({ syllabus_chapter_id: chapterId.value });
};

const generatePrompt = () => {
    if (!chapterId.value) {
        return;
    }
    promptForm.syllabus_chapter_id = chapterId.value;
    promptForm.total = total.value;
    promptForm.focus = focus.value;
    promptForm.figures = figures.value;
    promptForm.post(route('admin.mmwp.prompt'), { preserveScroll: true, preserveState: true });
};

const setFigures = (value) => {
    figures.value = value;
    generatePrompt();
};

const promptHasFigureRules = (prompt) => String(prompt || '').includes('case1.png');

const onZipPicked = (event) => {
    zipFile.value = event.target.files?.[0] || null;
};

watch(() => props.oldJson, (value) => {
    if (value) {
        jsonInput.value = value;
    }
});

onMounted(() => {
    if (!chapterId.value || props.pageError || props.oldJson) {
        return;
    }

    const chapterChanged = String(props.promptChapterId || '') !== String(chapterId.value);
    const figureModeMismatch = !!props.cursorPrompt && promptHasFigureRules(props.cursorPrompt) !== figures.value;
    if (chapterChanged || figureModeMismatch) {
        generatePrompt();
    }
});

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
    saveForm.pack = zipFile.value;
    saveForm.figures = figures.value;
    saveForm.post(route('admin.mmwp.store'), {
        forceFormData: true,
        onSuccess: () => {
            jsonInput.value = '';
            zipFile.value = null;
            saveForm.pack = null;
            saveForm.test_number = '';
        },
    });
};

const saveUnlinkedCases = () => {
    if (!linkForm.syllabus_chapter_id) {
        return;
    }
    linkForm.post(route('admin.mmwp.link-unlinked'));
};

const openChapter = (id) => {
    if (!id) {
        return;
    }
    applyFilters({ syllabus_chapter_id: id });
};

const openClass = (row) => {
    applyFilters({
        board_id: row.board_id,
        grade_level_id: row.grade_level_id,
        syllabus_chapter_id: '',
    });
};

const visibleChapters = computed(() => {
    const rows = props.dashboard?.chapters || [];
    if (statusFilter.value === 'all') {
        return rows;
    }

    return rows.filter((row) => row.status === statusFilter.value);
});

const grouped = computed(() => props.cases);
</script>

<template>
    <Head title="MMWP question bank" />

    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800">MMWP — MentorMaths Word Problems</h2>
                <p class="mt-1 text-sm text-gray-600">
                    Choose a chapter. The prompt and JSON import stay at the top so you do not need to scroll.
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
                v-if="page.props.flash?.error || pageError || saveForm.errors.json || saveForm.errors.syllabus_chapter_id || promptForm.errors.syllabus_chapter_id || promptForm.errors.total || linkForm.errors.syllabus_chapter_id"
                class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900"
            >
                {{ page.props.flash?.error || pageError || saveForm.errors.json || saveForm.errors.syllabus_chapter_id || promptForm.errors.syllabus_chapter_id || promptForm.errors.total || linkForm.errors.syllabus_chapter_id }}
            </p>

            <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">Filter</h3>
                <div class="mt-3 grid gap-3 sm:grid-cols-3">
                    <div>
                        <InputLabel value="Board" />
                        <select v-model="boardId" class="mt-1 w-full rounded-md border-slate-300 text-sm" @change="onBoardChange">
                            <option value="">Choose board</option>
                            <option v-for="board in boards" :key="board.id" :value="String(board.id)">{{ board.code }} · {{ board.name }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Class" />
                        <select v-model="gradeId" class="mt-1 w-full rounded-md border-slate-300 text-sm" :disabled="!boardId" @change="onGradeChange">
                            <option value="">Choose class</option>
                            <option v-for="grade in grades" :key="grade.id" :value="String(grade.id)">{{ grade.name }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Chapter" />
                        <select v-model="chapterId" class="mt-1 w-full rounded-md border-slate-300 text-sm" :disabled="!gradeId" @change="onChapterChange">
                            <option value="">All chapters</option>
                            <option v-for="item in chapters" :key="item.id" :value="String(item.id)">{{ item.label }}</option>
                        </select>
                    </div>
                </div>
            </section>

            <section v-if="chapterId" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-teal-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">1. Make the AI prompt</h3>
                <p v-if="chapter" class="mt-1 text-sm font-semibold text-teal-900">
                    Saving against {{ chapter.label }}
                </p>
                <div class="mt-3 grid gap-3 sm:grid-cols-3">
                    <div>
                        <InputLabel value="Number of cases" />
                        <input v-model.number="total" type="number" min="1" max="12" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                    </div>
                    <div class="sm:col-span-2">
                        <InputLabel value="Focus (optional)" />
                        <input
                            v-model="focus"
                            type="text"
                            class="mt-1 w-full rounded-md border-slate-300 text-sm"
                            placeholder="e.g. making equation and solving, using one variable"
                        >
                    </div>
                </div>
                <div class="mt-4">
                    <InputLabel value="Do these sums need figures?" />
                    <div class="mt-2 flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="rounded-md px-4 py-2 text-sm font-bold ring-1 ring-inset"
                            :class="!figures ? 'bg-slate-800 text-white ring-slate-800' : 'bg-white text-slate-700 ring-slate-300'"
                            :disabled="promptForm.processing"
                            @click="setFigures(false)"
                        >
                            No figures
                        </button>
                        <button
                            type="button"
                            class="rounded-md px-4 py-2 text-sm font-bold ring-1 ring-inset"
                            :class="figures ? 'bg-teal-700 text-white ring-teal-700' : 'bg-white text-teal-800 ring-teal-700'"
                            :disabled="promptForm.processing"
                            @click="setFigures(true)"
                        >
                            Figure sums
                        </button>
                    </div>
                    <p v-if="figures" class="mt-2 text-sm text-teal-900">
                        Copy the prompt, draw case1.png, case2.png, …, zip them with cases.json, then upload the zip below.
                    </p>
                    <p v-else class="mt-2 text-sm text-slate-600">
                        Paste the JSON below to save these cases without images.
                    </p>
                </div>
                <PrimaryButton class="mt-3" :disabled="promptForm.processing || !chapterId" @click="generatePrompt">
                    {{ promptForm.processing ? 'Making prompt…' : 'Generate prompt' }}
                </PrimaryButton>

                <div v-if="cursorPrompt" class="mt-4">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-sm font-semibold text-slate-700">
                            {{ figures ? 'Copy this into the AI. Draw the figures, zip them with cases.json, then upload the zip below.' : 'Copy this into the AI, then paste the JSON below.' }}
                        </p>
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
                <p v-else class="mt-3 text-sm text-slate-500">
                    The prompt for this chapter will appear here.
                </p>
            </section>

            <section v-if="chapterId" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">2. Import the JSON bank</h3>
                <p class="mt-1 text-sm text-slate-600">
                    {{ figures ? 'Upload the figure zip: cases.json + case1.png, case2.png, …' : 'Paste JSON, or upload a zip if the sums have figures.' }}
                </p>
                <div class="mt-3 rounded-lg border border-teal-200 bg-teal-50 p-3">
                    <InputLabel value="Figure zip" />
                    <input
                        type="file"
                        accept=".zip,application/zip"
                        class="mt-1 block w-full text-sm text-slate-700"
                        @change="onZipPicked"
                    >
                    <p v-if="zipFile" class="mt-1 text-xs font-semibold text-teal-800">Ready: {{ zipFile.name }}</p>
                    <p v-else class="mt-1 text-xs text-teal-900">Choose the zip with cases.json and case1.png, case2.png, …</p>
                </div>
                <textarea
                    v-model="jsonInput"
                    rows="10"
                    class="mt-3 w-full rounded-md border-slate-300 font-mono text-xs"
                    placeholder='{ "cases": [ ... ] }'
                />
                <p v-if="figures" class="mt-1 text-xs text-slate-500">
                    To save this JSON without images, click No figures, then save.
                </p>
                <div v-if="chapter" class="mt-3">
                    <InputLabel value="Save into" />
                    <select v-model="saveForm.test_number" class="mt-1 w-full rounded-md border-slate-300 text-sm sm:w-80">
                        <option value="">New test (Test {{ nextTestNumber }})</option>
                        <option v-for="test in tests" :key="test.number" :value="test.number">
                            Add to Test {{ test.number }} ({{ test.cases_count }} cases)
                        </option>
                    </select>
                </div>
                <PrimaryButton class="mt-3" :disabled="saveForm.processing || (!jsonInput.trim() && !zipFile) || !chapterId" @click="saveCases">
                    Save cases to this chapter
                </PrimaryButton>
            </section>

            <section v-if="chapter && tests.length" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">Tests in this chapter · {{ tests.length }}</h3>
                <ul class="mt-2 divide-y divide-slate-100">
                    <li v-for="test in tests" :key="test.number" class="py-2 text-sm text-slate-700">
                        <span class="font-semibold text-slate-900">Test {{ test.number }}</span>
                        · {{ test.cases_count }} word problem{{ test.cases_count === 1 ? '' : 's' }}
                        · {{ test.blank_count }} blanks
                        <span v-if="test.set_code">· {{ test.set_code }}</span>
                    </li>
                </ul>
                <div class="mt-3 flex flex-wrap items-center gap-2 text-sm text-slate-700">
                    <span>Split into tests of</span>
                    <input v-model.number="splitForm.size" type="number" min="1" max="100" class="w-20 rounded-md border-slate-300 text-sm">
                    <span>word problems</span>
                    <button
                        type="button"
                        class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800 disabled:opacity-50"
                        :disabled="splitForm.processing || !splitForm.size"
                        @click="splitTests"
                    >
                        Split
                    </button>
                </div>
            </section>

            <p v-if="!chapterId" class="rounded-xl bg-white p-4 text-sm text-slate-600 shadow-sm ring-1 ring-slate-200">
                Choose a chapter above. The AI prompt and JSON import will open at the top of this page.
            </p>

            <section class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-slate-50 px-4 py-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        Dashboard · chapter coverage
                    </h3>
                    <button
                        v-if="chapterId"
                        type="button"
                        class="text-xs font-semibold text-teal-800 hover:underline"
                        @click="showCoverage = !showCoverage"
                    >
                        {{ showCoverage ? 'Hide chapter list' : 'Show chapter list' }}
                    </button>
                    <p class="text-xs font-semibold text-slate-600">
                        {{ dashboard.done_count || 0 }} done · {{ dashboard.pending_count || 0 }} pending
                    </p>
                </div>
                <p v-if="dashboard.unlinked_count" class="flex flex-wrap items-center justify-between gap-2 border-b border-amber-100 bg-amber-50 px-4 py-2 text-xs text-amber-950">
                    <span>
                        {{ dashboard.unlinked_count }} starter case{{ dashboard.unlinked_count === 1 ? '' : 's' }} still unlinked to a syllabus chapter.
                        These are the original Class 4 bank.
                    </span>
                    <button type="button" class="font-semibold text-teal-800 hover:underline" @click="showUnlinkedCases">
                        Show these {{ dashboard.unlinked_count }}
                    </button>
                </p>

                <div v-if="chapterId && !showCoverage" class="px-4 py-3 text-sm text-slate-500">
                    Chapter list is hidden so the prompt stays at the top.
                </div>

                <div v-else-if="!gradeId" class="px-4 py-3">
                    <p v-if="!(dashboard.class_rows || []).length" class="text-sm text-slate-500">
                        Choose a board, then a class, to see chapter-wise done and pending status.
                    </p>
                    <table v-else class="w-full text-left text-sm">
                        <thead>
                            <tr class="text-xs uppercase tracking-wide text-slate-500">
                                <th class="py-2 pr-3">Class</th>
                                <th class="py-2 pr-3">Done</th>
                                <th class="py-2 pr-3">Pending</th>
                                <th class="py-2 pr-3">Cases</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in dashboard.class_rows" :key="`${row.board_id}-${row.grade_level_id}`" class="border-t border-slate-100">
                                <td class="py-2 pr-3 font-semibold text-slate-900">{{ row.board_code }} · {{ row.class_label }}</td>
                                <td class="py-2 pr-3 text-emerald-800">{{ row.done_count }}</td>
                                <td class="py-2 pr-3 text-amber-800">{{ row.pending_count }}</td>
                                <td class="py-2 pr-3">{{ row.cases_count }}</td>
                                <td class="py-2 text-right">
                                    <button type="button" class="text-sm font-semibold text-teal-800 hover:underline" @click="openClass(row)">
                                        Open class
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-else-if="showCoverage || !chapterId">
                    <div class="flex flex-wrap gap-2 px-4 py-3">
                        <button
                            v-for="item in [{ id: 'all', label: 'All' }, { id: 'done', label: 'Done' }, { id: 'pending', label: 'Pending' }]"
                            :key="item.id"
                            type="button"
                            class="rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-inset"
                            :class="statusFilter === item.id ? 'bg-teal-700 text-white ring-teal-700' : 'bg-white text-slate-700 ring-slate-300'"
                            @click="statusFilter = item.id"
                        >
                            {{ item.label }}
                        </button>
                    </div>
                    <p v-if="!visibleChapters.length" class="px-4 pb-4 text-sm text-slate-500">
                        No chapters match this filter.
                    </p>
                    <ul v-else class="divide-y divide-slate-100">
                        <li
                            v-for="row in visibleChapters"
                            :key="row.id"
                            class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5"
                            :class="String(row.id) === chapterId ? 'bg-teal-50' : ''"
                        >
                            <div>
                                <p class="text-sm font-semibold text-slate-900">{{ row.chapter_label }}</p>
                                <p class="text-xs text-slate-500">
                                    {{ row.cases_count }} case{{ row.cases_count === 1 ? '' : 's' }}
                                </p>
                            </div>
                            <div class="flex items-center gap-3">
                                <span
                                    class="rounded-full px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide"
                                    :class="row.status === 'done' ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900'"
                                >
                                    {{ row.status === 'done' ? 'Done' : 'Pending' }}
                                </span>
                                <button type="button" class="text-sm font-semibold text-teal-800 hover:underline" @click="openChapter(row.id)">
                                    {{ row.status === 'done' ? 'Open chapter' : 'Generate' }}
                                </button>
                            </div>
                        </li>
                    </ul>
                </div>
            </section>

            <section class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <div class="border-b border-slate-100 bg-slate-50 px-4 py-2">
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        {{ showUnlinked ? 'Unlinked starter cases' : 'Bank' }} · {{ grouped.length }} case{{ grouped.length === 1 ? '' : 's' }}
                    </h3>
                    <p v-if="!showUnlinked && grouped.length" class="mt-1 text-xs text-slate-500">
                        Each part shows the answer kind and the correct answer. Use Edit answers to change them.
                    </p>
                </div>
                <div v-if="showUnlinked" class="border-b border-slate-100 px-4 py-3">
                    <p class="text-sm text-slate-600">
                        These cases were first saved as Class 4 with no syllabus chapter. Choose the class above, then save all {{ grouped.length }} to one chapter.
                    </p>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <select
                            v-model="linkForm.syllabus_chapter_id"
                            class="min-w-[18rem] rounded-md border-slate-300 text-sm"
                            :disabled="!chapters.length"
                        >
                            <option value="">{{ chapters.length ? 'Choose chapter for all starter cases' : 'Choose a class first' }}</option>
                            <option v-for="chapterOption in chapters" :key="chapterOption.id" :value="String(chapterOption.id)">
                                {{ chapterOption.label }}
                            </option>
                        </select>
                        <button
                            type="button"
                            class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800 disabled:opacity-50"
                            :disabled="linkForm.processing || !linkForm.syllabus_chapter_id || !grouped.length"
                            @click="saveUnlinkedCases"
                        >
                            Save all {{ grouped.length }} to this chapter
                        </button>
                    </div>
                </div>
                <p v-if="!grouped.length" class="px-4 py-4 text-sm text-slate-500">
                    No MMWP cases for this filter yet.
                </p>
                <ul v-else class="divide-y divide-slate-100">
                    <li
                        v-for="item in grouped"
                        :key="item.id"
                        class="space-y-3 px-4 py-4"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="text-xs font-semibold uppercase tracking-wide text-teal-800">
                                    {{ item.class_label || 'All classes' }} · {{ item.chapter_label }} · {{ item.difficulty }}
                                </p>
                                <p class="font-semibold text-slate-900">{{ item.title }}</p>
                                <p class="text-sm text-slate-500"><span v-if="item.syllabus_chapter_id">Test {{ item.test_number }} · </span>{{ item.parts_count }} blanks · {{ item.status }}</p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <Link
                                    :href="item.edit_url"
                                    class="rounded-md bg-white px-3 py-1.5 text-sm font-bold text-teal-800 ring-1 ring-teal-700 hover:bg-teal-50"
                                >
                                    Edit answers
                                </Link>
                                <Link
                                    :href="item.play_url"
                                    class="rounded-md bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800"
                                >
                                    Preview
                                </Link>
                            </div>
                        </div>
                        <p v-if="item.stem" class="text-sm text-slate-700">{{ item.stem }}</p>
                        <img
                            v-if="item.diagram_url"
                            :src="item.diagram_url"
                            alt="Case figure"
                            class="max-h-56 rounded-lg border border-slate-200 bg-white object-contain"
                        >
                        <ul class="space-y-2 rounded-lg bg-slate-50 p-3">
                            <li v-for="part in item.parts || []" :key="part.id" class="text-sm text-slate-800">
                                <p>
                                    <span class="font-semibold">{{ part.part_label }}</span>
                                    {{ part.question_text }}
                                </p>
                                <p class="mt-0.5 text-slate-600">
                                    Answer kind: <span class="font-semibold text-slate-900">{{ part.answer_format_label }}</span>
                                    · Correct answer: <span class="font-semibold text-slate-900">{{ part.correct_answer }}</span>
                                </p>
                            </li>
                        </ul>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

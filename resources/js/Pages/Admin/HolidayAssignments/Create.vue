<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    suggestedCode: { type: String, required: true },
    selectedGrade: { type: Object, default: null },
    activeYear: { type: Object, default: null },
    boards: { type: Array, default: () => [] },
    chapters: { type: Array, default: () => [] },
    students: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    databaseReady: { type: Boolean, default: true },
});

const page = usePage();

const boardId = ref(props.filters.board_id ? String(props.filters.board_id) : '');
const chapterId = ref(props.filters.syllabus_chapter_id ? String(props.filters.syllabus_chapter_id) : '');
const worksheets = ref([]);
const mmwpMeta = ref({ published_cases: 0, worksheet_count: 0, admin_url: null });
const chapterYearMismatch = ref(false);
const worksheetLoadError = ref('');
const loadingWorksheets = ref(false);
const assignWholeClass = ref(true);
const selectedStudentIds = ref([]);

const form = useForm({
    code: props.suggestedCode,
    title: '',
    grade_level_id: props.selectedGrade?.id ?? null,
    board_id: props.filters.board_id ?? null,
    syllabus_chapter_id: props.filters.syllabus_chapter_id ?? null,
    worksheet_ids: [],
    due_date: '',
    student_enrollment_ids: [],
    notes: '',
    send_whatsapp: true,
});

const flashError = computed(() => page.props.flash?.error);

const worksheetsEndpoint = () => {
    if (typeof route === 'function' && route().has('admin.holiday-assignments.worksheets')) {
        return route('admin.holiday-assignments.worksheets');
    }

    return '/admin/holiday-assignments/worksheets';
};

const worksheetGroups = computed(() => {
    const practice = [];
    const mmwp = [];
    const chapterTests = [];
    const written = [];

    worksheets.value.forEach((row) => {
        switch (row.category) {
        case 'mmwp':
            mmwp.push(row);
            break;
        case 'chapter_test':
            chapterTests.push(row);
            break;
        case 'written':
            written.push(row);
            break;
        default:
            practice.push(row);
        }
    });

    return { practice, mmwp, chapterTests, written };
});

const loadWorksheets = async () => {
    if (!props.selectedGrade?.id || !chapterId.value) {
        worksheets.value = [];
        mmwpMeta.value = { published_cases: 0, worksheet_count: 0, admin_url: null };
        form.worksheet_ids = [];
        return;
    }

    loadingWorksheets.value = true;
    worksheetLoadError.value = '';

    try {
        const { data } = await axios.get(worksheetsEndpoint(), {
            params: {
                grade_level_id: props.selectedGrade.id,
                syllabus_chapter_id: chapterId.value,
                board_id: boardId.value || undefined,
            },
        });
        worksheets.value = data.worksheets ?? [];
        mmwpMeta.value = {
            published_cases: data.mmwp_published_cases ?? 0,
            worksheet_count: data.mmwp_worksheet_count ?? 0,
            admin_url: data.mmwp_admin_url ?? null,
        };
        chapterYearMismatch.value = Boolean(data.chapter_year_mismatch);
    } catch (error) {
        worksheets.value = [];
        mmwpMeta.value = { published_cases: 0, worksheet_count: 0, admin_url: null };
        chapterYearMismatch.value = false;

        const status = error?.response?.status;
        if (status === 422) {
            worksheetLoadError.value = 'Invalid class or chapter. Re-select board and chapter.';
        } else if (status === 403) {
            worksheetLoadError.value = 'You do not have permission to load sets.';
        } else if (status >= 500) {
            worksheetLoadError.value = 'Server error while loading sets. Try again in a moment.';
        } else {
            worksheetLoadError.value = 'Could not load published sets. Refresh the page or sign in again.';
        }
    } finally {
        loadingWorksheets.value = false;
    }
};

const applyFilters = () => {
    router.get(route('admin.holiday-assignments.create'), {
        board_id: boardId.value || undefined,
        syllabus_chapter_id: chapterId.value || undefined,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['students', 'chapters', 'filters', 'selectedGrade'],
        onSuccess: () => {
            loadWorksheets();
        },
    });
};

watch(chapterId, () => {
    if (chapterId.value) {
        loadWorksheets();
    } else {
        worksheets.value = [];
        mmwpMeta.value = { published_cases: 0, worksheet_count: 0, admin_url: null };
        form.worksheet_ids = [];
    }
});

if (chapterId.value) {
    loadWorksheets();
}

watch(
    () => props.chapters,
    (list) => {
        if (!chapterId.value) {
            return;
        }

        const stillListed = list.some((chapter) => String(chapter.id) === chapterId.value);
        if (!stillListed) {
            chapterId.value = '';
            worksheets.value = [];
            mmwpMeta.value = { published_cases: 0, worksheet_count: 0, admin_url: null };
            chapterYearMismatch.value = false;
            form.worksheet_ids = [];
        }
    },
    { immediate: true },
);

const toggleWorksheet = (id) => {
    const set = new Set(form.worksheet_ids);
    if (set.has(id)) {
        set.delete(id);
    } else {
        set.add(id);
    }
    form.worksheet_ids = [...set];
};

const toggleAllWorksheets = () => {
    if (form.worksheet_ids.length === worksheets.value.length) {
        form.worksheet_ids = [];
    } else {
        form.worksheet_ids = worksheets.value.map((row) => row.id);
    }
};

const selectWorksheetCategory = (category) => {
    const ids = worksheets.value.filter((row) => row.category === category).map((row) => row.id);
    form.worksheet_ids = [...new Set([...form.worksheet_ids, ...ids])];
};

const toggleStudent = (id) => {
    const set = new Set(selectedStudentIds.value);
    if (set.has(id)) {
        set.delete(id);
    } else {
        set.add(id);
    }
    selectedStudentIds.value = [...set];
};

const selectAllStudents = () => {
    selectedStudentIds.value = props.students.map((s) => s.id);
    assignWholeClass.value = false;
};

const submit = () => {
    if (!props.databaseReady) {
        return;
    }

    if (!props.selectedGrade?.id) {
        return;
    }

    form.grade_level_id = props.selectedGrade.id;
    form.board_id = boardId.value ? Number(boardId.value) : null;
    form.syllabus_chapter_id = chapterId.value ? Number(chapterId.value) : null;
    form.student_enrollment_ids = assignWholeClass.value ? [] : selectedStudentIds.value;

    form.post(route('admin.holiday-assignments.store'));
};
</script>

<template>
    <Head title="New holiday assignment" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">New holiday assignment</h2>
                    <p class="text-sm text-gray-500">
                        Pick chapter tests / practice, target date, and notify parents on WhatsApp.
                    </p>
                </div>
                <Link :href="route('admin.holiday-assignments.index')" class="text-sm text-indigo-600 hover:text-indigo-800">
                    Back to list
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashError"
                    class="rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900"
                >
                    {{ flashError }}
                </div>

                <div
                    v-if="!databaseReady"
                    class="rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-950"
                >
                    Holiday assignment database tables are not installed on this server.
                    Run <code class="rounded bg-rose-100 px-1">php artisan migrate --force</code> on production, then reload this page.
                </div>

                <div v-if="!selectedGrade" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    Choose a class from the header selector, then return here.
                </div>

                <form
                    v-else-if="databaseReady"
                    class="space-y-8 rounded-lg bg-white p-6 shadow ring-1 ring-gray-200"
                    @submit.prevent="submit"
                >
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel for="code" value="HA code" />
                            <TextInput id="code" v-model="form.code" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="form.errors.code" />
                        </div>
                        <div>
                            <InputLabel for="due_date" value="Target date (all students)" />
                            <TextInput id="due_date" v-model="form.due_date" type="date" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="form.errors.due_date" />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel for="title" value="Title (optional)" />
                            <TextInput id="title" v-model="form.title" class="mt-1 block w-full" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel value="Class" />
                            <p class="mt-1 text-sm text-gray-800">{{ selectedGrade.name }}</p>
                            <p v-if="activeYear" class="text-xs text-gray-500">{{ activeYear.name }}</p>
                        </div>
                        <div>
                            <InputLabel for="board" value="Board filter" />
                            <select
                                id="board"
                                v-model="boardId"
                                class="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                @change="applyFilters"
                            >
                                <option value="">All boards</option>
                                <option v-for="board in boards" :key="board.id" :value="String(board.id)">
                                    {{ board.code }} — {{ board.name }}
                                </option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel for="chapter" value="Chapter" />
                            <select
                                id="chapter"
                                v-model="chapterId"
                                class="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                @change="applyFilters"
                            >
                                <option value="">Select chapter</option>
                                <option v-for="ch in chapters" :key="ch.id" :value="String(ch.id)">
                                    {{ ch.label }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <section v-if="chapterId">
                        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-gray-800">Tests &amp; practice sets</h3>
                            <div v-if="worksheets.length" class="flex flex-wrap gap-2">
                                <SecondaryButton type="button" @click="toggleAllWorksheets">
                                    {{ form.worksheet_ids.length === worksheets.length ? 'Clear all' : 'Select all' }}
                                </SecondaryButton>
                                <SecondaryButton
                                    v-if="worksheetGroups.practice.length"
                                    type="button"
                                    @click="selectWorksheetCategory('practice')"
                                >
                                    All practice
                                </SecondaryButton>
                                <SecondaryButton
                                    v-if="worksheetGroups.mmwp.length"
                                    type="button"
                                    @click="selectWorksheetCategory('mmwp')"
                                >
                                    All MMWP
                                </SecondaryButton>
                                <SecondaryButton
                                    v-if="worksheetGroups.chapterTests.length"
                                    type="button"
                                    @click="selectWorksheetCategory('chapter_test')"
                                >
                                    All chapter tests
                                </SecondaryButton>
                            </div>
                        </div>

                        <p v-if="loadingWorksheets" class="text-sm text-gray-500">Loading published sets…</p>
                        <p v-else-if="worksheetLoadError" class="text-sm text-red-600">{{ worksheetLoadError }}</p>
                        <p
                            v-else-if="chapterYearMismatch"
                            class="text-sm text-amber-800"
                        >
                            This chapter is not from the active academic year syllabus. Pick the chapter again from the
                            dropdown ({{ activeYear?.name ?? 'current year' }}).
                        </p>
                        <p v-else-if="!worksheets.length" class="text-sm text-gray-500">
                            No published sets for this chapter. If class assign shows tests for the same chapter,
                            refresh after deploy; otherwise publish chapter tests / MMWP in admin first.
                        </p>

                        <div v-else class="space-y-4">
                            <div v-if="worksheetGroups.practice.length" class="rounded-md border border-gray-200">
                                <p class="border-b border-gray-100 bg-gray-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-600">
                                    Topic practice
                                </p>
                                <ul class="divide-y divide-gray-100">
                                    <li
                                        v-for="ws in worksheetGroups.practice"
                                        :key="ws.id"
                                        class="flex cursor-pointer items-start gap-3 px-3 py-2 hover:bg-gray-50"
                                        @click="toggleWorksheet(ws.id)"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                            :checked="form.worksheet_ids.includes(ws.id)"
                                            @click.stop
                                            @change="toggleWorksheet(ws.id)"
                                        >
                                        <div>
                                            <p class="text-sm font-medium text-gray-900">{{ ws.set_code }}</p>
                                            <p class="text-xs text-gray-600">
                                                {{ ws.tier_label }} · {{ ws.scope_label }} · {{ ws.question_count }} questions
                                            </p>
                                        </div>
                                    </li>
                                </ul>
                            </div>

                            <div
                                v-if="mmwpMeta.published_cases > 0 && !worksheetGroups.mmwp.length"
                                class="rounded-md border border-amber-200 bg-amber-50/50 px-3 py-3 text-sm text-amber-950"
                            >
                                <p class="font-medium">MMWP word problems</p>
                                <p class="mt-1 text-xs">
                                    {{ mmwpMeta.published_cases }} published case(s) found but no assignable worksheet yet.
                                    Open MMWP for this chapter and save — then refresh this page.
                                </p>
                                <a
                                    v-if="mmwpMeta.admin_url"
                                    :href="mmwpMeta.admin_url"
                                    class="mt-2 inline-block text-xs font-medium text-amber-900 underline"
                                >
                                    Open MMWP for this chapter
                                </a>
                            </div>

                            <div v-if="worksheetGroups.mmwp.length" class="rounded-md border border-amber-200">
                                <p class="border-b border-amber-100 bg-amber-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-amber-900">
                                    MMWP word problems
                                </p>
                                <ul class="divide-y divide-amber-50">
                                    <li
                                        v-for="ws in worksheetGroups.mmwp"
                                        :key="ws.id"
                                        class="flex cursor-pointer items-start gap-3 px-3 py-2 hover:bg-amber-50/60"
                                        @click="toggleWorksheet(ws.id)"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-1 rounded border-gray-300 text-amber-600 focus:ring-amber-500"
                                            :checked="form.worksheet_ids.includes(ws.id)"
                                            @click.stop
                                            @change="toggleWorksheet(ws.id)"
                                        >
                                        <div>
                                            <p class="text-sm font-medium text-gray-900">{{ ws.set_code }}</p>
                                            <p class="text-xs text-gray-700">
                                                Test {{ ws.mmwp_test_number || 1 }} · word problem series · {{ ws.question_count }} blanks
                                            </p>
                                        </div>
                                    </li>
                                </ul>
                            </div>

                            <div v-if="worksheetGroups.chapterTests.length" class="rounded-md border border-gray-200">
                                <p class="border-b border-gray-100 bg-gray-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-600">
                                    Chapter tests
                                </p>
                                <ul class="divide-y divide-gray-100">
                                    <li
                                        v-for="ws in worksheetGroups.chapterTests"
                                        :key="ws.id"
                                        class="flex cursor-pointer items-start gap-3 px-3 py-2 hover:bg-gray-50"
                                        @click="toggleWorksheet(ws.id)"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                            :checked="form.worksheet_ids.includes(ws.id)"
                                            @click.stop
                                            @change="toggleWorksheet(ws.id)"
                                        >
                                        <div>
                                            <p class="text-sm font-medium text-gray-900">{{ ws.set_code }}</p>
                                            <p class="text-xs text-gray-600">{{ ws.question_count }} questions</p>
                                        </div>
                                    </li>
                                </ul>
                            </div>

                            <div v-if="worksheetGroups.written.length" class="rounded-md border border-gray-200">
                                <p class="border-b border-gray-100 bg-gray-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-600">
                                    Written sheets
                                </p>
                                <ul class="divide-y divide-gray-100">
                                    <li
                                        v-for="ws in worksheetGroups.written"
                                        :key="ws.id"
                                        class="flex cursor-pointer items-start gap-3 px-3 py-2 hover:bg-gray-50"
                                        @click="toggleWorksheet(ws.id)"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                            :checked="form.worksheet_ids.includes(ws.id)"
                                            @click.stop
                                            @change="toggleWorksheet(ws.id)"
                                        >
                                        <div>
                                            <p class="text-sm font-medium text-gray-900">{{ ws.set_code }}</p>
                                            <p class="text-xs text-gray-600">{{ ws.question_count }} questions</p>
                                        </div>
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <InputError class="mt-1" :message="form.errors.worksheet_ids" />
                    </section>

                    <section>
                        <h3 class="mb-2 text-sm font-semibold text-gray-800">Students</h3>
                        <label class="mb-3 flex items-center gap-2 text-sm text-gray-700">
                            <input
                                v-model="assignWholeClass"
                                type="checkbox"
                                class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                            >
                            Entire class{{ boardId ? ' (selected board)' : '' }} — {{ students.length }} enrolled
                        </label>

                        <template v-if="!assignWholeClass">
                            <div class="mb-2 flex gap-2">
                                <SecondaryButton type="button" @click="selectAllStudents">Select all listed</SecondaryButton>
                            </div>
                            <ul class="max-h-64 divide-y divide-gray-100 overflow-y-auto rounded-md border border-gray-200">
                                <li
                                    v-for="student in students"
                                    :key="student.id"
                                    class="flex items-center gap-3 px-3 py-2 hover:bg-gray-50"
                                >
                                    <input
                                        :id="`student-${student.id}`"
                                        type="checkbox"
                                        class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                        :checked="selectedStudentIds.includes(student.id)"
                                        @change="toggleStudent(student.id)"
                                    >
                                    <label :for="`student-${student.id}`" class="flex-1 cursor-pointer text-sm text-gray-800">
                                        {{ student.name }}
                                        <span v-if="student.board_code" class="text-gray-500">({{ student.board_code }})</span>
                                    </label>
                                </li>
                            </ul>
                        </template>
                        <InputError class="mt-1" :message="form.errors.student_enrollment_ids" />
                    </section>

                    <div>
                        <InputLabel for="notes" value="Note for parents (optional)" />
                        <textarea
                            id="notes"
                            v-model="form.notes"
                            rows="3"
                            class="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        />
                    </div>

                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input
                            v-model="form.send_whatsapp"
                            type="checkbox"
                            class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        >
                        Send WhatsApp to parents now (reminders every 12 hours until done)
                    </label>

                    <div class="flex justify-end gap-2">
                        <Link :href="route('admin.holiday-assignments.index')">
                            <SecondaryButton type="button">Cancel</SecondaryButton>
                        </Link>
                        <PrimaryButton :disabled="form.processing">
                            {{ form.processing ? 'Assigning…' : 'Create & assign' }}
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
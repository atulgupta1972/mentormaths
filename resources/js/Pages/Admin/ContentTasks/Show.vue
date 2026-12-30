<script setup>
import AdminContentVerificationBatch from '@/Components/AdminContentVerificationBatch.vue';
import GeminiPasteReviewPanel from '@/Components/GeminiPasteReviewPanel.vue';
import ContentVerificationPanel from '@/Components/ContentVerificationPanel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { safeRoute } from '@/utils/routes';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    task: { type: Object, required: true },
    verification: { type: Object, default: null },
    activeSeconds: { type: Number, default: 0 },
    deleteRequests: { type: Array, default: () => [] },
    uploaders: { type: Array, default: () => [] },
    textbooks: { type: Array, default: () => [] },
    conversionRows: { type: Array, default: () => [] },
});

const approveDeleteForm = useForm({ admin_note: '' });
const rejectDeleteForm = useForm({ admin_note: '' });
const reassignForm = useForm({
    assigned_to_user_id: '',
    note: '',
});
const changeBookForm = useForm({
    mode: 'existing',
    textbook_id: '',
    book_name: '',
    book_code: '',
});
const additionalBookForm = useForm({
    decision: 'partial',
    note: '',
});
const publishTogetherForm = useForm({});
const selectedConversionIndexes = ref([]);
const showSkippedConversions = ref(false);
const conversionDeleteBusy = ref(false);

const looksLikeWordAnswer = (answer) => {
    const value = String(answer || '').trim();
    if (!value) {
        return false;
    }

    if (/^-?\d+(?:[.,]\d+)?(?:\s*\/\s*\d+(?:[.,]\d+)?)?$/.test(value.replace(/,/g, ''))) {
        return false;
    }

    if (/^-?\d+\s+\d+\s*\/\s*\d+$/.test(value)) {
        return false;
    }

    return /[a-zA-Z]/.test(value);
};

const skippedConversionCount = computed(() =>
    (props.conversionRows || []).filter((row) => row.skipped).length,
);

const visibleConversionRows = computed(() => {
    const rows = props.conversionRows || [];
    if (showSkippedConversions.value) {
        return rows;
    }

    return rows.filter((row) => !row.skipped);
});

const selectedVisibleCount = computed(() =>
    selectedConversionIndexes.value.filter((index) =>
        visibleConversionRows.value.some((row) => Number(row.index) === Number(index)),
    ).length,
);

const isConversionSelected = (index) =>
    selectedConversionIndexes.value.some((row) => Number(row) === Number(index));

const toggleConversionRow = (index, checked) => {
    const id = Number(index);
    const selected = selectedConversionIndexes.value.map(Number);

    if (checked) {
        if (!selected.includes(id)) {
            selectedConversionIndexes.value = [...selected, id];
        }
        return;
    }

    selectedConversionIndexes.value = selected.filter((row) => row !== id);
};

const selectAllVisibleConversions = (checked) => {
    const visibleIds = visibleConversionRows.value.map((row) => Number(row.index));
    if (!checked) {
        selectedConversionIndexes.value = selectedConversionIndexes.value
            .map(Number)
            .filter((id) => !visibleIds.includes(id));
        return;
    }

    selectedConversionIndexes.value = [...new Set([
        ...selectedConversionIndexes.value.map(Number),
        ...visibleIds,
    ])];
};

const allVisibleSelected = computed(() => {
    const rows = visibleConversionRows.value;
    return rows.length > 0 && rows.every((row) => isConversionSelected(row.index));
});

const conversionClearRowsUrl = () => safeRoute(
    'admin.content-tasks.conversion-clear-rows',
    props.task.id,
    `/admin/content-tasks/${props.task.id}/conversion-clear-rows`,
);

const conversionClearAllUrl = () => safeRoute(
    'admin.content-tasks.conversion-clear-all',
    props.task.id,
    `/admin/content-tasks/${props.task.id}/conversion-clear-all`,
);

const postClearConversion = (payload, confirmMessage) => {
    if (conversionDeleteBusy.value) {
        return;
    }

    if (confirmMessage && !window.confirm(confirmMessage)) {
        return;
    }

    conversionDeleteBusy.value = true;
    router.post(conversionClearRowsUrl(), payload, {
        preserveScroll: true,
        onFinish: () => {
            conversionDeleteBusy.value = false;
        },
        onSuccess: () => {
            selectedConversionIndexes.value = [];
            showSkippedConversions.value = false;
        },
    });
};

const clearSelectedConversions = () => {
    const indexes = selectedConversionIndexes.value.map(Number);
    if (!indexes.length) {
        return;
    }

    postClearConversion(
        { indexes },
        `Remove fill-in-blank for ${indexes.length} selected question(s)? They leave this list (MCQs stay).`,
    );
};

const clearOneConversion = (index) => {
    postClearConversion(
        { indexes: [Number(index)] },
        'Remove this fill-in-blank from the list? The MCQ stays.',
    );
};

const clearAllConversions = () => {
    if (conversionDeleteBusy.value) {
        return;
    }

    if (!window.confirm('Clear ALL fill-in-blank conversion drafts on this chapter? They leave this list. MCQs stay.')) {
        return;
    }

    conversionDeleteBusy.value = true;
    router.post(conversionClearAllUrl(), {}, {
        preserveScroll: true,
        onFinish: () => {
            conversionDeleteBusy.value = false;
        },
        onSuccess: () => {
            selectedConversionIndexes.value = [];
            showSkippedConversions.value = false;
        },
    });
};

const approveDelete = (id) => {
    approveDeleteForm.post(route('admin.content-tasks.delete-requests.approve', [props.task.id, id]), {
        preserveScroll: true,
    });
};

const rejectDelete = (id) => {
    rejectDeleteForm.post(route('admin.content-tasks.delete-requests.reject', [props.task.id, id]), {
        preserveScroll: true,
    });
};

const reassign = () => {
    reassignForm.post(route('admin.content-tasks.reassign', props.task.id), {
        preserveScroll: true,
        onSuccess: () => reassignForm.reset(),
    });
};

const submitChangeBook = () => {
    if (!props.task.chapter?.id) {
        return;
    }

    changeBookForm.transform((data) => ({
        textbook_id: data.mode === 'existing' ? data.textbook_id : null,
        book_name: data.mode === 'new' ? data.book_name : null,
        book_code: data.mode === 'new' ? data.book_code : null,
    })).post(route('admin.textbooks.change-book', props.task.chapter.id), {
        preserveScroll: true,
    });
};

const page = usePage();
const publishForm = useForm({});
const reviewMode = ref('batch');

const verificationPendingCount = computed(() =>
    Number(
        props.verification?.gemini_pending_count
        ?? props.verification?.progress?.pending
        ?? props.verification?.summary?.unverified
        ?? 0,
    ),
);

const verificationProgress = computed(() => props.verification?.progress ?? null);

const setPlanWithProgress = computed(() => {
    const plan = props.verification?.set_plan ?? [];
    const sets = verificationProgress.value?.sets ?? [];

    return plan.map((row, index) => ({
        ...row,
        verified: sets[index]?.verified ?? 0,
        pending: sets[index]?.pending ?? row.question_count ?? 0,
        set_total: sets[index]?.total ?? row.question_count ?? 0,
    }));
});

const adminTaskPath = (suffix = '') => `/admin/content-tasks/${props.task.id}${suffix}`;

const showChapterDecision = computed(() =>
    !props.task.is_concept_path_build
    && !props.task.is_fill_blank_conversion
    && !props.task.parent_task_id
    && !['published', 'cancelled'].includes(props.task.status)
    && (
        ['uploaded', 'verification_in_progress', 'verified', 'submitted_for_publish'].includes(props.task.status)
        || !!props.task.review_decision
    ),
);

const requestAdditionalBook = (decision) => {
    additionalBookForm.decision = decision;
    additionalBookForm.post(
        safeRoute('admin.content-tasks.request-additional-book', props.task.id, adminTaskPath('/request-additional-book')),
        { preserveScroll: true },
    );
};

const formatInr = (amount) => `₹${Number(amount).toLocaleString('en-IN')}`;
const formatDuration = (seconds) => {
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return `${m}m ${s}s`;
};
</script>

<template>
    <Head :title="`Task · Ch ${task.chapter?.chapter_number}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">
                        <span v-if="task.chapter?.board_code" class="mr-1 rounded bg-indigo-100 px-1.5 py-0.5 text-sm font-bold text-indigo-900">{{ task.chapter.board_code }}</span>
                        {{ task.chapter?.grade_name }} · {{ task.chapter?.book_author_name || task.chapter?.textbook_name || 'Book' }} · {{ task.chapter?.chapter_number }} — {{ task.chapter?.title }}
                    </h2>
                    <p class="text-sm text-gray-500">{{ task.work_type_label }} · {{ task.status_label }}</p>
                </div>
                <Link :href="safeRoute('admin.content-tasks.index', null, '/admin/content-tasks')" class="text-sm text-indigo-600 hover:underline">← All tasks</Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6">
                <div v-if="page.props.flash?.success" class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-950">
                    {{ page.props.flash.success }}
                </div>
                <div v-if="page.props.flash?.error" class="rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-950">
                    {{ page.props.flash.error }}
                </div>

                <div class="grid gap-3 sm:grid-cols-5">
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs uppercase text-gray-500">Board</p>
                        <p class="font-semibold">{{ task.chapter?.board_code || '—' }}</p>
                        <p v-if="task.chapter?.board_name" class="text-xs text-gray-500">{{ task.chapter.board_name }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs uppercase text-gray-500">Uploader</p>
                        <p class="font-semibold">{{ task.assignee?.name }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs uppercase text-gray-500">Book / author</p>
                        <p class="font-semibold">{{ task.chapter?.book_author_name || task.chapter?.textbook_name || '—' }}</p>
                        <p class="text-xs text-gray-500">{{ task.chapter?.textbook_code }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs uppercase text-gray-500">Agreed rate</p>
                        <p class="font-semibold">{{ task.rate_description || (task.agreed_amount_inr ? formatInr(task.agreed_amount_inr) : formatInr(task.offered_amount_inr)) }}</p>
                        <p v-if="task.payable_amount_inr > 0 && task.rate_basis === 'per_question'" class="mt-1 text-xs text-gray-500">
                            Payable now: {{ formatInr(task.payable_amount_inr) }}
                            <span v-if="task.skipped_question_count > 0">
                                · {{ task.skipped_question_count }} skipped (not paid)
                            </span>
                        </p>
                        <p v-else-if="task.calculation_label" class="mt-1 text-xs text-gray-500">
                            {{ task.calculation_label }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm ring-1 ring-gray-200">
                        <p class="text-xs uppercase text-gray-500">Uploader active time</p>
                        <p class="font-semibold">{{ formatDuration(activeSeconds) }}</p>
                    </div>
                </div>

                <form
                    v-if="task.chapter?.id"
                    class="rounded-lg border border-indigo-200 bg-indigo-50/40 p-4 shadow-sm"
                    @submit.prevent="submitChangeBook"
                >
                    <p class="font-semibold text-indigo-950">Change book / author</p>
                    <p class="mt-1 text-sm text-indigo-900">
                        This moves the questions already here onto a different book. To keep this upload and ask for a second book, use Chapter decision below.
                    </p>
                    <div class="mt-3 flex flex-wrap gap-4 text-sm">
                        <label class="inline-flex items-center gap-1.5">
                            <input v-model="changeBookForm.mode" type="radio" value="existing">
                            Existing book
                        </label>
                        <label class="inline-flex items-center gap-1.5">
                            <input v-model="changeBookForm.mode" type="radio" value="new">
                            New name + code
                        </label>
                    </div>
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <select
                            v-if="changeBookForm.mode === 'existing'"
                            v-model="changeBookForm.textbook_id"
                            class="min-w-[220px] rounded-md border-gray-300 text-sm"
                            required
                        >
                            <option value="" disabled>Select book</option>
                            <option v-for="book in textbooks" :key="book.id" :value="book.id">{{ book.label }}</option>
                        </select>
                        <template v-else>
                            <input v-model="changeBookForm.book_name" type="text" placeholder="Book name" class="rounded-md border-gray-300 text-sm" required>
                            <input v-model="changeBookForm.book_code" type="text" placeholder="Code" class="w-32 rounded-md border-gray-300 text-sm" required>
                        </template>
                        <PrimaryButton type="submit" class="!py-1.5 !text-xs" :disabled="changeBookForm.processing">
                            Update book
                        </PrimaryButton>
                        <Link
                            v-if="task.chapter?.id"
                            :href="safeRoute('admin.textbooks.show', task.chapter.id, `/admin/textbooks/chapters/${task.chapter.id}`)"
                            class="text-sm text-indigo-700 hover:underline"
                        >
                            Open chapter (PDF) →
                        </Link>
                    </div>
                </form>

                <div v-if="task.parent_task_id" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                    <p class="font-semibold">Additional book for the same chapter</p>
                    <p class="mt-1">
                        The first upload on {{ task.parent_task?.book_name || 'the original book' }} stays.
                        This book is not paid again. The chapter rate is on the original task.
                    </p>
                    <Link
                        :href="safeRoute('admin.content-tasks.show', task.parent_task_id, `/admin/content-tasks/${task.parent_task_id}`)"
                        class="mt-2 inline-block font-medium text-amber-900 underline"
                    >
                        Open the original chapter →
                    </Link>
                </div>

                <form
                    v-if="showChapterDecision"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-4 shadow-sm"
                    @submit.prevent
                >
                    <p class="font-semibold text-amber-950">Chapter decision</p>
                    <p class="mt-1 text-sm text-amber-950">
                        The upload already here stays. A second book is extra content for this same chapter.
                        You pay {{ task.rate_description || 'the chapter rate' }} once when you publish, not again for the second book.
                    </p>

                    <div v-if="task.review_decision" class="mt-3 rounded-md border border-amber-200 bg-white p-3 text-sm text-amber-950">
                        <p class="font-semibold">{{ task.review_decision_label }}</p>
                        <p v-if="task.review_decision_note" class="mt-1 whitespace-pre-wrap">{{ task.review_decision_note }}</p>
                        <p v-if="task.additional_book" class="mt-2">
                            Additional book: {{ task.additional_book.book_name || 'added' }} · {{ task.additional_book.status_label }}
                        </p>
                        <p v-else class="mt-2">Waiting for the uploader to add the other book.</p>
                        <Link
                            v-if="task.additional_book?.id"
                            :href="safeRoute('admin.content-tasks.show', task.additional_book.id, `/admin/content-tasks/${task.additional_book.id}`)"
                            class="mt-2 inline-block font-medium text-amber-900 underline"
                        >
                            Open the additional book →
                        </Link>
                    </div>

                    <label v-if="task.can_request_additional_book" class="mt-3 block text-sm font-medium text-amber-950">
                        Note to the uploader
                        <textarea
                            v-model="additionalBookForm.note"
                            required
                            minlength="5"
                            maxlength="1000"
                            rows="3"
                            placeholder="This book is short / wrong. Add another book for the same chapter. What you already uploaded stays."
                            class="mt-1 w-full rounded-md border-gray-300 text-sm"
                        />
                    </label>
                    <p v-if="additionalBookForm.errors.note" class="mt-1 text-sm text-rose-700">{{ additionalBookForm.errors.note }}</p>

                    <div class="mt-3 flex flex-wrap gap-2">
                        <PrimaryButton
                            type="button"
                            class="!bg-emerald-700 hover:!bg-emerald-800"
                            :disabled="publishForm.processing || !task.can_publish"
                            @click="publishForm.post(safeRoute('admin.content-tasks.publish', task.id, adminTaskPath('/publish')))"
                        >
                            {{ publishForm.processing ? 'Publishing…' : 'Publish this' }}
                        </PrimaryButton>
                        <button
                            v-if="task.can_request_additional_book"
                            type="button"
                            class="rounded-md bg-amber-700 px-3 py-2 text-sm font-medium text-white hover:bg-amber-800 disabled:opacity-50"
                            :disabled="additionalBookForm.processing || additionalBookForm.note.trim().length < 5"
                            @click="requestAdditionalBook('partial')"
                        >
                            Partial chapter
                        </button>
                        <button
                            v-if="task.can_request_additional_book"
                            type="button"
                            class="rounded-md bg-rose-700 px-3 py-2 text-sm font-medium text-white hover:bg-rose-800 disabled:opacity-50"
                            :disabled="additionalBookForm.processing || additionalBookForm.note.trim().length < 5"
                            @click="requestAdditionalBook('not_ok_book')"
                        >
                            Not OK book
                        </button>
                        <button
                            v-if="task.review_decision"
                            type="button"
                            class="rounded-md bg-indigo-700 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-800 disabled:opacity-50"
                            :disabled="publishTogetherForm.processing || !task.can_publish_together"
                            @click="publishTogetherForm.post(safeRoute('admin.content-tasks.publish-together', task.id, adminTaskPath('/publish-together')))"
                        >
                            {{ publishTogetherForm.processing ? 'Publishing…' : 'Publish together' }}
                        </button>
                    </div>
                    <p v-if="task.can_request_additional_book" class="mt-2 text-xs text-amber-900">
                        Partial chapter: content is short. Not OK book: this book is the wrong one.
                        Both keep what is already uploaded and ask for another book.
                    </p>
                    <p v-else-if="task.review_decision && !task.can_publish_together" class="mt-2 text-xs text-amber-900">
                        Publish together unlocks after the uploader submits the second book. Publish this accepts only the upload already here, still at the one chapter rate.
                    </p>
                </form>

                <form
                    v-if="task.can_reassign"
                    class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm"
                    @submit.prevent="reassign"
                >
                    <p class="font-semibold text-gray-900">Reassign to another uploader</p>
                    <p class="mt-1 text-sm text-gray-500">
                        Use this when the current uploader cannot finish. The chapter, PDF, and any questions already imported stay — only the assignee changes.
                    </p>
                    <div class="mt-3 flex flex-wrap items-end gap-3">
                        <div class="min-w-[16rem] flex-1">
                            <label class="text-xs font-medium text-gray-600">New uploader</label>
                            <select
                                v-model="reassignForm.assigned_to_user_id"
                                required
                                class="mt-1 w-full rounded-md border-gray-300 text-sm"
                            >
                                <option value="" disabled>Select uploader</option>
                                <option
                                    v-for="person in uploaders"
                                    :key="person.id"
                                    :value="person.id"
                                    :disabled="person.id === task.assignee?.id"
                                >
                                    {{ person.name }}{{ person.id === task.assignee?.id ? ' (current)' : '' }}
                                </option>
                            </select>
                        </div>
                        <div class="min-w-[16rem] flex-1">
                            <label class="text-xs font-medium text-gray-600">Note (optional)</label>
                            <input
                                v-model="reassignForm.note"
                                type="text"
                                maxlength="500"
                                placeholder="Could not finish"
                                class="mt-1 w-full rounded-md border-gray-300 text-sm"
                            >
                        </div>
                        <PrimaryButton type="submit" :disabled="reassignForm.processing || !reassignForm.assigned_to_user_id">
                            {{ reassignForm.processing ? 'Reassigning…' : 'Reassign' }}
                        </PrimaryButton>
                    </div>
                </form>

                <div v-if="task.duplicate_override_reason" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm">
                    <strong>Duplicate override:</strong> {{ task.duplicate_override_reason }}
                </div>

                <div v-if="task.admin_notes" class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm whitespace-pre-wrap">
                    <strong>Admin notes:</strong><br>{{ task.admin_notes }}
                </div>

                <div v-if="deleteRequests.length" class="rounded-lg border border-rose-200 bg-rose-50 p-4">
                    <p class="text-sm font-semibold text-rose-950">Question delete requests</p>
                    <p class="mt-1 text-sm text-rose-900">Uploader cannot delete after publish. Approve only if the question should be removed.</p>
                    <div class="mt-3 space-y-3">
                        <div
                            v-for="row in deleteRequests"
                            :key="row.id"
                            class="rounded-md border border-rose-100 bg-white p-3 text-sm"
                        >
                            <p class="font-medium text-gray-900">Q{{ row.item_index + 1 }} · {{ row.question_text || 'Question' }}</p>
                            <p class="mt-1 text-gray-600"><strong>Reason:</strong> {{ row.reason }}</p>
                            <p class="mt-1 text-xs text-gray-500">{{ row.requester_name }} · {{ row.status }}</p>
                            <div v-if="row.status === 'pending'" class="mt-2 flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    class="rounded-md bg-rose-700 px-3 py-1.5 text-xs font-medium text-white hover:bg-rose-800 disabled:opacity-50"
                                    :disabled="approveDeleteForm.processing"
                                    @click="approveDelete(row.id)"
                                >
                                    Delete question
                                </button>
                                <button
                                    type="button"
                                    class="rounded-md border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                    :disabled="rejectDeleteForm.processing"
                                    @click="rejectDelete(row.id)"
                                >
                                    Reject
                                </button>
                            </div>
                            <p v-else-if="row.admin_note" class="mt-1 text-xs text-gray-500">Note: {{ row.admin_note }}</p>
                        </div>
                    </div>
                </div>

                <div v-if="task.is_concept_path_build" class="rounded-lg border border-violet-300 bg-violet-50 p-4">
                    <p class="text-sm font-semibold text-violet-950">Concept builder</p>
                    <p class="mt-1 text-sm text-violet-900">
                        This job is a concept path. Review the cards, then publish. MCQ sets and Gemini question check do not apply.
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <PrimaryButton
                            v-if="task.can_publish"
                            type="button"
                            class="!bg-emerald-700 hover:!bg-emerald-800"
                            :disabled="publishForm.processing"
                            @click="publishForm.post(safeRoute('admin.content-tasks.publish', task.id, adminTaskPath('/publish')))"
                        >
                            {{ publishForm.processing ? 'Publishing…' : 'Publish concept path' }}
                        </PrimaryButton>
                        <Link
                            v-if="task.chapter?.concept_path_url"
                            :href="task.chapter.concept_path_url"
                            class="text-sm font-semibold text-violet-800 hover:underline"
                        >
                            Open concept cards →
                        </Link>
                    </div>
                </div>

                <div v-if="!task.is_concept_path_build" class="rounded-lg border border-indigo-200 bg-indigo-50 p-4">
                    <p class="text-sm text-indigo-950">
                        Review questions in batches of 10. Tick OK to verify, or flag with a remark to send back — one email when you finish.
                    </p>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <Link
                            v-if="task.chapter?.id"
                            :href="safeRoute('admin.textbooks.show', task.chapter.id, `/admin/textbooks/chapters/${task.chapter.id}`)"
                            class="text-sm font-medium text-indigo-700 hover:underline"
                        >
                            Open textbook chapter →
                        </Link>
                        <button
                            v-if="verification && task.can_verify_questions"
                            type="button"
                            class="text-sm font-medium text-indigo-700 hover:underline"
                            @click="reviewMode = reviewMode === 'batch' ? 'detail' : 'batch'"
                        >
                            {{ reviewMode === 'batch' ? 'Switch to one-by-one edit' : 'Switch to batch table' }}
                        </button>
                    </div>
                </div>

                <div
                    v-if="verification && task.can_verify_questions"
                    class="rounded-lg border border-indigo-300 bg-white p-4 shadow-sm"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-900">Gemini verification progress</p>
                            <p class="mt-1 text-sm text-slate-600">
                                Counts only questions Gemini marked <strong>Correct</strong> — not the old upload review ticks.
                            </p>
                        </div>
                        <p
                            v-if="verificationProgress"
                            class="text-lg font-bold"
                            :class="verificationProgress.pending === 0 ? 'text-emerald-700' : 'text-indigo-800'"
                        >
                            {{ verificationProgress.verified }}/{{ verificationProgress.total }} Gemini verified
                            <span class="text-sm font-medium text-slate-500">
                                ({{ verificationProgress.pending }} pending)
                            </span>
                        </p>
                    </div>
                    <div
                        v-if="verificationProgress && verificationProgress.total > 0"
                        class="mt-3 h-2 overflow-hidden rounded-full bg-slate-200"
                    >
                        <div
                            class="h-full rounded-full bg-emerald-500 transition-all"
                            :style="{ width: `${verificationProgress.percent}%` }"
                        />
                    </div>
                </div>

                <div
                    v-if="task.gemini_blocks_publish"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-4"
                >
                    <p class="text-sm font-semibold text-amber-950">Gemini check is still open</p>
                    <p class="mt-1 text-sm text-amber-900">
                        Submit stays blocked until every question is Gemini-verified. Run the <strong>Gemini answer check</strong> below
                        (one part at a time for long chapters). Admin batch OK also counts when you verify here.
                    </p>
                </div>

                <GeminiPasteReviewPanel
                    v-if="verification && task.can_verify_questions"
                    :run-id="verification.run_id"
                    :pending-count="verificationPendingCount"
                    :verified-count="verificationProgress?.verified ?? 0"
                    :total-count="verificationProgress?.total ?? 0"
                    :gemini-prompt="verification.gemini_prompt || ''"
                    :gemini-prompt-parts="verification.gemini_prompt_parts || []"
                    :paste-route="safeRoute('admin.content-tasks.verification-gemini-paste', task.id, adminTaskPath('/verification-gemini-paste'))"
                    :reset-route="safeRoute('admin.content-tasks.reset-gemini-review', task.id, adminTaskPath('/reset-gemini-review'))"
                />

                <div
                    v-if="verification?.set_plan?.length"
                    class="rounded-lg border border-amber-200 bg-amber-50 p-4"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <p class="text-sm font-semibold text-amber-950">
                                Uploader chapter breakup · {{ verification.set_plan_parts }} part{{ verification.set_plan_parts === 1 ? '' : 's' }}
                            </p>
                            <p v-if="verification.set_plan_summary" class="mt-1 text-xs text-amber-900">
                                Summary: {{ verification.set_plan_summary }}
                            </p>
                        </div>
                    </div>
                    <div class="mt-3 overflow-x-auto rounded-md border border-amber-200 bg-white">
                        <table class="min-w-full divide-y divide-amber-100 text-sm">
                            <thead class="bg-amber-100/70 text-left text-[11px] uppercase tracking-wide text-amber-900">
                                <tr>
                                    <th class="px-3 py-2">Part</th>
                                    <th class="px-3 py-2">Set code</th>
                                    <th class="px-3 py-2">Questions</th>
                                    <th class="px-3 py-2">Count</th>
                                    <th class="px-3 py-2">Gemini check</th>
                                    <th class="px-3 py-2">Description / summary</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-amber-50">
                                <tr
                                    v-for="row in setPlanWithProgress"
                                    :key="`${row.part}-${row.set_code}`"
                                >
                                    <td class="px-3 py-2 font-semibold text-slate-800">{{ row.part }}</td>
                                    <td class="px-3 py-2 font-mono text-xs font-semibold text-indigo-800">{{ row.set_code }}</td>
                                    <td class="px-3 py-2 text-slate-700">Q{{ row.q_from }}–{{ row.q_to }}</td>
                                    <td class="px-3 py-2 text-slate-700">{{ row.question_count }}</td>
                                    <td class="px-3 py-2">
                                        <span
                                            class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold"
                                            :class="row.pending === 0 ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900'"
                                        >
                                            {{ row.verified }}/{{ row.set_total || row.question_count }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 text-slate-700">
                                        {{ row.description || '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-else-if="verification && task.can_verify_questions"
                    class="rounded-lg border border-dashed border-slate-300 bg-white px-4 py-3 text-sm text-slate-600"
                >
                    No MCQ set plan saved for this chapter yet.
                </div>

                <AdminContentVerificationBatch
                    v-if="verification && task.can_verify_questions && reviewMode === 'batch'"
                    :task="task"
                    :verification="verification"
                    :batch-verify-route="safeRoute('admin.content-tasks.verification-batch', task.id, adminTaskPath('/verification-batch'))"
                    :return-route="safeRoute('admin.content-tasks.return-for-reverification', task.id, adminTaskPath('/return-for-reverification'))"
                    :skip-route="safeRoute('admin.content-tasks.verification-skip', task.id, adminTaskPath('/verification-skip'))"
                    :unskip-route="safeRoute('admin.content-tasks.verification-unskip', task.id, adminTaskPath('/verification-unskip'))"
                    :upload-diagram-route="safeRoute('admin.content-tasks.verification-diagram', task.id, adminTaskPath('/verification-diagram'))"
                    :remove-diagram-route="safeRoute('admin.content-tasks.verification-diagram.remove', task.id, adminTaskPath('/verification-diagram/remove'))"
                    :save-question-route="safeRoute('admin.content-tasks.verification-question', task.id, adminTaskPath('/verification-question'))"
                    :can-return="Boolean(task.can_return_for_reverification)"
                />

                <ContentVerificationPanel
                    v-else-if="verification && task.can_verify_questions"
                    :task="task"
                    :verification="verification"
                    :save-question-route="safeRoute('admin.content-tasks.verification-question', task.id, adminTaskPath('/verification-question'))"
                    :skip-route="safeRoute('admin.content-tasks.verification-skip', task.id, adminTaskPath('/verification-skip'))"
                    :unskip-route="safeRoute('admin.content-tasks.verification-unskip', task.id, adminTaskPath('/verification-unskip'))"
                    :upload-diagram-route="safeRoute('admin.content-tasks.verification-diagram', task.id, adminTaskPath('/verification-diagram'))"
                    :remove-diagram-route="safeRoute('admin.content-tasks.verification-diagram.remove', task.id, adminTaskPath('/verification-diagram/remove'))"
                    :editable-statuses="['uploaded', 'verification_in_progress', 'verified', 'submitted_for_publish', 'published']"
                    :show-complete-actions="false"
                />

                <div v-if="task.is_fill_blank_conversion" class="rounded-lg border border-emerald-200 bg-white p-4 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-emerald-950">Fill-in-blank conversion</p>
                            <p class="mt-1 text-sm text-emerald-900">
                                Review checked blanks. Answers must be numbers or fractions (e.g. 3/4), not words.
                                Delete removes rows from this list (MCQs stay). Publish creates F and W parts.
                            </p>
                            <p v-if="skippedConversionCount" class="mt-1 text-xs text-slate-600">
                                {{ skippedConversionCount }} skipped / removed
                                <button
                                    type="button"
                                    class="ml-1 font-medium text-indigo-700 hover:underline"
                                    @click="showSkippedConversions = !showSkippedConversions"
                                >
                                    {{ showSkippedConversions ? 'Hide them' : 'Show them' }}
                                </button>
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="rounded-md border border-rose-300 bg-rose-50 px-3 py-1.5 text-xs font-medium text-rose-900 hover:bg-rose-100 disabled:opacity-50"
                                :disabled="conversionDeleteBusy || !selectedVisibleCount"
                                @click="clearSelectedConversions"
                            >
                                Delete selected ({{ selectedVisibleCount }})
                            </button>
                            <button
                                type="button"
                                class="rounded-md border border-rose-400 bg-white px-3 py-1.5 text-xs font-medium text-rose-800 hover:bg-rose-50 disabled:opacity-50"
                                :disabled="conversionDeleteBusy || !conversionRows.length"
                                @click="clearAllConversions"
                            >
                                Clear all fill-in-blanks
                            </button>
                        </div>
                    </div>
                    <div class="mt-3 overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-100 text-sm">
                            <thead class="bg-slate-50 text-left text-[11px] uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="w-8 px-2 py-1.5">
                                        <input
                                            type="checkbox"
                                            class="rounded border-gray-300 text-rose-600"
                                            :checked="allVisibleSelected"
                                            :disabled="!visibleConversionRows.length"
                                            @change="selectAllVisibleConversions($event.target.checked)"
                                        >
                                    </th>
                                    <th class="px-2 py-1.5">Q</th>
                                    <th class="px-2 py-1.5">Stem</th>
                                    <th class="px-2 py-1.5">Answer</th>
                                    <th class="px-2 py-1.5">Status</th>
                                    <th class="px-2 py-1.5"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr
                                    v-for="row in visibleConversionRows"
                                    :key="row.index"
                                    :class="looksLikeWordAnswer(row.fill_blank_correct_answer) && !row.skipped ? 'bg-amber-50' : ''"
                                >
                                    <td class="px-2 py-1.5">
                                        <input
                                            type="checkbox"
                                            class="rounded border-gray-300 text-rose-600"
                                            :checked="isConversionSelected(row.index)"
                                            @change="toggleConversionRow(row.index, $event.target.checked)"
                                        >
                                    </td>
                                    <td class="whitespace-nowrap px-2 py-1.5">{{ row.index + 1 }}</td>
                                    <td class="px-2 py-1.5 text-slate-800">{{ row.skipped ? '—' : row.fill_blank_question_text }}</td>
                                    <td class="px-2 py-1.5 font-mono text-xs">
                                        {{ row.skipped ? '—' : row.fill_blank_correct_answer }}
                                        <span
                                            v-if="!row.skipped && looksLikeWordAnswer(row.fill_blank_correct_answer)"
                                            class="ml-1 rounded bg-amber-200 px-1 text-[10px] font-semibold uppercase text-amber-950"
                                        >words</span>
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <span v-if="row.skipped">Skipped (MCQ)</span>
                                        <span v-else-if="row.checked" class="text-emerald-800">Checked</span>
                                        <span v-else class="text-amber-800">Not checked</span>
                                    </td>
                                    <td class="px-2 py-1.5 text-right">
                                        <button
                                            type="button"
                                            class="text-xs font-medium text-rose-700 hover:underline disabled:opacity-50"
                                            :disabled="conversionDeleteBusy"
                                            @click="clearOneConversion(row.index)"
                                        >
                                            Delete
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="!visibleConversionRows.length">
                                    <td colspan="6" class="px-3 py-6 text-center text-sm text-slate-500">
                                        <template v-if="skippedConversionCount">
                                            No active fill-in-blanks left — {{ skippedConversionCount }} skipped/removed.
                                            <button type="button" class="font-medium text-indigo-700 hover:underline" @click="showSkippedConversions = true">
                                                Show skipped
                                            </button>
                                        </template>
                                        <template v-else>
                                            No conversion rows yet.
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    v-if="task.can_publish && !task.is_concept_path_build && !showChapterDecision"
                    class="rounded-lg border border-emerald-300 bg-emerald-50 p-4"
                >
                    <p class="text-sm font-semibold text-emerald-950">Ready to publish</p>
                    <p class="mt-1 text-sm text-emerald-900">
                        {{ task.is_fill_blank_conversion
                            ? 'Publish fill-in-blank and written sets from the checked rows.'
                            : 'All questions are verified. Publish to clear this from the verifying list.' }}
                    </p>
                    <PrimaryButton
                        class="mt-3"
                        type="button"
                        :disabled="publishForm.processing"
                        @click="publishForm.post(safeRoute('admin.content-tasks.publish', task.id, adminTaskPath('/publish')))"
                    >
                        {{ publishForm.processing ? 'Publishing…' : 'Publish task' }}
                    </PrimaryButton>
                </div>

                <div v-else-if="task.status === 'submitted_for_publish' && !task.is_concept_path_build && !showChapterDecision" class="rounded-lg border border-emerald-200 bg-emerald-50 p-4">
                    <p class="text-sm text-emerald-900">Uploader submitted this chapter for publish.</p>
                    <div class="mt-3 flex flex-wrap gap-3">
                        <PrimaryButton type="button" :disabled="publishForm.processing" @click="publishForm.post(route('admin.content-tasks.publish', task.id))">
                            Mark task published
                        </PrimaryButton>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

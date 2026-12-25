<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, reactive, ref } from 'vue';

const props = defineProps({
    case: { type: Object, required: true },
    progress: { type: Object, default: () => ({}) },
    check_url: { type: String, required: true },
    back_url: { type: String, required: true },
    is_staff_preview: { type: Boolean, default: false },
});

const answers = reactive({});
const results = ref({ ...(props.progress?.part_results || {}) });
const explanations = ref({});
const message = ref('');
const checking = ref(false);
const allOk = ref(props.progress?.status === 'completed');
const hintOpen = reactive({});

(props.case.parts || []).forEach((part) => {
    answers[part.id] = props.progress?.answers?.[part.id] || props.progress?.answers?.[String(part.id)] || '';
});

const filledCount = computed(() => (props.case.parts || []).filter((part) => String(answers[part.id] || '').trim() !== '').length);

const boxClass = (partId) => {
    if (results.value[partId] === true || results.value[String(partId)] === true) {
        return 'border-emerald-500 bg-emerald-50';
    }
    if (results.value[partId] === false || results.value[String(partId)] === false) {
        return 'border-rose-500 bg-rose-50';
    }

    return 'border-slate-300 bg-white';
};

const placeholder = (format) => {
    if (format === 'integer') {
        return 'Whole number';
    }
    if (format === 'decimal') {
        return 'Decimal';
    }
    if (format === 'fraction') {
        return 'Fraction, e.g. 2/3';
    }

    return 'Answer';
};

const checkAll = async () => {
    checking.value = true;
    message.value = '';
    try {
        const payload = {};
        (props.case.parts || []).forEach((part) => {
            payload[part.id] = String(answers[part.id] || '').trim();
        });
        const { data } = await axios.post(props.check_url, {
            answers: payload,
            reveal: true,
        }, {
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        });
        results.value = data.part_results || {};
        explanations.value = data.explanations || {};
        allOk.value = !! data.all_ok;
        message.value = data.all_ok
            ? 'All blanks are right. Well done.'
            : 'Some blanks need another try. Wrong boxes are marked in red.';
    } catch (e) {
        message.value = e?.response?.data?.message || 'Could not check. Try again.';
    } finally {
        checking.value = false;
    }
};
</script>

<template>
    <Head :title="`${props.case.title} — MMWP`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <Link :href="back_url" class="text-sm text-teal-700 hover:underline">← All word problems</Link>
                    <h2 class="mt-1 text-xl font-semibold text-gray-800">{{ props.case.title }}</h2>
                </div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">
                    {{ props.case.class_label }} · {{ props.case.chapter_label }}
                </p>
            </div>
        </template>

        <div class="mx-auto max-w-4xl space-y-4 p-4 sm:p-6">
            <p v-if="is_staff_preview" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-950">
                Staff preview — checking does not save student progress.
            </p>

            <article class="rounded-2xl border border-teal-200 bg-teal-50 px-4 py-4 shadow-sm">
                <p class="text-[11px] font-extrabold uppercase tracking-wide text-teal-900">
                    Case study · {{ props.case.difficulty }}
                </p>
                <p class="mt-2 text-base leading-relaxed text-slate-900">
                    {{ props.case.stem }}
                </p>
                <img
                    v-if="props.case.diagram_url"
                    :src="props.case.diagram_url"
                    alt="Case figure"
                    class="mt-3 max-h-80 w-full rounded-lg border border-teal-200 bg-white object-contain"
                >
                <p class="mt-3 text-sm font-semibold text-teal-950">
                    Based on the above information, fill every blank.
                </p>
            </article>

            <section class="space-y-3">
                <article
                    v-for="part in props.case.parts"
                    :key="part.id"
                    class="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm"
                >
                    <div class="flex flex-wrap items-start gap-3">
                        <span class="mt-0.5 rounded bg-slate-800 px-2 py-0.5 text-xs font-extrabold text-white">
                            {{ part.label }}
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium leading-relaxed text-slate-900 sm:text-base">
                                {{ part.question }}
                            </p>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <input
                                    v-model="answers[part.id]"
                                    type="text"
                                    class="h-10 w-40 rounded-md border-2 px-2 text-center font-mono text-base font-bold"
                                    :class="boxClass(part.id)"
                                    :placeholder="placeholder(part.answer_format)"
                                    autocomplete="off"
                                    @keyup.enter="checkAll"
                                >
                                <span class="text-xs font-semibold text-slate-500">{{ part.marks }} mark{{ part.marks === 1 ? '' : 's' }}</span>
                                <button
                                    v-if="part.method_hint"
                                    type="button"
                                    class="text-xs font-semibold text-teal-800 hover:underline"
                                    @click="hintOpen[part.id] = !hintOpen[part.id]"
                                >
                                    {{ hintOpen[part.id] ? 'Hide hint' : 'Hint' }}
                                </button>
                            </div>
                            <p
                                v-if="hintOpen[part.id] && part.method_hint"
                                class="mt-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-950"
                            >
                                {{ part.method_hint }}
                            </p>
                            <p
                                v-if="explanations[part.id] || explanations[String(part.id)]"
                                class="mt-2 text-sm text-slate-600"
                            >
                                {{ explanations[part.id] || explanations[String(part.id)] }}
                            </p>
                        </div>
                    </div>
                </article>
            </section>

            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    class="rounded-md bg-teal-700 px-4 py-2 text-sm font-extrabold text-white hover:bg-teal-800 disabled:opacity-50"
                    :disabled="checking || filledCount === 0"
                    @click="checkAll"
                >
                    {{ checking ? 'Checking…' : 'Check all blanks' }}
                </button>
                <p class="text-sm text-slate-500">{{ filledCount }} / {{ props.case.parts.length }} filled</p>
            </div>

            <p
                v-if="message"
                class="rounded-md px-3 py-2 text-sm font-medium"
                :class="allOk ? 'bg-emerald-50 text-emerald-900' : 'bg-rose-50 text-rose-900'"
            >
                {{ message }}
            </p>
        </div>
    </AuthenticatedLayout>
</template>

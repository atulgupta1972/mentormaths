<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';

const props = defineProps({
    case: { type: Object, required: true },
    back_url: { type: String, required: true },
    play_url: { type: String, required: true },
});

const page = usePage();

const form = useForm({
    title: props.case.title || '',
    topic: props.case.topic || '',
    difficulty: props.case.difficulty || 'Medium',
    stem: props.case.stem || '',
    parts: (props.case.parts || []).map((part) => ({
        id: part.id,
        part_label: part.part_label || '',
        question_text: part.question_text || '',
        answer_format: part.answer_format || 'integer',
        correct_answer: part.correct_answer || '',
        decimal_places: part.decimal_places ?? '',
        method_hint: part.method_hint || '',
        explanation: part.explanation || '',
        marks: part.marks || 1,
    })),
});

const answerKinds = [
    { value: 'integer', label: 'Whole number' },
    { value: 'decimal', label: 'Decimal' },
    { value: 'fraction', label: 'Fraction' },
    { value: 'text', label: 'Symbol or text' },
];

const submit = () => {
    form.put(route('admin.mmwp.update', props.case.id));
};
</script>

<template>
    <Head :title="'Edit ' + (props.case.title || 'word problem')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">Review word-problem answers</h2>
                    <p class="mt-1 text-sm text-gray-600">
                        {{ props.case.class_label }} · {{ props.case.chapter_label }}
                        <span v-if="props.case.test_number"> · Test {{ props.case.test_number }}</span>
                    </p>
                </div>
                <div class="flex gap-3 text-sm">
                    <Link :href="play_url" class="font-semibold text-teal-800 hover:underline">Preview</Link>
                    <Link :href="back_url" class="font-semibold text-indigo-700 hover:underline">Back to bank</Link>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-4xl space-y-4 p-4 sm:p-6">
            <p
                v-if="page.props.flash?.error || form.errors.title || form.errors.stem || form.errors.parts"
                class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900"
            >
                {{ page.props.flash?.error || form.errors.title || form.errors.stem || form.errors.parts }}
            </p>

            <form class="space-y-4" @submit.prevent="submit">
                <section class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                    <div>
                        <InputLabel value="Title" />
                        <input v-model="form.title" type="text" class="mt-1 w-full rounded-md border-slate-300 text-sm" required>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <InputLabel value="Topic" />
                            <input v-model="form.topic" type="text" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                        </div>
                        <div>
                            <InputLabel value="Difficulty" />
                            <select v-model="form.difficulty" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                                <option>Easy</option>
                                <option>Medium</option>
                                <option>Hard</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <InputLabel value="Stem" />
                        <textarea v-model="form.stem" rows="4" class="mt-1 w-full rounded-md border-slate-300 text-sm" required />
                    </div>
                    <img
                        v-if="props.case.diagram_url"
                        :src="props.case.diagram_url"
                        alt="Case figure"
                        class="max-h-64 rounded-lg border border-slate-200 bg-white object-contain"
                    >
                </section>

                <section
                    v-for="(part, index) in form.parts"
                    :key="part.id"
                    class="space-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200"
                >
                    <h3 class="text-sm font-extrabold uppercase tracking-wide text-slate-700">
                        Part {{ part.part_label || ('(' + (index + 1) + ')') }}
                    </h3>
                    <div>
                        <InputLabel value="Question" />
                        <textarea v-model="part.question_text" rows="2" class="mt-1 w-full rounded-md border-slate-300 text-sm" required />
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <div>
                            <InputLabel value="Answer kind" />
                            <select v-model="part.answer_format" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                                <option v-for="kind in answerKinds" :key="kind.value" :value="kind.value">
                                    {{ kind.label }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel value="Correct answer" />
                            <input v-model="part.correct_answer" type="text" class="mt-1 w-full rounded-md border-slate-300 text-sm" required>
                        </div>
                        <div>
                            <InputLabel value="Marks" />
                            <input v-model.number="part.marks" type="number" min="1" max="10" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                        </div>
                    </div>
                    <div v-if="part.answer_format === 'decimal'">
                        <InputLabel value="Decimal places (optional)" />
                        <input v-model="part.decimal_places" type="number" min="0" max="8" class="mt-1 w-40 rounded-md border-slate-300 text-sm">
                    </div>
                    <div>
                        <InputLabel value="Method hint" />
                        <textarea v-model="part.method_hint" rows="2" class="mt-1 w-full rounded-md border-slate-300 text-sm" />
                    </div>
                    <div>
                        <InputLabel value="Explanation" />
                        <textarea v-model="part.explanation" rows="2" class="mt-1 w-full rounded-md border-slate-300 text-sm" />
                    </div>
                </section>

                <PrimaryButton :disabled="form.processing">
                    Save answers
                </PrimaryButton>
            </form>
        </div>
    </AuthenticatedLayout>
</template>

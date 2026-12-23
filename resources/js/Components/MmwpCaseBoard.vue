<script setup>
import QuestionBody from '@/Components/QuestionBody.vue';
import TextInput from '@/Components/TextInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps({
    caseView: { type: Object, required: true },
    attemptId: { type: Number, required: true },
    wrongIds: { type: Array, default: () => [] },
    busy: { type: Boolean, default: false },
});

defineEmits(['hint', 'help']);

const form = useForm({ answers: {} });

const openParts = computed(() => props.caseView.parts.filter((part) => part.state === 'open'));

const canSubmit = computed(() =>
    !form.processing
    && openParts.value.some((part) => String(form.answers[part.question_id] ?? '').trim() !== ''),
);

const isWrong = (part) =>
    part.state === 'open' && (part.tried_wrong || props.wrongIds.includes(part.question_id));

const submit = () => {
    if (!canSubmit.value) {
        return;
    }

    form.post(route('student.attempts.guided.case-answer', props.attemptId), {
        preserveScroll: true,
    });
};

watch(
    () => props.caseView.key,
    () => {
        form.answers = {};
        form.clearErrors();
    },
);
</script>

<template>
    <div class="rounded-lg bg-white p-5 shadow-sm">
        <p class="text-sm font-semibold text-indigo-600">
            Word problem {{ caseView.number }} of {{ caseView.total }}
        </p>
        <h3 v-if="caseView.title" class="mt-1 text-lg font-semibold text-gray-900">{{ caseView.title }}</h3>

        <div class="mt-3">
            <QuestionBody :question-text="caseView.stem" :diagram-url="caseView.diagram_url" enlarge-diagram />
        </div>

        <p class="mt-4 text-sm font-semibold text-gray-700">Based on the above information, answer the following:</p>

        <ol class="mt-2 divide-y divide-gray-100 border-t">
            <li v-for="part in caseView.parts" :key="part.question_id" class="space-y-2 py-4">
                <div class="flex gap-2 text-gray-900">
                    <span v-if="part.label" class="font-semibold">{{ part.label }}</span>
                    <QuestionBody :question-text="part.text" />
                </div>

                <p v-if="part.state === 'correct'" class="text-sm font-semibold text-emerald-700">
                    ✓ Correct<span v-if="part.answer"> — {{ part.answer }}</span>
                </p>
                <p v-else-if="part.state === 'skipped'" class="text-sm font-semibold text-amber-700">
                    Skipped — on your teacher help list
                </p>
                <template v-else>
                    <p v-if="part.hint_shown" class="whitespace-pre-wrap rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950">{{ part.method_hint || 'Think about the rule for this type of sum and try again.' }}</p>
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <TextInput
                            v-model="form.answers[part.question_id]"
                            type="text"
                            autocomplete="off"
                            class="block w-full max-w-xs"
                            :class="isWrong(part) ? '!border-rose-400' : ''"
                            :aria-label="`Answer for part ${part.label ?? ''}`"
                            :placeholder="part.answer_format_label || 'Your answer'"
                            :disabled="form.processing"
                            @keyup.enter="submit"
                        />
                        <button
                            v-if="part.can_show_hint"
                            type="button"
                            class="text-sm font-medium text-indigo-700 hover:text-indigo-900 disabled:opacity-50"
                            :disabled="busy || form.processing"
                            @click="$emit('hint', part.question_id)"
                        >
                            Show hint
                        </button>
                        <button
                            type="button"
                            class="text-sm font-medium text-rose-700 hover:text-rose-900 disabled:opacity-50"
                            :disabled="busy || form.processing"
                            @click="$emit('help', part.question_id)"
                        >
                            Need help
                        </button>
                    </div>
                    <p v-if="isWrong(part)" class="text-sm text-rose-700">Not correct — try this part again.</p>
                </template>
            </li>
        </ol>

        <div class="border-t pt-4">
            <PrimaryButton type="button" class="w-full sm:w-auto" :disabled="!canSubmit" @click="submit">
                {{ form.processing ? 'Checking…' : 'Submit' }}
            </PrimaryButton>
        </div>
    </div>
</template>

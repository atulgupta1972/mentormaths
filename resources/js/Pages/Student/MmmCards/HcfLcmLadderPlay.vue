<script setup>
import SeriesFinished from '@/Pages/Student/MmmCards/SeriesFinished.vue';
import axios from 'axios';
import { computed, nextTick, reactive, ref, watch } from 'vue';

const props = defineProps({
    exercise: { type: Object, required: true },
    card: { type: Object, required: true },
    exercise_index: { type: Number, default: 0 },
    check_url: { type: String, required: true },
    nextPart: { type: Object, default: null },
});

const emit = defineEmits(['next']);

const play = computed(() => props.exercise?.hcf_lcm_ladder || {});
const numbers = computed(() => {
    const raw = play.value.numbers || [];
    return [Number(raw[0]) || 0, Number(raw[1]) || 0];
});

/** @type {import('vue').Ref<'divide'|'stop'|'hcf'|'lcm'|'done'>} */
const phase = ref('divide');
const doneRows = ref([]);
const draft = reactive({ d: '', a: '', b: '' });
const answers = reactive({ hcf: '', lcm: '' });
const cellResults = ref({});
const message = ref('');
const stepOk = ref(false);
const submitting = ref(false);
const allCorrect = ref(false);
const divisorInput = ref(null);

const canGoNext = computed(() => {
    const total = Number(props.card?.exercises_total ?? 0);

    return total > 0 && Number(props.exercise_index ?? 0) + 1 < total;
});

const leftFactors = computed(() => doneRows.value.map((row) => row.d));
const bottomPair = computed(() => {
    if (doneRows.value.length === 0) {
        return numbers.value;
    }
    const last = doneRows.value[doneRows.value.length - 1];

    return [last.a, last.b];
});

const hcfProductHint = computed(() => {
    if (leftFactors.value.length === 0) {
        return '';
    }

    return leftFactors.value.join(' × ');
});

const lcmProductHint = computed(() => {
    const parts = [...leftFactors.value, ...bottomPair.value];

    return parts.join(' × ');
});

const reset = () => {
    phase.value = 'divide';
    doneRows.value = [];
    draft.d = '';
    draft.a = '';
    draft.b = '';
    answers.hcf = '';
    answers.lcm = '';
    cellResults.value = {};
    message.value = '';
    stepOk.value = false;
    submitting.value = false;
    allCorrect.value = false;
};

watch(() => props.exercise?.id, reset, { immediate: true });

const cleanNum = (value) => String(value ?? '')
    .replace(/[−–—﹣－]/g, '-')
    .replace(/\s+/g, '')
    .trim();

const boxClass = (key) => {
    const result = cellResults.value[key];
    if (result === true) {
        return 'border-emerald-500 bg-emerald-50';
    }
    if (result === false) {
        return 'border-rose-500 bg-rose-50';
    }

    return 'border-slate-300 bg-white';
};

const payloadRows = (includeDraft) => {
    const rows = doneRows.value.map((row) => ({
        d: String(row.d),
        a: String(row.a),
        b: String(row.b),
    }));
    if (includeDraft) {
        rows.push({
            d: cleanNum(draft.d),
            a: cleanNum(draft.a),
            b: cleanNum(draft.b),
        });
    }

    return rows;
};

const canCheckDivide = computed(() => (
    phase.value === 'divide'
    && ! allCorrect.value
    && cleanNum(draft.d) !== ''
    && cleanNum(draft.a) !== ''
    && cleanNum(draft.b) !== ''
));

const gcd = (a, b) => {
    let x = Math.abs(Number(a) || 0);
    let y = Math.abs(Number(b) || 0);
    while (y) {
        const t = y;
        y = x % y;
        x = t;
    }

    return x;
};

const focusNextDivisor = () => {
    nextTick(() => {
        divisorInput.value?.focus?.();
    });
};

const checkDivide = async () => {
    if (phase.value !== 'divide' || allCorrect.value) {
        return;
    }
    const d = Number(cleanNum(draft.d));
    const a = Number(cleanNum(draft.a));
    const b = Number(cleanNum(draft.b));
    if (! cleanNum(draft.d) || ! cleanNum(draft.a) || ! cleanNum(draft.b)) {
        message.value = 'Fill the divisor and both quotients, then check the row.';
        stepOk.value = false;
        return;
    }

    const [curA, curB] = bottomPair.value;
    const dOk = Number.isInteger(d) && d > 1 && curA % d === 0 && curB % d === 0;
    const aOk = dOk && a === curA / d;
    const bOk = dOk && b === curB / d;
    if (! dOk || ! aOk || ! bOk) {
        cellResults.value = { d: dOk, a: aOk, b: bOk };
        stepOk.value = false;
        message.value = ! dOk
            ? 'That number does not divide both. Try a common factor.'
            : 'Divisor is fine. Check both quotients: number ÷ divisor.';
        return;
    }

    const snapshot = doneRows.value.map((row) => ({ ...row }));
    doneRows.value = [...doneRows.value, { d, a, b }];
    draft.d = '';
    draft.a = '';
    draft.b = '';
    cellResults.value = {};
    const nextPair = [a, b];
    const stopNow = gcd(nextPair[0], nextPair[1]) === 1;
    phase.value = stopNow ? 'stop' : 'divide';
    stepOk.value = true;
    message.value = stopNow
        ? 'That row is right. No common factor left — tap No common.'
        : `That row is right. Now divide ${nextPair[0]} and ${nextPair[1]}.`;
    if (! stopNow) {
        focusNextDivisor();
    }

    submitting.value = true;
    try {
        const { data } = await axios.post(props.check_url, {
            exercise_id: props.exercise.id,
            step_key: 'divide',
            values: { rows: [...snapshot.map((row) => ({
                d: String(row.d),
                a: String(row.a),
                b: String(row.b),
            })), { d: String(d), a: String(a), b: String(b) }] },
        }, {
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        });
        const stillThisRow = doneRows.value.length === snapshot.length + 1
            && Number(doneRows.value[doneRows.value.length - 1]?.d) === d
            && Number(doneRows.value[doneRows.value.length - 1]?.a) === a
            && Number(doneRows.value[doneRows.value.length - 1]?.b) === b;
        if (data && data.ok === false && stillThisRow && phase.value === 'divide') {
            doneRows.value = snapshot;
            draft.d = String(d);
            draft.a = String(a);
            draft.b = String(b);
            cellResults.value = data.cell_results || { d: false, a: false, b: false };
            message.value = data.message || 'Check this row again.';
            stepOk.value = false;
            return;
        }
        if (data && data.ok && stillThisRow) {
            message.value = data.message || message.value;
            if (data.next_action === 'stop') {
                phase.value = 'stop';
            }
        }
    } catch (e) {
        if (! message.value) {
            message.value = e?.response?.data?.message
                || 'This row is saved on the ladder. Continue with the next row.';
        }
    } finally {
        submitting.value = false;
    }
};

const checkStop = async () => {
    if (phase.value !== 'stop' || submitting.value || allCorrect.value) {
        return;
    }
    submitting.value = true;
    message.value = '';
    stepOk.value = false;
    try {
        const { data } = await axios.post(props.check_url, {
            exercise_id: props.exercise.id,
            step_key: 'stop',
            value: 'no_common',
            values: { rows: payloadRows(false) },
        }, {
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        });
        cellResults.value = data.cell_results || {};
        message.value = data.message || '';
        stepOk.value = !! data.ok;
        if (data.ok) {
            phase.value = 'hcf';
        } else if (data.next_action === 'divide') {
            phase.value = 'divide';
        }
    } catch (e) {
        message.value = e?.response?.data?.message || 'Could not check. Try again.';
        stepOk.value = false;
    } finally {
        submitting.value = false;
    }
};

const checkFinal = async (which) => {
    if ((which !== 'hcf' && which !== 'lcm') || submitting.value || allCorrect.value) {
        return;
    }
    if (phase.value !== which) {
        return;
    }
    const value = cleanNum(answers[which]);
    if (value === '') {
        return;
    }
    submitting.value = true;
    message.value = '';
    stepOk.value = false;
    try {
        const { data } = await axios.post(props.check_url, {
            exercise_id: props.exercise.id,
            step_key: which,
            value,
            values: {
                rows: payloadRows(false),
                hcf: cleanNum(answers.hcf),
                lcm: cleanNum(answers.lcm),
                [which]: value,
            },
        }, {
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        });
        cellResults.value = data.cell_results || {};
        message.value = data.message || '';
        stepOk.value = !! data.ok;
        if (data.ok && which === 'hcf') {
            phase.value = 'lcm';
        }
        if (data.all_ok) {
            allCorrect.value = true;
            phase.value = 'done';
        }
    } catch (e) {
        message.value = e?.response?.data?.message || 'Could not check. Try again.';
        stepOk.value = false;
    } finally {
        submitting.value = false;
    }
};

const promptText = computed(() => {
    if (phase.value === 'divide') {
        return play.value.divide_prompt
            || 'Write the smallest common prime on the left, then both quotients. Check each row.';
    }
    if (phase.value === 'stop') {
        return play.value.stop_prompt
            || 'The bottom numbers have no common factor greater than 1. Tap No common.';
    }
    if (phase.value === 'hcf') {
        return play.value.hcf_prompt
            || 'HCF = product of the left-side divisors (circled). Write the HCF.';
    }
    if (phase.value === 'lcm') {
        return play.value.lcm_prompt
            || 'LCM = left divisors × the two bottom numbers. Write the LCM.';
    }

    return '';
});
</script>

<template>
    <div class="mt-4 space-y-4">
        <article class="rounded-xl border border-teal-200 bg-teal-50 px-4 py-3">
            <p class="text-[11px] font-extrabold uppercase tracking-wide text-teal-950">
                Ladder method — HCF and LCM in one go
            </p>
            <p class="mt-1 text-base font-medium leading-relaxed text-slate-900">
                {{ play.story || exercise.question_text }}
            </p>
        </article>

        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white px-3 py-4">
            <div class="mx-auto w-fit min-w-[14rem] font-mono text-lg font-extrabold text-slate-900 sm:text-xl">
                <div class="mb-2 flex items-center gap-3 pl-12">
                    <span class="w-12 text-center">{{ numbers[0] }}</span>
                    <span class="text-slate-400">,</span>
                    <span class="w-12 text-center">{{ numbers[1] }}</span>
                </div>

                <div
                    v-for="(row, index) in doneRows"
                    :key="`done-${index}`"
                    class="flex items-center gap-3 border-t border-slate-300 py-1.5"
                >
                    <span
                        class="flex h-10 w-10 items-center justify-center rounded-full border-2 border-amber-500 bg-amber-50 text-amber-950"
                        :title="index === 0 ? 'Left divisors multiply to give HCF' : ''"
                    >
                        {{ row.d }}
                    </span>
                    <span class="w-12 text-center">{{ row.a }}</span>
                    <span class="text-slate-400">,</span>
                    <span class="w-12 text-center">{{ row.b }}</span>
                </div>

                <div
                    v-if="phase === 'divide'"
                    class="border-t-2 border-dashed border-teal-400 py-2"
                >
                    <p class="mb-2 text-center text-[11px] font-extrabold uppercase tracking-wide text-teal-800">
                        {{ doneRows.length ? `Next row — divide ${bottomPair[0]} and ${bottomPair[1]}` : 'First row' }}
                    </p>
                    <div class="flex items-center gap-3">
                    <input
                        ref="divisorInput"
                        v-model="draft.d"
                        type="text"
                        inputmode="numeric"
                        class="h-10 w-10 rounded-full border-2 px-0 text-center font-mono text-lg font-extrabold"
                        :class="boxClass('d')"
                        placeholder="?"
                        aria-label="Common divisor"
                        autocomplete="off"
                        @keyup.enter="checkDivide"
                    >
                    <input
                        v-model="draft.a"
                        type="text"
                        inputmode="numeric"
                        class="h-10 w-12 rounded-md border-2 px-1 text-center font-mono text-lg font-extrabold"
                        :class="boxClass('a')"
                        placeholder="?"
                        aria-label="First quotient"
                        autocomplete="off"
                        @keyup.enter="checkDivide"
                    >
                    <span class="text-slate-400">,</span>
                    <input
                        v-model="draft.b"
                        type="text"
                        inputmode="numeric"
                        class="h-10 w-12 rounded-md border-2 px-1 text-center font-mono text-lg font-extrabold"
                        :class="boxClass('b')"
                        placeholder="?"
                        aria-label="Second quotient"
                        autocomplete="off"
                        @keyup.enter="checkDivide"
                    >
                    </div>
                </div>

                <div
                    v-if="phase === 'stop' || phase === 'hcf' || phase === 'lcm' || phase === 'done'"
                    class="mt-2 border-t-2 border-slate-800 pt-2 text-center text-sm font-black uppercase tracking-wide text-rose-700"
                >
                    No common
                </div>
            </div>
        </div>

        <div
            v-if="!allCorrect"
            class="space-y-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-3"
        >
            <p
                v-if="message"
                class="rounded-md px-3 py-2 text-sm font-medium"
                :class="stepOk ? 'bg-emerald-50 text-emerald-900' : 'bg-rose-50 text-rose-900'"
            >
                {{ message }}
            </p>
            <p class="text-sm font-semibold leading-relaxed text-slate-800">
                {{ promptText }}
            </p>

            <div v-if="phase === 'divide'" class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-md bg-teal-700 px-4 py-2 text-sm font-extrabold text-white hover:bg-teal-800 disabled:opacity-50"
                    :disabled="!canCheckDivide"
                    @click="checkDivide"
                >
                    {{ submitting ? 'Checking…' : 'Check row' }}
                </button>
                <button
                    type="button"
                    class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700"
                    @click="phase = 'stop'"
                >
                    No common →
                </button>
            </div>

            <div v-else-if="phase === 'stop'" class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="rounded-md bg-rose-700 px-4 py-2 text-sm font-extrabold text-white hover:bg-rose-800 disabled:opacity-50"
                    :disabled="submitting"
                    @click="checkStop"
                >
                    {{ submitting ? 'Checking…' : 'No common' }}
                </button>
                <button
                    type="button"
                    class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700"
                    @click="phase = 'divide'"
                >
                    Back to divide
                </button>
            </div>

            <div v-else-if="phase === 'hcf'" class="space-y-2">
                <p v-if="hcfProductHint" class="font-mono text-sm text-slate-600">
                    Left side: {{ hcfProductHint }}
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm font-extrabold text-slate-800">HCF =</span>
                    <input
                        v-model="answers.hcf"
                        type="text"
                        inputmode="numeric"
                        class="h-10 w-24 rounded-md border-2 px-2 text-center font-mono text-lg font-extrabold"
                        :class="boxClass('hcf')"
                        placeholder="?"
                        aria-label="HCF"
                        autocomplete="off"
                        @keyup.enter="checkFinal('hcf')"
                    >
                    <button
                        type="button"
                        class="rounded-md bg-teal-700 px-4 py-2 text-sm font-extrabold text-white hover:bg-teal-800 disabled:opacity-50"
                        :disabled="submitting || cleanNum(answers.hcf) === ''"
                        @click="checkFinal('hcf')"
                    >
                        {{ submitting ? 'Checking…' : 'Check HCF' }}
                    </button>
                </div>
            </div>

            <div v-else-if="phase === 'lcm'" class="space-y-2">
                <p v-if="lcmProductHint" class="font-mono text-sm text-slate-600">
                    All factors: {{ lcmProductHint }}
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm font-extrabold text-slate-800">LCM =</span>
                    <input
                        v-model="answers.lcm"
                        type="text"
                        inputmode="numeric"
                        class="h-10 w-28 rounded-md border-2 px-2 text-center font-mono text-lg font-extrabold"
                        :class="boxClass('lcm')"
                        placeholder="?"
                        aria-label="LCM"
                        autocomplete="off"
                        @keyup.enter="checkFinal('lcm')"
                    >
                    <button
                        type="button"
                        class="rounded-md bg-teal-700 px-4 py-2 text-sm font-extrabold text-white hover:bg-teal-800 disabled:opacity-50"
                        :disabled="submitting || cleanNum(answers.lcm) === ''"
                        @click="checkFinal('lcm')"
                    >
                        {{ submitting ? 'Checking…' : 'Check LCM' }}
                    </button>
                </div>
            </div>

            <button
                type="button"
                class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700"
                @click="reset"
            >
                Start again
            </button>
        </div>

        <div
            v-if="allCorrect"
            class="space-y-3 rounded-xl border-2 border-emerald-400 bg-emerald-50 px-4 py-4"
        >
            <p class="text-center font-mono text-2xl font-black text-emerald-950 sm:text-3xl">
                HCF = {{ answers.hcf }} &nbsp;·&nbsp; LCM = {{ answers.lcm }}
            </p>
            <p class="text-sm font-medium text-emerald-900">{{ message }}</p>
            <button
                v-if="canGoNext"
                type="button"
                class="rounded-md bg-teal-700 px-4 py-2 text-sm font-extrabold uppercase tracking-wide text-white hover:bg-teal-800"
                @click="emit('next')"
            >
                Next sum →
            </button>
            <SeriesFinished v-else :next-part="nextPart" :series-label="card.series_label" />
        </div>
    </div>
</template>

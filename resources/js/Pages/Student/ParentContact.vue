<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { openWhatsApp, normalizeWhatsAppNumber } from '@/utils/whatsapp';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    studentName: { type: String, required: true },
    hasParentMobile: { type: Boolean, required: true },
    introSent: { type: Boolean, required: true },
    blockingMessage: { type: String, required: true },
    introMessage: { type: String, required: true },
    parent: {
        type: Object,
        required: true,
    },
});

const page = usePage();
const openedWhatsApp = ref(false);

const form = useForm({
    parent_name: props.parent?.name || '',
    parent_mobile: props.parent?.mobile || '',
});

const confirmForm = useForm({});

const mobileReady = computed(() => Boolean(normalizeWhatsAppNumber(form.parent_mobile)));

const canSend = computed(() => props.hasParentMobile && mobileReady.value);

const saveParent = () => {
    form.post(route('student.parent-contact.store'), {
        preserveScroll: true,
        onSuccess: () => {
            openedWhatsApp.value = false;
        },
    });
};

const sendToParent = () => {
    if (! canSend.value) {
        return;
    }

    const mobile = props.parent?.mobile || form.parent_mobile;
    const ok = openWhatsApp(mobile, props.introMessage);
    if (ok) {
        openedWhatsApp.value = true;
    }
};

const confirmAndContinue = () => {
    confirmForm.post(route('student.parent-contact.confirm'));
};
</script>

<template>
    <Head title="Add parent mobile" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Parent mobile required
            </h2>
        </template>

        <div class="py-10">
            <div class="mx-auto max-w-xl space-y-4 sm:px-6 lg:px-8">
                <div
                    v-if="page.props.flash?.success"
                    class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900"
                >
                    {{ page.props.flash.success }}
                </div>
                <div
                    v-if="page.props.flash?.error"
                    class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900"
                >
                    {{ page.props.flash.error }}
                </div>

                <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-amber-200">
                    <div class="border-b border-amber-100 bg-amber-50 px-6 py-4">
                        <p class="text-xs font-semibold uppercase tracking-wide text-amber-800">
                            Before drills unlock
                        </p>
                        <h3 class="mt-1 text-lg font-semibold text-amber-950">
                            Add a parent number for {{ studentName }}
                        </h3>
                        <p class="mt-2 text-sm text-amber-900">
                            {{ blockingMessage }}
                        </p>
                    </div>

                    <form class="space-y-5 p-6" @submit.prevent="saveParent">
                        <div>
                            <InputLabel for="parent_name" value="Parent name *" />
                            <TextInput
                                id="parent_name"
                                v-model="form.parent_name"
                                class="mt-1 block w-full"
                                required
                                autocomplete="name"
                            />
                            <InputError class="mt-1" :message="form.errors.parent_name" />
                        </div>
                        <div>
                            <InputLabel for="parent_mobile" value="Parent mobile *" />
                            <TextInput
                                id="parent_mobile"
                                v-model="form.parent_mobile"
                                type="tel"
                                class="mt-1 block w-full"
                                required
                                placeholder="10-digit mobile"
                                autocomplete="tel"
                            />
                            <InputError class="mt-1" :message="form.errors.parent_mobile" />
                        </div>

                        <PrimaryButton type="submit" :disabled="form.processing">
                            Save parent number
                        </PrimaryButton>
                    </form>

                    <div class="space-y-3 border-t border-gray-100 bg-slate-50 px-6 py-5">
                        <p class="text-sm font-semibold text-slate-900">
                            Step 2 — send WhatsApp (required)
                        </p>
                        <p class="text-sm text-slate-600">
                            Open WhatsApp with the intro message, send it to your parent, then confirm below.
                        </p>

                        <button
                            type="button"
                            class="inline-flex w-full items-center justify-center rounded-md px-4 py-2.5 text-sm font-semibold text-white"
                            :class="canSend
                                ? 'bg-emerald-600 hover:bg-emerald-700'
                                : 'cursor-not-allowed bg-gray-300'"
                            :disabled="!canSend"
                            @click="sendToParent"
                        >
                            Send WhatsApp message
                        </button>

                        <button
                            type="button"
                            class="inline-flex w-full items-center justify-center rounded-md px-4 py-2.5 text-sm font-semibold"
                            :class="openedWhatsApp
                                ? 'bg-indigo-600 text-white hover:bg-indigo-700'
                                : 'cursor-not-allowed bg-gray-200 text-gray-500'"
                            :disabled="!openedWhatsApp || confirmForm.processing || !hasParentMobile"
                            @click="confirmAndContinue"
                        >
                            {{ confirmForm.processing ? 'Unlocking…' : 'I sent the message — continue to drills' }}
                        </button>

                        <p v-if="!hasParentMobile" class="text-xs text-slate-500">
                            Save the parent number first, then Send WhatsApp becomes available.
                        </p>
                        <p v-else-if="!openedWhatsApp" class="text-xs text-amber-800">
                            Click <span class="font-semibold">Send WhatsApp message</span> first, then confirm.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

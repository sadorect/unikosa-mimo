<script setup>
import AuthLayout from '@/Layouts/AuthLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({ dues: Array, annual: Object, bank: Object });

const naira = (kobo) => {
    const n = Math.abs(kobo) / 100;
    return '₦' + n.toLocaleString('en-NG', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
};

const owes = computed(() => props.annual.balance > 0);
const inCredit = computed(() => props.annual.balance < 0);
const showAll = ref(false);
const lines = computed(() => {
    const all = props.annual.statement ?? [];
    return showAll.value || all.length <= 8 ? all : all.slice(-8);
});
const copied = ref(false);
const copyAccount = async () => {
    try {
        await navigator.clipboard.writeText(props.bank.account_number);
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch (e) { /* clipboard unavailable: the number is on screen */ }
};
</script>

<template>
    <AuthLayout :auth="$page.props.auth" :settings="$page.props.settings">
        <Head title="My Dues" />
        <template #header><h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200">My Dues</h2></template>
        <div class="py-12">
            <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

                <!-- Annual dues balance -->
                <section class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-6">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">Annual dues</h3>

                    <p v-if="!annual.has_set" class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        Your graduating set is not on your profile yet, so your dues cannot be worked out. Please contact the association.
                    </p>
                    <p v-else-if="!annual.chargeable" class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        Your dues will appear here once your membership is approved.
                    </p>

                    <template v-else>
                        <div class="mt-3 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <span class="text-3xl font-bold"
                                :class="owes ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'">
                                {{ owes || inCredit ? naira(annual.balance) : '₦0' }}
                            </span>
                            <span class="text-sm text-gray-600 dark:text-gray-300">
                                {{ owes ? 'outstanding' : inCredit ? 'in credit' : 'You are up to date. Thank you!' }}
                            </span>
                        </div>
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                            Registration and ID card {{ naira(annual.registration_fee) }} once, then a yearly due from {{ annual.start_year }}
                            (the year after your set graduated), currently {{ naira(annual.current_rate) }} a year.
                            <template v-if="annual.on_record"> Your balance up to {{ annual.record_year }} comes from the association's dues records.</template>
                        </p>

                        <!-- Statement -->
                        <div class="mt-5 overflow-x-auto">
                            <table class="w-full min-w-[28rem] text-sm">
                                <thead>
                                    <tr class="text-left text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-700">
                                        <th class="py-2 pr-2 font-medium">Item</th>
                                        <th class="py-2 px-2 font-medium text-right">Charge</th>
                                        <th class="py-2 px-2 font-medium text-right">Paid</th>
                                        <th class="py-2 pl-2 font-medium text-right">Balance</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="!showAll && annual.statement.length > 8">
                                        <td colspan="4" class="py-2">
                                            <button type="button" @click="showAll = true"
                                                class="text-accent-600 dark:text-accent-400 hover:underline text-xs">
                                                Show all {{ annual.statement.length }} lines
                                            </button>
                                        </td>
                                    </tr>
                                    <tr v-for="line in lines" :key="line.id"
                                        class="border-b border-gray-100 dark:border-gray-700/60 text-gray-800 dark:text-gray-200">
                                        <td class="py-2 pr-2">
                                            {{ line.description }}
                                            <div v-if="line.paid_on || line.reference" class="text-xs text-gray-500 dark:text-gray-400">
                                                {{ [line.paid_on, line.method, line.reference ? 'ref ' + line.reference : null].filter(Boolean).join(' · ') }}
                                            </div>
                                        </td>
                                        <td class="py-2 px-2 text-right whitespace-nowrap">{{ line.amount > 0 ? naira(line.amount) : '' }}</td>
                                        <td class="py-2 px-2 text-right whitespace-nowrap text-green-700 dark:text-green-400">{{ line.amount < 0 ? naira(line.amount) : '' }}</td>
                                        <td class="py-2 pl-2 text-right whitespace-nowrap">{{ naira(line.balance) }}{{ line.balance < 0 ? ' CR' : '' }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </section>

                <!-- How to pay -->
                <section v-if="annual.chargeable && bank.account_number" class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-6">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">How to pay</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Pay by bank transfer to:</p>
                    <dl class="mt-3 grid grid-cols-[auto,1fr] gap-x-4 gap-y-1 text-sm">
                        <dt class="text-gray-500 dark:text-gray-400">Bank</dt>
                        <dd class="text-gray-900 dark:text-gray-100">{{ bank.bank_name }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">Account number</dt>
                        <dd class="text-gray-900 dark:text-gray-100 font-mono">
                            {{ bank.account_number }}
                            <button type="button" @click="copyAccount"
                                class="ml-2 text-xs text-accent-600 dark:text-accent-400 hover:underline font-sans">
                                {{ copied ? 'Copied' : 'Copy' }}
                            </button>
                        </dd>
                        <dt class="text-gray-500 dark:text-gray-400">Account name</dt>
                        <dd class="text-gray-900 dark:text-gray-100 break-words">{{ bank.account_name }}</dd>
                    </dl>
                    <p v-if="bank.contact_email" class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                        Then email your name, set and transfer reference to
                        <a :href="'mailto:' + bank.contact_email" class="text-accent-600 dark:text-accent-400 hover:underline break-all">{{ bank.contact_email }}</a>.
                        Your balance here is updated once the treasurer has confirmed the payment.
                    </p>
                </section>

                <!-- Other levies -->
                <section v-if="dues.length" class="space-y-4">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">Other levies</h3>
                    <div v-for="due in dues" :key="due.id"
                        class="bg-white dark:bg-gray-800 rounded-lg shadow-sm p-6 flex items-center justify-between gap-4">
                        <div class="min-w-0">
                            <div class="font-semibold text-gray-900 dark:text-gray-100">{{ due.name }}</div>
                            <div class="text-sm text-gray-500 capitalize">{{ due.frequency.replace('_', ' ') }}</div>
                            <p v-if="due.description" class="text-sm text-gray-500 mt-1">{{ due.description }}</p>
                        </div>
                        <div class="text-right shrink-0">
                            <div class="text-lg font-bold text-accent-600">{{ due.currency }} {{ (due.amount / 100).toFixed(2) }}</div>
                            <Link :href="route('payments.dues.show', due.id)"
                                class="inline-block mt-2 bg-accent-500 hover:bg-accent-600 text-white text-sm font-semibold py-1.5 px-4 rounded-lg transition">
                                Pay Now
                            </Link>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </AuthLayout>
</template>

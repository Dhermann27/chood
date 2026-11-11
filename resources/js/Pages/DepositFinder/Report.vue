<script setup>
import {Head} from '@inertiajs/vue3';
import {ref} from 'vue'
import axios from 'axios'
import {VueDatePicker} from '@vuepic/vue-datepicker';
import '@vuepic/vue-datepicker/dist/main.css';

const date = ref(new Date().toLocaleDateString('en-CA'));
const errorMessage = ref(null);
const started = ref(false);
const reportId = ref(null);
const results = ref({});


function formatCurrency(value) {
    return new Intl.NumberFormat('en-US', {style: 'currency', currency: 'USD'}).format(value);
}

async function handleSubmit() {
    started.value = true;
    results.value = [];
    errorMessage.value = null;
    try {
        const response = await axios.post('/reports/deposit/fetch',
            {date: date.value},
            {headers: {'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')}}
        );

        reportId.value = response.data.id;
        results.value = {};
        pollResults(reportId.value);
    } catch (error) {
        started.value = false;
        if (error.response?.status === 419) {
            if (confirm('Your session has expired. Reload the page?')) window.location.reload();
        } else {
            errorMessage.value = error.response?.data?.output || error.message || 'Server error';
        }
    }
}

function pollResults(reportId) {
    let pollInterval;
    pollInterval = setInterval(async () => {
        try {
            const response = await axios.get('/reports/deposit/results/' + reportId);
            results.value = response.data.data ?? {};
            if (results.value.complete) {
                started.value = false;
                clearInterval(pollInterval);
            }
        } catch (error) {
            errorMessage.value = error.response?.data?.output || 'Error fetching results';
            clearInterval(pollInterval);
        }
    }, 3000);
}

function stripLocation(name) {
    return name.replace(/\s*@?\s*Crestwood MO(\s*\|)?/g, '').trim();
}

async function copyFullReport(e) {
    const node = document.getElementById('report-table-wrapper');
    if (!node) return;

    const clone = node.cloneNode(true);
    clone.querySelector('button')?.remove();
    clone.querySelectorAll('.fa-clipboard, [data-icon="clipboard"]').forEach(el => el.remove());

    const style = document.createElement('style');
    style.textContent = `
    table { border-collapse: collapse; width: 100%; font-family: FuturaBook, sans-serif; }
    th, td.font-semibold { font-weight: 600 }
    thead tr:first-child { background-color: #f0f0f0; }
    th, td { padding: 8px; border: 1px solid #ccc; }
    tbody tr:nth-child(even) { background-color: #f9f9f9; }
    tbody tr:nth-child(odd) { background-color: #ffffff; }
    td.text-right { text-align: right; }
    td.text-center { text-align: center; }
  `;
    clone.prepend(style);
    e.currentTarget.textContent = 'Copied!';
    try {
        await navigator.clipboard.write([
            new ClipboardItem({
                'text/html': new Blob([clone.outerHTML], {type: 'text/html'}),
                'text/plain': new Blob([clone.textContent ?? ''], {type: 'text/plain'}),
            }),
        ]);
    } catch (err) {
        console.error('Copy failed:', err);
    }
}
</script>

<template>
    <Head title="Deposit Finder"/>
    <div class="flex items-center justify-center min-h-screen bg-greyhound">
        <div class="w-full max-w-full flex flex-col items-center">
            <div class="w-1/2 max-w-full min-w-0 p-8 space-y-8 bg-white shadow-md rounded-lg">
                <h2 class="text-2xl font-header text-center">Daily Deposit Finder</h2>
                <div class="bg-sunshine border-l-4 p-4 mt-4 rounded">
                    <p class="font-medium">Important:</p>
                    <p>This tool is for novelty purposes only. It was not created or supported by Camp Bow Wow or
                        Propelled Brands; contact a franchisee with questions. Your login information is not saved and
                        the data is not collected in any way.</p>
                </div>
                <form @submit.prevent="handleSubmit" class="space-y-6">
                    <div>
                        <label class="block font-medium text-greyhound">Date</label>
                        <VueDatePicker v-model="date" :enable-time-picker="false" auto-apply
                                       model-type="yyyy-MM-dd" :formats="{input: 'MM/dd/yyyy'}"
                                       :hide-input-icon="true" :clearable="false"
                                       input-class-name="mt-1 px-4 py-2 border border-greyhound rounded-lg shadow-sm focus:outline-none focus:ring-2 focus:ring-caregiver focus:border-caregiver"/>
                    </div>

                    <div v-if="errorMessage" class="p-4 mb-4 bg-alerted border rounded">
                        {{ errorMessage }}
                    </div>

                    <div>
                        <button type="submit" class="w-full px-4 py-2 text-white bg-caregiver rounded-lg shadow-sm">
                            Search
                        </button>
                    </div>
                </form>
            </div>

            <div v-if="started || Object.keys(results).length > 0" id="report-table-wrapper"
                 class="w-2/3 max-w-full min-w-0 mt-8 p-8 bg-white shadow-md rounded-lg">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-xl font-subheader uppercase">Date: {{ results?.report_date ?? date }}</h3>
                    <button id="copy-report-button" @click="copyFullReport($event)" :disabled="started"
                            class="w-1/3 px-4 py-2 bg-caregiver text-white text-sm rounded shadow disabled:opacity-50 disabled:cursor-not-allowed">
                        Copy Report to Clipboard
                    </button>
                </div>
                <table class="min-w-full table-auto bg-white rounded-lg">
                    <thead>
                    <tr class="bg-greyhound border-b text-center text-white font-subheader uppercase">
                        <th class="px-4 py-2 text-left" rowspan="2">Category</th>
                        <th class="px-4 py-2" colspan="2">Paid</th>
                        <th class="px-4 py-2" colspan="2">Used</th>
                    </tr>
                    <tr class="bg-greyhound border-b text-center text-white font-subheader uppercase">
                        <th class="px-4 py-2">Quantity</th>
                        <th class="px-4 py-2">Amount</th>
                        <th class="px-4 py-2">Quantity</th>
                        <th class="px-4 py-2">Amount</th>
                    </tr>
                    </thead>
                    <tbody>

                    <!-- Overall -->
                    <tr class="bg-greyhound">
                        <td colspan="5" class="text-lg text-white font-subheader uppercase">Overall</td>
                    </tr>
                    <template v-if="!('services' in results)">
                        <tr>
                            <td colspan="5" class="text-center py-4">
                                <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                 class="text-6xl text-greyhound py-5"/>
                            </td>
                        </tr>
                    </template>
                    <template v-else>
                        <tr class="border-b">
                            <td class="font-semibold">Total</td>
                            <td class="text-center">{{ results.overall_paid.qty }}</td>
                            <td class="text-right font-semibold">{{ formatCurrency(results.overall_paid.total) }}</td>
                            <template v-if="results.occupancy?.total != null">
                                <td class="text-center">{{ results.occupancy.total }}</td>
                                <td class="text-right font-semibold">{{ formatCurrency(results.accrual_total.total) }}</td>
                            </template>
                            <template v-else>
                                <td colspan="2" class="text-center">
                                    <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                     class="text-xl text-greyhound py-2"/>
                                </td>
                            </template>
                        </tr>
                    </template>

                    <!-- Services -->
                    <tr class="bg-greyhound">
                        <td colspan="5" class="text-lg text-white font-subheader uppercase">Services</td>
                    </tr>
                    <template v-if="!('services' in results)">
                        <tr>
                            <td colspan="5" class="text-center">
                                <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                 class="text-6xl text-greyhound py-5"/>
                            </td>
                        </tr>
                    </template>
                    <template v-else-if="Object.keys(results?.combined_services || {}).length > 0">
                        <tr v-for="(row, name) in results.combined_services" :key="name" class="border-b">
                            <td>{{ name }}</td>
                            <td class="text-center">{{ row.sold_qty }}</td>
                            <td class="text-right">{{ formatCurrency(row.sold_total) }}</td>
                            <template v-if="'boarding_accrual' in results">
                                <td class="text-center">{{ row.used_qty || 0 }}</td>
                                <td class="text-right">{{ formatCurrency(row.used_total) }}</td>
                            </template>
                            <template v-else>
                                <td colspan="2" class="text-center">
                                    <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                     class="text-xl text-greyhound"/>
                                </td>
                            </template>
                        </tr>
                    </template>

                    <!-- Other -->
                    <tr class="bg-greyhound">
                        <td colspan="5" class="text-lg text-white font-subheader uppercase">Other</td>
                    </tr>
                    <template v-if="!('tips' in results)">
                        <tr>
                            <td colspan="5" class="text-center">
                                <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                 class="text-6xl text-greyhound py-5"/>
                            </td>
                        </tr>
                    </template>
                    <template v-else>
                        <tr v-if="results?.tips" class="border-b">
                            <td>Tips Payable</td>
                            <td class="text-center">{{ results.tips.qty }}</td>
                            <td class="text-right">{{ formatCurrency(results.tips.total) }}</td>
                            <td>&nbsp;</td>
                            <td>&nbsp;</td>
                        </tr>
                        <tr class="border-b">
                            <td>Orientations</td>
                            <template v-if="'interview_qty' in (results.orientations ?? {})">
                                <td class="text-center">{{ results.orientations.interview_qty }}</td>
                                <td class="text-right">{{ formatCurrency(0) }}</td>
                                <td class="text-center">{{ results.orientations.pkg_qty }}</td>
                                <td class="text-right">{{ formatCurrency(results.orientations.pkg_total) }}</td>
                            </template>
                            <template v-else>
                                <td colspan="4" class="text-center">
                                    <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                     class="text-xl text-greyhound py-2"/>
                                </td>
                            </template>
                        </tr>
                    </template>

                    <!-- Packages -->
                    <tr class="bg-greyhound">
                        <td colspan="5" class="text-lg text-white font-subheader uppercase">Packages</td>
                    </tr>
                    <template v-if="!('packages' in results)">
                        <tr>
                            <td colspan="5" class="text-center">
                                <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                 class="text-6xl text-greyhound py-5"/>
                            </td>
                        </tr>
                    </template>
                    <template v-else-if="Object.keys(results?.combined_packages || {}).length > 0">
                        <tr v-for="(row, name) in results.combined_packages" :key="name" class="border-b">
                            <td>{{ stripLocation(name) }}</td>
                            <td class="text-center">{{ row.sold_qty }}</td>
                            <td class="text-right">{{ formatCurrency(row.sold_total) }}</td>
                            <template v-if="'boarding_accrual' in results">
                                <td class="text-center">{{ row.used_qty }}</td>
                                <td class="text-right">{{ formatCurrency(row.used_total) }}</td>
                            </template>
                            <template v-else>
                                <td colspan="2" class="text-center">
                                    <FontAwesomeIcon :icon="['fas', 'spinner-third']" spin
                                                     class="text-xl text-greyhound py-2"/>
                                </td>
                            </template>
                        </tr>
                    </template>
                    <tr v-else class="border-b">
                        <td colspan="5">No packages found for the specified date.</td>
                    </tr>

                    </tbody>
                </table>
            </div>

        </div>
    </div>
</template>

<style scoped>
td {
    padding: 2px 4px 2px 4px;
    white-space: nowrap;
}

:deep(.dp--input) {
    font-family: FuturaBook, sans-serif;
}

:deep(.dp--clear-btn) {
    display: none;
}
</style>

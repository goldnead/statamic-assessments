<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Header, Listing, Button, DropdownItem, ConfirmationModal, EmptyStateMenu, EmptyStateItem, Icon,
} from '@statamic/cms/ui';

const props = defineProps([
    'title',
    'quotes',    // [{ id, text, name, assessment, permission, created_at, date, revoke_url }]
    'columns',   // Array<Column>
    'indexUrl',
]);

const isEmpty = computed(() => props.quotes.length === 0);
const toRevoke = ref(null);

function reloadPage() {
    router.reload({ preserveScroll: true });
}

async function copy(row) {
    try {
        await navigator.clipboard.writeText(`„${row.text}“ ${row.name}`);
        Statamic.$toast.success(__('assessments::cp.copied'));
    } catch {
        Statamic.$toast.error(__('assessments::cp.copy_failed'));
    }
}

function revoke() {
    router.post(toRevoke.value.revoke_url, {}, {
        preserveScroll: true,
        onFinish: () => { toRevoke.value = null; },
    });
}
</script>

<template>
    <Head :title="[title, __('Assessments')]" />

    <div class="max-w-page mx-auto">
        <template v-if="isEmpty">
            <header class="py-8 pt-16 text-center">
                <h1 class="text-[25px] font-medium antialiased flex justify-center items-center gap-2 sm:gap-3">
                    <Icon name="clipboard-check" class="size-5 text-gray-500" />{{ title }}
                </h1>
            </header>
            <EmptyStateMenu :heading="__('assessments::cp.quotes_empty')">
                <EmptyStateItem
                    :href="indexUrl"
                    icon="clipboard-check"
                    :heading="__('Assessments')"
                    :description="__('assessments::cp.quotes_help')"
                />
            </EmptyStateMenu>
        </template>

        <template v-else>
            <Header :title="title" icon="clipboard-check">
                <Button :text="__('Assessments')" :href="indexUrl" />
            </Header>

            <p class="mb-3 text-sm text-gray-500 dark:text-gray-400">{{ __('assessments::cp.quotes_help') }}</p>

            <Listing
                :items="quotes"
                :columns="columns"
                sort-column="created_at"
                sort-direction="desc"
                preferences-prefix="assessments.quotes"
                @refreshing="reloadPage"
            >
                <template #cell-text="{ row }">
                    <span class="block max-w-prose whitespace-pre-line">{{ row.text }}</span>
                </template>

                <template #cell-date="{ row }">
                    <span class="tabular-nums text-gray-600 dark:text-gray-400" :title="row.permission">{{ row.date }}</span>
                </template>

                <template #prepended-row-actions="{ row }">
                    <DropdownItem :text="__('assessments::cp.copy')" icon="clipboard" @click="copy(row)" />
                    <DropdownItem :text="__('assessments::messages.quote_revoke')" icon="trash" variant="destructive" @click="toRevoke = row" />
                </template>
            </Listing>
        </template>

        <ConfirmationModal
            :open="toRevoke !== null"
            :title="__('assessments::messages.quote_revoke')"
            :body-text="__('assessments::cp.revoke_confirm')"
            danger
            :button-text="__('assessments::messages.quote_revoke')"
            @cancel="toRevoke = null"
            @confirm="revoke"
        />
    </div>
</template>

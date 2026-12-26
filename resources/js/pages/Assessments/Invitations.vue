<script setup>
import { ref } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Header, Listing, Panel, Card, Alert, Button, Field, Input, DropdownItem, ConfirmationModal,
} from '@statamic/cms/ui';

const props = defineProps([
    'assessment',   // { title, published, url }
    'invitations',  // [{ id, label, email, url|null, delete_url|null, responses, created_at, date }]
    'columns',      // Array<Column>
    'storeUrl',
    'indexUrl',
    'canEdit',
]);

const label = ref('');
const error = ref(null);

function reloadPage() {
    router.reload({ preserveScroll: true });
}

async function copy(url) {
    try {
        await navigator.clipboard.writeText(url);
        Statamic.$toast.success(__('assessments::cp.copied'));
    } catch {
        Statamic.$toast.error(__('assessments::cp.copy_failed'));
    }
}

function create() {
    if (! label.value.trim()) return;

    router.post(props.storeUrl, { label: label.value }, {
        preserveScroll: true,
        onError: (errors) => { error.value = errors.label || null; },
        onSuccess: () => { label.value = ''; error.value = null; },
    });
}

const toErase = ref(null);

function erase() {
    router.delete(toErase.value.delete_url, {
        preserveScroll: true,
        onFinish: () => { toErase.value = null; },
    });
}
</script>

<template>
    <Head :title="[__('assessments::cp.links'), assessment.title, __('Assessments')]" />

    <div class="max-w-page mx-auto">
        <Header :title="`${assessment.title}: ${__('assessments::cp.links')}`" icon="clipboard-check">
            <Button :text="__('Assessments')" :href="indexUrl" />
        </Header>

        <Alert v-if="!assessment.published" variant="warning" :text="__('assessments::cp.links_draft')" class="mb-4" />

        <Panel :heading="__('assessments::cp.link_general')">
            <Card>
                <Field :label="__('assessments::messages.column_link')" :instructions="__('assessments::cp.link_general_help')">
                    <div class="flex items-center gap-2">
                        <Input :model-value="assessment.url" read-only class="flex-1" />
                        <Button :text="__('assessments::cp.copy')" @click="copy(assessment.url)" />
                    </div>
                </Field>
            </Card>
        </Panel>

        <Panel v-if="canEdit" :heading="__('assessments::cp.link_new')" class="mt-6">
            <Card>
                <form @submit.prevent="create">
                    <Field :label="__('assessments::messages.column_for')" :error="error" :instructions="__('assessments::cp.link_new_help')">
                        <div class="flex items-center gap-2">
                            <Input v-model="label" class="flex-1" maxlength="150" />
                            <Button type="submit" variant="primary" :text="__('assessments::cp.link_create')" :disabled="!label.trim()" />
                        </div>
                    </Field>
                </form>
            </Card>
        </Panel>

        <Listing
            v-if="invitations.length"
            class="mt-6"
            :items="invitations"
            :columns="columns"
            sort-column="created_at"
            sort-direction="desc"
            preferences-prefix="assessments.invitations"
            @refreshing="reloadPage"
        >
            <template #cell-label="{ row }">
                <span class="font-medium">{{ row.label }}</span>
                <span v-if="row.email && row.email !== row.label" class="block text-xs text-gray-500 dark:text-gray-400">{{ row.email }}</span>
            </template>

            <template #cell-url="{ row }">
                <Button v-if="row.url" size="sm" variant="ghost" :text="__('assessments::cp.copy')" @click="copy(row.url)" />
                <span v-else>–</span>
            </template>

            <template #cell-responses="{ row }">
                <span class="tabular-nums">{{ row.responses }}</span>
            </template>

            <template #prepended-row-actions="{ row }">
                <DropdownItem v-if="row.url" :text="__('Preview')" icon="eye" :href="row.url" target="_blank" />
                <DropdownItem v-if="row.delete_url" :text="__('Delete')" icon="trash" variant="destructive" @click="toErase = row" />
            </template>
        </Listing>

        <ConfirmationModal
            :open="toErase !== null"
            :title="__('assessments::cp.erase_link')"
            :body-text="__('assessments::cp.erase_link_confirm')"
            danger
            :button-text="__('Delete')"
            @cancel="toErase = null"
            @confirm="erase"
        />
    </div>
</template>

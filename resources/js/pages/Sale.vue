<script setup>
import { ref } from 'vue';
import { Head, router } from '@statamic/cms/inertia';
import {
    Alert,
    Badge,
    Button,
    Card,
    CommandPaletteItem,
    ConfirmationModal,
    Dropdown,
    DropdownItem,
    DropdownMenu,
    Field,
    Header,
    Heading,
    Input,
    Listing,
    Panel,
    PanelHeader,
    Subheading,
} from '@statamic/cms/ui';

const props = defineProps({
    title: { type: String, required: true },
    when: { type: String, required: true },
    place: { type: String, default: null },
    seller: { type: String, required: true },
    status: { type: Object, required: true },
    figures: { type: Array, required: true },
    types: { type: Array, required: true },
    saleUrl: { type: String, required: true },
    doorUrl: { type: String, default: null },
    ordersUrl: { type: String, required: true },
    orderColumns: { type: Array, required: true },
    actionUrl: { type: String, required: true },
    guestsUrl: { type: String, required: true },
    indexUrl: { type: String, required: true },
    editUrl: { type: String, default: null },
    renewDoorUrl: { type: String, default: null },
    deleteUrl: { type: String, default: null },
    refundUrl: { type: String, default: null },
    refundCount: { type: Number, default: 0 },
});

// 'delete', 'door' or 'refund', while the question is open.
const asking = ref(null);

function confirmed() {
    ({
        delete: () => router.delete(props.deleteUrl),
        door: () => router.post(props.renewDoorUrl, {}, { preserveScroll: true }),
        refund: () => router.post(props.refundUrl, {}, { preserveScroll: true }),
    })[asking.value]();
    asking.value = null;
}

// The listing fetches its rows itself. What stands above them changes as well
// when somebody cancels an order.
function reloadFigures() {
    router.reload({ only: ['figures', 'types', 'status', 'refundUrl', 'refundCount', 'deleteUrl'], preserveScroll: true });
}
</script>

<template>
    <Head :title="[title, __('tickets::cp.nav')]" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="title" icon="media-ticket">
            <Dropdown>
                <DropdownMenu>
                    <!-- A download, which Inertia would try to open as a page. -->
                    <DropdownItem :text="__('tickets::cp.download_guests')" icon="download" :href="guestsUrl" target="_blank" />
                    <DropdownItem
                        v-if="doorUrl && renewDoorUrl"
                        :text="__('tickets::cp.door_renew')"
                        icon="sync"
                        @click="asking = 'door'"
                    />
                    <DropdownItem
                        v-if="deleteUrl"
                        :text="__('tickets::cp.delete_sale')"
                        icon="trash"
                        variant="destructive"
                        @click="asking = 'delete'"
                    />
                </DropdownMenu>
            </Dropdown>
            <CommandPaletteItem
                v-if="editUrl"
                category="Actions"
                :text="__('tickets::cp.edit')"
                icon="edit"
                :url="editUrl"
                prioritize
                v-slot="{ text, url }"
            >
                <Button :href="url" :text="text" variant="primary" />
            </CommandPaletteItem>
        </Header>

        <Alert v-if="refundUrl" variant="warning" :heading="__('tickets::cp.refund_all_heading')" class="mb-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <span>{{ __n('tickets::cp.refund_all_text', refundCount) }}</span>
                <Button :text="__('tickets::cp.refund_all')" size="sm" @click="asking = 'refund'" />
            </div>
        </Alert>

        <Panel>
            <PanelHeader class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <Heading :text="when" />
                    <Subheading :text="[place, seller].filter(Boolean).join(' · ')" />
                </div>
                <Badge pill :color="status.color" :text="status.label" />
            </PanelHeader>
            <Card>
                <dl class="flex flex-wrap gap-x-10 gap-y-4">
                    <div v-for="figure in figures" :key="figure.label">
                        <dt class="text-sm text-gray-600 dark:text-gray-400">{{ figure.label }}</dt>
                        <dd class="text-2xl font-medium tabular-nums">{{ figure.value }}</dd>
                    </div>
                </dl>
                <ul class="mt-6 text-sm">
                    <li v-for="type in types" :key="type.id" class="flex flex-wrap items-center gap-2 py-1">
                        <span>{{ type.name }}, {{ type.price }}</span>
                        <span class="tabular-nums text-gray-600 dark:text-gray-400">{{ type.taken }}</span>
                        <Badge v-if="!type.active" pill :text="__('tickets::cp.inactive')" />
                    </li>
                </ul>
            </Card>
        </Panel>

        <Panel :heading="__('tickets::cp.links')">
            <Card class="space-y-6">
                <Field :label="__('tickets::cp.sale_link')">
                    <Input :model-value="saleUrl" read-only copyable />
                </Field>
                <Field v-if="doorUrl" :label="__('tickets::cp.door_link')" :instructions="__('tickets::cp.door_help')">
                    <Input :model-value="doorUrl" read-only copyable />
                </Field>
            </Card>
        </Panel>

        <Heading size="lg" :text="__('tickets::cp.orders')" class="mb-3" />
        <Listing
            :url="ordersUrl"
            :columns="orderColumns"
            :action-url="actionUrl"
            :allow-presets="false"
            sort-column="created_at"
            sort-direction="desc"
            @refreshing="reloadFigures"
        >
            <template #cell-name="{ row }">
                <div>{{ row.name }}</div>
                <div class="text-sm text-gray-600 dark:text-gray-400">{{ row.email }}</div>
            </template>
            <template #cell-tickets="{ row }">
                <div>{{ row.tickets }}</div>
                <div v-if="row.checked_in" class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('tickets::cp.checked_in') }}: {{ row.checked_in }}
                </div>
            </template>
            <template #cell-total_cent="{ row }">
                <div class="tabular-nums whitespace-nowrap">{{ row.total_cent }}</div>
                <div v-if="row.refunded" class="text-sm tabular-nums whitespace-nowrap text-gray-600 dark:text-gray-400">
                    {{ row.refunded }}
                </div>
            </template>
            <template #cell-status="{ row }">
                <span class="flex flex-wrap gap-2">
                    <Badge pill :color="row.color" :text="row.status" />
                    <Badge v-if="row.problem" pill color="red" :text="row.problem" />
                    <Badge v-if="row.not_mailed" pill color="amber" :text="__('tickets::cp.not_mailed')" />
                </span>
            </template>
            <template #prepended-row-actions="{ row }">
                <DropdownItem :text="__('tickets::cp.open_order')" icon="external-link" :href="row.url" target="_blank" />
            </template>
        </Listing>

        <ConfirmationModal
            :open="asking === 'delete'"
            :title="__('tickets::cp.delete_sale')"
            :body-text="__('tickets::cp.delete_sale_confirm')"
            :button-text="__('tickets::cp.delete')"
            danger
            @update:open="(open) => open || (asking = null)"
            @confirm="confirmed"
        />
        <ConfirmationModal
            :open="asking === 'door'"
            :title="__('tickets::cp.door_renew')"
            :body-text="__('tickets::cp.door_renew_confirm')"
            :button-text="__('tickets::cp.door_renew')"
            @update:open="(open) => open || (asking = null)"
            @confirm="confirmed"
        />
        <ConfirmationModal
            :open="asking === 'refund'"
            :title="__('tickets::cp.refund_all')"
            :body-text="__n('tickets::cp.refund_all_confirm', refundCount)"
            :button-text="__('tickets::cp.refund_all')"
            danger
            @update:open="(open) => open || (asking = null)"
            @confirm="confirmed"
        />
    </div>
</template>

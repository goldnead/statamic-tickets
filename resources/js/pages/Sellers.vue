<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@statamic/cms/inertia';
import {
    Button,
    CommandPaletteItem,
    ConfirmationModal,
    DropdownItem,
    EmptyStateItem,
    EmptyStateMenu,
    Header,
    Icon,
    Listing,
} from '@statamic/cms/ui';

defineProps({
    sellers: { type: Array, required: true },
    columns: { type: Array, required: true },
    createUrl: { type: String, required: true },
});

const deleting = ref(null);

function destroy() {
    router.delete(deleting.value);
    deleting.value = null;
}

const disconnecting = ref(null);

function disconnect() {
    router.delete(disconnecting.value);
    disconnecting.value = null;
}
</script>

<template>
    <Head :title="[__('tickets::cp.sellers'), __('tickets::cp.nav')]" />

    <div class="max-w-page mx-auto">
        <template v-if="sellers.length === 0">
            <header class="py-8 pt-16 text-center">
                <h1 class="text-[25px] font-medium antialiased flex justify-center items-center gap-2 sm:gap-3">
                    <Icon name="users" class="size-5 text-gray-500" />{{ __('tickets::cp.sellers') }}
                </h1>
            </header>

            <EmptyStateMenu :heading="__('tickets::cp.empty_heading')">
                <EmptyStateItem
                    :href="createUrl"
                    icon="users"
                    :heading="__('tickets::cp.create_seller')"
                    :description="__('tickets::cp.empty_seller')"
                />
            </EmptyStateMenu>
        </template>

        <template v-else>
            <Header :title="__('tickets::cp.sellers')" icon="users">
                <CommandPaletteItem
                    category="Actions"
                    :text="__('tickets::cp.create_seller')"
                    icon="users"
                    :url="createUrl"
                    v-slot="{ text, url }"
                >
                    <Button :href="url" :text="text" variant="primary" />
                </CommandPaletteItem>
            </Header>

            <Listing
                :items="sellers"
                :columns="columns"
                :allow-presets="false"
                sort-column="name"
                @refreshing="router.reload()"
            >
                <template #cell-name="{ row }">
                    <Link :href="row.editUrl">{{ row.name }}</Link>
                </template>
                <template #prepended-row-actions="{ row }">
                    <DropdownItem :text="__('tickets::cp.edit')" icon="edit" :href="row.editUrl" />
                    <DropdownItem
                        v-if="row.connectUrl"
                        :text="__('tickets::cp.mollie.connect')"
                        icon="link"
                        @click="router.post(row.connectUrl)"
                    />
                    <DropdownItem
                        v-if="row.disconnectUrl"
                        :text="__('tickets::cp.mollie.disconnect')"
                        icon="x-square"
                        @click="disconnecting = row.disconnectUrl"
                    />
                    <DropdownItem
                        v-if="row.deleteUrl"
                        :text="__('tickets::cp.delete')"
                        icon="trash"
                        variant="destructive"
                        @click="deleting = row.deleteUrl"
                    />
                </template>
            </Listing>
        </template>

        <ConfirmationModal
            :open="deleting !== null"
            :title="__('tickets::cp.delete_seller')"
            :body-text="__('tickets::cp.delete_seller_confirm')"
            :button-text="__('tickets::cp.delete')"
            danger
            @update:open="(open) => open || (deleting = null)"
            @confirm="destroy"
        />
        <ConfirmationModal
            :open="disconnecting !== null"
            :title="__('tickets::cp.mollie.disconnect')"
            :body-text="__('tickets::cp.mollie.disconnect_confirm')"
            :button-text="__('tickets::cp.mollie.disconnect')"
            danger
            @update:open="(open) => open || (disconnecting = null)"
            @confirm="disconnect"
        />
    </div>
</template>

<script setup>
import { Head, Link, router } from '@statamic/cms/inertia';
import { Badge, Button, CommandPaletteItem, EmptyStateItem, EmptyStateMenu, Header, Icon, Listing } from '@statamic/cms/ui';

defineProps({
    sales: { type: Array, required: true },
    columns: { type: Array, required: true },
    createUrl: { type: String, default: null },
    sellerUrl: { type: String, default: null },
});
</script>

<template>
    <Head :title="__('tickets::cp.nav')" />

    <div class="max-w-page mx-auto">
        <template v-if="sales.length === 0">
            <header class="py-8 pt-16 text-center">
                <h1 class="text-[25px] font-medium antialiased flex justify-center items-center gap-2 sm:gap-3">
                    <Icon name="media-ticket" class="size-5 text-gray-500" />{{ __('tickets::cp.nav') }}
                </h1>
            </header>

            <EmptyStateMenu :heading="__('tickets::cp.empty_heading')">
                <EmptyStateItem
                    v-if="sellerUrl"
                    :href="sellerUrl"
                    icon="users"
                    :heading="__('tickets::cp.create_seller')"
                    :description="__('tickets::cp.empty_seller')"
                />
                <EmptyStateItem
                    v-else-if="createUrl"
                    :href="createUrl"
                    icon="media-ticket"
                    :heading="__('tickets::cp.create_sale')"
                    :description="__('tickets::cp.empty_sale')"
                />
            </EmptyStateMenu>
        </template>

        <template v-else>
            <Header :title="__('tickets::cp.nav')" icon="media-ticket">
                <CommandPaletteItem
                    v-if="createUrl"
                    category="Actions"
                    :text="__('tickets::cp.create_sale')"
                    icon="media-ticket"
                    :url="createUrl"
                    v-slot="{ text, url }"
                >
                    <Button :href="url" :text="text" variant="primary" />
                </CommandPaletteItem>
            </Header>

            <Listing
                :items="sales"
                :columns="columns"
                :allow-presets="false"
                sort-column="starts_at"
                sort-direction="desc"
                @refreshing="router.reload()"
            >
                <template #cell-title="{ row }">
                    <Link :href="row.url">{{ row.title }}</Link>
                </template>
                <!-- The value is ISO, so that sorting works. -->
                <template #cell-starts_at="{ row }">{{ row.when }}</template>
                <template #cell-sold="{ row }">
                    <span class="tabular-nums whitespace-nowrap">{{ row.sold }} / {{ row.capacity }}</span>
                </template>
                <template #cell-status="{ row }">
                    <Badge pill :color="row.status.color" :text="row.status.label" />
                </template>
            </Listing>
        </template>
    </div>
</template>

import { inertia } from '@statamic/cms/api';

import Sale from './pages/Sale.vue';
import Sales from './pages/Sales.vue';
import Sellers from './pages/Sellers.vue';

// `events::SetupRequired`, for a site that has not migrated yet, comes from
// statamic-events, which this addon requires.
Statamic.booting(() => {
    inertia.register('tickets::Sales', Sales);
    inertia.register('tickets::Sale', Sale);
    inertia.register('tickets::Sellers', Sellers);
});

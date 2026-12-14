import { MenuItem, Widget, ExtensionComponent, ActionButton } from '@fleetbase/ember-core/contracts';

const ENGINE = '@fleetbase/rentals-engine';

/**
 * The rental figures offered on dashboards. All six are on the Rentals dashboard by default;
 * utilisation and vehicles out can also be added to the Fleet-Ops and console dashboards.
 */
export const FIGURE_WIDGETS = [
    {
        id: 'rentals-utilisation-widget',
        name: 'Rental utilisation',
        description: 'Share of available vehicle days on rent.',
        icon: 'gauge-high',
        component: 'widget/rentals-utilisation',
        order: 10,
        shared: true,
    },
    {
        id: 'rentals-vehicles-out-widget',
        name: 'Vehicles out on rent',
        description: 'Vehicles on rent now, of the rental fleet.',
        icon: 'car-side',
        component: 'widget/rentals-vehicles-out',
        order: 20,
        shared: true,
    },
    {
        id: 'rentals-returns-widget',
        name: 'Rental returns due',
        description: 'Returns due today, and returns overdue.',
        icon: 'arrow-rotate-left',
        component: 'widget/rentals-returns',
        order: 30,
    },
    { id: 'rentals-revenue-widget', name: 'Rental revenue', description: 'Charges on rentals closed in the period.', icon: 'sack-dollar', component: 'widget/rentals-revenue', order: 40 },
    {
        id: 'rentals-average-length-widget',
        name: 'Average rental length',
        description: 'Average days on rent for rentals that started in the period.',
        icon: 'clock',
        component: 'widget/rentals-average-length',
        order: 50,
    },
    {
        id: 'rentals-deposits-widget',
        name: 'Deposits to refund',
        description: 'Deposits held, and how many are due back.',
        icon: 'hand-holding-dollar',
        component: 'widget/rentals-deposits',
        order: 60,
    },
];

/** Open the rentals list narrowed to one customer or contact. */
export function openCustomerRentals(ctx) {
    const customer = ctx?.resource;
    const uuid = customer?.id ?? customer?.uuid;
    if (!uuid) {
        return;
    }
    return ctx.owner.lookup('service:router').transitionTo('console.rentals.rentals.index', { queryParams: { customer: uuid, status: null, page: 1 } });
}

export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('universe/menu-service');

        // Vehicle Rentals is a workspace of its own, opened from the console header.
        menuService.registerHeaderMenuItem('Rentals', 'console.rentals', {
            icon: 'key',
            priority: 5,
            description: 'Rent out your Fleet-Ops vehicles: bookings, check-out and check-in, charges and invoices.',
            shortcuts: [
                {
                    title: 'Today',
                    description: 'Pick-ups due, returns due, overdue returns and vehicles out.',
                    icon: 'sun',
                    route: 'console.rentals.today',
                },
                {
                    title: 'Calendar',
                    description: 'Every rentable vehicle by day, with its bookings.',
                    icon: 'calendar-days',
                    route: 'console.rentals.calendar',
                },
                {
                    title: 'Rentals',
                    description: 'Every rental, from quote to closed.',
                    icon: 'file-contract',
                    route: 'console.rentals.rentals',
                },
                {
                    title: 'Rental reports',
                    description: 'Utilisation, revenue, hire register, damage, overdue returns and deposits.',
                    icon: 'chart-line',
                    route: 'console.rentals.analytics.reports',
                },
            ],
        });

        this.registerWidgets(universe.getService('widget'));

        // A Rentals tab on every Fleet-Ops vehicle.
        menuService.registerMenuItem(
            'fleet-ops:component:vehicle:details',
            new MenuItem({
                title: 'Rentals',
                route: 'management.vehicles.index.details.virtual',
                component: new ExtensionComponent(ENGINE, 'vehicle/rentals-tab'),
                icon: 'key',
                slug: 'rentals',
                permission: 'rentals list rental',
            })
        );

        // A Rentals button on Fleet-Ops customers and contacts: Fleet-Ops has no tab route on
        // customer details, so the button opens the rentals list for that customer.
        const views = universe.getService('resource-view');
        if (views && typeof views.registerDetailsAction === 'function') {
            for (const resource of ['customer', 'contact']) {
                views.registerDetailsAction(
                    'fleet-ops',
                    resource,
                    new ActionButton({
                        id: `rentals-${resource}-rentals`,
                        text: 'Rentals',
                        icon: 'key',
                        helpText: 'Rentals for this customer',
                        permission: 'rentals list rental',
                        onClick: openCustomerRentals,
                    })
                );
            }
        }
    },

    registerWidgets(widgetService) {
        if (!widgetService) {
            return;
        }

        const make = (definition, options = {}) =>
            new Widget({
                id: definition.id,
                name: definition.name,
                description: definition.description,
                icon: definition.icon,
                component: new ExtensionComponent(ENGINE, definition.component),
                grid_options: { w: 4, h: 4, minW: 3, minH: 4 },
                category: 'Rentals',
                ...options,
            });

        widgetService.registerWidgets(
            'rentals',
            FIGURE_WIDGETS.map((definition) => make(definition))
        );
        if (typeof widgetService.registerDefaultWidgets === 'function') {
            widgetService.registerDefaultWidgets(
                'rentals',
                FIGURE_WIDGETS.map((definition) => make(definition, { default: true, order: definition.order }))
            );
        }

        // Offered on the Fleet-Ops and console dashboards, not placed there by default.
        const shared = FIGURE_WIDGETS.filter((definition) => definition.shared).map((definition) => make(definition, { default: false }));
        widgetService.registerWidgets('fleet-ops', shared);
        widgetService.registerWidgets('dashboard', shared);
    },
};

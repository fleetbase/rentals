/**
 * The Rentals sidebar, in order. Each item names its route (inside the engine), its
 * translation key under `rentals.menu`, and the permission that lets a user see it.
 */
export const NAVIGATION = [
    { id: 'today', icon: 'sun', route: 'today', permission: 'rentals see rental' },
    { id: 'calendar', icon: 'calendar-days', route: 'calendar', permission: 'rentals see rental-booking' },
    { id: 'rentals', icon: 'file-contract', route: 'rentals', permission: 'rentals see rental' },
    { id: 'fleet', icon: 'car-side', route: 'fleet', permission: 'rentals see rental-vehicle' },
    { id: 'rate-plans', icon: 'tags', route: 'rate-plans', permission: 'rentals see rental-rate-plan' },
    { id: 'renters', icon: 'id-card', route: 'renters', permission: 'rentals see rental-renter-profile' },
    {
        id: 'analytics',
        icon: 'chart-line',
        permission: 'rentals see report',
        children: [
            { id: 'analytics-dashboard', icon: 'chart-simple', route: 'analytics.dashboard', permission: 'rentals see report' },
            { id: 'analytics-reports', icon: 'file-lines', route: 'analytics.reports', permission: 'rentals see report' },
            { id: 'analytics-custom-reports', icon: 'table-columns', route: 'analytics.custom-reports', permission: 'iam list report' },
        ],
    },
    { id: 'settings', icon: 'gear', route: 'settings', permission: 'rentals see settings' },
];

/**
 * Build the items the sidebar navigator renders: translated, with full console routes,
 * and without anything the user may not see. A group with no visible children is dropped.
 *
 * @param {Object} options
 * @param {Function} options.t translate a key, e.g. intl.t
 * @param {Function} options.can whether the user holds a permission, e.g. abilities.can
 * @param {String} [options.mount] the route the engine is mounted at
 * @param {Array} [options.items]
 * @returns {Array}
 */
export function buildNavigation({ t, can, mount = 'console.rentals', items = NAVIGATION }) {
    return items
        .filter((item) => !item.permission || can(item.permission))
        .map((item) => {
            const built = {
                id: item.id,
                label: t(`rentals.menu.${item.id}.label`),
                description: t(`rentals.menu.${item.id}.description`),
                icon: item.icon,
            };

            if (item.route) {
                built.route = `${mount}.${item.route}`;
            }

            if (item.children) {
                built.children = buildNavigation({ t, can, mount, items: item.children });
            }

            return built;
        })
        .filter((item) => !item.children || item.children.length > 0);
}

export default buildNavigation;

/**
 * Labelled options for the plain <Select> menus, so people read "Kilometres", not "km".
 */

/** @param {Object} intl the intl service */
export function distanceUnits(intl) {
    return [
        { value: 'km', label: intl.t('rentals.units.km') },
        { value: 'mi', label: intl.t('rentals.units.mi') },
    ];
}

/** @param {Object} intl the intl service */
export function ratePlanStatuses(intl) {
    return [
        { value: 'active', label: intl.t('rentals.status.active') },
        { value: 'inactive', label: intl.t('rentals.status.inactive') },
    ];
}

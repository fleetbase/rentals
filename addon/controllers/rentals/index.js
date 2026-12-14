import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/** The status tabs above the list. `cancelled` covers no-shows too. */
export const STATUS_TABS = [
    { id: 'all', status: null },
    { id: 'quote', status: 'quote' },
    { id: 'reserved', status: 'reserved' },
    { id: 'active', status: 'active' },
    { id: 'returned', status: 'returned' },
    { id: 'cancelled', status: 'cancelled,no_show' },
];

export default class RentalsIndexController extends Controller {
    @service rentalActions;
    @service tableContext;
    @service intl;
    @service abilities;

    queryParams = ['page', 'limit', 'sort', 'query', 'status', 'vehicle', 'customer'];
    @tracked page = 1;
    @tracked limit = 30;
    @tracked sort = '-created_at';
    @tracked query = null;
    @tracked status = null;
    @tracked vehicle = null;
    @tracked customer = null;
    @tracked table = null;

    get statusTabs() {
        return STATUS_TABS.map((tab) => ({ ...tab, label: this.intl.t(`rentals.rentals.tabs.${tab.id}`), active: (tab.status ?? null) === (this.status ?? null) }));
    }

    @action showStatus(tab) {
        this.status = tab.status;
        this.page = 1;
    }

    /**
     * The vehicle and customer the list is narrowed to (from a vehicle's Rentals tab or a
     * customer's Rentals button), named from the rentals shown, each removable.
     */
    get filterChips() {
        const rows = this.model?.toArray?.() ?? [...(this.model ?? [])];
        const chips = [];
        if (this.vehicle) {
            const name = rows.find((rental) => rental.vehicle_uuid === this.vehicle)?.vehicleName;
            chips.push({ key: 'vehicle', label: name ? this.intl.t('rentals.rentals.filters.vehicle', { name }) : this.intl.t('rentals.rentals.filters.one-vehicle') });
        }
        if (this.customer) {
            const name = rows.find((rental) => rental.customer_uuid === this.customer)?.customerName;
            chips.push({ key: 'customer', label: name ? this.intl.t('rentals.rentals.filters.customer', { name }) : this.intl.t('rentals.rentals.filters.one-customer') });
        }
        return chips;
    }

    /** Whether the list is narrowed, so an empty list means "nothing matches", not "nothing yet". */
    get isFiltered() {
        return Boolean(this.status || this.query || this.vehicle || this.customer);
    }

    @action clearFilter(key) {
        this[key] = null;
        this.page = 1;
    }

    get actionButtons() {
        return [
            { id: 'refresh', icon: 'refresh', onClick: this.rentalActions.refresh, helpText: this.intl.t('common.refresh') },
            {
                id: 'create',
                text: this.intl.t('rentals.rentals.new'),
                type: 'primary',
                icon: 'plus',
                onClick: () => this.rentalActions.transition.create(),
                permission: 'rentals create rental',
            },
        ];
    }

    get columns() {
        const t = (key) => this.intl.t(`rentals.rentals.fields.${key}`);

        return [
            {
                id: 'reference',
                sticky: true,
                label: t('reference'),
                valuePath: 'number',
                cellComponent: 'rental/reference-cell',
                action: this.rentalActions.transition.view,
                resizable: true,
                sortable: true,
                sortParam: 'number',
            },
            { id: 'status', label: t('status'), valuePath: 'status', cellComponent: 'rental/status-cell', resizable: true, sortable: true },
            { id: 'customer', label: t('customer'), valuePath: 'customerName', cellComponent: 'rental/text-cell', resizable: true },
            { id: 'vehicle', label: t('vehicle'), valuePath: 'vehicleName', cellComponent: 'rental/vehicle-cell', resizable: true },
            { id: 'pickup_at', label: t('pickup_at'), valuePath: 'pickup_at', cellComponent: 'rental/date-cell', resizable: true, sortable: true },
            { id: 'return_due_at', label: t('return_due_at'), valuePath: 'return_due_at', cellComponent: 'rental/date-cell', resizable: true, sortable: true },
            { id: 'estimated_total', label: t('estimated_total'), valuePath: 'estimated_total', cellComponent: 'rental/money-cell', resizable: true, sortable: true },
            {
                id: 'row-actions',
                label: null,
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('rentals.rentals.actions'),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    { id: 'view', label: this.intl.t('rentals.rentals.view'), fn: this.rentalActions.transition.view, permission: 'rentals view rental' },
                    {
                        id: 'edit',
                        label: this.intl.t('rentals.rentals.edit'),
                        fn: this.rentalActions.transition.edit,
                        permission: 'rentals update rental',
                        isVisible: (rental) => rental.isOpen,
                    },
                    {
                        id: 'confirm',
                        label: this.intl.t('rentals.rentals.confirm'),
                        fn: (rental) => this.rentalActions.confirm(rental),
                        permission: 'rentals confirm rental',
                        isVisible: (rental) => rental.isQuote,
                    },
                    {
                        id: 'check-out',
                        label: this.intl.t('rentals.handover.check-out'),
                        fn: this.rentalActions.transition.checkOut,
                        permission: 'rentals check-out rental',
                        isVisible: (rental) => rental.isReserved,
                    },
                    {
                        id: 'check-in',
                        label: this.intl.t('rentals.handover.check-in'),
                        fn: this.rentalActions.transition.checkIn,
                        permission: 'rentals check-in rental',
                        isVisible: (rental) => rental.isActive,
                    },
                    {
                        id: 'close-rental',
                        label: this.intl.t('rentals.closing.action'),
                        fn: this.rentalActions.transition.close,
                        permission: 'rentals close rental',
                        isVisible: (rental) => rental.isReturned,
                    },
                    { separator: true, isVisible: (rental) => rental.isQuote },
                    {
                        id: 'delete',
                        label: this.intl.t('rentals.rentals.delete'),
                        fn: (rental) => this.rentalActions.deleteQuote(rental, { taskOptions: { refresh: true } }),
                        permission: 'rentals delete rental',
                        class: 'text-red-500',
                        isVisible: (rental) => rental.isQuote,
                    },
                ],
            },
        ];
    }
}

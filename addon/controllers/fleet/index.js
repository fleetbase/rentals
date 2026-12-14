import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';

export default class FleetIndexController extends Controller {
    @service rentalVehicleActions;
    @service tableContext;
    @service intl;

    queryParams = ['page', 'limit', 'sort', 'query', 'class', 'rate_plan', 'active'];
    @tracked page = 1;
    @tracked limit = 30;
    @tracked sort = '-created_at';
    @tracked query = null;
    @tracked class = null;
    @tracked rate_plan = null;
    @tracked active = null;
    @tracked table = null;

    get actionButtons() {
        return [
            { id: 'refresh', icon: 'refresh', onClick: this.rentalVehicleActions.refresh, helpText: this.intl.t('common.refresh') },
            {
                id: 'create',
                text: this.intl.t('rentals.fleet.add'),
                type: 'primary',
                icon: 'plus',
                onClick: this.rentalVehicleActions.transition.create,
                permission: 'rentals create rental-vehicle',
            },
        ];
    }

    get bulkActions() {
        const selected = this.tableContext.getSelectedRows();
        return [
            {
                id: 'bulk-delete',
                label: this.intl.t('rentals.fleet.remove-selected', { count: selected.length }),
                class: 'text-red-500',
                fn: this.rentalVehicleActions.bulkDelete,
                permission: 'rentals delete rental-vehicle',
            },
        ];
    }

    get columns() {
        const t = (key) => this.intl.t(`rentals.fleet.fields.${key}`);

        return [
            {
                id: 'vehicle',
                sticky: true,
                label: t('vehicle'),
                valuePath: 'name',
                cellComponent: 'table/cell/anchor',
                action: this.rentalVehicleActions.transition.edit,
                resizable: true,
                filterable: true,
                filterParam: 'query',
                filterComponent: 'filter/string',
            },
            { id: 'plate', label: t('plate_number'), valuePath: 'plateNumber', cellComponent: 'rental/text-cell', resizable: true },
            {
                id: 'class',
                label: t('class'),
                valuePath: 'class',
                cellComponent: 'rental/text-cell',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'class',
                filterComponent: 'filter/string',
            },
            { id: 'rate_plan', label: t('rate_plan'), valuePath: 'ratePlanName', cellComponent: 'rental/text-cell', resizable: true },
            {
                id: 'active',
                label: t('active'),
                valuePath: 'active',
                cellComponent: 'rental/active-cell',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'active',
                filterComponent: 'filter/select',
                filterOptionLabel: 'label',
                filterOptionValue: 'value',
                filterOptions: [
                    { label: this.intl.t('rentals.fleet.rentable'), value: 'true' },
                    { label: this.intl.t('rentals.fleet.paused'), value: 'false' },
                ],
            },
            {
                id: 'row-actions',
                label: null,
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('rentals.fleet.actions'),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    { id: 'edit', label: this.intl.t('rentals.fleet.edit'), fn: this.rentalVehicleActions.transition.edit, permission: 'rentals update rental-vehicle' },
                    { separator: true },
                    { id: 'delete', label: this.intl.t('rentals.fleet.remove'), fn: this.rentalVehicleActions.delete, permission: 'rentals delete rental-vehicle', class: 'text-red-500' },
                ],
            },
        ];
    }
}

import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';

export default class RatePlansIndexController extends Controller {
    @service rentalRatePlanActions;
    @service tableContext;
    @service intl;

    queryParams = ['page', 'limit', 'sort', 'query', 'status', 'currency'];
    @tracked page = 1;
    @tracked limit = 30;
    @tracked sort = 'name';
    @tracked query = null;
    @tracked status = null;
    @tracked currency = null;
    @tracked table = null;

    get actionButtons() {
        return [
            { id: 'refresh', icon: 'refresh', onClick: this.rentalRatePlanActions.refresh, helpText: this.intl.t('common.refresh') },
            {
                id: 'create',
                text: this.intl.t('common.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.rentalRatePlanActions.transition.create,
                permission: 'rentals create rental-rate-plan',
            },
        ];
    }

    get bulkActions() {
        const selected = this.tableContext.getSelectedRows();
        return [
            {
                id: 'bulk-delete',
                label: this.intl.t('common.delete-selected-count', { count: selected.length }),
                class: 'text-red-500',
                fn: this.rentalRatePlanActions.bulkDelete,
                permission: 'rentals delete rental-rate-plan',
            },
        ];
    }

    get columns() {
        const t = (key) => this.intl.t(`rentals.rate-plans.fields.${key}`);
        const rate = (key) => ({ id: key, label: t(key), valuePath: key, cellComponent: 'rental/rate-cell', resizable: true, sortable: true });

        return [
            {
                id: 'name',
                sticky: true,
                label: t('name'),
                valuePath: 'name',
                cellComponent: 'table/cell/anchor',
                action: this.rentalRatePlanActions.transition.edit,
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'query',
                filterComponent: 'filter/string',
            },
            { id: 'currency', label: t('currency'), valuePath: 'currency', resizable: true, sortable: true, filterable: true, filterParam: 'currency', filterComponent: 'filter/string' },
            rate('hourly_rate'),
            rate('daily_rate'),
            rate('weekly_rate'),
            rate('monthly_rate'),
            rate('deposit_amount'),
            {
                id: 'status',
                label: t('status'),
                valuePath: 'status',
                cellComponent: 'table/cell/status',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'status',
                filterComponent: 'filter/select',
                filterOptionLabel: 'label',
                filterOptionValue: 'value',
                filterOptions: [
                    { label: this.intl.t('rentals.status.active'), value: 'active' },
                    { label: this.intl.t('rentals.status.inactive'), value: 'inactive' },
                ],
            },
            {
                id: 'row-actions',
                label: null,
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('rentals.rate-plans.actions'),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    { id: 'edit', label: this.intl.t('rentals.rate-plans.edit'), fn: this.rentalRatePlanActions.transition.edit, permission: 'rentals update rental-rate-plan' },
                    { separator: true },
                    {
                        id: 'delete',
                        label: this.intl.t('rentals.rate-plans.delete'),
                        fn: this.rentalRatePlanActions.delete,
                        permission: 'rentals delete rental-rate-plan',
                        class: 'text-red-500',
                    },
                ],
            },
        ];
    }
}

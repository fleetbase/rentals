import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';

/** The list of saved custom reports. */
export default class AnalyticsCustomReportsIndexController extends Controller {
    @service reportActions;
    @service intl;

    queryParams = ['page', 'limit', 'sort', 'query', 'public_id', 'title', 'created_at'];
    @tracked page = 1;
    @tracked limit;
    @tracked sort = '-created_at';
    @tracked query;
    @tracked public_id;
    @tracked title;
    @tracked created_at;
    @tracked table;

    get actionButtons() {
        return [
            { id: 'refresh', icon: 'refresh', onClick: this.reportActions.refresh, helpText: this.intl.t('common.refresh') },
            { id: 'create', text: this.intl.t('rentals.custom-reports.new'), type: 'primary', icon: 'plus', onClick: this.reportActions.transition.create, permission: 'iam create report' },
        ];
    }

    get bulkActions() {
        return [
            { id: 'bulk-delete', label: this.intl.t('rentals.custom-reports.delete-selected'), class: 'text-red-500', fn: this.reportActions.bulkDelete, permission: 'iam delete report' },
        ];
    }

    get columns() {
        return [
            {
                id: 'title',
                sticky: true,
                label: this.intl.t('rentals.custom-reports.columns.title'),
                valuePath: 'title',
                cellComponent: 'table/cell/anchor',
                action: this.reportActions.transition.view,
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'title',
                filterComponent: 'filter/string',
            },
            {
                id: 'description',
                label: this.intl.t('rentals.custom-reports.columns.description'),
                valuePath: 'description',
                resizable: true,
                sortable: false,
                filterable: false,
            },
            {
                id: 'row-count',
                label: this.intl.t('rentals.custom-reports.columns.rows'),
                valuePath: 'row_count',
                resizable: true,
                sortable: false,
                filterable: false,
            },
            {
                id: 'last-run',
                label: this.intl.t('rentals.custom-reports.columns.last-run'),
                valuePath: 'last_executed_at',
                cellComponent: 'table/cell/datetime',
                resizable: true,
                sortable: true,
                filterable: false,
            },
            {
                id: 'created-at',
                label: this.intl.t('rentals.custom-reports.columns.created'),
                valuePath: 'created_at',
                cellComponent: 'table/cell/datetime',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'row-actions',
                label: '',
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('rentals.custom-reports.actions'),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    { id: 'view', label: this.intl.t('rentals.custom-reports.view'), fn: this.reportActions.transition.view, permission: 'iam view report' },
                    { id: 'edit', label: this.intl.t('rentals.custom-reports.edit'), fn: this.reportActions.transition.edit, permission: 'iam update report' },
                    { separator: true },
                    { id: 'delete', label: this.intl.t('rentals.custom-reports.delete'), fn: this.reportActions.delete, permission: 'iam delete report' },
                ],
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
            },
        ];
    }
}

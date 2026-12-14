import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

export const VERIFIED_TABS = [
    { id: 'all', verified: null },
    { id: 'verified', verified: 'true' },
    { id: 'unverified', verified: 'false' },
];

export default class RentersIndexController extends Controller {
    @service rentalRenterProfileActions;
    @service intl;

    queryParams = ['page', 'limit', 'sort', 'query', 'verified'];
    @tracked page = 1;
    @tracked limit = 30;
    @tracked sort = '-created_at';
    @tracked query = null;
    @tracked verified = null;
    @tracked table = null;

    get tabs() {
        return VERIFIED_TABS.map((tab) => ({ ...tab, label: this.intl.t(`rentals.renters.tabs.${tab.id}`), active: (tab.verified ?? null) === (this.verified ?? null) }));
    }

    @action showTab(tab) {
        this.verified = tab.verified;
        this.page = 1;
    }

    get actionButtons() {
        return [
            { id: 'refresh', icon: 'refresh', onClick: this.rentalRenterProfileActions.refresh, helpText: this.intl.t('common.refresh') },
            {
                id: 'create',
                text: this.intl.t('rentals.renters.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.rentalRenterProfileActions.transition.create,
                permission: 'rentals create rental-renter-profile',
            },
        ];
    }

    get columns() {
        const t = (key) => this.intl.t(`rentals.renters.fields.${key}`);

        return [
            {
                id: 'name',
                sticky: true,
                label: t('name'),
                valuePath: 'name',
                cellComponent: 'table/cell/anchor',
                action: this.rentalRenterProfileActions.transition.edit,
                resizable: true,
            },
            { id: 'email', label: t('email'), valuePath: 'email', cellComponent: 'rental/text-cell', resizable: true },
            { id: 'phone', label: t('phone'), valuePath: 'phone', cellComponent: 'rental/text-cell', resizable: true },
            { id: 'licence_number', label: t('licence_number'), valuePath: 'licence_number', cellComponent: 'rental/text-cell', resizable: true, sortable: true },
            { id: 'licence_expires_at', label: t('licence_expires_at'), valuePath: 'licence_expires_at', cellComponent: 'rental/licence-cell', resizable: true, sortable: true },
            { id: 'verified', label: t('verified'), valuePath: 'verified', cellComponent: 'rental/verified-cell', resizable: true },
            {
                id: 'row-actions',
                label: null,
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('rentals.renters.actions'),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    { id: 'edit', label: this.intl.t('rentals.renters.edit'), fn: this.rentalRenterProfileActions.transition.edit, permission: 'rentals update rental-renter-profile' },
                    { separator: true },
                    {
                        id: 'delete',
                        label: this.intl.t('rentals.renters.delete'),
                        fn: (profile) => this.deleteProfile(profile),
                        permission: 'rentals delete rental-renter-profile',
                        class: 'text-red-500',
                    },
                ],
            },
        ];
    }

    deleteProfile(profile) {
        return this.rentalRenterProfileActions.delete(profile, {
            title: this.intl.t('rentals.renters.delete-title', { name: profile.name ?? '' }),
            body: this.intl.t('rentals.renters.delete-body'),
            taskOptions: { refresh: true },
        });
    }
}

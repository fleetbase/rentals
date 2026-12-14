import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

export default class AnalyticsCustomReportsIndexDetailsController extends Controller {
    @service hostRouter;
    @service intl;
    @service abilities;

    get tabs() {
        return [
            { route: 'analytics.custom-reports.index.details.index', label: this.intl.t('rentals.custom-reports.tabs.overview') },
            { route: 'analytics.custom-reports.index.details.result', label: this.intl.t('rentals.custom-reports.tabs.result'), icon: 'table' },
        ];
    }

    get actionButtons() {
        if (this.abilities.cannot('iam update report')) {
            return [];
        }
        return [
            {
                icon: 'pencil',
                helpText: this.intl.t('rentals.custom-reports.edit'),
                fn: () => this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index.edit', this.model.public_id),
            },
        ];
    }

    @action close() {
        return this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index');
    }
}

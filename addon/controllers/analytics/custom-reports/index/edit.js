import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import saveReport from '../../../../utils/save-report';

export default class AnalyticsCustomReportsIndexEditController extends Controller {
    @service hostRouter;
    @service intl;
    @service notifications;
    @service modalsManager;
    @service events;
    @tracked overlay;

    get actionButtons() {
        return [{ icon: 'eye', helpText: this.intl.t('rentals.custom-reports.view'), fn: this.view }];
    }

    @task *save(report) {
        if (!(yield saveReport(report, this))) {
            return;
        }
        this.events.trackResourceUpdated(report);
        this.overlay?.close();
        yield this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index.details', report.public_id);
        this.notifications.success(this.intl.t('rentals.custom-reports.updated', { title: report.title }));
    }

    @action cancel() {
        return this.leave('console.rentals.analytics.custom-reports.index');
    }

    @action view() {
        return this.leave('console.rentals.analytics.custom-reports.index.details', this.model.public_id);
    }

    /** Leave the editor, asking first when there are changes that would be lost. */
    leave(route, ...args) {
        if (!this.model.hasDirtyAttributes) {
            return this.hostRouter.transitionTo(route, ...args);
        }
        return this.modalsManager.confirm({
            title: this.intl.t('rentals.custom-reports.discard.title'),
            body: this.intl.t('rentals.custom-reports.discard.body'),
            acceptButtonText: this.intl.t('rentals.custom-reports.discard.accept'),
            declineButtonText: this.intl.t('rentals.custom-reports.discard.decline'),
            confirm: async (modal) => {
                this.model.rollbackAttributes();
                modal.done();
                await this.hostRouter.transitionTo(route, ...args);
            },
        });
    }
}

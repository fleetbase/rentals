import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import saveReport from '../../../../utils/save-report';

export default class AnalyticsCustomReportsIndexNewController extends Controller {
    @service reportActions;
    @service hostRouter;
    @service intl;
    @service notifications;
    @service events;
    @tracked overlay;
    @tracked report = this.reportActions.createNewInstance();

    @task *save(report) {
        if (!(yield saveReport(report, this))) {
            return;
        }
        this.events.trackResourceCreated(report);
        this.overlay?.close();
        yield this.hostRouter.refresh();
        yield this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index.details', report.public_id);
        this.notifications.success(this.intl.t('rentals.custom-reports.created', { title: report.title }));
        this.resetForm();
    }

    @action resetForm() {
        this.report = this.reportActions.createNewInstance();
    }

    @action cancel() {
        this.report.rollbackAttributes?.();
        this.resetForm();
        return this.hostRouter.transitionTo('console.rentals.analytics.custom-reports.index');
    }
}

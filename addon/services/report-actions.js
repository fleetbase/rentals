import ReportActionsBaseService from '@fleetbase/ember-core/services/report-actions';

/**
 * Custom reports saved from the Rentals report builder. They are core report records kept with
 * the type `rentals`, guarded by the same iam report permissions as Fleet-Ops' reports.
 */
export default class ReportActionsService extends ReportActionsBaseService {
    constructor() {
        super(...arguments);
        this.initialize('report', {
            defaultAttributes: { type: 'rentals', query_config: {} },
            permissionPrefix: 'iam',
            mountPrefix: 'console.rentals',
            registryExtension: 'rentals',
            modelNamePath: 'title',
        });
    }

    transition = {
        view: (report) => this.transitionTo('analytics.custom-reports.index.details', report.public_id),
        edit: (report) => this.transitionTo('analytics.custom-reports.index.edit', report.public_id),
        create: () => this.transitionTo('analytics.custom-reports.index.new'),
        index: () => this.transitionTo('analytics.custom-reports.index'),
    };
}

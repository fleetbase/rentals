/**
 * Check a custom report's query, run it, keep the result with it and save it: the same steps
 * as Fleet-Ops' report builder. Returns true when it was saved; shows why when it was not.
 *
 * @param {ReportModel} report
 * @param {Object} services { notifications, intl }
 */
export default async function saveReport(report, { notifications, intl }) {
    try {
        await report.validate();
    } catch (error) {
        notifications.error(error?.validation_errors?.[0] ?? error?.message ?? intl.t('rentals.custom-reports.invalid'));
        return false;
    }

    try {
        const result = await report.execute();
        report.fillResult(result);
        await report.save();
        return true;
    } catch (error) {
        notifications.serverError(error);
        return false;
    }
}

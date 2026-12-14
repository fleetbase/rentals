import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';

export default class RentersIndexEditController extends Controller {
    @service hostRouter;
    @service notifications;
    @service intl;
    @service fetch;
    @service rentalRenterProfileActions;

    @tracked overlay;

    /** Whether the company keeps scans at all (Settings → Renter data). */
    @tracked storeDocumentFiles = true;

    @task *loadSettings() {
        try {
            const { settings } = yield this.fetch.get('settings', {}, { namespace: 'rentals/int/v1' });
            this.storeDocumentFiles = settings?.store_document_files !== false;
        } catch {
            this.storeDocumentFiles = true;
        }
    }

    @task *save(profile) {
        try {
            yield profile.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.renters.updated', { name: profile.name ?? '' }));
        yield returnToList(this.hostRouter, 'console.rentals.renters.index');
    }

    @action cancel() {
        if (this.model.hasDirtyAttributes) {
            return this.rentalRenterProfileActions.confirmContinueWithUnsavedChanges(this.model, {
                confirm: async () => {
                    this.model.rollbackAttributes();
                    await returnToList(this.hostRouter, 'console.rentals.renters.index');
                },
            });
        }

        return returnToList(this.hostRouter, 'console.rentals.renters.index');
    }
}

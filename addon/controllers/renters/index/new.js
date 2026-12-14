import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';

/** A new renter. Once saved, the profile opens for editing so its scans can be added. */
export default class RentersIndexNewController extends Controller {
    @service store;
    @service hostRouter;
    @service notifications;
    @service intl;
    @service rentalRenterProfileActions;

    @tracked overlay;
    @tracked profile = this.newProfile();

    newProfile() {
        return this.store.createRecord('rental-renter-profile', { verified: false });
    }

    @task *save(profile) {
        try {
            yield profile.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.renters.created', { name: profile.name ?? '' }));
        yield returnToList(this.hostRouter, 'console.rentals.renters.index', { refresh: true });
        yield this.rentalRenterProfileActions.transition.edit(profile);
        this.profile = this.newProfile();
    }

    @action cancel() {
        this.profile.rollbackAttributes();
        this.profile = this.newProfile();
        return returnToList(this.hostRouter, 'console.rentals.renters.index');
    }
}

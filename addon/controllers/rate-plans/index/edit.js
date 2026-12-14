import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';

export default class RatePlansIndexEditController extends Controller {
    @service hostRouter;
    @service notifications;
    @service intl;
    @service rentalRatePlanActions;

    @tracked overlay;

    @task *save(plan) {
        try {
            yield plan.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.rate-plans.updated', { name: plan.name }));
        yield returnToList(this.hostRouter, 'console.rentals.rate-plans.index');
    }

    @action cancel() {
        if (this.model.hasDirtyAttributes) {
            return this.rentalRatePlanActions.confirmContinueWithUnsavedChanges(this.model, {
                confirm: async () => {
                    this.model.rollbackAttributes();
                    await returnToList(this.hostRouter, 'console.rentals.rate-plans.index');
                },
            });
        }
        return returnToList(this.hostRouter, 'console.rentals.rate-plans.index');
    }
}

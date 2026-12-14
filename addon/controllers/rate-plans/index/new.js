import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import returnToList from '../../../utils/return-to-list';
import defaultCurrency from '../../../utils/default-currency';

export default class RatePlansIndexNewController extends Controller {
    @service store;
    @service hostRouter;
    @service notifications;
    @service intl;
    @service currentUser;

    @tracked overlay;
    @tracked plan = this.newPlan();

    newPlan() {
        return this.store.createRecord('rental-rate-plan', { currency: defaultCurrency(this.currentUser), daily_rate: 0 });
    }

    @task *save(plan) {
        try {
            yield plan.save();
        } catch (error) {
            this.notifications.serverError(error);
            return;
        }

        this.overlay?.close();
        this.notifications.success(this.intl.t('rentals.rate-plans.created', { name: plan.name }));
        yield returnToList(this.hostRouter, 'console.rentals.rate-plans.index', { refresh: true });
        this.plan = this.newPlan();
    }

    @action cancel() {
        this.plan.rollbackAttributes();
        this.plan = this.newPlan();
        return returnToList(this.hostRouter, 'console.rentals.rate-plans.index');
    }
}

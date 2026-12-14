import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * What the desk does today: vehicles going out, vehicles coming back, and those already late
 * back. Each row has its next step one click away. Today is the browser's day.
 */
export default class TodayController extends Controller {
    @service fetch;
    @service intl;
    @service abilities;
    @service hostRouter;
    @service rentalActions;

    @tracked day = null;
    @tracked error = null;
    @tracked loadedAt = null;

    get dayText() {
        return this.intl.formatDate(this.loadedAt ?? new Date(), { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    }

    get pickups() {
        const now = this.loadedAt ?? new Date();

        return (this.day?.pickups ?? []).map((row) => ({ ...row, late: new Date(row.pickup_at) < now, at: row.pickup_at }));
    }

    get returns() {
        return (this.day?.returns ?? []).map((row) => ({ ...row, at: row.return_due_at }));
    }

    get overdue() {
        return (this.day?.overdue ?? []).map((row) => ({ ...row, at: row.return_due_at }));
    }

    get canCheckOut() {
        return this.abilities.can('rentals check-out rental');
    }

    get canCheckIn() {
        return this.abilities.can('rentals check-in rental');
    }

    get canRent() {
        return this.abilities.can('rentals create rental');
    }

    @task({ restartable: true }) *load() {
        const start = new Date();
        start.setHours(0, 0, 0, 0);
        const end = new Date(start);
        end.setDate(end.getDate() + 1);

        try {
            this.day = yield this.fetch.get('rentals/today', { start: start.toISOString(), end: end.toISOString() }, { namespace: 'rentals/int/v1' });
            this.loadedAt = new Date();
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? this.intl.t('rentals.today.failed');
        }
    }

    @action open(row) {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.details', row.id);
    }

    @action checkOut(row) {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.check-out', row.id);
    }

    @action checkIn(row) {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.check-in', row.id);
    }

    @action newRental() {
        return this.hostRouter.transitionTo('console.rentals.rentals.index.new');
    }

    @action showOnRent() {
        return this.hostRouter.transitionTo('console.rentals.rentals.index', { queryParams: { status: 'active' } });
    }

    @action showReturned() {
        return this.hostRouter.transitionTo('console.rentals.rentals.index', { queryParams: { status: 'returned' } });
    }
}

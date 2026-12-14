import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { hash } from 'rsvp';

export default class CalendarRoute extends Route {
    @service store;
    @service fetch;

    /**
     * The rows (every vehicle in the rental fleet, paused ones included: they can still be
     * blocked) and the settings the calendar needs. Bookings load per visible period.
     */
    model() {
        return hash({
            vehicles: this.store.query('rental-vehicle', { limit: -1 }),
            settings: this.fetch
                .get('settings', {}, { namespace: 'rentals/int/v1' })
                .then(({ settings }) => settings)
                .catch(() => ({})),
        });
    }

    resetController(controller, isExiting) {
        if (isExiting) {
            controller.closePanel();
            controller.teardown();
        }
    }
}

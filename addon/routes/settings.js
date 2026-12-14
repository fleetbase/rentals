import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class SettingsRoute extends Route {
    @service fetch;

    async model() {
        const { settings } = await this.fetch.get('settings', {}, { namespace: 'rentals/int/v1' });
        return settings;
    }

    setupController(controller, settings) {
        super.setupController(...arguments);
        controller.load(settings);
    }
}

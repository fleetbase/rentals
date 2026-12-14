import ApplicationAdapter from '@fleetbase/ember-core/adapters/application';
import { pluralize } from 'ember-inflector';
import { dasherize } from '@ember/string';

/**
 * URL paths that differ from the pluralised model name. Rate plans are served at
 * `rate-plans` and renter profiles at `renter-profiles`; everything else uses its model
 * name, e.g. `rental-vehicles`.
 */
export const PATHS = {
    'rental-rate-plan': 'rate-plans',
    'rental-renter-profile': 'renter-profiles',
};

export default class RentalAdapter extends ApplicationAdapter {
    namespace = 'rentals/int/v1';

    pathForType(modelName) {
        return PATHS[modelName] ?? pluralize(dasherize(modelName));
    }
}

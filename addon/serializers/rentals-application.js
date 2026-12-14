import ApplicationSerializer from '@fleetbase/ember-core/serializers/application';
import { underscore } from '@ember/string';

/**
 * Rentals payloads are keyed by the snake_case model name, e.g. `rental_rate_plan`.
 */
export default class RentalsApplicationSerializer extends ApplicationSerializer {
    payloadKeyFromModelName(modelName) {
        return underscore(modelName);
    }
}

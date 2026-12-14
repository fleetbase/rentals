import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * A list route: queries `modelName` with the table's query params.
 */
export function listRoute(modelName, filters = []) {
    return class extends Route {
        @service store;

        queryParams = Object.fromEntries(['page', 'limit', 'sort', 'query', ...filters].map((param) => [param, { refreshModel: true }]));

        model(params) {
            return this.store.query(modelName, params);
        }
    };
}

/**
 * A new-record route: sends people without the create permission back to the list.
 */
export function newRoute(permission, indexRoute) {
    return class extends Route {
        @service notifications;
        @service hostRouter;
        @service abilities;
        @service intl;

        beforeModel() {
            if (this.abilities.cannot(permission)) {
                this.notifications.warning(this.intl.t('common.unauthorized-access'));
                return this.hostRouter.transitionTo(indexRoute);
            }
        }
    };
}

/**
 * An edit route: loads the record and returns to the list when it is not found.
 */
export function editRoute(modelName, permission, indexRoute) {
    return class extends Route {
        @service store;
        @service notifications;
        @service hostRouter;
        @service abilities;
        @service intl;

        @action error(error) {
            this.notifications.serverError(error);
            return this.hostRouter.transitionTo(indexRoute);
        }

        beforeModel() {
            if (this.abilities.cannot(permission)) {
                this.notifications.warning(this.intl.t('common.unauthorized-access'));
                return this.hostRouter.transitionTo(indexRoute);
            }
        }

        model({ id }) {
            return this.store.findRecord(modelName, id);
        }
    };
}

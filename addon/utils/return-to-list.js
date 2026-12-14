/**
 * Waits for a router step, treating a superseded transition as done: the list's query params
 * can replace a transition with a query-param-only one, which rejects with TransitionAborted
 * though the console lands where it was sent.
 */
async function settle(transition) {
    try {
        await transition;
    } catch (error) {
        if (error?.name !== 'TransitionAborted') {
            throw error;
        }
    }
}

/**
 * Returns to a list route, first reloading the current routes when `refresh` is set so a
 * record just created shows up in the list.
 *
 * @param {RouterService} hostRouter the host router service
 * @param {String} routeName the list route
 * @param {Object} [options]
 * @param {Boolean} [options.refresh=false] reload the current routes first
 */
export default async function returnToList(hostRouter, routeName, { refresh = false } = {}) {
    if (refresh) {
        await settle(hostRouter.refresh());
    }

    await settle(hostRouter.transitionTo(routeName));
}

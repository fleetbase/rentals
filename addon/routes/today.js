import Route from '@ember/routing/route';

/** The desk's day. The controller loads it, so it can refresh without leaving the screen. */
export default class TodayRoute extends Route {
    setupController(controller) {
        super.setupController(...arguments);
        controller.load.perform();
    }
}

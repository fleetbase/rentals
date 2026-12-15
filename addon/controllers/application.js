import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { shellState } from '@fleetbase/ember-ui/services/shell';
import buildNavigation from '../utils/navigation';

export default class ApplicationController extends Controller {
    @service intl;
    @service abilities;

    /**
     * In the canvas layout the dock flyout lists Rentals' pages from the `engine:rentals`
     * registry (`registerRentalsPages` in extension.js), so the sidebar is not yielded.
     */
    get isCanvas() {
        return shellState.isCanvas;
    }

    get navigationItems() {
        return buildNavigation({
            t: (key) => this.intl.t(key),
            can: (permission) => this.abilities.can(permission),
        });
    }
}

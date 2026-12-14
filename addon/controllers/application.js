import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import buildNavigation from '../utils/navigation';

export default class ApplicationController extends Controller {
    @service intl;
    @service abilities;

    get navigationItems() {
        return buildNavigation({
            t: (key) => this.intl.t(key),
            can: (permission) => this.abilities.can(permission),
        });
    }
}

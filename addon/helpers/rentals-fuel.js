import Helper from '@ember/component/helper';
import { inject as service } from '@ember/service';
import { fuelLabel } from '../components/rental/handover';

/** A fuel reading in eighths, as people say it: Empty, 3/8, Full. */
export default class RentalsFuelHelper extends Helper {
    @service intl;

    compute([eighths]) {
        return fuelLabel(this.intl, eighths);
    }
}

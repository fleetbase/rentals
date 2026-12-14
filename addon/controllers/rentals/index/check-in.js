import RentalsIndexCheckOutController from './check-out';

/** The check-in panel: the same form, with the return's charges and optional signatures. */
export default class RentalsIndexCheckInController extends RentalsIndexCheckOutController {
    kind = 'check-in';
}

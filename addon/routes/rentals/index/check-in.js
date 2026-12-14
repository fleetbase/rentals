import { handoverRoute } from './check-out';

/** Taking the vehicle back: readings, new damage, the charges the return adds. */
export default class RentalsIndexCheckInRoute extends handoverRoute('check-in', 'rentals check-in rental', 'active') {}

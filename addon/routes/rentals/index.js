import { listRoute } from '../../utils/resource-routes';

export default class RentalsIndexRoute extends listRoute('rental', ['status', 'vehicle', 'customer']) {}

import { listRoute } from '../../utils/resource-routes';

export default class RatePlansIndexRoute extends listRoute('rental-rate-plan', ['status', 'currency']) {}

import { listRoute } from '../../utils/resource-routes';

export default class FleetIndexRoute extends listRoute('rental-vehicle', ['class', 'rate_plan', 'active']) {}

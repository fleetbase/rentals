import buildRoutes from 'ember-engines/routes';

export default buildRoutes(function () {
    this.route('today', { path: '/' });
    this.route('calendar');
    this.route('rentals', function () {
        this.route('index', { path: '/' }, function () {
            this.route('new');
            this.route('details', { path: '/:id' });
            this.route('edit', { path: '/:id/edit' });
            this.route('check-out', { path: '/:id/check-out' });
            this.route('check-in', { path: '/:id/check-in' });
            this.route('close', { path: '/:id/close' });
        });
    });
    this.route('fleet', function () {
        this.route('index', { path: '/' }, function () {
            this.route('new');
            this.route('edit', { path: '/:id/edit' });
        });
    });
    this.route('rate-plans', function () {
        this.route('index', { path: '/' }, function () {
            this.route('new');
            this.route('edit', { path: '/:id/edit' });
        });
    });
    this.route('renters', function () {
        this.route('index', { path: '/' }, function () {
            this.route('new');
            this.route('edit', { path: '/:id/edit' });
        });
    });
    this.route('analytics', function () {
        this.route('dashboard', { path: '/' });
        this.route('reports');
        this.route('custom-reports', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('details', { path: '/:public_id' }, function () {
                    this.route('result');
                });
                this.route('edit', { path: '/:public_id/edit' });
            });
        });
    });
    this.route('settings');
});

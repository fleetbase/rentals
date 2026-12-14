'use strict';
const { buildEngine } = require('ember-engines/lib/engine-addon');
const { name } = require('./package');

module.exports = buildEngine({
    name,

    lazyLoading: {
        // The engine's own test build needs its modules in the dummy app, so it is eager there.
        enabled: !(process.argv.includes('test') && process.cwd() === __dirname),
    },

    isDevelopingAddon() {
        return true;
    },
});

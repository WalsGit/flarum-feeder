const config = require('@flarum/jest-config')({});

module.exports = {
  ...config,
  moduleNameMapper: { '^ext:flarum/tags/(.*)$': '<rootDir>/tests/stubs/ext.js', ...config.moduleNameMapper },
};

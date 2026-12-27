# Contributing

Thanks for your interest in contributing! :tada:

## Issues

Found a bug or have a feature request? [Create an issue](https://github.com/Open-WP-Club/wp-google-scholar/issues/new).

### Bug Reports
Please include:
- WordPress version
- Plugin version
- Steps to reproduce
- Expected vs actual behavior
- Any error messages or logs

### Feature Requests
Describe the feature and explain why it would be useful.

## Pull Requests

1. **Fork** the repository
2. **Create a branch** for your changes: `git checkout -b feature-name`
3. **Make your changes** following our coding standards
4. **Test** your changes: run `composer test` and check them on a WordPress installation
5. **Commit** with clear messages describing your changes
6. **Push** to your fork and submit a pull request

### Code Standards

- Follow WordPress coding standards
- Use proper PHP documentation blocks
- Sanitize and validate all inputs
- Add logging for debugging when appropriate
- Test with different Google Scholar profiles

## Development Setup

1. Install WordPress locally
2. Clone the plugin to `/wp-content/plugins/`
3. Activate the plugin
4. Configure a test Google Scholar profile ID

## Tests

The unit tests run without WordPress: WordPress functions are mocked with
[Brain Monkey](https://github.com/Brain-WP/BrainMonkey). CI runs them on
PHP 8.6 (PHPUnit 13 needs 8.4+); the plugin itself requires PHP 8.2+.

```bash
composer install
composer test
```

- Tests live in `tests/Unit/`, one file per class in `includes/`.
- Scholar HTML samples for the parser are in `tests/Fixtures/`.
- Plugin-level functions (activation, uninstall, notices) are in
  `includes/functions.php` so they can be tested directly.
- Admin-post handlers end the request through `Settings::terminate()`;
  tests override it (see `TerminatingSettings` in `SettingsTest.php`).
- CI also lints every plugin file on PHP 8.2, the minimum supported
  version, to catch newer syntax slipping in.

### JavaScript

`assets/js/scholar-sorting.js` and the bookmarklet are tested with Node's
built-in test runner and [jsdom](https://github.com/jsdom/jsdom) (Node 24+):

```bash
npm install
npm test
```

`assets/js/scholar-bookmarklet.min.js` is generated - edit
`scholar-bookmarklet.js` and run `npm run build`. CI fails if the two are
out of sync (`npm run build:check`).

## Questions?

Feel free to open an issue for any questions about contributing.

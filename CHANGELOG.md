# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.3.1] - 2026-12-02

### Fixed

- Registering an action before WordPress is loaded no longer fails with `Call to undefined function Pollora\Ajax\Adapter\Out\WordPress\wp_doing_ajax()`. The framework registers `#[Ajax]` actions at that point on admin-ajax.php, so an action with something to report (any action with no nonce choice while the `pollora/ajax/nonce_by_default` filter is off, or an action open to guests while requiring a capability) took itself or other actions down with it, and requests answered `0` with a 400. The `_doing_it_wrong()` notice is now kept until `init` when it cannot be shown yet, and still skipped during an AJAX request.
- Security: with the `pollora/ajax/nonce_by_default` filter returning `true`, the same failure could hook the `#[Ajax]` action registered after the failing one with its defaults instead of what it declared: without its required capability, for logged-in users even when declared for guests only, and with a nonce named after the action instead of the one it chose. Projects that enable this filter and use `#[Ajax(capability: ...)]` should update.

## [1.3.0] - 2026-11-18

### Added

- `AjaxAction::requireCapability(string $capability)` and `getCapability()`: the registrar checks `current_user_can()` after the nonce and before the callback. A logged-in user without the capability receives a 403 JSON response (`pollora_ajax_forbidden`); a guest on an action that requires a capability receives a 401 (`pollora_ajax_unauthenticated`) and the developer is told with `_doing_it_wrong()`, because a capability and guests are contradictory. An empty capability throws `InvalidAjaxActionException`. An action that does not call it behaves as before.

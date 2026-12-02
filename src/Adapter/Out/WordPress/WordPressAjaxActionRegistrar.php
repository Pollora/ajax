<?php

declare(strict_types=1);

namespace Pollora\Ajax\Adapter\Out\WordPress;

use Closure;
use Pollora\Ajax\Domain\Model\AjaxAction;
use Pollora\Ajax\Domain\Model\NoncePolicy;
use Pollora\Ajax\Port\Out\AjaxActionRegistrarPort;

/**
 * Translates an {@see AjaxAction} into the appropriate `wp_ajax_*`
 * and/or `wp_ajax_nopriv_*` hook registrations depending on the
 * action's user type, and applies what the action says about its nonce and the capability it requires.
 */
class WordPressAjaxActionRegistrar implements AjaxActionRegistrarPort
{
    /**
     * Filter: return `true` to verify a nonce on every action that did not choose, as the next major version will.
     */
    public const NONCE_BY_DEFAULT_FILTER = 'pollora/ajax/nonce_by_default';

    /**
     * Error code of the JSON response a request without a valid nonce receives.
     */
    public const INVALID_NONCE_CODE = 'pollora_ajax_invalid_nonce';

    /**
     * Error code of the JSON response a logged-in user who lacks the required capability receives.
     */
    public const FORBIDDEN_CODE = 'pollora_ajax_forbidden';

    /**
     * Error code of the JSON response a guest receives from an action that requires a capability.
     */
    public const UNAUTHENTICATED_CODE = 'pollora_ajax_unauthenticated';

    /**
     * Registers `wp_ajax_{name}` for logged-in users and/or
     * `wp_ajax_nopriv_{name}` for guests, based on the action's user type.
     */
    public function register(AjaxAction $action): void
    {
        $callback = $this->protect($action);

        if ($action->isBothOrLoggedUsers()) {
            add_action('wp_ajax_'.$action->getName(), $callback);
        }

        if ($action->isBothOrGuestUsers()) {
            add_action('wp_ajax_nopriv_'.$action->getName(), $callback);

            if ($action->getCapability() !== null) {
                $this->reportCapabilityForGuests($action);
            }
        }
    }

    /**
     * The callback to hook: the action's own, wrapped in the checks the action asks for. The nonce is checked
     * first (it tells where the request comes from), then the capability (what the user may do), then the
     * callback runs.
     */
    private function protect(AjaxAction $action): mixed
    {
        $callback = $action->getCallback();
        $capability = $action->getCapability();

        if ($capability !== null) {
            $callback = $this->authorized($callback, $capability);
        }

        $policy = $action->getNoncePolicy();

        if ($policy === NoncePolicy::Undecided) {
            if ($this->verifiesByDefault($action)) {
                $policy = NoncePolicy::Verify;
            } else {
                $this->reportUndecided($action);
            }
        }

        return $policy === NoncePolicy::Verify ? $this->verified($action, $callback) : $callback;
    }

    private function verifiesByDefault(AjaxAction $action): bool
    {
        return (bool) apply_filters(self::NONCE_BY_DEFAULT_FILTER, false, $action->getName());
    }

    /**
     * The callback wrapped in a nonce check: a request without a valid nonce gets a 403 and $callback does not run.
     */
    private function verified(AjaxAction $action, mixed $callback): Closure
    {
        $nonceAction = $action->getNonceAction();

        return static function (mixed ...$arguments) use ($callback, $nonceAction): mixed {
            if (! check_ajax_referer($nonceAction, false, false)) {
                wp_send_json_error([
                    'code' => self::INVALID_NONCE_CODE,
                    'message' => 'Invalid or expired security token.',
                ], 403);

                return null;
            }

            return call_user_func_array($callback, $arguments);
        };
    }

    /**
     * The callback wrapped in a capability check: a guest gets a 401 and a logged-in user without the capability
     * a 403, and $callback does not run.
     */
    private function authorized(mixed $callback, string $capability): Closure
    {
        return static function (mixed ...$arguments) use ($callback, $capability): mixed {
            if (! is_user_logged_in()) {
                wp_send_json_error([
                    'code' => self::UNAUTHENTICATED_CODE,
                    'message' => 'You must be logged in to do this.',
                ], 401);

                return null;
            }

            if (! current_user_can($capability)) {
                wp_send_json_error([
                    'code' => self::FORBIDDEN_CODE,
                    'message' => 'You are not allowed to do this.',
                ], 403);

                return null;
            }

            return call_user_func_array($callback, $arguments);
        };
    }

    /**
     * Tells the developer that an action open to guests requires a capability: a guest is not logged in, so the
     * guest side always answers 401.
     */
    private function reportCapabilityForGuests(AjaxAction $action): void
    {
        $this->tellDeveloper(
            $action,
            sprintf(
                'The AJAX action "%1$s" requires the "%2$s" capability but is open to guests. A guest is not logged in, so guests always receive a 401 from it. Restrict it to logged-in users (->forLoggedUsers()), or drop ->requireCapability() when guests must be served.',
                $action->getName(),
                $action->getCapability(),
            ),
            '1.3.0',
        );
    }

    /**
     * Tells the developer that the action never chose how it is protected.
     */
    private function reportUndecided(AjaxAction $action): void
    {
        $this->tellDeveloper(
            $action,
            sprintf(
                'The AJAX action "%1$s" does not say how it is protected against cross-site request forgery. It runs without a nonce check for now; the next major version verifies a nonce by default. Declare ->requireNonce() (#[Ajax(\'%1$s\', nonce: true)]), or ->withoutNonce() (nonce: false) when no nonce makes sense. Return true from the "%2$s" filter to verify a nonce on every action that did not choose.',
                $action->getName(),
                self::NONCE_BY_DEFAULT_FILTER,
            ),
            '1.2.0',
        );
    }

    /**
     * Shows a notice about an action with `_doing_it_wrong()`, except during an AJAX request: it would be printed
     * into the JSON the browser is waiting for.
     *
     * Actions can be registered before WordPress is loaded (the framework does it for `#[Ajax]` on admin-ajax.php,
     * where only the plugin API exists). The notice then waits for `init`, where it can be shown and where
     * `wp_doing_ajax()` can answer.
     */
    private function tellDeveloper(AjaxAction $action, string $message, string $version): void
    {
        $caller = 'Ajax::listen("'.$action->getName().'")';

        // Holds strings only: the action may be destructing, and must not be kept alive by its own notice.
        $tell = static function () use ($caller, $message, $version): void {
            if (! wp_doing_ajax()) {
                _doing_it_wrong($caller, $message, $version);
            }
        };

        if (function_exists('wp_doing_ajax') && function_exists('_doing_it_wrong')) {
            $tell();

            return;
        }

        add_action('init', $tell);
    }
}

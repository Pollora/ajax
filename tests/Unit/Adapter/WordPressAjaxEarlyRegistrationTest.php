<?php

declare(strict_types=1);

/*
 * The framework registers `#[Ajax]` actions before WordPress is loaded: on admin-ajax.php only the plugin API
 * (wp-includes/plugin.php) exists then. The doubles of tests/Helpers define every function, so each scenario runs in
 * its own PHP process, where the missing functions really are undefined.
 */

/**
 * Runs $scenario in a PHP process that has the plugin API and nothing else of WordPress, and returns what it
 * reported. loadTheRestOfWordPress() defines the functions that come later; fire() runs what is hooked.
 *
 * @return array<array-key, mixed>
 */
function beforeWordPressIsLoaded(string $scenario): array
{
    $preamble = <<<'PHP'
        use Pollora\Ajax\Application\Service\RegisterAjaxActionService;
        use Pollora\Ajax\Adapter\Out\WordPress\WordPressAjaxActionRegistrar;
        use Pollora\Ajax\Factory\AjaxFactory;

        $hooks = $filters = $notices = [];

        function add_action(string $hook, callable $callback): void { $GLOBALS['hooks'][$hook][] = $callback; }
        function apply_filters(string $hook, mixed $value): mixed { return $GLOBALS['filters'][$hook] ?? $value; }
        function fire(string $hook): void { foreach ($GLOBALS['hooks'][$hook] ?? [] as $callback) { $callback(); } }

        function loadTheRestOfWordPress(bool $doingAjax = false): void
        {
            define('TEST_DOING_AJAX', $doingAjax);

            function wp_doing_ajax(): bool { return TEST_DOING_AJAX; }
            function _doing_it_wrong(string $function, string $message, string $version): void
            {
                $GLOBALS['notices'][] = [$function, $message, $version];
            }
            function check_ajax_referer(string $action, mixed $queryArg, bool $stop): bool { return true; }
            function is_user_logged_in(): bool { return true; }
            function current_user_can(string $capability): bool { return false; }
            function wp_send_json_error(mixed $data, int $status): void { $GLOBALS['refusals'][] = $status; }
        }

        if (function_exists('wp_doing_ajax') || function_exists('_doing_it_wrong')) {
            exit('The functions this scenario needs to be missing are defined.');
        }

        $ajax = new AjaxFactory(new RegisterAjaxActionService(new WordPressAjaxActionRegistrar));
        PHP;

    $script = sprintf('require %s;', var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true))
        .$preamble."\n".$scenario;

    $output = (string) shell_exec(
        escapeshellarg(PHP_BINARY).' -d display_errors=stderr -d error_reporting=E_ERROR -r '.escapeshellarg($script).' 2>&1'
    );

    $report = json_decode($output, true);

    expect($report)->toBeArray($output);

    /** @var array<array-key, mixed> $report */
    return $report;
}

dataset('registrations that have something to tell the developer', [
    'an undecided action for logged-in users' => [
        "\$ajax->listen('load_more', 'strlen');",
        ['wp_ajax_load_more'],
        'does not say how it is protected',
        '1.2.0',
    ],
    'an undecided action open to guests' => [
        "\$ajax->listen('load_more', 'strlen')->forAllUsers();",
        ['wp_ajax_load_more', 'wp_ajax_nopriv_load_more'],
        'does not say how it is protected',
        '1.2.0',
    ],
    'an undecided action for guests only' => [
        "\$ajax->listen('load_more', 'strlen')->forGuestUsers();",
        ['wp_ajax_nopriv_load_more'],
        'does not say how it is protected',
        '1.2.0',
    ],
    'a capability required on an action open to guests' => [
        "\$ajax->listen('load_more', 'strlen')->forAllUsers()->withoutNonce()->requireCapability('edit_posts');",
        ['wp_ajax_load_more', 'wp_ajax_nopriv_load_more'],
        'requires the "edit_posts" capability but is open to guests',
        '1.3.0',
    ],
]);

describe('registering before WordPress is loaded', function (): void {
    it('hooks the action, and keeps the notice until WordPress can show it', function (string $registration, array $expectedHooks, string $message, string $version): void {
        $report = beforeWordPressIsLoaded(<<<PHP
            {$registration}
            \$before = array_keys(\$hooks);
            loadTheRestOfWordPress();
            \$early = count(\$notices);
            fire('init');
            echo json_encode(['hooks' => \$before, 'early' => \$early, 'notices' => \$notices]);
            PHP);

        expect($report['hooks'])->toEqualCanonicalizing([...$expectedHooks, 'init'])
            ->and($report['early'])->toBe(0)
            ->and($report['notices'])->toHaveCount(1)
            ->and($report)->toHaveKey('notices.0.0', 'Ajax::listen("load_more")')
            ->and($report)->toHaveKey('notices.0.2', $version)
            ->and(json_encode($report['notices'], JSON_UNESCAPED_SLASHES))->toContain(addcslashes($message, '"'));
    })->with('registrations that have something to tell the developer');

    it('stays silent when the request turns out to be an AJAX one', function (string $registration): void {
        $report = beforeWordPressIsLoaded(<<<PHP
            {$registration}
            loadTheRestOfWordPress(doingAjax: true);
            fire('init');
            echo json_encode(['notices' => \$notices]);
            PHP);

        expect($report['notices'])->toBe([]);
    })->with('registrations that have something to tell the developer');

    it('waits as well when only one of the two functions exists', function (): void {
        $report = beforeWordPressIsLoaded(<<<'PHP'
            if (true) { function wp_doing_ajax(): bool { return false; } }
            $ajax->listen('load_more', 'strlen')->forAllUsers();
            echo json_encode(['hooks' => array_keys($hooks)]);
            PHP);

        expect($report['hooks'])->toContain('wp_ajax_load_more', 'wp_ajax_nopriv_load_more', 'init');
    });

    it('registers every action of a loop that reuses its variable, as the framework discovery does', function (): void {
        $report = beforeWordPressIsLoaded(<<<'PHP'
            $apply = static function () use ($ajax): void {
                foreach (['first', 'second', 'third'] as $name) {
                    try {
                        $action = $ajax->listen($name, 'strlen');
                        $action->forAllUsers();
                        if ($name === 'second') { $action->withoutNonce(); }
                    } catch (\Throwable) {
                    }
                }
            };
            $apply();
            echo json_encode(['hooks' => array_keys($hooks)]);
            PHP);

        expect($report['hooks'])->toContain(
            'wp_ajax_first', 'wp_ajax_nopriv_first',
            'wp_ajax_second', 'wp_ajax_nopriv_second',
            'wp_ajax_third', 'wp_ajax_nopriv_third',
        );
    });

    it('never hooks the next action of the loop without the capability it requires', function (): void {
        // With the filter on, an action left at its defaults by the loop still gets hooked, without its capability.
        $report = beforeWordPressIsLoaded(<<<'PHP'
            $filters['pollora/ajax/nonce_by_default'] = true;
            $ran = [];
            $apply = static function () use ($ajax, &$ran): void {
                $declared = [
                    'public_list' => static fn ($action) => $action->forAllUsers()->requireCapability('read'),
                    'delete_all' => static fn ($action) => $action->forLoggedUsers()->requireCapability('manage_options'),
                ];
                foreach ($declared as $name => $configure) {
                    try {
                        $action = $ajax->listen($name, static function () use ($name, &$ran): void { $ran[] = $name; });
                        $configure($action);
                    } catch (\Throwable) {
                    }
                }
            };
            $apply();
            loadTheRestOfWordPress(doingAjax: true);
            fire('wp_ajax_delete_all');
            echo json_encode(['hooks' => array_keys($hooks), 'ran' => $ran, 'refusals' => $refusals ?? []]);
            PHP);

        expect($report['hooks'])->toContain('wp_ajax_delete_all')
            ->and($report['ran'])->toBe([])
            ->and($report['refusals'])->toBe([403]);
    });
});

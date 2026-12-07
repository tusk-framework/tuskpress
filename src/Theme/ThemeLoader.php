<?php

declare(strict_types=1);

namespace TuskPress\Theme;

use Tusk\Contracts\Attributes\Service;

/**
 * ThemeLoader — Loads the current theme's functions.php (if it exists).
 */
#[Service(scope: 'request')]
class ThemeLoader
{
    public function __construct(
        private readonly \TuskPress\Plugin\HookBus $hookBus,
        private readonly \TuskPress\Infrastructure\Persistence\MySqlOptionRepository $optionRepo
    ) {}

    public function loadActiveTheme(): void
    {
        $theme = (string) $this->optionRepo->get('template', 'tusk-modern');
        $this->loadTheme($theme);
    }

    public function loadTheme(string $theme): void
    {
        if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $theme) !== 1) {
            return;
        }

        $themesRoot = realpath(WP_CONTENT_DIR . '/themes');
        if ($themesRoot === false) {
            return;
        }

        $themePath = realpath($themesRoot . DIRECTORY_SEPARATOR . $theme);
        if ($themePath === false || !is_dir($themePath) || !str_starts_with($themePath, $themesRoot . DIRECTORY_SEPARATOR)) {
            return;
        }

        $functionsFile = $themePath . DIRECTORY_SEPARATOR . 'functions.php';
        if (is_file($functionsFile)) {
            include_once $functionsFile;
        }
    }
}

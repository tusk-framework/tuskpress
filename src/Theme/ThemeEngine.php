<?php

declare(strict_types=1);

namespace TuskPress\Theme;

use Tusk\Contracts\Attributes\Service;

use TuskPress\Domain\Post\Post;
use TuskPress\Infrastructure\Persistence\MySqlOptionRepository;
use TuskPress\Plugin\HookBus;

/**
 * ThemeEngine — TuskPress template engine.
 *
 * Implements the WordPress template hierarchy:
 * Resolves which PHP template to use based on the request type,
 * exposes global variables for compatibility and renders the output.
 */
#[Service(scope: 'request')]
class ThemeEngine
{
    private string $themeDir;
    private string $themeName;

    public function __construct(
        private readonly MySqlOptionRepository $optionRepository,
        private readonly HookBus              $hookBus,
    ) {
        $rawTheme = (string) $this->optionRepository->get('template', 'tusk-modern');
        $this->themeName = $this->sanitizeThemeName($rawTheme);
        $themesDir = (defined('WP_CONTENT_DIR') ? (string) constant('WP_CONTENT_DIR') : dirname(__DIR__, 2) . '/public/wp-content') . '/themes';
        $themesRoot = realpath($themesDir);
        $resolvedThemeDir = $themesRoot !== false
            ? realpath($themesRoot . DIRECTORY_SEPARATOR . $this->themeName)
            : false;

        if ($resolvedThemeDir !== false && is_dir($resolvedThemeDir) && str_starts_with($resolvedThemeDir, $themesRoot . DIRECTORY_SEPARATOR)) {
            $this->themeDir = $resolvedThemeDir;
        } else {
            $this->themeDir = $themesDir . '/tusk-modern';
        }

        $functionsFile = $this->themeDir . '/functions.php';
        if (is_file($functionsFile)) {
            require_once $functionsFile;
        }
    }

    // =========================================================
    // Template Resolution (WordPress Template Hierarchy)
    // =========================================================

    /**
     * Resolves the template for a single post view.
     */
    public function resolveForSingle(Post $post): string
    {
        $type = preg_replace('/[^a-z0-9_-]/i', '', $post->type->value) ?? 'post';
        $slug = $this->sanitizeSlug($post->slug);

        $candidates = [];
        if ($slug !== '') {
            $candidates[] = "single-{$type}-{$slug}.php";
        }
        $candidates[] = "single-{$type}.php";
        $candidates[] = 'single.php';
        $candidates[] = 'singular.php';
        $candidates[] = 'index.php';

        return $this->findTemplate($candidates);
    }

    /**
     * Resolves the template for a page.
     */
    public function resolveForPage(Post $post): string
    {
        $slug = $this->sanitizeSlug($post->slug);

        $candidates = [];
        if ($slug !== '') {
            $candidates[] = "page-{$slug}.php";
        }
        $candidates[] = 'page-' . ($post->id->value ?? $post->idValue ?? 0) . '.php';
        $candidates[] = 'page.php';
        $candidates[] = 'singular.php';
        $candidates[] = 'index.php';

        return $this->findTemplate($candidates);
    }

    /**
     * Resolves the template for a category archive.
     */
    public function resolveForCategory(string $slug = ''): string
    {
        $safeSlug = $this->sanitizeSlug($slug);
        $candidates = $safeSlug !== ''
            ? ["category-{$safeSlug}.php", 'category.php', 'archive.php', 'index.php']
            : ['category.php', 'archive.php', 'index.php'];

        return $this->findTemplate($candidates);
    }

    /**
     * Resolves the template for a tag archive.
     */
    public function resolveForTag(string $slug = ''): string
    {
        $safeSlug = $this->sanitizeSlug($slug);
        $candidates = $safeSlug !== ''
            ? ["tag-{$safeSlug}.php", 'tag.php', 'archive.php', 'index.php']
            : ['tag.php', 'archive.php', 'index.php'];

        return $this->findTemplate($candidates);
    }

    /**
     * Resolves the template for the home (post list).
     */
    public function resolveForHome(): string
    {
        return $this->findTemplate(['home.php', 'index.php']);
    }

    /**
     * Resolves the template for the front page.
     */
    public function resolveForFrontPage(): string
    {
        return $this->findTemplate(['front-page.php', 'home.php', 'index.php']);
    }

    /**
     * Resolves the search template.
     */
    public function resolveForSearch(): string
    {
        return $this->findTemplate(['search.php', 'index.php']);
    }

    /**
     * Resolves the 404 template.
     */
    public function resolveFor404(): string
    {
        return $this->findTemplate(['404.php', 'index.php']);
    }

    // =========================================================
    // Rendering
    // =========================================================

    /**
     * Renders a template with variables.
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = []): string
    {
        if (!file_exists($template)) {
            return $this->renderFallback($data);
        }

        // Passes hookBus so modern templates can use it
        $data['hookBus'] = $this->hookBus;

        // Exposes variables locally to the template
        extract($data, EXTR_SKIP);

        ob_start();
        require $template;
        return ob_get_clean() ?: '';
    }

    /**
     * Renders a partial.
     * @param array<string, mixed> $args
     */
    public function renderPart(string $slug, ?string $name = null, array $args = []): string
    {
        $candidates = $name
            ? ["{$slug}-{$name}.php", "{$slug}.php"]
            : ["{$slug}.php"];

        $template = $this->findTemplate($candidates);

        $args['hookBus'] = $this->hookBus;
        extract($args, EXTR_SKIP);

        ob_start();
        if (file_exists($template)) {
            require $template;
        }
        return ob_get_clean() ?: '';
    }

    // =========================================================
    // Theme info
    // =========================================================

    public function getThemeDir(): string
    {
        return $this->themeDir;
    }

    public function getThemeName(): string
    {
        return $this->themeName;
    }

    public function getThemeUri(): string
    {
        $contentUrl = defined('WP_CONTENT_URL') ? (string) constant('WP_CONTENT_URL') : '/wp-content';
        return $contentUrl . '/themes/' . $this->themeName;
    }

    /**
     * @return array<string, string>
     */
    public function getThemeData(): array
    {
        $styleFile = $this->themeDir . '/style.css';
        if (!file_exists($styleFile)) {
            return ['Name' => $this->themeName];
        }

        $content = file_get_contents($styleFile, false, null, 0, 4096);
        if ($content === false) {
            return ['Name' => $this->themeName];
        }
        $headers = [
            'Name'        => 'Theme Name',
            'Version'     => 'Version',
            'Description' => 'Description',
            'Author'      => 'Author',
            'AuthorURI'   => 'Author URI',
            'ThemeURI'    => 'Theme URI',
        ];

        $data = [];
        foreach ($headers as $field => $regex) {
            preg_match('/^[ \t\/*#@]*' . preg_quote($regex, '/') . ':\s*(.+)$/mi', $content, $match);
            $data[$field] = isset($match[1]) ? trim($match[1]) : '';
        }

        return $data;
    }

    // =========================================================
    // Private helpers
    // =========================================================

    /**
     * @param array<int, string> $candidates
     */
    private function findTemplate(array $candidates): string
    {
        $baseThemeDir = realpath($this->themeDir);

        if ($baseThemeDir !== false) {
            foreach ($candidates as $candidate) {
                $candidateName = basename((string) $candidate);
                if ($candidateName === '' || !str_ends_with($candidateName, '.php')) {
                    continue;
                }
                $resolved = realpath($baseThemeDir . DIRECTORY_SEPARATOR . $candidateName);
                if ($resolved !== false && is_file($resolved) && str_starts_with($resolved, $baseThemeDir . DIRECTORY_SEPARATOR)) {
                    return $resolved;
                }
            }

            // Fallback: theme index.php
            $indexPath = realpath($baseThemeDir . DIRECTORY_SEPARATOR . 'index.php');
            if ($indexPath !== false && is_file($indexPath) && str_starts_with($indexPath, $baseThemeDir . DIRECTORY_SEPARATOR)) {
                return $indexPath;
            }
        }

        // Final fallback: TuskPress internal template
        return dirname(__DIR__, 2) . '/templates/fallback/index.php';
    }

    private function sanitizeThemeName(string $theme): string
    {
        return preg_match('/\A[a-zA-Z0-9_-]+\z/', $theme) === 1 ? $theme : 'tusk-modern';
    }

    private function sanitizeSlug(string $slug): string
    {
        return preg_match('/\A[a-z0-9-]+\z/', $slug) === 1 ? $slug : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFallback(array $data = []): string
    {
        return '<!DOCTYPE html><html><head><title>TuskPress</title></head><body>
            <h1>TuskPress</h1>
            <p>Configure a theme in <a href="/wp-admin/themes.php">Appearance → Themes</a>.</p>
        </body></html>';
    }
}

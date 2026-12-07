<?php

declare(strict_types=1);

namespace TuskPress\Http\Controllers\Admin;


use Tusk\Security\Attribute\Authenticated;

use Tusk\Contracts\Attributes\Service;
use Tusk\Web\Attribute\Route;
use Tusk\Web\Attribute\Controller;
use Psr\Http\Message\ResponseInterface;
use Tusk\Web\Http\Request;
use Tusk\Web\Http\Response;
use TuskPress\Domain\User\User;
use TuskPress\Http\Middleware\CsrfMiddleware;
#[Service(scope: 'request')]
#[Authenticated]
#[Controller]
class AdminThemeController {
    public function __construct(
        private readonly \Tusk\Security\Contract\GuardInterface $guard,
        private readonly \TuskPress\Infrastructure\Persistence\MySqlOptionRepository $optionRepo
    ) {}

    #[Route('/wp-admin/themes', methods: ['GET'])]
    public function index(Request $request): ResponseInterface {
        if (!$this->guard->check()) {
            return Response::redirect('/wp-login');
        }
        $user = $this->guard->user();
        if (!$user instanceof User || !$user->can('switch_themes')) {
            return Response::html('<h1>403 Forbidden</h1>', 403);
        }

        $activeTheme = $this->optionRepo->get('template', 'tusk-modern');
        $themesDir = dirname(__DIR__, 4) . '/public/wp-content/themes';
        $themesHtml = '';

        if (is_dir($themesDir)) {
            $folders = array_diff(scandir($themesDir), ['..', '.']);
            foreach ($folders as $folder) {
                if (is_dir($themesDir . '/' . $folder)) {
                    $isActive = ($folder === $activeTheme);
                    $themeName = ucfirst($folder);
                    $screenshot = '/wp-content/themes/' . $folder . '/screenshot.png';
                    
                    // Fallback to random unsplash if no screenshot
                    if (!file_exists($themesDir . '/' . $folder . '/screenshot.png') && !file_exists($themesDir . '/' . $folder . '/screenshot.jpg')) {
                        $screenshot = 'https://images.unsplash.com/photo-1498050108023-c5249f4df085?w=600&q=80';
                    }

                    if ($isActive) {
                        $themesHtml = $this->renderActiveThemeCard($themeName, $screenshot, $folder) . $themesHtml;
                    } else {
                        $themesHtml .= $this->renderThemeCard($themeName, $screenshot, $folder);
                    }
                }
            }
        }

        $contentHtml = <<<HTML
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px;">
            <h2 style="font-size: 20px; font-weight: 600;">Installed Themes</h2>
        </div>

        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 24px;">
            {$themesHtml}
        </div>
        HTML;

        $siteName = $this->optionRepo->get('blogname', 'TuskPress');
        $user = $this->guard->user();
        $username = $user && method_exists($user, 'getDisplayName') ? $user->getDisplayName() : 'Administrator';

        return Response::html(AdminView::render('Themes', $contentHtml, $siteName, $username));
    }

    #[Route('/wp-admin/themes/activate', methods: ['POST'])]
    public function activate(Request $request): ResponseInterface {
        if (!$this->guard->check()) {
            return Response::redirect('/wp-login');
        }
        $user = $this->guard->user();
        if (!$user instanceof User || !$user->can('switch_themes')) {
            return Response::html('<h1>403 Forbidden</h1>', 403);
        }

        $body = is_array($request->request) ? $request->request : [];
        $theme = (string) ($body['theme'] ?? '');
        if ($theme !== '') {
            if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $theme) !== 1) {
                return Response::html('<h1>400 Bad Request</h1><p>Invalid theme name.</p>', 400);
            }
            $themesBase = defined('WP_CONTENT_DIR')
                ? (string) constant('WP_CONTENT_DIR') . '/themes'
                : dirname(__DIR__, 4) . '/public/wp-content/themes';
            $themesRoot = realpath($themesBase);
            $themeDir = $themesRoot !== false ? realpath($themesRoot . DIRECTORY_SEPARATOR . $theme) : false;
            if ($themesRoot === false || $themeDir === false || !is_dir($themeDir) || !str_starts_with($themeDir, $themesRoot . DIRECTORY_SEPARATOR)) {
                return Response::html('<h1>400 Bad Request</h1><p>Theme not found.</p>', 400);
            }

            $this->optionRepo->set('template', $theme);
        }

        return Response::redirect('/wp-admin/themes');
    }

    #[Route('/wp-admin/customize', methods: ['GET'])]
    public function customize(Request $request): ResponseInterface {
        if (!$this->guard->check()) {
            return Response::redirect('/wp-login');
        }
        $user = $this->guard->user();
        if (!$user instanceof User || !$user->can('switch_themes')) {
            return Response::html('<h1>403 Forbidden</h1>', 403);
        }

        $activeTheme = htmlspecialchars((string) $this->optionRepo->get('template', 'tusk-modern'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        
        $contentHtml = <<<HTML
        <div class="card">
            <div class="card-header">
                <h2 class="card-title">Customize: {$activeTheme}</h2>
            </div>
            <div class="card-body">
                <p style="color: var(--text-muted); margin-bottom: 24px;">The real-time Visual Customizer is planned for upcoming versions of TuskPress.</p>
                
                <div style="background: rgba(108,99,255,0.05); border: 1px solid rgba(108,99,255,0.2); padding: 20px; border-radius: 12px; margin-bottom: 24px;">
                    <h3 style="font-size: 16px; margin-bottom: 12px; color: #fff;">Quick Settings</h3>
                    <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 16px;">To change basic visual identity (Site Title and Tagline), go to general settings.</p>
                    <a href="/wp-admin/options-general" class="btn btn-primary">Go to General Settings</a>
                </div>
                
                <a href="/wp-admin/themes" class="btn btn-ghost">← Back to Themes</a>
            </div>
        </div>
        HTML;

        $siteName = $this->optionRepo->get('blogname', 'TuskPress');
        $user = $this->guard->user();
        $username = $user && method_exists($user, 'getDisplayName') ? $user->getDisplayName() : 'Administrator';

        return Response::html(AdminView::render('Customize', $contentHtml, $siteName, $username));
    }

    private function renderActiveThemeCard(string $themeName, string $screenshot, string $folder): string {
        $themeNameEsc = htmlspecialchars($themeName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $screenshotEsc = htmlspecialchars($screenshot, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $folderEsc = htmlspecialchars($folder, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return <<<HTML
        <div class="card" style="border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent);">
            <div style="aspect-ratio: 16/9; background: #222; position: relative;">
                <img src="{$screenshotEsc}" style="width: 100%; height: 100%; object-fit: cover; opacity: 0.8;" alt="">
                <div style="position: absolute; top: 12px; right: 12px; background: var(--accent); color: #fff; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 600; letter-spacing: 0.5px; text-transform: uppercase;">Active</div>
            </div>
            <div class="card-body">
                <h3 style="font-size: 16px; font-weight: 600; margin-bottom: 8px;">{$themeNameEsc}</h3>
                <p style="font-size: 13px; color: var(--text-muted); margin-bottom: 16px; line-height: 1.5;">The current default theme. ({$folderEsc})</p>
                <div style="display: flex; gap: 8px;">
                    <a href="/wp-admin/customize" class="btn btn-primary" style="flex: 1; justify-content: center; text-decoration: none;">Customize</a>
                    <a href="/" target="_blank" class="btn btn-ghost" style="flex: 1; justify-content: center; text-decoration: none;">View Site</a>
                </div>
            </div>
        </div>
        HTML;
    }

    private function renderThemeCard(string $themeName, string $screenshot, string $folder): string {
        $themeNameEsc = htmlspecialchars($themeName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $screenshotEsc = htmlspecialchars($screenshot, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $folderEsc = htmlspecialchars($folder, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $csrfField = CsrfMiddleware::field();
        return <<<HTML
        <div class="card">
            <div style="aspect-ratio: 16/9; background: #111; position: relative;">
                <img src="{$screenshotEsc}" style="width: 100%; height: 100%; object-fit: cover; opacity: 0.6;" alt="">
            </div>
            <div class="card-body">
                <h3 style="font-size: 16px; font-weight: 600; margin-bottom: 8px;">{$themeNameEsc}</h3>
                <p style="font-size: 13px; color: var(--text-muted); margin-bottom: 16px; line-height: 1.5;">Theme installed in the {$folderEsc} directory.</p>
                <div style="display: flex; gap: 8px;">
                    <form method="POST" action="/wp-admin/themes/activate" style="flex: 1; display: flex;">
                        {$csrfField}
                        <input type="hidden" name="theme" value="{$folderEsc}">
                        <button type="submit" class="btn btn-ghost" style="flex: 1; justify-content: center;">Activate</button>
                    </form>
                </div>
            </div>
        </div>
        HTML;
    }
}



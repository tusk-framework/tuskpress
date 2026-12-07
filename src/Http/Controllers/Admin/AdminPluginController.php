<?php

declare(strict_types=1);

namespace TuskPress\Http\Controllers\Admin;

use Psr\Http\Message\ResponseInterface;
use Tusk\Security\Attribute\Authenticated;
use Tusk\Contracts\Attributes\Service;
use Tusk\Web\Attribute\Route;
use Tusk\Web\Attribute\Controller;
use Tusk\Web\Http\Request;
use Tusk\Web\Http\Response;
use TuskPress\Domain\User\User;
use TuskPress\Http\Middleware\CsrfMiddleware;
use TuskPress\Plugin\PluginManager;
use TuskPress\Infrastructure\Persistence\MySqlOptionRepository;

#[Service(scope: 'request')]
#[Authenticated]
#[Controller]
class AdminPluginController {
    public function __construct(
        private readonly \Tusk\Security\Contract\GuardInterface $guard,
        private readonly MySqlOptionRepository $optionRepo,
        private readonly PluginManager $pluginManager
    ) {}

    #[Route('/wp-admin/plugins', methods: ['GET'])]
    public function index(Request $request): ResponseInterface {
        if (!$this->guard->check()) {
            return Response::redirect('/wp-login');
        }

        $user = $this->guard->user();
        if (!$user instanceof User || !$user->can('activate_plugins')) {
            return Response::html('<h1>403 Forbidden</h1>', 403);
        }

        $installed = $this->pluginManager->getInstalledPlugins();
        $activePlugins = $this->optionRepo->get('active_plugins', []);

        $rowsHtml = '';
        $csrfField = CsrfMiddleware::field();

        foreach ($installed as $path => $data) {
            $isActive = in_array($path, $activePlugins, true);
            $name = htmlspecialchars($data['Name'] ?: $path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $desc = htmlspecialchars($data['Description'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $version = htmlspecialchars($data['Version'] ?? '1.0.0', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $author = htmlspecialchars($data['Author'] ?? 'Unknown', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $escapedPath = htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            
            if ($isActive) {
                // Ativo
                $borderClass = 'border-left: 4px solid var(--accent); background: rgba(108,99,255,0.03);';
                $actions = <<<HTML
                <form method="POST" action="/wp-admin/plugins" style="display:inline;" data-confirm="Are you sure you want to deactivate this plugin?">
                    {$csrfField}
                    <input type="hidden" name="action" value="deactivate">
                    <input type="hidden" name="plugin" value="{$escapedPath}">
                    <button type="submit" class="btn btn-ghost" style="color: var(--danger); padding: 0;">Deactivate</button>
                </form>
                HTML;
            } else {
                // Inativo
                $borderClass = 'border-left: 4px solid transparent;';
                $actions = <<<HTML
                <form method="POST" action="/wp-admin/plugins" style="display:inline;">
                    {$csrfField}
                    <input type="hidden" name="action" value="activate">
                    <input type="hidden" name="plugin" value="{$escapedPath}">
                    <button type="submit" class="btn btn-ghost" style="color: var(--success); padding: 0;">Activate</button>
                </form>
                HTML;
            }

            $rowsHtml .= <<<HTML
            <tr style="{$borderClass}">
                <td style="width: 300px;">
                    <div style="font-weight: 600; color: #fff; margin-bottom: 8px;">{$name}</div>
                    <div style="display: flex; gap: 8px; font-size: 12px; align-items: center;">
                        {$actions}
                    </div>
                </td>
                <td>
                    <div style="font-size: 14px; margin-bottom: 8px; line-height: 1.5;">{$desc}</div>
                    <div style="font-size: 12px; color: var(--text-muted);">
                        Version {$version} | By {$author}
                    </div>
                </td>
            </tr>
            HTML;
        }

        if (empty($rowsHtml)) {
            $rowsHtml = '<tr><td colspan="2" style="text-align: center; color: var(--text-muted); padding: 40px;">No plugins found in wp-content/plugins.</td></tr>';
        }

        $contentHtml = <<<HTML
        <div class="card">
            <div class="card-header">
                <div class="card-title">Installed Plugins</div>
            </div>
            <div class="card-body" style="padding: 0;">
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Plugin</th>
                                <th>Description</th>
                            </tr>
                        </thead>
                        <tbody>
                            {$rowsHtml}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        HTML;

        $siteName = $this->optionRepo->get('blogname', 'TuskPress');
        $user = $this->guard->user();
        $username = $user && method_exists($user, 'getDisplayName') ? $user->getDisplayName() : 'Administrator';

        return Response::html(AdminView::render('Plugins', $contentHtml, $siteName, $username));
    }

    #[Route('/wp-admin/plugins', methods: ['POST'])]
    public function process(Request $request): ResponseInterface {
        if (!$this->guard->check()) {
            return Response::redirect('/wp-login');
        }

        $user = $this->guard->user();
        if (!$user instanceof User || !$user->can('activate_plugins')) {
            return Response::html('<h1>403 Forbidden</h1>', 403);
        }

        $body = $request->getParsedBody();
        $action = is_array($body) ? (string) ($body['action'] ?? '') : '';
        $plugin = is_array($body) ? (string) ($body['plugin'] ?? '') : '';

        if ($plugin !== '') {
            $installed = $this->pluginManager->getInstalledPlugins();
            if (!array_key_exists($plugin, $installed)) {
                return Response::html('<h1>400 Bad Request</h1><p>Invalid plugin.</p>', 400);
            }

            $activePlugins = $this->optionRepo->get('active_plugins', []);
            if (!is_array($activePlugins)) {
                $activePlugins = [];
            }

            if ($action === 'activate') {
                if (!in_array($plugin, $activePlugins, true)) {
                    $activePlugins[] = $plugin;
                    $this->optionRepo->set('active_plugins', array_values($activePlugins));
                }
            } elseif ($action === 'deactivate') {
                $key = array_search($plugin, $activePlugins, true);
                if ($key !== false) {
                    unset($activePlugins[$key]);
                    $this->optionRepo->set('active_plugins', array_values($activePlugins));
                }
            }
        }

        return Response::redirect('/wp-admin/plugins');
    }
}



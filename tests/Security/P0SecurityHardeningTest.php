<?php

declare(strict_types=1);

namespace TuskPress\Tests\Security;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tusk\Web\Http\Request;
use TuskPress\Domain\Option\Option;
use TuskPress\Domain\Post\Post;
use TuskPress\Domain\Post\PostId;
use TuskPress\Domain\Post\PostQuery;
use TuskPress\Domain\Post\PostStatus;
use TuskPress\Domain\Post\PostType;
use TuskPress\Domain\User\UserId;
use TuskPress\Http\Controllers\Admin\AdminAuthController;
use TuskPress\Http\Controllers\Api\ApiPostController;
use TuskPress\Http\Middleware\CsrfMiddleware;
use TuskPress\Infrastructure\Persistence\MySqlOptionRepository;
use TuskPress\Infrastructure\Persistence\MySqlPostRepository;
use TuskPress\Plugin\HookBus;
use TuskPress\Plugin\PluginManager;
use TuskPress\Theme\ThemeEngine;

final class P0SecurityHardeningTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function test_csrf_middleware_blocks_missing_and_invalid_tokens_and_allows_valid_or_api(): void
    {
        $middleware = new CsrfMiddleware();
        $okHandler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'ok');
            }
        };

        // Safe GET passes without token
        $getResp = $middleware->process(new ServerRequest('GET', '/wp-admin/edit'), $okHandler);
        $this->assertSame(200, $getResp->getStatusCode());

        // Missing token on POST fails 403
        $missingResp = $middleware->process(new ServerRequest('POST', '/wp-admin/post'), $okHandler);
        $this->assertSame(403, $missingResp->getStatusCode());

        // Generate session token and verify invalid token fails 403
        $token = CsrfMiddleware::token();
        $badReq = (new ServerRequest('POST', '/wp-admin/post'))
            ->withParsedBody([CsrfMiddleware::FORM_FIELD => 'wrong-token']);
        $this->assertSame(403, $middleware->process($badReq, $okHandler)->getStatusCode());

        // Valid form token passes 200
        $goodReq = (new ServerRequest('POST', '/wp-admin/post'))
            ->withParsedBody([CsrfMiddleware::FORM_FIELD => $token]);
        $this->assertSame(200, $middleware->process($goodReq, $okHandler)->getStatusCode());

        // Valid header token passes 200
        $headerReq = (new ServerRequest('POST', '/wp-admin/upload/process'))
            ->withHeader(CsrfMiddleware::HEADER_NAME, $token);
        $this->assertSame(200, $middleware->process($headerReq, $okHandler)->getStatusCode());

        // /wp-json/ API routes are exempt from browser-session CSRF
        $apiReq = new ServerRequest('POST', '/wp-json/wp/v2/posts');
        $this->assertSame(200, $middleware->process($apiReq, $okHandler)->getStatusCode());
    }

    public function test_option_repository_rejects_php_object_injection_and_roundtrips_arrays(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Domain'], true);
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $em = new EntityManager($conn, $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Option::class)]);

        $repo = new MySqlOptionRepository($em);

        // Inject a serialized PHP object directly into DB
        $evilPayload = serialize(new \stdClass());
        $em->persist(new Option('evil_option', $evilPayload, 'yes'));
        $em->flush();

        // Decoding must NOT instantiate stdClass; returns raw string instead
        $decoded = $repo->get('evil_option');
        $this->assertIsString($decoded);
        $this->assertSame($evilPayload, $decoded);

        // Arrays round-trip via JSON
        $repo->set('active_plugins', ['hello/hello.php']);
        $em->clear();
        $freshRepo = new MySqlOptionRepository($em);
        $this->assertSame(['hello/hello.php'], $freshRepo->get('active_plugins'));
    }

    public function test_plugin_manager_and_theme_engine_block_path_traversal(): void
    {
        $manager = new PluginManager(new HookBus());
        // Must not throw or include outside pluginsDir
        $this->assertSame([], $manager->getPluginData('../../composer.json'));
        $manager->loadPlugin('../../bootstrap/app.php');

        if (!defined('WP_CONTENT_DIR')) {
            define('WP_CONTENT_DIR', dirname(__DIR__, 2).'/public/wp-content');
        }

        $optionRepo = $this->createMock(MySqlOptionRepository::class);
        $optionRepo->method('get')->willReturn('../../../etc');

        $engine = new ThemeEngine($optionRepo, new HookBus());
        $resolved = $engine->resolveForCategory('../../evil');
        $this->assertStringEndsWith('index.php', $resolved);
        $this->assertStringNotContainsString('..', $resolved);
    }

    public function test_api_post_controller_blocks_unauthenticated_non_publish_status_and_redacts_password_posts(): void
    {
        $post = new Post(
            id: new PostId(10),
            title: 'Secret Post',
            content: 'Top secret body',
            excerpt: 'Secret excerpt',
            slug: 'secret-post',
            authorId: new UserId(1),
            type: PostType::Post,
            status: PostStatus::Publish,
        );
        $post->password = 'my-secret-password';

        $postRepo = $this->createMock(MySqlPostRepository::class);
        $postRepo->method('findAll')->willReturn([$post]);
        $postRepo->method('count')->willReturn(1);
        $postRepo->method('findById')->willReturn($post);

        $optionRepo = $this->createMock(MySqlOptionRepository::class);
        $optionRepo->method('get')->willReturn('http://localhost:8000');

        $controller = new ApiPostController($postRepo, $optionRepo);

        // Unauthenticated ?status=draft must be rejected (401)
        $draftResp = $controller->index(new Request(new ServerRequest('GET', '/wp-json/wp/v2/posts?status=draft')));
        $this->assertSame(401, $draftResp->getStatusCode());

        // Password-protected post content/excerpt must be redacted for anonymous callers
        $showResp = $controller->show(10, new Request(new ServerRequest('GET', '/wp-json/wp/v2/posts/10')));
        $this->assertSame(200, $showResp->getStatusCode());
        $payload = json_decode((string) $showResp->getBody(), true);
        $this->assertTrue($payload['content']['protected']);
        $this->assertSame('', $payload['content']['rendered']);
        $this->assertSame('', $payload['excerpt']['rendered']);
    }

    public function test_open_redirect_sanitizer_and_block_renderer_xss_protection(): void
    {
        $this->assertSame('/wp-admin/', AdminAuthController::sanitizeRedirectTarget('https://evil.example/phish'));
        $this->assertSame('/wp-admin/', AdminAuthController::sanitizeRedirectTarget('//evil.example/phish'));
        $this->assertSame('/wp-admin/', AdminAuthController::sanitizeRedirectTarget('javascript:alert(1)'));
        $this->assertSame('/wp-admin', AdminAuthController::sanitizeRedirectTarget('wp-admin'));
        $this->assertSame('/wp-admin/edit', AdminAuthController::sanitizeRedirectTarget('/wp-admin/edit'));

        require_once dirname(__DIR__, 2).'/public/wp-content/themes/tusk-modern/functions.php';
        $json = json_encode([
            'blocks' => [
                ['type' => 'paragraph', 'data' => ['text' => '<script>alert(1)</script>']],
                ['type' => 'header', 'data' => ['level' => 99, 'text' => '<b>Title</b>']],
                ['type' => 'image', 'data' => ['url' => 'javascript:alert(1)', 'caption' => '"><img src=x>']],
            ],
        ]);

        $rendered = \tusk_render_blocks((string) $json);
        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringNotContainsString('javascript:', $rendered);
        $this->assertStringNotContainsString('<h99>', $rendered);
        $this->assertStringContainsString('<h6>&lt;b&gt;Title&lt;/b&gt;</h6>', $rendered);
    }
}

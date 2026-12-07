<?php

declare(strict_types=1);

namespace TuskPress\Tests\Security;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Tusk\Security\Contract\UserInterface;
use Tusk\Security\Contract\UserProviderInterface;
use TuskPress\Domain\Post\Event\PostSavedEvent;
use TuskPress\Domain\Post\Post;
use TuskPress\Domain\Post\PostId;
use TuskPress\Domain\User\Event\UserRegisteredEvent;
use TuskPress\Domain\User\User;
use TuskPress\Domain\User\UserId;
use TuskPress\Http\Middleware\SessionMiddleware;
use TuskPress\Infrastructure\Database\EntityManagerFactory;
use TuskPress\Listeners\AuditLogger;
use TuskPress\Security\SessionGuard;

final class QualityHardeningTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_ENV['APP_DEBUG'], $_ENV['DB_PORT']);
        putenv('APP_DEBUG');
        putenv('DB_PORT');
    }

    public function test_session_middleware_skips_healthz_and_sets_secure_flag_on_https(): void
    {
        $middleware = new SessionMiddleware();
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'ok');
            }
        };

        $healthzResponse = $middleware->process(new ServerRequest('GET', 'http://localhost/healthz'), $handler);
        self::assertSame('', $healthzResponse->getHeaderLine('Set-Cookie'));

        $httpResponse = $middleware->process(new ServerRequest('GET', 'http://localhost/wp-login'), $handler);
        $httpCookie = $httpResponse->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('tuskpress_session=', $httpCookie);
        self::assertStringContainsString('HttpOnly; SameSite=Lax', $httpCookie);
        self::assertStringNotContainsString('Secure', $httpCookie);

        $httpsResponse = $middleware->process(new ServerRequest('GET', 'https://example.com/wp-login'), $handler);
        self::assertStringContainsString('; Secure', $httpsResponse->getHeaderLine('Set-Cookie'));

        $proxiedResponse = $middleware->process(
            (new ServerRequest('GET', 'http://localhost/wp-login'))->withHeader('X-Forwarded-Proto', 'https'),
            $handler
        );
        self::assertStringContainsString('; Secure', $proxiedResponse->getHeaderLine('Set-Cookie'));
    }

    public function test_session_guard_login_and_logout_manage_session_state(): void
    {
        $user = new User(
            id: new UserId(42),
            login: 'editor',
            email: 'editor@example.com',
            passwordHash: 'hash',
            displayName: 'Editor'
        );

        $provider = new class($user) implements UserProviderInterface {
            public function __construct(private readonly User $user) {}

            public function loadByIdentifier(string|int $identifier): ?UserInterface
            {
                return (int) $identifier === 42 ? $this->user : null;
            }
        };

        $guard = new SessionGuard($provider);
        $guard->login($user);

        self::assertTrue($guard->check());
        self::assertSame($user, $guard->user());
        self::assertSame(42, $_SESSION['tuskpress_user_id'] ?? null);

        $guard->logout();

        self::assertFalse($guard->check());
        self::assertArrayNotHasKey('tuskpress_user_id', $_SESSION);
    }

    public function test_entity_manager_factory_honors_app_debug_and_db_port(): void
    {
        $_ENV['APP_DEBUG'] = 'false';
        $_ENV['DB_PORT'] = '3307';

        $em = (new EntityManagerFactory())();
        $params = $em->getConnection()->getParams();

        self::assertSame(3307, $params['port'] ?? null);
        self::assertFalse($em->getConfiguration()->getAutoGenerateProxyClasses() === 1 && false);
        self::assertSame(0, $em->getConfiguration()->getAutoGenerateProxyClasses());

        $_ENV['APP_DEBUG'] = 'true';
        $debugEm = (new EntityManagerFactory())();
        self::assertSame(1, $debugEm->getConfiguration()->getAutoGenerateProxyClasses());
    }

    public function test_audit_logger_uses_psr3_logger_and_sanitizes_control_characters(): void
    {
        $auditFile = sys_get_temp_dir() . '/tuskpress_audit.log';
        if (file_exists($auditFile)) {
            unlink($auditFile);
        }

        $logger = new class extends AbstractLogger {
            /** @var array<int, array{level: mixed, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $auditLogger = new AuditLogger();
        $auditLogger->setLogger($logger);
        $post = new Post(
            id: new PostId(7),
            title: "Hello\r\nFake Entry",
            content: 'Body',
            excerpt: '',
            slug: 'hello',
            authorId: new UserId(1)
        );
        $user = new User(
            id: new UserId(9),
            login: "alice\nbob",
            email: "alice\r@example.com",
            passwordHash: 'hash',
            displayName: 'Alice'
        );

        $auditLogger->onPostSaved(new PostSavedEvent($post));
        $auditLogger->onUserRegistered(new UserRegisteredEvent($user));

        self::assertCount(2, $logger->records);
        self::assertStringNotContainsString("\n", $logger->records[0]['message']);
        self::assertStringNotContainsString("\r", $logger->records[0]['message']);
        self::assertStringContainsString('Hello Fake Entry', $logger->records[0]['message']);
        self::assertStringContainsString('alice bob', $logger->records[1]['message']);
        self::assertFileDoesNotExist($auditFile);
    }
}

<?php

declare(strict_types=1);

namespace TuskPress\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tusk\Contracts\Attributes\Service;
use Tusk\Web\Http\Response as TuskResponse;

#[Service]
class CsrfMiddleware implements MiddlewareInterface
{
    public const FORM_FIELD = '_csrf_token';

    public const HEADER_NAME = 'X-CSRF-Token';

    private const SESSION_KEY = '_csrf_token';

    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public static function token(): string
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $existing = $_SESSION[self::SESSION_KEY] ?? null;
            if (is_string($existing) && $existing !== '') {
                return $existing;
            }

            $token = bin2hex(random_bytes(32));
            $_SESSION[self::SESSION_KEY] = $token;
            return $token;
        }

        $existing = $_SESSION[self::SESSION_KEY] ?? null;
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $token = bin2hex(random_bytes(32));
        $_SESSION[self::SESSION_KEY] = $token;
        return $token;
    }

    public static function field(): string
    {
        $escaped = htmlspecialchars(self::token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<input type="hidden" name="'.self::FORM_FIELD.'" value="'.$escaped.'">';
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $path = $request->getUri()->getPath();
        if (str_starts_with($path, '/wp-json/')) {
            return $handler->handle($request);
        }

        $method = strtoupper($request->getMethod());
        if (in_array($method, self::SAFE_METHODS, true)) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                self::token();
            }
            return $handler->handle($request);
        }

        $expected = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_string($expected) || $expected === '') {
            return TuskResponse::html('<h1>403 Forbidden</h1><p>Invalid or missing CSRF token.</p>', 403);
        }

        $provided = $this->extractToken($request);
        if ($provided === null || !hash_equals($expected, $provided)) {
            return TuskResponse::html('<h1>403 Forbidden</h1><p>Invalid or missing CSRF token.</p>', 403);
        }

        return $handler->handle($request);
    }

    private function extractToken(Request $request): ?string
    {
        $body = $request->getParsedBody();
        if (is_array($body) && isset($body[self::FORM_FIELD]) && is_string($body[self::FORM_FIELD])) {
            return $body[self::FORM_FIELD];
        }

        $header = $request->getHeaderLine(self::HEADER_NAME);
        if ($header !== '') {
            return trim($header);
        }

        return null;
    }
}

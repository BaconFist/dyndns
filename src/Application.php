<?php

declare(strict_types=1);

namespace Baconfist\Dyndns;

use Baconfist\Dyndns\Http\Router;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response;
use Throwable;

/**
 * Top-level HTTP request handler with logging and error boundaries.
 */
final class Application
{
    public function __construct(
        private readonly array $config,
        private readonly LoggerInterface $logger,
        private readonly Router $router,
    ) {
    }

    /**
     * @return callable(ServerRequestInterface): ResponseInterface
     */
    public function httpHandler(): callable
    {
        return function (ServerRequestInterface $request): ResponseInterface {
            $started = microtime(true);
            try {
                $response = $this->router->dispatch($request);
            } catch (Throwable $e) {
                $this->logger->error('Unhandled exception: {message}', [
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $response = new Response(
                    500,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    "Internal Server Error\n",
                );
            }

            $ms = (int) ((microtime(true) - $started) * 1000);
            $this->logger->info('{method} {path} → {status} ({ms}ms)', [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'status' => $response->getStatusCode(),
                'ms' => $ms,
            ]);

            return $this->withSecurityHeaders($response);
        };
    }

    private function withSecurityHeaders(ResponseInterface $response): ResponseInterface
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'",
        ];
        if (!empty($this->config['app']['secure_cookies'])) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        foreach ($headers as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}

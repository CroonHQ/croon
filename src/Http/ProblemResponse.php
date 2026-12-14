<?php

declare(strict_types=1);

namespace Croon\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * JSON error body following RFC 9457 (Problem Details for HTTP APIs).
 */
final class ProblemResponse extends JsonResponse
{
    public const string CONTENT_TYPE = 'application/problem+json';

    /**
     * @param  array<string, mixed>  $extensions  extra members, such as `errors`
     */
    public static function create(int $status, ?string $detail = null, array $extensions = []): self
    {
        $response = new self(self::body($status, $detail, $extensions), $status);
        $response->headers->set('Content-Type', self::CONTENT_TYPE);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $extensions  extra members, such as `errors`
     * @return array<string, mixed>
     */
    public static function body(int $status, ?string $detail = null, array $extensions = []): array
    {
        $problem = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
        ];

        if ($detail !== null) {
            $problem['detail'] = $detail;
        }

        return $problem + $extensions;
    }

    /**
     * @param  array<string>  $methods
     */
    public function setAllowedMethods(array $methods): self
    {
        $this->headers->set('Allow', implode(', ', $methods));

        return $this;
    }
}

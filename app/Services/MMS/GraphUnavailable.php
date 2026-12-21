<?php

namespace App\Services\MMS;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Microsoft 365 out for now: it answered 429 (too many requests) or a server error (500, 502, 503, 504) even after
 * being asked again. It passes by itself — the next run reads what this one could not; an error to look into only
 * once it has lasted (Outage).
 */
final class GraphUnavailable extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }

    /** A status that passes by itself: asked again later, it is answered. */
    public static function isTransient(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }

    public static function from(Response $response, string $prefix = 'Microsoft Graph '): self
    {
        $said = $response->json('error.message');

        return new self($response->status(), $prefix.$response->status().': '.(is_string($said) && $said !== '' ? $said : Str::limit(trim(strip_tags($response->body())), 300)));
    }
}

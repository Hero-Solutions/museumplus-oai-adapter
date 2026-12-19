<?php

declare(strict_types=1);

namespace App\Oai;

use App\Axiell\AxiellProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class BasicAuth
{
    /** @param array<string, array{password_hash: string, sets: list<string>}> $users */
    public function __construct(private array $users)
    {
    }

    /** @return list<string>|Response Allowed sets, or an HTTP error before any record lookup. */
    public function authenticate(Request $request): array|Response
    {
        if (!$request->isSecure()) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $user = $this->users[$request->getUser() ?? ''] ?? null;
        $password = $request->getPassword() ?? '';
        if ($password === '' || strlen($password) > 72 || str_contains($password, "\0")
            || !isset($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
            // EIZ passes credentials to Catmandu/LWP without a realm.
            return new Response('', Response::HTTP_UNAUTHORIZED, [
                'WWW-Authenticate' => 'Basic realm=""',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $sets = array_values(array_intersect(array_column(AxiellProfile::cases(), 'value'), $user['sets']));

        return $sets ?: new Response('', Response::HTTP_FORBIDDEN);
    }
}

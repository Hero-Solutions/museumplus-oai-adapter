<?php

declare(strict_types=1);

namespace App\Controller;

use App\Axiell\AxiellProfile;
use App\Import\PublicationStatus;
use App\Oai\BasicAuth;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

final readonly class PublicationStatusController
{
    public function __construct(private BasicAuth $auth, private PublicationStatus $publication)
    {
    }

    #[Route('/api/v1/publication-status', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $allowed = $this->auth->authenticate($request);
        if ($allowed instanceof Response) return $allowed;

        $json = $request->getContent();
        if (strlen($json) > 262144) return new Response('', 413);
        $input = json_decode($json, true, 8);
        $set = $input['set'] ?? null;
        if (!in_array($set, $allowed, true)) return new Response('', 403);

        $rows = $input['records'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > 100) {
            return new Response('', 400);
        }

        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !preg_match('/^[1-9][0-9]{0,17}$/D', $row['id'])
                || isset($ids[$row['id']]) || !is_string($row['museum'] ?? null)
                || !is_string($row['objectNumber'] ?? null) || trim($row['objectNumber']) === ''
                || !is_string($row['dataPid'] ?? null) || trim($row['dataPid']) === '') {
                return new Response('', 400);
            }
            $museum = AxiellProfile::tryFrom($row['museum']);
            if (!$museum || $museum === AxiellProfile::Vkc || ($set !== 'vkc' && $set !== $museum->value)) {
                return new Response('', 403);
            }
            $ids[$row['id']] = true;
        }

        try {
            $statuses = $this->publication->check($set, $rows);
        } catch (Throwable) {
            // Do not forward upstream errors, credentials or object metadata.
            return new JsonResponse(['error' => 'Publication check failed.'], 502);
        }

        return new JsonResponse(['set' => $set, 'records' => $statuses], 200, ['Cache-Control' => 'private, no-store']);
    }
}

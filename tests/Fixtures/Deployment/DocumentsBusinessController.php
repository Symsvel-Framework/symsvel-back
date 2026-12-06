<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\Http\DocumentErrorTranslator;
use SymSvel\Module\Documents\Http\DocumentResponseFactory;
use SymSvel\Module\Documents\UploadPolicy;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Test-only consuming module. Installed solely into a disposable CI backend.
 * Authorization is native BO ACL plus a business-owned object relationship.
 * No document identifier supplied by a caller can select the physical file.
 */
#[AsController]
final readonly class DocumentsBusinessController
{
    public function __construct(
        private BoAccessGate $access,
        private Connection $db,
        private DocumentService $documents,
        private DocumentResponseFactory $responses,
        private DocumentErrorTranslator $errors,
    ) {
    }

    #[Route('/apibo/fixture-records/{record<\d+>}/attachment', name: 'fixture_documents_upload', methods: ['POST'])]
    public function upload(Request $request, int $record): Response
    {
        $row = $this->authorize($request, $record, 'upload');
        if ($row instanceof Response) {
            return $row;
        }
        if ($row['document_id'] !== null) {
            return $this->failure(409);
        }
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->failure(400);
        }
        try {
            $document = $this->documents->upload($file, DocumentVisibility::PRIVATE,
                new UploadPolicy(4096, ['text/plain' => 'txt', 'image/png' => 'png']),
                'fixture-records/{record}', ['record' => $record]);
        } catch (\InvalidArgumentException $error) {
            return $this->documentFailure($request, $error, 400);
        }
        // Fixture has a single writer. Production consumers own relation
        // concurrency, compensation and business-specific retention.
        $this->db->update('fixture_document_records', ['document_id' => $document->id], ['id' => $record]);
        return new JsonResponse(['data' => ['id' => $document->id, 'mime' => $document->mimeType,
            'size' => $document->size, 'sha256' => $document->sha256]], 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('/apibo/fixture-records/{record<\d+>}/attachment/{mode<download|preview>}', name: 'fixture_documents_read', methods: ['GET'])]
    public function read(Request $request, int $record, string $mode): Response
    {
        $row = $this->authorize($request, $record, 'read');
        if ($row instanceof Response) {
            return $row;
        }
        if (!is_string($row['document_id'])) {
            return $this->failure(404);
        }
        try {
            return $mode === 'preview' ? $this->responses->privatePreview($row['document_id'])
                : $this->responses->privateDownload($row['document_id']);
        } catch (\InvalidArgumentException $error) {
            return $this->documentFailure($request, $error, 415);
        } catch (\RuntimeException $error) {
            // Do not leak physical paths or distinguish inaccessible bytes
            // from missing documents to clients.
            return $this->failure(404);
        }
    }

    private function authorize(Request $request, int $record, string $action): array|Response
    {
        $decision = $this->access->check($request, 'fixture_documents', $action);
        if (!$decision->allowed()) {
            return $this->failure($decision->status);
        }
        $row = $this->db->fetchAssociative(
            'SELECT document_id FROM fixture_document_records WHERE id = ? AND owner_id = ?',
            [$record, $decision->actorId],
        );
        return $row === false ? $this->failure(404) : $row;
    }

    private function failure(int $status): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => match ($status) {
            401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found',
            409 => 'conflict', default => 'invalid_request',
        }]], $status, ['Cache-Control' => 'no-store']);
    }

    private function documentFailure(Request $request, \Throwable $error, int $status): JsonResponse
    {
        $locale = $request->getPreferredLanguage(['en', 'fr']) ?? 'en';
        return new JsonResponse(['error' => ['code' => 'invalid_document',
            'message' => $this->errors->translate($error, $locale)]], $status, ['Cache-Control' => 'no-store']);
    }
}

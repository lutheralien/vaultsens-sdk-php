<?php

namespace VaultSens;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;

class VaultSensError extends \Exception
{
    public mixed $data;
    public string $errorCode;

    /** Error codes returned by the VaultSens API */
    public const FILE_TOO_LARGE          = 'FILE_TOO_LARGE';
    public const STORAGE_LIMIT           = 'STORAGE_LIMIT';
    public const FILE_COUNT_LIMIT        = 'FILE_COUNT_LIMIT';
    public const MIME_TYPE_NOT_ALLOWED   = 'MIME_TYPE_NOT_ALLOWED';
    public const COMPRESSION_NOT_ALLOWED = 'COMPRESSION_NOT_ALLOWED';
    public const SUBSCRIPTION_INACTIVE   = 'SUBSCRIPTION_INACTIVE';
    public const FOLDER_COUNT_LIMIT      = 'FOLDER_COUNT_LIMIT';
    public const EMAIL_ALREADY_REGISTERED = 'EMAIL_ALREADY_REGISTERED';
    public const EMAIL_NOT_VERIFIED      = 'EMAIL_NOT_VERIFIED';
    public const INVALID_CREDENTIALS     = 'INVALID_CREDENTIALS';
    public const INVALID_OTP             = 'INVALID_OTP';
    public const UNAUTHORIZED            = 'UNAUTHORIZED';
    public const NOT_FOUND               = 'NOT_FOUND';
    public const CONFLICT                = 'CONFLICT';
    public const UNKNOWN                 = 'UNKNOWN';

    public function __construct(string $message, int $code, mixed $data = null)
    {
        parent::__construct($message, $code);
        $this->data = $data;
        $this->errorCode = self::resolveCode($code, $message);
    }

    private static function resolveCode(int $status, string $message): string
    {
        $m = strtolower($message);
        if ($status === 413 && str_contains($m, 'storage limit')) return self::STORAGE_LIMIT;
        if ($status === 413) return self::FILE_TOO_LARGE;
        if ($status === 415) return self::MIME_TYPE_NOT_ALLOWED;
        if ($status === 402) return self::SUBSCRIPTION_INACTIVE;
        if ($status === 403 && str_contains($m, 'compression')) return self::COMPRESSION_NOT_ALLOWED;
        if ($status === 403 && str_contains($m, 'folder')) return self::FOLDER_COUNT_LIMIT;
        if ($status === 403 && (str_contains($m, 'file') || str_contains($m, 'maximum'))) return self::FILE_COUNT_LIMIT;
        if ($status === 403 && str_contains($m, 'email')) return self::EMAIL_NOT_VERIFIED;
        if ($status === 400 && str_contains($m, 'already registered')) return self::EMAIL_ALREADY_REGISTERED;
        if ($status === 400 && (str_contains($m, 'invalid email or password') || str_contains($m, 'invalid credentials'))) return self::INVALID_CREDENTIALS;
        if ($status === 400 && str_contains($m, 'otp')) return self::INVALID_OTP;
        if ($status === 401) return self::UNAUTHORIZED;
        if ($status === 404) return self::NOT_FOUND;
        if ($status === 409) return self::CONFLICT;
        return self::UNKNOWN;
    }
}

class VaultSensClient
{
    private const EXTENSION_MIME_TYPES = [
        'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'json' => 'application/json',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt' => 'text/plain',
        'webp' => 'image/webp',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xml' => 'application/xml',
        'zip' => 'application/zip',
    ];

    private string $baseUrl;
    private ?string $apiKey;
    private ?string $apiSecret;
    private Client $client;

    public function __construct(string $baseUrl, ?string $apiKey = null, ?string $apiSecret = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
        $this->client = new Client();
    }

    public function setAuth(string $apiKey, string $apiSecret): void
    {
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
    }

    private function headers(): array
    {
        if (!$this->apiKey || !$this->apiSecret) {
            throw new VaultSensError('API key and secret are required', 401);
        }

        return [
            'x-api-key' => $this->apiKey,
            'x-api-secret' => $this->apiSecret,
        ];
    }

    private function request(string $method, string $path, array $options = []): array
    {
        $options['headers'] = array_merge($this->headers(), $options['headers'] ?? []);
        try {
            $response = $this->client->request($method, $this->baseUrl . $path, $options);
            $body = (string) $response->getBody();
            $data = json_decode($body, true);
            return $data ?? ['status' => $response->getStatusCode(), 'message' => $body];
        } catch (BadResponseException $e) {
            $body = (string) $e->getResponse()->getBody();
            $payload = json_decode($body, true);
            $message = is_array($payload) ? ($payload['message'] ?? $e->getMessage()) : $e->getMessage();
            $code = $e->getResponse()->getStatusCode();
            throw new VaultSensError($message, $code, $payload);
        } catch (GuzzleException $e) {
            throw new VaultSensError($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /** Like request(), but returns the raw response body (used for CSV downloads). */
    private function requestText(string $method, string $path, array $options = []): string
    {
        $options['headers'] = array_merge($this->headers(), $options['headers'] ?? []);
        try {
            return (string) $this->client->request($method, $this->baseUrl . $path, $options)->getBody();
        } catch (BadResponseException $e) {
            $body = (string) $e->getResponse()->getBody();
            $payload = json_decode($body, true);
            $message = is_array($payload) ? ($payload['message'] ?? $e->getMessage()) : $e->getMessage();
            throw new VaultSensError($message, $e->getResponse()->getStatusCode(), $payload);
        } catch (GuzzleException $e) {
            throw new VaultSensError($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    private function resolveUploadFilename(string $filePath, ?string $filename = null): string
    {
        return $filename ?: basename($filePath);
    }

    private function resolveUploadMimeType(string $filePath, ?string $filename = null, ?string $mimeType = null): string
    {
        if ($mimeType) {
            return $mimeType;
        }

        if (function_exists('mime_content_type')) {
            $detected = @mime_content_type($filePath);
            if (is_string($detected) && $detected !== '') {
                return $detected;
            }
        }

        $extension = strtolower(pathinfo($filename ?: $filePath, PATHINFO_EXTENSION));
        return self::EXTENSION_MIME_TYPES[$extension] ?? 'application/octet-stream';
    }

    public function uploadFile(
        string $filePath,
        ?string $name = null,
        ?string $compression = null,
        ?string $folderId = null,
        ?string $filename = null,
        ?string $mimeType = null
    ): array
    {
        $resolvedFilename = $this->resolveUploadFilename($filePath, $filename);
        $resolvedMimeType = $this->resolveUploadMimeType($filePath, $resolvedFilename, $mimeType);
        $multipart = [
            [
                'name' => 'file',
                'contents' => fopen($filePath, 'r'),
                'filename' => $resolvedFilename,
                'headers' => ['Content-Type' => $resolvedMimeType],
            ],
        ];

        if ($name) {
            $multipart[] = ['name' => 'name', 'contents' => $name];
        }
        if ($compression !== null) {
            $multipart[] = ['name' => 'compression', 'contents' => $compression];
        }
        if ($folderId !== null) {
            $multipart[] = ['name' => 'folderId', 'contents' => $folderId];
        }

        return $this->request('POST', '/api/v1/files/upload', ['multipart' => $multipart]);
    }

    public function uploadFiles(
        array $filePaths,
        ?string $name = null,
        ?string $compression = null,
        ?string $folderId = null,
        ?array $filenames = null,
        ?array $mimeTypes = null
    ): array
    {
        $multipart = [];
        foreach ($filePaths as $index => $path) {
            $resolvedFilename = $this->resolveUploadFilename($path, $filenames[$index] ?? null);
            $resolvedMimeType = $this->resolveUploadMimeType($path, $resolvedFilename, $mimeTypes[$index] ?? null);
            $multipart[] = [
                'name' => 'files',
                'contents' => fopen($path, 'r'),
                'filename' => $resolvedFilename,
                'headers' => ['Content-Type' => $resolvedMimeType],
            ];
        }

        if ($name) {
            $multipart[] = ['name' => 'name', 'contents' => $name];
        }
        if ($compression !== null) {
            $multipart[] = ['name' => 'compression', 'contents' => $compression];
        }
        if ($folderId !== null) {
            $multipart[] = ['name' => 'folderId', 'contents' => $folderId];
        }

        return $this->request('POST', '/api/v1/files/upload', ['multipart' => $multipart]);
    }

    public function listFiles(?string $folderId = null): array
    {
        $path = $folderId !== null ? '/api/v1/files?folderId=' . urlencode($folderId) : '/api/v1/files';
        return $this->request('GET', $path);
    }

    public function listFolders(): array
    {
        return $this->request('GET', '/api/v1/folders');
    }

    public function createFolder(string $name, ?string $parentId = null): array
    {
        $body = ['name' => $name];
        if ($parentId !== null) {
            $body['parentId'] = $parentId;
        }
        return $this->request('POST', '/api/v1/folders', ['json' => $body]);
    }

    public function renameFolder(string $folderId, string $name): array
    {
        return $this->request('PATCH', "/api/v1/folders/{$folderId}", ['json' => ['name' => $name]]);
    }

    public function deleteFolder(string $folderId): array
    {
        return $this->request('DELETE', "/api/v1/folders/{$folderId}");
    }

    public function getFileMetadata(string $fileId): array
    {
        return $this->request('GET', "/api/v1/files/metadata/{$fileId}");
    }

    public function updateFile(
        string $fileId,
        string $filePath,
        ?string $name = null,
        ?string $compression = null,
        ?string $filename = null,
        ?string $mimeType = null
    ): array
    {
        $resolvedFilename = $this->resolveUploadFilename($filePath, $filename);
        $resolvedMimeType = $this->resolveUploadMimeType($filePath, $resolvedFilename, $mimeType);
        $multipart = [
            [
                'name' => 'file',
                'contents' => fopen($filePath, 'r'),
                'filename' => $resolvedFilename,
                'headers' => ['Content-Type' => $resolvedMimeType],
            ],
        ];

        if ($name) {
            $multipart[] = ['name' => 'name', 'contents' => $name];
        }
        if ($compression !== null) {
            $multipart[] = ['name' => 'compression', 'contents' => $compression];
        }

        return $this->request('PUT', "/api/v1/files/{$fileId}", ['multipart' => $multipart]);
    }

    public function deleteFile(string $fileId): array
    {
        return $this->request('DELETE', "/api/v1/files/{$fileId}");
    }

    public function getMetrics(): array
    {
        return $this->request('GET', '/api/v1/metrics');
    }

    // ---- Imports (migrate from S3-compatible storage or Cloudinary) ----

    /**
     * Start importing files into VaultSens. The API tests the credentials first.
     *
     * S3-compatible: $source = ['type' => 's3', 'bucket' => '...', 'region' => '...', 'endpoint' => '...', 'prefix' => '...'],
     *                $credentials = ['accessKeyId' => '...', 'secretAccessKey' => '...'].
     * Cloudinary:    $source = ['type' => 'cloudinary', 'cloudName' => '...'],
     *                $credentials = ['apiKey' => '...', 'apiSecret' => '...'].
     * $options: compression (default 'none'), preserveFolders (default true), targetFolderId.
     * Only one import per workspace can be active; otherwise a CONFLICT error is thrown.
     */
    public function createImport(array $source, array $credentials, ?array $options = null): array
    {
        $body = ['source' => $source, 'credentials' => $credentials];
        if ($options !== null) {
            $body['options'] = $options;
        }
        return $this->request('POST', '/api/v1/imports', ['json' => $body]);
    }

    public function listImports(): array
    {
        return $this->request('GET', '/api/v1/imports');
    }

    public function getImport(string $importId): array
    {
        return $this->request('GET', '/api/v1/imports/' . rawurlencode($importId));
    }

    /** Cancel a queued, running or paused import. Its stored source credentials are deleted. */
    public function cancelImport(string $importId): array
    {
        return $this->request('POST', '/api/v1/imports/' . rawurlencode($importId) . '/cancel');
    }

    /** Resume a paused import, e.g. after upgrading the plan whose limit paused it. */
    public function resumeImport(string $importId): array
    {
        return $this->request('POST', '/api/v1/imports/' . rawurlencode($importId) . '/resume');
    }

    /** Per-file results. $status is 'pending', 'imported' or 'failed'. */
    public function listImportItems(string $importId, ?string $status = null, ?int $page = null, ?int $limit = null): array
    {
        $query = array_filter(['status' => $status, 'page' => $page, 'limit' => $limit], fn ($v) => $v !== null);
        return $this->request('GET', '/api/v1/imports/' . rawurlencode($importId) . '/items', ['query' => $query]);
    }

    /** Old URL -> new URL for every imported file: [['sourceId', 'oldUrls', 'newUrl', 'fileId'], ...] under 'data'. */
    public function getImportMapping(string $importId): array
    {
        return $this->request('GET', '/api/v1/imports/' . rawurlencode($importId) . '/mapping', ['query' => ['format' => 'json']]);
    }

    /** The same mapping as CSV text (source_id,old_url,new_url,file_id), one row per old URL. */
    public function getImportMappingCsv(string $importId): string
    {
        return $this->requestText('GET', '/api/v1/imports/' . rawurlencode($importId) . '/mapping');
    }

    /**
     * Poll until the import stops running (completed, failed, cancelled or paused) and return the job.
     * $onProgress receives the job array after every poll.
     */
    public function waitForImport(string $importId, float $intervalSeconds = 2.0, ?float $timeoutSeconds = null, ?callable $onProgress = null): array
    {
        $started = microtime(true);
        while (true) {
            $job = $this->getImport($importId)['data'];
            if ($onProgress !== null) {
                $onProgress($job);
            }
            if (!in_array($job['status'], ['queued', 'running'], true)) {
                return $job;
            }
            if ($timeoutSeconds !== null && microtime(true) - $started > $timeoutSeconds) {
                throw new VaultSensError("Import {$importId} is still {$job['status']} after {$timeoutSeconds}s", 408);
            }
            usleep((int) ($intervalSeconds * 1_000_000));
        }
    }

    public function buildFileUrl(string $fileId, array $options = []): string
    {
        if (!$options) {
            return $this->baseUrl . "/api/v1/files/{$fileId}";
        }
        $query = http_build_query($options);
        return $this->baseUrl . "/api/v1/files/{$fileId}?{$query}";
    }
}

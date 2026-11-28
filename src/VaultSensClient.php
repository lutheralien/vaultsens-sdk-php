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
        return self::UNKNOWN;
    }
}

class VaultSensClient
{
    /** Files larger than this are uploaded in parts automatically (the single-request limit is 50 MB). */
    public const CHUNKED_UPLOAD_THRESHOLD = 45 * 1024 * 1024;
    /** Seconds allowed for one part (16 MB) or for joining the parts. */
    private const PART_TIMEOUT = 120;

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

    /**
     * Upload one file. Files over 45 MB are sent in parts automatically, so files up to your plan's limit work.
     * $onProgress(int $uploadedBytes, int $totalBytes) is called as large files upload.
     */
    public function uploadFile(
        string $filePath,
        ?string $name = null,
        ?string $compression = null,
        ?string $folderId = null,
        ?string $filename = null,
        ?string $mimeType = null,
        ?callable $onProgress = null
    ): array
    {
        if (filesize($filePath) > self::CHUNKED_UPLOAD_THRESHOLD) {
            return $this->uploadLargeFile($filePath, $name, $compression, $folderId, $filename, $mimeType, $onProgress);
        }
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

    /**
     * Upload a file in parts (any size up to your plan's limit). Each part is retried up to 3 times on
     * network or server errors. If the upload fails, its parts are deleted on the server.
     */
    public function uploadLargeFile(
        string $filePath,
        ?string $name = null,
        ?string $compression = null,
        ?string $folderId = null,
        ?string $filename = null,
        ?string $mimeType = null,
        ?callable $onProgress = null
    ): array
    {
        $size = filesize($filePath);
        $resolvedFilename = $this->resolveUploadFilename($filePath, $filename);
        $ext = pathinfo($resolvedFilename, PATHINFO_EXTENSION);
        // Same rule as single uploads: a custom name without an extension keeps the original one.
        $finalName = $name
            ? (pathinfo($name, PATHINFO_EXTENSION) !== '' || $ext === '' ? $name : $name . '.' . $ext)
            : $resolvedFilename;
        $session = $this->startUpload(
            $finalName,
            $size,
            $this->resolveUploadMimeType($filePath, $resolvedFilename, $mimeType),
            $folderId,
            $compression
        )['data'];

        $handle = fopen($filePath, 'rb');
        try {
            $uploaded = 0;
            for ($n = 1; $n <= $session['totalParts']; $n++) {
                $data = fread($handle, $session['partSize']);
                for ($attempt = 1; ; $attempt++) {
                    try {
                        $this->uploadPart($session['id'], $n, $data);
                        break;
                    } catch (VaultSensError $e) {
                        $retryable = $e->getCode() >= 500 || $e->getCode() === 429;
                        if ($attempt >= 3 || !$retryable) {
                            throw $e;
                        }
                        sleep($attempt);
                    }
                }
                $uploaded += strlen($data);
                if ($onProgress) {
                    $onProgress($uploaded, $size);
                }
            }
            return $this->completeUpload($session['id']);
        } catch (\Throwable $e) {
            try {
                $this->abortUpload($session['id']);
            } catch (\Throwable) {
            }
            throw $e;
        } finally {
            fclose($handle);
        }
    }

    /** Low-level chunked upload: start a session. Most apps should use uploadFile. */
    public function startUpload(
        string $filename,
        int $size,
        ?string $mimeType = null,
        ?string $folderId = null,
        ?string $compression = null
    ): array
    {
        $body = ['filename' => $filename, 'size' => $size];
        if ($mimeType) {
            $body['mimeType'] = $mimeType;
        }
        if ($folderId !== null) {
            $body['folderId'] = $folderId;
        }
        if ($compression !== null) {
            $body['compression'] = $compression;
        }
        return $this->request('POST', '/api/v1/uploads', ['json' => $body]);
    }

    /** Send part $partNumber (1-based). Every part is `partSize` bytes except the last. Re-sending replaces it. */
    public function uploadPart(string $uploadId, int $partNumber, string $data): array
    {
        return $this->request('PUT', '/api/v1/uploads/' . rawurlencode($uploadId) . '/parts/' . $partNumber, [
            'body' => $data,
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'timeout' => self::PART_TIMEOUT,
        ]);
    }

    /** Status of a chunked upload, including `receivedParts` (to resume after an interruption). */
    public function getUpload(string $uploadId): array
    {
        return $this->request('GET', '/api/v1/uploads/' . rawurlencode($uploadId));
    }

    /** Join the parts and store the file. Safe to retry; returns the same file record as uploadFile. */
    public function completeUpload(string $uploadId): array
    {
        return $this->request('POST', '/api/v1/uploads/' . rawurlencode($uploadId) . '/complete', ['timeout' => self::PART_TIMEOUT]);
    }

    /** Cancel a chunked upload and delete its parts. */
    public function abortUpload(string $uploadId): array
    {
        return $this->request('DELETE', '/api/v1/uploads/' . rawurlencode($uploadId));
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

    public function buildFileUrl(string $fileId, array $options = []): string
    {
        if (!$options) {
            return $this->baseUrl . "/api/v1/files/{$fileId}";
        }
        $query = http_build_query($options);
        return $this->baseUrl . "/api/v1/files/{$fileId}?{$query}";
    }
}

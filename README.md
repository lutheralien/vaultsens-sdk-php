# vaultsens/sdk

PHP SDK for VaultSens. API key + secret authentication with file upload, folder management, and image transform helpers.

## Install

```bash
composer require vaultsens/sdk
```

## Quick start

```php
use VaultSens\VaultSensClient;

$client = new VaultSensClient(
    'https://api.vaultsens.com',
    'your-api-key',
    'your-api-secret'
);

$result = $client->uploadFile('./photo.png', 'hero', 'low', null, 'photo.png', 'image/png');
echo $result['data']['_id'];  // file ID
echo $result['data']['url'];  // public URL
```

---

## API reference

### `new VaultSensClient(baseUrl, apiKey, apiSecret)`

| Parameter | Type | Description |
|---|---|---|
| `$baseUrl` | `string` | Your VaultSens API base URL |
| `$apiKey` | `string\|null` | API key |
| `$apiSecret` | `string\|null` | API secret |

Use `setAuth($apiKey, $apiSecret)` to set credentials after construction.

---

### Files

#### `uploadFile($filePath, $name = null, $compression = null, $folderId = null, $filename = null, $mimeType = null)`

Upload a single file.

```php
$result = $client->uploadFile(
    './photo.png',
    'my-image',   // optional display name stored with the file
    'medium',     // optional compression level applied server-side
    'folder-id',  // optional folder to place the file in
    'photo.png',  // optional multipart filename sent to VaultSens
    'image/png'   // optional explicit MIME type
);
```

**Parameters**

| Parameter | Type | Description |
|---|---|---|
| `$filePath` | `string` | Path to the file on disk |
| `$name` | `string\|null` | Display name stored with the file |
| `$compression` | `string\|null` | Server-side compression: `'none'` \| `'low'` \| `'medium'` \| `'high'`. Must be allowed by your plan |
| `$folderId` | `string\|null` | ID of the folder to place the file in. Omit for root |
| `$filename` | `string\|null` | Multipart filename to send. Defaults to `basename($filePath)` |
| `$mimeType` | `string\|null` | Explicit MIME type. If omitted, the SDK detects from the file or falls back to the filename extension |

#### `uploadFiles(array $filePaths, $name = null, $compression = null, $folderId = null, $filenames = null, $mimeTypes = null)`

Upload multiple files in one request. Accepts the same parameters as `uploadFile`.

```php
$result = $client->uploadFiles(
    ['./a.png', './b.jpg'],
    null,
    'low',
    'folder-id',
    ['a.png', 'b.jpg'],
    ['image/png', 'image/jpeg']
);
```

#### `listFiles($folderId = null)`

List all files. Pass `$folderId` to filter by folder, or `"root"` for files not in any folder.

```php
$all     = $client->listFiles();
$inDir   = $client->listFiles('folder-id');
$atRoot  = $client->listFiles('root');
```

#### `getFileMetadata($fileId)`

```php
$meta = $client->getFileMetadata('file-id');
```

#### `updateFile($fileId, $filePath, $name = null, $compression = null, $filename = null, $mimeType = null)`

Replace a file's content. Accepts `$name` and `$compression` — `$folderId` is not supported (file stays in its current folder).

```php
$client->updateFile('file-id', './new-photo.png', null, 'high', 'new-photo.png', 'image/png');
```

#### `deleteFile($fileId)`

```php
$client->deleteFile('file-id');
```

#### `buildFileUrl($fileId, array $options = [])`

Build a URL for dynamic image transforms. No network request is made.

```php
$url = $client->buildFileUrl('file-id', [
    'width'   => 800,
    'height'  => 600,
    'format'  => 'webp',
    'quality' => 80,
]);
```

**Transform options**

| Key | Type | Description |
|---|---|---|
| `width` | `int?` | Output width in pixels |
| `height` | `int?` | Output height in pixels (fit: inside, aspect ratio preserved) |
| `format` | `string?` | Output format e.g. `'webp'`, `'jpeg'`, `'png'` |
| `quality` | `int?` | Compression quality `1–100` |

---

### Folders

#### `listFolders()`

```php
$result  = $client->listFolders();
$folders = $result['data'];
```

#### `createFolder($name, $parentId = null)`

```php
$result   = $client->createFolder('Marketing');
$folderId = $result['data']['_id'];

// nested folder
$client->createFolder('2024', $folderId);
```

#### `renameFolder($folderId, $name)`

```php
$client->renameFolder('folder-id', 'New Name');
```

#### `deleteFolder($folderId)`

Deletes the folder and moves all its files back to root.

```php
$client->deleteFolder('folder-id');
```

---

### Metrics

```php
$result = $client->getMetrics();
$data   = $result['data'];
// $data['totalFiles'], $data['totalStorageBytes'], $data['storageUsedPercent'], ...
```

---

### Imports (migrate from S3 or Cloudinary)

Copy existing files into VaultSens from any S3-compatible bucket (AWS S3, Cloudflare R2, Backblaze B2,
Supabase Storage, MinIO) or from Cloudinary. VaultSens copies the files in the background.

- The source credentials are tested before the import starts, so a wrong key or bucket fails immediately.
- Files go through the same type checks and plan limits as uploads. Originals are kept (`compression: none`).
- The folder structure is recreated. Re-running an import skips files that were already imported and are unchanged.
- Credentials are encrypted at rest and deleted when the import finishes, fails or is cancelled.
- If a plan limit is reached the import is `paused` (see `reason`); resume it after upgrading.
- Use a read-only key for the source. Only one import per workspace can be active (`CONFLICT` otherwise).
- Requires the `imports.manage` workspace permission (API keys have it).

```php
$job = $client->createImport(
    ['type' => 's3', 'bucket' => 'my-uploads', 'region' => 'eu-west-1', 'prefix' => 'images/'],
    ['accessKeyId' => getenv('AWS_ACCESS_KEY_ID'), 'secretAccessKey' => getenv('AWS_SECRET_ACCESS_KEY')]
)['data'];

$done = $client->waitForImport($job['id'], 2.0, null, function (array $j) {
    echo "{$j['counters']['imported']}/{$j['counters']['discovered']} imported\n";
});
if ($done['status'] === 'paused') {
    // e.g. $done['reason']['code'] === 'STORAGE_LIMIT'; upgrade, then $client->resumeImport($job['id']);
}

$failed = $client->listImportItems($job['id'], 'failed')['data']['items'];

// Old URL -> new URL, to update the URLs stored in your database
foreach ($client->getImportMapping($job['id'])['data'] as $row) {
    foreach ($row['oldUrls'] as $oldUrl) {
        $pdo->prepare('UPDATE products SET image_url = ? WHERE image_url = ?')->execute([$row['newUrl'], $oldUrl]);
    }
}

// Cloudinary
$client->createImport(['type' => 'cloudinary', 'cloudName' => 'my-cloud'], ['apiKey' => '...', 'apiSecret' => '...']);
```

Other sources use `endpoint`:
Cloudflare R2 `https://<account-id>.r2.cloudflarestorage.com` (region `auto`),
Backblaze B2 `https://s3.<region>.backblazeb2.com`,
Supabase Storage `https://<project-ref>.supabase.co/storage/v1/s3`.
If your app served the files from a CDN or custom domain, add `publicBaseUrl` so those URLs are in the mapping too.

Methods: `createImport`, `getImport`, `listImports`, `waitForImport($id, $intervalSeconds = 2.0, $timeoutSeconds = null, $onProgress = null)`,
`cancelImport`, `resumeImport`, `listImportItems($id, $status = null, $page = null, $limit = null)`,
`getImportMapping`, `getImportMappingCsv`.

---

## Error handling

All API errors throw a `VaultSensError` with an `$errorCode`, HTTP status code, and message.

```php
use VaultSens\VaultSensError;

try {
    $client->uploadFile('./photo.png');
} catch (VaultSensError $e) {
    echo $e->getMessage();   // human-readable message
    echo $e->getCode();      // HTTP status code
    echo $e->errorCode;      // machine-readable error code

    switch ($e->errorCode) {
        case VaultSensError::FILE_TOO_LARGE:
            echo 'File exceeds your plan limit';
            break;
        case VaultSensError::STORAGE_LIMIT:
            echo 'Storage quota exceeded';
            break;
        case VaultSensError::MIME_TYPE_NOT_ALLOWED:
            echo 'File type not allowed on your plan';
            break;
        case VaultSensError::COMPRESSION_NOT_ALLOWED:
            echo 'Compression level not permitted on your plan';
            break;
        case VaultSensError::FILE_COUNT_LIMIT:
            echo 'File count limit reached';
            break;
        case VaultSensError::FOLDER_COUNT_LIMIT:
            echo 'Folder count limit reached';
            break;
        case VaultSensError::SUBSCRIPTION_INACTIVE:
            echo 'Subscription is not active';
            break;
    }
}
```

### Error codes

| Constant | Status | Description |
|---|---|---|
| `FILE_TOO_LARGE` | 413 | File exceeds plan's `maxFileSizeBytes` |
| `STORAGE_LIMIT` | 413 | Total storage quota exceeded |
| `FILE_COUNT_LIMIT` | 403 | Plan's `maxFilesCount` reached |
| `MIME_TYPE_NOT_ALLOWED` | 415 | File type blocked by plan |
| `COMPRESSION_NOT_ALLOWED` | 403 | Compression level not permitted by plan |
| `SUBSCRIPTION_INACTIVE` | 402 | User subscription is not active |
| `FOLDER_COUNT_LIMIT` | 403 | Plan's `maxFoldersCount` reached |
| `EMAIL_ALREADY_REGISTERED` | 400 | Duplicate email on register |
| `EMAIL_NOT_VERIFIED` | 403 | Login attempted before verifying email |
| `INVALID_CREDENTIALS` | 400 | Wrong email or password |
| `INVALID_OTP` | 400 | Bad or expired verification code |
| `UNAUTHORIZED` | 401 | Missing or invalid credentials |
| `NOT_FOUND` | 404 | Resource not found |
| `CONFLICT` | 409 | E.g. another import is already in progress |
| `UNKNOWN` | — | Any other error |

---

## License

MIT

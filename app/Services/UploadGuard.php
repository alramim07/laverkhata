<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class UploadGuard
{
    private const ALLOWED_MIMES = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/gif' => ['gif'],
        'application/pdf' => ['pdf'],
    ];

    private const MAX_SIZE_KB = 10240; // 10MB

    // Daily per-owner upload quota (count and bytes), on top of the
    // per-minute route rate limit, so one account cannot fill the disk.
    private const MAX_UPLOADS_PER_DAY = 200;
    private const MAX_BYTES_PER_DAY = 209715200; // 200MB

    // Decompression-bomb guard for GD re-encoding.
    private const MAX_IMAGE_PIXELS = 40000000; // 40 megapixels
    private const MAX_IMAGE_DIMENSION = 12000;

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function process(UploadedFile $file, string $ownerId, string $storeId): array
    {
        // Validate MIME type
        $mime = $file->getMimeType();
        if (! isset(self::ALLOWED_MIMES[$mime])) {
            $this->audit->record('upload.rejected', 'upload', '', null, [
                'reason' => 'Disallowed MIME type',
                'mime' => $mime,
                'original_name' => $file->getClientOriginalName(),
            ]);
            throw new RuntimeException('File type not allowed.');
        }

        // Validate extension matches MIME
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, self::ALLOWED_MIMES[$mime], true)) {
            $this->audit->record('upload.rejected', 'upload', '', null, [
                'reason' => 'Extension/MIME mismatch',
                'mime' => $mime,
                'extension' => $extension,
                'original_name' => $file->getClientOriginalName(),
            ]);
            throw new RuntimeException('File extension does not match content type.');
        }

        // Validate size
        if ($file->getSize() > self::MAX_SIZE_KB * 1024) {
            $this->audit->record('upload.rejected', 'upload', '', null, [
                'reason' => 'File too large',
                'size' => $file->getSize(),
                'max' => self::MAX_SIZE_KB * 1024,
                'original_name' => $file->getClientOriginalName(),
            ]);
            throw new RuntimeException('File exceeds size limit.');
        }

        // Check for double extension (e.g., .php.jpg)
        $originalName = $file->getClientOriginalName();
        if (preg_match('/\.(php|phtml|php[3-7]|exe|bat|sh|js|jar|war)\.(jpg|jpeg|png|gif|webp|pdf)$/i', $originalName)) {
            $this->audit->record('upload.rejected', 'upload', '', null, [
                'reason' => 'Double extension detected',
                'original_name' => $originalName,
            ]);
            throw new RuntimeException('Suspicious file name detected.');
        }

        // Image dimension / decompression-bomb guard.
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesize($file->getRealPath());
            if ($size === false
                || $size[0] > self::MAX_IMAGE_DIMENSION
                || $size[1] > self::MAX_IMAGE_DIMENSION
                || $size[0] * $size[1] > self::MAX_IMAGE_PIXELS) {
                $this->audit->record('upload.rejected', 'upload', '', null, [
                    'reason' => 'Image dimensions too large',
                    'original_name' => $originalName,
                ]);
                throw new RuntimeException('Image dimensions are too large.');
            }
        }

        // Daily quota per owner.
        $quotaKey = 'upload-quota:'.$ownerId.':'.now()->toDateString();
        $usedCount = (int) Cache::get($quotaKey.':count', 0);
        $usedBytes = (int) Cache::get($quotaKey.':bytes', 0);
        if ($usedCount >= self::MAX_UPLOADS_PER_DAY
            || $usedBytes + (int) $file->getSize() > self::MAX_BYTES_PER_DAY) {
            $this->audit->record('upload.rejected', 'upload', '', null, [
                'reason' => 'Daily upload quota reached',
                'owner_id' => $ownerId,
                'store_id' => $storeId,
            ]);
            throw new RuntimeException('Daily upload limit reached. Please try again tomorrow.');
        }

        // Generate safe randomized name
        $safeName = Str::random(32) . '.' . $extension;
        $quarantinePath = 'quarantine/' . $safeName;

        // Store in quarantine (outside web root)
        Storage::disk('quarantine')->put($safeName, file_get_contents($file->getRealPath()));

        // Re-encode image if it's an image (strip metadata, normalize)
        if (str_starts_with($mime, 'image/')) {
            $this->reEncodeImage($safeName, $mime);
        }

        Cache::add($quotaKey.':count', 0, now()->endOfDay());
        Cache::add($quotaKey.':bytes', 0, now()->endOfDay());
        Cache::increment($quotaKey.':count');
        Cache::increment($quotaKey.':bytes', (int) $file->getSize());

        $this->audit->record('upload.quarantined', 'upload', $safeName, null, [
            'original_name' => $originalName,
            'mime' => $mime,
            'size' => $file->getSize(),
            'owner_id' => $ownerId,
            'store_id' => $storeId,
        ]);

        return [
            'path' => 'quarantine/' . $safeName,
            'quarantine_id' => $safeName,
            'original_name' => $originalName,
            'mime' => $mime,
            'size' => $file->getSize(),
        ];
    }

    private function reEncodeImage(string $filename, string $mime): void
    {
        if (! extension_loaded('gd')) {
            return; // Skip if GD not available
        }

        $fullPath = Storage::disk('quarantine')->path($filename);
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($fullPath),
            'image/png' => @imagecreatefrompng($fullPath),
            'image/webp' => @imagecreatefromwebp($fullPath),
            'image/gif' => @imagecreatefromgif($fullPath),
            default => null,
        };

        if ($image === false) {
            return;
        }

        // Save with stripped metadata
        $quality = 85;
        switch ($mime) {
            case 'image/jpeg':
                imagejpeg($image, $fullPath, $quality);
                break;
            case 'image/png':
                imagepng($image, $fullPath, 9);
                break;
            case 'image/webp':
                imagewebp($image, $fullPath, $quality);
                break;
            case 'image/gif':
                imagegif($image, $fullPath);
                break;
        }
        imagedestroy($image);
    }
}

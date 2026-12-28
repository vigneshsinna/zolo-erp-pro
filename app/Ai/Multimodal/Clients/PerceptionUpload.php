<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Clients;

use App\Ai\Multimodal\Exceptions\MultimodalException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Intervention\Image\ImageManager;

final class PerceptionUpload
{
    /** Negotiate HTTP/2 over TLS where available, retaining HTTP/1.1 fallback. */
    public static function transportOptions(): array
    {
        if (!extension_loaded('curl')) {
            return [];
        }

        return [
            'version' => (curl_version()['features'] & CURL_VERSION_HTTP2) ? 2.0 : 1.1,
        ];
    }

    /** @return array{string, string} MIME type and bytes for transmission only. */
    public static function image(string $mime, string $bytes): array
    {
        if ($mime === 'image/jpeg' && strlen($bytes) >= 262144 && config('ai_multimodal.compact_jpeg_uploads', true)) {
            $manager = extension_loaded('gd') ? ImageManager::gd() : ImageManager::imagick();
            $jpeg = (string) $manager->read($bytes)->toJpeg(75);

            return [$mime, strlen($jpeg) < strlen($bytes) ? $jpeg : $bytes];
        }

        if ($mime !== 'image/png' || strlen($bytes) < 524288 || ! config('ai_multimodal.compact_png_uploads', true)) {
            return [$mime, $bytes];
        }

        // Keep the canonical evidence lossless. Preserve pixel dimensions and flatten transparency on white.
        $manager = extension_loaded('gd') ? ImageManager::gd() : ImageManager::imagick();
        $image = $manager->read($bytes)->blendTransparency('ffffff');
        $jpeg = (string) $image->toJpeg(85);
        return strlen($jpeg) < strlen($bytes) ? ['image/jpeg', $jpeg] : [$mime, $bytes];
    }

    public static function checkIncomplete(ConnectionException $exception, int $attempt): void
    {
        $cause = $exception->getPrevious();
        if ($attempt !== 1 || ! ($cause instanceof ConnectException)) {
            return;
        }

        // Only a provably incomplete first POST can release a hold. Missing stats remain uncertain.
        $stats = $cause->getHandlerContext();
        $sent = (int) ($stats['size_upload'] ?? -1);
        $expected = $cause->getRequest()->getBody()->getSize();
        if (($stats['errno'] ?? null) !== CURLE_OPERATION_TIMEDOUT || $sent <= 0 || $sent >= $expected
            || ($stats['http_code'] ?? null) !== 0 || ($stats['redirect_count'] ?? null) !== 0
            || (int) ($stats['upload_content_length'] ?? -1) !== $expected) {
            return;
        }

        throw MultimodalException::extractionFailed(
            'PROVIDER_UPLOAD_TIMEOUT',
            "Upload to the AI provider stopped after {$sent} of {$expected} bytes. Check the server's upload connection before retrying.",
            504,
            ['http_attempts' => 1, 'request_sent' => false],
        );
    }
}

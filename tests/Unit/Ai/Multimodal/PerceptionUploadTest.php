<?php

declare(strict_types=1);

namespace Tests\Unit\Ai\Multimodal;

use App\Ai\Multimodal\Clients\PerceptionUpload;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

final class PerceptionUploadTest extends TestCase
{
    public function test_compacts_only_large_pngs_and_preserves_dimensions(): void
    {
        config()->set('ai_multimodal.compact_png_uploads', true);
        $image = imagecreatetruecolor(600, 400);
        ob_start();
        imagepng($image, null, 0);
        $png = ob_get_clean();
        [$mime, $jpeg] = PerceptionUpload::image('image/png', $png);
        $this->assertSame('image/jpeg', $mime);
        $this->assertLessThan(strlen($png), strlen($jpeg));
        $this->assertSame([600, 400, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($jpeg), 0, 3));
        $this->assertSame([$mime, $jpeg], PerceptionUpload::image($mime, $jpeg));
        config()->set('ai_multimodal.compact_png_uploads', false);
        $this->assertSame(['image/png', $png], PerceptionUpload::image('image/png', $png));
    }

    public function test_complete_or_ambiguous_sends_keep_existing_timeout_handling(): void
    {
        $request = new Request('POST', 'https://example.test', [], '1234567890');
        foreach ([[10, 1, 0], [5, 2, 0], [5, 1, 1], [-1, 1, 0]] as [$sent, $attempt, $redirects]) {
            $cause = new ConnectException('timeout', $request, null, [
                'errno' => 28, 'size_upload' => $sent, 'upload_content_length' => 10,
                'http_code' => 0, 'redirect_count' => $redirects,
            ]);
            PerceptionUpload::checkIncomplete(new ConnectionException('timeout', 0, $cause), $attempt);
        }
        $this->addToAssertionCount(1);
    }
}

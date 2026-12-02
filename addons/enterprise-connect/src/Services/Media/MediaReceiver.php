<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Media;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Receives a media master (audio or artwork) from a child in integrity-checked
 * chunks over the authenticated, signed node channel — never via a public URL.
 *
 * init() declares the file's sha256, byte size, MIME and kind (checked against
 * the per-kind allowlist and size cap). Each chunk is base64, carries its own
 * sha256, and is verified and appended; the running size can never exceed the
 * declared size. complete() re-verifies the assembled file's sha256, exact size
 * and sniffed MIME before the file is accepted. Any mismatch aborts and discards.
 */
class MediaReceiver
{
    protected string $disk = 'local';

    public function init(string $transferId, string $sha256, int $size, string $mime, string $kind): void
    {
        $this->assertDeclared($size, $mime, $kind);
        $this->guardId($transferId);

        $path = $this->partPath($transferId);
        Storage::disk($this->disk)->put($path, ''); // truncate/create

        Cache::put($this->metaKey($transferId), [
            'sha256' => strtolower($sha256),
            'size' => $size,
            'mime' => $mime,
            'kind' => $kind,
            'received' => 0,
            'next_index' => 0,
        ], 3600);
    }

    public function chunk(string $transferId, int $index, string $dataBase64, string $chunkSha256): void
    {
        $meta = $this->meta($transferId);

        if ($index !== $meta['next_index']) {
            throw new RuntimeException('Out-of-order media chunk.');
        }

        $bytes = base64_decode($dataBase64, true);
        if ($bytes === false) {
            throw new RuntimeException('Malformed media chunk.');
        }
        if (! hash_equals(strtolower($chunkSha256), hash('sha256', $bytes))) {
            throw new RuntimeException('Media chunk integrity check failed.');
        }

        $meta['received'] += strlen($bytes);
        if ($meta['received'] > $meta['size']) {
            $this->discard($transferId);
            throw new RuntimeException('Media transfer exceeds the declared size.');
        }

        $full = Storage::disk($this->disk)->path($this->partPath($transferId));
        file_put_contents($full, $bytes, FILE_APPEND);

        $meta['next_index']++;
        Cache::put($this->metaKey($transferId), $meta, 3600);
    }

    /** @return string the verified local path of the assembled file */
    public function complete(string $transferId): string
    {
        $meta = $this->meta($transferId);
        $full = Storage::disk($this->disk)->path($this->partPath($transferId));

        if (! is_file($full) || filesize($full) !== $meta['size']) {
            $this->discard($transferId);
            throw new RuntimeException('Media transfer size mismatch.');
        }
        if (! hash_equals($meta['sha256'], (string) hash_file('sha256', $full))) {
            $this->discard($transferId);
            throw new RuntimeException('Media integrity check failed.');
        }

        $sniffed = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($full);
        if (! in_array($sniffed, $this->allowedMimes($meta['kind']), true)) {
            $this->discard($transferId);
            throw new RuntimeException('Media type not allowed: '.$sniffed);
        }

        Cache::forget($this->metaKey($transferId));

        return $full;
    }

    public function discard(string $transferId): void
    {
        Cache::forget($this->metaKey($transferId));
        Storage::disk($this->disk)->delete($this->partPath($transferId));
    }

    // ---------------------------------------------------------------- internals

    protected function assertDeclared(int $size, string $mime, string $kind): void
    {
        $max = $kind === 'artwork'
            ? (int) config('enterprise-connect.media.max_artwork_bytes')
            : (int) config('enterprise-connect.media.max_audio_bytes');

        if ($size <= 0 || $size > $max) {
            throw new RuntimeException('Declared media size is out of range.');
        }
        if (! in_array($mime, $this->allowedMimes($kind), true)) {
            throw new RuntimeException('Declared media type not allowed.');
        }
    }

    /** @return list<string> */
    protected function allowedMimes(string $kind): array
    {
        return $kind === 'artwork'
            ? (array) config('enterprise-connect.media.allowed_image_mimes')
            : (array) config('enterprise-connect.media.allowed_audio_mimes');
    }

    protected function meta(string $transferId): array
    {
        $meta = Cache::get($this->metaKey($transferId));
        if (! is_array($meta)) {
            throw new RuntimeException('Unknown or expired media transfer.');
        }

        return $meta;
    }

    protected function guardId(string $transferId): void
    {
        if (! preg_match('/^[A-Za-z0-9._-]{8,80}$/', $transferId)) {
            throw new RuntimeException('Invalid media transfer id.');
        }
    }

    protected function partPath(string $transferId): string
    {
        return 'enterprise/incoming/'.$transferId.'.part';
    }

    protected function metaKey(string $transferId): string
    {
        return 'enterprise:media:'.$transferId;
    }
}

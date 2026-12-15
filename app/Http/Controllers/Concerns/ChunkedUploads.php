<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\Storage;

/**
 * Large files (ePaper PDFs, app APKs) arrive in parts small enough for any PHP
 * upload limit, then get joined into one file on the disk.
 */
trait ChunkedUploads
{
    /**
     * Joins the uploaded parts in $dir into $path, then removes the parts.
     * $label names the file in messages ("PDF", "APK").
     * $check gets the first 1 KB and returns an error message, or null when it's fine.
     *
     * @return array{path: string, size: int, sha256: string}|string the stored file, or an error message
     */
    protected function joinChunks(string $disk, string $dir, int $totalChunks, string $path, callable $check, array $options = [], string $label = 'file'): array|string
    {
        $storage = Storage::disk($disk);

        // Spills to a temp file past 8 MB, so a large file never sits in memory.
        $joined = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
        $hash = hash_init('sha256');
        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $part = $storage->readStream("$dir/$i");
                if (!$part) {
                    return 'The upload is incomplete (part ' . ($i + 1) . " of $totalChunks is missing). Please upload the $label again.";
                }
                while (!feof($part)) {
                    $bytes = fread($part, 1024 * 1024);
                    hash_update($hash, $bytes);
                    fwrite($joined, $bytes);
                }
                fclose($part);
            }

            $size = ftell($joined);
            rewind($joined);
            if ($error = $check((string) fread($joined, 1024))) {
                $storage->deleteDirectory($dir);
                return $error;
            }
            rewind($joined);

            if (!$storage->writeStream($path, $joined, $options)) {
                return "Couldn't save the file. Please try again.";
            }
        } finally {
            fclose($joined);
        }

        $storage->deleteDirectory($dir);

        return ['path' => $path, 'size' => $size, 'sha256' => hash_final($hash)];
    }

    /** 75% of the smaller PHP upload limit, between 256 KB and 8 MB. */
    protected function chunkSize(): int
    {
        $limit = min($this->iniBytes('upload_max_filesize'), $this->iniBytes('post_max_size'));

        return (int) max(256 * 1024, min(8 * 1024 * 1024, $limit * 0.75));
    }

    private function iniBytes(string $key): int
    {
        $value = trim((string) ini_get($key));
        $bytes = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $bytes * 1024 ** 3,
            'm' => $bytes * 1024 ** 2,
            'k' => $bytes * 1024,
            default => $bytes ?: PHP_INT_MAX,
        };
    }
}

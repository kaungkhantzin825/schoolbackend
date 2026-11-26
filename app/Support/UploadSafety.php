<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Uploads land in public/, where the web server serves them as-is, so two
 * things decide whether an upload is safe there:
 *
 *  1. The extension on disk. It must come from the file's CONTENT. Using the
 *     client's filename let a real PNG named `evil.html` be stored as
 *     `stu_….html` — and served as a web page, running any <script> in it.
 *  2. The name. Certificates and payment slips are personal data in a public
 *     folder; uniqid() is the clock in hex and can be walked. 40 random
 *     characters cannot.
 */
class UploadSafety
{
    private const ALLOWED = ['jpg', 'png', 'webp', 'gif', 'pdf', 'svg'];

    /** "<prefix>_<40 random chars>.<content-derived extension>" */
    public static function storedName(UploadedFile $file, string $prefix, string $field): string
    {
        return $prefix . '_' . Str::random(40) . '.' . self::extensionFor($file, $field);
    }

    public static function extensionFor(UploadedFile $file, string $field = 'file'): string
    {
        $extension = strtolower((string) $file->guessExtension());

        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        if (!in_array($extension, self::ALLOWED, true)) {
            throw ValidationException::withMessages([
                $field => ['This file type is not supported. Please upload a JPG, PNG or PDF.'],
            ]);
        }

        if ($extension === 'svg') {
            self::assertSvgIsInert($file, $field);
        }

        return $extension;
    }

    /**
     * SVG is XML and may carry script. Opened directly from /uploads it runs on
     * the API's own domain, so refuse anything that can execute.
     */
    private static function assertSvgIsInert(UploadedFile $file, string $field): void
    {
        $svg = (string) @file_get_contents($file->getRealPath());

        $active = '/<\s*(script|foreignObject|iframe|embed|object|handler)\b'
            . '|\son[a-z]+\s*='
            . '|(java|vb)script\s*:'
            . '|data\s*:\s*text\/html/i';

        if ($svg === '' || preg_match($active, $svg)) {
            throw ValidationException::withMessages([
                $field => ['This SVG contains scripts or embedded content. Please export a plain SVG, or upload a PNG.'],
            ]);
        }
    }
}

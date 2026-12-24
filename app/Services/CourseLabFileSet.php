<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CourseLabFileSet
{
    public const MAX_FILES = 20;
    public const MAX_FILE_BYTES = 50000;
    public const MAX_TOTAL_BYTES = 200000;
    public const MAX_JSON_CHARACTERS = 1250000;

    public const ENTRYPOINTS = [
        'web' => 'index.html',
        'sql' => 'main.sql',
        'python' => 'main.py',
    ];

    public static function entrypointForRuntime(string $runtime): string
    {
        return self::ENTRYPOINTS[$runtime]
            ?? throw new InvalidArgumentException('Unsupported course lab runtime: '.$runtime);
    }

    /**
     * Decode and validate a browser-lab file map. Keys are flat filenames;
     * directory traversal and nested paths are intentionally not supported.
     *
     * @return array<string, string>
     */
    public function normalize(
        ?string $json,
        string $legacySource = '',
        string $errorField = 'starter_files_json',
        string $runtime = 'web'
    ): array {
        if (! array_key_exists($runtime, self::ENTRYPOINTS)) {
            throw ValidationException::withMessages([
                $errorField => 'نوع محیط اجرای تمرین معتبر نیست.',
            ]);
        }

        $entrypoint = self::ENTRYPOINTS[$runtime];
        if ($json !== null && strlen($json) > self::MAX_JSON_CHARACTERS) {
            throw ValidationException::withMessages([
                $errorField => 'حجم ساختار فایل‌های تمرین بیش از حد مجاز است.',
            ]);
        }

        if ($json === null || trim($json) === '') {
            if (strlen($legacySource) > self::MAX_FILE_BYTES) {
                throw ValidationException::withMessages([
                    $errorField => 'حجم فایل شروع تمرین نباید از ۵۰ کیلوبایت بیشتر باشد.',
                ]);
            }

            return [$entrypoint => $legacySource];
        }

        try {
            $files = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages([
                $errorField => 'ساختار فایل‌های تمرین معتبر نیست.',
            ]);
        }

        if (! is_array($files) || array_is_list($files) || count($files) < 1 || count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages([
                $errorField => 'تمرین باید بین ۱ تا ۲۰ فایل مستقل داشته باشد.',
            ]);
        }

        $normalized = [];
        $seen = [];
        $totalBytes = 0;

        foreach ($files as $name => $contents) {
            if (! is_string($name)
                || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(?:html|css|js|json|txt|sql|py|csv)\z/i', $name)
                || ! is_string($contents)) {
                throw ValidationException::withMessages([
                    $errorField => 'نام یا محتوای یکی از فایل‌ها معتبر نیست. فقط نام ساده با پسوند HTML، CSS، JS، JSON، TXT، SQL، PY یا CSV مجاز است.',
                ]);
            }

            $canonicalName = strtolower($name);
            $bytes = strlen($contents);
            if (isset($seen[$canonicalName]) || $bytes > self::MAX_FILE_BYTES) {
                throw ValidationException::withMessages([
                    $errorField => 'نام فایل تکراری است یا حجم یکی از فایل‌ها از ۵۰ کیلوبایت بیشتر است.',
                ]);
            }

            $seen[$canonicalName] = true;
            $totalBytes += $bytes;
            $normalized[$name] = $contents;
        }

        if ($totalBytes > self::MAX_TOTAL_BYTES || ! array_key_exists($entrypoint, $normalized)) {
            throw ValidationException::withMessages([
                $errorField => "مجموع فایل‌ها نباید از ۲۰۰ کیلوبایت بیشتر باشد و فایل شروع {$entrypoint} برای این محیط الزامی است.",
            ]);
        }

        return $normalized;
    }
}

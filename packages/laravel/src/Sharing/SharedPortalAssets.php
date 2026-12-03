<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Sharing;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class SharedPortalAssets
{
    private const DIST = __DIR__.'/../../../react/dist/';

    public function __invoke(Request $request, string $file): BinaryFileResponse
    {
        abort_unless(preg_match('~\A(?:portal-upload\.js|studio\.css|studio-locale-[a-z-]+\.js|folder\.svg|studio-mark\.svg|portal-icons\.svg|file-types/color-[a-z]+\.svg)\z~', $file), 404);
        $path = self::DIST.$file;
        abort_unless(is_file($path), 404);
        $type = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'css' => 'text/css; charset=UTF-8',
            'js' => 'text/javascript; charset=UTF-8',
            'svg' => 'image/svg+xml',
        };

        $cache = $request->query('v') === self::version($path) ? 'public, max-age=300' : 'public, no-cache';
        $response = response()->file($path, ['Content-Type' => $type, 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'"]);
        $response->isNotModified($request);

        return $response;
    }

    public static function urls(): array
    {
        $urls = [];
        foreach (['moduleUrl' => 'portal-upload.js', 'stylesheetUrl' => 'studio.css'] as $key => $file) {
            $path = self::DIST.$file;
            $urls[$key] = route('media-studio.shared.asset', ['file' => $file, 'v' => is_file($path) ? self::version($path) : null]);
        }

        return $urls;
    }

    private static function version(string $path): string
    {
        return filemtime($path).'-'.filesize($path);
    }

    public static function icon(array $item): string
    {
        if ($item['kind'] === 'folder') {
            return 'folder.svg';
        }

        $extension = strtolower(pathinfo($item['name'], PATHINFO_EXTENSION));
        $icon = match ($extension) {
            'html', 'htm' => 'html',
            'js', 'jsx', 'ts', 'tsx', 'css', 'php', 'json', 'py' => 'code',
            'csv', 'xls', 'xlsx', 'ods', 'numbers', 'tsv' => 'sheet',
            'ppt', 'pptx', 'odp', 'key' => 'presentation',
            'doc', 'docx', 'odt', 'pdf', 'txt', 'md', 'rtf' => 'document',
            default => match (explode('/', $item['mimeType'] ?? '')[0]) {
                'audio', 'image', 'video' => explode('/', $item['mimeType'])[0],
                'text' => 'document',
                default => 'attachment',
            },
        };

        return 'file-types/color-'.$icon.'.svg';
    }
}

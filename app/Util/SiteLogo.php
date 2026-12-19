<?php
declare(strict_types=1);

namespace App\Util;

final class SiteLogo
{
    public static function url(): string
    {
        $source = BASE_PATH . '/favicon.ico';
        if (!is_file($source) || !is_readable($source)) {
            return '/favicon.ico';
        }

        $hash = hash_file('sha256', $source);
        $image = @getimagesize($source);
        if ($hash === false || $image === false) {
            return '/favicon.ico';
        }

        $extension = match ($image[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_BMP => 'bmp',
            IMAGETYPE_ICO => 'ico',
            default => null,
        };
        if ($extension === null) {
            return '/favicon.ico?v=' . $hash;
        }

        $url = '/assets/cache/site-logo-' . $hash . '.' . $extension;
        $target = BASE_PATH . $url;
        if (!is_file($target)) {
            $temporary = @tempnam(dirname($target), '.site-logo-');
            if ($temporary === false) {
                return '/favicon.ico?v=' . $hash;
            }
            try {
                if (!copy($source, $temporary) || hash_file('sha256', $temporary) !== $hash
                    || !chmod($temporary, 0664) || !rename($temporary, $target)) {
                    return '/favicon.ico?v=' . $hash;
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }

        return $url;
    }

    public static function replaceReferences(string $html): string
    {
        $url = self::url();
        $html = (string)preg_replace_callback(
            '~((?:src|href)\s*=\s*["\']|url\(\s*["\']?)(?:/favicon\.ico|/assets/cache/site-logo-[a-f0-9]{64}\.(?:jpg|png|gif|webp|bmp|ico))(?:\?[^"\'\s<>)]*)?(?=["\')])~i',
            static fn(array $match): string => $match[1] . $url,
            $html
        );
        $html = (string)preg_replace_callback(
            '~(<head\b[^>]*>)(.*?)(</head\s*>)~is',
            static function (array $match) use ($url): string {
                $content = (string)preg_replace_callback(
                    '~<link\b[^>]*>~i',
                    static function (array $link): string {
                        if (preg_match('~\brel\s*=\s*(["\'])(.*?)\1~is', $link[0], $rel)
                            && in_array('icon', preg_split('~\s+~', strtolower(trim($rel[2]))), true)) {
                            return '';
                        }
                        return $link[0];
                    },
                    $match[2]
                );
                $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
                return $match[1] . $content
                    . '<link rel="icon" href="' . $safeUrl . '">'
                    . '<meta name="site-logo" content="' . $safeUrl . '">'
                    . '<script src="/assets/common/js/site-logo.js" defer></script>'
                    . $match[3];
            },
            $html,
            1
        );
        return $html;
    }
}

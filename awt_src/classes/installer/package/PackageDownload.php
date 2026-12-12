<?php

namespace installer\package;

use RuntimeException;

/** Shared HTTP(S) archive download for CLI packages and recursive dependencies. */
class PackageDownload
{
    public function download(string $url, string $destination): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)
            || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)) {
            throw new RuntimeException('Package download requires an HTTP or HTTPS URL.');
        }
        $url = self::normalizeGitHubRepoUrl($url);
        $file = fopen($destination, 'wb');
        if ($file === false) throw new RuntimeException('Failed to create temporary package archive.');
        $curl = curl_init($url);
        try {
            curl_setopt_array($curl, [
                CURLOPT_FILE => $file,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_FAILONERROR => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            if (!curl_exec($curl)) {
                throw new RuntimeException('Failed to download package: ' . curl_error($curl));
            }
        } finally {
            curl_close($curl);
            fclose($file);
        }
    }

    private static function normalizeGitHubRepoUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || isset($parts['query']) || isset($parts['fragment'])) {
            return $url;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host !== 'github.com') {
            return $url;
        }
        $segments = array_values(array_filter(explode('/', trim($parts['path'] ?? '', '/')), static fn(string $s): bool => $s !== ''));
        if (count($segments) === 2) {
            [$owner, $repo] = $segments;
            if (str_ends_with(strtolower($repo), '.git')) {
                $repo = substr($repo, 0, -4);
            }
            if ($owner === '' || $repo === '') {
                return $url;
            }
            return 'https://github.com/' . rawurlencode(rawurldecode($owner)) . '/' . rawurlencode(rawurldecode($repo)) . '/archive/HEAD.zip';
        }
        if (count($segments) >= 4 && $segments[2] === 'tree') {
            $owner = rawurlencode(rawurldecode($segments[0]));
            $repo = rawurlencode(rawurldecode($segments[1]));
            $branch = implode('/', array_map(static fn(string $s): string => rawurlencode(rawurldecode($s)), array_slice($segments, 3)));
            return "https://github.com/{$owner}/{$repo}/archive/refs/heads/{$branch}.zip";
        }
        return $url;
    }
}

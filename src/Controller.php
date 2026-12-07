<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-official
 * Project: https://nomenid.org/
 */

namespace Nomen\Plugin\Official;

use Nomen\Src\{RateLimiter, Response};

class Controller
{
    /** 把一个配置好的 JSON 文件原样作为接口返回 */
    public function serve(string $file, string $route): void
    {
        // 公开的发布信息，允许其它站点在浏览器里直接读取（后台的「用浏览器检查」）。
        // 只读 GET，不涉及任何写操作。
        header('Access-Control-Allow-Origin: *');

        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $rateCheck = RateLimiter::check('official:' . $route . ':' . $ip, 60, 60);
        if (!$rateCheck['allowed']) {
            header('Retry-After: ' . $rateCheck['retry_after']);
            Response::json(['error' => 'rate_limited'], 429);
            return;
        }

        $root = dirname(__DIR__, 3);
        $rel = trim(str_replace('\\', '/', $file), '/');
        if ($rel === '' || !str_ends_with(strtolower($rel), '.json')
            || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1
            || str_starts_with($rel, '/')) {
            Response::json([
                'error' => 'invalid_endpoint_config',
                'error_description' => 'The configured file path is not a safe JSON path.',
            ], 500);
            return;
        }

        $path = $root . '/' . $rel;
        $realRoot = (string)realpath($root);
        $realPath = (string)realpath($path);
        if ($realRoot === '' || $realPath === ''
            || !str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR)) {
            Response::json([
                'error' => 'endpoint_unavailable',
                'error_description' => 'The configured JSON file is missing.',
            ], 404);
            return;
        }

        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data)) {
            Response::json([
                'error' => 'invalid_endpoint_payload',
                'error_description' => 'The configured JSON file is malformed.',
            ], 500);
            return;
        }

        header('Cache-Control: public, max-age=60');
        Response::json($data);
    }

    /** 接收一次性安装上报，按 IP 每月限量写入 JSON Lines。 */
    public function collect(string $dir, int $maxPerIpPerMonth): void
    {
        $raw = (string)file_get_contents('php://input', false, null, 0, 4096);
        $data = json_decode($raw, true);
        $site = is_array($data) && isset($data['site']) ? self::site((string)$data['site']) : null;
        $version = is_array($data) && isset($data['version']) ? self::version((string)$data['version']) : null;
        if ($site === null || $version === null) {
            Response::json(['error' => 'invalid_report'], 422);
            return;
        }

        $path = self::reportDir(dirname(__DIR__, 3), $dir);
        if ($path === null) {
            Response::json(['error' => 'endpoint_unavailable'], 500);
            return;
        }

        $month = gmdate('Y-m');
        if (self::overLimit($path, self::clientIp(), $maxPerIpPerMonth, $month)) {
            header('Retry-After: 86400');
            Response::json(['error' => 'rate_limited'], 429);
            return;
        }

        $line = json_encode([
            'received_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'site'        => $site,
            'version'     => $version,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($line === false
            || @file_put_contents($path . '/' . $month . '.jsonl', $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            Response::json(['error' => 'store_failed'], 500);
            return;
        }

        Response::json(['ok' => true], 202);
    }

    private static function site(string $value): ?string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = rtrim(trim($value, '[]'), '.');

        if ($value === '' || mb_strlen($value, 'UTF-8') > 253) {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            $packed = @inet_pton($value);
            if ($packed === false || !self::publicIp($value)) {
                return null;
            }

            $normalized = @inet_ntop($packed);

            return is_string($normalized) ? $normalized : null;
        }

        if (!str_contains($value, '.')
            || preg_match('/^[\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?(\.[\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?)+$/u', $value) !== 1) {
            return null;
        }

        foreach (explode('.', $value) as $label) {
            if (mb_strlen($label, 'UTF-8') > 63) {
                return null;
            }
        }

        foreach (['localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'test', 'example', 'invalid'] as $suffix) {
            if ($value === $suffix || str_ends_with($value, '.' . $suffix)) {
                return null;
            }
        }

        return $value;
    }

    private static function version(string $value): ?string
    {
        $value = trim($value);

        return preg_match('/^[0-9][0-9A-Za-z.+_-]{0,47}$/', $value) === 1 ? $value : null;
    }

    private static function reportDir(string $root, string $rel): ?string
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || str_starts_with($rel, '/')
            || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1
            || preg_match('/^[a-z0-9._\/-]+$/i', $rel) !== 1) {
            return null;
        }

        $path = $root . '/' . $rel;
        if (!is_dir($path) && !@mkdir($path, 0750, true) && !is_dir($path)) {
            error_log('[official] 创建上报目录失败: ' . $rel);
            return null;
        }

        $realRoot = (string)realpath($root);
        $realPath = (string)realpath($path);
        if ($realRoot === '' || $realPath === ''
            || !str_starts_with($realPath, $realRoot . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $realPath;
    }

    private static function overLimit(string $dir, string $ip, int $max, string $month): bool
    {
        if ($max < 1) {
            return false;
        }

        $limitDir = $dir . '/.limits/' . $month;
        if (!is_dir($limitDir) && !@mkdir($limitDir, 0750, true) && !is_dir($limitDir)) {
            return false;
        }

        $file = $limitDir . '/' . hash('sha256', $ip);
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return false;
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return false;
        }

        $count = (int)trim((string)stream_get_contents($fp));
        if ($count >= $max) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return true;
        }

        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, (string)($count + 1));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return false;
    }

    private static function clientIp(): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP'] as $key) {
            $value = trim((string)($_SERVER[$key] ?? ''));
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }

        $forwarded = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }

        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    private static function publicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            if ((ord($packed[0]) === 100 && (ord($packed[1]) & 0xc0) === 64)
                || str_starts_with($packed, "\xc0\x00\x00")
                || (ord($packed[0]) === 198 && (ord($packed[1]) & 0xfe) === 18)
                || str_starts_with($packed, "\xc0\x00\x02")
                || str_starts_with($packed, "\xc6\x33\x64")
                || str_starts_with($packed, "\xcb\x00\x71")) {
                return false;
            }
        } elseif (str_starts_with($packed, "\x20\x01\x0d\xb8")) {
            return false;
        }

        return true;
    }
}

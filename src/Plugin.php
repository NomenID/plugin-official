<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-official
 * Project: https://nomenid.org/
 */

namespace Nomen\Plugin\Official;

use Nomen\Src\Plugins;

/**
 * 官方站专用的发布源插件。
 *
 * 路由和返回内容都在站点自己的 config/plugins/official.json 里手写：
 *
 * {
 *   "base_path": "/official-api",
 *   "routes": {
 *     "releases/latest": "data/releases.json",
 *     "install": {
 *       "report": "data/install-reports",
 *       "max_per_ip_per_month": 10
 *     }
 *   }
 * }
 *
 * 字符串路由原样返回站点根下的 JSON 文件；对象路由里的 report 收安装上报。
 * 发版流程只改 data/releases.json（或你配置的其它 JSON 文件），插件本身不用动。
 */
class Plugin
{
    public static function boot(): void
    {
        $config = self::config();
        if ($config === null) {
            return;
        }

        [$base, $routes] = $config;
        foreach ($routes as $route => $spec) {
            if (isset($spec['file'])) {
                Plugins::route('GET', $base . '/' . $route, static function () use ($spec, $route): void {
                    (new Controller())->serve($spec['file'], $route);
                });
                continue;
            }

            Plugins::route('POST', $base . '/' . $route, static function () use ($spec): void {
                (new Controller())->collect($spec['report'], $spec['max_per_ip_per_month']);
            });
        }
    }

    /**
     * @return array{0: string, 1: array<string, array{file?: string, report?: string, max_per_ip_per_month?: int}>}|null
     */
    private static function config(): ?array
    {
        $config = Plugins::config('official', []);
        if (!is_array($config)) {
            return null;
        }

        $base = trim((string)($config['base_path'] ?? '/official-api'));
        if ($base === '' || !preg_match('#^/[a-z0-9._/-]+$#i', $base)) {
            error_log('[official] base_path 不合法，插件不注册路由');
            return null;
        }
        $base = '/' . trim($base, '/');

        $routes = [];
        foreach ((array)($config['routes'] ?? []) as $route => $spec) {
            $route = trim(str_replace('\\', '/', (string)$route), '/');
            if ($route === '' || preg_match('#(^|/)\.\.?(/|$)#', $route) === 1
                || preg_match('/^[a-z0-9._\/-]+$/i', $route) !== 1) {
                error_log('[official] 忽略不合法的接口配置: ' . $route);
                continue;
            }

            if (is_string($spec)) {
                $file = trim($spec);
                if ($file === '') {
                    error_log('[official] 忽略不合法的接口配置: ' . $route);
                    continue;
                }
                $routes[$route] = ['file' => $file];
                continue;
            }

            if (!is_array($spec)) {
                error_log('[official] 忽略不合法的接口配置: ' . $route);
                continue;
            }

            $report = trim(str_replace('\\', '/', (string)($spec['report'] ?? '')), '/');
            if ($report === '' || str_starts_with($report, '/')
                || preg_match('#(^|/)\.\.?(/|$)#', $report) === 1
                || preg_match('/^[a-z0-9._\/-]+$/i', $report) !== 1) {
                error_log('[official] 忽略不合法的上报目录: ' . $route);
                continue;
            }

            $max = (int)($spec['max_per_ip_per_month'] ?? 10);
            $routes[$route] = [
                'report'               => $report,
                'max_per_ip_per_month' => max(1, min(1000, $max)),
            ];
        }

        return $routes === [] ? null : [$base, $routes];
    }
}

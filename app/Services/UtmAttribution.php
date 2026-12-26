<?php

namespace App\Services;

final class UtmAttribution
{
    public const FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id'];
    public const SESSION_KEY = 'analytics.utm';
    private const TIMEOUT = 1800;

    public static function value(mixed $value, int $length = 255): string
    {
        if (!is_string($value) || preg_match('/[\p{Cc}]/u', $value) !== 0) {
            return '';
        }

        return mb_substr(trim($value), 0, $length, 'UTF-8');
    }

    /** Return the next CMS session state and the fields for this single visit. */
    public static function record(array $payload, string $page, ?array $state, int $now): array
    {
        $explicit = [];
        foreach (self::FIELDS as $field) {
            $value = self::value($payload[$field] ?? null);
            if ($value !== '') {
                $explicit[$field] = $value;
            }
        }

        if ($explicit !== []) {
            $state = ['tags' => $explicit, 'landing' => $page, 'last_seen' => $now];
        } elseif ($state && $now >= $state['last_seen'] && $now - $state['last_seen'] < self::TIMEOUT) {
            $state['last_seen'] = $now;
        } else {
            $state = null;
        }

        return [
            'state' => $state,
            'visit' => ($state['tags'] ?? []) + [
                'utm_landing_page' => $state['landing'] ?? null,
                'utm_entry' => $state === null ? null : (int)($explicit !== []),
            ],
        ];
    }

    public static function eligiblePath(string $page, string $basePath = '', array $locales = []): bool
    {
        if (!str_starts_with($page, '/') || str_starts_with($page, '//') || preg_match('/[\x00-\x1f\x7f]/', $page)) {
            return false;
        }

        $path = rawurldecode((string)parse_url($page, PHP_URL_PATH));
        if (str_contains($path, '\\') || preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f\x7f]~', $path)) {
            return false;
        }
        $path = preg_replace('~/+~', '/', $path);
        $basePath = rtrim($basePath, '/');
        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath));
        }
        [$first, $rest] = array_pad(explode('/', trim($path, '/'), 2), 2, '');
        if (in_array($first, $locales, true)) {
            $path = $rest;
        }
        $path = '/' . trim($path, '/');

        return !preg_match('~^/(?:admin|api|assets|uploads|install|offline|logout|verify-email|reset-password|two-factor[^/]*|notifications/feed|search/suggest|chat/(?:messages|stream|unread-count)|add-to-cart|remove-from-cart)(?:/|$)~i', $path)
            && !preg_match('~\.(?:css|js|map|png|jpe?g|webp|gif|svg|ico|woff2?|ttf|xml|txt|json|webmanifest|m3u8|ts|zip|pdf)$~i', $path);
    }
}

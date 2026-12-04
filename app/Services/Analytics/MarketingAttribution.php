<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Http\Request;

/**
 * Server-side, session-scoped first advertising touch for CRM attribution.
 * Never accepts arbitrary user-submitted form fields or raw referrers.
 */
final class MarketingAttribution
{
    public const SESSION_KEY = 'dvashop_marketing_first_touch';

    private const KEYS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id',
        'yclid', 'ymclid', 'ysclid', 'gclid', 'yzclid',
    ];

    /** @return array<string, string> */
    public static function current(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $value = $request->session()->get(self::SESSION_KEY, []);

        return is_array($value) ? self::sanitize($value) : [];
    }

    public static function capture(Request $request): void
    {
        if (! $request->isMethod('GET') || ! $request->hasSession()
            || $request->session()->has(self::SESSION_KEY)) {
            return;
        }

        $raw = (string) $request->server('QUERY_STRING', '');
        if ($raw === '' || strlen($raw) > 4096) {
            return;
        }

        $candidate = [];
        $counts = [];
        foreach (explode('&', $raw) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = rawurldecode(str_replace('+', ' ', $name));
            if (! in_array($name, self::KEYS, true)) {
                continue;
            }

            $counts[$name] = ($counts[$name] ?? 0) + 1;
            if ($counts[$name] !== 1) {
                unset($candidate[$name]);
                continue;
            }

            $candidate[$name] = rawurldecode(str_replace('+', ' ', $value));
        }

        $safe = self::sanitize($candidate);
        if ($safe !== []) {
            $request->session()->put(self::SESSION_KEY, $safe);
        }
    }

    /** @param array<string, mixed> $candidate
     *  @return array<string, string>
     */
    public static function sanitize(array $candidate): array
    {
        $safe = [];
        foreach (self::KEYS as $key) {
            $value = $candidate[$key] ?? null;
            if (! is_string($value) || $value === ''
                || strlen($value) > (str_starts_with($key, 'utm_') ? 200 : 128)
                || preg_match('/^[a-zA-Z0-9\x{0400}-\x{04FF}_.-]+$/u', $value) !== 1
                || preg_match('/(?:^|[_.-])(?:email|phone|tel|token|name|address|fio|имя|фио|телефон|почта|адрес)(?:[_.-]|$)/iu', $value)
                // Direct substitutes {campaign_id}, {ad_id} and {phrase_id} with numeric IDs.
                // Keep those IDs while rejecting phone-like numeric values.
                || (str_starts_with($key, 'utm_') && preg_match('/\d{7,}/', $value)
                    && (! in_array($key, ['utm_campaign', 'utm_content', 'utm_term', 'utm_id'], true)
                        || preg_match('/(?:^|[_.-])[78]\d{10}(?:$|[_.-])/', $value)))
                || (preg_match('/^\d{7,15}$/', str_replace(['.', '_', '-'], '', $value))
                    && ! in_array($key, ['yclid', 'ymclid', 'ysclid', 'gclid', 'yzclid',
                        'utm_campaign', 'utm_content', 'utm_term', 'utm_id'], true))) {
                continue;
            }

            $safe[$key] = $value;
        }

        return $safe;
    }

    /** @param array<string, mixed>|null $attribution
     *  @return array<string, string>
     */
    public static function bitrixUtmFields(?array $attribution): array
    {
        $safe = self::sanitize($attribution ?? []);
        $mapping = [
            'utm_source' => 'UTM_SOURCE',
            'utm_medium' => 'UTM_MEDIUM',
            'utm_campaign' => 'UTM_CAMPAIGN',
            'utm_content' => 'UTM_CONTENT',
            'utm_term' => 'UTM_TERM',
        ];
        $result = [];
        foreach ($mapping as $source => $field) {
            if (isset($safe[$source])) {
                $result[$field] = $safe[$source];
            }
        }

        return $result;
    }

    /** @param array<string, mixed>|null $attribution
     *  @return list<string>
     */
    public static function clickIdNotes(?array $attribution): array
    {
        $safe = self::sanitize($attribution ?? []);
        $notes = [];
        foreach (['yclid', 'ymclid', 'ysclid', 'gclid', 'yzclid', 'utm_id'] as $key) {
            if (isset($safe[$key])) {
                $notes[] = $key.': '.$safe[$key];
            }
        }

        return $notes;
    }
}

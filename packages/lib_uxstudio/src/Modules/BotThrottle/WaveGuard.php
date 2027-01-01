<?php

namespace Ux1\UxStudio\Modules\BotThrottle;

\defined('_JEXEC') or die;

/**
 * Protection against a distributed scraper: thousands of addresses, one or two requests each, ordinary browser User-Agents.
 * Neither the per-IP limit nor the signatures can see it, so the signal is how many NEW visitors without a pass cookie
 * arrive per minute. While that wave lasts, such a visitor gets a tiny page whose script sets a signed cookie and reloads;
 * a scraper that only downloads HTML never reaches the expensive page.
 *
 * Pure functions only (no CMS calls), so the decisions can be tested on their own.
 */
final class WaveGuard
{
    public const COOKIE = 'uxs_pass';
    public const TTL    = 86400;

    public static function token(string $secret, string $userAgent, int $now): string
    {
        $expires = $now + self::TTL;

        return $expires . '.' . hash_hmac('sha256', $expires . '|' . $userAgent, $secret);
    }

    public static function valid(string $token, string $secret, string $userAgent, int $now): bool
    {
        $parts = explode('.', $token, 2);
        if (\count($parts) !== 2 || !ctype_digit($parts[0])) {
            return false;
        }
        $expires = (int) $parts[0];
        if ($expires < $now || $expires > $now + self::TTL) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $parts[0] . '|' . $userAgent, $secret), $parts[1]);
    }

    /** True when the request path starts with one of the configured paths (payment callbacks, monitoring URLs). */
    public static function skippedPath(string $uri, array $prefixes): bool
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        foreach ($prefixes as $prefix) {
            // A configured path with "?" is matched together with its query.
            if ($prefix !== '' && str_starts_with(str_contains($prefix, '?') ? $uri : $path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Requests read by programs, which cannot run the script: feeds, com_ajax and direct callbacks such as a payment
     * notification (index.php?option=...&task=...). Appending ?format=, ?type= or ?task= to an ordinary page must not
     * open a way around the check.
     *
     * @param string              $uri    REQUEST_URI.
     * @param array<string,mixed> $query  Query parameters as sent.
     * @param string              $format Format after routing.
     */
    public static function programRequest(string $uri, array $query, string $format): bool
    {
        $option = \is_string($query['option'] ?? null) ? $query['option'] : '';
        if ($format === 'feed' || $option === 'com_ajax') {
            return true;
        }
        $machine = !empty($query['task']) || !\in_array($query['format'] ?? '', ['', 'html'], true);

        return $machine && !isset($query['view']) && str_starts_with($option, 'com_')
            && str_ends_with((string) parse_url($uri, PHP_URL_PATH), '/index.php');
    }

    /** The interstitial. The token is written reversed so that it cannot be picked up by simply copying the source. */
    public static function page(string $token, bool $secure, string $nonce, string $lang, string $wait, string $noScript, string $noCookie): string
    {
        $e     = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $data  = json_encode(strrev($token));
        $flags = '; path=/; max-age=' . self::TTL . '; SameSite=Lax' . ($secure ? '; Secure' : '');
        $fail  = json_encode($noCookie, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        return '<!doctype html><html lang="' . $e($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>' . $e($wait) . '</title>'
            . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font:16px/1.5 system-ui,sans-serif;color:#333;background:#fff;text-align:center;padding:24px;box-sizing:border-box}</style></head>'
            . '<body><p id="m">' . $e($wait) . '</p><noscript><p>' . $e($noScript) . '</p></noscript>'
            . '<script nonce="' . $e($nonce) . '">(function(){var v=' . $data . '.split("").reverse().join("");'
            . 'document.cookie="' . self::COOKIE . '="+v+"' . $flags . '";var n=0;try{var t=Date.now(),a=(sessionStorage.getItem("uxsw")||"").split(",").filter(function(x){return t-x<60000});n=a.length;a.push(t);sessionStorage.setItem("uxsw",a.join(","))}catch(e){}'
            . 'if(document.cookie.indexOf("' . self::COOKIE . '="+v)>-1&&n<3){location.reload()}else{document.getElementById("m").textContent=' . $fail . '}})();</script></body></html>';
    }

    public static function send(string $html, string $nonce): void
    {
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, private');
            header('Retry-After: 30');
            header('X-Content-Type-Options: nosniff');
            header('X-UXS-BotThrottle: challenge');
            header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
        }
        echo $html;
    }
}

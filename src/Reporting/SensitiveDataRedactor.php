<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Reporting;

final class SensitiveDataRedactor
{
    private const BLOCKED = [
        'password', 'password_confirmation', 'passwd', 'token', 'access_token', 'refresh_token',
        'session_token', 'secret', 'api_key', 'authorization', 'proxy_authorization', 'cookie',
        'set_cookie', 'private_key', 'aws_access_key_id', 'aws_secret_access_key', 'aws_session_token',
        'webhook', 'signature', 'x_amz_signature', 'x_amz_credential', 'x_amz_security_token',
        'request_body', 'raw_body', 'body', 'headers', 'credentials',
    ];

    public function __construct(private readonly int $maxStringLength = 4096, private readonly int $maxDepth = 8) {}

    public function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth >= $this->maxDepth) {
            return '[truncated]';
        }
        if (is_string($value)) {
            return mb_substr($this->redactText($value), 0, $this->maxStringLength);
        }
        if (!is_array($value)) {
            return is_scalar($value) || $value === null ? $value : '[redacted]';
        }
        $result = [];
        foreach (array_slice($value, 0, 100, true) as $key => $item) {
            $normalized = str_replace('-', '_', strtolower((string) $key));
            $result[$key] = in_array($normalized, self::BLOCKED, true)
                || preg_match('/(?:password|secret|token|private_key|api_key|authorization|signature)$/', $normalized)
                ? '[redacted]' : $this->redact($item, $depth + 1);
        }
        return $result;
    }

    public function redactText(string $text): string
    {
        $text = preg_replace('/-----BEGIN [^-]*PRIVATE KEY-----.*?(?:-----END [^-]*PRIVATE KEY-----|$)/s', '[redacted private key]', $text) ?? '';
        $text = preg_replace('/\b(?:Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]+/i', '[redacted authorization]', $text) ?? '';
        $text = preg_replace('/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/', '[redacted access key]', $text) ?? '';
        $text = preg_replace('/\b(?:Authorization|Proxy-Authorization|Cookie|Set-Cookie)\s*:[^\r\n]*/i', '[redacted header]', $text) ?? '';
        $text = preg_replace('/([\w-]*(?:password|passwd|secret|token|api[_-]?key|signature|credential)[\w-]*["\x27]?\s*[=:]\s*)(?:"[^"\r\n]*"|\x27[^\x27\r\n]*\x27|[^\s&,;}]+)/i', '$1[redacted]', $text) ?? '';
        $text = preg_replace('~(https?://)[^\s/@]+:[^\s/@]+@~i', '$1[redacted]@', $text) ?? '';
        return $text;
    }

    public function redactUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return '[redacted URL]';
        }
        // Query values, userinfo and fragments can contain arbitrary secrets; retain only location.
        return $this->redactText($parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? ''));
    }
}

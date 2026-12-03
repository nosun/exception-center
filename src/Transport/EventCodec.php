<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Transport;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nosun\ExceptionCenter\Data\ExceptionContext;
use Nosun\ExceptionCenter\Data\ExceptionEvent;
use Nosun\ExceptionCenter\Reporting\SensitiveDataRedactor;

/** The same versioned, sanitized wire contract is used by producers and consumers. */
final class EventCodec
{
    public const MAX_BYTES = 262144;
    private const REQUIRED = [
        'project_code' => 64, 'repository_code' => 128, 'instance_code' => 64,
        'environment' => 32, 'service' => 128, 'category' => 32,
        'exception_type' => 160, 'severity' => 8, 'summary' => 1000,
    ];
    private const OPTIONAL = [
        'exception_class' => 255, 'operation' => 255, 'entity_type' => 64, 'entity_id' => 128,
        'request_id' => 128, 'trace_id' => 128, 'source_version' => 128,
        'source_host' => 255, 'source_url' => 2000, 'stack_trace' => 20000,
    ];

    public function __construct(private readonly SensitiveDataRedactor $redactor = new SensitiveDataRedactor()) {}

    public function encode(ExceptionEvent $event): string
    {
        $data = $event->toArray();
        foreach (self::REQUIRED + self::OPTIONAL as $key => $length) {
            if (isset($data[$key])) {
                $data[$key] = mb_substr($this->redactor->redactText($data[$key]), 0, $length);
            }
        }
        $data['source_url'] = $this->redactor->redactUrl($event->context->sourceUrl);
        if ($data['source_url'] !== null) {
            $data['source_url'] = mb_substr($data['source_url'], 0, 2000);
        }
        $data['context_json'] = $this->redactor->redact($data['context_json']);
        $data['occurred_at'] = $event->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $this->validate($data);
        $body = json_encode(['schema_version' => 1, 'event' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($body) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Exception event exceeds the message size limit.');
        }

        return $body;
    }

    public function decode(string $body, ?string $environment = null): ExceptionEvent
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Exception event exceeds the message size limit.');
        }
        $envelope = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($envelope) || ($envelope['schema_version'] ?? null) !== 1 || !is_array($envelope['event'] ?? null)) {
            throw new InvalidArgumentException('Unsupported exception event envelope.');
        }
        $data = $envelope['event'];
        $this->validate($data);
        if ($environment !== null && $data['environment'] !== $environment) {
            throw new InvalidArgumentException('Exception event environment does not match this consumer.');
        }
        $context = ExceptionContext::fromArray($data);
        $event = new ExceptionEvent(
            $data['event_id'], new DateTimeImmutable($data['occurred_at']), $context,
            $data['category'], $data['exception_type'], $data['severity'], $data['summary'],
            $data['exception_class'] ?? null, $data['entity_type'] ?? null, $data['entity_id'] ?? null,
            $data['context_json'] ?? [], $data['stack_trace'] ?? null,
        );

        // Apply producer-side sanitization again at the trust boundary without accepting extra fields.
        $safe = json_decode($this->encode($event), true, 16, JSON_THROW_ON_ERROR)['event'];
        return new ExceptionEvent(
            $safe['event_id'], new DateTimeImmutable($safe['occurred_at']), ExceptionContext::fromArray($safe),
            $safe['category'], $safe['exception_type'], $safe['severity'], $safe['summary'],
            $safe['exception_class'] ?? null, $safe['entity_type'] ?? null, $safe['entity_id'] ?? null,
            $safe['context_json'], $safe['stack_trace'] ?? null,
        );
    }

    private function validate(array $data): void
    {
        if (!is_string($data['event_id'] ?? null) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $data['event_id'])) {
            throw new InvalidArgumentException('Invalid exception event ID.');
        }
        foreach (self::REQUIRED as $key => $length) {
            if (!is_string($data[$key] ?? null) || trim($data[$key]) === '' || mb_strlen($data[$key]) > $length) {
                throw new InvalidArgumentException('Invalid exception field: ' . $key);
            }
        }
        foreach (self::OPTIONAL as $key => $length) {
            if (isset($data[$key]) && (!is_string($data[$key]) || mb_strlen($data[$key]) > $length)) {
                throw new InvalidArgumentException('Invalid exception field: ' . $key);
            }
        }
        if (!in_array($data['severity'], ['P1', 'P2', 'P3', 'P4'], true)
            || !in_array($data['category'], ['application', 'business', 'integration', 'data', 'infrastructure'], true)) {
            throw new InvalidArgumentException('Invalid exception category or severity.');
        }
        $time = $data['occurred_at'] ?? null;
        $date = is_string($time) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $time, new DateTimeZone('UTC')) : false;
        if ($date === false || $date->format('Y-m-d\TH:i:s.u\Z') !== $time) {
            throw new InvalidArgumentException('Exception time must be a valid UTC timestamp with microseconds.');
        }
        if (isset($data['context_json']) && !is_array($data['context_json'])) {
            throw new InvalidArgumentException('Exception context must be an object or array.');
        }
    }
}

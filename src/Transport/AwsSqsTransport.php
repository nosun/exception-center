<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Transport;

use Aws\Sqs\SqsClient;
use Nosun\ExceptionCenter\Contracts\SqsTransport;

final class AwsSqsTransport implements SqsTransport
{
    public function __construct(private readonly SqsClient $client) {}

    public function send(string $queueUrl, string $body): void
    {
        $this->client->sendMessage(['QueueUrl' => $queueUrl, 'MessageBody' => $body]);
    }

    public function receive(string $queueUrl, int $maxMessages, int $waitSeconds, int $visibilitySeconds): array
    {
        return $this->client->receiveMessage([
            'QueueUrl' => $queueUrl,
            'MaxNumberOfMessages' => $maxMessages,
            'WaitTimeSeconds' => $waitSeconds,
            'VisibilityTimeout' => $visibilitySeconds,
            'MessageSystemAttributeNames' => ['ApproximateReceiveCount'],
        ])->get('Messages') ?? [];
    }

    public function delete(string $queueUrl, string $receiptHandle): void
    {
        $this->client->deleteMessage(['QueueUrl' => $queueUrl, 'ReceiptHandle' => $receiptHandle]);
    }
}

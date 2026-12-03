<?php

declare(strict_types=1);

// Invoke with the production application's PHP binary and service user.
// The default verifies configuration and STS only; --send emits one harmless P4 event.
$base = $argv[1] ?? '';
if ($base === '' || $base[0] !== '/' || !is_file($base . '/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: php sender-canary.php /absolute/application/path [--send]\n");
    exit(2);
}

try {
    chdir($base);
    require $base . '/vendor/autoload.php';
    $app = require $base . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $config = $app['config']->get('exception-center', []);
    $queue = 'https://sqs.us-west-2.amazonaws.com/565898366199/exception-center-production';
    if (($config['enabled'] ?? false) !== true || ($config['transport'] ?? '') !== 'sqs'
        || ($config['environment'] ?? '') !== 'production'
        || ($config['sqs']['region'] ?? '') !== 'us-west-2'
        || ($config['sqs']['queue_url'] ?? '') !== $queue
        || empty($config['sqs']['credentials']['file'])
        || ($config['sqs']['credentials']['profile'] ?? '') !== 'trade-exception-sender') {
        throw new RuntimeException('The production sender configuration is not ready.');
    }

    $options = (new Nosun\ExceptionCenter\Transport\SqsClientFactory())->options($config['sqs']);
    $options['version'] = '2011-06-15';
    $identity = (new Aws\Sts\StsClient($options))->getCallerIdentity();
    if ($identity['Account'] !== '565898366199'
        || $identity['Arn'] !== 'arn:aws:iam::565898366199:user/trade-exception-sender') {
        throw new RuntimeException('Unexpected production sender identity.');
    }
    echo json_encode(['identity_verified' => true, 'arn' => $identity['Arn'],
        'project' => $config['project'], 'instance' => $config['instance']], JSON_UNESCAPED_SLASHES), "\n";
    if (!in_array('--send', $argv, true)) {
        exit(0);
    }

    $context = $app->make(Nosun\ExceptionCenter\Support\ExceptionContextFactory::class)->make([
        'operation' => 'exception-center-sender-canary', 'source_version' => $config['source_version'] ?? null,
    ]);
    $event = Nosun\ExceptionCenter\Data\ExceptionEvent::manual('ops.exception_center.sender_canary', 'P4',
        'Authorized harmless exception transport canary; no order or shipment action',
        ['canary' => true, 'business_side_effects' => false], $context, category: 'infrastructure');
    // Print before the attempt so a timeout can be reconciled by this event_id; never retry blindly.
    echo json_encode(['attempt_event_id' => $event->eventId]), "\n";
    $captured = $app->make(Nosun\ExceptionCenter\Contracts\ExceptionReporter::class)->capture($event);
    if ($captured !== $event->eventId) {
        throw new RuntimeException('Sender did not acknowledge the canary.');
    }
    echo json_encode(['sqs_send_acknowledged' => true, 'event_id' => $captured]), "\n";
} catch (Throwable $failure) {
    // Exceptions from SDK/bootstrap may contain credentials or signed requests.
    fwrite(STDERR, json_encode(['failed' => true, 'class' => $failure::class]) . "\n");
    exit(1);
}
